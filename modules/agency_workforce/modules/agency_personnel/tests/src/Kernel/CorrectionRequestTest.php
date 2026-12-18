<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_personnel\Kernel;

use Drupal\agency\Correction\CorrectionRefusal;
use Drupal\agency\Correction\CorrectionTargetInterface;
use Drupal\agency\Entity\CorrectionRequest;
use Drupal\agency_staff\Identity\Principal;
use Drupal\agency\Storage\TransactionScope;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Subject-submitted corrections resolved only by the owning amend action.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CorrectionRequestTest extends PersonnelKernelTestBase {

  /**
   * The subject submits; amendArrangement applies and closes it.
   */
  public function testAmendAppliesAndClosesCorrection(): void {
    $proposed = $this->propose();
    $submitted = $this->submit($proposed);
    $this->assertSame('submitted', $submitted['state']);
    $this->assertCount(1, $this->revisions($proposed['arrangement_id']), 'Submitting changes nothing on the target.');

    $this->actAs($this->secondCoordinator);
    $amended = $this->commands()->amend([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $proposed['revision_id'],
      'changes' => ['effective_from' => 1767312000],
      'sources' => ['effective_from' => ['kind' => 'correction', 'reference' => $submitted['correction_id']]],
      'correction' => ['uuid' => $submitted['correction_id'], 'outcome' => 'applied'],
    ], 'amend-apply-key')['receipt'];
    $correction = $this->correction($submitted['correction_id']);
    $this->assertSame('applied', $correction->get('status')->value);
    $this->assertSame('applied', $correction->get('outcome')->value);
    $this->assertSame('amendArrangement', $correction->get('resolving_action')->value);
    $current = $this->arrangement($proposed['arrangement_id']);
    $this->assertSame($submitted['correction_id'], $current->get('correction_uuid')->value);
    $this->assertSame($amended['revision_id'], (int) $current->getRevisionId());
    $this->assertSame(2, $this->rows('agency_correction_outbox'));
    $row = $this->container->get('database')->select('agency_correction_outbox', 'o')
      ->fields('o')->condition('operation', 'amendArrangement')->execute()->fetchAssoc();
    $this->assertStringNotContainsString('requested', $row['metadata']);

    $this->assertRefused('already_resolved', fn() => $this->commands()->amend([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $amended['revision_id'],
      'changes' => ['kind' => 'employee'],
      'sources' => ['kind' => ['kind' => 'attested']],
      'correction' => ['uuid' => $submitted['correction_id'], 'outcome' => 'applied'],
    ], 'amend-reapply-key'));
  }

  /**
   * A decline records the reason and writes no arrangement revision.
   */
  public function testAmendDeclinesWithoutNewRevision(): void {
    $proposed = $this->propose();
    $submitted = $this->submit($proposed);
    $this->assertRefused('invalid', fn() => $this->commands()->amend([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $proposed['revision_id'],
      'correction' => ['uuid' => $submitted['correction_id'], 'outcome' => 'declined', 'reason' => ' '],
    ], 'amend-decline-blank'));
    $receipt = $this->commands()->amend([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $proposed['revision_id'],
      'correction' => [
        'uuid' => $submitted['correction_id'],
        'outcome' => 'declined',
        'reason' => 'The signed agreement states the recorded date.',
      ],
    ], 'amend-decline-key')['receipt'];
    $this->assertSame($proposed['revision_id'], $receipt['revision_id']);
    $this->assertCount(1, $this->revisions($proposed['arrangement_id']));
    $correction = $this->correction($submitted['correction_id']);
    $this->assertSame('declined', $correction->get('status')->value);
    $this->assertSame('The signed agreement states the recorded date.', $correction->get('outcome_reason')->value);
  }

  /**
   * A pending correction on an ended arrangement can be declined, not applied.
   *
   * Failure mode: a correction stays open forever because its arrangement
   * ended, or an applied correction rewrites the facts of an ended record.
   */
  public function testEndedArrangementDeclinesButNeverAppliesCorrection(): void {
    $proposed = $this->propose();
    $uuid = $proposed['arrangement_id'];
    $applied = $this->submit($proposed, 'submit-ended-apply');
    $declined = $this->submit($proposed, 'submit-ended-decline');
    $ended = $this->commands()->end([
      'arrangement_uuid' => $uuid,
      'revision_id' => $proposed['revision_id'],
      'effective_until' => 1798761600,
      'source' => ['kind' => 'attested'],
    ], 'end-before-correction')['receipt'];

    $this->assertRefused('invalid_state', fn() => $this->commands()->amend([
      'arrangement_uuid' => $uuid,
      'revision_id' => $ended['revision_id'],
      'changes' => ['effective_from' => 1767312000],
      'sources' => ['effective_from' => ['kind' => 'correction', 'reference' => $applied['correction_id']]],
      'correction' => ['uuid' => $applied['correction_id'], 'outcome' => 'applied'],
    ], 'amend-ended-apply'));
    $this->assertSame('submitted', $this->correction($applied['correction_id'])->get('status')->value);

    $receipt = $this->commands()->amend([
      'arrangement_uuid' => $uuid,
      'revision_id' => $ended['revision_id'],
      'correction' => [
        'uuid' => $declined['correction_id'],
        'outcome' => 'declined',
        'reason' => 'The arrangement has ended.',
      ],
    ], 'amend-ended-decline')['receipt'];
    $this->assertSame('ended', $receipt['state']);
    $this->assertSame($ended['revision_id'], $receipt['revision_id']);
    $this->assertCount(2, $this->revisions($uuid));
    $this->assertSame('declined', $this->correction($declined['correction_id'])->get('status')->value);
  }

  /**
   * A subject cannot submit a correction for another person's record.
   */
  public function testSubjectCannotCorrectSomeoneElsesRecord(): void {
    $proposed = $this->propose(['person_uuid' => $this->otherPerson]);
    $this->assertCorrectionRefused('not_record_subject', fn() => $this->submit($proposed));
    $this->identity->principal = new Principal('https://identity.example.test', 'unbound');
    $mine = $this->propose([], 'propose-mine-key');
    $this->assertCorrectionRefused('forbidden', fn() => $this->submit($mine, 'submit-unbound'));
    $this->identity->principal = NULL;
    $this->assertCorrectionRefused('forbidden', fn() => $this->submit($mine, 'submit-anon'));
    $this->assertSame(0, $this->rows('agency_correction_request'));
  }

  /**
   * A correction must name a stored revision of that record.
   */
  public function testCorrectionOfUnknownRevisionIsNotFound(): void {
    $proposed = $this->propose();
    $other = $this->propose(['person_uuid' => $this->otherPerson], 'propose-other-key');
    $this->assertCorrectionRefused('not_found', fn() => $this->submit(
      ['revision_id' => $other['revision_id']] + $proposed, 'submit-wrong-revision'));
    $this->assertCorrectionRefused('not_found', fn() => $this->container->get('agency.correction_requests')->submit([
      'target_entity_type' => 'agency_expense',
      'target_uuid' => $proposed['arrangement_id'],
      'target_revision_id' => $proposed['revision_id'],
      'requested_change' => 'Unowned type.',
    ], 'submit-unowned-type'));
  }

  /**
   * Submission replays its receipt; a drifted payload is refused.
   */
  public function testSubmitReplayIsIdempotent(): void {
    $proposed = $this->propose();
    $first = $this->submit($proposed, 'submit-replay-key');
    $this->assertSame($first, $this->submit($proposed, 'submit-replay-key'));
    $this->assertSame(1, $this->rows('agency_correction_request'));
    $this->assertSame(1, $this->rows('agency_correction_outbox'));
    $this->assertCorrectionRefused('invalid', fn() => $this->container->get('agency.correction_requests')->submit([
      'target_entity_type' => 'agency_arrangement',
      'target_uuid' => $proposed['arrangement_id'],
      'target_revision_id' => $proposed['revision_id'],
      'requested_change' => 'A different request.',
    ], 'submit-replay-key'));
  }

  /**
   * A correction cited for a different arrangement is refused.
   */
  public function testCorrectionCitedOnAnotherArrangementIsRefused(): void {
    $proposed = $this->propose();
    $submitted = $this->submit($proposed);
    $other = $this->propose(['person_uuid' => $this->otherPerson], 'propose-other-key');
    $this->assertRefused('correction_mismatch', fn() => $this->commands()->amend([
      'arrangement_uuid' => $other['arrangement_id'],
      'revision_id' => $other['revision_id'],
      'changes' => ['kind' => 'employee'],
      'sources' => ['kind' => ['kind' => 'attested']],
      'correction' => ['uuid' => $submitted['correction_id'], 'outcome' => 'applied'],
    ], 'amend-mismatch-key'));
    $this->assertSame('submitted', $this->correction($submitted['correction_id'])->get('status')->value);
    $this->assertCount(1, $this->revisions($other['arrangement_id']));
  }

  /**
   * Only the registered owner of the target type records an outcome.
   */
  public function testNonOwningModuleCannotResolve(): void {
    $proposed = $this->propose();
    $submitted = $this->submit($proposed);
    $impostor = new class() implements CorrectionTargetInterface {

      /**
       * {@inheritdoc}
       */
      public function targetEntityType(): string {
        return 'agency_arrangement';
      }

      /**
       * {@inheritdoc}
       */
      public function resolvingAction(): string {
        return 'amendArrangement';
      }

      /**
       * {@inheritdoc}
       */
      public function subjectOf(string $uuid, int $revisionId): ?string {
        return NULL;
      }

    };
    $database = $this->container->get('database');
    $transaction = $database->startTransaction();
    try {
      $this->container->get('agency.correction_requests')->recordOutcome(
        $impostor,
        $submitted['correction_id'],
        $proposed['arrangement_id'],
        'applied',
        '',
        str_repeat('a', 64),
      );
      $this->fail('A non-owning module must not resolve a correction.');
    }
    catch (CorrectionRefusal $exception) {
      $this->assertSame('forbidden', $exception->reason);
    }
    finally {
      TransactionScope::rollBack($database, $transaction);
      $transaction = NULL;
    }
    $this->assertSame('submitted', $this->correction($submitted['correction_id'])->get('status')->value);
  }

  /**
   * An evidence failure rolls back the correction and the amendment together.
   */
  public function testEvidenceFailureRollsBackCorrectionAndAmendment(): void {
    $proposed = $this->propose();
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_correction_outbox', 'agency_correction_outbox_hidden');
    try {
      $this->assertCorrectionRefused('failed', fn() => $this->submit($proposed, 'submit-outbox-key'));
    }
    finally {
      $schema->renameTable('agency_correction_outbox_hidden', 'agency_correction_outbox');
    }
    $this->assertSame(0, $this->rows('agency_correction_request'));
    $submitted = $this->submit($proposed);
    $schema->renameTable('agency_correction_outbox', 'agency_correction_outbox_hidden');
    try {
      $this->assertRefused('failed', fn() => $this->commands()->amend([
        'arrangement_uuid' => $proposed['arrangement_id'],
        'revision_id' => $proposed['revision_id'],
        'changes' => ['kind' => 'employee'],
        'sources' => ['kind' => ['kind' => 'attested']],
        'correction' => ['uuid' => $submitted['correction_id'], 'outcome' => 'applied'],
      ], 'amend-outbox-key'));
    }
    finally {
      $schema->renameTable('agency_correction_outbox_hidden', 'agency_correction_outbox');
    }
    $this->assertSame('submitted', $this->correction($submitted['correction_id'])->get('status')->value);
    $this->assertCount(1, $this->revisions($proposed['arrangement_id']));
  }

  /**
   * Submits a correction as the bound subject.
   *
   * @param array<string, mixed> $receipt
   *   Arrangement receipt.
   * @param string $key
   *   Idempotency key.
   *
   * @return array<string, mixed>
   *   Correction receipt.
   */
  private function submit(array $receipt, string $key = 'submit-key-1'): array {
    return $this->container->get('agency.correction_requests')->submit([
      'target_entity_type' => 'agency_arrangement',
      'target_uuid' => $receipt['arrangement_id'],
      'target_revision_id' => $receipt['revision_id'],
      'requested_change' => 'My start date is one day later.',
    ], $key)['receipt'];
  }

  /**
   * Loads a correction request by UUID.
   */
  private function correction(string $uuid): CorrectionRequest {
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_correction_request');
    $storage->resetCache();
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $correction = reset($loaded);
    $this->assertInstanceOf(CorrectionRequest::class, $correction);
    return $correction;
  }

  /**
   * Asserts a correction call refuses with the reason.
   */
  private function assertCorrectionRefused(string $reason, callable $call): void {
    try {
      $call();
      $this->fail('submitCorrection must refuse with ' . $reason . '.');
    }
    catch (CorrectionRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

}
