<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\RecordValidation;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises mapped rules over installed Drupal fields and real references.
 *
 * Failure cases: revoked owner, missing/denied references, field constraints,
 * incomplete active/holding/won records, ambiguous activity parents and
 * provider metadata refusal. Verified references cannot bypass other rules.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialRecordValidationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_record_validation_test',
  ];

  /**
   * Current synthetic owner eligibility.
   */
  private bool $eligible = TRUE;

  /**
   * Current mapped-reference access.
   */
  private bool $referenceAllowed = TRUE;

  /**
   * Provider metadata failure injection.
   */
  private bool $metadataAllowed = TRUE;

  /**
   * Existing synthetic owner.
   */
  private User $owner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'entity_test', 'entity_test_rev'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->owner = User::create(['name' => 'Synthetic owner', 'status' => 1]);
    $this->owner->save();
  }

  /**
   * Current eligibility applies to a previously valid persisted record.
   */
  public function testRecordValidationCurrentOwner(): void {
    $record = $this->opportunity();
    $record->save();
    $this->rules()->validate($record, TRUE);
    $this->eligible = FALSE;
    $this->refused($record, 'eligible commercial record owner');
    $this->assertSame('Synthetic opportunity', $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->loadUnchanged($record->id())->label());
  }

  /**
   * Active, lost and parked records retain their distinct requirements.
   */
  public function testRecordValidationStageRequirements(): void {
    $record = $this->opportunity();
    $record->set('organization_name', '');
    $this->refused($record, 'contact or organization');
    $record->set('organization_name', 'Synthetic organization')->set('next_action', '');
    $this->refused($record, 'next action');
    $record->set('next_action', 'Review')->set('next_action_at', '');
    $this->refused($record, 'review date');
    $record->set('stage', 'lost');
    $this->refused($record, 'require a reason');
    $record->set('outcome_reason', 'Closed');
    $this->rules()->validate($record, TRUE);
    $record->set('stage', 'parked');
    $this->refused($record, 'review date');
    $record->set('next_action_at', '2026-01-01T00:00:00');
    $this->rules()->validate($record, TRUE);
  }

  /**
   * Won records require existing identity/document references and a revision.
   */
  public function testRecordValidationWonEvidence(): void {
    $record = $this->opportunity()->set('stage', 'won');
    $this->refused($record, 'verified signed SOW');
    $document = $this->opportunity();
    $document->save();
    $record->set('won_client', $this->owner->id())->set('sow_document', $document->id());
    $this->refused($record, 'verified signed SOW');
    $record->set('sow_revision', $document->getRevisionId());
    $this->rules()->validate($record, TRUE);
    $this->assertSame((int) $document->getRevisionId(), (int) $record->get('sow_revision')->value);
  }

  /**
   * Agent references must exist and remain currently accessible.
   */
  public function testRecordValidationAgentReferences(): void {
    $contact = EntityTest::create(['name' => 'Synthetic contact']);
    $contact->save();
    $record = $this->opportunity()->set('contact', $contact->id());
    $this->rules()->validate($record, TRUE);
    $this->referenceAllowed = FALSE;
    $this->refused($record, 'reference is not available');
    $this->referenceAllowed = TRUE;
    $record->set('contact', 999999);
    $this->refused($record, 'reference is not available');
  }

  /**
   * Verified references do not suppress a real unrelated field constraint.
   */
  public function testRecordValidationConstraintBoundary(): void {
    $record = $this->opportunity()->set('name', str_repeat('x', 300));
    try {
      $this->rules()->validate($record, TRUE, ['name', 'owner']);
      $this->fail('An unrelated string constraint was bypassed.');
    }
    catch (\InvalidArgumentException $error) {
      $this->assertStringContainsString('required commercial fields', $error->getMessage());
      $this->assertStringNotContainsString(str_repeat('x', 30), $error->getMessage());
    }
  }

  /**
   * An activity requires one parent, accepting either valid alternative.
   */
  public function testRecordValidationActivityParent(): void {
    $record = EntityTest::create(['name' => 'Synthetic activity']);
    $rules = $this->rules(TRUE);
    $this->refused($record, 'exactly one activity parent', $rules);
    $record->set('client_user', $this->owner->id());
    $rules->validate($record, TRUE);
    $parent = $this->opportunity();
    $parent->save();
    $record->set('opportunity', $parent->id());
    $this->refused($record, 'exactly one activity parent', $rules);
    $record->set('client_user', NULL);
    $rules->validate($record, TRUE);
  }

  /**
   * Provider-specific metadata refusal cannot be swallowed by generic rules.
   */
  public function testRecordValidationMetadataAdapter(): void {
    $record = $this->opportunity();
    $this->metadataAllowed = FALSE;
    $this->refused($record, 'Provider reference is invalid');
    $this->metadataAllowed = TRUE;
    $this->rules()->validate($record, TRUE);
  }

  /**
   * Activity metadata is checked after its single parent qualifies.
   */
  public function testRecordValidationActivityMetadata(): void {
    $record = EntityTest::create([
      'name' => 'Synthetic activity',
      'client_user' => $this->owner->id(),
    ]);
    $this->metadataAllowed = FALSE;
    $this->refused($record, 'Provider reference is invalid', $this->rules(TRUE));
    $this->metadataAllowed = TRUE;
    $this->rules(TRUE)->validate($record, TRUE);
  }

  /**
   * Operator reference exemptions are exact and never exempt other constraints.
   */
  public function testRecordValidationVerifiedReferenceBoundary(): void {
    $this->container->get('current_user')->setAccount($this->owner);
    $record = EntityTest::create([
      'name' => 'Synthetic activity',
      'user_id' => $this->owner->id(),
      'opportunity' => 999999,
    ]);
    $rules = $this->rules(TRUE);
    foreach ([[], ['client_user']] as $verified) {
      try {
        $rules->validate($record, FALSE, $verified);
        $this->fail('An unverified missing reference was accepted.');
      }
      catch (\InvalidArgumentException $error) {
        $this->assertStringContainsString('required commercial fields', $error->getMessage());
      }
    }
    $rules->validate($record, FALSE, ['opportunity']);
    $record->set('name', str_repeat('x', 300));
    try {
      $rules->validate($record, FALSE, ['opportunity', 'name']);
      $this->fail('Verified references suppressed an unrelated constraint.');
    }
    catch (\InvalidArgumentException $error) {
      $this->assertStringContainsString('required commercial fields', $error->getMessage());
    }
  }

  /**
   * Unmapped content types fail closed before invoking field access.
   */
  public function testRecordValidationUnknownMapping(): void {
    $this->refused($this->owner, 'mapping is unavailable');
  }

  /**
   * Creates a real typed opportunity ready for validation.
   */
  private function opportunity(): EntityTestRev {
    return EntityTestRev::create([
      'name' => 'Synthetic opportunity',
      'owner' => $this->owner->id(),
      'stage' => 'inbound',
      'organization_name' => 'Synthetic organization',
      'next_action' => 'Review',
      'next_action_at' => '2026-01-01T00:00:00',
    ]);
  }

  /**
   * Constructs the mapping and current policy adapters.
   */
  private function rules(bool $activity = FALSE): RecordValidation {
    return new RecordValidation([
      'entity_test_rev' => 'opportunity',
      'entity_test' => $activity ? 'activity' : 'contact',
    ], fn($owner): bool => $this->eligible && $owner instanceof User && $owner->isActive(),
      fn(): bool => $this->referenceAllowed,
      function (): void {
        if (!$this->metadataAllowed) {
          throw new \InvalidArgumentException('Provider reference is invalid.');
        }
      },
    );
  }

  /**
   * Requires a bounded domain refusal without persisting caller input.
   */
  private function refused(ContentEntityInterface $record, string $message, ?RecordValidation $rules = NULL): void {
    try {
      ($rules ?? $this->rules())->validate($record, TRUE);
      $this->fail('Invalid commercial input was accepted.');
    }
    catch (\InvalidArgumentException $error) {
      $this->assertStringContainsString($message, $error->getMessage());
    }
  }

}
