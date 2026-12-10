<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Utility\UpdateException;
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

  /**
   * Installs an owned index from validated native history during update.
   */
  public static function installIndex(Connection $database, array $definition): void {
    $schema = $database->schema();
    $table = 'agency_time_statement_work';
    if ($schema->tableExists($table)) {
      throw new UpdateException('Statement membership storage already exists; verify ownership before retrying.');
    }
    // Validate before DDL. MySQL DDL commits implicitly, so do not put creation
    // inside the writer transaction. Recheck all source rows after locking.
    foreach ($database->select('agency_statement', 's')->fields('s')->execute()->fetchAll() as $record) {
      self::rows($database, (array) $record);
    }
    $schema->createTable($table, $definition);
    $transaction = $database->startTransaction();
    try {
      $mutex = $database->select('agency_time_mutex', 'm')->fields('m', ['id']);
      $mutex->condition('id', 1);
      $mutex->forUpdate();
      if ((int) $mutex->execute()->fetchField() !== 1) {
        throw new UpdateException('Native statement writer boundary is unavailable.');
      }
      foreach ($database->select('agency_statement', 's')->fields('s')->execute()->fetchAll() as $record) {
        foreach (self::rows($database, (array) $record) as $row) {
          $database->insert($table)->fields($row)->execute();
        }
      }
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($database, $transaction);
      // This invocation created the index; never remove a pre-existing store.
      $schema->dropTable($table);
      throw $error;
    }
  }

}
