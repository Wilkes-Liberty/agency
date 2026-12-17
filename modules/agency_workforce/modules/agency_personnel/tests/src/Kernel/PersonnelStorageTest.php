<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_personnel\Kernel;

use Drupal\agency\Entity\CorrectionRequest;
use Drupal\agency_personnel\Entity\Arrangement;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Install, ontology shape and deny-all entity access for both types.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class PersonnelStorageTest extends PersonnelKernelTestBase {

  /**
   * Enabling creates storage and no records, routes or grants.
   */
  public function testEnablementCreatesNoBusinessRecords(): void {
    $schema = $this->container->get('database')->schema();
    foreach ([
      'agency_arrangement',
      'agency_arrangement_revision',
      'agency_arrangement_outbox',
      'agency_arrangement_intent',
      'agency_correction_request',
      'agency_correction_outbox',
      'agency_correction_intent',
    ] as $table) {
      $this->assertTrue($schema->tableExists($table), $table);
      $this->assertSame(0, $this->rows($table), $table);
    }
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $this->assertTrue($definitions['agency_arrangement']->isInternal());
    $this->assertTrue($definitions['agency_correction_request']->isInternal());
    $this->container->get('router.builder')->rebuild();
    foreach ($this->container->get('router.route_provider')->getAllRoutes() as $name => $route) {
      $this->assertStringNotContainsString('arrangement', (string) $name);
      $this->assertStringNotContainsString('correction', $route->getPath());
    }
  }

  /**
   * Each ontology property exists with its marking and storage type.
   */
  public function testSchemaMatchesOntologyPropertiesAndMarkings(): void {
    $path = $this->getModulePath('agency') . '/ontology/ontology.yml';
    $contract = Yaml::parseFile($path);
    $objects = [];
    foreach ($contract['objects'] as $object) {
      $objects[$object['machine_name']] = $object;
    }
    foreach ([
      'agency_arrangement' => Arrangement::MARKINGS,
      'agency_correction_request' => CorrectionRequest::MARKINGS,
    ] as $type => $markings) {
      $this->assertSame('implemented', $objects[$type]['status'], $type);
      $fields = $this->container->get('entity_field.manager')->getFieldStorageDefinitions($type);
      $declared = [];
      foreach ($objects[$type]['properties'] as $property) {
        $name = $property['name'];
        $declared[] = $name;
        $this->assertArrayHasKey($name, $fields, $name);
        $this->assertSame($property['marking'], $markings[$name] ?? NULL, $name);
        $this->assertSame($this->storageType($name, $property['type']), $fields[$name]->getType(), $name);
      }
      $this->assertSame([], array_diff(array_keys($markings), $declared), $type);
    }
  }

  /**
   * Generic entity access denies everyone, including user 1.
   */
  public function testDefaultAccessDeniesEverything(): void {
    $proposed = $this->propose();
    $arrangement = $this->arrangement($proposed['arrangement_id']);
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $manager = $this->container->get('entity_type.manager');
    foreach ([new AnonymousUserSession(), $admin, $this->coordinator, $this->reviewer] as $account) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertTrue($arrangement->access($operation, $account, TRUE)->isForbidden(), $operation);
      }
      foreach (['agency_arrangement', 'agency_correction_request'] as $type) {
        $this->assertTrue($manager->getAccessControlHandler($type)->createAccess(NULL, $account, [], TRUE)->isForbidden(), $type);
      }
    }
    $this->container->get('current_user')->setAccount($admin);
    $this->assertSame([], $manager->getStorage('agency_arrangement')->getQuery()->accessCheck(TRUE)->execute());
    $this->assertSame([], $manager->getStorage('agency_correction_request')->getQuery()->accessCheck(TRUE)->execute());
  }

  /**
   * Uninstalling personnel leaves core correction storage in place.
   */
  public function testPersonnelCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_personnel']);
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $this->assertArrayNotHasKey('agency_arrangement', $definitions);
    $this->assertArrayHasKey('agency_correction_request', $definitions);
  }

  /**
   * Maps an ontology type onto the installed Drupal field type.
   */
  private function storageType(string $name, string $type): string {
    return match (TRUE) {
      $name === 'created', $name === 'changed' => $name,
      $name === 'revision_created' => 'created',
      $name === 'status', $name === 'kind', $name === 'outcome',
      $name === 'classification_conclusion' => 'list_string',
      $name !== 'uuid' && $type === 'uuid' => 'string',
      $type === 'json' => 'string_long',
      default => $type,
    };
  }

}
