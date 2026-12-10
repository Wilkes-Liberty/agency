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
