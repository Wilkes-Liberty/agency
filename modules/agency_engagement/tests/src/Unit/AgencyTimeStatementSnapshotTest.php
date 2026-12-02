<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use Drupal\agency_engagement\TimeStatementSnapshot;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Statement boundary: private fields, duplicate pins and ordering.
 *
 * @group agency
 */
#[Group('agency')]
final class AgencyTimeStatementSnapshotTest extends TestCase {

  /**
   * Ordered projections preserve exact seconds, zero and negative balances.
   */
  public function testExactPublicSnapshot(): void {
    $first = $this->line(1, 8, 61);
    $second = $this->line(2, 9, 0);
    $third = $this->line(3, 8, 62);
    $snapshot = TimeStatementSnapshot::snapshot([$first, $second, $third], 100, 'budget-v1');
    self::assertSame(123, $snapshot['used_seconds']);
    self::assertSame(-23, $snapshot['remaining_seconds']);
    self::assertSame([8, 9], array_column($snapshot['groups'], 'engagement'));
    self::assertSame([61, 62], array_column($snapshot['groups'][0]['lines'], 'seconds'));
    self::assertSame(0, $snapshot['groups'][1]['lines'][0]['seconds']);
    self::assertSame(['public_summary', 'seconds', 'date'], array_keys($snapshot['groups'][0]['lines'][0]));
    self::assertNull(TimeStatementSnapshot::snapshot([$first], NULL, '')['remaining_seconds']);
  }

  /**
   * A private or ambiguous projection refuses rather than freezing bad data.
   */
  public function testRefusesUnsafeProjections(): void {
    $line = $this->line(1, 8, 61);
    $cases = [
      [],
      [$line, $line],
      [$line + ['note' => 'Private note']],
      [$line + ['hourly_rate_minor' => 100]],
      [array_replace($line, ['seconds' => -1])],
      [array_replace($line, ['seconds' => '61'])],
      [array_replace($line, ['public_summary' => ' '])],
      [$line, array_replace($this->line(2, 8, 62), ['title' => 'Different work'])],
    ];
    foreach ($cases as $lines) {
      $error = NULL;
      try {
        TimeStatementSnapshot::snapshot($lines, NULL, '');
      }
      catch (\InvalidArgumentException | \DomainException $caught) {
        $error = $caught;
      }
      self::assertNotNull($error);
    }
    $this->expectException(\InvalidArgumentException::class);
    TimeStatementSnapshot::snapshot([$line], 100, '');
  }

  /**
   * Explicit public-only input; identity and current access come from the host.
   */
  private function line(int $id, int $engagement, int $seconds): array {
    return [
      'id' => $id,
      'revision' => $id + 10,
      'engagement' => $engagement,
      'title' => 'Work ' . $engagement,
      'public_summary' => 'Public work ' . $id,
      'seconds' => $seconds,
      'date' => '2026-09-30',
    ];
  }

}
