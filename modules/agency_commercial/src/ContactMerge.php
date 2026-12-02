<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reviewed contact merge over explicitly mapped revisioned host storage.
 */
final class ContactMerge {

  /**
   * Constructs a writer; maps and callbacks are trusted installation inputs.
   *
   * Authorization must throw unless the current operator may view/edit/merge.
   * Persistence appends a revision and required evidence on this connection.
   * The evidence callback records the completed merge without external effects.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly string $contactType,
    private readonly string $opportunityType,
    private readonly string $claimsTable,
    private readonly array $previewFields,
    private readonly \Closure $authorize,
    private readonly \Closure $persist,
    private readonly \Closure $evidence,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $claimsTable)) {
      throw new \InvalidArgumentException('Invalid contact claims table.');
    }
    foreach ([$contactType, $opportunityType] as $type) {
      $definition = $entities->getDefinition($type);
      if (!$definition instanceof ContentEntityTypeInterface || !$definition->getBaseTable() || !$definition->getRevisionTable()
        || !$definition->getKey('id') || !$definition->getKey('revision')) {
        throw new \InvalidArgumentException('Contact merge requires revisioned SQL records.');
      }
    }
  }

  /**
   * Field diff and existing revision-bound token, without changing storage.
   */
  public function preview(int $keepId, int $loseId): array {
    ($this->authorize)();
    [$keep, $lose] = $this->pair($keepId, $loseId);
    $fields = [];
    foreach ($this->previewFields as $name) {
      $fields[$name] = $name === 'address'
        ? [json_encode($keep->get($name)->getValue()), json_encode($lose->get($name)->getValue())]
        : [(string) $keep->get($name)->getString(), (string) $lose->get($name)->getString()];
    }
    return ['fields' => $fields, 'token' => self::token($keep, $lose)];
  }

  /**
   * Reparents claims/opportunities and retains the loser in one transaction.
   */
  public function execute(int $keepId, int $loseId, string $token): void {
    ($this->authorize)();
    $transaction = $this->database->startTransaction();
    $contacts = $this->entities->getStorage($this->contactType);
    $opportunities = $this->entities->getStorage($this->opportunityType);
    try {
      $this->lock($this->contactType, [$keepId, $loseId]);
      ($this->authorize)();
      $contacts->resetCache([$keepId, $loseId]);
      $keep = $contacts->loadUnchanged($keepId);
      $lose = $contacts->loadUnchanged($loseId);
      if ($keepId !== $loseId && $keep instanceof ContentEntityInterface
        && $lose instanceof ContentEntityInterface
        && (int) $lose->get('merged_into')->target_id === $keepId
        && hash_equals((string) $lose->get('merge_token')->value, $token)) {
        IntakeTransaction::commit($transaction);
        return;
      }
      [$keep, $lose] = $this->pair($keepId, $loseId);
      if (!hash_equals(self::token($keep, $lose), $token)) {
        throw new \LogicException('Contacts changed. Review the current diff.');
      }
      if (!$lose->get('client_user')->isEmpty()
        && (int) $lose->get('client_user')->target_id !== (int) $keep->get('client_user')->target_id) {
        throw new \LogicException('Keep the portal-linked contact; different portal identities cannot merge.');
      }
      $this->database->transactionManager()->addPostTransactionCallback(static function (bool $success) use ($contacts, $opportunities): void {
        // Also clears observations after a caller savepoint was rolled back.
        $contacts->resetCache();
        $opportunities->resetCache();
      });
      if ($lose->get('contact_restriction')->value === 'do_not_contact'
        && $keep->get('contact_restriction')->value !== 'do_not_contact') {
        $keep->set('contact_restriction', 'do_not_contact');
        $this->save($keep, 'edit');
      }
      $idKey = $this->entities->getDefinition($this->opportunityType)->getKey('id');
      $ids = $opportunities->getQuery()->accessCheck(FALSE)
        ->condition('contact', $loseId)->sort($idKey)->execute();
      foreach ($ids as $id) {
        $this->lock($this->opportunityType, [(int) $id]);
        $opportunities->resetCache([$id]);
        $opportunity = $opportunities->loadUnchanged($id);
        if (!$opportunity instanceof ContentEntityInterface) {
          throw new \LogicException('A referenced opportunity is unavailable.');
        }
        $references = array_map('intval', array_column($opportunity->get('contact')->getValue(), 'target_id'));
        if (!in_array($loseId, $references, TRUE)) {
          continue;
        }
        $references = array_map(static fn(int $id): int => $id === $loseId ? $keepId : $id, $references);
        $opportunity->set('contact', array_values(array_unique($references)));
        $this->save($opportunity, 'edit', 'Human contact merge.');
      }
      $this->database->update($this->claimsTable)->fields(['contact_id' => $keepId])
        ->condition('contact_id', $loseId)->execute();
      $lose->set('merged_into', $keepId)->set('merge_token', $token);
      $this->save($lose, 'merge');
      ($this->evidence)($keepId, $loseId);
      ($this->authorize)();
      IntakeTransaction::commit($transaction);
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      $contacts->resetCache();
      $opportunities->resetCache();
      throw $error;
    }
  }

  /**
   * Loads a fresh, distinct, unmerged pair after authorization.
   */
  private function pair(int $keepId, int $loseId): array {
    $storage = $this->entities->getStorage($this->contactType);
    $storage->resetCache([$keepId, $loseId]);
    $keep = $keepId > 0 ? $storage->loadUnchanged($keepId) : NULL;
    $lose = $loseId > 0 ? $storage->loadUnchanged($loseId) : NULL;
    if ($keepId === $loseId || !$keep instanceof ContentEntityInterface
      || !$lose instanceof ContentEntityInterface || !$keep->get('merged_into')->isEmpty()
      || !$lose->get('merged_into')->isEmpty()) {
      throw new \InvalidArgumentException('Choose two different active contacts.');
    }
    return [clone $keep, clone $lose];
  }

  /**
   * Locks row identifiers in stable order on the mapped storage connection.
   */
  private function lock(string $type, array $ids): void {
    $definition = $this->entities->getDefinition($type);
    $idKey = $definition->getKey('id');
    $query = $this->database->select($definition->getBaseTable(), 'r')->fields('r', [$idKey])
      ->condition($idKey, $ids, 'IN')->orderBy($idKey);
    $query->forUpdate();
    $query->execute()->fetchCol();
  }

  /**
   * Keeps the original reviewed token contract during caller adoption.
   */
  private static function token(ContentEntityInterface $keep, ContentEntityInterface $lose): string {
    return hash('sha256', implode(':', [$keep->id(), $keep->getRevisionId(), $lose->id(), $lose->getRevisionId()]));
  }

  /**
   * Refuses callback identity/field substitution and non-revision writes.
   */
  private function save(ContentEntityInterface $record, string $operation, string $reason = ''): void {
    $type = $record->getEntityTypeId();
    $id = (int) $record->id();
    $uuid = $record->uuid();
    $revision = (int) $record->getRevisionId();
    $definition = $record->getEntityType();
    if (!$definition instanceof ContentEntityTypeInterface) {
      throw new \LogicException('Contact merge requires content entity definitions.');
    }
    $ignored = array_filter([
      $definition->getKey('revision'), 'changed', 'revision_default',
      $definition->getKey('revision_translation_affected'),
      $definition->getRevisionMetadataKey('revision_user'),
      $definition->getRevisionMetadataKey('revision_created'),
      $definition->getRevisionMetadataKey('revision_log_message'),
    ]);
    $snapshot = self::reviewedValues($record, $ignored);
    ($this->persist)($record, $operation, $reason);
    if ($type !== $record->getEntityTypeId() || $id !== (int) $record->id()
      || $uuid !== $record->uuid() || $revision >= (int) $record->getRevisionId()
      || $snapshot !== self::reviewedValues($record, $ignored)) {
      throw new \LogicException('Contact merge persistence changed reviewed fields or identity.');
    }
    ($this->authorize)();
  }

  /**
   * Compares persisted values after Drupal's ordinary empty-item cleanup.
   */
  private static function reviewedValues(ContentEntityInterface $record, array $ignored): array {
    $copy = clone $record;
    foreach ($copy->getFields() as $field) {
      $field->filterEmptyItems();
    }
    return array_diff_key($copy->toArray(), array_flip($ignored));
  }

}
