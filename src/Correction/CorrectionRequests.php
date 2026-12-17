<?php

declare(strict_types=1);

namespace Drupal\agency\Correction;

use Drupal\agency\Entity\CorrectionRequest;
use Drupal\agency\Evidence\MinimizedOutbox;
use Drupal\agency\Identity\PersonBindingInterface;
use Drupal\agency\Storage\TransactionScope;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * The submitCorrection action and the owner-only outcome record.
 *
 * Submitting changes nothing on the target. Only the module that owns the
 * target type resolves a correction, from inside its own amend action.
 */
final class CorrectionRequests {

  /**
   * Registered owners keyed by target entity type; NULL marks a conflict.
   *
   * @var array<string, \Drupal\agency\Correction\CorrectionTargetInterface|null>
   */
  private array $owners = [];

  /**
   * Indexes the tagged owners; a type claimed twice has no owner.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   The entity type manager.
   * @param \Drupal\agency\Identity\PersonBindingInterface $subject
   *   Resolves the acting entitled principal.
   * @param \Drupal\agency\Evidence\MinimizedOutbox $outbox
   *   Correction evidence outbox.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param iterable<mixed> $targets
   *   Services tagged agency.correction_target.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly PersonBindingInterface $subject,
    private readonly MinimizedOutbox $outbox,
    private readonly TimeInterface $time,
    iterable $targets,
  ) {
    foreach ($targets as $target) {
      if (!$target instanceof CorrectionTargetInterface) {
        continue;
      }
      $type = $target->targetEntityType();
      $this->owners[$type] = array_key_exists($type, $this->owners) ? NULL : $target;
    }
  }

  /**
   * Records a subject's correction request against one target revision.
   *
   * @param array<string, mixed> $input
   *   Requires target_entity_type, target_uuid, target_revision_id and
   *   requested_change. Optional not_after.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function submit(array $input, string $key): array {
    $this->assertRequest($input, $key);
    if (!$this->outbox->available()) {
      throw new CorrectionRefusal('unavailable');
    }
    $person = $this->subject->currentPerson();
    if ($person === NULL || !Uuid::isValid($person)) {
      throw new CorrectionRefusal('forbidden');
    }
    $semantic = $this->semantic($input);
    $owner = $this->owner($semantic['target_entity_type']);
    if ($owner === NULL) {
      throw new CorrectionRefusal('not_found');
    }
    $actor = hash('sha256', 'subject:' . $person);
    $intent = hash('sha256', json_encode(
      [$actor, 'submitCorrection', '', $key],
      JSON_THROW_ON_ERROR,
    ));
    ksort($semantic);
    $hash = hash('sha256', json_encode($semantic, JSON_THROW_ON_ERROR));
    $transaction = $this->database->startTransaction();
    try {
      $replay = $this->replay($intent, $hash, $person);
      if ($replay !== NULL) {
        TransactionScope::commit($transaction);
        return ['outcome' => 'committed', 'receipt' => $replay];
      }
      $subject = $owner->subjectOf(
        $semantic['target_uuid'],
        $semantic['target_revision_id'],
      );
      if ($subject === NULL) {
        throw new CorrectionRefusal('not_found');
      }
      if (!hash_equals($subject, $person)) {
        throw new CorrectionRefusal('not_record_subject');
      }
      $correction = $this->entities->getStorage('agency_correction_request')
        ->create($semantic + [
          'subject_person_uuid' => $person,
          'status' => 'submitted',
        ]);
      $correction->save();
      if (!$correction instanceof CorrectionRequest) {
        throw new CorrectionRefusal('failed');
      }
      $event = $this->outbox->recordRequired(
        'agency_correction_request',
        (string) $correction->uuid(),
        NULL,
        'submitCorrection',
        $actor,
        'submitted',
      );
      $receipt = [
        'id' => $event,
        'correction_id' => $correction->uuid(),
        'effective_at' => $this->time->getCurrentTime(),
        'state' => 'submitted',
      ];
      $this->database->insert('agency_correction_intent')->fields([
        'id' => $intent,
        'payload_hash' => $hash,
        'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
      ])->execute();
      TransactionScope::commit($transaction);
      return ['outcome' => 'committed', 'receipt' => $receipt];
    }
    catch (\Throwable $exception) {
      TransactionScope::rollBack($this->database, $transaction);
      $transaction = NULL;
      if ($exception instanceof CorrectionRefusal) {
        throw $exception;
      }
      throw new CorrectionRefusal('failed');
    }
  }

  /**
   * Records the applied or declined outcome from the owner's amend action.
   *
   * Call inside the owner's open domain transaction. The owner must be the
   * registered owner of the correction's target type, the correction must
   * target $targetUuid and it must still be submitted.
   *
   * @param \Drupal\agency\Correction\CorrectionTargetInterface $owner
   *   The calling owner, as registered.
   * @param string $correctionUuid
   *   The cited correction.
   * @param string $targetUuid
   *   The record the amend action writes.
   * @param string $outcome
   *   Either applied or declined.
   * @param string $reason
   *   Outcome reason; required when declined.
   * @param string $actorHash
   *   SHA-256 of the amending principal.
   *
   * @return string
   *   The correction evidence event UUID.
   */
  public function recordOutcome(
    CorrectionTargetInterface $owner,
    string $correctionUuid,
    string $targetUuid,
    string $outcome,
    string $reason,
    string $actorHash,
  ): string {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('An outcome must share the owner transaction.');
    }
    if (!in_array($outcome, ['applied', 'declined'], TRUE)
      || !Uuid::isValid($correctionUuid)
      || mb_strlen($reason) > 4000
      || ($outcome === 'declined' && trim($reason) === '')) {
      throw new CorrectionRefusal('invalid');
    }
    $lock = $this->database->select('agency_correction_request', 'c')
      ->fields('c', ['id', 'target_entity_type', 'target_uuid', 'status'])
      ->condition('uuid', $correctionUuid);
    $lock->forUpdate();
    $row = $lock->execute()->fetchAssoc();
    if (!$row) {
      throw new CorrectionRefusal('not_found');
    }
    $registered = $this->owner((string) $row['target_entity_type']);
    if ($registered === NULL || $registered !== $owner) {
      throw new CorrectionRefusal('forbidden');
    }
    if (!hash_equals((string) $row['target_uuid'], $targetUuid)) {
      throw new CorrectionRefusal('correction_mismatch');
    }
    if ($row['status'] !== 'submitted') {
      throw new CorrectionRefusal('already_resolved');
    }
    $storage = $this->entities->getStorage('agency_correction_request');
    $correction = $storage->loadUnchanged($row['id']);
    if (!$correction instanceof CorrectionRequest) {
      throw new CorrectionRefusal('not_found');
    }
    $correction->set('status', $outcome);
    $correction->set('outcome', $outcome);
    $correction->set('outcome_reason', trim($reason));
    $correction->set('resolving_action', $owner->resolvingAction());
    $correction->save();
    return $this->outbox->recordRequired(
      'agency_correction_request',
      $correctionUuid,
      NULL,
      $owner->resolvingAction(),
      $actorHash,
      $outcome,
    );
  }

  /**
   * Returns the owner registered by the module that provides the type.
   */
  private function owner(string $type): ?CorrectionTargetInterface {
    $owner = $this->owners[$type] ?? NULL;
    if ($owner === NULL) {
      return NULL;
    }
    $definition = $this->entities->getDefinition($type, FALSE);
    $parts = explode('\\', get_class($owner));
    if ($definition === NULL || ($parts[0] ?? '') !== 'Drupal'
      || ($parts[1] ?? '') !== $definition->getProvider()) {
      return NULL;
    }
    return $owner;
  }

  /**
   * Refuses tenant arguments, unknown fields, stale deadlines and bad keys.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   */
  private function assertRequest(array $input, string $key): void {
    if (array_key_exists('tenant', $input)) {
      throw new CorrectionRefusal('forbidden');
    }
    $allowed = [
      'target_entity_type',
      'target_uuid',
      'target_revision_id',
      'requested_change',
      'not_after',
    ];
    if (array_diff(array_keys($input), $allowed)) {
      throw new CorrectionRefusal('invalid');
    }
    if (isset($input['not_after'])
      && (!is_int($input['not_after'])
        || $input['not_after'] <= $this->time->getCurrentTime())) {
      throw new CorrectionRefusal('timeout');
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/', $key)) {
      throw new CorrectionRefusal('invalid');
    }
  }

  /**
   * Returns the canonical write payload after validation.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   *
   * @return array{target_entity_type: string, target_uuid: string, target_revision_id: int, requested_change: string}
   *   Canonical input.
   */
  private function semantic(array $input): array {
    $type = $input['target_entity_type'] ?? NULL;
    $uuid = $input['target_uuid'] ?? NULL;
    $revision = $input['target_revision_id'] ?? NULL;
    $change = $input['requested_change'] ?? NULL;
    if (!is_string($type) || !preg_match('/^agency_[a-z_]{1,58}$/', $type)
      || !is_string($uuid) || !Uuid::isValid($uuid)
      || !is_int($revision) || $revision < 1
      || !is_string($change) || trim($change) === ''
      || mb_strlen($change) > 4000) {
      throw new CorrectionRefusal('invalid');
    }
    return [
      'target_entity_type' => $type,
      'target_uuid' => $uuid,
      'target_revision_id' => $revision,
      'requested_change' => trim($change),
    ];
  }

  /**
   * Replays a matching receipt for the same subject, or refuses drift.
   *
   * @return array<string, mixed>|null
   *   Stored receipt, or NULL when this is a new intent.
   */
  private function replay(string $intent, string $hash, string $person): ?array {
    $row = $this->database->select('agency_correction_intent', 'i')
      ->fields('i')
      ->condition('id', $intent)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    if (!hash_equals($row['payload_hash'], $hash)) {
      throw new CorrectionRefusal('invalid');
    }
    $receipt = json_decode($row['receipt'], TRUE, 16, JSON_THROW_ON_ERROR);
    $loaded = $this->entities->getStorage('agency_correction_request')
      ->loadByProperties(['uuid' => $receipt['correction_id']]);
    $correction = $loaded ? reset($loaded) : NULL;
    if (!$correction instanceof CorrectionRequest
      || $correction->get('subject_person_uuid')->value !== $person) {
      throw new CorrectionRefusal('not_found');
    }
    return $receipt;
  }

}
