<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_engagement\ClientAccess\DispatchJournal;
use Drupal\agency_engagement\ClientAccess\NotificationJournal;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Dispatch fences, unknown delivery, immutable callbacks and evidence rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientDispatchJournalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Synthetic installed storage.
   */
  private array $tables = [];

  /**
   * Callback fault and current actor/time.
   */
  private string $fault = '';
  /**
   * Current executor identity.
   */
  private int $actor = 7;

  /**
   * Current wall-clock time.
   */
  private int $now = 1800000000;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $id = ['type' => 'varchar', 'length' => 128, 'not null' => TRUE];
    $int = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $text = ['type' => 'text', 'not null' => TRUE];
    $schemas = [
      'request' => [
        'id' => $id,
        'state' => $id,
        'revision' => $int,
        'uid' => $int,
        'profile_id' => $int,
        'payload' => $text,
      ],
      'grant' => [
        'id' => $id,
        'request_id' => $id,
        'state' => $id,
        'uid' => $int,
        'profile_id' => $int,
        'simulation' => $int,
      ],
      'operation' => ['id' => $id, 'state' => $id, 'fence' => $int, 'lease_until' => $int, 'executor' => $int],
      'identity' => [
        'id' => $id,
        'uid' => $int,
        'issuer' => $id,
        'subject' => $id,
        'verified' => $int,
        'simulation' => $int,
      ],
      'generation' => ['id' => $id, 'request_id' => $id, 'state' => $id, 'number' => $int, 'expires' => $int],
      'notification' => ['id' => $id, 'generation_id' => $id, 'state' => $id, 'provider_ref' => $id],
      'outbox' => ['id' => $id, 'request_id' => $id, 'kind' => $id, 'state' => $id, 'payload' => $text],
      'audit' => ['id' => $id, 'operation' => $id, 'request_id' => $id],
    ];
    foreach ($schemas as $name => $fields) {
      $this->tables[$name] = 'dispatch_fixture_' . $name;
      $this->container->get('database')->schema()->createTable($this->tables[$name], [
        'fields' => $fields,
        'primary key' => ['id'],
      ]);
    }
    $this->insert('request', [
      'id' => 'request',
      'state' => 'approved',
      'revision' => 3,
      'uid' => 7,
      'profile_id' => 8,
      'payload' => '{}',
    ]);
    $this->insert('grant', [
      'id' => 'request',
      'request_id' => 'request',
      'state' => 'pending',
      'uid' => 7,
      'profile_id' => 8,
    ]);
    $this->insert('operation', ['id' => 'request', 'state' => 'queued']);
    $this->insert('outbox', [
      'id' => 'prepare',
      'request_id' => 'request',
      'kind' => 'prepare',
      'state' => 'queued',
      'payload' => '{}',
    ]);
  }

  /**
   * Unknown effects cannot replay; old fences cannot finish a different worker.
   */
  public function testDispatchAndReplayFences(): void {
    $journal = $this->journal();
    $attempt = $journal->begin('request');
    $this->assertSame(1, $attempt['fence']);
    $this->refused(fn() => $journal->begin('request'));
    $identity = ['issuer' => 'https://identity.example.invalid', 'subject' => 'subject'];
    $this->refused(fn() => $journal->complete('request', 2, $identity, fn($id) => 'mail-' . $id));
    $delivery = $journal->complete('request', 1, $identity, fn($id) => 'mail-' . $id);
    $this->assertSame('unknown', $this->row('notification', $delivery['generation'])['state']);
    $this->assertSame('pending', $this->row('grant', 'request')['state']);
    $this->assertSame('notifying', $this->row('operation', 'request')['state']);
    $this->assertSame(3, $delivery['attempt']['revision']);
    $this->refused(fn() => $journal->complete('request', 1, $identity, fn($id) => 'mail-' . $id));
    $this->refused(fn() => $journal->resend('request', 3, fn($id) => 'mail-' . $id));
    $this->update('notification', $delivery['generation'], ['state' => 'accepted']);
    $next = $journal->resend('request', 3, fn($id) => 'mail-' . $id);
    $this->assertSame('superseded', $this->row('generation', $delivery['generation'])['state']);
    $this->assertSame(2, (int) $this->row('generation', $next['generation'])['number']);
  }

  /**
   * An expired preparation can recover explicitly without replaying the worker.
   */
  public function testExpiredPreparationRecovery(): void {
    $journal = $this->journal();
    $journal->begin('request');
    $this->refused(fn() => $journal->begin('request', 3));
    $this->now += 61;
    $this->refused(fn() => $journal->begin('request'));
    $this->refused(fn() => $journal->begin('request', 2));
    $recovery = $journal->begin('request', 3);
    $this->assertSame(2, $recovery['fence']);
    $this->assertSame('in_progress', $this->row('operation', 'request')['state']);
    $this->refused(fn() => $journal->fail('request', 1, 'unknown'));
    $operations = $this->container->get('database')->select($this->tables['audit'], 'a')->fields('a', ['operation'])->execute()->fetchCol();
    $this->assertContains('provisioning.unknown', $operations);
    $this->assertContains('provisioning.recovery_started', $operations);
    $this->assertSame(0, $this->countRows('generation'));
  }

  /**
   * Callback changes or missing evidence leave no lease or invitation behind.
   */
  public function testCallbackDriftAndEvidenceRollback(): void {
    foreach (['evidence', 'actor', 'request'] as $fault) {
      $this->fault = $fault;
      $this->refused(fn() => $this->journal()->begin('request'));
      $this->assertSame('queued', $this->row('operation', 'request')['state']);
      $this->assertSame(3, (int) $this->row('request', 'request')['revision']);
      $this->assertSame(0, $this->countRows('audit'));
      $this->actor = 7;
    }
    $this->fault = '';
    $this->journal()->begin('request');
    $this->fault = 'evidence';
    $this->refused(fn() => $this->journal()->complete('request', 1, [
      'issuer' => 'issuer',
      'subject' => 'subject',
    ], fn($id) => $id));
    $this->assertSame(0, $this->countRows('identity'));
    $this->assertSame(0, $this->countRows('generation'));
    $this->assertSame('in_progress', $this->row('operation', 'request')['state']);
  }

  /**
   * Existing identity, mode and elapsed worker authority are immutable.
   */
  public function testIdentityModeAndExpiryRefusals(): void {
    $this->update('request', 'request', ['payload' => 'null']);
    $this->refused(fn() => $this->journal()->begin('request'));
    $this->update('request', 'request', ['payload' => '{}']);
    $this->update('grant', 'request', ['simulation' => 1]);
    $this->refused(fn() => $this->journal()->begin('request'));
    $this->update('grant', 'request', ['simulation' => 0]);
    $this->journal()->begin('request');
    $this->insert('identity', ['id' => 'identity', 'uid' => 7, 'issuer' => 'issuer', 'subject' => 'original']);
    $this->refused(fn() => $this->journal()->complete('request', 1, [
      'issuer' => 'issuer',
      'subject' => 'other',
    ], fn($id) => $id));
    $this->now += 61;
    $this->refused(fn() => $this->journal()->fail('request', 1, 'unknown'));
    $this->assertSame('in_progress', $this->row('operation', 'request')['state']);
  }

  /**
   * Mutable adapter arguments cannot select an invitation identifier.
   */
  public function testReferenceCallbackCannotReplaceGeneration(): void {
    $journal = $this->journal();
    $journal->begin('request');
    $delivery = $journal->complete('request', 1, [
      'issuer' => 'issuer',
      'subject' => 'subject',
    ], static function (string &$id): string {
      $id = 'substituted';
      return 'reference';
    });
    $this->assertNotSame('substituted', $delivery['generation']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $delivery['generation']);
    $this->assertSame('reference', $this->row('notification', $delivery['generation'])['provider_ref']);
  }

  /**
   * No phase can escape an enclosing transaction to perform later effects.
   */
  public function testOuterTransactionRefused(): void {
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    $this->refused(fn() => $this->journal()->begin('request'));
    $this->assertSame('queued', $this->row('operation', 'request')['state']);
    $transaction->rollBack();
  }

  /**
   * Supplies read-only policy and transactional evidence callbacks.
   */
  private function journal(): DispatchJournal {
    $db = $this->container->get('database');
    $evidence = function (string $operation, string $id): void {
      $this->insert('audit', ['id' => uniqid(), 'operation' => $operation, 'request_id' => $id]);
      if ($this->fault === 'evidence') {
        throw new \RuntimeException('Evidence unavailable.');
      }
      if ($this->fault === 'actor') {
        $this->actor = 9;
      }
      if ($this->fault === 'request') {
        $this->update('request', 'request', ['revision' => 4]);
      }
    };
    $notifications = new NotificationJournal($db, array_intersect_key($this->tables, array_flip([
      'request',
      'grant',
      'generation',
      'notification',
      'operation',
      'outbox',
    ])), fn() => $this->actor, $evidence, fn() => $this->now);
    return new DispatchJournal($db, array_diff_key($this->tables, [
      'audit' => 1,
      'outbox' => 1,
    ]), FALSE, static function (array &$request): void {
      $request['uid'] = 99;
    }, fn() => $this->actor, $evidence, fn() => $this->now, $notifications);
  }

  /**
   * Catches actual refusals, never PHPUnit's own assertion failure.
   */
  private function refused(\Closure $operation): void {
    try {
      $operation();
    }
    catch (\LogicException | \RuntimeException $error) {
      $this->assertNotSame('', $error->getMessage());
      return;
    }
    $this->fail('Invalid dispatch was accepted.');
  }

  /**
   * Reads synthetic stored state.
   */
  private function row(string $table, string $id): array {
    return $this->container->get('database')->select($this->tables[$table], 'r')->fields('r')->condition('id', $id)->execute()->fetchAssoc();
  }

  /**
   * Counts transactional fixture records.
   */
  private function countRows(string $table): int {
    return (int) $this->container->get('database')->select($this->tables[$table], 'r')->countQuery()->execute()->fetchField();
  }

  /**
   * Seeds a fixture.
   */
  private function insert(string $table, array $fields): void {
    $this->container->get('database')->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Applies an adversarial stored change.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->container->get('database')->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

}
