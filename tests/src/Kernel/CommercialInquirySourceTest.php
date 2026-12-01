<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\InquirySource;
use Drupal\agency_commercial\ReviewedInquiry;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reads authorized Webform source data and server-owned delivery state.
 *
 * Failures: revoked access, blocked account, undeclared/draft sources, stale
 * in-memory submissions, and pending delivery mistaken for a completed receipt.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialInquirySourceTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'file', 'node', 'path',
    'path_alias', 'webform', 'entity_test', 'agency', 'agency_commercial',
  ];

  /**
   * The host's current delivery observation, never a request value.
   */
  private ?string $delivery = 'SYNTHETIC-1';

  /**
   * Simulates a delivery store changing independently of the submission lock.
   */
  private bool $changeDeliveryAfterRead = FALSE;

  /**
   * Whether the host still declares this as a reviewable inquiry.
   */
  private bool $declared = TRUE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('webform_submission');
    $this->installEntitySchema('entity_test');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'webform']);
    $this->createUser([], 'root', TRUE);
    $this->setCurrentUser($this->createUser(['administer site configuration', 'view any webform submission']));
    foreach (['sales', 'support'] as $id) {
      Webform::create([
        'id' => $id,
        'title' => 'Synthetic source',
        'elements' => "subject:\n  '#type': textfield\n",
      ])->save();
    }
  }

  /**
   * Tokens use stored data and change with either source or delivery edits.
   */
  public function testInquiryTokenUsesCurrentStoredValues(): void {
    $source = $this->source();
    $reader = $this->reader();
    $first = $reader->token($source);
    $source->setElementData('subject', 'Unsaved client value');
    $this->assertSame($first, $reader->token($source));
    $source->save();
    $second = $reader->token($source);
    $this->assertNotSame($first, $second);
    $this->delivery = 'SYNTHETIC-2';
    $this->assertNotSame($second, $reader->token($source));
    $this->assertSame('SYNTHETIC-2', $reader->reference((int) $source->id()));
  }

  /**
   * Source access is checked for the actual current account on every read.
   */
  public function testInquirySourceRechecksCurrentAccount(): void {
    $source = $this->source();
    $reader = $this->reader();
    $this->assertSame($source->id(), $reader->source((int) $source->id())->id());
    $this->setCurrentUser($this->createUser(['administer site configuration']));
    $this->expectException(AccessDeniedHttpException::class);
    $reader->token($source);
  }

  /**
   * A blocked account cannot reuse an already-hydrated current-user proxy.
   */
  public function testInquirySourceRejectsBlockedAccount(): void {
    $source = $this->source();
    $reader = $this->reader();
    $this->assertSame($source->id(), $reader->source((int) $source->id())->id());
    $actor = $this->container->get('entity_type.manager')->getStorage('user')->loadUnchanged($this->container->get('current_user')->id());
    $actor->block()->save();
    $this->expectException(AccessDeniedHttpException::class);
    $reader->source((int) $source->id());
  }

  /**
   * Support, undeclared and draft submissions never enter the sales review.
   */
  public function testInquirySourceRejectsUnreviewableSubmissions(): void {
    $source = $this->source('support');
    $draft = $this->source();
    $draft->set('in_draft', TRUE)->save();
    foreach ([$source, $draft] as $refused) {
      try {
        $this->reader()->source((int) $refused->id());
        $this->fail('An ineligible source must not be reviewable.');
      }
      catch (AccessDeniedHttpException $error) {
        $this->assertSame(403, $error->getStatusCode());
      }
    }
    $source = $this->source();
    $this->declared = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $this->reader()->source((int) $source->id());
  }

  /**
   * An unknown delivery is never interpreted as successful external execution.
   */
  public function testInquirySourceRejectsUncertainDelivery(): void {
    $source = $this->source();
    $this->delivery = NULL;
    $this->expectException(\LogicException::class);
    $this->reader()->token($source);
  }

  /**
   * Creates a saved receipt without transport handlers or notifications.
   */
  private function source(string $form = 'sales'): WebformSubmission {
    $source = WebformSubmission::create(['webform_id' => $form, 'data' => ['subject' => 'Synthetic inquiry']]);
    $source->save();
    return $source;
  }

  /**
   * Supplies explicit host policy and its current delivery adapter.
   */
  private function reader(): InquirySource {
    return new InquirySource(
      $this->container->get('database'),
      $this->container->get('entity_type.manager'),
      $this->container->get('current_user'),
      static fn($actor) => $actor->hasPermission('administer site configuration'),
      fn($form) => $this->declared && $form->id() === 'sales',
      function (int $id): ?string {
        $reference = $this->delivery;
        if ($this->changeDeliveryAfterRead) {
          $this->delivery = 'SYNTHETIC-2';
        }
        return $reference;
      },
    );
  }

  /**
   * A stale token or forged linkage cannot create a record.
   */
  public function testReviewedInquiryRejectsChangedSourceAndLinkage(): void {
    if ($this->container->get('database')->driver() !== 'pgsql') {
      $this->markTestSkipped('Reviewed intake uses PostgreSQL writer exclusion.');
    }
    $source = $this->source();
    $token = $this->reader()->token($source);
    $source->setElementData('subject', 'Saved correction')->save();
    $current = $this->reader()->token($source);
    $cases = [
      [$token, [], TRUE],
      [$current, ['external_key' => 'FORGED-1'], TRUE],
      [$current, ['source' => 'forged'], TRUE],
      [$current, [], FALSE],
    ];
    foreach ($cases as [$candidate, $values, $sales]) {
      try {
        $this->review()->approve((int) $source->id(), $candidate, $values, $sales);
        $this->fail('The review must refuse stale or client-owned linkage.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame(0, (int) $this->container->get('database')->select('entity_test', 'e')->countQuery()->execute()->fetchField());
      }
    }
  }

  /**
   * A real SQL evidence failure rolls back a persisted record and allows retry.
   */
  public function testReviewedInquiryEvidenceRollbackAndRetry(): void {
    if ($this->container->get('database')->driver() !== 'pgsql') {
      $this->markTestSkipped('Reviewed intake uses PostgreSQL writer exclusion.');
    }
    $database = $this->container->get('database');
    $database->query('CREATE TABLE {inquiry_review_evidence} (id int CONSTRAINT refuse_review CHECK (id < 0))');
    $source = $this->source();
    $token = $this->reader()->token($source);
    $review = $this->review(static function ($record) use ($database) {
      $database->insert('inquiry_review_evidence')->fields(['id' => $record->id()])->execute();
    });
    try {
      $review->approve((int) $source->id(), $token, ['title' => 'Synthetic review'], TRUE);
      $this->fail('Required review evidence must fail the write.');
    }
    catch (IntegrityConstraintViolationException) {
      $this->assertSame(0, (int) $database->select('entity_test', 'e')->countQuery()->execute()->fetchField());
    }
    $database->query('ALTER TABLE {inquiry_review_evidence} DROP CONSTRAINT refuse_review');
    $record = $review->approve((int) $source->id(), $token, ['title' => 'Synthetic review'], TRUE);
    $this->assertNotNull($record->id());
    $this->assertSame(1, (int) $database->select('inquiry_review_evidence', 'e')->countQuery()->execute()->fetchField());
  }

  /**
   * Persists the inspected reference when independent delivery state changes.
   */
  public function testReviewedInquiryUsesInspectedDeliveryReference(): void {
    if ($this->container->get('database')->driver() !== 'pgsql') {
      $this->markTestSkipped('Reviewed intake uses PostgreSQL writer exclusion.');
    }
    $source = $this->source();
    $token = $this->reader()->token($source);
    $this->changeDeliveryAfterRead = TRUE;
    $record = $this->review()->approve((int) $source->id(), $token, ['title' => 'Synthetic review'], TRUE);
    $this->assertNotNull($record->id());
    $this->assertSame('SYNTHETIC-2', $this->delivery);
  }

  /**
   * Supplies a real Entity API writer and required SQL evidence callback.
   */
  private function review(?\Closure $evidence = NULL): ReviewedInquiry {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test');
    return new ReviewedInquiry(
      $this->container->get('database'),
      $this->reader(),
      'external_key',
      function (array $values, string $key, bool $agent, string $request) use ($storage) {
        $this->assertSame('SYNTHETIC-1', $values['external_key']);
        $this->assertSame('inbound', $values['source']);
        $this->assertSame(hash('sha256', 'source:' . $request), $key);
        $this->assertFalse($agent);
        $record = $storage->create(['name' => $values['title']]);
        $record->save();
        return $record;
      },
      $evidence ?? static function () {},
      static fn() => $storage->resetCache(),
    );
  }

}
