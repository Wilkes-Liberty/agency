<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_data_subject\Exception\DataSubjectRefusal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;

/**
 * Reads and redacts one tenant's commercial contact rows for one person.
 *
 * Reads and writes the current and revision tables directly, in bounded
 * batches, so history is covered and no entity save hook can reintroduce a
 * value. It never logs or returns values except through export().
 */
final class CommercialContactSubjects {

  /**
   * The entity type covered.
   */
  public const ENTITY_TYPE = 'agency_commercial_contact';

  /**
   * Rows read per query.
   */
  public const BATCH_SIZE = 200;

  /**
   * Most contacts one request may locate.
   */
  public const MAX_CONTACTS = 100;

  /**
   * Personal fields redacted by erasure.
   *
   * The label is required, so it becomes REDACTED_LABEL. Every other column of
   * these fields becomes NULL.
   */
  public const PERSONAL_FIELDS = [
    'label',
    'email',
    'email_original',
    'email_merge_hint',
    'email_match_key',
    'phone',
    'address',
    'first_touch',
    'last_touch',
    'revision_log_message',
  ];

  /**
   * Non-personal fields included in an export for context.
   */
  public const CONTEXT_FIELDS = [
    'person_uuid',
    'client_user_uuid',
    'merged_into_id',
    'merged_into_kind',
    'merged_into_uuid',
    'organization_name',
    'mailbox_kind',
    'contact_restriction',
    'source',
    'created',
    'changed',
    'revision_created',
  ];

  /**
   * Replacement for the required name label.
   */
  public const REDACTED_LABEL = '[redacted]';

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Finds the tenant's contacts whose current or past values match.
   *
   * @param string $tenant
   *   Tenant UUID. Rows are scoped by the contact's current tenant.
   * @param string|null $email
   *   Normalized email key, or NULL.
   * @param string|null $e164
   *   E.164 phone number, or NULL.
   * @param string $region
   *   Region used to read stored national-format phones.
   *
   * @return array<int, array<string, mixed>>
   *   Located contacts keyed by ID, in ID order.
   */
  public function locate(string $tenant, ?string $email, ?string $e164, string $region): array {
    $hits = [];
    if ($email !== NULL) {
      $this->locateEmail($tenant, $email, $hits);
    }
    if ($e164 !== NULL) {
      $this->locatePhone($tenant, $e164, $region, $hits);
    }
    $this->followMerges($tenant, $hits);
    ksort($hits, SORT_NUMERIC);
    foreach ($hits as &$hit) {
      $hit['matched_on'] = array_values(array_unique($hit['matched_on']));
      sort($hit['matched_on']);
      $hit['matched_revisions'] = array_values(array_unique($hit['matched_revisions']));
      sort($hit['matched_revisions'], SORT_NUMERIC);
    }
    return $hits;
  }

  /**
   * Lists every revision ID of one contact, oldest first.
   *
   * @return list<int>
   *   Revision IDs.
   */
  public function revisionIds(int $id): array {
    $ids = [];
    $after = 0;
    do {
      $batch = $this->database->select($this->revisionTable(), 'r')
        ->fields('r', ['revision_id'])
        ->condition('r.id', $id)
        ->condition('r.revision_id', $after, '>')
        ->orderBy('r.revision_id')
        ->range(0, self::BATCH_SIZE)
        ->execute()->fetchCol();
      foreach ($batch as $revision) {
        $ids[] = $after = (int) $revision;
      }
    } while (count($batch) === self::BATCH_SIZE);
    return $ids;
  }

  /**
   * Groups located contacts that are linked by a person merge.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param list<int> $ids
   *   Located contact IDs.
   *
   * @return array<int, int>
   *   Cluster root keyed by contact ID.
   */
  public function mergeClusters(string $tenant, array $ids): array {
    $roots = array_combine($ids, $ids);
    if (!$ids) {
      return [];
    }
    $find = static function (int $id) use (&$roots): int {
      while ($roots[$id] !== $id) {
        $id = $roots[$id];
      }
      return $id;
    };
    $rows = $this->database->select($this->baseTable(), 'b')
      ->fields('b', ['id', $this->column('merged_into_id')])
      ->condition('b.' . $this->column('tenant_uuid'), $tenant)
      ->condition('b.' . $this->column('merged_into_kind'), 'person')
      ->condition('b.id', $ids, 'IN')
      ->execute()->fetchAllKeyed();
    foreach ($rows as $source => $target) {
      $source = (int) $source;
      $target = (int) $target;
      if (isset($roots[$target])) {
        $roots[$find($source)] = $find($target);
      }
    }
    foreach ($ids as $id) {
      $roots[$id] = $find($id);
    }
    return $roots;
  }

  /**
   * Returns personal and context values for every revision of one contact.
   *
   * @return list<array<string, mixed>>
   *   One entry per revision, oldest first.
   */
  public function exportRevisions(int $id): array {
    $mapping = $this->mapping();
    $fields = array_merge(self::PERSONAL_FIELDS, self::CONTEXT_FIELDS);
    $table = $this->revisionTable();
    $present = array_intersect($fields, $mapping->getFieldNames($table));
    $revisions = [];
    $after = 0;
    do {
      $query = $this->database->select($table, 'r')
        ->fields('r', ['revision_id'])
        ->condition('r.id', $id)
        ->condition('r.revision_id', $after, '>')
        ->orderBy('r.revision_id')
        ->range(0, self::BATCH_SIZE);
      foreach ($present as $field) {
        foreach ($mapping->getColumnNames($field) as $column) {
          $query->addField('r', $column);
        }
      }
      $rows = $query->execute()->fetchAll(FetchAs::Associative);
      foreach ($rows as $row) {
        $after = (int) $row['revision_id'];
        $values = [];
        foreach ($present as $field) {
          $columns = $mapping->getColumnNames($field);
          if (count($columns) === 1) {
            $values[$field] = $row[reset($columns)];
            continue;
          }
          $value = [];
          foreach ($columns as $property => $column) {
            $value[$property] = $row[$column];
          }
          $values[$field] = array_filter($value, static fn($item): bool => $item !== NULL) ?: NULL;
        }
        $revisions[] = ['revision_id' => $after, 'fields' => $values];
      }
    } while (count($rows) === self::BATCH_SIZE);
    return $revisions;
  }

  /**
   * Returns derived E.164 numbers held for one contact, keyed by revision.
   *
   * @return array<int, string>
   *   Ledger numbers.
   */
  public function ledger(int $id): array {
    return PhoneDerivation::derived($this->database, $id);
  }

  /**
   * Redacts one contact's personal columns in current and revision rows.
   *
   * Must run inside the caller's transaction. Keys, tenant, references, merge
   * links and restrictions are kept, so other records still resolve.
   *
   * @return array{fields: list<string>, revision_ids: list<int>, ledger_rows: int}
   *   What was redacted, without values.
   */
  public function redact(string $tenant, int $id): array {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Redaction must share the receipt transaction.');
    }
    $base = $this->baseTable();
    $revision = $this->revisionTable();
    $redacted = [];
    $changed = $this->database->update($base)
      ->fields($this->redactionValues($base, $redacted))
      ->condition('id', $id)
      ->condition($this->column('tenant_uuid'), $tenant)
      ->execute();
    if ($changed !== 1) {
      throw new DataSubjectRefusal('erasure_incomplete');
    }
    $revisionIds = $this->revisionIds($id);
    $values = $this->redactionValues($revision, $redacted);
    foreach (array_chunk($revisionIds, self::BATCH_SIZE) as $batch) {
      $this->database->update($revision)
        ->fields($values)
        ->condition('id', $id)
        ->condition('revision_id', $batch, 'IN')
        ->execute();
    }
    $ledger = count($this->ledger($id));
    PhoneDerivation::forget($this->database, $id);
    $fields = array_keys($redacted);
    sort($fields);
    return ['fields' => $fields, 'revision_ids' => $revisionIds, 'ledger_rows' => $ledger];
  }

  /**
   * Counts personal values still present for one contact.
   */
  public function remainingValues(int $id): int {
    $mapping = $this->mapping();
    $remaining = 0;
    foreach ([$this->baseTable(), $this->revisionTable()] as $table) {
      $query = $this->database->select($table, 't')->condition('t.id', $id);
      $group = $query->orConditionGroup();
      foreach (array_intersect(self::PERSONAL_FIELDS, $mapping->getFieldNames($table)) as $field) {
        foreach ($mapping->getColumnNames($field) as $column) {
          if ($field === 'label') {
            $group->condition('t.' . $column, self::REDACTED_LABEL, '<>');
          }
          else {
            $group->isNotNull('t.' . $column);
          }
        }
      }
      $remaining += (int) $query->condition($group)->countQuery()->execute()->fetchField();
    }
    return $remaining + count($this->ledger($id));
  }

  /**
   * Builds redaction values for the personal columns stored in one table.
   *
   * @param string $table
   *   Table name.
   * @param array<string, true> $redacted
   *   Collects redacted field names.
   *
   * @return array<string, string|null>
   *   Column values.
   */
  private function redactionValues(string $table, array &$redacted): array {
    $mapping = $this->mapping();
    $values = [];
    foreach (array_intersect(self::PERSONAL_FIELDS, $mapping->getFieldNames($table)) as $field) {
      $redacted[$field] = TRUE;
      foreach ($mapping->getColumnNames($field) as $column) {
        $values[$column] = $field === 'label' ? self::REDACTED_LABEL : NULL;
      }
    }
    return $values;
  }

  /**
   * Matches the normalized email key on current and past rows.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param string $email
   *   Normalized email key.
   * @param array<int, array<string, mixed>> $hits
   *   Collected hits.
   */
  private function locateEmail(string $tenant, string $email, array &$hits): void {
    $columns = [];
    foreach (['email_match_key', 'email', 'email_original'] as $field) {
      $columns[] = $this->column($field);
    }
    $this->scan($tenant, $columns, function (array $row) use ($email, &$hits): void {
      foreach ($row as $key => $value) {
        if (str_starts_with($key, 'v_') && is_string($value) && $value !== ''
          && self::emailKey($value) === $email) {
          $this->hit($hits, $row, 'email');
          return;
        }
      }
    }, function ($query, string $alias) use ($columns): void {
      // Read every stored address and compare in PHP. SQL trimming, case
      // folding and Unicode normalization differ by engine and would miss
      // rows that erasure must reach.
      $group = $query->orConditionGroup();
      foreach ($columns as $column) {
        $group->isNotNull($alias . '.' . $column);
      }
      $query->condition($group);
    });
  }

  /**
   * Normalizes a stored address the way requests are normalized.
   */
  private static function emailKey(string $value): string {
    $value = preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $value) ?? $value;
    $nfc = \Normalizer::normalize($value, \Normalizer::FORM_C);
    return mb_strtolower($nfc === FALSE ? $value : $nfc);
  }

  /**
   * Matches stored phones that read as the given E.164 number.
   *
   * Rows with a stored E.164 value match in SQL. Rows without one, such as
   * older revisions kept as received, are read with the site region in PHP,
   * in bounded batches.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param string $e164
   *   E.164 number.
   * @param string $region
   *   Region for national-format values.
   * @param array<int, array<string, mixed>> $hits
   *   Collected hits.
   */
  private function locatePhone(string $tenant, string $e164, string $region, array &$hits): void {
    $columns = $this->mapping()->getColumnNames('phone');
    $value = $columns['value'] ?? NULL;
    if ($value === NULL) {
      throw new DataSubjectRefusal('storage_unavailable');
    }
    $e164Column = $columns['e164'] ?? NULL;
    $scan = array_values(array_filter([$value, $e164Column]));
    $this->scan($tenant, $scan, function (array $row) use ($e164, $region, &$hits): void {
      $stored = $row['v_1'] ?? NULL;
      $raw = $row['v_0'] ?? NULL;
      if ($stored === $e164
        || (is_string($raw) && $raw !== '' && PhoneDerivation::normalize($raw, $region) === $e164)) {
        $this->hit($hits, $row, 'phone');
      }
    }, function ($query, string $alias) use ($value, $e164Column, $e164): void {
      $query->isNotNull($alias . '.' . $value);
      if ($e164Column !== NULL) {
        $query->condition($query->orConditionGroup()
          ->condition($alias . '.' . $e164Column, $e164)
          ->isNull($alias . '.' . $e164Column));
      }
    });
    if (!$this->database->schema()->tableExists(PhoneDerivation::TABLE)) {
      return;
    }
    $ledger = $this->database->select(PhoneDerivation::TABLE, 'd');
    $ledger->innerJoin($this->baseTable(), 'b', 'b.id = d.id');
    $ledger->fields('d', ['id', 'revision_id'])
      ->condition('d.e164', $e164)
      ->condition('b.' . $this->column('tenant_uuid'), $tenant)
      ->addField('b', 'uuid');
    $ledger->addField('b', 'revision_id', 'current_revision_id');
    $limit = self::MAX_CONTACTS * 10;
    $ledger->orderBy('d.id')->orderBy('d.revision_id')->range(0, $limit + 1);
    $rows = $ledger->execute()->fetchAll(FetchAs::Associative);
    if (count($rows) > $limit) {
      throw new DataSubjectRefusal('match_limit_exceeded');
    }
    foreach ($rows as $row) {
      $this->hit($hits, $row, 'phone');
    }
  }

  /**
   * Scans the tenant's current and revision rows in bounded batches.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param list<string> $columns
   *   Columns exposed to the matcher as v_0, v_1 ...
   * @param \Closure $match
   *   Receives each row.
   * @param \Closure $filter
   *   Adds SQL conditions for the scanned table alias.
   */
  private function scan(string $tenant, array $columns, \Closure $match, \Closure $filter): void {
    $tenantColumn = $this->column('tenant_uuid');
    foreach (['current' => $this->baseTable(), 'revision' => $this->revisionTable()] as $kind => $table) {
      $after = 0;
      do {
        $query = $this->database->select($table, 'r');
        $query->fields('r', ['id', 'revision_id']);
        if ($kind === 'revision') {
          $query->innerJoin($this->baseTable(), 'b', 'b.id = r.id');
          $query->addField('b', 'uuid');
          $query->addField('b', 'revision_id', 'current_revision_id');
          $query->condition('b.' . $tenantColumn, $tenant);
        }
        else {
          $query->addField('r', 'uuid');
          $query->addField('r', 'revision_id', 'current_revision_id');
          $query->condition('r.' . $tenantColumn, $tenant);
        }
        foreach ($columns as $index => $column) {
          $query->addField('r', $column, 'v_' . $index);
        }
        $filter($query, 'r');
        $query->condition('r.revision_id', $after, '>')
          ->orderBy('r.revision_id')
          ->range(0, self::BATCH_SIZE);
        $rows = $query->execute()->fetchAll(FetchAs::Associative);
        foreach ($rows as $row) {
          $after = (int) $row['revision_id'];
          $match($row);
        }
      } while (count($rows) === self::BATCH_SIZE);
    }
  }

  /**
   * Adds contacts merged into or from a located person contact.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param array<int, array<string, mixed>> $hits
   *   Collected hits.
   */
  private function followMerges(string $tenant, array &$hits): void {
    $base = $this->baseTable();
    $tenantColumn = $this->column('tenant_uuid');
    $idColumn = $this->column('merged_into_id');
    $kindColumn = $this->column('merged_into_kind');
    for ($round = 0; $round < 10 && $hits; $round++) {
      $known = array_keys($hits);
      $added = FALSE;
      // Sources merged into a located contact.
      $sources = $this->database->select($base, 'b')
        ->fields('b', ['id', 'uuid', 'revision_id'])
        ->condition('b.' . $tenantColumn, $tenant)
        ->condition('b.' . $kindColumn, 'person')
        ->condition('b.' . $idColumn, $known, 'IN')
        ->condition('b.id', $known, 'NOT IN')
        ->orderBy('b.id')
        ->range(0, self::MAX_CONTACTS + 1)
        ->execute()->fetchAll(FetchAs::Associative);
      // Person targets a located contact was merged into.
      $targets = $this->database->select($base, 'b')
        ->fields('b', [$idColumn])
        ->condition('b.' . $tenantColumn, $tenant)
        ->condition('b.' . $kindColumn, 'person')
        ->condition('b.id', $known, 'IN')
        ->execute()->fetchCol();
      $targetRows = [];
      $targets = array_diff(array_map('intval', array_filter($targets)), $known);
      if ($targets) {
        $targetRows = $this->database->select($base, 'b')
          ->fields('b', ['id', 'uuid', 'revision_id'])
          ->condition('b.' . $tenantColumn, $tenant)
          ->condition('b.id', $targets, 'IN')
          ->orderBy('b.id')
          ->execute()->fetchAll(FetchAs::Associative);
      }
      foreach (array_merge($sources, $targetRows) as $row) {
        $row['current_revision_id'] = $row['revision_id'];
        $row['revision_id'] = NULL;
        $this->hit($hits, $row, 'merge');
        $added = TRUE;
      }
      if (!$added) {
        return;
      }
    }
  }

  /**
   * Records one matching row.
   *
   * @param array<int, array<string, mixed>> $hits
   *   Collected hits.
   * @param array<string, mixed> $row
   *   Row with id, uuid, current_revision_id and optional revision_id.
   * @param string $matched
   *   What matched: email, phone or merge.
   */
  private function hit(array &$hits, array $row, string $matched): void {
    $id = (int) $row['id'];
    if (!isset($hits[$id])) {
      if (count($hits) >= self::MAX_CONTACTS) {
        throw new DataSubjectRefusal('match_limit_exceeded');
      }
      $hits[$id] = [
        'id' => $id,
        'uuid' => (string) $row['uuid'],
        'revision_id' => (int) $row['current_revision_id'],
        'matched_on' => [],
        'matched_revisions' => [],
      ];
    }
    $hits[$id]['matched_on'][] = $matched;
    if (isset($row['revision_id'])) {
      $hits[$id]['matched_revisions'][] = (int) $row['revision_id'];
    }
  }

  /**
   * Returns the single column storing a single-property field.
   */
  private function column(string $field): string {
    $columns = $this->mapping()->getColumnNames($field);
    if (count($columns) !== 1) {
      throw new DataSubjectRefusal('storage_unavailable');
    }
    return (string) reset($columns);
  }

  /**
   * Returns the contact table mapping.
   */
  private function mapping(): DefaultTableMapping {
    $storage = $this->entityTypeManager->getStorage(self::ENTITY_TYPE);
    $mapping = $storage instanceof SqlEntityStorageInterface ? $storage->getTableMapping() : NULL;
    if (!$mapping instanceof DefaultTableMapping) {
      throw new DataSubjectRefusal('storage_unavailable');
    }
    return $mapping;
  }

  /**
   * Returns the current-row table.
   */
  private function baseTable(): string {
    return (string) $this->mapping()->getBaseTable();
  }

  /**
   * Returns the revision table.
   */
  private function revisionTable(): string {
    $table = $this->mapping()->getRevisionTable();
    if (!is_string($table)) {
      throw new DataSubjectRefusal('storage_unavailable');
    }
    return $table;
  }

}
