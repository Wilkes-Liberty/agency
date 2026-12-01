<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ToolRecordQueries;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies installed query scope and current private checklist authority.
 *
 * Failure modes: owner/prospect filters widen, cached profiles disclose old
 * completeness, duplicate profiles select arbitrarily, invalid seat/input reads
 * data, and credential or configured-owner drift leaks a prepared response.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialToolQueriesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_record_validation_test',
  ];

  /**
   * Current installed credential scope.
   */
  private array $scope = ['id' => 7, 'seat' => 'outbound', 'owners' => [11]];

  /**
   * Independent current client authority.
   */
  private bool $client = TRUE;

  /**
   * Reassign owners while reading the current checklist.
   */
  private bool $drift = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
  }

  /**
   * Owner and prospect restrictions combine with every queue and cursor.
   */
  public function testToolListingScope(): void {
    $mine = $this->record(['owner' => 11, 'stage' => 'inbound']);
    $this->record(['owner' => 12, 'stage' => 'inbound']);
    $this->record(['owner' => 11, 'stage' => 'won', 'won_client' => 42]);
    $this->record(['owner' => 11, 'stage' => 'proposal']);
    $query = $this->queries();
    $project = static fn($record): array => ['id' => (int) $record->id()];
    self::assertSame(['items' => [['id' => (int) $mine->id()]], 'after' => (int) $mine->id()], $query->listing([], $project));
    self::assertSame([], $query->listing(['after' => (int) $mine->id()], $project)['items']);
    $this->scope['owners'] = [];
    self::assertSame([], $query->listing([], $project)['items']);
    $this->scope['seat'] = 'marketing';
    self::assertCount(2, $query->listing([], $project)['items']);
    $this->scope['seat'] = 'cos';
    self::assertCount(4, $query->listing([], $project)['items']);
  }

  /**
   * Finance and invalid boundaries refuse before projecting a record.
   */
  public function testToolListingDenials(): void {
    $project = static fn() => throw new \LogicException('Must not project');
    foreach ([['limit' => 51], ['after' => -1], ['queue' => 'unknown']] as $input) {
      try {
        $this->queries()->listing($input, $project);
        self::fail('Invalid listing input was accepted.');
      }
      catch (\InvalidArgumentException $error) {
        self::assertStringContainsString('CRM', $error->getMessage());
      }
    }
    $this->scope['seat'] = 'finance';
    $this->expectException(AccessDeniedHttpException::class);
    $this->queries()->listing([], $project);
  }

  /**
   * A warm profile cannot retain an obsolete checklist or revoked client role.
   */
  public function testToolChecklistFreshness(): void {
    $this->scope['seat'] = 'finance';
    $profile = $this->record(['user_id' => 42, 'name' => 'complete']);
    $queries = $this->queries();
    self::assertTrue($queries->completeness(42)['required_fields_complete']);
    $this->container->get('database')->update('entity_test_rev')->fields(['name' => 'incomplete'])->condition('id', $profile->id())->execute();
    $this->container->get('database')->update('entity_test_rev_revision')->fields(['name' => 'incomplete'])->condition('revision_id', $profile->getRevisionId())->execute();
    $result = $queries->completeness(42);
    self::assertFalse($result['required_fields_complete']);
    self::assertSame(['field_required'], $result['missing_fields']);
    self::assertCount(6, $result);
    $this->client = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $queries->completeness(42);
  }

  /**
   * Duplicate profiles never select an arbitrary private checklist.
   */
  public function testToolChecklistDuplicateRefusal(): void {
    $this->scope['seat'] = 'finance';
    $this->record(['user_id' => 42]);
    $this->record(['user_id' => 42]);
    $this->expectException(AccessDeniedHttpException::class);
    $this->queries()->completeness(42);
  }

  /**
   * Engagement scope requires the profile's current assigned manager.
   */
  public function testToolChecklistManagerScope(): void {
    $this->scope['seat'] = 'engagement';
    $profile = $this->record(['user_id' => 42, 'owner' => 11, 'name' => 'complete']);
    self::assertTrue($this->queries()->completeness(42)['required_fields_complete']);
    $this->container->get('database')->update('entity_test_rev')->fields(['owner' => 12])->condition('id', $profile->id())->execute();
    $this->expectException(AccessDeniedHttpException::class);
    $this->queries()->completeness(42);
  }

  /**
   * Assignment drift during preparation refuses the whole checklist.
   */
  public function testToolQueryCredentialDrift(): void {
    $this->scope['seat'] = 'engagement';
    $this->record(['user_id' => 42, 'owner' => 11, 'name' => 'complete']);
    $this->drift = TRUE;
    $this->expectException(AccessDeniedHttpException::class);
    $this->queries()->completeness(42);
  }

  /**
   * Explicit synthetic storage and current authority adapters.
   */
  private function queries(): ToolRecordQueries {
    return new ToolRecordQueries($this->container->get('entity_type.manager'), [
      'opportunity' => 'entity_test_rev',
      'profile' => 'entity_test_rev',
      'profile_bundle' => 'entity_test_rev',
      'client' => 'user_id',
      'manager' => 'owner',
    ], fn(): array => $this->scope, static fn(): int => 1700000000, static fn(): int => 30,
      fn(int $id): bool => $id === 42 && $this->client,
      function ($profile): array {
        if ($this->drift) {
          $this->scope['owners'] = [12];
        }
        return $profile->label() === 'complete' ? [] : ['field_required'];
      },
    );
  }

  /**
   * Persists a synthetic mapped record with no external effects.
   */
  private function record(array $values): EntityTestRev {
    $record = EntityTestRev::create($values + ['name' => 'Fixture', 'user_id' => 0]);
    $record->save();
    return $record;
  }

}
