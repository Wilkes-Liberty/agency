<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\PipelineMigration;

use Drupal\agency_commercial\ContactMigration\ContactProjection;
use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Entity\Opportunity;
use Drupal\agency_commercial\Storage\IdentityPreservingStorage;
use Drupal\agency_migrate\SharedIdentityStorage;
use Drupal\agency_commercial\Exception\CommercialRefusal;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\agency_migrate\TransactionBoundary;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * Projects a complete authorized pipeline population without saving records.
 *
 * Requires Agency Migrate. The caller supplies current private authorization,
 * source and reference fingerprints, and writer exclusion through commit.
 * Detached creation invokes callbacks; it is not assumed side-effect free.
 *
 * @internal
 */
final class PipelinePreflight {

  private const TYPES = [
    'opportunities' => ['crm_opportunity', 'agency_opportunity'],
    'activities' => ['crm_activity', 'agency_activity'],
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly \Closure $assertSource,
  ) {}

  /**
   * Qualifies history, occupancy and bindings, then requires an exact inverse.
   *
   * Document revision bindings are independently verified identity-only rows:
   * provider type => entity ID => revision ID => entity UUID. They are not
   * accepted from requests or derived from an unverified source pointer.
   */
  public function project(array $source, ContactProjection $contacts, array $scope, array $occupancy, array $documentRevisions): PipelineProjection {
    $boundary = $this->boundary();
    if (array_keys($source) !== ['host', 'tenant', 'opportunities', 'activities', 'bindings']
      || array_keys($scope) !== ['host', 'tenant', 'tenant_uuid']
      || !is_string($scope['host']) || $scope['host'] === ''
      || !is_string($scope['tenant']) || $scope['tenant'] === ''
      || $source['host'] !== $scope['host'] || $source['tenant'] !== $scope['tenant']
      || !is_string($scope['tenant_uuid']) || !Uuid::isValid($scope['tenant_uuid'])
      || !is_array($source['bindings'])) {
      throw new CommercialRefusal('pipeline_source_scope_invalid');
    }
    $this->assertBindings($source['bindings']);
    $contactSource = $contacts->inverse();
    if ($contactSource['host'] !== $scope['host'] || $contactSource['tenant'] !== $scope['tenant']) {
      throw new CommercialRefusal('pipeline_contact_scope_invalid');
    }
    $contactRoots = [];
    foreach ($contacts->records() as $root) {
      if (!in_array($root['kind'], ['person', 'organization'], TRUE)
        || ($source['bindings']['crm_contact'][$root['id']] ?? $root['uuid']) !== $root['uuid']
        || isset($contactRoots[$root['id']])) {
        throw new CommercialRefusal('pipeline_contact_binding_invalid');
      }
      $contactRoots[$root['id']] = ['id' => $root['id'], 'uuid' => $root['uuid'], 'kind' => $root['kind']];
    }
    ($this->assertSource)($source);
    $boundary();
    $identities = $usedRevisions = $roots = [];
    if (array_keys($occupancy) !== ['agency_opportunity', 'agency_activity']) {
      throw new CommercialRefusal('pipeline_occupancy_unverified');
    }
    foreach (self::TYPES as $key => [$from, $to]) {
      $usedRevisions[$to] = [];
      $roots[$to] = [];
      $occupied = $this->occupancy($occupancy[$to]);
      if (!is_array($source[$key]) || !array_is_list($source[$key])) {
        throw new CommercialRefusal('pipeline_source_history_invalid');
      }
      $uuids = [];
      foreach ($source[$key] as $snapshot) {
        $id = $snapshot['id'] ?? NULL;
        $uuid = $snapshot['uuid'] ?? NULL;
        if (!is_array($snapshot) || ($snapshot['source_type'] ?? NULL) !== $from
          || !is_int($id) || $id < 1 || !is_string($uuid) || !Uuid::isValid($uuid)
          || isset($identities[$from][$id]) || isset($uuids[strtolower($uuid)])
          || isset($occupied['ids'][$id]) || isset($occupied['uuids'][strtolower($uuid)])) {
          throw new CommercialRefusal('pipeline_identity_collision');
        }
        $identities[$from][$id] = $uuid;
        $uuids[strtolower($uuid)] = TRUE;
      }
    }
    foreach (self::TYPES as $key => [$from, $to]) {
      $sourceStorage = $this->entities->getStorage($from);
      $targetStorage = $this->entities->getStorage($to);
      if (!$targetStorage instanceof IdentityPreservingStorage && !$targetStorage instanceof SharedIdentityStorage) {
        throw new CommercialRefusal('pipeline_storage_unqualified');
      }
      $connection = $targetStorage instanceof SharedIdentityStorage
        ? $targetStorage->operationConnection() : $targetStorage->storageConnection();
      if (!$sourceStorage instanceof ContentEntityStorageInterface || $connection !== $this->database
        || $sourceStorage->getEntityTypeId() !== $from || $targetStorage->getEntityTypeId() !== $to) {
        throw new CommercialRefusal('pipeline_storage_unqualified');
      }
      $occupied = $this->occupancy($occupancy[$to]);
      foreach ($source[$key] as $snapshot) {
        $this->assertLayout($from, $snapshot['layout'] ?? []);
        $decoded = RevisionHistorySnapshot::decode($snapshot, $sourceStorage);
        $boundary();
        $root = [
          'source_type' => $from,
          'type' => $to,
          'id' => $snapshot['id'],
          'uuid' => $snapshot['uuid'],
          'default_revision_id' => $snapshot['default_revision_id'],
          'source_layout' => $snapshot['layout'],
          'native_layout' => [],
          'revisions' => [],
        ];
        // decode() sorts by revision ID. Retain the original source order here.
        foreach ($snapshot['revisions'] as $row) {
          $vid = $row['revision_id'];
          if (isset($usedRevisions[$to][$vid]) || isset($occupied['revision_ids'][$vid])) {
            throw new CommercialRefusal('pipeline_revision_collision');
          }
          $usedRevisions[$to][$vid] = TRUE;
          $record = $decoded[$vid];
          $language = $row['langcode'];
          $items = [];
          foreach (RevisionHistorySnapshot::fields($record) as $name => $translations) {
            if (array_keys($translations) !== [$language]) {
              throw new CommercialRefusal('pipeline_source_history_invalid');
            }
            $items[$name] = $translations[$language];
          }
          $values = $this->values($record, $items, $source['bindings'], $contactRoots, $identities, $documentRevisions);
          $probe = $targetStorage->create();
          $boundary();
          if (!$probe instanceof ContentEntityInterface) {
            throw new CommercialRefusal('pipeline_storage_unqualified');
          }
          $this->assertNative($probe, $to);
          $layout = RevisionHistorySnapshot::layout($probe);
          $values += array_fill_keys(array_keys($layout['fields']), []);
          $values['tenant_uuid'] = [['value' => $scope['tenant_uuid']]];
          $native = $targetStorage->create($values);
          $boundary();
          if (!$native instanceof ContentEntityInterface || $native->language()->getId() !== $language) {
            throw new CommercialRefusal('pipeline_native_layout_unreviewed');
          }
          $native->enforceIsNew(FALSE);
          $native->setNewRevision(FALSE);
          $native->set($native->getEntityType()->getKey('revision'), $vid);
          $native->isDefaultRevision($row['default']);
          $nativeFields = [];
          foreach (RevisionHistorySnapshot::fields($native) as $name => $translations) {
            $nativeFields[$name] = $translations[$language];
            // Entity-reference validation may load provider content. Explicit
            // identity bindings qualify those fields; validate scalar capacity.
            if ($native->get($name)->getFieldDefinition()->getType() !== 'entity_reference'
              && $native->get($name)->validate()->count() > 0) {
              throw new CommercialRefusal('pipeline_native_value_invalid');
            }
          }
          $root['native_layout'] = $layout;
          $root['revisions'][$vid] = [
            'revision_id' => $vid,
            'default' => $row['default'],
            'langcode' => $language,
            'source_shape' => array_map(count(...), $items),
            'fields' => $nativeFields,
          ];
        }
        $roots[$to][$snapshot['uuid']] = $root;
      }
    }
    $projection = new PipelineProjection($scope, $roots, $source['bindings'], $contactRoots);
    if ($projection->inverse() !== $source) {
      throw new CommercialRefusal('pipeline_projection_not_lossless');
    }
    ($this->assertSource)($source);
    $boundary();
    return $projection;
  }

  /**
   * Maps source values and independently bound identities without inference.
   */
  private function values(ContentEntityInterface $record, array $items, array $bindings, array $contacts, array $identities, array $documents): array {
    $result = [];
    foreach (PipelineValues::names($record->getEntityTypeId()) as $from => $to) {
      $result[$to] = $items[$from];
      $field = $record->get($from)->getFieldDefinition();
      if ($field->getType() === 'entity_reference') {
        $result[$to] = [];
        $provider = $field->getSetting('target_type');
        foreach ($items[$from] as $item) {
          $id = $item['target_id'];
          if ($id === NULL) {
            // Preserve explicit empty item shapes during reconstruction.
            // The source reader must qualify which shapes are actually stored.
            $properties = match ($from) {
              'contact' => ['kind', 'target_id', 'target_uuid'],
              'sow_document', 'originating_content' => ['target_id', 'target_type', 'target_uuid'],
              'owner', 'opportunity' => ['value'],
              default => ['target_id'],
            };
            $result[$to][] = array_fill_keys($properties, NULL);
            continue;
          }
          if (!is_int($id) || $id < 0 || ($id === 0 && $from !== 'revision_user')) {
            throw new CommercialRefusal('pipeline_reference_unverified');
          }
          $uuid = $id === 0 ? NULL : ($bindings[$provider][$id] ?? NULL);
          if ($id > 0 && $uuid === NULL) {
            throw new CommercialRefusal('pipeline_reference_unverified');
          }
          if ($from === 'contact') {
            if (($contacts[$id]['uuid'] ?? NULL) !== $uuid) {
              throw new CommercialRefusal('pipeline_contact_binding_invalid');
            }
            $result[$to][] = ['kind' => $contacts[$id]['kind'], 'target_id' => $id, 'target_uuid' => $uuid];
          }
          elseif (in_array($from, ['sow_document', 'originating_content'], TRUE)) {
            $result[$to][] = ['target_id' => $id, 'target_type' => $provider, 'target_uuid' => $uuid];
          }
          else {
            if (in_array($from, ['opportunity', 'previous_opportunity'], TRUE)
              && ($identities['crm_opportunity'][$id] ?? NULL) !== $uuid) {
              throw new CommercialRefusal('pipeline_reference_unverified');
            }
            $result[$to][] = [in_array($from, ['owner', 'opportunity'], TRUE) ? 'value' : 'target_id' => $id];
            $companion = match ($from) {
              'owner' => 'owner_uuid', 'opportunity' => 'opportunity_uuid', default => $to . '_uuid',
            };
            $result[$companion] = $uuid === NULL ? [] : [['value' => $uuid]];
          }
        }
      }
      elseif ($from === 'occurred_at') {
        $result[$to] = array_map(static fn(array $item): array => ['value' => PipelineValues::epoch($item['value'])], $items[$from]);
      }
      elseif (in_array($from, ['next_action_at', 'expected_close_date'], TRUE)) {
        foreach ($items[$from] as $item) {
          PipelineValues::assertDate($item['value'], $from === 'expected_close_date');
        }
      }
    }
    $vid = $items['sow_revision'][0]['value'] ?? NULL;
    if ($vid !== NULL) {
      $document = $result['document'][0] ?? NULL;
      if (!is_int($vid) || $vid < 1 || $document === NULL
        || !is_string($document['target_type']) || $document['target_type'] === ''
        || !is_int($document['target_id']) || $document['target_id'] < 1
        || !is_string($document['target_uuid']) || !Uuid::isValid($document['target_uuid'])
        || ($documents[$document['target_type']][$document['target_id']][$vid] ?? NULL) !== $document['target_uuid']) {
        throw new CommercialRefusal('pipeline_document_revision_unverified');
      }
    }
    return $result;
  }

  /**
   * Refuses unknown fields, translations and changed reference semantics.
   */
  private function assertLayout(string $type, array $layout): void {
    if (($layout['translatable'] ?? NULL) !== FALSE || ($layout['revisionable'] ?? NULL) !== TRUE
      || array_keys($layout['fields'] ?? []) !== array_keys(PipelineValues::names($type))) {
      throw new CommercialRefusal('pipeline_source_layout_unreviewed');
    }
    foreach ($layout['fields'] as $name => $field) {
      $expected = match ($name) {
        'id', 'revision_id', 'sow_revision' => 'integer',
        'uuid' => 'uuid', 'revision_default' => 'boolean',
        'created', 'revision_created' => 'created', 'changed' => 'changed',
        'stage', 'source', 'type' => 'list_string',
        'next_action_at', 'expected_close_date', 'occurred_at' => 'datetime',
        'contact', 'owner', 'won_client', 'sow_document', 'previous_opportunity', 'originating_content',
        'revision_user', 'opportunity', 'client_user', 'created_by' => 'entity_reference',
        'summary', 'outcome_reason', 'first_touch', 'converting_touch', 'content_context', 'intake_touch', 'revision_log_message' => 'string_long',
        default => 'string',
      };
      if ($field['type'] !== $expected || $field['cardinality'] !== (in_array($name, ['contact', 'jira_keys'], TRUE) ? -1 : 1)
        || $field['translatable'] !== FALSE
        || $field['revisionable'] !== !in_array($name, ['id', 'uuid', 'revision_id', 'created'], TRUE)) {
        throw new CommercialRefusal('pipeline_source_layout_unreviewed');
      }
      if ($expected === 'entity_reference') {
        $target = match ($name) {
          'contact' => 'crm_contact', 'opportunity', 'previous_opportunity' => 'crm_opportunity',
          'sow_document', 'originating_content' => $field['settings']['target_type'] ?? NULL,
          default => 'user',
        };
        if (!is_string($target) || $target === '' || ($field['settings']['target_type'] ?? NULL) !== $target) {
          throw new CommercialRefusal('pipeline_source_layout_unreviewed');
        }
      }
    }
  }

  /**
   * Refuses altered native classes or fields before constructing copied values.
   */
  private function assertNative(ContentEntityInterface $probe, string $type): void {
    $class = $type === 'agency_opportunity' ? Opportunity::class : Activity::class;
    if (get_class($probe) !== $class || !$probe->getEntityType()->isRevisionable() || $probe->getEntityType()->isTranslatable()) {
      throw new CommercialRefusal('pipeline_native_layout_unreviewed');
    }
    $expected = $class::baseFieldDefinitions($probe->getEntityType());
    // Core adds this metadata field after the entity class returns its fields.
    $expected['revision_default'] = BaseFieldDefinition::create('boolean')
      ->setStorageRequired(TRUE)->setInternal(TRUE)->setTranslatable(FALSE)->setRevisionable(TRUE);
    $actual = $probe->getFieldDefinitions();
    if (array_diff_key($expected, $actual) !== [] || array_diff_key($actual, $expected) !== []) {
      throw new CommercialRefusal('pipeline_native_layout_unreviewed');
    }
    foreach ($expected as $name => $field) {
      $stored = $actual[$name]->getFieldStorageDefinition();
      $target = $field->getFieldStorageDefinition();
      $actualSettings = $stored->getSettings();
      $expectedSettings = $target->getSettings();
      if ($target->getType() === 'boolean') {
        // Core creates distinct translatable objects for presentation labels.
        unset($actualSettings['on_label'], $actualSettings['off_label']);
        unset($expectedSettings['on_label'], $expectedSettings['off_label']);
      }
      if ($actual[$name]->isComputed() || $stored->hasCustomStorage()
        || $stored->getType() !== $target->getType() || $actualSettings !== $expectedSettings
        || $stored->getCardinality() !== $target->getCardinality()
        || $stored->isRevisionable() !== $target->isRevisionable()
        || $stored->isTranslatable() !== $target->isTranslatable()
        || $actual[$name]->isRequired() !== $field->isRequired()) {
        throw new CommercialRefusal('pipeline_native_layout_unreviewed');
      }
    }
  }

  /**
   * Occupancy is checked separately in each destination entity namespace.
   */
  private function occupancy(array $values): array {
    if (array_keys($values) !== ['ids', 'uuids', 'revision_ids']) {
      throw new CommercialRefusal('pipeline_occupancy_unverified');
    }
    $result = [];
    foreach ($values as $key => $items) {
      if (!is_array($items) || !array_is_list($items)) {
        throw new CommercialRefusal('pipeline_occupancy_unverified');
      }
      $result[$key] = [];
      foreach ($items as $value) {
        if ($key === 'uuids' ? (!is_string($value) || !Uuid::isValid($value)) : (!is_int($value) || $value < 1)) {
          throw new CommercialRefusal('pipeline_occupancy_unverified');
        }
        $result[$key][$key === 'uuids' ? strtolower($value) : $value] = TRUE;
      }
    }
    return $result;
  }

  /**
   * Identity maps contain UUIDs only, never provider bodies or instructions.
   */
  private function assertBindings(array $bindings): void {
    foreach ($bindings as $type => $rows) {
      if (!is_string($type) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $type) || !is_array($rows)) {
        throw new CommercialRefusal('pipeline_reference_unverified');
      }
      $seen = [];
      foreach ($rows as $id => $uuid) {
        if (!is_int($id) || $id < 1 || !is_string($uuid) || !Uuid::isValid($uuid) || isset($seen[strtolower($uuid)])) {
          throw new CommercialRefusal('pipeline_reference_unverified');
        }
        $seen[strtolower($uuid)] = TRUE;
      }
    }
  }

  /**
   * Retains the caller's exact connection and managed transaction stack.
   */
  private function boundary(): \Closure {
    $manager = $this->database->transactionManager();
    $client = $this->database->getClientConnection();
    if (!$manager instanceof TransactionManagerBase || !$client instanceof \PDO || !$client->inTransaction() || !$this->database->inTransaction()) {
      throw new CommercialRefusal('pipeline_projection_transaction_required');
    }
    $stack = array_keys(TransactionBoundary::stack($manager));
    return function () use ($manager, $client, $stack): void {
      if ($this->database->transactionManager() !== $manager || $this->database->getClientConnection() !== $client
        || !$client->inTransaction() || array_keys(TransactionBoundary::stack($manager)) !== $stack) {
        throw new CommercialRefusal('pipeline_projection_transaction_changed');
      }
    };
  }

}
