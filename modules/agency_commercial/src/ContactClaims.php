<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Records immutable source-event claims without creating a commercial record.
 *
 * Installed type/table mappings and the eligible source reader are trusted host
 * adapters. This internal service confers no transport or contact permission.
 */
final class ContactClaims {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $clock,
    private readonly string $contactType,
    private readonly string $claimsTable,
    private readonly string $organizationField = 'organization_name',
  ) {}

  /**
   * Reads an eligible locked source inside the claim transaction.
   *
   * The adapter returns NULL or {token: string, data: array} using fresh stored
   * state. It must lock the source and verify its current intake eligibility.
   * Source tokens are opaque event identifiers, not necessarily RFC UUIDs.
   */
  public function fromSource(\Closure $source): ?array {
    $transaction = $this->database->startTransaction();
    try {
      $snapshot = $source();
      $result = $snapshot === NULL ? NULL : $this->record($snapshot);
      IntakeTransaction::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Returns at most 100 claims only through the host's current private door.
   */
  public function read(int $contactId, \Closure $authorize): array {
    $authorize();
    $rows = $this->database->select($this->claimsTable, 'c')->fields('c')
      ->condition('contact_id', $contactId)->orderBy('created', 'DESC')
      ->orderBy('source_uuid')->range(0, 100)->execute();
    $claims = [];
    foreach ($rows as $row) {
      $claims[] = json_decode($row->claims, TRUE, flags: JSON_THROW_ON_ERROR) + ['source_uuid' => $row->source_uuid];
    }
    $authorize();
    return $claims;
  }

  /**
   * Retains the original source claims, including conflicts and merge hints.
   */
  private function record(array $source): ?array {
    if (!is_string($source['token'] ?? NULL) || $source['token'] === '' || mb_strlen($source['token']) > 128
      || !is_array($source['data'] ?? NULL)) {
      throw new \InvalidArgumentException('Use an eligible stored source event.');
    }
    $data = $source['data'];
    $email = $data['email'] ?? NULL;
    if (!is_string($email) || strlen($email) > 1024) {
      return NULL;
    }
    $lookup = new ContactLookup($this->entities, $this->contactType);
    $result = $lookup->lookup($email);
    $contact = NULL;
    if ($result !== NULL && $result['contact_id'] !== NULL) {
      $id = $result['contact_id'];
      $locked = $this->lockCurrentMatch($email);
      if ((int) $locked['id'] !== $id) {
        throw new ConflictHttpException('Contact selection changed during source review.');
      }
      $storage = $this->entities->getStorage($this->contactType);
      $storage->resetCache([$id]);
      $contact = $storage->loadUnchanged($id);
      // The match lock is a current read. An ordinary reload can remain on an
      // older MySQL snapshot, including a same-revision restriction change.
      if (!$contact instanceof ContentEntityInterface
        || $contact->uuid() !== $locked['uuid']
        || (int) $contact->getRevisionId() !== (int) $locked['revision']
        || (string) $contact->get('contact_restriction')->value !== (string) ($locked['contact_restriction'] ?? '')
        || (string) $contact->get('mailbox_kind')->value !== (string) ($locked['mailbox_kind'] ?? '')
        || (string) ($contact->get('client_user')->target_id ?? '') !== (string) ($locked['client_user'] ?? '')
        || (string) $contact->label() !== (string) ($locked['label'] ?? '')
        || (string) $contact->get($this->organizationField)->value !== (string) ($locked['organization'] ?? '')) {
        throw new ConflictHttpException('Contact selection changed during source review.');
      }
    }
    if ($result === NULL) {
      return NULL;
    }
    $name = trim(implode(' ', array_filter([$data['first_name'] ?? '', $data['last_name'] ?? ''], 'is_string')));
    if ($name === '' && is_string($data['name'] ?? NULL)) {
      $name = $data['name'];
    }
    $organization = is_string($data['organization'] ?? NULL) ? $data['organization'] : '';
    $claim = [
      'email_original' => $email,
      'name' => mb_substr($name, 0, 255),
      'organization' => mb_substr($organization, 0, 255),
      'conflict' => $contact && (($name !== '' && $name !== $contact->label()) || ($organization !== '' && $organization !== $contact->get($this->organizationField)->value)),
      'merge_hint' => $result['merge_hint'],
    ];
    $this->database->merge($this->claimsTable)->key('source_uuid', $source['token'])->insertFields([
      'source_uuid' => $source['token'],
      'contact_id' => $result['contact_id'] ?? 0,
      'claims' => json_encode($claim, JSON_THROW_ON_ERROR),
      'created' => $this->clock->getCurrentTime(),
    ])->execute();
    return $result;
  }

  /**
   * Locks the one current exact match, or refuses when that set has changed.
   *
   * Entity queries are snapshot reads. A second committed contact with the
   * same key stays invisible to them on MySQL repeatable read, so the exact
   * set has to be read with the row lock.
   *
   * @return array<string, mixed>
   *   The current id, revision, uuid and decision columns.
   */
  private function lockCurrentMatch(string $email): array {
    $key = ContactEmail::key($email);
    $storage = $this->entities->getStorage($this->contactType);
    $type = $this->entities->getDefinition($this->contactType);
    $idKey = $type->getKey('id');
    $revisionKey = $type->getKey('revision');
    $uuidKey = $type->getKey('uuid');
    $label = $type->getKey('label');
    $dataTable = $type->getDataTable() ?: $type->getBaseTable();
    if ($key === '' || !$storage instanceof SqlContentEntityStorage || !$type->isRevisionable()
      || !is_string($idKey) || !is_string($revisionKey) || !is_string($uuidKey) || !is_string($label)
      || !is_string($dataTable)) {
      throw new \LogicException('Contact claims require revisioned SQL identity.');
    }
    $mapping = $storage->getTableMapping();
    $fields = [
      'email_match_key' => 'value',
      'merged_into' => 'target_id',
      'contact_restriction' => 'value',
      'mailbox_kind' => 'value',
      'client_user' => 'target_id',
      $label => 'value',
      $this->organizationField => 'value',
    ];
    $columns = [];
    foreach ($fields as $field => $property) {
      $names = $mapping->getColumnNames($field);
      if (!isset($names[$property]) || $mapping->getFieldTableName($field) !== $dataTable) {
        throw new \LogicException('Contact claims require current shared match columns.');
      }
      $columns[$field] = $names[$property];
    }
    $required = [
      'email_match_key',
      'merged_into',
      'contact_restriction',
      'mailbox_kind',
      'client_user',
      $label,
      $this->organizationField,
    ];
    foreach ($required as $field) {
      if (!isset($columns[$field])) {
        throw new \LogicException('Contact claims require current shared match columns.');
      }
    }
    $query = $this->database->select($dataTable, 'c');
    $query->addField('c', $idKey, 'id');
    $query->addField('c', $revisionKey, 'revision');
    $query->addField('c', $uuidKey, 'uuid');
    $query->addField('c', $columns['contact_restriction'], 'contact_restriction');
    $query->addField('c', $columns['mailbox_kind'], 'mailbox_kind');
    $query->addField('c', $columns['client_user'], 'client_user');
    $query->addField('c', $columns[$label], 'label');
    $query->addField('c', $columns[$this->organizationField], 'organization');
    $query->condition($columns['email_match_key'], $key);
    $query->isNull($columns['merged_into']);
    if ($type->isTranslatable()) {
      $query->condition('default_langcode', 1);
    }
    $query->orderBy($idKey);
    $query->forUpdate();
    $rows = [];
    $selected = $query->execute();
    if (!$selected) {
      throw new \LogicException('Contact match lock did not run.');
    }
    while ($row = $selected->fetchAssoc()) {
      $rows[] = $row;
    }
    if (count($rows) !== 1) {
      throw new ConflictHttpException('Contact selection changed during source review.');
    }
    return $rows[0];
  }

}
