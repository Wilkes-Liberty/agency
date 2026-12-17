<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\Component\Datetime\Time;

/**
 * System time shifted by a test-controlled offset.
 *
 * The offset is process-wide; each kernel test runs in its own process.
 */
final class SyntheticClock extends Time {

  /**
   * Offset in seconds.
   */
  public static int $offset = 0;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    return parent::getRequestTime() + self::$offset;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return parent::getCurrentTime() + self::$offset;
  }

}
