<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_commercial\Kernel;

use Drupal\agency_commercial\Entity\CommercialRecord;
use Drupal\agency_commercial\PipelineWriteGuardInterface;

/**
 * Explicit synthetic permit for storage/access/upgrade fixtures only.
 *
 * These cases qualify historical row storage, not business command policy.
 * NativeOpportunityRecordsTest exercises the real default and command guards.
 */
final class PipelineStorageFixtureGuard implements PipelineWriteGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialRecord $record): void {}

}
