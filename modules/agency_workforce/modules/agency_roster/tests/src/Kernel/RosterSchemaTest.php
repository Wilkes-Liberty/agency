<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_roster\Kernel;

use Drupal\agency_roster\Entity\RosterParticipation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Storage fields and markings match the ontology RosterParticipation object.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class RosterSchemaTest extends RosterKernelTestBase {

  /**
   * Each ontology property exists with the declared marking and type.
   */
  public function testSchemaMatchesOntologyPropertiesAndMarkings(): void {
    $object = $this->ontologyObject();
    $fields = $this->container->get('entity_field.manager')
      ->getFieldStorageDefinitions('agency_roster_participation');
    foreach ($object['properties'] as $property) {
      $name = $property['name'];
      $this->assertArrayHasKey($name, $fields, $name);
      $this->assertSame(
        $property['marking'],
        RosterParticipation::MARKINGS[$name] ?? NULL,
        $name,
      );
      $this->assertSame(
        $this->expectedStorageType($name, $property['type']),
        $fields[$name]->getType(),
        $name,
      );
      if (!in_array($name, ['id', 'uuid', 'revision_id'], TRUE)) {
        $this->assertTrue($fields[$name]->isRevisionable(), $name);
      }
    }
    $states = array_column($object['lifecycle']['states'], 'id');
    $this->assertSame($states, RosterParticipation::STATES);
    $this->assertSame(
      $states,
      array_keys($fields['status']->getSetting('allowed_values')),
    );
  }

  /**
   * Maps an ontology type onto the installed Drupal field type.
   */
  private function expectedStorageType(
    string $name,
    string $ontology_type,
  ): string {
    if ($name === 'created' || $name === 'changed') {
      return $name;
    }
    if ($name === 'status') {
      return 'list_string';
    }
    if ($name !== 'uuid' && $ontology_type === 'uuid') {
      return 'string';
    }
    return $ontology_type;
  }

  /**
   * Loads the RosterParticipation row from the published contract.
   *
   * @return array<string, mixed>
   *   Ontology object row.
   */
  private function ontologyObject(): array {
    $path = $this->getModulePath('agency') . '/ontology/ontology.yml';
    $contract = Yaml::parseFile($path);
    foreach ($contract['objects'] as $object) {
      if (($object['machine_name'] ?? NULL) === 'agency_roster_participation') {
        $this->assertSame('implemented', $object['status']);
        return $object;
      }
    }
    $this->fail('RosterParticipation is missing from the ontology.');
  }

}
