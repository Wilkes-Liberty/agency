<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_recruiting\Kernel;

use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Utility\UpdateException;
use Drupal\agency_recruiting\Entity\CareerPosting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The deadline policy update keeps existing postings requiring a deadline.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class PostingDeadlinePolicyUpdateTest extends RecruitingKernelTestBase {

  /**
   * Existing current and revision rows require a deadline after the update.
   */
  public function testExistingPostingsKeepRequiringDeadline(): void {
    $this->removePolicyStorage();
    $now = $this->container->get('datetime.time')->getRequestTime();
    $posting = $this->createPosting([
      'status' => 'published',
      'valid_through' => $now + 86400,
    ]);
    $posting->save();
    $first = (int) $posting->getRevisionId();
    $posting->set('status', 'closed');
    $posting->setNewRevision();
    $posting->save();

    $this->runUpdate();

    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_career_posting');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $storage->resetCache();
    $current = $storage->load($posting->id());
    $this->assertInstanceOf(CareerPosting::class, $current);
    $this->assertSame('1', (string) $current->get('deadline_required')->value);
    $earlier = $storage->loadRevision($first);
    $this->assertInstanceOf(CareerPosting::class, $earlier);
    $this->assertSame('1', (string) $earlier->get('deadline_required')->value);
    $this->assertSame('published', (string) $earlier->get('status')->value);

    // A second run leaves the installed field alone.
    $this->runUpdate();
    $changes = $this->container->get('entity.definition_update_manager')->getChangeList();
    $this->assertArrayNotHasKey('agency_career_posting', $changes);
  }

  /**
   * A column without registered storage is refused, not adopted.
   *
   * @dataProvider partialTables
   */
  #[DataProvider('partialTables')]
  public function testUnregisteredColumnIsRefused(string $table): void {
    $this->removePolicyStorage();
    $this->container->get('database')->schema()->addField(
      $table,
      'deadline_required',
      ['type' => 'int', 'size' => 'tiny', 'not null' => FALSE],
    );
    $this->expectException(UpdateException::class);
    $this->runUpdate();
  }

  /**
   * Supplies each table that may hold a stray column.
   */
  public static function partialTables(): iterable {
    yield 'current table' => ['agency_career_posting'];
    yield 'revision table' => ['agency_career_posting_revision'];
  }

  /**
   * Uninstalls the policy field to model a site before the update.
   */
  private function removePolicyStorage(): void {
    $manager = $this->container->get('entity.definition_update_manager');
    $definition = $manager->getFieldStorageDefinition('deadline_required', 'agency_career_posting');
    $this->assertNotNull($definition);
    $manager->uninstallFieldStorageDefinition($definition);
    $schema = $this->container->get('database')->schema();
    $this->assertFalse($schema->fieldExists('agency_career_posting', 'deadline_required'));
    $this->assertFalse($schema->fieldExists('agency_career_posting_revision', 'deadline_required'));
  }

  /**
   * Runs the update hook.
   */
  private function runUpdate(): void {
    $this->container->get('module_handler')->loadInclude('agency_recruiting', 'install');
    agency_recruiting_update_11001();
  }

}
