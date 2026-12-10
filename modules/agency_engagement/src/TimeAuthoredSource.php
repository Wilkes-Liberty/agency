<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Supplemental prose shares the native source's current authority and root.
 */
trait TimeAuthoredSource {

  /**
   * Runs source-bound prose work without handing out a writable native entity.
   *
   * The callback receives scalar fields and the same database connection.
   * It may append host prose and required audit inside this root only. It must
   * not change native records, replace the root, or perform external work.
   * Expected UUID, revision, source hash and prose version checks belong inside
   * the callback before any host write. Historical sources are not selected.
   */
  public function withAuthoredSource(string $type, int $id, \Closure $operation): mixed {
    $permission = match ($type) {
      'agency_engagement' => 'coordinate',
      'agency_time_entry' => 'record',
      'agency_time_submission' => 'review',
      default => throw new AccessDeniedHttpException(),
    };
    $result = $this->scope(function () use ($type, $id, $operation, $permission): array {
      $actor = $this->environment->actor($permission);
      $this->serialize();
      $source = $this->authoredSourceProjection($this->authoredSourceRecord($type, $id, $actor), $actor);
      $result = $operation($source, $this->database);
      $this->sameActor($actor, $permission);
      $current = $this->authoredSourceProjection($this->authoredSourceRecord($type, $id, $actor), $actor);
      if ($current !== $source) {
        throw new ConflictHttpException('Authored source or field authority changed.');
      }
      return [$result];
    });
    return $result[0];
  }

  /**
   * Closed source policy matches the corresponding private editing door.
   */
  private function authoredSourceRecord(string $type, int $id, TimeActor $actor): TimeRecord {
    return match ($type) {
      'agency_engagement' => $this->engagement($id, $actor),
      'agency_time_entry' => $this->ownEntry($id, $actor),
      'agency_time_submission' => $this->reviewable($id, $actor),
      default => throw new AccessDeniedHttpException(),
    };
  }

  /**
   * Field Guard and other field restrictions may narrow the closed allowlist.
   */
  private function authoredSourceProjection(TimeRecord $record, TimeActor $actor): array {
    $accounts = $this->entities->getStorage('user');
    $accounts->resetCache([$actor->uid]);
    $account = $accounts->load($actor->uid);
    if (!$account instanceof AccountInterface) {
      throw new AccessDeniedHttpException();
    }
    $names = match ($record->getEntityTypeId()) {
      'agency_engagement' => ['title'],
      'agency_time_entry' => ['note', 'public_summary', 'task_label'],
      'agency_time_submission' => ['return_reason'],
      default => throw new AccessDeniedHttpException(),
    };
    $access = $this->entities->getAccessControlHandler($record->getEntityTypeId());
    $access->resetCache();
    $fields = [];
    foreach ($names as $name) {
      $field = $record->get($name);
      if (!$field->access('view', $account) || !$field->access('edit', $account)) {
        continue;
      }
      $fields[$name] = [
        'value' => $field->value,
        'source_hash' => hash('sha256', json_encode($field->getValue(), JSON_THROW_ON_ERROR)),
      ];
    }
    if ($fields === []) {
      throw new AccessDeniedHttpException();
    }
    return ['entity_type' => $record->getEntityTypeId()] + $this->receipt($record) + ['fields' => $fields];
  }

}
