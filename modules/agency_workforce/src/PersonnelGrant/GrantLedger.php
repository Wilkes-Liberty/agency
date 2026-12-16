<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\PersonnelGrant;

use Drupal\agency_workforce\Exception\PersonnelGrantRefusal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * Stores Agency-owned workforce grant migration control without mint authority.
 *
 * Host File Gate writers, disposition providers and installed host
 * personnel grant tables remain separate until a reviewed switch.
 * Enabling these tables does not enable dormant client-access modules.
 *
 * @internal
 */
final class GrantLedger {

  public const ENROLLMENT = 'agency_personnel_grant_enrollment';

  public const GRANTS = 'agency_personnel_grant';

  public const TERMINAL = 'agency_personnel_grant_terminal';

  public const DISPOSITIONS = 'agency_personnel_grant_disposition';

  /**
   * Recovery tables that block routine uninstall when populated.
   */
  public const TABLES = [
    self::ENROLLMENT,
    self::GRANTS,
    self::TERMINAL,
    self::DISPOSITIONS,
  ];

  /**
   * Qualified table bindings, keyed by the default custody table.
   *
   * @var array<string, string>
   */
  private readonly array $tables;

  /**
   * Binds all four operations to one installed, compatible table family.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly GrantReceiptFormat $format = new GrantReceiptFormat(),
    string $grantTable = self::GRANTS,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,46}$/D', $grantTable)) {
      throw new PersonnelGrantRefusal('configuration');
    }
    $this->tables = [
      self::GRANTS => $grantTable,
      self::ENROLLMENT => $grantTable . '_enrollment',
      self::TERMINAL => $grantTable . '_terminal',
      self::DISPOSITIONS => $grantTable . '_disposition',
    ];
  }

  /**
   * Requires the same transactional resource throughout the operation.
   */
  public function assertConnection(Connection $connection, bool $transaction = TRUE): void {
    if ($connection !== $this->database || ($transaction && !$connection->inTransaction())) {
      throw new PersonnelGrantRefusal('transaction_boundary');
    }
  }

  /**
   * Reads the latest generation with its immutable baseline observations.
   *
   * @return array{generation: int, coverage: string, baseline_digest: string, baseline: array<string, \Drupal\agency_workforce\PersonnelGrant\GrantObservation>}|null
   *   The validated enrollment and its retained observations.
   */
  public function enrollment(): ?array {
    $this->assertTables();
    $query = $this->database->select($this->tables[self::ENROLLMENT], 'e')->fields('e')
      ->condition('domain', GrantControl::DOMAIN)
      ->orderBy('generation', 'DESC')
      ->range(0, 1);
    $row = $this->currentRead($query)->execute()->fetchAssoc();
    if ($row === FALSE) {
      return NULL;
    }
    if ($row['provider'] !== $this->format->provider || (int) $row['generation'] < 1
      || (int) $row['baseline_count'] < 0
      || !preg_match('/^[a-f0-9]{64}$/D', $row['coverage'])
      || !preg_match('/^[a-f0-9]{64}$/D', $row['baseline_digest'])) {
      throw new PersonnelGrantRefusal('enrollment');
    }
    $this->assertEvidenceDigest($row['baseline_payload'], $row['baseline_digest']);
    $evidence = GrantEvidence::verify($row['baseline_payload'], 'baseline', (int) $row['generation'], $this->format);
    if ($evidence['counts']['baseline'] !== (int) $row['baseline_count']) {
      throw new PersonnelGrantRefusal('enrollment');
    }
    return [
      'generation' => (int) $row['generation'],
      'coverage' => $row['coverage'],
      'baseline_digest' => $row['baseline_digest'],
      'baseline' => $evidence['observations'],
    ];
  }

  /**
   * Appends a verified baseline and policy enrollment for the new generation.
   */
  public function enroll(int $generation, string $coverage, string $baseline): void {
    $this->assertConnection($this->database);
    $this->assertTables();
    $evidence = GrantEvidence::verify($baseline, 'baseline', $generation, $this->format);
    $digest = hash('sha256', $baseline);
    try {
      $this->database->insert($this->tables[self::ENROLLMENT])->fields([
        'domain' => GrantControl::DOMAIN,
        'generation' => $generation,
        'provider' => $this->format->provider,
        'coverage' => $coverage,
        'baseline_digest' => $digest,
        'baseline_count' => $evidence['counts']['baseline'],
        'baseline_payload' => $baseline,
      ])->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new PersonnelGrantRefusal('collision');
    }
    $stored = $this->enrollment();
    if ($stored === NULL || $stored['generation'] !== $generation || $stored['coverage'] !== $coverage
      || !hash_equals($stored['baseline_digest'], $digest)) {
      throw new PersonnelGrantRefusal('enrollment');
    }
  }

  /**
   * Reads a recorded grant by exact native JTI.
   */
  public function find(string $jti): ?RecordedGrant {
    $this->assertTables();
    $query = $this->database->select($this->tables[self::GRANTS], 'g')->fields('g')
      ->condition('grant_key', hash('sha256', $jti));
    $row = $this->currentRead($query)->execute()->fetchAssoc();
    if ($row === FALSE) {
      return NULL;
    }
    $record = $this->recordFromRow($row);
    if ($record->grant->jti !== $jti) {
      throw new PersonnelGrantRefusal('invalid_grant');
    }
    return $record;
  }

  /**
   * Enumerates still-live ledger records independently of native file state.
   *
   * @return array<string, \Drupal\agency_workforce\PersonnelGrant\RecordedGrant>
   *   Grant rows keyed and ordered by native JTI.
   */
  public function live(int $cutoff): array {
    $this->assertTables();
    $query = $this->database->select($this->tables[self::GRANTS], 'g')->fields('g')
      ->condition('domain', GrantControl::DOMAIN)
      ->condition('expires_at', $cutoff, '>')->orderBy('jti')
      ->range(0, GrantControl::MAX_GRANTS + 1);
    $rows = $this->currentRead($query)->execute();
    $grants = [];
    foreach ($rows as $row) {
      $record = $this->recordFromRow((array) $row);
      if (isset($grants[$record->grant->jti]) || count($grants) >= GrantControl::MAX_GRANTS) {
        throw new PersonnelGrantRefusal('coverage');
      }
      $grants[$record->grant->jti] = $record;
    }
    return $grants;
  }

  /**
   * Adds immutable coordinates and verifies the stored grant.
   */
  public function append(GrantCoordinates $grant, int $generation, string $origin): void {
    $this->assertConnection($this->database);
    $this->assertTables();
    GrantControl::assertGrant($grant, $this->format);
    try {
      $this->database->insert($this->tables[self::GRANTS])->fields([
        'grant_key' => hash('sha256', $grant->jti),
        'domain' => GrantControl::DOMAIN,
        'generation' => $generation,
        'jti' => $grant->jti,
        'origin' => $origin,
        'file_uuid' => $grant->fileUuid,
        'field_key' => $grant->field,
        'grant_class' => $grant->grantClass,
        'expires_at' => $grant->expiresAt,
        'max_uses' => $grant->maxUses,
        'gate_method' => $grant->gateMethod,
      ])->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new PersonnelGrantRefusal('collision');
    }
    $record = $this->find($grant->jti);
    if ($record === NULL || !$record->matches($grant) || $record->generation !== $generation || $record->origin !== $origin) {
      throw new PersonnelGrantRefusal('invalid_grant');
    }
  }

  /**
   * Returns the stored terminal kill horizon or NULL.
   */
  public function killThrough(GrantCoordinates $grant): ?int {
    $this->assertTables();
    $query = $this->database->select($this->tables[self::TERMINAL], 't')->fields('t')
      ->condition('grant_key', hash('sha256', $grant->jti));
    $row = $this->currentRead($query)->execute()->fetchAssoc();
    if ($row === FALSE) {
      return NULL;
    }
    if (!in_array($row['disposition'], ['revoked', 'rollback'], TRUE) || (int) $row['kill_through'] < 1) {
      throw new PersonnelGrantRefusal('disposition');
    }
    return (int) $row['kill_through'];
  }

  /**
   * Appends a terminal confirmation following verified native revocation.
   */
  public function terminate(GrantCoordinates $grant, string $disposition, int $killThrough): void {
    $this->assertConnection($this->database);
    $this->assertTables();
    if (!in_array($disposition, ['revoked', 'rollback'], TRUE) || $killThrough < 1) {
      throw new PersonnelGrantRefusal('disposition');
    }
    try {
      $this->database->insert($this->tables[self::TERMINAL])->fields([
        'grant_key' => hash('sha256', $grant->jti),
        'disposition' => $disposition,
        'kill_through' => $killThrough,
      ])->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new PersonnelGrantRefusal('collision');
    }
    if ($this->killThrough($grant) !== $killThrough) {
      throw new PersonnelGrantRefusal('disposition');
    }
  }

  /**
   * Appends disposition evidence in the same transaction as native kills.
   *
   * @param int $generation
   *   The disposed Agency generation.
   * @param string $payload
   *   The canonical evidence for the completed plan.
   * @param array{preserved: int, revoked: int, already_closed: int} $counts
   *   The ordered decision totals.
   */
  public function seal(int $generation, string $payload, array $counts): string {
    $this->assertConnection($this->database);
    $this->assertTables();
    $evidence = GrantEvidence::verify($payload, 'rollback', $generation, $this->format);
    if ($counts !== $evidence['counts']) {
      throw new PersonnelGrantRefusal('disposition');
    }
    $digest = hash('sha256', $payload);
    try {
      $this->database->insert($this->tables[self::DISPOSITIONS])->fields([
        'domain' => GrantControl::DOMAIN,
        'generation' => $generation,
        'digest' => $digest,
        'payload' => $payload,
      ] + $counts)->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new PersonnelGrantRefusal('collision');
    }
    if ($this->dispositionDigest($generation) !== $digest) {
      throw new PersonnelGrantRefusal('disposition');
    }
    return $digest;
  }

  /**
   * Recomputes private disposition evidence without a live grant inventory.
   */
  public function dispositionDigest(int $generation): ?string {
    $this->assertTables();
    $query = $this->database->select($this->tables[self::DISPOSITIONS], 'd')->fields('d')
      ->condition('domain', GrantControl::DOMAIN)
      ->condition('generation', $generation);
    $row = $this->currentRead($query)->execute()->fetchAssoc();
    if ($row === FALSE) {
      return NULL;
    }
    $this->assertEvidenceDigest($row['payload'], $row['digest']);
    $evidence = GrantEvidence::verify($row['payload'], 'rollback', $generation, $this->format);
    foreach ($evidence['counts'] as $decision => $count) {
      if ($count !== (int) $row[$decision]) {
        throw new PersonnelGrantRefusal('disposition');
      }
    }
    return $row['digest'];
  }

  /**
   * Makes fenced reads current even under MySQL REPEATABLE READ.
   */
  private function currentRead(SelectInterface $query): SelectInterface {
    if ($this->database->inTransaction()) {
      $query->forUpdate();
    }
    return $query;
  }

  /**
   * Refuses missing, oversized, or inconsistent stored evidence.
   */
  private function assertEvidenceDigest(string $payload, string $digest): void {
    if (strlen($payload) > GrantControl::MAX_DECISION_BYTES || !hash_equals(hash('sha256', $payload), $digest)) {
      throw new PersonnelGrantRefusal('evidence');
    }
  }

  /**
   * Checks exact persisted coordinates without coercing textual identities.
   */
  private function recordFromRow(array $row): RecordedGrant {
    $grant = new GrantCoordinates(
      $row['jti'],
      $row['file_uuid'],
      $row['field_key'],
      $row['grant_class'],
      (int) $row['expires_at'],
      (int) $row['max_uses'],
      $row['gate_method'],
    );
    GrantControl::assertGrant($grant, $this->format);
    if ($row['domain'] !== GrantControl::DOMAIN || $row['grant_key'] !== hash('sha256', $grant->jti)
      || (int) $row['generation'] < 1 || !in_array($row['origin'], ['baseline', 'legacy', 'agency'], TRUE)
      || ($row['origin'] === 'baseline') !== ($grant->gateMethod === NULL)) {
      throw new PersonnelGrantRefusal('invalid_grant');
    }
    return new RecordedGrant($grant, (int) $row['generation'], $row['origin']);
  }

  /**
   * Refuses when Agency grant custody tables are not installed.
   */
  private function assertTables(): void {
    $schema = $this->database->schema();
    foreach ($this->tables as $table) {
      if (!$schema->tableExists($table)) {
        throw new PersonnelGrantRefusal('configuration');
      }
    }
  }

}
