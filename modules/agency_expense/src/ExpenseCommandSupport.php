<?php

declare(strict_types=1);

namespace Drupal\agency_expense;

use Drupal\agency_expense\Entity\Expense;
use Drupal\agency_expense\Exception\ExpenseRefusal;
use Drupal\user\UserInterface;

/**
 * Request checks, principal checks and replay shared by expense actions.
 *
 * The using class provides $database, $entities, $currentUser,
 * $permissions and $time.
 */
trait ExpenseCommandSupport {

  /**
   * Prefix of the hashed actor.
   *
   * Kept stable so intent ids and evidence hashes written by earlier
   * releases still match.
   */
  private const ACTOR_PREFIX = 'coordinator:';

  /**
   * Refuses tenant arguments, unknown fields, stale deadlines and bad keys.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   * @param list<string> $allowed
   *   Accepted input fields, not counting not_after.
   */
  private function assertRequest(array $input, string $key, array $allowed): void {
    if (array_key_exists('tenant', $input)) {
      throw new ExpenseRefusal('forbidden');
    }
    $allowed[] = 'not_after';
    foreach (array_keys($input) as $field) {
      if (!in_array($field, $allowed, TRUE)) {
        throw new ExpenseRefusal('invalid');
      }
    }
    if (isset($input['not_after'])) {
      if (!is_int($input['not_after'])
        || $input['not_after'] <= $this->time->getCurrentTime()) {
        throw new ExpenseRefusal('timeout');
      }
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/', $key)) {
      throw new ExpenseRefusal('invalid');
    }
  }

  /**
   * Requires an explicit grant on a fresh, active, non-anonymous account.
   *
   * User 1 does not satisfy the grant through the administrator shortcut.
   */
  private function principal(string $permission): UserInterface {
    $user = $this->entities->getStorage('user')
      ->loadUnchanged($this->currentUser->id());
    if (!$user instanceof UserInterface || !$user->isActive()
      || $user->isAnonymous()
      || !$this->permissions->hasExplicitPermission(
        $this->currentUser,
        $permission,
      )
      || !$this->permissions->hasExplicitPermission($user, $permission)) {
      throw new ExpenseRefusal('forbidden');
    }
    return $user;
  }

  /**
   * Hashes the acting account for evidence and intent ids.
   */
  private function actorHash(UserInterface $account): string {
    return hash('sha256', self::ACTOR_PREFIX . $account->id());
  }

  /**
   * Scopes an idempotency key to actor, operation and target.
   */
  private function intentId(
    string $actor,
    string $operation,
    string $target,
    string $key,
  ): string {
    return hash('sha256', json_encode(
      [$actor, $operation, $target, $key],
      JSON_THROW_ON_ERROR,
    ));
  }

  /**
   * Hashes the canonical payload for replay comparison.
   *
   * @param array<string, int|string> $semantic
   *   Canonical write input.
   *
   * @return string
   *   Hex SHA-256 digest.
   */
  private function fingerprint(array $semantic): string {
    ksort($semantic);
    return hash('sha256', json_encode($semantic, JSON_THROW_ON_ERROR));
  }

  /**
   * Returns a stored receipt for the same payload, or refuses drift.
   *
   * @param string $intent
   *   Intent row id.
   * @param string $hash
   *   Payload fingerprint.
   *
   * @return array<string, mixed>|null
   *   Stored receipt, or NULL when this is a new intent.
   */
  private function storedReceipt(string $intent, string $hash): ?array {
    $row = $this->database->select('agency_expense_intent', 'i')
      ->fields('i')
      ->condition('id', $intent)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    if (!hash_equals($row['payload_hash'], $hash)) {
      throw new ExpenseRefusal('invalid');
    }
    return json_decode($row['receipt'], TRUE, 16, JSON_THROW_ON_ERROR);
  }

  /**
   * Stores the committed receipt under its intent id.
   *
   * @param string $intent
   *   Intent row id.
   * @param string $hash
   *   Payload fingerprint.
   * @param array<string, mixed> $receipt
   *   Receipt returned to the caller.
   */
  private function storeReceipt(string $intent, string $hash, array $receipt): void {
    $this->database->insert('agency_expense_intent')->fields([
      'id' => $intent,
      'payload_hash' => $hash,
      'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
    ])->execute();
  }

  /**
   * Locks and freshly loads one expense inside the open transaction.
   */
  private function lockedExpense(string $uuid): Expense {
    $query = $this->database->select('agency_expense', 'e')
      ->fields('e', ['id'])
      ->condition('uuid', $uuid);
    $query->forUpdate();
    $id = $query->execute()->fetchField();
    if ($id === FALSE) {
      throw new ExpenseRefusal('not_found');
    }
    $storage = $this->entities->getStorage('agency_expense');
    $storage->resetCache([(int) $id]);
    $expense = $storage->loadUnchanged((int) $id);
    if (!$expense instanceof Expense) {
      throw new ExpenseRefusal('not_found');
    }
    return $expense;
  }

}
