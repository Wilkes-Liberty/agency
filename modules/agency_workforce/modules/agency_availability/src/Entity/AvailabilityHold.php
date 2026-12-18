<?php

declare(strict_types=1);

namespace Drupal\agency_availability\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A coordinator's tentative hold on one offer. Not an assignment.
 *
 * A hold reserves a quantity of the offer's capacity, in hours. A hold
 * stored before holds carried a quantity has none and reserves the whole
 * offer.
 *
 * Stored status is placed or released. Expired is computed on read.
 */
#[ContentEntityType(
  id: 'agency_availability_hold',
  label: new TranslatableMarkup('Availability hold'),
  handlers: [
    'access' => 'Drupal\\agency_availability\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_availability\\Storage\\IdentityPreservingStorage',
    'storage_schema' => 'Drupal\\agency_availability\\Storage\\AvailabilitySchema',
  ],
  base_table: 'agency_availability_hold',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  internal: TRUE,
)]
final class AvailabilityHold extends AvailabilityRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'availability_uuid' => 'uuid_string',
    'engagement_uuid' => 'uuid_string',
    'opportunity_uuid' => 'uuid_string',
    'quantity' => 'decimal',
    'reason' => 'string',
    'expires' => 'timestamp',
    'coordinator_uid' => 'entity_reference',
    'status' => 'state',
  ];

  /**
   * {@inheritdoc}
   */
  public const STATES = ['placed', 'released', 'expired'];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'availability_uuid' => 'internal',
    'engagement_uuid' => 'internal',
    'opportunity_uuid' => 'internal',
    'quantity' => 'internal',
    'reason' => 'confidential',
    'expires' => 'internal',
    'coordinator_uid' => 'internal',
    'status' => 'internal',
  ];

  /**
   * Hours this hold reserves from an offer with the given capacity.
   */
  public function reservedHours(string $capacity): string {
    $quantity = $this->scalar('quantity');
    return $quantity === '' ? $capacity : $quantity;
  }

  /**
   * Computes the read state at an instant.
   *
   * @param int $now
   *   The instant to evaluate.
   *
   * @return string
   *   One of released, expired or placed.
   */
  public function readState(int $now): string {
    if ($this->scalar('status') !== 'placed') {
      return 'released';
    }
    return $now >= (int) $this->scalar('expires') ? 'expired' : 'placed';
  }

}
