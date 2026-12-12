<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\agency_intake\Exception\UncertainRequestDelivery;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Psr\Log\LoggerInterface;

/**
 * Delivers one mapped request without duplicating uncertain external creates.
 *
 * The host supplies a durable collection, its existing lock namespace, current
 * source/policy preparation, vendor transport and required evidence. Invoke
 * outside a database transaction: the pending receipt must survive remote work.
 * Use recover() only after reconciliation confirms no remote create. This
 * internal worker grants no permission and registers no runtime service.
 */
final class RequestDelivery {

  public const PENDING_MARKER = 'pending';

  public function __construct(
    private readonly KeyValueStoreInterface $delivery,
    private readonly LockBackendInterface $lock,
    private readonly LoggerInterface $logger,
    private readonly string $lockPrefix,
  ) {}

  /**
   * Prepares under the lock, claims durably, then calls the configured gateway.
   *
   * Preparation returns a request array or NULL when no delivery is eligible.
   * The gateway returns its opaque receipt or throws UncertainRequestDelivery
   * when creation may have committed. Other exceptions mean definitive failure.
   * Evidence receives an event, details and an optional observation ID.
   */
  public function process(string $key, \Closure $prepare, \Closure $create, \Closure $evidence): void {
    if ($this->exists($key)) {
      $this->observe($key, $evidence);
      return;
    }
    $lockId = $this->lockPrefix . $key;
    if (!$this->lock->acquire($lockId, 60)) {
      $this->logger->info('Submission @id is being delivered by another runner; requeuing.', ['@id' => $key]);
      throw new DelayedRequeueException(60, 'Submission is being delivered by another runner.');
    }
    try {
      if ($this->exists($key)) {
        $this->observe($key, $evidence);
        return;
      }
      $request = $prepare();
      if ($request === NULL) {
        return;
      }
      if (!is_array($request)) {
        throw new \InvalidArgumentException('Use a prepared service request.');
      }
      // The durable claim excludes another create even if the lease expires.
      if (!$this->delivery->setIfNotExists($key, self::PENDING_MARKER)) {
        $this->observe($key, $evidence);
        return;
      }
      $created = FALSE;
      try {
        $externalId = $create($request);
        $created = TRUE;
        $this->delivery->set($key, $externalId);
        $evidence('intake.delivered', ['external_id' => $externalId], NULL);
      }
      catch (UncertainRequestDelivery $error) {
        $evidence('intake.uncertain', [], NULL);
        $this->logger->error('Submission @id has an uncertain service-request delivery; reconcile the pending marker before retrying.', ['@id' => $key]);
        throw $error;
      }
      catch (\Throwable $error) {
        if ($created) {
          $this->logger->error('Submission @id was created externally but local completion failed; reconcile the existing request before retrying.', ['@id' => $key]);
          throw new UncertainRequestDelivery('External request exists; local completion needs reconciliation.', 0, $error);
        }
        $this->delivery->delete($key);
        $evidence('intake.failed', [], NULL);
        throw $error;
      }
    }
    finally {
      $this->lock->release($lockId);
    }
  }

  /**
   * Clears a pending marker after reconciliation confirms no remote create.
   *
   * Refuses absent keys and final receipts so a delivered identifier cannot be
   * erased into a second create. Contended leases return false without change.
   */
  public function recover(string $key): bool {
    $lockId = $this->lockPrefix . $key;
    if (!$this->lock->acquire($lockId, 60)) {
      return FALSE;
    }
    try {
      if ($this->delivery->get($key) !== self::PENDING_MARKER) {
        return FALSE;
      }
      $this->delivery->delete($key);
      return TRUE;
    }
    finally {
      $this->lock->release($lockId);
    }
  }

  /**
   * Rechecks durable state after acquiring a potentially contested lease.
   *
   * @phpstan-impure
   */
  private function exists(string $key): bool {
    return $this->delivery->has($key);
  }

  /**
   * An existing pending or final receipt never triggers another remote create.
   */
  private function observe(string $key, \Closure $evidence): void {
    $stored = $this->delivery->get($key);
    $evidence($stored === self::PENDING_MARKER ? 'intake.uncertain' : 'intake.delivery_observed', [
      'reason' => 'existing_delivery_marker',
      'external_id' => $stored === self::PENDING_MARKER ? NULL : $stored,
    ], $key);
    if ($this->delivery->get($key) === self::PENDING_MARKER) {
      $this->logger->warning('Submission @id has a pending delivery marker; skipping create to avoid a duplicate ticket.', ['@id' => $key]);
    }
  }

}
