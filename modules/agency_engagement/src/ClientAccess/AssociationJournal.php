<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Core\Database\Connection;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Associates verified inbox context as a draft, without binding or granting.
 *
 * @internal
 */
final class AssociationJournal {

  /**
   * Constructs a journal over installed request, inbox and identity tables.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Shared connection for the draft, inbox state and required evidence.
   * @param array $tables
   *   Exact request, inbox and identity table mappings.
   * @param string $origin
   *   Host-reviewed origin of verified inbox requests.
   * @param \Closure $authorize
   *   Rechecks current prepare authority and returns a positive stable actor.
   * @param \Closure $evidence
   *   Writes operation, request ID and metadata on this same connection.
   *   Throws on failure and performs no external effects.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly string $origin,
    private readonly \Closure $authorize,
    private readonly \Closure $evidence,
  ) {
    $required = ['request', 'inbox', 'identity'];
    if (array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)
      || $origin === '' || strlen($origin) > 64) {
      throw new \InvalidArgumentException('Invalid association storage mapping or origin.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid association table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Association tables must be distinct.');
    }
  }

  /**
   * Pins current host context without submitting, approving or linking users.
   *
   * The context callback receives the locked request and verified inbox row.
   * It checks current account/profile policy and external authmap collisions,
   * validates the destination and locale, and returns the complete payload.
   * It must preserve the signal's exact issuer/subject and this origin. It
   * performs no external effect. Neither an address nor this draft is identity
   * authentication; the host verifies the signal before adding it to the inbox.
   */
  public function associate(string $id, int $revision, \Closure $context): void {
    $actor = $this->actor();
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select($this->tables['request'], 'r')->fields('r');
      $query->condition('id', $id)->forUpdate();
      $request = $query->execute()->fetchAssoc();
      if (!$request || $revision < 1 || (int) $request['revision'] !== $revision || $request['state'] !== 'needs_context') {
        throw new \DomainException('Stale request revision or state.');
      }
      $original = json_decode($request['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $query = $this->database->select($this->tables['inbox'], 'i')->fields('i');
      $query->condition('request_id', $id)->condition('state', 'needs_context')->range(0, 2)->forUpdate();
      $signals = $query->execute()->fetchAll();
      if (($original['origin'] ?? '') !== $this->origin || count($signals) !== 1) {
        throw new \DomainException('One verified inbox item is required for association.');
      }
      $signal = (array) $signals[0];
      $this->recheck($actor);
      $next = $context($request, $signal);
      $this->recheck($actor);
      if (!is_array($next) || !is_int($next['uid'] ?? NULL) || $next['uid'] <= 1
        || !is_int($next['profile_id'] ?? NULL) || $next['profile_id'] < 1
        || ($next['origin'] ?? '') !== $this->origin
        || !is_string($signal['issuer']) || $signal['issuer'] === ''
        || !is_string($signal['subject']) || $signal['subject'] === ''
        || ($next['issuer'] ?? NULL) !== $signal['issuer'] || ($next['subject'] ?? NULL) !== $signal['subject']) {
        throw new \DomainException('Association context does not match the verified signal.');
      }
      $links = $this->database->select($this->tables['identity'], 'i')->fields('i', ['uid', 'issuer', 'subject']);
      $links->condition($links->orConditionGroup()
        ->condition('uid', $next['uid'])
        ->condition($links->andConditionGroup()->condition('issuer', $signal['issuer'])->condition('subject', $signal['subject'])));
      $links->forUpdate();
      foreach ($links->execute()->fetchAll() as $link) {
        if ((int) $link->uid !== $next['uid'] || $link->issuer !== $signal['issuer'] || $link->subject !== $signal['subject']) {
          throw new \DomainException('The User or subject is already bound elsewhere.');
        }
      }
      $this->recheck($actor);
      $encoded = json_encode($next, JSON_THROW_ON_ERROR);
      $this->database->update($this->tables['request'])->fields([
        'uid' => $next['uid'],
        'profile_id' => $next['profile_id'],
        'digest' => hash('sha256', $encoded),
        'payload' => $encoded,
        'state' => 'draft',
        'revision' => $revision + 1,
      ])->condition('id', $id)->execute();
      $this->database->update($this->tables['inbox'])->fields(['state' => 'associated'])->condition('id', $signal['id'])->execute();
      ($this->evidence)('access.associated', $id, ['revision_id' => $revision + 1]);
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Resolves current authority from the host rather than supplied payload.
   */
  private function actor(): int {
    $actor = ($this->authorize)();
    if (!is_int($actor) || $actor < 1) {
      throw new AccessDeniedHttpException('Association authority is unavailable.');
    }
    return $actor;
  }

  /**
   * Lock waits and context lookup cannot substitute the authorized operator.
   */
  private function recheck(int $actor): void {
    if ($this->actor() !== $actor) {
      throw new AccessDeniedHttpException('Association authority changed.');
    }
  }

}
