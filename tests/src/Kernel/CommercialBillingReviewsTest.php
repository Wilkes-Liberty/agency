<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\BillingReviews;
use Drupal\agency_commercial\SharedCommercialSequence;
use Drupal\Tests\agency\Traits\CommercialSequenceFixtureTrait;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Exercises append-only commercial approval with real transactional evidence.
 *
 * Failure modes: stale review, changed evidence, denied/revoked reviewer,
 * missing conditional facts, changed replay, unavailable audit, failed COMMIT,
 * outer rollback and a competing subject-wide writer. Read paths must reject
 * current permission/evidence changes, hold the same lock during authorization,
 * and report deferred commit failure before returning a token or status.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialBillingReviewsTest extends KernelTestBase {

  use CommercialSequenceFixtureTrait;

  /**
   * Optional explicit allocation selected only by the integration case.
   */
  private ?SharedCommercialSequence $sequence = NULL;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'agency', 'agency_commercial'];

  /**
   * Synthetic current authorization.
   */
  private bool $allowed = TRUE;

  /**
   * Current subject-specific view authorization.
   */
  private bool $subjectAllowed = TRUE;

  /**
   * Current eligibility of the stored reviewer.
   */
  private bool $reviewerAllowed = TRUE;

  /**
   * Current source evidence availability.
   */
  private bool $available = TRUE;

  /**
   * Required audit outage.
   */
  private bool $auditFails = FALSE;

  /**
   * Current evidence digest and conditional facts.
   *
   * @var array<string, string|bool>
   */
  private array $facts;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Commercial review serialization requires PostgreSQL.');
    }
    $fields = ['id' => ['type' => 'serial', 'not null' => TRUE]];
    foreach (['profile_id', 'opportunity_id', 'reviewer', 'created'] as $name) {
      $fields[$name] = ['type' => 'int', 'not null' => TRUE];
    }
    foreach (['decision', 'evidence_hash', 'tax_review', 'po_review'] as $name) {
      $fields[$name] = ['type' => 'varchar', 'length' => 64, 'not null' => TRUE];
    }
    $db->schema()->createTable('billing_reviews', ['fields' => $fields, 'primary key' => ['id']]);
    $db->schema()->createTable('billing_review_evidence', [
      'fields' => [
        'review_id' => ['type' => 'int', 'not null' => TRUE],
        'profile_id' => ['type' => 'int', 'not null' => TRUE],
      ],
    ]);
    $this->facts = ['token' => hash('sha256', 'current signed evidence'), 'tax_present' => FALSE, 'po_present' => FALSE];
  }

  /**
   * Exact lost-response retries retain one receipt and subject identity.
   */
  public function testBillingReviewReplayAndSubject(): void {
    $this->sequence = $this->sharedSequence('billing_reviews');
    $this->approve();
    $first = $this->writer()->latest(11);
    $this->assertSame(2001, (int) $first['id']);
    $this->approve();
    $this->assertSame($first, $this->writer()->latest(11));
    $this->assertSame(1, $this->rows('billing_reviews'));
    $this->assertSame(1, $this->rows('billing_review_evidence'));
    $this->writer()->review(11, 21, '', (int) $first['id'], 'revoke', FALSE, '', '');
    $this->writer()->review(11, 21, '', (int) $first['id'], 'revoke', FALSE, '', '');
    try {
      $this->writer()->review(11, 22, '', (int) $first['id'], 'revoke', FALSE, '', '');
      $this->fail('A retry cannot change its opportunity.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('newer billing review', $error->getMessage());
    }
    $this->assertSame(2, $this->rows('billing_reviews'));
    $this->assertSame(2, $this->rows('billing_review_evidence'));
    $this->assertSame(2, $this->sequenceReservations());
  }

  /**
   * Current permission, signed evidence and conditional facts must all qualify.
   */
  public function testBillingReviewDenialAndFacts(): void {
    $this->allowed = FALSE;
    try {
      $this->approve();
      $this->fail('A denied actor must not append a review.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(0, $this->rows('billing_reviews'));
    }
    $this->allowed = TRUE;
    foreach ([
      [FALSE, 'not_applicable', 'not_applicable'],
      [TRUE, 'provided', 'not_applicable'],
      [TRUE, 'unknown', 'not_applicable'],
    ] as [$signed, $tax, $po]) {
      try {
        $this->writer()->review(11, 21, $this->facts['token'], 0, 'approve', $signed, $tax, $po);
        $this->fail('Incomplete current evidence must refuse approval.');
      }
      catch (\LogicException) {
        $this->assertSame(0, $this->rows('billing_review_evidence'));
      }
    }
    $this->facts['tax_present'] = TRUE;
    $this->writer()->review(11, 21, $this->facts['token'], 0, 'approve', TRUE, 'provided', 'not_applicable');
    $this->assertSame(1, $this->rows('billing_reviews'));
  }

  /**
   * Neither a stored approval nor its former reviewer grants lasting authority.
   */
  public function testBillingReviewCurrentEvidenceAndReviewer(): void {
    $this->approve();
    $review = $this->writer()->latest(11);
    $this->assertTrue($this->writer()->isCurrent($review, $this->facts));
    $this->reviewerAllowed = FALSE;
    $this->assertFalse($this->writer()->isCurrent($review, $this->facts));
    $this->reviewerAllowed = TRUE;
    $this->facts['token'] = hash('sha256', 'changed evidence');
    $this->assertFalse($this->writer()->isCurrent($review, $this->facts));
    try {
      $this->approve();
      $this->fail('A changed source needs a current review token.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('newer billing review', $error->getMessage());
    }
    $this->assertSame(1, $this->rows('billing_reviews'));
    $this->container->get('database')->update('billing_reviews')->fields(['evidence_hash' => ''])->execute();
    $this->facts['token'] = '';
    $this->assertFalse($this->writer()->isCurrent($this->writer()->latest(11), $this->facts));
  }

  /**
   * Revocation remains possible even when signed evidence becomes unavailable.
   */
  public function testBillingReviewRevocationDuringOutage(): void {
    $this->approve();
    $review = $this->writer()->latest(11);
    $this->available = FALSE;
    $this->writer()->review(11, 0, '', (int) $review['id'], 'revoke', FALSE, '', '');
    $current = $this->writer()->latest(11);
    $this->assertSame('revoke', $current['decision']);
    $this->assertSame(0, (int) $current['opportunity_id']);
    $this->writer()->review(11, 0, '', (int) $review['id'], 'revoke', FALSE, '', '');
    $this->assertSame((int) $current['id'], (int) $this->writer()->latest(11)['id']);
    $this->assertSame('', $current['evidence_hash']);
    $this->assertFalse($this->writer()->isCurrent($current, $this->facts));
  }

  /**
   * Missing evidence never permits approval or bypasses current revoke access.
   */
  public function testBillingReviewZeroOpportunityScope(): void {
    try {
      $this->writer()->review(11, 0, '', 0, 'approve', TRUE, 'not_applicable', 'not_applicable');
      $this->fail('Approval must still bind a positive opportunity.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame(0, $this->rows('billing_reviews'));
    }
    foreach (['allowed', 'subjectAllowed'] as $permission) {
      $this->{$permission} = FALSE;
      try {
        $this->writer()->review(11, 0, '', 0, 'revoke', FALSE, '', '');
        $this->fail('Revocation still requires current reviewer and subject access.');
      }
      catch (AccessDeniedHttpException) {
        $this->assertSame(0, $this->rows('billing_reviews'));
        $this->assertSame(0, $this->rows('billing_review_evidence'));
      }
      finally {
        $this->{$permission} = TRUE;
      }
    }
    $this->available = FALSE;
    $this->writer()->review(11, 0, '', 0, 'revoke', FALSE, '', '');
    $this->assertSame('revoke', $this->writer()->latest(11)['decision']);
    $this->assertSame(1, $this->rows('billing_review_evidence'));
  }

  /**
   * Required evidence and review state roll back together, then retry cleanly.
   */
  public function testBillingReviewEvidenceRollback(): void {
    $this->auditFails = TRUE;
    try {
      $this->approve();
      $this->fail('Required evidence failure must abort the review.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Required review evidence unavailable.', $error->getMessage());
    }
    $this->assertSame(0, $this->rows('billing_reviews'));
    $this->assertSame(0, $this->rows('billing_review_evidence'));
    $this->auditFails = FALSE;
    $this->approve();
    $this->assertSame(1, $this->rows('billing_reviews'));
  }

  /**
   * A deferred COMMIT failure cannot return a successful approval.
   */
  public function testBillingReviewDeferredCommitFailure(): void {
    $db = $this->container->get('database');
    $db->query('CREATE TABLE {billing_parent} (id integer PRIMARY KEY)');
    $db->query('ALTER TABLE {billing_review_evidence} ADD CONSTRAINT deferred_review FOREIGN KEY (profile_id) REFERENCES {billing_parent} (id) DEFERRABLE INITIALLY DEFERRED');
    try {
      $this->approve();
      $this->fail('Deferred evidence failure must be reported.');
    }
    catch (\PDOException | IntegrityConstraintViolationException $error) {
      $this->assertStringContainsString('deferred_review', $error->getMessage());
    }
    finally {
      $db->query('ALTER TABLE {billing_review_evidence} DROP CONSTRAINT deferred_review');
    }
    $this->assertSame(0, $this->rows('billing_reviews'));
    $this->assertSame(0, $this->rows('billing_review_evidence'));
    $this->approve();
    $this->assertSame(1, $this->rows('billing_reviews'));
  }

  /**
   * Review commits join a caller transaction and disappear on outer rollback.
   */
  public function testBillingReviewCallerRollback(): void {
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    $this->approve();
    $this->assertSame(1, $this->rows('billing_reviews'));
    IntakeTransaction::rollBack($db, $transaction);
    $this->assertSame(0, $this->rows('billing_reviews'));
    $this->assertSame(0, $this->rows('billing_review_evidence'));
    $this->approve();
    $this->assertSame(1, $this->rows('billing_reviews'));
  }

  /**
   * Different opportunities cannot bypass the same subject-wide review lock.
   */
  public function testBillingReviewIndependentWriter(): void {
    $db = $this->container->get('database');
    Database::addConnectionInfo('review_competitor', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'review_competitor');
    $other->query("SET lock_timeout = '100ms'");
    $transaction = $db->startTransaction();
    try {
      $this->approve();
      try {
        $other->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [':key' => 'synthetic.billing:11']);
        $this->fail('A competing subject review must be excluded.');
      }
      catch (\Exception $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      IntakeTransaction::commit($transaction);
    }
    finally {
      Database::closeConnection('default', 'review_competitor');
      Database::removeConnection('review_competitor');
    }
    $this->assertSame(1, $this->rows('billing_reviews'));
  }

  /**
   * Read tokens and current status never authorize stale policy or reviewers.
   */
  public function testBillingReadCurrentAuthorization(): void {
    $this->assertSame(0, $this->writer()->reviewId(11));
    $this->assertFalse($this->writer()->status(11));
    $this->approve();
    $this->assertSame(1, $this->writer()->reviewId(11));
    $this->assertSame($this->facts, $this->writer()->inspect(11, 21));
    $this->assertTrue($this->writer()->status(11));
    $this->reviewerAllowed = FALSE;
    $this->assertFalse($this->writer()->status(11));
    $this->reviewerAllowed = TRUE;
    $this->available = FALSE;
    $this->assertFalse($this->writer()->status(11));
    $this->available = TRUE;
    $this->allowed = FALSE;
    foreach (['reviewId', 'inspect', 'status'] as $method) {
      try {
        $reader = $this->writer();
        if ($method === 'inspect') {
          $reader->inspect(11, 21);
        }
        else {
          $reader->$method(11);
        }
        $this->fail('Denied reads must not return commercial evidence.');
      }
      catch (AccessDeniedHttpException) {
        $this->assertSame(1, $this->rows('billing_reviews'));
      }
    }
  }

  /**
   * Subject denial propagates for absent, approved, revoked and failed policy.
   */
  public function testBillingStatusSubjectAccessEveryPath(): void {
    foreach (['absent', 'approved', 'outage', 'revoked'] as $state) {
      $this->subjectAllowed = TRUE;
      if ($state === 'approved') {
        $this->approve();
      }
      elseif ($state === 'outage') {
        $this->available = FALSE;
      }
      elseif ($state === 'revoked') {
        $this->writer()->review(11, 21, '', 1, 'revoke', FALSE, '', '');
      }
      $this->subjectAllowed = FALSE;
      try {
        $this->writer()->status(11);
        $this->fail('Subject denial must propagate for ' . $state);
      }
      catch (AccessDeniedHttpException $error) {
        $this->assertSame('Subject access denied.', $error->getMessage());
      }
    }
  }

  /**
   * Every read completes its transaction before exposing a successful result.
   */
  public function testBillingReadCommitFailures(): void {
    $this->approve();
    $db = $this->container->get('database');
    $db->query('CREATE TABLE {billing_read_parent} (id integer PRIMARY KEY)');
    $db->query('CREATE TABLE {billing_read_child} (id integer REFERENCES {billing_read_parent}(id) DEFERRABLE INITIALLY DEFERRED)');
    try {
      foreach (['reviewId', 'inspect', 'status'] as $method) {
        $reader = $this->writer(static function () use ($db): void {
          $db->insert('billing_read_child')->fields(['id' => 99])->execute();
        });
        try {
          if ($method === 'inspect') {
            $reader->inspect(11, 21);
          }
          else {
            $reader->$method(11);
          }
          $this->fail('Read commit failure must not return success.');
        }
        catch (\PDOException | IntegrityConstraintViolationException $error) {
          $this->assertStringContainsString('billing_read_child', $error->getMessage());
        }
        $this->assertSame(0, $this->rows('billing_read_child'));
        $this->assertTrue($this->writer()->status(11));
      }
    }
    finally {
      $db->schema()->dropTable('billing_read_child');
      $db->schema()->dropTable('billing_read_parent');
    }
  }

  /**
   * Reads acquire the subject lock before checking current caller authority.
   */
  public function testBillingReadAuthorizationUnderLock(): void {
    $db = $this->container->get('database');
    Database::addConnectionInfo('read_competitor', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'read_competitor');
    $other->query("SET lock_timeout = '100ms'");
    try {
      foreach (['reviewId', 'inspect', 'status'] as $method) {
        $reader = $this->writer(function () use ($db, $other): void {
          $this->assertTrue($db->inTransaction());
          try {
            $other->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [':key' => 'synthetic.billing:11']);
            $this->fail('Authorization must occur under the subject lock.');
          }
          catch (\Exception $error) {
            $this->assertStringContainsString('lock timeout', $error->getMessage());
          }
        });
        if ($method === 'inspect') {
          $reader->inspect(11, 21);
        }
        else {
          $reader->$method(11);
        }
        // The owned read scope must release its lock before returning.
        $other->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [':key' => 'synthetic.billing:11']);
      }
    }
    finally {
      Database::closeConnection('default', 'read_competitor');
      Database::removeConnection('read_competitor');
    }
  }

  /**
   * Exact review/opportunity binding preserves the private instruction shape.
   */
  public function testBillingInstructionEvidenceBinding(): void {
    $this->approve();
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    try {
      $source = fn(): array => $this->projection();
      $result = $this->writer()->instructionEvidence(11, 21, 1, TRUE, $source);
      $this->assertSame($this->projection()['facts'] + ['review' => $this->writer()->latest(11)], $result);
      $this->assertArrayNotHasKey('tax_present', $result);
      foreach ([[11, 22, 1], [11, 21, 2], [12, 21, 1]] as [$profile, $opportunity, $review]) {
        try {
          $this->writer()->instructionEvidence($profile, $opportunity, $review, TRUE, $source);
          $this->fail('Changed review binding must be refused.');
        }
        catch (\LogicException $error) {
          $this->assertStringContainsString('Current approval', $error->getMessage());
        }
      }
      $this->allowed = FALSE;
      $this->assertSame($result, $this->writer()->instructionEvidence(11, 21, 1, FALSE, $source));
      $this->reviewerAllowed = FALSE;
      try {
        $this->writer()->instructionEvidence(11, 21, 1, FALSE, $source);
        $this->fail('Machine checks must retain current reviewer authority.');
      }
      catch (\LogicException $error) {
        $this->assertStringContainsString('no longer current', $error->getMessage());
      }
      IntakeTransaction::commit($transaction);
    }
    finally {
      IntakeTransaction::rollBack($db, $transaction);
    }
  }

  /**
   * Collection binds current subject/account and never borrows caller roles.
   */
  public function testBillingCollectionCurrentSubject(): void {
    $uuid = '11111111-1111-4111-8111-111111111111';
    $subject = static fn(): int => 11;
    $source = fn(): array => $this->projection();
    $this->assertSame('deny', $this->writer()->collection($uuid, 'AC-001', $subject, $source));
    $this->approve();
    $this->allowed = FALSE;
    $this->assertSame('allow', $this->writer()->collection($uuid, 'ac-001', $subject, $source));
    $this->assertSame('deny', $this->writer()->collection($uuid, 'OTHER', $subject, $source));
    $this->assertSame('deny', $this->writer()->collection('invalid', 'AC-001', $subject, $source));
    $this->assertSame('deny', $this->writer()->collection($uuid, 'AC-001', static fn(): int => 0, $source));
    $this->assertSame('deny', $this->writer()->collection('22222222-2222-4222-8222-222222222222', 'AC-001', $subject, $source));
    $this->reviewerAllowed = FALSE;
    $this->assertSame('deny', $this->writer()->collection($uuid, 'AC-001', $subject, $source));
    $this->reviewerAllowed = TRUE;
    $this->facts['token'] = hash('sha256', 'Changed current evidence');
    $this->assertSame('deny', $this->writer()->collection($uuid, 'AC-001', $subject, $source));
    $this->assertSame('unavailable', $this->writer()->collection($uuid, 'AC-001', $subject, static fn() => throw new \RuntimeException('Source outage')));
    $this->assertSame('deny', $this->writer()->collection($uuid, 'AC-001', $subject, static fn() => throw new \LogicException('Source refused')));
  }

  /**
   * Conditional presence cannot be smuggled into the immutable facts object.
   */
  public function testBillingCollectionConditionalPresence(): void {
    $this->facts['tax_present'] = TRUE;
    $this->facts['po_present'] = TRUE;
    $this->writer()->review(11, 21, $this->facts['token'], 0, 'approve', TRUE, 'provided', 'provided');
    $uuid = '11111111-1111-4111-8111-111111111111';
    $subject = static fn(): int => 11;
    $source = fn(): array => $this->projection();
    $this->assertSame('allow', $this->writer()->collection($uuid, 'AC-001', $subject, $source));
    $this->facts['tax_present'] = FALSE;
    $this->assertSame('deny', $this->writer()->collection($uuid, 'AC-001', $subject, $source));
    $spoof = $this->projection();
    $spoof['facts']['tax_present'] = TRUE;
    $this->assertSame('deny', $this->writer()->collection($uuid, 'AC-001', $subject, static fn(): array => $spoof));
  }

  /**
   * A failed collection commit returns unavailable and recovers its connection.
   */
  public function testBillingCollectionCommitFailure(): void {
    $this->approve();
    $db = $this->container->get('database');
    $db->query('CREATE TABLE {billing_collection_parent} (id integer PRIMARY KEY)');
    $db->query('CREATE TABLE {billing_collection_child} (id integer REFERENCES {billing_collection_parent}(id) DEFERRABLE INITIALLY DEFERRED)');
    try {
      $source = function () use ($db): array {
        $db->insert('billing_collection_child')->fields(['id' => 99])->execute();
        return $this->projection();
      };
      $uuid = '11111111-1111-4111-8111-111111111111';
      $this->assertSame('unavailable', $this->writer()->collection($uuid, 'AC-001', static fn(): int => 11, $source));
      $this->assertSame(0, $this->rows('billing_collection_child'));
      $this->assertSame('allow', $this->writer()->collection($uuid, 'AC-001', static fn(): int => 11, fn(): array => $this->projection()));
    }
    finally {
      $db->schema()->dropTable('billing_collection_child');
      $db->schema()->dropTable('billing_collection_parent');
    }
  }

  /**
   * Separates private stable facts from currently permitted conditional facts.
   */
  private function projection(): array {
    return [
      'facts' => [
        'token' => $this->facts['token'],
        'profile_uuid' => '11111111-1111-4111-8111-111111111111',
        'account_number' => 'AC-001',
        'billing' => ['legal_name' => 'Synthetic client'],
      ],
      'tax_present' => $this->facts['tax_present'],
      'po_present' => $this->facts['po_present'],
    ];
  }

  /**
   * Uses production SQL with synthetic current policy and required evidence.
   */
  private function writer(?\Closure $readProbe = NULL): BillingReviews {
    return new BillingReviews($this->container->get('database'), 'billing_reviews', 'synthetic.billing:',
      function (bool $write) use ($readProbe): void {
        if (!$write && $readProbe !== NULL) {
          $readProbe();
        }
        if (!$this->allowed) {
          throw new AccessDeniedHttpException();
        }
      },
      function (): array {
        if (!$this->available) {
          throw new \LogicException('Source evidence unavailable.');
        }
        return $this->facts;
      },
      function (): void {
        if (!$this->subjectAllowed) {
          throw new AccessDeniedHttpException('Subject access denied.');
        }
      },
      fn(int $id): bool => $id === 7 && $this->reviewerAllowed,
      static fn(): int => 7,
      function (int $profile, int $id): void {
        $this->container->get('database')->insert('billing_review_evidence')->fields([
          'review_id' => $id,
          'profile_id' => $profile,
        ])->execute();
        if ($this->auditFails) {
          throw new \RuntimeException('Required review evidence unavailable.');
        }
      },
      $this->sequence,
    );
  }

  /**
   * Appends an approval for the current synthetic evidence.
   */
  private function approve(): void {
    $this->writer()->review(11, 21, $this->facts['token'], 0, 'approve', TRUE, 'not_applicable', 'not_applicable');
  }

  /**
   * Counts committed review/evidence records.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

}
