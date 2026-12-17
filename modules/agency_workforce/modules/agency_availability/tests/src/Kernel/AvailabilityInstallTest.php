<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use Drupal\agency_availability\CoordinatorAccess;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Enablement registers storage only; removal leaves Discovery intact.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilityInstallTest extends AvailabilityKernelTestBase {

  /**
   * Enabling the module registers both internal types and their tables.
   */
  public function testInstallRegistersEntityTypes(): void {
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $schema = $this->container->get('database')->schema();
    foreach (['agency_availability', 'agency_availability_hold'] as $type) {
      $this->assertArrayHasKey($type, $definitions);
      $this->assertTrue($definitions[$type]->isInternal(), $type);
      $this->assertFalse($definitions[$type]->isRevisionable(), $type);
      $this->assertTrue($schema->tableExists($type), $type);
    }
    $this->assertTrue($schema->tableExists('agency_availability_outbox'));
    $this->assertTrue($schema->tableExists('agency_availability_intent'));
  }

  /**
   * Enablement creates no offers, holds, routes or evidence.
   */
  public function testEnablementCreatesNoBusinessRecords(): void {
    $this->assertSame(0, $this->rows('agency_availability'));
    $this->assertSame(0, $this->rows('agency_availability_hold'));
    $this->assertSame(0, $this->evidenceCount());
    $this->container->get('router.builder')->rebuild();
    foreach ($this->container->get('router.route_provider')->getAllRoutes() as $name => $route) {
      $this->assertStringStartsNotWith('agency_availability', (string) $name);
      $this->assertStringNotContainsString('agency_availability', $route->getPath());
    }
  }

  /**
   * The Drupal permission is the ontology's hold permission id.
   */
  public function testHoldPermissionMatchesOntology(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    $this->assertArrayHasKey(CoordinatorAccess::PERMISSION, $permissions);
    $this->assertTrue($permissions[CoordinatorAccess::PERMISSION]['restrict access']);
    $contract = Yaml::parseFile($this->getModulePath('agency') . '/ontology/ontology.yml');
    $ids = [];
    foreach ($contract['actions'] as $action) {
      if (in_array($action['id'], ['placeHold', 'releaseHold'], TRUE)) {
        $ids[] = $action['permission']['id'];
      }
    }
    $this->assertSame([CoordinatorAccess::PERMISSION, CoordinatorAccess::PERMISSION], $ids);
  }

  /**
   * Upgrading from holds without a quantity adds it and keeps every hold.
   *
   * Failure mode: an upgraded site cannot place holds because the quantity
   * column is missing, or the update drops or rewrites earlier holds.
   */
  public function testUpdateAddsHoldQuantityAndKeepsHolds(): void {
    $offer = $this->offer('upgrade-offer-key');
    $hold = $this->hold('upgrade-hold-key', $offer);
    $manager = $this->container->get('entity.definition_update_manager');
    $manager->uninstallFieldStorageDefinition(
      $manager->getFieldStorageDefinition('quantity', 'agency_availability_hold'),
    );
    $this->container->get('module_handler')->loadInclude('agency_availability', 'install');
    agency_availability_update_11001();
    agency_availability_update_11001();
    $this->assertArrayNotHasKey('agency_availability_hold', $manager->getChangeSummary());
    $this->assertSame('placed', $this->storedStatus('agency_availability_hold', $hold));
    $projection = $this->container->get('agency_availability.capacity')->offer($offer);
    $this->assertNull($projection['holds'][0]['quantity']);
    $this->assertSame('20', $projection['reserved']);
  }

  /**
   * An empty install can be removed and leaves Discovery installed.
   */
  public function testEmptyModuleCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_availability']);
    $handler = $this->container->get('module_handler');
    $this->assertFalse($handler->moduleExists('agency_availability'));
    $this->assertTrue($handler->moduleExists('agency_staff'));
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $this->assertArrayNotHasKey('agency_availability', $definitions);
    $this->assertArrayNotHasKey('agency_availability_hold', $definitions);
    $this->assertArrayHasKey('agency_discovery', $definitions);
  }

}
