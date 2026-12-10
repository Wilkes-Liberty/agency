<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Native draft transformations retain pins and compensating revisions.
 */
trait TimeDraftEdits {

  /**
   * Copies confirmed duration without inventing interval provenance.
   */
  public function copyEntry(string $key, int $id, int $revision, array $input): array {
    $values = TimeInput::normalize($input);
    return $this->command('entry_copied', $key, [$id, $revision, $input], 'record',
      fn(TimeActor $actor) => $this->ownEntry($id, $actor),
      function (TimeActor $actor) use ($id, $revision, $values): array {
        $record = $this->draftVersion($id, $revision, $actor);
        if ($values['input_mode'] !== 'duration' || $values['seconds'] !== (int) $record->get('seconds')->value
          || $values['timezone'] !== $record->get('timezone')->value) {
          throw new \InvalidArgumentException('Copy confirms the original duration and timezone.');
        }
        $copy = $this->newDraft($record, $values, $actor, 'entry_copied');
        return $this->saveEdit('copy', $record, [$id => $revision, $copy['id'] => NULL], [
          ['id' => $id, 'revision' => $revision], $this->entryPin($copy),
        ], $actor);
      });
  }

  /**
   * Splits exact seconds or explicit UTC endpoints, preserving total duration.
   */
  public function splitEntry(string $key, int $id, int $revision, array $input): array {
    if (count($input) !== 1 || (!array_key_exists('seconds', $input) && !array_key_exists('at', $input))) {
      throw new \InvalidArgumentException();
    }
    return $this->command('entry_split', $key, [$id, $revision, $input], 'record',
      fn(TimeActor $actor) => $this->ownEntry($id, $actor),
      function (TimeActor $actor) use ($id, $revision, $input): array {
        $record = $this->draftVersion($id, $revision, $actor);
        $first = $second = $this->draftInput($record);
        $total = (int) $record->get('seconds')->value;
        if ($first['mode'] === 'duration') {
          $seconds = $input['seconds'] ?? NULL;
          if (!is_int($seconds) || $seconds < 1 || $seconds >= $total) {
            throw new \InvalidArgumentException();
          }
          $first['seconds'] = $seconds;
          $second['seconds'] = $total - $seconds;
        }
        else {
          $at = $input['at'] ?? NULL;
          if (!is_string($at)) {
            throw new \InvalidArgumentException();
          }
          $first['end'] = $at;
          TimeInput::normalize($first);
          $second['start'] = $at;
          $second['date'] = (new \DateTimeImmutable($at))->setTimezone(new \DateTimeZone($second['timezone']))->format('Y-m-d');
        }
        $first = TimeInput::normalize($first);
        $second = TimeInput::normalize($second);
        if ($first['seconds'] + $second['seconds'] !== $total) {
          throw new \InvalidArgumentException();
        }
        foreach ($first as $field => $value) {
          $record->set($field, $value);
        }
        $saved = $this->save($record, $actor, 'entry_split');
        $created = $this->newDraft($record, $second, $actor, 'entry_split');
        return $this->saveEdit('split', $record, [$id => $revision, $created['id'] => NULL], [
          $this->entryPin($saved), $this->entryPin($created),
        ], $actor);
      });
  }

  /**
   * Moves a work date without silently altering elapsed time.
   */
  public function moveEntry(string $key, int $id, int $revision, array $input): array {
    if (!is_string($input['date'] ?? NULL) || array_diff(array_keys($input), ['date', 'start', 'end'])) {
      throw new \InvalidArgumentException();
    }
    return $this->command('entry_moved', $key, [$id, $revision, $input], 'record',
      fn(TimeActor $actor) => $this->ownEntry($id, $actor),
      function (TimeActor $actor) use ($id, $revision, $input): array {
        $record = $this->draftVersion($id, $revision, $actor);
        $old = $this->draftInput($record);
        $required = $old['mode'] === 'interval' ? ['date', 'start', 'end'] : ['date'];
        if (array_diff($required, array_keys($input)) || array_diff(array_keys($input), $required)) {
          throw new \InvalidArgumentException();
        }
        $values = TimeInput::normalize(array_replace($old, $input));
        if ($values['seconds'] !== (int) $record->get('seconds')->value) {
          throw new \InvalidArgumentException('Moving preserves exact elapsed seconds.');
        }
        foreach ($values as $field => $value) {
          $record->set($field, $value);
        }
        $saved = $this->save($record, $actor, 'entry_moved');
        return $this->saveEdit('move', $record, [$id => $revision], [$this->entryPin($saved)], $actor);
      });
  }

  /**
   * Compensates only when every touched draft still matches the recorded pins.
   */
  public function undoEdit(string $key, int $id, int $revision, array $versions): array {
    $versions = $this->editPins($versions);
    return $this->command('edit_undone', $key, [$id, $revision, $versions], 'record',
      fn(TimeActor $actor) => $this->ownEdit($id, $actor),
      function (TimeActor $actor) use ($id, $revision, $versions): array {
        $edit = $this->ownEdit($id, $actor);
        $this->expected($edit, $revision, 'applied');
        if ($versions !== $this->editPins(json_decode($edit->get('after_versions')->value, TRUE, 16, JSON_THROW_ON_ERROR))) {
          throw new ConflictHttpException();
        }
        $before = json_decode($edit->get('before_versions')->value, TRUE, 16, JSON_THROW_ON_ERROR);
        $records = [];
        foreach ($versions as $version) {
          $record = $this->draftVersion($version['id'], $version['revision'], $actor);
          if ($record->get('assignment_uuid')->value !== $edit->get('assignment_uuid')->value) {
            throw new ConflictHttpException('Draft edit assignment lineage changed.');
          }
          $records[$version['id']] = $record;
        }
        $after = [];
        foreach ($records as $entryId => $record) {
          if (!array_key_exists($entryId, $before)) {
            throw new ConflictHttpException('Incomplete draft edit lineage.');
          }
          if ($before[$entryId] === NULL) {
            $record->set('status', 'void');
          }
          elseif ($before[$entryId] === (int) $record->getRevisionId()) {
            $after[] = $this->entryPin($this->receipt($record));
            continue;
          }
          else {
            $storage = $this->entities->getStorage('agency_time_entry');
            if (!$storage instanceof RevisionableStorageInterface) {
              throw new \LogicException('Private time revision storage is unavailable.');
            }
            $prior = $storage->loadRevision($before[$entryId]);
            if (!$prior instanceof TimeRecord || (int) $prior->id() !== $entryId || $prior->uuid() !== $record->uuid()
              || $prior->get('tenant_uuid')->value !== $actor->tenant || $prior->get('person_uuid')->value !== $actor->person
              || $prior->get('assignment_uuid')->value !== $record->get('assignment_uuid')->value) {
              throw new ConflictHttpException('Draft history no longer matches its owner.');
            }
            foreach (TimeInput::normalize($this->draftInput($prior)) as $field => $value) {
              $record->set($field, $value);
            }
          }
          $after[] = $this->entryPin($this->save($record, $actor, 'entry_edit_undone'));
        }
        $edit->set('status', 'undone')->set('undo_versions', json_encode($after, JSON_THROW_ON_ERROR));
        return $this->save($edit, $actor, 'edit_undone') + ['entries' => $after];
      });
  }

  /**
   * Reads immutable version pins only under current owner assignment authority.
   */
  public function readEdit(int $id): array {
    return $this->scope(function () use ($id): array {
      $actor = $this->environment->actor('record');
      $this->serialize();
      $edit = $this->ownEdit($id, $actor);
      $this->assertTimeFields($edit, [
        'id', 'uuid', 'revision_id', 'operation', 'status',
        'before_versions', 'after_versions', 'undo_versions',
      ], $actor);
      $versions = $this->editPins(json_decode($edit->get('after_versions')->value, TRUE, 16, JSON_THROW_ON_ERROR));
      $canUndo = $edit->get('status')->value === 'applied';
      foreach ($versions as $version) {
        $record = $this->ownEntry($version['id'], $actor);
        if ($record->get('assignment_uuid')->value !== $edit->get('assignment_uuid')->value) {
          throw new ConflictHttpException('Draft edit assignment lineage changed.');
        }
        $canUndo = $canUndo && (int) $record->getRevisionId() === $version['revision'] && $record->get('status')->value === 'drafted';
      }
      $result = $this->receipt($edit) + [
        'operation' => $edit->get('operation')->value,
        'before' => json_decode($edit->get('before_versions')->value, TRUE, 16, JSON_THROW_ON_ERROR),
        'entries' => $versions,
        'undo' => json_decode($edit->get('undo_versions')->value ?: '[]', TRUE, 16, JSON_THROW_ON_ERROR),
        'can_undo' => $canUndo,
      ];
      foreach (array_merge($result['entries'], $result['undo']) as $pin) {
        $this->assertReceiptIdentity('agency_time_entry', $pin, $actor, FALSE);
      }
      foreach ($result['before'] as $entryId => $revision) {
        $record = $this->ownEntry((int) $entryId, $actor);
        if ($record->get('assignment_uuid')->value !== $edit->get('assignment_uuid')->value) {
          throw new ConflictHttpException('Draft edit source assignment changed.');
        }
        $record = $this->readRevision($record, $revision);
        $this->assertTimeFields($record, $revision === NULL ? ['id'] : ['id', 'revision_id'], $actor);
      }
      $this->sameActor($actor, 'record');
      $this->ownEdit($id, $actor);
      $this->sameActor($actor, 'record');
      return $result;
    });
  }

  /**
   * Requires a currently owned draft at exactly the selected revision.
   */
  private function draftVersion(int $id, int $revision, TimeActor $actor): TimeRecord {
    $record = $this->ownEntry($id, $actor);
    $this->expected($record, $revision, 'drafted');
    return $record;
  }

  /**
   * Converts retained provenance back to validated command input.
   */
  private function draftInput(TimeRecord $record): array {
    $input = ['mode' => $record->get('input_mode')->value, 'date' => $record->get('entry_date')->value];
    foreach (['timezone', 'note', 'public_summary', 'task_label'] as $field) {
      $input[$field] = $record->get($field)->value ?? '';
    }
    $input['billable'] = (bool) $record->get('billable')->value;
    if ($input['mode'] === 'duration') {
      $input['seconds'] = (int) $record->get('seconds')->value;
    }
    else {
      $input['start'] = $record->get('started_at')->value;
      $input['end'] = $record->get('ended_at')->value;
    }
    return $input;
  }

  /**
   * Creates a new draft only while its engagement permits new time.
   */
  private function newDraft(TimeRecord $source, array $values, TimeActor $actor, string $operation): array {
    $assignment = $this->byUuid('agency_assignment', $source->get('assignment_uuid')->value, $actor);
    $this->assertOpenForNewTime($this->workForAssignment($assignment, $actor));
    return $this->save($this->create('agency_time_entry', $actor, $values + [
      'assignment_uuid' => $source->get('assignment_uuid')->value,
      'person_uuid' => $actor->person,
      'status' => 'drafted',
      'billable' => (bool) $source->get('billable')->value,
    ]), $actor, $operation);
  }

  /**
   * Stores bounded identity and revision lineage, never copies private prose.
   */
  private function saveEdit(string $operation, TimeRecord $source, array $before, array $after, TimeActor $actor): array {
    $after = $this->editPins($after);
    $edit = $this->create('agency_time_edit', $actor, [
      'assignment_uuid' => $source->get('assignment_uuid')->value,
      'person_uuid' => $actor->person,
      'status' => 'applied',
      'operation' => $operation,
      'before_versions' => json_encode($before, JSON_THROW_ON_ERROR),
      'after_versions' => json_encode($after, JSON_THROW_ON_ERROR),
    ]);
    return $this->save($edit, $actor, 'edit_applied') + ['entries' => $after];
  }

  /**
   * Current typed identity and accepted assignment remain mandatory for retry.
   */
  private function ownEdit(int $id, TimeActor $actor): TimeRecord {
    $edit = $this->load('agency_time_edit', $id, $actor);
    if ($edit->get('person_uuid')->value !== $actor->person) {
      throw new AccessDeniedHttpException();
    }
    $assignment = $this->byUuid('agency_assignment', $edit->get('assignment_uuid')->value, $actor);
    $this->assignment((int) $assignment->id(), $actor, 'contributor');
    return $edit;
  }

  /**
   * Keeps public command version pins minimal and consistently ordered.
   */
  private function entryPin(array $receipt): array {
    return ['id' => $receipt['id'], 'revision' => $receipt['revision']];
  }

  /**
   * Refuses duplicate, malformed or unbounded multi-entry inputs.
   */
  private function editPins(array $versions): array {
    if (!$versions || count($versions) > 2 || !array_is_list($versions)) {
      throw new \InvalidArgumentException();
    }
    $pins = [];
    foreach ($versions as $version) {
      if (!is_array($version) || count($version) !== 2 || !is_int($version['id'] ?? NULL)
        || !is_int($version['revision'] ?? NULL) || $version['id'] < 1 || $version['revision'] < 1 || isset($pins[$version['id']])) {
        throw new \InvalidArgumentException();
      }
      $pins[$version['id']] = $this->entryPin($version);
    }
    ksort($pins);
    return array_values($pins);
  }

}
