<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_intake\AttributionReceipts;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Real SQL attribution snapshots and write-once replay fencing.
 *
 * Failure modes: changed replay, rolled-back insert, missing identity,
 * malformed dimensions, reserved keys and visible persistence failures.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeAttributionReceiptsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_intake'];

  /**
   * Writer over actual SQL attribution storage.
   */
  private AttributionReceipts $receipts;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('database')->schema()->createTable('intake_attribution', [
      'fields' => [
        'source_uuid' => [
          'type' => 'varchar',
          'length' => 128,
          'not null' => TRUE,
        ],
        'touch' => [
          'type' => 'text',
          'size' => 'big',
          'not null' => TRUE,
        ],
        'content' => [
          'type' => 'text',
          'size' => 'big',
          'not null' => TRUE,
        ],
      ],
      'primary key' => ['source_uuid'],
    ]);
    $this->receipts = new AttributionReceipts(
      $this->container->get('database'),
      'intake_attribution',
    );
  }

  /**
   * A repeated capture preserves the original touch and content bags.
   */
  public function testAttributionOriginalSurvivesReplay(): void {
    $touch = $this->touch();
    $content = ['source' => 'node', 'nid' => 12, 'path' => '/offer'];
    $this->assertTrue($this->receipts->record('receipt-a', $touch, $content));
    $this->assertFalse($this->receipts->record('receipt-a', array_replace($touch, [
      'utm_source' => 'forged',
      'submission_id' => 99,
    ]), ['nid' => 99]));
    $snapshot = $this->receipts->snapshot('receipt-a');
    $this->assertSame($touch, $snapshot['touch']);
    $this->assertSame($content, $snapshot['content']);
    $this->assertTrue($this->receipts->record('receipt-b', $this->touch('receipt-b'), []));
    $this->assertSame([], $this->receipts->snapshot('receipt-b')['content']);
  }

  /**
   * Rolled-back capture transactions cannot leave durable attribution.
   */
  public function testAttributionReceiptRollback(): void {
    $transaction = $this->container->get('database')->startTransaction();
    $this->receipts->record('receipt-a', $this->touch(), ['nid' => 3]);
    $this->assertSame(3, $this->receipts->snapshot('receipt-a')['content']['nid']);
    $transaction->rollBack();
    $this->assertSame(['touch' => [], 'content' => []], $this->receipts->snapshot('receipt-a'));
  }

  /**
   * Missing receipts stay empty; mismatched subject identity is refused.
   */
  public function testAttributionMissingAndMismatchedIdentity(): void {
    $this->assertSame(['touch' => [], 'content' => []], $this->receipts->snapshot('missing'));
    $this->expectException(\InvalidArgumentException::class);
    $this->receipts->record('receipt-a', array_replace($this->touch(), [
      'source_uuid' => 'other',
    ]), []);
  }

  /**
   * Ambiguous storage mappings and identity delimiters fail closed.
   */
  public function testAttributionInvalidMappingAndIdentity(): void {
    try {
      new AttributionReceipts($this->container->get('database'), 'Bad-Table');
      $this->fail('Table mapping must be a SQL identifier.');
    }
    catch (\InvalidArgumentException) {
      // Mapping refused before any write.
    }
    foreach (['', 'receipt a', str_repeat('a', 129)] as $uuid) {
      try {
        $this->receipts->record($uuid, [], []);
        $this->fail('Identity must match the opaque receipt contract.');
      }
      catch (\InvalidArgumentException) {
        $this->assertSame(['touch' => [], 'content' => []], $this->receipts->snapshot('receipt-a'));
      }
    }
  }

  /**
   * Dimension sanitization drops reserved keys and malformed entries.
   */
  public function testAttributionDimensionsRejectMalformedEntries(): void {
    $configured = [
      'audience' => [
        'field' => 'field_audience',
        'type' => 'terms',
        'bundles' => ['landing'],
      ],
      'nid' => ['field' => 'field_x', 'type' => 'value', 'bundles' => []],
      'bad type' => ['field' => 'field_x', 'type' => 'list', 'bundles' => []],
      'campaign' => [
        'field' => 'field_campaign',
        'type' => 'term',
        'bundles' => ['landing', 12],
      ],
      'topic' => [
        'field' => 'Field_Topic',
        'type' => 'value',
        'bundles' => [],
      ],
      'extra' => [
        'field' => 'field_ok',
        'type' => 'value',
        'bundles' => [],
        'unknown' => TRUE,
      ],
    ];
    $this->assertSame([
      'audience' => [
        'field' => 'field_audience',
        'type' => 'terms',
        'bundles' => ['landing'],
      ],
    ], AttributionReceipts::dimensions($configured));
    $this->assertSame([], AttributionReceipts::dimensions(NULL));
    $this->assertSame([], AttributionReceipts::dimensions('settings'));
  }

  /**
   * Failed persistence must throw instead of pretending capture succeeded.
   */
  public function testAttributionPersistenceFailureIsVisible(): void {
    $this->container->get('database')->schema()->dropTable('intake_attribution');
    $this->expectException(DatabaseExceptionWrapper::class);
    $this->receipts->record('receipt-a', $this->touch(), []);
  }

  /**
   * Returns metadata-only synthetic first-touch fields.
   *
   * @return array<string, mixed>
   *   Synthetic touch bag for one receipt.
   */
  private function touch(string $uuid = 'receipt-a'): array {
    return [
      'source_uuid' => $uuid,
      'submission_id' => 4,
      'received_at' => 1700000000,
      'form' => 'inquiry',
      'langcode' => 'en',
      'utm_source' => 'newsletter',
      'utm_medium' => 'email',
      'utm_campaign' => 'spring',
      'utm_term' => '',
      'utm_content' => '',
      'utm_id' => '',
      'entry_cta' => 'hero',
      'source_url' => '/offer',
      'entry_source' => 'home',
      'referring_page' => '/',
    ];
  }

}
