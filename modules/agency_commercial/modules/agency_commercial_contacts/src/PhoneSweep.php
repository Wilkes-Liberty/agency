<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Schedules the E.164 derivation on cron.
 *
 * Cron queues a sweep when stored phones without a normalized number, or
 * the phone region, have changed since the last completed sweep. Each queue
 * item runs one bounded batch of PhoneDerivation and queues the next until
 * it finishes, so a large import never holds one cron run.
 */
final class PhoneSweep {

  /**
   * The queue that runs the sweep.
   */
  public const QUEUE = 'agency_contact_phone_derivation';

  /**
   * State key for the fingerprint of the last completed sweep.
   */
  public const STATE = 'agency_commercial_contacts.phone_sweep';

  public function __construct(
    private readonly QueueFactory $queues,
    private readonly StateInterface $state,
    private readonly PhoneReview $review,
    private readonly PhoneDerivation $derivation,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Queues a sweep when there may be numbers to derive.
   *
   * @return bool
   *   TRUE when a sweep was queued.
   */
  public function schedule(): bool {
    $signature = $this->review->signature();
    $queue = $this->queues->get(self::QUEUE);
    if ($signature === ''
      || $signature === $this->state->get(self::STATE)
      || $queue->numberOfItems() > 0) {
      return FALSE;
    }
    return $queue->createItem(['sandbox' => []]) !== FALSE;
  }

  /**
   * Runs one batch and queues the next.
   *
   * A failed batch is logged and ends the sweep instead of failing the queue
   * item, which would repeat on every cron. The sweep runs again once the
   * pending rows or the phone region change.
   */
  public function process(array $sandbox): void {
    try {
      $this->derivation->backfill($sandbox);
    }
    catch (\Throwable $error) {
      $this->logger->error('Contact phone normalization stopped: @message Run drush agency:contact-phones:derive to see the failure.', [
        '@message' => $error->getMessage(),
      ]);
      $sandbox['#finished'] = 1;
    }
    if (($sandbox['#finished'] ?? 1) < 1) {
      $this->queues->get(self::QUEUE)->createItem(['sandbox' => $sandbox]);
      return;
    }
    // Phones that cannot be read stay pending; remember them so the next
    // cron skips the sweep until something changes.
    $this->state->set(self::STATE, $this->review->signature());
  }

}
