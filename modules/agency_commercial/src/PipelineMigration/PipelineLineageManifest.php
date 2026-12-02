<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\PipelineMigration;

use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\Component\Uuid\Uuid;

/**
 * Retains pipeline structure in the existing migration history manifest.
 *
 * Each root retains only its referenced identities and revision digests. The
 * enclosing coordinator persists these through LineageStore in the same copy
 * transaction. This helper creates no journal, authority or writer exclusion.
 *
 * @internal
 */
final class PipelineLineageManifest {

  /**
   * Builds common lineage manifests keyed by native type and source UUID.
   */
  public static function create(PipelineProjection $projection): array {
    $source = $projection->inverse();
    $manifests = [];
    foreach ($projection->lineageParts() as $type => $parts) {
      $manifests[$type] = [];
      $key = $type === 'agency_opportunity' ? 'opportunities' : 'activities';
      $snapshots = array_column($source[$key], NULL, 'uuid');
      foreach ($parts as $uuid => $part) {
        $root = $part['mapping'];
        $revisions = [];
        foreach ($snapshots[$uuid]['revisions'] as $revision) {
          $revisions[$revision['revision_id']] = [
            'digest' => hash('sha256', json_encode($revision, JSON_THROW_ON_ERROR)),
            'default' => $revision['default'],
          ];
        }
        ksort($revisions, SORT_NUMERIC);
        $manifests[$type][$uuid] = [
          'version' => 1,
          'id' => $root['id'],
          'uuid' => $uuid,
          'default_revision_id' => $root['default_revision_id'],
          'revisions' => $revisions,
          'pipeline_projection' => $part,
        ];
      }
    }
    return $manifests;
  }

  /**
   * Reconstructs the whole native population and verifies retained digests.
   *
   * The caller supplies qualified immutable lineage in original root order and
   * a current guard. Aggregate reference bindings are sorted by provider/ID;
   * source business fields and each root's revision order remain unchanged.
   */
  public static function reconstruct(array $manifests, array $scope, PipelineHistory $reader, \Closure $assertRead): PipelineProjection {
    if (array_keys($scope) !== ['host', 'tenant', 'tenant_uuid']
      || !is_string($scope['host']) || $scope['host'] === ''
      || !is_string($scope['tenant']) || $scope['tenant'] === ''
      || !is_string($scope['tenant_uuid']) || !Uuid::isValid($scope['tenant_uuid'])
      || array_keys($manifests) !== ['agency_opportunity', 'agency_activity']) {
      throw new CommercialRefusal('pipeline_lineage_mapping_invalid');
    }
    $roots = $bindings = $contacts = [];
    foreach ($manifests as $type => $rows) {
      if (!is_array($rows)) {
        throw new CommercialRefusal('pipeline_lineage_mapping_invalid');
      }
      $roots[$type] = [];
      $ids = $vids = [];
      foreach ($rows as $uuid => $manifest) {
        $part = $manifest['pipeline_projection'] ?? NULL;
        if (!is_array($part) || array_keys($part) !== ['version', 'scope', 'mapping', 'bindings', 'contacts']
          || $part['version'] !== 1 || $part['scope'] !== $scope
          || !is_array($part['mapping']) || !is_array($part['bindings']) || !is_array($part['contacts'])) {
          throw new CommercialRefusal('pipeline_lineage_mapping_invalid');
        }
        $root = $part['mapping'];
        if (!is_string($uuid) || !Uuid::isValid($uuid) || ($root['uuid'] ?? NULL) !== $uuid
          || ($root['type'] ?? NULL) !== $type
          || ($root['source_type'] ?? NULL) !== ($type === 'agency_opportunity' ? 'crm_opportunity' : 'crm_activity')
          || !is_int($root['id'] ?? NULL) || $root['id'] < 1 || isset($ids[$root['id']])
          || !is_array($root['revisions'] ?? NULL) || $root['revisions'] === []) {
          throw new CommercialRefusal('pipeline_lineage_mapping_invalid');
        }
        $ids[$root['id']] = TRUE;
        foreach ($root['revisions'] as $vid => $revision) {
          if (!is_int($vid) || $vid < 1 || isset($vids[$vid])
            || !is_array($revision) || ($revision['revision_id'] ?? NULL) !== $vid
            || !is_array($revision['fields'] ?? NULL)
            || array_filter($revision['fields'], static fn($items): bool => $items !== []) !== []) {
            throw new CommercialRefusal('pipeline_lineage_mapping_invalid');
          }
          $vids[$vid] = TRUE;
        }
        foreach ($part['bindings'] as $provider => $identities) {
          if (!is_string($provider) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $provider) || !is_array($identities)) {
            throw new CommercialRefusal('pipeline_lineage_mapping_invalid');
          }
          foreach ($identities as $id => $identity) {
            if (!is_int($id) || $id < 1 || !is_string($identity) || !Uuid::isValid($identity)
              || (isset($bindings[$provider][$id]) && $bindings[$provider][$id] !== $identity)) {
              throw new CommercialRefusal('pipeline_lineage_binding_changed');
            }
            $bindings[$provider][$id] = $identity;
          }
        }
        foreach ($part['contacts'] as $id => $contact) {
          if (!is_int($id) || $id < 1 || !is_array($contact)
            || array_keys($contact) !== ['id', 'uuid', 'kind'] || $contact['id'] !== $id
            || !is_string($contact['uuid']) || !Uuid::isValid($contact['uuid'])
            || !in_array($contact['kind'], ['person', 'organization'], TRUE)
            || (isset($contacts[$id]) && $contacts[$id] !== $contact)) {
            throw new CommercialRefusal('pipeline_lineage_binding_changed');
          }
          $contacts[$id] = $contact;
        }
        $roots[$type][$uuid] = $root;
      }
    }
    ksort($bindings, SORT_STRING);
    foreach ($bindings as &$identities) {
      ksort($identities, SORT_NUMERIC);
    }
    unset($identities);
    ksort($contacts, SORT_NUMERIC);
    $result = $reader->read(new PipelineProjection($scope, $roots, $bindings, $contacts), $assertRead);
    if (self::create($result) !== $manifests) {
      throw new CommercialRefusal('pipeline_lineage_drift');
    }
    return $result;
  }

}
