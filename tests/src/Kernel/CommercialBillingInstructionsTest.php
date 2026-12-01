<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\BillingInstructions;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies held instructions against real transactional storage.
 *
 * Failure cases are recorded in docs/BILLING_INSTRUCTIONS.md before tests.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialBillingInstructionsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'agency', 'agency_commercial'];

  /**
   * Current operator grant.
   */
  private bool $allowed = TRUE;

  /**
   * Current source authority.
   */
  private bool $current = TRUE;

  /**
   * Source outage distinct from a denial.
   */
  private bool $outage = FALSE;

  /**
   * Required audit failure.
   */
  private bool $auditFails = FALSE;

  /**
   * A source adapter fails only when its transaction commits.
   */
  private bool $sourceCommitFails = FALSE;

  /**
   * Configured source environment.
   */
  private string $environment = 'test';

  /**
   * Current source facts.
   */
  private array $facts;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Instruction serialization requires PostgreSQL.');
    }
    $fields = [];
    foreach (['id', 'digest', 'command_key', 'input_hash'] as $name) {
      $fields[$name] = ['type' => 'varchar', 'length' => 128, 'not null' => TRUE];
    }
    foreach (['version', 'profile_id', 'opportunity_id', 'review_id', 'issuer', 'created'] as $name) {
      $fields[$name] = ['type' => 'int', 'not null' => TRUE];
    }
    foreach (['instruction', 'snapshot'] as $name) {
      $fields[$name] = ['type' => 'text', 'not null' => TRUE];
    }
    $db->schema()->createTable('instructions', [
      'fields' => $fields,
      'primary key' => ['id'],
      'unique keys' => ['command' => ['command_key']],
    ]);
    $db->schema()->createTable('dispatch', [
      'fields' => [
        'instruction_id' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'state' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE],
        'attempts' => ['type' => 'int', 'not null' => TRUE],
        'command_key' => ['type' => 'varchar', 'length' => 128],
        'outcome' => ['type' => 'varchar', 'length' => 64],
        'obligation_id' => ['type' => 'varchar', 'length' => 128],
        'obligation_version' => ['type' => 'int'],
        'changed' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['instruction_id'],
    ]);
    $db->schema()->createTable('instruction_evidence', [
      'fields' => [
        'profile_id' => ['type' => 'int', 'not null' => TRUE],
      ],
    ]);
    $this->facts = [
      'profile_uuid' => '11111111-1111-4111-8111-111111111111',
      'opportunity_uuid' => '22222222-2222-4222-8222-222222222222',
      'sow_uuid' => '33333333-3333-4333-8333-333333333333',
      'token' => hash('sha256', 'current signed evidence'),
      'account_number' => 'ACCT-00000001',
      'opportunity_revision' => 4,
      'policy_version' => '1',
      'private_note' => 'synthetic private source evidence',
    ];
  }

  /**
   * Lost responses replay one held instruction without leaking source facts.
   */
  public function testInstructionReplayAndCurrentAuthority(): void {
    $writer = $this->writer();
    $draft = $writer->prepare(11, 21, '12.34', 'USD', 3);
    $receipt = $writer->issue($draft, 3, 'request-1');
    $this->assertSame($receipt, $writer->issue($draft, 3, 'request-1'));
    $this->assertSame(['currency' => 'USD', 'minorUnits' => '1234', 'scale' => 2], $receipt['instruction']['amount']);
    $expired = $this->retoken(array_replace($draft, ['expires_at' => time() - 1]), TRUE);
    $this->assertSame($receipt, $writer->issue($expired, 3, 'request-1'));
    $this->assertCounts(1);
    $state = $this->container->get('database')->select('dispatch')->fields('dispatch', ['state'])->execute()->fetchField();
    $this->assertSame('held', $state);
    $this->assertSame(0, (int) $this->container->get('database')->select('dispatch')->fields('dispatch', ['attempts'])->execute()->fetchField());
    $this->assertSame('allow', $this->authority($receipt)['decision']);
    $this->assertStringNotContainsString('synthetic private', json_encode($this->authority($receipt), JSON_THROW_ON_ERROR));
    $this->current = FALSE;
    $this->assertSame($receipt, $writer->issue($draft, 3, 'request-1'));
    $this->assertSame('deny', $this->authority($receipt)['decision']);
    try {
      $writer->issue($draft, 3, 'request-2');
      $this->fail('Revoked evidence must refuse a new instruction.');
    }
    catch (\LogicException) {
      $this->assertCounts(1);
    }
    $this->allowed = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $writer->issue($draft, 3, 'request-1');
  }

  /**
   * The public content hash cannot authorize negative or oversized money.
   */
  public function testInstructionExactMoneyAndRetokenedInput(): void {
    $writer = $this->writer();
    foreach (['0', '-1', '1e3', '1.001', '01', '90071992547409.92'] as $amount) {
      try {
        $writer->prepare(11, 21, $amount, 'USD', 3);
        $this->fail('Invalid decimal input must be refused.');
      }
      catch (\InvalidArgumentException) {
        $this->assertCounts(0);
      }
    }
    $draft = $writer->prepare(11, 21, '90071992547409.91', 'USD', 3);
    $this->assertSame('9007199254740991', $draft['amount']['minorUnits']);
    foreach (['0', '-1', '01', '9007199254740992', 12] as $units) {
      $changed = $draft;
      $changed['amount']['minorUnits'] = $units;
      try {
        $writer->issue($this->retoken($changed), 3, 'forged');
        $this->fail('A recomputed checksum cannot bypass amount bounds.');
      }
      catch (\InvalidArgumentException) {
        $this->assertCounts(0);
      }
    }
  }

  /**
   * Changed command facts and expired confirmations cannot create new work.
   */
  public function testInstructionChangedAndExpiredConfirmation(): void {
    $writer = $this->writer();
    $draft = $writer->prepare(11, 21, '12', 'USD', 3);
    $writer->issue($draft, 3, 'request-1');
    $other = $writer->prepare(11, 21, '13', 'USD', 3);
    foreach ([
      $other,
      $this->retoken(array_replace($draft, ['expires_at' => time() - 1]), TRUE),
      $this->retoken(array_replace($draft, ['expires_at' => time() + 1800]), TRUE),
    ] as $index => $changed) {
      try {
        $writer->issue($changed, 3, $index === 0 ? 'request-1' : 'new-request');
        $this->fail('Changed or expired confirmation must be refused.');
      }
      catch (\LogicException) {
        $this->assertCounts(1);
      }
    }
    $this->facts['opportunity_revision']++;
    $this->expectException(\LogicException::class);
    $writer->issue($draft, 3, 'changed-source');
  }

  /**
   * Recomputing a public hash cannot change the original confirmation expiry.
   */
  public function testInstructionConfirmationExpiryIsAuthenticated(): void {
    $writer = $this->writer();
    $draft = $writer->prepare(11, 21, '12', 'USD', 3);
    $draft['expires_at'] = time() + 600;
    $this->expectException(\LogicException::class);
    $writer->issue($this->retoken($draft), 3, 'extended-confirmation');
  }

  /**
   * Enrollment, outages and configuration changes never broaden authority.
   */
  public function testInstructionEnrollmentAndSourceOutage(): void {
    $writer = $this->writer();
    $receipt = $writer->issue($writer->prepare(11, 21, '12', 'USD', 3), 3, 'request-1');
    $id = $receipt['instruction']['instructionId'];
    foreach ([[], ['aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']] as $profiles) {
      $this->assertSame('deny', $writer->authority($id, 1, $receipt['digest'], 'merchant', '44444444-4444-4444-8444-444444444444', 'test', $profiles)['decision']);
    }
    $this->assertSame('allow', $writer->authority($id, 1, $receipt['digest'], 'merchant', '44444444-4444-4444-8444-444444444444', 'test', [$this->facts['profile_uuid']])['decision']);
    $this->assertSame('deny', $writer->authority($id, 1, $receipt['digest'], 'other', '44444444-4444-4444-8444-444444444444', 'test')['decision']);
    $this->outage = TRUE;
    $this->assertSame('unavailable', $this->authority($receipt)['decision']);
    $this->outage = FALSE;
    $this->environment = 'production';
    $this->assertSame('deny', $this->authority($receipt)['decision']);
    $this->assertFalse($this->container->get('database')->inTransaction());
  }

  /**
   * Failed required evidence rolls back all three durable records.
   */
  public function testInstructionEvidenceRollback(): void {
    $writer = $this->writer();
    $draft = $writer->prepare(11, 21, '12', 'USD', 3);
    $this->auditFails = TRUE;
    try {
      $writer->issue($draft, 3, 'request-1');
      $this->fail('Required evidence failure must abort issuance.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Required instruction evidence unavailable.', $error->getMessage());
    }
    $this->assertCounts(0);
    $this->auditFails = FALSE;
    $writer->issue($draft, 3, 'request-1');
    $this->assertCounts(1);
  }

  /**
   * A deferred COMMIT failure must not return an instruction receipt.
   */
  public function testInstructionDeferredCommitFailure(): void {
    $db = $this->container->get('database');
    $db->query('CREATE TABLE {instruction_parent} (id integer PRIMARY KEY)');
    $db->query('ALTER TABLE {instruction_evidence} ADD CONSTRAINT deferred_instruction FOREIGN KEY (profile_id) REFERENCES {instruction_parent} (id) DEFERRABLE INITIALLY DEFERRED');
    $writer = $this->writer();
    $draft = $writer->prepare(11, 21, '12', 'USD', 3);
    try {
      $writer->issue($draft, 3, 'request-1');
      $this->fail('Deferred failure must be reported.');
    }
    catch (\PDOException | IntegrityConstraintViolationException $error) {
      $this->assertStringContainsString('deferred_instruction', $error->getMessage());
    }
    finally {
      $db->query('ALTER TABLE {instruction_evidence} DROP CONSTRAINT deferred_instruction');
    }
    $this->assertCounts(0);
    $writer->issue($draft, 3, 'request-1');
    $this->assertCounts(1);
  }

  /**
   * Issuance stays inside a caller transaction and rolls back with it.
   */
  public function testInstructionCallerRollback(): void {
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    $writer = $this->writer();
    $draft = $writer->prepare(11, 21, '12', 'USD', 3);
    $writer->issue($draft, 3, 'request-1');
    $this->assertCounts(1);
    IntakeTransaction::rollBack($db, $transaction);
    $this->assertCounts(0);
    $writer->issue($draft, 3, 'request-1');
    $this->assertCounts(1);
  }

  /**
   * A second connection cannot acquire a command while its writer owns it.
   */
  public function testInstructionIndependentWriter(): void {
    $db = $this->container->get('database');
    Database::addConnectionInfo('instruction_competitor', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'instruction_competitor');
    $other->query("SET lock_timeout = '100ms'");
    $transaction = $db->startTransaction();
    try {
      $writer = $this->writer();
      $writer->issue($writer->prepare(11, 21, '12', 'USD', 3), 3, 'request-1');
      try {
        $other->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [':key' => 'synthetic.instruction:' . hash('sha256', '7:request-1')]);
        $this->fail('A competing command writer must be excluded.');
      }
      catch (\Exception $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      IntakeTransaction::commit($transaction);
    }
    finally {
      Database::closeConnection('default', 'instruction_competitor');
      Database::removeConnection('instruction_competitor');
    }
    $this->assertCounts(1);
  }

  /**
   * Preparation and authority never escape a deferred source failure.
   */
  public function testInstructionReadCommitFailures(): void {
    $db = $this->container->get('database');
    $writer = $this->writer();
    $receipt = $writer->issue($writer->prepare(11, 21, '12', 'USD', 3), 3, 'request-1');
    $db->query('CREATE TABLE {source_parent} (id integer PRIMARY KEY)');
    $db->query('CREATE TABLE {source_probe} (id integer REFERENCES {source_parent} (id) DEFERRABLE INITIALLY DEFERRED)');
    $this->sourceCommitFails = TRUE;
    try {
      $writer->prepare(11, 21, '12', 'USD', 3);
      $this->fail('Preparation must surface failed source commit.');
    }
    catch (\PDOException | IntegrityConstraintViolationException) {
      $this->assertFalse($db->inTransaction());
    }
    $this->assertSame('unavailable', $this->authority($receipt)['decision']);
    $this->assertFalse($db->inTransaction());
    $this->sourceCommitFails = FALSE;
    $this->assertSame('allow', $this->authority($receipt)['decision']);
    $this->assertCounts(1);
    $db->schema()->dropTable('source_probe');
  }

  /**
   * Binds synthetic current policy to production storage operations.
   */
  private function writer(): BillingInstructions {
    return new BillingInstructions($this->container->get('database'), 'instructions', 'dispatch', 'synthetic.instruction:',
      function (): void {
        if (!$this->allowed) {
          throw new AccessDeniedHttpException();
        }
      },
      fn(): array => [
        'enabled' => TRUE,
        'merchant_id' => 'merchant',
        'source_id' => '44444444-4444-4444-8444-444444444444',
        'environment' => $this->environment,
        'currency_scales' => ['USD' => 2],
      ],
      function (int $profile, int $opportunity, int $review, bool $operator): array {
        $this->assertSame([11, 21, 3], [$profile, $opportunity, $review]);
        if ($this->outage) {
          throw new \RuntimeException('Source outage.');
        }
        if (!$this->current) {
          throw new \LogicException('Source authority revoked.');
        }
        if ($this->sourceCommitFails) {
          $this->container->get('database')->insert('source_probe')->fields(['id' => 99])->execute();
        }
        return $this->facts;
      },
      static fn(): int => 7,
      fn(): string => $this->container->get('uuid')->generate(),
      static fn(): string => 'synthetic-confirmation-secret-for-tests-only',
      function (int $profile): void {
        $this->container->get('database')->insert('instruction_evidence')->fields(['profile_id' => $profile])->execute();
        if ($this->auditFails) {
          throw new \RuntimeException('Required instruction evidence unavailable.');
        }
      },
    );
  }

  /**
   * Uses the currently enrolled synthetic engine identity.
   */
  private function authority(array $receipt): array {
    return $this->writer()->authority($receipt['instruction']['instructionId'], 1, $receipt['digest'], 'merchant', '44444444-4444-4444-8444-444444444444', 'test');
  }

  /**
   * Checks instruction, dispatch and required evidence together.
   */
  private function assertCounts(int $expected): void {
    foreach (['instructions', 'dispatch', 'instruction_evidence'] as $table) {
      $this->assertSame($expected, (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField());
    }
  }

  /**
   * Builds unsigned attacks or explicitly authenticated expired test fixtures.
   */
  private function retoken(array $draft, bool $authenticated = FALSE): array {
    unset($draft['token']);
    $sort = static function (mixed $value) use (&$sort): mixed {
      if (is_array($value)) {
        if (!array_is_list($value)) {
          ksort($value, SORT_STRING);
        }
        return array_map($sort, $value);
      }
      return $value;
    };
    $json = json_encode($sort($draft), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $draft['token'] = $authenticated
      ? hash_hmac('sha256', 'agency.billing.confirmation.v1:' . $json, 'synthetic-confirmation-secret-for-tests-only')
      : hash('sha256', $json);
    return $draft;
  }

}
