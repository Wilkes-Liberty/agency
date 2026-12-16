<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Bounded native projections keep current authority separate from history.
 */
trait TimeReads {

  /**
   * Explicit fields only: never serialize linked entities or private internals.
   */
  private const READ_FIELDS = [
    'agency_engagement' => [
      'organization_uuid', 'status', 'title', 'commercial_kind',
      'commercial_state', 'default_billable',
    ],
    'agency_assignment' => ['engagement_uuid', 'person_uuid', 'capability', 'status'],
    'agency_time_entry' => [
      'assignment_uuid', 'person_uuid', 'status', 'seconds', 'billable',
      'entry_date', 'timezone', 'input_mode', 'started_at', 'ended_at',
      'note', 'public_summary', 'task_label',
    ],
    'agency_time_submission' => [
      'assignment_uuid', 'person_uuid', 'status', 'period_start', 'period_end',
      'entry_revisions', 'reviewer_uuid', 'reviewed_at',
      'period_basis', 'week_start', 'return_reason',
    ],
    'agency_time_session' => [
      'assignment_uuid', 'person_uuid', 'status', 'started_at', 'ended_at',
      'entry_uuid', 'entry_revision', 'timezone', 'stop_reason',
    ],
  ];

  /**
   * Rechecks current authority before returning a verified original receipt.
   *
   * The adapter proves the original command arguments, population and revision
   * mapping. An empty admission means the key has no retained owner.
   */
  public function retainedCommandReceipt(string $operation, \Closure $admit): array {
    $permission = match ($operation) {
      'engagement_created', 'assignment_offered' => 'coordinate',
      'entry_created', 'timer_opened', 'timer_stopped' => 'record',
      default => throw new \InvalidArgumentException('Unsupported retained command.'),
    };
    return $this->timeRead($permission, function (TimeActor $actor) use ($operation, $admit): array {
      $pin = $admit($actor);
      if ($pin === []) {
        return [];
      }
      foreach (['source', 'target'] as $side) {
        $identity = $pin[$side] ?? NULL;
        if (!is_array($identity) || array_keys($identity) !== ['id', 'uuid', 'revision']
          || !is_int($identity['id']) || $identity['id'] < 1 || !is_int($identity['revision']) || $identity['revision'] < 1
          || !is_string($identity['uuid']) || !Uuid::isValid($identity['uuid'])) {
          throw new ConflictHttpException('Invalid retained command receipt.');
        }
      }
      $check = function () use ($pin, $operation, $actor, $admit): void {
        if ($admit($actor) !== $pin) {
          throw new ConflictHttpException('Retained command receipt changed.');
        }
        $target = $pin['target'];
        $record = match ($operation) {
          'engagement_created' => $this->workForRead($target['id'], $actor, 'coordinate'),
          'assignment_offered' => $this->assignmentForRead($target['id'], $actor, 'coordinate'),
          'entry_created' => $this->ownEntry($target['id'], $actor),
          'timer_opened' => $this->ownTimer($target['id'], $actor),
          'timer_stopped' => $this->timerOwner($target['id'], $actor),
        };
        $record = $this->readRevision($record, $target['revision']);
        if ($this->receipt($record) !== $target) {
          throw new ConflictHttpException('Retained command target changed.');
        }
        $this->assertTimeFields($record, ['id', 'uuid', 'revision_id'], $actor);
      };
      $this->retainedChecks[] = $check;
      return $pin['source'];
    });
  }

  /**
   * Reads an inspected work version under explicit current scope.
   */
  public function readEngagement(int $id, ?int $revision = NULL, string $scope = 'coordinate'): array {
    return $this->timeRead($this->readPermission($scope), function (TimeActor $actor) use ($id, $revision, $scope): array {
      $current = $this->workForRead($id, $actor, $scope);
      return $this->timeProjection($this->readRevision($current, $revision), $actor);
    });
  }

  /**
   * Lists only same-tenant work admitted by the requested current scope.
   */
  public function listEngagements(int $after = 0, int $limit = 50, string $scope = 'coordinate'): array {
    $this->readPage($after, $limit);
    return $this->timeRead($this->readPermission($scope), fn(TimeActor $actor): array => $this->engagementPage($actor, $after, $limit, $scope));
  }

  /**
   * Collects engagement projections inside an authorized read.
   */
  private function engagementPage(TimeActor $actor, int $after, int $limit, string $scope, bool $activeOnly = FALSE): array {
    $query = $this->database->select('agency_engagement', 'w')->fields('w', ['id'])
      ->condition('w.tenant_uuid', $actor->tenant);
    if ($activeOnly) {
      $query->condition('w.status', 'active');
    }
    if ($scope !== 'coordinate') {
      $query->innerJoin('agency_assignment', 'a', 'a.engagement_uuid = w.uuid AND a.tenant_uuid = w.tenant_uuid');
      $query->condition('a.person_uuid', $actor->person)->condition('a.capability', $this->readCapability($scope))
        ->condition('a.status', ['accepted', 'retained_active'], 'IN')->condition('w.status', 'active')->distinct();
    }
    $result = [];
    foreach ($this->pageIds($query, 'w', $after, $limit) as $id) {
      $result[] = $this->timeProjection($this->workForRead($id, $actor, $scope), $actor);
    }
    return $result;
  }

  /**
   * Coordinators or the intended current person may inspect assignment history.
   */
  public function readAssignment(int $id, ?int $revision = NULL, string $scope = 'coordinate'): array {
    return $this->timeRead($this->readPermission($scope), function (TimeActor $actor) use ($id, $revision, $scope): array {
      $current = $this->assignmentForRead($id, $actor, $scope);
      return $this->assignmentProjection($this->readRevision($current, $revision), $actor);
    });
  }

  /**
   * Bounded own offers do not imply accepted recording or review capability.
   */
  public function listAssignments(int $engagement, ?string $capability = NULL, int $after = 0, int $limit = 50, string $scope = 'coordinate'): array {
    $this->readPage($after, $limit);
    if ($capability !== NULL && !in_array($capability, ['contributor', 'reviewer'], TRUE)) {
      throw new \InvalidArgumentException('Unknown assignment capability.');
    }
    return $this->timeRead($this->readPermission($scope), function (TimeActor $actor) use ($engagement, $capability, $after, $limit, $scope): array {
      $work = $this->load('agency_engagement', $engagement, $actor);
      $query = $this->database->select('agency_assignment', 'a')->fields('a', ['id'])
        ->condition('a.tenant_uuid', $actor->tenant)->condition('a.engagement_uuid', $work->uuid());
      if ($capability !== NULL) {
        $query->condition('a.capability', $capability);
      }
      if ($scope !== 'coordinate') {
        $query->condition('a.person_uuid', $actor->person)->condition('a.capability', $this->readCapability($scope))
          ->condition('a.status', ['offered', 'accepted', 'retained_active'], 'IN');
        $admission = clone $query;
        if (!(int) $admission->countQuery()->execute()->fetchField()) {
          throw new AccessDeniedHttpException();
        }
      }
      $result = [];
      foreach ($this->pageIds($query, 'a', $after, $limit) as $id) {
        $result[] = $this->assignmentProjection($this->assignmentForRead($id, $actor, $scope), $actor);
      }
      return $result;
    });
  }

  /**
   * Discovers only the intended participant's current offers across work.
   */
  public function listOwnAssignmentOffers(int $after = 0, int $limit = 50, ?string $capability = NULL): array {
    $this->readPage($after, $limit);
    if ($capability !== NULL && !in_array($capability, ['contributor', 'reviewer'], TRUE)) {
      throw new \InvalidArgumentException('Unknown assignment capability.');
    }
    return $this->timeRead('participate', function (TimeActor $actor) use ($after, $limit, $capability): array {
      $query = $this->database->select('agency_assignment', 'a')->fields('a', ['id'])
        ->condition('a.tenant_uuid', $actor->tenant)->condition('a.person_uuid', $actor->person)
        ->condition('a.status', 'offered');
      $query->innerJoin('agency_engagement', 'w', 'w.uuid = a.engagement_uuid AND w.tenant_uuid = a.tenant_uuid');
      $query->condition('w.status', 'active');
      if ($capability !== NULL) {
        $query->condition('a.capability', $capability);
      }
      $result = [];
      foreach ($this->pageIds($query, 'a', $after, $limit) as $id) {
        $record = $this->load('agency_assignment', $id, $actor);
        $scope = $record->get('capability')->value;
        if (!in_array($scope, ['contributor', 'reviewer'], TRUE) || $record->get('status')->value !== 'offered') {
          throw new ConflictHttpException('Assignment offer changed.');
        }
        $record = $this->assignmentForRead($id, $actor, $scope);
        $work = $this->workForAssignment($record, $actor);
        $this->assertTimeFields($work, ['id', 'uuid', 'revision_id', 'title'], $actor);
        $result[] = $this->timeProjection($record, $actor) + [
          'engagement' => $this->receipt($work) + ['title' => $work->get('title')->value],
        ];
      }
      return $result;
    });
  }

  /**
   * Historical submission pins retain current own or assigned-reviewer access.
   */
  public function readSubmission(int $id, ?int $revision = NULL, ?bool $review = FALSE): array {
    if ($review === NULL) {
      return $this->scope(function () use ($id, $revision): array {
        $actor = $this->environment->actor('participate');
        $this->serialize();
        $record = $this->load('agency_time_submission', $id, $actor);
        $review = $record->get('person_uuid')->value !== $actor->person;
        $permission = $review ? 'review' : 'record';
        $this->sameActor($actor, $permission);
        $current = $this->submissionForRead($id, $actor, $review);
        $result = $this->submissionProjection($this->readRevision($current, $revision), $actor, TRUE);
        $this->sameActor($actor, $permission);
        $this->submissionForRead($id, $actor, $review);
        $this->sameActor($actor, 'participate');
        return $result;
      });
    }
    return $this->timeRead($review ? 'review' : 'record', function (TimeActor $actor) use ($id, $revision, $review): array {
      $current = $this->submissionForRead($id, $actor, $review);
      return $this->submissionProjection($this->readRevision($current, $revision), $actor, TRUE);
    });
  }

  /**
   * Reads selected detail and a revision cursor page under one route scope.
   */
  public function submissionHistory(int $id, bool $review, ?int $revision = NULL, int $after = 0, int $limit = 50): array {
    $this->readPage($after, $limit);
    return $this->timeRead($review ? 'review' : 'record', function (TimeActor $actor) use ($id, $review, $revision, $after, $limit): array {
      $current = $this->submissionForRead($id, $actor, $review);
      $this->assertTimeFields($current, ['revision_id'], $actor);
      $detail = $this->submissionProjection($this->readRevision($current, $revision), $actor, TRUE);
      $versions = $this->database->select('agency_time_submission_revision', 'r')
        ->fields('r', ['revision_id'])->condition('id', $id)->condition('revision_id', $after, '>')
        ->orderBy('revision_id')->range(0, $limit + 1)->execute()->fetchCol();
      $history = [];
      foreach ($versions as $version) {
        $record = $this->readRevision($current, (int) $version);
        $this->assertTimeFields($record, ['revision_id', 'status'], $actor);
        $history[] = ['revision' => (int) $version, 'status' => $record->get('status')->value];
      }
      $next = NULL;
      if (count($history) > $limit) {
        array_pop($history);
        $next = $history[$limit - 1]['revision'];
      }
      return [
        'detail' => $detail,
        'current_revision' => (int) $current->getRevisionId(),
        'history' => $history,
        'next' => $next,
      ];
    });
  }

  /**
   * Lists submissions under own or explicit engagement reviewer assignments.
   */
  public function listSubmissions(?int $engagement = NULL, bool $review = FALSE, int $after = 0, int $limit = 50): array {
    $this->readPage($after, $limit);
    return $this->timeRead($review ? 'review' : 'record', fn(TimeActor $actor): array => $this->submissionPage($actor, $engagement, $review, $after, $limit));
  }

  /**
   * Applies the civil-week filter before taking the requested page.
   */
  private function submissionPage(TimeActor $actor, ?int $engagement, bool $review, int $after, int $limit, bool $civilOnly = FALSE, ?string $week = NULL): array {
    $query = $this->database->select('agency_time_submission', 's')->fields('s', ['id'])
      ->condition('s.tenant_uuid', $actor->tenant);
    $query->innerJoin('agency_assignment', 'a', 'a.uuid = s.assignment_uuid AND a.tenant_uuid = s.tenant_uuid AND a.person_uuid = s.person_uuid');
    $query->innerJoin('agency_engagement', 'w', 'w.uuid = a.engagement_uuid AND w.tenant_uuid = a.tenant_uuid');
    $query->condition('w.status', 'active')->condition('a.capability', 'contributor');
    if ($civilOnly) {
      $query->condition('s.period_basis', 'civil_week');
      if ($week !== NULL) {
        $query->condition('s.week_start', $week);
      }
    }
    if ($engagement !== NULL) {
      $work = $this->workForRead($engagement, $actor, $review ? 'reviewer' : 'contributor');
      $query->condition('w.uuid', $work->uuid());
    }
    if ($review) {
      $query->innerJoin('agency_assignment', 'r', 'r.engagement_uuid = w.uuid AND r.tenant_uuid = w.tenant_uuid');
      $query->condition('r.person_uuid', $actor->person)->condition('r.capability', 'reviewer')
        ->condition('r.status', ['accepted', 'retained_active'], 'IN')->condition('s.person_uuid', $actor->person, '<>')->distinct();
    }
    else {
      $query->condition('s.person_uuid', $actor->person)->condition('a.status', ['accepted', 'retained_active'], 'IN');
    }
    $result = [];
    foreach ($this->pageIds($query, 's', $after, $limit) as $id) {
      $result[] = $this->submissionProjection($this->submissionForRead($id, $actor, $review), $actor);
    }
    return $result;
  }

  /**
   * Returns the own open timer, or an explicit retained timer when selected.
   */
  public function readOwnTimer(?int $id = NULL, ?int $revision = NULL): ?array {
    if ($revision !== NULL && $id === NULL) {
      throw new \InvalidArgumentException('A retained timer revision requires its explicit ID.');
    }
    $result = $this->timeRead('record', function (TimeActor $actor) use ($id, $revision): array {
      if ($id === NULL) {
        $ids = $this->ownTimerQuery($actor)->condition('s.status', 'open')->range(0, 2)->execute()->fetchCol();
        if (count($ids) > 1) {
          throw new ConflictHttpException('Multiple current timers require recovery.');
        }
        if (!$ids) {
          return [];
        }
        $id = (int) reset($ids);
      }
      return [$this->timerProjection($this->readRevision($this->timerOwner($id, $actor), $revision), $actor)];
    });
    return $result[0] ?? NULL;
  }

  /**
   * Retained sessions remain bounded and owner-protected after assignment loss.
   */
  public function listOwnTimers(int $after = 0, int $limit = 50): array {
    $this->readPage($after, $limit);
    return $this->timeRead('record', function (TimeActor $actor) use ($after, $limit): array {
      $result = [];
      foreach ($this->pageIds($this->ownTimerQuery($actor), 's', $after, $limit) as $id) {
        $result[] = $this->timerProjection($this->timerOwner($id, $actor), $actor);
      }
      return $result;
    });
  }

  /**
   * Keeps installation authority before the native mutex in one owned scope.
   */
  private function timeRead(string $permission, \Closure $read): array {
    return $this->scope(function () use ($permission, $read): array {
      $actor = $this->environment->actor($permission);
      $this->serialize();
      $result = $read($actor);
      $this->sameActor($actor, $permission);
      return $result;
    });
  }

  /**
   * Read scopes are explicit; absence of one permission never selects another.
   */
  private function readPermission(string $scope): string {
    return match ($scope) {
      'coordinate' => 'coordinate',
      'contributor' => 'record',
      'reviewer' => 'review',
      'publish', 'invoice' => $scope,
      default => throw new \InvalidArgumentException('Unknown time read scope.'),
    };
  }

  /**
   * Commercial read permissions still require the existing reviewer assignment.
   */
  private function readCapability(string $scope): string {
    return in_array($scope, ['publish', 'invoice'], TRUE) ? 'reviewer' : $scope;
  }

  /**
   * Current assignments, not historical links, authorize an assigned work read.
   */
  private function workForRead(int $id, TimeActor $actor, string $scope): TimeRecord {
    $work = $this->load('agency_engagement', $id, $actor);
    if ($scope !== 'coordinate') {
      $ids = $this->entities->getStorage('agency_assignment')->getQuery()->accessCheck(FALSE)
        ->condition('tenant_uuid', $actor->tenant)->condition('engagement_uuid', $work->uuid())
        ->condition('person_uuid', $actor->person)->condition('capability', $this->readCapability($scope))
        ->condition('status', ['accepted', 'retained_active'], 'IN')->range(0, 2)->execute();
      if (count($ids) !== 1) {
        throw new AccessDeniedHttpException();
      }
      $this->assignment((int) reset($ids), $actor, $this->readCapability($scope));
    }
    return $work;
  }

  /**
   * Own offers may be inspected but cannot confer recording/review authority.
   */
  private function assignmentForRead(int $id, TimeActor $actor, string $scope): TimeRecord {
    $assignment = $this->load('agency_assignment', $id, $actor);
    $this->workForAssignment($assignment, $actor);
    if ($assignment->get('status')->value === 'retained_active') {
      $this->assertRetainedAssignment($assignment, $actor);
    }
    if ($scope !== 'coordinate') {
      if ($assignment->get('person_uuid')->value !== $actor->person || $assignment->get('capability')->value !== $this->readCapability($scope)
        || !in_array($assignment->get('status')->value, ['offered', 'accepted', 'retained_active'], TRUE)) {
        throw new AccessDeniedHttpException();
      }
      $this->environment->person($actor->tenant, $actor->person, $this->readCapability($scope));
    }
    return $assignment;
  }

  /**
   * Own submission history needs the current accepted contributor assignment.
   */
  private function submissionForRead(int $id, TimeActor $actor, bool $review): TimeRecord {
    if ($review) {
      return $this->reviewable($id, $actor);
    }
    $submission = $this->load('agency_time_submission', $id, $actor);
    if ($submission->get('person_uuid')->value !== $actor->person) {
      throw new AccessDeniedHttpException();
    }
    $assignment = $this->byUuid('agency_assignment', $submission->get('assignment_uuid')->value, $actor);
    $this->assignment((int) $assignment->id(), $actor, 'contributor');
    return $submission;
  }

  /**
   * Assignment selectors use the verified native work ID, never ID equivalence.
   */
  private function assignmentProjection(TimeRecord $assignment, TimeActor $actor): array {
    $result = $this->timeProjection($assignment, $actor);
    $work = $this->byUuid('agency_engagement', $assignment->get('engagement_uuid')->value, $actor);
    $this->assertTimeFields($work, ['id'], $actor);
    return $result + ['engagement' => (int) $work->id()];
  }

  /**
   * Checks every retained member pin before disclosing submission lineage.
   */
  private function submissionProjection(TimeRecord $submission, TimeActor $actor, bool $includeMembers = FALSE): array {
    $result = $this->timeProjection($submission, $actor);
    $assignment = $this->byUuid('agency_assignment', $submission->get('assignment_uuid')->value, $actor);
    $work = $this->byUuid('agency_engagement', $assignment->get('engagement_uuid')->value, $actor);
    $this->assertTimeFields($work, ['id'], $actor);
    $result['engagement'] = (int) $work->id();
    $pins = $result['entry_revisions'];
    if ($includeMembers) {
      $result['entries'] = [];
    }
    if (!is_array($pins) || !array_is_list($pins) || !$pins || count($pins) > 100) {
      throw new ConflictHttpException('Invalid retained submission pins.');
    }
    $seen = [];
    foreach ($pins as $pin) {
      if (!is_array($pin) || count($pin) !== 3 || array_diff(array_keys($pin), ['id', 'uuid', 'revision'])
        || !is_int($pin['id'] ?? NULL) || !is_int($pin['revision'] ?? NULL)
        || !is_string($pin['uuid'] ?? NULL) || isset($seen[$pin['id']])) {
        throw new ConflictHttpException('Invalid retained submission pins.');
      }
      $seen[$pin['id']] = TRUE;
      $current = $this->load('agency_time_entry', $pin['id'], $actor);
      $entry = $this->readRevision($current, $pin['revision']);
      if ($entry->uuid() !== $pin['uuid']
        || $entry->get('person_uuid')->value !== $submission->get('person_uuid')->value
        || $entry->get('assignment_uuid')->value !== $submission->get('assignment_uuid')->value) {
        throw new ConflictHttpException('Submission member identity changed.');
      }
      if ($entry->get('status')->value === 'retained_source') {
        $this->assertRetainedHistory('submission', $submission, $entry, $actor);
      }
      elseif ($entry->get('status')->value !== 'submitted') {
        throw new ConflictHttpException('Submission member state changed.');
      }
      $this->assertTimeFields($entry, ['id', 'uuid', 'revision_id'], $actor);
      if ($includeMembers) {
        $result['entries'][] = $this->timeProjection($entry, $actor);
      }
    }
    return $result;
  }

  /**
   * A historical version may not substitute another retained identity.
   */
  private function readRevision(TimeRecord $current, ?int $revision): TimeRecord {
    if ($revision === NULL) {
      return $current;
    }
    $storage = $this->entities->getStorage($current->getEntityTypeId());
    if (!$storage instanceof RevisionableStorageInterface) {
      throw new \LogicException('Private time revision storage is unavailable.');
    }
    $record = $revision > 0 ? $storage->loadRevision($revision) : NULL;
    if (!$record instanceof TimeRecord || $record->id() !== $current->id() || $record->uuid() !== $current->uuid()
      || $record->get('tenant_uuid')->value !== $current->get('tenant_uuid')->value) {
      throw new AccessDeniedHttpException();
    }
    foreach (['person_uuid', 'assignment_uuid', 'engagement_uuid', 'capability'] as $field) {
      if ($record->hasField($field) && $record->get($field)->value !== $current->get($field)->value) {
        throw new AccessDeniedHttpException();
      }
    }
    return $record;
  }

  /**
   * Projects declared scalar fields without entity or account expansion.
   */
  private function timeProjection(TimeRecord $record, TimeActor $actor): array {
    if ($record->getEntityTypeId() === 'agency_assignment' && $record->get('status')->value === 'retained_active') {
      $this->assertRetainedAssignment($record, $actor);
    }
    $this->assertTimeFields($record, array_merge(['id', 'uuid', 'revision_id'], self::READ_FIELDS[$record->getEntityTypeId()]), $actor);
    $result = $this->receipt($record);
    foreach (self::READ_FIELDS[$record->getEntityTypeId()] as $name) {
      $field = $record->get($name);
      $value = $field->value;
      $result[$name] = match (TRUE) {
        $value === NULL => NULL,
        $name === 'entry_revisions' => json_decode($value, TRUE, 16, JSON_THROW_ON_ERROR),
        in_array($field->getFieldDefinition()->getType(), ['integer', 'timestamp'], TRUE) => (int) $value,
        $field->getFieldDefinition()->getType() === 'boolean' => (bool) $value,
        default => (string) $value,
      };
    }
    $authored = match ($record->getEntityTypeId()) {
      'agency_engagement' => ['title'],
      'agency_time_entry' => ['note', 'public_summary', 'task_label'],
      'agency_time_submission' => ['return_reason'],
      default => [],
    };
    $result['authored_hashes'] = [];
    foreach ($authored as $name) {
      $result['authored_hashes'][$name] = hash('sha256', json_encode($record->get($name)->getValue(), JSON_THROW_ON_ERROR));
    }
    return $result;
  }

  /**
   * Filters timers through retained same-tenant contributor identity.
   */
  private function ownTimerQuery(TimeActor $actor): SelectInterface {
    $query = $this->database->select('agency_time_session', 's')->fields('s', ['id'])
      ->condition('s.tenant_uuid', $actor->tenant)->condition('s.person_uuid', $actor->person);
    $query->innerJoin('agency_assignment', 'a', 'a.uuid = s.assignment_uuid AND a.tenant_uuid = s.tenant_uuid AND a.person_uuid = s.person_uuid');
    $query->innerJoin('agency_engagement', 'w', 'w.uuid = a.engagement_uuid AND w.tenant_uuid = a.tenant_uuid');
    return $query->condition('a.capability', 'contributor');
  }

  /**
   * Reports retained clock anomalies without fabricating corrected time.
   */
  private function timerProjection(TimeRecord $record, TimeActor $actor): array {
    $result = $this->timeProjection($record, $actor);
    $assignment = $this->byUuid('agency_assignment', $result['assignment_uuid'], $actor);
    $work = $this->byUuid('agency_engagement', $assignment->get('engagement_uuid')->value, $actor);
    $this->assertTimeFields($work, ['id'], $actor);
    $result['engagement'] = (int) $work->id();
    $result['entry'] = NULL;
    if ($result['entry_uuid'] !== NULL && $result['entry_uuid'] !== '') {
      $entry = $this->byUuid('agency_time_entry', $result['entry_uuid'], $actor);
      if ($entry->get('person_uuid')->value !== $actor->person || $entry->get('assignment_uuid')->value !== $assignment->uuid()) {
        throw new AccessDeniedHttpException();
      }
      if ($result['entry_revision'] !== NULL) {
        $this->readRevision($entry, $result['entry_revision']);
      }
      $this->assertTimeFields($entry, ['id'], $actor);
      $result['entry'] = (int) $entry->id();
    }
    $seconds = $result['ended_at'] === NULL ? NULL : $result['ended_at'] - $result['started_at'];
    $result['anomaly'] = $seconds === NULL ? NULL : ($seconds <= 0 ? 'non_positive_interval' : ($seconds > 604800 ? 'interval_exceeds_input_bound' : NULL));
    return $result;
  }

  /**
   * Rejects unbounded cursors before reading any private records.
   */
  private function readPage(int $after, int $limit): void {
    if ($after < 0 || $limit < 1 || $limit > 50) {
      throw new \InvalidArgumentException('Use a nonnegative cursor and a limit from 1 to 50.');
    }
  }

  /**
   * Applies stable ID pagination after permission predicates, never before.
   */
  private function pageIds(SelectInterface $query, string $alias, int $after, int $limit): array {
    return array_map('intval', $query->condition($alias . '.id', $after, '>')->orderBy($alias . '.id')
      ->range(0, $limit)->execute()->fetchCol());
  }

}
