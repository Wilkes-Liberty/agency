<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\RecordEdits;
use Drupal\agency_commercial\RecordSaveGuard;
use Drupal\agency_commercial\RecordValidation;
use Drupal\agency_commercial_contacts\Entity\CommercialContact;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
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
  private ?\Closure $boundary = NULL;

  /**
   * Current actor identity bound before storage callbacks.
   *
   * @var array{id: int, uuid: string}|null
   */
  private ?array $actor = NULL;

  /**
   * Trusted command mode passed to current authorization policy.
   */
  private bool $agent = FALSE;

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
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $account,
    private readonly string $tenantUuid,
    private readonly RecordValidation $validation,
    private readonly \Closure $authorize,
    private readonly \Closure $evidence,
  ) {
    if (!Uuid::isValid($tenantUuid)) {
      throw new \InvalidArgumentException('contact_tenant_invalid');
    }
  }

  /**
   * Creates a person-shaped contact without client, Person or merge bindings.
   */
  public function create(array $values, bool $agent = FALSE): CommercialContact {
    $this->fields($values);
    return $this->run(function () use ($values): CommercialContact {
      $record = $this->storage()->create($values + ['tenant_uuid' => $this->tenantUuid]);
      if (!$record instanceof CommercialContact) {
        throw new \LogicException('contact_storage_invalid');
      }
      $this->persist($record, '');
      return $record;
    }, $agent);
  }

  /**
   * Updates allowed ordinary fields against the caller's current revision.
   */
  public function update(int $id, int $revision, array $values, bool $agent = FALSE, string $reason = ''): CommercialContact {
    $this->fields($values);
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
      if (!$this->authorized($record)) {
        throw new \LogicException('CRM record is not editable.');
      }
      foreach ($values as $field => $value) {
        $record->set($field, $value);
      }
      $this->persist($record, $reason);
      return $record;
    }, $agent);
  }

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialContact $record): void {
    if ($this->active !== $record || $this->entered || $this->boundary === NULL || $this->actor === NULL) {
      throw new \LogicException('contact_writer_unqualified');
    }
    $this->entered = TRUE;
    ($this->boundary)(FALSE);
    $guard = new RecordSaveGuard($this->database, $this->entities, [self::TYPE => 'contact'],
      fn(CommercialContact $target): bool => $this->authorized($target),
      function (CommercialContact $target, bool $agent, array $references): void {
        $this->callback($target, fn() => $this->validation->validate($target, $agent, $references));
      },
      static fn(): bool => FALSE,
      static fn(CommercialContact $target): string => (string) $target->get('revision_log_message')->value,
      function (CommercialContact $target, string $operation): void {
        $actor = $this->currentActor();
        $this->callback($target, fn() => ($this->evidence)($target, $actor, $operation));
      },
      [self::TYPE => ['merged_into_id', 'merged_into_kind', 'merged_into_uuid']]);
    $guard->beforeSave($record, $this->agent ? 'agent_edit' : 'edit', NULL, $this->actor['id']);
    ($this->boundary)(FALSE);
    $this->assertBindings($record);
    $this->approved = $this->businessValues($record);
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
      ($this->boundary)(FALSE);
      if (!$this->guardEntered()) {
        throw new \LogicException('contact_writer_guard_missing');
      }
      $approved = $this->approvedValues();
      if ($this->businessValues($record) !== $approved) {
        throw new \LogicException('contact_storage_changed');
      }
      $this->assertBindings($record);
      $this->assertPersisted($record, $approved, $storage);
      $id = $record->id();
      $this->database->transactionManager()->addPostTransactionCallback(function (bool $success) use ($storage, $id): void {
        $this->resetCache($storage, [$id]);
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
   * Requires the allocator and every business row on this exact connection.
   */
  private function storage(): SharedIdentityStorage {
    $storage = $this->entities->getStorage(self::TYPE);
    if (!$storage instanceof SharedIdentityStorage || $storage->operationConnection() !== $this->database) {
      throw new \LogicException('contact_storage_unqualified');
    }
    return $storage;
  }

  /**
   * Field hooks can assign timestamps; allocation alone assigns numeric IDs.
   */
  private function businessValues(CommercialContact $record): array {
    $values = [];
    foreach ($record->getFields(FALSE) as $name => $items) {
      if (in_array($name, ['id', 'revision_id', 'changed', 'revision_default'], TRUE)) {
        continue;
      }
      $definition = $items->getFieldDefinition()->getFieldStorageDefinition();
      if ($definition->getCardinality() !== 1) {
        throw new \LogicException('contact_field_storage_unqualified');
      }
      $item = $items->isEmpty() ? [] : $items->first()->getValue();
      $values[$name] = [];
      foreach ($definition->getColumns() as $property => $schema) {
        $values[$name][$property] = $this->columnValue($item[$property] ?? NULL, $schema);
      }
    }
    return $values;
  }

  /**
   * Preserves text bytes while normalizing SQL integer hydration differences.
   */
  private function columnValue(mixed $value, array $schema): int|string|null {
    if (!empty($schema['serialize'])) {
      throw new \LogicException('contact_field_storage_unqualified');
    }
    if ($value === NULL) {
      return NULL;
    }
    return match ($schema['type']) {
      'int', 'serial' => (int) $value,
      'varchar', 'varchar_ascii', 'char', 'text' => (string) $value,
      default => throw new \LogicException('contact_field_storage_unqualified'),
    };
  }

  /**
   * Checks real base and selected revision rows without invoking load hooks.
   */
  private function assertPersisted(CommercialContact $record, array $approved, SharedIdentityStorage $storage): void {
    $definition = $record->getEntityType();
    $mapping = $storage->getTableMapping();
    if (!$record->isDefaultRevision() || (int) $record->id() < 1 || (int) $record->getRevisionId() < 1) {
      throw new \LogicException('contact_storage_changed');
    }
    foreach ([$definition->getBaseTable(), $definition->getRevisionTable()] as $table) {
      if (!$table) {
        throw new \LogicException('contact_field_storage_unqualified');
      }
      $query = $this->database->select($table, 'c')->fields('c')
        ->condition('id', $record->id())->condition('revision_id', $record->getRevisionId());
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if (!$row || isset($row['revision_default']) && (int) $row['revision_default'] !== 1) {
        throw new \LogicException('contact_storage_changed');
      }
      foreach ($mapping->getFieldNames($table) as $name) {
        if (!array_key_exists($name, $approved)) {
          continue;
        }
        $columns = $record->getFieldDefinition($name)->getFieldStorageDefinition()->getColumns();
        foreach ($mapping->getColumnNames($name) as $property => $column) {
          if (!array_key_exists($column, $row)
            || $this->columnValue($row[$column], $columns[$property]) !== $approved[$name][$property]) {
            throw new \LogicException('contact_storage_changed');
          }
        }
      }
    }
  }

  /**
   * Callback-free locking reads verify the final actor and owner bindings.
   */
  private function assertBindings(CommercialContact $record): void {
    if ($this->actor === NULL || (int) $this->account->id() !== $this->actor['id']) {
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
    if ((int) $record->get('revision_user')->target_id !== $this->actor['id']
      || $record->get('revision_user_uuid')->value !== $this->actor['uuid']) {
      throw new \LogicException('contact_actor_changed');
    }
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
    return $this->callback($record, fn() => ($this->authorize)($record, $actor, $this->agent)) === TRUE;
  }

  /**
   * Resolves a fresh active identity rather than trusting a cached account.
   */
  private function user(int $id): UserInterface {
    $storage = $this->entities->getStorage('user');
    $storage->resetCache([$id]);
    $user = $id > 0 ? $storage->loadUnchanged($id) : NULL;
    if (!$user instanceof UserInterface || !$user->isActive() || !Uuid::isValid($user->uuid())) {
      throw new \LogicException('contact_identity_unavailable');
    }
    return $user;
  }

  /**
   * Rejects changes to the authenticated identity during the command.
   */
  private function currentActor(): UserInterface {
    $actor = $this->user((int) $this->account->id());
    if ($this->actor !== ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()]) {
      throw new \LogicException('contact_actor_changed');
    }
    return $actor;
  }

  /**
   * External policy/evidence callbacks cannot mutate input or replace scopes.
   */
  private function callback(CommercialContact $record, \Closure $operation): mixed {
    $manager = $this->database->transactionManager();
    if (!$manager instanceof TransactionManagerBase) {
      throw new \LogicException('contact_transaction_unavailable');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    $before = $record->toArray();
    $result = $operation();
    ($this->boundary)(FALSE);
    if (array_keys(TransactionBoundary::stack($manager)) !== $stack || $record->toArray() !== $before) {
      throw new \LogicException('contact_callback_changed');
    }
    return $result;
  }

  /**
   * Owns rollback, permits and the unchanged enclosing database transaction.
   */
  private function run(\Closure $operation, bool $agent): CommercialContact {
    if ($this->boundary !== NULL) {
      throw new \LogicException('contact_writer_reentrant');
    }
    $storage = $this->storage();
    $transaction = $this->database->startTransaction('agency_contact_' . bin2hex(random_bytes(12)));
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase) {
      $transaction->rollBack();
      throw new \LogicException('contact_transaction_unavailable');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    $this->boundary = function (bool $exact = TRUE) use ($manager, $client, $stack): void {
      $current = array_keys(TransactionBoundary::stack($manager));
      if ($this->database->transactionManager() !== $manager || $this->database->getClientConnection() !== $client
        || !$client instanceof \PDO || !$client->inTransaction()
        || ($exact ? $current !== $stack : array_slice($current, 0, count($stack)) !== $stack)) {
        throw new \LogicException('contact_transaction_changed');
      }
    };
    try {
      $actor = $this->user((int) $this->account->id());
      ($this->boundary)();
      $this->actor = ['id' => (int) $actor->id(), 'uuid' => $actor->uuid()];
      $this->agent = $agent;
      $result = $operation();
      ($this->boundary)();
      TransactionBoundary::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      $unchanged = $this->database->transactionManager() === $manager
        && $this->database->getClientConnection() === $client
        && TransactionBoundary::containsScope($stack, array_keys(TransactionBoundary::stack($manager)));
      if ($transaction !== NULL && $unchanged) {
        TransactionBoundary::rollbackScope($manager, $stack, $transaction);
      }
      $this->resetCache($storage);
      if (!$unchanged) {
        throw new \LogicException('contact_transaction_changed', 0, $error);
      }
      throw $error;
    }
    finally {
      $this->boundary = NULL;
      $this->actor = NULL;
      $this->agent = FALSE;
    }
  }

  /**
   * Cleanup cannot turn a committed command into an apparent failed creation.
   */
  private function resetCache(SharedIdentityStorage $storage, ?array $ids = NULL): void {
    try {
      $storage->resetCache($ids);
    }
    catch (\Throwable) {
      // Do not print the record or exception, which can contain private data.
      try {
        error_log('Agency contact cache invalidation failed during transaction cleanup.');
      }
      catch (\Throwable) {
        // Reporting failure must not replace the original transaction result.
      }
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
