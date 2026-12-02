<?php

declare(strict_types=1);

namespace Drupal\agency_migrate;

use Drupal\agency_migrate\Exception\MigrateRefusal;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;

/**
 * Reserves one shared integer namespace across source and target populations.
 *
 * Trusted installation code supplies complete space definitions, never request
 * input. The host fence must cover every listed and otherwise possible writer.
 * A returned number is provisional until the caller commits its business write
 * and this reservation in the same root transaction. No entity is saved here.
 */
final class SharedIdentityAllocator {

  public function __construct(
    private readonly Connection $database,
    private readonly AuthorityRegister $authority,
    private readonly HostWriterFenceInterface $fence,
    private readonly array $spaces = [],
  ) {}

  /**
   * Reserves a new ID or VID, or returns an identical operation's reservation.
   *
   * Each space declares domain, owner kinds, and complete id/revision maps of
   * table => column. Retained reservations prevent reuse after record removal.
   * A new revision of an existing record needs its own operation key. Source
   * and target writers must both use this service throughout rollback overlap.
   */
  public function reserve(string $domain, int $generation, string $state, string $space, string $kind, string $owner, string $uuid, string $operation): int {
    if (!$this->database->inTransaction()) {
      throw new MigrateRefusal('writer_transaction_required');
    }
    $definition = $this->spaces[$space] ?? NULL;
    if (!self::identifier($space) || !in_array($kind, ['id', 'revision'], TRUE)
      || !self::identifier($owner) || !Uuid::isValid($uuid) || strtolower($uuid) !== $uuid
      || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $operation)
      || !is_array($definition) || ($definition['domain'] ?? NULL) !== $domain
      || !in_array($owner, $definition['owners'] ?? [], TRUE)
      || !in_array($state, ['legacy', 'shadow', 'agency'], TRUE) || $generation < 1) {
      throw new MigrateRefusal('allocation_unqualified');
    }
    foreach (['id', 'revision'] as $part) {
      if (!is_array($definition[$part] ?? NULL) || $definition[$part] === []) {
        throw new MigrateRefusal('allocation_unqualified');
      }
      ksort($definition[$part]);
      foreach ($definition[$part] as $table => $column) {
        if (!self::identifier($table) || !self::identifier($column)
          || !$this->database->schema()->tableExists($table)
          || !$this->database->schema()->fieldExists($table, $column)) {
          throw new MigrateRefusal('allocation_unqualified');
        }
      }
    }
    sort($definition['owners']);
    $definitionHash = hash('sha256', serialize([
      $domain, $definition['owners'], $definition['id'], $definition['revision'],
    ]));
    $requestHash = hash('sha256', serialize([$owner, $uuid]));
    $this->fence->assertAvailable($domain);
    $current = $this->authority->lockOperationAuthority($this->database, $domain);
    if ($current !== ['state' => $state, 'version' => $generation]) {
      throw new MigrateRefusal('allocation_authority_changed');
    }
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase || !$client instanceof \PDO || !$this->transactionActive($client)) {
      throw new MigrateRefusal('allocation_unqualified');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    $this->fence->acquire($domain);
    if ($this->database->getClientConnection() !== $client || !$this->transactionActive($client)
      || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
      throw new MigrateRefusal('allocation_boundary_changed');
    }
    if ($this->authority->lockOperationAuthority($this->database, $domain) !== $current) {
      throw new MigrateRefusal('allocation_authority_changed');
    }
    // The shared authority row serializes this space, including its first row.
    // Locking reads avoid a stale MySQL repeatable-read snapshot after waiting.
    $base = $this->database->select('agency_migrate_identity_reservation', 'r')
      ->condition('domain', $domain)->condition('space', $space);
    $changed = clone $base;
    $changed->forUpdate();
    if ($changed->fields('r', ['number'])->condition('definition_digest', $definitionHash, '<>')
      ->range(0, 1)->execute()->fetchField() !== FALSE) {
      throw new MigrateRefusal('allocation_definition_changed');
    }
    $existing = clone $base;
    $existing->forUpdate();
    $row = $existing->fields('r', ['number', 'request_digest'])
      ->condition('kind', $kind)->condition('operation', $operation)
      ->execute()->fetchAssoc();
    if ($row !== FALSE) {
      if (!hash_equals($row['request_digest'], $requestHash)) {
        throw new MigrateRefusal('allocation_conflict');
      }
      return (int) $row['number'];
    }
    $reserved = clone $base;
    $reserved->forUpdate();
    $maximum = (int) $reserved->fields('r', ['number'])->condition('kind', $kind)
      ->orderBy('number', 'DESC')->range(0, 1)->execute()->fetchField();
    foreach ($definition[$kind] as $table => $column) {
      $occupied = $this->database->select($table, 's')->fields('s', [$column])
        ->orderBy($column, 'DESC')->range(0, 1);
      $occupied->forUpdate();
      $value = $occupied->execute()->fetchField();
      if ($value !== FALSE) {
        if (!ctype_digit((string) $value) || (float) $value > 2147483647) {
          throw new MigrateRefusal('allocation_exhausted');
        }
        $maximum = max($maximum, (int) $value);
      }
    }
    if ($maximum >= 2147483647) {
      throw new MigrateRefusal('allocation_exhausted');
    }
    $number = $maximum + 1;
    $this->database->insert('agency_migrate_identity_reservation')->fields([
      'domain' => $domain,
      'space' => $space,
      'kind' => $kind,
      'operation' => $operation,
      'number' => $number,
      'definition_digest' => $definitionHash,
      'request_digest' => $requestHash,
    ])->execute();
    return $number;
  }

  /**
   * Reads live driver state after a host callback may have ended the boundary.
   *
   * @phpstan-impure
   */
  private function transactionActive(\PDO $client): bool {
    return $client->inTransaction();
  }

  /**
   * Restricts trusted schema names and opaque namespace identifiers.
   */
  private static function identifier(mixed $value): bool {
    return is_string($value) && preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $value) === 1;
  }

}
