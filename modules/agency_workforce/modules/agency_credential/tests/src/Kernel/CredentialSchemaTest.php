<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\agency_credential\Entity\Credential;
use Drupal\agency_credential\Entity\CredentialRecord;
use Drupal\agency_credential\Entity\CredentialVerification;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Storage fields and markings match the ontology credential objects.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CredentialSchemaTest extends CredentialKernelTestBase {

  /**
   * Each ontology property exists with the declared marking and type.
   */
  public function testSchemaMatchesOntologyPropertiesAndMarkings(): void {
    $objects = $this->ontologyObjects();
    $this->assertSchema($objects['agency_credential'], Credential::class);
    $this->assertSchema(
      $objects['agency_credential_verification'],
      CredentialVerification::class,
    );
    $fields = $this->container->get('entity_field.manager')
      ->getFieldStorageDefinitions('agency_credential');
    $this->assertSame('taxonomy_term', $fields['kind']->getSetting('target_type'));
    $fields = $this->container->get('entity_field.manager')
      ->getFieldStorageDefinitions('agency_credential_verification');
    $this->assertSame('user', $fields['verifier_uid']->getSetting('target_type'));
  }

  /**
   * Compares one ontology object to its entity field map.
   *
   * @param array<string, mixed> $object
   *   Ontology object row.
   * @param class-string $class
   *   Entity class.
   */
  private function assertSchema(array $object, string $class): void {
    $this->assertTrue(is_subclass_of($class, CredentialRecord::class));
    $this->assertSame('implemented', $object['status']);
    $fields = $this->container->get('entity_field.manager')
      ->getFieldStorageDefinitions($object['machine_name']);
    $markings = $class::MARKINGS;
    foreach ($object['properties'] as $property) {
      $name = $property['name'];
      $this->assertArrayHasKey($name, $fields, $name);
      $this->assertSame($property['marking'], $markings[$name] ?? NULL, $name);
      $this->assertSame(
        isset($class::STATES[$name]) ? 'list_string' : $this->expectedStorageType($name, $property['type']),
        $fields[$name]->getType(),
        $name,
      );
    }
    $this->assertCount(
      count($object['properties']),
      $markings,
      $object['machine_name'] . ' markings cover exactly the ontology',
    );
    foreach ($class::STATES as $name => $values) {
      $this->assertSame(
        array_combine($values, $values),
        $fields[$name]->getSetting('allowed_values'),
        $name,
      );
      $declared = array_column($object['lifecycle']['states'], 'id');
      if ($name === 'status') {
        $this->assertSame($declared, $values);
      }
    }
    foreach (array_keys($class::IDENTITY_FIELDS) as $name) {
      $this->assertArrayHasKey($name, $fields, $name);
    }
  }

  /**
   * Maps an ontology type onto the installed Drupal field type.
   */
  private function expectedStorageType(string $name, string $type): string {
    if ($name === 'created' || $name === 'changed') {
      return $name;
    }
    if ($name !== 'uuid' && $type === 'uuid') {
      return 'string';
    }
    return $type;
  }

  /**
   * Loads the credential rows from the published contract.
   *
   * @return array<string, array<string, mixed>>
   *   Objects keyed by machine name.
   */
  private function ontologyObjects(): array {
    $path = $this->getModulePath('agency') . '/ontology/ontology.yml';
    $contract = Yaml::parseFile($path);
    $by_name = [];
    foreach ($contract['objects'] as $object) {
      if (isset($object['machine_name'])) {
        $by_name[$object['machine_name']] = $object;
      }
    }
    $this->assertArrayHasKey('agency_credential', $by_name);
    $this->assertArrayHasKey('agency_credential_verification', $by_name);
    return $by_name;
  }

}
