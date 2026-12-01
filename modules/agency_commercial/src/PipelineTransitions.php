<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Serializes pipeline stages with revision history and required activity.
 */
final class PipelineTransitions {

  /**
   * Constructs a writer with explicit record, policy and evidence adapters.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The record database.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed entity storage.
   * @param \Closure $authorize
   *   Current authorization for the locked record, target stage and actor mode.
   * @param \Closure $persist
   *   Guarded record write with operation and revision reason.
   * @param \Closure $append
   *   Required activity append in the same database transaction.
   * @param string $opportunityType
   *   Explicitly mapped revisioned opportunity type.
   * @param array<string, string> $stages
   *   Ordered source-language labels, with active stages preceding won.
   * @param string $activityType
   *   Activity storage whose observed rows must be invalidated on rollback.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly \Closure $authorize,
    private readonly \Closure $persist,
    private readonly \Closure $append,
    private readonly string $opportunityType,
    private readonly array $stages,
    private readonly string $activityType,
  ) {}

  /**
   * Moves forward one stage, backward with reason, or into/out of holding.
   */
  public function move(int $id, int $revision, string $stage, string $reason, bool $agent = FALSE): ContentEntityInterface {
    if (!isset($this->stages[$stage]) || $stage === 'won'
      || trim($reason) === '' || mb_strlen($reason) > 1900) {
      throw new \InvalidArgumentException('Choose a non-won stage and provide a bounded exit reason.');
    }
    $storage = $this->entities->getStorage($this->opportunityType);
    $definition = $this->entities->getDefinition($this->opportunityType);
    $base = $definition->getBaseTable();
    $history = $definition->getRevisionTable();
    $idKey = $definition->getKey('id');
    $revisionKey = $definition->getKey('revision');
    if (!$base || !$history || !$idKey || !$revisionKey) {
      throw new \LogicException('Pipeline writes require revisioned SQL storage.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select($base, 'r')->fields('r', [$idKey])->condition($idKey, $id);
      $query->forUpdate();
      $found = $query->execute()->fetchField();
      if (!$found) {
        throw new \InvalidArgumentException('CRM record is unavailable.');
      }
      // The SQL lock does not invalidate a previously cached entity.
      $storage->resetCache([$id]);
      $record = $storage->loadUnchanged($id);
      if (!$record instanceof ContentEntityInterface) {
        throw new \LogicException('Opportunity storage must load content records.');
      }
      if ((int) $record->getRevisionId() !== $revision) {
        throw new \LogicException('This record changed. Reload before saving.');
      }
      if (!(($this->authorize)($record, $stage, $agent))) {
        throw new AccessDeniedHttpException();
      }
      $before = $record->get('stage')->value;
      if ($before === 'won') {
        throw new \LogicException('Create a linked renewal or expansion after a win.');
      }
      $keys = array_keys($this->stages);
      $won = array_search('won', $keys, TRUE);
      if ($won === FALSE) {
        throw new \LogicException('The pipeline must declare its conversion stage.');
      }
      $active = array_slice($keys, 0, $won);
      $from = array_search($before, $active, TRUE);
      $to = array_search($stage, $active, TRUE);
      if ($before === $stage) {
        throw new \InvalidArgumentException('Choose a different pipeline stage.');
      }
      if ($from === FALSE) {
        $last = $this->database->select($history, 'r')->fields('r', ['stage'])
          ->condition($idKey, $id)->condition('stage', $active, 'IN')
          ->orderBy($revisionKey, 'DESC')->range(0, 1)->execute()->fetchField();
        $from = array_search($last, $active, TRUE);
      }
      if ($to !== FALSE && $to > ($from === FALSE ? -1 : $from) + 1) {
        throw new \InvalidArgumentException('Complete the intervening service stages first.');
      }
      $record->set('stage', $stage)->set('outcome_reason', $reason);
      ($this->persist)($record, $agent ? 'agent_transition' : 'transition', $reason);
      ($this->append)([
        'opportunity' => $id,
        'type' => 'note',
        'summary' => $this->stages[$before] . ' → ' . $this->stages[$stage] . ': ' . $reason,
        'occurred_at' => gmdate('Y-m-d\TH:i:s'),
      ], 'transition-' . bin2hex(random_bytes(16)), $agent);
      IntakeTransaction::commit($transaction);
      return $record;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      $storage->resetCache();
      $this->entities->getStorage($this->activityType)->resetCache();
      throw $error;
    }
  }

}
