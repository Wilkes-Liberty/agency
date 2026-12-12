<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\agency_intake\Exception\IntakeRefusal;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;

/**
 * Durable occupancy and digest binding for an explicitly mapped SQL table.
 *
 * Matches {@see MemoryDispatchKeyStore} refusal rules. Empty key or digest,
 * a sent key, a digest rebound to another key, and a digest mismatch are
 * not_found. Retry of reserved or uncertain occupancy with the same digest
 * is allowed. The default container hatch remains unavailable; this class
 * installs no schema or service.
 */
final class SqlDispatchKeyStore implements DispatchKeyStoreInterface {

  /**
   * Occupancy values persisted in the mapped table.
   */
  private const STATES = ['reserved', 'uncertain', 'sent'];

  public function __construct(
    private readonly Connection $database,
    private readonly string $table,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
      throw new \InvalidArgumentException('Invalid dispatch-key storage mapping.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function reserve(string $key, string $intent_digest = ''): void {
    if ($key === '' || $intent_digest === '') {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $this->assertIdentity($key, $intent_digest);
    try {
      $this->database->insert($this->table)->fields([
        'dispatch_key' => $key,
        'intent_digest' => $intent_digest,
        'occupancy' => 'reserved',
      ])->execute();
      return;
    }
    catch (IntegrityConstraintViolationException) {
      $this->acceptExistingReservation($key, $intent_digest);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function occupancy(?string $key): ?string {
    if ($key === NULL || $key === '') {
      return NULL;
    }
    $this->assertIdentity($key);
    $row = $this->load($key);
    return $row?->occupancy;
  }

  /**
   * {@inheritdoc}
   */
  public function rememberUncertain(string $key): void {
    $this->remember($key, 'uncertain');
  }

  /**
   * {@inheritdoc}
   */
  public function rememberSent(string $key): void {
    $this->remember($key, 'sent');
  }

  /**
   * Applies Memory-equivalent rules after a contended insert.
   */
  private function acceptExistingReservation(string $key, string $intent_digest): void {
    $bound = $this->loadByDigest($intent_digest);
    if ($bound !== NULL && $bound->dispatch_key !== $key) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $row = $this->load($key);
    if ($row === NULL) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    if ($row->occupancy === 'sent' || $row->intent_digest !== $intent_digest) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
  }

  /**
   * Records terminal or uncertain occupancy for a previously reserved key.
   */
  private function remember(string $key, string $occupancy): void {
    if ($key === '' || !in_array($occupancy, self::STATES, TRUE)) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $this->assertIdentity($key);
    $changed = $this->database->update($this->table)
      ->fields(['occupancy' => $occupancy])
      ->condition('dispatch_key', $key)
      ->execute();
    if (!$changed) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
  }

  /**
   * Loads one occupancy row by dispatch key.
   */
  private function load(string $key): ?object {
    $row = $this->database->select($this->table, 'k')
      ->fields('k')
      ->condition('dispatch_key', $key)
      ->execute()
      ->fetchObject();
    return $row ?: NULL;
  }

  /**
   * Loads the key currently bound to a digest, if any.
   */
  private function loadByDigest(string $intent_digest): ?object {
    $row = $this->database->select($this->table, 'k')
      ->fields('k')
      ->condition('intent_digest', $intent_digest)
      ->execute()
      ->fetchObject();
    return $row ?: NULL;
  }

  /**
   * Rejects identities that cannot fit the mapped columns safely.
   */
  private function assertIdentity(string $key, ?string $intent_digest = NULL): void {
    foreach ([$key, $intent_digest] as $value) {
      if ($value === NULL) {
        continue;
      }
      if ($value === '' || strlen($value) > 191) {
        throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
      }
    }
  }

}
