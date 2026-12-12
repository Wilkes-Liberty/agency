<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\ContactProjection;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;

/**
 * Copies one complete preflighted contact population with commerce and claims.
 *
 * Roots, private Organization commerce rows and scoped source claims must be
 * empty or an exact prior copy together. Partial occupancy across those stores
 * refuses before any write. Verified account maps, lineage persistence and
 * ordinary writers remain caller-owned. Possession of a projection or this
 * helper grants no migration authority.
 *
 * @internal
 */
final class ContactHistory {

  public function __construct(
    private readonly Connection $database,
    private readonly ContactRootRestorer $restorer,
    private readonly OrganizationCommerceHistory $commerce,
    private readonly ContactRootProjection $reader,
    private readonly SourceClaimHistory $claims,
    private readonly \Closure $assertCopy,
    private readonly \Closure $recordEvidence,
  ) {}

  /**
   * Restores the complete population inside the enclosing copier transaction.
   *
   * Exact retries write no population evidence. Required evidence and root,
   * commerce and claim writes share this nested savepoint; callback drift or a
   * lost transaction rolls the population back together.
   */
  public function restore(ContactProjection $projection, array $scope): ContactProjection {
    // Require an enclosing caller transaction before opening the savepoint.
    $this->boundary();
    $manager = $this->database->transactionManager();
    if (!$manager instanceof TransactionManagerBase) {
      throw new \LogicException('contact_history_transaction_required');
    }
    $transaction = $this->database->startTransaction('agency_contact_history_' . bin2hex(random_bytes(12)));
    // Capture after the owned savepoint so nested work is not a false drift.
    $boundary = $this->boundary();
    $scopeIds = array_keys(TransactionBoundary::stack($manager));
    try {
      // Refuse envelope/scope mismatch before the access guard sees the call.
      $this->assertScope($scope, $projection);
      $boundary();
      ($this->assertCopy)($projection, $scope);
      $boundary();
      $tenantUuid = $scope['tenant_uuid'];
      $envelope = $projection->inverse();
      $state = $this->populationState($projection, $scope, $tenantUuid);
      $boundary();
      ($this->assertCopy)($projection, $scope);
      $boundary();
      $wrote = FALSE;
      if ($state === 'empty') {
        foreach ($projection->records() as $root) {
          if ($this->restorer->restore($root, $tenantUuid)) {
            $wrote = TRUE;
          }
          $boundary();
          if ($root['kind'] === 'organization') {
            foreach ($root['commercial_extension'] as $revision) {
              $this->commerce->append($root['uuid'], $revision);
              $boundary();
            }
          }
        }
        if ($this->claims->restore($scope, $envelope['claims']) > 0) {
          $wrote = TRUE;
        }
        $boundary();
        if ($wrote) {
          ($this->recordEvidence)($projection, $scope);
          $boundary();
        }
      }
      else {
        foreach ($projection->records() as $root) {
          if ($this->restorer->restore($root, $tenantUuid)) {
            throw new \LogicException('contact_history_changed');
          }
          $boundary();
          if ($root['kind'] === 'organization') {
            foreach ($root['commercial_extension'] as $revision) {
              $this->commerce->append($root['uuid'], $revision);
              $boundary();
            }
          }
        }
        if ($this->claims->restore($scope, $envelope['claims']) > 0) {
          throw new \LogicException('contact_history_changed');
        }
        $boundary();
      }
      ($this->assertCopy)($projection, $scope);
      $boundary();
      $result = $this->readProjection($projection, $scope);
      if ($result->inverse() !== $projection->inverse()) {
        throw new \LogicException('contact_history_changed');
      }
      $boundary();
      if ($this->populationState($projection, $scope, $tenantUuid) !== 'exact') {
        throw new \LogicException('contact_history_changed');
      }
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      try {
        if ($transaction !== NULL && $this->database->transactionManager() === $manager
          && TransactionBoundary::containsScope($scopeIds, array_keys(TransactionBoundary::stack($manager)))) {
          TransactionBoundary::rollbackScope($manager, $scopeIds, $transaction);
        }
      }
      catch (\Throwable) {
        TransactionScope::rollBack($this->database, $transaction);
      }
      throw $error;
    }
  }

  /**
   * Reconstructs every root and claim from locked SQL under a read guard.
   *
   * The enclosing caller must roll back its root transaction on any failure.
   */
  public function reconcile(ContactProjection $projection, array $scope, \Closure $assertRead): ContactProjection {
    $boundary = $this->boundary();
    $assertRead();
    $boundary();
    $this->assertScope($scope, $projection);
    if ($this->populationState($projection, $scope, $scope['tenant_uuid']) !== 'exact') {
      throw new \LogicException('contact_history_changed');
    }
    $boundary();
    $result = $this->readProjection($projection, $scope);
    if ($result->inverse() !== $projection->inverse()) {
      throw new \LogicException('contact_history_changed');
    }
    $assertRead();
    $boundary();
    if ($this->populationState($projection, $scope, $scope['tenant_uuid']) !== 'exact'
      || $this->readProjection($projection, $scope)->inverse() !== $projection->inverse()) {
      throw new \LogicException('contact_history_changed');
    }
    return $result;
  }

  /**
   * Builds retained structural lineage manifests for the reconstructed roots.
   *
   * The enclosing coordinator persists these through MigrationRunner and
   * LineageStore. Manifests never authorize reads or qualify writers.
   */
  public function manifests(ContactProjection $projection, array $scope): array {
    $this->assertScope($scope, $projection);
    $manifests = [];
    foreach ($projection->records() as $uuid => $root) {
      $manifests[$uuid] = ContactLineageManifest::create($scope, $root);
    }
    return $manifests;
  }

  /**
   * Reads actual native roots and claims while preserving verified user maps.
   */
  private function readProjection(ContactProjection $projection, array $scope): ContactProjection {
    $envelope = $projection->inverse();
    $roots = [];
    foreach ($projection->records() as $uuid => $root) {
      $roots[$uuid] = $this->reader->read($root, $scope['tenant_uuid']);
    }
    return new ContactProjection(
      $envelope['host'],
      $envelope['tenant'],
      $roots,
      $envelope['users'],
      $this->claims->read($scope),
    );
  }

  /**
   * Classifies joint root, commerce and claim occupancy before the first write.
   *
   * Live FOR UPDATE reads; successive calls may disagree under contention.
   *
   * @phpstan-impure
   */
  private function populationState(ContactProjection $projection, array $scope, string $tenantUuid): string {
    $rootState = $this->rootState($projection, $tenantUuid);
    $expectedClaims = $projection->inverse()['claims'];
    if (!array_is_list($expectedClaims)) {
      throw new \LogicException('contact_history_projection_invalid');
    }
    $foundClaims = $this->claimCount($scope);
    if ($rootState === 'empty') {
      if ($foundClaims > 0) {
        throw new \LogicException('contact_history_conflict');
      }
      return 'empty';
    }
    if ($expectedClaims === []) {
      if ($foundClaims > 0) {
        throw new \LogicException('contact_history_conflict');
      }
      return 'exact';
    }
    if ($foundClaims === 0 || $foundClaims !== count($expectedClaims)) {
      throw new \LogicException('contact_history_conflict');
    }
    return 'exact';
  }

  /**
   * Counts scoped claim rows without interpreting claim text.
   *
   * Live FOR UPDATE reads; successive calls may disagree under contention.
   *
   * @phpstan-impure
   */
  private function claimCount(array $scope): int {
    $scopeHash = hash('sha256', json_encode([
      $scope['host'],
      $scope['tenant'],
      $scope['tenant_uuid'],
    ], JSON_THROW_ON_ERROR));
    $query = $this->database->select('agency_contact_source_claim', 'c')
      ->condition('scope_hash', $scopeHash);
    $query->forUpdate();
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Classifies root and commerce occupancy before the first write.
   *
   * Live FOR UPDATE reads; successive calls may disagree under contention.
   *
   * @phpstan-impure
   */
  private function rootState(ContactProjection $projection, string $tenantUuid): string {
    $expectedRoots = $foundRoots = $expectedCommerce = $foundCommerce = 0;
    foreach ($projection->records() as $root) {
      if (!is_array($root) || !is_int($root['id'] ?? NULL) || $root['id'] < 1
        || !is_string($root['uuid'] ?? NULL) || !Uuid::isValid($root['uuid'])
        || !is_string($root['type'] ?? NULL) || !is_string($root['kind'] ?? NULL)) {
        throw new \LogicException('contact_history_projection_invalid');
      }
      $expectedRoots++;
      $query = $this->database->select($root['type'], 'r')->fields('r')->condition('id', $root['id']);
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if ($row !== FALSE) {
        if ($row['uuid'] !== $root['uuid'] || ($row['tenant_uuid'] ?? NULL) !== $tenantUuid) {
          throw new \LogicException('contact_history_conflict');
        }
        $foundRoots++;
      }
      if ($root['kind'] === 'organization') {
        $history = $root['commercial_extension'] ?? NULL;
        if (!is_array($history) || $history === []) {
          throw new \LogicException('contact_history_projection_invalid');
        }
        foreach ($history as $vid => $revision) {
          if ($vid !== ($revision['revision_id'] ?? NULL)) {
            throw new \LogicException('contact_history_projection_invalid');
          }
          $expectedCommerce++;
          $expected = CommerceRevision::encode($root['uuid'], $revision);
          $query = $this->database->select('agency_organization_commerce', 'c')->fields('c')
            ->condition('organization_uuid', $root['uuid'])->condition('revision_id', $vid);
          $query->forUpdate();
          $commerce = $query->execute()->fetchAssoc();
          if ($commerce !== FALSE) {
            if (!$this->sameRow($commerce, $expected)) {
              throw new \LogicException('contact_history_conflict');
            }
            $foundCommerce++;
          }
        }
      }
      elseif ($root['kind'] !== 'person') {
        throw new \LogicException('contact_history_projection_invalid');
      }
    }
    if ($expectedRoots === 0) {
      return 'exact';
    }
    if ($foundRoots === 0 && $foundCommerce === 0) {
      return 'empty';
    }
    if ($foundRoots === $expectedRoots && $foundCommerce === $expectedCommerce) {
      return 'exact';
    }
    throw new \LogicException('contact_history_conflict');
  }

  /**
   * Binds the projection's host/tenant labels to the native tenant UUID.
   */
  private function assertScope(array $scope, ContactProjection $projection): void {
    $envelope = $projection->inverse();
    if (array_keys($scope) !== ['host', 'tenant', 'tenant_uuid']
      || !is_string($scope['host']) || $scope['host'] === '' || $scope['host'] !== $envelope['host']
      || !is_string($scope['tenant']) || $scope['tenant'] === '' || $scope['tenant'] !== $envelope['tenant']
      || !is_string($scope['tenant_uuid']) || !Uuid::isValid($scope['tenant_uuid'])) {
      throw new \LogicException('contact_history_scope_invalid');
    }
  }

  /**
   * Compares SQL rows while allowing only driver integer representation drift.
   */
  private function sameRow(array $actual, array $expected): bool {
    if (array_diff_key($actual, $expected) || array_diff_key($expected, $actual)) {
      return FALSE;
    }
    foreach ($expected as $key => $value) {
      if (is_int($value) ? (string) $actual[$key] !== (string) $value : $actual[$key] !== $value) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Captures the exact enclosing transaction and native database connection.
   */
  private function boundary(): \Closure {
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase || !$client instanceof \PDO
      || !$client->inTransaction() || !$this->database->inTransaction()) {
      throw new \LogicException('contact_history_transaction_required');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    return function () use ($manager, $client, $stack): void {
      if ($this->database->transactionManager() !== $manager
        || $this->database->getClientConnection() !== $client
        || !$client->inTransaction()
        || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
        throw new \LogicException('contact_history_transaction_changed');
      }
    };
  }

}
