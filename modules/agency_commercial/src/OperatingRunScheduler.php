<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Enqueues bounded reviews and records obsolete occurrences explicitly.
 */
final class OperatingRunScheduler {

  /**
   * Constructs an installed queue/cursor composition without activating it.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by queue, cursor and transaction-scoped locks.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Current scheduling clock.
   * @param string $queueTable
   *   Installed operating queue table.
   * @param string $clockTable
   *   Installed cursor table with one row keyed by ID 1 and integer through.
   * @param \Closure $lockScheduler
   *   Exclusive transaction lock shared by all schedulers in this partition.
   * @param \Closure $lockSeat
   *   Transaction lock shared with queue claim writers for the supplied seat.
   * @param \Drupal\agency_commercial\SharedCommercialSequence|null $sequence
   *   Explicit shared ID composition, or the existing database serial.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly string $queueTable,
    private readonly string $clockTable,
    private readonly \Closure $lockScheduler,
    private readonly \Closure $lockSeat,
    private readonly ?SharedCommercialSequence $sequence = NULL,
  ) {
    foreach ([$queueTable, $clockTable] as $table) {
      if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid operating scheduler mapping.');
      }
    }
  }

  /**
   * Advances the schedule cursor only in the transaction that records its work.
   */
  public function tick(array $routines): void {
    if (!$routines) {
      throw new \LogicException('Operating reviews require configured routines.');
    }
    $schedule = new OperatingSchedule();
    // Validate even when a repeated poll has no new interval to enumerate.
    $schedule->occurrences($routines, 0, 0);
    foreach ($routines as $routine) {
      if (!is_array($routine) || !in_array($routine['seat'] ?? NULL, OperatingRuns::SEATS, TRUE)) {
        throw new \LogicException('Operating review has an unsupported seat.');
      }
    }
    $transaction = $this->database->startTransaction();
    try {
      ($this->lockScheduler)();
      // Coalescing and claiming must share locks: a claim may have selected a
      // queued row before the scheduler marks it skipped. Stable ordering keeps
      // multi-seat scheduler ticks free of advisory-lock cycles. Old queued
      // rows may retain a former seat after a routine is reassigned.
      $seats = OperatingRuns::SEATS;
      sort($seats, SORT_STRING);
      foreach ($seats as $seat) {
        ($this->lockSeat)($seat);
      }
      $now = $this->time->getCurrentTime();
      $query = $this->database->select($this->clockTable, 'c')->fields('c', ['through'])->condition('id', 1);
      $query->forUpdate();
      $cursor = $query->execute()->fetchField();
      // First activation starts now; it does not manufacture historical runs.
      $after = $cursor === FALSE ? $now - 60 : (int) $cursor;
      if ($after >= $now) {
        IntakeTransaction::commit($transaction);
        return;
      }
      $start = max($after, $now - OperatingSchedule::MAX_WINDOW);
      $occurrences = $schedule->occurrences($routines, $start, $now);
      if ($start > $after) {
        foreach ($routines as $id => $routine) {
          // One gap marker per routine records the unenumerated old interval.
          $this->insert($id, $routine['seat'], $after + 1, $now, 'skipped', 'catchup_window_exceeded');
        }
      }
      $latest = [];
      foreach ($occurrences as $occurrence) {
        $latest[$occurrence['routine']] = $occurrence['scheduled_at'];
      }
      foreach ($occurrences as $occurrence) {
        $current = $latest[$occurrence['routine']] === $occurrence['scheduled_at'];
        $this->insert($occurrence['routine'], $occurrence['seat'], $occurrence['scheduled_at'], $now,
          $current ? 'queued' : 'skipped', $current ? '' : 'superseded_occurrence');
      }
      foreach ($latest as $routine => $instant) {
        // A leased run keeps its evidence; only unclaimed work is coalesced.
        $this->database->update($this->queueTable)->fields([
          'status' => 'skipped',
          'failure_code' => 'superseded_occurrence',
          'finished_at' => $now,
          'changed' => $now,
        ])->condition('routine', $routine)->condition('status', 'queued')->condition('scheduled_at', $instant, '<')->execute();
      }
      $this->database->merge($this->clockTable)->key('id', 1)->fields(['through' => $now])->execute();
      IntakeTransaction::commit($transaction);
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Stores no source data in an unclaimed job.
   */
  private function insert(string $routine, string $seat, int $due, int $now, string $status, string $reason): void {
    $values = [
      'routine' => $routine,
      'seat' => $seat,
      'scheduled_at' => $due,
      'available_at' => $now,
      'status' => $status,
      'failure_code' => $reason,
      'finished_at' => $status === 'skipped' ? $now : 0,
      'created' => $now,
      'changed' => $now,
    ];
    if ($this->sequence !== NULL) {
      $this->sequence->insert($this->database, $this->queueTable, $values);
    }
    else {
      $this->database->insert($this->queueTable)->fields($values)->execute();
    }
  }

}
