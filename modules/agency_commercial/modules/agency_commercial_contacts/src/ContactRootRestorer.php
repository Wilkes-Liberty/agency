<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_migrate\OperationStorageParticipantInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;

/**
 * Restores preflighted roots without allocating or rewriting source identities.
 *
 * This is the root portion of a qualified copier. The caller's transaction
 * must also retain Organization commerce history, claims, lineage and inverse
 * reconciliation. This helper never changes domain authority or source rows.
 */
final class ContactRootRestorer {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $manager,
    private readonly ContactRestorationGuardInterface $guard,
  ) {}

  /**
   * Restores exact revisions, accepting only identical existing SQL rows.
   *
   * Requires an enclosing copier transaction. Returns TRUE if rows were added.
   */
  public function restore(array $root, string $tenantUuid): bool {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('contact_restoration_transaction_required');
    }
    $transaction = $this->database->startTransaction('agency_contact_restore_' . bin2hex(random_bytes(12)));
    $storage = NULL;
    try {
      $this->guard->assertRestoring($root, $tenantUuid);
      $this->assertScope($transaction->name());
      if (!Uuid::isValid($tenantUuid) || !Uuid::isValid($root['uuid'] ?? '')
        || !is_int($root['id'] ?? NULL) || $root['id'] < 1
        || !is_int($root['default_revision_id'] ?? NULL)) {
        throw new \LogicException('contact_restoration_identity_invalid');
      }
      $type = match ($root['kind'] ?? NULL) {
        'person' => 'agency_commercial_contact',
        'organization' => 'agency_organization',
        default => throw new \LogicException('contact_restoration_kind_invalid'),
      };
      if (($root['type'] ?? NULL) !== $type) {
        throw new \LogicException('contact_restoration_kind_invalid');
      }
      $storage = $this->manager->getStorage($type);
      if (!$storage instanceof SqlEntityStorageInterface || !$storage instanceof OperationStorageParticipantInterface
        || $storage->operationConnection() !== $this->database) {
        throw new \LogicException('contact_restoration_storage_unqualified');
      }
      $definition = $this->manager->getDefinition($type);
      $tables = [$definition->getBaseTable(), $definition->getRevisionTable()];
      $mapping = $storage->getTableMapping();
      if (!$mapping instanceof DefaultTableMapping || $definition->isTranslatable()
        || array_diff($mapping->getTableNames(), $tables) !== []) {
        throw new \LogicException('contact_restoration_layout_unqualified');
      }
      $history = $root[$root['kind'] === 'person' ? 'revisions' : 'commercial_extension'] ?? NULL;
      if (!is_array($history) || $history === [] || !isset($history[$root['default_revision_id']])) {
        throw new \LogicException('contact_restoration_history_invalid');
      }
      $expected = [];
      foreach ($history as $vid => $revision) {
        // Validate the complete typed source projection, even for root-only
        // Organization values. Private labels never become display/legal names.
        CommerceRevision::encode($root['uuid'], $revision);
        if ($vid !== $revision['revision_id'] || $revision['default'] !== ($vid === $root['default_revision_id'])) {
          throw new \LogicException('contact_restoration_history_invalid');
        }
        $entity = $storage->create($this->values($root, $revision, $tenantUuid));
        if (!$entity instanceof ContentEntityInterface) {
          throw new \LogicException('contact_restoration_storage_unqualified');
        }
        $expected[$tables[1]][$vid] = $this->row($entity, $mapping, $tables[1]);
        if ($revision['default']) {
          $expected[$tables[0]][$root['id']] = $this->row($entity, $mapping, $tables[0]);
        }
      }
      // Check all identity conflicts before the first write, including UUID
      // occupants and target-only retained revisions.
      $query = $this->database->select($tables[0], 'r')->fields('r')
        ->condition('uuid', $root['uuid']);
      $query->forUpdate();
      $occupied = $query->execute()->fetchAssoc();
      if ($occupied !== FALSE && (int) $occupied['id'] !== $root['id']) {
        throw new \LogicException('contact_restoration_conflict');
      }
      $query = $this->database->select($tables[1], 'r')->fields('r', ['revision_id'])->condition('id', $root['id']);
      $query->forUpdate();
      if (array_diff(array_map('intval', $query->execute()->fetchCol()), array_keys($history)) !== []) {
        throw new \LogicException('contact_restoration_conflict');
      }
      $this->assertSharedIdentity($root, array_keys($history));
      $missing = [];
      foreach ($expected as $table => $rows) {
        $key = $table === $tables[0] ? 'id' : 'revision_id';
        foreach ($rows as $id => $row) {
          $actual = $this->stored($table, $key, $id);
          if ($actual === NULL) {
            $missing[$table][$id] = $row;
          }
          elseif (!$this->same($actual, $row)) {
            throw new \LogicException('contact_restoration_conflict');
          }
        }
      }
      foreach ($missing as $table => $rows) {
        foreach ($rows as $row) {
          $this->database->insert($table)->fields($row)->execute();
        }
      }
      if ($missing !== []) {
        $this->guard->recordEvidence($root, $tenantUuid);
      }
      $this->guard->assertRestoring($root, $tenantUuid);
      $this->assertScope($transaction->name());
      $this->assertSharedIdentity($root, array_keys($history));
      foreach ($expected as $table => $rows) {
        $key = $table === $tables[0] ? 'id' : 'revision_id';
        foreach ($rows as $id => $row) {
          if (!$this->same($this->stored($table, $key, $id), $row)) {
            throw new \LogicException('contact_restoration_changed');
          }
        }
      }
      $query = $this->database->select($tables[1], 'r')->fields('r', ['revision_id'])->condition('id', $root['id']);
      $query->forUpdate();
      $actualIds = array_map('intval', $query->execute()->fetchCol());
      $expectedIds = array_keys($history);
      sort($actualIds, SORT_NUMERIC);
      sort($expectedIds, SORT_NUMERIC);
      if ($actualIds !== $expectedIds) {
        throw new \LogicException('contact_restoration_changed');
      }
      $this->assertScope($transaction->name());
      TransactionScope::commit($transaction);
      return $missing !== [];
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
    finally {
      $storage?->resetCache();
    }
  }

  /**
   * Keeps both contact populations inside the one reviewed identity space.
   */
  private function assertSharedIdentity(array $root, array $revisionIds): void {
    $other = $root['kind'] === 'person' ? 'agency_organization' : 'agency_commercial_contact';
    $query = $this->database->select($other, 'r')->fields('r', ['id']);
    $query->condition($query->orConditionGroup()->condition('id', $root['id'])->condition('uuid', $root['uuid']));
    $query->forUpdate();
    if ($query->range(0, 1)->execute()->fetchField() !== FALSE) {
      throw new \LogicException('contact_restoration_conflict');
    }
    $query = $this->database->select($other . '_revision', 'r')->fields('r', ['revision_id'])
      ->condition('revision_id', $revisionIds, 'IN');
    $query->forUpdate();
    if ($query->range(0, 1)->execute()->fetchField() !== FALSE) {
      throw new \LogicException('contact_restoration_conflict');
    }
  }

  /**
   * Refuses a guard that ended the copier's owned transaction scope.
   */
  private function assertScope(string $name): void {
    $client = $this->database->getClientConnection();
    if (!$this->database->transactionManager()->has($name)
      || !$client instanceof \PDO || !$client->inTransaction()) {
      throw new \LogicException('contact_restoration_transaction_lost');
    }
  }

  /**
   * Maps only reviewed values onto the registered target fields.
   */
  private function values(array $root, array $revision, string $tenant): array {
    $values = [
      'id' => $root['id'],
      'uuid' => $root['uuid'],
      'revision_id' => $revision['revision_id'],
      'tenant_uuid' => $tenant,
    ];
    if ($root['kind'] === 'person') {
      $values += $revision['fields'];
      $values['person_uuid'] = $root['person']['uuid'] ?? NULL;
      foreach (['owner', 'client_user', 'revision_user'] as $name) {
        $values[$name] = $revision[$name] === NULL ? [] : [['target_id' => $revision[$name]['id']]];
        $values[$name . '_uuid'] = $revision[$name]['uuid'] ?? NULL;
      }
      foreach (['id', 'uuid', 'kind'] as $part) {
        $values['merged_into_' . $part] = $revision['merged_into'][$part] ?? NULL;
      }
    }
    else {
      $values += $root['organization'];
      $values['legal_name'] = NULL;
      foreach (['created', 'changed', 'revision_created', 'revision_default', 'revision_log_message'] as $name) {
        $values[$name] = $revision['fields'][$name];
      }
      $values['revision_user'] = $revision['revision_user'] === NULL ? [] : [['target_id' => $revision['revision_user']['id']]];
    }
    return $values;
  }

  /**
   * Uses Drupal's actual registered columns, with no assumed address layout.
   */
  private function row(ContentEntityInterface $entity, DefaultTableMapping $mapping, string $table): array {
    $row = [];
    foreach ($mapping->getFieldNames($table) as $name) {
      $items = $entity->get($name)->getValue();
      if (count($items) > 1) {
        throw new \LogicException('contact_restoration_layout_unqualified');
      }
      foreach ($mapping->getColumnNames($name) as $property => $column) {
        $value = $items[0][$property] ?? NULL;
        if ($value !== NULL && !is_scalar($value)) {
          throw new \LogicException('contact_restoration_layout_unqualified');
        }
        $row[$column] = is_bool($value) ? (int) $value : $value;
      }
    }
    if (array_diff($mapping->getAllColumns($table), array_keys($row)) !== []) {
      throw new \LogicException('contact_restoration_layout_unqualified');
    }
    return $row;
  }

  /**
   * Reads current SQL, including in a caller's older MySQL snapshot.
   */
  private function stored(string $table, string $key, int $id): ?array {
    $query = $this->database->select($table, 'r')->fields('r')->condition($key, $id);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    return $row === FALSE ? NULL : $row;
  }

  /**
   * SQL drivers may return integers as strings; all other bytes stay exact.
   */
  private function same(?array $actual, array $expected): bool {
    if ($actual === NULL || array_diff_key($actual, $expected) || array_diff_key($expected, $actual)) {
      return FALSE;
    }
    foreach ($expected as $key => $value) {
      if (is_int($value) ? (string) $actual[$key] !== (string) $value : $actual[$key] !== $value) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
