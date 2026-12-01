<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_engagement\ClientAccess\ApprovalJournal;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies approval atomicity, denial, retries and current decision authority.
 *
 * Failure cases: stale revisions, withdrawn actors, conflicting reservations,
 * partial evidence, uncertain delivery, expired decisions and outer rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientApprovalJournalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Explicit storage mappings.
   */
  private array $tables = [];

  /**
   * Current actor and original decision authority.
   */
  private int $actor = 7;
  /**
   * Whether the current executor remains authorized.
   */
  private bool $authorized = TRUE;
  /**
   * Whether the original decision actors remain authorized.
   */
  private bool $originalAuthorized = TRUE;

  /**
   * Faults injected at the host context and evidence boundaries.
   */
  private bool $contextFailure = FALSE;
  /**
   * Whether context validation changes the executor.
   */
  private bool $actorDrift = FALSE;
  /**
   * Whether evidence fails after its initial write.
   */
  private bool $evidenceFailure = FALSE;
  /**
   * Synthetic current wall time.
   */
  private int $clock = 1000;

  /**
   * Revocation or expiry during host validation must refuse retry.
   */
  private string $validationDrift = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $id = ['type' => 'varchar', 'length' => 64, 'not null' => TRUE];
    $integer = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $state = ['type' => 'varchar', 'length' => 32, 'not null' => TRUE];
    $text = ['type' => 'text', 'size' => 'big', 'not null' => TRUE];
    $definitions = [
      'request' => [
        'fields' => [
          'id' => $id,
          'uid' => $integer,
          'profile_id' => $integer,
          'requester' => $integer,
          'revision' => $integer,
          'state' => $state,
          'digest' => $id,
          'payload' => $text,
        ],
      ],
      'approval' => [
        'fields' => [
          'id' => $id,
          'request_id' => $id,
          'digest' => $id,
          'revision' => $integer,
          'approver' => $integer,
          'expires' => $integer,
          'policy' => $id,
        ],
        'unique keys' => [
          'revision' => [
            'request_id',
            'revision',
          ],
        ],
      ],
      'grant' => [
        'fields' => [
          'id' => $id,
          'request_id' => $id,
          'uid' => $integer,
          'profile_id' => $integer,
          'state' => $state,
          'version' => $integer,
          'simulation' => $integer,
          'audit_pending' => $integer,
        ],
        'unique keys' => [
          'uid' => [
            'uid',
          ],
          'profile' => [
            'profile_id',
          ],
          'request' => [
            'request_id',
          ],
        ],
      ],
      'operation' => [
        'fields' => [
          'id' => $id,
          'request_id' => $id,
          'state' => $state,
          'fence' => $integer,
          'lease_until' => $integer,
          'executor' => $integer,
        ],
      ],
      'outbox' => [
        'fields' => [
          'id' => $id,
          'request_id' => $id,
          'kind' => $state,
          'state' => $state,
          'payload' => $text,
        ],
      ],
      'generation' => ['fields' => ['id' => $id, 'request_id' => $id, 'state' => $state]],
      'notification' => ['fields' => ['id' => $id, 'generation_id' => $id, 'state' => $state]],
      'context_history' => [
        'fields' => [
          'id' => $id,
          'request_id' => $id,
          'revision' => $integer,
          'new_digest' => $id,
        ],
      ],
      'audit' => ['fields' => ['id' => $id, 'request_id' => $id, 'operation' => $id]],
    ];
    foreach ($definitions as $name => $definition) {
      $this->tables[$name] = 'approval_fixture_' . $name;
      $this->container->get('database')->schema()->createTable($this->tables[$name], $definition + [
        'primary key' => [
          'id',
        ],
      ]);
    }
    $this->insert('request', [
      'id' => 'request-a',
      'uid' => 20,
      'profile_id' => 30,
      'requester' => 6,
      'revision' => 1,
      'state' => 'draft',
      'digest' => hash('sha256',
      '{}'),
      'payload' => '{}',
    ]);
  }

  /**
   * Submission and approval are distinct; replay cannot duplicate a decision.
   */
  public function testDecisionRevisionAndReservations(): void {
    $journal = $this->journal();
    $journal->submit('request-a', 1);
    self::assertSame('submitted', $this->row('request')['state']);
    self::assertSame(0, $this->countRows('grant'));
    $journal->approve('request-a', 2, 1100, TRUE);
    self::assertSame('approved', $this->row('request')['state']);
    self::assertSame(3, (int) $this->row('request')['revision']);
    self::assertSame('pending', $this->row('grant')['state']);
    self::assertSame(1, (int) $this->row('grant')['simulation']);
    self::assertSame('queued', $this->row('operation')['state']);
    self::assertSame(1, $this->countRows('approval'));
    self::assertSame(1, $this->countRows('outbox'));
    self::assertSame(0, $this->countRows('generation'));
    $this->refuses(fn() => $journal->approve('request-a', 2, 1100), \DomainException::class);
    self::assertSame(1, $this->countRows('approval'));
    self::assertSame(2, $this->countRows('audit'));
  }

  /**
   * Withdrawn or changed authority and stale material context refuse writes.
   */
  public function testAuthorityAndContextFailures(): void {
    foreach (['authorized', 'contextFailure', 'actorDrift'] as $fault) {
      $this->authorized = $fault !== 'authorized';
      $this->contextFailure = $fault === 'contextFailure';
      $this->actorDrift = $fault === 'actorDrift';
      $this->refuses(fn() => $this->journal()->submit('request-a', 1), $fault === 'contextFailure' ? \DomainException::class : AccessDeniedHttpException::class);
      self::assertSame('draft', $this->row('request')['state']);
      self::assertSame(0, $this->countRows('audit'));
    }
  }

  /**
   * Stale or expired decisions do not reserve identities or enqueue work.
   */
  public function testStaleAndExpiredDecisions(): void {
    $this->journal()->submit('request-a', 1);
    foreach ([[1, 1100], [2, 1000], [2, 999]] as [$revision, $expires]) {
      $this->refuses(fn() => $this->journal()->approve('request-a', $revision, $expires), $revision === 1 ? \DomainException::class : \InvalidArgumentException::class);
      self::assertSame('submitted', $this->row('request')['state']);
      self::assertSame(0, $this->countRows('approval'));
      self::assertSame(0, $this->countRows('grant'));
      self::assertSame(0, $this->countRows('operation'));
      self::assertSame(0, $this->countRows('outbox'));
    }
  }

  /**
   * Required evidence failure rolls back every positive write, not just state.
   */
  public function testApprovalEvidenceRollback(): void {
    $this->journal()->submit('request-a', 1);
    $this->evidenceFailure = TRUE;
    $this->refuses(fn() => $this->journal()->approve('request-a', 2, 1100), IntegrityConstraintViolationException::class);
    foreach (['approval', 'grant', 'operation', 'outbox'] as $table) {
      self::assertSame(0, $this->countRows($table));
    }
    self::assertSame(1, $this->countRows('audit'));
    self::assertSame('submitted', $this->row('request')['state']);
    self::assertSame(2, (int) $this->row('request')['revision']);
  }

  /**
   * Competing User or Profile reservations never leave a partial approval.
   */
  public function testReservationCollisionRollback(): void {
    $this->journal()->submit('request-a', 1);
    $this->insert('grant', [
      'id' => 'other',
      'request_id' => 'other',
      'uid' => 20,
      'profile_id' => 31,
      'state' => 'pending',
    ]);
    $this->refuses(fn() => $this->journal()->approve('request-a', 2, 1100), IntegrityConstraintViolationException::class);
    self::assertSame(0, $this->countRows('approval'));
    self::assertSame(1, $this->countRows('grant'));
    self::assertSame(0, $this->countRows('outbox'));
    self::assertSame('submitted', $this->row('request')['state']);
  }

  /**
   * Unknown or already dispatched effects cannot be retried as known failure.
   */
  public function testRetryAndCurrentDecision(): void {
    $journal = $this->journal();
    $journal->submit('request-a', 1);
    $journal->approve('request-a', 2, 1100);
    foreach (['queued', 'unknown', 'completed'] as $state) {
      $this->update('operation', ['state' => $state]);
      $this->refuses(fn() => $journal->retry('request-a', 3), \DomainException::class);
      self::assertSame($state, $this->row('operation')['state']);
    }
    $this->update('operation', ['state' => 'failed']);
    $this->originalAuthorized = FALSE;
    $this->refuses(fn() => $journal->retry('request-a', 3), AccessDeniedHttpException::class);
    $this->originalAuthorized = TRUE;
    $this->clock = 1100;
    $this->refuses(fn() => $journal->retry('request-a', 3), \DomainException::class);
    $this->clock = 1000;
    $journal->retry('request-a', 3);
    self::assertSame('queued', $this->row('operation')['state']);
    $this->update('operation', ['state' => 'failed']);
    $this->insert('generation', ['id' => 'prior-generation', 'request_id' => 'request-a', 'state' => 'revoked']);
    $this->refuses(fn() => $journal->retry('request-a', 3), \DomainException::class);
    self::assertSame('failed', $this->row('operation')['state']);
  }

  /**
   * Reapproval requires persisted denial and known delivery; it grants nothing.
   */
  public function testReapprovalDenialAndGeneration(): void {
    $journal = $this->journal();
    $journal->submit('request-a', 1);
    $journal->approve('request-a', 2, 1100);
    $this->refuses(fn() => $journal->reapprove('request-a', 3, 1200), \DomainException::class);
    $this->update('grant', ['state' => 'suspended', 'audit_pending' => 1]);
    $this->refuses(fn() => $journal->reapprove('request-a', 3, 1200), \DomainException::class);
    $this->update('grant', ['audit_pending' => 0]);
    $this->insert('generation', ['id' => 'prior-generation', 'request_id' => 'request-a', 'state' => 'consumed']);
    $this->insert('notification', ['id' => 'notice', 'generation_id' => 'prior-generation', 'state' => 'unknown']);
    $this->refuses(fn() => $journal->reapprove('request-a', 3, 1200), \DomainException::class);
    $this->container->get('database')->update($this->tables['notification'])->fields(['state' => 'sent'])->execute();
    $this->update('request', ['state' => 'submitted']);
    $this->refuses(fn() => $journal->reapprove('request-a', 3, 1200), \DomainException::class);
    $this->insert('context_history', [
      'id' => 'review',
      'request_id' => 'request-a',
      'revision' => 3,
      'new_digest' => $this->row('request')['digest'],
    ]);
    $journal->reapprove('request-a', 3, 1200);
    self::assertSame('pending', $this->row('grant')['state']);
    self::assertSame(2, (int) $this->row('grant')['version']);
    self::assertSame(4, (int) $this->row('request')['revision']);
    self::assertSame(2, $this->countRows('approval'));
    self::assertSame(2, $this->countRows('outbox'));
    self::assertSame('revoked', $this->container->get('database')->select($this->tables['generation'], 'g')->fields('g', ['state'])->execute()->fetchField());
  }

  /**
   * A caller snapshot or rollback cannot produce an accepted durable decision.
   */
  public function testTransactionBoundary(): void {
    $db = $this->container->get('database');
    $outer = $db->startTransaction();
    if ($db->driver() === 'mysql') {
      $this->refuses(fn() => $this->journal()->submit('request-a', 1), \LogicException::class);
      self::assertTrue($db->inTransaction());
      $outer->rollBack();
      unset($outer);
    }
    else {
      $this->journal()->submit('request-a', 1);
      $this->journal()->approve('request-a', 2, 1100);
      $outer->rollBack();
      unset($outer);
      self::assertSame('draft', $this->row('request')['state']);
      self::assertSame(0, $this->countRows('approval'));
      self::assertSame(0, $this->countRows('audit'));
      $outer = $db->startTransaction();
      $db->getClientConnection()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
      $this->refuses(fn() => $this->journal()->submit('request-a', 1), \LogicException::class);
      self::assertTrue($db->inTransaction());
      TransactionScope::rollBack($db, $outer);
      unset($outer);
    }
    self::assertSame('draft', $this->row('request')['state']);
    $this->journal()->submit('request-a', 1);
    self::assertSame('submitted', $this->row('request')['state']);
  }

  /**
   * Old caller arrays cannot override current denial or another revision.
   */
  public function testApprovedSnapshotCannotOverrideCurrentState(): void {
    $journal = $this->journal();
    $journal->submit('request-a', 1);
    $journal->approve('request-a', 2, 1100);
    $snapshot = $this->row('request');
    $journal->assertApproved($snapshot);
    $this->update('grant', ['state' => 'suspended']);
    $this->refuses(fn() => $journal->assertApproved($snapshot), \DomainException::class);
    $this->update('grant', ['state' => 'pending']);
    $this->update('request', ['revision' => 4]);
    $this->refuses(fn() => $journal->assertApproved($snapshot), \DomainException::class);
  }

  /**
   * Approval expiry and revocation during validation cannot authorize a retry.
   */
  public function testDecisionDriftDuringValidation(): void {
    $journal = $this->journal();
    $journal->submit('request-a', 1);
    $journal->approve('request-a', 2, 1100);
    $this->update('operation', ['state' => 'failed']);
    foreach (['expiry', 'authority'] as $fault) {
      $this->clock = 1000;
      $this->originalAuthorized = TRUE;
      $this->validationDrift = $fault;
      $this->refuses(fn() => $journal->retry('request-a', 3), $fault === 'expiry' ? \DomainException::class : AccessDeniedHttpException::class);
      self::assertSame('failed', $this->row('operation')['state']);
      self::assertSame(2, $this->countRows('audit'));
    }
  }

  /**
   * Supplies current host authorization and transactional synthetic evidence.
   */
  private function journal(): ApprovalJournal {
    $tables = $this->tables;
    unset($tables['audit']);
    return new ApprovalJournal($this->container->get('database'), $tables, 'synthetic-policy',
      function (string $command, ?int $original = NULL): int {
        if (!$this->authorized || ($original !== NULL && !$this->originalAuthorized)) {
          throw new AccessDeniedHttpException();
        }
        return $original ?? $this->actor;
      },
      function (array $request, string $phase): void {
        if ($this->contextFailure || !$this->originalAuthorized) {
          throw new \DomainException('Current context refused.');
        }
        if ($phase === 'approved' && $this->validationDrift === 'expiry') {
          $this->clock = 1100;
        }
        if ($phase === 'approved' && $this->validationDrift === 'authority') {
          $this->originalAuthorized = FALSE;
        }
        if ($this->actorDrift) {
          $this->actor++;
        }
      },
      function (string $operation, string $id, array $metadata): void {
        $row = ['id' => bin2hex(random_bytes(16)), 'request_id' => $id, 'operation' => $operation];
        $this->insert('audit', $row);
        if ($this->evidenceFailure) {
          $this->insert('audit', $row);
        }
      },
      fn(): int => $this->clock,
    );
  }

  /**
   * Asserts a refused operation without losing subsequent database assertions.
   */
  private function refuses(\Closure $operation, string $exception): void {
    try {
      $operation();
    }
    catch (\Throwable $error) {
      self::assertInstanceOf($exception, $error);
      return;
    }
    self::fail('Unsafe transition was accepted.');
  }

  /**
   * Loads the principal request-scoped fixture record.
   */
  private function row(string $table): array {
    return $this->container->get('database')->select($this->tables[$table], 'r')->fields('r')->condition('id', 'request-a')->execute()->fetchAssoc();
  }

  /**
   * Counts persisted fixture records after a transaction boundary.
   */
  private function countRows(string $table): int {
    return (int) $this->container->get('database')->select($this->tables[$table], 'r')->countQuery()->execute()->fetchField();
  }

  /**
   * Arranges independent installed fixture state.
   */
  private function insert(string $table, array $fields): void {
    $this->container->get('database')->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Arranges a later persisted request-scoped state.
   */
  private function update(string $table, array $fields): void {
    $this->container->get('database')->update($this->tables[$table])->fields($fields)->condition('id', 'request-a')->execute();
  }

}
