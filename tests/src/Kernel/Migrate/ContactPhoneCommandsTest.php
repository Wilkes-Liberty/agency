<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\Migrate;

use Composer\Autoload\ClassLoader;
use Consolidation\AnnotatedCommand\AnnotatedCommandFactory;
use Drupal\agency_commercial_contacts\Drush\Commands\ContactPhoneCommands;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drush\Config\DrushConfig;
use Drush\Log\DrushLoggerManager;
use Drush\Runtime\ServiceManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * The contact phone Drush commands, discovered as Drush finds them.
 *
 * Failures: the derive command changes stored values, derives unreadable
 * phones or derives twice; the report lists derivable phones as needing
 * review or reads another tenant.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ContactPhoneCommandsTest extends MigrateKernelTestBase {

  private const TENANT = '10000000-0000-4000-8000-000000000001';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'agency_workforce', 'agency_organization', 'agency_commercial',
    'agency_commercial_contacts', 'options', 'telephone', 'address',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', [PhoneDerivation::TABLE]);
    $this->installConfig(['agency_commercial']);
  }

  /**
   * Derive fills readable numbers once; report lists unreadable ones.
   */
  public function testDeriveAndReport(): void {
    $database = $this->container->get('database');
    foreach ([1 => 'ask reception', 2 => '(202) 555-0143', 3 => '202.555.0100'] as $id => $phone) {
      foreach (['agency_commercial_contact', 'agency_commercial_contact_revision'] as $table) {
        $database->insert($table)->fields([
          'id' => $id,
          'revision_id' => $id,
          'phone__value' => $phone,
          'phone__e164' => NULL,
        ] + ($table === 'agency_commercial_contact' ? [
          'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
          'label' => 'Contact ' . $id,
          'tenant_uuid' => self::TENANT,
        ] : []))->execute();
      }
    }
    $commands = $this->commands();
    $this->assertArrayHasKey('agency:contact-phones:derive', $commands);
    $this->assertArrayHasKey('agency:contact-phones:report', $commands);
    $definition = $commands['agency:contact-phones:report']->getDefinition();
    $this->assertTrue($definition->getOption('tenant')->acceptValue());
    $this->assertFalse($definition->getOption('all')->acceptValue());

    $handler = ContactPhoneCommands::create($this->container);
    $handler->setLogger(new DrushLoggerManager());
    $all = ['tenant' => NULL, 'all' => TRUE, 'format' => 'table'];
    $this->assertSame([
      ['contact_uuid' => '00000000-0000-4000-8000-000000000001', 'phone' => 'ask reception', 'status' => 'unreadable'],
      ['contact_uuid' => '00000000-0000-4000-8000-000000000002', 'phone' => '(202) 555-0143', 'status' => 'derivable'],
      ['contact_uuid' => '00000000-0000-4000-8000-000000000003', 'phone' => '202.555.0100', 'status' => 'derivable'],
    ], $handler->report($all)->getArrayCopy());

    $this->assertSame(0, $handler->derive());
    $stored = $database->select('agency_commercial_contact', 'c')->fields('c', ['id', 'phone__value'])->orderBy('id')->execute()->fetchAllKeyed();
    $this->assertSame([1 => 'ask reception', 2 => '(202) 555-0143', 3 => '202.555.0100'], $stored);
    $this->assertSame(['+12025550143'], array_values(PhoneDerivation::derived($database, 2)));
    $this->assertSame(['+12025550100'], array_values(PhoneDerivation::derived($database, 3)));
    $this->assertSame(0, $handler->derive());
    $this->assertSame(2, (int) $database->select(PhoneDerivation::TABLE)->countQuery()->execute()->fetchField());

    $this->assertSame([
      ['contact_uuid' => '00000000-0000-4000-8000-000000000001', 'phone' => 'ask reception', 'status' => 'unreadable'],
    ], $handler->report(['all' => FALSE] + $all)->getArrayCopy());
    $this->assertSame([], $handler->report(['tenant' => '10000000-0000-4000-8000-000000000002'] + $all)->getArrayCopy());
  }

  /**
   * Discovers the module's commands as Drush does and reads their definitions.
   *
   * @return array<string, \Symfony\Component\Console\Command\Command>
   *   Commands keyed by name.
   */
  private function commands(): array {
    $manager = new ServiceManager(new ClassLoader(), new DrushConfig(), new NullLogger());
    $path = DRUPAL_ROOT . '/' . $this->container->get('module_handler')->getModule('agency_commercial_contacts')->getPath() . '/src/Drush';
    $classes = $manager->discoverModuleCommands([$path], 'Drupal\\agency_commercial_contacts\\Drush');
    $this->assertSame([ContactPhoneCommands::class], array_values($classes));
    $indexed = [];
    foreach ((new AnnotatedCommandFactory())->createCommandsFromClass(ContactPhoneCommands::create($this->container)) as $command) {
      $indexed[$command->getName()] = $command;
    }
    return $indexed;
  }

}
