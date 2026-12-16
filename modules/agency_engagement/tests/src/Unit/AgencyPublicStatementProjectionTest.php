<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use Drupal\agency_engagement\PublicStatementProjection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Public statement lines omit private notes and rates.
 *
 * @group agency
 */
#[Group('agency')]
final class AgencyPublicStatementProjectionTest extends TestCase {

  /**
   * The public line is exactly the ratified keys.
   */
  public function testPublicLineIsTheAllowlist(): void {
    $line = PublicStatementProjection::line([
      'public_summary' => 'Public',
      'seconds' => 61,
      'date' => '2026-01-06',
      'note' => 'Private fixture note',
      'hourly_rate_minor' => 15000,
      'filename' => 'secret-resume.pdf',
    ]);
    $this->assertSame(PublicStatementProjection::KEYS, array_keys($line));
    $this->assertSame('Public', $line['public_summary']);
    $this->assertSame(61, $line['seconds']);
    $this->assertSame('2026-01-06', $line['date']);
    foreach (PublicStatementProjection::PRIVATE_KEYS as $key) {
      $this->assertArrayNotHasKey($key, $line);
    }
  }

  /**
   * Feed projections keep zero quantities and strip private prose provenance.
   */
  public function testFrozenStatementProjection(): void {
    $prose = ['text' => 'Reviewed public text', 'langcode' => 'fr', 'source_hash' => 'internal'];
    $body = [
      'groups' => [[
        'engagement' => 19,
        'title' => 'Design',
        'lines' => [['public_summary' => 'Review', 'date' => '2026-01-06', 'seconds' => 0, 'note' => 'private']],
      ],
      ],
      'used_seconds' => 0,
      'remaining_seconds' => -10,
      'budget_reference' => 'private',
      'presentation' => ['version' => 2, 'prose' => [['title' => $prose, 'lines' => [['public_summary' => $prose]]]]],
    ];
    $statement = PublicStatementProjection::statement(9, 0, $body);
    $public = ['text' => 'Reviewed public text', 'langcode' => 'fr'];
    $this->assertSame([
      'id' => '9',
      'frozen_at' => '1970-01-01T00:00:00+00:00',
      'groups' => [[
        'title' => 'Design',
        'lines' => [[
          'public_summary' => 'Review',
          'seconds' => 0,
          'date' => '2026-01-06',
          'public_summary_presentation' => $public,
        ],
        ],
        'title_presentation' => $public,
      ],
      ],
      'used_seconds' => 0,
      'remaining_seconds' => -10,
    ], $statement);
    $body['presentation']['prose'][0]['lines'] = [];
    $this->expectException(\UnexpectedValueException::class);
    PublicStatementProjection::statement(9, 0, $body);
  }

}
