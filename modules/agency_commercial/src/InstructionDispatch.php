<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;

/**
 * Durable instruction claims with required evidence before and after transport.
 *
 * The adapter supplies trusted table names, current authorization and the
 * evidence writer. Evidence must use this connection and throw on failure.
 * This class never receives credentials or makes a payment request. Its source
 * table is an immutable instruction snapshot; the dispatch table owns retries.
 */
final class InstructionDispatch {

  /**
   * Builds the store over an installed source and dispatch schema.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared with the required evidence writer.
   * @param string $instructions
   *   Trusted source table with id, version, profile_id, digest, instruction.
   * @param string $dispatch
   *   Trusted dispatch table matching the documented storage contract.
   * @param string $keyPrefix
   *   Stable command namespace. Preserve it across adapter upgrades.
   * @param \Closure $evidence
   *   Required writer receiving claim and outcome, in this transaction.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly string $instructions,
    private readonly string $dispatch,
    private readonly string $keyPrefix,
    private readonly \Closure $evidence,
  ) {
    foreach ([$instructions, $dispatch] as $table) {
      if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('invalid_table');
      }
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $keyPrefix)) {
      throw new \InvalidArgumentException('invalid_key_namespace');
    }
  }

  /**
   * Commits a claim before the caller may send, preserving the first retry key.
   *
   * Callers must recheck current explicit operator authorization on every call.
   * A parent transaction is refused: returning from its savepoint would not
   * make the claim durable before an external request.
   */
  public function claim(int $profileId, string $instructionId, int $now): array {
    $this->requireRoot();
    if ($profileId < 1 || !Uuid::isValid($instructionId) || $now < 1) {
      throw new \LogicException('not_found');
    }
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->locked($instructionId);
      if (!$row || (int) $row['profile_id'] !== $profileId
        || (int) $row['version'] !== 1
        || !hash_equals($row['digest'], hash('sha256', $row['instruction']))) {
        throw new \LogicException('not_found');
      }
      if ($row['state'] === 'sending'
        && (int) $row['changed'] > $now - InstructionReleasePolicy::STALE_AFTER) {
        throw new \LogicException('in_progress');
      }
      if ($row['state'] !== 'sending'
        && !in_array($row['state'], InstructionReleasePolicy::RELEASABLE, TRUE)) {
        throw new \LogicException('not_releasable');
      }
      $claim = [
        'id' => $instructionId,
        'profile_id' => $profileId,
        'version' => 1,
        'digest' => $row['digest'],
        'command_key' => $row['command_key'] ?: $this->keyPrefix . hash('sha256', $row['id'] . ':' . $row['version'] . ':' . $row['digest']),
        'attempt' => (int) $row['attempts'] + 1,
        'prior' => $row['state'],
      ];
      $this->database->update($this->dispatch)->fields([
        'state' => 'sending',
        'command_key' => $claim['command_key'],
        'attempts' => $claim['attempt'],
        'outcome' => NULL,
        'changed' => $now,
      ])->condition('instruction_id', $instructionId)->execute();
      ($this->evidence)($claim, ['state' => 'sending']);
      self::commit($transaction);
      return $claim;
    }
    catch (\LogicException $refused) {
      $this->rollBack($transaction);
      throw $refused;
    }
    catch (\Throwable $error) {
      $this->rollBack($transaction);
      throw new \RuntimeException('claim_unrecorded', 0, $error);
    }
  }

  /**
   * Persists an outcome only for the exact current attempt and source scope.
   *
   * A stable external command key identifies retries, not a particular attempt.
   * The attempt counter prevents an old sender completing a replacement claim.
   */
  public function record(array $claim, array $outcome, int $now): void {
    $this->requireRoot();
    $this->validateOutcome($outcome);
    $transaction = $this->database->startTransaction();
    try {
      $row = $this->locked((string) ($claim['id'] ?? ''));
      if (!$row || $row['state'] !== 'sending'
        || (int) $row['profile_id'] !== ($claim['profile_id'] ?? NULL)
        || (int) $row['version'] !== ($claim['version'] ?? NULL)
        || (int) $row['attempts'] !== ($claim['attempt'] ?? NULL)
        || $row['command_key'] !== ($claim['command_key'] ?? NULL)
        || $row['digest'] !== ($claim['digest'] ?? NULL)
        || !hash_equals($row['digest'], hash('sha256', $row['instruction']))) {
        throw new \LogicException('claim_lost');
      }
      // A pre-send failure cannot erase a prior attempt's uncertain delivery.
      if ($outcome['state'] === 'failed'
        && in_array($claim['prior'], ['uncertain', 'sending'], TRUE)) {
        $outcome['state'] = 'uncertain';
      }
      $updated = $this->database->update($this->dispatch)->fields([
        'state' => $outcome['state'],
        'outcome' => $outcome['reason'],
        'obligation_id' => $outcome['obligation_id'],
        'obligation_version' => $outcome['obligation_version'],
        'changed' => $now,
      ])->condition('instruction_id', $claim['id'])
        ->condition('state', 'sending')
        ->condition('command_key', $claim['command_key'])
        ->condition('attempts', $claim['attempt'])->execute();
      if ($updated !== 1) {
        throw new \LogicException('claim_lost');
      }
      ($this->evidence)($claim, $outcome);
      self::commit($transaction);
    }
    catch (\Throwable $error) {
      $this->rollBack($transaction);
      throw new \RuntimeException('outcome_unrecorded', 0, $error);
    }
  }

  /**
   * Locks both source and dispatch through the supported database query API.
   */
  private function locked(string $id): array|false {
    $query = $this->database->select($this->instructions, 'i');
    $query->innerJoin($this->dispatch, 'd', 'd.instruction_id = i.id');
    $query->fields('i', ['id', 'version', 'profile_id', 'digest', 'instruction'])
      ->fields('d', ['state', 'changed', 'command_key', 'attempts'])
      ->condition('i.id', $id);
    $query->forUpdate();
    return $query->execute()->fetchAssoc();
  }

  /**
   * Refuses uncommitted outer transactions before any state change.
   */
  private function requireRoot(): void {
    if ($this->database->inTransaction()) {
      throw new \LogicException('outer_transaction');
    }
  }

  /**
   * Accepts only the bounded transport result, never arbitrary response data.
   */
  private function validateOutcome(array $outcome): void {
    $fields = ['state', 'reason', 'obligation_id', 'obligation_version'];
    if (count($outcome) !== count($fields) || array_diff($fields, array_keys($outcome))
      || !in_array($outcome['state'], ['accepted', 'refused', 'failed', 'uncertain'], TRUE)) {
      throw new \LogicException('invalid_outcome');
    }
    if ($outcome['state'] === 'accepted') {
      if ($outcome['reason'] !== NULL || !is_string($outcome['obligation_id'])
        || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $outcome['obligation_id'])
        || !is_int($outcome['obligation_version']) || $outcome['obligation_version'] < 1
        || $outcome['obligation_version'] > 2147483647) {
        throw new \LogicException('invalid_outcome');
      }
    }
    elseif (!is_string($outcome['reason'])
      || (!in_array($outcome['reason'], [
        'internal', 'transport', 'token_unavailable', 'token_refused',
        'token_invalid', 'issuer_unauthorized', 'not_found_or_denied',
        'fault_invalid_request', 'ineligible', 'idempotency_conflict',
        'unrecognized_response',
      ], TRUE) && !preg_match('/^http_[1-5][0-9]{2}$/D', $outcome['reason']))
      || $outcome['obligation_id'] !== NULL || $outcome['obligation_version'] !== NULL) {
      throw new \LogicException('invalid_outcome');
    }
  }

  /**
   * Preserves the operation failure and recovers a failed PostgreSQL COMMIT.
   *
   * A deferred constraint may end the client transaction while Drupal still
   * considers it active. Reopen and roll back to deliver failure callbacks;
   * merely voiding the stack would incorrectly report successful commitment.
   */
  private function rollBack(?Transaction $transaction): void {
    if ($transaction === NULL) {
      return;
    }
    try {
      $transaction->rollBack();
      return;
    }
    catch (\Throwable) {
      // Preserve the original operation error; try manager recovery below.
    }
    try {
      $manager = $this->database->transactionManager();
      if (!$manager->has($transaction->name()) || !$manager->inTransaction()) {
        return;
      }
      $client = $this->database->getClientConnection();
      if ($client instanceof \PDO && !$client->inTransaction()) {
        $client->beginTransaction();
        $transaction->rollBack();
      }
    }
    catch (\Throwable) {
      // The command still refuses; no transport authority is returned.
    }
  }

  /**
   * Commits the owned root before exposing the receipt on supported cores.
   *
   * @param-out null $transaction
   */
  private static function commit(?Transaction &$transaction): void {
    if ($transaction !== NULL && version_compare(\Drupal::VERSION, '11.3.0', '>=')) {
      $transaction->commitOrRelease();
    }
    elseif ($transaction !== NULL) {
      // Retain the wrapper through legacy completion so a rejected COMMIT can
      // roll back its original transaction ID and notify failure callbacks.
      $transaction->__destruct();
    }
    $transaction = NULL;
  }

}
