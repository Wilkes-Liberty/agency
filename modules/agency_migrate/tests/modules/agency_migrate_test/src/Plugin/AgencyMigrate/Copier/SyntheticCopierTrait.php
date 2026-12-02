<?php

declare(strict_types=1);

namespace Drupal\agency_migrate_test\Plugin\AgencyMigrate\Copier;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Shared synthetic access, markings and interrupt behavior.
 *
 * @property \Drupal\Core\State\StateInterface $state
 */
trait SyntheticCopierTrait {

  /**
   * {@inheritdoc}
   */
  public function contentDigest(ContentEntityInterface $entity): string {
    $digest = parent::contentDigest($entity);
    if (\Drupal::hasService('agency_migrate_test.after_digest')) {
      (\Drupal::service('agency_migrate_test.after_digest'))();
    }
    return $digest;
  }

  /**
   * {@inheritdoc}
   */
  public function propertyMarkings(): array {
    return [
      'title' => 'public',
      'payload' => 'internal',
      'formatted' => 'internal',
      'reviewers' => 'internal',
      'related_id' => 'internal',
      'access_class' => 'confidential',
      'file_uuid' => 'confidential',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function referencePropertyNames(): array {
    return ['related_id'];
  }

  /**
   * {@inheritdoc}
   */
  public function accessDecision(string $principal, string $side, int $id): bool {
    $entity = $side === 'source' ? $this->loadSource($id) : $this->loadTarget($id);
    if (!$entity instanceof ContentEntityInterface) {
      return FALSE;
    }
    $class = (string) $entity->get('access_class')->value;
    if ($class === 'open') {
      return TRUE;
    }
    return $principal === 'owner-' . $id;
  }

  /**
   * {@inheritdoc}
   */
  public function historyManifest(ContentEntityInterface $entity): array {
    if ($this->state->get('agency_migrate_test.invalid_history_manifest')) {
      return [];
    }
    return parent::historyManifest($entity);
  }

  /**
   * {@inheritdoc}
   */
  public function loadSourceBatch(int $after_id, int $limit): array {
    if (\Drupal::hasService('agency_migrate_test.before_source_batch')) {
      (\Drupal::service('agency_migrate_test.before_source_batch'))();
    }
    if ($this->state->get('agency_migrate_test.short_source_inventory')) {
      return $after_id > 0 ? [] : parent::loadSourceBatch(0, 1);
    }
    return parent::loadSourceBatch($this->state->get('agency_migrate_test.repeat_source_inventory') ? 0 : $after_id, $limit);
  }

  /**
   * {@inheritdoc}
   */
  public function loadTargetBatch(int $after_id, int $limit): array {
    return parent::loadTargetBatch($this->state->get('agency_migrate_test.repeat_target_inventory') ? 0 : $after_id, $limit);
  }

  /**
   * {@inheritdoc}
   */
  public function copyToTarget(ContentEntityInterface $source): ContentEntityInterface {
    $stop = $this->state->get('agency_migrate_test.interrupt_title');
    if (is_string($stop) && $stop !== '' && (string) $source->get('title')->value === $stop) {
      throw new \RuntimeException('synthetic interrupt');
    }
    $target = parent::copyToTarget($source);
    if ($this->state->get('agency_migrate_test.change_source_during_copy')) {
      $source->setNewRevision(TRUE);
      $source->isDefaultRevision(FALSE);
      $source->set('payload', 'In-process source mutation');
      $source->save();
    }
    return $target;
  }

}
