<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Query\QueryInterface;

/**
 * Creates AND-root queue queries; callers add access, scope and result limits.
 */
final class OpportunityQueueFilter {

  public const QUEUES = ['all', 'due', 'parked_due', 'stalled', 'active'];

  /**
   * Uses a trusted stage-entry timestamp when the installation maps one.
   */
  public function __construct(private readonly string $stageEnteredField = 'changed') {
    if (!preg_match('/^[a-z][a-z0-9_]*$/D', $stageEnteredField)) {
      throw new \InvalidArgumentException('Invalid stage timestamp field.');
    }
  }

  /**
   * Creates a safe root; accepting arbitrary OR-root queries would widen scope.
   */
  public function query(EntityStorageInterface $storage, string $queue, int $asOf, int $stalledDays): QueryInterface {
    if (!in_array($queue, self::QUEUES, TRUE) || $stalledDays < 1 || $stalledDays > 365) {
      throw new \InvalidArgumentException('Unknown CRM opportunity queue.');
    }
    $query = $storage->getQuery('AND');
    if ($queue === 'all') {
      return $query;
    }
    $query->condition('stage', $queue === 'parked_due' ? ['parked'] : [
      'inbound', 'qualified', 'discovery', 'proposal', 'negotiation', 'sow',
    ], 'IN');
    if (in_array($queue, ['due', 'parked_due'], TRUE)) {
      $query->condition('next_action_at', gmdate('Y-m-d\TH:i:s', $asOf), '<=');
    }
    elseif ($queue === 'stalled') {
      $query->condition($this->stageEnteredField, $asOf - $stalledDays * 86400, '<=');
    }
    return $query;
  }

}
