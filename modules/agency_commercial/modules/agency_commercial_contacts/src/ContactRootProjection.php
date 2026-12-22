<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\ContactFields;
use Drupal\agency_migrate\OperationStorageParticipantInterface;
use Drupal\agency_migrate\RevisionHistorySnapshot;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;

/**
 * Reconstructs migration values from current native rows, never cached inputs.
 *
 * @internal
 */
final class ContactRootProjection {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $manager,
    private readonly ContactProjectionGuardInterface $guard,
    private readonly OrganizationCommerceHistory $commerce,
  ) {}

  /**
   * Reads actual private history through the reviewed structural source map.
   *
   * Compare this result with the trusted preflight before recording lineage.
   * This is not a public read. Use qualified retained mapping for later reads.
   * Claims and the population's verified account map are reconciled separately.
   */
  public function read(array $mapping, string $tenantUuid): array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('contact_projection_transaction_required');
    }
    $transaction = $this->database->startTransaction('agency_contact_projection_' . bin2hex(random_bytes(12)));
    try {
      $this->guard->assertReading($mapping, $tenantUuid);
      $this->assertScope($transaction->name());
      $type = match ($mapping['kind'] ?? NULL) {
        'person' => 'agency_commercial_contact',
        'organization' => 'agency_organization',
        default => throw new \LogicException('contact_projection_mapping_invalid'),
      };
      if (($mapping['type'] ?? NULL) !== $type) {
        throw new \LogicException('contact_projection_mapping_invalid');
      }
      $storage = $this->manager->getStorage($type);
      if (!$storage instanceof SqlEntityStorageInterface || !$storage instanceof OperationStorageParticipantInterface
        || $storage->operationConnection() !== $this->database) {
        throw new \LogicException('contact_projection_storage_unqualified');
      }
      $definition = $this->manager->getDefinition($type);
      $tables = [$definition->getBaseTable(), $definition->getRevisionTable()];
      $tableMap = $storage->getTableMapping();
      if (!$tableMap instanceof DefaultTableMapping || $definition->isTranslatable()
        || array_diff($tableMap->getTableNames(), $tables) !== []) {
        throw new \LogicException('contact_projection_layout_unqualified');
      }
      $before = $this->rows($tables, $mapping['id']);
      [$base, $history] = $before;
      if ($base === FALSE || $base['uuid'] !== $mapping['uuid'] || $base['tenant_uuid'] !== $tenantUuid) {
        throw new \LogicException('contact_projection_identity_changed');
      }
      $key = $mapping['kind'] === 'person' ? 'revisions' : 'commercial_extension';
      $telephone2 = ContactFields::assertLayout($mapping['source_layout']);
      $expected = array_keys($mapping[$key]);
      $actual = array_map('intval', array_keys($history));
      sort($expected, SORT_NUMERIC);
      if ($actual !== $expected || !isset($history[(int) $base['revision_id']])) {
        throw new \LogicException('contact_projection_history_changed');
      }
      // Core reads current values from the base table. Do not hide drift by
      // overlaying the selected revision before checking their shared fields.
      $baseValues = $this->values($tableMap, $tables[0], $base);
      $currentValues = $this->values($tableMap, $tables[1], $history[(int) $base['revision_id']]);
      foreach (array_intersect_key($baseValues, $currentValues) as $name => $value) {
        if ($value !== $currentValues[$name]) {
          throw new \LogicException('contact_projection_current_changed');
        }
      }
      $components = $mapping['kind'] === 'organization' ? $this->componentRows($mapping['uuid']) : [];
      if ($mapping['kind'] === 'organization' && array_diff(array_map('intval', array_keys($components)), $expected) !== []) {
        throw new \LogicException('contact_projection_history_changed');
      }
      $result = $mapping;
      $result['default_revision_id'] = (int) $base['revision_id'];
      $result[$key] = [];
      $derived = $mapping['kind'] === 'person' ? PhoneDerivation::derived($this->database, $mapping['id']) : NULL;
      if ($derived !== NULL && array_diff_key($derived, $history) !== []) {
        throw new \LogicException('contact_projection_history_changed');
      }
      // SQL order establishes the revision set, not the reviewed source order.
      foreach (array_keys($mapping[$key]) as $vid) {
        $row = $history[$vid];
        $values = array_replace($baseValues, $this->values($tableMap, $tables[1], $row));
        $entity = $storage->create($values);
        if (!$entity instanceof ContentEntityInterface || (int) $entity->id() !== $mapping['id']
          || (int) $entity->getRevisionId() !== (int) $vid || $entity->uuid() !== $mapping['uuid']
          || $entity->get('tenant_uuid')->value !== $tenantUuid) {
          throw new \LogicException('contact_projection_identity_changed');
        }
        if ($mapping['kind'] === 'organization') {
          if (!$entity->get('legal_name')->isEmpty()) {
            throw new \LogicException('contact_projection_private_name_disclosed');
          }
          foreach ($mapping['organization'] as $name => $value) {
            if ($entity->get($name)->value !== $value) {
              throw new \LogicException('contact_projection_organization_changed');
            }
          }
          $revision = $this->commerce->read($mapping['uuid'], (int) $vid);
          if ($revision === NULL) {
            throw new \LogicException('contact_projection_commerce_missing');
          }
        }
        else {
          if ($entity->get('person_uuid')->value !== ($mapping['person']['uuid'] ?? NULL)) {
            throw new \LogicException('contact_projection_person_changed');
          }
          $fields = RevisionHistorySnapshot::fields($entity);
          $revision = [
            'revision_id' => (int) $vid,
            'default' => (int) $vid === (int) $base['revision_id'],
            'langcode' => $mapping[$key][$vid]['langcode'],
            'fields' => [],
          ];
          foreach (array_keys($mapping[$key][$vid]['fields']) as $name) {
            if (!isset($fields[$name]) || count($fields[$name]) !== 1) {
              throw new \LogicException('contact_projection_layout_unqualified');
            }
            $revision['fields'][$name] = reset($fields[$name]);
          }
          // A number derived after transfer is not part of the recorded
          // history. Only the exact ledgered value reverts to NULL.
          if (isset($derived[(int) $vid])) {
            if (($revision['fields']['phone'][0]['e164'] ?? NULL) !== $derived[(int) $vid]) {
              throw new \LogicException('contact_projection_history_changed');
            }
            $revision['fields']['phone'][0]['e164'] = NULL;
          }
          // A legacy person was copied into two native columns. Only the
          // added NULL may be removed when recovering the old item shape.
          if (!$telephone2 && $revision['fields']['phone'] !== []) {
            if (($revision['fields']['phone'][0]['e164'] ?? NULL) !== NULL) {
              throw new \LogicException('contact_projection_history_changed');
            }
            unset($revision['fields']['phone'][0]['e164']);
          }
          foreach (['owner', 'client_user', 'revision_user'] as $name) {
            $id = $entity->get($name)->target_id;
            $revision[$name] = $id === NULL ? NULL : [
              'id' => (int) $id,
              'uuid' => $entity->get($name . '_uuid')->value,
            ];
          }
          $id = $entity->get('merged_into_id')->value;
          $revision['merged_into'] = $id === NULL ? NULL : [
            'kind' => $entity->get('merged_into_kind')->value,
            'uuid' => $entity->get('merged_into_uuid')->value,
            'id' => (int) $id,
          ];
          CommerceRevision::encode($mapping['uuid'], $revision);
        }
        $phone = $revision['fields']['phone'][0] ?? NULL;
        if ($phone !== NULL && array_key_exists('e164', $phone) !== $telephone2) {
          throw new \LogicException('contact_projection_layout_unqualified');
        }
        $result[$key][(int) $vid] = $revision;
      }
      $this->guard->assertReading($mapping, $tenantUuid);
      $this->assertScope($transaction->name());
      if ($before !== $this->rows($tables, $mapping['id'])
        || ($derived !== NULL && $derived !== PhoneDerivation::derived($this->database, $mapping['id']))
        || ($mapping['kind'] === 'organization' && $components !== $this->componentRows($mapping['uuid']))) {
        throw new \LogicException('contact_projection_changed');
      }
      TransactionScope::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Reads current rows, including inside an older MySQL repeatable snapshot.
   */
  private function rows(array $tables, int $id): array {
    $base = $this->database->select($tables[0], 'c')->fields('c')->condition('id', $id);
    $base->forUpdate();
    $history = $this->database->select($tables[1], 'r')->fields('r')->condition('id', $id)->orderBy('revision_id');
    $history->forUpdate();
    return [
      $base->execute()->fetchAssoc(),
      $history->execute()->fetchAllAssoc('revision_id', enum_exists(FetchAs::class) ? FetchAs::Associative : \PDO::FETCH_ASSOC),
    ];
  }

  /**
   * Pins all private component rows across every authorization callback.
   */
  private function componentRows(string $uuid): array {
    $query = $this->database->select('agency_organization_commerce', 'c')->fields('c')
      ->condition('organization_uuid', $uuid)->orderBy('revision_id');
    $query->forUpdate();
    return $query->execute()->fetchAllAssoc('revision_id', enum_exists(FetchAs::class) ? FetchAs::Associative : \PDO::FETCH_ASSOC);
  }

  /**
   * Hydrates actual column values through Drupal's registered field types.
   */
  private function values(DefaultTableMapping $mapping, string $table, array $row): array {
    $values = [];
    foreach ($mapping->getFieldNames($table) as $name) {
      $item = [];
      foreach ($mapping->getColumnNames($name) as $property => $column) {
        if (!array_key_exists($column, $row)) {
          throw new \LogicException('contact_projection_layout_unqualified');
        }
        $item[$property] = $row[$column];
      }
      $values[$name] = array_filter($item, static fn($value): bool => $value !== NULL) === [] ? [] : [$item];
    }
    return $values;
  }

  /**
   * Guard and component callbacks cannot end the caller's owned scope.
   */
  private function assertScope(string $name): void {
    $client = $this->database->getClientConnection();
    if (!$this->database->transactionManager()->has($name)
      || !$client instanceof \PDO || !$client->inTransaction()) {
      throw new \LogicException('contact_projection_transaction_lost');
    }
  }

}
