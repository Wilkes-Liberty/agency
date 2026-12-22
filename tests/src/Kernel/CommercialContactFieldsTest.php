<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\agency_commercial\ContactMigration\ContactFieldDefinitions;
use Drupal\agency_commercial\ContactMigration\ContactFieldUpgrade;
use Drupal\agency_commercial\ContactMigration\ContactTelephoneItem;
use Drupal\agency_commercial\ContactMigration\PhoneInputBaseline;
use Drupal\agency_commercial\ContactMigration\PhoneNormalizer;
use Drupal\agency_commercial\ContactMigration\PhoneRegion;
use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Component\Serialization\PhpSerialize;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\KeyValueStore\KeyValueDatabaseFactory;
use Drupal\Core\Utility\UpdateException;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Contact storage upgrade and typed fields on an actual revisioned entity.
 *
 * Failures: lost current/history values, accidental trimming, changed identity,
 * unsupported type conversion, repeated update and wrong widgets/constraints.
 *
 * @group agency
 * @group agency_phone_storage
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[Group('agency_phone_storage')]
#[RunTestsInSeparateProcesses]
final class CommercialContactFieldsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'options', 'entity_test', 'telephone', 'address',
    'agency', 'agency_commercial', 'agency_contact_fields_test',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    // Definition and deleted-field metadata must share the SQL transaction.
    parent::register($container);
    $container->set('keyvalue', new KeyValueDatabaseFactory(new PhpSerialize(), Database::getConnection()));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $this->installConfig(['system', 'user', 'address', 'agency_commercial']);
  }

  /**
   * Installed field plugins, validation and widgets follow the typed contract.
   */
  public function testInstalledContactFieldTypesAndWidgets(): void {
    $fields = $this->container->get('entity_field.manager')->getFieldDefinitions('entity_test_rev', 'entity_test_rev');
    foreach (['email' => 'email', 'phone' => 'telephone', 'address' => 'address'] as $name => $type) {
      $this->assertSame($type, $fields[$name]->getType());
      $this->assertSame($type . '_default', $fields[$name]->getDisplayOptions('form')['type']);
      $this->assertTrue($fields[$name]->getFieldStorageDefinition()->isRevisionable());
    }
    $contact = $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->create([]);
    $this->assertInstanceOf(ContentEntityInterface::class, $contact);
    $contact->set('phone', 'not-a-number');
    $violations = $contact->get('phone')->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('Enter a phone number such as +1 201-555-0123.', (string) $violations->get(0)->getMessage());
    foreach (['   ', '12'] as $unreadable) {
      $contact->set('phone', $unreadable);
      $this->assertCount(1, $contact->get('phone')->validate(), var_export($unreadable, TRUE));
    }
    $contact->set('phone', '+12025550101');
    $this->assertCount(0, $contact->get('phone')->validate());
  }

  /**
   * People may type common formats; they are kept as typed and normalized.
   */
  public function testCommonPhoneFormatsAreAcceptedAndNormalized(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    foreach ([
      '(202) 555-0143' => '+12025550143',
      '202.555.0143' => '+12025550143',
      '+1 202 555 0143' => '+12025550143',
      '+44 20 7946 0958' => '+442079460958',
    ] as $typed => $e164) {
      $contact = $storage->create(['phone' => $typed]);
      $this->assertInstanceOf(ContentEntityInterface::class, $contact);
      $this->assertCount(0, $contact->get('phone')->validate(), $typed);
      $contact->save();
      $this->assertSame($typed, $contact->get('phone')->value);
      $this->assertSame($e164, $contact->get('phone')->e164);
    }
  }

  /**
   * Stored source values never block an edit; changed input is checked.
   */
  public function testOnlyNewOrChangedPhoneInputIsChecked(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $contact = $storage->create(['name' => 'Kept', 'phone' => '+12025550143']);
    $contact->save();
    // A transferred value is written as received, outside entity validation.
    $database = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $database->update($table)->fields(['phone__value' => 'ask reception', 'phone__e164' => NULL])->condition('id', $contact->id())->execute();
    }
    $storage->resetCache();
    $loaded = $storage->load($contact->id());
    $this->assertInstanceOf(ContentEntityInterface::class, $loaded);
    $loaded->set('name', 'Renamed');
    $this->assertCount(0, $loaded->get('phone')->validate());
    $loaded->set('phone', 'still not a number');
    $this->assertCount(1, $loaded->get('phone')->validate());

    // An unsaved view of a stored component compares with its recorded
    // baseline, so the unchanged value it carries is not new input.
    $view = $storage->create(['phone' => 'ask reception']);
    $this->assertInstanceOf(ContentEntityInterface::class, $view);
    $this->assertCount(1, $view->get('phone')->validate());
    PhoneInputBaseline::remember($view, 'ask reception');
    $this->assertCount(0, $view->get('phone')->validate());
    $view->set('phone', 'still not a number');
    $this->assertCount(1, $view->get('phone')->validate());

    // A site may switch the check off; stored and new values then pass.
    $this->config('agency_commercial.phone')->set('validate_changed_input', FALSE)->save();
    $this->assertCount(0, $loaded->get('phone')->validate());
  }

  /**
   * The phone region follows Agency, then the site, then the United States.
   */
  public function testPhoneRegionResolution(): void {
    $this->assertSame('US', PhoneRegion::resolve());
    $this->config('system.date')->set('country.default', 'GB')->save();
    $this->assertSame('GB', PhoneRegion::resolve());
    $this->config('agency_commercial.phone')->set('default_region', 'CA')->save();
    $this->assertSame('CA', PhoneRegion::resolve());
  }

  /**
   * A stored phone that cannot be read never gains a normalized number.
   *
   * Telephone's own item stores whatever its parser returns, so "123" became
   * "+1123" on any later save and the contact left the review list, which
   * selects stored phones without an E.164 number.
   */
  public function testUnreadableStoredPhoneStaysUnnormalized(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $database = $this->container->get('database');
    foreach (['123', 'ask reception', '+1 555'] as $stored) {
      $contact = $storage->create(['name' => 'Kept', 'phone' => '+12025550143']);
      $this->assertInstanceOf(ContentEntityInterface::class, $contact);
      $contact->save();
      $this->assertInstanceOf(ContactTelephoneItem::class, $contact->get('phone')->first());
      // A transfer writes the value as received, outside entity validation.
      foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
        $database->update($table)->fields(['phone__value' => $stored, 'phone__e164' => NULL])->condition('id', $contact->id())->execute();
      }
      $storage->resetCache();
      $loaded = $storage->load($contact->id());
      $this->assertInstanceOf(ContentEntityInterface::class, $loaded);
      $loaded->set('name', 'Renamed');
      $this->assertCount(0, $loaded->validate()->getByField('phone'), $stored);
      $loaded->save();
      $row = $database->select('entity_test_rev', 'c')->fields('c', ['phone__value', 'phone__e164'])
        ->condition('id', $contact->id())->execute()->fetchAssoc();
      $this->assertSame(['phone__value' => $stored, 'phone__e164' => NULL], $row, $stored);
      // The review list selects exactly these rows.
      $listed = $database->select('entity_test_rev', 'c')->condition('c.id', $contact->id())
        ->isNotNull('c.phone__value')->isNull('c.phone__e164')->countQuery()->execute()->fetchField();
      $this->assertSame(1, (int) $listed, $stored);
    }
  }

  /**
   * With the input check off, unreadable input is stored without E.164.
   */
  public function testUnreadableInputWithoutValidationHasNoNormalizedNumber(): void {
    $this->config('agency_commercial.phone')->set('validate_changed_input', FALSE)->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $contact = $storage->create(['phone' => '123']);
    $this->assertInstanceOf(ContentEntityInterface::class, $contact);
    $this->assertCount(0, $contact->get('phone')->validate());
    $contact->save();
    $this->assertSame('123', $contact->get('phone')->value);
    $this->assertNull($contact->get('phone')->e164);
    $this->assertNull(PhoneNormalizer::e164('123', 'US'));
    $this->assertSame('+12025550143', PhoneNormalizer::e164('202-555-0143', 'US'));
  }

  /**
   * A region saved in configuration applies to the next save and check.
   *
   * Only the configuration is saved: no cache is cleared and no field
   * definition is rebuilt.
   */
  public function testRegionChangeAppliesToNextSave(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $before = $storage->create(['phone' => '020 7946 0958']);
    $this->assertInstanceOf(ContentEntityInterface::class, $before);
    $this->assertCount(1, $before->get('phone')->validate());

    $this->config('agency_commercial.phone')->set('default_region', 'GB')->save();
    $after = $storage->create(['phone' => '020 7946 0958']);
    $this->assertInstanceOf(ContentEntityInterface::class, $after);
    $this->assertCount(0, $after->get('phone')->validate());
    $after->save();
    $this->assertSame('+442079460958', $after->get('phone')->e164);

    $after->set('phone', 'not a number');
    $violations = $after->get('phone')->validate();
    $this->assertCount(1, $violations);
    $this->assertStringContainsString('+44 ', (string) $violations->get(0)->getMessage());
  }

  /**
   * Only regions with a telephone calling code are accepted or used.
   */
  public function testUnsupportedRegionIsRejected(): void {
    $typed = $this->container->get('config.typed');
    foreach (['' => 0, 'GB' => 0, 'AQ' => 1, 'ZZ' => 1, 'gb' => 1] as $region => $count) {
      $violations = $typed->createFromNameAndData('agency_commercial.phone', [
        'default_region' => (string) $region,
        'validate_changed_input' => TRUE,
      ])->validate();
      $this->assertCount($count, $violations, (string) $region);
    }
    $this->assertNotContains('AQ', PhoneNormalizer::regions());

    // Values stored before validation existed are skipped at runtime.
    $this->config('system.date')->set('country.default', 'AQ')->save();
    $this->config('agency_commercial.phone')->set('default_region', 'AQ')->save();
    $this->assertSame('US', PhoneRegion::resolve());
    $this->config('system.date')->set('country.default', 'CA')->save();
    $this->assertSame('CA', PhoneRegion::resolve());
    $phones = $this->container->get(PhoneNormalizer::SERVICE);
    $this->assertSame('+1 506-234-5678', $phones->example('AQ'));

    // The update clears the stored value so configuration validates.
    $this->container->get('module_handler')->loadInclude('agency_commercial', 'install');
    agency_commercial_update_11001();
    $this->assertSame('', $this->config('agency_commercial.phone')->get('default_region'));
  }

  /**
   * Current storage tolerates repeated upgrades without replacing definitions.
   */
  public function testContactUpgradeIsIdempotent(): void {
    $this->upgrade();
    $this->upgrade();
    $manager = $this->container->get('entity.definition_update_manager');
    $this->assertSame('telephone', $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $this->assertSame('address', $manager->getFieldStorageDefinition('address', 'entity_test_rev')->getType());
  }

  /**
   * Every revision and the current row keep exact phone bytes and identifiers.
   */
  #[DataProvider('legacyTypes')]
  public function testContactUpgradePreservesCurrentAndHistoricalValues(string $type): void {
    $this->legacyPhone($type);
    $database = $this->container->get('database');
    $uuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $database->insert('entity_test_rev')->fields([
      'id' => 17,
      'revision_id' => 23,
      'uuid' => $uuid,
      'type' => 'entity_test_rev',
      'langcode' => 'en',
      'phone' => ' +1 202 555 0101 ',
    ])->execute();
    $values = [20 => NULL, 21 => '', 22 => '+1 202 555 0100', 23 => ' +1 202 555 0101 '];
    foreach ($values as $revision => $phone) {
      $database->insert('entity_test_rev_revision')->fields([
        'id' => 17,
        'revision_id' => $revision,
        'langcode' => 'en',
        'phone' => $phone,
      ])->execute();
    }
    // Every driver converts: PostgreSQL in one transaction, others in place.
    $this->upgrade();
    $this->upgrade();
    $this->assertSame('telephone', $this->container->get('entity.definition_update_manager')->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $this->assertArrayNotHasKey('entity_test_rev', $this->container->get('entity.definition_update_manager')->getChangeList());
    $column = 'phone__value';
    $row = $database->select('entity_test_rev', 'c')
      ->fields('c', ['id', 'revision_id', 'uuid', $column, 'phone__e164'])
      ->execute()
      ->fetchAssoc();
    $this->assertSame(17, (int) $row['id']);
    $this->assertSame(23, (int) $row['revision_id']);
    $this->assertSame($uuid, $row['uuid']);
    $this->assertSame($values[23], $row[$column]);
    $this->assertNull($row['phone__e164']);
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $this->assertTrue($database->schema()->indexExists($table, 'entity_test_rev_field__phone__e164'), $table);
    }
    $this->assertSame($values, $database->select('entity_test_rev_revision', 'r')->fields('r', ['revision_id', $column])->condition('id', 17)->orderBy('revision_id')->execute()->fetchAllKeyed());
  }

  /**
   * A conversion outside the reviewed string-to-telephone pair is refused.
   */
  public function testContactUpgradeRefusesUnreviewedConversion(): void {
    $this->legacyPhone('integer');
    try {
      $this->upgrade();
      $this->fail('An unreviewed type conversion must be refused.');
    }
    catch (UpdateException) {
      $this->assertSame('integer', $this->container->get('entity.definition_update_manager')->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    }
  }

  /**
   * A failed install rolls back the old schema/data, then a retry can succeed.
   */
  #[DataProvider('legacyTypes')]
  public function testContactUpgradeRollsBackFailedReplacement(string $type): void {
    if ($this->container->get('database')->driver() !== 'pgsql') {
      $this->markTestSkipped('Transactional field replacement requires PostgreSQL.');
    }
    $this->legacyPhone($type);
    $database = $this->container->get('database');
    $database->insert('entity_test_rev')->fields([
      'id' => 17,
      'revision_id' => 23,
      'uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
      'type' => 'entity_test_rev',
      'langcode' => 'en',
      'phone' => '+1 202 555 0101',
    ])->execute();
    $database->insert('entity_test_rev_revision')->fields([
      'id' => 17,
      'revision_id' => 23,
      'langcode' => 'en',
      'phone' => '+1 202 555 0101',
    ])->execute();
    $manager = $this->container->get('entity.definition_update_manager');
    $deletedBefore = serialize($this->container->get('state')->get('field.storage.deleted', []));
    $failed = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $failed->method('getEntityType')->willReturnCallback($manager->getEntityType(...));
    $failed->method('getFieldStorageDefinition')->willReturnCallback($manager->getFieldStorageDefinition(...));
    $failed->method('uninstallFieldStorageDefinition')->willReturnCallback($manager->uninstallFieldStorageDefinition(...));
    $failed->method('updateFieldStorageDefinition')->willReturnCallback(static function ($field) use ($manager): void {
      $manager->updateFieldStorageDefinition($field);
      throw new \RuntimeException('synthetic installation failure');
    });
    $failed->method('installFieldStorageDefinition')->willThrowException(new \RuntimeException('synthetic installation failure'));
    $upgrade = new ContactFieldUpgrade($failed, $this->container->get('entity_type.manager'), $database, $this->container->get('entity.last_installed_schema.repository'), $this->container->get('state'));
    try {
      $upgrade->apply('entity_test_rev', 'agency_contact_fields_test', ContactFieldDefinitions::build());
      $this->fail('Replacement must fail when field installation fails.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('synthetic installation failure', $error->getMessage());
    }
    $this->assertSame($type, $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $this->assertSame($deletedBefore, serialize($this->container->get('state')->get('field.storage.deleted', [])));
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $this->assertSame('+1 202 555 0101', $database->select($table, 'c')->fields('c', ['phone'])->condition('id', 17)->execute()->fetchField());
    }
    $this->upgrade();
    $this->assertSame('telephone', $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $this->assertSame('+1 202 555 0101', $database->select('entity_test_rev', 'c')->fields('c', ['phone__value'])->condition('id', 17)->execute()->fetchField());
  }

  /**
   * Without transactional DDL, an interrupted conversion resumes on rerun.
   */
  #[DataProvider('legacyTypes')]
  public function testInterruptedConversionResumes(string $type): void {
    $database = $this->container->get('database');
    if ($database->driver() === 'pgsql') {
      $this->markTestSkipped('PostgreSQL converts in one transaction and never stops part way.');
    }
    $this->legacyPhone($type);
    $database->insert('entity_test_rev')->fields([
      'id' => 5,
      'revision_id' => 9,
      'uuid' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
      'type' => 'entity_test_rev',
      'langcode' => 'en',
      'phone' => '(202) 555-0143',
    ])->execute();
    foreach ([8 => 'front desk', 9 => '(202) 555-0143'] as $revision => $phone) {
      $database->insert('entity_test_rev_revision')->fields([
        'id' => 5,
        'revision_id' => $revision,
        'langcode' => 'en',
        'phone' => $phone,
      ])->execute();
    }
    // Simulate a run that stopped after renaming only the base table column.
    $database->schema()->changeField('entity_test_rev', 'phone', 'phone__value', [
      'type' => 'varchar',
      'length' => 256,
      'not null' => FALSE,
    ]);

    $this->upgrade();
    $this->upgrade();
    $manager = $this->container->get('entity.definition_update_manager');
    $this->assertSame('telephone', $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $this->assertArrayNotHasKey('entity_test_rev', $manager->getChangeList());
    $this->assertSame('(202) 555-0143', $database->select('entity_test_rev', 'c')->fields('c', ['phone__value'])->execute()->fetchField());
    $history = $database->select('entity_test_rev_revision', 'r')
      ->fields('r', ['revision_id', 'phone__value'])
      ->orderBy('revision_id')
      ->execute()
      ->fetchAllKeyed();
    $this->assertSame([8 => 'front desk', 9 => '(202) 555-0143'], $history);
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $this->assertFalse($database->schema()->fieldExists($table, 'phone'));
      $this->assertTrue($database->schema()->fieldExists($table, 'phone__e164'));
      $this->assertTrue($database->schema()->indexExists($table, 'entity_test_rev_field__phone__e164'));
    }
  }

  /**
   * Both legacy schemas use a single shared phone column.
   */
  public static function legacyTypes(): array {
    return [['string'], ['telephone']];
  }

  /**
   * Installs the old field definition without any source records.
   */
  private function legacyPhone(string $type = 'string'): void {
    $manager = $this->container->get('entity.definition_update_manager');
    $manager->uninstallFieldStorageDefinition($manager->getFieldStorageDefinition('phone', 'entity_test_rev'));
    $legacy = BaseFieldDefinition::create($type)->setName('phone')->setTargetEntityTypeId('entity_test_rev')->setLabel('Phone')->setRevisionable(TRUE);
    if ($type === 'telephone') {
      // Reproduce the installed Telephone 1.x schema under the new plugin.
      $schema = $legacy->getSchema();
      unset($schema['columns']['e164'], $schema['indexes']['e164']);
      (new \ReflectionProperty(BaseFieldDefinition::class, 'schema'))->setValue($legacy, $schema);
    }
    $manager->installFieldStorageDefinition('phone', 'entity_test_rev', 'agency_contact_fields_test', $legacy);
  }

  /**
   * Another connection's table lock prevents conversion before any mutation.
   */
  public function testContactUpgradeWaitsForIndependentWriter(): void {
    $database = $this->container->get('database');
    if ($database->driver() !== 'pgsql') {
      $this->markTestSkipped('The conversion writer fence requires PostgreSQL.');
    }
    $this->legacyPhone();
    Database::addConnectionInfo('contact_writer', 'default', $database->getConnectionOptions());
    $writer = Database::getConnection('default', 'contact_writer');
    $transaction = $writer->startTransaction();
    $writer->query('LOCK TABLE {entity_test_rev} IN ROW EXCLUSIVE MODE');
    $database->query("SET lock_timeout = '100ms'");
    try {
      $this->upgrade();
      $this->fail('The conversion must not pass an independent writer.');
    }
    catch (DatabaseExceptionWrapper) {
      $this->assertSame('string', $this->container->get('entity.definition_update_manager')->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    }
    finally {
      $database->query('RESET lock_timeout');
      $transaction->rollBack();
      Database::closeConnection('default', 'contact_writer');
      Database::removeConnection('contact_writer');
    }
    $this->upgrade();
    $this->assertSame('telephone', $this->container->get('entity.definition_update_manager')->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
  }

  /**
   * An outer rollback must never invalidate a reported successful conversion.
   */
  public function testContactUpgradeRefusesParentTransaction(): void {
    $database = $this->container->get('database');
    if ($database->driver() !== 'pgsql') {
      $this->markTestSkipped('Transactional field replacement requires PostgreSQL.');
    }
    $this->legacyPhone();
    $outer = $database->startTransaction();
    try {
      $this->upgrade();
      $this->fail('A conversion cannot return inside an uncommitted parent.');
    }
    catch (UpdateException $error) {
      $this->assertStringContainsString('active transaction', $error->getMessage());
    }
    finally {
      $outer->rollBack();
    }
    $manager = $this->container->get('entity.definition_update_manager');
    $this->assertSame('string', $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $this->upgrade();
    $this->assertSame('telephone', $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
  }

  /**
   * A rejected COMMIT restores caches, failed callbacks and connection use.
   */
  public function testContactUpgradeDeferredCommitFailure(): void {
    $database = $this->container->get('database');
    if ($database->driver() !== 'pgsql') {
      $this->markTestSkipped('The COMMIT-fault path requires PostgreSQL.');
    }
    $this->legacyPhone();
    $database->schema()->createTable('upgrade_parent', [
      'fields' => ['id' => ['type' => 'int', 'not null' => TRUE]],
      'primary key' => ['id'],
    ]);
    $database->schema()->createTable('upgrade_child', [
      'fields' => ['parent_id' => ['type' => 'int', 'not null' => TRUE]],
    ]);
    $database->query('ALTER TABLE {upgrade_child} ADD CONSTRAINT upgrade_deferred_fk FOREIGN KEY (parent_id) REFERENCES {upgrade_parent}(id) DEFERRABLE INITIALLY DEFERRED');
    $callbacks = new \ArrayObject();
    $manager = $this->container->get('entity.definition_update_manager');
    $fault = $this->createMock(EntityDefinitionUpdateManagerInterface::class);
    $fault->method('getEntityType')->willReturnCallback($manager->getEntityType(...));
    $fault->method('getFieldStorageDefinition')->willReturnCallback($manager->getFieldStorageDefinition(...));
    $fault->method('uninstallFieldStorageDefinition')->willReturnCallback($manager->uninstallFieldStorageDefinition(...));
    $fault->method('installFieldStorageDefinition')->willReturnCallback(function (...$arguments) use ($manager, $database, $callbacks): void {
      $manager->installFieldStorageDefinition(...$arguments);
      $database->transactionManager()->addPostTransactionCallback(static function (bool $success) use ($callbacks): void {
        $callbacks->append($success);
      });
      $database->insert('upgrade_child')->fields(['parent_id' => 1])->execute();
    });
    $upgrade = new ContactFieldUpgrade($fault, $this->container->get('entity_type.manager'), $database, $this->container->get('entity.last_installed_schema.repository'), $this->container->get('state'));
    try {
      $upgrade->apply('entity_test_rev', 'agency_contact_fields_test', ContactFieldDefinitions::build());
      $this->fail('Deferred metadata failure must reject the conversion.');
    }
    catch (\Throwable $error) {
      $this->assertStringContainsString('upgrade_deferred_fk', $error->getMessage());
    }
    $this->assertFalse($database->inTransaction());
    $this->assertSame([FALSE], $callbacks->getArrayCopy());
    $this->assertSame('string', $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $database->insert('upgrade_parent')->fields(['id' => 1])->execute();
    $upgrade->apply('entity_test_rev', 'agency_contact_fields_test', ContactFieldDefinitions::build());
    $this->assertSame('telephone', $manager->getFieldStorageDefinition('phone', 'entity_test_rev')->getType());
    $this->assertSame([FALSE, TRUE], $callbacks->getArrayCopy());
    $database->query('ALTER TABLE {upgrade_child} DROP CONSTRAINT upgrade_deferred_fk');
  }

  /**
   * Runs the same adapter used by a host update hook.
   */
  private function upgrade(): void {
    $upgrade = new ContactFieldUpgrade(
      $this->container->get('entity.definition_update_manager'),
      $this->container->get('entity_type.manager'),
      $this->container->get('database'),
      $this->container->get('entity.last_installed_schema.repository'),
      $this->container->get('state'),
    );
    $upgrade->apply('entity_test_rev', 'agency_contact_fields_test', ContactFieldDefinitions::build());
  }

}
