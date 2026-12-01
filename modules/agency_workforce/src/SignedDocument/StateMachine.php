<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\SignedDocument;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Update;

/**
 * Compare-and-set transitions. Affected rows === 1 is the only success.
 */
class StateMachine {

  /**
   * Attaching lease length in seconds.
   */
  public const LEASE_SECONDS = 120;

  /**
   * Legal directed edges for the phase-1 machine.
   */
  public const EDGES = [
    DocumentState::PENDING => [
      DocumentState::NOTIFIED,
      DocumentState::FAILED,
      DocumentState::REVOKED,
      DocumentState::DEAD,
    ],
    DocumentState::NOTIFIED => [
      DocumentState::SCANNING,
      DocumentState::FAILED,
      DocumentState::REVOKED,
      DocumentState::DEAD,
    ],
    DocumentState::SCANNING => [
      DocumentState::VERIFIED,
      DocumentState::FAILED,
      DocumentState::REVOKED,
      DocumentState::DEAD,
    ],
    DocumentState::VERIFIED => [
      DocumentState::ATTACHING,
      DocumentState::FAILED,
      DocumentState::REVOKED,
      DocumentState::DEAD,
    ],
    DocumentState::ATTACHING => [
      DocumentState::ATTACHED,
      DocumentState::FAILED,
      DocumentState::REVOKED,
      DocumentState::DEAD,
    ],
    DocumentState::FAILED => [
      DocumentState::NOTIFIED,
      DocumentState::REVOKED,
      DocumentState::DEAD,
    ],
  ];

  /**
   * Constructs a state writer for the explicitly installed mapping table.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly string $table,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \InvalidArgumentException('Signed-document state needs a mapped PostgreSQL or MySQL table.');
    }
  }

  /**
   * Attempts one conditional UPDATE. TRUE only when exactly one row changed.
   *
   * @param int $id
   *   Mapping id.
   * @param string $from
   *   Expected current state.
   * @param string $to
   *   Target state.
   * @param array<string, mixed> $fields
   *   Additional column values to write.
   */
  public function transition(int $id, string $from, string $to, array $fields = []): bool {
    if (!isset(self::EDGES[$from]) || !in_array($to, self::EDGES[$from], TRUE)) {
      return FALSE;
    }

    if (array_diff(array_keys($fields), [
      'idempotency_key', 'file_sha256', 'signed_at', 'signer_count', 'lease_file_hash',
    ])) {
      throw new \InvalidArgumentException('Only signed-document evidence columns may accompany a transition.');
    }
    $update = $this->database->update($this->table);
    $update->fields(['state' => $to] + $fields);
    $update->condition('id', $id);
    $this->restrictExpectedState($update, $from);
    if ($to !== DocumentState::REVOKED && $to !== DocumentState::DEAD) {
      $this->restrictUnexpired($update);
    }
    // A live attach lease blocks revoke/dead from another worker. The
    // holder must still be able to fail-closed without waiting for expiry.
    if ($from === DocumentState::ATTACHING && in_array($to, [
      DocumentState::REVOKED,
      DocumentState::DEAD,
    ], TRUE)) {
      $this->restrictReclaimableLease($update);
    }
    if (DocumentState::isTerminal($to)) {
      $update->expression('open_slot', 'NULL');
    }
    if ($to === DocumentState::ATTACHING) {
      $update->expression(
        'lease_until',
        $this->dbNowExpression() . ' + :lease',
        [':lease' => self::LEASE_SECONDS],
      );
    }
    return $this->executeCas($update) === 1;
  }

  /**
   * Acquires a verified mapping lease or reclaims an expired attaching lease.
   */
  public function acquireAttachLease(int $id, string $file_hash): bool {
    if ($this->transition($id, DocumentState::VERIFIED, DocumentState::ATTACHING, [
      'lease_file_hash' => $file_hash,
    ])) {
      return TRUE;
    }
    $update = $this->database->update($this->table);
    $update->fields([
      'state' => DocumentState::ATTACHING,
      'lease_file_hash' => $file_hash,
    ]);
    $update->condition('id', $id);
    $this->restrictExpectedState($update, DocumentState::ATTACHING);
    $this->restrictUnexpired($update);
    $this->restrictExpiredLease($update);
    $update->expression(
      'lease_until',
      $this->dbNowExpression() . ' + :lease',
      [':lease' => self::LEASE_SECONDS],
    );
    return $this->executeCas($update) === 1;
  }

  /**
   * Revokes any non-terminal mapping that is not holding a live attach lease.
   */
  public function revoke(int $id): bool {
    foreach (DocumentState::NON_TERMINAL as $from) {
      if ($from === DocumentState::ATTACHING) {
        $update = $this->database->update($this->table);
        $update->fields(['state' => DocumentState::REVOKED]);
        $update->condition('id', $id);
        $this->restrictExpectedState($update, $from);
        $this->restrictReclaimableLease($update);
        $update->expression('open_slot', 'NULL');
        if ($this->executeCas($update) === 1) {
          return TRUE;
        }
        continue;
      }
      if ($this->transition($id, $from, DocumentState::REVOKED)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * CAS guard description for mutant-kill tests.
   *
   * @return array<string, bool|string>
   *   Named predicates retained adapter mutation tests pin.
   */
  public function casGuardContract(): array {
    return [
      'expected_state' => TRUE,
      'expiry_uses_db_clock' => TRUE,
      'success_is_affected_rows_eq_1' => TRUE,
      'attaching_uses_lease' => TRUE,
    ];
  }

  /**
   * Restricts the update to the expected current state.
   */
  protected function restrictExpectedState(Update $update, string $from): void {
    $update->condition('state', $from);
  }

  /**
   * Requires expiry still in the future on the database clock.
   */
  protected function restrictUnexpired(Update $update): void {
    $update->where($this->dbNowExpression() . ' < expires_at');
  }

  /**
   * Allows revoke or reclaim only when the attaching lease has expired.
   */
  protected function restrictReclaimableLease(Update $update): void {
    $update->where('lease_until IS NULL OR lease_until < ' . $this->dbNowExpression());
  }

  /**
   * Requires the attaching lease to have expired (reclaim path).
   */
  protected function restrictExpiredLease(Update $update): void {
    $update->where('lease_until IS NOT NULL AND lease_until < ' . $this->dbNowExpression());
  }

  /**
   * Executes the update and returns affected rows.
   */
  protected function executeCas(Update $update): int {
    return (int) $update->execute();
  }

  /**
   * Database-clock epoch seconds. Not PHP time().
   */
  protected function dbNowExpression(): string {
    return match ($this->database->driver()) {
      'pgsql' => 'EXTRACT(EPOCH FROM CLOCK_TIMESTAMP())',
      'mysql' => 'UNIX_TIMESTAMP()',
      default => throw new \LogicException('Unsupported signed-document database.'),
    };
  }

}
