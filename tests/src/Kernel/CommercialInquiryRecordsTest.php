<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\InquiryDraftRecords;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies draft invariants and attribution through real revisioned storage.
 *
 * Failure modes: arbitrary identities, missing references, ineligible owner,
 * unmatched receipts, stale cache, changed inbound state, missing transaction,
 * evidence failure and competing writers. No mapped service grants authority.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialInquiryRecordsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_inquiry_records_test',
  ];

  /**
   * Synthetic current owner and source ports.
   */
  private int $owner;
  /**
   * Current owner eligibility.
   */
  private bool $eligible = TRUE;
  /**
   * Required evidence outage.
   */
  private bool $evidenceFails = FALSE;
  /**
   * Stored source attribution.
   *
   * @var array<string, int>
   */
  private array $touch = ['received_at' => 100, 'submission_id' => 1];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'entity_test', 'entity_test_rev', 'entity_test_mulrev'] as $type) {
      $this->installEntitySchema($type);
    }
    $user = User::create(['name' => 'Synthetic owner', 'status' => 1]);
    $user->save();
    $this->owner = (int) $user->id();
    $db = $this->container->get('database');
    $db->schema()->createTable('inquiry_record_claims', [
      'fields' => [
        'source_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'contact_id' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['source_uuid'],
    ]);
    $db->schema()->createTable('inquiry_record_evidence', [
      'fields' => [
        'record_id' => ['type' => 'int'],
        'operation' => ['type' => 'varchar', 'length' => 32],
      ],
    ]);
  }

  /**
   * Draft writes require current ownership and cannot assign reviewed fields.
   */
  public function testInquiryRecordDraftBounds(): void {
    foreach ([
      ['entity_test_rev', 'client_user', $this->owner],
      ['entity_test_mulrev', 'won_client', $this->owner],
      ['entity_test', 'external_reference', 'confirmed'],
    ] as [$type, $field, $value]) {
      $record = $this->record($type)->set($field, $value);
      $this->refused(fn() => $this->writer()->persist($record, $this->owner), 'confirmed linkage');
    }
    $record = $this->record('entity_test_mulrev')->set('stage', 'qualified');
    $this->refused(fn() => $this->writer()->persist($record, $this->owner), 'inbound drafts');
    $this->eligible = FALSE;
    $this->refused(fn() => $this->writer()->persist($this->record('entity_test_rev'), $this->owner), 'owner is unavailable');
    $this->assertSame(0, $this->rows('inquiry_record_evidence'));
    $this->eligible = TRUE;
    $valid = $this->record('entity_test_mulrev');
    $this->atomic(fn() => $this->writer()->persist($valid, $this->owner));
    $this->assertNotNull($valid->id());
    $this->refused(fn() => $this->writer()->persist($valid, $this->owner), 'new mapped draft');
    $this->assertSame(1, $this->rows('inquiry_record_evidence'));
  }

  /**
   * Missing references and calls outside the intake transaction fail closed.
   */
  public function testInquiryRecordReferenceAndTransaction(): void {
    $record = $this->record('entity_test_rev')->set('owner', 999);
    $this->refused(fn() => $this->writer()->persist($record, $this->owner), 'reference is unavailable');
    try {
      $this->writer()->persist($this->record('entity_test_rev'), $this->owner);
      $this->fail('A draft must join its caller transaction.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('caller transaction', $error->getMessage());
    }
    $this->assertSame(0, $this->rows('inquiry_record_evidence'));
  }

  /**
   * Attribution requires a matching claim and preserves original first touch.
   */
  public function testInquiryRecordClaimAndAttribution(): void {
    $contact = $this->record('entity_test_rev');
    $contact->save();
    $this->refused(fn() => $this->writer()->attributeContact((int) $contact->id(), 'synthetic-source'), 'receipt-matched');
    $this->claim($contact);
    $first = $this->atomic(fn() => $this->writer()->attributeContact((int) $contact->id(), 'synthetic-source'));
    $original = $first->get('first_touch')->value;
    $this->atomic(fn() => $this->writer()->attributeContact((int) $contact->id(), 'synthetic-source'));
    $this->assertSame(1, $this->rows('inquiry_record_evidence'));
    $this->touch = ['received_at' => 200, 'submission_id' => 2];
    $updated = $this->atomic(fn() => $this->writer()->attributeContact((int) $contact->id(), 'synthetic-source'));
    $this->assertSame($original, $updated->get('first_touch')->value);
    $this->assertSame($this->touch, json_decode($updated->get('last_touch')->value, TRUE));
    $this->assertSame(2, $this->rows('inquiry_record_evidence'));
  }

  /**
   * An older incoming touch cannot restore a cached earlier last touch.
   */
  public function testInquiryRecordCurrentAttributionCache(): void {
    $contact = $this->record('entity_test_rev');
    $contact->save();
    $this->claim($contact);
    $this->atomic(fn() => $this->writer()->attributeContact((int) $contact->id(), 'synthetic-source'));
    $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->load($contact->id());
    $later = json_encode(['received_at' => 300, 'submission_id' => 3], JSON_THROW_ON_ERROR);
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $this->container->get('database')->update($table)->fields(['last_touch' => $later])->condition('id', $contact->id())->execute();
    }
    $this->touch = ['received_at' => 200, 'submission_id' => 2];
    $current = $this->atomic(fn() => $this->writer()->attributeContact((int) $contact->id(), 'synthetic-source'));
    $this->assertSame($later, $current->get('last_touch')->value);
    $this->assertSame(1, $this->rows('inquiry_record_evidence'));
  }

  /**
   * Inbound flags cannot use a cached stage after another writer qualifies it.
   */
  public function testInquiryRecordCurrentInbound(): void {
    $record = $this->record('entity_test_mulrev');
    $record->save();
    $this->atomic(fn() => $this->writer()->flagInbound((int) $record->id()));
    $this->container->get('entity_type.manager')->getStorage('entity_test_mulrev')->load($record->id());
    $definition = $record->getEntityType();
    foreach ([$definition->getDataTable(), $definition->getRevisionDataTable()] as $table) {
      $this->container->get('database')->update($table)->fields(['stage' => 'qualified'])->condition('id', $record->id())->execute();
    }
    $this->refused(fn() => $this->writer()->flagInbound((int) $record->id()), 'inbound changed');
    $this->assertSame(1, $this->rows('inquiry_record_evidence'));
  }

  /**
   * Required evidence failure rolls back the entity and permits a clean retry.
   */
  public function testInquiryRecordEvidenceRollback(): void {
    $this->evidenceFails = TRUE;
    try {
      $this->atomic(fn() => $this->writer()->persist($this->record('entity_test_rev'), $this->owner));
      $this->fail('Missing evidence must prevent a draft.');
    }
    catch (\RuntimeException $error) {
      $this->assertSame('Required evidence unavailable.', $error->getMessage());
    }
    $this->assertSame(0, $this->rows('entity_test_rev'));
    $this->assertSame(0, $this->rows('inquiry_record_evidence'));
    $this->evidenceFails = FALSE;
    $this->atomic(fn() => $this->writer()->persist($this->record('entity_test_rev'), $this->owner));
    $this->assertSame(1, $this->rows('entity_test_rev'));
    $this->assertSame(1, $this->rows('inquiry_record_evidence'));
  }

  /**
   * Row exclusion lasts until the enclosing intake transaction completes.
   */
  public function testInquiryRecordIndependentWriter(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('The lock-timeout assertion uses PostgreSQL.');
    }
    $record = $this->record('entity_test_mulrev');
    $record->save();
    $options = $db->getConnectionOptions();
    Database::addConnectionInfo('inquiry_competitor', 'default', $options);
    $other = Database::getConnection('default', 'inquiry_competitor');
    $other->query("SET lock_timeout = '100ms'");
    $transaction = $db->startTransaction();
    try {
      $this->writer()->flagInbound((int) $record->id());
      try {
        $other->query('SELECT id FROM {entity_test_mulrev} WHERE id = :id FOR UPDATE', [':id' => $record->id()]);
        $this->fail('A competing writer must not acquire the draft lock.');
      }
      catch (\Exception $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      IntakeTransaction::commit($transaction);
    }
    finally {
      Database::closeConnection('default', 'inquiry_competitor');
      Database::removeConnection('inquiry_competitor');
    }
    $this->assertSame(1, $this->rows('inquiry_record_evidence'));
  }

  /**
   * Explicit production writer with synthetic policy and required SQL evidence.
   */
  private function writer(): InquiryDraftRecords {
    return new InquiryDraftRecords($this->container->get('database'), $this->container->get('entity_type.manager'), [
      'contact' => 'entity_test_rev',
      'opportunity' => 'entity_test_mulrev',
      'activity' => 'entity_test',
    ], 'inquiry_record_claims', [
      'contact' => ['client_user', 'merged_into', 'merge_token'],
      'opportunity' => ['won_client', 'sow_document', 'sow_revision'],
      'activity' => ['external_reference'],
    ], fn() => ['touch' => $this->touch], fn(int $owner): bool => $this->eligible && $owner === $this->owner,
      function (ContentEntityInterface $record, int $owner, string $operation): void {
        if (!$record->isNew() && $record->getEntityType()->isRevisionable()) {
          $record->setNewRevision(TRUE);
        }
        $record->save();
        $this->container->get('database')->insert('inquiry_record_evidence')->fields([
          'record_id' => $record->id(),
          'operation' => $operation,
        ])->execute();
        if ($this->evidenceFails) {
          throw new \RuntimeException('Required evidence unavailable.');
        }
      }, 'Review inbound draft',
    );
  }

  /**
   * Creates an unsaved mapped entity with a current owner reference.
   */
  private function record(string $type): ContentEntityInterface {
    $record = $this->container->get('entity_type.manager')->getStorage($type)->create([
      'name' => 'Synthetic draft',
      'owner' => $this->owner,
      'stage' => 'inbound',
    ]);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Synthetic mapped record is unavailable.');
    }
    return $record;
  }

  /**
   * Runs the actual caller transaction and its documented rollback cleanup.
   */
  private function atomic(\Closure $work): mixed {
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    try {
      $result = $work();
      IntakeTransaction::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($db, $transaction);
      foreach (['entity_test', 'entity_test_rev', 'entity_test_mulrev'] as $type) {
        $this->container->get('entity_type.manager')->getStorage($type)->resetCache();
      }
      throw $error;
    }
  }

  /**
   * Requires an actual denied write inside the transaction.
   */
  private function refused(\Closure $work, string $message): void {
    try {
      $this->atomic($work);
      $this->fail('A forbidden intake write was accepted.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString($message, $error->getMessage());
    }
  }

  /**
   * Supplies an exact stored receipt claim.
   */
  private function claim(ContentEntityInterface $record): void {
    $this->container->get('database')->insert('inquiry_record_claims')->fields([
      'source_uuid' => 'synthetic-source',
      'contact_id' => $record->id(),
    ])->execute();
  }

  /**
   * Counts committed fixture rows.
   */
  private function rows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

}
