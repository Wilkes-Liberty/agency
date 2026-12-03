<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Provides current contacts, guarded draft writes and source-claim reads.
 */
interface InquiryDraftStorageInterface {

  /**
   * Checks whether the active contact owner has an exact address match.
   */
  public function exactContact(string $key): bool;

  /**
   * Resolves a claim result against its current contact identity.
   */
  public function matchedContact(array $match): ?ContentEntityInterface;

  /**
   * Applies stored source attribution to the current matched contact.
   */
  public function attributeContact(ContentEntityInterface $contact, string $sourceUuid): ContentEntityInterface;

  /**
   * Finds the first current inbound opportunity and optionally flags it.
   */
  public function inbound(ContentEntityInterface $contact, bool $flag): ?ContentEntityInterface;

  /**
   * Creates one new record with mandatory evidence in the intake transaction.
   */
  public function create(string $kind, array $values, int $owner): ContentEntityInterface;

  /**
   * Reads the claimed values of this source for its internal activity trail.
   */
  public function claim(string $sourceUuid): array;

  /**
   * Retains the exact durable receipt before later callbacks can run.
   */
  public function observeReceipt(array $receipt): void;

  /**
   * Discards record caches after intake rolls back.
   */
  public function reset(): void;

}
