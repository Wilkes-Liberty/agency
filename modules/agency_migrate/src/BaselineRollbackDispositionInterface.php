<?php

declare(strict_types=1);

namespace Drupal\agency_migrate;

use Drupal\Core\Database\Connection;

/**
 * Qualifies rollback of a complete unchanged domain through a trusted adapter.
 *
 * This opt-in is for domains with disjoint projections that the equal-layout
 * entity replayer cannot represent. The adapter must verify the complete
 * source and native population and all retained custody against immutable copy
 * evidence. Journaled writes still require ordinary replay qualification.
 */
interface BaselineRollbackDispositionInterface extends RollbackDispositionInterface {

  /**
   * Verifies the unchanged population in the supplied database and generation.
   *
   * Preview may take temporary locks and must release them without writing.
   * Execution shares the coordinator's fenced transaction.
   */
  public function verifyBaseline(Connection $connection, string $domain, int $generation): void;

}
