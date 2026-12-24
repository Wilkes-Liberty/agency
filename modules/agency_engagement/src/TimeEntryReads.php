<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Bounded current-contributor entry reads with exact historical selection.
 */
final class TimeEntryReads {

  /**
   * Constructs readers over explicit installed base-table field mappings.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared record connection.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed revisioned storage.
   * @param array $mapping
   *   Entity type and base-table engagement, contributor and voided columns.
   *   Dated pages also require an entry_date column in YYYY-MM-DD format.
   * @param \Closure $serialize
   *   Acquires the shared writer lock until root transaction completion.
   * @param \Closure $authorize
   *   Reloads current account/permission and returns the positive actor ID.
   * @param \Closure $contributor
   *   Locks and checks current engagement and contributor assignment.
   * @param \Closure $project
   *   Returns the private allowlisted projection, including host localization.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $mapping,
    private readonly \Closure $serialize,
    private readonly \Closure $authorize,
    private readonly \Closure $contributor,
    private readonly \Closure $project,
  ) {
    $keys = ['type', 'engagement', 'contributor', 'voided'];
    if (array_key_exists('entry_date', $mapping)) {
      $keys[] = 'entry_date';
    }
    foreach ($keys as $key) {
      if (!is_string($mapping[$key] ?? NULL)
        || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $mapping[$key])) {
        throw new \InvalidArgumentException('Invalid private time read mapping.');
      }
    }
    $definition = $entities->getDefinition($mapping['type']);
    if (!$definition->isRevisionable() || !$definition->getBaseTable()) {
      throw new \InvalidArgumentException('Private time reads require revisioned storage.');
    }
  }

  /**
   * Reads one entry revision only after its current ownership qualifies.
   */
  public function read(int $id, ?int $revision = NULL): array {
    if ($id < 1 || ($revision !== NULL && $revision < 1)) {
      throw new AccessDeniedHttpException();
    }
    return $this->within(function (int $actor) use ($id, $revision): array {
      $record = $this->current($id, $actor);
      $snapshot = $this->snapshot($record);
      $historical = NULL;
      if ($revision !== NULL) {
        $record = $this->revision($id, $revision);
        $historical = $this->revisionSnapshot($record);
      }
      $result = ($this->project)($record);
      $this->unchanged($id, $actor, $snapshot);
      if ($revision !== NULL && $this->revisionSnapshot($this->revision($id, $revision)) !== $historical) {
        throw new AccessDeniedHttpException();
      }
      return $result;
    });
  }

  /**
   * Lists current non-voided own entries within one assigned engagement.
   */
  public function listing(int $engagement, int $after = 0, int $limit = 50): array {
    return $this->page($engagement, $after, $limit)['entries'];
  }

  /**
   * Lists up to 100 entries, optionally within one inclusive seven-day window.
   *
   * @return array{entries: list<array>, more: bool}
   *   Use the final entry ID as the cursor when more entries are available.
   */
  public function page(int $engagement, int $after = 0, int $limit = 50, ?string $start = NULL, ?string $end = NULL): array {
    if ($engagement < 1 || $after < 0 || $limit < 1 || $limit > 100) {
      throw new \InvalidArgumentException('Invalid bounded private time page.');
    }
    $date = NULL;
    if ($start !== NULL || $end !== NULL) {
      $date = $this->mapping['entry_date'] ?? NULL;
      $utc = new \DateTimeZone('UTC');
      if ($date === NULL || $start === NULL || $end === NULL
        || !$this->validDate($start) || !$this->validDate($end)
        || $start > $end
        || (new \DateTimeImmutable($start, $utc))->diff(new \DateTimeImmutable($end, $utc))->days > 6) {
        throw new \InvalidArgumentException('Invalid private time date window.');
      }
    }
    return $this->within(function (int $actor) use ($engagement, $after, $limit, $start, $end, $date): array {
      ($this->contributor)($engagement);
      $definition = $this->entities->getDefinition($this->mapping['type']);
      $id = $definition->getKey('id');
      $query = $this->database->select($definition->getBaseTable(), 'e')->fields('e', [$id])
        ->condition($this->mapping['engagement'], $engagement)
        ->condition($this->mapping['contributor'], $actor)
        ->condition($this->mapping['voided'], 0)
        ->condition($id, $after, '>')->orderBy($id)->range(0, $limit + 1);
      if ($date !== NULL) {
        $query->fields('e', [$date])->condition($date, [$start, $end], 'BETWEEN');
      }
      $query->forUpdate();
      $rows = $query->execute()->fetchAll();
      $results = $snapshots = [];
      foreach (array_slice($rows, 0, $limit) as $row) {
        $entry = (int) $row->$id;
        $record = $this->current($entry, $actor, $engagement, TRUE);
        $snapshots[$entry] = $this->snapshot($record);
        if ($date !== NULL && ($snapshots[$entry][1][$date] !== $row->$date
          || !$this->validDate($row->$date) || $row->$date < $start || $row->$date > $end)) {
          throw new AccessDeniedHttpException();
        }
        $results[] = ($this->project)($record);
      }
      foreach ($snapshots as $entry => $snapshot) {
        $this->unchanged($entry, $actor, $snapshot, $engagement, TRUE);
      }
      ($this->contributor)($engagement);
      return ['entries' => $results, 'more' => count($rows) > $limit];
    });
  }

  /**
   * Rejects malformed or normalized dates before comparing calendar bounds.
   */
  private function validDate(string $value): bool {
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
      && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
  }

  /**
   * Serializes current authority and completes the owned read scope explicitly.
   *
   * @param \Closure(int): T $read
   *   Reads the authorized actor's records.
   *
   * @return T
   *   The completed result.
   *
   * @template T of array
   */
  private function within(\Closure $read): array {
    if ($this->database->driver() === 'mysql') {
      // Session variables do not disclose transaction-only overrides. Own the
      // root and explicitly select its isolation; refuse unverifiable nesting.
      if ($this->database->inTransaction()) {
        throw new \LogicException('Private time current reads require an owned MySQL root transaction.');
      }
      $this->database->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $transaction = $this->database->startTransaction();
    try {
      $this->requireCurrentReads();
      ($this->serialize)();
      $actor = $this->actor();
      $result = $read($actor);
      if ($this->actor() !== $actor) {
        throw new AccessDeniedHttpException();
      }
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      $this->entities->getStorage($this->mapping['type'])->resetCache();
      throw $error;
    }
  }

  /**
   * Refuses repeatable snapshots that can outlive the current writer lock.
   */
  private function requireCurrentReads(): void {
    $driver = $this->database->driver();
    $isolation = match ($driver) {
      'pgsql' => $this->database->query('SHOW transaction_isolation')->fetchField(),
      // Established for this owned root immediately before startTransaction().
      'mysql' => 'read committed',
      default => '',
    };
    $isolation = strtolower(str_replace('-', ' ', (string) $isolation));
    if (($driver === 'pgsql' && $isolation === 'read committed')
      || ($driver === 'mysql' && in_array($isolation, ['read committed', 'serializable'], TRUE))) {
      return;
    }
    throw new \LogicException('Private time needs current reads: PostgreSQL READ COMMITTED or an owned MySQL READ COMMITTED root.');
  }

  /**
   * Reloads selected history after invalidating all caches for its entity.
   */
  private function revision(int $id, int $revision): ContentEntityInterface {
    $storage = $this->entities->getStorage($this->mapping['type']);
    if (!$storage instanceof RevisionableStorageInterface) {
      throw new \LogicException('Private time storage cannot load revisions.');
    }
    $storage->resetCache([$id]);
    $record = $storage->loadRevision($revision);
    if (!$record instanceof ContentEntityInterface || (int) $record->id() !== $id) {
      throw new AccessDeniedHttpException();
    }
    return $record;
  }

  /**
   * Pins the selected revision projection and its physical revision row.
   */
  private function revisionSnapshot(ContentEntityInterface $record): array {
    $definition = $record->getEntityType();
    $query = $this->database->select($definition->getRevisionTable(), 'r')->fields('r')
      ->condition($definition->getKey('revision'), $record->getRevisionId());
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      throw new AccessDeniedHttpException();
    }
    return [$record->toArray(), $row];
  }

  /**
   * Reloads current authority without accepting an absent or changed identity.
   */
  private function actor(): int {
    $actor = ($this->authorize)();
    if (!is_int($actor) || $actor < 1) {
      throw new AccessDeniedHttpException();
    }
    return $actor;
  }

  /**
   * Locks in parent order and reloads persisted current ownership and fields.
   */
  private function current(int $id, int $actor, ?int $engagement = NULL, bool $activeOnly = FALSE): ContentEntityInterface {
    if ($this->actor() !== $actor) {
      throw new AccessDeniedHttpException();
    }
    $definition = $this->entities->getDefinition($this->mapping['type']);
    $query = $this->database->select($definition->getBaseTable(), 'e')->fields('e')
      ->condition($definition->getKey('id'), $id);
    $initial = (clone $query)->execute()->fetchAssoc();
    if (!$initial) {
      throw new AccessDeniedHttpException();
    }
    $parent = (int) $initial[$this->mapping['engagement']];
    ($this->contributor)($parent);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row || (int) $row[$this->mapping['engagement']] !== $parent
      || ($engagement !== NULL && $parent !== $engagement)
      || (int) $row[$this->mapping['contributor']] !== $actor
      || ($activeOnly && (bool) $row[$this->mapping['voided']])) {
      throw new AccessDeniedHttpException();
    }
    $storage = $this->entities->getStorage($this->mapping['type']);
    $storage->resetCache([$id]);
    $record = $storage->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new AccessDeniedHttpException();
    }
    return $record;
  }

  /**
   * Refuses a projection if its current source changed while being prepared.
   */
  private function unchanged(int $id, int $actor, array $snapshot, ?int $engagement = NULL, bool $activeOnly = FALSE): void {
    if ($this->snapshot($this->current($id, $actor, $engagement, $activeOnly)) !== $snapshot) {
      throw new AccessDeniedHttpException();
    }
  }

  /**
   * Pins both the entity projection and its current physical base-row state.
   */
  private function snapshot(ContentEntityInterface $record): array {
    $definition = $record->getEntityType();
    $query = $this->database->select($definition->getBaseTable(), 'e')->fields('e')
      ->condition($definition->getKey('id'), $record->id());
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      throw new AccessDeniedHttpException();
    }
    return [$record->toArray(), $row];
  }

}
