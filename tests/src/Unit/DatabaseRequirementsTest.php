<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Unit;

use Drupal\Core\Database\Database;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Exercises core's pre-install discovery without opening a connection.
 *
 * @group agency
 */
#[Group('agency')]
final class DatabaseRequirementsTest extends TestCase {

  /**
   * Both modules must refuse unsupported drivers before any database work.
   */
  #[RunInSeparateProcess]
  public function testDriverRequirements(): void {
    $core = dirname((new \ReflectionClass(\Drupal::class))->getFileName(), 2);
    require_once $core . '/includes/install.inc';
    $root = dirname(__DIR__, 3);
    $container = new ContainerBuilder();
    $container->setParameter('app.root', $root);
    $container->set('module_handler', $this->createStub(ModuleHandlerInterface::class));
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects(self::exactly(2))->method('addError')->willReturnSelf();
    $container->set('messenger', $messenger);
    \Drupal::setContainer($container);
    foreach ([
      'agency_migrate' => 'modules/agency_migrate',
      'agency_commercial_contacts' => 'modules/agency_commercial/modules/agency_commercial_contacts',
    ] as $module => $path) {
      $extension = new Extension($root, 'module', "$path/$module.info.yml");
      $list = $this->createStub(ModuleExtensionList::class);
      $list->method('get')->willReturn($extension);
      $container->set('extension.list.module', $list);
      self::assertTrue(drupal_check_module($module));
      foreach (['sqlite', 'mysql', 'pgsql'] as $driver) {
        Database::addConnectionInfo('default', 'default', ['driver' => $driver]);
        self::assertSame($driver !== 'sqlite', drupal_check_module($module), "$module on $driver");
        Database::removeConnection('default');
      }
    }
  }

}
