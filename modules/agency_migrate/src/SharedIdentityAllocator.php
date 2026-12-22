<?php

declare(strict_types=1);

namespace Drupal\agency_migrate;

use Drupal\agency\Storage\TransactionBoundary;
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
   * A fenced host can explicitly declare terminal_owners to keep those owners
   * writing after removal. The original tables and owner kinds stay enrolled
   * so past reservations retain the same definition digest.
   *
   * Direct callers must already be inside their root transaction. A savepoint
   * would let its rollback drop the reservation while the root write commits.
   * Enrolled entity storage sets $enrolledStorage because its field write
   * shares the savepoint core opens around that save.
   */
  public function reserve(
    string $domain,
    int $generation,
    string $state,
    string $space,
    string $kind,
    string $owner,
    string $uuid,
    string $operation,
    bool $enrolledStorage = FALSE,
  ): int {
    if (!$this->database->inTransaction()) {
      throw new MigrateRefusal('writer_transaction_required');
    }
    $definition = $this->spaces[$space] ?? NULL;
    if (!self::identifier($space) || !in_array($kind, ['id', 'revision'], TRUE)
      || !self::identifier($owner) || !Uuid::isValid($uuid) || strtolower($uuid) !== $uuid
      || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $operation)
      || !is_array($definition) || ($definition['domain'] ?? NULL) !== $domain
      || !in_array($owner, $definition['owners'] ?? [], TRUE)
      || $generation < 1) {
      throw new MigrateRefusal('allocation_unqualified');
    }
    $terminalOwners = $definition['terminal_owners'] ?? [];
    if (!in_array($state, ['legacy', 'shadow', 'agency'], TRUE)
      && !($state === 'removed' && is_array($terminalOwners) && in_array($owner, $terminalOwners, TRUE))) {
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
    $this->assertRootScope($manager, $enrolledStorage);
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
      $number = (int) $row['number'];
      $this->assertRootScope($manager, $enrolledStorage);
      $this->advanceEnrolledSerials($definition[$kind], $number);
      return $number;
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
      $issued = $this->issuedSerial($table, $column);
      if ($issued !== NULL) {
        $maximum = max($maximum, $issued);
      }
    }
    if ($maximum >= 2147483647) {
      throw new MigrateRefusal('allocation_exhausted');
    }
    $number = $maximum + 1;
    $this->assertRootScope($manager, $enrolledStorage);
    $this->database->insert('agency_migrate_identity_reservation')->fields([
      'domain' => $domain,
      'space' => $space,
      'kind' => $kind,
      'operation' => $operation,
      'number' => $number,
      'definition_digest' => $definitionHash,
      'request_digest' => $requestHash,
    ])->execute();
    $this->advanceEnrolledSerials($definition[$kind], $number);
    return $number;
  }

  /**
   * Refuses a direct reservation that is nested inside a savepoint.
   */
  private function assertRootScope(TransactionManagerBase $manager, bool $enrolledStorage): void {
    if (!$enrolledStorage && count(TransactionBoundary::stack($manager)) !== 1) {
      throw new MigrateRefusal('writer_transaction_required');
    }
  }

  /**
   * Last value already issued by an enrolled serial, or NULL when it has none.
   */
  private function issuedSerial(string $table, string $column): ?int {
    if ($this->database->driver() === 'pgsql') {
      $sequence = $this->postgresSequence($table, $column);
      if ($sequence === NULL) {
        return NULL;
      }
      $last = $this->database->query(
        "SELECT last_value FROM pg_sequences WHERE schemaname = split_part(:sequence, '.', 1)"
        . " AND sequencename = split_part(:sequence, '.', 2)",
        [':sequence' => $sequence],
      )->fetchField();
      return $last === FALSE || $last === NULL ? 0 : (int) $last;
    }
    if ($this->database->driver() !== 'mysql' || !$this->mysqlAutoIncrementColumn($table, $column)) {
      return NULL;
    }
    $next = $this->mysqlNextAutoIncrement($table);
    return $next === NULL ? 0 : max(0, $next - 1);
  }

  /**
   * Moves every enrolled serial forward to the reserved number.
   *
   * PostgreSQL sequences ignore explicit inserts. InnoDB advances only the
   * table that received the value. Counters are not transactional and must
   * not move backward, so a rolled-back reservation is not issued again by a
   * later native insert. ALTER TABLE ... AUTO_INCREMENT would commit the
   * caller's root transaction, so MySQL consumes the value with a probe row
   * that this transaction deletes.
   *
   * @param array<string, string> $columns
   *   Enrolled table => serial column.
   * @param int $number
   *   Reserved identifier that native serials must not issue again.
   */
  private function advanceEnrolledSerials(array $columns, int $number): void {
    foreach ($columns as $table => $column) {
      if (!is_string($table) || !is_string($column)) {
        throw new MigrateRefusal('allocation_unqualified');
      }
      if ($this->database->driver() === 'pgsql') {
        $this->advancePostgresSerial($table, $column, $number);
      }
      elseif ($this->database->driver() === 'mysql') {
        $this->advanceMysqlAutoIncrement($table, $column, $number);
      }
    }
  }

  /**
   * Sets a PostgreSQL sequence to at least the reserved number.
   */
  private function advancePostgresSerial(string $table, string $column, int $number): void {
    $sequence = $this->postgresSequence($table, $column);
    if ($sequence === NULL) {
      return;
    }
    $quoted = $this->database->quote($sequence);
    $current = '(SELECT last_value FROM pg_sequences WHERE schemaname = split_part('
      . $quoted . ", '.', 1) AND sequencename = split_part(" . $quoted . ", '.', 2))";
    $this->database->query('SELECT setval(' . $quoted . ', GREATEST(:number, COALESCE(' . $current . ', 0)))', [
      ':number' => $number,
    ]);
  }

  /**
   * Advances one InnoDB counter without DDL inside the caller's transaction.
   */
  private function advanceMysqlAutoIncrement(string $table, string $column, int $number): void {
    if (!$this->mysqlAutoIncrementColumn($table, $column)) {
      return;
    }
    $next = $this->mysqlNextAutoIncrement($table);
    if ($next !== NULL && $next > $number) {
      return;
    }
    $rows = $this->database->query('SHOW COLUMNS FROM {' . $table . '}')->fetchAllAssoc('Field');
    $fields = [];
    foreach ($rows as $name => $spec) {
      if (!is_object($spec) || !isset($spec->Extra, $spec->Null, $spec->Field)) {
        throw new MigrateRefusal('allocation_counter_unavailable');
      }
      $extra = strtolower((string) $spec->Extra);
      if (str_contains($extra, 'generated')) {
        continue;
      }
      if (str_contains($extra, 'auto_increment')) {
        if ((string) $name === $column) {
          $fields[$column] = $number;
        }
        continue;
      }
      if ((string) $spec->Null === 'YES' || $spec->Default !== NULL) {
        continue;
      }
      $fields[(string) $name] = $this->mysqlProbeValue($spec);
    }
    if (!array_key_exists($column, $fields)) {
      throw new MigrateRefusal('allocation_counter_unavailable');
    }
    $probe = $this->database->startTransaction();
    try {
      $this->database->insert($table)->fields($fields)->execute();
      $this->database->delete($table)->condition($column, $number)->execute();
      TransactionBoundary::commit($probe);
    }
    catch (\Throwable $exception) {
      if (isset($probe)) {
        $probe->rollBack();
      }
      if ($exception instanceof MigrateRefusal) {
        throw $exception;
      }
      throw new MigrateRefusal('allocation_counter_unavailable');
    }
    $advanced = $this->mysqlNextAutoIncrement($table);
    if ($advanced === NULL || $advanced <= $number) {
      throw new MigrateRefusal('allocation_counter_unavailable');
    }
  }

  /**
   * Schema-qualified PostgreSQL sequence, when the column is a serial.
   */
  private function postgresSequence(string $table, string $column): ?string {
    $qualified = $this->database->prefixTables('{' . $table . '}');
    $sequence = $this->database->query('SELECT pg_get_serial_sequence(:qualified, :column)', [
      ':qualified' => $qualified,
      ':column' => $column,
    ])->fetchField();
    return is_string($sequence) && $sequence !== '' ? $sequence : NULL;
  }

  /**
   * Reports whether the MySQL column owns the table counter.
   */
  private function mysqlAutoIncrementColumn(string $table, string $column): bool {
    $rows = $this->database->query('SHOW COLUMNS FROM {' . $table . '}')->fetchAllAssoc('Field');
    $spec = is_array($rows) ? ($rows[$column] ?? NULL) : NULL;
    if (!is_object($spec) || !isset($spec->Extra)) {
      return FALSE;
    }
    return str_contains(strtolower((string) $spec->Extra), 'auto_increment');
  }

  /**
   * Next InnoDB auto-increment value, or NULL when the table has not set one.
   */
  private function mysqlNextAutoIncrement(string $table): ?int {
    // A table-name value is not a quoted SQL identifier. Disable MySQL's
    // statistics cache for this query; MariaDB does not cache this counter.
    $next = $this->database->query(
      'SELECT /*+ SET_VAR(information_schema_stats_expiry=0) */ AUTO_INCREMENT'
      . ' FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
      [':table' => $this->database->getPrefix() . $table],
    )->fetchField();
    return $next === FALSE || $next === NULL ? NULL : (int) $next;
  }

  /**
   * Supplies one required probe column without using a real business value.
   */
  private function mysqlProbeValue(object $spec): int|string {
    $type = strtolower((string) $spec->Type);
    $name = strtolower((string) $spec->Field);
    if (preg_match('/(?:tiny|small|medium|big)?int|decimal|numeric|float|double|bit|year|bool/', $type) === 1) {
      return 0;
    }
    if (str_contains($type, 'datetime') || str_contains($type, 'timestamp')) {
      return '1970-01-01 00:00:01';
    }
    if (str_contains($type, 'date')) {
      return '1970-01-01';
    }
    if (str_contains($type, 'time')) {
      return '00:00:01';
    }
    if (preg_match('/enum\((.*)\)/', $type, $matches) === 1
      && preg_match("/'((?:\\\\'|[^'])*)'/", $matches[1], $value) === 1) {
      return stripcslashes($value[1]);
    }
    if (str_contains($type, 'json')) {
      return '{}';
    }
    if (str_contains($name, 'uuid') || (string) $spec->Key === 'UNI') {
      return sprintf(
        '%08x-%04x-4%03x-8%03x-%012x',
        random_int(0, 0xffffffff),
        random_int(0, 0xffff),
        random_int(0, 0xfff),
        random_int(0, 0xfff),
        random_int(0, 0xffffffffffff),
      );
    }
    if (preg_match('/(?:var)?char\((\d+)\)/', $type, $matches) === 1) {
      return substr('synthetic', 0, max(1, (int) $matches[1]));
    }
    return 'synthetic';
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
