<?php

declare(strict_types=1);

namespace Drupal\agency_credential;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;

/**
 * Computes the current verification state of a person's credential.
 *
 * This is a composition read for other Agency services, such as the
 * assignment readiness query. It is not an access decision and has no
 * route. Callers enforce their own audience. The state is computed on each
 * call and never stored.
 */
final class CredentialReads {

  /**
   * States this read can return.
   */
  public const STATES = [
    'unknown',
    'pending',
    'not_yet_valid',
    'verified',
    'rejected',
    'expired',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Fence row id for one person and credential kind.
   *
   * Every claim and decision write moves this row, so locking it orders a
   * reader after any write in progress for that person and kind.
   */
  public static function headId(string $personUuid, int $kind): string {
    return hash('sha256', json_encode([$personUuid, $kind], JSON_THROW_ON_ERROR));
  }

  /**
   * Returns the verification state of the current claim for a kind.
   *
   * The current claim is the newest claim of that person and kind that no
   * other claim supersedes. Only decisions on its current evidence digest
   * count. A claim past its validity window reads expired whether or not
   * expireCredential has run.
   *
   * With $lock, the read runs inside the caller's transaction: it locks
   * the person and kind fence row, the claims and the decisions it reads,
   * and reads them with locking reads, so it sees the latest committed
   * rows. A claim or decision write for that person and kind then waits
   * until the caller's transaction ends.
   *
   * @param string $personUuid
   *   The person record UUID.
   * @param int $kind
   *   Term id in the credential kind vocabulary.
   * @param bool $lock
   *   Lock the rows read until the caller's transaction ends.
   *
   * @return array{state: string, credential_id: ?string, verification_id: ?string, valid_until: ?int, decided_at: ?int}
   *   Minimal state. Issuer, scope and evidence references are not returned.
   */
  public function currentVerification(string $personUuid, int $kind, bool $lock = FALSE): array {
    if ($lock && !$this->database->inTransaction()) {
      throw new \LogicException('A locked credential read needs the caller transaction.');
    }
    $result = [
      'state' => 'unknown',
      'credential_id' => NULL,
      'verification_id' => NULL,
      'valid_until' => NULL,
      'decided_at' => NULL,
    ];
    if (!Uuid::isValid($personUuid) || $kind < 1) {
      return $result;
    }
    if ($lock) {
      $head = $this->database->select('agency_credential_head', 'h')
        ->fields('h', ['id'])
        ->condition('id', self::headId($personUuid, $kind));
      $head->forUpdate();
      $head->execute();
    }
    $claim = $this->currentClaim($personUuid, $kind, $lock);
    if ($claim === NULL) {
      return $result;
    }
    $now = $this->time->getCurrentTime();
    $until = (int) $claim['valid_until'];
    $result['credential_id'] = $claim['uuid'];
    $result['valid_until'] = $until > 0 ? $until : NULL;
    if ($claim['status'] === 'expired' || ($until > 0 && $until <= $now)) {
      $result['state'] = 'expired';
      return $result;
    }
    $decision = $this->latestDecision($claim, $now, $lock);
    if ($decision !== NULL) {
      $result['verification_id'] = $decision['uuid'];
      $result['decided_at'] = (int) $decision['effective_at'];
      $result['state'] = $decision['decision'];
    }
    else {
      $result['state'] = 'pending';
    }
    if ($result['state'] === 'verified' && (int) $claim['valid_from'] > $now) {
      $result['state'] = 'not_yet_valid';
    }
    return $result;
  }

  /**
   * Returns the newest claim of a person and kind that nothing supersedes.
   *
   * @return array<string, string|null>|null
   *   The claim row, or NULL.
   */
  private function currentClaim(string $personUuid, int $kind, bool $lock): ?array {
    $query = $this->database->select('agency_credential', 'c')
      ->fields('c', ['uuid', 'supersedes_uuid', 'status', 'valid_from', 'valid_until', 'evidence_digest'])
      ->condition('person_uuid', $personUuid)
      ->condition('kind', $kind)
      ->orderBy('id', 'DESC');
    if ($lock) {
      $query->forUpdate();
    }
    $statement = $query->execute();
    $claims = [];
    while ($row = $statement->fetchAssoc()) {
      $claims[] = $row;
    }
    $superseded = array_flip(array_filter(array_column($claims, 'supersedes_uuid')));
    foreach ($claims as $claim) {
      if (!isset($superseded[$claim['uuid']])) {
        return $claim;
      }
    }
    return NULL;
  }

  /**
   * Returns the latest effective decision on the claim's current evidence.
   *
   * @param array<string, string|null> $claim
   *   The claim row.
   * @param int $now
   *   The current instant.
   * @param bool $lock
   *   Lock every decision on the claim.
   *
   * @return array<string, string>|null
   *   The decision row, or NULL.
   */
  private function latestDecision(array $claim, int $now, bool $lock): ?array {
    $query = $this->database->select('agency_credential_verification', 'v')
      ->fields('v', ['uuid', 'decision', 'effective_at', 'evidence_digest'])
      ->condition('credential_uuid', $claim['uuid'])
      ->orderBy('effective_at', 'DESC')
      ->orderBy('id', 'DESC');
    if ($lock) {
      $query->forUpdate();
    }
    $statement = $query->execute();
    while ($decision = $statement->fetchAssoc()) {
      if ($decision['evidence_digest'] === $claim['evidence_digest']
        && (int) $decision['effective_at'] <= $now) {
        return $decision;
      }
    }
    return NULL;
  }

}
