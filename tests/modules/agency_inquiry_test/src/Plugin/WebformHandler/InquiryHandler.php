<?php

declare(strict_types=1);

namespace Drupal\agency_inquiry_test\Plugin\WebformHandler;

use Drupal\agency_intake\Inquiry;
use Drupal\Core\Form\FormStateInterface;
use Drupal\webform\Plugin\WebformHandlerBase;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Validates a synthetic inquiry through the native Webform API.
 *
 * @WebformHandler(
 *   id = "agency_inquiry_test",
 *   label = @Translation("Synthetic inquiry"),
 *   category = @Translation("Testing"),
 *   description = @Translation("Uses the portable inquiry contract."),
 *   cardinality = \Drupal\webform\Plugin\WebformHandlerInterface::CARDINALITY_SINGLE,
 *   results = \Drupal\webform\Plugin\WebformHandlerInterface::RESULTS_PROCESSED,
 *   submission = \Drupal\webform\Plugin\WebformHandlerInterface::SUBMISSION_REQUIRED
 * )
 */
final class InquiryHandler extends WebformHandlerBase {

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state, WebformSubmissionInterface $submission): void {
    $webform = $submission->getWebform();
    foreach (Inquiry::errors(
      $submission->getData(), [],
      $webform->getElement('intent')['#options'],
      $webform->getElement('platform')['#options'],
    ) as $key => $message) {
      $form_state->setErrorByName($key, $message);
    }
  }

}
