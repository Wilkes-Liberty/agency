<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\CommercialRecord;

/**
 * Native business writes require explicitly qualified command composition.
 */
final class UnavailablePipelineWriter implements PipelineWriteGuardInterface {

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialRecord $record): void {
    throw new \LogicException('pipeline_writer_unqualified');
  }

}
