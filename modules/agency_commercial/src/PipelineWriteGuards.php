<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\agency_commercial\Entity\Activity;
use Drupal\agency_commercial\Entity\CommercialRecord;
use Drupal\agency_commercial\Entity\Opportunity;

/**
 * Dispatches explicitly composed commands without sharing their write permits.
 */
final class PipelineWriteGuards implements PipelineWriteGuardInterface {

  /**
   * Constructs the exact command instances used by the qualified adapter.
   */
  public function __construct(
    private readonly OpportunityRecords $opportunities,
    private readonly ActivityRecords $activities,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function assertWriting(CommercialRecord $record): void {
    match (TRUE) {
      $record instanceof Opportunity => $this->opportunities->assertWriting($record),
      $record instanceof Activity => $this->activities->assertWriting($record),
      default => throw new \LogicException('pipeline_writer_unqualified'),
    };
  }

}
