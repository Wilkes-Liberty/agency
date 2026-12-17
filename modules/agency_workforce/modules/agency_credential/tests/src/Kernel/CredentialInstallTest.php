<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\agency_credential\UnavailableCredentialPrincipal;
use Drupal\field\Entity\FieldConfig;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves the submodule installs, registers types and uninstalls empty.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CredentialInstallTest extends CredentialKernelTestBase {

  /**
   * Enabling the module registers both types, tables and the vocabulary.
   */
  public function testInstallRegistersEntityTypes(): void {
    $handler = $this->container->get('module_handler');
    $this->assertTrue($handler->moduleExists('agency'));
    $this->assertTrue($handler->moduleExists('agency_credential'));
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    foreach (['agency_credential', 'agency_credential_verification'] as $type) {
      $this->assertArrayHasKey($type, $definitions);
      $this->assertTrue($definitions[$type]->isInternal());
    }
    $this->assertTrue($definitions['agency_credential']->isRevisionable());
    $this->assertFalse($definitions['agency_credential_verification']->isRevisionable());
    $schema = $this->container->get('database')->schema();
    foreach ([
      'agency_credential',
      'agency_credential_revision',
      'agency_credential_verification',
      'agency_credential_outbox',
      'agency_credential_intent',
      'agency_credential_head',
    ] as $table) {
      $this->assertTrue($schema->tableExists($table), $table);
    }
    $this->assertInstanceOf(Vocabulary::class, Vocabulary::load('agency_credential_kind'));
    $flag = FieldConfig::loadByName('taxonomy_term', 'agency_credential_kind', 'agency_authoritative_only');
    $this->assertInstanceOf(FieldConfig::class, $flag);
    $this->assertSame('boolean', $flag->getType());
    $this->assertSame([['value' => 0]], $flag->getDefaultValueLiteral());
  }

  /**
   * Enablement creates no claims, decisions, kind terms or routes.
   */
  public function testEnablementCreatesNoBusinessRecords(): void {
    $this->assertSame(0, $this->rowCount('agency_credential'));
    $this->assertSame(0, $this->rowCount('agency_credential_verification'));
    $this->assertSame(0, $this->evidenceCount());
    $shipped = $this->container->get('entity_type.manager')
      ->getStorage('taxonomy_term')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('vid', 'agency_credential_kind')
      ->condition('tid', $this->kind, '<>')
      ->count()
      ->execute();
    $this->assertSame(0, (int) $shipped);
    $this->container->get('router.builder')->rebuild();
    $routes = $this->container->get('router.route_provider')->getAllRoutes();
    foreach ($routes as $name => $route) {
      $this->assertStringStartsNotWith('agency_credential.', (string) $name);
      $this->assertStringNotContainsString('agency_credential', $route->getPath());
    }
  }

  /**
   * The default principal port refuses every account.
   */
  public function testDefaultPrincipalPortRefuses(): void {
    $port = new UnavailableCredentialPrincipal();
    $this->assertNull($port->personFor($this->participant));
  }

  /**
   * An empty install can be removed and leaves no credential types.
   */
  public function testEmptyModuleCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_credential']);
    $this->assertFalse(
      $this->container->get('module_handler')->moduleExists('agency_credential'),
    );
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $this->assertArrayNotHasKey('agency_credential', $definitions);
    $this->assertArrayNotHasKey('agency_credential_verification', $definitions);
  }

}
