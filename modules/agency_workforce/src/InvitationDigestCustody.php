<?php

declare(strict_types=1);

namespace Drupal\agency_workforce;

use Drupal\agency_workforce\Exception\InvitationRefusal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Agency-owned invitation digests keyed by collection and digest.
 *
 * Default ports stay unavailable. A host must wire this store explicitly. It
 * never falls back to key/value storage and never rehashes an existing digest.
 *
 * @internal
 */
final class InvitationDigestCustody implements InvitationStoreInterface {

  /**
   * SQL relation that holds portable invitation digests.
   */
  public const TABLE = 'agency_workforce_invitation';

  public function __construct(
    private readonly Connection $database,
    private readonly string $collection,
  ) {
    if ($collection === '' || strlen($collection) > 128) {
      throw new InvitationRefusal('configuration');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function connection(): Connection {
    return $this->database;
  }

  /**
   * {@inheritdoc}
   */
  public function collection(): string {
    return $this->collection;
  }

  /**
   * {@inheritdoc}
   */
  public function lookupDigest(string $digest, bool $lock = FALSE): ?InvitationRecord {
    $row = $this->row($digest, $lock);
    return $row === NULL ? NULL : $this->record($digest, $row);
  }

  /**
   * {@inheritdoc}
   */
  public function insertDigest(InvitationRecord $record): void {
    $this->assertTransaction();
    $this->assertTable();
    if ($record->collection !== $this->collection) {
      throw new InvitationRefusal('configuration');
    }
    $payload = ['email' => $record->contact, 'type' => $record->classification];
    if ($record->language !== NULL) {
      $payload['langcode'] = $record->language;
    }
    try {
      $this->database->insert(self::TABLE)->fields([
        'collection' => $record->collection,
        'digest' => $record->digest,
        'value' => $this->encode($payload),
        'expire' => $record->expires,
      ])->execute();
    }
    catch (IntegrityConstraintViolationException) {
      throw new InvitationRefusal('collision');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function consume(InvitationRecord $record): int {
    $this->assertTransaction();
    $row = $this->row($record->digest, TRUE);
    if ($row === NULL || $record->collection !== $this->collection) {
      return 0;
    }
    $current = $this->record($record->digest, $row);
    if ($current->version !== $record->version
      || $current->contact !== $record->contact
      || $current->classification !== $record->classification
      || $current->language !== $record->language
      || $current->expires !== $record->expires) {
      return 0;
    }
    // Bind original payload bytes as a LOB so PostgreSQL does not treat NUL
    // bytes as text. MySQL accepts the same placeholder. Drivers expose the
    // client statement beyond StatementInterface; refuse unknown wrappers.
    $statement = $this->database->prepareStatement(
      'DELETE FROM {' . self::TABLE . '} WHERE [collection] = :collection AND [digest] = :digest AND [expire] = :expires AND [value] = :payload',
      [],
      TRUE,
    );
    $clientGetter = [$statement, 'getClientStatement'];
    if (!is_callable($clientGetter)) {
      throw new InvitationRefusal('configuration');
    }
    $client = $clientGetter();
    if (!$client instanceof \PDOStatement) {
      throw new InvitationRefusal('configuration');
    }
    $client->bindValue(':collection', $record->collection);
    $client->bindValue(':digest', $record->digest);
    $client->bindValue(':expires', $record->expires, \PDO::PARAM_INT);
    $client->bindValue(':payload', $row['value'], \PDO::PARAM_LOB);
    $statement->execute(NULL);
    return $statement->rowCount();
  }

  /**
   * Encodes the compatibility payload without inventing fields.
   *
   * @param array{email: string, type: string, langcode?: string} $payload
   *   Contact, classification and optional retained language.
   */
  private function encode(array $payload): string {
    return serialize($payload);
  }

  /**
   * Loads the original row without extending or filtering its expiry.
   *
   * @return array{value: string, expire: int}|null
   *   Exact stored bytes and absolute expiry, or NULL.
   */
  private function row(string $digest, bool $lock): ?array {
    $this->assertTable();
    if (!preg_match('/^[a-f0-9]{64}$/D', $digest)) {
      throw new InvitationRefusal('invalid_invitation');
    }
    if ($lock) {
      $this->assertTransaction();
    }
    $query = $this->database->select(self::TABLE, 'i')
      ->fields('i', ['value', 'expire'])
      ->condition('collection', $this->collection)
      ->condition('digest', $digest);
    if ($lock) {
      $query->forUpdate();
    }
    $row = $query->execute()->fetchAssoc();
    if ($row === FALSE) {
      return NULL;
    }
    $value = $row['value'];
    if (is_resource($value)) {
      $value = stream_get_contents($value);
    }
    if (!is_string($value) || $value === '') {
      throw new InvitationRefusal('invalid_invitation');
    }
    return [
      'value' => $value,
      'expire' => (int) $row['expire'],
    ];
  }

  /**
   * Versions cover original payload bytes and absolute expiry together.
   *
   * @param string $digest
   *   Exact digest identity for the stored invitation.
   * @param array{value: string, expire: int} $row
   *   Exact stored bytes and expiry.
   */
  private function record(string $digest, array $row): InvitationRecord {
    $payload = unserialize($row['value'], ['allowed_classes' => FALSE]);
    if (!is_array($payload)) {
      throw new InvitationRefusal('invalid_invitation');
    }
    return InvitationRecord::fromStorage(
      $this->collection,
      $digest,
      $payload,
      $row['expire'],
      hash('sha256', $row['value'] . "\0" . $row['expire']),
    );
  }

  /**
   * Refuses standalone mutations or locks without the caller transaction.
   */
  private function assertTransaction(): void {
    if (!$this->database->inTransaction()) {
      throw new InvitationRefusal('transaction_boundary');
    }
  }

  /**
   * Requires the installed Agency custody table without creating it.
   */
  private function assertTable(): void {
    if (!$this->database->schema()->tableExists(self::TABLE)) {
      throw new InvitationRefusal('configuration');
    }
  }

}
