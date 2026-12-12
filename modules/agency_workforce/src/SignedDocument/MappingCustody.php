<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\SignedDocument;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Inserts Agency-owned signed-document mappings under unique SQL constraints.
 *
 * Host entity routes and provider adapters stay separate. This owner refuses
 * colliding envelope, open-slot and idempotency identities without transferring
 * installed mapping authority.
 *
 * @internal
 */
final class MappingCustody {

  /**
   * SQL relation that holds portable signed-document mappings.
   */
  public const TABLE = 'agency_signed_document_mapping';

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Inserts one pending mapping and returns its integer id.
   *
   * @param array{
   *   uuid?: string,
   *   envelope_ref: string,
   *   uid: int,
   *   document_kind: string,
   *   expires_at: int,
   *   attach_on_verify?: bool,
   *   idempotency_key?: ?string,
   *   created?: int,
   *   changed?: int,
   *   created_by?: ?int
   * } $values
   *   Qualified mapping fields for a new open row.
   */
  public function insertPending(array $values): int {
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      throw new \UnexpectedValueException('signed_document_configuration');
    }
    foreach (['envelope_ref', 'uid', 'document_kind', 'expires_at'] as $required) {
      Qualification::require(array_key_exists($required, $values), 'mapping_fields');
    }
    $allowed = [
      'uuid', 'envelope_ref', 'uid', 'document_kind', 'expires_at',
      'attach_on_verify', 'idempotency_key', 'created', 'changed', 'created_by',
    ];
    Qualification::require(!array_diff(array_keys($values), $allowed), 'mapping_fields');
    Qualification::require(Qualification::envelope($values['envelope_ref'])
      && Qualification::id($values['uid'])
      && in_array($values['document_kind'], MappingSnapshot::CLASS_KINDS, TRUE)
      && Qualification::quantity($values['expires_at']), 'mapping_identity');
    $uuid = $values['uuid'] ?? NULL;
    if ($uuid === NULL) {
      $uuid = sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff), random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000,
        random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
      );
    }
    Qualification::require(Qualification::uuid($uuid), 'mapping_identity');
    $attach = $values['attach_on_verify'] ?? FALSE;
    $idempotency = array_key_exists('idempotency_key', $values) ? $values['idempotency_key'] : NULL;
    Qualification::require(is_bool($attach)
      && ($idempotency === NULL || Qualification::retryKey($idempotency)), 'mapping_settings');
    $created = $values['created'] ?? $values['expires_at'];
    $changed = $values['changed'] ?? $created;
    $createdBy = array_key_exists('created_by', $values) ? $values['created_by'] : NULL;
    Qualification::require(Qualification::quantity($created) && Qualification::quantity($changed)
      && ($createdBy === NULL || Qualification::id($createdBy)), 'mapping_time');
    $row = [
      'uuid' => $uuid,
      'envelope_ref' => $values['envelope_ref'],
      'uid' => $values['uid'],
      'document_kind' => $values['document_kind'],
      'state' => DocumentState::PENDING,
      'expires_at' => $values['expires_at'],
      'open_slot' => $values['uid'] . ':' . $values['document_kind'],
      'lease_until' => NULL,
      'lease_file_hash' => NULL,
      'file_sha256' => NULL,
      'signed_at' => NULL,
      'signer_count' => NULL,
      'attach_on_verify' => $attach ? 1 : 0,
      'idempotency_key' => $idempotency,
      'created' => $created,
      'changed' => $changed,
      'created_by' => $createdBy,
    ];
    try {
      return (int) $this->database->insert(self::TABLE)->fields($row)->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new \UnexpectedValueException('signed_document_mapping_collision');
    }
  }

  /**
   * Clears the open slot for a terminal mapping under the caller's transaction.
   */
  public function releaseOpenSlot(int $id): void {
    Qualification::require(Qualification::id($id), 'mapping_identity');
    if (!$this->database->inTransaction()) {
      throw new \UnexpectedValueException('signed_document_transaction_boundary');
    }
    $updated = $this->database->update(self::TABLE)
      ->fields(['open_slot' => NULL, 'state' => DocumentState::ATTACHED])
      ->condition('id', $id)
      ->condition('state', DocumentState::NON_TERMINAL, 'IN')
      ->execute();
    Qualification::require($updated === 1, 'mapping_state');
  }

  /**
   * Reads one mapping row without entity-cache mediation.
   *
   * @return array<string, mixed>|null
   *   The stored row, or NULL.
   */
  public function load(int $id): ?array {
    Qualification::require(Qualification::id($id), 'mapping_identity');
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      throw new \UnexpectedValueException('signed_document_configuration');
    }
    $row = $this->database->select(self::TABLE, 'm')->fields('m')->condition('id', $id)->execute()->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

}
