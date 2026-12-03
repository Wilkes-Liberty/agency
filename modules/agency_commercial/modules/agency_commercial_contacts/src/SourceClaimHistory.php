<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * Preserves an immutable scoped source-claim set, including pending claims.
 *
 * Migration and explicitly guarded live custody; no public API is registered.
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
    return $this->run($scope, 'restore', $claims, function (string $scopeHash, \Closure $check) use ($scope, $claims): int {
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
        $check();
      }
      // Recheck after evidence and authorization callbacks, including retries.
      $this->guard->assertAccess($scope, 'restore', $claims);
      $check();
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
    return $this->run($scope, 'read', NULL, function (string $scopeHash, \Closure $check) use ($scope): array {
      $before = $this->rows($scopeHash);
      $this->assertRoots($scope, $before);
      $this->guard->assertAccess($scope, 'read', NULL);
      $check();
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
   * Appends one verified native source event; exact retries write nothing.
   *
   * A live guard must explicitly authorize append and serialize the scope.
   * Migration guards do not grant this operation. Existing rows, including
   * migrated rows with the same source token, retain their first timestamp.
   * Retry equality excludes the incoming timestamp; other values must match.
   * An optional source assertion runs before the terminal row and root checks.
   */
  public function append(array $scope, array $claim, ?\Closure $assertSource = NULL): int {
    $this->validateClaim($claim);
    if ($claim['source_uuid'] === '') {
      throw new \InvalidArgumentException('contact_claims_invalid');
    }
    return $this->run($scope, 'append', [$claim], function (string $scopeHash, \Closure $check) use ($scope, $claim, $assertSource): int {
      $key = $this->key([$scopeHash, $claim['source_uuid']]);
      $query = $this->database->select(self::TABLE, 'c')->fields('c')->condition('claim_key', $key);
      $stored = $this->currentRows($query);
      $root = $this->root($claim['contact_id'], $scope['tenant_uuid'], TRUE);
      $position = $stored[$key]['position'] ?? NULL;
      if ($position === NULL) {
        $last = $this->database->select(self::TABLE, 'c')->fields('c')->condition('scope_hash', $scopeHash)
          ->orderBy('position', 'DESC')->range(0, 1);
        $rows = $this->currentRows($last);
        $position = $rows ? reset($rows)['position'] + 1 : 0;
        if ($position > 2147483647) {
          throw new \LogicException('contact_claims_position_exhausted');
        }
      }
      $expected = [
        'claim_key' => $key,
        'scope_hash' => $scopeHash,
        'position' => $position,
        'source_uuid' => $claim['source_uuid'],
        'contact_id' => $claim['contact_id'],
        'claims' => $claim['claims'],
        'created' => $stored[$key]['created'] ?? $claim['created'],
        'root_kind' => $root['kind'],
        'root_uuid' => $root['uuid'],
      ];
      if ($stored && $stored !== [$key => $expected]) {
        throw new \LogicException('contact_claims_conflict');
      }
      $inserted = $stored ? 0 : 1;
      if ($inserted) {
        $this->database->insert(self::TABLE)->fields($expected)->execute();
        $this->guard->recordEvidence($scope, 1);
        $check();
      }
      $this->guard->assertAccess($scope, 'append', [$claim]);
      $check();
      if ($assertSource !== NULL) {
        $assertSource();
        $check();
      }
      if ($this->currentRows($query) !== [$key => $expected]) {
        throw new \LogicException('contact_claims_changed');
      }
      $this->assertRoots($scope, [$key => $expected], TRUE);
      return $inserted;
    });
  }

  /**
   * Returns a bounded current private projection, including migrated claims.
   *
   * The supplied guard must authorize read_contact for this selected contact
   * before and after the read. Contact zero is the unresolved review queue.
   */
  public function readContact(array $scope, int $contactId): array {
    if ($contactId < 0) {
      throw new \InvalidArgumentException('contact_claims_invalid');
    }
    $selection = ['contact_id' => $contactId];
    return $this->run($scope, 'read_contact', $selection, function (string $scopeHash, \Closure $check) use ($scope, $contactId, $selection): array {
      $query = $this->database->select(self::TABLE, 'c')->fields('c')
        ->condition('scope_hash', $scopeHash)->condition('contact_id', $contactId)
        ->orderBy('created', 'DESC')->orderBy('position', 'DESC')->range(0, 100);
      $rows = $this->currentRows($query);
      $this->assertRoots($scope, $rows, TRUE);
      $this->guard->assertAccess($scope, 'read_contact', $selection);
      $check();
      if ($this->currentRows($query) !== $rows) {
        throw new \LogicException('contact_claims_changed');
      }
      $this->assertRoots($scope, $rows, TRUE);
      $claims = [];
      foreach ($rows as $key => $row) {
        if ($key !== $this->key([$scopeHash, $row['source_uuid']]) || $row['position'] < 0) {
          throw new \LogicException('contact_claims_invalid');
        }
        $claim = array_intersect_key($row, array_flip(['source_uuid', 'contact_id', 'claims', 'created']));
        $this->validateClaim($claim);
        $claims[] = $claim;
      }
      return $claims;
    });
  }

  /**
   * Native custody cannot wait while holding authority ahead of a root writer.
   */
  private function currentRows(SelectInterface $query): array {
    $result = $this->currentQuery($query);
    $rows = [];
    foreach ($result as $row) {
      foreach (['position', 'contact_id', 'created'] as $name) {
        $row[$name] = (int) $row[$name];
      }
      $rows[$row['claim_key']] = $row;
    }
    return $rows;
  }

  /**
   * Uses nonblocking current reads on the two qualified database engines.
   */
  private function currentQuery(SelectInterface $query): array {
    if (!in_array($this->database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \LogicException('contact_claims_database_unqualified');
    }
    $query->forUpdate();
    $sql = (string) $query;
    $result = $this->database->query($sql . ' NOWAIT', $query->getArguments());
    if (!$result) {
      throw new \LogicException('contact_claims_unavailable');
    }
    $rows = [];
    while ($row = $result->fetchAssoc()) {
      $rows[] = $row;
    }
    return $rows;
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
  private function root(int $id, string $tenant, bool $current = FALSE): array {
    if ($id === 0) {
      return ['kind' => '', 'uuid' => ''];
    }
    $roots = [];
    foreach (['person' => 'agency_commercial_contact', 'organization' => 'agency_organization'] as $kind => $table) {
      $query = $this->database->select($table, 'r')->fields('r', ['id', 'uuid', 'tenant_uuid'])->condition('id', $id);
      $query->forUpdate();
      $selected = $current ? $this->currentQuery($query) : NULL;
      $row = $current ? ($selected[0] ?? FALSE) : $query->execute()->fetchAssoc();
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
  private function assertRoots(array $scope, array $rows, bool $current = FALSE): void {
    foreach ($rows as $row) {
      if ($this->root($row['contact_id'], $scope['tenant_uuid'], $current)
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
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase) {
      $transaction->rollBack();
      throw new \LogicException('contact_claims_transaction_lost');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    $check = function () use ($manager, $client, $stack): void {
      if ($this->database->transactionManager() !== $manager
        || $this->database->getClientConnection() !== $client
        || !$client instanceof \PDO || !$client->inTransaction()
        || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
        throw new \LogicException('contact_claims_transaction_lost');
      }
    };
    try {
      $this->guard->assertAccess($scope, $operation, $claims);
      $check();
      $result = $callback($scopeHash, $check);
      $check();
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      if ($this->database->transactionManager() === $manager
        && $this->database->getClientConnection() === $client
        && TransactionBoundary::containsScope($stack, array_keys(TransactionBoundary::stack($manager)))) {
        try {
          TransactionBoundary::rollbackScope($manager, $stack, $transaction);
        }
        catch (\Throwable) {
          // Recover the legacy raw-PDO loss path without replacing its error.
          TransactionScope::rollBack($this->database, $transaction);
        }
      }
      throw $error;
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
