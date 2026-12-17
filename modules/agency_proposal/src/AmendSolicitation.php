<?php

declare(strict_types=1);

namespace Drupal\agency_proposal;

use Drupal\agency_proposal\Entity\Solicitation;
use Drupal\agency_proposal\Exception\ProposalRefusal;
use Drupal\user\UserInterface;

/**
 * Named amendSolicitation action: a new revision with re-based requirements.
 *
 * The amendment carries a new source document digest and its deadlines.
 * Every requirement of the amended solicitation is stored as a new row on
 * the new revision; rows of earlier revisions are kept unchanged.
 */
final class AmendSolicitation extends ProposalAction {

  /**
   * {@inheritdoc}
   */
  protected const OPERATION = 'amendSolicitation';

  /**
   * {@inheritdoc}
   */
  protected const INPUT = [
    'solicitation_uuid',
    'base_revision_id',
    'source_document_reference',
    'source_document_digest',
    'response_deadline',
    'questions_deadline',
    'requirements',
  ];

  /**
   * {@inheritdoc}
   */
  protected function semantic(array $input): array {
    return [
      'solicitation_uuid' => $this->uuid($input['solicitation_uuid'] ?? NULL),
      'base_revision_id' => $this->positive($input['base_revision_id'] ?? NULL),
      'requirements' => $this->requirements($input['requirements'] ?? NULL),
    ] + $this->source($input);
  }

  /**
   * {@inheritdoc}
   */
  protected function write(array $semantic, UserInterface $account, string $actor): array {
    $solicitation = $this->lock('agency_solicitation', $semantic['solicitation_uuid']);
    if (!$solicitation instanceof Solicitation) {
      throw new ProposalRefusal('not_found');
    }
    if ($solicitation->get('status')->value === 'declined') {
      throw new ProposalRefusal('conflict');
    }
    if ((int) $solicitation->getRevisionId() !== $semantic['base_revision_id']) {
      throw new ProposalRefusal('stale');
    }
    if ($solicitation->get('source_document_digest')->value === $semantic['source_document_digest']) {
      throw new ProposalRefusal('invalid');
    }
    foreach (['source_document_reference', 'source_document_digest', 'response_deadline', 'questions_deadline'] as $field) {
      $solicitation->set($field, $semantic[$field]);
    }
    $solicitation->setNewRevision(TRUE);
    $solicitation->set('revision_user', $account->id());
    $solicitation->set('revision_created', $this->time->getCurrentTime());
    $solicitation->save();
    $uuids = $this->storeRequirements($solicitation, $semantic['requirements']);
    $revision = (int) $solicitation->getRevisionId();
    $state = (string) $solicitation->get('status')->value;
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
      'revision_id' => $revision,
      'requirements' => $uuids,
      'state' => $state,
      'effective_at' => $this->time->getCurrentTime(),
    ];
  }

}
