<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_triage\Kernel;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Enablement creates no Jira records and uninstalls when empty.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class TriageInstallTest extends TriageKernelTestBase {

  /**
   * Enabling the module registers routes without Security-queue paths.
   */
  public function testInstallRegistersSupportRoutesOnly(): void {
    $handler = $this->container->get('module_handler');
    $this->assertTrue($handler->moduleExists('agency_triage'));
    $provider = $this->container->get('router.route_provider');
    $this->assertNotNull($provider->getRouteByName('agency_triage.dashboard'));
    $this->assertSame(
      '/admin/agency/triage',
      $provider->getRouteByName('agency_triage.dashboard')->getPath(),
    );
    foreach ($provider->getAllRoutes() as $name => $route) {
      $this->assertStringNotContainsString('security', strtolower($name));
      $this->assertStringNotContainsString(
        'security',
        strtolower($route->getPath()),
      );
    }
  }

  /**
   * An empty install can be removed.
   */
  public function testEmptyModuleCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_triage']);
    $this->assertFalse(
      $this->container->get('module_handler')->moduleExists('agency_triage'),
    );
  }

}
