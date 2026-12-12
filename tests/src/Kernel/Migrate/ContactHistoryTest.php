<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\ContactPreflight;
use Drupal\agency_commercial_contacts\CommerceHistoryGuardInterface;
use Drupal\agency_commercial_contacts\ContactHistory;
use Drupal\agency_commercial_contacts\ContactLineageManifest;
use Drupal\agency_commercial_contacts\ContactProjectionGuardInterface;
use Drupal\agency_commercial_contacts\ContactRestorationGuardInterface;
use Drupal\agency_commercial_contacts\ContactRootProjection;
use Drupal\agency_commercial_contacts\ContactRootRestorer;
use Drupal\agency_commercial_contacts\OrganizationCommerceHistory;
use Drupal\agency_commercial_contacts\SourceClaimGuardInterface;
use Drupal\agency_commercial_contacts\SourceClaimHistory;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Population contact copy fences roots, commerce and claims together.
 *
 * Failure cases: missing outer transaction, partial root or claim occupancy,
 * evidence outage, retained child scopes, callback mutation, scope mismatch,
 * claim drift and lineage drift.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ContactHistoryTest extends MigrateKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone',
    'telephone_validation', 'address',
  ];

  /**
   * Complete populations restore, retry and refuse together.
   */
  public function testPopulationCopy(): void {
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', [
      'agency_organization_commerce',
      'agency_contact_source_claim',
    ]);
    $fixture = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/contact-source-history.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $projection = ContactPreflight::preflight($fixture['source'], $fixture['crosswalk'], [
      'person' => ['ids' => [], 'uuids' => [], 'revision_ids' => []],
      'organization' => ['ids' => [], 'uuids' => [], 'revision_ids' => []],
    ]);
    $database = $this->container->get('database');
    $manager = $this->container->get('entity_type.manager');
    $this->assertInstanceOf(Connection::class, $database);
    $tenant = '90000000-0000-4000-8000-000000000001';
    $scope = [
      'host' => $fixture['source']['host'],
      'tenant' => $fixture['source']['tenant'],
      'tenant_uuid' => $tenant,
    ];
    $database->schema()->createTable('contact_history_evidence', [
      'fields' => ['rows' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $rootGuard = new class() implements ContactRestorationGuardInterface, ContactProjectionGuardInterface {

      /**
       * {@inheritdoc}
       */
      public function assertRestoring(array $root, string $tenantUuid): void {}

      /**
       * {@inheritdoc}
       */
      public function assertReading(array $mapping, string $tenantUuid): void {}

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $root, string $tenantUuid): void {}

    };
    $commerceGuard = new class() implements CommerceHistoryGuardInterface {

      /**
       * {@inheritdoc}
       */
      public function assertRoot(string $uuid, int $revisionId, string $operation): void {}

      /**
       * {@inheritdoc}
       */
      public function assertCommerce(string $uuid, int $revisionId, string $operation): void {}

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(string $uuid, int $revisionId): void {}

    };
    $claimGuard = new class() implements SourceClaimGuardInterface {

      /**
       * {@inheritdoc}
       */
      public function assertAccess(array $scope, string $operation, ?array $claims): void {}

      /**
       * {@inheritdoc}
       */
      public function recordEvidence(array $scope, int $inserted): void {}

    };
    $restorer = new ContactRootRestorer($database, $manager, $rootGuard);
    $commerce = new OrganizationCommerceHistory($database, $commerceGuard);
    $reader = new ContactRootProjection($database, $manager, $rootGuard, $commerce);
    $claims = new SourceClaimHistory($database, $claimGuard);
    $fault = new class() {

      /**
       * Selects the next population evidence failure.
       */
      public string $mode = 'evidence';

      /**
       * Retained callback transaction wrappers.
       *
       * @var list<\Drupal\Core\Database\Transaction>
       */
      public array $children = [];

    };
    $history = new ContactHistory(
      $database,
      $restorer,
      $commerce,
      $reader,
      $claims,
      function ($candidate, array $candidateScope) use ($projection, $scope): void {
        $this->assertSame($projection->inverse(), $candidate->inverse());
        $this->assertSame($scope, $candidateScope);
      },
      static function () use ($database, $fault): void {
        $database->insert('contact_history_evidence')->fields(['rows' => 1])->execute();
        if ($fault->mode === 'evidence') {
          throw new \RuntimeException('synthetic_contact_history_evidence_failed');
        }
        if ($fault->mode === 'child') {
          $fault->children[] = $database->startTransaction('synthetic_contact_history_child');
        }
        if ($fault->mode === 'tamper') {
          $database->update('agency_commercial_contact')->fields(['label' => 'Changed by callback'])
            ->condition('id', 21)->execute();
          $database->update('agency_commercial_contact_revision')->fields(['label' => 'Changed by callback'])
            ->condition('id', 21)->execute();
        }
      },
    );

    $this->refused(fn () => $history->restore($projection, $scope), 'contact_history_transaction_required');

    $outer = $database->startTransaction();
    $this->assertInstanceOf(TransactionManagerBase::class, $database->transactionManager());

    $partial = $database->startTransaction();
    $first = $projection->records();
    $person = reset($first);
    $this->assertTrue($restorer->restore($person, $tenant));
    $this->refused(fn () => $history->restore($projection, $scope), 'contact_history_conflict');
    TransactionScope::rollBack($database, $partial);
    unset($partial);
    $this->assertPopulationEmpty($database);

    $rootsOnly = $database->startTransaction();
    foreach ($projection->records() as $root) {
      $this->assertTrue($restorer->restore($root, $tenant));
      if ($root['kind'] === 'organization') {
        foreach ($root['commercial_extension'] as $revision) {
          $commerce->append($root['uuid'], $revision);
        }
      }
    }
    $this->refused(fn () => $history->restore($projection, $scope), 'contact_history_conflict');
    TransactionScope::rollBack($database, $rootsOnly);
    unset($rootsOnly);
    $this->assertPopulationEmpty($database);

    $faultModes = [
      'evidence' => 'synthetic_contact_history_evidence_failed',
      'child' => 'contact_history_transaction_changed',
      'tamper' => 'contact_history_changed',
    ];
    foreach ($faultModes as $mode => $reason) {
      $fault->mode = $mode;
      $fault->children = [];
      $this->refused(fn () => $history->restore($projection, $scope), $reason);
      $fault->children = [];
      $this->assertPopulationEmpty($database);
      $this->assertSame(0, (int) $database->select('contact_history_evidence')->countQuery()->execute()->fetchField());
    }

    $fault->mode = '';
    $this->refused(fn () => $history->restore($projection, array_replace($scope, ['tenant' => 'other'])), 'contact_history_scope_invalid');
    $stored = $history->restore($projection, $scope);
    $this->assertSame($projection->inverse(), $stored->inverse());
    $this->assertSame($fixture['source']['claims'], $stored->inverse()['claims']);
    $this->assertSame($projection->inverse(), $history->restore($projection, $scope)->inverse());
    $this->assertSame(1, (int) $database->select('contact_history_evidence')->countQuery()->execute()->fetchField());
    $this->assertGreaterThan(0, (int) $database->select('agency_organization_commerce')->countQuery()->execute()->fetchField());
    $this->assertSame(count($fixture['source']['claims']), (int) $database->select('agency_contact_source_claim')->countQuery()->execute()->fetchField());

    $reconciled = $history->reconcile($projection, $scope, static function (): void {});
    $this->assertSame($projection->inverse(), $reconciled->inverse());
    $manifests = $history->manifests($stored, $scope);
    $this->assertSame(array_keys($projection->records()), array_keys($manifests));
    foreach ($manifests as $uuid => $manifest) {
      $historyKey = $stored->records()[$uuid]['kind'] === 'person' ? 'revisions' : 'commercial_extension';
      foreach ($manifest['contact_projection']['mapping'][$historyKey] as $revisionMap) {
        $this->assertSame(['revision_id', 'default', 'langcode', 'fields'], array_keys($revisionMap));
        foreach ($revisionMap['fields'] as $items) {
          $this->assertSame([], $items, 'Population lineage retains structure without private field values.');
        }
      }
      $this->assertSame($stored->records()[$uuid], ContactLineageManifest::reconstruct($manifest, $scope, $reader));
    }

    $tamper = $database->startTransaction();
    $database->update('agency_commercial_contact')->fields(['label' => 'Injected drift'])->condition('id', 21)->execute();
    $database->update('agency_commercial_contact_revision')->fields(['label' => 'Injected drift'])->condition('id', 21)->execute();
    $this->refused(fn () => $history->restore($projection, $scope), 'contact_restoration_conflict');
    $this->refused(fn () => $history->reconcile($projection, $scope, static function (): void {}), 'contact_history_changed');
    TransactionScope::rollBack($database, $tamper);
    unset($tamper);

    $claimTamper = $database->startTransaction();
    $database->update('agency_contact_source_claim')->fields(['claims' => 'changed-claim-text'])->execute();
    $this->refused(fn () => $history->restore($projection, $scope), 'contact_claims_conflict');
    $this->refused(fn () => $history->reconcile($projection, $scope, static function (): void {}), 'contact_history_changed');
    TransactionScope::rollBack($database, $claimTamper);
    unset($claimTamper);
    $this->assertSame($projection->inverse(), $history->reconcile($projection, $scope, static function (): void {})->inverse());

    TransactionScope::rollBack($database, $outer);
    $this->assertPopulationEmpty($database);
    $this->assertSame(0, (int) $database->select('contact_history_evidence')->countQuery()->execute()->fetchField());
  }

  /**
   * Confirms no durable contact, commerce or claim rows remain.
   */
  private function assertPopulationEmpty(Connection $database): void {
    $this->assertSame(0, (int) $database->select('agency_commercial_contact')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $database->select('agency_organization')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $database->select('agency_organization_commerce')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $database->select('agency_contact_source_claim')->countQuery()->execute()->fetchField());
  }

  /**
   * Asserts the operation refuses with the expected closed reason.
   */
  private function refused(\Closure $operation, string $reason): void {
    try {
      $operation();
      $this->fail('Expected refusal for ' . $reason);
    }
    catch (\LogicException | \RuntimeException $error) {
      $this->assertSame($reason, $error->getMessage());
    }
  }

}
