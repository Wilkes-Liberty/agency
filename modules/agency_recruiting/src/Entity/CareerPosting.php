<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\agency_recruiting\Access\PostingWindow;
use Drupal\agency_recruiting\PostingTerms;

/**
 * Stores a career posting with no direct entity access.
 */
#[ContentEntityType(
  id: 'agency_career_posting',
  label: new TranslatableMarkup('Career posting'),
  handlers: [
    'access' => 'Drupal\\agency_recruiting\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_recruiting\\Storage\\IdentityPreservingStorage',
  ],
  base_table: 'agency_career_posting',
  revision_table: 'agency_career_posting_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: ['revision_created' => 'revision_created'],
  constraints: ['AgencyPublishedCloseDate' => []],
  internal: TRUE,
)]
final class CareerPosting extends RecruitingRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'title' => 'string',
    'hiring_status' => 'string',
    'valid_through' => 'timestamp',
    'deadline_required' => 'boolean',
    'requisition_id' => 'string',
    'compensation_min' => 'string',
    'compensation_max' => 'string',
    'compensation_currency' => 'string',
    'compensation_period' => 'string',
    'body' => 'string_long',
    'eligibility' => 'string_long',
    'status' => 'string',
  ];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'public',
    'created' => 'internal',
    'changed' => 'internal',
    'revision_id' => 'internal',
    'title' => 'public',
    'hiring_status' => 'public',
    'valid_through' => 'public',
    'deadline_required' => 'public',
    'requisition_id' => 'internal',
    'compensation_min' => 'public',
    'compensation_max' => 'public',
    'compensation_currency' => 'public',
    'compensation_period' => 'public',
    'body' => 'public',
    'eligibility' => 'internal',
    'status' => 'public',
  ];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $deadline_required = $fields['deadline_required'];
    assert($deadline_required instanceof BaseFieldDefinition);
    // Existing and new postings keep the deadline requirement unless a
    // reviewed write marks the role as open until filled.
    $deadline_required
      ->setDefaultValue(TRUE)
      ->setInitialValue(TRUE);
    foreach ([
      'requisition_id' => 64,
      'compensation_min' => 13,
      'compensation_max' => 13,
      'compensation_currency' => 3,
      'compensation_period' => 5,
    ] as $name => $length) {
      $field = $fields[$name];
      assert($field instanceof BaseFieldDefinition);
      $field->setSetting('max_length', $length)->setSetting('is_ascii', TRUE);
    }
    return $fields;
  }

  /**
   * Reports whether an open published posting needs a close deadline.
   *
   * A missing value keeps the deadline requirement, so storage that predates
   * the policy cannot open a role without a deadline.
   */
  public function requiresDeadline(): bool {
    $value = $this->get('deadline_required')->value;
    return $value === NULL || $value === '' || (bool) $value;
  }

  /**
   * Projects the current revision for application checks by both adapters.
   */
  public function applicationWindow(): PostingWindow {
    $close = $this->get('valid_through')->value;
    if ($close !== NULL && $close !== '' && !is_int($close) && !(is_string($close) && ctype_digit($close))) {
      throw new \UnexpectedValueException('Invalid posting deadline.');
    }
    return new PostingWindow(
      (string) $this->uuid(),
      (int) $this->getRevisionId(),
      (string) $this->get('status')->value,
      (string) $this->get('hiring_status')->value,
      $close === NULL || $close === '' ? NULL : (int) $close,
      $this->requiresDeadline(),
    );
  }

  /**
   * Returns the internal requisition and candidate pay for this revision.
   */
  public function terms(): PostingTerms {
    return new PostingTerms(
      $this->termValue('requisition_id'),
      $this->termValue('compensation_min'),
      $this->termValue('compensation_max'),
      $this->termValue('compensation_currency'),
      $this->termValue('compensation_period'),
    );
  }

  /**
   * Rejects lossy input before storage can coerce it to a single string.
   */
  private function termValue(string $name): ?string {
    $field = $this->get($name);
    $value = $field->value;
    if (count($field) > 1 || ($value !== NULL && !is_string($value))) {
      throw new \InvalidArgumentException('Expected one posting term as a string.');
    }
    return $value === '' ? NULL : $value;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    $terms = $this->terms();
    if ($terms->hasCompensation()) {
      $this->set('compensation_min', $terms->minimum);
      $this->set('compensation_max', $terms->maximum);
    }
  }

}
