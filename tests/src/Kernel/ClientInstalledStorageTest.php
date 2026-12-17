<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_engagement\TimeRecords;
use Drupal\agency_engagement\ClientAccess\AcceptanceJournal;
use Drupal\agency_engagement\ClientAccess\ApprovalJournal;
use Drupal\agency_engagement\ClientAccess\DispatchJournal;
use Drupal\agency_engagement\ClientAccess\CurrentReadScope;
use Drupal\agency_engagement\ClientAccess\NotificationJournal;
use Drupal\agency_engagement\ClientAccess\RequestJournal;
use Drupal\Core\Extension\ModuleUninstallValidatorException;
use Drupal\Core\Database\Transaction\TransactionManagerBase;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies the composed journal workflow on Agency's installed storage.
 *
 * Failure modes recorded first: missing schema, stale nested approval, partial
 * evidence, replay, case-folded principals and destructive routine removal.
 * Provider and authority callbacks here are explicit synthetic fixtures.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientInstalledStorageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'taxonomy',
    'options',
    'key',
    'encrypt',
    'audit_chain',
    'agency',
    'agency_engagement',
  ];

  /**
   * Currently authorized fixture actor.
   */
  private int $actor = 7;

  /**
   * Forces required evidence failure after its tentative insert.
   */
  private bool $failEvidence = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
    $this->container->get('module_handler')->loadInclude('agency_engagement', 'install');
    $this->assertCount(10, array_filter(agency_engagement_schema(), static fn(string $name): bool => str_starts_with($name, 'agency_client_access_'), ARRAY_FILTER_USE_KEY));
    $this->installSchema('agency_engagement', array_keys(agency_engagement_schema()));
    $this->installEntitySchema('user');
    $this->installEntitySchema('agency_correction_request');
    foreach (TimeRecords::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    agency_engagement_install();
    $schema = $this->container->get('database')->schema();
    $this->assertTrue($schema->indexExists('agency_client_access_outbox', 'request_kind_state'));
    $this->assertTrue($schema->indexExists('agency_client_access_inbox', 'request_state'));
  }

  /**
   * Installed tables support a full lifecycle and refuse partial/repeated work.
   */
  public function testInstalledJourney(): void {
    $db = $this->container->get('database');
    $clock = static fn(): int => 1800000000;
    $evidence = function (string $operation, string $id, array $metadata): void {
      $this->container->get('database')->insert('agency_client_access_outbox')->fields([
        'id' => bin2hex(random_bytes(16)),
        'request_id' => $id,
        'kind' => 'evidence',
        'state' => 'pending',
        'payload' => json_encode(['operation' => $operation, 'metadata' => $metadata], JSON_THROW_ON_ERROR),
      ])->execute();
      if ($this->failEvidence) {
        throw new \RuntimeException('Synthetic evidence failure.');
      }
    };
    $requests = new RequestJournal($db, $this->tables([
      'request', 'operation', 'grant', 'generation', 'notification', 'identity', 'outbox',
    ]), fn(): int => $this->actor, $evidence, $clock);
    $payload = static fn(): array => ['uid' => 27, 'profile_id' => 28, 'destination' => 'client', 'origin' => 'manual'];
    $this->failEvidence = TRUE;
    $this->refuses(fn() => $requests->prepare('installed-retry', $payload));
    $this->assertSame('0', (string) $db->select('agency_client_access_request')->countQuery()->execute()->fetchField());
    $this->assertSame('0', (string) $db->select('agency_client_access_outbox')->countQuery()->execute()->fetchField());
    $this->failEvidence = FALSE;
    $id = $requests->prepare('installed-retry', $payload);
    $this->assertSame($id, $requests->prepare('installed-retry', $payload));
    $approvals = new ApprovalJournal($db, $this->tables([
      'request', 'approval', 'grant', 'operation', 'outbox', 'generation', 'notification', 'context_history',
    ]), 'synthetic-policy',
      fn(string $command, ?int $original): int => $original ?? $this->actor,
      function (array $request, string $phase): void {
        if ($phase === 'approve' && $this->actor === (int) $request['requester']) {
          throw new \DomainException('Independent approval required.');
        }
      }, $evidence, $clock);
    $approvals->submit($id, 1);
    $this->refuses(fn() => $approvals->approve($id, 2, 1800003600));
    $this->actor = 8;
    $approvals->approve($id, 2, 1800003600);
    $notifications = new NotificationJournal($db, $this->tables([
      'request', 'grant', 'generation', 'notification', 'operation', 'outbox',
    ]), fn(): int => $this->actor, $evidence, $clock);
    $validate = static fn(array $request) => $approvals->assertApproved($request);
    $dispatch = new DispatchJournal($db, $this->tables([
      'request', 'grant', 'operation', 'identity', 'generation', 'notification',
    ]), FALSE, $validate, fn(): int => $this->actor, $evidence, $clock, $notifications);
    $outer = $db->startTransaction();
    $this->refuses(fn() => $dispatch->begin($id));
    if ($db->driver() === 'mysql') {
      $snapshot = $db->select('agency_client_access_request', 'r')->fields('r')->condition('id', $id)->execute()->fetchAssoc();
      $this->refuses(fn() => $approvals->assertApproved($snapshot));
    }
    $outer->rollBack();
    unset($outer);
    $attempt = $dispatch->begin($id);
    $delivery = $dispatch->complete($id, $attempt['fence'], [
      'issuer' => 'https://issuer.example.invalid',
      'subject' => 'Subject',
    ], static fn(string $generation): string => str_repeat('référence-', 16) . $generation);
    $storedReference = $db->select('agency_client_access_notification', 'n')->fields('n', ['provider_ref'])->condition('id', $delivery['generation'])->execute()->fetchField();
    $this->assertSame(str_repeat('référence-', 16) . $delivery['generation'], $storedReference);
    $this->refuses(fn() => $dispatch->resend($id, 3, static fn(): string => 'another-reference'));
    $notifications->receipt($id, $delivery['generation'], 'accepted', $delivery['attempt']);
    $acceptance = new AcceptanceJournal($db, $this->tables(['request', 'grant', 'generation', 'identity']), FALSE, fn(): int => $this->actor, $validate, $evidence, $clock);
    $this->refuses(fn() => $acceptance->accept($delivery['generation'], 'GET'));
    $this->refuses(fn() => $acceptance->accept($delivery['generation'], 'POST'));
    $this->actor = 27;
    $this->failEvidence = TRUE;
    $this->refuses(fn() => $acceptance->accept($delivery['generation'], 'POST'));
    $this->assertSame('pending', $this->state('grant', $id));
    $this->assertSame('active', $this->state('generation', $delivery['generation']));
    $this->failEvidence = FALSE;
    $acceptance->accept($delivery['generation'], 'POST');
    $this->assertSame('active', $this->state('grant', $id));
    $this->assertSame('consumed', $this->state('generation', $delivery['generation']));
    $this->refuses(fn() => $acceptance->accept($delivery['generation'], 'POST'));
    $this->actor = 8;
    $requests->suspend($id);
    $this->assertSame('suspended', $this->state('grant', $id));
    $this->refuses(fn() => $acceptance->accept($delivery['generation'], 'POST'));
    foreach (['agency_engagement', 'agency'] as $module) {
      try {
        $this->container->get('module_installer')->uninstall([$module]);
      }
      catch (ModuleUninstallValidatorException) {
        $this->assertSame('suspended', $this->state('grant', $id));
        continue;
      }
      $this->fail('Populated journals must prevent routine uninstall.');
    }
  }

  /**
   * Opaque subject comparison must preserve case and Unicode exactly.
   */
  public function testPrincipalUniqueness(): void {
    $db = $this->container->get('database');
    foreach (['Subject', 'subject', 'sübject', 'Subject ', 'Subject  ', str_repeat('😀', 255)] as $i => $subject) {
      $db->insert('agency_client_access_identity')->fields([
        'id' => (string) $i,
        'issuer' => 'https://issuer.example.invalid',
        'subject' => $subject,
        'uid' => $i + 1,
      ])->execute();
    }
    $this->assertSame('6', (string) $db->select('agency_client_access_identity')->countQuery()->execute()->fetchField());
    $this->refuses(fn() => $db->insert('agency_client_access_identity')->fields([
      'id' => 'duplicate',
      'issuer' => 'https://issuer.example.invalid',
      'subject' => 'Subject',
      'uid' => 99,
    ])->execute());
  }

  /**
   * A replacement root cannot inherit the lost phase's validation permission.
   */
  public function testLostScopeRefusesAndCleansUp(): void {
    $db = $this->container->get('database');
    $replacement = NULL;
    $manager = $db->transactionManager();
    if (!$manager instanceof TransactionManagerBase) {
      $this->fail('Qualification requires the supported SQL transaction manager.');
    }
    $this->refuses(function () use ($db, $manager, &$replacement): void {
      CurrentReadScope::run($db, function () use ($db, $manager, &$replacement): void {
        $this->assertTrue(CurrentReadScope::contains($db));
        $manager->commitAll();
        $replacement = $db->startTransaction();
        $this->assertFalse(CurrentReadScope::contains($db));
      });
    });
    $this->assertFalse(CurrentReadScope::contains($db));
    if ($replacement !== NULL) {
      $replacement->rollBack();
      unset($replacement);
    }
    $this->assertSame('recovered', CurrentReadScope::run($db, static fn(): string => 'recovered'));
    $this->assertFalse(CurrentReadScope::contains($db));
  }

  /**
   * Update refuses collisions before DDL, then clean storage remains removable.
   */
  public function testUpdateAndEmptyRemoval(): void {
    $db = $this->container->get('database');
    $schema = $db->schema();
    foreach (array_keys(agency_engagement_schema()) as $table) {
      if (str_starts_with($table, 'agency_client_access_') && $table !== 'agency_client_access_outbox') {
        $schema->dropTable($table);
      }
    }
    $db->insert('agency_client_access_outbox')->fields([
      'id' => 'retained',
      'request_id' => 'original',
      'kind' => 'evidence',
      'state' => 'pending',
      'payload' => '{}',
    ])->execute();
    $this->refuses(static fn() => agency_engagement_update_11001());
    $this->assertFalse($schema->tableExists('agency_client_access_request'));
    $this->assertSame('1', (string) $db->select('agency_client_access_outbox')->countQuery()->execute()->fetchField());
    $this->assertNotEmpty($this->container->get('module_installer')->validateUninstall(['agency_engagement']));
    // Dispose only the synthetic fixture, simulating a reviewed recovery.
    $schema->dropTable('agency_client_access_outbox');
    agency_engagement_update_11001();
    foreach (array_keys(agency_engagement_schema()) as $table) {
      $this->assertTrue($schema->tableExists($table));
    }
    $this->assertSame([], $this->container->get('module_installer')->validateUninstall(['agency_engagement']));
    $this->assertTrue($this->container->get('module_installer')->uninstall(['agency_engagement']));
    foreach (array_keys(agency_engagement_schema()) as $table) {
      $this->assertFalse($schema->tableExists($table));
    }
  }

  /**
   * Maps only the exact tables each composed journal owns.
   */
  private function tables(array $names): array {
    return array_combine($names, array_map(static fn(string $name): string => 'agency_client_access_' . $name, $names));
  }

  /**
   * Reads persisted state after the command's transaction has finished.
   */
  private function state(string $table, string $id): string {
    return $this->container->get('database')->select('agency_client_access_' . $table, 'r')->fields('r', ['state'])->condition('id', $id)->execute()->fetchField();
  }

  /**
   * Keeps failed assertions outside the caught command exception boundary.
   */
  private function refuses(\Closure $command): void {
    $failure = NULL;
    try {
      $command();
    }
    catch (\Exception $exception) {
      $failure = $exception;
    }
    $this->assertInstanceOf(\Exception::class, $failure, 'Unsafe operation was accepted.');
  }

}
