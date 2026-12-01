<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_engagement\ClientAccess\RequestJournal;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies durable preparation and denial against real installed SQL tables.
 *
 * Failure modes: authority loss, retry collisions, partial evidence writes,
 * stale cancellation, denied-state rollback, audit outage and outer rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientRequestJournalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Whether current authority remains available.
   */
  private bool $authorized = TRUE;
  /**
   * The current request actor.
   */
  private int $actor = 7;
  /**
   * Whether evidence persistence fails after a partial write.
   */
  private bool $auditFailure = FALSE;
  /**
   * Explicit installed fixture table mappings.
   */
  private array $tables = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $id = ['type' => 'varchar', 'length' => 64, 'not null' => TRUE];
    $integer = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $text = ['type' => 'text', 'size' => 'big', 'not null' => TRUE];
    $state = ['type' => 'varchar', 'length' => 32, 'not null' => TRUE];
    $definitions = [
      'request' => [
        'fields' => [
          'id' => $id,
          'key_hash' => $id,
          'digest' => $id,
          'uid' => $integer,
          'profile_id' => $integer,
          'requester' => $integer,
          'revision' => $integer,
          'state' => $state,
          'payload' => $text,
        ],
        'unique keys' => ['key_hash' => ['key_hash']],
      ],
      'operation' => ['fields' => ['id' => $id, 'request_id' => $id, 'state' => $state]],
      'grant' => [
        'fields' => [
          'id' => $id,
          'request_id' => $id,
          'state' => $state,
          'version' => $integer,
          'audit_pending' => $integer,
          'denied_by' => $integer,
          'denied_at' => $integer,
        ],
      ],
      'generation' => ['fields' => ['id' => $id, 'request_id' => $id, 'number' => $integer, 'state' => $state]],
      'notification' => ['fields' => ['id' => $id, 'generation_id' => $id, 'state' => $state]],
      'identity' => ['fields' => ['id' => $id, 'uid' => $integer, 'verified' => $integer]],
      'outbox' => [
        'fields' => [
          'id' => $id,
          'request_id' => $id,
          'kind' => $state,
          'state' => $state,
          'payload' => $text,
        ],
      ],
      'audit' => ['fields' => ['id' => $id, 'operation' => $state, 'request_id' => $id]],
    ];
    foreach ($definitions as $name => $definition) {
      $this->tables[$name] = 'client_fixture_' . $name;
      $this->container->get('database')->schema()->createTable($this->tables[$name], $definition + ['primary key' => ['id']]);
    }
  }

  /**
   * Exact retries retain identity; changed payload or requester is refused.
   */
  public function testClientRequestRetry(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    self::assertSame($id, $journal->prepare('fixture-request-key', $this->payload()));
    self::assertSame(1, $this->rowCount('request'));
    self::assertSame(1, $this->rowCount('audit'));
    self::assertSame('needs_context', $journal->inspect($id)['state']);
    self::assertSame(1, (int) $journal->receipt($id)['revision']);
    foreach ([FALSE, TRUE] as $changedActor) {
      $this->actor = $changedActor ? 8 : 7;
      try {
        $journal->prepare('fixture-request-key', $this->payload($changedActor ? '' : 'changed@example.invalid'));
        self::fail('Conflicting retry was accepted.');
      }
      catch (\DomainException) {
        self::assertSame(1, $this->rowCount('request'));
        self::assertSame(1, $this->rowCount('audit'));
      }
    }
    $this->expectException(\DomainException::class);
    $journal->receipt($id);
  }

  /**
   * Each command rechecks authority, including an existing exact retry.
   */
  public function testClientRequestAuthority(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->authorized = FALSE;
    foreach ([
      fn() => $journal->prepare('fixture-request-key', $this->payload()),
      fn() => $journal->inspect($id),
      fn() => $journal->receipt($id),
      fn() => $journal->cancel($id, 1),
    ] as $operation) {
      try {
        $operation();
        self::fail('Revoked current authority was accepted.');
      }
      catch (AccessDeniedHttpException) {
        self::assertSame('needs_context', $this->row('request', $id)['state']);
        self::assertSame(1, $this->rowCount('audit'));
      }
    }
  }

  /**
   * Authority lost during payload preparation cannot authorize a later write.
   */
  public function testClientRequestPreparationAuthorityDrift(): void {
    try {
      $this->journal()->prepare('fixture-request-key', function (): array {
        $this->authorized = FALSE;
        return ($this->payload())();
      });
      self::fail('Authority lost while preparing context was accepted.');
    }
    catch (AccessDeniedHttpException) {
      self::assertSame(0, $this->rowCount('request'));
      self::assertSame(0, $this->rowCount('audit'));
    }
  }

  /**
   * A database error in required preparation evidence rolls back everything.
   */
  public function testClientRequestEvidenceRollback(): void {
    $this->auditFailure = TRUE;
    try {
      $this->journal()->prepare('fixture-request-key', $this->payload());
      self::fail('Required preparation evidence failure was hidden.');
    }
    catch (DatabaseExceptionWrapper) {
      self::assertSame(0, $this->rowCount('request'));
      self::assertSame(0, $this->rowCount('audit'));
    }
  }

  /**
   * Cancellation revokes generations and work under the expected revision.
   */
  public function testClientRequestCancellation(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $journal->cancel($id, 1);
    self::assertSame('cancelled', $this->row('request', $id)['state']);
    self::assertSame(2, (int) $this->row('request', $id)['revision']);
    self::assertSame('revoked', $this->row('grant', $id)['state']);
    self::assertSame(2, (int) $this->row('grant', $id)['version']);
    self::assertSame('cancelled', $this->row('operation', $id)['state']);
    self::assertSame('revoked', $this->row('generation', 'generation-a')['state']);
    self::assertSame('revoked', $this->row('generation', 'generation-b')['state']);
    self::assertSame('cancelled', $this->row('outbox', 'prepare-intent')['state']);
    self::assertSame(0, (int) $this->row('grant', $id)['audit_pending']);
    try {
      $journal->cancel($id, 1);
      self::fail('Stale cancellation was accepted.');
    }
    catch (\DomainException) {
      self::assertSame(2, (int) $this->row('grant', $id)['version']);
    }
  }

  /**
   * Failed delivery leaves denial and its immutable retryable intent intact.
   */
  public function testClientRequestDenialAuditOutage(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $this->auditFailure = TRUE;
    $journal->cancel($id, 1);
    self::assertSame('cancelled', $this->row('request', $id)['state']);
    self::assertSame('revoked', $this->row('grant', $id)['state']);
    self::assertSame(1, (int) $this->row('grant', $id)['audit_pending']);
    self::assertSame(7, (int) $this->row('grant', $id)['denied_by']);
    $intent = $this->container->get('database')->select($this->tables['outbox'], 'o')->fields('o')
      ->condition('kind', 'audit_intent')->execute()->fetchAssoc();
    self::assertSame('queued', $intent['state']);
    self::assertSame([
      'operation' => 'invite.revoked',
      'metadata' => [
        'actor_uid' => 7,
        'revision_id' => 2,
        'decision_at' => 123456,
      ],
    ], json_decode($intent['payload'], TRUE, 512, JSON_THROW_ON_ERROR));
    self::assertSame(1, $this->rowCount('audit'));
  }

  /**
   * SQL evidence failure preserves suspension and the original denial receipt.
   */
  public function testSuspensionSurvivesSqlEvidenceFailure(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $this->auditFailure = TRUE;
    $journal->suspend($id);
    $grant = $this->row('grant', $id);
    self::assertSame('suspended', $grant['state']);
    self::assertSame(2, (int) $grant['version']);
    self::assertSame(7, (int) $grant['denied_by']);
    self::assertSame(123456, (int) $grant['denied_at']);
    self::assertSame(1, (int) $grant['audit_pending']);
    self::assertSame('cancelled', $this->row('outbox', 'prepare-intent')['state']);
    self::assertSame('queued', $this->row('operation', $id)['state']);
    self::assertSame('consumed', $this->row('generation', 'generation-a')['state']);
    self::assertSame(1, $this->rowCount('audit'));
    $this->actor = 8;
    $journal->suspend($id);
    self::assertSame($grant, $this->row('grant', $id));
    self::assertSame(2, $this->rowCount('outbox'));
    $this->auditFailure = FALSE;
    $journal->drainDenialIntent($id);
    self::assertSame('suspended', $this->row('grant', $id)['state']);
    self::assertSame(0, (int) $this->row('grant', $id)['audit_pending']);
    self::assertSame(7, (int) $this->row('grant', $id)['denied_by']);
    self::assertSame(2, $this->rowCount('audit'));
    $journal->drainDenialIntent($id);
    self::assertSame(2, $this->rowCount('audit'));
  }

  /**
   * A failed drain cannot acknowledge intent or partially persist evidence.
   */
  public function testDenialDrainFailureAndAuthority(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $this->auditFailure = TRUE;
    $journal->cancel($id, 1);
    try {
      $journal->drainDenialIntent($id);
      self::fail('Failed audit delivery was acknowledged.');
    }
    catch (DatabaseExceptionWrapper) {
      self::assertSame(1, $this->rowCount('audit'));
      self::assertSame(1, (int) $this->row('grant', $id)['audit_pending']);
    }
    $this->authorized = FALSE;
    foreach ([fn() => $journal->suspend($id), fn() => $journal->drainDenialIntent($id)] as $command) {
      try {
        $command();
        self::fail('Withdrawn authority accepted a denial command.');
      }
      catch (AccessDeniedHttpException) {
        self::assertSame('revoked', $this->row('grant', $id)['state']);
        self::assertSame(1, (int) $this->row('grant', $id)['audit_pending']);
      }
    }
  }

  /**
   * Bounded draining retains older pending intent and never touches mail work.
   */
  public function testDenialDrainBoundAndMalformedPayload(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $this->container->get('database')->update($this->tables['grant'])->fields([
      'audit_pending' => 1,
      'state' => 'suspended',
    ])->condition('id', $id)->execute();
    for ($i = 0; $i < 101; $i++) {
      $this->insert('outbox', [
        'id' => sprintf('audit-%03d', $i),
        'request_id' => $id,
        'kind' => 'audit_intent',
        'state' => 'queued',
        'payload' => json_encode([
          'operation' => 'grant.suspended',
          'metadata' => [
            'actor_uid' => 7,
            'revision_id' => 2,
            'decision_at' => 123456,
          ],
        ], JSON_THROW_ON_ERROR),
      ]);
    }
    $journal->drainDenialIntent($id);
    self::assertSame(101, $this->rowCount('audit'));
    self::assertSame(1, (int) $this->row('grant', $id)['audit_pending']);
    self::assertSame('queued', $this->row('outbox', 'prepare-intent')['state']);
    $this->container->get('database')->update($this->tables['outbox'])->fields(['payload' => '{}'])->condition('kind', 'audit_intent')->condition('state', 'queued')->execute();
    try {
      $journal->drainDenialIntent($id);
      self::fail('Malformed retained evidence was acknowledged.');
    }
    catch (\UnexpectedValueException) {
      self::assertSame(101, $this->rowCount('audit'));
      self::assertSame(1, (int) $this->row('grant', $id)['audit_pending']);
      self::assertSame('suspended', $this->row('grant', $id)['state']);
    }
  }

  /**
   * Recovery sees pending evidence committed after the caller's old snapshot.
   */
  public function testDenialPendingMarkerUsesCurrentRead(): void {
    $database = $this->container->get('database');
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $database->update($this->tables['grant'])->fields([
      'state' => 'suspended',
      'audit_pending' => 1,
    ])->condition('id', $id)->execute();
    Database::addConnectionInfo('denial_external', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'denial_external');
    if ($database->driver() === 'mysql') {
      $database->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $outer = $database->startTransaction();
    try {
      // Establish the caller's snapshot before independent denial commits.
      self::assertSame(1, $this->rowCount('outbox'));
      $write = $other->startTransaction();
      for ($i = 0; $i < 101; $i++) {
        $other->insert($this->tables['outbox'])->fields([
          'id' => sprintf('committed-%03d', $i),
          'request_id' => $id,
          'kind' => 'audit_intent',
          'state' => 'queued',
          'payload' => json_encode([
            'operation' => 'grant.suspended',
            'metadata' => ['actor_uid' => 8, 'revision_id' => 3, 'decision_at' => 123457],
          ], JSON_THROW_ON_ERROR),
        ])->execute();
      }
      TransactionScope::commit($write);
      $journal->drainDenialIntent($id);
      self::assertSame(101, $this->rowCount('audit'));
      self::assertSame(1, (int) $this->row('grant', $id)['audit_pending']);
      $journal->drainDenialIntent($id);
      self::assertSame(102, $this->rowCount('audit'));
      self::assertSame(0, (int) $this->row('grant', $id)['audit_pending']);
      self::assertSame('suspended', $this->row('grant', $id)['state']);
    }
    finally {
      $outer->rollBack();
      Database::closeConnection('default', 'denial_external');
    }
  }

  /**
   * Reviewed numeric payload types cannot collapse into the same retry digest.
   */
  public function testClientRequestExactPayloadTypes(): void {
    $journal = $this->journal();
    $payload = ($this->payload())() + ['rate' => 1.0];
    $id = $journal->prepare('fixture-request-key', fn() => $payload);
    self::assertSame(1.0, json_decode($this->row('request', $id)['payload'], TRUE, 512, JSON_THROW_ON_ERROR)['rate']);
    $payload['rate'] = 1;
    try {
      $journal->prepare('fixture-request-key', fn() => $payload);
      self::fail('Changed numeric payload type replayed as exact.');
    }
    catch (\DomainException) {
      self::assertSame(1, $this->rowCount('audit'));
    }
  }

  /**
   * A transaction-wide MySQL evidence deadlock must escape for a full retry.
   */
  public function testClientRequestEvidenceDeadlock(): void {
    $database = $this->container->get('database');
    if ($database->driver() !== 'mysql') {
      $this->markTestSkipped('InnoDB transaction-wide deadlock behavior.');
    }
    $id = $this->journal()->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $database->schema()->createTable('client_deadlock_weight', [
      'fields' => ['id' => ['type' => 'int', 'not null' => TRUE], 'value' => ['type' => 'int']],
      'primary key' => ['id'],
    ]);
    for ($i = 1; $i <= 100; $i++) {
      $database->insert('client_deadlock_weight')->fields(['id' => $i, 'value' => 0])->execute();
    }
    $options = $database->getConnectionOptions();
    $worker = <<<'PHP'
    $input = json_decode(fgets(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $pdo = new PDO($input['dsn'], $input['username'], $input['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('SET innodb_lock_wait_timeout = 10');
    $pdo->exec("SET SESSION sql_mode = 'ANSI_QUOTES'");
    $pdo->beginTransaction();
    $pdo->exec($input['weight']);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    stream_set_timeout(STDIN, 10);
    if (trim((string) fgets(STDIN)) !== 'go') {
      throw new RuntimeException('Deadlock fixture was not released.');
    }
    $statement = $pdo->prepare($input['request']);
    $statement->execute([$input['id']]);
    $pdo->commit();
    fwrite(STDOUT, "committed\n");
    PHP;
    $process = proc_open([PHP_BINARY, '-r', $worker], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    self::assertIsResource($process);
    try {
      fwrite($pipes[0], json_encode([
        'dsn' => 'mysql:host=' . $options['host'] . ';port=' . ($options['port'] ?? '3306') . ';dbname=' . $options['database'],
        'username' => $options['username'],
        'password' => $options['password'],
        'weight' => $database->prefixTables('UPDATE {client_deadlock_weight} SET value = value + 1'),
        'request' => $database->prefixTables('UPDATE {client_fixture_request} SET revision = revision WHERE id = ?'),
        'id' => $id,
      ], JSON_THROW_ON_ERROR) . "\n");
      fflush($pipes[0]);
      stream_set_timeout($pipes[1], 15);
      $ready = fgets($pipes[1]);
      if ($ready !== "ready\n") {
        throw new \RuntimeException("Deadlock fixture startup failed: " . stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
      }
      $journal = new RequestJournal($database, array_diff_key($this->tables, ['audit' => 1]), fn() => 7,
        function () use ($database, $pipes): void {
          fwrite($pipes[0], "go\n");
          fflush($pipes[0]);
          $database->update('client_deadlock_weight')->expression('value', 'value + 1')->condition('id', 1)->execute();
        }, fn() => 123456);
      try {
        $journal->cancel($id, 1);
        self::fail('Whole-transaction evidence failure returned cancellation success.');
      }
      catch (DatabaseExceptionWrapper $error) {
        self::assertMatchesRegularExpression('/Deadlock found|1213/', $error->getMessage());
      }
      self::assertSame("committed\n", fgets($pipes[1]));
      self::assertSame('needs_context', $this->row('request', $id)['state']);
      self::assertSame('pending', $this->row('grant', $id)['state']);
      self::assertSame(1, (int) $this->row('grant', $id)['version']);
      // The unchanged command can now retry the entire cancelled transaction.
      $this->journal()->cancel($id, 1);
      self::assertSame('cancelled', $this->row('request', $id)['state']);
      self::assertSame('revoked', $this->row('grant', $id)['state']);
    }
    finally {
      foreach ($pipes as $pipe) {
        fclose($pipe);
      }
      proc_terminate($process);
      proc_close($process);
    }
  }

  /**
   * Successful newer evidence cannot erase an older undelivered denial.
   */
  public function testClientRequestOlderIntent(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $this->insert('outbox', [
      'id' => 'older-denial',
      'request_id' => $id,
      'kind' => 'audit_intent',
      'state' => 'queued',
      'payload' => '{}',
    ]);
    $journal->cancel($id, 1);
    self::assertSame(1, (int) $this->row('grant', $id)['audit_pending']);
    self::assertSame('queued', $this->row('outbox', 'older-denial')['state']);
    self::assertSame(2, $this->rowCount('audit'));
  }

  /**
   * The caller's outer rollback retracts provisional preparation and denial.
   */
  public function testClientRequestOuterRollback(): void {
    $database = $this->container->get('database');
    $journal = $this->journal();
    $outer = $database->startTransaction();
    $journal->prepare('fixture-request-key', $this->payload());
    $outer->rollBack();
    self::assertSame(0, $this->rowCount('request'));
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $outer = $database->startTransaction();
    $journal->cancel($id, 1);
    $outer->rollBack();
    self::assertSame('needs_context', $this->row('request', $id)['state']);
    self::assertSame(0, $this->rowCount('outbox'));
    self::assertSame(1, $this->rowCount('audit'));
  }

  /**
   * Inspection minimizes state without exposing immutable private payloads.
   */
  public function testClientRequestInspection(): void {
    $journal = $this->journal();
    $id = $journal->prepare('fixture-request-key', $this->payload());
    $this->pending($id);
    $this->insert('identity', ['id' => 'binding', 'uid' => 0, 'verified' => 1]);
    $this->insert('notification', ['id' => 'notification', 'generation_id' => 'generation-b', 'state' => 'unknown']);
    $state = $journal->inspect($id);
    self::assertEqualsCanonicalizing([
      'id', 'state', 'revision', 'operation', 'grant', 'generation', 'notification', 'binding',
    ], array_keys($state));
    self::assertSame('generation-b', $state['generation']['id']);
    self::assertSame(['state' => 'unknown'], $state['notification']);
    self::assertSame('verified', $state['binding']);
    self::assertArrayNotHasKey('payload', $state);
    self::assertSame(1, $this->rowCount('audit'));
  }

  /**
   * Competing independent preparation cannot duplicate an uncommitted key.
   */
  public function testClientRequestConcurrentRetry(): void {
    $database = $this->container->get('database');
    Database::addConnectionInfo('client_contender', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'client_contender');
    $other->query($other->driver() === 'pgsql' ? "SET lock_timeout = '250ms'" : 'SET innodb_lock_wait_timeout = 1');
    $outer = $database->startTransaction();
    try {
      $id = $this->journal()->prepare('fixture-request-key', $this->payload());
      $journal = new RequestJournal($other, array_diff_key($this->tables, ['audit' => 1]), fn() => 7, static function (): void {}, fn() => 123456);
      try {
        $journal->prepare('fixture-request-key', $this->payload());
        self::fail('A competing uncommitted request was duplicated.');
      }
      catch (DatabaseExceptionWrapper $error) {
        self::assertMatchesRegularExpression('/lock timeout|Lock wait timeout/', $error->getMessage());
      }
      TransactionScope::commit($outer);
      self::assertSame($id, $journal->prepare('fixture-request-key', $this->payload()));
      self::assertSame(1, $this->rowCount('request'));
    }
    finally {
      $outer?->rollBack();
      Database::closeConnection('default', 'client_contender');
    }
  }

  /**
   * Mapping and payload shape mistakes cannot reach storage.
   */
  public function testClientRequestInvalidMapping(): void {
    $this->expectException(\InvalidArgumentException::class);
    new RequestJournal($this->container->get('database'), ['request' => 'unsafe table'], fn() => 7, static function (): void {}, fn() => 123456);
  }

  /**
   * Returns a freshly authorized journal with transactional evidence.
   */
  private function journal(): RequestJournal {
    $database = $this->container->get('database');
    return new RequestJournal($database, array_diff_key($this->tables, ['audit' => 1]), function (): int {
      if (!$this->authorized) {
        throw new AccessDeniedHttpException();
      }
      return $this->actor;
    }, function (string $operation, string $id) use ($database): void {
      $this->insert('audit', ['id' => bin2hex(random_bytes(16)), 'operation' => $operation, 'request_id' => $id]);
      if ($this->auditFailure) {
        $database->query('SELECT * FROM {missing_client_evidence_fixture}');
      }
    }, fn() => 123456);
  }

  /**
   * Supplies host-reviewed payload without installing any transport.
   */
  private function payload(string $destination = ''): \Closure {
    return fn() => ['uid' => 0, 'profile_id' => 0, 'destination' => $destination, 'policy' => 'fixture-policy'];
  }

  /**
   * Creates pending state at the existing installed mapping boundary.
   */
  private function pending(string $id): void {
    $this->insert('grant', ['id' => $id, 'request_id' => $id, 'state' => 'pending', 'version' => 1]);
    $this->insert('operation', ['id' => $id, 'request_id' => $id, 'state' => 'queued']);
    $this->insert('generation', ['id' => 'generation-a', 'request_id' => $id, 'number' => 1, 'state' => 'consumed']);
    $this->insert('generation', ['id' => 'generation-b', 'request_id' => $id, 'number' => 2, 'state' => 'active']);
    $this->insert('outbox', [
      'id' => 'prepare-intent',
      'request_id' => $id,
      'kind' => 'prepare',
      'state' => 'queued',
      'payload' => '{}',
    ]);
  }

  /**
   * Inserts an explicit fixture without changing installation defaults.
   */
  private function insert(string $table, array $fields): void {
    $this->container->get('database')->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Reads committed physical state without entity-cache mediation.
   */
  private function row(string $table, string $id): array {
    return $this->container->get('database')->select($this->tables[$table], 'r')->fields('r')->condition('id', $id)->execute()->fetchAssoc();
  }

  /**
   * Counts physical effects of a refused or rolled-back operation.
   */
  private function rowCount(string $table): int {
    return (int) $this->container->get('database')->select($this->tables[$table])->countQuery()->execute()->fetchField();
  }

}
