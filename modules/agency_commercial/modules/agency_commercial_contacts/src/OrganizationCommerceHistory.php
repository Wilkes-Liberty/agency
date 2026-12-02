<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;

/**
 * Private immutable component sharing its Organization's revision lineage.
 *
 * @internal
 */
final class OrganizationCommerceHistory {

  private const TABLE = 'agency_organization_commerce';

  public function __construct(
    private readonly Connection $database,
    private readonly CommerceHistoryGuardInterface $guard,
  ) {}

  /**
   * Appends inside the command's root-write transaction, never independently.
   *
   * The qualified command must propagate errors and roll back its outer root
   * write. This component owns only its savepoint and required evidence; it
   * never allocates another root identity or changes an existing revision.
   */
  public function append(string $uuid, array $revision): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('commerce_history_caller_transaction_required');
    }
    $row = CommerceRevision::encode($uuid, $revision);
    $vid = $revision['revision_id'];
    $this->run(function () use ($uuid, $vid, $row, $revision): void {
      $this->authorize($uuid, $vid, 'append');
      $root = $this->root($uuid, $vid);
      $default = (int) $root[0]['revision_id'] === $vid;
      if ($revision['default'] !== $default) {
        throw new \LogicException('commerce_history_selection_changed');
      }
      $existing = $this->row($uuid, $vid);
      if ($existing !== NULL && CommerceRevision::decode($existing, $default) !== $revision) {
        throw new \LogicException('commerce_history_immutable');
      }
      if ($existing === NULL) {
        $this->database->insert(self::TABLE)->fields($row)->execute();
        $this->guard->recordEvidence($uuid, $vid);
      }
      $this->authorize($uuid, $vid, 'append');
      $stored = $this->row($uuid, $vid);
      if ($root !== $this->root($uuid, $vid) || $stored === NULL || CommerceRevision::decode($stored, $default) !== $revision) {
        throw new \LogicException('commerce_history_changed');
      }
    });
  }

  /**
   * Reads one immutable component after both current access checks pass.
   */
  public function read(string $uuid, int $revisionId): ?array {
    return $this->run(function () use ($uuid, $revisionId): ?array {
      $this->authorize($uuid, $revisionId, 'read');
      $root = $this->root($uuid, $revisionId);
      $row = $this->row($uuid, $revisionId);
      $revision = $row === NULL ? NULL : CommerceRevision::decode($row, (int) $root[0]['revision_id'] === $revisionId);
      $this->authorize($uuid, $revisionId, 'read');
      if ($root !== $this->root($uuid, $revisionId) || $row !== $this->row($uuid, $revisionId)) {
        throw new \LogicException('commerce_history_changed');
      }
      return $revision;
    });
  }

  /**
   * Both independent authority decisions are mandatory, including on retries.
   */
  private function authorize(string $uuid, int $vid, string $operation): void {
    if (!Uuid::isValid($uuid) || $vid < 1) {
      throw new \InvalidArgumentException('commerce_history_identity_invalid');
    }
    $this->guard->assertRoot($uuid, $vid, $operation);
    $this->guard->assertCommerce($uuid, $vid, $operation);
  }

  /**
   * Locks the current root and selected history in that root's one lineage.
   */
  private function root(string $uuid, int $vid): array {
    $query = $this->database->select('agency_organization', 'o')->fields('o')->condition('uuid', $uuid);
    $query->forUpdate();
    $root = $query->execute()->fetchAssoc();
    $query = $this->database->select('agency_organization_revision', 'r')->fields('r')->condition('revision_id', $vid);
    $query->forUpdate();
    $revision = $query->execute()->fetchAssoc();
    if ($root === FALSE || $revision === FALSE || $root['uuid'] !== $uuid || (int) $root['id'] !== (int) $revision['id']) {
      throw new \LogicException('commerce_history_root_missing');
    }
    return [$root, $revision];
  }

  /**
   * Uses a current read even inside a caller's older MySQL snapshot.
   */
  private function row(string $uuid, int $vid): ?array {
    $query = $this->database->select(self::TABLE, 'c')->fields('c')
      ->condition('organization_uuid', $uuid)->condition('revision_id', $vid);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if ($row !== FALSE && $row['organization_uuid'] !== $uuid) {
      throw new \LogicException('commerce_history_identity_invalid');
    }
    return $row === FALSE ? NULL : $row;
  }

  /**
   * Preserves caller rollback and refuses callbacks that lose the owned scope.
   */
  private function run(\Closure $operation): mixed {
    $transaction = $this->database->startTransaction('agency_commerce_' . bin2hex(random_bytes(12)));
    try {
      $result = $operation();
      $client = $this->database->getClientConnection();
      if (!$this->database->transactionManager()->has($transaction->name())
        || !$client instanceof \PDO || !$client->inTransaction()) {
        throw new \LogicException('commerce_history_transaction_lost');
      }
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

}
