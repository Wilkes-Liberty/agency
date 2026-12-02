<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;

/**
 * Preserves an immutable scoped source-claim set, including pending claims.
 *
 * Migration-only storage; no public read or mutation API is registered.
 */
final class SourceClaimHistory {

  private const TABLE = 'agency_contact_source_claim';

  public function __construct(
    private readonly Connection $database,
    private readonly SourceClaimGuardInterface $guard,
  ) {}

  /**
   * Restores the complete reviewed set inside the enclosing copy transaction.
   *
   * Returns the number of inserted rows. Exact retries add no evidence. The
   * caller must propagate errors and roll back its enclosing population copy.
   * This is migration custody, not a live source-claim mutation interface.
   */
  public function restore(array $scope, array $claims): int {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('contact_claims_transaction_required');
    }
    return $this->run($scope, 'restore', $claims, function (string $scopeHash, string $transactionName) use ($scope, $claims): int {
      if (!array_is_list($claims)) {
        throw new \InvalidArgumentException('contact_claims_invalid');
      }
      $expected = [];
      foreach ($claims as $position => $claim) {
        $this->validateClaim($claim);
        $key = $this->key([$scopeHash, $claim['source_uuid']]);
        if (isset($expected[$key])) {
          throw new \InvalidArgumentException('contact_claims_duplicate');
        }
        $root = $this->root($claim['contact_id'], $scope['tenant_uuid']);
        $expected[$key] = [
          'claim_key' => $key,
          'scope_hash' => $scopeHash,
          'position' => $position,
          'source_uuid' => $claim['source_uuid'],
          'contact_id' => $claim['contact_id'],
          'claims' => $claim['claims'],
          'created' => $claim['created'],
          'root_kind' => $root['kind'],
          'root_uuid' => $root['uuid'],
        ];
      }
      ksort($expected, SORT_STRING);
      $stored = $this->rows($scopeHash);
      foreach ($stored as $key => $row) {
        if (!isset($expected[$key]) || $row !== $expected[$key]) {
          throw new \LogicException('contact_claims_conflict');
        }
      }
      $inserted = 0;
      foreach ($expected as $key => $row) {
        if (!isset($stored[$key])) {
          $this->database->insert(self::TABLE)->fields($row)->execute();
          $inserted++;
        }
      }
      if ($inserted > 0) {
        $this->guard->recordEvidence($scope, $inserted);
        $this->assertScope($transactionName);
      }
      // Recheck after evidence and authorization callbacks, including retries.
      $this->guard->assertAccess($scope, 'restore', $claims);
      $this->assertScope($transactionName);
      if ($this->rows($scopeHash) !== $expected) {
        throw new \LogicException('contact_claims_changed');
      }
      $this->assertRoots($scope, $expected);
      return $inserted;
    });
  }

  /**
   * Reads actual source values and verifies their retained root bindings.
   */
  public function read(array $scope): array {
    return $this->run($scope, 'read', NULL, function (string $scopeHash, string $transactionName) use ($scope): array {
      $before = $this->rows($scopeHash);
      $this->assertRoots($scope, $before);
      $this->guard->assertAccess($scope, 'read', NULL);
      $this->assertScope($transactionName);
      if ($before !== $this->rows($scopeHash)) {
        throw new \LogicException('contact_claims_changed');
      }
      $this->assertRoots($scope, $before);
      $claims = [];
      foreach ($before as $key => $row) {
        if ($key !== $this->key([$scopeHash, $row['source_uuid']])
          || isset($claims[$row['position']]) || $row['position'] < 0) {
          throw new \LogicException('contact_claims_invalid');
        }
        $claim = array_intersect_key($row, array_flip(['source_uuid', 'contact_id', 'claims', 'created']));
        $this->validateClaim($claim);
        $claims[$row['position']] = $claim;
      }
      ksort($claims, SORT_NUMERIC);
      if (!array_is_list($claims)) {
        throw new \LogicException('contact_claims_invalid');
      }
      return $claims;
    });
  }

  /**
   * Uses hash identities so database collation cannot merge opaque source keys.
   */
  private function key(array $values): string {
    return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
  }

  /**
   * Rejects malformed inputs without interpreting or normalizing claim text.
   */
  private function validateClaim(mixed $claim): void {
    if (!is_array($claim) || count($claim) !== 4
      || !is_string($claim['source_uuid'] ?? NULL) || mb_strlen($claim['source_uuid']) > 128
      || !is_int($claim['contact_id'] ?? NULL) || $claim['contact_id'] < 0
      || !is_string($claim['claims'] ?? NULL) || !is_int($claim['created'] ?? NULL)) {
      throw new \InvalidArgumentException('contact_claims_invalid');
    }
  }

  /**
   * Reads current rows even in an older MySQL repeatable-read snapshot.
   */
  private function rows(string $scopeHash): array {
    $query = $this->database->select(self::TABLE, 'c')->fields('c')
      ->condition('scope_hash', $scopeHash)->orderBy('claim_key');
    $query->forUpdate();
    $rows = [];
    $result = $query->execute();
    while ($row = $result->fetchAssoc()) {
      foreach (['position', 'contact_id', 'created'] as $name) {
        $row[$name] = (int) $row[$name];
      }
      $rows[$row['claim_key']] = $row;
    }
    return $rows;
  }

  /**
   * Pending claims have no root; bound IDs identify exactly one tenant root.
   */
  private function root(int $id, string $tenant): array {
    if ($id === 0) {
      return ['kind' => '', 'uuid' => ''];
    }
    $roots = [];
    foreach (['person' => 'agency_commercial_contact', 'organization' => 'agency_organization'] as $kind => $table) {
      $query = $this->database->select($table, 'r')->fields('r', ['id', 'uuid', 'tenant_uuid'])->condition('id', $id);
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if ($row !== FALSE) {
        if ($row['tenant_uuid'] !== $tenant || !Uuid::isValid($row['uuid'])) {
          throw new \LogicException('contact_claims_root_invalid');
        }
        $roots[] = ['kind' => $kind, 'uuid' => $row['uuid']];
      }
    }
    if (count($roots) !== 1) {
      throw new \LogicException('contact_claims_root_invalid');
    }
    return $roots[0];
  }

  /**
   * Does not allow a copied claim to drift onto a replacement identity.
   */
  private function assertRoots(array $scope, array $rows): void {
    foreach ($rows as $row) {
      if ($this->root($row['contact_id'], $scope['tenant_uuid'])
        !== ['kind' => $row['root_kind'], 'uuid' => $row['root_uuid']]) {
        throw new \LogicException('contact_claims_root_changed');
      }
    }
  }

  /**
   * Keeps private reads and writes under current guards and an owned SQL scope.
   */
  private function run(array $scope, string $operation, ?array $claims, \Closure $callback): mixed {
    if (count($scope) !== 3 || !is_string($scope['host'] ?? NULL) || $scope['host'] === ''
      || !is_string($scope['tenant'] ?? NULL) || $scope['tenant'] === ''
      || !is_string($scope['tenant_uuid'] ?? NULL) || !Uuid::isValid($scope['tenant_uuid'])) {
      throw new \InvalidArgumentException('contact_claims_scope_invalid');
    }
    $scopeHash = $this->key([$scope['host'], $scope['tenant'], $scope['tenant_uuid']]);
    $transaction = $this->database->startTransaction('agency_source_claim_' . bin2hex(random_bytes(12)));
    try {
      $this->guard->assertAccess($scope, $operation, $claims);
      $this->assertScope($transaction->name());
      $result = $callback($scopeHash, $transaction->name());
      $this->assertScope($transaction->name());
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Refuses callbacks that lose the SQL transaction or named child boundary.
   */
  private function assertScope(string $name): void {
    $client = $this->database->getClientConnection();
    if (!$this->database->transactionManager()->has($name)
      || !$client instanceof \PDO || !$client->inTransaction()) {
      throw new \LogicException('contact_claims_transaction_lost');
    }
  }

  /**
   * Defines private migration custody without public entity serialization.
   */
  public static function schema(): array {
    return [
      'description' => 'Immutable scoped source claims retained during native contact copying.',
      'fields' => [
        'claim_key' => ['type' => 'varchar_ascii', 'length' => 64, 'not null' => TRUE],
        'scope_hash' => ['type' => 'varchar_ascii', 'length' => 64, 'not null' => TRUE],
        'position' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
        'source_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'contact_id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
        'claims' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
        'created' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        'root_kind' => ['type' => 'varchar_ascii', 'length' => 16, 'not null' => TRUE],
        'root_uuid' => ['type' => 'varchar_ascii', 'length' => 36, 'not null' => TRUE],
      ],
      'primary key' => ['claim_key'],
      'unique keys' => ['scope_position' => ['scope_hash', 'position']],
    ];
  }

}
