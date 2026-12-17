<?php

declare(strict_types=1);

namespace Drupal\agency_credential;

use Drupal\agency_credential\Entity\Credential;
use Drupal\agency_credential\Entity\CredentialVerification;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Computes the current verification state of a person's credential.
 *
 * This is a composition read for other Agency services, such as a later
 * readiness check. It is not an access decision and has no route. Callers
 * enforce their own audience. The state is computed on each call and never
 * stored.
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
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Returns the verification state of the current claim for a kind.
   *
   * The current claim is the newest claim of that person and kind that no
   * other claim supersedes. Only decisions on its current evidence digest
   * count. A claim past its validity window reads expired whether or not
   * expireCredential has run.
   *
   * @param string $personUuid
   *   The person record UUID.
   * @param int $kind
   *   Term id in the credential kind vocabulary.
   *
   * @return array{state: string, credential_id: ?string, verification_id: ?string, valid_until: ?int, decided_at: ?int}
   *   Minimal state. Issuer, scope and evidence references are not returned.
   */
  public function currentVerification(string $personUuid, int $kind): array {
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
    $claim = $this->currentClaim($personUuid, $kind);
    if ($claim === NULL) {
      return $result;
    }
    $now = $this->time->getCurrentTime();
    $until = $claim->integer('valid_until');
    $result['credential_id'] = $claim->uuid();
    $result['valid_until'] = $until > 0 ? $until : NULL;
    if ($claim->scalar('status') === 'expired' || ($until > 0 && $until <= $now)) {
      $result['state'] = 'expired';
      return $result;
    }
    $decision = $this->latestDecision($claim, $now);
    if ($decision !== NULL) {
      $result['verification_id'] = $decision->uuid();
      $result['decided_at'] = $decision->integer('effective_at');
      $result['state'] = $decision->scalar('decision');
    }
    else {
      $result['state'] = 'pending';
    }
    if ($result['state'] === 'verified' && $claim->integer('valid_from') > $now) {
      $result['state'] = 'not_yet_valid';
    }
    return $result;
  }

  /**
   * Loads the newest claim of a person and kind that nothing supersedes.
   */
  private function currentClaim(string $personUuid, int $kind): ?Credential {
    $storage = $this->entities->getStorage('agency_credential');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('person_uuid', $personUuid)
      ->condition('kind', $kind)
      ->sort('id', 'DESC')
      ->execute();
    $claims = $storage->loadMultiple($ids);
    $superseded = [];
    foreach ($claims as $claim) {
      if ($claim instanceof Credential && $claim->scalar('supersedes_uuid') !== '') {
        $superseded[$claim->scalar('supersedes_uuid')] = TRUE;
      }
    }
    foreach ($ids as $id) {
      $claim = $claims[$id] ?? NULL;
      if ($claim instanceof Credential && !isset($superseded[$claim->uuid()])) {
        return $claim;
      }
    }
    return NULL;
  }

  /**
   * Returns the latest effective decision on the claim's current evidence.
   */
  private function latestDecision(
    Credential $claim,
    int $now,
  ): ?CredentialVerification {
    $storage = $this->entities->getStorage('agency_credential_verification');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('credential_uuid', $claim->uuid())
      ->condition('evidence_digest', $claim->scalar('evidence_digest'))
      ->condition('effective_at', $now, '<=')
      ->sort('effective_at', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    $decision = $ids ? $storage->load(reset($ids)) : NULL;
    return $decision instanceof CredentialVerification ? $decision : NULL;
  }

}
