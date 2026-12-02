<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Guards mapped commercial storage saves, including direct writes and imports.
 */
final class RecordSaveGuard {

  public const ATTRIBUTION = [
    'contact' => ['first_touch', 'last_touch'],
    'opportunity' => ['first_touch', 'converting_touch', 'content_context', 'originating_content'],
    'activity' => ['intake_touch', 'content_context'],
  ];

  /**
   * Constructs the guard with explicit current policy and evidence adapters.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection used by the enclosing entity-storage transaction.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed storage definitions.
   * @param array<string, string> $kinds
   *   Installed entity type to contact, opportunity or activity kind.
   * @param \Closure $authorize
   *   Current write access: record, agent flag and trusted draft flag.
   * @param \Closure $validate
   *   Record validation: record, agent flag and verified reference fields.
   * @param \Closure $parentAccess
   *   Current activity parent access: record, agent flag and draft flag.
   * @param \Closure $revisionReason
   *   The caller's revision reason for an activity correction.
   * @param \Closure $evidence
   *   Required transactional evidence: record and trusted operation.
   * @param array<string, list<string>> $contactMergeFields
   *   Trusted contact type to merge-edge fields. Unmapped types retain the
   *   original merged_into field; native split roots supply all edge bindings.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $kinds,
    private readonly \Closure $authorize,
    private readonly \Closure $validate,
    private readonly \Closure $parentAccess,
    private readonly \Closure $revisionReason,
    private readonly \Closure $evidence,
    private readonly array $contactMergeFields = [],
  ) {}

  /**
   * Checks one save using operation/draft context owned by its trusted adapter.
   */
  public function beforeSave(ContentEntityInterface $record, string $operation = 'edit', ?int $draftActor = NULL, int $actorId = 0): void {
    $this->kind($record);
    $original = $record->isNew() ? NULL : $this->lock($record->getEntityTypeId(), (int) $record->id());
    $this->prepare($record, $original, $operation, $draftActor, $actorId);
  }

  /**
   * Applies invariants to a command-owned record and its locked prior values.
   *
   * Component commands supply a private, non-persisted field projection. They
   * must lock and qualify its original root/component before calling here and
   * independently enforce their actual storage write permit and final checks.
   * This method grants no authority to persist a record or supplied identity.
   */
  public function prepare(ContentEntityInterface $record, ?ContentEntityInterface $original, string $operation = 'edit', ?int $draftActor = NULL, int $actorId = 0): void {
    $type = $record->getEntityTypeId();
    $kind = $this->kind($record);
    $agent = str_starts_with($operation, 'agent_');
    $draft = $draftActor !== NULL;
    if ($original !== NULL && ($original->getEntityTypeId() !== $type || $original->id() != $record->id())
      || $record->isNew() !== ($original === NULL)) {
      throw new \LogicException('Commercial original record is unavailable.');
    }
    if (($original && !(($this->authorize)($original, $agent, $draft)))
      || !(($this->authorize)($record, $agent, $draft))) {
      throw new AccessDeniedHttpException('Commercial write is not permitted.');
    }
    if ($original && (int) $record->getLoadedRevisionId() !== (int) $original->getRevisionId()) {
      throw new \LogicException('This record changed. Reload before saving.');
    }
    if ($original && $record->getEntityType()->isRevisionable()) {
      $record->setNewRevision(TRUE);
    }
    if ($original && ($original->uuid() !== $record->uuid() || $original->get('created')->value != $record->get('created')->value)) {
      throw new \LogicException('CRM identity and creation time cannot be changed.');
    }
    if (!$original) {
      $record->set('created', time());
    }
    if ($kind === 'contact') {
      if ($original && $this->isMerged($original)) {
        throw new \LogicException('Merged contacts are tombstones.');
      }
      $email = (string) $record->get('email')->value;
      $changed = !$original || $email !== (string) $original->get('email')->value;
      $record->set('email_original', $changed ? $email : ($original->get('email_original')->value ?? $email));
      $record->set('email_match_key', ContactEmail::key($email));
      $record->set('email_merge_hint', ContactEmail::hint($email));
      $record->set('mailbox_kind', ContactEmail::kind($email));
      $record->set('email', ContactEmail::key($email));
    }
    // Attribution can change only inside the receipt worker, never via edits.
    foreach (self::ATTRIBUTION[$kind] as $field) {
      $before = $original ? $original->get($field)->getValue() : [];
      if ($before != $record->get($field)->getValue()
        && !($draft && !$original)
        && !($draft && $operation === 'intake_attribution' && $kind === 'contact')) {
        throw new \LogicException('Intake attribution is server-owned and immutable.');
      }
    }
    $protected = match ($kind) {
      'opportunity' => [
        'stage',
        'won_client',
        'sow_document',
        'sow_revision',
      ],
            'contact' => array_merge(['client_user', 'merge_token'], $this->mergeFields($record)),
            'activity' => [
              'opportunity',
              'client_user',
              'created_by',
              'created',
              'idempotency_key',
            ],
    };
    if ($kind === 'activity' && !$original) {
      if (!$draft && !in_array($operation, ['activity', 'agent_activity'], TRUE)) {
        throw new \LogicException('Create activities through the activity service.');
      }
      $record->set('created_by', $draft ? $draftActor : $actorId);
      $record->set('created', time());
    }
    elseif ($kind === 'activity' && ($agent || trim((string) ($this->revisionReason)($record)) === '')) {
      throw new \LogicException('Activity corrections require an operator revision reason.');
    }
    foreach ($protected as $field) {
      $before = $original && !$original->get($field)->isEmpty() ? $original->get($field)->getValue() : [];
      $after = $record->get($field)->isEmpty() ? [] : $record->get($field)->getValue();
      if (!$original && $field === 'stage' && $record->get($field)->value === 'inbound') {
        continue;
      }
      if (!$original && $kind === 'activity') {
        continue;
      }
      if ($kind === 'opportunity' && $field === 'stage' && in_array($operation, ['transition', 'agent_transition'], TRUE)) {
        continue;
      }
      if ($operation === 'convert' && (($kind === 'opportunity' && in_array($field, [
        'stage',
        'won_client',
        'sow_document',
        'sow_revision',
      ], TRUE)) || ($kind === 'contact' && $field === 'client_user'))) {
        continue;
      }
      if ($operation === 'merge' && $kind === 'contact' && in_array($field, array_merge(['merge_token'], $this->mergeFields($record)), TRUE)) {
        continue;
      }
      if ($before != $after) {
        throw new \LogicException('Use the controlled action to change protected CRM fields.');
      }
    }
    if ($original && $kind === 'opportunity' && $original->get('stage')->value === 'won' && $operation !== 'convert') {
      foreach ([
        'stage',
        'won_client',
        'sow_document',
        'sow_revision',
      ] as $field) {
        if ($original->get($field)->getValue() != $record->get($field)->getValue()) {
          throw new \LogicException('Won identity is immutable; open a linked expansion opportunity.');
        }
      }
    }
    if ($kind === 'opportunity' && !$record->get('contact')->isEmpty()) {
      $contactIds = array_map('intval', array_column($record->get('contact')->getValue(), 'target_id'));
      sort($contactIds);
      foreach ($contactIds as $contactId) {
        $contactType = $record->getFieldDefinition('contact')->getSetting('target_type');
        if (!is_string($contactType) || ($this->kinds[$contactType] ?? NULL) !== 'contact') {
          throw new \LogicException('Commercial contact mapping is unavailable.');
        }
        $contact = $this->lock($contactType, $contactId);
        if ($this->isMerged($contact)) {
          throw new \LogicException('Choose an active contact, not a merged tombstone.');
        }
      }
    }
    ($this->validate)($record, $agent, $draft ? [
      'owner', 'contact', 'opportunity', 'client_user', 'created_by',
      'originating_content',
    ] : ($operation === 'convert' ? [
      'won_client',
      'sow_document',
      'client_user',
    ] : []));
    if ($kind === 'activity' && !(($this->parentAccess)($record, $agent, $draft))) {
      throw new AccessDeniedHttpException('Activity parent is not accessible.');
    }
    ($this->evidence)($record, $operation);
  }

  /**
   * Qualifies the mapping and transaction before any storage lookup.
   *
   * @return 'contact'|'opportunity'|'activity'
   *   The qualified commercial kind.
   */
  private function kind(ContentEntityInterface $record): string {
    $kind = $this->kinds[$record->getEntityTypeId()] ?? NULL;
    if (!in_array($kind, ['contact', 'opportunity', 'activity'], TRUE)) {
      throw new \LogicException('Commercial record mapping is unavailable.');
    }
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Commercial saves require an enclosing storage transaction.');
    }
    return $kind;
  }

  /**
   * Resolves the complete trusted merge edge for one installed contact type.
   */
  private function mergeFields(ContentEntityInterface $record): array {
    $fields = $this->contactMergeFields[$record->getEntityTypeId()] ?? ['merged_into'];
    if ($fields === [] || count(array_unique($fields)) !== count($fields)) {
      throw new \LogicException('Commercial merge mapping is unavailable.');
    }
    foreach ($fields as $field) {
      if (!is_string($field) || !$record->hasField($field)) {
        throw new \LogicException('Commercial merge mapping is unavailable.');
      }
    }
    return $fields;
  }

  /**
   * Any populated edge binding makes an ordinary contact edit unavailable.
   */
  private function isMerged(ContentEntityInterface $record): bool {
    foreach ($this->mergeFields($record) as $field) {
      if (!$record->get($field)->isEmpty()) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Holds the current mapped SQL row through the enclosing storage save.
   */
  private function lock(string $type, int $id): ContentEntityInterface {
    $definition = $this->entities->getDefinition($type);
    $table = $definition->getBaseTable();
    $key = $definition->getKey('id');
    $uuidKey = $definition->getKey('uuid');
    $revisionKey = $definition->getKey('revision');
    if (!$table || !$key || !$uuidKey) {
      throw new \LogicException('Commercial saves require mapped SQL storage.');
    }
    $fields = [$key, $uuidKey];
    if ($revisionKey) {
      $fields[] = $revisionKey;
    }
    $query = $this->database->select($table, 'r')->fields('r', $fields)->condition($key, $id);
    $query->forUpdate();
    $locked = $query->execute()->fetchAssoc();
    if (!$locked) {
      throw new \LogicException('Commercial record is unavailable.');
    }
    // loadUnchanged() can reuse persistent cache; a locked read must not.
    $storage = $this->entities->getStorage($type);
    $storage->resetCache([$id]);
    $record = $storage->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Commercial storage returned an invalid record.');
    }
    // Cache invalidation cannot advance a repeatable-read transaction snapshot.
    if ($record->uuid() !== $locked[$uuidKey]
      || ($revisionKey && (int) $record->getRevisionId() !== (int) $locked[$revisionKey])) {
      $storage->resetCache([$id]);
      throw new \LogicException('This record changed. Reload before saving.');
    }
    return $record;
  }

}
