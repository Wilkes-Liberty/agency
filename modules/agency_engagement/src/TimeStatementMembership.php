<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Exact statement membership derived from retained UUIDs and body selectors.
 */
final class TimeStatementMembership {

  /**
   * Validates identities without granting access or changing frozen snapshots.
   */
  public static function rows(Connection $database, array $record): array {
    foreach (['tenant_uuid', 'uuid', 'organization_uuid'] as $field) {
      if (!is_string($record[$field] ?? NULL) || !Uuid::isValid($record[$field])) {
        throw new ConflictHttpException('Invalid retained statement identity.');
      }
    }
    if (($record['status'] ?? NULL) !== 'issued') {
      throw new ConflictHttpException('Unsupported retained statement state.');
    }
    $works = json_decode($record['engagement_uuids'], TRUE, 8, JSON_THROW_ON_ERROR);
    $body = json_decode($record['body'], TRUE, 32, JSON_THROW_ON_ERROR);
    $groups = $body['groups'] ?? NULL;
    if (!is_array($works) || !array_is_list($works) || !$works || count($works) > 100
      || !is_array($groups) || !array_is_list($groups) || count($groups) !== count($works)) {
      throw new ConflictHttpException('Invalid retained statement membership.');
    }
    $ids = [];
    foreach ($groups as $group) {
      $id = is_array($group) ? ($group['engagement'] ?? NULL) : NULL;
      if (!is_int($id) || $id < 1 || isset($ids[$id])) {
        throw new ConflictHttpException('Invalid retained statement group.');
      }
      $ids[$id] = TRUE;
    }
    $result = [];
    foreach ($works as $uuid) {
      if (!is_string($uuid) || !Uuid::isValid($uuid) || isset($result[$uuid])) {
        throw new ConflictHttpException('Invalid retained statement work.');
      }
      $id = $database->select('agency_engagement', 'e')->fields('e', ['id'])
        ->condition('uuid', $uuid)->condition('tenant_uuid', $record['tenant_uuid'])->execute()->fetchField();
      if ($id === FALSE || !isset($ids[(int) $id])) {
        throw new ConflictHttpException('Statement UUID and frozen selector disagree.');
      }
      unset($ids[(int) $id]);
      $result[$uuid] = [
        'tenant_uuid' => $record['tenant_uuid'],
        'statement_uuid' => $record['uuid'],
        'engagement_uuid' => $uuid,
      ];
    }
    ksort($result);
    return array_values($result);
  }

}
