<?php

declare(strict_types=1);

namespace Drupal\agency_availability\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A participant's offer of capacity. Not a commitment and not an assignment.
 *
 * Stored status is offered or withdrawn. Unknown (stale) and expired are
 * computed on read and never stored.
 */
#[ContentEntityType(
  id: 'agency_availability',
  label: new TranslatableMarkup('Availability'),
  handlers: [
    'access' => 'Drupal\\agency_availability\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_availability\\Storage\\IdentityPreservingStorage',
    'storage_schema' => 'Drupal\\agency_availability\\Storage\\AvailabilitySchema',
  ],
  base_table: 'agency_availability',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  internal: TRUE,
)]
final class Availability extends AvailabilityRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'person_uuid' => 'uuid_string',
    'window_start' => 'timestamp',
    'window_end' => 'timestamp',
    'capacity' => 'decimal',
    'timezone' => 'string',
    'fresh_until' => 'timestamp',
    'status' => 'state',
  ];

  /**
   * {@inheritdoc}
   */
  public const STATES = ['offered', 'withdrawn', 'expired'];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'person_uuid' => 'internal',
    'window_start' => 'internal',
    'window_end' => 'internal',
    'capacity' => 'internal',
    'timezone' => 'internal',
    'fresh_until' => 'internal',
    'status' => 'public',
  ];

  /**
   * Computes the read state at an instant.
   *
   * @param int $now
   *   The instant to evaluate.
   *
   * @return string
   *   One of withdrawn, expired, unknown or offered.
   */
  public function readState(int $now): string {
    if ($this->scalar('status') !== 'offered') {
      return 'withdrawn';
    }
    if ($now >= (int) $this->scalar('window_end')) {
      return 'expired';
    }
    if ($now >= (int) $this->scalar('fresh_until')) {
      return 'unknown';
    }
    return 'offered';
  }

}
