<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\agency_engagement\Entity\Assignment;
use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\Core\Utility\UpdateException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\agency_engagement\TimeEnvironmentInterface;
use Drupal\agency_engagement\TimeCommandCompletionInterface;
use Drupal\agency_engagement\TimeRetainedAuthorityInterface;
use Drupal\agency_engagement\TimeRetainedHistoryInterface;
use Drupal\agency_engagement\TimeDocumentPresentationInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Drupal\agency_engagement\TimeActor;
use Drupal\user\Entity\User;
use Drupal\agency_engagement\TimeRecords;
use Drupal\agency_engagement\Exception\AssignmentNotReady;
use Drupal\agency\Identity\PersonBindingInterface;
use Drupal\agency_credential\CredentialReads;
use Drupal\agency_expense\Authority\EngagementAssignmentAuthority;
use Drupal\agency_workforce\Read\AssignmentReadiness;
use Drupal\taxonomy\Entity\Term;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies installed time providers before any source authority transfer.
 *
 * Failure modes: missing durable providers and generic CRUD bypass.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class TimeProviderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'options', 'taxonomy',
    'key', 'encrypt', 'audit_chain', 'field_guard',
    'agency', 'agency_engagement', 'agency_workforce', 'agency_credential',
    'agency_expense',
  ];

  /**
   * Every provider owns revisioned tables and refuses generic writes/access.
   */
  public function testInstalledPrivateProviders(): void {
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->container->get('module_handler')->loadInclude('agency_engagement', 'install');
    $client_tables = array_filter(array_keys(agency_engagement_schema()), static fn(string $name): bool => str_starts_with($name, 'agency_client_access_'));
    $this->installSchema('agency_engagement', $client_tables);
    $db = $this->container->get('database');
    self::assertTrue($this->container->get('entity_type.manager')->hasDefinition('agency_statement'), 'Statements need a durable native provider.');
    // A late-name collision must refuse before any native table is installed.
    $db->schema()->createTable('agency_time_submission_revision', [
      'fields' => ['retained' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $db->insert('agency_time_submission_revision')->fields(['retained' => 7])->execute();
    $this->refuses(static fn() => agency_engagement_update_11002(), UpdateException::class);
    self::assertFalse($db->schema()->tableExists('agency_engagement'));
    self::assertSame('7', (string) $db->select('agency_time_submission_revision', 'r')->fields('r', ['retained'])->execute()->fetchField());
    // Dispose only the synthetic collision, then exercise the real update.
    $db->schema()->dropTable('agency_time_submission_revision');
    agency_engagement_update_11002();
    agency_engagement_update_11012();
    $this->refuses(static fn() => agency_engagement_update_11012(), UpdateException::class);
    $db->schema()->createTable('agency_statement_revision', [
      'fields' => ['retained' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $this->refuses(static fn() => agency_engagement_update_11003(), UpdateException::class);
    agency_engagement_update_11005();
    agency_engagement_update_11006();
    agency_engagement_update_11006();
    agency_engagement_update_11008();
    $this->refuses(static fn() => agency_engagement_update_11008(), UpdateException::class);
    $this->refuses(static fn() => agency_engagement_update_11005(), UpdateException::class);
    self::assertFalse($db->schema()->tableExists('agency_statement'));
    $db->schema()->dropTable('agency_statement_revision');
    agency_engagement_update_11003();
    $this->refuses(static fn() => agency_engagement_update_11003(), UpdateException::class);
    self::assertSame('1', (string) $db->select('agency_time_mutex', 'm')->fields('m', ['id'])->execute()->fetchField());
    $this->refuses(static fn() => agency_engagement_update_11002(), UpdateException::class);
    // An upgraded site gains the empty requirement field; a rerun keeps it.
    $updates = \Drupal::entityDefinitionUpdateManager();
    $requirements = $updates->getFieldStorageDefinition(Assignment::REQUIREMENTS, 'agency_assignment');
    self::assertNotNull($requirements);
    $updates->uninstallFieldStorageDefinition($requirements);
    self::assertNull($updates->getFieldStorageDefinition(Assignment::REQUIREMENTS, 'agency_assignment'));
    agency_engagement_update_11013();
    agency_engagement_update_11013();
    self::assertNotNull($updates->getFieldStorageDefinition(Assignment::REQUIREMENTS, 'agency_assignment'));
    self::assertArrayNotHasKey(Assignment::REQUIREMENTS, $updates->getChangeList()['agency_assignment']['field_storage_definitions'] ?? []);
    $entities = $this->container->get('entity_type.manager');
    foreach ([
      'agency_engagement', 'agency_assignment', 'agency_time_entry',
      'agency_time_session', 'agency_time_submission', 'agency_statement', 'agency_time_edit', 'agency_time_amendment',
    ] as $type) {
      self::assertTrue($entities->hasDefinition($type), $type . ' must have an installed provider');
      $definition = $entities->getDefinition($type);
      self::assertSame('agency_engagement', $definition->getProvider());
      self::assertTrue($definition->isRevisionable());
      self::assertTrue($this->container->get('database')->schema()->tableExists($definition->getRevisionTable()));
      $record = $entities->getStorage($type)->create([]);
      self::assertFalse($record->access('view'));
      self::assertFalse($record->access('update'));
      self::assertFalse($record->access('delete'));
      $error = NULL;
      try {
        $record->save();
      }
      catch (\Throwable $caught) {
        $error = $caught;
      }
      self::assertInstanceOf(EntityStorageException::class, $error);
      self::assertSame('Use the authorized Agency time command service.', $error->getMessage());
      self::assertSame(0, (int) $entities->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute());
    }
  }

  /**
   * Installed commands retain history, current assignments and atomic evidence.
   */
  public function testNativeAssignmentAndEntryJourney(): void {
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    $this->container->get('module_handler')->loadInclude('agency_engagement', 'install');
    $this->installSchema('agency_engagement', array_keys(agency_engagement_schema()));
    agency_engagement_install();
    foreach (TimeRecords::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    $db = $this->container->get('database');
    $db->schema()->createTable('time_proof_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'operation' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'metadata' => ['type' => 'text', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $db->schema()->createTable('time_proof_presentation', [
      'fields' => [
        'uuid' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
        'payload' => ['type' => 'text', 'not null' => TRUE],
      ],
      'primary key' => ['uuid'],
    ]);
    $people = [];
    foreach (['reserved', 'manager', 'contributor', 'reviewer', 'other', 'foreign'] as $name) {
      $user = User::create(['name' => $name, 'status' => 1]);
      $user->save();
      $people[$name] = $user;
    }
    $environment = new TimeProviderEnvironment($db, $this->container->get('entity_type.manager'));
    $tenant = '11111111-1111-4111-8111-111111111111';
    foreach ($people as $name => $person) {
      if ($name === 'reserved') {
        continue;
      }
      $environment->identities[(int) $person->id()] = new TimeActor(
        (int) $person->id(),
        $name === 'foreign' ? '22222222-2222-4222-8222-222222222222' : $tenant,
        $person->uuid(),
      );
      $environment->permissions[(int) $person->id()] = match ($name) {
        'manager' => ['coordinate', 'record'],
        'reviewer' => ['participate', 'review'],
        default => ['participate', 'record'],
      };
    }
    $now = 1800000000;
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(static function () use (&$now): int {
      return $now;
    });
    // Offers in this journey set no credential requirement, so they read ready.
    $commands = new TimeRecords($db, $this->container->get('entity_type.manager'), $environment, $clock, new AssignmentReadiness());
    $this->container->set('agency_engagement.time', $commands);
    $environment->uid = (int) $people['manager']->id();
    $work = $commands->createEngagement('work-key-0001', 'Internal work');
    self::assertSame($work, $commands->createEngagement('work-key-0001', 'Internal work'));
    $environment->failCompletion = TRUE;
    $this->refuses(fn() => $commands->createEngagement('completion-fail1', 'Uncommitted work'), TimeProviderEvidenceFailure::class);
    self::assertSame(1, (int) $db->select('agency_engagement', 'w')->countQuery()->execute()->fetchField());
    self::assertSame(1, (int) $db->select('agency_time_command', 'c')->countQuery()->execute()->fetchField());
    $this->refuses(fn() => $commands->createEngagement('work-key-0001', 'Internal work'), TimeProviderEvidenceFailure::class);
    $environment->failCompletion = FALSE;
    $environment->mutateCompletionReceipt = TRUE;
    $this->refuses(fn() => $commands->createEngagement('work-key-0001', 'Internal work'), ConflictHttpException::class);
    $environment->mutateCompletionReceipt = FALSE;
    $beforeCompletion = $environment->completions;
    self::assertSame($work, $commands->createEngagement('work-key-0001', 'Internal work'));
    self::assertSame($beforeCompletion + 1, $environment->completions);
    $originalActor = $environment->identities[$environment->uid];
    foreach ([
      new TimeActor($originalActor->uid, '33333333-3333-4333-8333-333333333333', $originalActor->person),
      new TimeActor($originalActor->uid, $originalActor->tenant, $people['other']->uuid()),
    ] as $reboundActor) {
      $environment->identities[$environment->uid] = $reboundActor;
      $this->refuses(fn() => $commands->createEngagement('work-key-0001', 'Internal work'), ConflictHttpException::class);
    }
    $environment->identities[$environment->uid] = $originalActor;
    $offer = $commands->offerAssignment('offer-key-0001', $work['id'], $people['contributor']->uuid(), 'contributor');
    $environment->uid = (int) $people['contributor']->id();
    $input = [
      'mode' => 'duration',
      'date' => '2026-09-30',
      'timezone' => 'UTC',
      'seconds' => 3727,
      'note' => 'Private source prose',
    ];
    $this->refuses(fn() => $commands->createEntry('entry-key-0001', $offer['id'], $input), AccessDeniedHttpException::class);
    $accepted = $commands->acceptAssignment('accept-key-0001', $offer['id'], $offer['revision']);
    self::assertGreaterThan($offer['revision'], $accepted['revision']);
    self::assertSame($work['uuid'], $commands->readEngagement($work['id'], NULL, 'contributor')['uuid']);
    self::assertSame([$commands->readEngagement($work['id'], NULL, 'contributor')], $commands->listEngagements(0, 50, 'contributor'));
    self::assertSame($offer['uuid'], $commands->readAssignment($offer['id'], NULL, 'contributor')['uuid']);
    self::assertSame([$commands->readAssignment($offer['id'], NULL, 'contributor')], $commands->listAssignments($work['id'], 'contributor', 0, 50, 'contributor'));
    $this->refuses(fn() => $commands->readEngagement($work['id']), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->listEngagements(0, 51, 'contributor'), \InvalidArgumentException::class);
    self::assertSame([], $commands->listEngagements($work['id'], 1, 'contributor'));
    $environment->uid = (int) $people['other']->id();
    self::assertSame([], $commands->listEngagements(0, 50, 'contributor'));
    $this->refuses(fn() => $commands->readEngagement($work['id'], NULL, 'contributor'), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->listAssignments($work['id'], NULL, 0, 50, 'contributor'), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['foreign']->id();
    self::assertSame([], $commands->listEngagements(0, 50, 'contributor'));
    $this->refuses(fn() => $commands->readAssignment($offer['id'], NULL, 'contributor'), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['contributor']->id();
    $entry = $commands->createEntry('entry-key-0001', $offer['id'], $input);
    $admit = static fn(TimeActor $actor): array => ['source' => $entry, 'target' => $entry];
    self::assertSame($entry, $commands->retainedCommandReceipt('entry_created', $admit));
    $environment->uid = (int) $people['other']->id();
    $this->refuses(fn() => $commands->retainedCommandReceipt('entry_created', $admit), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['contributor']->id();
    $this->refuses(fn() => $commands->retainedCommandReceipt('entry_created',
      static fn(): array => ['source' => $entry + ['note' => 'private'], 'target' => $entry]), ConflictHttpException::class);
    self::assertSame($entry, $commands->createEntry('entry-key-0001', $offer['id'], $input));
    $correction = $commands->correctEntry('correct-key-0001', $entry['id'], $entry['revision'], array_replace($input, ['seconds' => 3728]));
    self::assertGreaterThan($entry['revision'], $correction['revision']);
    self::assertSame($entry['uuid'], $correction['uuid']);
    self::assertSame(3727, $commands->readEntry($entry['id'], $entry['revision'])['seconds']);
    self::assertSame(3728, $commands->readEntry($entry['id'])['seconds']);
    $this->refuses(fn() => $commands->correctEntry('stale-key-0001', $entry['id'], $entry['revision'], $input), ConflictHttpException::class);
    $this->refuses(fn() => $commands->createEntry('entry-key-0001', $offer['id'], array_replace($input, ['seconds' => 99])), ConflictHttpException::class);
    $before = (int) $db->select('agency_time_command', 'c')->countQuery()->execute()->fetchField();
    $environment->failEvidence = TRUE;
    $this->refuses(fn() => $commands->correctEntry('failed-key-0001', $entry['id'], $correction['revision'], $input), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    self::assertSame(3728, $commands->readEntry($entry['id'])['seconds']);
    self::assertSame($before, (int) $db->select('agency_time_command', 'c')->countQuery()->execute()->fetchField());
    $environment->mutateEvidence = TRUE;
    $this->refuses(fn() => $commands->correctEntry('drift-key-0001', $entry['id'], $correction['revision'], $input), ConflictHttpException::class);
    $environment->mutateEvidence = FALSE;
    self::assertSame(3728, $commands->readEntry($entry['id'])['seconds']);
    $environment->historyRevision = $entry['revision'];
    $this->refuses(fn() => $commands->correctEntry('history-drift-01', $entry['id'], $correction['revision'], $input), ConflictHttpException::class);
    $environment->historyRevision = 0;
    self::assertSame(3727, $commands->readEntry($entry['id'], $entry['revision'])['seconds']);
    self::assertSame([$commands->readEntry($entry['id'])], $commands->listEntries($offer['id']));
    self::assertSame([], $commands->listEntries($offer['id'], $entry['id']));
    $environment->uid = (int) $people['manager']->id();
    $secondWork = $commands->createEngagement('work-key-0002', 'Other internal work');
    $secondOffer = $commands->offerAssignment('offer-key-0002', $secondWork['id'], $people['contributor']->uuid(), 'contributor');
    $environment->uid = (int) $people['contributor']->id();
    $commands->acceptAssignment('accept-key-0002', $secondOffer['id'], $secondOffer['revision']);
    $timerStart = $now;
    $timer = $commands->openTimer('timer-key-0001', $offer['id']);
    self::assertSame($timer, $commands->openTimer('timer-key-0001', $offer['id']));
    self::assertSame($timer['uuid'], $commands->readOwnTimer()['uuid']);
    self::assertSame([$commands->readOwnTimer($timer['id'])], $commands->listOwnTimers());
    $this->refuses(fn() => $commands->openTimer('timer-key-0002', $secondOffer['id']), ConflictHttpException::class);
    $now += 79;
    $closed = $commands->closeTimer('close-key-0001', $timer['id'], $timer['revision']);
    self::assertSame(79, $commands->readEntry($closed['entry']['id'])['seconds']);
    self::assertNull($commands->readOwnTimer());
    self::assertSame('closed', $commands->readOwnTimer($timer['id'])['status']);
    self::assertSame('UTC', $commands->readEntry($closed['entry']['id'])['timezone']);
    self::assertSame($closed, $commands->closeTimer('close-key-0001', $timer['id'], $timer['revision']));
    $this->refuses(fn() => $commands->closeTimer('close-key-0002', $timer['id'], $timer['revision']), ConflictHttpException::class);
    $next = $commands->openTimer('timer-key-0002', $secondOffer['id']);
    $now -= 1;
    $this->refuses(fn() => $commands->voidTimer('void-skew-0001', $next['id'], $next['revision']), ConflictHttpException::class);
    $now += 1;
    $voided = $commands->voidTimer('void-key-0001', $next['id'], $next['revision']);
    self::assertGreaterThan($next['revision'], $voided['revision']);
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_time_session');
    self::assertInstanceOf(RevisionableStorageInterface::class, $storage);
    foreach ([$timer['revision'] => 'open', $closed['revision'] => 'closed', $voided['revision'] => 'void'] as $revision => $state) {
      $record = $storage->loadRevision($revision);
      self::assertInstanceOf(TimeRecord::class, $record);
      self::assertSame($state, $record->get('status')->value);
    }
    $timerPins = [['id' => $closed['entry']['id'], 'revision' => $closed['entry']['revision']]];
    $this->refuses(fn() => $commands->submitTime('interval-cross-01', $offer['id'], intdiv($timerStart, 86400) * 86400, $timerStart + 40, $timerPins), ConflictHttpException::class);
    $intervalSubmission = $commands->submitTime('interval-inside-01', $offer['id'], $timerStart - 1, $timerStart + 79, $timerPins);
    self::assertGreaterThan(0, $intervalSubmission['id']);
    $pending = $commands->createEntry('pending-entry-01', $offer['id'], array_replace($input, ['seconds' => 61]));
    $environment->pendingEntry = $pending['id'];
    $start = (new \DateTimeImmutable('2026-09-30T00:00:00Z'))->getTimestamp();
    $submission = $commands->submitTime('submit-key-0001', $offer['id'], $start, $start + 86400, [
      ['id' => $entry['id'], 'revision' => $correction['revision']],
      ['id' => $pending['id'], 'revision' => $pending['revision']],
    ]);
    $environment->pendingEntry = 0;
    self::assertSame(61, $commands->readEntry($pending['id'])['seconds']);
    $submissionStorage = $this->container->get('entity_type.manager')->getStorage('agency_time_submission');
    self::assertInstanceOf(RevisionableStorageInterface::class, $submissionStorage);
    $submittedRecord = $submissionStorage->load($submission['id']);
    self::assertInstanceOf(TimeRecord::class, $submittedRecord);
    $pinned = $submittedRecord->get('entry_revisions')->value;
    self::assertSame(json_decode($pinned, TRUE, 16, JSON_THROW_ON_ERROR), $commands->readSubmission($submission['id'])['entry_revisions']);
    self::assertSame($start, $commands->readSubmission($submission['id'])['period_start']);
    $malformedPins = json_decode($pinned, TRUE, 16, JSON_THROW_ON_ERROR);
    $malformedPins[0]['unexpected_private_text'] = 'Must never be projected';
    // Keep base and current revision consistent across Drupal storage loaders.
    foreach (['agency_time_submission', 'agency_time_submission_revision'] as $table) {
      $db->update($table)->fields(['entry_revisions' => json_encode($malformedPins, JSON_THROW_ON_ERROR)])
        ->condition('id', $submission['id'])->condition('revision_id', $submission['revision'])->execute();
    }
    $this->refuses(fn() => $commands->readSubmission($submission['id']), ConflictHttpException::class);
    foreach (['agency_time_submission', 'agency_time_submission_revision'] as $table) {
      $db->update($table)->fields(['entry_revisions' => $pinned])
        ->condition('id', $submission['id'])->condition('revision_id', $submission['revision'])->execute();
    }
    self::assertCount(2, $commands->listSubmissions($work['id']));
    $this->refuses(fn() => $commands->readSubmission($submission['id'], $intervalSubmission['revision']), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->correctEntry('submitted-key-01', $entry['id'], $correction['revision'], $input), ConflictHttpException::class);
    $environment->permissions[$environment->uid][] = 'review';
    $this->refuses(fn() => $commands->reviewSubmission('self-review-0001', $submission['id'], $submission['revision'], TRUE), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['reviewer']->id();
    $this->refuses(fn() => $commands->reviewSubmission('unassigned-0001', $submission['id'], $submission['revision'], TRUE), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['manager']->id();
    $reviewOffer = $commands->offerAssignment('review-offer-001', $work['id'], $people['reviewer']->uuid(), 'reviewer');
    $environment->uid = (int) $people['reviewer']->id();
    $commands->acceptAssignment('review-accept-01', $reviewOffer['id'], $reviewOffer['revision']);
    self::assertSame($submission['uuid'], $commands->readSubmission($submission['id'], NULL, TRUE)['uuid']);
    self::assertCount(2, $commands->listSubmissions($work['id'], TRUE));
    $this->refuses(fn() => $commands->readSubmission($submission['id']), AccessDeniedHttpException::class);
    $environment->failEvidence = TRUE;
    $this->refuses(fn() => $commands->reviewSubmission('review-key-0001', $submission['id'], $submission['revision'], TRUE), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->pendingSubmission = $submission['id'];
    $reviewed = $commands->reviewSubmission('review-key-0001', $submission['id'], $submission['revision'], TRUE);
    $environment->pendingSubmission = 0;
    self::assertSame($reviewed, $commands->reviewSubmission('review-key-0001', $submission['id'], $submission['revision'], TRUE));
    self::assertSame('submitted', $commands->readSubmission($submission['id'], $submission['revision'], TRUE)['status']);
    self::assertSame('accepted', $commands->readSubmission($submission['id'], NULL, TRUE)['status']);
    $this->refuses(fn() => $commands->submissionHistory($submission['id'], FALSE), AccessDeniedHttpException::class);
    $page = $commands->submissionHistory($submission['id'], TRUE, $submission['revision'], 0, 1);
    self::assertSame($reviewed['revision'], $page['current_revision']);
    self::assertSame('submitted', $page['detail']['status']);
    self::assertSame([['revision' => $submission['revision'], 'status' => 'submitted']], $page['history']);
    self::assertSame($submission['revision'], $page['next']);
    $next = $commands->submissionHistory($submission['id'], TRUE, NULL, $page['next'], 1);
    self::assertSame([['revision' => $reviewed['revision'], 'status' => 'accepted']], $next['history']);
    self::assertNull($next['next']);
    $this->refuses(fn() => $commands->reviewSubmission('review-key-0002', $submission['id'], $reviewed['revision'], FALSE), ConflictHttpException::class);
    $submissionStorage->resetCache();
    $reviewedRecord = $submissionStorage->load($submission['id']);
    self::assertInstanceOf(TimeRecord::class, $reviewedRecord);
    self::assertSame($pinned, $reviewedRecord->get('entry_revisions')->value);
    self::assertSame('accepted', $reviewedRecord->get('status')->value);
    // A late bulk conflict must not partially approve the earlier submission.
    $environment->uid = (int) $people['contributor']->id();
    $bulkEntry = $commands->createEntry('bulk-entry-0001', $offer['id'], $input);
    $bulkSubmission = $commands->submitTime('bulk-submit-001', $offer['id'], $start, $start + 86400, [
      ['id' => $bulkEntry['id'], 'revision' => $bulkEntry['revision']],
    ]);
    $foreignEntry = $commands->createEntry('bulk-entry-0002', $secondOffer['id'], $input);
    $foreignSubmission = $commands->submitTime('bulk-submit-002', $secondOffer['id'], $start, $start + 86400, [
      ['id' => $foreignEntry['id'], 'revision' => $foreignEntry['revision']],
    ]);
    $environment->uid = (int) $people['reviewer']->id();
    $bulkPins = [
      ['id' => $intervalSubmission['id'], 'revision' => $intervalSubmission['revision']],
      ['id' => $bulkSubmission['id'], 'revision' => $bulkSubmission['revision']],
    ];
    $beforeBulk = [];
    foreach ([
      'agency_time_submission', 'agency_time_submission_revision',
      'agency_time_entry', 'agency_time_entry_revision',
      'agency_time_command', 'time_proof_evidence',
    ] as $table) {
      $beforeBulk[$table] = $db->select($table, 'r')->fields('r')->execute()->fetchAll();
    }
    $stalePins = $bulkPins;
    $stalePins[1]['revision']++;
    $this->refuses(fn() => $commands->reviewSubmissions('bulk-review-001', $stalePins, TRUE), ConflictHttpException::class);
    $foreignPins = [
      $bulkPins[0],
      ['id' => $foreignSubmission['id'], 'revision' => $foreignSubmission['revision']],
    ];
    $this->refuses(fn() => $commands->reviewSubmissions('bulk-review-001', $foreignPins, TRUE), AccessDeniedHttpException::class);
    foreach ([[], [$bulkPins[0], $bulkPins[0]], array_fill(0, 26, $bulkPins[0])] as $invalidPins) {
      $this->refuses(fn() => $commands->reviewSubmissions('bulk-review-001', $invalidPins, TRUE), \InvalidArgumentException::class);
    }
    $environment->failReviewNumber = 2;
    $this->refuses(fn() => $commands->reviewSubmissions('bulk-review-001', $bulkPins, TRUE), TimeProviderEvidenceFailure::class);
    $environment->failReviewNumber = 0;
    foreach ($beforeBulk as $table => $rows) {
      self::assertEquals($rows, $db->select($table, 'r')->fields('r')->execute()->fetchAll(), $table . ' must remain unchanged after bulk refusal');
    }
    $bulkReviewed = $commands->reviewSubmissions('bulk-review-001', $bulkPins, TRUE);
    self::assertCount(2, $bulkReviewed);
    self::assertSame($bulkReviewed, $commands->reviewSubmissions('bulk-review-001', $bulkPins, TRUE));
    $this->refuses(fn() => $commands->reviewSubmissions('bulk-review-001', $bulkPins, FALSE), ConflictHttpException::class);
    foreach ($bulkPins as $pin) {
      $submissionStorage->resetCache([$pin['id']]);
      $currentSubmission = $submissionStorage->load($pin['id']);
      $priorSubmission = $submissionStorage->loadRevision($pin['revision']);
      self::assertInstanceOf(TimeRecord::class, $currentSubmission);
      self::assertInstanceOf(TimeRecord::class, $priorSubmission);
      self::assertSame('accepted', $currentSubmission->get('status')->value);
      self::assertSame('submitted', $priorSubmission->get('status')->value);
    }
    $reviewerPermissions = $environment->permissions[$environment->uid];
    $environment->permissions[$environment->uid] = ['participate'];
    $this->refuses(fn() => $commands->reviewSubmissions('bulk-review-001', $bulkPins, TRUE), AccessDeniedHttpException::class);
    $environment->permissions[$environment->uid] = $reviewerPermissions;
    foreach (['manager', 'other', 'foreign'] as $name) {
      $environment->uid = (int) $people[$name]->id();
      $this->refuses(fn() => $commands->readEntry($entry['id']), AccessDeniedHttpException::class);
    }
    // Issue an immutable public snapshot without money or private notes.
    $environment->uid = (int) $people['manager']->id();
    $organization = '44444444-4444-4444-8444-444444444444';
    $environment->organizations[$tenant] = [$organization];
    $clientWork = $commands->createEngagement('statement-work-01', 'Client work', $organization);
    $clientWork = $commands->configureEngagement('invoice-work-config', $clientWork['id'], $clientWork['revision'], 'hourly', 'open', TRUE);
    $clientOffer = $commands->offerAssignment('statement-offer1', $clientWork['id'], $people['contributor']->uuid(), 'contributor');
    $clientReviewer = $commands->offerAssignment('statement-offer2', $clientWork['id'], $people['reviewer']->uuid(), 'reviewer');
    $environment->uid = (int) $people['contributor']->id();
    $commands->acceptAssignment('statement-accept1', $clientOffer['id'], $clientOffer['revision']);
    $publicEntry = $commands->createEntry('statement-entry1', $clientOffer['id'], array_replace($input, [
      'seconds' => 61,
      'public_summary' => 'Completed work',
      'note' => 'Private source prose',
    ]));
    $publicSubmission = $commands->submitTime('statement-submit1', $clientOffer['id'], $start, $start + 86400, [
      ['id' => $publicEntry['id'], 'revision' => $publicEntry['revision']],
    ]);
    $environment->uid = (int) $people['reviewer']->id();
    $commands->acceptAssignment('statement-accept2', $clientReviewer['id'], $clientReviewer['revision']);
    $commands->reviewSubmission('statement-review1', $publicSubmission['id'], $publicSubmission['revision'], TRUE);
    $entryStorage = $this->container->get('entity_type.manager')->getStorage('agency_time_entry');
    $entryStorage->resetCache([$publicEntry['id']]);
    $approvedEntry = $entryStorage->load($publicEntry['id']);
    self::assertInstanceOf(TimeRecord::class, $approvedEntry);
    $statementPins = [['id' => $publicEntry['id'], 'revision' => (int) $approvedEntry->getRevisionId()]];
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->listApprovedPublicEntries($clientWork['id']), AccessDeniedHttpException::class);
    $environment->permissions[$environment->uid][] = 'publish';
    $this->config('field_guard.settings')->set('protected.agency_time_entry.agency_time_entry.note.view', 'administer users')->save();
    $publicRows = $commands->listApprovedPublicEntries($clientWork['id'], 0, 1);
    self::assertCount(1, $publicRows);
    self::assertSame($statementPins[0]['revision'], $publicRows[0]['revision']);
    self::assertSame('Completed work', $publicRows[0]['public_summary']);
    self::assertArrayNotHasKey('note', $publicRows[0]);
    self::assertSame(['task_label', 'public_summary'], array_keys($publicRows[0]['authored_hashes']));
    self::assertSame([], $commands->listApprovedPublicEntries($clientWork['id'], $publicRows[0]['id'], 1));
    self::assertSame($clientWork['id'], $commands->readEngagement($clientWork['id'], NULL, 'publish')['id']);
    $this->refuses(fn() => $commands->listApprovedPublicEntries($clientWork['id'], 0, 1, 'invoice'), AccessDeniedHttpException::class);
    $environment->permissions[$environment->uid][] = 'invoice';
    self::assertSame($publicRows, $commands->listApprovedPublicEntries($clientWork['id'], 0, 1, 'invoice'));
    self::assertSame($clientWork['id'], $commands->readEngagement($clientWork['id'], NULL, 'invoice')['id']);
    $this->config('field_guard.settings')->set('protected.agency_time_entry.agency_time_entry.public_summary.view', 'administer users')->save();
    $this->refuses(fn() => $commands->listApprovedPublicEntries($clientWork['id']), AccessDeniedHttpException::class);
    $this->config('field_guard.settings')->set('protected', [])->save();
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', [$statementPins[0], $statementPins[0]], 60, 'budget'), \InvalidArgumentException::class);
    $staleStatementPins = [['id' => $publicEntry['id'], 'revision' => $publicEntry['revision']]];
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $staleStatementPins, 60, 'budget'), ConflictHttpException::class);
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'statement_issued';
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    self::assertSame(0, (int) $db->select('agency_statement', 's')->countQuery()->execute()->fetchField());
    self::assertSame(0, (int) $db->select('agency_statement_revision', 's')->countQuery()->execute()->fetchField());
    $environment->mutateStatement = TRUE;
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), ConflictHttpException::class);
    $environment->mutateStatement = FALSE;
    self::assertSame(0, (int) $db->select('agency_statement', 's')->countQuery()->execute()->fetchField());
    $environment->requirePresentation = TRUE;
    $environment->failPresentation = TRUE;
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), TimeProviderEvidenceFailure::class);
    $environment->failPresentation = FALSE;
    self::assertSame(0, (int) $db->select('agency_statement', 's')->countQuery()->execute()->fetchField());
    self::assertSame(0, (int) $db->select('time_proof_presentation', 'p')->countQuery()->execute()->fetchField());
    $environment->mutatePresentationSource = TRUE;
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), ConflictHttpException::class);
    $environment->mutatePresentationSource = FALSE;
    self::assertSame(0, (int) $db->select('time_proof_presentation', 'p')->countQuery()->execute()->fetchField());
    $environment->mutateStatementMembership = TRUE;
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), ConflictHttpException::class);
    $environment->mutateStatementMembership = FALSE;
    self::assertSame(0, (int) $db->select('agency_time_statement_work', 'm')->countQuery()->execute()->fetchField());
    $statement = $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget');
    $captures = $environment->captures;
    self::assertSame($statement, $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'));
    self::assertSame($captures, $environment->captures);
    $presentation = $db->select('time_proof_presentation', 'p')->fields('p')->condition('uuid', $statement['uuid'])->execute()->fetchAssoc();
    $captured = json_decode($presentation['payload'], TRUE, 32, JSON_THROW_ON_ERROR);
    self::assertSame((int) $db->select('agency_statement', 's')->fields('s', ['created'])->condition('id', $statement['id'])->execute()->fetchField(), $captured[3]['document_created']);
    self::assertSame($clientWork['uuid'], $captured[3]['entries'][0]['engagement_uuid'] ?? NULL);
    self::assertSame($approvedEntry->language()->getId(), $captured[3]['entries'][0]['langcode']);
    self::assertSame(['public_summary'], array_keys($captured[3]['entries'][0]['fields']));
    self::assertStringNotContainsString('Private source prose', $presentation['payload']);
    $db->delete('time_proof_presentation')->condition('uuid', $statement['uuid'])->execute();
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), TimeProviderEvidenceFailure::class);
    self::assertSame($captures, $environment->captures);
    $db->insert('time_proof_presentation')->fields($presentation)->execute();
    $project = function (array $document) use ($db): array {
      self::assertTrue($db->inTransaction());
      return ['uuid' => $document['uuid']];
    };
    self::assertSame(['uuid' => $statement['uuid']], $commands->readStatement($statement['id'], $project));
    $snapshot = $commands->readStatement($statement['id']);
    self::assertSame($statement['id'], $commands->listStatements($clientWork['id'])[0]['id']);
    self::assertSame([], $commands->listStatements($clientWork['id'], $statement['id']));
    $members = $db->select('agency_time_statement_work', 'm')->fields('m')->execute()->fetchAll();
    $db->delete('agency_time_statement_work')->execute();
    $this->refuses(fn() => $commands->readStatement($statement['id']), ConflictHttpException::class);
    foreach ($members as $member) {
      $db->insert('agency_time_statement_work')->fields((array) $member)->execute();
    }
    // Exercise the populated upgrade on every supported core transaction API.
    $db->schema()->dropTable('agency_time_statement_work');
    agency_engagement_update_11011();
    self::assertSame([$statement['id']], array_column($commands->listStatements($clientWork['id']), 'id'));
    $oldOrganization = $db->select('agency_engagement', 'e')->fields('e', ['organization_uuid'])->condition('id', $clientWork['id'])->execute()->fetchField();
    // Revisionable field loads may use the current revision instead of base.
    // Keep the synthetic rebind consistent in both stores; old revisions stay.
    foreach (['agency_engagement', 'agency_engagement_revision'] as $table) {
      $db->update($table)->fields(['organization_uuid' => '99999999-9999-4999-8999-999999999999'])
        ->condition('id', $clientWork['id'])->condition('revision_id', $clientWork['revision'])->execute();
    }
    $workStorage = $this->container->get('entity_type.manager')->getStorage('agency_engagement');
    $workStorage->resetCache([$clientWork['id']]);
    $reboundWork = $workStorage->load($clientWork['id']);
    self::assertInstanceOf(TimeRecord::class, $reboundWork);
    self::assertSame('99999999-9999-4999-8999-999999999999', $reboundWork->get('organization_uuid')->value);
    $this->refuses(fn() => $commands->listStatements($clientWork['id']), AccessDeniedHttpException::class);
    foreach (['agency_engagement', 'agency_engagement_revision'] as $table) {
      $db->update($table)->fields(['organization_uuid' => $oldOrganization])
        ->condition('id', $clientWork['id'])->condition('revision_id', $clientWork['revision'])->execute();
    }
    self::assertSame(61, $snapshot['body']['used_seconds']);
    self::assertSame(-1, $snapshot['body']['remaining_seconds']);
    self::assertStringNotContainsString('Private source prose', json_encode($snapshot, JSON_THROW_ON_ERROR));
    self::assertArrayNotHasKey('currency', $snapshot['body']);
    $db->update('agency_engagement')->fields(['title' => 'Later title'])->condition('id', $clientWork['id'])->execute();
    self::assertSame($snapshot, $commands->readStatement($statement['id']));
    $db->update('agency_engagement')->fields(['title' => 'Client work'])->condition('id', $clientWork['id'])->execute();
    $environment->uid = (int) $people['contributor']->id();
    $environment->permissions[$environment->uid][] = 'publish';
    $this->refuses(fn() => $commands->issueStatement('self-statement-01', $statementPins), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->readStatement($statement['id']), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['reviewer']->id();
    $environment->permissions[$environment->uid] = ['participate', 'review'];
    $this->refuses(fn() => $commands->readStatement($statement['id']), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->issueStatement('statement-key-001', $statementPins, 60, 'budget'), AccessDeniedHttpException::class);
    // Revocation owns timer cleanup and retained capability history atomically.
    $environment->uid = (int) $people['contributor']->id();
    $openTimer = $commands->openTimer('revocation-timer-001', $offer['id']);
    $assignmentStorage = $this->container->get('entity_type.manager')->getStorage('agency_assignment');
    $assignmentStorage->resetCache([$offer['id']]);
    self::assertInstanceOf(RevisionableStorageInterface::class, $assignmentStorage);
    $acceptedAssignment = $assignmentStorage->load($offer['id']);
    self::assertInstanceOf(TimeRecord::class, $acceptedAssignment);
    $acceptedRevision = (int) $acceptedAssignment->getRevisionId();
    $beforeRevoke = [];
    foreach ([
      'agency_assignment', 'agency_assignment_revision',
      'agency_time_session', 'agency_time_session_revision',
      'agency_time_command', 'time_proof_evidence',
    ] as $table) {
      $beforeRevoke[$table] = $db->select($table, 'r')->fields('r')->execute()->fetchAll();
    }
    $this->refuses(fn() => $commands->revokeAssignment('revoke-offer-001', $offer['id'], $acceptedRevision), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['manager']->id();
    $this->refuses(fn() => $commands->revokeAssignment('revoke-offer-001', $offer['id'], $acceptedRevision + 999), ConflictHttpException::class);
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'assignment_revoked';
    $this->refuses(fn() => $commands->revokeAssignment('revoke-offer-001', $offer['id'], $acceptedRevision), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    foreach ($beforeRevoke as $table => $rows) {
      self::assertEquals($rows, $db->select($table, 'r')->fields('r')->execute()->fetchAll(), $table . ' must remain unchanged after revocation refusal');
    }
    $revoked = $commands->revokeAssignment('revoke-offer-001', $offer['id'], $acceptedRevision);
    self::assertSame($revoked, $commands->revokeAssignment('revoke-offer-001', $offer['id'], $acceptedRevision));
    $this->refuses(fn() => $commands->revokeAssignment('revoke-offer-001', $offer['id'], $revoked['revision']), ConflictHttpException::class);
    $assignmentStorage->resetCache([$offer['id']]);
    $currentAssignment = $assignmentStorage->load($offer['id']);
    $priorAssignment = $assignmentStorage->loadRevision($acceptedRevision);
    self::assertInstanceOf(TimeRecord::class, $currentAssignment);
    self::assertInstanceOf(TimeRecord::class, $priorAssignment);
    self::assertSame('revoked', $currentAssignment->get('status')->value);
    self::assertSame('accepted', $priorAssignment->get('status')->value);
    $timerStorage = $this->container->get('entity_type.manager')->getStorage('agency_time_session');
    $timerStorage->resetCache([$openTimer['id']]);
    self::assertInstanceOf(RevisionableStorageInterface::class, $timerStorage);
    $currentTimer = $timerStorage->load($openTimer['id']);
    $priorTimer = $timerStorage->loadRevision($openTimer['revision']);
    self::assertInstanceOf(TimeRecord::class, $currentTimer);
    self::assertInstanceOf(TimeRecord::class, $priorTimer);
    self::assertSame('stopped', $currentTimer->get('status')->value);
    self::assertSame('revoked', $currentTimer->get('stop_reason')->value);
    self::assertSame('open', $priorTimer->get('status')->value);
    self::assertTrue($currentTimer->get('entry_uuid')->isEmpty());
    $environment->permissions[$environment->uid] = ['record'];
    $this->refuses(fn() => $commands->revokeAssignment('revoke-offer-001', $offer['id'], $acceptedRevision), AccessDeniedHttpException::class);
    $environment->permissions[$environment->uid] = ['coordinate', 'record'];
    $assignmentStorage->resetCache([$reviewOffer['id']]);
    $reviewAssignment = $assignmentStorage->load($reviewOffer['id']);
    self::assertInstanceOf(TimeRecord::class, $reviewAssignment);
    $reviewRevision = (int) $reviewAssignment->getRevisionId();
    $commands->revokeAssignment('revoke-review-001', $reviewOffer['id'], $reviewRevision);
    $environment->uid = (int) $people['reviewer']->id();
    $this->refuses(fn() => $commands->reviewSubmissions('bulk-review-001', $bulkPins, TRUE), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->readSubmission($submission['id'], $submission['revision'], TRUE), AccessDeniedHttpException::class);
    self::assertNotContains($submission['id'], array_column($commands->listSubmissions(NULL, TRUE), 'id'));
    $environment->uid = (int) $people['manager']->id();
    $withdrawnOffer = $commands->offerAssignment('withdraw-offer-01', $work['id'], $people['other']->uuid(), 'contributor');
    $commands->revokeAssignment('withdraw-offer-02', $withdrawnOffer['id'], $withdrawnOffer['revision']);
    $environment->uid = (int) $people['other']->id();
    $this->refuses(fn() => $commands->acceptAssignment('withdraw-accept1', $withdrawnOffer['id'], $withdrawnOffer['revision']), ConflictHttpException::class);
    $environment->uid = (int) $people['contributor']->id();
    self::assertGreaterThan(0, $commands->openTimer('other-work-timer1', $secondOffer['id'])['id']);
    $this->refuses(fn() => $commands->readEntry($entry['id']), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->createEntry('entry-key-0001', $offer['id'], $input), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['contributor']->id();
    $people['contributor']->block()->save();
    $this->refuses(fn() => $commands->createEntry('entry-key-0001', $offer['id'], $input), AccessDeniedHttpException::class);
    $evidence = $db->select('time_proof_evidence', 'e')->fields('e', ['metadata'])->execute()->fetchCol();
    self::assertCount(53, $evidence);
    self::assertStringNotContainsString('Private source prose', implode('', $evidence));
    self::assertStringNotContainsString('seconds', implode('', $evidence));
    self::assertNotEmpty($this->container->get('agency.recovery_uninstall_validator')->validate('agency_engagement'));

    $environment->uid = (int) $people['manager']->id();
    $commercial = $commands->createEngagement('commercial-work-01', 'Commercial work');
    $terms = $commands->configureEngagement('commercial-terms-01', $commercial['id'], $commercial['revision'], 'hourly', 'open', TRUE);
    self::assertSame($terms, $commands->configureEngagement('commercial-terms-01', $commercial['id'], $commercial['revision'], 'hourly', 'open', TRUE));
    $this->refuses(fn() => $commands->configureEngagement('commercial-terms-02', $commercial['id'], $commercial['revision'], 'hourly', 'open', TRUE), ConflictHttpException::class);
    $commercialOffer = $commands->offerAssignment('commercial-offer-01', $commercial['id'], $people['other']->uuid(), 'contributor');
    $environment->uid = (int) $people['other']->id();
    $commands->acceptAssignment('commercial-accept-01', $commercialOffer['id'], $commercialOffer['revision']);
    $this->refuses(fn() => $commands->configureEngagement('commercial-terms-03', $commercial['id'], $terms['revision'], 'internal', 'open', FALSE), AccessDeniedHttpException::class);
    $billable = $commands->createEntry('commercial-entry-01', $commercialOffer['id'], $input);
    self::assertTrue($commands->readEntry($billable['id'])['billable']);
    $override = $commands->createEntry('commercial-override-01', $commercialOffer['id'], $input + ['billable' => FALSE]);
    self::assertFalse($commands->readEntry($override['id'])['billable']);
    $open = $commands->openTimer('commercial-timer-01', $commercialOffer['id']);
    $environment->uid = (int) $people['manager']->id();
    $commands->configureEngagement('commercial-close-01', $commercial['id'], $terms['revision'], 'hourly', 'closed-to-new-time', TRUE);
    $environment->uid = (int) $people['other']->id();
    $now += 60;
    $closed = $commands->closeTimer('commercial-timer-close-01', $open['id'], $open['revision']);
    self::assertTrue($commands->readEntry($closed['entry']['id'])['billable']);
    self::assertSame($billable, $commands->createEntry('commercial-entry-01', $commercialOffer['id'], $input));
    $this->refuses(fn() => $commands->openTimer('commercial-timer-02', $commercialOffer['id']), ConflictHttpException::class);
    $this->refuses(fn() => $commands->createEntry('commercial-entry-02', $commercialOffer['id'], $input), ConflictHttpException::class);
    $updated = $commands->correctEntry('commercial-correction-01', $billable['id'], $billable['revision'], array_replace($input, ['seconds' => 88]));
    self::assertGreaterThan($billable['revision'], $updated['revision']);
    self::assertTrue($commands->readEntry($updated['id'])['billable']);

    // Draft transformations must preserve history and compensate atomically.
    $environment->uid = (int) $people['manager']->id();
    $draftWork = $commands->createEngagement('draft-work-0001', 'Draft work');
    $draftOffer = $commands->offerAssignment('draft-offer-001', $draftWork['id'], $people['other']->uuid(), 'contributor');
    $environment->uid = (int) $people['other']->id();
    $commands->acceptAssignment('draft-accept-01', $draftOffer['id'], $draftOffer['revision']);
    $draft = $commands->createEntry('draft-entry-001', $draftOffer['id'], $input);
    $copy = $commands->copyEntry('draft-copy-0001', $draft['id'], $draft['revision'], $input);
    self::assertSame($copy, $commands->copyEntry('draft-copy-0001', $draft['id'], $draft['revision'], $input));
    self::assertCount(2, $copy['entries']);
    self::assertSame(3727, $commands->readEntry($copy['entries'][1]['id'])['seconds']);
    $this->refuses(fn() => $commands->copyEntry('draft-copy-0001', $draft['id'], $draft['revision'], array_replace($input, ['seconds' => 10])), ConflictHttpException::class);
    $undo = $commands->undoEdit('draft-undo-0001', $copy['id'], $copy['revision'], $copy['entries']);
    self::assertSame($undo, $commands->undoEdit('draft-undo-0001', $copy['id'], $copy['revision'], $copy['entries']));
    self::assertFalse($commands->readEdit($copy['id'])['can_undo']);
    $this->refuses(fn() => $commands->correctEntry('void-correct-01', $copy['entries'][1]['id'], $undo['entries'][1]['revision'], $input), ConflictHttpException::class);
    $split = $commands->splitEntry('draft-split-001', $draft['id'], $draft['revision'], ['seconds' => 1200]);
    self::assertSame(3727, array_sum(array_map(fn(array $version): int => $commands->readEntry($version['id'])['seconds'], $split['entries'])));
    self::assertSame(3727, $commands->readEntry($draft['id'], $draft['revision'])['seconds']);
    $this->refuses(fn() => $commands->splitEntry('draft-stale-001', $draft['id'], $draft['revision'], ['seconds' => 1]), ConflictHttpException::class);
    $moved = $commands->moveEntry('draft-move-0001', $draft['id'], $split['entries'][0]['revision'], ['date' => '2026-10-01']);
    $this->refuses(fn() => $commands->undoEdit('draft-undo-stale', $split['id'], $split['revision'], $split['entries']), ConflictHttpException::class);
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'edit_undone';
    $beforeUndo = [];
    foreach ([
      'agency_time_entry', 'agency_time_entry_revision', 'agency_time_edit',
      'agency_time_edit_revision', 'agency_time_command', 'time_proof_evidence',
    ] as $table) {
      $beforeUndo[$table] = $db->select($table, 'r')->fields('r')->execute()->fetchAll();
    }
    $this->refuses(fn() => $commands->undoEdit('draft-undo-move1', $moved['id'], $moved['revision'], $moved['entries']), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->failOperation = '';
    foreach ($beforeUndo as $table => $rows) {
      self::assertEquals($rows, $db->select($table, 'r')->fields('r')->execute()->fetchAll(), $table . ' survives failed compensation unchanged');
    }
    $environment->uid = (int) $people['foreign']->id();
    $this->refuses(fn() => $commands->readEdit($moved['id']), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->undoEdit('foreign-undo-01', $moved['id'], $moved['revision'], $moved['entries']), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['other']->id();
    $restored = $commands->undoEdit('draft-undo-move1', $moved['id'], $moved['revision'], $moved['entries']);
    self::assertGreaterThan($moved['entries'][0]['revision'], $restored['entries'][0]['revision']);
    $intervalInput = [
      'mode' => 'interval',
      'date' => '2026-10-02',
      'timezone' => 'UTC',
      'start' => '2026-10-02T10:00:00Z',
      'end' => '2026-10-02T11:00:00Z',
    ];
    $interval = $commands->createEntry('interval-entry-01', $draftOffer['id'], $intervalInput);
    $this->refuses(fn() => $commands->splitEntry('interval-invalid1', $interval['id'], $interval['revision'], ['at' => '2026-10-02T12:00:00Z']), \InvalidArgumentException::class);
    $parts = $commands->splitEntry('interval-split-01', $interval['id'], $interval['revision'], ['at' => '2026-10-02T10:17:00Z']);
    self::assertSame([1020, 2580], array_map(fn(array $version): int => $commands->readEntry($version['id'])['seconds'], $parts['entries']));
    $this->refuses(fn() => $commands->moveEntry('interval-move-01', $interval['id'], $parts['entries'][0]['revision'], ['date' => '2026-10-03']), \InvalidArgumentException::class);
    $this->refuses(fn() => $commands->moveEntry('interval-move-02', $interval['id'], $parts['entries'][0]['revision'], [
      'date' => '2026-10-03',
      'start' => '2026-10-03T10:00:00Z',
      'end' => '2026-10-03T11:00:00Z',
    ]), \InvalidArgumentException::class);
    $commands->submitTime('interval-submit01', $draftOffer['id'], strtotime('2026-10-01T00:00:00Z'), strtotime('2026-10-08T00:00:00Z'), [$parts['entries'][0]]);
    $this->refuses(fn() => $commands->undoEdit('submitted-undo1', $parts['id'], $parts['revision'], $parts['entries']), ConflictHttpException::class);
    $environment->uid = (int) $people['manager']->id();
    $timerWork = $commands->createEngagement('switch-work-001', 'Destination work');
    $timerOffer = $commands->offerAssignment('switch-offer-01', $timerWork['id'], $people['other']->uuid(), 'contributor');
    $environment->uid = (int) $people['other']->id();
    $commands->acceptAssignment('switch-accept01', $timerOffer['id'], $timerOffer['revision']);
    $sourceTimer = $commands->openTimer('switch-source01', $draftOffer['id'], 'America/New_York');
    $now += 61;
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'timer_opened';
    $this->refuses(fn() => $commands->switchTimer('switch-key-0001', $sourceTimer['id'], $sourceTimer['revision'], $timerOffer['id'], 'America/New_York'), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->failOperation = '';
    self::assertSame($sourceTimer['revision'], $commands->readOwnTimer()['revision']);
    $switched = $commands->switchTimer('switch-key-0001', $sourceTimer['id'], $sourceTimer['revision'], $timerOffer['id'], 'America/New_York');
    self::assertSame($switched, $commands->switchTimer('switch-key-0001', $sourceTimer['id'], $sourceTimer['revision'], $timerOffer['id'], 'America/New_York'));
    self::assertSame('stopped', $commands->readOwnTimer($sourceTimer['id'])['status']);
    self::assertSame($commands->readOwnTimer($sourceTimer['id'])['ended_at'], $commands->readOwnTimer()['started_at']);
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'timer_closed';
    $entryCount = (int) $db->select('agency_time_entry', 'e')->countQuery()->execute()->fetchField();
    $this->refuses(fn() => $commands->recoverTimerDraft('recover-key-001', $sourceTimer['id'], $switched['stopped']['revision']), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->failOperation = '';
    self::assertSame($entryCount, (int) $db->select('agency_time_entry', 'e')->countQuery()->execute()->fetchField());
    self::assertSame('stopped', $commands->readOwnTimer($sourceTimer['id'])['status']);
    $recovered = $commands->recoverTimerDraft('recover-key-001', $sourceTimer['id'], $switched['stopped']['revision']);
    self::assertSame($recovered, $commands->recoverTimerDraft('recover-key-001', $sourceTimer['id'], $switched['stopped']['revision']));
    self::assertSame(61, $commands->readEntry($recovered['entry']['id'])['seconds']);
    self::assertSame('America/New_York', $commands->readEntry($recovered['entry']['id'])['timezone']);
    self::assertSame($recovered, $commands->recoverTimerDraft('recover-key-002', $sourceTimer['id'], $recovered['session']['revision']));
    $now += 17;
    $stopped = $commands->stopTimer('stop-key-00001', $switched['started']['id'], $switched['started']['revision']);
    self::assertSame('stopped', $commands->readOwnTimer($stopped['id'])['status']);
    self::assertNull($commands->readOwnTimer());
    $anomaly = $commands->openTimer('anomaly-start01', $timerOffer['id']);
    $now--;
    $anomalyStop = $commands->stopTimer('anomaly-stop001', $anomaly['id'], $anomaly['revision']);
    self::assertSame('non_positive_interval', $commands->readOwnTimer($anomaly['id'])['anomaly']);
    $this->refuses(fn() => $commands->recoverTimerDraft('anomaly-recover', $anomaly['id'], $anomalyStop['revision']), \InvalidArgumentException::class);
    $now += 2;
    $revokedTimer = $commands->openTimer('revoke-timer001', $timerOffer['id']);
    $now += 30;
    $environment->uid = (int) $people['manager']->id();
    $timerAssignment = $commands->readAssignment($timerOffer['id']);
    $commands->revokeAssignment('revoke-timer002', $timerOffer['id'], $timerAssignment['revision']);
    $environment->uid = (int) $people['other']->id();
    $retainedTimer = $commands->readOwnTimer($revokedTimer['id']);
    self::assertSame('stopped', $retainedTimer['status']);
    self::assertSame('revoked', $retainedTimer['stop_reason']);
    self::assertSame(30, $retainedTimer['ended_at'] - $retainedTimer['started_at']);
    $this->refuses(fn() => $commands->recoverTimerDraft('revoked-recover', $retainedTimer['id'], $retainedTimer['revision']), AccessDeniedHttpException::class);
    self::assertSame([], $commands->listOwnAssignmentOffers());
    $environment->uid = (int) $people['manager']->id();
    $withdrawn = $commands->readAssignment($timerOffer['id']);
    $this->refuses(fn() => $commands->reofferAssignment('reoffer-stale01', $withdrawn['id'], $timerAssignment['revision']), ConflictHttpException::class);
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'assignment_reoffered';
    $this->refuses(fn() => $commands->reofferAssignment('reoffer-key-001', $withdrawn['id'], $withdrawn['revision']), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->failOperation = '';
    self::assertSame($withdrawn, $commands->readAssignment($withdrawn['id']));
    $renewed = $commands->reofferAssignment('reoffer-key-001', $withdrawn['id'], $withdrawn['revision']);
    self::assertSame($renewed, $commands->reofferAssignment('reoffer-key-001', $withdrawn['id'], $withdrawn['revision']));
    self::assertSame($withdrawn['uuid'], $renewed['uuid']);
    $environment->uid = (int) $people['foreign']->id();
    self::assertSame([], $commands->listOwnAssignmentOffers());
    $this->refuses(fn() => $commands->acceptAssignment('reoffer-foreign', $renewed['id'], $renewed['revision']), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['other']->id();
    $offers = $commands->listOwnAssignmentOffers(0, 1, 'contributor');
    self::assertCount(1, $offers);
    self::assertSame($renewed['id'], $offers[0]['id']);
    self::assertSame('Destination work', $offers[0]['engagement']['title']);
    self::assertSame([], $commands->listOwnAssignmentOffers($renewed['id']));
    $this->refuses(fn() => $commands->recoverTimerDraft('revoked-recover', $retainedTimer['id'], $retainedTimer['revision']), AccessDeniedHttpException::class);
    $commands->acceptAssignment('reoffer-accept1', $renewed['id'], $renewed['revision']);
    self::assertSame([], $commands->listOwnAssignmentOffers());
    $renewedDraft = $commands->recoverTimerDraft('revoked-recover', $retainedTimer['id'], $retainedTimer['revision']);
    self::assertSame(30, $commands->readEntry($renewedDraft['entry']['id'])['seconds']);
    self::assertSame('stopped', $commands->readOwnTimer($retainedTimer['id'], $retainedTimer['revision'])['status']);
    self::assertSame('closed', $commands->readOwnTimer($retainedTimer['id'])['status']);
    $this->refuses(fn() => $commands->readOwnTimer(NULL, $retainedTimer['revision']), \InvalidArgumentException::class);
    $this->refuses(fn() => $commands->readOwnTimer($retainedTimer['id'], $sourceTimer['revision']), AccessDeniedHttpException::class);
    // A civil week follows recorded dates, including DST and mixed zones.
    $environment->uid = (int) $people['manager']->id();
    $weekWork = $commands->createEngagement('civil-work-0001', 'Civil work');
    $weekOffer = $commands->offerAssignment('civil-offer-001', $weekWork['id'], $people['other']->uuid(), 'contributor');
    $weekReviewer = $commands->offerAssignment('civil-review-01', $weekWork['id'], $people['reviewer']->uuid(), 'reviewer');
    $environment->uid = (int) $people['reviewer']->id();
    $commands->acceptAssignment('civil-review-02', $weekReviewer['id'], $weekReviewer['revision']);
    $environment->uid = (int) $people['other']->id();
    $commands->acceptAssignment('civil-accept-01', $weekOffer['id'], $weekOffer['revision']);
    $civilEntry = $commands->createEntry('civil-entry-001', $weekOffer['id'], [
      'mode' => 'interval',
      'date' => '2026-11-01',
      'timezone' => 'America/Los_Angeles',
      'start' => '2026-11-02T06:00:00Z',
      'end' => '2026-11-02T07:00:00Z',
    ]);
    $civilPins = [['id' => $civilEntry['id'], 'revision' => $civilEntry['revision']]];
    $this->refuses(fn() => $commands->submitWeek('civil-bad-monday', $weekOffer['id'], '2026-10-27', $civilPins), \InvalidArgumentException::class);
    $this->refuses(fn() => $commands->submitWeek('civil-wrong-week', $weekOffer['id'], '2026-11-02', $civilPins), ConflictHttpException::class);
    $civil = $commands->submitWeek('civil-submit-01', $weekOffer['id'], '2026-10-26', $civilPins);
    self::assertSame($civil, $commands->submitWeek('civil-submit-01', $weekOffer['id'], '2026-10-26', $civilPins));
    self::assertSame('civil_week', $commands->readSubmission($civil['id'])['period_basis']);
    $environment->uid = (int) $people['reviewer']->id();
    $this->refuses(fn() => $commands->returnSubmission('civil-return-01', $civil['id'], $civil['revision'], ''), \InvalidArgumentException::class);
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'week_returned';
    $this->refuses(fn() => $commands->returnSubmission('civil-return-01', $civil['id'], $civil['revision'], 'Clarify private work'), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->failOperation = '';
    self::assertSame('submitted', $commands->readSubmission($civil['id'], NULL, TRUE)['status']);
    $returned = $commands->returnSubmission('civil-return-01', $civil['id'], $civil['revision'], 'Clarify private work');
    self::assertSame($returned, $commands->returnSubmission('civil-return-01', $civil['id'], $civil['revision'], 'Clarify private work'));
    $this->refuses(fn() => $commands->reviewSubmission('civil-bad-approve', $civil['id'], $returned['revision'], TRUE), ConflictHttpException::class);
    $environment->uid = (int) $people['other']->id();
    $released = $commands->readEntry($civilEntry['id']);
    self::assertSame('drafted', $released['status']);
    $corrected = $commands->correctEntry('civil-correct01', $released['id'], $released['revision'], array_replace($input, ['date' => '2026-10-27']));
    $newMember = $commands->createEntry('civil-new-member', $weekOffer['id'], array_replace($input, [
      'date' => '2026-10-26',
      'timezone' => 'Asia/Tokyo',
    ]));
    $resubmitPins = [
      ['id' => $corrected['id'], 'revision' => $corrected['revision']],
      ['id' => $newMember['id'], 'revision' => $newMember['revision']],
    ];
    $this->refuses(fn() => $commands->resubmitWeek('civil-stale-retry', $civil['id'], $civil['revision'], $resubmitPins), ConflictHttpException::class);
    $resubmitted = $commands->resubmitWeek('civil-resubmit1', $civil['id'], $returned['revision'], $resubmitPins);
    self::assertCount(2, $commands->readSubmission($civil['id'])['entry_revisions']);
    self::assertCount(1, $commands->readSubmission($civil['id'], $returned['revision'])['entry_revisions']);
    self::assertSame($civil['uuid'], $resubmitted['uuid']);
    self::assertSame('Clarify private work', $commands->readSubmission($civil['id'], $returned['revision'])['return_reason']);
    self::assertSame($civilEntry['id'], $commands->readSubmission($civil['id'], $returned['revision'])['entries'][0]['id']);
    self::assertSame('2026-11-01', $commands->readSubmission($civil['id'], $returned['revision'])['entries'][0]['entry_date']);

    self::assertNull($commands->readSubmission($civil['id'])['return_reason']);
    $environment->uid = (int) $people['reviewer']->id();
    $commands->reviewSubmission('civil-approve01', $civil['id'], $resubmitted['revision'], TRUE);
    $environment->uid = (int) $people['other']->id();
    self::assertSame($commands->readSubmission($civil['id']), $commands->readSubmission($civil['id'], NULL, NULL));
    $environment->uid = (int) $people['reviewer']->id();
    self::assertSame($commands->readSubmission($civil['id'], NULL, TRUE), $commands->readSubmission($civil['id'], NULL, NULL));
    $environment->permissions[$environment->uid] = ['participate'];
    $this->refuses(fn() => $commands->readSubmission($civil['id'], NULL, NULL), AccessDeniedHttpException::class);
    $environment->permissions[$environment->uid] = ['participate', 'review'];
    $environment->uid = (int) $people['other']->id();
    $source = $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static fn(array $source): array => $source);
    self::assertSame($corrected['uuid'], $source['uuid']);
    self::assertSame(['note', 'public_summary', 'task_label'], array_keys($source['fields']));
    $this->config('field_guard.settings')->set('protected.agency_time_entry.agency_time_entry.note', ['edit' => 'administer users'])->save();
    $narrowed = $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static fn(array $source): array => $source);
    self::assertArrayNotHasKey('note', $narrowed['fields']);
    $beforeGuardedWrite = (int) $db->select('agency_time_entry', 'e')->countQuery()->execute()->fetchField();
    $this->refuses(fn() => $commands->createEntry('guarded-note-write', $weekOffer['id'], $input), AccessDeniedHttpException::class);
    self::assertSame($beforeGuardedWrite, (int) $db->select('agency_time_entry', 'e')->countQuery()->execute()->fetchField());
    $this->config('field_guard.settings')->set('protected.agency_time_entry.agency_time_entry.note.view', 'administer users')->save();
    $this->refuses(fn() => $commands->readEntry($corrected['id']), AccessDeniedHttpException::class);
    self::assertSame($corrected, $commands->correctEntry('civil-correct01', $released['id'], $released['revision'], array_replace($input, ['date' => '2026-10-27'])));
    self::assertSame(['id', 'uuid', 'revision'], array_keys($corrected));
    $this->config('field_guard.settings')->set('protected.agency_time_entry.agency_time_entry.uuid.view', 'administer users')->save();
    $this->refuses(fn() => $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static fn(array $source): array => $source), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->correctEntry('civil-correct01', $released['id'], $released['revision'], array_replace($input, ['date' => '2026-10-27'])), AccessDeniedHttpException::class);
    $this->refuses(fn() => $commands->recoverTimerDraft('revoked-recover', $retainedTimer['id'], $retainedTimer['revision']), AccessDeniedHttpException::class);
    $this->config('field_guard.settings')->clear('protected.agency_time_entry.agency_time_entry.note')->save();
    $receiptCount = (int) $db->select('agency_time_command', 'c')->countQuery()->execute()->fetchField();
    $evidenceCount = (int) $db->select('time_proof_evidence', 'e')->countQuery()->execute()->fetchField();
    $this->refuses(fn() => $commands->createEntry('guarded-identity-write', $weekOffer['id'], $input), AccessDeniedHttpException::class);
    self::assertSame($receiptCount, (int) $db->select('agency_time_command', 'c')->countQuery()->execute()->fetchField());
    self::assertSame($evidenceCount, (int) $db->select('time_proof_evidence', 'e')->countQuery()->execute()->fetchField());
    self::assertSame($beforeGuardedWrite, (int) $db->select('agency_time_entry', 'e')->countQuery()->execute()->fetchField());
    $this->config('field_guard.settings')->set('protected', [])->save();
    $beforeProse = (int) $db->select('time_proof_evidence', 'e')->countQuery()->execute()->fetchField();
    $this->refuses(fn() => $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static function (array $source, Connection $connection): void {
      $connection->insert('time_proof_evidence')->fields(['operation' => 'prose_append', 'metadata' => '{}'])->execute();
      throw new TimeProviderEvidenceFailure();
    }), TimeProviderEvidenceFailure::class);
    self::assertSame($beforeProse, (int) $db->select('time_proof_evidence', 'e')->countQuery()->execute()->fetchField());
    $this->refuses(fn() => $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static function (array $source, Connection $connection): void {
      $connection->insert('time_proof_evidence')->fields(['operation' => 'prose_append', 'metadata' => '{}'])->execute();
      $connection->update('agency_time_entry')->fields(['note' => 'Unauthorized mutation'])->condition('id', $source['id'])->execute();
    }), ConflictHttpException::class);
    self::assertSame($beforeProse, (int) $db->select('time_proof_evidence', 'e')->countQuery()->execute()->fetchField());
    self::assertSame($source, $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static fn(array $source): array => $source));
    $savedPermissions = $environment->permissions[$environment->uid];
    $this->refuses(fn() => $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static function (array $source, Connection $connection) use ($environment): void {
      $connection->insert('time_proof_evidence')->fields(['operation' => 'prose_append', 'metadata' => '{}'])->execute();
      $environment->permissions[$environment->uid] = [];
    }), AccessDeniedHttpException::class);
    $environment->permissions[$environment->uid] = $savedPermissions;
    self::assertSame($beforeProse, (int) $db->select('time_proof_evidence', 'e')->countQuery()->execute()->fetchField());
    self::assertSame($timerWork['id'], $commands->readOwnTimer($retainedTimer['id'])['engagement']);
    self::assertSame($renewedDraft['entry']['id'], $commands->readOwnTimer($retainedTimer['id'])['entry']);
    self::assertNull($commands->readOwnTimer($retainedTimer['id'], $retainedTimer['revision'])['entry']);
    $environment->uid = (int) $people['foreign']->id();
    $this->refuses(fn() => $commands->withAuthoredSource('agency_time_entry', $corrected['id'], static fn(array $source): array => $source), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['other']->id();
    $approvedEntry = $commands->readEntry($corrected['id']);
    $amendment = $commands->proposeAmendment('amend-propose01', $approvedEntry['id'], $approvedEntry['revision'], array_replace($input, ['seconds' => 888]), 'Correct recorded duration');
    self::assertSame('accepted', $commands->readEntry($approvedEntry['id'])['status']);
    $this->config('field_guard.settings')->set('protected.agency_time_amendment.agency_time_amendment.reason.view', 'administer users')->save();
    $this->refuses(fn() => $commands->readAmendment($amendment['id']), AccessDeniedHttpException::class);
    $this->config('field_guard.settings')->set('protected', [])->save();
    self::assertSame($approvedEntry['revision'], $commands->readEntry($approvedEntry['id'])['revision']);
    $this->refuses(fn() => $commands->proposeAmendment('amend-duplicate', $approvedEntry['id'], $approvedEntry['revision'], $input, 'Another correction'), ConflictHttpException::class);
    $environment->uid = (int) $people['reviewer']->id();
    $environment->failEvidence = TRUE;
    self::assertSame([$amendment], $commands->listPendingAmendments($weekWork['id']));
    self::assertSame([], $commands->listPendingAmendments($weekWork['id'], $amendment['id']));
    $this->config('field_guard.settings')->set('protected.agency_time_amendment.agency_time_amendment.uuid.view', 'administer users')->save();
    $this->refuses(fn() => $commands->listPendingAmendments($weekWork['id']), AccessDeniedHttpException::class);
    $this->config('field_guard.settings')->set('protected', [])->save();
    $environment->uid = (int) $people['foreign']->id();
    $this->refuses(fn() => $commands->listPendingAmendments($weekWork['id']), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['reviewer']->id();
    $environment->failOperation = 'amendment_approved';
    $this->refuses(fn() => $commands->reviewAmendment('amend-review01', $amendment['id'], $amendment['revision'], TRUE), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->failOperation = '';
    self::assertSame('pending', $commands->readAmendment($amendment['id'])['status']);
    // Unchanged note text does not need an unrelated edit grant.
    $this->config('field_guard.settings')->set('protected.agency_time_entry.agency_time_entry.note.edit', 'administer users')->save();
    $approvedAmendment = $commands->reviewAmendment('amend-review01', $amendment['id'], $amendment['revision'], TRUE);
    self::assertSame([], $commands->listPendingAmendments($weekWork['id']));
    self::assertSame($approvedAmendment, $commands->reviewAmendment('amend-review01', $amendment['id'], $amendment['revision'], TRUE));
    $this->config('field_guard.settings')->set('protected', [])->save();
    self::assertSame($approvedEntry['revision'], $commands->readAmendment($amendment['id'])['before']['revision']);
    $environment->uid = (int) $people['other']->id();
    self::assertSame(888, $commands->readEntry($approvedEntry['id'])['seconds']);
    self::assertSame($approvedEntry['seconds'], $commands->readEntry($approvedEntry['id'], $approvedEntry['revision'])['seconds']);
    self::assertSame('accepted', $commands->readEntry($approvedEntry['id'])['status']);
    $nextEntry = $commands->readEntry($approvedEntry['id']);
    $returnedProposal = $commands->proposeAmendment('amend-return01', $nextEntry['id'], $nextEntry['revision'], $input, 'Review another correction');
    $environment->permissions[$environment->uid][] = 'review';
    $this->refuses(fn() => $commands->reviewAmendment('amend-self-001', $returnedProposal['id'], $returnedProposal['revision'], TRUE), AccessDeniedHttpException::class);
    $environment->permissions[$environment->uid] = ['participate', 'record'];
    $environment->uid = (int) $people['reviewer']->id();
    $this->refuses(fn() => $commands->reviewAmendment('amend-return02', $returnedProposal['id'], $returnedProposal['revision'], FALSE), \InvalidArgumentException::class);
    $commands->reviewAmendment('amend-return02', $returnedProposal['id'], $returnedProposal['revision'], FALSE, 'Please retain the approved duration');
    self::assertSame('returned', $commands->readAmendment($returnedProposal['id'])['status']);
    self::assertSame('Please retain the approved duration', $commands->readAmendment($returnedProposal['id'])['review_reason']);
    $environment->uid = (int) $people['other']->id();
    self::assertSame($nextEntry, $commands->readEntry($approvedEntry['id']));
    // A retained grant needs explicit custody; it does not imply consent.
    $retainedAssignment = $commands->readAssignment($weekOffer['id'], NULL, 'contributor');
    $provenance = [
      'source_type' => 'retained_assignment',
      'source_uuid' => $retainedAssignment['uuid'],
      'source_revision' => 3,
      'crosswalk_digest' => str_repeat('a', 64),
    ];
    foreach (['agency_assignment', 'agency_assignment_revision'] as $table) {
      $db->update($table)->fields([
        'status' => 'retained_active',
        'authority_provenance' => json_encode($provenance, JSON_THROW_ON_ERROR),
      ])->condition('revision_id', $retainedAssignment['revision'])->execute();
    }
    $this->refuses(fn() => $commands->readEntry($approvedEntry['id']), AccessDeniedHttpException::class);
    $environment->retainedAuthority[$retainedAssignment['uuid']] = [
      [
        'id' => $retainedAssignment['id'],
        'uuid' => $retainedAssignment['uuid'],
        'revision' => $retainedAssignment['revision'],
        'tenant' => $environment->identities[$environment->uid]->tenant,
        'person' => $retainedAssignment['person_uuid'],
        'engagement_uuid' => $retainedAssignment['engagement_uuid'],
        'capability' => 'contributor',
      ],
      $provenance,
    ];
    self::assertSame($nextEntry, $commands->readEntry($approvedEntry['id']));
    $admission = $environment->retainedAuthority;
    $environment->dropRetainedProof = TRUE;
    $beforeRetainedWrite = (int) $db->select('agency_time_entry', 'e')->countQuery()->execute()->fetchField();
    $this->refuses(fn() => $commands->createEntry('retained-drift01', $weekOffer['id'], $input), AccessDeniedHttpException::class);
    self::assertSame($beforeRetainedWrite, (int) $db->select('agency_time_entry', 'e')->countQuery()->execute()->fetchField());
    $environment->dropRetainedProof = FALSE;
    $environment->retainedAuthority = $admission;
    $retainedEntry = $commands->createEntry('retained-drift01', $weekOffer['id'], $input);
    self::assertSame($input['seconds'], $commands->readEntry($retainedEntry['id'])['seconds']);
    self::assertSame('retained_active', $commands->readAssignment($weekOffer['id'], NULL, 'contributor')['status']);
    $acceptedRetained = $commands->acceptAssignment('retained-accept1', $weekOffer['id'], $retainedAssignment['revision']);
    self::assertNotSame($retainedAssignment['revision'], $acceptedRetained['revision']);
    self::assertSame('accepted', $commands->readAssignment($weekOffer['id'], NULL, 'contributor')['status']);
    self::assertSame('retained_active', $commands->readAssignment($weekOffer['id'], $retainedAssignment['revision'], 'contributor')['status']);
    // Original revisions need specific custody rather than fabricated events.
    $retainedSubmission = $commands->readSubmission($civil['id']);
    $sourceMember = $retainedSubmission['entries'][0];
    $db->update('agency_time_entry_revision')->fields(['status' => 'retained_source'])
      ->condition('revision_id', $sourceMember['revision'])->execute();
    $this->refuses(fn() => $commands->readSubmission($civil['id']), AccessDeniedHttpException::class);
    $descriptor = static fn(array $record): array => [
      'id' => $record['id'],
      'uuid' => $record['uuid'],
      'revision' => $record['revision'],
      'tenant' => $environment->identities[$environment->uid]->tenant,
      'person' => $record['person_uuid'],
      'assignment_uuid' => $record['assignment_uuid'],
    ];
    $environment->retainedHistory['submission'] = [$descriptor($retainedSubmission), $descriptor($sourceMember)];
    self::assertSame('retained_source', $commands->readSubmission($civil['id'])['entries'][0]['status']);
    $retainedAmendment = $commands->readAmendment($amendment['id']);
    $sourceBefore = $retainedAmendment['before'];
    $db->update('agency_time_entry_revision')->fields(['status' => 'retained_source'])
      ->condition('revision_id', $sourceBefore['revision'])->execute();
    $this->refuses(fn() => $commands->readAmendment($amendment['id']), AccessDeniedHttpException::class);
    $environment->retainedHistory['amendment'] = [
      $descriptor($retainedAmendment + [
        'person_uuid' => $sourceBefore['person_uuid'],
        'assignment_uuid' => $sourceBefore['assignment_uuid'],
      ]),
      $descriptor($sourceBefore),
    ];
    self::assertSame('retained_source', $commands->readAmendment($amendment['id'])['before']['status']);
    $environment->uid = (int) $people['manager']->id();
    $retainedReviewer = $commands->readAssignment($weekReviewer['id']);
    $reviewProvenance = array_replace($provenance, ['source_uuid' => $retainedReviewer['uuid']]);
    foreach (['agency_assignment', 'agency_assignment_revision'] as $table) {
      $db->update($table)->fields([
        'status' => 'retained_active',
        'authority_provenance' => json_encode($reviewProvenance, JSON_THROW_ON_ERROR),
      ])->condition('revision_id', $retainedReviewer['revision'])->execute();
    }
    $environment->retainedAuthority[$retainedReviewer['uuid']] = [
      [
        'id' => $retainedReviewer['id'],
        'uuid' => $retainedReviewer['uuid'],
        'revision' => $retainedReviewer['revision'],
        'tenant' => $environment->identities[$environment->uid]->tenant,
        'person' => $retainedReviewer['person_uuid'],
        'engagement_uuid' => $retainedReviewer['engagement_uuid'],
        'capability' => 'reviewer',
      ],
      $reviewProvenance,
    ];
    $revokedRetained = $commands->revokeAssignment('retained-revoke1', $retainedReviewer['id'], $retainedReviewer['revision']);
    self::assertSame('revoked', $commands->readAssignment($retainedReviewer['id'])['status']);
    $reofferedRetained = $commands->reofferAssignment('retained-reoffer', $retainedReviewer['id'], $revokedRetained['revision']);
    self::assertSame('offered', $commands->readAssignment($reofferedRetained['id'])['status']);
    $environment->uid = (int) $people['reviewer']->id();
    $this->refuses(fn() => $commands->readSubmission($civil['id'], NULL, TRUE), AccessDeniedHttpException::class);
    $environment->uid = (int) $people['other']->id();
    $people['contributor']->activate()->save();
    $environment->uid = (int) $people['contributor']->id();
    $secondInvoiceEntry = $commands->createEntry('invoice-second-entry', $clientOffer['id'], array_replace($input, [
      'seconds' => 120,
      'public_summary' => 'Additional approved work',
    ]));
    $nonbillable = $commands->createEntry('invoice-nonbillable-entry', $clientOffer['id'], array_replace($input, [
      'billable' => FALSE,
    ]));
    $secondInvoiceSubmission = $commands->submitTime('invoice-second-submit', $clientOffer['id'], $start, $start + 86400, [
      ['id' => $secondInvoiceEntry['id'], 'revision' => $secondInvoiceEntry['revision']],
      ['id' => $nonbillable['id'], 'revision' => $nonbillable['revision']],
    ]);
    $environment->uid = (int) $people['reviewer']->id();
    $commands->reviewSubmission('invoice-second-review', $secondInvoiceSubmission['id'], $secondInvoiceSubmission['revision'], TRUE);
    $environment->permissions[$environment->uid][] = 'invoice';
    $invoiceRows = $commands->listApprovedPublicEntries($clientWork['id'], 0, 50, 'invoice');
    self::assertContains($nonbillable['id'], array_column($invoiceRows, 'id'));
    $invoiceRows = $commands->listUnbilledApprovedEntries($clientWork['id']);
    self::assertNotContains($nonbillable['id'], array_column($invoiceRows, 'id'));
    $inspectPage = function (array $page) use ($db): array {
      self::assertTrue($db->inTransaction());
      return $page;
    };
    $firstPage = $commands->withUnbilledInvoicePage($clientWork['id'], 0, 1, $inspectPage);
    self::assertTrue($firstPage['more']);
    self::assertSame([$invoiceRows[0]], $firstPage['entries']);
    $lastPage = $commands->withUnbilledInvoicePage($clientWork['id'], $invoiceRows[0]['id'], 1, $inspectPage);
    self::assertFalse($lastPage['more']);
    self::assertSame([$invoiceRows[1]], $lastPage['entries']);
    $invoicePins = array_map(static fn(array $row): array => ['id' => $row['id'], 'revision' => $row['revision']], $invoiceRows);
    $terms = [
      'merchant' => 'Example merchant',
      'currency' => 'USD',
      'minor_digits' => 2,
      'hourly_rate_minor' => 10000,
      'rate_reference' => 'reviewed-rate-01',
      'locale' => 'en',
      'timezone' => 'UTC',
    ];
    self::assertCount(2, $commands->listUnbilledApprovedEntries($clientWork['id']));
    $environment->failPresentation = TRUE;
    $this->refuses(fn() => $commands->draftInvoice('invoice-draft-01', $clientWork['id'], $clientWork['revision'], $invoicePins, $terms), TimeProviderEvidenceFailure::class);
    $environment->failPresentation = FALSE;
    self::assertSame(0, (int) $db->select('agency_time_invoice', 'i')->countQuery()->execute()->fetchField());
    self::assertSame(0, (int) $db->select('agency_time_invoice_claim', 'c')->countQuery()->execute()->fetchField());
    $environment->mutateInvoiceClaim = TRUE;
    $this->refuses(fn() => $commands->draftInvoice('invoice-draft-01', $clientWork['id'], $clientWork['revision'], $invoicePins, $terms), ConflictHttpException::class);
    $environment->mutateInvoiceClaim = FALSE;
    self::assertSame(0, (int) $db->select('agency_time_invoice_claim', 'c')->countQuery()->execute()->fetchField());
    $invoice = $commands->draftInvoice('invoice-draft-01', $clientWork['id'], $clientWork['revision'], $invoicePins, $terms);
    $payload = $db->select('time_proof_presentation', 'p')->fields('p', ['payload'])->condition('uuid', $invoice['uuid'])->execute()->fetchField();
    $entries = json_decode($payload, TRUE, 32, JSON_THROW_ON_ERROR)[3]['entries'];
    self::assertSame(array_column($invoicePins, 'id'), array_column($entries, 'id'));
    self::assertSame(array_fill(0, count($invoicePins), $clientWork['uuid']), array_column($entries, 'engagement_uuid'));
    $invoiceCaptures = $environment->captures;
    self::assertSame($invoice, $commands->draftInvoice('invoice-draft-01', $clientWork['id'], $clientWork['revision'], $invoicePins, $terms));
    self::assertSame($invoiceCaptures, $environment->captures);
    $originalInvoice = $commands->readInvoice($invoice['id']);
    $workspace = $commands->withDocumentWorkspace('invoice', $clientWork['id'], $invoice['id'], 0, function (array $page) use ($db): array {
      self::assertTrue($db->inTransaction());
      return $page;
    });
    self::assertSame($clientWork['uuid'], $workspace['selected']['uuid']);
    self::assertSame($invoice['uuid'], $workspace['documents'][0]['uuid']);
    self::assertSame($invoice['uuid'], $workspace['prior']['uuid']);
    self::assertSame(array_column($invoicePins, 'id'), array_column($workspace['prior']['entries'], 'id'));
    self::assertSame(['uuid' => $invoice['uuid']], $commands->readInvoice($invoice['id'], $project));
    self::assertSame(502, $originalInvoice['body']['total_minor']);
    self::assertSame([], $commands->listUnbilledApprovedEntries($clientWork['id']));
    $this->refuses(fn() => $commands->draftInvoice('invoice-duplicate', $clientWork['id'], $clientWork['revision'], $invoicePins, $terms), ConflictHttpException::class);
    $revisedTerms = array_replace($terms, ['hourly_rate_minor' => 20000]);
    $this->refuses(fn() => $commands->draftInvoice('invoice-draft-01', $clientWork['id'], $clientWork['revision'], $invoicePins, $revisedTerms), ConflictHttpException::class);
    $this->refuses(fn() => $commands->draftInvoice('invoice-partial-revision', $clientWork['id'], $clientWork['revision'], [$invoicePins[0]], $revisedTerms, $invoice['id']), ConflictHttpException::class);
    $revisedInvoice = $commands->draftInvoice('invoice-revision01', $clientWork['id'], $clientWork['revision'], $invoicePins, $revisedTerms, $invoice['id']);
    self::assertSame(1006, $commands->readInvoice($revisedInvoice['id'])['body']['total_minor']);
    self::assertSame($originalInvoice, $commands->readInvoice($invoice['id']));
    self::assertSame($invoice['uuid'], $commands->readInvoice($revisedInvoice['id'])['supersedes_uuid']);
    $this->refuses(fn() => $commands->previewInvoiceRevision($invoice['id']), ConflictHttpException::class);
    self::assertCount(2, $commands->previewInvoiceRevision($revisedInvoice['id'])['entries']);
    self::assertSame($revisedInvoice['id'], $commands->listInvoices($clientWork['id'], 0, 1)[0]['id']);
    self::assertSame($invoice['id'], $commands->listInvoices($clientWork['id'], $revisedInvoice['id'], 1)[0]['id']);
    $this->config('field_guard.settings')->set('protected.agency_time_invoice.agency_time_invoice.body.view', 'administer users')->save();
    $this->refuses(fn() => $commands->readInvoice($revisedInvoice['id']), AccessDeniedHttpException::class);
    $this->config('field_guard.settings')->set('protected', [])->save();
    $environment->uid = (int) $people['other']->id();
    $environment->permissions[$environment->uid] = [];
    $this->refuses(fn() => $commands->undoEdit('draft-undo-move1', $moved['id'], $moved['revision'], $moved['entries']), AccessDeniedHttpException::class);
  }

  /**
   * Acceptance evaluates computed readiness; decline is a terminal refusal.
   *
   * Failure modes: acceptance without the required verified credential,
   * readiness that changed after the offer, missing credential or workforce
   * reads, decline by another person or from a non-offered state, replay,
   * and decline evidence failure.
   */
  public function testAssignmentReadinessCriterionAndDecline(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'agency_credential']);
    $this->installEntitySchema('agency_credential');
    $this->installEntitySchema('agency_credential_verification');
    $this->installSchema('agency_credential', ['agency_credential_head']);
    $this->container->get('module_handler')->loadInclude('agency_engagement', 'install');
    $this->installSchema('agency_engagement', array_keys(agency_engagement_schema()));
    agency_engagement_install();
    foreach (TimeRecords::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    $db = $this->container->get('database');
    $db->schema()->createTable('time_proof_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'operation' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'metadata' => ['type' => 'text', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $entities = $this->container->get('entity_type.manager');
    $people = [];
    foreach (['reserved', 'manager', 'participant', 'other'] as $name) {
      $people[$name] = User::create(['name' => 'example-' . $name, 'status' => 1]);
      $people[$name]->save();
    }
    $environment = new TimeProviderEnvironment($db, $entities);
    $tenant = '11111111-1111-4111-8111-111111111111';
    foreach (['manager', 'participant', 'other'] as $name) {
      $uid = (int) $people[$name]->id();
      $environment->identities[$uid] = new TimeActor($uid, $tenant, $people[$name]->uuid());
      $environment->permissions[$uid] = $name === 'manager' ? ['coordinate'] : ['participate', 'record'];
    }
    $kinds = [];
    foreach (['license', 'clearance', 'retired'] as $name) {
      $term = Term::create([
        'vid' => 'agency_credential_kind',
        'name' => 'Example ' . $name,
        'status' => $name !== 'retired',
      ]);
      $term->save();
      $kinds[$name] = (int) $term->id();
    }
    $now = 1800000000;
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getCurrentTime')->willReturnCallback(static function () use (&$now): int {
      return $now;
    });
    $readiness = new AssignmentReadiness(new CredentialReads($db, $clock));
    $commands = new TimeRecords($db, $entities, $environment, $clock, $readiness);
    $this->container->set('agency_engagement.time', $commands);
    $participant = $people['participant']->uuid();
    $claim = function (string $kind, string $digest, int $until, ?string $supersedes = NULL) use ($entities, $participant, $kinds, &$now): string {
      $record = $entities->getStorage('agency_credential')->create([
        'person_uuid' => $participant,
        'kind' => $kinds[$kind],
        'issuer' => 'Example board',
        'scope' => 'Example region',
        'valid_from' => $now - 60,
        'valid_until' => $until,
        'evidence_reference' => '00000000-0000-4000-8000-00000000f001',
        'evidence_digest' => hash('sha256', $digest),
        'supersedes_uuid' => $supersedes,
        'status' => 'submitted',
      ]);
      $record->save();
      return $record->uuid();
    };
    $decide = function (string $credential, string $digest, string $decision) use ($entities, $people, &$now): void {
      $entities->getStorage('agency_credential_verification')->create([
        'credential_uuid' => $credential,
        'decision' => $decision,
        'source' => 'issuer_registry',
        'verifier_uid' => $people['manager']->id(),
        'scope' => 'Example region',
        'evidence_digest' => hash('sha256', $digest),
        'effective_at' => $now,
      ])->save();
    };
    $notReady = function (\Closure $operation, array $expected): void {
      $error = NULL;
      try {
        $operation();
      }
      catch (\Throwable $caught) {
        $error = $caught;
      }
      self::assertInstanceOf(AssignmentNotReady::class, $error);
      self::assertSame('participant_not_ready', $error->reason);
      self::assertSame($expected, $error->unmet);
    };
    $evidence = static fn(string $operation): int => (int) $db->select('time_proof_evidence', 'e')
      ->condition('operation', $operation)->countQuery()->execute()->fetchField();
    $assignments = $entities->getStorage('agency_assignment');
    self::assertInstanceOf(RevisionableStorageInterface::class, $assignments);
    $status = function (int $id) use ($assignments): string {
      $assignments->resetCache([$id]);
      $record = $assignments->load($id);
      self::assertInstanceOf(TimeRecord::class, $record);
      return $record->get('status')->value;
    };

    $environment->uid = (int) $people['manager']->id();
    $work = [];
    foreach (range(1, 5) as $number) {
      $work[$number] = $commands->createEngagement('ready-work-000' . $number, 'Example work ' . $number);
    }
    // Requirements must be distinct published terms of the shipped vocabulary.
    $this->refuses(fn() => $commands->offerAssignment('ready-offer-bad1', $work[1]['id'], $participant, 'contributor', [$kinds['retired']]), \InvalidArgumentException::class);
    $this->refuses(fn() => $commands->offerAssignment('ready-offer-bad2', $work[1]['id'], $participant, 'contributor', [999999]), \InvalidArgumentException::class);
    $twice = [$kinds['license'], $kinds['license']];
    $this->refuses(fn() => $commands->offerAssignment('ready-offer-bad3', $work[1]['id'], $participant, 'contributor', $twice), \InvalidArgumentException::class);
    $required = $commands->offerAssignment('ready-offer-0001', $work[1]['id'], $participant, 'contributor', [$kinds['license']]);
    self::assertSame($required, $commands->offerAssignment('ready-offer-0001', $work[1]['id'], $participant, 'contributor', [$kinds['license']]));
    $this->refuses(fn() => $commands->offerAssignment('ready-offer-0001', $work[1]['id'], $participant, 'contributor', [$kinds['clearance']]), ConflictHttpException::class);
    $changing = $commands->offerAssignment('ready-offer-0002', $work[2]['id'], $participant, 'contributor', [$kinds['license']]);
    $plain = $commands->offerAssignment('ready-offer-0003', $work[3]['id'], $participant, 'contributor');
    $unavailable = $commands->offerAssignment('ready-offer-0004', $work[4]['id'], $participant, 'contributor', [$kinds['clearance']]);
    $declined = $commands->offerAssignment('ready-offer-0005', $work[5]['id'], $participant, 'contributor', [$kinds['clearance']]);
    $stored = $assignments->load($required['id']);
    self::assertInstanceOf(TimeRecord::class, $stored);
    self::assertSame([['target_id' => (string) $kinds['license']]], array_map(static fn(array $item): array => ['target_id' => (string) $item['target_id']], $stored->get(Assignment::REQUIREMENTS)->getValue()));

    // A missing credential refuses acceptance with the declared reason and
    // leaves no write, evidence or retry receipt behind.
    $environment->uid = (int) $people['participant']->id();
    $acceptedEvidence = $evidence('assignment_accepted');
    $notReady(fn() => $commands->acceptAssignment('ready-accept-0001', $required['id'], $required['revision']),
      [['requirement' => 'credential', 'kind' => $kinds['license'], 'state' => 'unknown']]);
    self::assertSame('offered', $status($required['id']));
    self::assertSame($acceptedEvidence, $evidence('assignment_accepted'));

    // A pending or rejected claim is not ready either.
    $license = $claim('license', 'license-v1', $now + 86400);
    $notReady(fn() => $commands->acceptAssignment('ready-accept-0001', $required['id'], $required['revision']),
      [['requirement' => 'credential', 'kind' => $kinds['license'], 'state' => 'pending']]);
    $decide($license, 'license-v1', 'rejected');
    $notReady(fn() => $commands->acceptAssignment('ready-accept-0001', $required['id'], $required['revision']),
      [['requirement' => 'credential', 'kind' => $kinds['license'], 'state' => 'rejected']]);

    // Once verified, the same retry key accepts: the refusals stored nothing.
    $now++;
    $decide($license, 'license-v1', 'verified');
    $accepted = $commands->acceptAssignment('ready-accept-0001', $required['id'], $required['revision']);
    self::assertSame('accepted', $status($required['id']));
    self::assertSame($acceptedEvidence + 1, $evidence('assignment_accepted'));
    self::assertSame($accepted, $commands->acceptAssignment('ready-accept-0001', $required['id'], $required['revision']));
    self::assertSame($acceptedEvidence + 1, $evidence('assignment_accepted'));

    // The second offer was made while the participant was ready. Readiness
    // read at acceptance wins: expiry, then replaced evidence, refuse it.
    $now += 86400;
    $notReady(fn() => $commands->acceptAssignment('ready-accept-0002', $changing['id'], $changing['revision']),
      [['requirement' => 'credential', 'kind' => $kinds['license'], 'state' => 'expired']]);
    $renewal = $claim('license', 'license-v2', $now + 86400, $license);
    $notReady(fn() => $commands->acceptAssignment('ready-accept-0002', $changing['id'], $changing['revision']),
      [['requirement' => 'credential', 'kind' => $kinds['license'], 'state' => 'pending']]);
    $decide($renewal, 'license-v2', 'verified');
    $commands->acceptAssignment('ready-accept-0002', $changing['id'], $changing['revision']);
    self::assertSame('accepted', $status($changing['id']));

    // Without credential reads, a requirement fails closed and an offer
    // without requirements stays ready.
    $withoutCredentials = new TimeRecords($db, $entities, $environment, $clock, new AssignmentReadiness());
    $this->container->set('agency_engagement.time', $withoutCredentials);
    $notReady(fn() => $withoutCredentials->acceptAssignment('ready-accept-0004', $unavailable['id'], $unavailable['revision']),
      [['requirement' => 'credential', 'kind' => $kinds['clearance'], 'state' => 'unavailable']]);
    // Without the workforce readiness query, nothing can report ready.
    $withoutReadiness = new TimeRecords($db, $entities, $environment, $clock);
    $this->container->set('agency_engagement.time', $withoutReadiness);
    $notReady(fn() => $withoutReadiness->acceptAssignment('ready-accept-0003', $plain['id'], $plain['revision']),
      [['requirement' => 'readiness', 'kind' => 0, 'state' => 'unavailable']]);
    $this->container->set('agency_engagement.time', $withoutCredentials);
    $withoutCredentials->acceptAssignment('ready-accept-0003', $plain['id'], $plain['revision']);
    self::assertSame('accepted', $status($plain['id']));
    $this->container->set('agency_engagement.time', $commands);

    // Only the participant the offer names declines it.
    foreach (['other', 'manager'] as $name) {
      $environment->uid = (int) $people[$name]->id();
      $this->refuses(fn() => $commands->declineAssignment('ready-decline-01', $declined['id'], $declined['revision']), AccessDeniedHttpException::class);
    }
    $environment->uid = (int) $people['participant']->id();
    // Accepted and revoked assignments are not offers.
    $this->refuses(fn() => $commands->declineAssignment('ready-decline-02', $required['id'], $accepted['revision']), ConflictHttpException::class);
    $environment->uid = (int) $people['manager']->id();
    $revoked = $commands->revokeAssignment('ready-revoke-0001', $unavailable['id'], $unavailable['revision']);
    $environment->uid = (int) $people['participant']->id();
    $this->refuses(fn() => $commands->declineAssignment('ready-decline-03', $unavailable['id'], $revoked['revision']), ConflictHttpException::class);
    self::assertSame('revoked', $status($unavailable['id']));

    // Decline evidence failure rolls back the state change and the receipt.
    $declinedEvidence = $evidence('assignment_declined');
    $environment->failEvidence = TRUE;
    $environment->failOperation = 'assignment_declined';
    $this->refuses(fn() => $commands->declineAssignment('ready-decline-01', $declined['id'], $declined['revision']), TimeProviderEvidenceFailure::class);
    $environment->failEvidence = FALSE;
    $environment->failOperation = '';
    self::assertSame('offered', $status($declined['id']));
    self::assertSame($declinedEvidence, $evidence('assignment_declined'));
    self::assertSame(0, (int) $db->select('agency_time_command', 'c')->condition('operation', 'assignment_declined')->countQuery()->execute()->fetchField());

    // Decline is terminal, keeps the offer revision and replays exactly.
    $decline = $commands->declineAssignment('ready-decline-01', $declined['id'], $declined['revision']);
    self::assertGreaterThan($declined['revision'], $decline['revision']);
    self::assertSame('declined', $status($declined['id']));
    $offerRevision = $assignments->loadRevision($declined['revision']);
    self::assertInstanceOf(TimeRecord::class, $offerRevision);
    self::assertSame('offered', $offerRevision->get('status')->value);
    self::assertSame($declinedEvidence + 1, $evidence('assignment_declined'));
    self::assertSame($decline, $commands->declineAssignment('ready-decline-01', $declined['id'], $declined['revision']));
    self::assertSame($declinedEvidence + 1, $evidence('assignment_declined'));
    $this->refuses(fn() => $commands->declineAssignment('ready-decline-01', $declined['id'], $decline['revision']), ConflictHttpException::class);
    $this->refuses(fn() => $commands->declineAssignment('ready-decline-04', $declined['id'], $decline['revision']), ConflictHttpException::class);
    $this->refuses(fn() => $commands->acceptAssignment('ready-accept-0005', $declined['id'], $decline['revision']), ConflictHttpException::class);
    self::assertSame([], $commands->listOwnAssignmentOffers());
  }

  /**
   * Reviewer authority is read with locks inside the caller's transaction.
   *
   * Failure modes: an expense is approved by a reviewer whose assignment
   * was revoked by a transaction that committed after the expense
   * transaction took its snapshot; a reviewer of another engagement
   * passes; the read is used outside a transaction and so holds no lock.
   */
  public function testAssignmentAuthorityReadsInsideCallerTransaction(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'agency_credential']);
    $this->container->get('module_handler')->loadInclude('agency_engagement', 'install');
    $this->installSchema('agency_engagement', array_keys(agency_engagement_schema()));
    agency_engagement_install();
    foreach (TimeRecords::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    $db = $this->container->get('database');
    $db->schema()->createTable('time_proof_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'operation' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'metadata' => ['type' => 'text', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $entities = $this->container->get('entity_type.manager');
    $people = [];
    foreach (['reserved', 'manager', 'participant', 'reviewer', 'outsider'] as $name) {
      $people[$name] = User::create(['name' => 'example-' . $name, 'status' => 1]);
      $people[$name]->save();
    }
    $environment = new TimeProviderEnvironment($db, $entities);
    $tenant = '11111111-1111-4111-8111-111111111111';
    foreach (['manager', 'participant', 'reviewer', 'outsider'] as $name) {
      $uid = (int) $people[$name]->id();
      $environment->identities[$uid] = new TimeActor($uid, $tenant, $people[$name]->uuid());
      $environment->permissions[$uid] = $name === 'manager' ? ['coordinate'] : ['participate', 'record'];
    }
    $commands = new TimeRecords($db, $entities, $environment, $this->container->get('datetime.time'), new AssignmentReadiness());
    $this->container->set('agency_engagement.time', $commands);
    $environment->uid = (int) $people['manager']->id();
    $work = $commands->createEngagement('authority-work-01', 'Example work');
    $other = $commands->createEngagement('authority-work-02', 'Example other work');
    $offers = [
      'participant' => [$work, 'contributor'],
      'reviewer' => [$work, 'reviewer'],
      'outsider' => [$other, 'reviewer'],
    ];
    $assignments = [];
    foreach ($offers as $name => [$engagement, $capability]) {
      $environment->uid = (int) $people['manager']->id();
      $offer = $commands->offerAssignment('authority-offer-' . $name, $engagement['id'], $people[$name]->uuid(), $capability);
      $environment->uid = (int) $people[$name]->id();
      $assignments[$name] = $commands->acceptAssignment('authority-accept-' . $name, $offer['id'], $offer['revision']);
      $assignments[$name]['uuid'] = $entities->getStorage('agency_assignment')->load($offer['id'])->uuid();
    }
    $contributor = $assignments['participant']['uuid'];
    $authority = $this->container->get('agency_engagement.assignment_authority');
    $this->refuses(fn() => $authority->reviewsEngagement($people['reviewer']->uuid(), $contributor), \LogicException::class);

    $transaction = $db->startTransaction();
    self::assertSame(['person' => $people['participant']->uuid(), 'current' => TRUE], $authority->assignment($contributor));
    self::assertNull($authority->assignment('00000000-0000-4000-8000-0000000000ee'));
    self::assertTrue($authority->reviewsEngagement($people['reviewer']->uuid(), $contributor));
    self::assertFalse($authority->reviewsEngagement($people['outsider']->uuid(), $contributor));
    self::assertFalse($authority->reviewsEngagement($people['participant']->uuid(), $contributor));
    // The expense adapter answers its criteria from these reads for the
    // acting account's bound person, and refuses any other account.
    $binding = new class($people['reviewer']->uuid()) implements PersonBindingInterface {

      public function __construct(public ?string $person) {}

      /**
       * {@inheritdoc}
       *
       * @phpstan-pure
       */
      public function currentPerson(): ?string {
        return $this->person;
      }

    };
    $this->container->get('current_user')->setAccount($people['reviewer']);
    $expense = new EngagementAssignmentAuthority($this->container->get('current_user'), $binding, $authority);
    self::assertTrue($expense->reviewsEngagement($people['reviewer'], $contributor));
    self::assertFalse($expense->isAssignedPerson($people['reviewer'], $contributor));
    self::assertFalse($expense->holdsActiveAssignment($people['reviewer'], $contributor));
    self::assertFalse($expense->reviewsEngagement($people['outsider'], $contributor));
    $binding->person = $people['participant']->uuid();
    self::assertTrue($expense->holdsActiveAssignment($people['reviewer'], $contributor));
    self::assertTrue($expense->isAssignedPerson($people['reviewer'], $contributor));
    self::assertFalse($expense->reviewsEngagement($people['reviewer'], $contributor));
    $binding->person = NULL;
    self::assertFalse($expense->holdsActiveAssignment($people['reviewer'], $contributor));
    $unwired = new EngagementAssignmentAuthority($this->container->get('current_user'), $binding);
    self::assertFalse($unwired->reviewsEngagement($people['reviewer'], $contributor));
    TransactionScope::commit($transaction);

    // A revocation committed by another connection is seen by the locked
    // read even after this transaction took a snapshot.
    if ($db->driver() === 'mysql') {
      $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $driver = $db->driver();
    $other_connection = NULL;
    if (in_array($driver, ['mysql', 'pgsql'], TRUE)) {
      Database::addConnectionInfo('assignment_revoke_race', 'default', $db->getConnectionOptions());
      $other_connection = Database::getConnection('default', 'assignment_revoke_race');
    }
    $transaction = $db->startTransaction();
    try {
      // A plain read takes the snapshot without locking the reviewer row.
      self::assertSame('accepted', $db->select('agency_assignment', 'a')->fields('a', ['status'])
        ->condition('uuid', $assignments['reviewer']['uuid'])->execute()->fetchField());
      if ($other_connection !== NULL) {
        $other_connection->update('agency_assignment')->fields(['status' => 'revoked'])
          ->condition('uuid', $assignments['reviewer']['uuid'])->execute();
        self::assertFalse($authority->reviewsEngagement($people['reviewer']->uuid(), $contributor));
      }
    }
    finally {
      TransactionScope::commit($transaction);
      if ($other_connection !== NULL) {
        Database::closeConnection('default', 'assignment_revoke_race');
        Database::removeConnection('assignment_revoke_race');
      }
    }
  }

  /**
   * Keeps assertion failures outside application exception interception.
   */
  private function refuses(\Closure $operation, string $class): void {
    $error = NULL;
    try {
      $operation();
    }
    catch (\Throwable $caught) {
      $error = $caught;
    }
    self::assertInstanceOf($class, $error);
  }

}


/**
 * Real current user checks and SQL evidence for disposable provider proof.
 */
final class TimeProviderEnvironment implements TimeEnvironmentInterface, TimeCommandCompletionInterface, TimeRetainedAuthorityInterface, TimeRetainedHistoryInterface, TimeDocumentPresentationInterface {

  /**
   * Explicit synthetic custody admission, never inferred from an existing row.
   */
  public array $retainedAuthority = [];

  /**
   * Simulates lost custody during required evidence.
   */
  public bool $dropRetainedProof = FALSE;

  /**
   * {@inheritdoc}
   */
  public function retainedAssignment(TimeActor $actor, array $assignment, array $provenance): void {
    if (!$this->database->inTransaction()
      || ($this->retainedAuthority[$assignment['uuid']] ?? NULL) !== [$assignment, $provenance]) {
      throw new AccessDeniedHttpException('Retained custody is unavailable.');
    }
  }

  /**
   * Exact source relationship admissions for this synthetic custody fixture.
   */
  public array $retainedHistory = [];

  /**
   * {@inheritdoc}
   */
  public function retainedSubmissionPin(TimeActor $actor, array $submission, array $entry): void {
    if (!$this->database->inTransaction()
      || ($this->retainedHistory['submission'] ?? NULL) !== [$submission, $entry]) {
      throw new AccessDeniedHttpException('Retained submission relation is unavailable.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function retainedAmendmentSource(TimeActor $actor, array $amendment, array $entry): void {
    if (!$this->database->inTransaction()
      || ($this->retainedHistory['amendment'] ?? NULL) !== [$amendment, $entry]) {
      throw new AccessDeniedHttpException('Retained amendment relation is unavailable.');
    }
  }

  /**
   * Whether this fixture host requires a retained document presentation.
   */
  public bool $requirePresentation = FALSE;

  /**
   * Counts first-capture attempts independently of transaction rollback.
   */
  public int $captures = 0;

  /**
   * Simulates required presentation service failure.
   */
  public bool $failPresentation = FALSE;

  /**
   * Simulates a presentation callback rewriting an approved native source.
   */
  public bool $mutatePresentationSource = FALSE;

  /**
   * Simulates a callback stealing freshly written invoice claims.
   */
  public bool $mutateInvoiceClaim = FALSE;

  /**
   * Simulates a callback dropping the required statement membership.
   */
  public bool $mutateStatementMembership = FALSE;

  /**
   * {@inheritdoc}
   */
  public function captureDocument(TimeActor $actor, string $kind, array $receipt, array $snapshot, array $sources): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Presentation escaped the owned transaction.');
    }
    $this->captures++;
    $this->database->insert('time_proof_presentation')->fields([
      'uuid' => $receipt['uuid'],
      'payload' => json_encode([$kind, $receipt, $snapshot, $sources], JSON_THROW_ON_ERROR),
    ])->execute();
    if ($this->failPresentation) {
      throw new TimeProviderEvidenceFailure('Required presentation is unavailable.');
    }
    if ($this->mutateStatementMembership && $kind === 'statement') {
      $this->database->delete('agency_time_statement_work')->condition('statement_uuid', $receipt['uuid'])->execute();
    }
    if ($this->mutateInvoiceClaim && $kind === 'invoice') {
      $this->database->update('agency_time_invoice_claim')->fields(['invoice_uuid' => '99999999-9999-4999-8999-999999999999'])
        ->condition('invoice_uuid', $receipt['uuid'])->execute();
    }
    if ($this->mutatePresentationSource) {
      $this->database->update('agency_time_entry')->fields(['seconds' => 999])
        ->condition('id', $sources['entries'][0]['id'])->execute();
    }
  }

  /**
   * Required supplemental completion failure, including exact retries.
   */
  public bool $failCompletion = FALSE;

  /**
   * Simulates a faulty completion adapter rewriting the native retry receipt.
   */
  public bool $mutateCompletionReceipt = FALSE;

  /**
   * Counts calls independently of database rollback for the fixture.
   */
  public int $completions = 0;

  /**
   * {@inheritdoc}
   */
  public function complete(string $operation, string $key, array $receipt): void {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Completion escaped the owned transaction.');
    }
    $this->completions++;
    if ($this->requirePresentation && in_array($operation, ['statement_issued', 'invoice_drafted', 'invoice_revised'], TRUE)
      && !$this->database->select('time_proof_presentation', 'p')->fields('p', ['uuid'])->condition('uuid', $receipt['uuid'])->execute()->fetchField()) {
      throw new TimeProviderEvidenceFailure('Required retained presentation is missing.');
    }
    if ($this->mutateCompletionReceipt) {
      $this->database->update('agency_time_command')->fields(['result' => '{}'])
        ->condition('actor', $this->uid)->condition('operation', $operation)->condition('retry_key', $key)->execute();
    }
    if ($this->failCompletion) {
      throw new TimeProviderEvidenceFailure('Required completion is unavailable.');
    }
  }

  /**
   * Current fixture account.
   */
  public int $uid = 0;
  /**
   * Verified same-installation person bindings.
   */
  public array $identities = [];
  /**
   * Explicit current capabilities independent of record assignments.
   */
  public array $permissions = [];

  /**
   * Explicit verified organization bindings for the disposable statement proof.
   */
  public array $organizations = [];
  /**
   * Injects an evidence failure after its database insert.
   */
  public bool $failEvidence = FALSE;

  /**
   * Optional late-event failure to prove multi-record rollback.
   */
  public string $failOperation = '';

  /**
   * Fails on a later reviewed submission to prove whole-batch rollback.
   */
  public int $failReviewNumber = 0;

  /**
   * Injects an unexpected record rewrite from the evidence callback.
   */
  public bool $mutateEvidence = FALSE;

  /**
   * Unexpected body mutation during required statement evidence.
   */
  public bool $mutateStatement = FALSE;

  /**
   * Historical revision rewritten by a deliberately faulty evidence adapter.
   */
  public int $historyRevision = 0;

  /**
   * Pending command objects attacked through the entity static cache.
   */
  public int $pendingEntry = 0;

  /**
   * Pending submission attacked through the entity static cache.
   */
  public int $pendingSubmission = 0;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function actor(string $permission): TimeActor {
    $storage = $this->entities->getStorage('user');
    $storage->resetCache([$this->uid]);
    $user = $storage->load($this->uid);
    if (!$user || !$user->isActive() || $this->uid <= 1 || !in_array($permission, $this->permissions[$this->uid] ?? [], TRUE)) {
      throw new AccessDeniedHttpException();
    }
    return $this->identities[$this->uid];
  }

  /**
   * {@inheritdoc}
   */
  public function person(string $tenant, string $person, string $capability): void {
    foreach ($this->identities as $identity) {
      if ($identity->person === $person && $identity->tenant === $tenant) {
        $storage = $this->entities->getStorage('user');
        $storage->resetCache([$identity->uid]);
        if ($storage->load($identity->uid)?->isActive()) {
          return;
        }
      }
    }
    throw new AccessDeniedHttpException();
  }

  /**
   * {@inheritdoc}
   */
  public function organization(string $tenant, string $organization): void {
    if (in_array($organization, $this->organizations[$tenant] ?? [], TRUE)) {
      return;
    }
    throw new AccessDeniedHttpException();
  }

  /**
   * {@inheritdoc}
   */
  public function evidence(string $operation, array $metadata): void {
    if ($this->dropRetainedProof) {
      $this->retainedAuthority = [];
    }
    $this->database->insert('time_proof_evidence')->fields([
      'operation' => $operation,
      'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
    ])->execute();
    if ($this->mutateStatement && $operation === 'statement_issued') {
      $this->database->update('agency_statement')->fields(['body' => '{}'])->condition('id', $metadata['id'])->execute();
    }
    if ($this->mutateEvidence && $operation === 'entry_corrected') {
      $this->database->update('agency_time_entry')->fields(['seconds' => 999])->condition('id', $metadata['id'])->execute();
    }
    if ($this->historyRevision > 0 && $operation === 'entry_corrected') {
      $this->database->update('agency_time_entry_revision')->fields(['seconds' => 999])
        ->condition('revision_id', $this->historyRevision)->execute();
    }
    if ($this->pendingEntry > 0 && $operation === 'entry_submitted') {
      $entry = $this->entities->getStorage('agency_time_entry')->load($this->pendingEntry);
      if ($entry instanceof TimeRecord) {
        $entry->set('seconds', 999);
      }
    }
    if ($this->pendingSubmission > 0 && $operation === 'entry_reviewed') {
      $submission = $this->entities->getStorage('agency_time_submission')->load($this->pendingSubmission);
      if ($submission instanceof TimeRecord) {
        $submission->set('entry_revisions', '[]');
      }
    }
    if ($operation === 'submission_reviewed' && $this->failReviewNumber > 0) {
      $this->failReviewNumber--;
      if ($this->failReviewNumber === 0) {
        throw new TimeProviderEvidenceFailure('Later review evidence is unavailable.');
      }
    }
    if ($this->failEvidence && ($this->failOperation === '' || $operation === $this->failOperation)) {
      throw new TimeProviderEvidenceFailure('Evidence is unavailable.');
    }
  }

}

/**
 * Distinguishes the injected evidence failure from unrelated command errors.
 */
final class TimeProviderEvidenceFailure extends \RuntimeException {}
