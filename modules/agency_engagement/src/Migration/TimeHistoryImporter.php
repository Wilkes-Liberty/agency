<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Migration;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\agency_engagement\Storage\TimeStorage;
use Drupal\agency_engagement\TimeRecords;
use Drupal\agency_migrate\AuthorityRegister;
use Drupal\agency_migrate\IdentityPreservingWriter;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Imports preflighted native history only inside the real cutover fence.
 *
 * The host owns field mapping, source custody, lineage and inverse proof. This
 * narrow storage witness changes none of those and grants no general CRUD.
 */
final class TimeHistoryImporter {

  /**
   * Exact history permitted on each live connection, never a global flag.
   *
   * @var \WeakMap<\Drupal\Core\Database\Connection, array>|null
   */
  private static ?\WeakMap $active = NULL;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly IdentityPreservingWriter $writer,
    private readonly AuthorityRegister $authority,
  ) {}

  /**
   * Retains every selected revision and verifies exact replay and counters.
   */
  public function import(array $snapshot, int $generation): ContentEntityInterface {
    $this->guard($generation);
    if (isset(self::$active[$this->database])) {
      throw new \LogicException('Time history import cannot be reentered.');
    }
    $type = $snapshot['source_type'] ?? NULL;
    if (!is_string($type) || !in_array($type, TimeRecords::TYPES, TRUE)) {
      throw new \LogicException('Time history import requires a closed native type.');
    }
    $storage = $this->entities->getStorage($type);
    if (!$storage instanceof TimeStorage || $storage->importConnection() !== $this->database) {
      throw new \LogicException('Time history import requires the cutover connection.');
    }
    $history = RevisionHistorySnapshot::decode($snapshot, $storage);
    $approved = [];
    $tenant = $history[$snapshot['default_revision_id']]->get('tenant_uuid')->value;
    if (!is_string($tenant) || !Uuid::isValid($tenant)) {
      throw new \LogicException('Time history import requires an explicit tenant.');
    }
    foreach ($history as $revision => $record) {
      if ($record->get('tenant_uuid')->value !== $tenant) {
        throw new \LogicException('Time history import cannot change tenant ownership.');
      }
      $approved[$revision] = RevisionHistorySnapshot::fields($record);
    }
    $transaction = $this->database->startTransaction();
    try {
      self::$active ??= new \WeakMap();
      self::$active[$this->database] = [
        'type' => $type,
        'id' => $snapshot['id'],
        'uuid' => $snapshot['uuid'],
        'fields' => $approved,
        'guard' => fn() => $this->guard($generation),
      ];
      $result = $this->writer->mergeHistory($snapshot, $type);
      $this->guard($generation);
      if ($this->writer->captureHistory($result) !== $snapshot) {
        throw new \LogicException('Time history import changed the selected history.');
      }
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      $storage->resetCache([$snapshot['id']]);
      throw $error;
    }
    finally {
      if (self::$active !== NULL) {
        unset(self::$active[$this->database]);
      }
    }
  }

  /**
   * Binds the active cutover to the actual storage connection.
   */
  private function guard(int $generation): void {
    $this->authority->assertLockedCutover('engagement', $generation);
    $this->authority->lockOperationAuthority($this->database, 'engagement');
  }

  /**
   * Allows only a byte-equivalent detached revision from the selected history.
   *
   * FALSE means no import exists: ordinary command authorization still applies.
   */
  public static function permits(Connection $database, TimeRecord $record): bool {
    $witness = self::$active[$database] ?? NULL;
    if ($witness === NULL) {
      return FALSE;
    }
    ($witness['guard'])();
    if ($record->getEntityTypeId() !== $witness['type']
      || (int) $record->id() !== $witness['id'] || $record->uuid() !== $witness['uuid']
      || ($witness['fields'][(int) $record->getRevisionId()] ?? NULL) !== RevisionHistorySnapshot::fields($record)) {
      throw new \LogicException('Time history import attempted an unapproved revision.');
    }
    return TRUE;
  }

}
