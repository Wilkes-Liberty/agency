<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_triage\Kernel;

use Drupal\agency_triage\Controller\TriageDashboardController;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The support-queue permission is explicit and does not cover Security.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class TriageAccessTest extends TriageKernelTestBase {

  /**
   * The grant is restricted and unique to the support queue.
   */
  public function testPermissionIsRestrictedAndUnique(): void {
    $permissions = $this->container->get('user.permissions')
      ->getPermissions();
    $this->assertArrayHasKey(
      'view agency triage support queue',
      $permissions,
    );
    $this->assertTrue(
      $permissions['view agency triage support queue']['restrict access'],
    );
    $this->assertSame(
      'agency_triage',
      $permissions['view agency triage support queue']['provider'],
    );
    foreach (array_keys($permissions) as $name) {
      $this->assertStringNotContainsString('security', strtolower($name));
    }
  }

  /**
   * Anonymous visitors cannot load the dashboard or proxy.
   */
  public function testAnonymousIsDenied(): void {
    $this->assertRouteDenied($this->anonymousUser());
  }

  /**
   * A signed-in account still needs the support-queue grant.
   */
  public function testAuthenticatedWithoutPermissionIsDenied(): void {
    $this->assertRouteDenied($this->authenticatedUser());
  }

  /**
   * An explicit grant opens the dashboard and GET proxy.
   */
  public function testGrantedAccountCanAccessDashboard(): void {
    $manager = $this->container->get('access_manager');
    foreach ([
      'agency_triage.dashboard' => [],
      'agency_triage.api_queue' => ['workspace' => 'default'],
      'agency_triage.api_request' => [
        'workspace' => 'default',
        'issue' => 'EX-1',
      ],
      'agency_triage.api_sla' => [
        'workspace' => 'default',
        'issue' => 'EX-1',
      ],
    ] as $route => $parameters) {
      $this->assertTrue(
        $manager->checkNamedRoute($route, $parameters, $this->reader),
        $route,
      );
    }
  }

  /**
   * The dashboard attach list includes the island and workspace id.
   */
  public function testDashboardMountsIslandWithWorkspace(): void {
    $this->container->get('current_user')->setAccount($this->reader);
    $build = TriageDashboardController::create($this->container)->page();
    $this->assertSame(
      ['agency_triage/dashboard'],
      $build['#attached']['library'],
    );
    $this->assertSame('default', $build['#attributes']['data-workspace-id']);
    $this->assertSame('1', $build['#attributes']['data-desk-id']);
    $this->assertSame('10', $build['#attributes']['data-queue-id']);
    $this->assertStringContainsString(
      '/admin/agency/triage/api/default/queue',
      $build['#attributes']['data-api-queue'],
    );
  }

  /**
   * No write methods are registered for the proxy.
   */
  public function testProxyRoutesAreGetOnly(): void {
    $provider = $this->container->get('router.route_provider');
    foreach ([
      'agency_triage.api_queue',
      'agency_triage.api_request',
      'agency_triage.api_sla',
    ] as $name) {
      $route = $provider->getRouteByName($name);
      $this->assertSame(['GET'], $route->getMethods());
    }
    $names = array_keys(iterator_to_array($provider->getAllRoutes()));
    foreach ($names as $name) {
      $this->assertStringNotContainsString('draft', $name);
      $this->assertStringNotContainsString('comment', $name);
    }
  }

  /**
   * Asserts dashboard and proxy routes refuse an account.
   */
  private function assertRouteDenied(object $account): void {
    $manager = $this->container->get('access_manager');
    $this->assertFalse($manager->checkNamedRoute(
      'agency_triage.dashboard',
      [],
      $account,
    ));
    $this->assertFalse($manager->checkNamedRoute(
      'agency_triage.api_queue',
      ['workspace' => 'default'],
      $account,
    ));
  }

}
