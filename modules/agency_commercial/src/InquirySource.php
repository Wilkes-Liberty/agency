<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\UserInterface;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reads authorized, saved inquiry data and server-owned delivery evidence.
 *
 * The host supplies current reviewer and form policy and a delivery adapter.
 * Reading an uncertain delivery never executes or retries external transport.
 */
final class InquirySource {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $account,
    private readonly \Closure $canReview,
    private readonly \Closure $eligible,
    private readonly \Closure $deliveryReference,
  ) {}

  /**
   * Rechecks source authorization, including on an exact retry.
   */
  public function source(int $id): WebformSubmissionInterface {
    $actor = $this->entities->getStorage('user')->loadUnchanged($this->account->id());
    if (!$actor instanceof UserInterface || !$actor->isActive() || $actor->isAnonymous() || ($this->canReview)($actor) !== TRUE) {
      throw new AccessDeniedHttpException();
    }
    $this->entities->getAccessControlHandler('webform_submission')->resetCache();
    $source = $this->entities->getStorage('webform_submission')->loadUnchanged($id);
    if (!$source instanceof WebformSubmissionInterface || !$source->access('view', $actor) || ($this->eligible)($source->getWebform()) !== TRUE || $source->isDraft()) {
      throw new AccessDeniedHttpException('A completed, accessible business inquiry is required.');
    }
    return $source;
  }

  /**
   * Detects source or delivery changes without retaining another payload.
   */
  public function token(WebformSubmissionInterface $source): string {
    return $this->inspect((int) $source->id())['token'];
  }

  /**
   * Returns one authorized observation for both token and persisted linkage.
   *
   * @return array{source: WebformSubmissionInterface, token: string, reference: string}
   *   Saved source and the exact delivery reference included in its token.
   */
  public function inspect(int $id): array {
    $source = $this->source($id);
    // Stored rows exclude actor-dependent computed and unsaved values.
    $data = $this->database->select('webform_submission_data', 'd')
      ->fields('d', ['name', 'property', 'delta', 'value'])
      ->condition('sid', $source->id())
      ->orderBy('name')->orderBy('property')->orderBy('delta')
      ->execute()->fetchAll();
    $reference = $this->reference((int) $source->id());
    return [
      'source' => $source,
      'reference' => $reference,
      'token' => hash('sha256', serialize([$source->uuid(), $data, $reference])),
    ];
  }

  /**
   * Requires a completed delivery reference from the trusted host adapter.
   */
  public function reference(int $id): string {
    $this->source($id);
    $reference = ($this->deliveryReference)($id);
    if (!is_string($reference) || $reference === '' || strlen($reference) > 255 || preg_match('/[\x00-\x20\x7f]/', $reference)) {
      throw new \LogicException('Reconcile the existing delivery before reviewing this inquiry.');
    }
    return $reference;
  }

}
