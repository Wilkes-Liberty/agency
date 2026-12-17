<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_roster\Kernel;

use Drupal\agency_roster\Exception\RosterRefusal;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Generic entity access is denied; the roster read needs the explicit grant.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class RosterAccessTest extends RosterKernelTestBase {

  /**
   * Anonymous, authenticated, user 1 and coordinators are all denied.
   */
  public function testDefaultAccessDeniesEverything(): void {
    $participation = $this->createParticipation();
    $participation->save();
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $handler = $this->container->get('entity_type.manager')
      ->getAccessControlHandler('agency_roster_participation');
    foreach ([
      new AnonymousUserSession(),
      $this->authenticatedUser(),
      $admin,
      $this->coordinator,
    ] as $account) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertTrue(
          $participation->access($operation, $account, TRUE)->isForbidden(),
          $operation,
        );
      }
      $this->assertTrue(
        $handler->createAccess(NULL, $account, [], TRUE)->isForbidden(),
      );
    }
  }

  /**
   * Access-checked queries list nothing, including for user 1.
   */
  public function testAccessCheckedQueryReturnsNothing(): void {
    $this->createParticipation()->save();
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $this->container->get('current_user')->setAccount($admin);
    $ids = $this->container->get('entity_type.manager')
      ->getStorage('agency_roster_participation')
      ->getQuery()
      ->accessCheck(TRUE)
      ->execute();
    $this->assertSame([], $ids);
  }

  /**
   * The roster read refuses accounts without the explicit grant.
   */
  public function testRosterReadRequiresExplicitGrant(): void {
    $this->createParticipation()->save();
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    foreach ([
      new AnonymousUserSession(),
      $this->authenticatedUser(),
      $admin,
    ] as $account) {
      $this->container->get('current_user')->setAccount($account);
      try {
        $this->container->get('agency_roster.reads')->activeRoster();
        $this->fail('The roster read must refuse.');
      }
      catch (RosterRefusal $exception) {
        $this->assertSame('forbidden', $exception->reason);
      }
    }
  }

}
