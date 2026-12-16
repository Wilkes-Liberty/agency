<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\agency_engagement\Migration\TimeAmendmentInverse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Reviewed corrections append accepted history without rewriting old snapshots.
 */
trait TimeAmendments {

  /**
   * Retains a proposal without altering the inspected accepted entry revision.
   */
  public function proposeAmendment(string $key, int $id, int $revision, array $input, string $reason): array {
    $values = TimeInput::normalize($input);
    $reason = $this->amendmentReason($reason);
    return $this->command('amendment_proposed', $key, [$id, $revision, $values, $reason], 'record',
      fn(TimeActor $actor) => $this->ownEntry($id, $actor),
      function (TimeActor $actor) use ($id, $revision, $values, $reason): array {
        $entry = $this->ownEntry($id, $actor);
        $this->expected($entry, $revision, 'accepted');
        $pending = $this->database->select('agency_time_amendment', 'a')->condition('tenant_uuid', $actor->tenant)
          ->condition('entry_uuid', $entry->uuid())->condition('status', 'pending')->countQuery()->execute()->fetchField();
        if ($pending) {
          throw new ConflictHttpException('An amendment already awaits review.');
        }
        foreach (['public_summary', 'task_label', 'billable'] as $field) {
          $values[$field] ??= $field === 'billable' ? (bool) $entry->get($field)->value : (string) $entry->get($field)->value;
        }
        return $this->save($this->create('agency_time_amendment', $actor, [
          'assignment_uuid' => $entry->get('assignment_uuid')->value,
          'person_uuid' => $actor->person,
          'entry_uuid' => $entry->uuid(),
          'source_revision' => $revision,
          'status' => 'pending',
          'proposed_values' => json_encode($values, JSON_THROW_ON_ERROR),
          'reason' => $reason,
        ]), $actor, 'amendment_proposed');
      });
  }

  /**
   * Approves a new entry head, or returns the retained proposal with a reason.
   */
  public function reviewAmendment(string $key, int $id, int $revision, bool $approve, string $reason = ''): array {
    if ($approve && $reason !== '') {
      throw new \InvalidArgumentException('Approval does not accept a return reason.');
    }
    $reason = $approve ? '' : $this->amendmentReason($reason);
    return $this->command('amendment_reviewed', $key, [$id, $revision, $approve, $reason], 'review',
      fn(TimeActor $actor) => $this->amendmentForRead($id, $actor, TRUE),
      function (TimeActor $actor) use ($id, $revision, $approve, $reason): array {
        $record = $this->amendmentForRead($id, $actor, TRUE);
        $this->expected($record, $revision, 'pending');
        $this->assertTimeFields($record, ['proposed_values', 'reason'], $actor);
        $entry = $this->amendmentEntry($record, $actor);
        $this->expected($entry, (int) $record->get('source_revision')->value, 'accepted');
        if ($approve) {
          foreach ($this->amendmentValues($record) as $field => $value) {
            $entry->set($field, $value);
          }
          $updated = $this->save($entry, $actor, 'approved_entry_amended');
          $record->set('entry_revision', $updated['revision']);
        }
        $record->set('status', $approve ? 'approved' : 'returned')->set('review_reason', $reason)
          ->set('reviewer_uuid', $actor->person)->set('reviewed_at', $this->clock->getCurrentTime());
        return $this->save($record, $actor, $approve ? 'amendment_approved' : 'amendment_returned');
      });
  }

  /**
   * Discovers pending non-self proposals under current reviewer authority.
   */
  public function listPendingAmendments(int $engagement, int $after = 0, int $limit = 25): array {
    $this->readPage($after, $limit);
    return $this->timeRead('review', fn(TimeActor $actor): array => $this->amendmentPage($actor, $engagement, $after, $limit));
  }

  /**
   * Collects pending reviewer decisions for one engagement.
   */
  private function amendmentPage(TimeActor $actor, int $engagement, int $after, int $limit): array {
    $work = $this->workForRead($engagement, $actor, 'reviewer');
    $query = $this->database->select('agency_time_amendment', 'm')->fields('m', ['id']);
    $query->innerJoin('agency_assignment', 'a', 'a.uuid = m.assignment_uuid AND a.tenant_uuid = m.tenant_uuid AND a.person_uuid = m.person_uuid');
    $query->condition('m.tenant_uuid', $actor->tenant)->condition('m.status', 'pending')
      ->condition('m.person_uuid', $actor->person, '<>')->condition('a.capability', 'contributor')
      ->condition('a.engagement_uuid', $work->uuid());
    $result = [];
    foreach ($this->pageIds($query, 'm', $after, $limit) as $id) {
      $record = $this->amendmentForRead($id, $actor, TRUE);
      $assignment = $this->byUuid('agency_assignment', $record->get('assignment_uuid')->value, $actor);
      if ($record->get('status')->value !== 'pending' || $assignment->get('engagement_uuid')->value !== $work->uuid()) {
        throw new ConflictHttpException('Pending amendment scope changed.');
      }
      $this->assertTimeFields($record, ['id', 'uuid', 'revision_id', 'status'], $actor);
      $result[] = $this->receipt($record);
    }
    $this->workForRead($engagement, $actor, 'reviewer');
    return $result;
  }

  /**
   * Current owner or assigned reviewer can inspect the private retained record.
   */
  public function readAmendment(int $id): array {
    return $this->scope(function () use ($id): array {
      $actor = $this->environment->actor('participate');
      $this->serialize();
      return $this->amendmentDetail($actor, $id);
    });
  }

  /**
   * Reads private amendment evidence only for its owner or assigned reviewer.
   */
  private function amendmentDetail(TimeActor $actor, int $id): array {
    $current = $this->load('agency_time_amendment', $id, $actor);
    $review = $current->get('person_uuid')->value !== $actor->person;
    $permission = $review ? 'review' : 'record';
    $this->sameActor($actor, $permission);
    $record = $this->amendmentForRead($id, $actor, $review);
    $entry = $this->amendmentEntry($record, $actor);
    $before = $this->readRevision($entry, (int) $record->get('source_revision')->value);
    $headAdvanced = (int) $entry->getRevisionId() !== (int) $before->getRevisionId();
    if ($before->get('status')->value === 'retained_source') {
      // Imported proposals keep the original retained_source pin after
      // cutover materialization advances the accepted entry head.
      $this->assertRetainedHistory('amendment', $record, $before, $actor);
      if ($headAdvanced && $entry->get('status')->value !== 'accepted') {
        throw new ConflictHttpException('Amendment entry materialization is incomplete.');
      }
    }
    elseif ($before->get('status')->value !== 'accepted') {
      throw new ConflictHttpException('Amendment source is not a retained accepted revision.');
    }
    $this->assertTimeFields($record, [
      'id', 'uuid', 'revision_id', 'status', 'reason', 'review_reason',
      'proposed_values', 'entry_revision',
    ], $actor);
    $result = $this->receipt($record) + [
      'entry' => (int) $entry->id(),
      'status' => $record->get('status')->value,
      'reason' => $record->get('reason')->value,
      'review_reason' => $record->get('review_reason')->value,
      'before' => $this->timeProjection($before, $actor),
      'proposed' => $this->amendmentValues($record),
      'entry_revision' => $record->get('entry_revision')->value === NULL ? NULL : (int) $record->get('entry_revision')->value,
    ];
    if ($result['entry_revision'] !== NULL) {
      $materialized = $this->readRevision($entry, $result['entry_revision']);
      if ($materialized->get('status')->value === 'retained_source' && $result['status'] === 'approved') {
        $this->assertRetainedHistory('amendment_result', $record, $materialized, $actor);
      }
      elseif ($materialized->get('status')->value !== 'accepted') {
        throw new ConflictHttpException('Amendment materialization is not an accepted entry revision.');
      }
    }
    $this->sameActor($actor, $permission);
    $this->amendmentForRead($id, $actor, $review);
    $this->sameActor($actor, 'participate');
    return $result;
  }

  /**
   * Joins retained ownership before exposing or changing any proposal.
   */
  private function amendmentEntry(TimeRecord $record, TimeActor $actor): TimeRecord {
    $entry = $this->byUuid('agency_time_entry', $record->get('entry_uuid')->value, $actor);
    if ($entry->get('assignment_uuid')->value !== $record->get('assignment_uuid')->value
      || $entry->get('person_uuid')->value !== $record->get('person_uuid')->value) {
      throw new AccessDeniedHttpException();
    }
    return $entry;
  }

  /**
   * Permission and current assignment remain separate from proposal identity.
   */
  private function amendmentForRead(int $id, TimeActor $actor, bool $review): TimeRecord {
    $record = $this->load('agency_time_amendment', $id, $actor);
    $entry = $this->amendmentEntry($record, $actor);
    if (!$review) {
      $this->ownEntry((int) $entry->id(), $actor);
    }
    else {
      if ($record->get('person_uuid')->value === $actor->person) {
        throw new AccessDeniedHttpException();
      }
      $assignment = $this->byUuid('agency_assignment', $record->get('assignment_uuid')->value, $actor);
      if ($assignment->get('person_uuid')->value !== $record->get('person_uuid')->value || $assignment->get('capability')->value !== 'contributor') {
        throw new AccessDeniedHttpException();
      }
      $this->reviewerForWork($this->workForAssignment($assignment, $actor), $actor);
    }
    return $record;
  }

  /**
   * Stored proposals cannot inject native identity, state or unknown fields.
   */
  private function amendmentValues(TimeRecord $record): array {
    return TimeAmendmentInverse::proposedValues((string) $record->get('proposed_values')->value);
  }

  /**
   * Amendment reasons remain bounded private authored prose.
   */
  private function amendmentReason(string $reason): string {
    if (trim($reason) === '' || mb_strlen($reason) > 2000) {
      throw new \InvalidArgumentException('A bounded amendment reason is required.');
    }
    return trim($reason);
  }

}
