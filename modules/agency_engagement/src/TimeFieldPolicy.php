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

  /**
   * Every command and exact retry exposes only currently readable identities.
   */
  private function assertCommandReceipt(string $operation, array $receipt, TimeActor $actor): void {
    if ($operation === 'submissions_reviewed') {
      foreach ($receipt as $item) {
        $this->assertReceiptIdentity('agency_time_submission', $item, $actor);
      }
      return;
    }
    if ($operation === 'timer_switched' || $operation === 'timer_recovered') {
      $types = $operation === 'timer_switched'
        ? ['stopped' => 'agency_time_session', 'started' => 'agency_time_session']
        : ['session' => 'agency_time_session', 'entry' => 'agency_time_entry'];
      if (array_diff(array_keys($receipt), array_keys($types)) || count($receipt) !== 2) {
        throw new ConflictHttpException('Invalid retained command receipt.');
      }
      foreach ($types as $key => $type) {
        $this->assertReceiptIdentity($type, $receipt[$key], $actor);
      }
      return;
    }
    $type = match ($operation) {
      'engagement_created', 'engagement_configured', 'engagement_favorite' => 'agency_engagement',
      'assignment_offered', 'assignment_reoffered', 'assignment_accepted', 'assignment_declined', 'assignment_revoked' => 'agency_assignment',
      'entry_created', 'entry_corrected' => 'agency_time_entry',
      'timer_opened', 'timer_closed', 'timer_voided', 'timer_stopped' => 'agency_time_session',
      'time_submitted', 'submission_reviewed', 'week_submitted', 'week_resubmitted', 'week_returned' => 'agency_time_submission',
      'statement_issued' => 'agency_statement',
      'invoice_drafted', 'invoice_revised' => 'agency_time_invoice',
      'amendment_proposed', 'amendment_reviewed' => 'agency_time_amendment',
      'entry_copied', 'entry_split', 'entry_moved', 'edit_undone' => 'agency_time_edit',
      default => throw new \LogicException('Unknown time command receipt shape.'),
    };
    if ($type === 'agency_time_edit') {
      foreach ($receipt['entries'] as $pin) {
        $this->assertReceiptIdentity('agency_time_entry', $pin, $actor, FALSE);
      }
      unset($receipt['entries']);
    }
    if ($operation === 'timer_closed') {
      $this->assertReceiptIdentity('agency_time_entry', $receipt['entry'], $actor);
      unset($receipt['entry']);
    }
    $this->assertReceiptIdentity($type, $receipt, $actor);
  }

  /**
   * Binds a minimized receipt to its exact retained revision and field policy.
   */
  private function assertReceiptIdentity(string $type, array $receipt, TimeActor $actor, bool $uuid = TRUE): void {
    $keys = $uuid ? ['id', 'uuid', 'revision'] : ['id', 'revision'];
    if (count($receipt) !== count($keys) || array_diff(array_keys($receipt), $keys)
      || !is_int($receipt['id'] ?? NULL) || !is_int($receipt['revision'] ?? NULL)) {
      throw new ConflictHttpException('Invalid retained command identity.');
    }
    $record = $this->readRevision($this->load($type, $receipt['id'], $actor), $receipt['revision']);
    if ($uuid && ($receipt['uuid'] ?? NULL) !== $record->uuid()) {
      throw new ConflictHttpException('Retained command identity changed.');
    }
    $fields = $uuid ? ['id', 'uuid', 'revision_id'] : ['id', 'revision_id'];
    $this->assertTimeFields($record, $fields, $actor);
  }

}
