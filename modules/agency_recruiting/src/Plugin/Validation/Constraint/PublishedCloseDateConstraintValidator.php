<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting\Plugin\Validation\Constraint;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\agency_recruiting\Entity\CareerPosting;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Refuses published open postings without an upcoming close deadline.
 *
 * A posting that does not require a deadline may omit one. A deadline that
 * is present must still be in the future, whatever the policy.
 */
final class PublishedCloseDateConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  /**
   * Constructs the validator.
   *
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('datetime.time'));
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof CareerPosting || !$constraint instanceof PublishedCloseDateConstraint) {
      return;
    }
    if ((string) $value->get('status')->value !== 'published'
      || (string) $value->get('hiring_status')->value !== 'open') {
      return;
    }
    $close = $value->get('valid_through')->value;
    if ($close === NULL || $close === '' || (int) $close === 0) {
      // An open-until-filled role publishes without a deadline. Closing it
      // is the only way it stops accepting applications.
      if ($value->requiresDeadline()) {
        $this->context->addViolation($constraint->missingCloseDate);
      }
      return;
    }
    if ((int) $close <= $this->time->getRequestTime()) {
      $this->context->addViolation($constraint->pastCloseDate);
    }
  }

}
