<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_proposal\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Deny paths and submitResponse criteria, each with its stable reason.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ProposalDenialTest extends ProposalKernelTestBase {

  /**
   * Anonymous, ungranted and user 1 callers are refused before any write.
   */
  public function testCallersWithoutExplicitGrantAreForbidden(): void {
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    foreach ([new AnonymousUserSession(), $this->user('example-reader'), $admin, $this->reviewer] as $i => $account) {
      $this->actAs($account);
      $this->assertRefused('forbidden', 'record_solicitation', $this->solicitationInput(), 'forbidden-' . $i . '-key');
    }
    $this->assertSame(0, $this->stored('agency_solicitation'));
  }

  /**
   * A coordinator without the approve grant cannot submit.
   */
  public function testCoordinatorCannotSubmit(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->assertRefused('forbidden', 'submit_response', $this->submitInput($draft), 'coordinator-submit');
    $this->assertSame(0, $this->stored('agency_proposal_submission'));
  }

  /**
   * Tenant arguments, unknown keys, bad keys and past not_after are refused.
   */
  public function testRequestShapeIsRefusedFirst(): void {
    $this->assertRefused('forbidden', 'record_solicitation', $this->solicitationInput(['tenant' => 'other']), 'shape-tenant');
    $this->assertRefused('invalid', 'record_solicitation', $this->solicitationInput(['extra' => 1]), 'shape-extra');
    $this->assertRefused('invalid', 'record_solicitation', $this->solicitationInput(), 'short');
    $this->assertRefused('timeout', 'record_solicitation', $this->solicitationInput(['not_after' => $this->now() - 1]), 'shape-timeout');
    $this->assertRefused('invalid', 'record_solicitation', $this->solicitationInput(['source_document_digest' => 'not-a-digest']), 'shape-digest');
    $this->assertRefused('invalid', 'record_solicitation', $this->solicitationInput(['questions_deadline' => $this->now() + 999999]), 'shape-questions');
    $this->assertSame(0, $this->stored('agency_solicitation'));
  }

  /**
   * A category or channel outside its host vocabulary is refused.
   */
  public function testTermsMustBelongToTheirVocabulary(): void {
    $input = $this->solicitationInput();
    $input['requirements'][0]['category'] = $this->channel;
    $this->assertRefused('invalid', 'record_solicitation', $input, 'vocab-category');
    $this->assertSame(0, $this->stored('agency_compliance_requirement'));

    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->actAs($this->reviewer);
    $this->assertRefused('invalid', 'submit_response', $this->submitInput($draft, ['channel' => $this->category]), 'vocab-channel');
    $this->assertSame(0, $this->stored('agency_proposal_submission'));
  }

  /**
   * A bid decision needs a reason, names the current revision and is once.
   */
  public function testDecideBidDenials(): void {
    $recorded = $this->act('record_solicitation', $this->solicitationInput(), 'decide-record');
    $base = [
      'solicitation_uuid' => $recorded['solicitation_id'],
      'revision_id' => $recorded['revision_id'],
      'decision' => 'decline',
      'reason' => 'Synthetic capacity limit.',
    ];
    $this->assertRefused('invalid', 'decide_bid', ['reason' => ' '] + $base, 'decide-blank');
    $this->assertRefused('invalid', 'decide_bid', ['decision' => 'maybe'] + $base, 'decide-maybe');
    $this->assertRefused('stale', 'decide_bid', ['revision_id' => $recorded['revision_id'] + 99] + $base, 'decide-stale');
    $declined = $this->act('decide_bid', $base, 'decide-decline');
    $this->assertSame('declined', $declined['state']);
    $this->assertRefused('conflict', 'decide_bid', ['revision_id' => $declined['revision_id'], 'decision' => 'pursue'] + $base, 'decide-again');
    // A declined solicitation accepts no amendment or draft.
    $this->assertRefused('conflict', 'amend_solicitation', [
      'solicitation_uuid' => $recorded['solicitation_id'],
      'base_revision_id' => $declined['revision_id'],
      'source_document_reference' => '00000000-0000-4000-8000-000000000102',
      'source_document_digest' => hash('sha256', 'example-source-2'),
      'response_deadline' => $this->now() + 86400,
      'requirements' => [],
    ], 'decide-amend');
    $this->assertRefused('conflict', 'draft_response', [
      'solicitation_uuid' => $recorded['solicitation_id'],
      'solicitation_revision_id' => $recorded['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000201',
      'coverage' => [],
    ], 'decide-draft');
  }

  /**
   * Concurrent writer: an amendment built on a superseded revision is stale.
   */
  public function testAmendmentOnSupersededBaseIsStale(): void {
    $solicitation = $this->pursuedSolicitation();
    $amend = [
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'base_revision_id' => $solicitation['revision_id'],
      'source_document_reference' => '00000000-0000-4000-8000-000000000102',
      'source_document_digest' => hash('sha256', 'example-source-2'),
      'response_deadline' => $this->now() + 86400,
      'requirements' => [],
    ];
    $this->assertRefused('stale', 'amend_solicitation', $amend, 'amend-stale');
    $amend['base_revision_id'] = $solicitation['decision_revision_id'];
    $amend['source_document_digest'] = hash('sha256', 'example-source-1');
    $this->assertRefused('invalid', 'amend_solicitation', $amend, 'amend-same-digest');
  }

  /**
   * Coverage may name only requirements of the pinned revision.
   */
  public function testCoverageOfAnotherRevisionIsRefused(): void {
    $solicitation = $this->pursuedSolicitation();
    $other = $this->act('record_solicitation', $this->solicitationInput(['title' => 'Example other']), 'other-record');
    $this->assertRefused('invalid', 'draft_response', [
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $solicitation['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000201',
      'coverage' => [['requirement_uuid' => $other['requirements'][0], 'status' => 'covered']],
    ], 'coverage-foreign');
    $this->assertSame(0, $this->stored('agency_proposal_response'));
  }

  /**
   * Criterion approver_is_not_author: self_approval_denied.
   */
  public function testAuthorCannotApproveOwnResponse(): void {
    $this->actAs($this->both);
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->assertRefused('self_approval_denied', 'submit_response', $this->submitInput($draft), 'self-submit');
    $this->assertSame(0, $this->stored('agency_proposal_submission'));
  }

  /**
   * The last revision's editor is also an author of that revision.
   */
  public function testRevisingEditorCannotApprove(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->actAs($this->both);
    $revised = $this->act('draft_response', [
      'response_uuid' => $draft['response_id'],
      'base_revision_id' => $draft['revision_id'],
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $solicitation['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000203',
      'coverage' => [['requirement_uuid' => $solicitation['requirements'][0], 'status' => 'covered']],
    ], 'editor-draft');
    $this->assertRefused('self_approval_denied', 'submit_response', $this->submitInput($revised), 'editor-submit');
  }

  /**
   * Criterion mandatory_requirements_covered: partial is not covered.
   */
  public function testUncoveredMandatoryRequirementIsDenied(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, [
      $solicitation['requirements'][0] => 'partial',
      $solicitation['requirements'][1] => 'covered',
    ]);
    $this->actAs($this->reviewer);
    $this->assertRefused('mandatory_requirement_uncovered', 'submit_response', $this->submitInput($draft), 'uncovered-submit');
    $this->assertSame(0, $this->stored('agency_proposal_submission'));
  }

  /**
   * Criterion before_deadline_or_reason_recorded, both branches.
   */
  public function testPastDeadlineNeedsLateReason(): void {
    $solicitation = $this->pursuedSolicitation([
      'response_deadline' => $this->now() - 60,
      'questions_deadline' => $this->now() - 120,
    ]);
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->actAs($this->reviewer);
    $this->assertRefused('deadline_passed_without_reason', 'submit_response', $this->submitInput($draft), 'late-submit');
    $this->assertSame(0, $this->stored('agency_proposal_submission'));
    $receipt = $this->act('submit_response', $this->submitInput($draft, [
      'late_reason' => 'Synthetic issuer extension.',
    ]), 'late-submit-reason');
    $this->assertSame('submitted', $receipt['state']);
  }

  /**
   * The receipt's delivery time is kept beside the recorded submission time.
   *
   * Failure modes: a delivery time later than the recorded time is
   * accepted, or a reported delivery time replaces the recorded time and so
   * moves a late submission before the deadline.
   */
  public function testDeliveredTimeIsKeptBesideRecordedTime(): void {
    // Keep the one-second future boundary stable across database calls.
    $now = 1790000000;
    $clock = $this->createStub(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturn($now);
    $clock->method('getRequestTime')->willReturn($now);
    $this->container->set('datetime.time', $clock);

    $solicitation = $this->pursuedSolicitation([
      'response_deadline' => $this->now() - 60,
      'questions_deadline' => $this->now() - 120,
    ]);
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->actAs($this->reviewer);
    foreach (['later' => $this->now() + 1, 'zero' => 0, 'text' => '2026-12-01'] as $name => $delivered) {
      $this->assertRefused('invalid', 'submit_response', $this->submitInput($draft, [
        'delivered_at' => $delivered,
        'late_reason' => 'Synthetic issuer extension.',
      ]), 'delivered-' . $name);
    }
    $before = $this->now() - 3600;
    $this->assertRefused('deadline_passed_without_reason', 'submit_response', $this->submitInput($draft, [
      'delivered_at' => $before,
    ]), 'delivered-early');
    $this->assertSame(0, $this->stored('agency_proposal_submission'));

    $receipt = $this->act('submit_response', $this->submitInput($draft, [
      'delivered_at' => $before,
      'late_reason' => 'Synthetic issuer extension.',
    ]), 'delivered-recorded');
    $submission = $this->record('agency_proposal_submission', $receipt['submission_id']);
    $this->assertSame($before, (int) $submission->get('delivered_at')->value);
    $this->assertSame($now, (int) $submission->get('submitted_at')->value);
    $this->assertSame($receipt['effective_at'], (int) $submission->get('submitted_at')->value);
  }

  /**
   * A response bound to a superseded solicitation revision cannot be submitted.
   */
  public function testResponseBoundToSupersededRevisionIsStale(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $amended = $this->act('amend_solicitation', [
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'base_revision_id' => $solicitation['decision_revision_id'],
      'source_document_reference' => '00000000-0000-4000-8000-000000000102',
      'source_document_digest' => hash('sha256', 'example-source-2'),
      'response_deadline' => $this->now() + 86400,
      'requirements' => [['requirement' => 'Example amended requirement', 'mandatory' => TRUE]],
    ], 'superseded-amend');
    $this->actAs($this->reviewer);
    $this->assertRefused('stale', 'submit_response', $this->submitInput($draft), 'superseded-submit');
    // Drafting against the old revision is refused too; re-basing succeeds.
    $this->actAs($this->coordinator);
    $this->assertRefused('stale', 'draft_response', [
      'response_uuid' => $draft['response_id'],
      'base_revision_id' => $draft['revision_id'],
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $solicitation['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000201',
      'coverage' => [],
    ], 'superseded-draft');
    $rebased = $this->act('draft_response', [
      'response_uuid' => $draft['response_id'],
      'base_revision_id' => $draft['revision_id'],
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $amended['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000201',
      'coverage' => [['requirement_uuid' => $amended['requirements'][0], 'status' => 'covered']],
    ], 'rebased-draft');
    $this->actAs($this->reviewer);
    $this->assertSame('submitted', $this->act('submit_response', $this->submitInput($rebased), 'rebased-submit')['state']);
  }

  /**
   * Concurrent writer: approval of a revision superseded by a newer draft.
   */
  public function testApprovalOfSupersededDraftIsStale(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->act('draft_response', [
      'response_uuid' => $draft['response_id'],
      'base_revision_id' => $draft['revision_id'],
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $solicitation['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000204',
      'coverage' => [],
    ], 'newer-draft');
    $this->assertRefused('stale', 'draft_response', [
      'response_uuid' => $draft['response_id'],
      'base_revision_id' => $draft['revision_id'],
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $solicitation['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000205',
      'coverage' => [],
    ], 'lost-update-draft');
    $this->actAs($this->reviewer);
    $this->assertRefused('stale', 'submit_response', $this->submitInput($draft), 'stale-approval');
  }

  /**
   * A submitted response is frozen: no second submission, no new draft.
   */
  public function testSubmittedResponseIsFrozen(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->actAs($this->reviewer);
    $this->act('submit_response', $this->submitInput($draft), 'frozen-submit');
    $this->assertRefused('conflict', 'submit_response', $this->submitInput($draft), 'frozen-submit-again');
    $this->actAs($this->coordinator);
    $this->assertRefused('conflict', 'draft_response', [
      'response_uuid' => $draft['response_id'],
      'base_revision_id' => $draft['revision_id'] + 1,
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $solicitation['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000201',
      'coverage' => [],
    ], 'frozen-draft');
    $this->assertSame(1, $this->stored('agency_proposal_submission'));
  }

  /**
   * Submission requires a pursue decision.
   */
  public function testOpenSolicitationCannotBeSubmitted(): void {
    $recorded = $this->act('record_solicitation', $this->solicitationInput(), 'open-record');
    $draft = $this->draft($recorded, $this->all($recorded));
    $this->actAs($this->reviewer);
    $this->assertRefused('conflict', 'submit_response', $this->submitInput($draft), 'open-submit');
  }

}
