<?php

declare(strict_types=1);

namespace Drupal\agency_proposal;

use Drupal\agency_proposal\Entity\ProposalResponse;
use Drupal\agency_proposal\Entity\ProposalSubmission;
use Drupal\agency_proposal\Entity\Solicitation;
use Drupal\agency_proposal\Exception\ProposalRefusal;
use Drupal\user\UserInterface;

/**
 * Named submitResponse action: approval and an immutable submission record.
 *
 * The reviewer names the exact response revision they approve. The only
 * adapter is a manual verified receipt: the response was delivered outside
 * Agency through a host-defined channel term, and the reviewer records the
 * File Gate reference of the verified receipt. The submission time is the
 * time that receipt is recorded; an optional delivery time from the
 * receipt is stored beside it. Agency transmits nothing to an issuer or
 * portal.
 */
final class SubmitResponse extends ProposalAction {

  /**
   * {@inheritdoc}
   */
  protected const OPERATION = 'submitResponse';

  /**
   * {@inheritdoc}
   */
  protected const PERMISSION = 'approve agency proposals';

  /**
   * {@inheritdoc}
   */
  protected const INPUT = [
    'response_uuid',
    'response_revision_id',
    'channel',
    'receipt_reference',
    'delivered_at',
    'late_reason',
  ];

  /**
   * {@inheritdoc}
   */
  protected function semantic(array $input): array {
    return [
      'response_uuid' => $this->uuid($input['response_uuid'] ?? NULL),
      'response_revision_id' => $this->positive($input['response_revision_id'] ?? NULL),
      'channel' => $this->positive($input['channel'] ?? NULL),
      'receipt_reference' => $this->uuid($input['receipt_reference'] ?? NULL),
      'delivered_at' => isset($input['delivered_at'])
        ? $this->positive($input['delivered_at'])
        : NULL,
      'late_reason' => isset($input['late_reason'])
        ? $this->text($input['late_reason'], static::TEXT_LIMIT)
        : NULL,
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function write(array $semantic, UserInterface $account, string $actor): array {
    $this->assertTerm($semantic['channel'], 'agency_submission_channel');
    // Lock the solicitation before the response, in the same order as
    // draftResponse, so concurrent writers cannot deadlock.
    $parent = $this->database->select('agency_proposal_response', 'r')
      ->fields('r', ['solicitation_uuid'])
      ->condition('uuid', $semantic['response_uuid'])
      ->execute()
      ->fetchField();
    if (!is_string($parent) || $parent === '') {
      throw new ProposalRefusal('not_found');
    }
    $solicitation = $this->lock('agency_solicitation', $parent);
    $response = $this->lock('agency_proposal_response', $semantic['response_uuid']);
    if (!$solicitation instanceof Solicitation
      || !$response instanceof ProposalResponse
      || $response->get('solicitation_uuid')->value !== $parent) {
      throw new ProposalRefusal('not_found');
    }
    if ($response->get('status')->value !== 'draft') {
      throw new ProposalRefusal('conflict');
    }
    $revision = (int) $response->getRevisionId();
    if ($revision !== $semantic['response_revision_id']) {
      throw new ProposalRefusal('stale');
    }
    if ($solicitation->get('status')->value !== 'pursuing') {
      throw new ProposalRefusal('conflict');
    }
    $pinned = (int) $response->get('solicitation_revision_id')->value;
    if ($this->amendmentRevisionId($solicitation) !== $pinned) {
      throw new ProposalRefusal('stale');
    }

    // approver_is_not_author.
    $uid = (int) $account->id();
    if ($uid === (int) $response->get('author_uid')->target_id
      || $uid === (int) $response->get('revision_user')->target_id) {
      throw new ProposalRefusal('self_approval_denied');
    }
    // mandatory_requirements_covered.
    $coverage = $this->coverage($revision);
    foreach ($this->revisionRequirements($solicitation->uuid(), $pinned) as $uuid => $requirement) {
      if ($requirement->get('mandatory')->value && ($coverage[$uuid] ?? NULL) !== 'covered') {
        throw new ProposalRefusal('mandatory_requirement_uncovered');
      }
    }
    // The submission time is the time the receipt is recorded. A delivery
    // time reported by the receipt is kept beside it and cannot be later.
    $now = $this->time->getCurrentTime();
    if ($semantic['delivered_at'] !== NULL && $semantic['delivered_at'] > $now) {
      throw new ProposalRefusal('invalid');
    }
    // before_deadline_or_reason_recorded, against the recorded time.
    if ($now > (int) $solicitation->get('response_deadline')->value
      && $semantic['late_reason'] === NULL) {
      throw new ProposalRefusal('deadline_passed_without_reason');
    }

    $digest = hash('sha256', json_encode([
      'response_uuid' => $response->uuid(),
      'response_revision_id' => $revision,
      'solicitation_uuid' => $solicitation->uuid(),
      'solicitation_revision_id' => $pinned,
      'author_uid' => (int) $response->get('author_uid')->target_id,
      'content_reference' => (string) $response->get('content_reference')->value,
      'coverage' => $coverage,
    ], JSON_THROW_ON_ERROR));
    $submission = $this->entities->getStorage('agency_proposal_submission')->create([
      'response_uuid' => $response->uuid(),
      'response_revision_id' => $revision,
      'response_digest' => $digest,
      'channel' => $semantic['channel'],
      'submitted_at' => $now,
      'delivered_at' => $semantic['delivered_at'],
      'receipt_reference' => $semantic['receipt_reference'],
      'late_reason' => $semantic['late_reason'],
    ]);
    if (!$submission instanceof ProposalSubmission) {
      throw new ProposalRefusal('failed');
    }
    $submission->save();

    // Freeze the response: a terminal revision with the approved content.
    $response->set('status', 'submitted');
    $response->setNewRevision(TRUE);
    $response->set('revision_user', $uid);
    $response->set('revision_created', $now);
    $response->save();
    $this->storeCoverage($response, $coverage);

    $event = $this->outbox->recordRequired(
      'agency_proposal_submission',
      (string) $submission->uuid(),
      NULL,
      self::OPERATION,
      $actor,
      'submitted',
    );
    return [
      'id' => $event,
      'submission_id' => $submission->uuid(),
      'response_id' => $response->uuid(),
      'response_revision_id' => $revision,
      'response_digest' => $digest,
      'state' => 'submitted',
      'effective_at' => $now,
    ];
  }

}
