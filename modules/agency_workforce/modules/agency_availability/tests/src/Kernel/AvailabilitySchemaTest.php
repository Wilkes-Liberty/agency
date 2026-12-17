<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use Drupal\agency_availability\Entity\Availability;
use Drupal\agency_availability\Entity\AvailabilityHold;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Installed fields match the implemented ontology rows and markings.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilitySchemaTest extends AvailabilityKernelTestBase {

  /**
   * Each ontology property exists with its marking and storage type.
   */
  public function testSchemaMatchesOntologyPropertiesAndMarkings(): void {
    $contract = Yaml::parseFile($this->getModulePath('agency') . '/ontology/ontology.yml');
    $by_name = [];
    foreach ($contract['objects'] as $object) {
      $by_name[$object['machine_name']] = $object;
    }
    $classes = [
      'agency_availability' => Availability::class,
      'agency_availability_hold' => AvailabilityHold::class,
    ];
    foreach ($classes as $type => $class) {
      $object = $by_name[$type];
      $this->assertSame('implemented', $object['status'], $type);
      $this->assertSame('agency_availability', $object['owning_submodule']['name']);
      $this->assertFalse($object['revisionable']);
      $fields = $this->container->get('entity_field.manager')
        ->getFieldStorageDefinitions($type);
      $names = [];
      foreach ($object['properties'] as $property) {
        $name = $property['name'];
        $names[] = $name;
        $this->assertArrayHasKey($name, $fields, $name);
        $this->assertSame($property['marking'], $class::MARKINGS[$name] ?? NULL, $name);
        $expected = match (TRUE) {
          in_array($name, ['created', 'changed'], TRUE) => $name,
          $name === 'status' => 'list_string',
          $name !== 'uuid' && $property['type'] === 'uuid' => 'string',
          default => $property['type'],
        };
        $this->assertSame($expected, $fields[$name]->getType(), $name);
      }
      $states = array_column($object['lifecycle']['states'], 'id');
      $this->assertSame($states, $class::STATES, $type);
      $this->assertSame(
        array_combine($states, $states),
        $fields['status']->getSetting('allowed_values'),
        $type,
      );
      sort($names);
      $markings = array_keys($class::MARKINGS);
      sort($markings);
      $this->assertSame($names, $markings, $type);
    }
  }

}
