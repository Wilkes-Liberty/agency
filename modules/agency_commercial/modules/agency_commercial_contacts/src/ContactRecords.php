<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\InquiryDraftOwner;
use Drupal\agency_commercial\NativeCommandScope;
use Drupal\agency_commercial\NativeRecordStorage;
use Drupal\agency_commercial\RecordEdits;
use Drupal\agency_commercial\RecordSaveGuard;
use Drupal\agency_commercial\RecordValidation;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\UserInterface;

/**
 * Ordinary native contact commands with exact-object guarded persistence.
 *
 * Explicit composition must install this same instance as the contact write
 * guard. It registers no default service and grants no migration authority.
 */
final class ContactRecords implements ContactWriteGuardInterface {

  /**
   * Shared native-root storage verification and cache cleanup.
   */
  private readonly NativeRecordStorage $records;

  private const TYPE = 'agency_commercial_contact';

  private const EDITABLE = [
    'label', 'organization_name', 'email', 'phone', 'address',
    'owner', 'source', 'contact_restriction',
  ];

  /**
   * Exact object owned by the current command, never input metadata.
   */
  private ?CommercialContact $active = NULL;

  /**
   * Prevents recursive use of a permit while storage invokes the save guard.
   */
  private bool $entered = FALSE;

  /**
   * Normalized field values approved before later storage hooks.
   */
  private ?array $approved = NULL;

  /**
   * Guard for the command's unchanged enclosing transaction.
   */
  private readonly NativeCommandScope $scope;

  /**
   * Login state qualified by the explicit client policy for this linkage.
   */
  private ?bool $clientActive = NULL;

  /**
   * Current actor identity bound before storage callbacks.
   *
   * @var array{id: int, uuid: string}|null
   */
  private ?array $actor = NULL;

  /**
   * The current write runs under the installed source-worker policy.
   */
  private bool $drafting = FALSE;

  /**
   * Trusted command mode passed to current authorization policy.
   */
  private bool $agent = FALSE;

  /**
   * Controlled client linkage is separate from ordinary field edits.
   */
  private bool $binding = FALSE;

  /**
   * Enables only the independently authorized contact retirement operation.
   */
  private bool $retiring = FALSE;

  /**
   * Builds commands over installed native storage and explicit current policy.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by storage, identity reservations and evidence.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed storage and current identity lookups.
   * @param \Drupal\Core\Session\AccountProxyInterface $account
   *   Current authenticated actor, never supplied in request values.
   * @param string $tenantUuid
   *   Trusted installation tenant binding.
   * @param \Drupal\agency_commercial\RecordValidation $validation
   *   Contact validation with current owner eligibility and reference policy.
   * @param \Closure $authorize
   *   Current authorization for record, actor and agent mode; returns bool.
   * @param \Closure $evidence
   *   Required same-transaction evidence for record, actor and operation.
   * @param \Closure|null $bindingAuthorize
   *   Optional current linkage policy receiving record, client and actor.
   * @param \Closure|null $clientEligible
   *   Optional eligibility policy for the fresh existing client identity.
   * @param \Closure|null $mergeAuthorize
   *   Optional current operator retirement policy for record and actor.
   * @param \Drupal\agency_commercial\InquiryDraftOwner|null $intakeOwner
   *   Optional installed automatic intake owner and source scope.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $account,
    private readonly string $tenantUuid,
    private readonly RecordValidation $validation,
    private readonly \Closure $authorize,
    private readonly \Closure $evidence,
    private readonly ?\Closure $bindingAuthorize = NULL,
    private readonly ?\Closure $clientEligible = NULL,
    private readonly ?\Closure $mergeAuthorize = NULL,
    private readonly ?InquiryDraftOwner $intakeOwner = NULL,
  ) {
    $this->records = new NativeRecordStorage($database, $entities);
    $this->scope = new NativeCommandScope($database);
    if (!Uuid::isValid($tenantUuid)) {
      throw new \InvalidArgumentException('contact_tenant_invalid');
    }
  }

  /**
   * Retires the selected current person after the coordinator moves links.
   */
  public function retireForMerge(int $id, int $revision, array $survivor, string $token): CommercialContact {
    if ($this->mergeAuthorize === NULL) {
      throw new \LogicException('contact_merge_unqualified');
    }
    return $this->run(function () use ($id, $revision, $survivor, $token): CommercialContact {
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::EDITABLE],
        static fn(): bool => FALSE, static function (): void {});
      $record = $edits->lock(self::TYPE, $id, $revision);
      if (!$record instanceof CommercialContact || !$this->authorized($record)) {
        throw new \LogicException('contact_merge_denied');
      }
      $previous = clone $record;
      $prior = $this->records->businessValues($previous);
      $this->records->assertPersisted($previous, $prior, $this->storage());
      $this->retiring = TRUE;
      ContactRetirement::apply($record, $survivor, $token);
      $this->persist($record, 'Reviewed contact merge.');
      $this->records->assertPersisted($previous, $prior, $this->storage(), FALSE);
      return $record;
    }, FALSE);
  }

  /**
   * Creates a person-shaped contact without client, Person or merge bindings.
   */
  public function create(array $values, bool $agent = FALSE): CommercialContact {
    return $this->createContact($values, $agent);
  }

  /**
   * Creates a person from the installed source worker's restricted inputs.
   */
  public function createFromIntake(array $values, InquiryDraftOwner $intake): CommercialContact {
    if ($intake !== $this->intakeOwner || ($values['source'] ?? NULL) !== 'inbound'
      || ($values['owner'] ?? NULL) !== (int) $intake->current()->id()
      || array_diff(array_keys($values), ['label', 'organization_name', 'email', 'owner', 'source'])) {
      throw new \LogicException('contact_intake_unqualified');
    }
    return $this->createContact($values, FALSE, TRUE);
  }

  /**
   * Reuses the ordinary storage and validation guards for both creation paths.
   */
  private function createContact(array $values, bool $agent, bool $draft = FALSE): CommercialContact {
    $this->fields($values);
    return $this->run(function () use ($values): CommercialContact {
      $record = $this->storage()->create($values + ['tenant_uuid' => $this->tenantUuid]);
      if (!$record instanceof CommercialContact) {
        throw new \LogicException('contact_storage_invalid');
      }
      $this->persist($record, '');
      return $record;
    }, $agent, $draft);
  }

  /**
   * Refuses a conversion coordinator with a different transactional context.
   */
  public function assertComposition(Connection $database, EntityTypeManagerInterface $entities, AccountProxyInterface $account, string $tenantUuid): void {
    if ($database !== $this->database || $entities !== $this->entities
      || $account !== $this->account || $tenantUuid !== $this->tenantUuid) {
      throw new \LogicException('contact_composition_mismatch');
    }
  }

  /**
   * Updates allowed ordinary fields against the caller's current revision.
   */
  public function update(int $id, int $revision, array $values, bool $agent = FALSE, string $reason = ''): CommercialContact {
    $this->fields($values);
    return $this->updateContact($id, $revision, $values, $agent, $reason);
  }

  /**
   * Updates only first and last attribution from the installed source worker.
   */
  public function attributeFromIntake(int $id, int $revision, array $values, InquiryDraftOwner $intake): CommercialContact {
    if ($intake !== $this->intakeOwner || !$values || array_diff(array_keys($values), RecordSaveGuard::ATTRIBUTION['contact'])) {
      throw new \LogicException('contact_intake_unqualified');
    }
    return $this->updateContact($id, $revision, $values, FALSE, '', TRUE);
  }

  /**
   * Preserves the locked predecessor and applies the selected field update.
   */
  private function updateContact(int $id, int $revision, array $values, bool $agent, string $reason, bool $draft = FALSE): CommercialContact {
    return $this->run(function () use ($id, $revision, $values, $reason): CommercialContact {
      $this->storage();
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::EDITABLE],
        fn(ContentEntityInterface $record): bool => $record instanceof CommercialContact && $this->authorized($record),
        function (ContentEntityInterface $record, string $operation, string $reason): void {
          if (!$record instanceof CommercialContact) {
            throw new \LogicException('contact_storage_invalid');
          }
          $this->persist($record, $reason);
        });
      // The command owns its transaction and cache cleanup. Reuse the locking
      // read without adding RecordEdits' separate post-commit callback.
      $record = $edits->lock(self::TYPE, $id, $revision);
      if (!$record instanceof CommercialContact) {
        throw new \LogicException('contact_storage_invalid');
      }
      // Keep this predecessor private: no adapter receives the snapshot object.
      $previous = clone $record;
      $prior = $this->records->businessValues($previous);
      $this->records->assertPersisted($previous, $prior, $this->storage());
      if (!$this->authorized($record)) {
        throw new \LogicException('CRM record is not editable.');
      }
      foreach ($values as $field => $value) {
        $record->set($field, $value);
      }
      $this->persist($record, $reason);
      $this->records->assertPersisted($previous, $prior, $this->storage(), FALSE);
      return $record;
    }, $agent, $draft);
  }

  /**
   * Links an eligible existing client without issuing accounts or access.
   */
  public function bindClient(int $id, int $revision, int $clientId, string $reason): CommercialContact {
    if ($this->bindingAuthorize === NULL || $this->clientEligible === NULL) {
      throw new \LogicException('contact_binding_unqualified');
    }
    if (trim($reason) === '' || mb_strlen($reason) > 2000) {
      throw new \InvalidArgumentException('contact_binding_reason_required');
    }
    return $this->run(function () use ($id, $revision, $clientId, $reason): CommercialContact {
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::EDITABLE],
        static fn(): bool => FALSE, static function (): void {});
      $record = $edits->lock(self::TYPE, $id, $revision);
      if (!$record instanceof CommercialContact) {
        throw new \LogicException('contact_storage_invalid');
      }
      $previous = clone $record;
      $prior = $this->records->businessValues($previous);
      $this->records->assertPersisted($previous, $prior, $this->storage());
      $this->binding = TRUE;
      $client = $this->scope->callback($record, fn() => $this->bindingClient($record, $clientId));
      if (!$record->get('client_user')->isEmpty() || !$record->get('client_user_uuid')->isEmpty()) {
        if ((int) $record->get('client_user')->target_id !== $clientId || $record->get('client_user_uuid')->value !== $client->uuid()) {
          throw new \LogicException('contact_client_conflict');
        }
        $this->assertBindings($record, FALSE);
        $this->records->assertPersisted($record, $prior, $this->storage());
        return $record;
      }
      $record->set('client_user', $clientId)->set('client_user_uuid', $client->uuid());
      $this->persist($record, $reason);
      $approved = $this->records->businessValues($record);
      $this->scope->callback($record, fn() => $this->bindingClient($record, $clientId));
      $this->assertBindings($record);
      $this->records->assertPersisted($record, $approved, $this->storage());
      $this->records->assertPersisted($previous, $prior, $this->storage(), FALSE);
      return $record;
    }, FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialContact $record): void {
    if ($this->active !== $record || $this->entered || $this->actor === NULL) {
      throw new \LogicException('contact_writer_unqualified');
    }
    $this->entered = TRUE;
    $this->scope->check(FALSE);
    $guard = new RecordSaveGuard($this->database, $this->entities, [self::TYPE => 'contact'],
      fn(CommercialContact $target): bool => $this->authorized($target),
      function (CommercialContact $target, bool $agent, array $references): void {
        if (!$target->get('client_user')->isEmpty()) {
          // A command may preserve a verified, currently inaccessible client.
          // Core's generic selector must not reinterpret the stored binding.
          $this->assertClient($target);
          $references[] = 'client_user';
        }
        $this->scope->callback($target, fn() => $this->validation->validate($target, $agent, $references));
      },
      static fn(): bool => FALSE,
      static fn(CommercialContact $target): string => (string) $target->get('revision_log_message')->value,
      function (CommercialContact $target, string $operation): void {
        $actor = $this->currentActor();
        $this->scope->callback($target, fn() => ($this->evidence)($target, $actor, $operation));
      },
      [self::TYPE => ['merged_into_id', 'merged_into_kind', 'merged_into_uuid']]);
    $operation = $this->retiring ? 'merge' : ($this->binding ? 'convert' : ($this->agent ? 'agent_edit' : 'edit'));
    if ($this->drafting) {
      $operation = $record->isNew() ? 'intake_draft' : 'intake_attribution';
    }
    $guard->beforeSave($record, $operation, $this->drafting ? $this->actor['id'] : NULL, $this->actor['id']);
    $this->scope->check(FALSE);
    $this->assertBindings($record);
    $this->approved = $this->records->businessValues($record);
  }

  /**
   * Sets verified bindings and exposes one exact object to the storage guard.
   */
  private function persist(CommercialContact $record, string $reason): void {
    if ($this->active !== NULL || $this->actor === NULL) {
      throw new \LogicException('contact_writer_reentrant');
    }
    $owner = $this->user((int) $record->get('owner')->target_id);
    $record->set('owner_uuid', $owner->uuid());
    $record->set('revision_user', $this->actor['id']);
    $record->set('revision_user_uuid', $this->actor['uuid']);
    $record->set('revision_created', time());
    $record->set('revision_log_message', $reason);
    $this->active = $record;
    $this->entered = FALSE;
    $this->approved = NULL;
    try {
      $storage = $this->storage();
      $record->save();
      $this->scope->check(FALSE);
      if (!$this->guardEntered()) {
        throw new \LogicException('contact_writer_guard_missing');
      }
      $approved = $this->approvedValues();
      if ($this->records->businessValues($record) !== $approved) {
        throw new \LogicException('contact_storage_changed');
      }
      $this->assertBindings($record);
      $this->records->assertPersisted($record, $approved, $storage);
      $id = $record->id();
      $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($storage, $id): void {
        $this->records->resetCache($storage, [$id]);
      });
    }
    finally {
      $this->active = NULL;
      $this->entered = FALSE;
      $this->approved = NULL;
    }
  }

  /**
   * Reads state changed by storage callbacks during save.
   */
  private function guardEntered(): bool {
    return $this->entered;
  }

  /**
   * Retrieves approval populated by the storage guard callback.
   */
  private function approvedValues(): array {
    if ($this->approved === NULL) {
      throw new \LogicException('contact_writer_guard_missing');
    }
    return $this->approved;
  }

  /**
   * Requires shared allocation on this exact connection.
   */
  private function storage(): SharedIdentityStorage {
    return $this->records->storage(self::TYPE);
  }

  /**
   * Callback-free locking reads verify the final actor and owner bindings.
   */
  private function assertBindings(CommercialContact $record, bool $revisionActor = TRUE): void {
    $this->assertClient($record);
    if ($this->actor === NULL || (!$this->drafting && (int) $this->account->id() !== $this->actor['id'])) {
      throw new \LogicException('contact_actor_changed');
    }
    foreach ([
      [$this->actor['id'], $this->actor['uuid']],
      [(int) $record->get('owner')->target_id, (string) $record->get('owner_uuid')->value],
    ] as [$id, $uuid]) {
      $query = $this->database->select('users', 'u')->fields('u', ['uuid'])->condition('u.uid', $id);
      $query->innerJoin('users_field_data', 'd', 'd.uid = u.uid');
      $query->condition('d.default_langcode', 1)->condition('d.status', 1);
      $query->forUpdate();
      if ($id < 1 || $query->execute()->fetchField() !== $uuid) {
        throw new \LogicException('contact_identity_changed');
      }
    }
    if ($revisionActor && ((int) $record->get('revision_user')->target_id !== $this->actor['id']
      || $record->get('revision_user_uuid')->value !== $this->actor['uuid'])) {
      throw new \LogicException('contact_actor_changed');
    }
  }

  /**
   * Retains client identity without granting access or reactivating it.
   */
  private function assertClient(CommercialContact $record): void {
    if ($record->get('client_user')->isEmpty() && $record->get('client_user_uuid')->isEmpty()) {
      return;
    }
    $id = (int) $record->get('client_user')->target_id;
    $query = $this->database->select('users', 'u')->fields('u', ['uuid'])->condition('u.uid', $id);
    if ($this->binding) {
      $query->innerJoin('users_field_data', 'd', 'd.uid = u.uid');
      $query->condition('d.default_langcode', 1)->condition('d.status', (int) $this->clientActive);
    }
    $query->forUpdate();
    if ($id < 1 || $query->execute()->fetchField() !== $record->get('client_user_uuid')->value) {
      throw new \LogicException('contact_client_identity_changed');
    }
  }

  /**
   * Checks independent current linkage permission and eligible client policy.
   */
  private function bindingClient(CommercialContact $record, int $clientId): UserInterface {
    if (!$this->authorized($record)) {
      throw new \LogicException('contact_binding_denied');
    }
    foreach (['merged_into_id', 'merged_into_kind', 'merged_into_uuid'] as $field) {
      if (!$record->get($field)->isEmpty()) {
        throw new \LogicException('Merged contacts are tombstones.');
      }
    }
    $client = $this->scope->callback($record, fn() => $this->user($clientId, FALSE));
    $this->clientActive ??= $client->isActive();
    if ($this->clientActive !== $client->isActive()) {
      throw new \LogicException('contact_client_identity_changed');
    }
    $actor = $this->currentActor();
    $allowed = $this->scope->callback($record, fn() => $this->scope->callback($client,
      fn(): bool => $this->bindingAuthorize !== NULL && $this->clientEligible !== NULL
        && ($this->clientEligible)($client) === TRUE
        && ($this->bindingAuthorize)($record, $client, $actor) === TRUE));
    if (!$allowed) {
      throw new \LogicException('contact_binding_denied');
    }
    return $client;
  }

  /**
   * Verifies tenant, current actor and owner binding before current policy.
   */
  private function authorized(CommercialContact $record): bool {
    if ((string) $record->get('tenant_uuid')->value !== $this->tenantUuid) {
      return FALSE;
    }
    $actor = $this->currentActor();
    $owner = $this->user((int) $record->get('owner')->target_id);
    if ($owner->uuid() !== $record->get('owner_uuid')->value) {
      throw new \LogicException('contact_owner_identity_changed');
    }
    if ($this->drafting) {
      return $record->get('merged_into_id')->isEmpty()
        && $this->scope->callback($record, fn() => $this->intakeOwner->allows($record, $actor, TRUE));
    }
    if ($this->retiring && $this->mergeAuthorize !== NULL) {
      $active = ContactRetirement::activeShape($record);
      return $this->scope->callback($record, fn() => $this->scope->callback($active,
        fn() => ($this->mergeAuthorize)($record, $actor) === TRUE && ($this->authorize)($active, $actor, FALSE) === TRUE));
    }
    return $this->scope->callback($record, fn() => ($this->authorize)($record, $actor, $this->agent)) === TRUE;
  }

  /**
   * Resolves identity while client policy independently governs login status.
   */
  private function user(int $id, bool $requireActive = TRUE): UserInterface {
    $storage = $this->entities->getStorage('user');
    $storage->resetCache([$id]);
    $user = $id > 0 ? $storage->loadUnchanged($id) : NULL;
    if (!$user instanceof UserInterface || ($requireActive && !$user->isActive()) || !Uuid::isValid($user->uuid())) {
      throw new \LogicException('contact_identity_unavailable');
    }
    return $user;
  }

  /**
   * Rejects changes to the authenticated identity during the command.
   */
  private function currentActor(): UserInterface {
    $actor = $this->drafting ? $this->intakeOwner->current() : $this->user((int) $this->account->id());
    if ($this->actor !== ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()]) {
      throw new \LogicException('contact_actor_changed');
    }
    return $actor;
  }

  /**
   * Owns actor context while the shared scope preserves the caller transaction.
   */
  private function run(\Closure $operation, bool $agent, bool $draft = FALSE): CommercialContact {
    $storage = $this->storage();
    try {
      return $this->scope->run(function () use ($operation, $agent, $draft): CommercialContact {
        try {
          $this->drafting = $draft;
          $actor = $draft ? $this->intakeOwner->current() : $this->user((int) $this->account->id());
          $this->scope->check();
          $this->actor = ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()];
          $this->agent = $agent;
          return $operation();
        }
        finally {
          $this->actor = NULL;
          $this->agent = $this->drafting = FALSE;
          $this->binding = FALSE;
          $this->retiring = FALSE;
          $this->clientActive = NULL;
        }
      });
    }
    catch (\Throwable $error) {
      $this->records->resetCache($storage);
      throw $error;
    }
  }

  /**
   * Rejects metadata and controlled actions before loading or writing a row.
   */
  private function fields(array $values): void {
    foreach (array_keys($values) as $field) {
      if (!in_array($field, self::EDITABLE, TRUE)) {
        throw new \InvalidArgumentException('contact_field_not_editable');
      }
    }
  }

}
