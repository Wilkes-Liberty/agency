<?php

declare(strict_types=1);

namespace Drupal\agency_migrate;

/**
 * Declares which prior receipts a successor can independently verify.
 */
interface RollbackDispositionSuccessorInterface extends RollbackDispositionInterface {

  /**
   * Returns the exact prior implementation, refusing unknown identifiers.
   *
   * Its verifyCommitted() must work both in a preview and under the writer
   * fence. It must never reapply effects, alter receipts or end transactions.
   */
  public function predecessor(string $provider_id): RollbackDispositionInterface;

}
