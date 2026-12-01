<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ToolSession;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies request budgets, required evidence and current credential fencing.
 *
 * Failure modes: concurrent requests evade budgets; malformed input reaches a
 * writer; response/evidence/commit faults leave partial writes; credential
 * changes disclose records; projections escape a request or include private
 * fields; outer rollback undoes counters after a credential lock is released.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialToolSessionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_record_validation_test', 'agency_tool_session_test',
  ];

  /**
   * Current independently supplied credential.
   */
  private array $identity = ['id' => 7, 'seat' => 'cos'];

  /**
   * Current bounded configuration.
   */
  private array $settings = [];

  /**
   * Inject required evidence failure.
   */
  private bool $evidenceFails = FALSE;

  /**
   * Inject a deferred constraint failure at root commit.
   */
  private bool $commitFails = FALSE;

  /**
   * Revoke identity while obtaining the lock.
   */
  private bool $revokeOnLock = FALSE;

  /**
   * Current record access independent of the requested operation.
   */
  private bool $mayRead = TRUE;

  /**
   * Observed lock cleanup.
   */
  private int $released = 0;

  /**
   * Observed failed-write cache cleanup.
   */
  private int $resets = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'entity_test_rev'] as $type) {
      $this->installEntitySchema($type);
    }
    foreach (['tool_writes', 'tool_evidence'] as $table) {
      $this->container->get('database')->schema()->createTable($table, [
        'fields' => [
          'id' => ['type' => 'serial', 'not null' => TRUE],
          'value' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        ],
        'primary key' => ['id'],
      ]);
    }
  }

  /**
   * Invalid inputs never reach the mapped writer; each denial is persisted.
   */
  public function testToolSessionStrictInputs(): void {
    $cases = [
      ['opportunity_get', ['id' => '1']],
      ['opportunity_get', ['id' => 1, 'private' => TRUE]],
      ['opportunity_list', ['limit' => 51]],
      ['opportunity_list', ['after' => -1]],
      ['opportunity_list', ['queue' => 'unknown']],
      ['opportunity_update', ['id' => 1, 'revision' => 1, 'fields' => ['owner' => NULL]]],
      ['contact_create', ['fields' => ['principal' => 1]]],
      ['activity_create', ['fields' => [], 'request' => ['invalid']]],
      ['activity_create', ['fields' => ['client_user' => 99], 'request' => 'synthetic-retry-key']],
      ['opportunity_create', ['fields' => ['won_client' => 99], 'request' => 'synthetic-retry-key']],
      ['opportunity_transition', ['id' => 1, 'revision' => 1, 'stage' => []]],
      ['contact_create', ['fields' => 'invalid']],
      ['unknown', []],
    ];
    $session = $this->session();
    foreach ($cases as [$operation, $input]) {
      try {
        $session->run('cos', $operation, $input);
        $this->fail('Invalid input reached the mapped operation.');
      }
      catch (\InvalidArgumentException | AccessDeniedHttpException) {
        $this->assertSame(0, $this->persistedCount('tool_writes'));
      }
    }
    $this->assertSame(count($cases), $this->persistedCount('tool_evidence', 'denied'));
    $this->identity['seat'] = 'marketing';
    try {
      $session->run('marketing', 'contact_create', ['fields' => []]);
      $this->fail('A read-only seat reached the writer.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(0, $this->persistedCount('tool_writes'));
    }
  }

  /**
   * Request counters survive failed mutations and enforce exact limits.
   */
  public function testToolSessionRequestAndResponseBudgets(): void {
    $this->settings = ['requests_per_minute' => 2, 'response_bytes' => 1];
    $session = $this->session();
    try {
      $session->run('cos', 'contact_create', ['fields' => []]);
      $this->fail('Oversized response was accepted.');
    }
    catch (\LengthException) {
      $this->assertSame(0, $this->persistedCount('tool_writes'));
      $this->assertSame(1, $this->persistedCount('tool_evidence', 'denied'));
    }
    unset($this->settings['response_bytes']);
    $this->assertSame(['saved' => TRUE], $session->run('cos', 'contact_create', ['fields' => []]));
    try {
      $session->run('cos', 'contact_create', ['fields' => []]);
      $this->fail('A failed mutation refunded the request budget.');
    }
    catch (AccessDeniedHttpException $error) {
      $this->assertStringContainsString('request budget', $error->getMessage());
      $this->assertSame(1, $this->persistedCount('tool_writes'));
      $this->assertSame(3, $this->released);
      $this->assertSame(2, $this->persistedCount('tool_evidence', 'denied'));
    }
  }

  /**
   * Required evidence failure rolls back domain writes before denial/retry.
   */
  public function testToolSessionEvidenceRollback(): void {
    $this->evidenceFails = TRUE;
    $session = $this->session();
    try {
      $session->run('cos', 'contact_create', ['fields' => []]);
      $this->fail('Completion evidence failure was ignored.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Synthetic evidence failure.', $error->getMessage());
      $this->assertSame(0, $this->persistedCount('tool_writes'));
      $this->assertSame(0, $this->persistedCount('tool_evidence', 'completed'));
      $this->assertSame(1, $this->persistedCount('tool_evidence', 'denied'));
      $this->assertSame(1, $this->resets);
      $this->assertFalse($this->container->get('database')->inTransaction());
    }
    $this->evidenceFails = FALSE;
    $session->run('cos', 'contact_create', ['fields' => []]);
    $this->assertSame(1, $this->persistedCount('tool_writes'));
  }

  /**
   * Deferred failures are caught before leaving the required denial boundary.
   */
  public function testToolSessionDeferredCommitFailure(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Deferred constraint injection requires PostgreSQL.');
    }
    $db->query('CREATE TABLE {tool_parent} (id integer PRIMARY KEY)');
    $db->query('CREATE TABLE {tool_child} (id integer REFERENCES {tool_parent} (id) DEFERRABLE INITIALLY DEFERRED)');
    $this->commitFails = TRUE;
    $session = $this->session();
    try {
      $session->run('cos', 'contact_create', ['fields' => []]);
      $this->fail('Failed commit returned a receipt.');
    }
    catch (\PDOException | DatabaseExceptionWrapper) {
      $this->assertFalse($db->inTransaction());
      $this->assertSame(0, $this->persistedCount('tool_writes'));
      $this->assertSame(0, $this->persistedCount('tool_evidence', 'completed'));
      $this->assertSame(1, $this->persistedCount('tool_evidence', 'denied'));
      $this->assertSame(1, $this->resets);
    }
    $this->commitFails = FALSE;
    $session->run('cos', 'contact_create', ['fields' => []]);
    $this->assertSame(1, $this->persistedCount('tool_writes'));
    $db->schema()->dropTable('tool_child');
    $db->schema()->dropTable('tool_parent');
  }

  /**
   * Disclosures stay bounded and omit private fields, even with valid access.
   */
  public function testToolSessionDisclosureBoundary(): void {
    $record = EntityTestRev::create([
      'name' => 'Synthetic',
      'title' => 'Public title',
      'private_note' => 'Never disclose',
    ]);
    $record->save();
    $this->settings['records_per_minute'] = 2;
    $session = $this->session(static fn(ToolSession $session): array => $session->project($record, FALSE));
    for ($n = 0; $n < 2; $n++) {
      $result = $session->run('cos', 'opportunity_get', ['id' => (int) $record->id()]);
      $this->assertSame('Public title', $result['title']);
      $this->assertArrayNotHasKey('private_note', $result);
    }
    try {
      $session->run('cos', 'opportunity_get', ['id' => (int) $record->id()]);
      $this->fail('Record budget was widened.');
    }
    catch (AccessDeniedHttpException $error) {
      $this->assertStringContainsString('record budget', $error->getMessage());
    }
    try {
      $session->project($record, FALSE);
      $this->fail('Projection escaped its active request.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(2, $this->persistedCount('tool_evidence', 'completed'));
    }
    $this->mayRead = FALSE;
    try {
      $session->run('cos', 'opportunity_get', ['id' => (int) $record->id()]);
      $this->fail('Current record denial was ignored.');
    }
    catch (AccessDeniedHttpException $error) {
      $this->assertStringContainsString('not available', $error->getMessage());
    }
  }

  /**
   * Identity drift and outer transactions cannot outlive request exclusion.
   */
  public function testToolSessionCredentialAndOuterTransaction(): void {
    $this->revokeOnLock = TRUE;
    try {
      $this->session()->run('cos', 'contact_create', ['fields' => []]);
      $this->fail('Credential changed while waiting for its lock.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(0, $this->persistedCount('tool_writes'));
      $this->assertSame(1, $this->released);
    }
    $this->revokeOnLock = FALSE;
    $this->identity['seat'] = 'cos';
    $session = $this->session(function (): array {
      $this->container->get('database')->insert('tool_writes')->fields(['value' => 'changed'])->execute();
      $this->identity['seat'] = 'marketing';
      return ['saved' => TRUE];
    });
    try {
      $session->run('cos', 'contact_create', ['fields' => []]);
      $this->fail('Credential drift after the write was ignored.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(0, $this->persistedCount('tool_writes'));
      $this->assertSame(2, $this->persistedCount('tool_evidence', 'denied'));
    }
    $outer = $this->container->get('database')->startTransaction();
    try {
      $this->session()->run('marketing', 'opportunity_list', []);
      $this->fail('Outer rollback could refund the request budget.');
    }
    catch (\LogicException) {
      $this->assertSame(2, $this->released);
    }
    finally {
      $outer->rollBack();
    }
  }

  /**
   * A second database connection holding the credential lock excludes work.
   */
  public function testToolSessionIndependentCredentialLock(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Session advisory lock adapter requires PostgreSQL.');
    }
    Database::addConnectionInfo('tool_competitor', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'tool_competitor');
    $other->query('SELECT pg_advisory_lock(876543217)');
    try {
      $this->session()->run('cos', 'contact_create', ['fields' => []]);
      $this->fail('Independent lock holder was ignored.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(0, $this->persistedCount('tool_writes'));
      $this->assertSame(0, $this->released);
    }
    finally {
      $other->query('SELECT pg_advisory_unlock(876543217)');
      Database::closeConnection('default', 'tool_competitor');
      Database::removeConnection('tool_competitor');
    }
    $this->session()->run('cos', 'contact_create', ['fields' => []]);
    $this->assertSame(1, $this->persistedCount('tool_writes'));
  }

  /**
   * Real SQL and persistent flood counters with explicit failure injection.
   */
  private function session(?\Closure $execute = NULL): ToolSession {
    $db = $this->container->get('database');
    return new ToolSession($db, $this->container->get('flood'),
      ['requests' => 'synthetic.requests', 'records' => 'synthetic.records', 'actor_prefix' => 'synthetic:'],
      fn(): array => $this->settings,
      fn(): array => $this->identity,
      function () use ($db): bool {
        if ($this->revokeOnLock) {
          $this->identity['seat'] = 'marketing';
        }
        return $db->driver() !== 'pgsql' || (bool) $db->query('SELECT pg_try_advisory_lock(876543217)')->fetchField();
      },
      function () use ($db): void {
        $this->released++;
        if ($db->driver() === 'pgsql') {
          $db->query('SELECT pg_advisory_unlock(876543217)');
        }
      },
      $execute ?? static function () use ($db): array {
        $db->insert('tool_writes')->fields(['value' => 'saved'])->execute();
        return ['saved' => TRUE];
      },
      function (string $event) use ($db): void {
        if ($event === 'completed' && $this->evidenceFails) {
          throw new \RuntimeException('Synthetic evidence failure.');
        }
        $db->insert('tool_evidence')->fields(['value' => $event])->execute();
        if ($event === 'completed' && $this->commitFails) {
          $db->insert('tool_child')->fields(['id' => 1])->execute();
        }
      },
      function (): void {
        $this->resets++;
        $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->resetCache();
      },
      fn(): bool => $this->mayRead,
    );
  }

  /**
   * Reads persisted rows rather than inferring success from callbacks.
   */
  private function persistedCount(string $table, ?string $value = NULL): int {
    $query = $this->container->get('database')->select($table, 't');
    if ($value !== NULL) {
      $query->condition('value', $value);
    }
    return (int) $query->countQuery()->execute()->fetchField();
  }

}
