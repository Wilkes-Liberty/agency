<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactMigration\ContactFields;
use Drupal\agency_commercial\ContactMigration\ContactProjection;
use Drupal\Component\Uuid\Uuid;

/**
 * Encodes contact structure in the existing migration history manifest.
 *
 * No private field values or duplicate migration journal are retained here.
 * The qualified copier supplies this through HistoryCopierInterface;
 * MigrationRunner and LineageStore own atomic persistence and retry comparison.
 * A manifest is an integrity record, never authorization or a writer fence.
 *
 * @internal
 */
final class ContactLineageManifest {

  /**
   * Captures a preflighted or reconstructed root in the common lineage format.
   */
  public static function create(array $scope, array $root): array {
    self::assertScope($scope);
    $mapping = self::mapping($root);
    $projection = new ContactProjection($scope['host'], $scope['tenant'], [$root], [], []);
    $source = $projection->inverse()['contacts'][0];
    $revisions = [];
    foreach ($source['revisions'] as $revision) {
      $revisions[$revision['revision_id']] = [
        'digest' => hash('sha256', json_encode($revision, JSON_THROW_ON_ERROR)),
        'default' => $revision['default'],
      ];
    }
    ksort($revisions, SORT_NUMERIC);
    return [
      'version' => 1,
      'id' => $root['id'],
      'uuid' => $root['uuid'],
      'default_revision_id' => $root['default_revision_id'],
      'revisions' => $revisions,
      'contact_projection' => [
        'version' => 1,
        'scope' => $scope,
        'mapping' => $mapping,
      ],
    ];
  }

  /**
   * Reads stored values through current guards and compares the whole manifest.
   *
   * The caller loads this from qualified, immutable lineage on the same locked
   * transaction. It must separately reconcile the population, users and claims.
   */
  public static function reconstruct(array $manifest, array $scope, ContactRootProjection $reader): array {
    self::assertScope($scope);
    $projection = $manifest['contact_projection'] ?? NULL;
    if (!is_array($projection) || count($projection) !== 3
      || ($projection['version'] ?? NULL) !== 1 || ($projection['scope'] ?? NULL) !== $scope
      || !is_array($projection['mapping'] ?? NULL)) {
      throw new \LogicException('contact_lineage_mapping_invalid');
    }
    $root = $reader->read($projection['mapping'], $scope['tenant_uuid']);
    if (self::create($scope, $root) !== $manifest) {
      throw new \LogicException('contact_lineage_drift');
    }
    return $root;
  }

  /**
   * Retains layout and reviewed root bindings, with empty field-value slots.
   */
  private static function mapping(array $root): array {
    $key = match ($root['kind'] ?? NULL) {
      'person' => 'revisions',
      'organization' => 'commercial_extension',
      default => throw new \InvalidArgumentException('contact_lineage_root_invalid'),
    };
    if (count($root) !== 9 || !is_int($root['id'] ?? NULL) || $root['id'] < 1
      || !is_string($root['uuid'] ?? NULL) || !Uuid::isValid($root['uuid'])
      || !is_int($root['default_revision_id'] ?? NULL)
      || !is_array($root['source_layout'] ?? NULL)
      || !is_array($root[$key] ?? NULL) || $root[$key] === []) {
      throw new \InvalidArgumentException('contact_lineage_root_invalid');
    }
    ContactFields::assertLayout($root['source_layout']);
    $mapping = $root;
    $defaults = [];
    foreach ($root[$key] as $vid => $revision) {
      CommerceRevision::encode($root['uuid'], $revision);
      if ($vid !== $revision['revision_id']) {
        throw new \InvalidArgumentException('contact_lineage_root_invalid');
      }
      if ($revision['default']) {
        $defaults[] = $vid;
      }
      $mapping[$key][$vid] = [
        'revision_id' => $vid,
        'default' => $revision['default'],
        'langcode' => $revision['langcode'],
        'fields' => array_fill_keys(array_keys($revision['fields']), []),
      ];
    }
    if ($defaults !== [$root['default_revision_id']]) {
      throw new \InvalidArgumentException('contact_lineage_root_invalid');
    }
    return $mapping;
  }

  /**
   * Binds source identifiers to the independently qualified native tenant.
   */
  private static function assertScope(array $scope): void {
    if (array_keys($scope) !== ['host', 'tenant', 'tenant_uuid']
      || !is_string($scope['host']) || $scope['host'] === ''
      || !is_string($scope['tenant']) || $scope['tenant'] === ''
      || !is_string($scope['tenant_uuid']) || !Uuid::isValid($scope['tenant_uuid'])) {
      throw new \InvalidArgumentException('contact_lineage_scope_invalid');
    }
  }

}
