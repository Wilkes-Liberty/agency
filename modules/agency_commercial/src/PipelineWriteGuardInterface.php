<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\CommercialRecord;

/**
 * Trusted native business command permit, distinct from migration restoration.
 */
interface PipelineWriteGuardInterface {

  /**
   * Throws unless this exact record belongs to a current qualified command.
   */
  public function assertWriting(CommercialRecord $record): void;

}
