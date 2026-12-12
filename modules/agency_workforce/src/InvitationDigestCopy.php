<?php

declare(strict_types=1);

namespace Drupal\agency_workforce;

use Drupal\agency_workforce\Exception\InvitationRefusal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Copies legacy invitation digests into Agency custody without cutover.
 *
 * Source identity remains (collection, digest). Absolute expiry and payload
 * bytes are preserved. Digest plaintext is never accepted. Enabling the copy
 * does not flip workforce authority or enable dormant client-access modules.
 *
 * @internal
 */
final class InvitationDigestCopy {

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * Inserts one legacy snapshot into Agency custody under a root transaction.
   *
   * @param array{collection: string, digest: string, value: string, expire: int} $legacy
   *   Exact legacy collection, digest, serialized payload bytes and expiry.
   */
  public function copyLegacyRow(array $legacy): void {
    if (!$this->database->inTransaction()) {
      throw new InvitationRefusal('transaction_boundary');
    }
    if (!$this->database->schema()->tableExists(InvitationDigestCustody::TABLE)) {
      throw new InvitationRefusal('configuration');
    }
    foreach (['collection', 'digest', 'value', 'expire'] as $field) {
      if (!array_key_exists($field, $legacy)) {
        throw new InvitationRefusal('invalid_invitation');
      }
    }
    $collection = $legacy['collection'];
    $digest = $legacy['digest'];
    $value = $legacy['value'];
    $expire = $legacy['expire'];
    if (!is_string($collection) || $collection === '' || strlen($collection) > 128
      || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)
      || !is_string($value) || $value === ''
      || !is_int($expire) || $expire <= 0) {
      throw new InvitationRefusal('invalid_invitation');
    }
    // Refuse a digest that was hashed again: hex of a digest is 128 chars and
    // already fails the 64-char check above. Also refuse payload that is not
    // the known invitation shape so a copied digest cannot invent authority.
    $payload = unserialize($value, ['allowed_classes' => FALSE]);
    InvitationRecord::fromStorage($collection, $digest, is_array($payload) ? $payload : [], $expire, 'preflight');
    try {
      $this->database->insert(InvitationDigestCustody::TABLE)->fields([
        'collection' => $collection,
        'digest' => $digest,
        'value' => $value,
        'expire' => $expire,
      ])->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new InvitationRefusal('collision');
    }
  }

  /**
   * Confirms Agency custody matches an expected legacy snapshot byte-for-byte.
   *
   * @param array{collection: string, digest: string, value: string, expire: int} $expected
   *   Legacy values that must already exist under Agency custody.
   */
  public function reconcile(array $expected): void {
    if (!$this->database->schema()->tableExists(InvitationDigestCustody::TABLE)) {
      throw new InvitationRefusal('configuration');
    }
    foreach (['collection', 'digest', 'value', 'expire'] as $field) {
      if (!array_key_exists($field, $expected)) {
        throw new InvitationRefusal('invalid_invitation');
      }
    }
    if (!is_string($expected['collection']) || !is_string($expected['digest'])
      || !is_string($expected['value']) || !is_int($expected['expire'])) {
      throw new InvitationRefusal('invalid_invitation');
    }
    $row = $this->database->select(InvitationDigestCustody::TABLE, 'i')
      ->fields('i', ['value', 'expire'])
      ->condition('collection', $expected['collection'])
      ->condition('digest', $expected['digest'])
      ->execute()
      ->fetchAssoc();
    if ($row === FALSE) {
      throw new InvitationRefusal('storage_conflict');
    }
    if (is_resource($row['value'])) {
      $row['value'] = stream_get_contents($row['value']);
    }
    if (!is_string($row['value'])
      || !hash_equals($expected['value'], $row['value'])
      || (int) $row['expire'] !== $expected['expire']) {
      throw new InvitationRefusal('storage_conflict');
    }
  }

}
