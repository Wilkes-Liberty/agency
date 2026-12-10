<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Native projections and changes retain configured field policy restrictions.
 */
trait TimeFieldPolicy {

  /**
   * Field decisions must remain true through the owned root's final boundary.
   *
   * @var array<array{TimeRecord, array, TimeActor, string}>
   */
  private array $fieldChecks = [];

  /**
   * Field access uses the resolved actor, never an ambient administrator.
   */
  private function fieldAccount(TimeActor $actor): AccountInterface {
    $storage = $this->entities->getStorage('user');
    $storage->resetCache([$actor->uid]);
    $account = $storage->load($actor->uid);
    if (!$account instanceof AccountInterface) {
      throw new AccessDeniedHttpException();
    }
    return $account;
  }

  /**
   * Refuses a complete projection or mutation if a required field is denied.
   */
  private function assertTimeFields(TimeRecord $record, array $names, TimeActor $actor, string $operation = 'view', bool $remember = TRUE): void {
    $account = $this->fieldAccount($actor);
    $this->entities->getAccessControlHandler($record->getEntityTypeId())->resetCache();
    foreach ($names as $name) {
      if (!$record->get($name)->access($operation, $account)) {
        throw new AccessDeniedHttpException('Current field policy refuses this time operation.');
      }
    }
    if ($remember) {
      $this->fieldChecks[] = [$record, $names, $actor, $operation];
    }
  }

  /**
   * Unchanged private fields do not require an unrelated edit grant.
   */
  private function assertTimeFieldChanges(TimeRecord $record, TimeActor $actor): void {
    $prior = $record->isNew() ? NULL : $this->entities->getStorage($record->getEntityTypeId())->loadUnchanged($record->id());
    if (($prior !== NULL && !$prior instanceof TimeRecord) || (!$record->isNew() && $prior === NULL)) {
      throw new ConflictHttpException('The current time record is unavailable.');
    }
    $system = [
      'id', 'uuid', 'revision_id', 'revision_user', 'revision_created',
      'revision_log_message', 'revision_default', 'created', 'changed', 'tenant_uuid',
    ];
    $changed = [];
    foreach ($record->getFields() as $name => $field) {
      if ($field->getFieldDefinition()->isComputed() || in_array($name, $system, TRUE)) {
        continue;
      }
      if ($prior !== NULL ? $field->getValue() !== $prior->get($name)->getValue() : !$field->isEmpty()) {
        $changed[] = $name;
      }
    }
    $this->assertTimeFields($record, $changed, $actor, 'edit');
  }

}
