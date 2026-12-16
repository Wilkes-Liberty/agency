<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Indexed statement reads retain all grouped work authorization.
 */
trait TimeStatementReads {

  /**
   * Exact membership snapshots checked after required callbacks.
   *
   * @var array<string, array{string, string, array}>
   */
  private array $statementMembershipChecks = [];

  /**
   * Lists bounded newest-first statements containing the selected engagement.
   */
  public function listStatements(int $engagement, int $before = 0, int $limit = 25): array {
    $this->readPage($before, $limit);
    return $this->timeRead('publish', fn(TimeActor $actor): array => $this->statementPage($actor, $engagement, $before, $limit));
  }

  /**
   * Collects statements after checking every included engagement.
   */
  private function statementPage(TimeActor $actor, int $engagement, int $before, int $limit): array {
    $work = $this->workForRead($engagement, $actor, 'reviewer');
    $query = $this->database->select('agency_statement', 's')->fields('s', ['id']);
    $query->innerJoin('agency_time_statement_work', 'm', 'm.statement_uuid = s.uuid AND m.tenant_uuid = s.tenant_uuid');
    $query->condition('s.tenant_uuid', $actor->tenant)->condition('m.engagement_uuid', $work->uuid())
      ->orderBy('s.id', 'DESC')->range(0, $limit);
    if ($before > 0) {
      $query->condition('s.id', $before, '<');
    }
    $result = [];
    foreach ($query->execute()->fetchCol() as $id) {
      $record = $this->load('agency_statement', (int) $id, $actor);
      $this->statementAuthority($record, $actor);
      $this->assertTimeFields($record, ['id', 'uuid', 'revision_id', 'created'], $actor);
      $result[] = $this->receipt($record) + ['created' => (int) $record->get('created')->value];
    }
    $this->workForRead($engagement, $actor, 'reviewer');
    return $result;
  }

  /**
   * Writes the closed derived membership within the statement transaction.
   */
  private function indexStatement(TimeRecord $record): void {
    $rows = $this->statementRows($record);
    foreach ($rows as $row) {
      $this->database->insert('agency_time_statement_work')->fields($row)->execute();
    }
    $this->statementMembershipChecks[$record->uuid()] = [
      $record->get('tenant_uuid')->value, $record->uuid(), $rows,
    ];
  }

  /**
   * Refuses missing, extra or changed index rows before projecting a statement.
   */
  private function checkStatementMembership(TimeRecord $record): void {
    $tenant = $record->get('tenant_uuid')->value;
    $rows = $this->statementRows($record);
    if ($this->storedStatementMembership($tenant, $record->uuid()) !== $rows) {
      throw new ConflictHttpException('Retained statement membership changed.');
    }
    $this->statementMembershipChecks[$record->uuid()] ??= [$tenant, $record->uuid(), $rows];
  }

  /**
   * Derives the same closed membership during issuance, reads and upgrade.
   */
  private function statementRows(TimeRecord $record): array {
    $values = [];
    foreach (['tenant_uuid', 'uuid', 'organization_uuid', 'status', 'body', 'engagement_uuids'] as $field) {
      $values[$field] = $record->get($field)->value;
    }
    return TimeStatementMembership::rows($this->database, $values);
  }

  /**
   * Reads deterministic current membership while the time mutex is held.
   */
  private function storedStatementMembership(string $tenant, string $statement): array {
    $rows = $this->database->select('agency_time_statement_work', 'm')->fields('m')
      ->condition('tenant_uuid', $tenant)->condition('statement_uuid', $statement)
      ->orderBy('engagement_uuid')->execute()->fetchAll();
    return array_map(static fn(object $row): array => (array) $row, $rows);
  }

  /**
   * Required callbacks cannot replace inspected or newly written membership.
   */
  private function assertStatementMembershipChecks(): void {
    foreach ($this->statementMembershipChecks as [$tenant, $statement, $rows]) {
      if ($this->storedStatementMembership($tenant, $statement) !== $rows) {
        throw new ConflictHttpException('Statement membership changed during required callbacks.');
      }
    }
  }

}
