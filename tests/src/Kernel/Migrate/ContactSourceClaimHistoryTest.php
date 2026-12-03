<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\ContactPreflight;
use Drupal\agency_commercial_contacts\ContactRestorationGuardInterface;
use Drupal\agency_commercial_contacts\ContactRootRestorer;
use Drupal\agency_commercial_contacts\SourceClaimGuardInterface;
use Drupal\agency_commercial_contacts\SourceClaimHistory;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\Core\Database\TransactionOutOfOrderException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Preserves pending/bound claims, exact text and transactional custody.
 *
 * Failure cases: default access, collation aliases, missing or replaced roots,
 * changed retries, callback mutation, evidence outage and retained data.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ContactSourceClaimHistoryTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'telephone_validation', 'address',
  ];

  /**
   * Real native roots and all source claims survive copy and rollback together.
   */
  public function testSourceClaims(): void {
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', ['agency_contact_source_claim']);
    $database = $this->container->get('database');
    $database->schema()->createTable('agency_claim_test_evidence', [
      'fields' => ['count' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/contact-source-history.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $scope = [
      'host' => $fixture['source']['host'],
      'tenant' => $fixture['source']['tenant'],
      'tenant_uuid' => '90000000-0000-4000-8000-000000000001',
    ];
    $projection = ContactPreflight::preflight($fixture['source'], $fixture['crosswalk'], [
      'person' => ['ids' => [], 'uuids' => [], 'revision_ids' => []],
      'organization' => ['ids' => [], 'uuids' => [], 'revision_ids' => []],
    ]);
    $restorer = new ContactRootRestorer($database, $this->container->get('entity_type.manager'), new class() implements ContactRestorationGuardInterface {

      /**
       * {@inheritdoc}
       */
      public function assertRestoring(array $root, string $tenantUuid): void {}

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $root, string $tenantUuid): void {}

    });
    $guard = new class($database, $scope) implements SourceClaimGuardInterface {

      /**
       * Simulated required evidence outage.
       */
      public bool $fail = FALSE;

      /**
       * Live custody needs a separately enabled trusted guard.
       */
      public bool $live = FALSE;

      /**
       * Mutation by a policy or evidence adapter.
       */
      public ?\Closure $onAssert = NULL;

      /**
       * Mutation by an evidence adapter.
       */
      public ?\Closure $onEvidence = NULL;

      public function __construct(private readonly Connection $database, private readonly array $scope) {}

      /**
       * {@inheritdoc}
       */
      public function assertAccess(array $scope, string $operation, ?array $claims): void {
        if ($scope !== $this->scope) {
          throw new \LogicException('synthetic_scope_denied');
        }
        if (in_array($operation, ['append', 'read_contact'], TRUE) && !$this->live) {
          throw new \LogicException('synthetic_live_denied');
        }
        ($this->onAssert ?? static fn () => NULL)();
      }

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $scope, int $inserted): void {
        $this->database->insert('agency_claim_test_evidence')->fields(['count' => $inserted])->execute();
        ($this->onEvidence ?? static fn () => NULL)();
        if ($this->fail) {
          throw new \RuntimeException('synthetic_evidence_failed');
        }
      }

    };
    $store = new SourceClaimHistory($database, $guard);
    $claims = $fixture['source']['claims'];
    foreach (['IMPORT:event-001', 'import:event-001 ', 'import:évent-003'] as $key) {
      $claims[] = ['source_uuid' => $key, 'contact_id' => 0, 'claims' => " { \"value\": \"é\" }\n ", 'created' => 0];
    }
    $default = $this->container->get('agency_commercial_contacts.source_claim_history');
    $this->refused(fn () => $default->read($scope), 'contact_claims_unqualified');
    $this->refused(fn () => $store->restore($scope, $claims), 'contact_claims_transaction_required');
    $transaction = $database->startTransaction();
    $this->refused(fn () => $store->restore($scope, $claims), 'contact_claims_root_invalid');
    foreach ($projection->records() as $root) {
      $restorer->restore($root, $scope['tenant_uuid']);
      if ($root['kind'] === 'organization') {
        $claims[] = [
          'source_uuid' => 'organization:event',
          'contact_id' => $root['id'],
          'claims' => '{}',
          'created' => 101,
        ];
      }
    }
    $guard->fail = TRUE;
    $this->refused(fn () => $store->restore($scope, $claims), 'synthetic_evidence_failed');
    $this->assertClaims($store, $scope, []);
    $this->assertSame(0, (int) $database->select('agency_claim_test_evidence')->countQuery()->execute()->fetchField());
    $guard->fail = FALSE;
    $guard->onEvidence = fn () => $database->update('agency_contact_source_claim')
      ->fields(['claims' => 'changed'])->execute();
    $this->refused(fn () => $store->restore($scope, $claims), 'contact_claims_changed');
    $guard->onEvidence = NULL;
    $this->assertClaims($store, $scope, []);
    $this->assertSame(count($claims), $store->restore($scope, $claims));
    $this->assertClaims($store, $scope, $claims);
    $this->assertSame(0, $store->restore($scope, $claims));
    $this->assertSame(1, (int) $database->select('agency_claim_test_evidence')->countQuery()->execute()->fetchField());
    $live = [
      'source_uuid' => 'native:event-001',
      'contact_id' => $claims[0]['contact_id'],
      'claims' => " { \"native\": true }\n",
      'created' => 202,
    ];
    $this->refused(fn () => $default->append($scope, $live), 'contact_claims_unqualified');
    $this->refused(fn () => $store->append($scope, $live), 'synthetic_live_denied');
    $this->refused(fn () => $store->readContact($scope, 0), 'synthetic_live_denied');
    $guard->live = TRUE;
    $this->assertSame(1, $store->append($scope, $live));
    $this->assertSame(0, $store->append($scope, $live));
    $this->assertSame(0, $store->append($scope, array_replace($live, ['created' => 999])));
    $this->assertClaims($store, $scope, [...$claims, $live]);
    $selected = $store->readContact($scope, $live['contact_id']);
    $this->assertSame($live, $selected[0]);
    $this->assertNotEmpty($store->readContact($scope, 0));
    $this->refused(fn () => $store->append($scope, array_replace($live, ['claims' => '{}'])), 'contact_claims_conflict');
    $claims[] = $live;
    $guard->fail = TRUE;
    $this->refused(fn () => $store->append($scope, array_replace($live, ['source_uuid' => 'native:failed'])), 'synthetic_evidence_failed');
    $guard->fail = FALSE;
    $this->assertClaims($store, $scope, $claims);
    $guard->onEvidence = fn () => $database->update('agency_contact_source_claim')->fields(['claims' => 'changed'])->execute();
    $this->refused(fn () => $store->append($scope, array_replace($live, ['source_uuid' => 'native:mutated'])), 'contact_claims_changed');
    $guard->onEvidence = NULL;
    $this->assertClaims($store, $scope, $claims);

    $retained = NULL;
    $guard->onEvidence = static function () use ($database, &$retained): void {
      $retained = $database->startTransaction('retained_evidence_child');
    };
    $this->refused(fn () => $store->append($scope, array_replace($live, ['source_uuid' => 'native:retained-child'])), 'contact_claims_transaction_lost');
    $guard->onEvidence = NULL;
    try {
      TransactionScope::commit($retained);
    }
    catch (TransactionOutOfOrderException) {
      // Newer core refuses explicit release of the already rolled-back child.
    }
    $this->assertClaims($store, $scope, $claims);

    $changed = $claims;
    $changed[0]['claims'] .= ' ';
    $this->refused(fn () => $store->restore($scope, $changed), 'contact_claims_conflict');
    $this->refused(fn () => $store->restore($scope, []), 'contact_claims_conflict');
    $this->refused(fn () => $store->read(array_replace($scope, ['tenant' => 'other'])), 'synthetic_scope_denied');
    $this->assertClaims($store, $scope, $claims);
    $calls = 0;
    $guard->onAssert = function () use (&$calls, $database): void {
      if (++$calls === 2) {
        $database->update('agency_contact_source_claim')->fields(['claims' => 'callback drift'])->execute();
      }
    };
    $this->refused(fn () => $store->read($scope), 'contact_claims_changed');
    $guard->onAssert = NULL;
    $this->assertClaims($store, $scope, $claims);
    $tamper = $database->startTransaction();
    $database->update('agency_commercial_contact')->fields(['uuid' => '90000000-0000-4000-8000-000000000099'])
      ->condition('id', 21)->execute();
    $this->refused(fn () => $store->read($scope), 'contact_claims_root_changed');
    TransactionScope::rollBack($database, $tamper);
    $this->assertClaims($store, $scope, $claims);
    $tamper = $database->startTransaction();
    $database->update('agency_commercial_contact')->fields(['tenant_uuid' => '90000000-0000-4000-8000-000000000099'])
      ->condition('id', 21)->execute();
    $this->refused(fn () => $store->read($scope), 'contact_claims_root_invalid');
    TransactionScope::rollBack($database, $tamper);
    $this->assertClaims($store, $scope, $claims);
    TransactionScope::rollBack($database, $transaction);
    $this->assertClaims($store, $scope, []);
    $this->assertSame(0, (int) $database->select('agency_claim_test_evidence')->countQuery()->execute()->fetchField());
  }

  /**
   * Upgrade creates custody and pending-only rows prevent routine removal.
   */
  public function testUpgradeAndRetention(): void {
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', ['agency_organization_commerce']);
    $this->container->get('module_handler')->loadInclude('agency_commercial_contacts', 'install');
    agency_commercial_contacts_update_10001();
    agency_commercial_contacts_update_10001();
    $database = $this->container->get('database');
    $this->assertTrue($database->schema()->tableExists('agency_contact_source_claim'));
    $this->assertCanUninstall();
    $database->insert('agency_contact_source_claim')->fields([
      'claim_key' => str_repeat('a', 64),
      'scope_hash' => str_repeat('b', 64),
      'position' => 0,
      'source_uuid' => 'pending',
      'contact_id' => 0,
      'claims' => '{}',
      'created' => 0,
      'root_kind' => '',
      'root_uuid' => '',
    ])->execute();
    $reasons = $this->container->get('module_installer')->validateUninstall(['agency_commercial_contacts']);
    $this->assertNotEmpty($reasons['agency_commercial_contacts']);
    $this->assertSame(1, (int) $database->select('agency_contact_source_claim')->countQuery()->execute()->fetchField());
  }

  /**
   * A policy callback cannot end the SQL transaction and expose a result.
   */
  public function testLostTransaction(): void {
    $database = $this->container->get('database');
    $guard = new class($database) implements SourceClaimGuardInterface {

      public function __construct(private readonly Connection $database) {}

      /**
       * {@inheritdoc}
       */
      public function assertAccess(array $scope, string $operation, ?array $claims): void {
        $this->database->getClientConnection()->rollBack();
      }

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $scope, int $inserted): void {}

    };
    $store = new SourceClaimHistory($database, $guard);
    $this->refused(fn () => $store->read([
      'host' => 'test-host',
      'tenant' => 'test-tenant',
      'tenant_uuid' => '90000000-0000-4000-8000-000000000001',
    ]), 'contact_claims_transaction_lost');
    $this->assertFalse($database->inTransaction());
  }

  /**
   * Reusing a transaction name cannot move a claim into a replacement commit.
   */
  public function testReplacedTransaction(): void {
    $this->installSchema('agency_commercial_contacts', ['agency_contact_source_claim']);
    $database = $this->container->get('database');
    $original = $database->startTransaction('caller');
    $replacement = NULL;
    $replacementRoot = NULL;
    $replace = static function () use ($database, &$replacement, &$replacementRoot): void {
      if ($replacement !== NULL) {
        return;
      }
      $manager = $database->transactionManager();
      if (!$manager instanceof TransactionManagerBase) {
        throw new \LogicException('Unsupported transaction manager.');
      }
      $stack = TransactionBoundary::stack($manager);
      $name = end($stack)->name;
      foreach (array_reverse($stack, preserve_keys: TRUE) as $id => $item) {
        $manager->rollback($item->name, $id);
      }
      $replacementRoot = $database->startTransaction('replacement_root');
      $replacement = $database->startTransaction($name);
    };
    $guard = new class($replace) implements SourceClaimGuardInterface {

      public function __construct(private readonly \Closure $replace) {}

      /**
       * {@inheritdoc}
       */
      public function assertAccess(array $scope, string $operation, ?array $claims): void {
        ($this->replace)();
      }

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $scope, int $inserted): void {}

    };
    $store = new SourceClaimHistory($database, $guard);
    try {
      $store->append([
        'host' => 'test-host',
        'tenant' => 'test-tenant',
        'tenant_uuid' => '90000000-0000-4000-8000-000000000001',
      ], [
        'source_uuid' => 'replacement:claim',
        'contact_id' => 0,
        'claims' => '{}',
        'created' => 100,
      ]);
      $this->fail('Replacing the transaction must refuse.');
    }
    catch (\LogicException) {
      // The retained wrapper is allowed to commit; it must contain no claim.
    }
    TransactionScope::commit($replacement);
    TransactionScope::commit($replacementRoot);
    TransactionScope::commit($original);
    $this->assertSame(0, (int) $database->select('agency_contact_source_claim')->countQuery()->execute()->fetchField());
  }

  /**
   * Reads anew after mutations without narrowing an earlier result.
   */
  private function assertClaims(SourceClaimHistory $store, array $scope, array $expected): void {
    $this->assertSame($expected, $store->read($scope));
  }

  /**
   * Checks removal before retained records change the validator result.
   */
  private function assertCanUninstall(): void {
    $this->assertSame([], $this->container->get('module_installer')->validateUninstall(['agency_commercial_contacts']));
  }

  /**
   * Asserts a typed refusal without swallowing the assertion's own exception.
   */
  private function refused(\Closure $operation, string $reason): void {
    try {
      $operation();
    }
    catch (\LogicException | \RuntimeException $error) {
      $this->assertSame($reason, $error->getMessage());
      return;
    }
    $this->fail('Expected refusal: ' . $reason);
  }

}
