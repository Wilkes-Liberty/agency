<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_roster\Kernel;

use Drupal\agency_roster\Entity\RosterParticipation;
use Drupal\Core\Entity\EntityStorageException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Explicit identifiers are preserved and occupied values are refused.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class RosterIdentityTest extends RosterKernelTestBase {

  /**
   * Restore keeps the identifiers and contents of a historical participation.
   */
  public function testExplicitIdentifiersArePreserved(): void {
    $uuid = '00000000-0000-4000-8000-000000000017';
    $participation = $this->createParticipation([
      'id' => 17,
      'uuid' => $uuid,
      'revision_id' => 42,
      'created' => 1700000000,
      'changed' => 1700000001,
      'owner_uid' => 9,
      'revision_created' => 1700000002,
      'status' => 'paused',
      'person_uuid' => '00000000-0000-4000-8000-0000000000ac',
      'effective_from' => 1690000000,
      'revision_user' => 9,
      'revision_log_message' => 'Historical reason.',
    ]);
    $participation->enforceIsNew(TRUE);
    $participation->isDefaultRevision(TRUE);
    $participation->setNewRevision(FALSE);
    $participation->set('revision_id', 42);
    $participation->setSyncing(TRUE);
    $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation')
      ->restore($participation);
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation');
    $storage->resetCache([17]);
    $loaded = $storage->load(17);
    $this->assertInstanceOf(RosterParticipation::class, $loaded);
    $this->assertSame(17, (int) $loaded->id());
    $this->assertSame($uuid, $loaded->uuid());
    $this->assertSame(42, (int) $loaded->getRevisionId());
    $this->assertSame(1700000000, (int) $loaded->get('created')->value);
    $this->assertSame(1700000001, (int) $loaded->get('changed')->value);
    $this->assertSame(9, (int) $loaded->get('owner_uid')->target_id);
    $this->assertSame(
      1700000002,
      (int) $loaded->get('revision_created')->value,
    );
    $this->assertSame('paused', $loaded->get('status')->value);
    $this->assertSame(1690000000, (int) $loaded->get('effective_from')->value);
    $this->assertSame(9, (int) $loaded->get('revision_user')->target_id);
    $this->assertSame(
      'Historical reason.',
      $loaded->get('revision_log_message')->value,
    );
    $this->assertSame(
      '00000000-0000-4000-8000-0000000000ac',
      $loaded->get('person_uuid')->value,
    );
  }

  /**
   * An occupied integer id is refused instead of being reused.
   */
  public function testOccupiedIdIsRefused(): void {
    $first = $this->createParticipation([
      'id' => 5,
      'uuid' => '00000000-0000-4000-8000-000000000005',
    ]);
    $first->enforceIsNew(TRUE);
    $first->save();
    $this->assertSame(5, (int) $first->id());
    $second = $this->createParticipation([
      'id' => 5,
      'uuid' => '00000000-0000-4000-8000-000000000006',
    ]);
    $second->enforceIsNew(TRUE);
    try {
      $second->save();
      $this->fail('Occupied integer ids must be refused.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame('collision', $exception->getMessage());
    }
  }

  /**
   * An occupied UUID is refused instead of being reused.
   */
  public function testOccupiedUuidIsRefused(): void {
    $uuid = '00000000-0000-4000-8000-000000000007';
    $first = $this->createParticipation(['uuid' => $uuid]);
    $first->save();
    $second = $this->createParticipation(['uuid' => $uuid]);
    $second->enforceIsNew(TRUE);
    try {
      $second->save();
      $this->fail('Occupied UUIDs must be refused.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame('collision', $exception->getMessage());
    }
  }

  /**
   * An occupied revision id is refused on restore.
   */
  public function testOccupiedRevisionIdIsRefused(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation');
    $first = $this->createParticipation([
      'id' => 8,
      'uuid' => '00000000-0000-4000-8000-000000000008',
    ]);
    $first->enforceIsNew(TRUE);
    $first->isDefaultRevision(TRUE);
    $first->setNewRevision(FALSE);
    $first->set('revision_id', 80);
    $first->setSyncing(TRUE);
    $storage->restore($first);
    $second = $this->createParticipation([
      'id' => 9,
      'uuid' => '00000000-0000-4000-8000-000000000009',
    ]);
    $second->enforceIsNew(TRUE);
    $second->isDefaultRevision(TRUE);
    $second->setNewRevision(FALSE);
    $second->set('revision_id', 80);
    $second->setSyncing(TRUE);
    try {
      $storage->restore($second);
      $this->fail('Occupied revision ids must be refused.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame('collision', $exception->getMessage());
    }
    $this->assertNull($storage->load(9));
  }

  /**
   * Saving a stored participation without a new revision is refused.
   *
   * Failure mode: an in-place save would overwrite the transition history.
   */
  public function testInPlaceSaveCannotOverwriteHistory(): void {
    $participation = $this->createParticipation();
    $participation->save();
    $revision = (int) $participation->getRevisionId();
    $participation->set('status', 'departed');
    $participation->setNewRevision(FALSE);
    try {
      $participation->save();
      $this->fail('An in-place save must be refused.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame('history', $exception->getMessage());
    }
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation');
    $stored = $storage->loadUnchanged($participation->id());
    $this->assertInstanceOf(RosterParticipation::class, $stored);
    $this->assertSame($revision, (int) $stored->getRevisionId());
    $this->assertSame('active', $stored->get('status')->value);
  }

}
