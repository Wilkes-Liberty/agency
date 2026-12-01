<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\OpportunityRequests;
use Drupal\Core\Database\Database;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Durable intake receipts with actual entity writes and required SQL evidence.
 *
 * Failure cases: changed replay, lost authority, inaccessible contact, evidence
 * failure after save, invalid server-owned fields and a competing first writer.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialOpportunityRequestsTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * Actual transaction completion notifications from the database manager.
   */
  private \ArrayObject $completion;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'entity_test', 'agency', 'agency_commercial'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->completion = new \ArrayObject();
    if ($this->container->get('database')->driver() !== 'pgsql') {
      $this->markTestSkipped('The existing intake writer contract uses PostgreSQL advisory locks.');
    }
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
    $this->installConfig(['system', 'user']);
    $schema = $this->container->get('database')->schema();
    $schema->createTable('intake_receipt', [
      'fields' => [
        'request_key' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'input_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'opportunity_id' => ['type' => 'int', 'not null' => TRUE],
        'created' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['request_key'],
    ]);
    $schema->createTable('intake_evidence', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'record_id' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['id'],
    ]);
    $this->createUser([], 'root', TRUE);
    $operator = $this->createUser(['administer site configuration']);
    $this->setCurrentUser($operator);
  }

  /**
   * A repeat resolves the original receipt even after the record is edited.
   */
  public function testOpportunityReceiptReplaysOriginalRecord(): void {
    $requests = $this->requests();
    $first = $requests->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
    $first->set('name', 'Later operator edit')->save();
    $again = $requests->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
    $this->assertSame($first->id(), $again->id());
    $this->assertSame('Later operator edit', $again->label());
    $this->assertSame(1, $this->rowCount('intake_receipt'));
    $this->assertSame(1, $this->rowCount('intake_evidence'));
    try {
      $requests->persist(array_replace($this->values(), ['title' => 'Changed input']), $this->key(), FALSE, 'synthetic-intake-request');
      $this->fail('Changed input cannot reuse the receipt.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame(1, $this->rowCount('intake_receipt'));
    }
  }

  /**
   * Replay rechecks current authorization rather than trusting its old receipt.
   */
  public function testOpportunityReplayRechecksCurrentPermission(): void {
    $requests = $this->requests();
    $requests->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
    foreach ($this->container->get('current_user')->getRoles(TRUE) as $roleId) {
      Role::load($roleId)->revokePermission('administer site configuration')->save();
    }
    $this->expectException(AccessDeniedHttpException::class);
    $requests->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
  }

  /**
   * A refused contact and client-supplied linkage cannot create any row.
   */
  public function testOpportunityIntakeRejectsContactAndOwnedFields(): void {
    foreach ([['contact' => 999], ['external_key' => 'FORGED-1']] as $extra) {
      try {
        $this->requests()->persist($extra + $this->values(), $this->key(), TRUE, 'synthetic-intake-request');
        $this->fail('Untrusted intake input must refuse.');
      }
      catch (AccessDeniedHttpException | \InvalidArgumentException) {
        $this->assertSame(0, $this->rowCount('intake_receipt'));
        $this->assertSame(0, $this->rowCount('entity_test'));
      }
    }
  }

  /**
   * Failed evidence rolls back the entity and receipt; the same key can retry.
   */
  public function testOpportunityIntakeEvidenceFailureRollsBack(): void {
    $database = $this->container->get('database');
    $database->query('ALTER TABLE {intake_evidence} ADD CONSTRAINT reject_intake CHECK (record_id < 0)');
    try {
      $this->requests()->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
      $this->fail('Required evidence must abort intake.');
    }
    catch (IntegrityConstraintViolationException) {
      $this->assertSame(0, $this->rowCount('intake_receipt'));
      $this->assertSame(0, $this->rowCount('entity_test'));
    }
    $database->query('ALTER TABLE {intake_evidence} DROP CONSTRAINT reject_intake');
    $record = $this->requests()->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
    $this->assertNotNull($record->id());
    $this->assertSame(1, $this->rowCount('intake_receipt'));
    $this->assertSame(1, $this->rowCount('intake_evidence'));
  }

  /**
   * First arrivals serialize before creating an entity or receipt.
   */
  public function testOpportunityIntakeIndependentWriterLock(): void {
    $database = $this->container->get('database');
    Database::addConnectionInfo('intake_writer', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'intake_writer');
    $arguments = [':key' => 'synthetic.intake:' . $this->key()];
    $other->query('SELECT pg_advisory_lock(hashtextextended(:key, 0))', $arguments);
    $database->query("SET lock_timeout = '100ms'");
    try {
      $this->requests()->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
      $this->fail('A competing first arrival must block intake.');
    }
    catch (DatabaseExceptionWrapper) {
      $this->assertSame(0, $this->rowCount('intake_receipt'));
      $this->assertSame(0, $this->rowCount('entity_test'));
    }
    finally {
      $database->query('RESET lock_timeout');
      $other->query('SELECT pg_advisory_unlock(hashtextextended(:key, 0))', $arguments);
      Database::closeConnection('default', 'intake_writer');
      Database::removeConnection('intake_writer');
    }
  }

  /**
   * Deferred COMMIT failure refuses success and leaves the connection reusable.
   */
  public function testOpportunityIntakeCommitFailureRecovers(): void {
    $database = $this->container->get('database');
    $database->query('CREATE TABLE {intake_parent} (id integer PRIMARY KEY)');
    $database->query('ALTER TABLE {intake_evidence} ADD CONSTRAINT deferred_intake FOREIGN KEY (record_id) REFERENCES {intake_parent} (id) DEFERRABLE INITIALLY DEFERRED');
    try {
      $this->requests()->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
      $this->fail('A failed COMMIT must not expose an opportunity.');
    }
    catch (\PDOException | IntegrityConstraintViolationException $error) {
      $this->assertStringContainsString('deferred_intake', $error->getMessage());
      $this->assertFalse($database->inTransaction());
      $this->assertSame(0, $this->rowCount('entity_test'));
      $this->assertSame(0, $this->rowCount('intake_receipt'));
      $this->assertSame([FALSE], $this->completion->getArrayCopy());
    }
    finally {
      $database->query('ALTER TABLE {intake_evidence} DROP CONSTRAINT deferred_intake');
    }
    $record = $this->requests()->persist($this->values(), $this->key(), FALSE, 'synthetic-intake-request');
    $this->assertNotNull($record->id());
    $this->assertSame(1, $this->rowCount('intake_receipt'));
    $this->assertSame([FALSE, TRUE], $this->completion->getArrayCopy());
  }

  /**
   * Uses real Entity API storage and evidence instead of acknowledgement facts.
   */
  private function requests(): OpportunityRequests {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test');
    return new OpportunityRequests(
      $this->container->get('database'),
      $this->container->get('datetime.time'),
      'intake_receipt',
      'synthetic.intake:',
      'external_key',
      static fn(int $id) => $storage->loadUnchanged($id),
      fn() => $this->container->get('current_user')->hasPermission('administer site configuration'),
      static fn(int $id) => $storage->loadUnchanged($id) !== NULL,
      function (array $values) use ($storage) {
        $this->container->get('database')->transactionManager()->addPostTransactionCallback(function (bool $success): void {
          $this->completion[] = $success;
        });
        $record = $storage->create(['name' => $values['title']]);
        $record->save();
        $this->container->get('database')->insert('intake_evidence')->fields(['record_id' => $record->id()])->execute();
        return $record;
      },
      static fn() => $storage->resetCache(),
    );
  }

  /**
   * Returns the bounded synthetic command.
   */
  private function values(): array {
    return ['title' => 'Synthetic inquiry', 'owner' => 2, 'source' => 'inbound'];
  }

  /**
   * Returns the original stable request fingerprint.
   */
  private function key(): string {
    return hash('sha256', 'synthetic-intake-request');
  }

  /**
   * Counts committed fixture rows on the real database connection.
   */
  private function rowCount(string $table): int {
    return (int) $this->container->get('database')->select($table, 'r')->countQuery()->execute()->fetchField();
  }

}
