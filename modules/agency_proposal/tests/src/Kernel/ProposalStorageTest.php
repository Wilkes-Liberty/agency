<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_proposal\Kernel;

use Drupal\agency_proposal\Entity\ProposalRecord;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Install, schema, access and append-only storage for proposal records.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ProposalStorageTest extends ProposalKernelTestBase {

  /**
   * Enabling registers internal types, tables and empty host vocabularies.
   */
  public function testInstallRegistersTypesAndEmptyVocabularies(): void {
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $schema = $this->container->get('database')->schema();
    foreach (self::TYPES as $type) {
      $this->assertArrayHasKey($type, $definitions);
      $this->assertTrue($definitions[$type]->isInternal(), $type);
      $this->assertTrue($schema->tableExists($type), $type);
      $this->assertSame(0, $this->stored($type), $type);
    }
    $this->assertTrue($schema->tableExists('agency_solicitation_revision'));
    $this->assertTrue($schema->tableExists('agency_proposal_response_revision'));
    $this->assertFalse($definitions['agency_compliance_requirement']->isRevisionable());
    $this->assertFalse($definitions['agency_proposal_submission']->isRevisionable());
    $this->assertTrue($schema->tableExists('queue'));
    foreach (['agency_requirement_category', 'agency_submission_channel'] as $vid) {
      $this->assertInstanceOf(Vocabulary::class, Vocabulary::load($vid));
    }
    $this->assertFileDoesNotExist($this->getModulePath('agency_proposal') . '/agency_proposal.routing.yml');
    $config = $this->getModulePath('agency_proposal') . '/config';
    foreach (glob($config . '/*/taxonomy.term.*') ?: [] as $file) {
      $this->fail('The package must ship no terms: ' . $file);
    }
  }

  /**
   * Upgrading adds the delivery time and keeps every submission.
   *
   * Failure mode: an upgraded site cannot record a delivery time because
   * the column is missing, or the update drops earlier submissions.
   */
  public function testUpdateAddsDeliveredAtAndKeepsSubmissions(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_proposal_submission');
    $submission = $storage->create([
      'response_uuid' => '00000000-0000-4000-8000-000000000201',
      'response_revision_id' => 1,
      'response_digest' => hash('sha256', 'synthetic-upgrade'),
      'channel' => $this->channel,
      'submitted_at' => 1700000000,
      'receipt_reference' => '00000000-0000-4000-8000-000000000202',
    ]);
    $submission->save();
    $id = $submission->id();

    $manager = $this->container->get('entity.definition_update_manager');
    $manager->uninstallFieldStorageDefinition(
      $manager->getFieldStorageDefinition('delivered_at', 'agency_proposal_submission'),
    );
    $this->container->get('module_handler')->loadInclude('agency_proposal', 'install');
    agency_proposal_update_11001();
    agency_proposal_update_11001();

    $this->assertArrayNotHasKey('agency_proposal_submission', $manager->getChangeSummary());
    $storage->resetCache();
    $reloaded = $storage->load($id);
    $this->assertInstanceOf(ProposalRecord::class, $reloaded);
    $this->assertSame(1700000000, (int) $reloaded->get('submitted_at')->value);
    $this->assertNull($reloaded->get('delivered_at')->value);
  }

  /**
   * An empty install can be removed.
   */
  public function testEmptyModuleCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_proposal']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('agency_proposal'));
    $this->assertNull(Vocabulary::load('agency_submission_channel'));
  }

  /**
   * Each ontology property exists with its marking and storage type.
   */
  public function testSchemaMatchesOntologyPropertiesAndMarkings(): void {
    $path = $this->getModulePath('agency') . '/ontology/ontology.yml';
    $objects = [];
    foreach (Yaml::parseFile($path)['objects'] as $object) {
      $objects[$object['machine_name']] = $object;
    }
    $manager = $this->container->get('entity_type.manager');
    foreach (self::TYPES as $type) {
      $this->assertSame('implemented', $objects[$type]['status'], $type);
      $class = $manager->getDefinition($type)->getClass();
      $this->assertTrue(is_subclass_of($class, ProposalRecord::class), $type);
      $fields = $this->container->get('entity_field.manager')->getFieldStorageDefinitions($type);
      foreach ($objects[$type]['properties'] as $property) {
        $name = $property['name'];
        $this->assertArrayHasKey($name, $fields, $type . '.' . $name);
        $this->assertSame($property['marking'], $class::MARKINGS[$name] ?? NULL, $type . '.' . $name);
        $expected = match (TRUE) {
          in_array($name, ['created', 'changed'], TRUE) => $name,
          in_array($name, ['status', 'bid_decision'], TRUE) => 'list_string',
          $name !== 'uuid' && $property['type'] === 'uuid' => 'string',
          default => $property['type'],
        };
        $this->assertSame($expected, $fields[$name]->getType(), $type . '.' . $name);
      }
      $this->assertSame(
        (bool) $objects[$type]['revisionable'],
        $manager->getDefinition($type)->isRevisionable(),
        $type,
      );
    }
  }

  /**
   * Generic entity access is forbidden for every account, including user 1.
   */
  public function testDefaultAccessDeniesEverything(): void {
    $solicitation = $this->pursuedSolicitation();
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $manager = $this->container->get('entity_type.manager');
    $record = $this->record('agency_solicitation', $solicitation['solicitation_id']);
    foreach ([new AnonymousUserSession(), $admin, $this->coordinator, $this->reviewer] as $account) {
      foreach (['view', 'update', 'delete'] as $operation) {
        $this->assertTrue($record->access($operation, $account, TRUE)->isForbidden(), $operation);
      }
      foreach (self::TYPES as $type) {
        $this->assertTrue($manager->getAccessControlHandler($type)
          ->createAccess(NULL, $account, [], TRUE)->isForbidden(), $type);
      }
    }
    $this->actAs($admin);
    foreach (self::TYPES as $type) {
      $this->assertSame([], $manager->getStorage($type)->getQuery()->accessCheck(TRUE)->execute(), $type);
    }
  }

  /**
   * Editing or deleting a submission through storage is refused.
   */
  public function testSubmissionCannotBeEdited(): void {
    $solicitation = $this->pursuedSolicitation();
    $draft = $this->draft($solicitation, $this->all($solicitation));
    $this->actAs($this->reviewer);
    $receipt = $this->act('submit_response', $this->submitInput($draft), 'storage-submit');
    $submission = $this->record('agency_proposal_submission', $receipt['submission_id']);
    $submission->set('receipt_reference', '00000000-0000-4000-8000-000000000399');
    $this->assertStorageRefused(fn() => $submission->save());
    $this->assertStorageRefused(fn() => $submission->delete());
    $fresh = $this->record('agency_proposal_submission', $receipt['submission_id']);
    $this->assertSame('00000000-0000-4000-8000-000000000301', $fresh->get('receipt_reference')->value);
    $this->assertSame($receipt['response_digest'], $fresh->get('response_digest')->value);
  }

  /**
   * Requirements are immutable and revisions cannot be overwritten or removed.
   */
  public function testHistoryCannotBeOverwritten(): void {
    $solicitation = $this->pursuedSolicitation();
    $requirement = $this->record('agency_compliance_requirement', $solicitation['requirements'][0]);
    $requirement->set('mandatory', FALSE);
    $this->assertStorageRefused(fn() => $requirement->save());

    $record = $this->record('agency_solicitation', $solicitation['solicitation_id']);
    $record->set('status', 'open');
    $record->setNewRevision(FALSE);
    $this->assertStorageRefused(fn() => $record->save());
    $this->assertStorageRefused(fn() => $this->revisions('agency_solicitation')->deleteRevision($solicitation['revision_id']));
    $this->assertStorageRefused(fn() => $record->delete());
    $this->assertSame('pursuing', $this->record('agency_solicitation', $solicitation['solicitation_id'])->get('status')->value);
    $this->assertSame('open', $this->revision('agency_solicitation', $solicitation['revision_id'])->get('status')->value);
  }

  /**
   * Explicit occupied identifiers are refused on create.
   */
  public function testOccupiedUuidIsRefused(): void {
    $solicitation = $this->pursuedSolicitation();
    $copy = $this->container->get('entity_type.manager')
      ->getStorage('agency_solicitation')
      ->create(['uuid' => $solicitation['solicitation_id'], 'status' => 'open']);
    $this->assertStorageRefused(fn() => $copy->save());
    $this->assertSame(1, $this->stored('agency_solicitation'));
  }

  /**
   * Proposal sources reference no workforce, Discovery or commercial commands.
   */
  public function testSourceDoesNotReferenceOtherCapabilities(): void {
    $root = dirname(__DIR__, 3);
    $forbidden = [
      'Drupal\\agency_staff\\',
      'Drupal\\agency_workforce\\',
      'Drupal\\agency_recruiting\\',
      'Drupal\\agency_commercial\\',
      'Drupal\\agency_engagement\\',
      'Drupal\\agency_expense\\',
    ];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
    $scanned = 0;
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (!$file->isFile() || str_contains($path, '/tests/')
        || !preg_match('/\\.(php|module|install|yml)$/', $path)) {
        continue;
      }
      $scanned++;
      foreach ($forbidden as $needle) {
        $this->assertStringNotContainsString($needle, (string) file_get_contents($path), $path);
      }
    }
    $this->assertGreaterThan(0, $scanned);
  }

  /**
   * Asserts storage refuses a write.
   */
  private function assertStorageRefused(callable $write): void {
    try {
      $write();
      $this->fail('Storage must refuse the write.');
    }
    catch (EntityStorageException $exception) {
      $this->assertContains($exception->getMessage(), ['append_only', 'collision']);
    }
  }

}
