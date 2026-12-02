<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Mapped commercial edits with revision exclusion and guarded persistence.
 */
final class RecordEdits {

  /**
   * Constructs a writer over explicitly mapped installed entity types.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by entity storage and required evidence.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed entity definitions and storage.
   * @param array<string, list<string>> $editable
   *   Trusted type-to-editable-field map, never supplied by request input.
   * @param \Closure $authorize
   *   Current authorization for the locked record and actor mode.
   * @param \Closure $persist
   *   Guarded save and required evidence in this connection, receiving record,
   *   operation and revision reason. Throws on failure; no external effects.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $editable,
    private readonly \Closure $authorize,
    private readonly \Closure $persist,
  ) {}

  /**
   * Locks an existing mapped record and checks its optimistic revision token.
   */
  public function lock(string $type, int $id, int $revision): ContentEntityInterface {
    if (!array_key_exists($type, $this->editable)) {
      throw new \InvalidArgumentException('Unknown CRM record type.');
    }
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Record locking requires an enclosing transaction.');
    }
    $definition = $this->entities->getDefinition($type);
    $table = $definition->getBaseTable();
    $idKey = $definition->getKey('id');
    $uuidKey = $definition->getKey('uuid');
    $revisionKey = $definition->getKey('revision');
    if (!$table || !$idKey || !$uuidKey || !$revisionKey || !$definition->getRevisionTable()) {
      throw new \LogicException('Record edits require revisioned SQL content storage.');
    }
    $query = $this->database->select($table, 'r')->fields('r', [$idKey, $uuidKey, $revisionKey])->condition($idKey, $id);
    $query->forUpdate();
    $locked = $query->execute()->fetchAssoc();
    if (!$locked) {
      throw new \InvalidArgumentException('CRM record is unavailable.');
    }
    // A locked read must not reuse a persistent pre-lock snapshot.
    $this->entities->getStorage($type)->resetCache([$id]);
    $record = $this->entities->getStorage($type)->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Record storage must return content entities.');
    }
    // A MySQL consistent read can remain older than the locking read.
    if ((int) $locked[$revisionKey] !== $revision
      || (int) $record->getRevisionId() !== $revision
      || $record->uuid() !== $locked[$uuidKey]) {
      $this->entities->getStorage($type)->resetCache([$id]);
      throw new \LogicException('This record changed. Reload before saving.');
    }
    return $record;
  }

  /**
   * Saves only mapped fields through the authorized host invariant boundary.
   */
  public function update(string $type, int $id, int $revision, array $values, bool $agent = FALSE, string $reason = ''): ContentEntityInterface {
    $transaction = $this->database->startTransaction();
    $storage = NULL;
    try {
      $record = $this->lock($type, $id, $revision);
      $storage = $this->entities->getStorage($type);
      $this->database->transactionManager()->addPostTransactionCallback(static function (bool $success) use ($storage, $id): void {
        // A caller may roll back a savepoint and still commit the root.
        $storage->resetCache([$id]);
      });
      if (!(($this->authorize)($record, $agent))) {
        throw new AccessDeniedHttpException('CRM record is not editable.');
      }
      // Validate the full field set before mutating the loaded record.
      foreach (array_keys($values) as $field) {
        if (!in_array($field, $this->editable[$type], TRUE)) {
          throw new \InvalidArgumentException('Unknown or protected CRM field.');
        }
      }
      foreach ($values as $field => $value) {
        $record->set($field, $value);
      }
      ($this->persist)($record, $agent ? 'agent_edit' : 'edit', $reason);
      IntakeTransaction::commit($transaction);
      return $record;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      $storage?->resetCache([$id]);
      throw $error;
    }
  }

}
