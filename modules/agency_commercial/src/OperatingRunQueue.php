<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Serializes work claims and rejects results from expired workers.
 */
final class OperatingRunQueue {

  /**
   * Dedicated queue seats and bounded attempt/lease policy.
   */
  public const SEATS = OperatingRuns::SEATS;
  public const MAX_ATTEMPTS = OperatingRuns::MAX_ATTEMPTS;
  public const LEASE_SECONDS = OperatingRuns::LEASE_SECONDS;

  /**
   * Constructs an explicit queue composition; no global hatch is activated.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by queue persistence and required evidence.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Current clock used for leases and retry eligibility.
   * @param string $table
   *   Installed queue table following OPERATING_RUN_QUEUE.md.
   * @param \Closure $actor
   *   Current authorized credential: seat string and positive integer ID.
   * @param \Closure $lockSeat
   *   Transaction-scoped exclusive lock for the supplied seat. It must share
   *   this connection and throw on failure; never use a process-local lock.
   * @param \Closure $evidence
   *   Required evidence receiving ID, attempt, outcome and digest.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly string $table,
    private readonly \Closure $actor,
    private readonly \Closure $lockSeat,
    private readonly \Closure $evidence,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
      throw new \InvalidArgumentException('Invalid operating queue mapping.');
    }
  }

  /**
   * Claims one due job, with at most one active job per credential seat.
   */
  public function claim(): ?array {
    $identity = $this->identity();
    $seat = $identity['seat'];
    $transaction = $this->database->startTransaction();
    try {
      ($this->lockSeat)($seat);
      $this->authorize($identity);
      $now = $this->time->getCurrentTime();
      $expiryQuery = $this->database->select($this->table, 'r')->fields('r', ['id', 'attempts'])
        ->condition('seat', $seat)->condition('status', 'running')
        ->condition('lease_until', $now, '<=')->condition('attempts', self::MAX_ATTEMPTS, '>=')
        ->range(0, 100);
      $expiryQuery->forUpdate();
      $expired = $expiryQuery->execute()->fetchAll((enum_exists(FetchAs::class) ? FetchAs::Associative : \PDO::FETCH_ASSOC));
      foreach ($expired as $run) {
        $this->database->update($this->table)->fields([
          'status' => 'failed',
          'failure_code' => 'lease_expired',
          'finished_at' => $now,
          'changed' => $now,
        ])->condition('id', $run['id'])->execute();
        $this->record((int) $run['id'], (int) $run['attempts'], 'lease_expired');
      }
      $activeQuery = $this->database->select($this->table, 'r')->fields('r', ['id'])->condition('seat', $seat)
        ->condition('status', 'running')->condition('lease_until', $now, '>')->range(0, 1);
      $activeQuery->forUpdate();
      $active = $activeQuery->execute()->fetchField();
      if ($active) {
        IntakeTransaction::commit($transaction);
        return NULL;
      }
      $query = $this->database->select($this->table, 'r')->fields('r');
      $expired = $query->andConditionGroup()->condition('status', 'running')->condition('lease_until', $now, '<=');
      $eligible = $query->orConditionGroup()->condition('status', 'queued')->condition($expired);
      $query->condition('seat', $seat)->condition($eligible)->condition('available_at', $now, '<=')
        ->condition('attempts', self::MAX_ATTEMPTS, '<')->orderBy('scheduled_at')->orderBy('id')->range(0, 1);
      $query->forUpdate();
      $row = $query->execute()->fetchAssoc();
      if (!$row) {
        IntakeTransaction::commit($transaction);
        return NULL;
      }
      if ($row['status'] === 'running') {
        $this->record((int) $row['id'], (int) $row['attempts'], 'lease_expired');
      }
      $lease = bin2hex(random_bytes(32));
      $attempt = (int) $row['attempts'] + 1;
      $this->database->update($this->table)->fields([
        'status' => 'running',
        'attempts' => $attempt,
        'claimant' => $identity['id'],
        'lease_hash' => hash('sha256', $lease),
        'lease_until' => $now + self::LEASE_SECONDS,
        'failure_code' => '',
        'context_hash' => '',
        'context_reads' => 0,
        'changed' => $now,
      ])->condition('id', $row['id'])->execute();
      $this->record((int) $row['id'], $attempt, 'claimed');
      $result = [
        'id' => (int) $row['id'],
        'routine' => $row['routine'],
        'scheduled_at' => (int) $row['scheduled_at'],
        'attempt' => $attempt,
        'lease' => $lease,
        'lease_until' => $now + self::LEASE_SECONDS,
      ];
      IntakeTransaction::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Binds the attempt to one source context, with a finite read budget.
   */
  public function context(int $id, string $lease, array $context): array {
    $identity = $this->identity();
    $seat = $identity['seat'];
    $hash = $this->contextHash($context);
    $transaction = $this->database->startTransaction();
    try {
      ($this->lockSeat)($seat);
      $this->authorize($identity);
      $row = $this->owned($id, $lease, $seat, $identity['id']);
      $this->assertLive($row);
      if ((int) $row['context_reads'] >= 4 || $row['context_hash'] !== '' && !hash_equals($row['context_hash'], $hash)) {
        throw new \LogicException('Context changed or the run read budget is exhausted.');
      }
      $this->database->update($this->table)->fields([
        'context_hash' => $hash,
        'context_reads' => (int) $row['context_reads'] + 1,
      ])->condition('id', $id)->execute();
      $this->record($id, (int) $row['attempts'], 'context_read', $hash);
      IntakeTransaction::commit($transaction);
      return $context;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Persists a result once; exact lost-response retries remain successful.
   *
   * References come from the source projection service, never a tool input.
   */
  public function complete(int $id, string $lease, array $draft, array $context): void {
    $identity = $this->identity();
    $seat = $identity['seat'];
    $contextHash = $this->contextHash($context);
    $encoded = (new OperatingDraft())->encode($draft, array_column($context['records'] ?? [], 'reference'));
    $hash = hash('sha256', $encoded);
    $transaction = $this->database->startTransaction();
    try {
      ($this->lockSeat)($seat);
      $this->authorize($identity);
      $row = $this->owned($id, $lease, $seat, $identity['id']);
      if (!$row['context_hash'] || !hash_equals($row['context_hash'], $contextHash)) {
        throw new \LogicException('Read the current authorized context before submitting.');
      }
      if ($row['status'] === 'succeeded' && hash_equals($row['result_hash'], $hash)) {
        IntakeTransaction::commit($transaction);
        return;
      }
      $this->assertLive($row);
      $this->database->update($this->table)->fields([
        'status' => 'succeeded',
        'finished_at' => $this->time->getCurrentTime(),
        'draft' => $encoded,
        'result_hash' => $hash,
        'changed' => $this->time->getCurrentTime(),
      ])->condition('id', $id)->execute();
      $this->record($id, (int) $row['attempts'], 'succeeded', $hash);
      IntakeTransaction::commit($transaction);
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Records a bounded failure code without storing exception or prompt text.
   */
  public function fail(int $id, string $lease, string $code): void {
    $identity = $this->identity();
    $seat = $identity['seat'];
    if (!in_array($code, OperatingRuns::FAILURE_CODES, TRUE)) {
      throw new \InvalidArgumentException('Unknown operating run failure.');
    }
    $transaction = $this->database->startTransaction();
    try {
      ($this->lockSeat)($seat);
      $this->authorize($identity);
      $row = $this->owned($id, $lease, $seat, $identity['id']);
      // The same worker may retry acknowledgement, but not change its outcome.
      if (in_array($row['status'], ['queued', 'failed'], TRUE) && $row['failure_code'] === $code) {
        IntakeTransaction::commit($transaction);
        return;
      }
      $this->assertLive($row);
      $now = $this->time->getCurrentTime();
      $this->database->update($this->table)->fields([
        'status' => (int) $row['attempts'] >= self::MAX_ATTEMPTS ? 'failed' : 'queued',
        'available_at' => $now + 60 * (2 ** (int) $row['attempts']),
        'failure_code' => $code,
        'finished_at' => (int) $row['attempts'] >= self::MAX_ATTEMPTS ? $now : 0,
        'changed' => $now,
      ])->condition('id', $id)->execute();
      $this->record($id, (int) $row['attempts'], $code, '');
      IntakeTransaction::commit($transaction);
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Validates current authorization rather than trusting caller-selected seats.
   *
   * @return array{seat: string, id: int}
   *   Credential identity selected by the installed authority adapter.
   */
  private function identity(): array {
    $identity = ($this->actor)();
    if (!is_array($identity) || !in_array($identity['seat'] ?? NULL, self::SEATS, TRUE)
      || !is_int($identity['id'] ?? NULL) || $identity['id'] < 1) {
      throw new AccessDeniedHttpException('An authorized operating credential is required.');
    }
    return ['seat' => $identity['seat'], 'id' => $identity['id']];
  }

  /**
   * Rechecks credential authority after acquiring the seat serialization lock.
   */
  private function authorize(array $identity): void {
    if ($this->identity() !== $identity) {
      throw new AccessDeniedHttpException('Operating credential authority changed.');
    }
  }

  /**
   * Requires the exact authenticated claimant and unguessable lease.
   */
  private function owned(int $id, string $lease, string $seat, int $actorId): array {
    if (!preg_match('/^[a-f0-9]{64}$/D', $lease)) {
      throw new AccessDeniedHttpException('Invalid operating run lease.');
    }
    $query = $this->database->select($this->table, 'r')->fields('r')
      ->condition('id', $id)->condition('seat', $seat)
      ->condition('claimant', $actorId);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row || !hash_equals($row['lease_hash'], hash('sha256', $lease))) {
      throw new AccessDeniedHttpException('Invalid operating run lease.');
    }
    return $row;
  }

  /**
   * A failed, finished or expired attempt cannot accept a new result.
   */
  private function assertLive(array $row): void {
    if ($row['status'] !== 'running' || (int) $row['lease_until'] <= $this->time->getCurrentTime()) {
      throw new \LogicException('The operating run lease is no longer active.');
    }
  }

  /**
   * Caps the projection independently of the model response budget.
   */
  private function contextHash(array $context): string {
    $json = json_encode($context, JSON_THROW_ON_ERROR);
    if (strlen($json) > 32768) {
      throw new \LogicException('Operating context exceeds the run limit.');
    }
    return hash('sha256', $json);
  }

  /**
   * Keeps per-attempt evidence without leases, source values or model text.
   */
  private function record(int $id, int $attempt, string $outcome, string $hash = ''): void {
    ($this->evidence)($id, $attempt, $outcome, $hash);
  }

}
