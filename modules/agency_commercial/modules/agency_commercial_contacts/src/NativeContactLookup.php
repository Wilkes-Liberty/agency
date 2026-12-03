<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactEmail;
use Drupal\agency_commercial\NativeCommandScope;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;

/**
 * Internal exact matching across people and current private Organization data.
 *
 * No service or transport is registered. The trusted installation supplies its
 * tenant and current authority assertion. Results are private policy inputs;
 * they do not grant record access, contact consent or an identity association.
 */
final class NativeContactLookup {

  /**
   * Binds the reader to one installation and its current authority guard.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly string $tenantUuid,
    private readonly \Closure $authorize,
  ) {
    if (!Uuid::isValid($tenantUuid)) {
      throw new \InvalidArgumentException('contact_tenant_invalid');
    }
  }

  /**
   * Returns exact restrictions and review hints; never selects a fuzzy match.
   */
  public function lookup(string $email): ?array {
    if (strlen($email) > 1024) {
      throw new \InvalidArgumentException('contact_email_invalid');
    }
    $key = ContactEmail::key($email);
    $hint = ContactEmail::hint($key);
    $scope = new NativeCommandScope($this->database);
    return $scope->run(function () use ($key, $hint, $scope): ?array {
      ($this->authorize)();
      $scope->check();
      $rows = $key === '' ? [] : $this->rows($key, $hint);
      ($this->authorize)();
      $scope->check();
      if ($rows !== ($key === '' ? [] : $this->rows($key, $hint))) {
        throw new \LogicException('contact_selection_changed');
      }
      if (!$rows) {
        return NULL;
      }
      $exact = array_filter($rows, static fn(array $row): bool => $row['email_match_key'] === $key);
      $contact = count($exact) === 1 ? reset($exact) : NULL;
      $hints = [];
      foreach ($rows as $row) {
        if ($contact === NULL || $row['id'] !== $contact['id']) {
          $hints[] = $row['id'];
        }
      }
      sort($hints, SORT_NUMERIC);
      $dnc = $contact !== NULL && $contact['contact_restriction'] === 'do_not_contact';
      $role = $contact !== NULL && $contact['mailbox_kind'] === 'role';
      $linked = $contact !== NULL && $contact['client_user'] !== NULL;
      $allowed = $contact !== NULL && !$hints
        && $contact['contact_restriction'] === 'contact_allowed' && $contact['mailbox_kind'] === 'person';
      return [
        'has_exact' => $exact !== [],
        'contact_id' => $contact['id'] ?? NULL,
        'contact_kind' => $contact['kind'] ?? NULL,
        'contact_uuid' => $contact['uuid'] ?? NULL,
        'revision_id' => $contact['revision_id'] ?? NULL,
        'do_not_contact' => $dnc,
        'role' => $role,
        'portal_linked' => $linked,
        'link_only' => $linked,
        'allow_opportunity' => $contact !== NULL && !$dnc && !$role,
        'allow_marketing' => $contact !== NULL && !$dnc && !$role,
        'contact_allowed' => $allowed,
        'merge_hint' => $hints,
      ];
    });
  }

  /**
   * Current locking reads avoid stale entity caches and MySQL snapshots.
   */
  private function rows(string $key, ?string $hint): array {
    $rows = [];
    foreach (['person' => 'agency_commercial_contact', 'organization' => 'agency_organization'] as $kind => $table) {
      $query = $this->database->select($table, 'r');
      $query->fields('r', ['id', 'uuid', 'revision_id']);
      $query->condition('r.tenant_uuid', $this->tenantUuid);
      $private = $kind === 'organization';
      if ($private) {
        // In this composition every tenant Organization has private commerce.
        // Unavailable custody cannot become an unknown-contact allow decision.
        $current = $this->database->select('agency_organization_commerce', 'p');
        $current->addExpression('1');
        $current->where('p.organization_uuid = o.uuid AND p.revision_id = o.revision_id');
        // An outer locking read does not refresh a MySQL nested snapshot.
        // The existence probe must itself be current and nonblocking.
        $current->forUpdate();
        $missing = $this->database->select('agency_organization', 'o')->fields('o', ['id'])
          ->condition('o.tenant_uuid', $this->tenantUuid)
          ->where('NOT EXISTS (' . (string) $current . ' NOWAIT)')->range(0, 1);
        if ($this->lockedRows($missing)) {
          throw new \LogicException('contact_commerce_unavailable');
        }
        $query->innerJoin('agency_organization_commerce', 'c', 'c.organization_uuid = r.uuid AND c.revision_id = r.revision_id');
      }
      $alias = $private ? 'c' : 'r';
      foreach (['email_match_key', 'email_merge_hint', 'contact_restriction', 'mailbox_kind', 'client_user'] as $field) {
        $column = $private ? $field . ($field === 'client_user' ? '_id' : '_value') : $field;
        $query->addField($alias, $column, $field);
      }
      $emailColumn = $alias . '.email_match_key' . ($private ? '_value' : '');
      $condition = $query->orConditionGroup()->condition($emailColumn, $key);
      if ($hint !== NULL) {
        $condition->condition($alias . '.email_merge_hint' . ($private ? '_value' : ''), $hint);
      }
      $query->condition($condition)->isNull($alias . '.merged_into_id')
        ->isNull($alias . '.merged_into_uuid')->isNull($alias . '.merged_into_kind')
        ->orderBy('r.id')->range(0, 101);
      $count = 0;
      foreach ($this->lockedRows($query) as $row) {
        if (++$count > 100) {
          throw new \LogicException('contact_match_limit_exceeded');
        }
        $row['id'] = (int) $row['id'];
        $row['revision_id'] = (int) $row['revision_id'];
        $row['client_user'] = $row['client_user'] === NULL ? NULL : (int) $row['client_user'];
        $row['kind'] = $kind;
        $other = $private ? 'agency_commercial_contact' : 'agency_organization';
        $collision = $this->database->select($other, 'o')->fields('o', ['id'])->condition('id', $row['id']);
        if ($this->lockedRows($collision) || isset($rows[$row['id']]) || !Uuid::isValid($row['uuid'])) {
          throw new \LogicException('contact_identity_ambiguous');
        }
        $rows[$row['id']] = $row;
      }
    }
    ksort($rows, SORT_NUMERIC);
    return $rows;
  }

  /**
   * Refuses busy records instead of reversing a writer's authority lock order.
   *
   * NOWAIT preserves current reads on both supported engines. A refusal must
   * propagate; callers may retry, but must never substitute an absent match.
   */
  private function lockedRows(SelectInterface $query): array {
    if (!in_array($this->database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \LogicException('contact_match_database_unqualified');
    }
    $query->forUpdate();
    $sql = (string) $query;
    $result = $this->database->query($sql . ' NOWAIT', $query->getArguments());
    if (!$result) {
      throw new \LogicException('contact_match_unavailable');
    }
    $rows = [];
    while ($row = $result->fetchAssoc()) {
      $rows[] = $row;
    }
    return $rows;
  }

}
