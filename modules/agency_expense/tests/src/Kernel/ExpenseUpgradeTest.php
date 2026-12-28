<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_expense\Kernel;

use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Sites on the earlier release keep recording rights and gain the schema.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ExpenseUpgradeTest extends ExpenseKernelTestBase {

  /**
   * The earlier grant becomes the record grant, never the review grant.
   */
  public function testEarlierGrantMapsToRecordOnly(): void {
    $config = $this->container->get('config.factory');
    $config->getEditable('user.role.example_expense_legacy')->setData([
      'uuid' => $this->container->get('uuid')->generate(),
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => [],
      'id' => 'example_expense_legacy',
      'label' => 'Example legacy expense role',
      'weight' => 5,
      'is_admin' => FALSE,
      'permissions' => ['coordinate agency expenses'],
    ])->save();
    $this->container->get('entity_type.manager')
      ->getStorage('user_role')
      ->resetCache();
    $this->container->get('module_handler')
      ->loadInclude('agency_expense', 'php', 'agency_expense.post_update');
    $message = agency_expense_post_update_record_grant_replaces_coordinate();
    $this->assertStringContainsString('example_expense_legacy', $message);
    $role = Role::load('example_expense_legacy');
    $this->assertInstanceOf(Role::class, $role);
    $this->assertSame(['record agency expenses'], $role->getPermissions());
    $this->assertFalse($role->hasPermission('review agency expenses'));
    $untouched = Role::load('expense_coordinator');
    $this->assertInstanceOf(Role::class, $untouched);
    $this->assertSame(['record agency expenses'], $untouched->getPermissions());
    $this->assertSame(
      'No role held the earlier expense grant.',
      agency_expense_post_update_record_grant_replaces_coordinate(),
    );
  }

  /**
   * The update adds the new fields, list status, table and vocabulary.
   */
  public function testUpdateInstallsReviewSchemaOnce(): void {
    $manager = $this->container->get('entity.definition_update_manager');
    foreach ([
      'receipt_reference',
      'category',
      'reviewer_uid',
      'rejection_reason',
    ] as $name) {
      $manager->uninstallFieldStorageDefinition(
        $manager->getFieldStorageDefinition($name, 'agency_expense'),
      );
    }
    $earlier = BaseFieldDefinition::create('string')
      ->setName('status')
      ->setTargetEntityTypeId('agency_expense')
      ->setProvider('agency_expense')
      ->setLabel('Status')
      ->setSetting('max_length', 255)
      ->setRevisionable(TRUE);
    $this->container->get('entity.last_installed_schema.repository')
      ->setLastInstalledFieldStorageDefinition($earlier);
    $schema = $this->container->get('database')->schema();
    $schema->dropTable('agency_expense_obligation');
    $this->createExpense()->save();

    $this->container->get('module_handler')
      ->loadInclude('agency_expense', 'install');
    agency_expense_update_11001();
    agency_expense_update_11001();

    $this->assertArrayNotHasKey(
      'agency_expense',
      $manager->getChangeSummary(),
    );
    $this->assertSame(
      'list_string',
      $manager->getFieldStorageDefinition('status', 'agency_expense')
        ->getType(),
    );
    $this->assertTrue($schema->tableExists('agency_expense_obligation'));
    $this->assertTrue($schema->fieldExists('agency_expense_obligation', 'outcome_state'));
    $this->assertTrue($schema->fieldExists('agency_expense', 'category'));
    $this->assertNotNull(
      $this->container->get('entity_type.manager')
        ->getStorage('taxonomy_vocabulary')
        ->load('agency_expense_category'),
    );
    $ids = $this->container->get('entity_type.manager')
      ->getStorage('agency_expense')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', 'drafted')
      ->execute();
    $this->assertCount(1, $ids);
  }

}
