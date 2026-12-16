<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Civil-date review keeps immutable snapshots separate from editable drafts.
 */
trait TimeWeeks {

  /**
   * Sets a personal preference without changing the engagement revision.
   */
  public function favoriteEngagement(string $key, int $id, bool $favorite): array {
    return $this->command('engagement_favorite', $key, [$id, $favorite], 'record',
      fn(TimeActor $actor) => $this->workForRead($id, $actor, 'contributor'),
      function (TimeActor $actor) use ($id, $favorite): array {
        $work = $this->workForRead($id, $actor, 'contributor');
        $this->setWorkPreference($actor, $work->uuid(), ['favorite' => (int) $favorite]);
        $receipt = $this->receipt($work);
        $this->environment->evidence('engagement_favorite', $receipt + [
          'entity_type' => 'agency_engagement',
          'actor' => $actor->uid,
        ]);
        return $receipt;
      });
  }

  /**
   * Writes only the selected preference and verifies it through commit.
   */
  private function setWorkPreference(TimeActor $actor, string $work, array $fields): void {
    $this->database->merge('agency_time_preference')->keys([
      'tenant_uuid' => $actor->tenant,
      'person_uuid' => $actor->person,
      'engagement_uuid' => $work,
    ])->fields($fields)->execute();
    $read = fn() => $this->database->select('agency_time_preference', 'p')->fields('p', ['favorite', 'touched'])
      ->condition('tenant_uuid', $actor->tenant)->condition('person_uuid', $actor->person)
      ->condition('engagement_uuid', $work)->execute()->fetchAssoc();
    $expected = $read();
    $this->retainedChecks[] = function () use ($read, $expected): void {
      if (!$expected || $read() !== $expected) {
        throw new ConflictHttpException('Time preference changed during required evidence.');
      }
    };
  }

  /**
   * Reads an actor's preferences for an authorized page of engagements.
   */
  private function workPreferences(TimeActor $actor, array $uuids): array {
    $rows = array_fill_keys($uuids, ['favorite' => FALSE, 'recent' => 0]);
    if ($rows) {
      $query = $this->database->select('agency_time_preference', 'p')
        ->fields('p', ['engagement_uuid', 'favorite', 'touched'])
        ->condition('tenant_uuid', $actor->tenant)->condition('person_uuid', $actor->person)
        ->condition('engagement_uuid', array_keys($rows), 'IN');
      foreach ($query->execute() as $row) {
        $rows[$row->engagement_uuid] = ['favorite' => (bool) $row->favorite, 'recent' => (int) $row->touched];
      }
    }
    return $rows;
  }

  /**
   * Projects civil-week work, own entries and scoped submissions atomically.
   */
  public function withWeekWorkspace(bool $review, ?int $engagement, ?string $week, int $workAfter, int $entryAfter, int $submissionAfter, \Closure $project): array {
    if (min($workAfter, $entryAfter, $submissionAfter) < 0) {
      throw new \InvalidArgumentException('Use nonnegative workspace cursors.');
    }
    $end = $week === NULL ? NULL : $this->civilMonday($week)->modify('+6 days')->format('Y-m-d');
    $scope = $review ? 'reviewer' : 'contributor';
    return $this->timeRead($this->readPermission($scope), function (TimeActor $actor) use ($review, $engagement, $week, $end, $scope, $workAfter, $entryAfter, $submissionAfter, $project): array {
      $page = [
        'work' => $this->engagementPage($actor, $workAfter, 51, $scope),
        'selected_work' => NULL,
        'entries' => [],
        'submissions' => [],
        'week_start' => $week,
        'week_end' => $end,
      ];
      if ($engagement !== NULL) {
        $work = $this->workForRead($engagement, $actor, $scope);
        $page['selected_work'] = $this->timeProjection($work, $actor);
        if (!$review && $week !== NULL) {
          $query = $this->database->select('agency_time_entry', 'e')->fields('e', ['id'])
            ->condition('e.tenant_uuid', $actor->tenant)->condition('e.person_uuid', $actor->person)
            ->condition('e.status', ['drafted', 'submitted', 'accepted'], 'IN')
            ->condition('e.entry_date', [$week, $end], 'BETWEEN');
          $query->innerJoin('agency_assignment', 'a', 'a.uuid = e.assignment_uuid AND a.tenant_uuid = e.tenant_uuid AND a.person_uuid = e.person_uuid');
          $query->condition('a.engagement_uuid', $work->uuid())->condition('a.capability', 'contributor')
            ->condition('a.status', ['accepted', 'retained_active'], 'IN');
          foreach ($this->pageIds($query, 'e', $entryAfter, 101) as $id) {
            $entry = $this->timeProjection($this->ownEntry($id, $actor), $actor);
            $entry['overlap'] = $this->ownIntervalOverlaps($actor, $entry);
            $page['entries'][] = $entry;
          }
        }
        $page['submissions'] = $this->submissionPage($actor, $engagement, $review, $submissionAfter, 51, TRUE, $week);
      }
      foreach (['work' => 50, 'entries' => 100, 'submissions' => 50] as $section => $limit) {
        $cursor = $section === 'work' ? 'work_next' : $section . '_next';
        $page[$cursor] = NULL;
        if (count($page[$section]) > $limit) {
          array_pop($page[$section]);
          $page[$cursor] = $page[$section][$limit - 1]['id'];
        }
      }
      $result = $project($page);
      if ($engagement !== NULL) {
        $this->workForRead($engagement, $actor, $scope);
      }
      return $result;
    });
  }

  /**
   * Compares only current intervals belonging to this contributor.
   */
  private function ownIntervalOverlaps(TimeActor $actor, array $entry): bool {
    if ($entry['input_mode'] !== 'interval') {
      return FALSE;
    }
    $query = $this->database->select('agency_time_entry', 'e')->fields('e', ['id'])
      ->condition('e.tenant_uuid', $actor->tenant)->condition('e.person_uuid', $actor->person)
      ->condition('e.id', $entry['id'], '<>')->condition('e.input_mode', 'interval')
      ->condition('e.status', ['drafted', 'submitted', 'accepted'], 'IN')
      ->condition('e.started_at', $entry['ended_at'], '<')->condition('e.ended_at', $entry['started_at'], '>');
    $query->innerJoin('agency_assignment', 'a', 'a.uuid = e.assignment_uuid AND a.tenant_uuid = e.tenant_uuid AND a.person_uuid = e.person_uuid');
    $query->innerJoin('agency_engagement', 'w', 'w.uuid = a.engagement_uuid AND w.tenant_uuid = a.tenant_uuid');
    $query->condition('w.status', 'active');
    $id = $query->condition('a.capability', 'contributor')->condition('a.status', ['accepted', 'retained_active'], 'IN')
      ->orderBy('e.id')->range(0, 1)->execute()->fetchField();
    if ($id === FALSE) {
      return FALSE;
    }
    $this->assertTimeFields($this->ownEntry((int) $id, $actor), ['started_at', 'ended_at', 'input_mode', 'status'], $actor);
    return TRUE;
  }

  /**
   * Selects Monday through Sunday by recorded date, not UTC interval bounds.
   */
  public function submitWeek(string $key, int $assignment, string $monday, array $entries): array {
    $start = $this->civilMonday($monday);
    $entries = $this->weekVersions($entries);
    return $this->command('week_submitted', $key, [$assignment, $monday, $entries], 'record',
      fn(TimeActor $actor) => $this->assignment($assignment, $actor, 'contributor'),
      function (TimeActor $actor) use ($assignment, $monday, $start, $entries): array {
        $work = $this->assignment($assignment, $actor, 'contributor');
        $records = $this->weekMembers($work, $monday, $entries, $actor);
        $submission = $this->create('agency_time_submission', $actor, [
          'assignment_uuid' => $work->uuid(),
          'person_uuid' => $actor->person,
          'period_basis' => 'civil_week',
          'week_start' => $monday,
          'period_start' => $start->getTimestamp(),
          'period_end' => $start->modify('+7 days')->getTimestamp(),
        ]);
        return $this->submitWeekRecords($submission, $records, $actor, 'week_submitted');
      });
  }

  /**
   * Reuses a returned submission identity with freshly inspected draft members.
   */
  public function resubmitWeek(string $key, int $id, int $revision, array $entries): array {
    $entries = $this->weekVersions($entries);
    return $this->command('week_resubmitted', $key, [$id, $revision, $entries], 'record',
      fn(TimeActor $actor) => $this->submissionForRead($id, $actor, FALSE),
      function (TimeActor $actor) use ($id, $revision, $entries): array {
        $submission = $this->submissionForRead($id, $actor, FALSE);
        $this->expected($submission, $revision, 'returned');
        $this->civilSubmission($submission);
        $assignment = $this->byUuid('agency_assignment', $submission->get('assignment_uuid')->value, $actor);
        $records = $this->weekMembers($assignment, $submission->get('week_start')->value, $entries, $actor);
        return $this->submitWeekRecords($submission, $records, $actor, 'week_resubmitted');
      });
  }

  /**
   * Retains private review reasons while releasing current members as drafts.
   */
  public function returnSubmission(string $key, int $id, int $revision, string $reason): array {
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 2000) {
      throw new \InvalidArgumentException('A bounded private return reason is required.');
    }
    return $this->command('week_returned', $key, [$id, $revision, $reason], 'review',
      fn(TimeActor $actor) => $this->reviewable($id, $actor),
      function (TimeActor $actor) use ($id, $revision, $reason): array {
        [$submission, $records] = $this->reviewPlan($id, $revision, $actor);
        $this->civilSubmission($submission);
        foreach ($records as $record) {
          $record->set('status', 'drafted');
          $this->save($record, $actor, 'entry_returned');
        }
        $submission->set('status', 'returned')->set('return_reason', $reason)
          ->set('reviewer_uuid', $actor->person)->set('reviewed_at', $this->clock->getCurrentTime());
        return $this->save($submission, $actor, 'week_returned');
      });
  }

  /**
   * Civil labels are explicit; historical instant periods never imply a week.
   */
  private function civilSubmission(TimeRecord $record): void {
    if ($record->get('period_basis')->value !== 'civil_week') {
      throw new ConflictHttpException('This submission does not use civil-week review.');
    }
    $this->civilMonday($record->get('week_start')->value ?? '');
  }

  /**
   * Validates a real Monday without timezone-dependent membership changes.
   */
  private function civilMonday(string $monday): \DateTimeImmutable {
    $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $monday, new \DateTimeZone('UTC'));
    if (!$date || $date->format('Y-m-d') !== $monday || $date->format('N') !== '1' || $date->getTimestamp() <= 0) {
      throw new \InvalidArgumentException('Use a valid Monday civil date.');
    }
    return $date;
  }

  /**
   * Canonical bounded membership prevents order-only retry conflicts.
   */
  private function weekVersions(array $entries): array {
    if (!array_is_list($entries) || $entries === [] || count($entries) > 100) {
      throw new \InvalidArgumentException('Use a bounded nonempty entry revision list.');
    }
    $seen = [];
    foreach ($entries as $entry) {
      if (!is_array($entry) || count($entry) !== 2 || array_diff(array_keys($entry), ['id', 'revision'])
        || !is_int($entry['id'] ?? NULL) || $entry['id'] < 1 || !is_int($entry['revision'] ?? NULL) || $entry['revision'] < 1
        || isset($seen[$entry['id']])) {
        throw new \InvalidArgumentException('Use distinct current entry revisions.');
      }
      $seen[$entry['id']] = ['id' => $entry['id'], 'revision' => $entry['revision']];
    }
    ksort($seen);
    return array_values($seen);
  }

  /**
   * Preflights every member before any entry or submission is changed.
   */
  private function weekMembers(TimeRecord $assignment, string $monday, array $entries, TimeActor $actor): array {
    $end = $this->civilMonday($monday)->modify('+6 days')->format('Y-m-d');
    $records = [];
    foreach ($entries as $pin) {
      $record = $this->ownEntry($pin['id'], $actor);
      $this->expected($record, $pin['revision'], 'drafted');
      $day = $record->get('entry_date')->value;
      if ($record->get('assignment_uuid')->value !== $assignment->uuid() || $day < $monday || $day > $end) {
        throw new ConflictHttpException('Entry does not belong to this assignment and civil week.');
      }
      $records[] = $record;
    }
    return $records;
  }

  /**
   * Preserves prior snapshots while atomically replacing active member pins.
   */
  private function submitWeekRecords(TimeRecord $submission, array $records, TimeActor $actor, string $operation): array {
    $pins = [];
    foreach ($records as $record) {
      $record->set('status', 'submitted');
      $pins[] = $this->save($record, $actor, 'entry_submitted');
    }
    $submission->set('status', 'submitted')->set('return_reason', NULL)
      ->set('reviewer_uuid', NULL)->set('reviewed_at', NULL)
      ->set('entry_revisions', json_encode($pins, JSON_THROW_ON_ERROR));
    return $this->save($submission, $actor, $operation);
  }

}
