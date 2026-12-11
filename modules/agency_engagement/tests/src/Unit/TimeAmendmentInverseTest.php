<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use Drupal\agency_engagement\Migration\TimeAmendmentInverse;
use Drupal\agency_engagement\TimeInput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Closed native amendment inverse refuses proposal drift and unknown states.
 */
#[CoversClass(TimeAmendmentInverse::class)]
#[Group('agency')]
final class TimeAmendmentInverseTest extends TestCase {

  /**
   * Native proposal bytes reconstruct the closed Agency inverse shape.
   */
  public function testFromNativeProvesClosedProposal(): void {
    $proposed = TimeInput::normalize([
      'mode' => 'duration',
      'date' => '2026-09-30',
      'timezone' => 'UTC',
      'seconds' => 3727,
      'note' => 'Private note',
      'public_summary' => 'Public',
      'task_label' => 'Task',
      'billable' => TRUE,
    ]);
    $native = [
      'id' => 41,
      'revision' => 1,
      'source_revision' => 17,
      'status' => 'pending',
      'reason' => 'Fix the label',
      'proposed_values' => json_encode($proposed, JSON_THROW_ON_ERROR),
      'review_reason' => '',
      'reviewed_at' => NULL,
      'entry_revision' => NULL,
    ];
    $expected = [
      'id' => 41,
      'revision' => 1,
      'source_revision' => 17,
      'status' => 'pending',
      'reason' => 'Fix the label',
      'proposed' => TimeAmendmentInverse::proposedValues($proposed),
      'review_reason' => '',
      'reviewed_at' => NULL,
      'entry_revision' => NULL,
    ];
    $this->assertSame($expected, TimeAmendmentInverse::fromNative($native));
    TimeAmendmentInverse::prove($native, $expected);
  }

  /**
   * Drifted proposal bytes refuse rather than invent a tracker-free substitute.
   */
  public function testProposedValuesRefuseDrift(): void {
    $proposed = TimeInput::normalize([
      'mode' => 'duration',
      'date' => '2026-09-30',
      'timezone' => 'UTC',
      'seconds' => 3727,
      'note' => '',
    ]);
    unset($proposed['started_at'], $proposed['ended_at']);
    $this->expectException(ConflictHttpException::class);
    TimeAmendmentInverse::proposedValues(json_encode($proposed, JSON_THROW_ON_ERROR));
  }

  /**
   * Host tracker keys cannot enter Agency proposal custody.
   */
  public function testProposedValuesRefuseTrackerContext(): void {
    $proposed = TimeInput::normalize([
      'mode' => 'duration',
      'date' => '2026-09-30',
      'timezone' => 'UTC',
      'seconds' => 3727,
      'note' => '',
    ]);
    $proposed['tracker_item_ref'] = 'PROJ-1';
    $this->expectException(ConflictHttpException::class);
    TimeAmendmentInverse::proposedValues($proposed);
  }

}
