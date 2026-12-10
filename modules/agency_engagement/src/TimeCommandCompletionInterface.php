<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Optional installation contract for required command-context completion.
 */
interface TimeCommandCompletionInterface {

  /**
   * Validates required context before the owned root transaction commits.
   *
   * Called for both mutation and an exact retry, with the retained receipt.
   * Throw to refuse incomplete context and roll back all current effects.
   * Must use the command connection without committing or replacing its scope.
   * External side effects are prohibited; required effects share that database.
   */
  public function complete(string $operation, string $key, array $receipt): void;

}
