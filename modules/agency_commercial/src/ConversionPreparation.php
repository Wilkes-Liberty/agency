<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\file\FileInterface;

/**
 * Qualifies existing conversion identity, agreement and account subjects.
 */
final class ConversionPreparation {

  /**
   * Constructs mapped storage and independent current authorization adapters.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared with opportunity conversion and account issuance.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed SQL entity storage.
   * @param array<string, string> $map
   *   Identity, profile and document mappings in CONVERSION_PREPARATION.md.
   * @param \Closure $identityEligible
   *   Current eligibility of a freshly locked identity entity.
   * @param \Closure $documents
   *   Identity-owned target_id/target_revision_id references.
   * @param \Closure $reachable
   *   Current private-file authorization, receiving file and identity.
   * @param \Closure $issue
   *   Account issuance with required evidence on this connection; receives the
   *   qualified profile ID and original request key. It must not commit the
   *   caller transaction.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $map,
    private readonly \Closure $identityEligible,
    private readonly \Closure $documents,
    private readonly \Closure $reachable,
    private readonly \Closure $issue,
  ) {
    foreach ([
      'identity_type', 'profile_type', 'profile_bundle', 'profile_owner_field',
      'document_type', 'document_bundle', 'document_published_field',
      'document_kind_field', 'document_file_field',
    ] as $key) {
      if (!isset($map[$key]) || !is_string($map[$key])
        || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $map[$key])) {
        throw new \InvalidArgumentException('Invalid conversion preparation mapping.');
      }
    }
  }

  /**
   * Checks current identity on exact conversion replay under the caller lock.
   */
  public function eligible(int $identityId): bool {
    $this->fence([$this->map['identity_type']]);
    return (bool) ($this->identityEligible)($this->locked($this->map['identity_type'], $identityId));
  }

  /**
   * Qualifies current sources, issues the account and returns signed revision.
   */
  public function prepare(int $identityId, int $documentId, string $request): int {
    $this->fence([$this->map['identity_type'], $this->map['profile_type'], $this->map['document_type'], 'file']);
    $identity = $this->locked($this->map['identity_type'], $identityId);
    if (!(($this->identityEligible)($identity))) {
      throw new \InvalidArgumentException('Current commercial identity is not eligible.');
    }
    $profileStorage = $this->entities->getStorage($this->map['profile_type']);
    $bundleKey = $this->entities->getDefinition($this->map['profile_type'])->getKey('bundle');
    if (!$bundleKey) {
      throw new \LogicException('Conversion profile bundle mapping is unavailable.');
    }
    $ids = $profileStorage->getQuery()->accessCheck(FALSE)
      ->condition($bundleKey, $this->map['profile_bundle'])
      ->condition($this->map['profile_owner_field'], $identityId)->range(0, 2)->execute();
    $profile = count($ids) === 1
      ? $this->locked($this->map['profile_type'], (int) reset($ids)) : NULL;
    if ($profile && ($profile->bundle() !== $this->map['profile_bundle']
      || (int) $profile->get($this->map['profile_owner_field'])->target_id !== $identityId)) {
      throw new \LogicException('The commercial profile identity changed; reload conversion.');
    }
    $document = $this->locked($this->map['document_type'], $documentId);
    $owned = FALSE;
    foreach (($this->documents)($identity) as $reference) {
      $owned = $owned || (int) ($reference['target_id'] ?? 0) === $documentId
        && (int) ($reference['target_revision_id'] ?? 0) === (int) $document->getRevisionId();
    }
    if (!$owned || $document->bundle() !== $this->map['document_bundle']
      || !(bool) $document->get($this->map['document_published_field'])->value
      || $document->get($this->map['document_kind_field'])->value !== 'sow'
      || $document->get($this->map['document_file_field'])->isEmpty()) {
      throw new \InvalidArgumentException('Choose the identity-owned, approved signed SOW document.');
    }
    $file = $this->locked('file', (int) $document->get($this->map['document_file_field'])->target_id);
    if (!$file instanceof FileInterface || !$file->isPermanent()
      || !str_starts_with($file->getFileUri(), 'private://')
      || !(($this->reachable)($file, $identity))) {
      throw new \InvalidArgumentException('Current permanent private SOW access is required.');
    }
    if (!is_string(@hash_file('sha256', $file->getFileUri()))) {
      throw new \InvalidArgumentException('Current signed SOW bytes are unavailable.');
    }
    if (!$profile) {
      throw new \LogicException('Assign exactly one existing commercial profile before conversion.');
    }
    ($this->issue)((int) $profile->id(), $request);
    return (int) $document->getRevisionId();
  }

  /**
   * Freezes source predicates, including new profile and dedicated field rows.
   *
   * Entity row locks alone do not protect owner uniqueness or field insertions.
   * This low-frequency operator command deliberately uses a conservative fence.
   */
  private function fence(array $types): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Conversion preparation requires a caller transaction.');
    }
    $driver = $this->database->driver();
    $isolation = match ($driver) {
      'pgsql' => $this->database->query('SHOW transaction_isolation')->fetchField(),
      'mysql' => $this->database->query('SELECT @@transaction_isolation')->fetchField(),
      default => '',
    };
    $isolation = strtolower(str_replace('-', ' ', (string) $isolation));
    if (($driver === 'pgsql' && $isolation !== 'read committed')
      || ($driver === 'mysql' && $isolation !== 'serializable')
      || !in_array($driver, ['pgsql', 'mysql'], TRUE)) {
      throw new \LogicException('Configure PostgreSQL READ COMMITTED or MySQL SERIALIZABLE before starting conversion.');
    }
    $tables = [];
    foreach (array_unique($types) as $type) {
      $storage = $this->entities->getStorage($type);
      if (!$storage instanceof SqlEntityStorageInterface) {
        throw new \LogicException('Conversion requires SQL source storage.');
      }
      foreach ($storage->getTableMapping()->getTableNames() as $table) {
        $tables[$table] = $table;
      }
    }
    ksort($tables, SORT_STRING);
    if ($driver === 'pgsql') {
      $names = array_map(static fn(string $table): string => '{' . $table . '}', array_values($tables));
      $this->database->query('LOCK TABLE ' . implode(', ', $names) . ' IN SHARE ROW EXCLUSIVE MODE');
      return;
    }
    // SERIALIZABLE makes subsequent entity reads current locking reads, and
    // these full-range next-key locks also exclude inserts into empty ranges.
    // Never use LOCK TABLES here: it implicitly commits a MySQL transaction.
    foreach ($tables as $table) {
      $query = $this->database->select($table, 's')->fields('s');
      $query->forUpdate();
      $query->execute();
    }
  }

  /**
   * Locks and refreshes a mapped source without completing the caller scope.
   */
  private function locked(string $type, int $id): ContentEntityInterface {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Conversion preparation requires a caller transaction.');
    }
    $definition = $this->entities->getDefinition($type);
    $table = $definition->getBaseTable();
    $key = $definition->getKey('id');
    if (!$table || !$key || $id < 1
      || $type === $this->map['document_type'] && !$definition->isRevisionable()) {
      throw new \LogicException('Conversion preparation requires mapped SQL subjects.');
    }
    $query = $this->database->select($table, 'e')->fields('e', [$key])->condition($key, $id);
    $query->forUpdate();
    if (!$query->execute()->fetchField()) {
      throw new \LogicException('Conversion subject is unavailable.');
    }
    $storage = $this->entities->getStorage($type);
    $storage->resetCache([$id]);
    $entity = $storage->loadUnchanged($id);
    if (!$entity instanceof ContentEntityInterface) {
      throw new \LogicException('Conversion storage returned an invalid subject.');
    }
    return $entity;
  }

}
