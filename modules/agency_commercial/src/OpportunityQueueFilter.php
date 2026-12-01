<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Entity\Query\QueryInterface;

/**
 * Shared queue predicates; callers retain access, ordering and result limits.
 */
final class OpportunityQueueFilter {

  public const QUEUES = ['all', 'due', 'parked_due', 'stalled', 'active'];

  /**
   * Applies a documented queue without widening an existing query's access.
   */
  public function apply(QueryInterface $query, string $queue, int $asOf, int $stalledDays): void {
    if (!in_array($queue, self::QUEUES, TRUE) || $stalledDays < 1 || $stalledDays > 365) {
      throw new \InvalidArgumentException('Unknown CRM opportunity queue.');
    }
    if ($queue === 'all') {
      return;
    }
    $query->condition('stage', $queue === 'parked_due' ? ['parked'] : [
      'inbound', 'qualified', 'discovery', 'proposal', 'negotiation', 'sow',
    ], 'IN');
    if (in_array($queue, ['due', 'parked_due'], TRUE)) {
      $query->condition('next_action_at', gmdate('Y-m-d\TH:i:s', $asOf), '<=');
    }
    elseif ($queue === 'stalled') {
      $query->condition('changed', $asOf - $stalledDays * 86400, '<=');
    }
  }

}
