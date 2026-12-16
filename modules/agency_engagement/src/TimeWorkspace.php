<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\Core\Database\Query\SelectInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Own contributor workspace under one serialized native read.
 */
trait TimeWorkspace {

  /**
   * Projects current work, personal entries, edits and recoverable sessions.
   */
  public function withWorkspaceData(?int $engagement, ?string $date, int $workAfter, int $entryAfter, int $timerAfter, int $editAfter, \Closure $project): array {
    if (min($workAfter, $entryAfter, $timerAfter, $editAfter) < 0) {
      throw new \InvalidArgumentException('Invalid page cursor.');
    }
    if ($date !== NULL) {
      $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
      if (!$day || $day->format('Y-m-d') !== $date) {
        throw new \InvalidArgumentException('Invalid recorded date.');
      }
    }
    return $this->timeRead('record', function (TimeActor $actor) use ($engagement, $date, $workAfter, $entryAfter, $timerAfter, $editAfter, $project): array {
      $page = [
        'work' => $this->engagementPage($actor, $workAfter, 51, 'contributor'),
        'selected_work' => NULL,
        'entries' => [],
        'edits' => [],
        'burn' => NULL,
        'timer' => NULL,
        'stopped' => [],
        'server_time' => $this->clock->getCurrentTime(),
      ];
      if ($engagement !== NULL) {
        $work = $this->workForRead($engagement, $actor, 'contributor');
        $page['selected_work'] = $this->timeProjection($work, $actor);
        $query = $this->workspaceRows('agency_time_entry', $work->uuid(), $actor)
          ->condition('r.status', ['drafted', 'submitted', 'accepted'], 'IN');
        $page['burn'] = $this->workspaceBurn(clone $query, $actor);
        if ($date !== NULL) {
          $query->condition('r.entry_date', $date);
        }
        foreach ($this->pageIds($query, 'r', $entryAfter, 51) as $id) {
          $entry = $this->timeProjection($this->ownEntry($id, $actor), $actor);
          $entry['overlap'] = $this->ownIntervalOverlaps($actor, $entry);
          $amendment = $this->database->select('agency_time_amendment', 'm')->fields('m', ['id'])
            ->condition('tenant_uuid', $actor->tenant)->condition('person_uuid', $actor->person)
            ->condition('entry_uuid', $entry['uuid'])->orderBy('id', 'DESC')->range(0, 1)->execute()->fetchField();
          $entry['amendment'] = NULL;
          if ($amendment !== FALSE) {
            $detail = $this->amendmentDetail($actor, (int) $amendment);
            $entry['amendment'] = [
              'id' => $detail['id'],
              'state' => $detail['status'],
              'review_reason' => (string) $detail['review_reason'],
            ];
          }
          $page['entries'][] = $entry;
        }
        $query = $this->workspaceRows('agency_time_edit', $work->uuid(), $actor);
        foreach ($this->pageIds($query, 'r', $editAfter, 51) as $id) {
          $edit = $this->ownEdit($id, $actor);
          $this->assertTimeFields($edit, ['id', 'revision_id', 'operation', 'after_versions'], $actor);
          $pins = $this->editPins(json_decode($edit->get('after_versions')->value, TRUE, 16, JSON_THROW_ON_ERROR));
          foreach ($pins as $pin) {
            $entry = $this->ownEntry($pin['id'], $actor);
            if ($entry->get('assignment_uuid')->value !== $edit->get('assignment_uuid')->value) {
              throw new ConflictHttpException('Draft edit assignment lineage changed.');
            }
            $this->assertReceiptIdentity('agency_time_entry', $pin, $actor, FALSE);
          }
          $page['edits'][] = [
            'id' => $id,
            'revision' => (int) $edit->getRevisionId(),
            'operation' => $edit->get('operation')->value,
            'entries' => $pins,
          ];
        }
      }
      $open = $this->ownTimerQuery($actor)->condition('s.status', 'open')->range(0, 2)->execute()->fetchCol();
      if (count($open) > 1) {
        throw new ConflictHttpException('Multiple current timers require recovery.');
      }
      if ($open) {
        $page['timer'] = $this->timerProjection($this->timerOwner((int) reset($open), $actor), $actor);
      }
      $query = $this->ownTimerQuery($actor)->condition('s.status', 'stopped');
      foreach ($this->pageIds($query, 's', $timerAfter, 21) as $id) {
        $timer = $this->timerProjection($this->timerOwner($id, $actor), $actor);
        $assignment = $this->byUuid('agency_assignment', $timer['assignment_uuid'], $actor);
        $work = $this->byUuid('agency_engagement', $assignment->get('engagement_uuid')->value, $actor);
        $this->assertTimeFields($assignment, ['status'], $actor);
        $this->assertTimeFields($work, ['status'], $actor);
        $timer['can_recover'] = in_array($assignment->get('status')->value, ['accepted', 'retained_active'], TRUE) && $work->get('status')->value === 'active';
        $page['stopped'][] = $timer;
      }
      foreach (['work' => 50, 'entries' => 50, 'edits' => 50, 'stopped' => 20] as $section => $limit) {
        $page[$section . '_next'] = NULL;
        if (count($page[$section]) > $limit) {
          array_pop($page[$section]);
          $page[$section . '_next'] = $page[$section][$limit - 1]['id'];
        }
      }
      $uuids = array_column($page['work'], 'uuid');
      if ($page['selected_work'] !== NULL) {
        $uuids[] = $page['selected_work']['uuid'];
      }
      $prefs = $this->workPreferences($actor, array_values(array_unique($uuids)));
      foreach ($page['work'] as &$workItem) {
        $workItem += $prefs[$workItem['uuid']];
      }
      if ($page['selected_work'] !== NULL) {
        $page['selected_work'] += $prefs[$page['selected_work']['uuid']];
      }
      $result = $project($page);
      if ($engagement !== NULL) {
        $this->workForRead($engagement, $actor, 'contributor');
      }
      return $result;
    });
  }

  /**
   * Scopes entries and edits to the selected current contributor assignment.
   */
  private function workspaceRows(string $table, string $work, TimeActor $actor): SelectInterface {
    $query = $this->database->select($table, 'r')->fields('r', ['id'])
      ->condition('r.tenant_uuid', $actor->tenant)->condition('r.person_uuid', $actor->person);
    $query->innerJoin('agency_assignment', 'a', 'a.uuid = r.assignment_uuid AND a.tenant_uuid = r.tenant_uuid AND a.person_uuid = r.person_uuid');
    return $query->condition('a.engagement_uuid', $work)->condition('a.capability', 'contributor')
      ->condition('a.status', ['accepted', 'retained_active'], 'IN');
  }

  /**
   * Accounts for all visible current seconds, independent of date and cursor.
   */
  private function workspaceBurn(SelectInterface $query, TimeActor $actor): array {
    $burn = ['recorded' => 0, 'submitted' => 0, 'approved' => 0, 'remaining' => NULL];
    foreach ($query->execute() as $row) {
      $entry = $this->ownEntry((int) $row->id, $actor);
      $this->assertTimeFields($entry, ['status', 'seconds'], $actor);
      $seconds = (int) $entry->get('seconds')->value;
      $burn['recorded'] += $seconds;
      $state = $entry->get('status')->value;
      if ($state !== 'drafted') {
        $burn[$state === 'accepted' ? 'approved' : 'submitted'] += $seconds;
      }
    }
    return $burn;
  }

}
