<?php

declare(strict_types=1);

namespace Drupal\agency_personnel_audit_test;

use Drupal\agency_workforce\Audit\PersonnelAccessAuditor;
use Drupal\Core\Entity\EntityInterface;
use Drupal\entity_test\Entity\EntityTest;

/**
 * Supplies only the synthetic host's personnel subject and permission map.
 */
final class SyntheticPersonnelAuditor extends PersonnelAccessAuditor {

  public const AUDITED_PERMISSIONS = ['manage staff documents'];

  /**
   * {@inheritdoc}
   */
  protected function uidFromHop(EntityInterface $entity): ?int {
    if ($entity instanceof EntityTest && $entity->hasField('field_guarded_p')) {
      return (int) $entity->getOwnerId();
    }
    return parent::uidFromHop($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function isSubjectRoot(EntityInterface $entity): bool {
    return $entity instanceof EntityTest && $entity->hasField('field_guarded_p');
  }

}
