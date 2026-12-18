<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency\Readiness\AssignmentReadinessInterface;
use Drupal\agency_engagement\ClientAccess\CurrentReadScope;
use Drupal\agency_engagement\Entity\Assignment;
use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\agency_engagement\Exception\AssignmentNotReady;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Native private time commands over Agency-owned revisioned records.
 */
final class TimeRecords {

  use TimeAmendments;
  use TimeAuthoredSource;
  use TimeDraftEdits;
  use TimeDocumentReads;
  use TimeDocumentCapture;
  use TimeFieldPolicy;
  use TimeReads;
  use TimeRetainedAuthority;
  use TimeTimers;
  use TimeWeeks;
  use TimeWorkspace;
  use TimeInvoices;
  use TimeStatementReads;

  public const TYPES = [
    'agency_engagement', 'agency_assignment', 'agency_time_entry',
    'agency_time_session', 'agency_time_submission', 'agency_statement',
    'agency_time_edit', 'agency_time_amendment', 'agency_time_invoice',
  ];

  /**
   * Exact authorized entity identity; never an input flag or reusable permit.
   */
  private ?TimeRecord $writing = NULL;

  /**
   * Read and written snapshots that callbacks must not rewrite.
   */
  private array $written = [];

  /**
   * Complete revision history observed before callbacks may run.
   */
  private array $history = [];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeEnvironmentInterface $environment,
    private readonly TimeInterface $clock,
    private readonly ?AssignmentReadinessInterface $readiness = NULL,
  ) {}

  /**
   * Creates an internal engagement or a verified organization-bound engagement.
   */
  public function createEngagement(string $key, string $title, ?string $organization = NULL): array {
    if (trim($title) === '' || mb_strlen($title) > 255
      || ($organization !== NULL && !Uuid::isValid($organization))) {
      throw new \InvalidArgumentException('Use a bounded engagement title.');
    }
    return $this->command('engagement_created', $key, [$title, $organization], 'coordinate',
      function (TimeActor $actor) use ($organization): void {
        if ($organization !== NULL) {
          $this->environment->organization($actor->tenant, $organization);
        }
      }, function (TimeActor $actor) use ($title, $organization): array {
        return $this->save($this->create('agency_engagement', $actor, [
          'title' => trim($title),
          'status' => 'active',
          'organization_uuid' => $organization,
        ]), $actor, 'engagement_created');
      });
  }

  /**
   * Changes the current engagement's terms under its expected revision.
   */
  public function configureEngagement(string $key, int $engagement, int $revision, string $kind, string $state, bool $defaultBillable): array {
    if (!in_array($kind, ['internal', 'hourly', 'retainer_capacity', 'fixed_deliverable'], TRUE)
      || !in_array($state, ['draft', 'open', 'statement-frozen', 'closed-to-new-time'], TRUE)) {
      throw new \InvalidArgumentException('Unsupported engagement commercial terms.');
    }
    return $this->command('engagement_configured', $key, [$engagement, $revision, $kind, $state, $defaultBillable], 'coordinate',
      fn(TimeActor $actor) => $this->engagement($engagement, $actor),
      function (TimeActor $actor) use ($engagement, $revision, $kind, $state, $defaultBillable): array {
        $record = $this->engagement($engagement, $actor);
        $this->expected($record, $revision, 'active');
        $record->set('commercial_kind', $kind)->set('commercial_state', $state)->set('default_billable', $defaultBillable);
        return $this->save($record, $actor, 'engagement_configured');
      });
  }

  /**
   * Offers an explicit capability; an offer is not permission to record time.
   *
   * @param string $key
   *   Opaque retry key.
   * @param int $engagement
   *   Current engagement id.
   * @param string $person
   *   Person record UUID.
   * @param string $capability
   *   The contributor or reviewer capability.
   * @param list<int> $requiredKinds
   *   Published credential kind term ids the person must hold verified at
   *   acceptance. An empty list sets no credential requirement.
   */
  public function offerAssignment(string $key, int $engagement, string $person, string $capability, array $requiredKinds = []): array {
    if (!Uuid::isValid($person) || !in_array($capability, ['contributor', 'reviewer'], TRUE)) {
      throw new \InvalidArgumentException('Use a contributor or reviewer capability.');
    }
    if (!array_is_list($requiredKinds) || count($requiredKinds) > 20
      || array_filter($requiredKinds, static fn(mixed $kind): bool => !is_int($kind) || $kind < 1)
      || count(array_unique($requiredKinds)) !== count($requiredKinds)) {
      throw new \InvalidArgumentException('Use at most 20 distinct credential kind ids.');
    }
    sort($requiredKinds);
    // Offers without requirements keep their existing retry fingerprint.
    $input = [$engagement, $person, $capability];
    if ($requiredKinds !== []) {
      $input[] = $requiredKinds;
    }
    return $this->command('assignment_offered', $key, $input, 'coordinate',
      function (TimeActor $actor) use ($engagement, $person, $capability, $requiredKinds): void {
        $this->engagement($engagement, $actor);
        $this->environment->person($actor->tenant, $person, $capability);
        $this->assertCredentialKinds($requiredKinds);
      }, function (TimeActor $actor) use ($engagement, $person, $capability, $requiredKinds): array {
        $work = $this->engagement($engagement, $actor);
        $existing = $this->database->select('agency_assignment', 'a')->condition('tenant_uuid', $actor->tenant)
          ->condition('engagement_uuid', $work->uuid())->condition('person_uuid', $person)
          ->condition('capability', $capability)->countQuery()->execute()->fetchField();
        if ($existing) {
          throw new ConflictHttpException('An assignment already exists for this capability.');
        }
        return $this->save($this->create('agency_assignment', $actor, [
          'engagement_uuid' => $work->uuid(),
          'person_uuid' => $person,
          'capability' => $capability,
          'status' => 'offered',
          Assignment::REQUIREMENTS => $requiredKinds,
        ]), $actor, 'assignment_offered');
      });
  }

  /**
   * Renews a withdrawn capability as an offer, never implicit acceptance.
   */
  public function reofferAssignment(string $key, int $assignment, int $revision): array {
    return $this->command('assignment_reoffered', $key, [$assignment, $revision], 'coordinate',
      function (TimeActor $actor) use ($assignment): void {
        $record = $this->load('agency_assignment', $assignment, $actor);
        $this->workForAssignment($record, $actor);
        $this->environment->person($actor->tenant, $record->get('person_uuid')->value, $record->get('capability')->value);
      }, function (TimeActor $actor) use ($assignment, $revision): array {
        $record = $this->load('agency_assignment', $assignment, $actor);
        $this->expected($record, $revision, 'revoked');
        $record->set('status', 'offered');
        return $this->save($record, $actor, 'assignment_reoffered');
      });
  }

  /**
   * Records the intended person's explicit acceptance of the current offer.
   */
  public function acceptAssignment(string $key, int $assignment, int $revision): array {
    return $this->command('assignment_accepted', $key, [$assignment, $revision], 'participate',
      function (TimeActor $actor) use ($assignment): void {
        $record = $this->load('agency_assignment', $assignment, $actor);
        if ($record->get('person_uuid')->value !== $actor->person) {
          throw new AccessDeniedHttpException();
        }
        $this->workForAssignment($record, $actor);
        $this->environment->person($actor->tenant, $actor->person, $record->get('capability')->value);
      }, function (TimeActor $actor) use ($assignment, $revision): array {
        $record = $this->load('agency_assignment', $assignment, $actor);
        if ($record->get('status')->value === 'retained_active') {
          $this->assertRetainedAssignment($record, $actor);
          $this->expected($record, $revision, 'retained_active');
        }
        else {
          $this->expected($record, $revision, 'offered');
        }
        $this->assertReady($record, $actor);
        $record->set('status', 'accepted');
        return $this->save($record, $actor, 'assignment_accepted');
      });
  }

  /**
   * Records the intended person's terminal refusal of the current offer.
   */
  public function declineAssignment(string $key, int $assignment, int $revision): array {
    return $this->command('assignment_declined', $key, [$assignment, $revision], 'participate',
      function (TimeActor $actor) use ($assignment): void {
        $record = $this->load('agency_assignment', $assignment, $actor);
        if ($record->get('person_uuid')->value !== $actor->person) {
          throw new AccessDeniedHttpException();
        }
        $this->workForAssignment($record, $actor);
        $this->environment->person($actor->tenant, $actor->person, $record->get('capability')->value);
      }, function (TimeActor $actor) use ($assignment, $revision): array {
        $record = $this->load('agency_assignment', $assignment, $actor);
        $this->expected($record, $revision, 'offered');
        $record->set('status', 'declined');
        return $this->save($record, $actor, 'assignment_declined');
      });
  }

  /**
   * Withdraws an offered or accepted capability without deleting its history.
   */
  public function revokeAssignment(string $key, int $assignment, int $revision): array {
    return $this->command('assignment_revoked', $key, [$assignment, $revision], 'coordinate',
      fn(TimeActor $actor) => $this->load('agency_assignment', $assignment, $actor),
      function (TimeActor $actor) use ($assignment, $revision): array {
        $record = $this->load('agency_assignment', $assignment, $actor);
        if ($revision < 1 || (int) $record->getRevisionId() !== $revision
          || !in_array($record->get('status')->value, ['offered', 'accepted', 'retained_active'], TRUE)) {
          throw new ConflictHttpException('Assignment changed. Reload its current version.');
        }
        if ($record->get('status')->value === 'retained_active') {
          $this->assertRetainedAssignment($record, $actor);
        }
        // Withdrawal must also release this assignment's open timer fence.
        $ids = $this->entities->getStorage('agency_time_session')->getQuery()->accessCheck(FALSE)
          ->condition('tenant_uuid', $actor->tenant)->condition('assignment_uuid', $record->uuid())
          ->condition('status', 'open')->sort('id')->execute();
        foreach ($ids as $id) {
          $timer = $this->load('agency_time_session', (int) $id, $actor);
          $now = $this->clock->getCurrentTime();
          if ($timer->get('person_uuid')->value !== $record->get('person_uuid')->value) {
            throw new ConflictHttpException('Open timer context changed.');
          }
          $this->stopTimerRecord($timer, $actor, $now, 'revoked');
        }
        $record->set('status', 'revoked');
        return $this->save($record, $actor, 'assignment_revoked');
      });
  }

  /**
   * Records exact duration and provenance under an accepted own assignment.
   */
  public function createEntry(string $key, int $assignment, array $input): array {
    $values = TimeInput::normalize($input);
    return $this->command('entry_created', $key, [$assignment, $input], 'record',
      fn(TimeActor $actor) => $this->assignment($assignment, $actor, 'contributor'),
      function (TimeActor $actor) use ($assignment, $values): array {
        $record = $this->assignment($assignment, $actor, 'contributor');
        $work = $this->workForAssignment($record, $actor);
        $this->assertOpenForNewTime($work);
        return $this->save($this->create('agency_time_entry', $actor, $values + [
          'assignment_uuid' => $record->uuid(),
          'person_uuid' => $actor->person,
          'status' => 'drafted',
          'billable' => (bool) $work->get('default_billable')->value,
        ]), $actor, 'entry_created');
      });
  }

  /**
   * Corrects a draft while preserving prior seconds, identity and revisions.
   */
  public function correctEntry(string $key, int $entry, int $revision, array $input): array {
    $values = TimeInput::normalize($input);
    return $this->command('entry_corrected', $key, [$entry, $revision, $input], 'record',
      fn(TimeActor $actor) => $this->ownEntry($entry, $actor),
      function (TimeActor $actor) use ($entry, $revision, $values): array {
        $record = $this->ownEntry($entry, $actor);
        $this->expected($record, $revision, 'drafted');
        foreach ($values as $field => $value) {
          $record->set($field, $value);
        }
        return $this->save($record, $actor, 'entry_corrected');
      });
  }

  /**
   * Opens at most one timer per person, including across assignments.
   */
  public function openTimer(string $key, int $assignment, string $timezone = 'UTC'): array {
    $this->timerTimezone($timezone);
    // Preserve the existing UTC command fingerprint for previously issued keys.
    $input = $timezone === 'UTC' ? [$assignment] : [$assignment, $timezone];
    return $this->command('timer_opened', $key, $input, 'record',
      fn(TimeActor $actor) => $this->assignment($assignment, $actor, 'contributor'),
      fn(TimeActor $actor) => $this->startTimerRecord($assignment, $timezone, $this->clock->getCurrentTime(), $actor));
  }

  /**
   * Closes one current timer and records exact elapsed seconds atomically.
   */
  public function closeTimer(string $key, int $timer, int $revision): array {
    return $this->command('timer_closed', $key, [$timer, $revision], 'record',
      fn(TimeActor $actor) => $this->ownTimer($timer, $actor),
      function (TimeActor $actor) use ($timer, $revision): array {
        $record = $this->ownTimer($timer, $actor);
        $this->expected($record, $revision, 'open');
        return $this->materializeTimerRecord($record, $actor, $this->clock->getCurrentTime());
      });
  }

  /**
   * Voids a current timer without deleting its history or creating time.
   */
  public function voidTimer(string $key, int $timer, int $revision): array {
    return $this->command('timer_voided', $key, [$timer, $revision], 'record',
      fn(TimeActor $actor) => $this->ownTimer($timer, $actor),
      function (TimeActor $actor) use ($timer, $revision): array {
        $record = $this->ownTimer($timer, $actor);
        $this->expected($record, $revision, 'open');
        $now = $this->clock->getCurrentTime();
        if ($now < (int) $record->get('started_at')->value) {
          throw new ConflictHttpException('Time moved before the timer start.');
        }
        $record->set('status', 'void')->set('ended_at', $now)->set('stop_reason', 'discarded');
        return $this->save($record, $actor, 'timer_voided');
      });
  }

  /**
   * Submits exact own entry revisions in a bounded half-open UTC period.
   */
  public function submitTime(string $key, int $assignment, int $start, int $end, array $entries): array {
    if ($start <= 0 || $end <= $start || $end - $start > 604800
      || !array_is_list($entries) || $entries === [] || count($entries) > 100) {
      throw new \InvalidArgumentException('Use a bounded period and exact entry revisions.');
    }
    $seen = [];
    foreach ($entries as $entry) {
      if (!is_array($entry) || count($entry) !== 2 || array_diff(array_keys($entry), ['id', 'revision'])
        || !is_int($entry['id']) || $entry['id'] < 1 || !is_int($entry['revision']) || $entry['revision'] < 1
        || isset($seen[$entry['id']])) {
        throw new \InvalidArgumentException('Use distinct current entry revisions.');
      }
      $seen[$entry['id']] = TRUE;
    }
    return $this->command('time_submitted', $key, [$assignment, $start, $end, $entries], 'record',
      fn(TimeActor $actor) => $this->assignment($assignment, $actor, 'contributor'),
      function (TimeActor $actor) use ($assignment, $start, $end, $entries): array {
        $work = $this->assignment($assignment, $actor, 'contributor');
        $records = [];
        foreach ($entries as $pin) {
          $record = $this->ownEntry($pin['id'], $actor);
          $this->expected($record, $pin['revision'], 'drafted');
          if ($record->get('input_mode')->value === 'interval') {
            $entry_start = (new \DateTimeImmutable($record->get('started_at')->value))->getTimestamp();
            $entry_end = (new \DateTimeImmutable($record->get('ended_at')->value))->getTimestamp();
            $inside = $entry_start >= $start && $entry_end <= $end && $entry_end > $entry_start;
          }
          else {
            $day = new \DateTimeImmutable($record->get('entry_date')->value, new \DateTimeZone($record->get('timezone')->value));
            $inside = $day->getTimestamp() >= $start && $day->getTimestamp() < $end;
          }
          if ($record->get('assignment_uuid')->value !== $work->uuid() || !$inside) {
            throw new ConflictHttpException('Entry does not belong to the submitted assignment and period.');
          }
          $records[] = $record;
        }
        $pins = [];
        foreach ($records as $record) {
          $record->set('status', 'submitted');
          $pins[] = $this->save($record, $actor, 'entry_submitted');
        }
        return $this->save($this->create('agency_time_submission', $actor, [
          'assignment_uuid' => $work->uuid(),
          'person_uuid' => $actor->person,
          'status' => 'submitted',
          'period_start' => $start,
          'period_end' => $end,
          'entry_revisions' => json_encode($pins, JSON_THROW_ON_ERROR),
        ]), $actor, 'time_submitted');
      });
  }

  /**
   * Reviews pinned revisions under a separate accepted reviewer assignment.
   */
  public function reviewSubmission(string $key, int $id, int $revision, bool $approve): array {
    return $this->command('submission_reviewed', $key, [$id, $revision, $approve], 'review',
      fn(TimeActor $actor) => $this->reviewable($id, $actor),
      function (TimeActor $actor) use ($id, $revision, $approve): array {
        [$submission, $records] = $this->reviewPlan($id, $revision, $actor);
        return $this->applyReview($submission, $records, $approve, $actor);
      });
  }

  /**
   * Reviews at most 25 inspected submissions atomically, or changes none.
   */
  public function reviewSubmissions(string $key, array $versions, bool $approve): array {
    if (!array_is_list($versions) || $versions === [] || count($versions) > 25) {
      throw new \InvalidArgumentException('Use one to 25 distinct inspected submissions.');
    }
    $seen = [];
    foreach ($versions as $version) {
      if (!is_array($version) || count($version) !== 2 || array_diff(array_keys($version), ['id', 'revision'])
        || !is_int($version['id']) || $version['id'] < 1 || !is_int($version['revision']) || $version['revision'] < 1
        || isset($seen[$version['id']])) {
        throw new \InvalidArgumentException('Use distinct current submission revisions.');
      }
      $seen[$version['id']] = TRUE;
    }
    return $this->command('submissions_reviewed', $key, [$versions, $approve], 'review',
      function (TimeActor $actor) use ($versions): void {
        foreach ($versions as $version) {
          $this->reviewable($version['id'], $actor);
        }
      }, function (TimeActor $actor) use ($versions, $approve): array {
        $plans = [];
        $entries = [];
        foreach ($versions as $version) {
          $plan = $this->reviewPlan($version['id'], $version['revision'], $actor);
          foreach ($plan[1] as $id => $record) {
            if (isset($entries[$id])) {
              throw new ConflictHttpException('An entry cannot belong to two reviewed submissions.');
            }
            $entries[$id] = TRUE;
          }
          $plans[] = $plan;
        }
        $result = [];
        foreach ($plans as [$submission, $records]) {
          $result[] = $this->applyReview($submission, $records, $approve, $actor);
        }
        return $result;
      });
  }

  /**
   * Snapshots exact inspected pins before any review writes or evidence.
   */
  private function reviewPlan(int $id, int $revision, TimeActor $actor): array {
    $submission = $this->reviewable($id, $actor);
    $this->expected($submission, $revision, 'submitted');
    $pins = json_decode($submission->get('entry_revisions')->value, TRUE, 16, JSON_THROW_ON_ERROR);
    if (!is_array($pins) || !array_is_list($pins) || $pins === [] || count($pins) > 100) {
      throw new ConflictHttpException('Submission pins are unavailable.');
    }
    $records = [];
    foreach ($pins as $pin) {
      if (!is_array($pin) || count($pin) !== 3 || array_diff(array_keys($pin), ['id', 'uuid', 'revision'])
        || !is_int($pin['id']) || !is_int($pin['revision']) || !is_string($pin['uuid'])
        || isset($records[$pin['id']])) {
        throw new ConflictHttpException('Submission pins are invalid.');
      }
      $record = $this->load('agency_time_entry', $pin['id'], $actor);
      $this->expected($record, $pin['revision'], 'submitted');
      if ($record->uuid() !== $pin['uuid']
        || $record->get('assignment_uuid')->value !== $submission->get('assignment_uuid')->value
        || $record->get('person_uuid')->value !== $submission->get('person_uuid')->value) {
        throw new ConflictHttpException('Submission pins no longer match their owner.');
      }
      $records[$pin['id']] = $record;
    }
    return [$submission, $records];
  }

  /**
   * Applies one detached plan inside the command's shared root transaction.
   */
  private function applyReview(TimeRecord $submission, array $records, bool $approve, TimeActor $actor): array {
    $state = $approve ? 'accepted' : 'rejected';
    foreach ($records as $record) {
      $record->set('status', $state);
      $this->save($record, $actor, 'entry_reviewed');
    }
    $submission->set('status', $state)->set('reviewer_uuid', $actor->person)
      ->set('reviewed_at', $this->clock->getCurrentTime());
    return $this->save($submission, $actor, 'submission_reviewed');
  }

  /**
   * Issues one frozen public statement from inspected accepted entry revisions.
   */
  public function issueStatement(string $key, array $versions, ?int $includedSeconds = NULL, string $budgetReference = ''): array {
    TimeStatementSnapshot::validateBudget($includedSeconds, $budgetReference);
    if (!array_is_list($versions) || $versions === [] || count($versions) > 100) {
      throw new \InvalidArgumentException('Use a bounded nonempty entry revision list.');
    }
    $seen = [];
    foreach ($versions as $version) {
      if (!is_array($version) || count($version) !== 2 || array_diff(array_keys($version), ['id', 'revision'])
        || !is_int($version['id']) || $version['id'] < 1 || !is_int($version['revision']) || $version['revision'] < 1
        || isset($seen[$version['id']])) {
        throw new \InvalidArgumentException('Use distinct inspected entry revisions.');
      }
      $seen[$version['id']] = TRUE;
    }
    return $this->command('statement_issued', $key, [$versions, $includedSeconds, $budgetReference], 'publish',
      function (TimeActor $actor) use ($versions): void {
        foreach ($versions as $version) {
          $this->statementEntry($version['id'], $actor);
        }
      }, function (TimeActor $actor) use ($versions, $includedSeconds, $budgetReference): array {
        $lines = $pins = $works = [];
        $workSources = $entrySources = [];
        $organization = NULL;
        foreach ($versions as $version) {
          [$entry, $work] = $this->statementEntry($version['id'], $actor);
          $this->expected($entry, $version['revision'], 'accepted');
          $this->assertTimeFields($entry, ['public_summary', 'seconds', 'entry_date'], $actor);
          $this->assertTimeFields($work, ['title', 'organization_uuid'], $actor);
          $current = $work->get('organization_uuid')->value;
          if ($organization !== NULL && $organization !== $current) {
            throw new ConflictHttpException('A statement must have one verified organization.');
          }
          $organization = $current;
          $works[$work->uuid()] = $work->uuid();
          $workSources[$work->uuid()] = $work;
          $entrySources[] = [$work->uuid(), $entry];
          $pins[] = $this->receipt($entry);
          $lines[] = $version + [
            'engagement' => (int) $work->id(),
            'title' => (string) $work->get('title')->value,
            'public_summary' => (string) $entry->get('public_summary')->value,
            'seconds' => (int) $entry->get('seconds')->value,
            'date' => (string) $entry->get('entry_date')->value,
          ];
        }
        $body = TimeStatementSnapshot::snapshot($lines, $includedSeconds, $budgetReference);
        $receipt = $this->save($this->create('agency_statement', $actor, [
          'organization_uuid' => $organization,
          'status' => 'issued',
          'body' => json_encode($body, JSON_THROW_ON_ERROR),
          'entry_revisions' => json_encode($pins, JSON_THROW_ON_ERROR),
          'engagement_uuids' => json_encode(array_values($works), JSON_THROW_ON_ERROR),
        ]), $actor, 'statement_issued');
        $this->indexStatement($this->load('agency_statement', $receipt['id'], $actor));
        $this->captureDocument($actor, 'statement', $receipt, $body, $organization, array_values($workSources), $entrySources);
        return $receipt;
      });
  }

  /**
   * Reads frozen public prose under current publisher and reviewer authority.
   */
  public function readStatement(int $id, ?\Closure $project = NULL): array {
    return $this->scope(function () use ($id, $project): array {
      $actor = $this->environment->actor('publish');
      $this->serialize();
      $record = $this->load('agency_statement', $id, $actor);
      $this->statementAuthority($record, $actor);
      $this->assertTimeFields($record, ['id', 'uuid', 'revision_id', 'body', 'created'], $actor);
      $result = $this->receipt($record) + [
        'created' => (int) $record->get('created')->value,
        'body' => json_decode($record->get('body')->value, TRUE, 32, JSON_THROW_ON_ERROR),
      ];
      if ($project !== NULL) {
        $result = $project($result);
        $record = $this->load('agency_statement', $id, $actor);
        $this->assertTimeFields($record, ['id', 'uuid', 'revision_id', 'body', 'created'], $actor);
      }
      $this->statementAuthority($record, $actor);
      $this->sameActor($actor, 'publish');
      return $result;
    });
  }

  /**
   * Resolves current review scope independently of the pinned entry revision.
   */
  private function statementEntry(int $id, TimeActor $actor): array {
    $entry = $this->load('agency_time_entry', $id, $actor);
    if ($entry->get('person_uuid')->value === $actor->person) {
      throw new AccessDeniedHttpException();
    }
    $assignment = $this->byUuid('agency_assignment', $entry->get('assignment_uuid')->value, $actor);
    if ($assignment->get('person_uuid')->value !== $entry->get('person_uuid')->value
      || $assignment->get('capability')->value !== 'contributor') {
      throw new AccessDeniedHttpException();
    }
    $work = $this->workForAssignment($assignment, $actor);
    $this->reviewerForWork($work, $actor);
    $organization = $work->get('organization_uuid')->value;
    if (!is_string($organization) || !Uuid::isValid($organization)) {
      throw new AccessDeniedHttpException();
    }
    $this->environment->organization($actor->tenant, $organization);
    return [$entry, $work];
  }

  /**
   * A stored snapshot is not a grant to any current engagement or client.
   */
  private function statementAuthority(TimeRecord $record, TimeActor $actor): void {
    $this->checkStatementMembership($record);
    $organization = $record->get('organization_uuid')->value;
    $this->environment->organization($actor->tenant, $organization);
    $works = json_decode($record->get('engagement_uuids')->value, TRUE, 8, JSON_THROW_ON_ERROR);
    if (!is_array($works) || !array_is_list($works) || $works === [] || count($works) > 100) {
      throw new AccessDeniedHttpException();
    }
    foreach ($works as $uuid) {
      if (!is_string($uuid) || !Uuid::isValid($uuid)) {
        throw new AccessDeniedHttpException();
      }
      $work = $this->byUuid('agency_engagement', $uuid, $actor);
      $this->engagement((int) $work->id(), $actor);
      if ($work->get('organization_uuid')->value !== $organization) {
        throw new AccessDeniedHttpException();
      }
      $this->reviewerForWork($work, $actor);
    }
  }

  /**
   * Reads current or historical own time only under current assignment access.
   */
  public function readEntry(int $id, ?int $revision = NULL): array {
    return $this->scope(function () use ($id, $revision): array {
      $actor = $this->environment->actor('record');
      $this->serialize();
      $current = $this->ownEntry($id, $actor);
      $record = $this->readRevision($current, $revision);
      $result = $this->timeProjection($record, $actor);
      $this->sameActor($actor, 'record');
      $this->ownEntry($id, $actor);
      $this->sameActor($actor, 'record');
      return $result;
    });
  }

  /**
   * Lists only current own entries under an accepted assignment, in ID order.
   */
  public function listEntries(int $assignment, int $after = 0, int $limit = 50): array {
    if ($after < 0 || $limit < 1 || $limit > 100) {
      throw new \InvalidArgumentException('Use a bounded private time page.');
    }
    return $this->scope(function () use ($assignment, $after, $limit): array {
      $actor = $this->environment->actor('record');
      $this->serialize();
      $work = $this->assignment($assignment, $actor, 'contributor');
      $ids = $this->entities->getStorage('agency_time_entry')->getQuery()->accessCheck(FALSE)
        ->condition('tenant_uuid', $actor->tenant)->condition('person_uuid', $actor->person)
        ->condition('assignment_uuid', $work->uuid())->condition('id', $after, '>')
        ->sort('id')->range(0, $limit)->execute();
      $result = [];
      foreach ($ids as $id) {
        $record = $this->ownEntry((int) $id, $actor);
        $result[] = $this->timeProjection($record, $actor);
      }
      $this->assignment($assignment, $actor, 'contributor');
      $this->sameActor($actor, 'record');
      return $result;
    });
  }

  /**
   * Generic entity persistence never carries command authority.
   */
  public function assertWriting(TimeRecord $record): void {
    if ($record !== $this->writing || !$this->database->inTransaction()) {
      throw new \LogicException('Use the authorized Agency time command service.');
    }
  }

  /**
   * Owns current reads, a durable global writer fence, retry and evidence.
   */
  private function command(string $operation, string $key, array $input, string $permission, \Closure $guard, \Closure $mutation): array {
    return $this->scope(function () use ($operation, $key, $input, $permission, $guard, $mutation): array {
      $actor = $this->environment->actor($permission);
      $this->serialize();
      $session = new TimeCommandSession($this->database, 'agency_time_command',
        fn() => $this->serialize(), fn() => $this->resetCaches());
      $boundInput = ['tenant' => $actor->tenant, 'person' => $actor->person, 'input' => $input];
      $receipt = $session->run($operation, $key, $boundInput,
        function () use ($permission, $guard, $actor): int {
          $this->sameActor($actor, $permission);
          $guard($actor);
          $this->sameActor($actor, $permission);
          return $actor->uid;
        }, function () use ($mutation, $guard, $permission, $actor): array {
          $result = $mutation($actor);
          $this->sameActor($actor, $permission);
          $guard($actor);
          $this->sameActor($actor, $permission);
          return $result;
        });
      $this->assertCommandReceipt($operation, $receipt, $actor);
      if ($this->environment instanceof TimeCommandCompletionInterface) {
        $readReceipt = fn() => $this->database->select('agency_time_command', 'c')->fields('c')
          ->condition('actor', $actor->uid)->condition('operation', $operation)->condition('retry_key', $key)
          ->execute()->fetchAssoc();
        $retained = $readReceipt();
        $this->environment->complete($operation, $key, $receipt);
        $this->sameActor($actor, $permission);
        $guard($actor);
        $this->sameActor($actor, $permission);
        if (!$retained || $readReceipt() !== $retained) {
          throw new ConflictHttpException('Required completion changed the native retry receipt.');
        }
      }
      return $receipt;
    });
  }

  /**
   * Shared scope refuses callback drift, reentrancy and lost root transactions.
   */
  private function scope(\Closure $operation): array {
    if ($this->database->inTransaction()) {
      throw new \LogicException('Native time operations require an owned root transaction.');
    }
    $this->written = [];
    $this->history = [];
    $this->fieldChecks = [];
    $this->retainedChecks = [];
    $this->retainedActors = [];
    $this->invoiceClaimChecks = [];
    $this->statementMembershipChecks = [];
    try {
      return CurrentReadScope::run($this->database, function () use ($operation): array {
        $result = $operation();
        foreach ($this->retainedChecks as $check) {
          $check();
        }
        foreach ($this->retainedActors as [$actor, $permission]) {
          if ($this->environment->actor($permission) != $actor) {
            throw new AccessDeniedHttpException();
          }
        }
        foreach ($this->fieldChecks as [$record, $names, $actor, $operation]) {
          $this->assertTimeFields($record, $names, $actor, $operation, FALSE);
        }
        $this->assertInvoiceClaimChecks();
        $this->assertStatementMembershipChecks();
        foreach ($this->written as [$type, $id, $revision, $snapshot]) {
          if ($this->stored($type, $id, $revision) !== $snapshot) {
            throw new ConflictHttpException('Time records changed during required evidence.');
          }
        }
        foreach ($this->history as [$type, $id, $snapshot]) {
          if ($this->history($type, $id) !== $snapshot) {
            throw new ConflictHttpException('Time history changed during required evidence.');
          }
        }
        return $result;
      }, TRUE);
    }
    catch (\Throwable $error) {
      $this->resetCaches();
      throw $error;
    }
    finally {
      $this->written = [];
      $this->history = [];
      $this->fieldChecks = [];
      $this->retainedChecks = [];
      $this->retainedActors = [];
      $this->invoiceClaimChecks = [];
      $this->statementMembershipChecks = [];
    }
  }

  /**
   * The installed singleton row remains locked through root commit/rollback.
   */
  private function serialize(): void {
    $query = $this->database->select('agency_time_mutex', 'm')->fields('m', ['id']);
    $query->condition('id', 1)->forUpdate();
    $value = $query->execute()->fetchField();
    if ((int) $value !== 1) {
      throw new \LogicException('Agency time serialization is unavailable.');
    }
  }

  /**
   * Freshly loads a private current record under its tenant boundary.
   */
  private function load(string $type, int $id, TimeActor $actor): TimeRecord {
    if ($id < 1) {
      throw new AccessDeniedHttpException();
    }
    $storage = $this->entities->getStorage($type);
    $storage->resetCache([$id]);
    $record = $storage->load($id);
    if (!$record instanceof TimeRecord || $record->get('tenant_uuid')->value !== $actor->tenant) {
      throw new AccessDeniedHttpException();
    }
    $revision = (int) $record->getRevisionId();
    $this->history[$type . ':' . $id] ??= [$type, $id, $this->history($type, $id)];
    $this->written[$type . ':' . $id] ??= [$type, $id, $revision, $this->stored($type, $id, $revision)];
    return clone $record;
  }

  /**
   * Resolves a same-tenant reference without treating it as an access grant.
   */
  private function byUuid(string $type, string $uuid, TimeActor $actor): TimeRecord {
    $ids = $this->entities->getStorage($type)->getQuery()->accessCheck(FALSE)
      ->condition('uuid', $uuid)->condition('tenant_uuid', $actor->tenant)->range(0, 2)->execute();
    if (count($ids) !== 1) {
      throw new AccessDeniedHttpException();
    }
    return $this->load($type, (int) reset($ids), $actor);
  }

  /**
   * Closed work cannot gain a new assignment or record.
   */
  private function engagement(int $id, TimeActor $actor): TimeRecord {
    $record = $this->load('agency_engagement', $id, $actor);
    if ($record->get('status')->value !== 'active') {
      throw new AccessDeniedHttpException();
    }
    return $record;
  }

  /**
   * Checks the current work container behind an assignment.
   */
  private function workForAssignment(TimeRecord $assignment, TimeActor $actor): TimeRecord {
    $work = $this->byUuid('agency_engagement', $assignment->get('engagement_uuid')->value, $actor);
    return $this->engagement((int) $work->id(), $actor);
  }

  /**
   * Allows corrections and timer completion after new work is closed.
   */
  private function assertOpenForNewTime(TimeRecord $engagement): void {
    if ($engagement->get('commercial_state')->value !== 'open') {
      throw new ConflictHttpException('This engagement is closed to new time.');
    }
  }

  /**
   * Fresh explicit own capability; permission alone never replaces assignment.
   */
  private function assignment(int $id, TimeActor $actor, string $capability): TimeRecord {
    $record = $this->load('agency_assignment', $id, $actor);
    if ($record->get('person_uuid')->value !== $actor->person
      || $record->get('capability')->value !== $capability) {
      throw new AccessDeniedHttpException();
    }
    $this->assertAssignmentAuthority($record, $actor);
    $this->workForAssignment($record, $actor);
    $this->environment->person($actor->tenant, $actor->person, $capability);
    return $record;
  }

  /**
   * Resolves own entry and its still-current contributor capability.
   */
  private function ownEntry(int $id, TimeActor $actor): TimeRecord {
    $record = $this->load('agency_time_entry', $id, $actor);
    if ($record->get('person_uuid')->value !== $actor->person) {
      throw new AccessDeniedHttpException();
    }
    $assignment = $this->byUuid('agency_assignment', $record->get('assignment_uuid')->value, $actor);
    $this->assignment((int) $assignment->id(), $actor, 'contributor');
    return $record;
  }

  /**
   * Timers retain current contributor scope independently of stored state.
   */
  private function ownTimer(int $id, TimeActor $actor): TimeRecord {
    $record = $this->load('agency_time_session', $id, $actor);
    if ($record->get('person_uuid')->value !== $actor->person) {
      throw new AccessDeniedHttpException();
    }
    $assignment = $this->byUuid('agency_assignment', $record->get('assignment_uuid')->value, $actor);
    $this->assignment((int) $assignment->id(), $actor, 'contributor');
    return $record;
  }

  /**
   * Review permission never replaces an accepted engagement-scoped assignment.
   */
  private function reviewable(int $id, TimeActor $actor): TimeRecord {
    $submission = $this->load('agency_time_submission', $id, $actor);
    if ($submission->get('person_uuid')->value === $actor->person) {
      throw new AccessDeniedHttpException();
    }
    $contributor = $this->byUuid('agency_assignment', $submission->get('assignment_uuid')->value, $actor);
    if ($contributor->get('person_uuid')->value !== $submission->get('person_uuid')->value
      || $contributor->get('capability')->value !== 'contributor') {
      throw new AccessDeniedHttpException();
    }
    $work = $this->workForAssignment($contributor, $actor);
    $this->reviewerForWork($work, $actor);
    return $submission;
  }

  /**
   * Requires an explicit accepted reviewer capability on this exact work.
   */
  private function reviewerForWork(TimeRecord $work, TimeActor $actor): void {
    $ids = $this->entities->getStorage('agency_assignment')->getQuery()->accessCheck(FALSE)
      ->condition('tenant_uuid', $actor->tenant)->condition('engagement_uuid', $work->uuid())
      ->condition('person_uuid', $actor->person)->condition('capability', 'reviewer')
      ->condition('status', ['accepted', 'retained_active'], 'IN')->range(0, 2)->execute();
    if (count($ids) !== 1) {
      throw new AccessDeniedHttpException();
    }
    $this->assignment((int) reset($ids), $actor, 'reviewer');
  }

  /**
   * Evaluates participant_ready_for_assignment inside the acceptance write.
   *
   * Readiness is computed now with the credential rows it reads locked
   * until this transaction ends, and never stored. Without the workforce
   * readiness query the criterion cannot report ready, so acceptance fails
   * closed.
   */
  private function assertReady(TimeRecord $assignment, TimeActor $actor): void {
    $result = $this->readiness?->lockedReadinessFor($actor->person, $assignment)
      ?? ['ready' => FALSE, 'reasons' => [['requirement' => 'readiness', 'kind' => 0, 'state' => 'unavailable']]];
    if ($result['ready'] !== TRUE) {
      throw new AssignmentNotReady($result['reasons']);
    }
  }

  /**
   * Requires published terms of the shipped credential kind vocabulary.
   *
   * @param list<int> $kinds
   *   Term ids.
   */
  private function assertCredentialKinds(array $kinds): void {
    if ($kinds === []) {
      return;
    }
    if (!$this->entities->hasDefinition('taxonomy_term')) {
      throw new ConflictHttpException('Credential kinds are unavailable.');
    }
    $storage = $this->entities->getStorage('taxonomy_term');
    $storage->resetCache($kinds);
    $terms = $storage->loadMultiple($kinds);
    foreach ($kinds as $kind) {
      $term = $terms[$kind] ?? NULL;
      if ($term === NULL || $term->bundle() !== Assignment::KIND_VOCABULARY
        || !$term instanceof EntityPublishedInterface || !$term->isPublished()) {
        throw new \InvalidArgumentException('Use published credential kinds.');
      }
    }
  }

  /**
   * Expected revisions and states prevent stale or terminal edits.
   */
  private function expected(TimeRecord $record, int $revision, string $state): void {
    if ($revision < 1 || (int) $record->getRevisionId() !== $revision || $record->get('status')->value !== $state) {
      throw new ConflictHttpException('Time record changed. Reload its current version.');
    }
  }

  /**
   * Creates only native records with tenant supplied by current authority.
   */
  private function create(string $type, TimeActor $actor, array $values): TimeRecord {
    $record = $this->entities->getStorage($type)->create(['tenant_uuid' => $actor->tenant] + $values);
    if (!$record instanceof TimeRecord) {
      throw new \LogicException('Private time provider is unavailable.');
    }
    return $record;
  }

  /**
   * Saves one new revision and its minimized required evidence atomically.
   */
  private function save(TimeRecord $record, TimeActor $actor, string $operation): array {
    $this->assertTimeFieldChanges($record, $actor);
    $record->setNewRevision(TRUE);
    $record->setRevisionUserId($actor->uid);
    $record->setRevisionCreationTime($this->clock->getCurrentTime());
    $this->writing = $record;
    try {
      $record->save();
    }
    finally {
      $this->writing = NULL;
    }
    $receipt = $this->receipt($record);
    $type = $record->getEntityTypeId();
    $this->written[$type . ':' . $receipt['id']] = [
      $type, $receipt['id'], $receipt['revision'],
      $this->stored($type, $receipt['id'], $receipt['revision']),
    ];
    $history_key = $type . ':' . $receipt['id'];
    $this->history[$history_key] ??= [$type, $receipt['id'], []];
    $this->history[$history_key][2][$receipt['revision']] = $this->stored($type, $receipt['id'], $receipt['revision'])[1];
    ksort($this->history[$history_key][2]);
    $this->environment->evidence($operation, $receipt + [
      'entity_type' => $record->getEntityTypeId(),
      'actor' => $actor->uid,
    ]);
    return $receipt;
  }

  /**
   * Captures both default and historical rows under the owned writer fence.
   */
  private function stored(string $type, int $id, int $revision): array {
    $definition = $this->entities->getDefinition($type);
    $base = $this->database->select($definition->getBaseTable(), 'r')->fields('r')
      ->condition($definition->getKey('id'), $id)->execute()->fetchAssoc();
    $history = $this->database->select($definition->getRevisionTable(), 'r')->fields('r')
      ->condition($definition->getKey('revision'), $revision)->execute()->fetchAssoc();
    if (!$base || !$history) {
      throw new ConflictHttpException('Private time persistence is incomplete.');
    }
    $snapshot = [$base, $history];
    // Multi-value fields, such as credential requirements, live in their own
    // revision tables and must not change during required evidence either.
    $storage = $this->entities->getStorage($type);
    $mapping = $storage instanceof SqlContentEntityStorage ? $storage->getTableMapping() : NULL;
    if ($mapping instanceof DefaultTableMapping) {
      foreach ($mapping->getDedicatedTableNames() as $table) {
        $rows = $this->database->select($table, 'd')->fields('d')
          ->condition('revision_id', $revision)->orderBy('delta')->execute()->fetchAll();
        $snapshot[$table] = array_map(static fn(object $row): array => (array) $row, $rows);
      }
    }
    return $snapshot;
  }

  /**
   * Reads every retained revision, including revisions not selected for a read.
   */
  private function history(string $type, int $id): array {
    $definition = $this->entities->getDefinition($type);
    $rows = $this->database->select($definition->getRevisionTable(), 'r')->fields('r')
      ->condition($definition->getKey('id'), $id)->orderBy($definition->getKey('revision'))
      ->execute()->fetchAllAssoc($definition->getKey('revision'));
    return array_map(static fn(object $row): array => (array) $row, $rows);
  }

  /**
   * Command receipts never contain financial or private text fields.
   */
  private function receipt(TimeRecord $record): array {
    return ['id' => (int) $record->id(), 'uuid' => $record->uuid(), 'revision' => (int) $record->getRevisionId()];
  }

  /**
   * Effects cannot commit after the current authenticated identity changes.
   */
  private function sameActor(TimeActor $actor, string $permission): void {
    if ($this->retainedChecks) {
      $this->retainedActors[$actor->uid . ':' . $permission] = [$actor, $permission];
    }
    if ($this->environment->actor($permission) != $actor) {
      throw new AccessDeniedHttpException();
    }
  }

  /**
   * Failed transactions cannot leave rolled-back entities in static caches.
   */
  private function resetCaches(): void {
    foreach (self::TYPES as $type) {
      $this->entities->getStorage($type)->resetCache();
    }
  }

}
