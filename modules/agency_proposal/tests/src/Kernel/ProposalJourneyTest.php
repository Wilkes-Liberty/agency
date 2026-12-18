<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_proposal\Kernel;

use Drupal\agency_proposal\Entity\ComplianceRequirement;
use Drupal\agency_proposal\Entity\ProposalResponse;
use Drupal\agency_proposal\Entity\ProposalSubmission;
use Drupal\agency_proposal\Entity\Solicitation;
use Drupal\key\Entity\Key;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Record, amend, decide, draft, cover, approve and submit; replay; rollback.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ProposalJourneyTest extends ProposalKernelTestBase {

  /**
   * The full journey ends in one immutable submission pinned to a digest.
   *
   * Failure mode covered: history overwrite. The amendment keeps revision 1
   * and its requirement rows readable while the response pins the amended
   * revision's rows.
   */
  public function testJourneyPreservesHistoryAndPinsSubmission(): void {
    $recorded = $this->act('record_solicitation', $this->solicitationInput(), 'journey-record');
    $this->assertSame('open', $recorded['state']);
    $this->assertCount(2, $recorded['requirements']);

    $amended = $this->act('amend_solicitation', [
      'solicitation_uuid' => $recorded['solicitation_id'],
      'base_revision_id' => $recorded['revision_id'],
      'source_document_reference' => '00000000-0000-4000-8000-000000000102',
      'source_document_digest' => hash('sha256', 'example-source-2'),
      'response_deadline' => $this->now() + 172800,
      'requirements' => [
        ['requirement' => 'Example amended mandatory requirement', 'mandatory' => TRUE],
        ['requirement' => 'Example optional requirement', 'mandatory' => FALSE],
        ['requirement' => 'Example added mandatory requirement', 'mandatory' => TRUE],
      ],
    ], 'journey-amend');
    $this->assertGreaterThan($recorded['revision_id'], $amended['revision_id']);
    $this->assertCount(3, $amended['requirements']);
    $this->assertSame([], array_intersect($recorded['requirements'], $amended['requirements']));

    $decided = $this->act('decide_bid', [
      'solicitation_uuid' => $recorded['solicitation_id'],
      'revision_id' => $amended['revision_id'],
      'decision' => 'pursue',
      'reason' => 'Synthetic capability fit.',
    ], 'journey-decide');
    $this->assertSame('pursuing', $decided['state']);
    $this->assertSame($amended['revision_id'], $decided['decided_on_revision_id']);

    // Drafting pins the amendment revision, not the decision revision.
    $draft = $this->draft($amended, $this->all($amended, 'partial'), 'journey-draft-1');
    $covered = $this->act('draft_response', [
      'response_uuid' => $draft['response_id'],
      'base_revision_id' => $draft['revision_id'],
      'solicitation_uuid' => $amended['solicitation_id'],
      'solicitation_revision_id' => $amended['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000202',
      'coverage' => [
        ['requirement_uuid' => $amended['requirements'][0], 'status' => 'covered'],
        ['requirement_uuid' => $amended['requirements'][2], 'status' => 'covered'],
      ],
    ], 'journey-draft-2');

    $this->actAs($this->reviewer);
    $submitted = $this->act('submit_response', $this->submitInput($covered), 'journey-submit');
    $this->assertSame('submitted', $submitted['state']);
    $this->assertSame($covered['revision_id'], $submitted['response_revision_id']);
    $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $submitted['response_digest']);

    $first = $this->revision('agency_solicitation', $recorded['revision_id']);
    $this->assertInstanceOf(Solicitation::class, $first);
    $this->assertSame(hash('sha256', 'example-source-1'), $first->get('source_document_digest')->value);
    $this->assertSame('open', $first->get('status')->value);
    $current = $this->record('agency_solicitation', $recorded['solicitation_id']);
    $this->assertSame('pursuing', $current->get('status')->value);
    $this->assertSame(hash('sha256', 'example-source-2'), $current->get('source_document_digest')->value);
    $this->assertSame('Synthetic capability fit.', $current->get('bid_decision_reason')->value);

    foreach ($recorded['requirements'] as $uuid) {
      $old = $this->record('agency_compliance_requirement', $uuid);
      $this->assertInstanceOf(ComplianceRequirement::class, $old);
      $this->assertSame((string) $recorded['revision_id'], (string) $old->get('solicitation_revision_id')->value);
    }
    $categorized = $this->record('agency_compliance_requirement', $recorded['requirements'][0]);
    $this->assertSame((string) $this->category, (string) $categorized->get('category')->target_id);

    $submission = $this->record('agency_proposal_submission', $submitted['submission_id']);
    $this->assertInstanceOf(ProposalSubmission::class, $submission);
    $this->assertSame($submitted['response_digest'], $submission->get('response_digest')->value);
    $this->assertSame((string) $this->channel, (string) $submission->get('channel')->target_id);
    $this->assertSame('00000000-0000-4000-8000-000000000301', $submission->get('receipt_reference')->value);

    $pinned = $this->revision('agency_proposal_response', $covered['revision_id']);
    $this->assertInstanceOf(ProposalResponse::class, $pinned);
    $this->assertSame('draft', $pinned->get('status')->value);
    $frozen = $this->record('agency_proposal_response', $covered['response_id']);
    $this->assertSame('submitted', $frozen->get('status')->value);
    $this->assertSame(1, $this->stored('agency_proposal_submission'));

    // Each successful action wrote exactly one minimized evidence row.
    // Rows recorded in the same second have no defined order.
    $rows = $this->container->get('database')->select('agency_proposal_outbox', 'o')
      ->fields('o', ['operation', 'metadata'])
      ->execute()
      ->fetchAll();
    $this->assertEqualsCanonicalizing(
      ['recordSolicitation', 'amendSolicitation', 'decideBid', 'draftResponse', 'draftResponse', 'submitResponse'],
      array_column($rows, 'operation'),
    );
    foreach ($rows as $row) {
      $metadata = json_decode($row->metadata, TRUE, 16, JSON_THROW_ON_ERROR);
      $this->assertSame([
        'event_id',
        'entity_type',
        'entity_uuid',
        'revision_id',
        'operation',
        'actor_hash',
        'state',
        'effective_at',
      ], array_keys($metadata));
    }
  }

  /**
   * Replay with the same key and payload returns the receipt and writes once.
   */
  public function testReplayIsIdempotentForEveryAction(): void {
    $input = $this->solicitationInput();
    $first = $this->act('record_solicitation', $input, 'replay-record');
    $this->assertSame($first, $this->act('record_solicitation', $input, 'replay-record'));
    $this->assertSame(1, $this->stored('agency_solicitation'));
    $this->assertSame(2, $this->stored('agency_compliance_requirement'));

    $decide = [
      'solicitation_uuid' => $first['solicitation_id'],
      'revision_id' => $first['revision_id'],
      'decision' => 'pursue',
      'reason' => 'Synthetic fit.',
    ];
    $decided = $this->act('decide_bid', $decide, 'replay-decide');
    // The solicitation is no longer open, yet replay still answers.
    $this->assertSame($decided, $this->act('decide_bid', $decide, 'replay-decide'));

    $draft = $this->draft($first, $this->all($first), 'replay-draft');
    $this->assertSame($draft, $this->draft($first, $this->all($first), 'replay-draft'));
    $this->assertSame(1, $this->stored('agency_proposal_response'));

    $this->actAs($this->reviewer);
    $submitted = $this->act('submit_response', $this->submitInput($draft), 'replay-submit');
    $this->assertSame($submitted, $this->act('submit_response', $this->submitInput($draft), 'replay-submit'));
    $this->assertSame(1, $this->stored('agency_proposal_submission'));
    $this->assertSame(4, $this->rows('agency_proposal_outbox'));
  }

  /**
   * The same key with a different payload is refused and writes nothing.
   */
  public function testReplayWithDriftedPayloadIsRefused(): void {
    $this->act('record_solicitation', $this->solicitationInput(), 'drift-record');
    $this->assertRefused('invalid', 'record_solicitation', $this->solicitationInput([
      'title' => 'Example changed title',
    ]), 'drift-record');
    $this->assertSame(1, $this->stored('agency_solicitation'));
  }

  /**
   * Another principal reusing a key does not receive the first receipt.
   */
  public function testIntentKeyIsScopedToThePrincipal(): void {
    $this->act('record_solicitation', $this->solicitationInput(), 'scoped-record');
    $this->actAs($this->both);
    $other = $this->act('record_solicitation', $this->solicitationInput(), 'scoped-record');
    $this->assertSame(2, $this->stored('agency_solicitation'));
    $this->assertNotEmpty($other['solicitation_id']);
  }

  /**
   * An evidence failure rolls back the solicitation and its requirements.
   */
  public function testEvidenceFailureRollsBackRecord(): void {
    $this->hideOutbox(function (): void {
      $this->assertRefused('failed', 'record_solicitation', $this->solicitationInput(), 'rollback-record');
    });
    $this->assertSame(0, $this->stored('agency_solicitation'));
    $this->assertSame(0, $this->stored('agency_compliance_requirement'));
    $this->assertSame(0, $this->rows('agency_proposal_intent'));
    $this->assertSame(0, $this->container->get('queue')->get('agency_proposal_outbox')->numberOfItems());
  }

  /**
   * An evidence failure on submit leaves no submission and a draft response.
   */
  public function testEvidenceFailureRollsBackSubmission(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->actAs($this->reviewer);
    $this->hideOutbox(function () use ($draft): void {
      $this->assertRefused('failed', 'submit_response', $this->submitInput($draft), 'rollback-submit');
    });
    $this->assertSame(0, $this->stored('agency_proposal_submission'));
    $response = $this->record('agency_proposal_response', $draft['response_id']);
    $this->assertSame('draft', $response->get('status')->value);
    $this->assertSame($draft['revision_id'], (int) $response->getRevisionId());
    // After the fault clears, the same intent succeeds once.
    $this->act('submit_response', $this->submitInput($draft), 'rollback-submit');
    $this->assertSame(1, $this->stored('agency_proposal_submission'));
  }

  /**
   * Committed evidence is enqueued and the queue delivers it to Audit Chain.
   *
   * Failure mode covered: unsigned delivery. Without a signing key the row
   * stays queued; with one, the queue worker marks it delivered.
   */
  public function testQueuedEvidenceIsDelivered(): void {
    $this->installSchema('audit_chain', ['audit_chain_log', 'audit_chain_mutex']);
    $this->container->get('database')->insert('audit_chain_mutex')
      ->fields(['id' => 1, 'locked' => 1])
      ->execute();
    $this->act('record_solicitation', $this->solicitationInput(), 'queue-record');
    $queue = $this->container->get('queue')->get('agency_proposal_outbox');
    $this->assertSame(1, $queue->numberOfItems());
    $worker = $this->container->get('plugin.manager.queue_worker')
      ->createInstance('agency_proposal_outbox');
    $worker->processItem(['event_id' => 'unused']);
    $this->assertSame(1, $this->undelivered());
    Key::create([
      'id' => 'synthetic_proposal_chain',
      'label' => 'Synthetic proposal chain',
      'key_type' => 'authentication',
      'key_provider' => 'config',
      'key_provider_settings' => ['key_value' => 'synthetic-only-signing-material'],
    ])->save();
    $this->config('audit_chain.settings')->set('hash_key', 'synthetic_proposal_chain')->save();
    $worker = $this->container->get('plugin.manager.queue_worker')
      ->createInstance('agency_proposal_outbox');
    $worker->processItem(['event_id' => 'unused']);
    $this->assertSame(0, $this->undelivered());
    $this->assertSame(1, (int) $this->container->get('database')
      ->select('audit_chain_log')
      ->condition('channel', 'agency_proposal')
      ->countQuery()
      ->execute()
      ->fetchField());
  }

  /**
   * Counts outbox rows not yet delivered.
   */
  private function undelivered(): int {
    return (int) $this->container->get('database')
      ->select('agency_proposal_outbox', 'o')
      ->isNull('delivered')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Runs a callback with the outbox table missing.
   */
  private function hideOutbox(callable $callback): void {
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_proposal_outbox', 'agency_proposal_outbox_hidden');
    try {
      $callback();
    }
    finally {
      $schema->renameTable('agency_proposal_outbox_hidden', 'agency_proposal_outbox');
    }
  }

}
