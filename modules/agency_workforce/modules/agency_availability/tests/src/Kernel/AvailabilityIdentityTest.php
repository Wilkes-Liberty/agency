<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use Drupal\agency_availability\Entity\Availability;
use Drupal\Core\Entity\EntityStorageException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Identifier-preserving restore for later copy, refusing occupied ids.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilityIdentityTest extends AvailabilityKernelTestBase {

  /**
   * Synthetic stored offer values.
   *
   * @param array<string, mixed> $overrides
   *   Field overrides.
   *
   * @return array<string, mixed>
   *   Create values.
   */
  private function values(array $overrides = []): array {
    return $overrides + [
      'person_uuid' => '00000000-0000-4000-8000-0000000000c1',
      'window_start' => self::NOW + 100,
      'window_end' => self::NOW + 200,
      'capacity' => '1',
      'timezone' => 'UTC',
      'fresh_until' => self::NOW + 150,
      'status' => 'offered',
    ];
  }

  /**
   * Restore keeps the integer id, UUID, timestamps and contents.
   */
  public function testExplicitIdentifiersArePreserved(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_availability');
    $uuid = '00000000-0000-4000-8000-000000000017';
    $offer = $storage->create($this->values([
      'id' => 17,
      'uuid' => $uuid,
      'created' => 1700000000,
      'changed' => 1700000001,
    ]));
    $this->assertInstanceOf(Availability::class, $offer);
    $offer->enforceIsNew(TRUE);
    $offer->setSyncing(TRUE);
    $storage->restore($offer);
    $storage->resetCache([17]);
    $loaded = $storage->load(17);
    $this->assertInstanceOf(Availability::class, $loaded);
    $this->assertSame($uuid, $loaded->uuid());
    $this->assertSame(1700000000, (int) $loaded->get('created')->value);
    $this->assertSame(1700000001, (int) $loaded->get('changed')->value);
    $this->assertSame('UTC', $loaded->get('timezone')->value);
  }

  /**
   * Occupied integer ids and UUIDs are refused instead of being reused.
   */
  public function testOccupiedIdentifiersAreRefused(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_availability');
    $first = $storage->create($this->values([
      'id' => 5,
      'uuid' => '00000000-0000-4000-8000-000000000005',
    ]));
    $first->enforceIsNew(TRUE);
    $first->save();
    foreach ([
      ['id' => 5, 'uuid' => '00000000-0000-4000-8000-000000000006'],
      ['uuid' => '00000000-0000-4000-8000-000000000005'],
    ] as $collision) {
      $second = $storage->create($this->values($collision));
      $second->enforceIsNew(TRUE);
      try {
        $second->save();
        $this->fail('Occupied identifiers must be refused.');
      }
      catch (EntityStorageException $exception) {
        $this->assertSame('collision', $exception->getMessage());
      }
    }
    $this->assertSame(1, $this->rows('agency_availability'));
  }

}
