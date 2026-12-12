<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\agency_intake\Exception\IntakeRefusal;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;

/**
 * Tenant-scoped delivery occupancy reads over a mapped marker collection.
 *
 * Confirms presence without returning vendor identifiers, submission payloads
 * or pending lists. Host ceremony retains the richer operator tool surface.
 */
final class MappedIntakeTools implements IntakeToolsInterface {

  /**
   * Maximum marker keys inspected for a single lookup or pending probe.
   */
  private const SCAN_CAP = 1000;

  public function __construct(
    private readonly KeyValueStoreInterface $delivery,
    private readonly string $pendingMarker = RequestDelivery::PENDING_MARKER,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function status(IntakePrincipal $principal, string $id): array {
    $principal->requireTenant();
    if ($id === '' || !$this->delivery->has($id)) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    return ['outcome' => 'found'];
  }

  /**
   * {@inheritdoc}
   */
  public function lookup(IntakePrincipal $principal, string $key): array {
    $principal->requireTenant();
    if ($key === '' || $key === $this->pendingMarker) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $n = 0;
    foreach ($this->delivery->getAll() as $stored) {
      if ($n++ >= self::SCAN_CAP) {
        break;
      }
      if (is_string($stored) && $stored === $key) {
        return ['outcome' => 'found'];
      }
    }
    throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
  }

  /**
   * {@inheritdoc}
   */
  public function pending(IntakePrincipal $principal): array {
    $principal->requireTenant();
    $n = 0;
    foreach ($this->delivery->getAll() as $stored) {
      if ($n++ >= self::SCAN_CAP) {
        break;
      }
      if ($stored === $this->pendingMarker) {
        return ['outcome' => 'found'];
      }
    }
    throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
  }

}
