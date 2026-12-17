<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Generic entity access is denied; the actions are the only write path.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CredentialAccessTest extends CredentialKernelTestBase {

  /**
   * Anonymous, authenticated, user 1, the owner and verifier are denied.
   */
  public function testDefaultAccessDeniesEverything(): void {
    $result = $this->container->get('agency_credential.commands')
      ->submitCredential($this->claim(), 'access-submit');
    $manager = $this->container->get('entity_type.manager');
    $loaded = $manager->getStorage('agency_credential')
      ->loadByProperties(['uuid' => $result['receipt']['credential_id']]);
    $claim = reset($loaded);
    $this->assertNotFalse($claim);
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    foreach ([
      new AnonymousUserSession(),
      $this->participant,
      $this->verifier,
      $admin,
    ] as $account) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertTrue($claim->access($operation, $account, TRUE)->isForbidden(), $operation);
      }
      foreach (['agency_credential', 'agency_credential_verification'] as $type) {
        $this->assertTrue(
          $manager->getAccessControlHandler($type)
            ->createAccess(NULL, $account, [], TRUE)
            ->isForbidden(),
          $type,
        );
      }
    }
  }

  /**
   * Access-checked queries list nothing, including for user 1.
   */
  public function testAccessCheckedQueryReturnsNothing(): void {
    $commands = $this->container->get('agency_credential.commands');
    $result = $commands->submitCredential($this->claim(), 'query-submit');
    $this->actAs($this->verifier);
    $commands->verifyCredential(
      $result['receipt']['credential_id'],
      $this->ruling(hash('sha256', 'evidence-v1')),
      'query-verify',
    );
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $this->actAs($admin);
    $manager = $this->container->get('entity_type.manager');
    foreach (['agency_credential', 'agency_credential_verification'] as $type) {
      $this->assertSame([], $manager->getStorage($type)->getQuery()->accessCheck(TRUE)->execute(), $type);
    }
  }

}
