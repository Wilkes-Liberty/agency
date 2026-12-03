<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\CommercialRecord;
use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\agency_commercial\PipelineMigration\PipelineValues;
use Drupal\agency_commercial_contacts\CommerceRevision;
use Drupal\agency_commercial_contacts\ContactRecords;
use Drupal\agency_commercial_contacts\OrganizationRecords;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Plugin\Validation\Constraint\ValidReferenceConstraint;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\UserInterface;

/**
 * Ordinary native opportunity commands with controlled fields and references.
 *
 * Explicit composition installs this same instance as the pipeline guard.
 * Stage movement, conversion and attribution are separate controlled commands.
 */
final class OpportunityRecords implements PipelineWriteGuardInterface {

  private const TYPE = 'agency_opportunity';
  private const EDITABLE = [
    'title', 'contact', 'organization_name', 'owner_uid', 'source',
    'next_action', 'next_action_at', 'expected_close_date', 'external_keys',
    'reference_path', 'outcome_reason', 'previous_opportunity',
  ];

  /**
   * Exact transaction and callback boundary.
   */
  private readonly NativeCommandScope $scope;

  /**
   * Shared scalar and multivalue SQL verification.
   */
  private readonly NativeRecordStorage $records;

  /**
   * Exact object allowed through the current save guard.
   */
  private ?Opportunity $active = NULL;

  /**
   * Locked prior values for current policy and history verification.
   */
  private ?Opportunity $original = NULL;

  /**
   * Approved fields before later storage hooks.
   */
  private ?array $approved = NULL;

  /**
   * Exact prepared fields before storage invokes any callbacks.
   */
  private ?array $prepared = NULL;

  /**
   * Current actor binding established before callbacks.
   */
  private ?array $actor = NULL;

  /**
   * The current write runs under the installed source-worker policy.
   */
  private bool $drafting = FALSE;

  /**
   * Referenced roots and private components held unchanged through the command.
   */
  private array $references = [];

  /**
   * Selected provider identity columns, resolved before later callbacks.
   */
  private array $providerBindings = [];

  /**
   * Trusted command mode, not a field accepted from record input.
   */
  private bool $agent = FALSE;

  /**
   * The one-use storage permit was entered.
   */
  private bool $entered = FALSE;

  /**
   * External callbacks cannot borrow any write permit.
   */
  private bool $inCallback = FALSE;

  /**
   * Controlled target available only inside a stage-movement command.
   */
  private ?string $stageTarget = NULL;

  /**
   * Locked historical active stage used to qualify a holding-state exit.
   */
  private ?array $stageHistory = NULL;

  /**
   * Trusted conversion context, never accepted through ordinary field edits.
   */
  private ?int $conversionClient = NULL;

  /**
   * Exact controlled field values prepared by the conversion command.
   */
  private ?array $conversionTarget = NULL;

  /**
   * Private predecessor snapshots retained across all nested commands.
   */
  private array $conversionHistory = [];

  /**
   * Private completed-link snapshots retained across later outer callbacks.
   */
  private array $conversionLinked = [];

  /**
   * Provider-owned verifier for the exact successful issuance effect.
   */
  private ?\Closure $issuanceProof = NULL;

  /**
   * Constructs commands with explicit current record and reference policy.
   *
   * Record/root policy receives record, actor and agent flag. Private policy
   * also receives the Organization's commerce revision (NULL for other roots).
   * Owner policy receives the active owner. Metadata and required evidence
   * receive the opportunity and current actor. All callbacks share the supplied
   * connection, must not commit and must not perform external effects.
   * Provider types are an explicit allowlist of same-database content entities;
   * only identity and selected document revision ownership are read or locked.
   * Hosts still supply current provider access policy through metadata checks.
   * Optional stage movement requires the ActivityRecords instance on this exact
   * database/storage/actor/tenant context and a separate current transition
   * policy receiving record, target stage, actor and agent flag.
   * Optional conversion composes the existing preparation service and both
   * contact writers on this same context. Its independent policy receives the
   * opportunity and actor; conversion never runs in agent mode.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $account,
    private readonly string $tenantUuid,
    private readonly \Closure $authorize,
    private readonly \Closure $rootAccess,
    private readonly \Closure $privateAccess,
    private readonly \Closure $ownerEligible,
    private readonly \Closure $metadata,
    private readonly \Closure $evidence,
    private readonly array $providerTypes = [],
    private readonly ?ActivityRecords $activities = NULL,
    private readonly ?\Closure $transitionAuthorize = NULL,
    private readonly ?ConversionPreparation $conversion = NULL,
    private readonly ?ContactRecords $contacts = NULL,
    private readonly ?OrganizationRecords $organizations = NULL,
    private readonly ?\Closure $conversionAuthorize = NULL,
    private readonly ?InquiryDraftOwner $intakeOwner = NULL,
  ) {
    if (!Uuid::isValid($tenantUuid)) {
      throw new \InvalidArgumentException('pipeline_tenant_invalid');
    }
    $activities?->assertComposition($database, $entities, $account, $tenantUuid);
    $conversion?->assertComposition($database, $entities);
    $contacts?->assertComposition($database, $entities, $account, $tenantUuid);
    $organizations?->assertComposition($database, $entities, $account, $tenantUuid);
    $this->scope = new NativeCommandScope($database);
    $this->records = new NativeRecordStorage($database, $entities);
  }

  /**
   * Creates an inbound opportunity without conversion or attribution bindings.
   */
  public function create(array $values, bool $agent = FALSE): Opportunity {
    return $this->createOpportunity($values, $agent);
  }

  /**
   * Creates only a source-derived draft with explicitly mapped attribution.
   */
  public function createFromIntake(array $values, InquiryDraftOwner $intake): Opportunity {
    if ($intake !== $this->intakeOwner || ($values['source'] ?? NULL) !== 'inbound'
      || ($values['owner_uid'] ?? NULL) !== (int) $intake->current()->id()
      || !is_array($values['contact'] ?? NULL) || count($values['contact']) !== 1
      || array_diff(array_keys($values), [
        'title', 'contact', 'organization_name', 'owner_uid', 'source',
        'next_action', 'next_action_at', ...RecordSaveGuard::ATTRIBUTION['opportunity'],
      ])) {
      throw new \LogicException('pipeline_intake_unqualified');
    }
    $attribution = array_intersect_key($values, array_flip(RecordSaveGuard::ATTRIBUTION['opportunity']));
    return $this->createOpportunity(array_diff_key($values, $attribution), FALSE, TRUE, $attribution);
  }

  /**
   * Shares ordinary creation guards with the source-worker draft.
   */
  private function createOpportunity(array $values, bool $agent, bool $draft = FALSE, array $attribution = []): Opportunity {
    $this->fields($values);
    return $this->run(function () use ($values, $draft, $attribution): Opportunity {
      $record = $this->records->storage(self::TYPE)->create($values + [
        'tenant_uuid' => $this->tenantUuid,
        'stage' => 'inbound',
      ]);
      if (!$record instanceof Opportunity) {
        throw new \LogicException('pipeline_storage_invalid');
      }
      if ($draft) {
        foreach (RecordSaveGuard::ATTRIBUTION['opportunity'] as $name) {
          $record->set($name, $attribution[$name] ?? NULL);
        }
      }
      $this->persist($record, '');
      return $record;
    }, $agent, $draft);
  }

  /**
   * Edits ordinary values against the caller's selected revision token.
   */
  public function update(int $id, int $revision, array $values, bool $agent = FALSE, string $reason = ''): Opportunity {
    $this->fields($values);
    return $this->updateOpportunity($id, $revision, $values, $agent, $reason);
  }

  /**
   * Flags the selected current inbound only, preserving the existing owner.
   */
  public function flagFromIntake(int $id, int $revision, InquiryDraftOwner $intake): Opportunity {
    if ($intake !== $this->intakeOwner) {
      throw new \LogicException('pipeline_intake_unqualified');
    }
    return $this->updateOpportunity($id, $revision, [
      'next_action' => 'Review inbound draft',
      'next_action_at' => gmdate('Y-m-d\TH:i:s'),
    ], FALSE, '', TRUE);
  }

  /**
   * Persists the reviewed update under the original record lock.
   */
  private function updateOpportunity(int $id, int $revision, array $values, bool $agent, string $reason, bool $draft = FALSE): Opportunity {
    return $this->run(function () use ($id, $revision, $values, $reason, $draft): Opportunity {
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::EDITABLE],
        static fn(): bool => FALSE, static function (): void {});
      $record = $edits->lock(self::TYPE, $id, $revision);
      if (!$record instanceof Opportunity || $record->get('tenant_uuid')->value !== $this->tenantUuid) {
        throw new \LogicException('pipeline_record_unavailable');
      }
      $this->records->assertPersisted($record, $this->records->businessValues($record), $this->records->storage(self::TYPE));
      if ($draft && $record->get('stage')->value !== 'inbound') {
        throw new \LogicException('The inbound changed; retry intake.');
      }
      $this->original = clone $record;
      foreach ($values as $field => $value) {
        $record->set($field, $value);
      }
      $record->setNewRevision(TRUE);
      $this->persist($record, $reason);
      return $record;
    }, $agent, $draft);
  }

  /**
   * Moves a non-won stage with current permission and required native activity.
   */
  public function move(int $id, int $revision, string $stage, string $reason, bool $agent = FALSE): Opportunity {
    if ($this->activities === NULL || $this->transitionAuthorize === NULL) {
      throw new \LogicException('pipeline_transition_unqualified');
    }
    if (!isset(Vocabulary::STAGES[$stage]) || $stage === 'won'
      || trim($reason) === '' || mb_strlen($reason) > 1900) {
      throw new \InvalidArgumentException('pipeline_transition_invalid');
    }
    return $this->run(function () use ($id, $revision, $stage, $reason): Opportunity {
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::EDITABLE],
        static fn(): bool => FALSE, static function (): void {});
      $record = $edits->lock(self::TYPE, $id, $revision);
      if (!$record instanceof Opportunity || $record->get('tenant_uuid')->value !== $this->tenantUuid) {
        throw new \LogicException('pipeline_record_unavailable');
      }
      $this->records->assertPersisted($record, $this->records->businessValues($record), $this->records->storage(self::TYPE));
      $before = (string) $record->get('stage')->value;
      if (!isset(Vocabulary::STAGES[$before]) || $before === 'won' || $before === $stage) {
        throw new \InvalidArgumentException('pipeline_transition_invalid');
      }
      $keys = array_keys(Vocabulary::STAGES);
      $active = array_slice($keys, 0, array_search('won', $keys, TRUE));
      $from = array_search($before, $active, TRUE);
      $to = array_search($stage, $active, TRUE);
      if ($from === FALSE) {
        $query = $this->database->select('agency_opportunity_revision', 'r')->fields('r', ['revision_id', 'stage'])
          ->condition('id', $id)->condition('stage', $active, 'IN')->orderBy('revision_id', 'DESC')->range(0, 1);
        $query->forUpdate();
        $row = $query->execute()->fetchAssoc();
        if ($row) {
          $this->stageHistory = ['revision_id' => (int) $row['revision_id'], 'stage' => $row['stage']];
        }
        $from = array_search($row['stage'] ?? '', $active, TRUE);
      }
      if ($to !== FALSE && $to > ($from === FALSE ? -1 : $from) + 1) {
        throw new \InvalidArgumentException('pipeline_transition_skip');
      }
      $this->stageTarget = $stage;
      $this->original = clone $record;
      $record->set('stage', $stage)->set('outcome_reason', $reason)->setNewRevision(TRUE);
      $this->persist($record, $reason);
      return $record;
    }, $agent);
  }

  /**
   * Converts a selected SOW to an existing client and approved signed document.
   */
  public function convert(int $id, int $revision, int $clientId, int $documentId, string $request): Opportunity {
    if ($this->conversion === NULL || $this->contacts === NULL || $this->organizations === NULL || $this->conversionAuthorize === NULL) {
      throw new \LogicException('pipeline_conversion_unqualified');
    }
    return $this->run(function () use ($id, $revision, $clientId, $documentId, $request): Opportunity {
      $query = $this->database->select('agency_opportunity', 'o')->fields('o', ['revision_id'])->condition('id', $id);
      $query->forUpdate();
      $current = $query->execute()->fetchField();
      if ($current === FALSE) {
        throw new \LogicException('pipeline_record_unavailable');
      }
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::EDITABLE],
        static fn(): bool => FALSE, static function (): void {});
      $record = $edits->lock(self::TYPE, $id, (int) $current);
      if (!$record instanceof Opportunity || $record->get('tenant_uuid')->value !== $this->tenantUuid) {
        throw new \LogicException('pipeline_record_unavailable');
      }
      $values = $this->records->businessValues($record);
      $this->records->assertPersisted($record, $values, $this->records->storage(self::TYPE));
      $this->active = $record;
      $this->conversionClient = $clientId;
      $this->authorized($record);
      if ($record->get('stage')->value === 'won') {
        if ((int) $record->get('won_client')->target_id !== $clientId
          || (int) $record->get('document')->target_id !== $documentId) {
          throw new \LogicException('pipeline_conversion_conflict');
        }
        $this->prepareProviderBindings($record);
        $this->resolveReferences($record);
        foreach ($this->references as [$root, , $commerce]) {
          $link = $commerce === NULL
            ? ['id' => (int) $root->get('client_user')->target_id, 'uuid' => $root->get('client_user_uuid')->value]
            : $commerce['client_user'];
          if ($link !== ['id' => $clientId, 'uuid' => $record->get('won_client_uuid')->value]) {
            throw new \LogicException('pipeline_conversion_contact_changed');
          }
        }
        $this->assertReferencePolicies();
        $actor = $this->currentActor();
        $this->callback($record, fn() => ($this->metadata)($record, $actor));
        $this->assertConversionDocument($record);
        $this->assertProviderBindings();
        $this->assertBindings($record, FALSE);
        $this->assertReferences();
        $this->records->assertPersisted($record, $values, $this->records->storage(self::TYPE));
        return $record;
      }
      if ((int) $current !== $revision || $record->get('stage')->value !== 'sow') {
        throw new \LogicException('Reload the opportunity and complete the SOW stage before conversion.');
      }
      $this->original = clone $record;
      $client = $this->user($clientId, FALSE);
      $document = $this->callback($record, fn() => $this->conversion->documentBinding($clientId, $documentId));
      $issued = $this->callback($record, fn() => $this->conversion->prepareVerified($clientId, $documentId, $request));
      $documentRevision = $issued['revision'];
      $this->issuanceProof = $issued['verify'];
      if ($document['revision'] !== $documentRevision) {
        throw new \LogicException('pipeline_conversion_document_changed');
      }
      // Resolve and authorize both populations before performing any linkage.
      $this->resolveReferences($record);
      foreach ($this->references as [$root, $approved, $commerce]) {
        $key = $root->getEntityTypeId() . ':' . $root->id() . ':' . $root->uuid();
        $this->conversionHistory[$key] ??= [clone $root, $approved, $commerce];
      }
      foreach ($this->conversionHistory as [$root]) {
        $writer = $root->getEntityTypeId() === 'agency_organization' ? $this->organizations : $this->contacts;
        $linked = $this->callback($record, fn() => $writer->bindClient((int) $root->id(), (int) $root->getRevisionId(), $clientId,
          'Linked by operator-confirmed opportunity conversion.'));
        $linked = clone $linked;
        $this->conversionLinked[] = [$linked, $this->records->businessValues($linked),
          $linked->getEntityTypeId() === 'agency_organization' ? $this->commerce($linked) : NULL,
        ];
      }
      $this->references = [];
      $record->set('stage', 'won')->set('won_client', $clientId)->set('won_client_uuid', $client->uuid())
        ->set('document', array_diff_key($document, ['revision' => TRUE]))->set('document_revision', $documentRevision);
      $this->conversionTarget = array_intersect_key($this->records->businessValues($record), array_flip([
        'stage', 'won_client', 'won_client_uuid', 'document', 'document_revision',
      ]));
      $record->setNewRevision(TRUE);
      $this->persist($record, 'Operator confirmed executed SOW and client identity.');
      return $record;
    }, FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialRecord $record): void {
    if (!$record instanceof Opportunity || $this->active !== $record || $this->entered || $this->inCallback || $this->actor === NULL) {
      throw new \LogicException('pipeline_writer_unqualified');
    }
    $this->entered = TRUE;
    $this->scope->check(FALSE);
    if ($this->records->businessValues($record) !== $this->prepared) {
      throw new \LogicException('pipeline_prepared_values_changed');
    }
    if ($this->original !== NULL) {
      $this->authorized($this->original);
    }
    $this->authorized($record);
    $before = $record->toArray();
    $this->assertBindings($record);
    $this->callback($record, fn() => $this->validate($record));
    $this->resolveReferences($record);
    $actor = $this->currentActor();
    $this->callback($record, fn() => ($this->metadata)($record, $actor));
    if ($record->toArray() !== $before) {
      throw new \LogicException('contact_callback_changed');
    }
    $this->approved = $this->records->businessValues($record);
  }

  /**
   * Persists one permitted object and verifies evidence and actual SQL values.
   */
  private function persist(Opportunity $record, string $reason): void {
    $this->assertControlled($record);
    $this->active = $record;
    $owner = $this->user((int) $record->get('owner_uid')->value);
    $record->set('owner_uuid', $owner->uuid());
    $record->isDefaultRevision(TRUE);
    $record->setRevisionUserId($this->actor['id']);
    $record->set('revision_user_uuid', $this->actor['uuid']);
    $record->setRevisionCreationTime(time());
    $record->setRevisionLogMessage($reason);
    if ($record->isNew()) {
      $record->set('created', time());
    }
    // The previous-opportunity UUID is resolved under lock, not request input.
    $this->resolvePrevious($record);
    $this->prepareProviderBindings($record);
    $prior = $this->original === NULL ? NULL : $this->records->businessValues($this->original);
    $priorIdentity = $this->original === NULL ? NULL : [$this->original->id(), $this->original->getRevisionId()];
    $this->prepared = $this->records->businessValues($record);
    $record->save();
    $this->scope->check();
    if (!$this->entered || $this->approved === NULL) {
      throw new \LogicException('pipeline_writer_guard_missing');
    }
    $requiredActivity = $activityValues = $activityReceipt = NULL;
    if ($this->stageTarget !== NULL) {
      if ($this->activities === NULL || $this->original === NULL) {
        throw new \LogicException('pipeline_transition_unqualified');
      }
      $activity = $this->callback($record, fn() => $this->activities->append([
        'opportunity' => (int) $record->id(),
        'type' => 'note',
        'summary' => Vocabulary::STAGES[$this->original->get('stage')->value] . ' → ' . Vocabulary::STAGES[$this->stageTarget] . ': ' . $reason,
        'occurred_at' => gmdate('Y-m-d\TH:i:s'),
      ], 'transition-' . bin2hex(random_bytes(16)), $this->agent));
      if (!$activity instanceof Activity) {
        throw new \LogicException('pipeline_transition_activity_missing');
      }
      // Keep a private snapshot after the nested command's own verification.
      $requiredActivity = clone $activity;
      $activityValues = $this->records->businessValues($requiredActivity);
      $activityReceipt = (new ActivityReceipts($this->database))->read((string) $requiredActivity->get('idempotency_key')->value);
      if ($activityReceipt === NULL || $activityReceipt['activity_id'] !== (int) $requiredActivity->id()) {
        throw new \LogicException('pipeline_transition_activity_missing');
      }
    }
    $actor = $this->currentActor();
    $operation = $this->conversionClient !== NULL ? 'convert' : ($this->stageTarget === NULL ? 'edit' : 'transition');
    if ($this->drafting) {
      $operation = $this->original === NULL ? 'intake_draft' : 'intake_flag';
    }
    $this->callback($record, fn() => ($this->evidence)($record, $actor, ($this->agent ? 'agent_' : '') . $operation));
    $this->authorized($record);
    if ($this->records->businessValues($record) !== $this->approved) {
      throw new \LogicException('contact_storage_changed');
    }
    $this->assertReferencePolicies();
    $actor = $this->currentActor();
    $this->callback($record, fn() => ($this->metadata)($record, $actor));
    if ($this->conversionClient !== NULL) {
      $this->assertConversionDocument($record);
    }
    $this->assertProviderBindings();
    $this->assertBindings($record);
    $this->assertReferences();
    foreach ($this->conversionLinked as [$root, $approved, $commerce]) {
      $this->records->assertPersisted($root, $approved, $this->records->storage($root->getEntityTypeId()));
      if ($commerce !== NULL && $this->commerce($root) !== $commerce) {
        throw new \LogicException('pipeline_conversion_contact_changed');
      }
    }
    foreach ($this->conversionHistory as [$root, $approved, $commerce]) {
      $this->records->assertPersisted($root, $approved, $this->records->storage($root->getEntityTypeId()), FALSE);
      if ($commerce !== NULL && $this->commerce($root) !== $commerce) {
        throw new \LogicException('pipeline_conversion_history_changed');
      }
    }
    $storage = $this->records->storage(self::TYPE);
    $this->records->assertPersisted($record, $this->approved, $storage);
    if ($this->original !== NULL) {
      if ([$this->original->id(), $this->original->getRevisionId()] !== $priorIdentity
        || $this->records->businessValues($this->original) !== $prior) {
        throw new \LogicException('pipeline_prior_history_changed');
      }
      $this->records->assertPersisted($this->original, $prior, $storage, FALSE);
    }
    if ($this->stageHistory !== NULL) {
      $query = $this->database->select('agency_opportunity_revision', 'r')->fields('r', ['stage'])
        ->condition('id', $record->id())->condition('revision_id', $this->stageHistory['revision_id']);
      $query->forUpdate();
      if ($query->execute()->fetchField() !== $this->stageHistory['stage']) {
        throw new \LogicException('pipeline_stage_history_changed');
      }
    }
    // Later opportunity callbacks must not invalidate the required activity.
    if ($requiredActivity !== NULL) {
      $this->records->assertPersisted($requiredActivity, $activityValues, $this->records->storage('agency_activity'));
      (new ActivityReceipts($this->database))->assert($activityReceipt['request_key'], $activityReceipt['input_hash'], $activityReceipt['activity_id']);
    }
    $id = $record->id();
    $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($storage, $id): void {
      $this->records->resetCache($storage, [$id]);
    });
  }

  /**
   * Rechecks signed-document ownership and current access without reissuing.
   */
  private function assertConversionDocument(Opportunity $record): void {
    if ($this->conversion === NULL || $this->conversionClient === NULL) {
      throw new \LogicException('pipeline_conversion_unqualified');
    }
    $qualified = $this->callback($record, fn() => $this->conversion->documentProof($this->conversionClient, (int) $record->get('document')->target_id));
    if ($qualified['binding'] !== [
      'target_type' => $record->get('document')->target_type,
      'target_id' => (int) $record->get('document')->target_id,
      'target_uuid' => $record->get('document')->target_uuid,
      'revision' => (int) $record->get('document_revision')->value,
    ]) {
      throw new \LogicException('pipeline_conversion_document_changed');
    }
    $verify = $this->issuanceProof ?? $this->callback($record, fn() => $this->conversion->existingProof($qualified['profile']));
    $this->callback($record, $verify);
    // No provider callback follows this comparison: the issuance verifier may
    // not invalidate the document/profile/identity predicates just qualified.
    ($qualified['verify'])();
  }

  /**
   * Verifies current referenced roots and components after all callbacks.
   */
  private function assertReferences(): void {
    foreach ($this->references as [$root, $approved, $commerce]) {
      $this->records->assertPersisted($root, $approved, $this->records->storage($root->getEntityTypeId()));
      if ($commerce !== NULL && $this->commerce($root) !== $commerce) {
        throw new \LogicException('pipeline_reference_changed');
      }
    }
  }

  /**
   * Preserves all controlled values, including values injected by create hooks.
   */
  private function assertControlled(Opportunity $record): void {
    $assigned = [
      'id', 'revision_id', 'revision_default', 'changed', 'owner_uuid',
      'revision_user', 'revision_user_uuid', 'revision_created',
      'revision_log_message', 'previous_opportunity_uuid',
    ];
    $current = $this->records->businessValues($record);
    $prior = $this->original === NULL ? NULL : $this->records->businessValues($this->original);
    if ($prior === NULL && (!$record->isNew() || $record->id() !== NULL)) {
      throw new \LogicException('pipeline_controlled_field_changed');
    }
    foreach ($current as $name => $value) {
      if ($this->conversionTarget !== NULL && array_key_exists($name, $this->conversionTarget)) {
        if ($value !== $this->conversionTarget[$name]) {
          throw new \LogicException('pipeline_controlled_field_changed');
        }
        continue;
      }
      if (in_array($name, self::EDITABLE, TRUE) || in_array($name, $assigned, TRUE)) {
        continue;
      }
      if ($name === 'stage' && $prior !== NULL && $this->stageTarget !== NULL) {
        if ($record->get('stage')->value !== $this->stageTarget) {
          throw new \LogicException('pipeline_controlled_field_changed');
        }
        continue;
      }
      if ($prior !== NULL) {
        if ($value !== $prior[$name]) {
          throw new \LogicException('pipeline_controlled_field_changed');
        }
      }
      elseif ($name === 'tenant_uuid') {
        if ($record->get($name)->value !== $this->tenantUuid) {
          throw new \LogicException('pipeline_controlled_field_changed');
        }
      }
      elseif ($name === 'stage') {
        if ($record->get($name)->value !== 'inbound') {
          throw new \LogicException('pipeline_controlled_field_changed');
        }
      }
      elseif ($this->drafting && in_array($name, RecordSaveGuard::ATTRIBUTION['opportunity'], TRUE)) {
        continue;
      }
      elseif (!in_array($name, ['uuid', 'created'], TRUE) && !$record->get($name)->isEmpty()) {
        throw new \LogicException('pipeline_controlled_field_changed');
      }
    }
  }

  /**
   * Rechecks independent reference policy after required evidence callbacks.
   */
  private function assertReferencePolicies(): void {
    foreach ($this->references as [$root, , $commerce]) {
      $actor = $this->currentActor();
      if ($this->callback($root, fn() => $this->drafting ? $this->intakeOwner->allows($root, $actor, FALSE) : ($this->rootAccess)($root, $actor, $this->agent)) !== TRUE) {
        throw new \LogicException('pipeline_root_reference_denied');
      }
      if ($root->getEntityTypeId() !== self::TYPE
        && $this->callback($root, fn() => $this->drafting ? $this->intakeOwner->allows($root, $actor, FALSE, $commerce) : ($this->privateAccess)($root, $commerce, $actor, $this->agent)) !== TRUE) {
        throw new \LogicException('pipeline_private_reference_denied');
      }
    }
  }

  /**
   * Validates native fields without inventing amounts, dates or conversion.
   */
  private function validate(Opportunity $record): void {
    // These specific locators were independently verified by this command.
    // Native roots deliberately deny generic entity-reference selection.
    foreach ($record->validate() as $violation) {
      $field = explode('.', $violation->getPropertyPath())[0];
      if (!$violation->getConstraint() instanceof ValidReferenceConstraint
        || !in_array($field, ['previous_opportunity', 'won_client', 'revision_user'], TRUE)) {
        throw new \InvalidArgumentException('pipeline_values_invalid');
      }
    }
    if (trim((string) $record->get('title')->value) === ''
      || !isset(Vocabulary::STAGES[$record->get('stage')->value])
      || !isset(Vocabulary::SOURCES[$record->get('source')->value])) {
      throw new \InvalidArgumentException('pipeline_values_invalid');
    }
    $stage = (string) $record->get('stage')->value;
    if ($record->get('contact')->isEmpty() && trim((string) $record->get('organization_name')->value) === '') {
      throw new \InvalidArgumentException('Provide a contact or organization.');
    }
    if (!in_array($stage, ['won', 'lost', 'parked'], TRUE)
      && ($record->get('next_action')->isEmpty() || $record->get('next_action_at')->isEmpty())) {
      throw new \InvalidArgumentException('Active opportunities need a next action and date.');
    }
    if ($stage === 'parked' && $record->get('next_action_at')->isEmpty()) {
      throw new \InvalidArgumentException('Set a review date for parked opportunities.');
    }
    if (in_array($stage, ['lost', 'parked'], TRUE) && $record->get('outcome_reason')->isEmpty()) {
      throw new \InvalidArgumentException('Lost and parked opportunities require a reason.');
    }
    if (mb_strlen((string) $record->get('outcome_reason')->value) > 2000) {
      throw new \InvalidArgumentException('pipeline_values_invalid');
    }
    PipelineValues::assertDate($record->get('next_action_at')->isEmpty() ? NULL : $record->get('next_action_at')->value, FALSE);
    PipelineValues::assertDate($record->get('expected_close_date')->isEmpty() ? NULL : $record->get('expected_close_date')->value, TRUE);
    if ($stage === 'won' && ($record->get('won_client')->isEmpty() || $record->get('document')->isEmpty() || (int) $record->get('document_revision')->value < 1)) {
      throw new \InvalidArgumentException('Won requires a client and verified signed document.');
    }
  }

  /**
   * Locks every typed contact root and checks independent private access.
   */
  private function resolveReferences(Opportunity $record): void {
    $bindings = [];
    foreach ($record->get('contact') as $item) {
      if (!$item->isEmpty()) {
        $bindings[] = $item->getValue();
      }
    }
    usort($bindings, static function (array $a, array $b): int {
      return [$a['kind'], (int) $a['target_id']] <=> [$b['kind'], (int) $b['target_id']];
    });
    foreach ($bindings as $binding) {
      $type = match ($binding['kind']) {
        'person' => 'agency_commercial_contact',
        'organization' => 'agency_organization',
        default => throw new \LogicException('pipeline_reference_invalid'),
      };
      $root = $this->reference($type, (int) $binding['target_id'], $binding['target_uuid']);
      $commerce = $type === 'agency_organization' ? $this->commerce($root) : NULL;
      if ($commerce !== NULL ? $commerce['merged_into'] !== NULL : (!$root->get('merged_into_id')->isEmpty()
        || !$root->get('merged_into_kind')->isEmpty() || !$root->get('merged_into_uuid')->isEmpty())) {
        throw new \LogicException('pipeline_reference_tombstone');
      }
      $actor = $this->currentActor();
      if ($this->callback($root, fn() => $this->drafting ? $this->intakeOwner->allows($root, $actor, FALSE, $commerce) : ($this->privateAccess)($root, $commerce, $actor, $this->agent)) !== TRUE) {
        throw new \LogicException('pipeline_private_reference_denied');
      }
      $this->references[] = [$root, $this->records->businessValues($root), $commerce];
    }
  }

  /**
   * Resolves an optional prior opportunity and binds its actual UUID.
   */
  private function resolvePrevious(Opportunity $record): void {
    if ($record->get('previous_opportunity')->isEmpty()) {
      $record->set('previous_opportunity_uuid', NULL);
      return;
    }
    $id = (int) $record->get('previous_opportunity')->target_id;
    if ($id === (int) $record->id()) {
      throw new \LogicException('pipeline_reference_invalid');
    }
    $expected = NULL;
    if ($this->original !== NULL && (int) $this->original->get('previous_opportunity')->target_id === $id) {
      $expected = $this->original->get('previous_opportunity_uuid')->value;
      if (!is_string($expected) || !Uuid::isValid($expected)) {
        throw new \LogicException('pipeline_reference_invalid');
      }
    }
    $root = $this->reference(self::TYPE, $id, $expected);
    $record->set('previous_opportunity_uuid', $root->uuid());
    $this->references[] = [$root, $this->records->businessValues($root), NULL];
  }

  /**
   * Qualifies a referenced root against current locking rows and root policy.
   */
  private function reference(string $type, int $id, ?string $uuid): ContentEntityInterface {
    $definition = $this->entities->getDefinition($type, FALSE);
    if ($definition === NULL || $id < 1) {
      throw new \LogicException('pipeline_reference_invalid');
    }
    $storage = $this->records->storage($type);
    $query = $this->database->select($definition->getBaseTable(), 'r')->fields('r')->condition('id', $id);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row || $row['tenant_uuid'] !== $this->tenantUuid || ($uuid !== NULL && $row['uuid'] !== $uuid)) {
      throw new \LogicException('pipeline_reference_invalid');
    }
    $root = $this->callback($this->active, function () use ($storage, $id) {
      $storage->resetCache([$id]);
      return $storage->loadUnchanged($id);
    });
    if (!$root instanceof ContentEntityInterface || $root->uuid() !== $row['uuid'] || (int) $root->getRevisionId() !== (int) $row['revision_id']) {
      throw new \LogicException('pipeline_reference_changed');
    }
    $approved = $this->records->businessValues($root);
    $this->records->assertPersisted($root, $approved, $storage);
    $actor = $this->currentActor();
    if ($this->callback($root, fn() => $this->drafting ? $this->intakeOwner->allows($root, $actor, FALSE) : ($this->rootAccess)($root, $actor, $this->agent)) !== TRUE) {
      throw new \LogicException('pipeline_root_reference_denied');
    }
    $this->records->assertPersisted($root, $approved, $storage);
    return $root;
  }

  /**
   * Reads Organization private values without an entity-load callback.
   */
  private function commerce(ContentEntityInterface $root): array {
    if (!$this->entities->hasDefinition('agency_commercial_contact')) {
      throw new \LogicException('pipeline_private_reference_unavailable');
    }
    $query = $this->database->select('agency_organization_commerce', 'c')->fields('c')
      ->condition('organization_uuid', $root->uuid())->condition('revision_id', $root->getRevisionId());
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row || $row['organization_uuid'] !== $root->uuid()) {
      throw new \LogicException('pipeline_private_reference_unavailable');
    }
    return CommerceRevision::decode($row, TRUE);
  }

  /**
   * Resolves only explicitly allowed provider identity columns, never payloads.
   */
  private function prepareProviderBindings(Opportunity $record): void {
    foreach (['document', 'originating_content'] as $field) {
      if ($record->get($field)->isEmpty()) {
        if ($field === 'document' && !$record->get('document_revision')->isEmpty()) {
          throw new \LogicException('pipeline_provider_reference_invalid');
        }
        continue;
      }
      $binding = $record->get($field)->first()->getValue();
      $type = $binding['target_type'] ?? NULL;
      if (!is_string($type) || !in_array($type, $this->providerTypes, TRUE)
        || (int) ($binding['target_id'] ?? 0) < 1 || !Uuid::isValid($binding['target_uuid'] ?? '')) {
        throw new \LogicException('pipeline_provider_reference_invalid');
      }
      $definition = $this->callback($record, fn() => $this->entities->getDefinition($type, FALSE));
      if (!$definition instanceof ContentEntityTypeInterface || !$definition->getBaseTable()
        || !$definition->getKey('id') || !$definition->getKey('uuid')) {
        throw new \LogicException('pipeline_provider_reference_unqualified');
      }
      $selected = [
        'table' => $definition->getBaseTable(),
        'id_column' => $definition->getKey('id'),
        'uuid_column' => $definition->getKey('uuid'),
        'id' => (int) $binding['target_id'],
        'uuid' => $binding['target_uuid'],
      ];
      if ($field === 'document') {
        $revision = (int) $record->get('document_revision')->value;
        if ($revision < 1 || !$definition->isRevisionable() || !$definition->getRevisionTable()
          || !$definition->getKey('revision')) {
          throw new \LogicException('pipeline_provider_revision_unqualified');
        }
        $selected += [
          'revision_table' => $definition->getRevisionTable(),
          'revision_column' => $definition->getKey('revision'),
          'revision' => $revision,
        ];
      }
      $this->providerBindings[] = $selected;
    }
    $this->assertProviderBindings();
  }

  /**
   * Locks and verifies independent identity without invoking provider code.
   */
  private function assertProviderBindings(): void {
    foreach ($this->providerBindings as $binding) {
      $query = $this->database->select($binding['table'], 'p')->fields('p', [$binding['uuid_column']])
        ->condition($binding['id_column'], $binding['id']);
      $query->forUpdate();
      if ($query->execute()->fetchField() !== $binding['uuid']) {
        throw new \LogicException('pipeline_provider_identity_changed');
      }
      if (isset($binding['revision'])) {
        $query = $this->database->select($binding['revision_table'], 'r')->fields('r', [$binding['id_column']])
          ->condition($binding['revision_column'], $binding['revision']);
        $query->forUpdate();
        $id = $query->execute()->fetchField();
        if ($id === FALSE || (int) $id !== $binding['id']) {
          throw new \LogicException('pipeline_provider_identity_changed');
        }
      }
    }
  }

  /**
   * Checks current record policy and active owner eligibility independently.
   */
  private function authorized(Opportunity $record): void {
    $actor = $this->currentActor();
    $owner = $this->user((int) $record->get('owner_uid')->value);
    if ($record->get('tenant_uuid')->value !== $this->tenantUuid || $owner->uuid() !== $record->get('owner_uuid')->value
      || $this->callback($record, fn() => ($this->ownerEligible)($owner)) !== TRUE
      || $this->callback($record, fn() => $this->drafting ? $this->intakeOwner->allows($record, $actor, TRUE) : ($this->authorize)($record, $actor, $this->agent)) !== TRUE) {
      throw new \LogicException('pipeline_access_denied');
    }
    if ($this->stageTarget !== NULL && ($this->transitionAuthorize === NULL
      || $this->callback($record, fn() => ($this->transitionAuthorize)($record, $this->stageTarget, $actor, $this->agent)) !== TRUE)) {
      throw new \LogicException('pipeline_transition_denied');
    }
    if ($this->conversionClient !== NULL && ($this->conversionAuthorize === NULL
      || $this->callback($record, fn() => ($this->conversionAuthorize)($record, $actor)) !== TRUE)) {
      throw new \LogicException('pipeline_conversion_denied');
    }
  }

  /**
   * Callbacks cannot change passed records or borrow the active write permit.
   */
  private function callback(ContentEntityInterface $record, \Closure $operation): mixed {
    $before = $this->inCallback;
    $this->inCallback = TRUE;
    try {
      return $this->scope->callback($record, fn() => $this->scope->callback($this->active, $operation));
    }
    finally {
      $this->inCallback = $before;
    }
  }

  /**
   * Resolves identity while client policy independently governs login status.
   */
  private function user(int $id, bool $requireActive = TRUE): UserInterface {
    $load = function () use ($id, $requireActive): UserInterface {
      $storage = $this->entities->getStorage('user');
      $storage->resetCache([$id]);
      $user = $id > 0 ? $storage->loadUnchanged($id) : NULL;
      if (!$user instanceof UserInterface || ($requireActive && !$user->isActive()) || !Uuid::isValid($user->uuid())) {
        throw new \LogicException('pipeline_identity_unavailable');
      }
      return $user;
    };
    return $this->active === NULL ? $load() : $this->callback($this->active, $load);
  }

  /**
   * Refuses a changed current actor during any callback.
   */
  private function currentActor(): UserInterface {
    $actor = $this->drafting ? $this->intakeOwner->current() : $this->user((int) $this->account->id());
    if ($this->actor !== ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()]) {
      throw new \LogicException('pipeline_actor_changed');
    }
    return $actor;
  }

  /**
   * Terminal callback-free SQL checks protect current user identity bindings.
   */
  private function assertBindings(Opportunity $record, bool $revisionActor = TRUE): void {
    if (!$this->drafting && (int) $this->account->id() !== $this->actor['id']) {
      throw new \LogicException('pipeline_actor_changed');
    }
    $bindings = [
      [$this->actor['id'], $this->actor['uuid'], TRUE],
      [(int) $record->get('owner_uid')->value, $record->get('owner_uuid')->value, TRUE],
    ];
    if (!$record->get('won_client')->isEmpty()) {
      $bindings[] = [
        (int) $record->get('won_client')->target_id,
        $record->get('won_client_uuid')->value,
        FALSE,
      ];
    }
    foreach ($bindings as [$id, $uuid, $active]) {
      $query = $this->database->select('users', 'u')->fields('u', ['uuid'])->condition('u.uid', $id);
      if ($active) {
        $query->innerJoin('users_field_data', 'd', 'd.uid = u.uid');
        $query->condition('d.default_langcode', 1)->condition('d.status', 1);
      }
      $query->forUpdate();
      if ($id < 1 || $query->execute()->fetchField() !== $uuid) {
        throw new \LogicException('pipeline_identity_changed');
      }
    }
    if ($revisionActor && ((int) $record->getRevisionUserId() !== $this->actor['id'] || $record->get('revision_user_uuid')->value !== $this->actor['uuid'])) {
      throw new \LogicException('pipeline_actor_changed');
    }
  }

  /**
   * Owns one command context and preserves caller rollback.
   */
  private function run(\Closure $operation, bool $agent, bool $draft = FALSE): Opportunity {
    $storage = $this->records->storage(self::TYPE);
    try {
      return $this->scope->run(function () use ($operation, $agent, $draft): Opportunity {
        try {
          $this->drafting = $draft;
          $actor = $draft ? $this->intakeOwner->current() : $this->user((int) $this->account->id());
          $this->scope->check();
          $this->actor = ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()];
          $this->agent = $agent;
          return $operation();
        }
        finally {
          $this->active = $this->original = NULL;
          $this->actor = $this->approved = $this->prepared = NULL;
          $this->references = $this->providerBindings = [];
          $this->stageTarget = NULL;
          $this->stageHistory = NULL;
          $this->conversionClient = $this->conversionTarget = NULL;
          $this->conversionHistory = $this->conversionLinked = [];
          $this->issuanceProof = NULL;
          $this->entered = $this->agent = $this->drafting = FALSE;
        }
      });
    }
    catch (\Throwable $error) {
      $this->records->resetCache($storage);
      throw $error;
    }
  }

  /**
   * Rejects controlled state, identity, conversion and attribution input.
   */
  private function fields(array $values): void {
    if (array_diff(array_keys($values), self::EDITABLE)) {
      throw new \InvalidArgumentException('pipeline_field_not_editable');
    }
  }

}
