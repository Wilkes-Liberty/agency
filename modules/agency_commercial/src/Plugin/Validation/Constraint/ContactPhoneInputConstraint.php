<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks that a new or changed contact phone can be read as a phone number.
 *
 * Any common format is accepted and read with the site's phone region.
 * Stored values that a write leaves unchanged are never checked, so values
 * kept exactly as received from a source system never block an edit.
 */
#[Constraint(
  id: 'AgencyContactPhoneInput',
  label: new TranslatableMarkup('Contact phone input', [], ['context' => 'Validation']),
)]
final class ContactPhoneInputConstraint extends SymfonyConstraint {

  /**
   * Shown when the input cannot be read as a phone number.
   */
  public string $message = 'Enter a phone number such as @example.';

}
