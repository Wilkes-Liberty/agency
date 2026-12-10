<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Approved document inputs never expose private contributor prose.
 */
trait TimeDocumentReads {

  /**
   * Lists current approved public lines under an assigned commercial scope.
   *
   * This is an approved-entry page, not an unbilled claim or invoice preview.
   */
  public function listApprovedPublicEntries(int $engagement, int $after = 0, int $limit = 50, string $scope = 'publish'): array {
    if (!in_array($scope, ['publish', 'invoice'], TRUE)) {
      throw new \InvalidArgumentException('Unknown time document scope.');
    }
    $this->readPage($after, $limit);
    return $this->timeRead($scope, function (TimeActor $actor) use ($engagement, $after, $limit): array {
      $work = $this->workForRead($engagement, $actor, 'reviewer');
      $query = $this->database->select('agency_time_entry', 'e')->fields('e', ['id'])
        ->condition('e.tenant_uuid', $actor->tenant)->condition('e.status', 'accepted')
        ->condition('e.person_uuid', $actor->person, '<>');
      $query->innerJoin('agency_assignment', 'a', 'a.uuid = e.assignment_uuid AND a.tenant_uuid = e.tenant_uuid AND a.person_uuid = e.person_uuid');
      $query->condition('a.engagement_uuid', $work->uuid())->condition('a.capability', 'contributor');
      $result = [];
      foreach ($this->pageIds($query, 'e', $after, $limit) as $id) {
        [$entry, $currentWork] = $this->statementEntry($id, $actor);
        if ($currentWork->uuid() !== $work->uuid() || $entry->get('status')->value !== 'accepted') {
          throw new ConflictHttpException('Approved document input changed.');
        }
        $this->assertTimeFields($entry, [
          'id', 'uuid', 'revision_id', 'person_uuid', 'entry_date', 'seconds',
          'billable', 'task_label', 'public_summary',
        ], $actor);
        $row = $this->receipt($entry) + [
          'person_uuid' => (string) $entry->get('person_uuid')->value,
          'entry_date' => (string) $entry->get('entry_date')->value,
          'seconds' => (int) $entry->get('seconds')->value,
          'billable' => (bool) $entry->get('billable')->value,
          'task_label' => (string) ($entry->get('task_label')->value ?? ''),
          'public_summary' => (string) ($entry->get('public_summary')->value ?? ''),
          'authored_hashes' => [],
        ];
        foreach (['task_label', 'public_summary'] as $field) {
          $row['authored_hashes'][$field] = hash('sha256', json_encode($entry->get($field)->getValue(), JSON_THROW_ON_ERROR));
        }
        $result[] = $row;
      }
      $this->workForRead($engagement, $actor, 'reviewer');
      return $result;
    });
  }

}
