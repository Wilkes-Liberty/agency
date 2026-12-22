<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Resumable internal review; stores counts and cursors, never billing values.
 */
final class HygieneReview {

  /**
   * Constructs a mapped, explicitly scheduled review with private persistence.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed entity storage manager.
   * @param \Drupal\Core\KeyValueStore\KeyValueStoreInterface $store
   *   Private persistent state partition with atomic set semantics.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Current worker clock.
   * @param array $mapping
   *   Opportunities and profiles: type, optional bundle and trusted equality
   *   conditions. Partition the store and lock by this installation scope.
   * @param \Closure $settings
   *   Current enabled, stalled_days, batch_size and interval_seconds settings.
   * @param \Closure $acquire
   *   Non-expiring exclusive worker lock; returns false when another owns it.
   * @param \Closure $release
   *   Releases exactly this worker's acquired lock.
   * @param \Closure $profileIncomplete
   *   Validates current profile ownership and returns billing incompleteness.
   * @param \Closure $mayView
   *   Current viewer authorization, with true requesting billing count access.
   * @param \Psr\Log\LoggerInterface $logger
   *   Emits a fixed failure message, never source data or exception details.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly KeyValueStoreInterface $store,
    private readonly TimeInterface $time,
    private readonly array $mapping,
    private readonly \Closure $settings,
    private readonly \Closure $acquire,
    private readonly \Closure $release,
    private readonly \Closure $profileIncomplete,
    private readonly \Closure $mayView,
    private readonly LoggerInterface $logger,
  ) {
    foreach (['opportunities', 'profiles'] as $phase) {
      if (!is_string($mapping[$phase]['type'] ?? NULL)
        || $mapping[$phase]['type'] === ''
        || isset($mapping[$phase]['bundle']) && !is_string($mapping[$phase]['bundle'])) {
        throw new \InvalidArgumentException('Invalid hygiene record mapping.');
      }
      if (array_key_exists('conditions', $mapping[$phase]) && !is_array($mapping[$phase]['conditions'])) {
        throw new \InvalidArgumentException('Invalid hygiene scope.');
      }
      foreach ($mapping[$phase]['conditions'] ?? [] as $field => $value) {
        if (!is_string($field) || $field === '' || (!is_string($value) && !is_int($value))) {
          throw new \InvalidArgumentException('Invalid hygiene scope.');
        }
      }
    }
  }

  /**
   * Reviews at most two bounded batches per cron invocation, without sending.
   */
  public function run(): void {
    if ((($this->settings)()['enabled'] ?? NULL) === FALSE) {
      return;
    }
    if (!(($this->acquire)())) {
      return;
    }
    try {
      $store = $this->store;
      $previous = $store->get('review', []);
      $now = $this->time->getCurrentTime();
      if (($previous['next_run'] ?? 0) > $now) {
        return;
      }
      try {
        $review = $previous;
        $work = $review['work'] ?? NULL;
        if (!$work
          || ($work['stage_entered_field'] ?? 'changed') !== ($this->mapping['opportunities']['stage_entered_field'] ?? 'changed')
          || $work['stalled_days'] !== $this->setting('stalled_days', 30, 1, 365)) {
          $work = $this->start($now);
        }
        for ($batch = 0; $batch < 2 && $work['phase'] !== 'complete'; $batch++) {
          $this->batch($work);
        }
        $review['attempts'] = 0;
        $review['last_error_at'] = NULL;
        $review['status'] = $work['phase'] === 'complete' ? 'complete' : 'running';
        $review['next_run'] = $now + ($review['status'] === 'complete' ? $this->setting('interval_seconds', 3600, 300, 86400) : 60);
        if ($review['status'] === 'complete') {
          $review['last_success'] = [
            'started_at' => $work['started_at'],
            'completed_at' => $now,
            'stalled_days' => $work['stalled_days'],
            'counts' => $work['counts'],
          ];
          unset($review['work']);
        }
        else {
          $review['work'] = $work;
        }
        // One atomic key/value replacement checkpoints the complete batch.
        $store->set('review', $review);
      }
      catch (\Throwable) {
        // Preserve the prior cursor and last successful result on any failure.
        $previous['status'] = 'failed';
        $previous['attempts'] = min(7, ($previous['attempts'] ?? 0) + 1);
        $previous['last_error_at'] = $now;
        $previous['next_run'] = $now + min(3600, 60 * 2 ** ($previous['attempts'] - 1));
        $store->set('review', $previous);
        $this->logger->warning('CRM hygiene review failed; the last completed result is retained and retry is scheduled.');
      }
    }
    finally {
      ($this->release)();
    }
  }

  /**
   * Projects run status to authorized operators; partial counts stay private.
   */
  public function status(): array {
    if (!($this->mayView)(FALSE)) {
      throw new AccessDeniedHttpException();
    }
    $review = $this->store->get('review', []);
    $result = array_intersect_key($review, array_flip([
      'status', 'next_run', 'attempts', 'last_error_at', 'last_success',
    ]));
    $result['status'] ??= 'not_run';
    $result['enabled'] = (($this->settings)()['enabled'] ?? NULL) !== FALSE;
    if (!($this->mayView)(TRUE)) {
      unset($result['last_success']['counts']['billing_profiles'], $result['last_success']['counts']['billing_incomplete']);
    }
    return $result;
  }

  /**
   * Fixes an upper ID bound so new records cannot prolong a review forever.
   */
  private function start(int $now): array {
    $work = [
      'started_at' => $now,
      'stalled_days' => $this->setting('stalled_days', 30, 1, 365),
      'stage_entered_field' => $this->mapping['opportunities']['stage_entered_field'] ?? 'changed',
      'phase' => 'opportunities',
      'cursor' => 0,
      'counts' => [
        'opportunities' => 0,
        'due' => 0,
        'parked_due' => 0,
        'stalled' => 0,
        'billing_profiles' => 0,
        'billing_incomplete' => 0,
      ],
    ];
    foreach ($this->mapping as $phase => $mapping) {
      $type = $mapping['type'];
      $id = $this->entities->getDefinition($type)->getKey('id');
      $query = $this->entities->getStorage($type)->getQuery()->accessCheck(FALSE)->sort($id, 'DESC')->range(0, 1);
      if (isset($mapping['bundle'])) {
        $query->condition($this->entities->getDefinition($type)->getKey('bundle'), $mapping['bundle']);
      }
      $this->scope($query, $mapping);
      $ids = $query->execute();
      $work['upper'][$phase] = $ids ? (int) reset($ids) : 0;
    }
    return $work;
  }

  /**
   * Reads a bounded page for the trusted cron worker, never a caller's query.
   */
  private function batch(array &$work): void {
    $phase = $work['phase'];
    $mapping = $this->mapping[$phase];
    $type = $mapping['type'];
    $storage = $this->entities->getStorage($type);
    $id = $this->entities->getDefinition($type)->getKey('id');
    $limit = $this->setting('batch_size', 100, 1, 500);
    $query = $storage->getQuery()->accessCheck(FALSE)->condition($id, $work['cursor'], '>')->condition($id, $work['upper'][$work['phase']], '<=')->sort($id)->range(0, $limit);
    if (isset($mapping['bundle'])) {
      $query->condition($this->entities->getDefinition($type)->getKey('bundle'), $mapping['bundle']);
    }
    $this->scope($query, $mapping);
    $ids = $query->execute();
    if ($ids && $phase === 'opportunities') {
      $work['counts']['opportunities'] += count($ids);
      foreach (['due', 'parked_due', 'stalled'] as $queue) {
        $filtered = (new OpportunityQueueFilter($work['stage_entered_field'] ?? 'changed'))->query($storage, $queue, $work['started_at'], $work['stalled_days'])
          ->accessCheck(FALSE)->condition($id, array_values($ids), 'IN');
        $this->scope($filtered, $mapping);
        $work['counts'][$queue] += (int) $filtered->count()->execute();
      }
    }
    elseif ($ids) {
      $storage->resetCache($ids);
      foreach ($storage->loadMultiple($ids) as $profile) {
        $incomplete = ($this->profileIncomplete)($profile);
        $work['counts']['billing_profiles']++;
        $work['counts']['billing_incomplete'] += (int) $incomplete;
      }
      $storage->resetCache($ids);
    }
    if (count($ids) < $limit) {
      $work['phase'] = $phase === 'opportunities' ? 'profiles' : 'complete';
      $work['cursor'] = 0;
    }
    else {
      $work['cursor'] = (int) end($ids);
    }
  }

  /**
   * Applies the installation's equality scope to bounds, batches and counts.
   */
  private function scope(QueryInterface $query, array $mapping): void {
    foreach ($mapping['conditions'] ?? [] as $field => $value) {
      $query->condition($field, $value);
    }
  }

  /**
   * Keeps configuration within documented operational bounds.
   */
  private function setting(string $name, int $default, int $min, int $max): int {
    $value = (($this->settings)()[$name] ?? NULL);
    return is_int($value) ? max($min, min($max, $value)) : $default;
  }

}
