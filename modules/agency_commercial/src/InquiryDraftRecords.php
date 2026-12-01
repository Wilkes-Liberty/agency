<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Owns receipt-derived draft writes inside the caller's intake transaction.
 *
 * Failure modes: unmatched claims, stale state, reviewed-field injection,
 * missing references, revoked ownership and required-evidence failures.
 */
final class InquiryDraftRecords implements InquiryDraftRecordsInterface {

  /**
   * Constructs explicit storage, current owner, source and guarded-save ports.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The caller transaction connection.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed mapped entity storage.
   * @param array<string, string> $types
   *   Contact, opportunity and activity entity-type mappings.
   * @param string $claims
   *   The stored source-to-contact claim table.
   * @param array<string, list<string>> $forbidden
   *   Fields which an intake draft cannot assign, keyed by record kind.
   * @param \Closure $snapshot
   *   Reads immutable source attribution for the stored source UUID.
   * @param \Closure $ownerEligible
   *   Checks the current owner account without cached authority.
   * @param \Closure $persistGuarded
   *   Saves through required validation, revision and evidence guards.
   * @param string $nextAction
   *   The host label for reviewing an existing inbound.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $types,
    private readonly string $claims,
    private readonly array $forbidden,
    private readonly \Closure $snapshot,
    private readonly \Closure $ownerEligible,
    private readonly \Closure $persistGuarded,
    private readonly string $nextAction,
  ) {
    if (array_diff(['contact', 'opportunity', 'activity'], array_keys($types))
      || count($types) !== 3 || count(array_unique($types)) !== 3
      || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $claims)
      || trim($nextAction) === '' || mb_strlen($nextAction) > 255) {
      throw new \InvalidArgumentException('Invalid intake record mapping.');
    }
    foreach ($types as $kind => $type) {
      if (!is_string($type) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $type)
        || !isset($forbidden[$kind]) || !is_array($forbidden[$kind])) {
        throw new \InvalidArgumentException('Every intake kind requires a bounded storage contract.');
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function persist(ContentEntityInterface $record, int $owner): void {
    $this->requireTransaction();
    $kind = array_search($record->getEntityTypeId(), $this->types, TRUE);
    if (!$record->isNew() || $kind === FALSE) {
      throw new \LogicException('Intake may only append new mapped draft records.');
    }
    foreach ($this->forbidden[$kind] as $field) {
      if (!$record->get($field)->isEmpty()) {
        throw new \LogicException('Intake cannot assign identity or confirmed linkage.');
      }
    }
    if ($kind === 'opportunity' && $record->get('stage')->value !== 'inbound') {
      throw new \LogicException('Intake creates inbound drafts only.');
    }
    foreach ($record->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() === 'entity_reference') {
        foreach ($record->get($name) as $item) {
          if (!$item->isEmpty()) {
            $reference = $item->get('entity')->getValue();
            if (!$reference instanceof EntityInterface || $reference->isNew()) {
              throw new \LogicException('Draft reference is unavailable.');
            }
          }
        }
      }
    }
    if ($owner < 1 || !(($this->ownerEligible)($owner))) {
      throw new \LogicException('Draft owner is unavailable.');
    }
    ($this->persistGuarded)($record, $owner, 'intake_draft');
  }

  /**
   * {@inheritdoc}
   */
  public function attributeContact(int $id, string $sourceUuid): ContentEntityInterface {
    $record = $this->locked('contact', $id);
    $claimed = $this->database->select($this->claims, 'c')->fields('c', ['contact_id'])
      ->condition('source_uuid', $sourceUuid)->execute()->fetchField();
    if (!$claimed || (int) $claimed !== $id || !$record->get('merged_into')->isEmpty()) {
      throw new \LogicException('Attribution requires the active receipt-matched contact.');
    }
    $snapshot = ($this->snapshot)($sourceUuid);
    $touch = $snapshot['touch'] ?? NULL;
    if ($touch === []) {
      return $record;
    }
    if (!is_array($touch) || !is_int($touch['received_at'] ?? NULL)
      || !is_int($touch['submission_id'] ?? NULL) || $touch['submission_id'] < 1) {
      throw new \LogicException('Stored intake attribution is unavailable.');
    }
    $json = json_encode($touch, JSON_THROW_ON_ERROR);
    $changed = FALSE;
    if ($record->get('first_touch')->isEmpty()) {
      $record->set('first_touch', $json);
      $changed = TRUE;
    }
    $last = $record->get('last_touch')->value;
    $last = $last ? json_decode($last, TRUE, flags: JSON_THROW_ON_ERROR) : [];
    if (!$last || [$touch['received_at'], $touch['submission_id']] > [$last['received_at'], $last['submission_id']]) {
      $record->set('last_touch', $json);
      $changed = TRUE;
    }
    if ($changed) {
      ($this->persistGuarded)($record, (int) $record->get('owner')->target_id, 'intake_attribution');
    }
    return $record;
  }

  /**
   * {@inheritdoc}
   */
  public function flagInbound(int $id): ContentEntityInterface {
    $record = $this->locked('opportunity', $id);
    if ($record->get('stage')->value !== 'inbound') {
      throw new \LogicException('The inbound changed; retry intake.');
    }
    $record->set('next_action', $this->nextAction);
    $record->set('next_action_at', gmdate('Y-m-d\TH:i:s'));
    ($this->persistGuarded)($record, (int) $record->get('owner')->target_id, 'intake_flag');
    return $record;
  }

  /**
   * Refreshes the currently locked record on the caller's transaction.
   */
  private function locked(string $kind, int $id): ContentEntityInterface {
    $this->requireTransaction();
    $type = $this->types[$kind];
    $definition = $this->entities->getDefinition($type);
    $table = $definition->getBaseTable();
    $key = $definition->getKey('id');
    if (!$table || !$key || $id < 1) {
      throw new \LogicException('Intake requires mapped SQL records.');
    }
    $query = $this->database->select($table, 'r')->fields('r', [$key])->condition($key, $id);
    $query->forUpdate();
    if (!$query->execute()->fetchField()) {
      throw new \LogicException('Intake record is unavailable.');
    }
    $storage = $this->entities->getStorage($type);
    $storage->resetCache([$id]);
    $record = $storage->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Intake storage must contain content records.');
    }
    return $record;
  }

  /**
   * Keeps claim, record and required evidence in one atomic intake operation.
   */
  private function requireTransaction(): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Intake record writes require the caller transaction.');
    }
  }

}
