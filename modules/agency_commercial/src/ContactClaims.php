<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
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
      $type = $this->entities->getDefinition($this->contactType);
      if (!$type->isRevisionable() || !$type->getKey('uuid')) {
        throw new \LogicException('Contact claims require revisioned identity.');
      }
      $query = $this->database->select($type->getBaseTable(), 'c')
        ->fields('c', [$type->getKey('id'), $type->getKey('revision'), $type->getKey('uuid')])
        ->condition($type->getKey('id'), $id);
      $query->forUpdate();
      $locked = $query->execute()->fetchAssoc();
      $result = $lookup->lookup($email);
      if (($result['contact_id'] ?? NULL) !== $id) {
        throw new ConflictHttpException('Contact selection changed during source review.');
      }
      $storage = $this->entities->getStorage($this->contactType);
      $storage->resetCache([$id]);
      $contact = $storage->loadUnchanged($id);
      // A locking read sees the latest commit, while MySQL's ordinary entity
      // reload can still see an older repeatable-read snapshot. Refuse before
      // recording claims or returning that snapshot's permissive decision.
      if (!$contact instanceof ContentEntityInterface || $locked === FALSE
        || $contact->uuid() !== $locked[$type->getKey('uuid')]
        || (int) $contact->getRevisionId() !== (int) $locked[$type->getKey('revision')]) {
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

}
