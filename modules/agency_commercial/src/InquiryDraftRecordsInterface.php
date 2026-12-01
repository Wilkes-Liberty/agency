<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Required-evidence Entity API writes on the intake transaction connection.
 */
interface InquiryDraftRecordsInterface {

  /**
   * Creates a bounded draft and its mandatory evidence; throws on failure.
   */
  public function persist(ContentEntityInterface $record, int $owner): void;

  /**
   * Applies immutable source attribution to the claimed contact.
   */
  public function attributeContact(int $id, string $sourceUuid): ContentEntityInterface;

  /**
   * Locks an existing inbound and flags it for review with required evidence.
   */
  public function flagInbound(int $id): ContentEntityInterface;

}
