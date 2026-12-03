<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Keeps the original mapped storage behavior for existing inquiry writers.
 *
 * @internal
 */
final class MappedInquiryDraftStorage implements InquiryDraftStorageInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly InquiryDraftRecordsInterface $writer,
    private readonly array $types,
    private readonly string $claims,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function exactContact(string $key): bool {
    return (bool) $this->entities->getStorage($this->types['contact'])->getQuery()->accessCheck(FALSE)
      ->condition('email_match_key', $key)->notExists('merged_into')->range(0, 1)->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function matchedContact(array $match): ?ContentEntityInterface {
    $id = (int) ($match['contact_id'] ?? 0);
    if ($id < 1) {
      return NULL;
    }
    $record = $this->entities->getStorage($this->types['contact'])->loadUnchanged($id);
    if ($record !== NULL && !$record instanceof ContentEntityInterface) {
      throw new \LogicException('The contact storage must load content records.');
    }
    return $record;
  }

  /**
   * {@inheritdoc}
   */
  public function attributeContact(ContentEntityInterface $contact, string $sourceUuid): ContentEntityInterface {
    return $this->writer->attributeContact((int) $contact->id(), $sourceUuid);
  }

  /**
   * {@inheritdoc}
   */
  public function inbound(ContentEntityInterface $contact, bool $flag): ?ContentEntityInterface {
    $storage = $this->entities->getStorage($this->types['opportunity']);
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('contact', $contact->id())
      ->condition('stage', 'inbound')->sort('id')->range(0, 1)->execute();
    if (!$ids) {
      return NULL;
    }
    $id = (int) reset($ids);
    $record = $flag ? $this->writer->flagInbound($id) : $storage->loadUnchanged($id);
    if ($record !== NULL && !$record instanceof ContentEntityInterface) {
      throw new \LogicException('The opportunity storage must load content records.');
    }
    return $record;
  }

  /**
   * {@inheritdoc}
   */
  public function create(string $kind, array $values, int $owner): ContentEntityInterface {
    $record = $this->entities->getStorage($this->types[$kind])->create($values);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Intake storage must create content records.');
    }
    $this->writer->persist($record, $owner);
    return $record;
  }

  /**
   * {@inheritdoc}
   */
  public function claim(string $sourceUuid): array {
    $claim = $this->database->select($this->claims, 'c')->fields('c', ['claims'])
      ->condition('source_uuid', $sourceUuid)->execute()->fetchField();
    return $claim ? json_decode($claim, TRUE, flags: JSON_THROW_ON_ERROR) : [];
  }

  /**
   * {@inheritdoc}
   */
  public function observeReceipt(array $receipt): void {}

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    foreach ($this->types as $type) {
      $this->entities->getStorage($type)->resetCache();
    }
  }

}
