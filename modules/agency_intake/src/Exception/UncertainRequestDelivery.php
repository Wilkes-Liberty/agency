<?php

declare(strict_types=1);

namespace Drupal\agency_intake\Exception;

/**
 * A remote request may exist; preserve its receipt until reconciliation.
 */
class UncertainRequestDelivery extends \RuntimeException {}
