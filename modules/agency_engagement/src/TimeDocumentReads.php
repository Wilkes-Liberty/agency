<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Approved document inputs never expose private contributor prose.
 */
trait TimeDocumentReads {

  /**
   * Resolves reviewed commercial workspace selectors within one native read.
   */
  public function withDocumentWorkspace(string $mode, ?int $engagement, ?int $invoice, int $after, \Closure $project): array {
    $scope = match ($mode) {
      'invoice' => 'invoice',
      'statement' => 'publish',
      'manage' => 'coordinate',
      'amendment' => 'reviewer',
      default => throw new \InvalidArgumentException('Unknown document workspace.'),
    };
    if ($after < 0 || ($after && $mode !== 'statement') || ($invoice !== NULL && ($mode !== 'invoice' || $engagement === NULL))) {
      throw new \InvalidArgumentException('Invalid workspace selection.');
    }
    return $this->timeRead($this->readPermission($scope), function (TimeActor $actor) use ($scope, $mode, $engagement, $invoice, $after, $project): array {
      $works = $this->engagementPage($actor, 0, 51, $scope, TRUE);
      $page = [
        'work' => array_slice($works, 0, 50),
        'more' => count($works) > 50,
        'selected' => NULL,
        'documents' => [],
      ];
      if ($engagement !== NULL) {
        $work = $this->workForRead($engagement, $actor, $scope);
        $page['selected'] = $this->timeProjection($work, $actor);
        if ($mode === 'statement' || ($mode === 'invoice' && $invoice === NULL)) {
          $page['selection'] = $this->documentEntryPage($actor, $engagement, $after, 100, $mode === 'invoice', static fn(array $selection): array => $selection);
        }
        if ($mode === 'invoice') {
          if ($invoice !== NULL) {
            $prior = $this->revisionPreview($actor, $invoice);
            if ($prior['engagement'] !== $engagement) {
              throw new ConflictHttpException('The selected invoice belongs to another engagement.');
            }
            $page['prior'] = $prior;
          }
          $page['documents'] = $this->invoicePage($actor, $engagement, 0, 25);
        }
        elseif ($mode === 'statement') {
          $page['documents'] = $this->statementPage($actor, $engagement, 0, 25);
        }
        elseif ($mode === 'amendment') {
          $pending = $this->amendmentPage($actor, $engagement, 0, 26);
          $page['amendments_more'] = count($pending) > 25;
          $page['amendments'] = [];
          foreach (array_slice($pending, 0, 25) as $amendment) {
            $page['amendments'][] = $this->amendmentDetail($actor, $amendment['id']);
          }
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
   * Lists current approved public lines under an assigned commercial scope.
   *
   * This is an approved-entry page, not an unbilled claim or invoice preview.
   */
  public function listApprovedPublicEntries(int $engagement, int $after = 0, int $limit = 50, string $scope = 'publish'): array {
    if (!in_array($scope, ['publish', 'invoice'], TRUE)) {
      throw new \InvalidArgumentException('Unknown time document scope.');
    }
    return $this->approvedPublicEntryPage($engagement, $after, $limit, $scope);
  }

  /**
   * Projects one invoice selection with its work revision and next-page flag.
   */
  public function withUnbilledInvoicePage(int $engagement, int $after, int $limit, \Closure $project): array {
    if ($after < 0 || $limit < 1 || $limit > 100) {
      throw new \InvalidArgumentException('Use a nonnegative cursor and one to 100 invoice entries.');
    }
    return $this->approvedPublicEntryPage($engagement, $after, $limit, 'invoice', TRUE, $project);
  }

  /**
   * Optional invoice claim filtering stays inside the owned read transaction.
   */
  private function approvedPublicEntryPage(int $engagement, int $after, int $limit, string $scope, bool $unbilled = FALSE, ?\Closure $project = NULL): array {
    if ($project === NULL) {
      $this->readPage($after, $limit);
    }
    return $this->timeRead($scope, fn(TimeActor $actor): array => $this->documentEntryPage($actor, $engagement, $after, $limit, $unbilled, $project));
  }

  /**
   * Collects applicable public revisions for one reviewed engagement.
   */
  private function documentEntryPage(TimeActor $actor, int $engagement, int $after, int $limit, bool $unbilled, ?\Closure $project): array {
    $work = $this->workForRead($engagement, $actor, 'reviewer');
    $query = $this->database->select('agency_time_entry', 'e')->fields('e', ['id'])
      ->condition('e.tenant_uuid', $actor->tenant)->condition('e.status', 'accepted')
      ->condition('e.person_uuid', $actor->person, '<>');
    $query->innerJoin('agency_assignment', 'a', 'a.uuid = e.assignment_uuid AND a.tenant_uuid = e.tenant_uuid AND a.person_uuid = e.person_uuid');
    $query->condition('a.engagement_uuid', $work->uuid())->condition('a.capability', 'contributor');
    if ($unbilled) {
      $query->leftJoin('agency_time_invoice_claim', 'c', 'c.entry_uuid = e.uuid AND c.tenant_uuid = e.tenant_uuid');
      $query->isNull('c.entry_uuid')->condition('e.billable', 1);
    }
    $result = [];
    $ids = $this->pageIds($query, 'e', $after, $project === NULL ? $limit : $limit + 1);
    foreach (array_slice($ids, 0, $limit) as $id) {
      [$entry, $currentWork] = $this->statementEntry($id, $actor);
      if ($currentWork->uuid() !== $work->uuid() || $entry->get('status')->value !== 'accepted') {
        throw new ConflictHttpException('Approved document input changed.');
      }
      if ($unbilled && $this->invoiceClaim($actor->tenant, $entry->uuid()) !== NULL) {
        throw new ConflictHttpException('Unbilled document input changed.');
      }
      $result[] = $this->publicDocumentEntry($entry, $actor);
    }
    if ($project !== NULL) {
      $this->assertTimeFields($work, ['id', 'revision_id', 'title', 'commercial_kind'], $actor);
      $result = $project([
        'engagement' => (int) $work->id(),
        'revision' => (int) $work->getRevisionId(),
        'title' => (string) $work->get('title')->value,
        'kind' => (string) $work->get('commercial_kind')->value,
        'entries' => $result,
        'more' => count($ids) > $limit,
      ]);
    }
    $this->workForRead($engagement, $actor, 'reviewer');
    return $result;
  }

  /**
   * Projects current public lines for pages and revision preview.
   */
  private function publicDocumentEntry(TimeRecord $entry, TimeActor $actor): array {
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
    return $row;
  }

}
