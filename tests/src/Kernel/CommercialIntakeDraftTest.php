<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ContactEmail;
use Drupal\agency_commercial\InquiryDraftContextInterface;
use Drupal\agency_commercial\InquiryDraftRecordsInterface;
use Drupal\agency_commercial\InquiryDrafts;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use Drupal\webform\WebformSubmissionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises saved-source drafting and durable receipts on actual SQL storage.
 *
 * Failures: unsaved payload, duplicate arrivals, excluded/claim-only source,
 * missing owner, restriction/ambiguity, audit failure and a competing writer.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialIntakeDraftTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'file', 'node', 'path',
    'path_alias', 'webform', 'entity_test', 'agency', 'agency_commercial',
    'agency_draft_test',
  ];

  /**
   * Configured owner subject to current account state.
   */
  private UserInterface $owner;

  /**
   * Simulates an unavailable claim result after a contact write.
   */
  private bool $missingClaim = FALSE;

  /**
   * Simulates an operational claim failure, distinct from no match.
   */
  private bool $claimFailure = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Automatic drafting requires PostgreSQL writer exclusion.');
    }
    foreach ([
      'user', 'file', 'path_alias', 'webform_submission', 'entity_test',
      'entity_test_rev', 'entity_test_mulrev',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('webform', ['webform']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'webform']);
    $this->createUser([], 'root', TRUE);
    $this->owner = $this->createUser(['administer site configuration']);
    $this->config('agency_draft_test.policy')->setData([
      'enabled' => TRUE,
      'declared' => TRUE,
      'mode' => 'contact_activity_opportunity',
      'trail' => 'activity',
      'allow_opportunity' => TRUE,
      'merge_hint' => [],
    ])->save();
    $db->query('CREATE TABLE {draft_receipts} (request_key varchar(64) PRIMARY KEY, input_hash varchar(64), contact_id integer, opportunity_id integer, result_state varchar(32), created integer)');
    $db->query('CREATE TABLE {draft_claims} (source_uuid varchar(36) PRIMARY KEY, claims text)');
    $db->query('CREATE TABLE {draft_evidence} (record_id integer)');
    Webform::create([
      'id' => 'sales',
      'title' => 'Synthetic sales',
      'elements' => "email:\n  '#type': email\nname:\n  '#type': textfield\norganization:\n  '#type': textfield\n",
    ])->save();
  }

  /**
   * Saved input creates one contact, inbound and activity across retries.
   */
  public function testIntakeDraftStoredSourceAndReplay(): void {
    $source = $this->source();
    $source->setElementData('email', 'unsaved@example.net');
    $first = $this->drafts()->draftFromSubmission((int) $source->id());
    $this->assertSame('succeeded', $first['state']);
    $contact = $this->container->get('entity_type.manager')->getStorage('entity_test')->loadUnchanged($first['contact_id']);
    $this->assertInstanceOf(ContentEntityInterface::class, $contact);
    $this->assertSame('buyer@example.net', $contact->get('email_match_key')->value);
    $this->assertSame($first, $this->drafts()->draftFromSubmission($source->uuid()));
    $this->assertSame(1, $this->rows('entity_test'));
    $this->assertSame(1, $this->rows('entity_test_rev'));
    $this->assertSame(1, $this->rows('entity_test_mulrev'));
    $this->assertSame(1, $this->rows('draft_receipts'));
    $this->assertSame(3, $this->rows('draft_evidence'));
  }

  /**
   * Current exclusions apply before receipt replay or any claim write.
   */
  public function testIntakeDraftExcludedSourceWritesNothing(): void {
    $source = $this->source();
    foreach (['enabled', 'declared'] as $key) {
      $this->config('agency_draft_test.policy')->set($key, FALSE)->save();
      $this->assertSame('skipped', $this->drafts()->draftFromSubmission((int) $source->id())['state']);
      $this->config('agency_draft_test.policy')->set($key, TRUE)->save();
    }
    $source->set('in_draft', TRUE)->save();
    $this->assertSame('skipped', $this->drafts()->draftFromSubmission((int) $source->id())['state']);
    $source->set('in_draft', FALSE)->set('intake_state', 'quarantined')->save();
    $this->assertSame('skipped', $this->drafts()->draftFromSubmission((int) $source->id())['state']);
    foreach (['entity_test', 'entity_test_rev', 'entity_test_mulrev', 'draft_claims', 'draft_receipts'] as $table) {
      $this->assertSame(0, $this->rows($table));
    }
  }

  /**
   * Claim-only forms never create an opportunity or activity.
   */
  public function testIntakeDraftClaimOnly(): void {
    $this->config('agency_draft_test.policy')->set('trail', 'claim')->save();
    $result = $this->drafts()->draftFromSubmission((int) $this->source()->id());
    $this->assertGreaterThan(0, $result['contact_id']);
    $this->assertSame(0, $result['opportunity_id']);
    $this->assertSame(1, $this->rows('draft_claims'));
    $this->assertSame(0, $this->rows('entity_test_rev'));
    $this->assertSame(0, $this->rows('entity_test_mulrev'));
  }

  /**
   * Independent receipts reuse the same inbound and append distinct activities.
   */
  public function testIntakeDraftReusesExistingInbound(): void {
    $first = $this->drafts()->draftFromSubmission((int) $this->source()->id());
    $second = $this->drafts()->draftFromSubmission((int) $this->source()->id());
    $this->assertSame($first, $second);
    $this->assertSame(1, $this->rows('entity_test'));
    $this->assertSame(1, $this->rows('entity_test_rev'));
    $this->assertSame(2, $this->rows('entity_test_mulrev'));
    $this->assertSame(2, $this->rows('draft_receipts'));
  }

  /**
   * Restrictions and unresolved matches never create opportunities.
   */
  public function testIntakeDraftRestrictionsAndAmbiguity(): void {
    $this->config('agency_draft_test.policy')->set('allow_opportunity', FALSE)->save();
    $restricted = $this->drafts()->draftFromSubmission((int) $this->source()->id());
    $this->assertSame('succeeded', $restricted['state']);
    $this->assertSame(0, $restricted['opportunity_id']);
    $contact = $this->container->get('entity_type.manager')->getStorage('entity_test')->load($restricted['contact_id']);
    if (!$contact instanceof ContentEntityInterface) {
      throw new \LogicException('The persisted synthetic contact is missing.');
    }
    $contact->set('client_user', $this->owner->id())->save();
    $this->config('agency_draft_test.policy')->set('allow_opportunity', TRUE)->set('merge_hint', [42])->save();
    $ambiguous = $this->drafts()->draftFromSubmission((int) $this->source()->id());
    $this->assertSame('pending_reconcile', $ambiguous['state']);
    $this->assertSame(0, $ambiguous['opportunity_id']);
    $this->assertSame(0, $this->rows('entity_test_rev'));
    $this->assertSame(0, $this->rows('entity_test_mulrev'));
    $this->assertSame(2, $this->rows('draft_claims'));
  }

  /**
   * An unavailable claim cannot commit a successful empty receipt.
   */
  public function testIntakeDraftMissingClaimRollsBackAndRetries(): void {
    $source = $this->source();
    $this->missingClaim = TRUE;
    try {
      $this->drafts()->draftFromSubmission((int) $source->id());
      $this->fail('Missing claims must leave the source retryable.');
    }
    catch (\LogicException) {
      foreach (['entity_test', 'entity_test_rev', 'entity_test_mulrev', 'draft_receipts', 'draft_evidence'] as $table) {
        $this->assertSame(0, $this->rows($table));
      }
    }
    $this->missingClaim = FALSE;
    $this->assertSame('succeeded', $this->drafts()->draftFromSubmission((int) $source->id())['state']);
    $this->assertSame(1, $this->rows('draft_receipts'));
  }

  /**
   * An unmatched linked-only source completes without drafting any records.
   */
  public function testLinkedOnlyUnmatchedCompletesAndReplays(): void {
    $this->config('agency_draft_test.policy')->set('mode', 'activity_on_linked_only')->save();
    $this->missingClaim = TRUE;
    $source = $this->source();
    $result = $this->drafts()->draftFromSubmission((int) $source->id());
    $this->assertSame(['state' => 'skipped', 'contact_id' => 0, 'opportunity_id' => 0], $result);
    $this->assertSame(1, $this->rows('draft_receipts'));
    foreach (['entity_test', 'entity_test_rev', 'entity_test_mulrev', 'draft_claims', 'draft_evidence'] as $table) {
      $this->assertSame(0, $this->rows($table));
    }
    // A later policy change must not turn a completed no-op into a lead.
    $this->config('agency_draft_test.policy')->set('mode', 'contact_activity_opportunity')->save();
    $this->missingClaim = FALSE;
    $this->assertSame($result, $this->drafts()->draftFromSubmission($source->uuid()));
    $this->assertSame(0, $this->rows('entity_test'));
    $this->assertSame(1, $this->rows('draft_receipts'));
  }

  /**
   * Linked-only adapter failures still roll back and permit a later retry.
   */
  public function testLinkedOnlyClaimFailureRemainsRetryable(): void {
    $this->config('agency_draft_test.policy')->set('mode', 'activity_on_linked_only')->save();
    $this->claimFailure = TRUE;
    $this->missingClaim = TRUE;
    $source = $this->source();
    try {
      $this->drafts()->draftFromSubmission((int) $source->id());
      $this->fail('An adapter failure must not complete the source.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Synthetic claim adapter failure.', $error->getMessage());
      $this->assertSame(0, $this->rows('draft_receipts'));
    }
    $this->claimFailure = FALSE;
    $this->assertSame('skipped', $this->drafts()->draftFromSubmission((int) $source->id())['state']);
    $this->assertSame(1, $this->rows('draft_receipts'));
    $this->assertSame(0, $this->rows('entity_test'));
  }

  /**
   * A blocked owner stops the worker, leaving the source available to retry.
   */
  public function testIntakeDraftOwnerRefusalAndRetry(): void {
    $source = $this->source();
    $this->owner->block()->save();
    try {
      $this->drafts()->draftFromSubmission((int) $source->id());
      $this->fail('An inactive owner must not own an intake write.');
    }
    catch (\LogicException) {
      $this->assertSame(0, $this->rows('draft_receipts'));
      $this->assertSame(0, $this->rows('entity_test'));
    }
    $this->owner->activate()->save();
    $this->assertSame('succeeded', $this->drafts()->draftFromSubmission((int) $source->id())['state']);
  }

  /**
   * Required evidence failure rolls back all draft writes and the receipt.
   */
  public function testIntakeDraftAuditRollback(): void {
    $db = $this->container->get('database');
    $db->query('ALTER TABLE {draft_evidence} ADD CONSTRAINT reject_draft CHECK (record_id < 0)');
    $source = $this->source();
    try {
      $this->drafts()->draftFromSubmission((int) $source->id());
      $this->fail('Evidence failure must abort the draft.');
    }
    catch (IntegrityConstraintViolationException) {
      foreach (['entity_test', 'entity_test_rev', 'entity_test_mulrev', 'draft_claims', 'draft_receipts'] as $table) {
        $this->assertSame(0, $this->rows($table));
      }
    }
    $db->query('ALTER TABLE {draft_evidence} DROP CONSTRAINT reject_draft');
    $this->assertSame('succeeded', $this->drafts()->draftFromSubmission((int) $source->id())['state']);
  }

  /**
   * Independent first arrivals wait before creating contacts or receipts.
   */
  public function testIntakeDraftIndependentWriter(): void {
    $source = $this->source();
    $db = $this->container->get('database');
    Database::addConnectionInfo('draft_other', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'draft_other');
    $args = [':key' => 'synthetic.draft-email:buyer@example.net'];
    $other->query('SELECT pg_advisory_lock(hashtextextended(:key, 0))', $args);
    $db->query("SET lock_timeout = '100ms'");
    try {
      $this->drafts()->draftFromSubmission((int) $source->id());
      $this->fail('A competing first arrival must block the worker.');
    }
    catch (DatabaseExceptionWrapper) {
      $this->assertSame(0, $this->rows('entity_test'));
      $this->assertSame(0, $this->rows('draft_receipts'));
    }
    finally {
      $db->query('RESET lock_timeout');
      $other->query('SELECT pg_advisory_unlock(hashtextextended(:key, 0))', $args);
      Database::closeConnection('default', 'draft_other');
      Database::removeConnection('draft_other');
    }
  }

  /**
   * Creates a saved, policy-owned source without transport handlers.
   */
  private function source(): WebformSubmission {
    $source = WebformSubmission::create([
      'webform_id' => 'sales',
      'data' => [
        'email' => 'buyer@example.net',
        'name' => 'Synthetic buyer',
        'organization' => 'Synthetic organization',
      ],
    ]);
    $source->save();
    return $source;
  }

  /**
   * Supplies current configuration, saved entities, claims and SQL evidence.
   */
  private function drafts(): InquiryDrafts {
    $entities = $this->container->get('entity_type.manager');
    $db = $this->container->get('database');
    $policy = fn() => $this->config('agency_draft_test.policy');
    $context = $this->createMock(InquiryDraftContextInterface::class);
    $context->method('declaration')->willReturnCallback(static fn() => $policy()->get('declared') ? [
      'trail' => $policy()->get('trail'),
      'opportunity_when' => [],
    ] : NULL);
    $context->method('allows')->willReturnCallback(static fn() => $policy()->get('enabled') === TRUE);
    $context->method('mode')->willReturnCallback(static fn() => $policy()->get('mode'));
    $context->method('values')->willReturnCallback(static fn(WebformSubmissionInterface $source) => $source->getData());
    $context->method('owner')->willReturnCallback(function () use ($entities) {
      $owner = $entities->getStorage('user')->loadUnchanged($this->owner->id());
      return $owner->isActive() && $owner->hasPermission('administer site configuration') ? $owner : NULL;
    });
    $context->method('attribution')->willReturn(['touch' => [], 'content' => []]);
    $context->method('claim')->willReturnCallback(function (int $id) use ($entities, $db, $policy) {
      if ($this->claimFailure) {
        throw new \RuntimeException('Synthetic claim adapter failure.');
      }
      if ($this->missingClaim) {
        return NULL;
      }
      $sources = $entities->getStorage('webform_submission');
      $sources->resetCache([$id]);
      $source = $sources->load($id);
      $ids = $entities->getStorage('entity_test')->getQuery()->accessCheck(FALSE)->condition('email_match_key', ContactEmail::key($source->getElementData('email')))->execute();
      $db->merge('draft_claims')->key('source_uuid', $source->uuid())->insertFields([
        'source_uuid' => $source->uuid(),
        'claims' => json_encode(['name' => 'Synthetic buyer']),
      ])->execute();
      return [
        'contact_id' => $ids ? (int) reset($ids) : 0,
        'merge_hint' => $policy()->get('merge_hint'),
        'allow_opportunity' => $policy()->get('allow_opportunity'),
        'link_only' => FALSE,
      ];
    });
    $records = $this->createMock(InquiryDraftRecordsInterface::class);
    $records->method('persist')->willReturnCallback(static function (ContentEntityInterface $record) use ($db) {
      $record->set('name', $record->get('label')->value ?? $record->get('title')->value ?? 'Synthetic activity');
      if ($record->getEntityTypeId() === 'entity_test') {
        $record->set('email_match_key', ContactEmail::key($record->get('email')->value));
      }
      $record->save();
      $db->insert('draft_evidence')->fields(['record_id' => $record->id()])->execute();
    });
    $records->method('attributeContact')->willReturnCallback(static fn(int $id) => $entities->getStorage('entity_test')->loadUnchanged($id));
    $records->method('flagInbound')->willReturnCallback(static fn(int $id) => $entities->getStorage('entity_test_rev')->loadUnchanged($id));
    return new InquiryDrafts(
      $db, $entities, $this->container->get('email.validator'),
      $this->container->get('logger.factory')->get('agency'), $context, $records,
      ['contact' => 'entity_test', 'opportunity' => 'entity_test_rev', 'activity' => 'entity_test_mulrev'],
      'draft_receipts', 'draft_claims', 'synthetic.draft-email:',
    );
  }

  /**
   * Counts committed SQL rows.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table, 'r')->countQuery()->execute()->fetchField();
  }

}
