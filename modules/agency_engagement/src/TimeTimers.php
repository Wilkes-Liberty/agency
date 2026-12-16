<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Raw timer retention and separately authorized materialization.
 */
trait TimeTimers {

  /**
   * Retains raw instants even when ordinary recording assignment was withdrawn.
   */
  public function stopTimer(string $key, int $timer, int $revision): array {
    return $this->command('timer_stopped', $key, [$timer, $revision], 'record',
      fn(TimeActor $actor) => $this->timerOwner($timer, $actor),
      function (TimeActor $actor) use ($timer, $revision): array {
        $record = $this->timerOwner($timer, $actor);
        $this->expected($record, $revision, 'open');
        return $this->stopTimerRecord($record, $actor, $this->clock->getCurrentTime(), 'explicit');
      });
  }

  /**
   * Stops and starts at one instant in one required-evidence transaction.
   */
  public function switchTimer(string $key, int $timer, int $revision, int $destination, string $timezone = 'UTC'): array {
    $this->timerTimezone($timezone);
    return $this->command('timer_switched', $key, [$timer, $revision, $destination, $timezone], 'record',
      function (TimeActor $actor) use ($timer, $destination): void {
        $this->timerOwner($timer, $actor);
        $this->assignment($destination, $actor, 'contributor');
      }, function (TimeActor $actor) use ($timer, $revision, $destination, $timezone): array {
        $source = $this->timerOwner($timer, $actor);
        $this->expected($source, $revision, 'open');
        $now = $this->clock->getCurrentTime();
        $stopped = $this->stopTimerRecord($source, $actor, $now, 'switch');
        $started = $this->startTimerRecord($destination, $timezone, $now, $actor);
        return ['stopped' => $stopped, 'started' => $started];
      });
  }

  /**
   * Materializes retained raw timing only under current contributor authority.
   */
  public function recoverTimerDraft(string $key, int $timer, int $revision): array {
    return $this->command('timer_recovered', $key, [$timer, $revision], 'record',
      fn(TimeActor $actor) => $this->ownTimer($timer, $actor),
      function (TimeActor $actor) use ($timer, $revision): array {
        $record = $this->ownTimer($timer, $actor);
        if ((int) $record->getRevisionId() !== $revision) {
          throw new ConflictHttpException('Timer changed. Reload before recovery.');
        }
        if ($record->get('status')->value === 'closed') {
          $entry = $this->byUuid('agency_time_entry', $record->get('entry_uuid')->value ?? '', $actor);
          $pin = (int) $record->get('entry_revision')->value;
          if ($pin < 1 || $entry->get('person_uuid')->value !== $actor->person
            || $entry->get('assignment_uuid')->value !== $record->get('assignment_uuid')->value) {
            throw new ConflictHttpException('Timer materialization needs qualified retained lineage.');
          }
          $prior = $this->readRevision($entry, $pin);
          return ['session' => $this->receipt($record), 'entry' => $this->receipt($prior)];
        }
        $this->expected($record, $revision, 'stopped');
        $result = $this->materializeTimerRecord($record, $actor, (int) $record->get('ended_at')->value);
        return ['session' => $this->entrySessionReceipt($result), 'entry' => $result['entry']];
      });
  }

  /**
   * Own raw timing is not permission to create time or inspect linked work.
   */
  private function timerOwner(int $id, TimeActor $actor): TimeRecord {
    $record = $this->load('agency_time_session', $id, $actor);
    if ($record->get('person_uuid')->value !== $actor->person) {
      throw new AccessDeniedHttpException();
    }
    $assignment = $this->byUuid('agency_assignment', $record->get('assignment_uuid')->value, $actor);
    if ($assignment->get('status')->value === 'retained_active') {
      $this->assertRetainedAssignment($assignment, $actor);
    }
    if ($assignment->get('person_uuid')->value !== $actor->person || $assignment->get('capability')->value !== 'contributor') {
      throw new AccessDeniedHttpException();
    }
    $this->byUuid('agency_engagement', $assignment->get('engagement_uuid')->value, $actor);
    return $record;
  }

  /**
   * Opens only under current accepted assignment and no competing open timer.
   */
  private function startTimerRecord(int $assignment, string $timezone, int $now, TimeActor $actor): array {
    $active = $this->database->select('agency_time_session', 's')->condition('tenant_uuid', $actor->tenant)
      ->condition('person_uuid', $actor->person)->condition('status', 'open')->countQuery()->execute()->fetchField();
    if ($active) {
      throw new ConflictHttpException('Close or stop the current timer before opening another.');
    }
    $record = $this->assignment($assignment, $actor, 'contributor');
    $work = $this->workForAssignment($record, $actor);
    $this->assertOpenForNewTime($work);
    if ($now <= 0) {
      throw new \LogicException('Time is unavailable.');
    }
    $this->setWorkPreference($actor, $work->uuid(), ['touched' => $now]);
    return $this->save($this->create('agency_time_session', $actor, [
      'assignment_uuid' => $record->uuid(),
      'person_uuid' => $actor->person,
      'status' => 'open',
      'started_at' => $now,
      'timezone' => $timezone,
    ]), $actor, 'timer_opened');
  }

  /**
   * Retains anomalies without clamping time or generating a billable entry.
   */
  private function stopTimerRecord(TimeRecord $record, TimeActor $actor, int $now, string $reason): array {
    $record->set('status', 'stopped')->set('ended_at', $now)->set('stop_reason', $reason);
    return $this->save($record, $actor, 'timer_stopped');
  }

  /**
   * Validates bounded elapsed time before storing exact interval provenance.
   */
  private function materializeTimerRecord(TimeRecord $record, TimeActor $actor, int $ended): array {
    $assignment = $this->byUuid('agency_assignment', $record->get('assignment_uuid')->value, $actor);
    $this->assignment((int) $assignment->id(), $actor, 'contributor');
    $work = $this->workForAssignment($assignment, $actor);
    $started = (int) $record->get('started_at')->value;
    $timezone = $record->get('timezone')->value;
    $this->timerTimezone($timezone);
    $date = (new \DateTimeImmutable('@' . $started))->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
    $values = TimeInput::normalize([
      'mode' => 'interval',
      'date' => $date,
      'timezone' => $timezone,
      'start' => gmdate('Y-m-d\TH:i:s\Z', $started),
      'end' => gmdate('Y-m-d\TH:i:s\Z', $ended),
    ]);
    $entry = $this->save($this->create('agency_time_entry', $actor, $values + [
      'assignment_uuid' => $record->get('assignment_uuid')->value,
      'person_uuid' => $actor->person,
      'status' => 'drafted',
      'billable' => (bool) $work->get('default_billable')->value,
    ]), $actor, 'entry_created');
    $record->set('status', 'closed')->set('ended_at', $ended)->set('entry_uuid', $entry['uuid'])->set('entry_revision', $entry['revision']);
    return $this->save($record, $actor, 'timer_closed') + ['entry' => $entry];
  }

  /**
   * Removes the nested entry receipt without exposing any timer body fields.
   */
  private function entrySessionReceipt(array $result): array {
    return ['id' => $result['id'], 'uuid' => $result['uuid'], 'revision' => $result['revision']];
  }

  /**
   * Display timezone never changes server-authoritative elapsed seconds.
   */
  private function timerTimezone(string $timezone): void {
    if (!in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), TRUE)) {
      throw new \InvalidArgumentException('Use an explicit IANA timezone.');
    }
  }

}
