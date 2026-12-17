<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency\Assignment\AssignmentAuthorityInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;

/**
 * Locked assignment and reviewer reads for other modules' transactions.
 *
 * Only accepted assignments count. A retained assignment needs custody
 * proof from the time environment, which this read does not have, so it
 * reads as not current: the read fails closed.
 */
final class AssignmentAuthority implements AssignmentAuthorityInterface {

  public function __construct(private readonly Connection $database) {}

  /**
   * {@inheritdoc}
   */
  public function assignment(string $assignmentUuid): ?array {
    $row = $this->assignmentRow($assignmentUuid);
    if ($row === NULL) {
      return NULL;
    }
    return [
      'person' => (string) $row['person_uuid'],
      'current' => $row['status'] === 'accepted' && $this->activeEngagement($row),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function reviewsEngagement(string $personUuid, string $assignmentUuid): bool {
    $row = $this->assignmentRow($assignmentUuid);
    if ($row === NULL || !Uuid::isValid($personUuid) || !$this->activeEngagement($row)) {
      return FALSE;
    }
    $query = $this->database->select('agency_assignment', 'a')
      ->fields('a', ['id'])
      ->condition('tenant_uuid', $row['tenant_uuid'])
      ->condition('engagement_uuid', $row['engagement_uuid'])
      ->condition('person_uuid', $personUuid)
      ->condition('capability', 'reviewer')
      ->condition('status', 'accepted')
      ->range(0, 2);
    $query->forUpdate();
    return count($query->execute()->fetchCol()) === 1;
  }

  /**
   * Locks and reads one assignment row.
   *
   * @return array<string, string>|null
   *   The row, or NULL.
   */
  private function assignmentRow(string $assignmentUuid): ?array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Assignment authority is read inside the caller transaction.');
    }
    if (!Uuid::isValid($assignmentUuid)) {
      return NULL;
    }
    $query = $this->database->select('agency_assignment', 'a')
      ->fields('a', ['tenant_uuid', 'engagement_uuid', 'person_uuid', 'status'])
      ->condition('uuid', $assignmentUuid);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    return $row ?: NULL;
  }

  /**
   * Locks the assignment's engagement; it must be active in the same tenant.
   *
   * @param array<string, string> $assignment
   *   The assignment row.
   */
  private function activeEngagement(array $assignment): bool {
    $query = $this->database->select('agency_engagement', 'e')
      ->fields('e', ['status'])
      ->condition('uuid', $assignment['engagement_uuid'])
      ->condition('tenant_uuid', $assignment['tenant_uuid']);
    $query->forUpdate();
    return $query->execute()->fetchField() === 'active';
  }

}
