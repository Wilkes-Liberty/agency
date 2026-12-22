<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\agency_intake\Exception\UncertainRequestDelivery;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;

/**
 * Claims due outbox intents and fences host-supplied action outcomes.
 *
 * Hosts retain source eligibility, quarantine, current policy, transport and
 * credentials. Constructed by adapters; no default hatch or schema is
 * installed. Invoke outside an enclosing database transaction so claims and
 * remote work share no savepoint.
 */
final class OutboxActions {

  public function __construct(
    private readonly Connection $database,
    private readonly OutboxReceipts $receipts,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly string $lockPrefix,
  ) {
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $lockPrefix)) {
      throw new \InvalidArgumentException('Invalid outbox action lock prefix.');
    }
  }

  /**
   * Drains due intents, isolating one action's persistence failure from others.
   *
   * @param int $limit
   *   Maximum due intents to visit.
   * @param \Closure(string, string):void $process
   *   Receives submission UUID and action; typically calls process().
   */
  public function drain(int $limit, \Closure $process): void {
    if ($this->database->inTransaction()) {
      return;
    }
    foreach ($this->receipts->due($limit) as $row) {
      try {
        $process($row->submission_uuid, $row->action);
      }
      catch (\Throwable) {
        // A local persistence failure must not prevent other receipts/actions.
      }
    }
  }

  /**
   * Processes one mapped action with prepare and effect callbacks.
   *
   * Prepare receives the loaded snapshot. Return NULL to skip without changing
   * the row. Return ['state' => ..., 'result' => ..., 'error' => ...] to finish
   * without claiming or calling the effect (policy denial, interrupted local
   * work). Return ['payload' => mixed] to claim and run the effect.
   *
   * Effect receives the claimed snapshot and payload. Return
   * ['state' => succeeded|queued|dead|pending_reconcile, 'result' => '',
   * 'error' => '']. UncertainRequestDelivery finishes as pending_reconcile;
   * other effect exceptions finish as queued for retry. After the effect
   * returns, completion errors propagate without scheduling another attempt.
   */
  public function process(string $uuid, string $action, \Closure $prepare, \Closure $effect): void {
    if ($this->database->inTransaction()) {
      return;
    }
    $lockId = $this->lockPrefix . $uuid . ':' . $action;
    if (!$this->lock->acquire($lockId, 120)) {
      return;
    }
    try {
      $row = $this->receipts->load($uuid, $action);
      if ($row === NULL
        || !in_array($row->state, ['queued', 'running'], TRUE)
        || (int) $row->available > $this->time->getCurrentTime()) {
        return;
      }
      $decision = $prepare($row);
      if ($decision === NULL) {
        return;
      }
      if (!is_array($decision)) {
        throw new \InvalidArgumentException('Outbox prepare must return NULL or an array.');
      }
      if (isset($decision['state'])) {
        $this->finishDecision($row, $this->outcomeFields($decision));
        return;
      }
      $claimed = $this->receipts->claim($row);
      if ($claimed === NULL) {
        return;
      }
      try {
        $outcome = $effect($claimed, $decision['payload'] ?? NULL);
      }
      catch (UncertainRequestDelivery $error) {
        $this->receipts->finish($claimed, 'pending_reconcile', '', $this->errorClass($error));
        return;
      }
      catch (\Throwable $error) {
        $this->receipts->finish($claimed, 'queued', '', $this->errorClass($error));
        return;
      }
      // The effect may have delivered. Leave an unfinished claim for the
      // host's interruption policy instead of retrying a completed send.
      if (!is_array($outcome) || !isset($outcome['state'])) {
        throw new \InvalidArgumentException('Outbox effect must return a state outcome.');
      }
      $this->finishDecision($claimed, $this->outcomeFields($outcome));
    }
    finally {
      $this->lock->release($lockId);
    }
  }

  /**
   * Narrows host callback arrays to the sealed finish shape.
   *
   * @param array<mixed, mixed> $fields
   *   Prepare or effect return value that includes state.
   *
   * @return array{state: string, result: string, error: string}
   *   Bounded outcome fields for OutboxReceipts::finish().
   */
  private function outcomeFields(array $fields): array {
    if (!isset($fields['state']) || !is_string($fields['state'])) {
      throw new \InvalidArgumentException('Outbox outcome requires a string state.');
    }
    return [
      'state' => $fields['state'],
      'result' => isset($fields['result']) && is_string($fields['result']) ? $fields['result'] : '',
      'error' => isset($fields['error']) && is_string($fields['error']) ? $fields['error'] : '',
    ];
  }

  /**
   * Persists a bounded outcome against the observed attempt.
   *
   * @param object $row
   *   Claimed or loaded outbox receipt passed to OutboxReceipts::finish().
   * @param array{state: string, result: string, error: string} $decision
   *   Finish fields. State must be an OutboxReceipts outcome.
   */
  private function finishDecision(object $row, array $decision): void {
    $this->receipts->finish($row, $decision['state'], $decision['result'], $decision['error']);
  }

  /**
   * Stores only a class name, never exception text or payload.
   */
  private function errorClass(\Throwable $error): string {
    $class = $error::class;
    return strlen($class) > 255 ? substr($class, 0, 255) : $class;
  }

}
