<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Appends actor-bound activities with durable replay and current authorization.
 */
final class ActivityAppend {

  /**
   * Constructs an activity writer over an explicitly mapped host record type.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $account,
    private readonly \Closure $authorize,
    private readonly \Closure $persist,
    private readonly string $activityType,
    private readonly string $lockPrefix,
    private readonly string $receipts,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $receipts)) {
      throw new \InvalidArgumentException('Invalid activity receipt table.');
    }
  }

  /**
   * Writes one bounded activity; a request cannot move to another parent.
   *
   * @param array<string, mixed> $values
   *   Activity fields validated again by the host's guarded record writer.
   * @param string $request
   *   Actor-scoped request key.
   * @param bool $agent
   *   Whether the host must apply its governed-tool policy.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The committed activity or authorized original receipt.
   */
  public function append(array $values, string $request, bool $agent = FALSE): ContentEntityInterface {
    $allowed = [
      'opportunity', 'client_user', 'type', 'summary', 'occurred_at',
      'external_reference',
    ];
    if (array_diff(array_keys($values), $allowed)
      || !preg_match('/^[A-Za-z0-9-]{16,100}$/D', $request)) {
      throw new \InvalidArgumentException('Invalid activity input or request key.');
    }
    ksort($values);
    $fingerprint = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    $key = hash('sha256', $this->account->id() . ':' . $request);
    $storage = $this->entities->getStorage($this->activityType);
    $transaction = $this->database->startTransaction();
    try {
      $this->database->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [
        ':key' => $this->lockPrefix . $key,
      ]);
      $ids = $storage->getQuery()->accessCheck(FALSE)->condition('idempotency_key', $key)->range(0, 1)->execute();
      if ($ids) {
        $id = reset($ids);
        $storage->resetCache([$id]);
        $record = $storage->loadUnchanged($id);
        if (!$record instanceof ContentEntityInterface) {
          throw new \LogicException('The activity receipt is unavailable.');
        }
        $receipt = $this->database->select($this->receipts, 'r')->fields('r')
          ->condition('request_key', $key)->execute()->fetchAssoc();
        if (!$receipt || (int) $receipt['activity_id'] !== (int) $record->id()) {
          throw new \LogicException('The original activity input receipt is unavailable; inspect the existing activity before retrying.');
        }
        if (!hash_equals($receipt['input_hash'], $fingerprint)) {
          throw new \InvalidArgumentException('This activity request key was already used with different input.');
        }
        if (!(($this->authorize)($record, $agent))) {
          throw new AccessDeniedHttpException();
        }
      }
      else {
        $record = $storage->create($values + ['idempotency_key' => $key]);
        if (!$record instanceof ContentEntityInterface) {
          throw new \LogicException('Activity storage must create content records.');
        }
        ($this->persist)($record, $agent ? 'agent_activity' : 'activity');
        if ((int) $record->id() < 1) {
          throw new \LogicException('Activity writer did not persist a record.');
        }
        $this->database->insert($this->receipts)->fields([
          'request_key' => $key,
          'input_hash' => $fingerprint,
          'activity_id' => (int) $record->id(),
        ])->execute();
      }
      IntakeTransaction::commit($transaction);
      return $record;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      $storage->resetCache();
      throw $error;
    }
  }

}
