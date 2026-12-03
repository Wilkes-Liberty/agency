<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Entity\CommercialRecord;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Plugin\Validation\Constraint\ValidReferenceConstraint;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\UserInterface;

/**
 * Native append, authorized replay and revision-preserving activity correction.
 *
 * Hosts explicitly compose current record/parent policy and same-database
 * metadata/evidence callbacks. Callbacks cannot commit or perform external
 * effects.
 */
final class ActivityRecords implements PipelineWriteGuardInterface {

  private const TYPE = 'agency_activity';
  private const EDITABLE = ['kind', 'summary', 'occurred_at', 'external_reference'];

  /**
   * Exact command transaction and callback boundary.
   */
  private readonly NativeCommandScope $scope;
  /**
   * Shared scalar and revision storage verification.
   */
  private readonly NativeRecordStorage $records;
  /**
   * Original-input claim and replay receipts.
   */
  private readonly ActivityReceipts $receipts;
  /**
   * Exact object permitted through the current save guard.
   */
  private ?Activity $active = NULL;
  /**
   * Selected prior record retained for protected fields and history checks.
   */
  private ?Activity $original = NULL;
  /**
   * Immutable predecessor values and identity, captured before any callback.
   */
  private ?array $prior = NULL;
  /**
   * Current actor ID and UUID established before external callbacks.
   */
  private ?array $actor = NULL;

  /**
   * The current write runs under the installed source-worker policy.
   */
  private bool $drafting = FALSE;
  /**
   * Prepared business values before storage hooks.
   */
  private ?array $prepared = NULL;
  /**
   * Business values accepted by the one-use guard.
   */
  private ?array $approved = NULL;
  /**
   * Locked original-input receipt for this operation.
   */
  private ?array $receipt = NULL;
  /**
   * Locked opportunity parent, when the activity has that parent kind.
   */
  private ?Opportunity $parent = NULL;
  /**
   * Approved opportunity values retained through evidence callbacks.
   */
  private ?array $parentValues = NULL;
  /**
   * Immutable parent numeric locators, independent of callback-held objects.
   */
  private ?array $parentIdentity = NULL;
  /**
   * Trusted command actor mode, never supplied through entity fields.
   */
  private bool $agent = FALSE;
  /**
   * Whether the one-use storage permit has been consumed.
   */
  private bool $entered = FALSE;
  /**
   * External callbacks cannot borrow an active write permit.
   */
  private bool $inCallback = FALSE;

  /**
   * Constructs commands on the shared activity, identity and evidence database.
   *
   * Record policy receives activity, actor and agent flag. Parent policy gets
   * the opportunity or client user, actor and agent flag. Metadata receives the
   * activity and actor; required evidence additionally receives the operation.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $account,
    private readonly string $tenantUuid,
    private readonly \Closure $authorize,
    private readonly \Closure $parentAccess,
    private readonly \Closure $metadata,
    private readonly \Closure $evidence,
    private readonly ?InquiryDraftOwner $intakeOwner = NULL,
  ) {
    if (!Uuid::isValid($tenantUuid)) {
      throw new \InvalidArgumentException('pipeline_tenant_invalid');
    }
    $this->scope = new NativeCommandScope($database);
    $this->records = new NativeRecordStorage($database, $entities);
    $this->receipts = new ActivityReceipts($database);
  }

  /**
   * Refuses composition across database, storage, actor or tenant boundaries.
   */
  public function assertComposition(Connection $database, EntityTypeManagerInterface $entities, AccountProxyInterface $account, string $tenantUuid): void {
    if ($this->database !== $database || $this->entities !== $entities
      || $this->account !== $account || $this->tenantUuid !== $tenantUuid) {
      throw new \LogicException('pipeline_activity_composition_invalid');
    }
  }

  /**
   * Appends once for the actor/request, preserving original-input fingerprints.
   */
  public function append(array $input, string $request, bool $agent = FALSE): Activity {
    return $this->appendActivity($input, $request, $agent);
  }

  /**
   * Appends only a source worker's note and retains the source request key.
   */
  public function appendFromIntake(array $input, string $request, InquiryDraftOwner $intake): Activity {
    if ($intake !== $this->intakeOwner || !preg_match('/^[a-f0-9]{64}$/D', $request)
      || ($input['type'] ?? NULL) !== 'note' || array_key_exists('external_reference', $input)) {
      throw new \LogicException('activity_intake_unqualified');
    }
    $attribution = array_intersect_key($input, array_flip(RecordSaveGuard::ATTRIBUTION['activity']));
    return $this->appendActivity(array_diff_key($input, $attribution), $request, FALSE, TRUE, $attribution);
  }

  /**
   * Shares required parent, receipt and evidence checks across append callers.
   */
  private function appendActivity(array $input, string $request, bool $agent, bool $draft = FALSE, array $attribution = []): Activity {
    $values = ActivityCommandInput::values($input);
    return $this->run(function () use ($input, $request, $values, $draft, $attribution): Activity {
      $fingerprint = ActivityCommandInput::receipt($input, $this->actor['id'], $request);
      if ($draft) {
        $fingerprint = [
          'request_key' => $request,
          'input_hash' => hash('sha256', json_encode([$fingerprint['input_hash'], $attribution], JSON_THROW_ON_ERROR)),
        ];
      }
      $existing = $this->receipts->claim($fingerprint['request_key'], $fingerprint['input_hash']);
      if ($existing !== NULL) {
        $this->receipt = $existing;
        $record = $this->load($existing['activity_id']);
        $this->active = $record;
        if ((int) $record->get('created_by')->target_id !== $this->actor['id']
          || $record->get('created_by_uuid')->value !== $this->actor['uuid']
          || $record->get('idempotency_key')->value !== $fingerprint['request_key']) {
          throw new \LogicException('activity_receipt_identity_changed');
        }
        $this->approved = $this->records->businessValues($record);
        $this->resolveParent($record);
        $this->authorized($record);
        $this->callback($record, fn() => ($this->metadata)($record, $this->currentActor()));
        $this->terminal($record, FALSE);
        return $record;
      }
      // A missing copied receipt is not permission to recreate its activity.
      $query = $this->database->select('agency_activity', 'a')->fields('a', ['id'])
        ->condition('idempotency_key', $fingerprint['request_key']);
      $query->forUpdate();
      if ($query->execute()->fetchField() !== FALSE) {
        throw new \LogicException('activity_receipt_missing');
      }
      $assigned = [
        'tenant_uuid' => $this->tenantUuid,
        'owner_uid' => $this->actor['id'],
        'owner_uuid' => $this->actor['uuid'],
        'created_by' => $this->actor['id'],
        'created_by_uuid' => $this->actor['uuid'],
        'idempotency_key' => $fingerprint['request_key'],
        'created' => time(),
      ];
      if ($draft) {
        unset($assigned['owner_uid'], $assigned['owner_uuid']);
      }
      $record = $this->records->storage(self::TYPE)->create($values + $assigned);
      if (!$record instanceof Activity || !$record->isNew() || $record->id() !== NULL) {
        throw new \LogicException('activity_storage_invalid');
      }
      foreach ($assigned as $field => $value) {
        $property = $field === 'created_by' ? 'target_id' : 'value';
        if ((string) $record->get($field)->{$property} !== (string) $value) {
          throw new \LogicException('activity_controlled_field_changed');
        }
      }
      foreach (['opportunity_uuid', 'client_user_uuid', 'intake_touch', 'content_context'] as $field) {
        if (!$record->get($field)->isEmpty()) {
          throw new \LogicException('activity_controlled_field_changed');
        }
      }
      if ($draft) {
        foreach (RecordSaveGuard::ATTRIBUTION['activity'] as $name) {
          $record->set($name, $attribution[$name] ?? NULL);
        }
      }
      $this->active = $record;
      $this->receipt = $fingerprint + ['activity_id' => 0];
      $this->persist($record, '');
      $this->receipts->complete($fingerprint['request_key'], $fingerprint['input_hash'], (int) $record->id());
      $this->receipt['activity_id'] = (int) $record->id();
      $this->terminal($record, TRUE);
      return $record;
    }, $agent, $draft);
  }

  /**
   * Corrects allowed values at the selected revision with an operator reason.
   */
  public function correct(int $id, int $revision, array $input, string $reason, bool $agent = FALSE): Activity {
    if ($agent || trim($reason) === '') {
      throw new \InvalidArgumentException('activity_correction_reason_required');
    }
    $values = ActivityCommandInput::values($input, TRUE);
    return $this->run(function () use ($id, $revision, $values, $reason): Activity {
      // Discover only the key first, then consistently lock receipt before row.
      $key = $this->database->select('agency_activity', 'a')->fields('a', ['idempotency_key'])->condition('id', $id)->execute()->fetchField();
      if (is_string($key) && $key !== '') {
        $this->receipt = $this->receipts->read($key);
        if ($this->receipt === NULL || $this->receipt['activity_id'] !== $id) {
          throw new \LogicException('activity_receipt_missing');
        }
      }
      $record = $this->load($id, $revision);
      if (($record->get('idempotency_key')->value ?? '') !== ($key ?: '')) {
        throw new \LogicException('activity_receipt_changed');
      }
      $this->active = $record;
      $this->original = clone $record;
      $this->prior = [$record->id(), $record->getRevisionId(), $this->records->businessValues($record)];
      foreach ($values as $field => $value) {
        $record->set($field, $value);
      }
      $record->setNewRevision(TRUE);
      $this->persist($record, $reason);
      $this->terminal($record, TRUE);
      return $record;
    }, FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialRecord $record): void {
    if (!$record instanceof Activity || $this->active !== $record || $this->entered || $this->inCallback || $this->actor === NULL) {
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
    $this->callback($record, fn() => $this->validate($record));
    $this->callback($record, fn() => ($this->metadata)($record, $this->currentActor()));
    $this->assertBindings($record, TRUE);
    $this->approved = $this->records->businessValues($record);
  }

  /**
   * Saves one prepared object and requires transactional evidence.
   */
  private function persist(Activity $record, string $reason): void {
    if ($this->original !== NULL) {
      $prior = $this->records->businessValues($this->original);
      foreach ($this->records->businessValues($record) as $field => $value) {
        if (!in_array($field, self::EDITABLE, TRUE) && $value !== $prior[$field]) {
          throw new \LogicException('activity_controlled_field_changed');
        }
      }
    }
    $record->isDefaultRevision(TRUE);
    $record->setRevisionUserId($this->actor['id']);
    $record->set('revision_user_uuid', $this->actor['uuid']);
    $record->setRevisionCreationTime(time());
    $record->setRevisionLogMessage($reason);
    $this->resolveParent($record);
    $this->prepared = $this->records->businessValues($record);
    $record->save();
    $this->scope->check();
    if (!$this->entered || $this->approved === NULL) {
      throw new \LogicException('pipeline_writer_guard_missing');
    }
    $this->callback($record, fn() => ($this->evidence)($record, $this->currentActor(),
      $this->drafting ? 'intake_draft' : ($this->original !== NULL ? 'correct' : ($this->agent ? 'agent_activity' : 'activity'))));
    $this->authorized($record);
    $this->callback($record, fn() => ($this->metadata)($record, $this->currentActor()));
    $storage = $this->records->storage(self::TYPE);
    $id = $record->id();
    $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($storage, $id): void {
      $this->records->resetCache($storage, [$id]);
    });
  }

  /**
   * Final callback-free verification of rows, selected history and receipts.
   */
  private function terminal(Activity $record, bool $writing): void {
    if ($this->approved === NULL || $this->records->businessValues($record) !== $this->approved) {
      throw new \LogicException('contact_storage_changed');
    }
    $this->assertBindings($record, $writing);
    $storage = $this->records->storage(self::TYPE);
    $this->records->assertPersisted($record, $this->approved, $storage);
    if ($this->original !== NULL) {
      if ([$this->original->id(), $this->original->getRevisionId(), $this->records->businessValues($this->original)] !== $this->prior) {
        throw new \LogicException('activity_prior_history_changed');
      }
      $this->records->assertPersisted($this->original, $this->prior[2], $storage, FALSE);
    }
    if ($this->parent !== NULL) {
      if ([$this->parent->id(), $this->parent->getRevisionId()] !== $this->parentIdentity
        || $this->records->businessValues($this->parent) !== $this->parentValues) {
        throw new \LogicException('activity_parent_changed');
      }
      $this->records->assertPersisted($this->parent, $this->parentValues, $this->records->storage('agency_opportunity'));
    }
    if ($this->receipt !== NULL) {
      $this->receipts->assert($this->receipt['request_key'], $this->receipt['input_hash'], $this->receipt['activity_id']);
    }
    $this->scope->check();
  }

  /**
   * Loads a locked current row and refuses stale cached/consistent snapshots.
   */
  private function load(int $id, ?int $revision = NULL): Activity {
    $query = $this->database->select('agency_activity', 'a')->fields('a', ['revision_id'])->condition('id', $id);
    $query->forUpdate();
    $current = $query->execute()->fetchField();
    if ($current === FALSE) {
      throw new \LogicException('activity_record_unavailable');
    }
    $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::EDITABLE],
      static fn(): bool => FALSE, static function (): void {});
    $record = $edits->lock(self::TYPE, $id, $revision ?? (int) $current);
    $this->scope->check();
    if (!$record instanceof Activity || $record->get('tenant_uuid')->value !== $this->tenantUuid) {
      throw new \LogicException('activity_record_unavailable');
    }
    $this->records->assertPersisted($record, $this->records->businessValues($record), $this->records->storage(self::TYPE));
    return $record;
  }

  /**
   * Resolves exactly one parent, preserving existing identity bindings.
   */
  private function resolveParent(Activity $record): void {
    $opportunity = (int) $record->get('opportunity_id')->value;
    $client = (int) $record->get('client_user')->target_id;
    if (($opportunity > 0) === ($client > 0)) {
      throw new \InvalidArgumentException('activity_parent_invalid');
    }
    if ($client > 0) {
      if (!$record->get('opportunity_uuid')->isEmpty()) {
        throw new \LogicException('activity_parent_invalid');
      }
      $user = $this->user($client);
      if ($record->isNew()) {
        $record->set('client_user_uuid', $user->uuid());
      }
      elseif ($record->get('client_user_uuid')->value !== $user->uuid()) {
        throw new \LogicException('pipeline_identity_changed');
      }
      return;
    }
    if (!$record->get('client_user_uuid')->isEmpty()) {
      throw new \LogicException('activity_parent_invalid');
    }
    $storage = $this->records->storage('agency_opportunity');
    $query = $this->database->select('agency_opportunity', 'p')->fields('p')->condition('id', $opportunity);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row || $row['tenant_uuid'] !== $this->tenantUuid || (!$record->isNew() && $row['uuid'] !== $record->get('opportunity_uuid')->value)) {
      throw new \LogicException('activity_parent_invalid');
    }
    $parent = $this->callback($record, function () use ($storage, $opportunity) {
      $storage->resetCache([$opportunity]);
      return $storage->loadUnchanged($opportunity);
    });
    if (!$parent instanceof Opportunity || $parent->uuid() !== $row['uuid'] || (int) $parent->getRevisionId() !== (int) $row['revision_id']) {
      throw new \LogicException('activity_parent_changed');
    }
    $this->parent = $parent;
    $this->parentIdentity = [$parent->id(), $parent->getRevisionId()];
    $this->parentValues = $this->records->businessValues($parent);
    $this->records->assertPersisted($parent, $this->parentValues, $storage);
    if ($record->isNew()) {
      $record->set('opportunity_uuid', $parent->uuid());
    }
  }

  /**
   * Applies current record and parent policy independently on every use.
   */
  private function authorized(Activity $record): void {
    $actor = $this->currentActor();
    if ($record->get('tenant_uuid')->value !== $this->tenantUuid
      || $this->callback($record, fn() => $this->drafting ? $this->intakeOwner->allows($record, $actor, TRUE) : ($this->authorize)($record, $actor, $this->agent)) !== TRUE) {
      throw new \LogicException('pipeline_access_denied');
    }
    $parent = $this->parent ?? $this->user((int) $record->get('client_user')->target_id);
    if ($this->callback($parent, fn() => $this->drafting ? $this->intakeOwner->allows($parent, $actor, FALSE) : ($this->parentAccess)($parent, $actor, $this->agent)) !== TRUE) {
      throw new \LogicException('activity_parent_access_denied');
    }
  }

  /**
   * Checks field constraints without truncating valid historical capacity.
   */
  private function validate(Activity $record): void {
    foreach ($record->validate() as $violation) {
      $field = explode('.', $violation->getPropertyPath())[0];
      if (!$violation->getConstraint() instanceof ValidReferenceConstraint
        || !in_array($field, ['created_by', 'client_user', 'revision_user'], TRUE)) {
        throw new \InvalidArgumentException('activity_values_invalid');
      }
    }
    if (!isset(Vocabulary::ACTIVITIES[$record->get('kind')->value])
      || trim((string) $record->get('summary')->value) === '' || $record->get('occurred_at')->isEmpty()) {
      throw new \InvalidArgumentException('activity_values_invalid');
    }
  }

  /**
   * Calls external policy without allowing record mutation or permit borrowing.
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
   * Loads current identity; historical references can remain inactive.
   */
  private function user(int $id, bool $active = FALSE): UserInterface {
    $load = function () use ($id, $active): UserInterface {
      $storage = $this->entities->getStorage('user');
      $storage->resetCache([$id]);
      $user = $id > 0 ? $storage->loadUnchanged($id) : NULL;
      if (!$user instanceof UserInterface || !Uuid::isValid($user->uuid()) || ($active && !$user->isActive())) {
        throw new \LogicException('pipeline_identity_unavailable');
      }
      return $user;
    };
    return $this->active === NULL ? $load() : $this->callback($this->active, $load);
  }

  /**
   * Requires the original actor binding and current active account.
   */
  private function currentActor(): UserInterface {
    $actor = $this->drafting ? $this->intakeOwner->current() : $this->user((int) $this->account->id(), TRUE);
    if ($this->actor !== ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()]) {
      throw new \LogicException('pipeline_actor_changed');
    }
    return $actor;
  }

  /**
   * Locks and checks identities without invoking a provider callback.
   */
  private function assertBindings(Activity $record, bool $writing): void {
    if (!$this->drafting && (int) $this->account->id() !== $this->actor['id']) {
      throw new \LogicException('pipeline_actor_changed');
    }
    $bindings = [
      [$this->actor['id'], $this->actor['uuid'], TRUE],
      [(int) $record->get('created_by')->target_id, $record->get('created_by_uuid')->value, FALSE],
    ];
    // Legacy activity has no owner field. Never invent one while correcting it.
    if (!$record->get('owner_uid')->isEmpty() || !$record->get('owner_uuid')->isEmpty()) {
      $bindings[] = [(int) $record->get('owner_uid')->value, $record->get('owner_uuid')->value, FALSE];
    }
    if (!$record->get('client_user')->isEmpty()) {
      $bindings[] = [(int) $record->get('client_user')->target_id, $record->get('client_user_uuid')->value, FALSE];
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
    if ($writing && ((int) $record->getRevisionUserId() !== $this->actor['id']
      || $record->get('revision_user_uuid')->value !== $this->actor['uuid'])) {
      throw new \LogicException('pipeline_actor_changed');
    }
  }

  /**
   * Owns command state and preserves caller rollback.
   */
  private function run(\Closure $operation, bool $agent, bool $draft = FALSE): Activity {
    $storage = $this->records->storage(self::TYPE);
    try {
      return $this->scope->run(function () use ($operation, $agent, $draft): Activity {
        try {
          $this->drafting = $draft;
          $actor = $draft ? $this->intakeOwner->current() : $this->user((int) $this->account->id(), TRUE);
          $this->scope->check();
          $this->actor = ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()];
          $this->agent = $agent;
          return $operation();
        }
        finally {
          $this->active = $this->original = NULL;
          $this->parent = NULL;
          $this->actor = $this->prepared = $this->approved = $this->receipt = $this->parentValues = NULL;
          $this->prior = $this->parentIdentity = NULL;
          $this->entered = $this->agent = $this->drafting = FALSE;
        }
      });
    }
    catch (\Throwable $error) {
      $this->records->resetCache($storage);
      throw $error;
    }
  }

}
