<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_availability\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Generic entity access is never a write or read path.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class AvailabilityAccessTest extends AvailabilityKernelTestBase {

  /**
   * Anonymous, authenticated, user 1 and the coordinator are all denied.
   */
  public function testDefaultAccessDeniesEverything(): void {
    $offer = $this->offer('access-offer-key');
    $hold = $this->hold('access-hold-key', $offer);
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $entities = $this->container->get('entity_type.manager');
    foreach (['agency_availability' => $offer, 'agency_availability_hold' => $hold] as $type => $uuid) {
      $loaded = $entities->getStorage($type)->loadByProperties(['uuid' => $uuid]);
      $record = reset($loaded);
      $handler = $entities->getAccessControlHandler($type);
      foreach ([new AnonymousUserSession(), $this->participantAccount, $admin, $this->coordinator] as $account) {
        foreach (['view', 'update', 'delete'] as $operation) {
          $this->assertTrue($record->access($operation, $account, TRUE)->isForbidden(), $type . ':' . $operation);
        }
        $this->assertTrue($handler->createAccess(NULL, $account, [], TRUE)->isForbidden(), $type);
      }
    }
  }

  /**
   * Access-checked queries list nothing, including for user 1.
   */
  public function testAccessCheckedQueryReturnsNothing(): void {
    $offer = $this->offer('query-offer-key');
    $this->hold('query-hold-key', $offer);
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $this->container->get('current_user')->setAccount($admin);
    foreach (['agency_availability', 'agency_availability_hold'] as $type) {
      $ids = $this->container->get('entity_type.manager')->getStorage($type)
        ->getQuery()->accessCheck(TRUE)->execute();
      $this->assertSame([], $ids, $type);
    }
  }

}
