<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\user\UserInterface;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Host policy and stored-source adapters for internal automatic drafting.
 */
interface InquiryDraftContextInterface {

  /**
   * Resolves the declared trail and opportunity conditions, or NULL.
   */
  public function declaration(WebformSubmissionInterface $source): ?array;

  /**
   * Reads current form policy; no caller payload supplies authorization.
   */
  public function allows(WebformSubmissionInterface $source): bool;

  /**
   * Reads normalized values from the saved source and declared element map.
   */
  public function values(WebformSubmissionInterface $source): array;

  /**
   * Returns the current declared commercial drafting mode.
   */
  public function mode(WebformSubmissionInterface $source): string;

  /**
   * Locks/re-reads matching contacts and records immutable submitted claims.
   *
   * Return NULL only when there is no match or reconciliation hint. Failures
   * must throw so linked-only sources remain retryable after an adapter error.
   */
  public function claim(int $sourceId): ?array;

  /**
   * Loads the configured active owner and applies current host permission.
   */
  public function owner(): ?UserInterface;

  /**
   * Reads the immutable receipt attribution snapshot.
   */
  public function attribution(string $sourceUuid): array;

}
