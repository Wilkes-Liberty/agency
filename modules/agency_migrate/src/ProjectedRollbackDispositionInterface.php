<?php

declare(strict_types=1);

namespace Drupal\agency_migrate;

use Drupal\Core\Database\Connection;

/**
 * Replays a complete domain whose source and native layouts differ.
 *
 * A generation-bound provider owns its full current inverse, custody,
 * reference validation and durable private replay proof. It must account for
 * every native record and must prove the resulting legacy population before
 * returning. Agency refuses a mixture of projected replay and its own entity
 * journal or effective replay provenance for this domain.
 */
interface ProjectedRollbackDispositionInterface extends RollbackDispositionInterface {

  /**
   * Proves that all retained source data still matches the cutover baseline.
   *
   * Preview may take temporary locks and must release them without writing.
   * Execution shares the authority coordinator's fenced transaction.
   */
  public function verifyFrozenSource(Connection $connection, string $domain, int $generation): void;

}
