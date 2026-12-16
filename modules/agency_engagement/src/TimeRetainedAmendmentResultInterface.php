<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Verifies the exact output revision of a retained approved amendment.
 */
interface TimeRetainedAmendmentResultInterface extends TimeRetainedHistoryInterface {

  /**
   * Verifies result identity, generation, ownership and immutable source pins.
   */
  public function retainedAmendmentResult(TimeActor $actor, array $amendment, array $entry): void;

}
