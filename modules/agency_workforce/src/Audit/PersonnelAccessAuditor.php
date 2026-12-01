<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\Audit;

use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Database\Connection;
use Drupal\field_guard\ExplicitPermissionChecker;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Flood\DatabaseBackend;
use Drupal\Core\Session\AccountInterface;
use Drupal\field_guard\HostChainWalker;
use Drupal\field_guard\ProtectedFieldMap;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Collects personnel field reads and permission grant/revoke events.
 *
 * Field Guard has no subscriber of its own. This adapter reads the same
 * protection map and records an allowed *value* access (not a definition-level
 * probe) onto audit_chain. Staff read personnel records on the profile edit
 * form, which checks `edit`, so both `view` and `edit` with `$items` set are
 * a read. Reads are buffered here and flushed once at kernel.terminate so
 * several protected fields on one subject become one row. The audit_chain
 * collector cannot do that union: its first occurrence wins and later field
 * names are discarded.
 *
 * Denied value access is recorded the same way as field_read_denied, unioned
 * per actor+subject+request and flood-limited so a scraper cannot flood the
 * chain. Flood storage is fail-soft: a missing table or backend error still
 * writes the row and never changes the access verdict. Appends use
 * logKeyed(); a missing signing key is reported the same way.
 */
class PersonnelAccessAuditor {

  public const CHANNEL = 'personnel';

  public const OP_READ = 'field_read';

  public const OP_READ_DENIED = 'field_read_denied';

  public const OP_GRANT = 'permission_grant';

  public const OP_REVOKE = 'permission_revoke';

  /**
   * Flood event for denied-read rows.
   */
  public const DENY_FLOOD_EVENT = 'personnel.field_read_denied';

  /**
   * Maximum denied-read rows per actor+subject in the flood window.
   */
  public const DENY_FLOOD_LIMIT = 30;

  /**
   * Denied-read flood window, in seconds.
   */
  public const DENY_FLOOD_WINDOW = 60;

  /**
   * Adapter-declared permissions whose grant or revoke is an audit event.
   */
  public const AUDITED_PERMISSIONS = [];

  /**
   * Buffered allowed reads, keyed by actor + entity type + id.
   *
   * @var array<string, array{
   *   entity_type: string,
   *   bundle: string,
   *   id: string,
   *   actor_uid: int,
   *   subject_uid: int|null,
   *   fields: array<string, string>,
   *   request_channel: string
   * }>
   */
  private array $reads = [];

  /**
   * Buffered denied reads, keyed by actor + subject.
   *
   * @var array<string, array{
   *   entity_type: string,
   *   bundle: string,
   *   id: string,
   *   actor_uid: int,
   *   subject_uid: int|null,
   *   fields: array<string, string>,
   *   request_channel: string
   * }>
   */
  private array $denies = [];

  public function __construct(
    private readonly ProtectedFieldMap $map,
    private readonly HostChainWalker $hostChain,
    private readonly AuditChainLoggerInterface $chain,
    private readonly RequestStack $requestStack,
    private readonly FloodInterface $flood,
    private readonly LoggerInterface $logger,
    private readonly ExplicitPermissionChecker $permissions,
    private readonly Connection $database,
  ) {}

  /**
   * Records an allowed or denied value-level access of a guarded field.
   *
   * Must not be called in a way that changes the access verdict. Returns
   * nothing; the field_access hook stays neutral. Both `view` and `edit`
   * with `$items` set are reads: the profile UI is an edit form.
   */
  public function onFieldAccess(
    string $operation,
    FieldDefinitionInterface $definition,
    AccountInterface $account,
    ?FieldItemListInterface $items,
  ): void {
    if (!in_array($operation, ['view', 'edit'], TRUE) || $items === NULL) {
      return;
    }

    $entity = $items->getEntity();
    $entity_type = $definition->getTargetEntityTypeId();
    // Base fields report a NULL target bundle. The map already returns NULL
    // for that, but prefer the host entity's bundle so a configurable field
    // whose definition omitted it is still keyed correctly.
    $bundle = $definition->getTargetBundle() ?? $entity->bundle();
    $field_name = $definition->getName();
    $permission = $this->map->requiredPermission($entity_type, $bundle, $field_name, $operation);
    if ($permission === NULL) {
      return;
    }

    $allowed = $operation === 'view'
      ? $this->accountMayView($account, $permission, $entity_type, $bundle, $field_name, $items)
      : $this->permissions->hasExplicitPermission($account, $permission);

    if (!$allowed) {
      $this->bufferDenied($entity, $account, $field_name);
      return;
    }

    $this->bufferAllowed($entity, $account, $field_name);
  }

  /**
   * Records a denied staff-file download without names, emails or filenames.
   */
  public function onDeniedValueAccess(
    EntityInterface $entity,
    AccountInterface $account,
    string $field_name,
  ): void {
    $this->bufferDenied($entity, $account, $field_name);
  }

  /**
   * Writes buffered reads onto the chain and clears the buffers.
   *
   * @return int
   *   How many rows were written.
   */
  public function flushReads(): int {
    $written = $this->flushBuffer($this->reads, self::OP_READ, FALSE);
    $written += $this->flushBuffer($this->denies, self::OP_READ_DENIED, TRUE);
    return $written;
  }

  /**
   * Records grant/revoke of an audited permission on a role.
   *
   * @param string $role_id
   *   The role machine name.
   * @param string[] $before
   *   Permissions the role held before the save.
   * @param string[] $after
   *   Permissions the role holds after the save.
   */
  public function onRolePermissionsChanged(string $role_id, array $before, array $after): void {
    $before_set = array_fill_keys($before, TRUE);
    $after_set = array_fill_keys($after, TRUE);
    foreach (static::AUDITED_PERMISSIONS as $permission) {
      $had = isset($before_set[$permission]);
      $has = isset($after_set[$permission]);
      if ($had === $has) {
        continue;
      }
      $this->appendKeyed(
        $has ? self::OP_GRANT : self::OP_REVOKE,
        [
          'entity_type' => 'user_role',
          'bundle' => 'user_role',
          'id' => $role_id,
          'permission' => $permission,
        ],
      );
    }
  }

  /**
   * How many distinct allowed read events are queued.
   */
  public function pendingReadCount(): int {
    return count($this->reads);
  }

  /**
   * How many distinct denied read events are queued.
   */
  public function pendingDeniedCount(): int {
    return count($this->denies);
  }

  /**
   * Unions one allowed field onto the request-local buffer.
   */
  private function bufferAllowed(EntityInterface $entity, AccountInterface $account, string $field_name): void {
    $this->bufferRow($this->reads, $entity, $account, $field_name);
  }

  /**
   * Unions one denied field onto the request-local buffer.
   */
  private function bufferDenied(EntityInterface $entity, AccountInterface $account, string $field_name): void {
    $id = (string) $entity->id();
    if ($id === '') {
      return;
    }
    $this->bufferRow($this->denies, $entity, $account, $field_name);
  }

  /**
   * Unions a field name onto a request-local actor+subject row.
   *
   * @param array $buffer
   *   Buffered rows keyed by actor and subject.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity whose field was accessed.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that performed the access check.
   * @param string $field_name
   *   The protected field name.
   */
  private function bufferRow(
    array &$buffer,
    EntityInterface $entity,
    AccountInterface $account,
    string $field_name,
  ): void {
    $id = (string) $entity->id();
    if ($id === '') {
      return;
    }

    $entity_type = $entity->getEntityTypeId();
    $bundle = $entity->bundle();
    $subject_uid = $this->subjectUid($entity);
    $key = $subject_uid !== NULL
      ? $account->id() . ':uid:' . $subject_uid
      : $account->id() . ':' . $entity_type . ':' . $id;
    if (!isset($buffer[$key])) {
      $buffer[$key] = [
        'entity_type' => $entity_type,
        'bundle' => $bundle,
        'id' => $id,
        'actor_uid' => (int) $account->id(),
        'subject_uid' => $subject_uid,
        'fields' => [],
        'request_channel' => $this->requestChannel(),
      ];
    }
    elseif ($this->isSubjectRoot($entity)) {
      $buffer[$key]['entity_type'] = $entity_type;
      $buffer[$key]['bundle'] = $bundle;
      $buffer[$key]['id'] = $id;
    }
    $buffer[$key]['fields'][$field_name] = $field_name;
  }

  /**
   * Flushes one buffer with optional flood control.
   *
   * @param array $buffer
   *   Buffered rows keyed by actor and subject.
   * @param string $operation
   *   The audit operation to write.
   * @param bool $flood
   *   TRUE to apply denied-read flood limits.
   *
   * @return int
   *   How many rows were written.
   */
  private function flushBuffer(array &$buffer, string $operation, bool $flood): int {
    if ($buffer === []) {
      return 0;
    }
    $rows = $buffer;
    $buffer = [];
    $written = 0;

    foreach ($rows as $row) {
      $identifier = $this->floodIdentifier($row);
      if ($flood && !$this->denyFloodAllows($identifier)) {
        continue;
      }
      $fields = array_values($row['fields']);
      sort($fields);
      if (!$this->appendKeyed($operation, [
        'entity_type' => $row['entity_type'],
        'bundle' => $row['bundle'],
        'id' => $row['id'],
        'fields' => $fields,
        'actor_uid' => $row['actor_uid'],
        'subject_uid' => $row['subject_uid'],
        'request_channel' => $row['request_channel'],
      ])) {
        continue;
      }
      if ($flood) {
        $this->registerDenyFlood($identifier);
      }
      $written++;
    }

    return $written;
  }

  /**
   * Appends a keyed personnel row; missing keys keep the read available.
   *
   * @param string $operation
   *   The audit operation to write.
   * @param array $metadata
   *   Identifier-only metadata for the row.
   *
   * @return bool
   *   TRUE when the row was written.
   */
  private function appendKeyed(string $operation, array $metadata): bool {
    try {
      $this->chain->logKeyed(self::CHANNEL, $operation, $metadata);
      return TRUE;
    }
    catch (\Throwable) {
      $this->logger->warning('Personnel audit keyed append failed for @operation.', [
        '@operation' => $operation,
      ]);
      return FALSE;
    }
  }

  /**
   * Whether another denied-read row may be written for this identifier.
   *
   * Missing flood storage writes the row. Access verdicts stay unchanged.
   */
  private function denyFloodAllows(string $identifier): bool {
    if (!$this->floodStorageReady()) {
      return TRUE;
    }
    try {
      return $this->flood->isAllowed(
        self::DENY_FLOOD_EVENT,
        self::DENY_FLOOD_LIMIT,
        self::DENY_FLOOD_WINDOW,
        $identifier,
      );
    }
    catch (\Throwable) {
      $this->logger->warning('Personnel deny flood check failed.');
      return TRUE;
    }
  }

  /**
   * Records one denied-read against the flood window.
   */
  private function registerDenyFlood(string $identifier): void {
    if (!$this->floodStorageReady()) {
      return;
    }
    try {
      $this->flood->register(self::DENY_FLOOD_EVENT, self::DENY_FLOOD_WINDOW, $identifier);
    }
    catch (\Throwable) {
      $this->logger->warning('Personnel deny flood register failed.');
    }
  }

  /**
   * Whether the flood backend can be queried without a missing-table error.
   *
   * Drupal 11.4 no longer installs a flood table from system_schema(). A
   * Non-SQL backends do not need one. For the database backend, a catalog
   * check avoids SELECT/INSERT on a relation that does not exist.
   */
  private function floodStorageReady(): bool {
    if (!$this->flood instanceof DatabaseBackend) {
      return TRUE;
    }
    try {
      return $this->database->schema()->tableExists('flood');
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Flood identifier for one actor+subject pair.
   *
   * @param array $row
   *   One buffered actor and subject row.
   *
   * @return string
   *   The flood identifier.
   */
  private function floodIdentifier(array $row): string {
    if ($row['subject_uid'] !== NULL) {
      return $row['actor_uid'] . ':uid:' . $row['subject_uid'];
    }
    return $row['actor_uid'] . ':' . $row['entity_type'] . ':' . $row['id'];
  }

  /**
   * Whether the account may actually see the value.
   */
  private function accountMayView(
    AccountInterface $account,
    string $permission,
    string $entity_type,
    string $bundle,
    string $field_name,
    FieldItemListInterface $items,
  ): bool {
    if ($this->permissions->hasExplicitPermission($account, $permission)) {
      return TRUE;
    }
    if (!$this->map->viewExemptsOwnSubject($entity_type, $bundle, $field_name)) {
      return FALSE;
    }
    $chain = $this->hostChain->chain($items->getEntity());
    if ($chain === NULL || !$account->isAuthenticated()) {
      return FALSE;
    }
    $root = end($chain);
    return $root instanceof UserInterface
      && (int) $root->id() === (int) $account->id();
  }

  /**
   * The user the record is about, when that is knowable.
   *
   * Walk every host-chain hop and ask the adapter for a subject identity.
   * A parent record need not itself be a user. Never infer personnel identity
   * from generic authorship or ownership.
   */
  private function subjectUid(EntityInterface $entity): ?int {
    if ($uid = $this->uidFromHop($entity)) {
      return $uid;
    }
    $chain = $this->hostChain->chain($entity);
    if ($chain === NULL) {
      return NULL;
    }
    foreach (array_reverse($chain) as $hop) {
      if ($uid = $this->uidFromHop($hop)) {
        return $uid;
      }
    }
    return NULL;
  }

  /**
   * A user id this hop names, or NULL.
   */
  protected function uidFromHop(EntityInterface $entity): ?int {
    if ($entity instanceof UserInterface) {
      return (int) $entity->id();
    }
    return NULL;
  }

  /**
   * Whether this host record is the preferred root for subject audit metadata.
   *
   * Adapters may identify personnel profile roots explicitly. An entity's
   * author does not, by itself, identify the personnel subject.
   */
  protected function isSubjectRoot(EntityInterface $entity): bool {
    return FALSE;
  }

  /**
   * Cookie, oauth, cli, or cron — how this request authenticated.
   */
  private function requestChannel(): string {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL) {
      return 'cli';
    }
    $route = (string) $request->attributes->get('_route');
    if ($route === 'system.cron') {
      return 'cron';
    }
    $auth = (string) $request->headers->get('Authorization', '');
    if (str_starts_with(strtolower($auth), 'bearer ')) {
      return 'oauth';
    }
    if (PHP_SAPI === 'cli') {
      return 'cli';
    }
    return 'cookie';
  }

}
