<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_recruiting\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Utility\UpdateException;
use Drupal\agency_recruiting\Entity\CareerPosting;
use Drupal\agency_recruiting\Form\PostingDeadline;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Verifies candidate pay storage across upgrades, revisions and direct saves.
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class PostingTermsTest extends RecruitingKernelTestBase {

  /**
   * Synthetic complete terms with one cent between the endpoints.
   */
  private const TERMS = [
    'requisition_id' => 'REQ-01',
    'compensation_min' => '9999999999.98',
    'compensation_max' => '9999999999.99',
    'compensation_currency' => 'CAD',
    'compensation_period' => 'YEAR',
  ];

  /**
   * An upgrade preserves existing revisions without manufacturing pay terms.
   */
  public function testUpgradeAndRevisionHistory(): void {
    $posting = $this->createPosting(['deadline_required' => FALSE]);
    $posting->save();
    $original = $posting->getRevisionId();
    $posting->setNewRevision();
    $posting->set('title', 'Revised title');
    $posting->save();
    $revised = $posting->getRevisionId();

    $this->removeTerms(TRUE);
    $this->runUpdate();
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_career_posting');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $storage->resetCache();
    $current = $storage->load($posting->id());
    $this->assertInstanceOf(CareerPosting::class, $current);
    $this->assertFalse($current->requiresDeadline());
    $this->assertFalse($current->terms()->hasCompensation());
    foreach (self::TERMS as $name => $value) {
      $current->set($name, $value);
    }
    $current->setNewRevision();
    $current->save();
    $firstOffer = $current->getRevisionId();
    $current->setNewRevision();
    $current->set('requisition_id', 'REQ-02');
    $current->set('compensation_min', '9.5');
    $current->set('compensation_max', '10');
    $current->set('compensation_currency', 'EUR');
    $current->set('compensation_period', 'HOUR');
    $current->save();

    $this->runUpdate();
    $storage->resetCache();
    foreach ([$original => 'Synthetic posting', $revised => 'Revised title'] as $revision => $title) {
      $old = $storage->loadRevision($revision);
      $this->assertInstanceOf(CareerPosting::class, $old);
      $this->assertSame($title, $old->get('title')->value);
      foreach (array_keys(self::TERMS) as $name) {
        $this->assertNull($old->get($name)->value);
      }
    }
    $previous = $storage->loadRevision($firstOffer);
    $this->assertInstanceOf(CareerPosting::class, $previous);
    foreach (self::TERMS as $name => $value) {
      $this->assertSame($value, $previous->get($name)->value);
    }
    $latest = $storage->load($posting->id());
    $this->assertInstanceOf(CareerPosting::class, $latest);
    $this->assertSame('9.50', $latest->get('compensation_min')->value);
    $this->assertSame('10.00', $latest->get('compensation_max')->value);
    $this->assertSame('HOUR', $latest->terms()->period);
    $this->assertArrayNotHasKey('agency_career_posting', $this->container->get('entity.definition_update_manager')->getChangeList());
  }

  /**
   * A retry preserves requisitions already stored in the first field.
   */
  public function testResumeUpgrade(): void {
    $posting = $this->createPosting(['requisition_id' => 'REQ-05']);
    $posting->save();
    $this->removeTerms();
    $this->runUpdate();
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_career_posting');
    $current = $storage->loadUnchanged($posting->id());
    $this->assertInstanceOf(CareerPosting::class, $current);
    $this->assertSame('REQ-05', $current->terms()->requisitionId);
    $this->assertFalse($current->terms()->hasCompensation());
  }

  /**
   * A stray revision column must be caught before other fields are installed.
   */
  public function testUnregisteredColumn(): void {
    $this->removeTerms();
    $schema = $this->container->get('database')->schema();
    $schema->addField('agency_career_posting_revision', 'compensation_period', ['type' => 'varchar', 'length' => 5]);
    try {
      $this->runUpdate();
      $this->fail('An unowned column was accepted.');
    }
    catch (UpdateException) {
      $this->assertFalse($schema->fieldExists('agency_career_posting', 'compensation_min'));
    }
  }

  /**
   * The editor's choice survives a reload and cannot bypass a supplied date.
   */
  public function testOpenUntilFilled(): void {
    $posting = $this->createPosting(['status' => 'published']);
    $editor = new PostingDeadline();
    $this->assertSame('dated', $editor->element($posting)['#default_value']);
    $this->assertCount(1, $posting->validate());
    $editor->apply($posting, 'until_filled');
    $this->assertCount(0, $posting->validate());
    $posting->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_career_posting');
    $stored = $storage->loadUnchanged($posting->id());
    $this->assertInstanceOf(CareerPosting::class, $stored);
    $this->assertSame('until_filled', $editor->element($stored)['#default_value']);
    $this->assertTrue($stored->applicationWindow()->acceptsApplications(100));
    $stored->set('valid_through', 100);
    $this->assertFalse($stored->applicationWindow()->acceptsApplications(100));
    $stored->set('valid_through', NULL);
    $stored->set('hiring_status', 'filled');
    $this->assertFalse($stored->applicationWindow()->acceptsApplications(100));
    $this->expectException(\InvalidArgumentException::class);
    $editor->apply($stored, '');
  }

  /**
   * Bypassing entity validation cannot store inaccurate candidate pay.
   */
  public function testInvalidDirectSave(): void {
    $posting = $this->createPosting(self::TERMS);
    $posting->save();
    $posting->setNewRevision();
    $posting->set('compensation_min', '9999999999.991');
    try {
      $posting->save();
      $this->fail('An amount requiring rounding was accepted.');
    }
    catch (EntityStorageException $error) {
      $this->assertInstanceOf(\InvalidArgumentException::class, $error->getPrevious());
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_career_posting');
    $unchanged = $storage->loadUnchanged($posting->id());
    $this->assertInstanceOf(CareerPosting::class, $unchanged);
    $this->assertSame(self::TERMS['compensation_min'], $unchanged->get('compensation_min')->value);
  }

  /**
   * Simulates either an original installation or a partially completed update.
   */
  private function removeTerms(bool $all = FALSE): void {
    $manager = $this->container->get('entity.definition_update_manager');
    foreach (array_slice(array_keys(self::TERMS), $all ? 0 : 1) as $name) {
      $definition = $manager->getFieldStorageDefinition($name, 'agency_career_posting');
      $this->assertNotNull($definition);
      $manager->uninstallFieldStorageDefinition($definition);
    }
  }

  /**
   * Runs the posting terms upgrade.
   */
  private function runUpdate(): void {
    $this->container->get('module_handler')->loadInclude('agency_recruiting', 'install');
    agency_recruiting_update_11002();
  }

}
