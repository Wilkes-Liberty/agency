<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_roster\Kernel;

use Drupal\agency_roster\Entity\RosterParticipation;
use Drupal\agency_roster\Exception\RosterRefusal;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Journey, denials, concurrency, replay and evidence for roster actions.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class RosterActionTest extends RosterKernelTestBase {

  /**
   * Join, pause, resume and depart append one revision each.
   *
   * Each revision keeps its state, actor, reason and effective date.
   * Departure queues the offboarding handoff and leaves the roster.
   */
  public function testJourneyAppendsFullHistory(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $reads = $this->container->get('agency_roster.reads');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-journey-key');
    $this->assertSame('committed', $joined['outcome']);
    $this->assertSame('active', $joined['receipt']['state']);
    $this->assertSame([$person], array_column($reads->activeRoster(), 'person_id'));

    $second = $this->coordinatorAccount('example-second-coordinator');
    $this->container->get('current_user')->setAccount($second);
    $paused = $actions->pauseParticipation(
      $this->transitionInput($joined['receipt'], 1700000100, 'Between engagements.'),
      'pause-journey-key',
    );
    $this->assertSame('paused', $paused['receipt']['state']);
    $this->assertSame([], $reads->activeRoster());

    $this->container->get('current_user')->setAccount($this->coordinator);
    $resumed = $actions->resumeParticipation(
      $this->transitionInput($paused['receipt'], 1700000200, 'Available again.'),
      'resume-journey-key',
    );
    $this->assertSame('active', $resumed['receipt']['state']);
    $this->assertSame([$person], array_column($reads->activeRoster(), 'person_id'));

    $departed = $actions->departRoster(
      $this->transitionInput($resumed['receipt'], 1700000300, 'Left the agency.'),
      'depart-journey-key',
    );
    $this->assertSame('departed', $departed['receipt']['state']);
    $this->assertSame([], $reads->activeRoster());

    $this->assertSame([
      ['active', $this->coordinator->id(), 'Approved for continuing participation.', 1700000000],
      ['paused', $second->id(), 'Between engagements.', 1700000100],
      ['active', $this->coordinator->id(), 'Available again.', 1700000200],
      ['departed', $this->coordinator->id(), 'Left the agency.', 1700000300],
    ], $this->history($joined['receipt']['participation_id']));
    $this->assertSame(1, $this->participationCount());
    $current = $this->participation($joined['receipt']['participation_id']);
    $this->assertSame(1700000300, (int) $current->get('effective_until')->value);
    $this->assertSame(
      (int) $this->coordinator->id(),
      (int) $current->get('owner_uid')->target_id,
    );

    // Rows written in one second share a timestamp; compare as a set.
    $this->assertEqualsCanonicalizing([
      'joinRoster',
      'pauseParticipation',
      'resumeParticipation',
      'departRoster',
      'offboardingHandoff',
    ], array_column($this->outboxRows(), 'operation'));
    $this->assertSame(0, (int) $this->container->get('database')
      ->select('agency_roster_open', 'o')->countQuery()->execute()->fetchField());
  }

  /**
   * The shipped vocabulary has no terms; a host term is kept per revision.
   */
  public function testReasonCodeIsKeptPerRevision(): void {
    $vocabulary = Vocabulary::load(RosterParticipation::REASON_VOCABULARY);
    $this->assertInstanceOf(Vocabulary::class, $vocabulary);
    $this->assertSame(0, (int) $this->container->get('entity_type.manager')
      ->getStorage('taxonomy_term')->getQuery()->accessCheck(FALSE)
      ->count()->execute());
    $code = $this->term('Example pause reason');
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-code-key');
    $input = $this->transitionInput($joined['receipt'], 1700000100);
    $input['reason_code'] = $code;
    $actions->pauseParticipation($input, 'pause-code-key');
    $current = $this->participation($joined['receipt']['participation_id']);
    $this->assertSame($code, (int) $current->get('reason_code')->target_id);
    $first = $this->revisions()->loadRevision($joined['receipt']['revision_id']);
    $this->assertInstanceOf(RosterParticipation::class, $first);
    $this->assertTrue($first->get('reason_code')->isEmpty());
    foreach ($this->outboxRows() as $row) {
      $this->assertStringNotContainsString('reason', $row['metadata']);
    }
  }

  /**
   * A term from another vocabulary, or no term, is not a reason code.
   */
  public function testReasonCodeOutsideVocabularyIsRefused(): void {
    Vocabulary::create(['vid' => 'example_other', 'name' => 'Other'])->save();
    $foreign = $this->term('Example other term', 'example_other');
    $person = $this->approvedPerson();
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['reason_code' => $foreign]),
      'join-foreign-code',
    ));
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['reason_code' => 9999]),
      'join-missing-code',
    ));
    $this->assertNothingWritten();
  }

  /**
   * Evidence carries only the ontology fields, never the reason or person.
   */
  public function testEvidenceIsMinimized(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-evidence-key');
    $actions->departRoster(
      $this->transitionInput($joined['receipt'], 1700000100, 'Confidential reason.'),
      'depart-evidence-key',
    );
    $allowed = [
      'event_id',
      'entity_type',
      'entity_uuid',
      'revision_id',
      'operation',
      'actor_hash',
      'state',
      'effective_at',
    ];
    $rows = $this->outboxRows();
    $this->assertCount(3, $rows);
    foreach ($rows as $row) {
      $metadata = json_decode($row['metadata'], TRUE, 16, JSON_THROW_ON_ERROR);
      $this->assertSame($allowed, array_keys($metadata));
      $this->assertSame($joined['receipt']['participation_id'], $metadata['entity_uuid']);
      $this->assertStringNotContainsString('reason', $row['metadata']);
      $this->assertStringNotContainsString($person, $row['metadata']);
      $this->assertStringNotContainsString('participant@example.com', $row['metadata']);
    }
    $operations = array_column($rows, 'metadata', 'operation');
    $this->assertArrayHasKey('offboardingHandoff', $operations);
    $handoff = json_decode($operations['offboardingHandoff'], TRUE, 16, JSON_THROW_ON_ERROR);
    $this->assertSame('offboardingHandoff', $handoff['operation']);
    $this->assertSame('departed', $handoff['state']);
  }

  /**
   * Failed criterion: no Discovery relationship for the person.
   */
  public function testJoinWithoutRelationshipIsRefused(): void {
    $person = $this->person('00000000-0000-4000-8000-0000000000b1');
    $this->assertRefusal(
      RosterRefusal::NO_APPROVED_RELATIONSHIP,
      fn ($actions) => $actions->joinRoster($this->joinInput($person), 'join-none-key'),
    );
    $this->assertNothingWritten();
  }

  /**
   * Failed criterion: a relationship that has not moved forward.
   */
  public function testJoinWithUnapprovedRelationshipIsRefused(): void {
    $person = $this->person('00000000-0000-4000-8000-0000000000b2');
    $this->relationship($person, 'exploring');
    $this->assertRefusal(
      RosterRefusal::NO_APPROVED_RELATIONSHIP,
      fn ($actions) => $actions->joinRoster($this->joinInput($person), 'join-exploring-key'),
    );
    $this->assertNothingWritten();
  }

  /**
   * Failed criterion: moved forward, but its entitlement is suspended.
   */
  public function testJoinWithSuspendedEntitlementIsRefused(): void {
    $person = $this->person('00000000-0000-4000-8000-0000000000b3');
    $this->relationship($person, 'moved_forward', 'suspended');
    $this->assertRefusal(
      RosterRefusal::NO_APPROVED_RELATIONSHIP,
      fn ($actions) => $actions->joinRoster($this->joinInput($person), 'join-suspended-key'),
    );
    $this->assertNothingWritten();
  }

  /**
   * Another person's approved relationship does not satisfy the criterion.
   */
  public function testJoinCannotBorrowAnotherPersonsRelationship(): void {
    $this->approvedPerson('00000000-0000-4000-8000-0000000000b4');
    $person = $this->person('00000000-0000-4000-8000-0000000000b5');
    $this->assertRefusal(
      RosterRefusal::NO_APPROVED_RELATIONSHIP,
      fn ($actions) => $actions->joinRoster($this->joinInput($person), 'join-borrow-key'),
    );
    $this->assertNothingWritten();
  }

  /**
   * An unknown person is not found and writes nothing.
   */
  public function testJoinUnknownPersonIsNotFound(): void {
    $this->assertRefusal('not_found', fn ($actions) => $actions->joinRoster(
      $this->joinInput('00000000-0000-4000-8000-0000000000b6'),
      'join-unknown-key',
    ));
    $this->assertNothingWritten();
  }

  /**
   * Anonymous, ungranted and user 1 actors are refused on every action.
   */
  public function testWrongActorIsForbidden(): void {
    $person = $this->approvedPerson();
    $joined = $this->container->get('agency_roster.actions')
      ->joinRoster($this->joinInput($person), 'join-actor-key');
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $blocked = $this->coordinatorAccount('example-blocked-coordinator');
    $blocked->block()->save();
    $input = $this->transitionInput($joined['receipt'], 1700000100);
    foreach ([
      new AnonymousUserSession(),
      $this->authenticatedUser(),
      $admin,
      $blocked,
    ] as $account) {
      $this->container->get('current_user')->setAccount($account);
      $this->assertRefusal('forbidden', fn ($actions) => $actions->joinRoster(
        $this->joinInput($person),
        'join-wrong-actor',
      ));
      $this->assertRefusal('forbidden', fn ($actions) => $actions->pauseParticipation($input, 'pause-wrong-actor'));
      $this->assertRefusal('forbidden', fn ($actions) => $actions->resumeParticipation($input, 'resume-wrong-actor'));
      $this->assertRefusal('forbidden', fn ($actions) => $actions->departRoster($input, 'depart-wrong-actor'));
    }
    $this->assertCount(1, $this->history($joined['receipt']['participation_id']));
    $this->assertCount(1, $this->outboxRows());
  }

  /**
   * Departed is terminal: no pause, resume or second departure.
   */
  public function testTransitionFromDepartedIsRefused(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-terminal-key');
    $departed = $actions->departRoster(
      $this->transitionInput($joined['receipt'], 1700000100),
      'depart-terminal-key',
    );
    $input = $this->transitionInput($departed['receipt'], 1700000200);
    $this->assertRefusal('invalid_state', fn ($a) => $a->pauseParticipation($input, 'pause-terminal-key'));
    $this->assertRefusal('invalid_state', fn ($a) => $a->resumeParticipation($input, 'resume-terminal-key'));
    $this->assertRefusal('invalid_state', fn ($a) => $a->departRoster($input, 'again-terminal-key'));
    $this->assertCount(2, $this->history($joined['receipt']['participation_id']));
  }

  /**
   * Transitions outside the lifecycle are refused.
   */
  public function testUndeclaredTransitionsAreRefused(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-lifecycle-key');
    $this->assertRefusal('invalid_state', fn ($a) => $a->resumeParticipation(
      $this->transitionInput($joined['receipt'], 1700000100),
      'resume-active-key',
    ));
    $paused = $actions->pauseParticipation(
      $this->transitionInput($joined['receipt'], 1700000100),
      'pause-lifecycle-key',
    );
    $this->assertRefusal('invalid_state', fn ($a) => $a->pauseParticipation(
      $this->transitionInput($paused['receipt'], 1700000200),
      'pause-paused-key',
    ));
    $this->assertCount(2, $this->history($joined['receipt']['participation_id']));
  }

  /**
   * A person already on the roster cannot join a second time.
   */
  public function testSecondOpenParticipationIsRefused(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $actions->joinRoster($this->joinInput($person), 'join-first-key');
    $this->container->get('current_user')
      ->setAccount($this->coordinatorAccount('example-other-coordinator'));
    $this->assertRefusal('collision', fn ($a) => $a->joinRoster(
      $this->joinInput($person),
      'join-second-key',
    ));
    $this->assertSame(1, $this->participationCount());
  }

  /**
   * Two coordinators acting on one revision: the later writer is stale.
   */
  public function testConcurrentTransitionOnOneRevisionIsStale(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-race-key');
    $seen = $this->transitionInput($joined['receipt'], 1700000100);

    $actions->pauseParticipation($seen, 'pause-race-key');
    $this->container->get('current_user')
      ->setAccount($this->coordinatorAccount('example-racing-coordinator'));
    $this->assertRefusal('stale', fn ($a) => $a->departRoster($seen, 'depart-race-key'));

    $this->assertSame(
      ['active', 'paused'],
      array_column($this->history($joined['receipt']['participation_id']), 0),
    );
    $this->assertEqualsCanonicalizing(
      ['joinRoster', 'pauseParticipation'],
      array_column($this->outboxRows(), 'operation'),
    );
  }

  /**
   * The same key and payload returns the original receipt and writes once.
   */
  public function testReplayReturnsOriginalReceipt(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $first = $actions->joinRoster($this->joinInput($person), 'join-replay-key');
    $this->assertSame($first, $actions->joinRoster($this->joinInput($person), 'join-replay-key'));
    $input = $this->transitionInput($first['receipt'], 1700000100);
    $paused = $actions->pauseParticipation($input, 'pause-replay-key');
    $this->assertSame($paused, $actions->pauseParticipation($input, 'pause-replay-key'));
    $this->assertSame(1, $this->participationCount());
    $this->assertCount(2, $this->history($first['receipt']['participation_id']));
    $this->assertCount(2, $this->outboxRows());
  }

  /**
   * The same key with a different payload is refused without a write.
   */
  public function testReplayWithDifferentPayloadIsRefused(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $first = $actions->joinRoster($this->joinInput($person), 'join-drift-key');
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['reason' => 'A different reason.']),
      'join-drift-key',
    ));
    $input = $this->transitionInput($first['receipt'], 1700000100);
    $actions->pauseParticipation($input, 'pause-drift-key');
    $input['effective_at'] = 1700000150;
    $this->assertRefusal('invalid', fn ($a) => $a->pauseParticipation($input, 'pause-drift-key'));
    $this->assertCount(2, $this->history($first['receipt']['participation_id']));
  }

  /**
   * A join whose evidence cannot be queued leaves no participation or fence.
   */
  public function testEvidenceFailureRollsBackJoin(): void {
    $person = $this->approvedPerson();
    $this->withoutOutbox(fn () => $this->assertRefusal('failed', fn ($a) => $a->joinRoster(
      $this->joinInput($person),
      'join-outbox-key',
    )));
    $this->assertNothingWritten();
    $joined = $this->container->get('agency_roster.actions')
      ->joinRoster($this->joinInput($person), 'join-outbox-key');
    $this->assertSame('active', $joined['receipt']['state']);
  }

  /**
   * A departure whose evidence cannot be queued keeps the prior revision.
   */
  public function testEvidenceFailureRollsBackDeparture(): void {
    $person = $this->approvedPerson();
    $actions = $this->container->get('agency_roster.actions');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-before-key');
    $input = $this->transitionInput($joined['receipt'], 1700000100);
    $this->withoutOutbox(fn () => $this->assertRefusal(
      'failed',
      fn ($a) => $a->departRoster($input, 'depart-outbox-key'),
    ));
    $this->assertSame(['active'], array_column($this->history($joined['receipt']['participation_id']), 0));
    $this->assertSame([$person], array_column(
      $this->container->get('agency_roster.reads')->activeRoster(),
      'person_id',
    ));
    $this->assertSame(1, (int) $this->container->get('database')
      ->select('agency_roster_open', 'o')->countQuery()->execute()->fetchField());
    $departed = $actions->departRoster($input, 'depart-outbox-key');
    $this->assertSame('departed', $departed['receipt']['state']);
  }

  /**
   * Pause and departure leave Discovery relationships and entitlements as is.
   */
  public function testPauseAndDepartLeaveEntitlementsUnchanged(): void {
    $person = $this->approvedPerson();
    $before = $this->discoveryRows();
    $this->assertNotEmpty($before['agency_entitlement']);
    $actions = $this->container->get('agency_roster.actions');
    $joined = $actions->joinRoster($this->joinInput($person), 'join-access-key');
    $paused = $actions->pauseParticipation(
      $this->transitionInput($joined['receipt'], 1700000100),
      'pause-access-key',
    );
    $this->assertSame($before, $this->discoveryRows());
    $actions->departRoster(
      $this->transitionInput($paused['receipt'], 1700000200),
      'depart-access-key',
    );
    $this->assertSame($before, $this->discoveryRows());
  }

  /**
   * A later suspension or revocation flags the participation; it stays.
   *
   * Failure mode: the roster read reports a person as fully placeable after
   * the entitlement behind their join stopped being active, or a suspension
   * silently removes the participation and its history.
   */
  public function testSuspendedEntitlementFlagsParticipationOnRead(): void {
    $suspended = $this->approvedPerson('00000000-0000-4000-8000-0000000000a1');
    $revoked = $this->approvedPerson('00000000-0000-4000-8000-0000000000a2');
    $current = $this->approvedPerson('00000000-0000-4000-8000-0000000000a3');
    $actions = $this->container->get('agency_roster.actions');
    $reads = $this->container->get('agency_roster.reads');
    foreach ([$suspended, $revoked, $current] as $index => $person) {
      $actions->joinRoster($this->joinInput($person), 'join-flag-key-' . $index);
    }
    $flags = array_column($reads->activeRoster(), 'access_suspended', 'person_id');
    $this->assertSame([$suspended => FALSE, $revoked => FALSE, $current => FALSE], $flags);

    $this->entitlementStatus($suspended, 'suspended');
    $this->entitlementStatus($revoked, 'revoked');
    $rows = $reads->activeRoster();
    $this->assertSame(
      [$suspended => TRUE, $revoked => TRUE, $current => FALSE],
      array_column($rows, 'access_suspended', 'person_id'),
    );
    $this->assertSame(3, $this->participationCount());
    foreach ($rows as $row) {
      $this->assertSame('active', $this->participation($row['participation_id'])->get('status')->value);
    }

    // Restoring the entitlement clears the flag; it was never stored.
    $this->entitlementStatus($suspended, 'active');
    $flags = array_column($reads->activeRoster(), 'access_suspended', 'person_id');
    $this->assertFalse($flags[$suspended]);
  }

  /**
   * Malformed input, tenant arguments and expired deadlines write nothing.
   */
  public function testInvalidInputIsRefused(): void {
    $person = $this->approvedPerson();
    $this->assertRefusal('forbidden', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['tenant' => 'other']),
      'join-tenant-key',
    ));
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster($this->joinInput($person), 'short'));
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['reason' => '  ']),
      'join-reason-key',
    ));
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['effective_from' => '1700000000']),
      'join-date-key',
    ));
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['owner_uid' => 999]),
      'join-owner-key',
    ));
    $this->assertRefusal('invalid', fn ($a) => $a->joinRoster(
      $this->joinInput($person, ['status' => 'paused']),
      'join-field-key',
    ));
    $this->assertRefusal('timeout', fn ($a) => $a->joinRoster(
      $this->joinInput($person, [
        'not_after' => $this->container->get('datetime.time')->getCurrentTime() - 1,
      ]),
      'join-timeout-key',
    ));
    $this->assertNothingWritten();
    $joined = $this->container->get('agency_roster.actions')
      ->joinRoster($this->joinInput($person), 'join-valid-key');
    $this->assertRefusal('invalid', fn ($a) => $a->pauseParticipation(
      $this->transitionInput($joined['receipt'], 1699999999),
      'pause-backdated-key',
    ));
    $this->assertRefusal('not_found', fn ($a) => $a->pauseParticipation(
      ['participation_uuid' => '00000000-0000-4000-8000-0000000000c1'] + $this->transitionInput($joined['receipt'], 1700000100),
      'pause-missing-key',
    ));
    $this->assertCount(1, $this->history($joined['receipt']['participation_id']));
  }

  /**
   * Asserts an action refuses with an allowlisted reason.
   *
   * @param string $reason
   *   Expected refusal.
   * @param callable $call
   *   Receives the action service.
   */
  private function assertRefusal(string $reason, callable $call): void {
    try {
      $call($this->container->get('agency_roster.actions'));
      $this->fail('The roster action must refuse with ' . $reason . '.');
    }
    catch (RosterRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

  /**
   * Runs a callable while the outbox table is unavailable.
   */
  private function withoutOutbox(callable $call): void {
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_roster_outbox', 'agency_roster_outbox_hidden');
    try {
      $call();
    }
    finally {
      $schema->renameTable('agency_roster_outbox_hidden', 'agency_roster_outbox');
    }
  }

  /**
   * Asserts no participation, fence, intent or evidence row exists.
   */
  private function assertNothingWritten(): void {
    $this->assertSame(0, $this->participationCount());
    $database = $this->container->get('database');
    foreach (['agency_roster_open', 'agency_roster_intent', 'agency_roster_outbox'] as $table) {
      $this->assertSame(
        0,
        (int) $database->select($table, 't')->countQuery()->execute()->fetchField(),
        $table,
      );
    }
  }

  /**
   * Loads the current participation by UUID.
   */
  private function participation(string $uuid): RosterParticipation {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation');
    $storage->resetCache();
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $participation = reset($loaded);
    $this->assertInstanceOf(RosterParticipation::class, $participation);
    return $participation;
  }

  /**
   * Returns every revision as [state, actor, reason, effective date].
   *
   * @return list<array{0: string, 1: int|string, 2: string, 3: int}>
   *   Revisions in order.
   */
  private function history(string $uuid): array {
    $participation = $this->participation($uuid);
    $storage = $this->revisions();
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('id', $participation->id())
      ->sort('revision_id')
      ->execute();
    $history = [];
    foreach (array_keys($ids) as $revision_id) {
      $revision = $storage->loadRevision($revision_id);
      $this->assertInstanceOf(RosterParticipation::class, $revision);
      $history[] = [
        (string) $revision->get('status')->value,
        $revision->get('revision_user')->target_id,
        (string) $revision->get('revision_log_message')->value,
        (int) $revision->get('effective_from')->value,
      ];
    }
    return $history;
  }

  /**
   * Returns outbox rows in insertion order.
   *
   * @return list<array<string, mixed>>
   *   Rows.
   */
  private function outboxRows(): array {
    $statement = $this->container->get('database')
      ->select('agency_roster_outbox', 'o')
      ->fields('o')
      ->orderBy('recorded')
      ->execute();
    $rows = [];
    while ($row = $statement->fetchAssoc()) {
      $rows[] = $row;
    }
    return $rows;
  }

  /**
   * Snapshot of Discovery relationship and entitlement rows.
   *
   * @return array<string, list<array<string, mixed>>>
   *   Rows keyed by table.
   */
  private function discoveryRows(): array {
    $database = $this->container->get('database');
    $rows = [];
    foreach (['agency_discovery', 'agency_discovery_revision', 'agency_entitlement'] as $table) {
      $statement = $database->select($table, 't')
        ->fields('t')
        ->orderBy('id')
        ->execute();
      $rows[$table] = [];
      while ($row = $statement->fetchAssoc()) {
        $rows[$table][] = $row;
      }
    }
    return $rows;
  }

  /**
   * Sets the entitlement status behind a person's relationships.
   *
   * Stands in for the Discovery suspend, revoke and restore actions, which
   * the roster module does not own.
   */
  private function entitlementStatus(string $person, string $status): void {
    $database = $this->container->get('database');
    $relationships = $database->select('agency_discovery', 'd')
      ->fields('d', ['uuid'])
      ->condition('person_uuid', $person)
      ->execute()
      ->fetchCol();
    $database->update('agency_entitlement')
      ->fields(['status' => $status])
      ->condition('relationship_uuid', $relationships, 'IN')
      ->execute();
    $this->container->get('entity_type.manager')
      ->getStorage('agency_entitlement')
      ->resetCache();
  }

  /**
   * Returns the participation storage with its revision API.
   */
  private function revisions(): RevisionableStorageInterface {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    return $storage;
  }

}
