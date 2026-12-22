<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactMigration\PhoneInputBaseline;
use Drupal\agency_commercial\InquiryDraftOwner;
use Drupal\agency_commercial\NativeCommandScope;
use Drupal\agency_commercial\NativeRecordStorage;
use Drupal\agency_commercial\RecordEdits;
use Drupal\agency_commercial\RecordSaveGuard;
use Drupal\agency_commercial\RecordValidation;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_organization\Entity\Organization;
use Drupal\agency_organization\OrganizationWriteGuardInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\UserInterface;

/**
 * Saves one Organization root and private commerce revision atomically.
 *
 * Explicit composition installs this same instance as the Organization guard.
 * The commercial field projection is never saved as another contact entity.
 */
final class OrganizationRecords implements OrganizationWriteGuardInterface, CommerceHistoryGuardInterface {

  private const TYPE = 'agency_organization';
  private const CONTACT = 'agency_commercial_contact';
  private const ROOT_FIELDS = ['display_name', 'legal_name', 'kind', 'status', 'visibility'];
  private const COMMERCE_FIELDS = [
    'label', 'organization_name', 'email', 'phone', 'address',
    'owner', 'source', 'contact_restriction',
  ];

  /**
   * Original command transaction boundary.
   */
  private readonly NativeCommandScope $scope;

  /**
   * Login state qualified by the explicit client policy for this linkage.
   */
  private ?bool $clientActive = NULL;

  /**
   * Shared storage and row verification.
   */
  private readonly NativeRecordStorage $records;

  /**
   * Exact root permitted to save during this command.
   */
  private ?Organization $active = NULL;

  /**
   * Private field projection, never saved as a contact root.
   */
  private ?CommercialContact $commerce = NULL;

  /**
   * Locked root before this edit.
   */
  private ?Organization $original = NULL;

  /**
   * Locked private values before this edit.
   */
  private ?CommercialContact $priorCommerce = NULL;

  /**
   * Verified current actor binding.
   */
  private ?array $actor = NULL;

  /**
   * The current write runs under the installed source-worker policy.
   */
  private bool $drafting = FALSE;

  /**
   * Root values approved by the guard before later storage hooks.
   */
  private ?array $approved = NULL;

  /**
   * Private values approved before later storage hooks.
   */
  private ?array $approvedCommerce = NULL;

  /**
   * Original private history for final immutability verification.
   */
  private ?array $priorComponent = NULL;

  /**
   * Original immutable root revision before callbacks.
   */
  private ?array $priorRootRevision = NULL;

  /**
   * Whether the one-use root guard was entered.
   */
  private bool $entered = FALSE;

  /**
   * Whether the private component append is in progress.
   */
  private bool $appending = FALSE;

  /**
   * Whether an external callback is running without write permits.
   */
  private bool $inCallback = FALSE;

  /**
   * Trusted command mode supplied to current policy.
   */
  private bool $agent = FALSE;

  /**
   * Explicit client identity allowed only by the controlled linkage command.
   */
  private ?array $binding = NULL;

  /**
   * Enables the explicitly authorized private retirement operation.
   */
  private bool $retiring = FALSE;

  /**
   * Constructs optional commands with separate root and commerce policies.
   *
   * Adapters share the connection, never commit or perform transport.
   * Evidence receives the root, private projection, active actor and operation.
   * Policies receive their respective record, active actor and agent mode.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $account,
    private readonly string $tenantUuid,
    private readonly RecordValidation $validation,
    private readonly \Closure $rootAccess,
    private readonly \Closure $commerceAccess,
    private readonly \Closure $evidence,
    private readonly ?\Closure $bindingAuthorize = NULL,
    private readonly ?\Closure $clientEligible = NULL,
    private readonly ?\Closure $mergeAuthorize = NULL,
    private readonly ?InquiryDraftOwner $intakeOwner = NULL,
  ) {
    if (!Uuid::isValid($tenantUuid)) {
      throw new \InvalidArgumentException('contact_tenant_invalid');
    }
    $this->scope = new NativeCommandScope($database);
    $this->records = new NativeRecordStorage($database, $entities);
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
   * Creates a root and component; private labels never become public names.
   */
  public function create(array $rootValues, array $commerceValues, bool $agent = FALSE): Organization {
    $this->fields($rootValues, $commerceValues);
    return $this->run(function () use ($rootValues, $commerceValues): Organization {
      $root = $this->records->storage(self::TYPE)->create($rootValues + ['tenant_uuid' => $this->tenantUuid]);
      if (!$root instanceof Organization) {
        throw new \LogicException('organization_storage_invalid');
      }
      $commerce = CommerceContactProjection::record($root);
      $this->applyCommerceValues($commerce, $commerceValues);
      $this->persist($root, $commerce, '');
      return $root;
    }, $agent);
  }

  /**
   * Updates the selected revision while preserving the prior private history.
   */
  public function update(int $id, int $revision, array $rootValues, array $commerceValues, bool $agent = FALSE, string $reason = ''): Organization {
    $this->fields($rootValues, $commerceValues);
    return $this->updateOrganization($id, $revision, $rootValues, $commerceValues, $agent, $reason);
  }

  /**
   * Updates only first and last attribution from the installed source worker.
   */
  public function attributeFromIntake(int $id, int $revision, array $values, InquiryDraftOwner $intake): Organization {
    if ($intake !== $this->intakeOwner || !$values || array_diff(array_keys($values), RecordSaveGuard::ATTRIBUTION['contact'])) {
      throw new \LogicException('contact_intake_unqualified');
    }
    return $this->updateOrganization($id, $revision, [], $values, FALSE, '', TRUE);
  }

  /**
   * Preserves both predecessor revisions and applies the selected values.
   */
  private function updateOrganization(int $id, int $revision, array $rootValues, array $commerceValues, bool $agent, string $reason, bool $draft = FALSE): Organization {
    return $this->run(function () use ($id, $revision, $rootValues, $commerceValues, $reason): Organization {
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::ROOT_FIELDS],
        static fn(): bool => FALSE, static function (): void {});
      $root = $edits->lock(self::TYPE, $id, $revision);
      if (!$root instanceof Organization || $root->get('tenant_uuid')->value !== $this->tenantUuid) {
        throw new \LogicException('organization_unavailable');
      }
      // Qualify loaded values against locked rows before policy callbacks.
      $this->records->assertPersisted($root, $this->records->businessValues($root), $this->records->storage(self::TYPE));
      $stored = $this->component($root);
      $this->priorComponent = $stored;
      $commerce = CommerceContactProjection::record($root, $stored);
      $this->original = clone $root;
      $this->priorRootRevision = $this->rootRevision($root);
      $this->priorCommerce = clone $commerce;
      foreach ($rootValues as $field => $value) {
        $root->set($field, $value);
      }
      $this->applyCommerceValues($commerce, $commerceValues);
      $root->setNewRevision(TRUE);
      $this->persist($root, $commerce, $reason);
      return $root;
    }, $agent, $draft);
  }

  /**
   * Derives E.164 only for new input on the unsaved contact projection.
   */
  private function applyCommerceValues(CommercialContact $commerce, array $values): void {
    foreach ($values as $field => $value) {
      $commerce->set($field, $value);
    }
    if (!array_key_exists('phone', $values)) {
      return;
    }
    $phone = $commerce->get('phone');
    if ($phone->count() > 1) {
      throw new \LogicException('commerce_history_invalid');
    }
    // A caller cannot replace the derived value on an unchanged number.
    $prior = $this->priorCommerce?->get('phone');
    if ($prior !== NULL && $phone->value === $prior->value) {
      $commerce->set('phone', $prior->getValue());
      return;
    }
    // Only the Organization is saved. Run the contact phone item's save
    // lifecycle here so the guard and evidence callbacks see the exact derived
    // value. It stores E.164 through PhoneNormalizer, or NULL when the number
    // cannot be read.
    $phone->preSave();
  }

  /**
   * Retires private commerce while retaining its Organization root and history.
   */
  public function retireForMerge(int $id, int $revision, array $survivor, string $token): Organization {
    if ($this->mergeAuthorize === NULL) {
      throw new \LogicException('contact_merge_unqualified');
    }
    return $this->run(function () use ($id, $revision, $survivor, $token): Organization {
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::ROOT_FIELDS],
        static fn(): bool => FALSE, static function (): void {});
      $root = $edits->lock(self::TYPE, $id, $revision);
      if (!$root instanceof Organization || $root->get('tenant_uuid')->value !== $this->tenantUuid) {
        throw new \LogicException('contact_merge_denied');
      }
      $storage = $this->records->storage(self::TYPE);
      $this->records->assertPersisted($root, $this->records->businessValues($root), $storage);
      $this->priorComponent = $this->component($root);
      $commerce = CommerceContactProjection::record($root, $this->priorComponent);
      $this->original = clone $root;
      $this->priorRootRevision = $this->rootRevision($root);
      $this->priorCommerce = clone $commerce;
      $this->retiring = TRUE;
      ContactRetirement::apply($commerce, $survivor, $token);
      $root->setNewRevision(TRUE);
      $this->persist($root, $commerce, 'Reviewed contact merge.');
      return $root;
    }, FALSE);
  }

  /**
   * Links an eligible client in private commerce, without granting access.
   */
  public function bindClient(int $id, int $revision, int $clientId, string $reason): Organization {
    if ($this->bindingAuthorize === NULL || $this->clientEligible === NULL) {
      throw new \LogicException('contact_binding_unqualified');
    }
    if (trim($reason) === '' || mb_strlen($reason) > 2000) {
      throw new \InvalidArgumentException('contact_binding_reason_required');
    }
    return $this->run(function () use ($id, $revision, $clientId, $reason): Organization {
      $edits = new RecordEdits($this->database, $this->entities, [self::TYPE => self::ROOT_FIELDS],
        static fn(): bool => FALSE, static function (): void {});
      $root = $edits->lock(self::TYPE, $id, $revision);
      if (!$root instanceof Organization || $root->get('tenant_uuid')->value !== $this->tenantUuid) {
        throw new \LogicException('organization_unavailable');
      }
      $values = $this->records->businessValues($root);
      $this->records->assertPersisted($root, $values, $this->records->storage(self::TYPE));
      $this->priorComponent = $this->component($root);
      $commerce = CommerceContactProjection::record($root, $this->priorComponent);
      $this->original = clone $root;
      $this->priorRootRevision = $this->rootRevision($root);
      $this->priorCommerce = clone $commerce;
      $this->active = $root;
      $this->commerce = $commerce;
      $client = $this->bindingClient($root, $commerce, $clientId);
      $this->binding = ['id' => $clientId, 'uuid' => $client->uuid()];
      if ($this->priorComponent['client_user'] !== NULL) {
        if ($this->priorComponent['client_user'] !== $this->binding) {
          throw new \LogicException('contact_client_conflict');
        }
        $this->assertBindings(FALSE);
        $this->records->assertPersisted($root, $values, $this->records->storage(self::TYPE));
        if ($this->component($root) !== $this->priorComponent || $this->rootRevision($root) !== $this->priorRootRevision) {
          throw new \LogicException('commerce_history_changed');
        }
        return $root;
      }
      $commerce->set('client_user', $clientId)->set('client_user_uuid', $client->uuid());
      $root->setNewRevision(TRUE);
      $this->persist($root, $commerce, $reason);
      $this->bindingClient($root, $commerce, $clientId);
      $this->assertBindings();
      $this->records->assertPersisted($root, $this->approved, $this->records->storage(self::TYPE));
      if ($this->component($root) !== CommerceContactProjection::revision($root, $commerce, $this->priorComponent['langcode'])
        || $this->component($this->original) !== $this->priorComponent
        || $this->rootRevision($this->original) !== $this->priorRootRevision) {
        throw new \LogicException('commerce_history_changed');
      }
      return $root;
    }, FALSE);
  }

  /**
   * Requires independent current root, commerce, linkage and client policies.
   */
  private function bindingClient(Organization $root, CommercialContact $commerce, int $clientId): UserInterface {
    $this->authorizeRoot($root);
    if (!$this->authorizeCommerce($commerce)) {
      throw new \LogicException('organization_commerce_denied');
    }
    foreach (['merged_into_id', 'merged_into_kind', 'merged_into_uuid'] as $field) {
      if (!$commerce->get($field)->isEmpty()) {
        throw new \LogicException('Merged contacts are tombstones.');
      }
    }
    $client = $this->user($clientId, FALSE);
    $this->clientActive ??= $client->isActive();
    if ($this->clientActive !== $client->isActive()) {
      throw new \LogicException('contact_client_identity_changed');
    }
    $actor = $this->currentActor();
    if ($this->callback($client, fn(): bool => $this->bindingAuthorize !== NULL && $this->clientEligible !== NULL
      && ($this->clientEligible)($client) === TRUE
      && ($this->bindingAuthorize)($root, $commerce, $client, $actor) === TRUE) !== TRUE) {
      throw new \LogicException('contact_binding_denied');
    }
    return $client;
  }

  /**
   * {@inheritdoc}
   */
  public function assertWriting(Organization $record): void {
    if ($this->active !== $record || $this->entered || $this->inCallback || $this->commerce === NULL) {
      throw new \LogicException('organization_writer_unqualified');
    }
    $this->entered = TRUE;
    $this->scope->check(FALSE);
    $rootValues = $this->records->businessValues($record);
    if ($this->original !== NULL) {
      $this->authorizeRoot($this->original);
      if ($record->uuid() !== $this->original->uuid()
        || $record->get('created')->value != $this->original->get('created')->value) {
        throw new \LogicException('organization_identity_changed');
      }
    }
    $this->authorizeRoot($record);
    $this->callback($record, function () use ($record): void {
      if (count($record->validate()) > 0) {
        throw new \LogicException('organization_values_invalid');
      }
    });
    $guard = new RecordSaveGuard($this->database, $this->entities, [self::CONTACT => 'contact'],
      fn(CommercialContact $target): bool => $this->authorizeCommerce($target),
      function (CommercialContact $target, bool $agent, array $references): void {
        // The projection has no contact storage row. Validate a fresh field
        // view so core reference validation cannot load an imaginary root.
        // The locked originals still govern edit invariants and both policies.
        $references = array_merge($references, $this->verifiedClient($target));
        $shape = clone $target;
        $shape->enforceIsNew(TRUE);
        // The unsaved view has no stored row. Compare phone input with the
        // prior component revision so an unchanged stored value never blocks.
        if ($this->priorCommerce !== NULL) {
          PhoneInputBaseline::remember($shape, $this->priorCommerce->get('phone')->value);
        }
        $this->callback($shape, fn() => $this->validation->validate($shape, $agent, $references));
      }, static fn(): bool => FALSE, static fn(): string => '',
      // Required evidence follows the actual root and component writes below.
      static function (): void {},
      [self::CONTACT => ['merged_into_id', 'merged_into_kind', 'merged_into_uuid']]);
    $guard->prepare($this->commerce, $this->priorCommerce, $this->operation(), $this->drafting ? $this->actor['id'] : NULL, $this->actor['id']);
    if ($this->records->businessValues($record) !== $rootValues) {
      throw new \LogicException('contact_callback_changed');
    }
    $this->approved = $rootValues;
    $this->approvedCommerce = $this->commerce->toArray();
  }

  /**
   * {@inheritdoc}
   */
  public function assertRoot(string $uuid, int $revisionId, string $operation): void {
    $this->componentPermit($uuid, $revisionId, $operation);
    $this->authorizeRoot($this->active);
  }

  /**
   * {@inheritdoc}
   */
  public function assertCommerce(string $uuid, int $revisionId, string $operation): void {
    $this->componentPermit($uuid, $revisionId, $operation);
    if (!$this->authorizeCommerce($this->commerce)) {
      throw new \LogicException('organization_commerce_denied');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function recordEvidence(string $uuid, int $revisionId): void {
    $this->componentPermit($uuid, $revisionId, 'append');
    $actor = $this->currentActor();
    $this->callback($this->active, fn() => ($this->evidence)($this->active, $this->commerce, $actor, $this->operation()));
  }

  /**
   * Selects only the enabled operation for this guarded save.
   */
  private function operation(): string {
    if ($this->drafting) {
      return 'intake_attribution';
    }
    return $this->retiring ? 'merge' : ($this->binding !== NULL ? 'convert' : ($this->agent ? 'agent_edit' : 'edit'));
  }

  /**
   * Saves with a one-object permit and verifies both actual stored records.
   */
  private function persist(Organization $root, CommercialContact $commerce, string $reason): void {
    $this->active = $root;
    $this->commerce = $commerce;
    $owner = $this->user((int) $commerce->get('owner')->target_id);
    $commerce->set('owner_uuid', $owner->uuid());
    $commerce->set('revision_user', $this->actor['id']);
    $commerce->set('revision_user_uuid', $this->actor['uuid']);
    $commerce->set('revision_created', time());
    $commerce->set('changed', time());
    $commerce->set('revision_default', TRUE);
    $commerce->set('revision_log_message', $reason);
    $root->setRevisionUserId($this->actor['id']);
    $root->setRevisionCreationTime((int) $commerce->get('revision_created')->value);
    $root->setRevisionLogMessage($reason);
    $storage = $this->records->storage(self::TYPE);
    $root->save();
    $this->scope->check();
    if (!$this->entered || $this->approved === NULL) {
      throw new \LogicException('organization_writer_guard_missing');
    }
    if ($commerce->toArray() !== $this->approvedCommerce) {
      throw new \LogicException('contact_storage_changed');
    }
    $revision = CommerceContactProjection::revision($root, $commerce, $this->priorComponent['langcode'] ?? NULL);
    $this->appending = TRUE;
    try {
      (new OrganizationCommerceHistory($this->database, $this))->append($root->uuid(), $revision);
    }
    finally {
      $this->appending = FALSE;
    }
    $this->scope->check();
    if ($this->records->businessValues($root) !== $this->approved
      || CommerceContactProjection::revision($root, $commerce, $this->priorComponent['langcode'] ?? NULL) !== $revision) {
      throw new \LogicException('contact_storage_changed');
    }
    $this->assertBindings();
    $this->records->assertPersisted($root, $this->approved, $storage);
    if ($this->component($root) !== $revision
      || ($this->original !== NULL && ($this->component($this->original) !== $this->priorComponent
        || $this->rootRevision($this->original) !== $this->priorRootRevision))) {
      throw new \LogicException('commerce_history_changed');
    }
    $id = $root->id();
    $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($storage, $id): void {
      $this->records->resetCache($storage, [$id]);
    });
  }

  /**
   * Captures the actual prior root revision without invoking load hooks.
   */
  private function rootRevision(Organization $root): array {
    $query = $this->database->select('agency_organization_revision', 'r')->fields('r')
      ->condition('id', $root->id())->condition('revision_id', $root->getRevisionId());
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      throw new \LogicException('organization_history_missing');
    }
    return $row;
  }

  /**
   * Locks the selected private component without invoking user callbacks.
   */
  private function component(Organization $root): array {
    $query = $this->database->select('agency_organization_commerce', 'c')->fields('c')
      ->condition('organization_uuid', $root->uuid())->condition('revision_id', $root->getRevisionId());
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row || $row['organization_uuid'] !== $root->uuid()) {
      throw new \LogicException('organization_commerce_missing');
    }
    return CommerceRevision::decode($row, TRUE);
  }

  /**
   * No caller, storage hook or policy callback can borrow the append permit.
   */
  private function componentPermit(string $uuid, int $revisionId, string $operation): void {
    if (!$this->appending || $this->inCallback || $this->active === NULL || $this->commerce === NULL
      || $operation !== 'append' || $uuid !== $this->active->uuid() || $revisionId !== (int) $this->active->getRevisionId()) {
      throw new \LogicException('organization_component_unqualified');
    }
    $this->scope->check(FALSE);
  }

  /**
   * Requires current root policy independently of the private component.
   */
  private function authorizeRoot(Organization $record): void {
    $actor = $this->currentActor();
    if ($record->get('tenant_uuid')->value !== $this->tenantUuid
      || $this->callback($record, fn() => $this->drafting ? $this->intakeOwner->allows($record, $actor, TRUE)
        : ($this->rootAccess)($record, $actor, $this->agent)) !== TRUE) {
      throw new \LogicException('organization_access_denied');
    }
  }

  /**
   * Requires current private policy and the verified active owner identity.
   */
  private function authorizeCommerce(CommercialContact $record): bool {
    $actor = $this->currentActor();
    $owner = $this->user((int) $record->get('owner')->target_id);
    if ($record->get('tenant_uuid')->value !== $this->tenantUuid || $owner->uuid() !== $record->get('owner_uuid')->value) {
      throw new \LogicException('contact_owner_identity_changed');
    }
    if ($this->drafting) {
      return $record->get('merged_into_id')->isEmpty()
        && $this->callback($record, fn() => $this->intakeOwner->allows($record, $actor, TRUE));
    }
    if ($this->retiring && $this->mergeAuthorize !== NULL) {
      $active = ContactRetirement::activeShape($record);
      return $this->callback($record, fn() => $this->scope->callback($active,
        fn() => ($this->mergeAuthorize)($record, $actor) === TRUE && ($this->commerceAccess)($active, $actor, FALSE) === TRUE));
    }
    return $this->callback($record, fn() => ($this->commerceAccess)($record, $actor, $this->agent)) === TRUE;
  }

  /**
   * Guards both current objects as well as any original passed to a callback.
   */
  private function callback(ContentEntityInterface $record, \Closure $operation): mixed {
    $before = $this->inCallback;
    $this->inCallback = TRUE;
    try {
      return $this->scope->callback($record, fn() => $this->scope->callback($this->active,
        fn() => $this->scope->callback($this->commerce, $operation)));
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
        throw new \LogicException('contact_identity_unavailable');
      }
      return $user;
    };
    return $this->active === NULL ? $load() : $this->callback($this->active, $load);
  }

  /**
   * Rejects actor replacement during the command.
   */
  private function currentActor(): UserInterface {
    $actor = $this->drafting ? $this->intakeOwner->current() : $this->user((int) $this->account->id());
    if ($this->actor !== ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()]) {
      throw new \LogicException('contact_actor_changed');
    }
    return $actor;
  }

  /**
   * Performs final identity checks with callback-free locking SQL reads.
   */
  private function assertBindings(bool $revisionActor = TRUE): void {
    $this->verifiedClient($this->commerce);
    if (!$this->drafting && (int) $this->account->id() !== $this->actor['id']) {
      throw new \LogicException('contact_actor_changed');
    }
    $bindings = [
      $this->actor,
      [
        'id' => (int) $this->commerce->get('owner')->target_id,
        'uuid' => $this->commerce->get('owner_uuid')->value,
      ],
    ];
    foreach ($bindings as $binding) {
      $query = $this->database->select('users', 'u')->fields('u', ['uuid'])->condition('u.uid', $binding['id']);
      $query->innerJoin('users_field_data', 'd', 'd.uid = u.uid');
      $query->condition('d.default_langcode', 1)->condition('d.status', 1);
      $query->forUpdate();
      if ($binding['id'] < 1 || $query->execute()->fetchField() !== $binding['uuid']) {
        throw new \LogicException('contact_identity_changed');
      }
    }
    if ($revisionActor && ((int) $this->commerce->get('revision_user')->target_id !== $this->actor['id']
      || $this->commerce->get('revision_user_uuid')->value !== $this->actor['uuid'])) {
      throw new \LogicException('contact_actor_changed');
    }
  }

  /**
   * Preserves an existing client binding without widening access to that user.
   *
   * Core exempts unchanged inaccessible references for stored entities. This
   * non-persisted projection proves the prior ID/UUID directly instead. Client
   * account activity is independent of current actor and owner eligibility.
   *
   * @return list<string>
   *   The single verified reference, or none when no client is bound.
   */
  private function verifiedClient(CommercialContact $record): array {
    $prior = $this->binding ?? $this->priorComponent['client_user'] ?? NULL;
    if ($prior === NULL) {
      if (!$record->get('client_user')->isEmpty() || !$record->get('client_user_uuid')->isEmpty()) {
        throw new \LogicException('contact_client_identity_changed');
      }
      return [];
    }
    $query = $this->database->select('users', 'u')->fields('u', ['uuid'])->condition('u.uid', $prior['id']);
    if ($this->binding !== NULL) {
      $query->innerJoin('users_field_data', 'd', 'd.uid = u.uid');
      $query->condition('d.default_langcode', 1)->condition('d.status', (int) $this->clientActive);
    }
    $query->forUpdate();
    if ((int) $record->get('client_user')->target_id !== $prior['id']
      || $record->get('client_user_uuid')->value !== $prior['uuid']
      || $query->execute()->fetchField() !== $prior['uuid']) {
      throw new \LogicException('contact_client_identity_changed');
    }
    return ['client_user'];
  }

  /**
   * Owns command context and clears it before transaction completion callbacks.
   */
  private function run(\Closure $operation, bool $agent, bool $draft = FALSE): Organization {
    $storage = $this->records->storage(self::TYPE);
    try {
      return $this->scope->run(function () use ($operation, $agent, $draft): Organization {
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
          $this->commerce = $this->priorCommerce = NULL;
          $this->actor = $this->approved = $this->approvedCommerce = $this->priorComponent = $this->priorRootRevision = NULL;
          $this->binding = NULL;
          $this->retiring = FALSE;
          $this->clientActive = NULL;
          $this->entered = $this->appending = $this->agent = $this->drafting = FALSE;
        }
      });
    }
    catch (\Throwable $error) {
      $this->records->resetCache($storage);
      throw $error;
    }
  }

  /**
   * Rejects controlled-action fields and root identity supplied as values.
   */
  private function fields(array $root, array $commerce): void {
    if (array_diff(array_keys($root), self::ROOT_FIELDS) || array_diff(array_keys($commerce), self::COMMERCE_FIELDS)) {
      throw new \InvalidArgumentException('organization_field_not_editable');
    }
  }

}
