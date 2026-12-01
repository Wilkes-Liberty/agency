<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_engagement\ClientAccess\AcceptanceJournal;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies acceptance denial, callback drift and atomicity on real SQL.
 *
 * Failure modes were recorded before implementation: wrong actor or mode,
 * replay, expiry, revocation, callback drift, evidence failure and rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientAcceptanceJournalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Explicit fixture mappings.
   */
  private array $tables = [];

  /**
   * Authenticated fixture principal.
   */
  private int $actor = 7;

  /**
   * Deterministic time for expiry and callback boundaries.
   */
  private int $now = 1800000000;

  /**
   * Adversarial callback effect, applied during evidence persistence.
   */
  private string $effect = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $id = ['type' => 'varchar', 'length' => 64, 'not null' => TRUE];
    $int = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $schemas = [
      'request' => ['id' => $id, 'state' => $id, 'revision' => $int, 'uid' => $int, 'profile_id' => $int],
      'grant' => [
        'id' => $id,
        'request_id' => $id,
        'state' => $id,
        'uid' => $int,
        'profile_id' => $int,
        'version' => $int,
        'simulation' => $int,
      ],
      'generation' => ['id' => $id, 'request_id' => $id, 'state' => $id, 'expires' => $int],
      'identity' => [
        'id' => $id,
        'uid' => $int,
        'issuer' => $id,
        'subject' => $id,
        'verified' => $int,
        'simulation' => $int,
      ],
      'audit' => ['id' => $id, 'operation' => $id, 'request_id' => $id],
    ];
    $database = $this->container->get('database');
    foreach ($schemas as $name => $fields) {
      $this->tables[$name] = 'acceptance_fixture_' . $name;
      $database->schema()->createTable($this->tables[$name], ['fields' => $fields, 'primary key' => ['id']]);
    }
    $this->insert('request', [
      'id' => 'request',
      'state' => 'approved',
      'revision' => 3,
      'uid' => 7,
      'profile_id' => 8,
    ]);
    $this->insert('grant', [
      'id' => 'request',
      'request_id' => 'request',
      'state' => 'pending',
      'uid' => 7,
      'profile_id' => 8,
      'version' => 2,
    ]);
    $this->insert('generation', [
      'id' => 'generation',
      'request_id' => 'request',
      'state' => 'active',
      'expires' => $this->now + 100,
    ]);
    $this->insert('identity', [
      'id' => 'identity',
      'uid' => 7,
      'issuer' => 'https://identity.example.invalid',
      'subject' => 'subject',
    ]);
  }

  /**
   * Wrong method, principal and mode cannot grant; exact replay cannot repeat.
   */
  public function testAcceptanceAndRefusals(): void {
    $this->refuses(fn() => $this->journal()->accept('generation', 'GET'));
    $this->actor = 9;
    $this->refuses(fn() => $this->journal()->accept('generation', 'POST'));
    $this->actor = 7;
    $this->refuses(fn() => $this->journal(TRUE)->accept('generation', 'POST'));
    $this->assertUnchanged();
    $this->journal()->accept('generation', 'POST');
    $this->assertSame('consumed', $this->row('generation', 'generation')['state']);
    $this->assertSame('active', $this->row('grant', 'request')['state']);
    $this->assertSame(3, (int) $this->row('grant', 'request')['version']);
    $this->assertSame(1, (int) $this->row('identity', 'identity')['verified']);
    $this->refuses(fn() => $this->journal()->accept('generation', 'POST'));
    $this->assertSame(2, $this->auditCount());
  }

  /**
   * Expired, revoked and misbound stored contexts are refused without writes.
   */
  public function testStoredContextRefusals(): void {
    $this->now += 100;
    $this->refuses(fn() => $this->journal()->accept('generation', 'POST'));
    $this->now -= 100;
    $cases = [
      ['grant', 'request', 'state', 'revoked', 'pending'],
      ['generation', 'generation', 'state', 'revoked', 'active'],
      ['grant', 'request', 'profile_id', 19, 8],
    ];
    foreach ($cases as [$table, $id, $field, $value, $restore]) {
      $this->change($table, $id, [$field => $value]);
      $this->refuses(fn() => $this->journal()->accept('generation', 'POST'));
      $this->change($table, $id, [$field => $restore]);
    }
    $this->assertUnchanged();
  }

  /**
   * Callback errors, authority drift, expiry and changed state roll back all.
   */
  public function testEvidenceBoundaryRollback(): void {
    foreach (['throw', 'actor', 'expire', 'state', 'identity'] as $effect) {
      $this->effect = $effect;
      $this->actor = 7;
      $this->now = 1800000000;
      $this->refuses(fn() => $this->journal()->accept('generation', 'POST'));
      $this->assertUnchanged();
    }
  }

  /**
   * Approval/context refusal inside the shared transaction cannot consume.
   */
  public function testApprovalRefusal(): void {
    $journal = $this->journal(validate: static function (): void {
      throw new \DomainException('Approval expired.');
    });
    $this->refuses(fn() => $journal->accept('generation', 'POST'));
    $this->assertUnchanged();
  }

  /**
   * Caller rollback stays provisional; unsafe snapshots never accept.
   */
  public function testCallerTransaction(): void {
    $database = $this->container->get('database');
    $transaction = $database->startTransaction();
    if ($database->driver() === 'mysql') {
      $this->refuses(fn() => $this->journal()->accept('generation', 'POST'));
      $this->assertTrue($database->inTransaction());
      TransactionScope::rollBack($database, $transaction);
    }
    else {
      $this->journal()->accept('generation', 'POST');
      $this->assertSame('active', $this->row('grant', 'request')['state']);
      TransactionScope::rollBack($database, $transaction);
      $this->assertUnchanged();
      $transaction = $database->startTransaction();
      $database->getClientConnection()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
      $this->refuses(fn() => $this->journal()->accept('generation', 'POST'));
      $this->assertTrue($database->inTransaction());
      TransactionScope::rollBack($database, $transaction);
    }
    $this->assertUnchanged();
  }

  /**
   * By-reference callbacks cannot substitute the immutable intended principal.
   */
  public function testPrincipalReferenceSubstitution(): void {
    $journal = new AcceptanceJournal($this->container->get('database'), array_diff_key($this->tables, ['audit' => TRUE]), FALSE,
      static function (array &$request): int {
        $request['uid'] = 9;
        return 9;
      }, static function (): void {}, static function (): void {}, fn(): int => $this->now);
    $this->refuses(fn() => $journal->accept('generation', 'POST'));
    $this->assertUnchanged();
  }

  /**
   * Policy callbacks cannot replace ownership and its comparison baseline.
   */
  public function testPolicyReferenceSubstitution(): void {
    $journal = $this->journal(validate: function (array &$request): void {
      $request['uid'] = 9;
      $this->change('request', 'request', ['uid' => 9]);
      $this->actor = 9;
    });
    $this->refuses(fn() => $journal->accept('generation', 'POST'));
    $this->assertUnchanged();
    $this->assertSame(7, (int) $this->row('request', 'request')['uid']);
  }

  /**
   * Supplies an authenticated principal and same-connection required evidence.
   */
  private function journal(bool $simulation = FALSE, ?\Closure $validate = NULL): AcceptanceJournal {
    return new AcceptanceJournal($this->container->get('database'), array_diff_key($this->tables, ['audit' => TRUE]), $simulation,
      fn(): int => $this->actor,
      $validate ?? static function (): void {},
      function (string $operation, string $id): void {
        $this->insert('audit', ['id' => bin2hex(random_bytes(16)), 'operation' => $operation, 'request_id' => $id]);
        match ($this->effect) {
          'throw' => throw new \RuntimeException('Evidence unavailable.'),
          'actor' => $this->actor = 9,
          'expire' => $this->now += 101,
          'state' => $this->change('grant', 'request', ['state' => 'revoked']),
          'identity' => $this->change('identity', 'identity', ['subject' => 'substituted']),
          default => NULL,
        };
      }, fn(): int => $this->now);
  }

  /**
   * Asserts that a refused attempt leaves every consequential row untouched.
   */
  private function assertUnchanged(): void {
    $this->assertSame('active', $this->row('generation', 'generation')['state']);
    $this->assertSame('pending', $this->row('grant', 'request')['state']);
    $this->assertSame(2, (int) $this->row('grant', 'request')['version']);
    $this->assertSame(0, (int) $this->row('identity', 'identity')['verified']);
    $this->assertSame('subject', $this->row('identity', 'identity')['subject']);
    $this->assertSame(0, $this->auditCount());
  }

  /**
   * Asserts an actual refusal, not a successful no-op.
   */
  private function refuses(\Closure $operation): void {
    try {
      $operation();
    }
    catch (\LogicException | \RuntimeException $error) {
      $this->assertNotSame('', $error->getMessage());
      return;
    }
    $this->fail('Acceptance must refuse.');
  }

  /**
   * Counts only persisted required evidence.
   */
  private function auditCount(): int {
    return (int) $this->container->get('database')->select($this->tables['audit'], 'a')->countQuery()->execute()->fetchField();
  }

  /**
   * Loads one fixture row.
   */
  private function row(string $table, string $id): array {
    return $this->container->get('database')->select($this->tables[$table], 'r')->fields('r')->condition('id', $id)->execute()->fetchAssoc();
  }

  /**
   * Inserts a synthetic record.
   */
  private function insert(string $table, array $row): void {
    $this->container->get('database')->insert($this->tables[$table])->fields($row)->execute();
  }

  /**
   * Changes a fixture at an adversarial boundary.
   */
  private function change(string $table, string $id, array $fields): void {
    $this->container->get('database')->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

}
