<?php

declare(strict_types=1);

namespace Drupal\agency_personnel;

use Drupal\agency\Correction\CorrectionTargetInterface;
use Drupal\agency_personnel\Entity\Arrangement;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;

/**
 * Personnel owns arrangement corrections; amendArrangement resolves them.
 */
final class ArrangementCorrectionTarget implements CorrectionTargetInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function targetEntityType(): string {
    return 'agency_arrangement';
  }

  /**
   * {@inheritdoc}
   */
  public function resolvingAction(): string {
    return 'amendArrangement';
  }

  /**
   * {@inheritdoc}
   */
  public function subjectOf(string $uuid, int $revisionId): ?string {
    $storage = $this->entities->getStorage('agency_arrangement');
    if (!$storage instanceof RevisionableStorageInterface) {
      return NULL;
    }
    $revision = $storage->loadRevision($revisionId);
    if (!$revision instanceof Arrangement || $revision->uuid() !== $uuid) {
      return NULL;
    }
    $person = (string) $revision->get('person_uuid')->value;
    return $person === '' ? NULL : $person;
  }

}
