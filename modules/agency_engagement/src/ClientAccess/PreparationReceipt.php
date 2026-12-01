<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\Core\Database\Connection;

/**
 * Keeps the original retry identity when a draft replaces its context digest.
 *
 * @internal
 */
final class PreparationReceipt {

  /**
   * Uses the installed outbox on the caller's locked request transaction.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly string $table,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
      throw new \InvalidArgumentException('Invalid preparation receipt table.');
    }
  }

  /**
   * Captures the original identity before the first context replacement.
   *
   * The caller holds the request lock and owns the shared transaction. A later
   * revision cannot fabricate a missing original receipt from its new digest.
   */
  public function preserve(array $request): void {
    if ($this->stored($request) !== NULL) {
      return;
    }
    if ((int) $request['revision'] !== 1 || $request['state'] !== 'needs_context') {
      throw new \DomainException('The original preparation identity is unavailable.');
    }
    $this->capture($request);
  }

  /**
   * Preserves a direct preparation before replacing its retained context.
   *
   * Caller owns the request lock and history transaction. Earlier replacement
   * history supplies the original direct identity on pre-receipt installations.
   * An associated inbox request must already have its association receipt.
   */
  public function preserveBeforeReplacement(array $request, string $historyTable): void {
    if ($this->stored($request) !== NULL) {
      return;
    }
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $historyTable)) {
      throw new \InvalidArgumentException('Invalid preparation history table.');
    }
    $query = $this->database->select($historyTable, 'h')->fields('h', ['previous_request']);
    $query->condition('request_id', $request['id'])->orderBy('revision')->range(0, 1)->forUpdate();
    $history = $query->execute()->fetchField();
    $original = $history === FALSE ? $request : json_decode($history, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($original) || ($original['id'] ?? NULL) !== $request['id']
      || ($original['key_hash'] ?? NULL) !== $request['key_hash']
      || !is_string($original['payload'] ?? NULL) || !is_string($original['digest'] ?? NULL)) {
      throw new \DomainException('Original preparation history is unavailable.');
    }
    $payload = json_decode($original['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($payload) || !in_array($payload['origin'] ?? NULL, ['manual', 'crm_followup'], TRUE)
      || !hash_equals($original['digest'], hash('sha256', $original['payload']))) {
      throw new \DomainException('Original direct preparation identity is unavailable.');
    }
    $this->capture($original);
  }

  /**
   * Writes only the validated original retry metadata, not private context.
   */
  private function capture(array $request): void {
    $identity = $this->identity($request);
    $this->database->insert($this->table)->fields([
      'id' => $this->id($request),
      'request_id' => $request['id'],
      'kind' => 'preparation_receipt',
      'state' => 'observed',
      'payload' => json_encode($identity, JSON_THROW_ON_ERROR),
    ])->execute();
  }

  /**
   * Uses the immutable receipt when present, otherwise the retained identity.
   */
  public function original(array $request): array {
    return $this->stored($request) ?? $this->identity($request);
  }

  /**
   * Refuses a corrupt or substituted reserved receipt instead of falling back.
   */
  private function stored(array $request): ?array {
    $query = $this->database->select($this->table, 'o')->fields('o');
    $query->condition('id', $this->id($request))->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $value = json_decode($row['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    if ($row['request_id'] !== $request['id'] || $row['kind'] !== 'preparation_receipt'
      || $row['state'] !== 'observed' || !is_array($value)
      || array_keys($value) !== ['key_hash', 'digest', 'requester']
      || $value['key_hash'] !== $request['key_hash'] || !is_string($value['digest'])
      || !preg_match('/^[a-f0-9]{64}$/D', $value['digest'])
      || !is_int($value['requester']) || $value['requester'] < 1) {
      throw new \DomainException('Invalid original preparation receipt.');
    }
    return $value;
  }

  /**
   * Captures only immutable retry metadata, never the original private payload.
   */
  private function identity(array $request): array {
    if (!is_string($request['key_hash']) || !preg_match('/^[a-f0-9]{64}$/D', $request['key_hash'])
      || !is_string($request['digest']) || !preg_match('/^[a-f0-9]{64}$/D', $request['digest'])
      || (int) $request['requester'] < 1) {
      throw new \DomainException('Invalid retained preparation identity.');
    }
    return [
      'key_hash' => $request['key_hash'],
      'digest' => $request['digest'],
      'requester' => (int) $request['requester'],
    ];
  }

  /**
   * Reserves a deterministic receipt separate from delivery and denial intents.
   */
  private function id(array $request): string {
    return hash('sha256', 'preparation:' . $request['id']);
  }

}
