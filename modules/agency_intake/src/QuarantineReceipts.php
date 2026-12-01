<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\agency\Storage\TransactionScope;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Preserves quarantine through edits and atomically releases local intent.
 *
 * The host supplies installed field mappings, current permission, verified
 * suspicion facts, policy intent and required evidence on this connection.
 * Intent callbacks cannot send remote work before the transaction commits.
 */
final class QuarantineReceipts {

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly TimeInterface $time,
    private readonly string $type,
    private readonly array $fields,
    private readonly \Closure $authorize,
    private readonly \Closure $enqueue,
    private readonly \Closure $evidence,
  ) {
    if (array_diff(['draft', 'state', 'timestamp'], array_keys($fields)) || count($fields) !== 3) {
      throw new \InvalidArgumentException('Invalid quarantine field mapping.');
    }
    foreach ([$type, ...array_values($fields)] as $name) {
      if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name)) {
        throw new \InvalidArgumentException('Invalid quarantine storage mapping.');
      }
    }
  }

  /**
   * Classifies first receipt/completion; edits preserve authoritative state.
   */
  public function classify(ContentEntityInterface $receipt, bool $eligible, bool $suspected): void {
    if ($receipt->getEntityTypeId() !== $this->type) {
      throw new \InvalidArgumentException('Unexpected quarantine receipt type.');
    }
    $original = NULL;
    if (!$receipt->isNew()) {
      if (!$this->database->inTransaction()) {
        throw new \LogicException('Quarantine classification requires the save transaction.');
      }
      $definition = $receipt->getEntityType();
      $query = $this->database->select($definition->getBaseTable(), 'r')->fields('r', [$definition->getKey('id')])
        ->condition($definition->getKey('id'), $receipt->id());
      $query->forUpdate();
      if (!$query->execute()->fetchField()) {
        throw new \LogicException('Stored quarantine receipt is unavailable.');
      }
      $original = $this->entities->getStorage($this->type)->loadUnchanged($receipt->id());
      if (!$original instanceof ContentEntityInterface) {
        throw new \LogicException('Stored quarantine receipt is unavailable.');
      }
    }
    $state = $this->fields['state'];
    $timestamp = $this->fields['timestamp'];
    $draft = $this->fields['draft'];
    $receipt->set($state, $original?->get($state)->value ?? 'received');
    $receipt->set($timestamp, $original?->get($timestamp)->value);
    if (($original && !$original->get($draft)->value) || $receipt->get($state)->value !== 'received') {
      return;
    }
    if (!$receipt->get($draft)->value && $eligible && $suspected) {
      $receipt->set($state, 'quarantined')->set($timestamp, $this->time->getCurrentTime());
    }
  }

  /**
   * Releases one completed receipt with local intent and required evidence.
   */
  public function release(int $id): bool {
    if (!(($this->authorize)())) {
      throw new AccessDeniedHttpException();
    }
    if ($this->database->inTransaction()) {
      throw new \LogicException('Quarantine release requires an independent transaction.');
    }
    $definition = $this->entities->getDefinition($this->type);
    $table = $definition->getBaseTable();
    $key = $definition->getKey('id');
    if (!$table || !$key) {
      throw new \LogicException('Quarantine release requires SQL receipt storage.');
    }
    $storage = $this->entities->getStorage($this->type);
    $transaction = $this->database->startTransaction();
    try {
      $changed = $this->database->update($table)->fields([$this->fields['state'] => 'released'])
        ->condition($key, $id)->condition($this->fields['draft'], 0)
        ->condition($this->fields['state'], 'quarantined')->execute();
      if ($changed) {
        $storage->resetCache([$id]);
        $receipt = $storage->load($id);
        if (!$receipt instanceof ContentEntityInterface) {
          throw new \LogicException('Released receipt is unavailable.');
        }
        ($this->enqueue)($receipt);
        ($this->evidence)($receipt);
      }
      TransactionScope::commit($transaction);
      return (bool) $changed;
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      $storage->resetCache([$id]);
      throw $error;
    }
  }

}
