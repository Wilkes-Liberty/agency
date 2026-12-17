<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_personnel\Kernel;

use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Arrangement lifecycle, denials, replay, concurrency and evidence rollback.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ArrangementActionTest extends PersonnelKernelTestBase {

  /**
   * Propose, review, amend and end keep every revision.
   */
  public function testJourneyPreservesRevisionHistory(): void {
    $proposed = $this->propose();
    $uuid = $proposed['arrangement_id'];
    $this->assertSame('draft', $proposed['state']);
    $this->assertNull($this->arrangement($uuid)->get('classification_conclusion')->value);

    $this->actAs($this->reviewer);
    $reviewed = $this->commands()->review([
      'arrangement_uuid' => $uuid,
      'revision_id' => $proposed['revision_id'],
      'conclusion' => 'consultant',
    ], 'review-key-1')['receipt'];
    $this->assertSame('reviewed', $reviewed['state']);
    $current = $this->arrangement($uuid);
    $this->assertSame((string) $this->reviewer->id(), (string) $current->get('classification_reviewer_uid')->target_id);

    $this->actAs($this->secondCoordinator);
    $amended = $this->commands()->amend([
      'arrangement_uuid' => $uuid,
      'revision_id' => $reviewed['revision_id'],
      'changes' => ['kind' => 'employee'],
      'sources' => ['kind' => ['kind' => 'file_gate', 'reference' => '00000000-0000-4000-8000-00000000f002']],
    ], 'amend-key-1')['receipt'];
    $this->assertSame('draft', $amended['state']);
    $current = $this->arrangement($uuid);
    $this->assertSame('employee', $current->get('kind')->value);
    $this->assertNull($current->get('classification_conclusion')->value);
    $this->assertSame('00000000-0000-4000-8000-00000000f002', $current->factSources()['kind']['reference']);
    $this->assertSame('agreement', $current->factSources()['effective_from']['kind']);

    $this->actAs($this->coordinator);
    $ended = $this->commands()->end([
      'arrangement_uuid' => $uuid,
      'revision_id' => $amended['revision_id'],
      'effective_until' => 1798761600,
      'source' => ['kind' => 'attested'],
    ], 'end-key-1')['receipt'];
    $this->assertSame('ended', $ended['state']);

    $revisions = $this->revisions($uuid);
    $this->assertSame([
      $proposed['revision_id'],
      $reviewed['revision_id'],
      $amended['revision_id'],
      $ended['revision_id'],
    ], $revisions);
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_arrangement');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $first = $storage->loadRevision($proposed['revision_id']);
    $this->assertSame('consultant', $first->get('kind')->value);
    $this->assertSame('draft', $first->get('status')->value);
    $second = $storage->loadRevision($reviewed['revision_id']);
    $this->assertSame('consultant', $second->get('classification_conclusion')->value);
    $this->assertSame(4, $this->rows('agency_arrangement_outbox'));
  }

  /**
   * Anonymous, ungranted and user 1 callers are refused before any write.
   */
  public function testCallersWithoutTheGrantAreForbidden(): void {
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    foreach ([new AnonymousUserSession(), $this->account('example-plain'), $admin, $this->reviewer] as $account) {
      $this->container->get('current_user')->setAccount($account);
      $this->assertRefused('forbidden', fn() => $this->commands()->propose($this->proposal(), 'propose-denied'));
    }
    $this->assertSame(0, $this->rows('agency_arrangement'));
  }

  /**
   * A coordination grant does not allow review.
   */
  public function testCoordinatorCannotReview(): void {
    $proposed = $this->propose();
    $this->actAs($this->secondCoordinator);
    $this->assertRefused('forbidden', fn() => $this->commands()->review([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $proposed['revision_id'],
      'conclusion' => 'consultant',
    ], 'review-key-coordinator'));
  }

  /**
   * A reviewer cannot review an arrangement they proposed.
   */
  public function testProposerCannotReview(): void {
    $this->actAs($this->dualGrant);
    $proposed = $this->commands()->propose($this->proposal(), 'propose-dual-key')['receipt'];
    $this->assertRefused('self_review_denied', fn() => $this->commands()->review([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $proposed['revision_id'],
      'conclusion' => 'consultant',
    ], 'review-self-key'));
    $this->assertSame('draft', $this->arrangement($proposed['arrangement_id'])->get('status')->value);
    $this->assertCount(1, $this->revisions($proposed['arrangement_id']));
  }

  /**
   * A reviewer cannot review a revision they authored by amendment.
   */
  public function testAmenderCannotReviewTheirRevision(): void {
    $proposed = $this->propose();
    $this->actAs($this->dualGrant);
    $amended = $this->commands()->amend([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $proposed['revision_id'],
      'changes' => ['effective_from' => 1767312000],
      'sources' => ['effective_from' => ['kind' => 'attested']],
    ], 'amend-dual-key')['receipt'];
    $this->assertRefused('self_review_denied', fn() => $this->commands()->review([
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $amended['revision_id'],
      'conclusion' => 'employee',
    ], 'review-amender-key'));
  }

  /**
   * Anyone who authored a revision since the last review cannot review.
   *
   * Failure mode: a reviewer who amended an earlier revision approves the
   * arrangement after a colleague's later amendment, because only the
   * proposer and the latest author were refused.
   */
  public function testEveryAuthorSinceLastReviewCannotReview(): void {
    $proposed = $this->propose();
    $uuid = $proposed['arrangement_id'];
    $this->actAs($this->dualGrant);
    $first = $this->commands()->amend([
      'arrangement_uuid' => $uuid,
      'revision_id' => $proposed['revision_id'],
      'changes' => ['effective_from' => 1767312000],
      'sources' => ['effective_from' => ['kind' => 'attested']],
    ], 'amend-earlier-key')['receipt'];
    $this->actAs($this->secondCoordinator);
    $second = $this->commands()->amend([
      'arrangement_uuid' => $uuid,
      'revision_id' => $first['revision_id'],
      'changes' => ['kind' => 'employee'],
      'sources' => ['kind' => ['kind' => 'attested']],
    ], 'amend-later-key')['receipt'];
    $this->actAs($this->dualGrant);
    $this->assertRefused('self_review_denied', fn() => $this->commands()->review([
      'arrangement_uuid' => $uuid,
      'revision_id' => $second['revision_id'],
      'conclusion' => 'employee',
    ], 'review-earlier-author-key'));
    $this->assertCount(3, $this->revisions($uuid));

    // After an independent review, earlier authors may review again.
    $this->actAs($this->reviewer);
    $reviewed = $this->commands()->review([
      'arrangement_uuid' => $uuid,
      'revision_id' => $second['revision_id'],
      'conclusion' => 'employee',
    ], 'review-independent-key')['receipt'];
    $this->actAs($this->secondCoordinator);
    $third = $this->commands()->amend([
      'arrangement_uuid' => $uuid,
      'revision_id' => $reviewed['revision_id'],
      'changes' => ['effective_from' => 1767398400],
      'sources' => ['effective_from' => ['kind' => 'attested']],
    ], 'amend-after-review-key')['receipt'];
    $this->actAs($this->dualGrant);
    $again = $this->commands()->review([
      'arrangement_uuid' => $uuid,
      'revision_id' => $third['revision_id'],
      'conclusion' => 'employee',
    ], 'review-after-review-key')['receipt'];
    $this->assertSame('reviewed', $again['state']);
  }

  /**
   * An ended arrangement accepts no amendment, review or second end.
   */
  public function testEndedArrangementRefusesFurtherWrites(): void {
    $proposed = $this->propose();
    $uuid = $proposed['arrangement_id'];
    $ended = $this->commands()->end([
      'arrangement_uuid' => $uuid,
      'revision_id' => $proposed['revision_id'],
      'effective_until' => 1798761600,
      'source' => ['kind' => 'attested'],
    ], 'end-once-key')['receipt'];
    $this->assertRefused('invalid_state', fn() => $this->commands()->amend([
      'arrangement_uuid' => $uuid,
      'revision_id' => $ended['revision_id'],
      'changes' => ['kind' => 'employee'],
      'sources' => ['kind' => ['kind' => 'attested']],
    ], 'amend-ended-key'));
    $this->assertRefused('invalid_state', fn() => $this->commands()->end([
      'arrangement_uuid' => $uuid,
      'revision_id' => $ended['revision_id'],
      'effective_until' => 1798848000,
      'source' => ['kind' => 'attested'],
    ], 'end-twice-key'));
    $this->actAs($this->reviewer);
    $this->assertRefused('invalid_state', fn() => $this->commands()->review([
      'arrangement_uuid' => $uuid,
      'revision_id' => $ended['revision_id'],
      'conclusion' => 'consultant',
    ], 'review-ended-key'));
    $this->assertCount(2, $this->revisions($uuid));
  }

  /**
   * A second writer acting on a superseded revision is refused as stale.
   */
  public function testConcurrentWriterOnSupersededRevisionIsStale(): void {
    $proposed = $this->propose();
    $input = [
      'arrangement_uuid' => $proposed['arrangement_id'],
      'revision_id' => $proposed['revision_id'],
      'changes' => ['kind' => 'employee'],
      'sources' => ['kind' => ['kind' => 'attested']],
    ];
    $this->commands()->amend($input, 'amend-first-writer');
    $this->actAs($this->secondCoordinator);
    $input['changes'] = ['owner_uid' => (int) $this->secondCoordinator->id()];
    $input['sources'] = ['owner_uid' => ['kind' => 'attested']];
    $this->assertRefused('stale', fn() => $this->commands()->amend($input, 'amend-second-writer'));
    $this->assertCount(2, $this->revisions($proposed['arrangement_id']));
  }

  /**
   * Every recorded fact needs exactly one source; unknown facts are refused.
   */
  public function testFactsWithoutSourcesAreRefused(): void {
    $input = $this->proposal();
    unset($input['sources']['owner_uid']);
    $this->assertRefused('invalid', fn() => $this->commands()->propose($input, 'propose-no-source'));
    $input = $this->proposal();
    $input['sources']['kind'] = ['kind' => 'file_gate', 'reference' => 'https://files.example.test/offer.pdf'];
    $this->assertRefused('invalid', fn() => $this->commands()->propose($input, 'propose-url-source'));
    $this->assertRefused('invalid', fn() => $this->commands()->propose(
      $this->proposal(['kind' => 'contractor']), 'propose-bad-kind'));
    $this->assertRefused('invalid', fn() => $this->commands()->propose(
      $this->proposal(['person_uuid' => '00000000-0000-4000-8000-0000000000aa']), 'propose-no-person'));
    $sources = $this->proposal()['sources'] + ['effective_until' => ['kind' => 'attested']];
    $this->assertRefused('invalid', fn() => $this->commands()->propose(
      $this->proposal(['effective_until' => 1767225600, 'sources' => $sources]),
      'propose-bad-dates'));
    $this->assertRefused('forbidden', fn() => $this->commands()->propose(
      $this->proposal(['tenant' => 'other']), 'propose-tenant'));
    $this->assertRefused('timeout', fn() => $this->commands()->propose(
      $this->proposal(['not_after' => 1]), 'propose-timeout'));
    $this->assertRefused('invalid', fn() => $this->commands()->propose($this->proposal(), 'short'));
    $this->assertSame(0, $this->rows('agency_arrangement'));
  }

  /**
   * The same key and payload replays the receipt; a drifted payload is refused.
   */
  public function testReplayIsIdempotent(): void {
    $first = $this->propose([], 'propose-replay-key');
    $second = $this->propose([], 'propose-replay-key');
    $this->assertSame($first, $second);
    $this->assertSame(1, $this->rows('agency_arrangement'));
    $this->assertSame(1, $this->rows('agency_arrangement_outbox'));
    $this->assertRefused('invalid', fn() => $this->commands()->propose(
      $this->proposal(['kind' => 'employee']), 'propose-replay-key'));
    $this->assertSame(1, $this->rows('agency_arrangement'));
  }

  /**
   * Evidence holds the allowlisted fields only.
   */
  public function testEvidenceIsMinimized(): void {
    $this->propose();
    $row = $this->container->get('database')->select('agency_arrangement_outbox', 'o')
      ->fields('o')->execute()->fetchAssoc();
    $this->assertSame('proposeArrangement', $row['operation']);
    $metadata = json_decode($row['metadata'], TRUE, 16, JSON_THROW_ON_ERROR);
    $this->assertSame([
      'event_id', 'entity_type', 'entity_uuid', 'revision_id',
      'operation', 'actor_hash', 'state', 'effective_at',
    ], array_keys($metadata));
    foreach (['kind', 'person_uuid', 'sources', 'fact_sources', 'agreement_uuid', 'owner_uid'] as $forbidden) {
      $this->assertStringNotContainsString($forbidden, $row['metadata']);
    }
    $this->assertStringNotContainsString('00000000-0000-4000-8000-00000000f001', $row['metadata']);
  }

  /**
   * An evidence failure rolls back the arrangement and its intent.
   */
  public function testEvidenceFailureRollsBackTheWrite(): void {
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_arrangement_outbox', 'agency_arrangement_outbox_hidden');
    try {
      $this->assertRefused('failed', fn() => $this->commands()->propose($this->proposal(), 'propose-outbox-key'));
    }
    finally {
      $schema->renameTable('agency_arrangement_outbox_hidden', 'agency_arrangement_outbox');
    }
    $this->assertSame(0, $this->rows('agency_arrangement'));
    $this->assertSame(0, $this->rows('agency_arrangement_revision'));
    $this->assertSame(0, $this->rows('agency_arrangement_intent'));
  }

  /**
   * An amendment's evidence failure keeps the earlier revision current.
   */
  public function testAmendEvidenceFailureKeepsHistory(): void {
    $proposed = $this->propose();
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_arrangement_outbox', 'agency_arrangement_outbox_hidden');
    try {
      $this->assertRefused('failed', fn() => $this->commands()->amend([
        'arrangement_uuid' => $proposed['arrangement_id'],
        'revision_id' => $proposed['revision_id'],
        'changes' => ['kind' => 'employee'],
        'sources' => ['kind' => ['kind' => 'attested']],
      ], 'amend-outbox-key'));
    }
    finally {
      $schema->renameTable('agency_arrangement_outbox_hidden', 'agency_arrangement_outbox');
    }
    $this->assertSame([$proposed['revision_id']], $this->revisions($proposed['arrangement_id']));
    $this->assertSame('consultant', $this->arrangement($proposed['arrangement_id'])->get('kind')->value);
  }

}
