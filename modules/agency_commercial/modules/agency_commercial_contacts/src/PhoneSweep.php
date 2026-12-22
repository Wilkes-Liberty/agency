<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\State\StateInterface;

/**
 * Schedules the E.164 derivation on cron.
 *
 * Cron queues a sweep when stored phones without a normalized number have
 * changed since the last completed sweep. Each queue item runs one bounded
 * batch of PhoneDerivation and queues the next until it finishes, so a large
 * import never holds one cron run.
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
    if ($signature === '' || str_starts_with($signature, '0:')
      || $signature === $this->state->get(self::STATE)
      || $queue->numberOfItems() > 0) {
      return FALSE;
    }
    return $queue->createItem(['sandbox' => []]) !== FALSE;
  }

  /**
   * Runs one batch and queues the next.
   */
  public function process(array $sandbox): void {
    $this->derivation->backfill($sandbox);
    if (($sandbox['#finished'] ?? 1) < 1) {
      $this->queues->get(self::QUEUE)->createItem(['sandbox' => $sandbox]);
      return;
    }
    // Phones that cannot be read stay pending; remember them so the next
    // cron skips the sweep until something changes.
    $this->state->set(self::STATE, $this->review->signature());
  }

}
