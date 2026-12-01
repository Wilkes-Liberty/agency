<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use Drupal\webform\WebformSubmissionForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Saves configured inquiries through real Webform validation and storage.
 *
 * Failure modes: valid configured choices rejected, removed choices accepted,
 * forged notification subject/consent, and historic receipts rewritten on edit.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class InquirySubmissionContractTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'file', 'node', 'path',
    'path_alias', 'webform', 'agency', 'agency_intake', 'agency_inquiry_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'file', 'path_alias', 'webform_submission'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('webform', ['webform']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'webform']);
    $this->setCurrentUser($this->createUser([], 'root', TRUE));
    // Source configuration contains untranslated labels by design.
    // phpcs:disable DrupalPractice.General.OptionsT.TforValue
    Webform::create([
      'id' => 'inquiry',
      'title' => 'Synthetic inquiry',
      'elements' => Yaml::encode([
        'intent' => [
          '#type' => 'select',
          '#options' => [
            'demo' => 'Request a demonstration',
            'general' => 'Ask a question',
            'training' => 'Training request',
          ],
        ],
        'platform' => [
          '#type' => 'select',
          '#options' => [
            'not_sure' => 'Not sure yet',
            'example' => 'Example platform',
          ],
        ],
        'organization' => ['#type' => 'textfield'],
        'message' => ['#type' => 'textarea'],
        'subject' => ['#type' => 'hidden'],
        'marketing_consent' => ['#type' => 'hidden'],
      ]),
      'handlers' => [
        'inquiry' => [
          'id' => 'agency_inquiry_test',
          'handler_id' => 'inquiry',
          'status' => TRUE,
          'weight' => 0,
          'settings' => [],
        ],
      ],
    ])->save();
    // phpcs:enable DrupalPractice.General.OptionsT.TforValue
  }

  /**
   * Configured additions remain valid without changing the module vocabulary.
   */
  public function testConfiguredInquiryChoicesAndStoredSubject(): void {
    $source = WebformSubmission::create([
      'webform_id' => 'inquiry',
      'data' => [
        'intent' => 'training',
        'platform' => 'example',
        'organization' => 'Example organization',
        'subject' => 'Forged subject',
        'marketing_consent' => 'false',
      ],
    ]);
    $this->assertEmpty(WebformSubmissionForm::validateWebformSubmission($source));
    $source->save();
    $saved = $this->reload($source);
    $this->assertSame('training', $saved->getElementData('intent'));
    $this->assertSame('example', $saved->getElementData('platform'));
    $this->assertSame('Training request — Example platform — Example organization', $saved->getElementData('subject'));
    $this->assertEquals(0, $saved->getElementData('marketing_consent'));
  }

  /**
   * Conditional context is enforced on the same API used by GraphQL callers.
   */
  public function testInquiryValidationAndHistoricalReceipt(): void {
    $source = WebformSubmission::create([
      'webform_id' => 'inquiry',
      'data' => ['intent' => 'general', 'platform' => 'example'],
    ]);
    $this->assertArrayHasKey('message', WebformSubmissionForm::validateWebformSubmission($source));
    $source->setElementData('intent', 'demo');
    $source->setElementData('organization', 'Example');
    $this->assertEmpty(WebformSubmissionForm::validateWebformSubmission($source));
    $source->save();
    $saved = $this->reload($source);
    $this->assertSame('Demo request — Example platform — Example', $saved->getElementData('subject'));
    $saved->setElementData('subject', 'Historical subject');
    $saved->setElementData('marketing_consent', 'historical-consent');
    $saved->save();
    $again = $this->reload($saved);
    $this->assertSame('Historical subject', $again->getElementData('subject'));
    $this->assertSame('historical-consent', $again->getElementData('marketing_consent'));
  }

  /**
   * Removed generic choices do not bypass the current configured contract.
   */
  public function testRemovedInquiryChoicesAreRejected(): void {
    $source = WebformSubmission::create([
      'webform_id' => 'inquiry',
      'data' => ['intent' => 'walkthrough', 'platform' => 'multiple'],
    ]);
    $errors = WebformSubmissionForm::validateWebformSubmission($source);
    $this->assertArrayHasKey('intent', $errors);
    $this->assertArrayHasKey('platform', $errors);
  }

  /**
   * Loads only the data that was actually persisted.
   */
  private function reload(WebformSubmission $source): WebformSubmission {
    $this->container->get('entity_type.manager')->getStorage('webform_submission')->resetCache([$source->id()]);
    return WebformSubmission::load($source->id());
  }

}
