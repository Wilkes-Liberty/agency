<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\NativeCommandScope;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Coordinates a reviewed merge without moving original claim custody.
 *
 * The installation supplies current operator and field authorization, a
 * private signer, native guarded record commands and required evidence. All
 * callbacks participate in the same database transaction and never commit it.
 * The selection adapter returns the root and its private contact record.
 */
final class NativeContactMerge {

  public const PREVIEW_FIELDS = [
    'label', 'organization_name', 'email_original', 'email_match_key',
    'mailbox_kind', 'phone', 'contact_restriction', 'client_user',
    'owner', 'source', 'address',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly string $tenantUuid,
    private readonly \Closure $authorize,
    private readonly \Closure $read,
    private readonly \Closure $sign,
    private readonly \Closure $carryRestriction,
    private readonly \Closure $moveReferences,
    private readonly \Closure $retire,
    private readonly \Closure $evidence,
    private readonly \Closure $assertReferencesMoved,
  ) {
    if (!Uuid::isValid($tenantUuid)) {
      throw new \InvalidArgumentException('contact_merge_tenant_invalid');
    }
  }

  /**
   * Loads and signs the exact pair and values the operator is allowed to see.
   */
  public function preview(int $keepId, int $loseId): array {
    $scope = new NativeCommandScope($this->database);
    return $scope->run(function () use ($keepId, $loseId, $scope): array {
      [$keep, $lose] = $this->pair($keepId, $loseId, $scope);
      $this->assertActive($keep, $lose);
      $fields = [];
      foreach (self::PREVIEW_FIELDS as $name) {
        foreach ([$keep, $lose] as $entry) {
          $value = $entry['record']->get($name);
          $fields[$name][] = $name === 'address'
            ? json_encode($value->getValue(), JSON_THROW_ON_ERROR)
            : $value->getString();
        }
      }
      $token = $this->token($keep, $lose);
      $scope->check();
      return ['fields' => $fields, 'token' => $token];
    });
  }

  /**
   * Reparents current references, retains the loser and emits one receipt.
   */
  public function execute(int $keepId, int $loseId, string $token): void {
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
      throw new \InvalidArgumentException('contact_merge_token_invalid');
    }
    $scope = new NativeCommandScope($this->database);
    $scope->run(function () use ($keepId, $loseId, $token, $scope): void {
      [$keep, $lose] = $this->pair($keepId, $loseId, $scope);
      $keepIdentity = $this->identity($keep['root']);
      $loseIdentity = $this->identity($lose['root']);
      if ($this->retiredTo($lose['record'], $keepIdentity, $token)) {
        return;
      }
      $this->assertActive($keep, $lose);
      $before = $this->lockedPair($keepId, $loseId);
      if (!hash_equals($this->token($keep, $lose), $token)) {
        throw new \LogicException('contact_merge_review_changed');
      }
      $scope->check();
      $keepBinding = $this->binding($keep['record']);
      $loseBinding = $this->binding($lose['record']);
      if ($loseBinding !== [NULL, NULL] && $loseBinding !== $keepBinding) {
        throw new \LogicException('contact_merge_client_conflict');
      }
      $mustRestrict = $keep['record']->get('contact_restriction')->value === 'do_not_contact'
        || $lose['record']->get('contact_restriction')->value === 'do_not_contact';
      $expectedKeep = $this->reviewedValues($keep['record']);
      $expectedLose = $this->reviewedValues($lose['record']);
      if ($mustRestrict) {
        $expectedKeep['contact_restriction'] = [['value' => 'do_not_contact']];
      }
      if ($mustRestrict && $keep['record']->get('contact_restriction')->value !== 'do_not_contact') {
        ($this->carryRestriction)($keepIdentity, (int) $keep['root']->getRevisionId());
        $scope->check();
      }
      $proof = ($this->moveReferences)($keepIdentity, $loseIdentity);
      $scope->check();
      ($this->retire)($loseIdentity, (int) $lose['root']->getRevisionId(), $keepIdentity, $token);
      $scope->check();
      $after = $this->lockedPair($keepId, $loseId);
      ($this->evidence)($keepIdentity, $loseIdentity);
      $scope->check();
      [$active, $retired] = $this->pair($keepId, $loseId, $scope);
      if ($this->identity($active['root']) !== $keepIdentity || $this->identity($retired['root']) !== $loseIdentity
        || !$this->retiredTo($retired['record'], $keepIdentity, $token)
        || $this->reviewedValues($active['record']) !== $expectedKeep
        || $this->reviewedValues($retired['record']) !== $expectedLose) {
        throw new \LogicException('contact_merge_changed');
      }
      ($this->assertReferencesMoved)($loseIdentity, $proof);
      $scope->check();
      if ($this->lockedPair($keepId, $loseId) !== $after) {
        throw new \LogicException('contact_merge_changed');
      }
      foreach ([$keepId, $loseId] as $id) {
        $original = $before[$id];
        if ($this->revision($original['identity'], $original['revision']) !== $original['history']) {
          throw new \LogicException('contact_merge_history_changed');
        }
      }
    });
  }

  /**
   * Locks both roots in a fixed order before invoking trusted private readers.
   */
  private function pair(int $keepId, int $loseId, NativeCommandScope $scope): array {
    if ($keepId < 1 || $loseId < 1 || $keepId === $loseId) {
      throw new \InvalidArgumentException('contact_merge_pair_invalid');
    }
    ($this->authorize)();
    $scope->check();
    $roots = $this->lockedPair($keepId, $loseId);
    $pair = [];
    foreach ([$keepId, $loseId] as $id) {
      $entry = ($this->read)($id);
      $scope->check();
      $root = $entry['root'] ?? NULL;
      $record = $entry['record'] ?? NULL;
      if (!$root instanceof ContentEntityInterface || !$record instanceof ContentEntityInterface
        || $this->identity($root) !== $roots[$id]['identity']
        || (int) $root->getRevisionId() !== $roots[$id]['revision']
        || (int) $record->id() !== $id || $record->uuid() !== $root->uuid()
        || (int) $record->getRevisionId() !== $roots[$id]['revision']
        || $record->get('tenant_uuid')->value !== $this->tenantUuid) {
        throw new \LogicException('contact_merge_pair_changed');
      }
      $pair[] = ['root' => $root, 'record' => $record];
    }
    ($this->authorize)();
    $scope->check();
    if ($this->lockedPair($keepId, $loseId) !== $roots) {
      throw new \LogicException('contact_merge_pair_changed');
    }
    return $pair;
  }

  /**
   * Uses current nonblocking reads and detects shared numeric ID conflicts.
   */
  private function lockedPair(int $keepId, int $loseId): array {
    if (!in_array($this->database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \LogicException('contact_merge_database_unqualified');
    }
    $roots = [];
    foreach (['person' => 'agency_commercial_contact', 'organization' => 'agency_organization'] as $kind => $table) {
      $query = $this->database->select($table, 'r')->fields('r')
        ->condition('id', [$keepId, $loseId], 'IN')->orderBy('id');
      foreach ($this->rows($query) as $row) {
        $id = (int) $row['id'];
        if (isset($roots[$id]) || $row['tenant_uuid'] !== $this->tenantUuid || !Uuid::isValid($row['uuid'])) {
          throw new \LogicException('contact_merge_pair_unavailable');
        }
        $roots[$id] = [
          'identity' => ['kind' => $kind, 'id' => $id, 'uuid' => $row['uuid']],
          'revision' => (int) $row['revision_id'],
          'current' => $row,
        ];
      }
    }
    if (count($roots) !== 2) {
      throw new \LogicException('contact_merge_pair_unavailable');
    }
    foreach ($roots as &$root) {
      $root['history'] = $this->revision($root['identity'], $root['revision']);
    }
    return $roots;
  }

  /**
   * Captures the exact predecessor or current private revision rows.
   */
  private function revision(array $identity, int $revision): array {
    $organization = $identity['kind'] === 'organization';
    $table = $organization ? 'agency_organization_revision' : 'agency_commercial_contact_revision';
    $query = $this->database->select($table, 'r')->fields('r')
      ->condition('id', $identity['id'])->condition('revision_id', $revision);
    $root = $this->rows($query)[0] ?? NULL;
    if ($root === NULL) {
      throw new \LogicException('contact_merge_history_unavailable');
    }
    $commerce = NULL;
    if ($organization) {
      $query = $this->database->select('agency_organization_commerce', 'c')->fields('c')
        ->condition('organization_uuid', $identity['uuid'])->condition('revision_id', $revision);
      $commerce = $this->rows($query)[0] ?? NULL;
      if ($commerce === NULL) {
        throw new \LogicException('contact_merge_history_unavailable');
      }
    }
    return [$root, $commerce];
  }

  /**
   * Reads current rows without waiting behind another native writer.
   */
  private function rows(SelectInterface $query): array {
    $query->forUpdate();
    $sql = (string) $query;
    $result = $this->database->query($sql . ' NOWAIT', $query->getArguments());
    if (!$result) {
      throw new \LogicException('contact_merge_pair_unavailable');
    }
    $rows = [];
    while ($row = $result->fetchAssoc()) {
      $rows[] = $row;
    }
    return $rows;
  }

  /**
   * Represents a native root without relying on a numeric alias.
   */
  private function identity(ContentEntityInterface $record): array {
    $kind = match ($record->getEntityTypeId()) {
      'agency_commercial_contact' => 'person',
      'agency_organization' => 'organization',
      default => throw new \LogicException('contact_merge_pair_unavailable'),
    };
    return ['kind' => $kind, 'id' => (int) $record->id(), 'uuid' => $record->uuid()];
  }

  /**
   * Recognizes only the exact durable retirement receipt.
   */
  private function retiredTo(ContentEntityInterface $record, array $target, string $token): bool {
    return (int) $record->get('merged_into_id')->value === $target['id']
      && $record->get('merged_into_kind')->value === $target['kind']
      && $record->get('merged_into_uuid')->value === $target['uuid']
      && hash_equals((string) $record->get('merge_token')->value, $token);
  }

  /**
   * Keeps portal identity attached to its original typed root.
   */
  private function binding(ContentEntityInterface $record): array {
    return [$record->get('client_user')->target_id, $record->get('client_user_uuid')->value];
  }

  /**
   * Excludes merged records or inconsistent edges from a new merge.
   */
  private function assertActive(array ...$pair): void {
    foreach ($pair as $entry) {
      foreach (['merged_into_id', 'merged_into_kind', 'merged_into_uuid', 'merge_token'] as $name) {
        if (!$entry['record']->get($name)->isEmpty()) {
          throw new \LogicException('contact_merge_pair_retired');
        }
      }
    }
  }

  /**
   * Signs the tenant, identities, versions and reviewed field values.
   */
  private function token(array $keep, array $lose): string {
    $proof = [$this->tenantUuid];
    foreach ([$keep, $lose] as $entry) {
      $proof[] = [
        $this->identity($entry['root']),
        (int) $entry['root']->getRevisionId(),
        $this->reviewedValues($entry['record']),
      ];
    }
    $token = ($this->sign)(json_encode($proof, JSON_THROW_ON_ERROR));
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
      throw new \LogicException('contact_merge_signer_unavailable');
    }
    return $token;
  }

  /**
   * Keeps the signed preview and final field checks on the same values.
   */
  private function reviewedValues(ContentEntityInterface $record): array {
    $values = [];
    foreach ([...self::PREVIEW_FIELDS, 'client_user_uuid'] as $name) {
      $values[$name] = $record->get($name)->getValue();
    }
    return $values;
  }

}
