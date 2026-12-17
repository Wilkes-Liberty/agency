<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_roster\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves the submodule installs, registers its type and uninstalls empty.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class RosterInstallTest extends RosterKernelTestBase {

  /**
   * Enabling the module registers the type and creates its tables.
   */
  public function testInstallRegistersEntityTypes(): void {
    $this->assertTrue(
      $this->container->get('module_handler')->moduleExists('agency_roster'),
    );
    $definitions = $this->container->get('entity_type.manager')
      ->getDefinitions();
    $this->assertArrayHasKey('agency_roster_participation', $definitions);
    $this->assertTrue($definitions['agency_roster_participation']->isInternal());
    $this->assertTrue(
      $definitions['agency_roster_participation']->isRevisionable(),
    );
    $this->assertArrayNotHasKey('agency_roster', $definitions);
    $schema = $this->container->get('database')->schema();
    foreach ([
      'agency_roster_participation',
      'agency_roster_participation_revision',
      'agency_roster_outbox',
      'agency_roster_intent',
      'agency_roster_open',
    ] as $table) {
      $this->assertTrue($schema->tableExists($table), $table);
    }
  }

  /**
   * Enablement creates no participation, routes or Discovery records.
   */
  public function testEnablementCreatesNoBusinessRecords(): void {
    $this->assertSame(0, $this->participationCount());
    $this->container->get('router.builder')->rebuild();
    $routes = $this->container->get('router.route_provider')->getAllRoutes();
    foreach ($routes as $name => $route) {
      $this->assertStringStartsNotWith('agency_roster.', (string) $name);
      $this->assertStringNotContainsString('agency_roster', $route->getPath());
    }
    $this->assertFileDoesNotExist(
      $this->getModulePath('agency_roster') . '/agency_roster.routing.yml',
    );
  }

  /**
   * An empty install can be removed and leaves Discovery installed.
   */
  public function testEmptyModuleCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_roster']);
    $handler = $this->container->get('module_handler');
    $this->assertFalse($handler->moduleExists('agency_roster'));
    $this->assertTrue($handler->moduleExists('agency_staff'));
    $definitions = $this->container->get('entity_type.manager')
      ->getDefinitions();
    $this->assertArrayNotHasKey('agency_roster_participation', $definitions);
    $this->assertTrue(
      $this->container->get('database')->schema()
        ->tableExists('agency_discovery'),
    );
  }

}
