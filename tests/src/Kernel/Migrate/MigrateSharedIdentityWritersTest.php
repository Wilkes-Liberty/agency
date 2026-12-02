<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Drupal\agency_migrate\SharedIdentityAllocator;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Ordinary source and target storage writes retain one shared history space.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class MigrateSharedIdentityWritersTest extends MigrateKernelTestBase {

  /**
   * Both populations allocate through storage, including direct save callers.
   */
  public function testAllSavesReserveSharedIdentitiesAndRetainHistory(): void {
    [$source, $target] = $this->stores();
    $a = $source->create(['title' => 'Source before', 'payload' => 'private source']);
    $a->save();
    $b = $target->create(['title' => 'Target before', 'payload' => 'private target']);
    $b->save();
    $this->assertSame(1, (int) $a->id());
    $this->assertSame(2, (int) $b->id());
    $this->assertSame(1, (int) $a->getRevisionId());
    $this->assertSame(2, (int) $b->getRevisionId());
    $stale = clone $source->loadUnchanged($a->id());
    $a->set('title', 'Source after');
    $a->save();
    $b->set('title', 'Target after');
    $b->save();
    $this->assertSame(3, (int) $a->getRevisionId());
    $this->assertSame(4, (int) $b->getRevisionId());
    $this->assertSame('Source before', $source->loadRevision(1)->label());
    $this->assertSame('Target before', $target->loadRevision(2)->label());
    $this->refuses(fn () => $source->save($stale), 'allocation_stale_revision');
    $this->refuses(fn () => $target->save($target->create(['id' => 20, 'title' => 'Supplied identity'])), 'allocation_explicit_identity');
    $a = $source->loadUnchanged(1);
    $a->set('uuid', '00000000-0000-4000-8000-000000000099');
    $this->refuses(fn () => $source->save($a), 'allocation_identity_changed');
    $this->refuses(fn () => $source->deleteRevision(1), 'allocation_retention_required');
    $this->refuses(fn () => $target->delete([$b]), 'allocation_retention_required');
    $this->refuses(fn () => $target->restore($b), 'allocation_restoration_required');
    $this->assertSame(6, $this->reservations());
    $this->assertSame('Source after', $source->loadUnchanged(1)->label());
  }

  /**
   * Business data and reservations roll back together, including late failure.
   */
  public function testOuterRollbackAndCurrentAuthority(): void {
    [$source, $target] = $this->stores();
    $database = $this->container->get('database');
    $transaction = $database->startTransaction();
    $a = $source->create(['title' => 'Rolled back source']);
    $a->save();
    $b = $target->create(['title' => 'Rolled back target']);
    $b->save();
    $this->assertSame(4, $this->reservations());
    $transaction->rollBack();
    unset($transaction);
    $source->resetCache();
    $target->resetCache();
    $this->assertNull($source->load($a->id()));
    $this->assertNull($target->load($b->id()));
    $this->assertSame(0, $this->reservations());
    $database->update('agency_migrate_authority_state')->fields(['state' => 'agency', 'version' => 2])->condition('domain', 'synthetic')->execute();
    $this->refuses(fn () => $source->save($source->create(['title' => 'Wrong owner'])), 'allocation_authority_changed');
    $this->assertSame(0, $this->reservations());
    $b = $target->create(['title' => 'Current target']);
    $b->save();
    // Enrolled serial counters stay ahead of a rolled-back reservation.
    $this->assertSame(3, (int) $b->id());
    $this->assertSame(3, (int) $b->getRevisionId());
    $this->container->get('state')->set('agency_migrate_test.fail_shared_postsave', TRUE);
    $this->refuses(fn () => $target->save($target->create(['title' => 'Late failure'])), 'synthetic_late_write_failure');
    $this->assertSame(2, $this->reservations());
    $this->assertSame(1, (int) $database->select('agency_migrate_agency_item', 'i')->countQuery()->execute()->fetchField());
  }

  /**
   * A field that asks to be stored again keeps the reserved identity.
   */
  public function testFieldResaveKeepsTheReservedIdentity(): void {
    $this->container->get('state')->set('agency_migrate_test.field_resave', TRUE);
    $this->stores();
    $this->container->get('plugin.manager.field.field_type')->clearCachedDefinitions();
    $manager = $this->container->get('entity_field.manager');
    $manager->clearCachedFieldDefinitions();
    $definition = $manager->getFieldStorageDefinitions('agency_migrate_agency_item')['resave_probe'];
    $this->container->get('entity.definition_update_manager')->installFieldStorageDefinition(
      'resave_probe',
      'agency_migrate_agency_item',
      'agency_migrate_test',
      $definition,
    );
    $target = $this->container->get('entity_type.manager')->getStorage('agency_migrate_agency_item');
    $entity = $target->create(['title' => 'Probe', 'resave_probe' => 'kept']);
    $entity->save();
    $loaded = $target->loadUnchanged($entity->id());
    $this->assertInstanceOf(ContentEntityInterface::class, $loaded);
    $this->assertSame(1, (int) $loaded->id());
    $this->assertSame('kept', $loaded->get('resave_probe')->value);
    $this->assertSame(2, $this->reservations());
  }

  /**
   * Insert and update hooks may save the revision this request just reserved.
   */
  public function testHookSaveAcceptsTheReservedRevision(): void {
    [, $target] = $this->stores();
    $state = $this->container->get('state');
    $state->set('agency_migrate_test.nested_save', 'insert');
    $created = $target->create(['title' => 'Nest insert']);
    $created->save();
    $created = $target->loadUnchanged($created->id());
    $this->assertSame('Nested title', $created->label());
    $this->assertSame(2, (int) $created->getRevisionId());

    $state->set('agency_migrate_test.nested_save', 'update');
    $created->set('title', 'Outer update');
    $created->save();
    $updated = $target->loadUnchanged($created->id());
    $this->assertSame('Nested title', $updated->label());
    $this->assertGreaterThan(2, (int) $updated->getRevisionId());
    $tampered = $target->loadUnchanged($created->id());
    $tampered->set('revision_id', 80);
    $this->refuses(fn () => $target->save($tampered), 'allocation_explicit_identity');
  }

  /**
   * Installs trusted definitions for two synthetic storage participants.
   */
  private function stores(): array {
    $this->container->get('agency_migrate.authority')->register('synthetic', 'Synthetic storage qualification.');
    $types = ['agency_migrate_legacy_item', 'agency_migrate_agency_item'];
    $allocator = new SharedIdentityAllocator($this->container->get('database'), $this->container->get('agency_migrate.authority'), $this->container->get('agency_migrate.host_writer_fence'), [
      'contacts' => [
        'domain' => 'synthetic',
        'owners' => $types,
        'id' => array_fill_keys($types, 'id'),
        'revision' => array_fill_keys(array_map(static fn($type) => $type . '_revision', $types), 'revision_id'),
      ],
    ]);
    $this->container->set('agency_migrate.shared_identity_allocator', $allocator);
    $this->container->get('state')->set('agency_migrate_test.shared_identity_writers', TRUE);
    $manager = $this->container->get('entity_type.manager');
    $manager->clearCachedDefinitions();
    foreach ($types as $type) {
      $this->container->get('entity.definition_update_manager')->updateEntityType($manager->getDefinition($type));
    }
    $stores = array_map($manager->getStorage(...), $types);
    return $stores;
  }

  /**
   * Counts retained reservations without reading their protected bindings.
   */
  private function reservations(): int {
    return (int) $this->container->get('database')->select('agency_migrate_identity_reservation', 'r')->countQuery()->execute()->fetchField();
  }

  /**
   * Checks the refusal and lets unexpected exception classes fail this case.
   */
  private function refuses(\Closure $operation, string $reason): void {
    try {
      $operation();
      $this->fail('Expected ' . $reason);
    }
    catch (EntityStorageException $exception) {
      $this->assertSame($reason, $exception->getMessage());
    }
  }

}
