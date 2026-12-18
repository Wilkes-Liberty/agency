<?php

declare(strict_types=1);

namespace Drupal\agency_proposal;

use Drupal\agency_proposal\Entity\Solicitation;
use Drupal\agency_proposal\Exception\ProposalRefusal;
use Drupal\user\UserInterface;

/**
 * Named recordSolicitation action: first revision and its requirements.
 */
final class RecordSolicitation extends ProposalAction {

  /**
   * {@inheritdoc}
   */
  protected const OPERATION = 'recordSolicitation';

  /**
   * {@inheritdoc}
   */
  protected const INPUT = [
    'title',
    'issuer',
    'reference_number',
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
      'title' => $this->text($input['title'] ?? NULL),
      'issuer' => $this->text($input['issuer'] ?? NULL),
      'reference_number' => isset($input['reference_number'])
        ? $this->text($input['reference_number'])
        : '',
      'requirements' => $this->requirements($input['requirements'] ?? NULL),
    ] + $this->source($input);
  }

  /**
   * {@inheritdoc}
   */
  protected function write(array $semantic, UserInterface $account, string $actor): array {
    $requirements = $semantic['requirements'];
    unset($semantic['requirements']);
    $solicitation = $this->entities->getStorage('agency_solicitation')->create($semantic + [
      'status' => 'open',
      'revision_user' => $account->id(),
      'revision_created' => $this->time->getCurrentTime(),
    ]);
    if (!$solicitation instanceof Solicitation) {
      throw new ProposalRefusal('failed');
    }
    $solicitation->save();
    $uuids = $this->storeRequirements($solicitation, $requirements);
    $revision = (int) $solicitation->getRevisionId();
    $event = $this->outbox->recordRequired(
      'agency_solicitation',
      (string) $solicitation->uuid(),
      $revision,
      self::OPERATION,
      $actor,
      'open',
    );
    return [
      'id' => $event,
      'solicitation_id' => $solicitation->uuid(),
      'revision_id' => $revision,
      'requirements' => $uuids,
      'state' => 'open',
      'effective_at' => $this->time->getCurrentTime(),
    ];
  }

}
