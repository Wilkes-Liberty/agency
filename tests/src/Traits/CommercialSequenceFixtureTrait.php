<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Traits;

use Drupal\agency_commercial\SharedCommercialSequence;
use Drupal\agency_migrate\HostWriterFenceInterface;
use Drupal\Component\Uuid\UuidInterface;

/**
 * Supplies synthetic authority and peer occupancy for commercial writers.
 *
 * The no-op fence isolates allocation; it is not production writer coverage.
 */
trait CommercialSequenceFixtureTrait {

  /**
   * Installs a complete two-table stream with an already occupied peer ID.
   */
  private function sharedSequence(string $table, ?UuidInterface $uuid = NULL): SharedCommercialSequence {
    $modules = array_filter(['user', 'key', 'encrypt', 'audit_chain', 'agency_migrate'],
      fn(string $module): bool => !$this->container->get('module_handler')->moduleExists($module));
    $this->enableModules($modules);
    $database = $this->container->get('database');
    foreach (['agency_migrate_authority_state', 'agency_migrate_identity_reservation'] as $name) {
      if (!$database->schema()->tableExists($name)) {
        $this->installSchema('agency_migrate', [$name]);
      }
    }
    $database->insert('agency_migrate_authority_state')->fields([
      'domain' => 'crm',
      'state' => 'legacy',
      'version' => 1,
      'changed' => 100,
      'actor_hash' => str_repeat('a', 64),
      'reason' => 'Synthetic sequence qualification.',
    ])->execute();
    $database->schema()->createTable('sequence_peer', [
      'fields' => ['id' => ['type' => 'serial', 'not null' => TRUE]],
      'primary key' => ['id'],
    ]);
    $database->insert('sequence_peer')->fields(['id' => 2000])->execute();
    $fence = new class() implements HostWriterFenceInterface {

      /**
       * {@inheritdoc}
       */
      public function assertAvailable(string $domain): void {}

      /**
       * {@inheritdoc}
       */
      public function acquire(string $domain): void {}

    };
    return new SharedCommercialSequence($database, $this->container->get('agency_migrate.authority'),
      $fence, $uuid ?? $this->container->get('uuid'), 'synthetic_commercial_sequence', [
        $table => ['owner' => 'source', 'states' => ['legacy', 'shadow']],
        'sequence_peer' => ['owner' => 'native', 'states' => ['agency']],
      ]);
  }

  /**
   * Counts allocations without projecting business data.
   */
  private function sequenceReservations(): int {
    return (int) $this->container->get('database')->select('agency_migrate_identity_reservation')->countQuery()->execute()->fetchField();
  }

}
