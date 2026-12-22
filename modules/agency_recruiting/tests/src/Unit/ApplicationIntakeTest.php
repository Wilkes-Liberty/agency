<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_recruiting\Unit;

use Drupal\agency_recruiting\Access\PostingWindow;
use Drupal\agency_recruiting\Access\ResumeAccessPolicy;
use Drupal\agency_recruiting\ApplicationIntake;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Form and API submissions must match the current posting and file grant.
 *
 * @group agency
 */
#[Group('agency')]
final class ApplicationIntakeTest extends TestCase {

  /**
   * A stale page or failed lookup must never become a general application.
   */
  public function testSubmissionScope(): void {
    $uuid = '11111111-1111-4111-8111-111111111111';
    $posting = new PostingWindow($uuid, 3, 'published', 'open', 100);
    $intake = new ApplicationIntake(new ResumeAccessPolicy());
    $file = [
      'resume_file_uuid' => '22222222-2222-4222-8222-222222222222',
      'claim_verified' => TRUE,
      'scan_accepted' => TRUE,
      'quarantine_cleared' => TRUE,
    ];
    $this->assertSame('allow', $intake->check($file, $uuid, 3, $posting, 99));
    $this->assertSame('deny', $intake->check($file, $uuid, 2, $posting, 99));
    $this->assertSame('deny', $intake->check($file, $uuid, 3, $posting, 100));
    $this->assertSame('deny', $intake->check($file, $uuid, 3, NULL, 99, TRUE));
    $this->assertSame('deny', $intake->check($file, NULL, NULL, NULL, 99));
    $this->assertSame('allow', $intake->check($file, NULL, NULL, NULL, 99, TRUE));
    $this->assertSame('deny', $intake->check($file, '', NULL, NULL, 99, TRUE));
    $this->assertSame('deny', $intake->check($file + ['postingUuid' => $uuid], NULL, NULL, NULL, 99, TRUE));
    $this->assertSame('deny', $intake->check($file + ['resumeFileUuid' => $uuid], $uuid, 3, $posting, 99));
    $file['quarantine_cleared'] = FALSE;
    $this->assertSame('unavailable', $intake->check($file, $uuid, 3, $posting, 99));
    $file['claim_verified'] = FALSE;
    $this->assertSame('deny', $intake->check($file, $uuid, 3, $posting, 99));
  }

}
