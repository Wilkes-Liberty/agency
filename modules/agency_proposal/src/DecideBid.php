<?php

declare(strict_types=1);

namespace Drupal\agency_proposal;

use Drupal\agency_proposal\Entity\Solicitation;
use Drupal\agency_proposal\Exception\ProposalRefusal;
use Drupal\user\UserInterface;

/**
 * Named decideBid action: pursue or decline, with a reason, on one revision.
 */
final class DecideBid extends ProposalAction {

  /**
   * {@inheritdoc}
   */
  protected const OPERATION = 'decideBid';

  /**
   * {@inheritdoc}
   */
  protected const INPUT = ['solicitation_uuid', 'revision_id', 'decision', 'reason'];

  /**
   * {@inheritdoc}
   */
  protected function semantic(array $input): array {
    if (!in_array($input['decision'] ?? NULL, ['pursue', 'decline'], TRUE)) {
      throw new ProposalRefusal('invalid');
    }
    return [
      'solicitation_uuid' => $this->uuid($input['solicitation_uuid'] ?? NULL),
      'revision_id' => $this->positive($input['revision_id'] ?? NULL),
      'decision' => $input['decision'],
      'reason' => $this->text($input['reason'] ?? NULL, static::TEXT_LIMIT),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function write(array $semantic, UserInterface $account, string $actor): array {
    $solicitation = $this->lock('agency_solicitation', $semantic['solicitation_uuid']);
    if (!$solicitation instanceof Solicitation) {
      throw new ProposalRefusal('not_found');
    }
    if ($solicitation->get('status')->value !== 'open') {
      throw new ProposalRefusal('conflict');
    }
    if ((int) $solicitation->getRevisionId() !== $semantic['revision_id']) {
      throw new ProposalRefusal('stale');
    }
    $state = $semantic['decision'] === 'pursue' ? 'pursuing' : 'declined';
    $solicitation->set('status', $state);
    $solicitation->set('bid_decision', $semantic['decision']);
    $solicitation->set('bid_decision_reason', $semantic['reason']);
    $solicitation->setNewRevision(TRUE);
    $solicitation->set('revision_user', $account->id());
    $solicitation->set('revision_created', $this->time->getCurrentTime());
    $solicitation->save();
    $revision = (int) $solicitation->getRevisionId();
    $event = $this->outbox->recordRequired(
      'agency_solicitation',
      (string) $solicitation->uuid(),
      $revision,
      self::OPERATION,
      $actor,
      $state,
    );
    return [
      'id' => $event,
      'solicitation_id' => $solicitation->uuid(),
      'decided_on_revision_id' => $semantic['revision_id'],
      'revision_id' => $revision,
      'state' => $state,
      'effective_at' => $this->time->getCurrentTime(),
    ];
  }

}
