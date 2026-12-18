<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\Read;

use Drupal\agency\Readiness\AssignmentReadinessInterface;
use Drupal\agency_credential\CredentialReads;
use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * Computes whether a person is ready for an assignment.
 *
 * Readiness is computed on every call and never stored. It is a read for the
 * assignment acceptance criterion, not an access decision. Callers enforce
 * their own audience.
 *
 * Credential requirements come from the assignment's credential kind
 * references. Each required kind must read verified through the credential
 * read service. When that service is not installed, any credential
 * requirement reads not ready.
 */
final class AssignmentReadiness implements AssignmentReadinessInterface {

  /**
   * Assignment field that lists the required credential kinds.
   */
  public const REQUIREMENTS = 'required_credential_kinds';

  /**
   * Requirement state reported when credential reads are not installed.
   */
  public const UNAVAILABLE = 'unavailable';

  public function __construct(
    private readonly ?CredentialReads $credentials = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function readinessFor(string $personUuid, FieldableEntityInterface $assignment): array {
    return $this->compute($personUuid, $assignment, FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function lockedReadinessFor(string $personUuid, FieldableEntityInterface $assignment): array {
    return $this->compute($personUuid, $assignment, TRUE);
  }

  /**
   * Reads each required credential kind, locked when asked.
   *
   * @return array{ready: bool, reasons: list<array{requirement: string, kind: int, state: string}>}
   *   Readiness.
   */
  private function compute(string $personUuid, FieldableEntityInterface $assignment, bool $lock): array {
    if ($assignment->getEntityTypeId() !== 'agency_assignment' || !$assignment->hasField(self::REQUIREMENTS)) {
      throw new \InvalidArgumentException('Readiness is computed for an assignment record.');
    }
    $kinds = [];
    foreach ($assignment->get(self::REQUIREMENTS)->getValue() as $item) {
      $kinds[(int) ($item['target_id'] ?? 0)] = TRUE;
    }
    $kinds = array_keys($kinds);
    sort($kinds);
    $reasons = [];
    foreach ($kinds as $kind) {
      $state = $this->credentials === NULL
        ? self::UNAVAILABLE
        : $this->credentials->currentVerification($personUuid, $kind, $lock)['state'];
      if ($state !== 'verified') {
        $reasons[] = ['requirement' => 'credential', 'kind' => $kind, 'state' => $state];
      }
    }
    return ['ready' => $reasons === [], 'reasons' => $reasons];
  }

}
