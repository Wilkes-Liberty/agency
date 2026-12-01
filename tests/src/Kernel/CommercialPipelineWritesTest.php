<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ActivityAppend;
use Drupal\agency_commercial\PipelineTransitions;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Runs pipeline writes against actual revisions, activities and SQL evidence.
 *
 * Failures: stale revisions, jumps through parked/lost history, changed replay,
 * revoked access, actor spoofing and partial writes when evidence fails.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialPipelineWritesTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_pipeline_test',
  ];

  /**
   * Current authorization supplied by the synthetic host.
   */
  private bool $allowed = TRUE;

  /**
   * Synthetic storage hook observation during a nested stage write.
   */
  private ?int $observedActivity = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if ($this->container->get('database')->driver() !== 'pgsql') {
      $this->markTestSkipped('The activity writer uses PostgreSQL advisory locks.');
    }
    foreach (['user', 'entity_test', 'entity_test_rev'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->setCurrentUser($this->createUser([], 'writer', TRUE));
    $this->container->get('database')->query('CREATE TABLE {pipeline_activity_requests} (request_key varchar(64) PRIMARY KEY, input_hash varchar(64) NOT NULL, activity_id integer NOT NULL)');
    $this->container->get('database')->query('CREATE TABLE {pipeline_evidence} (record_id integer, operation varchar(32))');
  }

  /**
   * A move commits its revision and activity, then rejects the stale token.
   */
  public function testPipelineMoveAndStaleRevision(): void {
    $source = $this->opportunity('inbound');
    $revision = (int) $source->getRevisionId();
    $result = $this->transitions()->move((int) $source->id(), $revision, 'qualified', 'Qualified buyer');
    $this->assertSame('qualified', $result->get('stage')->value);
    $this->assertNotSame($revision, (int) $result->getRevisionId());
    $this->assertSame(1, $this->rows('entity_test'));
    $this->assertSame(2, $this->rows('pipeline_evidence'));
    $this->expectException(\LogicException::class);
    $this->transitions()->move((int) $source->id(), $revision, 'discovery', 'Stale');
  }

  /**
   * A locked stage read must bypass cached state from before another write.
   */
  public function testPipelineLockedStateRefreshesCache(): void {
    $source = $this->opportunity('inbound');
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $cached = $storage->load($source->id());
    if (!$cached instanceof ContentEntityInterface) {
      throw new \LogicException('Synthetic opportunity must exist.');
    }
    $this->assertSame('inbound', $cached->get('stage')->value);
    $db = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $db->update($table)->fields(['stage' => 'won'])->condition('id', $source->id())->execute();
    }
    try {
      $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'qualified', 'Stale stage');
      $this->fail('A cached opportunity must not reopen a current win.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('after a win', $error->getMessage());
    }
    $this->assertSame('won', $db->select('entity_test_rev')->fields('entity_test_rev', ['stage'])->condition('id', $source->id())->execute()->fetchField());
    $this->assertSame(0, $this->rows('entity_test'));
    $this->assertSame(0, $this->rows('pipeline_evidence'));
  }

  /**
   * Replay authorization must see the current activity rather than its cache.
   */
  public function testActivityReplayRefreshesCurrentAuthorization(): void {
    $values = ['summary' => 'First note', 'opportunity' => 17];
    $first = $this->activities(NULL, 'entity_test_rev')->append($values, 'synthetic-request-001');
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $cached = $storage->load($first->id());
    if (!$cached instanceof ContentEntityInterface) {
      throw new \LogicException('Synthetic activity must exist.');
    }
    $this->assertSame('First note', $cached->get('summary')->value);
    $db = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $db->update($table)->fields(['summary' => 'Restricted'])->condition('id', $first->id())->execute();
    }
    try {
      $this->activities(static fn(ContentEntityInterface $record): bool => $record->get('summary')->value !== 'Restricted', 'entity_test_rev')->append($values, 'synthetic-request-001');
      $this->fail('Replay must authorize the current activity.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(1, $this->rows('entity_test_rev'));
      $this->assertSame(1, $this->rows('pipeline_activity_requests'));
      $this->assertSame(1, $this->rows('pipeline_evidence'));
    }
    $this->assertSame('Restricted', $db->select('entity_test_rev')->fields('entity_test_rev', ['summary'])->condition('id', $first->id())->execute()->fetchField());
  }

  /**
   * Holding states retain their actual most recent active revision.
   */
  public function testPipelineHoldingHistoryCannotSkipStages(): void {
    $source = $this->opportunity('inbound');
    $parked = $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'parked', 'Wait');
    try {
      $this->transitions()->move((int) $source->id(), (int) $parked->getRevisionId(), 'sow', 'Skip');
      $this->fail('A holding state must not erase unfinished stages.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame(1, $this->rows('entity_test'));
    }
    $resumed = $this->transitions()->move((int) $source->id(), (int) $parked->getRevisionId(), 'qualified', 'Resume');
    $this->assertSame('qualified', $resumed->get('stage')->value);
    $this->assertSame(2, $this->rows('entity_test'));
  }

  /**
   * Active writes cannot repeat a stage or skip forward exits.
   */
  public function testPipelineActiveStagesRequireNextExit(): void {
    $source = $this->opportunity('discovery');
    foreach (['discovery', 'sow'] as $stage) {
      try {
        $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), $stage, 'Invalid exit');
        $this->fail('Active stages must advance exactly one exit.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame(0, $this->rows('entity_test'));
        $this->assertSame(0, $this->rows('pipeline_evidence'));
      }
    }
    $next = $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'proposal', 'Next exit');
    $this->assertSame('proposal', $next->get('stage')->value);
    $lost = $this->transitions()->move((int) $source->id(), (int) $next->getRevisionId(), 'lost', 'Lost');
    $this->assertSame('inbound', $this->transitions()->move((int) $source->id(), (int) $lost->getRevisionId(), 'inbound', 'Reopened')->get('stage')->value);
  }

  /**
   * A reasoned correction can move backward and retains revision/evidence.
   */
  public function testPipelineReasonedBackwardMove(): void {
    $source = $this->opportunity('discovery');
    $revision = (int) $source->getRevisionId();
    $result = $this->transitions()->move((int) $source->id(), $revision, 'inbound', 'Correct qualification');
    $this->assertSame('inbound', $result->get('stage')->value);
    $this->assertNotSame($revision, (int) $result->getRevisionId());
    $this->assertSame('Correct qualification', $result->get('outcome_reason')->value);
    $this->assertSame(1, $this->rows('entity_test'));
    $this->assertSame(2, $this->rows('pipeline_evidence'));
    $this->expectException(\LogicException::class);
    $this->transitions()->move((int) $source->id(), $revision, 'qualified', 'Stale correction');
  }

  /**
   * Won records require the separate conversion contract.
   */
  public function testPipelineWinAndRevokedAccessRefuse(): void {
    $source = $this->opportunity('sow');
    foreach (['won', 'unknown'] as $stage) {
      try {
        $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), $stage, 'Invalid');
        $this->fail('Unsupported stage writes must refuse.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame(0, $this->rows('entity_test'));
      }
    }
    $this->allowed = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'lost', 'Revoked');
  }

  /**
   * Evidence refusal rolls back the revision, activity and prior evidence.
   */
  public function testPipelineEvidenceRollbackAndRetry(): void {
    $source = $this->opportunity('inbound');
    $db = $this->container->get('database');
    $db->query("ALTER TABLE {pipeline_evidence} ADD CONSTRAINT reject_activity CHECK (operation <> 'activity')");
    try {
      $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'qualified', 'Review');
      $this->fail('Activity evidence must be required.');
    }
    catch (IntegrityConstraintViolationException) {
      $this->assertSame(0, $this->rows('entity_test'));
      $this->assertSame(0, $this->rows('pipeline_evidence'));
      $current = $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->loadUnchanged($source->id());
      if (!$current instanceof ContentEntityInterface) {
        throw new \LogicException('The original opportunity was not preserved.');
      }
      $this->assertSame('inbound', $current->get('stage')->value);
      $this->assertSame((int) $source->getRevisionId(), (int) $current->getRevisionId());
    }
    $db->query('ALTER TABLE {pipeline_evidence} DROP CONSTRAINT reject_activity');
    $this->assertSame('qualified', $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'qualified', 'Retry')->get('stage')->value);
  }

  /**
   * An outer failed COMMIT must invalidate activities read by write hooks.
   */
  public function testPipelineCommitFailureClearsObservedActivity(): void {
    $source = $this->opportunity('inbound');
    $db = $this->container->get('database');
    $db->query('CREATE TABLE {pipeline_parent} (id integer PRIMARY KEY)');
    $db->query('ALTER TABLE {pipeline_evidence} ADD CONSTRAINT deferred_pipeline FOREIGN KEY (record_id) REFERENCES {pipeline_parent} (id) DEFERRABLE INITIALLY DEFERRED');
    try {
      $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'qualified', 'Deferred');
      $this->fail('The outer stage commit must require its evidence.');
    }
    catch (\PDOException | IntegrityConstraintViolationException $error) {
      $this->assertStringContainsString('deferred_pipeline', $error->getMessage());
      $this->assertSame(0, $this->rows('entity_test'));
      $this->assertSame(0, $this->rows('pipeline_activity_requests'));
      $this->assertNotNull($this->observedActivity);
      $this->assertTrue($this->container->get('entity_type.manager')->getStorage('entity_test')->load($this->observedActivity) === NULL, 'Rolled-back activity must be absent from storage and its cache.');
    }
    finally {
      $db->query('ALTER TABLE {pipeline_evidence} DROP CONSTRAINT deferred_pipeline');
    }
    $this->assertSame('qualified', $this->transitions()->move((int) $source->id(), (int) $source->getRevisionId(), 'qualified', 'Retry')->get('stage')->value);
  }

  /**
   * Retries return the original activity and recheck current authorization.
   */
  public function testActivityReplayAndRevokedAccess(): void {
    $values = ['summary' => 'First note', 'opportunity' => 17];
    $first = $this->activities()->append($values, 'synthetic-request-001');
    $retry = $this->activities()->append($values, 'synthetic-request-001');
    $this->assertSame($first->id(), $retry->id());
    $this->assertSame(1, $this->rows('entity_test'));
    $this->assertSame(1, $this->rows('pipeline_evidence'));
    $this->allowed = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $this->activities()->append($values, 'synthetic-request-001');
  }

  /**
   * A request key cannot change its parent or accept server-owned metadata.
   */
  public function testActivityChangedReplayAndSpoofRefuse(): void {
    $this->activities()->append(['summary' => 'First note', 'opportunity' => 17], 'synthetic-request-001');
    foreach ([
      ['summary' => 'First note', 'opportunity' => 18],
      ['summary' => 'First note', 'created_by' => 99],
    ] as $values) {
      try {
        $this->activities()->append($values, 'synthetic-request-001');
        $this->fail('Changed requests and spoofed metadata must refuse.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame(1, $this->rows('entity_test'));
      }
    }
  }

  /**
   * A retry must preserve all input fields and exact string values.
   */
  public function testActivityCompleteOriginalInputRequired(): void {
    $values = ['summary' => '100', 'opportunity' => 17];
    $first = $this->activities()->append($values, 'synthetic-request-004');
    foreach ([[], ['summary' => '100'], ['summary' => '1e2', 'opportunity' => 17]] as $changed) {
      try {
        $this->activities()->append($changed, 'synthetic-request-004');
        $this->fail('A replay must preserve the complete original input.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame(1, $this->rows('entity_test'));
        $this->assertSame(1, $this->rows('pipeline_evidence'));
      }
    }
    $first->set('summary', 'Operator correction')->save();
    $this->assertSame($first->id(), $this->activities()->append($values, 'synthetic-request-004')->id());
  }

  /**
   * Unfingerprinted historical activities cannot manufacture retry receipts.
   */
  public function testActivityHistoricalReceiptRefusesWithoutMutation(): void {
    $key = hash('sha256', $this->container->get('current_user')->id() . ':synthetic-request-005');
    $record = $this->container->get('entity_type.manager')->getStorage('entity_test')->create([
      'summary' => 'Historical',
      'idempotency_key' => $key,
    ]);
    $record->save();
    try {
      $this->activities()->append(['summary' => 'Historical'], 'synthetic-request-005');
      $this->fail('Historical input cannot be reconstructed from its current row.');
    }
    catch (\LogicException) {
      $this->assertSame(1, $this->rows('entity_test'));
      $this->assertSame(0, $this->rows('pipeline_evidence'));
    }
  }

  /**
   * A failed retry receipt rolls back its activity and required evidence.
   */
  public function testActivityReceiptFailureRollsBack(): void {
    $db = $this->container->get('database');
    $db->query('ALTER TABLE {pipeline_activity_requests} ADD CONSTRAINT reject_receipt CHECK (activity_id < 0)');
    try {
      $this->activities()->append(['summary' => 'Receipt failure'], 'synthetic-request-006');
      $this->fail('The receipt must commit with the activity.');
    }
    catch (IntegrityConstraintViolationException) {
      $this->assertSame(0, $this->rows('entity_test'));
      $this->assertSame(0, $this->rows('pipeline_evidence'));
      $this->assertSame(0, $this->rows('pipeline_activity_requests'));
    }
    $db->query('ALTER TABLE {pipeline_activity_requests} DROP CONSTRAINT reject_receipt');
    $this->assertNotNull($this->activities()->append(['summary' => 'Receipt failure'], 'synthetic-request-006')->id());
    $this->assertSame(1, $this->rows('pipeline_activity_requests'));
  }

  /**
   * A competing first writer cannot create a second activity receipt.
   */
  public function testActivityIndependentWriterExclusion(): void {
    $db = $this->container->get('database');
    Database::addConnectionInfo('pipeline_other', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'pipeline_other');
    $request = 'synthetic-request-002';
    $key = hash('sha256', $this->container->get('current_user')->id() . ':' . $request);
    $args = [':key' => 'synthetic.activity:' . $key];
    $other->query('SELECT pg_advisory_lock(hashtextextended(:key, 0))', $args);
    $db->query("SET lock_timeout = '100ms'");
    try {
      $this->activities()->append(['summary' => 'Concurrent'], $request);
      $this->fail('A competing activity writer must block.');
    }
    catch (DatabaseExceptionWrapper) {
      $this->assertSame(0, $this->rows('entity_test'));
      $this->assertSame(0, $this->rows('pipeline_evidence'));
    }
    finally {
      $other->query('SELECT pg_advisory_unlock(hashtextextended(:key, 0))', $args);
      $db->query('SET lock_timeout = 0');
      Database::closeConnection('default', 'pipeline_other');
    }
    $this->assertNotNull($this->activities()->append(['summary' => 'Concurrent'], $request)->id());
  }

  /**
   * Failed final COMMIT cannot expose an activity and the same key can retry.
   */
  public function testActivityDeferredCommitFailureRecovers(): void {
    $db = $this->container->get('database');
    $db->query('CREATE TABLE {pipeline_parent} (id integer PRIMARY KEY)');
    $db->query('ALTER TABLE {pipeline_evidence} ADD CONSTRAINT deferred_activity FOREIGN KEY (record_id) REFERENCES {pipeline_parent} (id) DEFERRABLE INITIALLY DEFERRED');
    try {
      $this->activities()->append(['summary' => 'Deferred'], 'synthetic-request-003');
      $this->fail('Failed COMMIT must not expose an activity.');
    }
    catch (\PDOException | IntegrityConstraintViolationException $error) {
      $this->assertStringContainsString('deferred_activity', $error->getMessage());
      $this->assertFalse($db->inTransaction());
      $this->assertSame(0, $this->rows('entity_test'));
      $this->assertSame(0, $this->rows('pipeline_evidence'));
    }
    finally {
      $db->query('ALTER TABLE {pipeline_evidence} DROP CONSTRAINT deferred_activity');
    }
    $this->assertNotNull($this->activities()->append(['summary' => 'Deferred'], 'synthetic-request-003')->id());
    $this->assertSame(1, $this->rows('pipeline_evidence'));
  }

  /**
   * Creates a real revisioned opportunity.
   */
  private function opportunity(string $stage): ContentEntityInterface {
    $record = $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->create([
      'name' => 'Synthetic opportunity',
      'stage' => $stage,
    ]);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Synthetic opportunity storage is not a content store.');
    }
    $record->save();
    return $record;
  }

  /**
   * Host adapter validates authorization and saves required evidence.
   */
  private function persist(ContentEntityInterface $record, string $operation): void {
    if (!$this->allowed) {
      throw new AccessDeniedHttpException();
    }
    if (!$record->isNew() && $record->getEntityType()->isRevisionable()) {
      $record->setNewRevision(TRUE);
    }
    $record->save();
    if ($record->getEntityTypeId() === 'entity_test') {
      $this->observedActivity = (int) $record->id();
      $this->container->get('entity_type.manager')->getStorage('entity_test')->load($record->id());
    }
    $this->container->get('database')->insert('pipeline_evidence')->fields([
      'record_id' => $record->id(),
      'operation' => $operation,
    ])->execute();
  }

  /**
   * Real activity writer with current policy and required evidence ports.
   */
  private function activities(?\Closure $authorize = NULL, string $type = 'entity_test'): ActivityAppend {
    return new ActivityAppend(
      $this->container->get('database'), $this->container->get('entity_type.manager'),
      $this->container->get('current_user'), $authorize ?? fn() => $this->allowed,
      $this->persist(...), $type, 'synthetic.activity:', 'pipeline_activity_requests',
    );
  }

  /**
   * Real stage writer using the fixture's installed revision table.
   */
  private function transitions(): PipelineTransitions {
    return new PipelineTransitions(
      $this->container->get('database'), $this->container->get('entity_type.manager'),
      fn() => $this->allowed, $this->persist(...), $this->activities()->append(...),
      'entity_test_rev', [
        'inbound' => 'Inbound',
        'qualified' => 'Qualified',
        'discovery' => 'Discovery',
        'proposal' => 'Proposal',
        'negotiation' => 'Negotiation',
        'sow' => 'SOW',
        'won' => 'Won',
        'lost' => 'Lost',
        'parked' => 'Parked',
      ], 'entity_test',
    );
  }

  /**
   * Counts committed fixture rows through SQL.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

}
