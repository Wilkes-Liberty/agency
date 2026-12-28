<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_roster\Kernel;

use Drupal\user\Entity\Role;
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
   * A role holding the earlier dotted grant holds the readable one.
   *
   * Failure mode: the rename silently strips coordinators of their grant, or
   * leaves a grant name no permission defines.
   */
  public function testEarlierCoordinateGrantMovesToReadableName(): void {
    $this->container->get('config.factory')->getEditable('user.role.example_roster_legacy')->setData([
      'uuid' => $this->container->get('uuid')->generate(),
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [],
      'id' => 'example_roster_legacy',
      'label' => 'Example legacy roster role',
      'weight' => 5,
      'is_admin' => FALSE,
      'permissions' => ['agency_roster.coordinate', 'access user profiles'],
    ])->save();
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    $this->container->get('module_handler')->loadInclude('agency_roster', 'php', 'agency_roster.post_update');
    $message = agency_roster_post_update_readable_coordinate_permission();
    $this->assertStringContainsString('example_roster_legacy', $message);
    $role = Role::load('example_roster_legacy');
    $this->assertInstanceOf(Role::class, $role);
    $permissions = $role->getPermissions();
    sort($permissions);
    $this->assertSame(['access user profiles', 'coordinate agency roster'], $permissions);
    $this->assertArrayHasKey('coordinate agency roster', $this->container->get('user.permissions')->getPermissions());
    $this->assertArrayNotHasKey('agency_roster.coordinate', $this->container->get('user.permissions')->getPermissions());
    $this->assertStringStartsWith('No role', agency_roster_post_update_readable_coordinate_permission());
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
