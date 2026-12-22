<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting\Form;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\agency_recruiting\Entity\CareerPosting;

/**
 * Deadline selection for an authorized recruiting editor.
 */
final class PostingDeadline {

  use StringTranslationTrait;

  /**
   * Builds the choice from the reviewed posting rather than a site default.
   */
  public function element(CareerPosting $posting): array {
    return [
      '#type' => 'radios',
      '#title' => $this->t('Application deadline'),
      '#options' => [
        'dated' => $this->t('Require a closing date'),
        'until_filled' => $this->t('Open until filled'),
      ],
      '#default_value' => $posting->requiresDeadline() ? 'dated' : 'until_filled',
      '#required' => TRUE,
      '#description' => $this->t('For an open-ended posting, leave the closing date blank. A date you enter still closes applications.'),
    ];
  }

  /**
   * Applies a validated choice in memory. The writer controls the revision.
   */
  public function apply(CareerPosting $posting, string $choice): void {
    $posting->set('deadline_required', match ($choice) {
      'dated' => TRUE,
      'until_filled' => FALSE,
      default => throw new \InvalidArgumentException('Unknown deadline policy.'),
    });
  }

}
