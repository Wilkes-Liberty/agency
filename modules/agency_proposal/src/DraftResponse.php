<?php

declare(strict_types=1);

namespace Drupal\agency_proposal;

use Drupal\agency_proposal\Entity\ProposalResponse;
use Drupal\agency_proposal\Entity\Solicitation;
use Drupal\agency_proposal\Exception\ProposalRefusal;
use Drupal\user\UserInterface;

/**
 * Named draftResponse action: a response draft revision and its coverage.
 *
 * Without response_uuid it starts a response authored by the principal.
 * With response_uuid and base_revision_id it appends a draft revision. Each
 * draft revision pins the solicitation's current amendment revision and
 * stores its own response_addresses_requirement rows.
 */
final class DraftResponse extends ProposalAction {

  /**
   * Coverage states a join row may carry. Only covered satisfies a mandate.
   */
  public const COVERAGE = ['covered', 'partial', 'not_covered'];

  /**
   * {@inheritdoc}
   */
  protected const OPERATION = 'draftResponse';

  /**
   * {@inheritdoc}
   */
  protected const INPUT = [
    'response_uuid',
    'base_revision_id',
    'solicitation_uuid',
    'solicitation_revision_id',
    'content_reference',
    'coverage',
  ];

  /**
   * {@inheritdoc}
   */
  protected function semantic(array $input): array {
    $semantic = [
      'solicitation_uuid' => $this->uuid($input['solicitation_uuid'] ?? NULL),
      'solicitation_revision_id' => $this->positive($input['solicitation_revision_id'] ?? NULL),
      'content_reference' => $this->uuid($input['content_reference'] ?? NULL),
      'coverage' => [],
    ];
    if (array_key_exists('response_uuid', $input) !== array_key_exists('base_revision_id', $input)) {
      throw new ProposalRefusal('invalid');
    }
    if (array_key_exists('response_uuid', $input)) {
      $semantic['response_uuid'] = $this->uuid($input['response_uuid']);
      $semantic['base_revision_id'] = $this->positive($input['base_revision_id']);
    }
    $coverage = $input['coverage'] ?? NULL;
    if (!is_array($coverage) || !array_is_list($coverage) || count($coverage) > 500) {
      throw new ProposalRefusal('invalid');
    }
    foreach ($coverage as $row) {
      if (!is_array($row)
        || array_diff(array_keys($row), ['requirement_uuid', 'status']) !== []
        || !in_array($row['status'] ?? NULL, self::COVERAGE, TRUE)) {
        throw new ProposalRefusal('invalid');
      }
      $requirement = $this->uuid($row['requirement_uuid'] ?? NULL);
      if (isset($semantic['coverage'][$requirement])) {
        throw new ProposalRefusal('invalid');
      }
      $semantic['coverage'][$requirement] = $row['status'];
    }
    ksort($semantic['coverage']);
    return $semantic;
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
    if ($this->amendmentRevisionId($solicitation) !== $semantic['solicitation_revision_id']) {
      throw new ProposalRefusal('stale');
    }
    $requirements = $this->revisionRequirements(
      $semantic['solicitation_uuid'],
      $semantic['solicitation_revision_id'],
    );
    if (array_diff_key($semantic['coverage'], $requirements) !== []) {
      throw new ProposalRefusal('invalid');
    }
    $values = [
      'solicitation_uuid' => $semantic['solicitation_uuid'],
      'solicitation_revision_id' => $semantic['solicitation_revision_id'],
      'content_reference' => $semantic['content_reference'],
      'status' => 'draft',
      'revision_user' => $account->id(),
      'revision_created' => $this->time->getCurrentTime(),
    ];
    if (isset($semantic['response_uuid'])) {
      $response = $this->lock('agency_proposal_response', $semantic['response_uuid']);
      if (!$response instanceof ProposalResponse) {
        throw new ProposalRefusal('not_found');
      }
      if ($response->get('status')->value !== 'draft'
        || $response->get('solicitation_uuid')->value !== $semantic['solicitation_uuid']) {
        throw new ProposalRefusal('conflict');
      }
      if ((int) $response->getRevisionId() !== $semantic['base_revision_id']) {
        throw new ProposalRefusal('stale');
      }
      foreach ($values as $field => $value) {
        $response->set($field, $value);
      }
      $response->setNewRevision(TRUE);
    }
    else {
      $response = $this->entities->getStorage('agency_proposal_response')
        ->create($values + ['author_uid' => $account->id()]);
      if (!$response instanceof ProposalResponse) {
        throw new ProposalRefusal('failed');
      }
    }
    $response->save();
    $this->storeCoverage($response, $semantic['coverage']);
    $revision = (int) $response->getRevisionId();
    $event = $this->outbox->recordRequired(
      'agency_proposal_response',
      (string) $response->uuid(),
      $revision,
      self::OPERATION,
      $actor,
      'draft',
    );
    return [
      'id' => $event,
      'response_id' => $response->uuid(),
      'revision_id' => $revision,
      'state' => 'draft',
      'effective_at' => $this->time->getCurrentTime(),
    ];
  }

}
