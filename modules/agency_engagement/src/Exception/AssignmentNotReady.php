<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Exception;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Acceptance refused by the participant_ready_for_assignment criterion.
 */
final class AssignmentNotReady extends AccessDeniedHttpException {

  /**
   * The criterion's declared denial reason.
   */
  public const REASON = 'participant_not_ready';

  /**
   * Stable denial reason.
   */
  public readonly string $reason;

  /**
   * Unmet requirements: requirement type, credential kind id and state.
   *
   * @var list<array{requirement: string, kind: int, state: string}>
   */
  public readonly array $unmet;

  /**
   * Constructs the refusal.
   *
   * @param list<array{requirement: string, kind: int, state: string}> $unmet
   *   Unmet requirements. Holds ids and states only.
   */
  public function __construct(array $unmet) {
    $this->reason = self::REASON;
    $this->unmet = $unmet;
    parent::__construct(self::REASON);
  }

}
