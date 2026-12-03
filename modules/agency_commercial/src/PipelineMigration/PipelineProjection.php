<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\PipelineMigration;

use Drupal\agency_commercial\Exception\CommercialRefusal;

/**
 * Retains private native values and structural source reconstruction mappings.
 *
 * Construction and hashes confer no authority. Copy/read guards must qualify
 * the exact mapping, current actor and writer exclusion through commit.
 *
 * @internal
 */
final readonly class PipelineProjection {

  public function __construct(
    private array $scope,
    private array $roots,
    private array $bindings,
    private array $contacts,
    private bool $allowActivityCreatorOwnership = FALSE,
  ) {}

  /**
   * Returns native histories partitioned by target type and source UUID.
   */
  public function records(): array {
    return $this->roots;
  }

  /**
   * Returns per-root reconstruction metadata without business field values.
   *
   * Bindings contain only identities referenced by this root's source history.
   * They are sorted independently of source encounter order for stable lineage.
   */
  public function lineageParts(): array {
    $source = $this->inverse();
    $parts = [];
    foreach ($this->roots as $type => $roots) {
      $parts[$type] = [];
      $key = $type === 'agency_opportunity' ? 'opportunities' : 'activities';
      $snapshots = array_column($source[$key], NULL, 'uuid');
      foreach ($roots as $uuid => $root) {
        $bindings = $contacts = [];
        foreach ($snapshots[$uuid]['revisions'] as $revision) {
          foreach ($root['source_layout']['fields'] as $name => $definition) {
            if ($definition['type'] !== 'entity_reference') {
              continue;
            }
            $provider = $definition['settings']['target_type'];
            foreach ($revision['fields'][$name][$revision['langcode']] as $item) {
              $id = $item['target_id'];
              if ($id === NULL || $id === 0) {
                continue;
              }
              $bindings[$provider][$id] = $this->bindings[$provider][$id];
              if ($name === 'contact') {
                $contacts[$id] = $this->contacts[$id];
              }
            }
          }
        }
        ksort($bindings, SORT_STRING);
        foreach ($bindings as &$identities) {
          ksort($identities, SORT_NUMERIC);
        }
        unset($identities);
        ksort($contacts, SORT_NUMERIC);
        foreach ($root['revisions'] as &$revision) {
          $revision['fields'] = array_fill_keys(array_keys($revision['fields']), []);
        }
        unset($revision);
        $parts[$type][$uuid] = [
          'version' => 1,
          'scope' => $this->scope,
          'mapping' => $root,
          'bindings' => $bindings,
          'contacts' => $contacts,
        ];
      }
    }
    return $parts;
  }

  /**
   * Replaces projected values with separately loaded native revision fields.
   *
   * Structural source metadata is retained; missing or additional roots and
   * revisions refuse. This method does not itself qualify the supplied read.
   */
  public function withStoredFields(array $fields): self {
    if (array_keys($fields) !== array_keys($this->roots)) {
      throw new CommercialRefusal('pipeline_native_shape_changed');
    }
    $roots = $this->roots;
    foreach ($roots as $type => &$records) {
      if (array_keys($fields[$type]) !== array_keys($records)) {
        throw new CommercialRefusal('pipeline_native_shape_changed');
      }
      foreach ($records as $uuid => &$root) {
        if (array_keys($fields[$type][$uuid]) !== array_keys($root['revisions'])) {
          throw new CommercialRefusal('pipeline_native_shape_changed');
        }
        foreach ($root['revisions'] as $vid => &$revision) {
          $revision['fields'] = $fields[$type][$uuid][$vid];
        }
        unset($revision);
      }
      unset($root);
    }
    unset($records);
    return new self($this->scope, $roots, $this->bindings, $this->contacts, $this->allowActivityCreatorOwnership);
  }

  /**
   * Reconstructs source values from native fields, preserving original order.
   *
   * Actual stored readback must supply actual native fields before using this
   * operation. Comparing an untouched preflight object proves no stored copy.
   */
  public function inverse(): array {
    $source = [
      'host' => $this->scope['host'],
      'tenant' => $this->scope['tenant'],
      'opportunities' => [],
      'activities' => [],
      'bindings' => $this->bindings,
    ];
    foreach ($this->roots as $type => $roots) {
      $key = match ($type) {
        'agency_opportunity' => 'opportunities',
        'agency_activity' => 'activities',
        default => throw new CommercialRefusal('pipeline_native_type_unreviewed'),
      };
      foreach ($roots as $root) {
        $revisions = [];
        foreach ($root['revisions'] as $revision) {
          $fields = $this->sourceFields($root, $revision);
          $revisions[] = [
            'revision_id' => $revision['revision_id'],
            'default' => $revision['default'],
            'langcode' => $revision['langcode'],
            'languages' => [$revision['langcode']],
            'fields' => $fields,
          ];
        }
        $source[$key][] = [
          'version' => 1,
          'source_type' => $root['source_type'],
          'id' => $root['id'],
          'uuid' => $root['uuid'],
          'default_revision_id' => $root['default_revision_id'],
          'layout' => $root['source_layout'],
          'revision_count' => count($revisions),
          'revisions' => $revisions,
        ];
      }
    }
    return $source;
  }

  /**
   * Rejects hidden native values before applying retained empty-item shapes.
   */
  private function sourceFields(array $root, array $revision): array {
    $native = $revision['fields'];
    $names = PipelineValues::names($root['source_type']);
    if (array_keys($native) !== array_keys($root['native_layout']['fields'])
      || array_keys($revision['source_shape']) !== array_keys($names)
      || ($native['tenant_uuid'] ?? NULL) !== [['value' => $this->scope['tenant_uuid']]]) {
      throw new CommercialRefusal('pipeline_native_shape_changed');
    }
    $covered = array_fill_keys(array_values($names), TRUE) + ['tenant_uuid' => TRUE];
    if ($this->allowActivityCreatorOwnership && $root['source_type'] === 'crm_activity'
      && (($native['owner_uid'][0]['value'] ?? NULL) !== NULL || ($native['owner_uuid'][0]['value'] ?? NULL) !== NULL)) {
      // New native activities repeat their creator as their owner. The
      // legacy activity stores the same principal once, as its creator.
      $creator = $native['created_by'][0]['target_id'] ?? NULL;
      if (!is_int($creator) || $creator < 1 || $native['owner_uid'] !== [['value' => $creator]]
        || $native['owner_uuid'] !== $native['created_by_uuid']) {
        throw new CommercialRefusal('pipeline_native_reference_changed');
      }
      $covered += ['owner_uid' => TRUE, 'owner_uuid' => TRUE];
    }
    $fields = [];
    foreach ($names as $from => $to) {
      $definition = $root['source_layout']['fields'][$from];
      $items = $native[$to];
      $property = $definition['type'] === 'entity_reference' ? 'target_id' : 'value';
      if ($property === 'target_id') {
        $provider = $definition['settings']['target_type'];
        $items = $this->references($from, $to, $provider, $items, $native, $covered);
      }
      elseif ($from === 'occurred_at') {
        $items = array_map(static fn(array $item): array => ['value' => PipelineValues::utc($item['value'])], $items);
      }
      $fields[$from] = [$revision['langcode'] => PipelineValues::shape($items, $revision['source_shape'][$from], $property)];
    }
    foreach (array_diff_key($native, $covered) as $items) {
      PipelineValues::shape($items, 0, 'value');
    }
    return $fields;
  }

  /**
   * Checks identity companions instead of treating identifiers as authority.
   */
  private function references(string $from, string $to, string $provider, array $items, array $native, array &$covered): array {
    $result = [];
    $companion = match ($from) {
      'owner' => 'owner_uuid',
      'opportunity' => 'opportunity_uuid',
      'revision_user', 'client_user', 'created_by', 'won_client', 'previous_opportunity' => $to . '_uuid',
      default => NULL,
    };
    if ($companion !== NULL) {
      $covered[$companion] = TRUE;
    }
    foreach ($items as $item) {
      $properties = match ($from) {
        'contact' => ['kind', 'target_id', 'target_uuid'],
        'sow_document', 'originating_content' => ['target_id', 'target_type', 'target_uuid'],
        'owner', 'opportunity' => ['value'],
        default => ['target_id'],
      };
      if (!is_array($item) || array_keys($item) !== $properties) {
        throw new CommercialRefusal('pipeline_native_reference_changed');
      }
      $id = $item[in_array($from, ['owner', 'opportunity'], TRUE) ? 'value' : 'target_id'] ?? NULL;
      if ($id !== NULL && (!is_int($id) || $id < 0 || ($id === 0 && $from !== 'revision_user'))) {
        throw new CommercialRefusal('pipeline_native_reference_changed');
      }
      $uuid = $id === NULL || $id === 0 ? NULL : ($this->bindings[$provider][$id] ?? NULL);
      if ($id !== NULL && $id > 0 && $uuid === NULL) {
        throw new CommercialRefusal('pipeline_native_reference_changed');
      }
      if ($from === 'contact' && $id !== NULL) {
        $contact = $this->contacts[$id] ?? NULL;
        if ($contact === NULL || $item !== ['kind' => $contact['kind'], 'target_id' => $id, 'target_uuid' => $uuid]) {
          throw new CommercialRefusal('pipeline_native_reference_changed');
        }
      }
      elseif (in_array($from, ['sow_document', 'originating_content'], TRUE) && $id !== NULL) {
        if ($item !== ['target_id' => $id, 'target_type' => $provider, 'target_uuid' => $uuid]) {
          throw new CommercialRefusal('pipeline_native_reference_changed');
        }
      }
      elseif ($id === NULL && array_filter($item, static fn($value): bool => $value !== NULL) !== []) {
        throw new CommercialRefusal('pipeline_native_reference_changed');
      }
      if ($companion !== NULL && !$this->companionMatches($native[$companion], $uuid)) {
        throw new CommercialRefusal('pipeline_native_reference_changed');
      }
      $result[] = ['target_id' => $id];
    }
    if ($items === [] && $companion !== NULL && !$this->companionMatches($native[$companion], NULL)) {
      throw new CommercialRefusal('pipeline_native_reference_changed');
    }
    return $result;
  }

  /**
   * Missing identities remain empty; an anonymous author acquires no UUID.
   */
  private function companionMatches(array $items, ?string $uuid): bool {
    if ($uuid !== NULL) {
      return $items === [['value' => $uuid]];
    }
    PipelineValues::shape($items, 0, 'value');
    return TRUE;
  }

}
