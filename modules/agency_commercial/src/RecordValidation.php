<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Plugin\Validation\Constraint\ContactPhoneInputConstraint;
use Drupal\Core\Entity\Plugin\Validation\Constraint\ValidReferenceConstraint;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Mapped commercial invariants shared by operator, tool and import paths.
 */
final class RecordValidation {

  /**
   * Constructs validation with explicit identity and reference policy adapters.
   *
   * @param array<string, string> $kinds
   *   Installed entity type to contact, opportunity or activity kind.
   * @param \Closure $ownerEligible
   *   Current owner eligibility, receiving the referenced owner or NULL.
   * @param \Closure $referenceAllowed
   *   Current agent access to a mapped commercial reference.
   * @param \Closure $metadata
   *   Provider-specific external reference checks; throws on invalid metadata.
   */
  public function __construct(
    private readonly array $kinds,
    private readonly \Closure $ownerEligible,
    private readonly \Closure $referenceAllowed,
    private readonly \Closure $metadata,
  ) {}

  /**
   * Validates shape and references without printing record values on failure.
   */
  public function validate(ContentEntityInterface $record, bool $agent = FALSE, array $verified_references = []): void {
    $kind = $this->kinds[$record->getEntityTypeId()] ?? NULL;
    if (!in_array($kind, ['contact', 'opportunity', 'activity'], TRUE)) {
      throw new \InvalidArgumentException('Commercial record mapping is unavailable.');
    }
    $violations = $record->validate();
    foreach ($violations as $violation) {
      if ($violation->getConstraint() instanceof ContactPhoneInputConstraint) {
        // The message shows an example number, never the submitted value.
        throw new \InvalidArgumentException((string) $violation->getMessage());
      }
      $verified = $agent || in_array(explode('.', $violation->getPropertyPath())[0], $verified_references, TRUE);
      if (!$verified || !$violation->getConstraint() instanceof ValidReferenceConstraint) {
        throw new \InvalidArgumentException('Complete the required commercial fields and correct invalid references.');
      }
    }
    if ($agent) {
      foreach ($record->getFieldDefinitions() as $name => $definition) {
        if ($definition->getType() !== 'entity_reference') {
          continue;
        }
        foreach ($record->get($name) as $item) {
          if ($item->isEmpty()) {
            continue;
          }
          $target = $item->get('entity')->getValue();
          if (!$target || $target->isNew() || isset($this->kinds[$target->getEntityTypeId()]) && !(($this->referenceAllowed)($target))) {
            throw new \InvalidArgumentException('Commercial reference is not available.');
          }
        }
      }
    }
    if ($kind !== 'activity') {
      $owner = $record->get('owner')->entity;
      if (!(($this->ownerEligible)($owner))) {
        throw new \InvalidArgumentException('Choose an eligible commercial record owner.');
      }
    }
    if ($kind === 'opportunity') {
      $stage = $record->get('stage')->value;
      if ($record->get('contact')->isEmpty() && trim((string) $record->get('organization_name')->value) === '') {
        throw new \InvalidArgumentException('Provide a contact or organization.');
      }
      if (!in_array($stage, [
        'won',
        'lost',
        'parked',
      ], TRUE) && $record->get('next_action')->isEmpty()) {
        throw new \InvalidArgumentException('Active opportunities need a next action.');
      }
      if (!in_array($stage, ['won', 'lost'], TRUE) && $record->get('next_action_at')->isEmpty()) {
        throw new \InvalidArgumentException('Set a next action or review date.');
      }
      if (in_array($stage, ['lost', 'parked'], TRUE) && $record->get('outcome_reason')->isEmpty()) {
        throw new \InvalidArgumentException('Lost and parked opportunities require a reason.');
      }
      if ($stage === 'won' && ($record->get('won_client')->isEmpty() || $record->get('sow_document')->isEmpty() || (int) $record->get('sow_revision')->value < 1)) {
        throw new \InvalidArgumentException('Won requires a client and verified signed SOW.');
      }
    }
    if ($kind === 'activity') {
      if ($record->get('opportunity')->isEmpty() === $record->get('client_user')->isEmpty()) {
        throw new \InvalidArgumentException('Choose exactly one activity parent.');
      }
    }
    ($this->metadata)($record);
  }

}
