<?php

declare(strict_types=1);

namespace Drupal\agency_staff;

use Drupal\agency_staff\DependencyInjection\RetentionPolicyWiringPass;
use Drupal\agency_staff\Identity\BoundPersonBinding;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Wires retention checks and the shared person binding.
 */
final class AgencyStaffServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    $container->addCompilerPass(new RetentionPolicyWiringPass(), PassConfig::TYPE_BEFORE_REMOVING, PHP_INT_MIN);
  }

  /**
   * Binds the shared person port to exact Discovery principal bindings.
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('agency.person_binding')) {
      $container->getDefinition('agency.person_binding')
        ->setClass(BoundPersonBinding::class)
        ->setArguments([
          new Reference('agency_staff.identity'),
          new Reference('agency_staff.store'),
        ]);
    }
  }

}
