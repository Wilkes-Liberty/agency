<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_workforce\SignedDocument\DocumentState;
use Drupal\agency_workforce\SignedDocument\MappingCustody;
use Drupal\agency_workforce\SignedDocument\StateMachine;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Failure-first proofs for Agency-owned signed-document mapping constraints.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class SignedDocumentMappingCustodyTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_workforce',
  ];

  private const ENVELOPE_A = '11111111-1111-1111-1111-111111111111';

  private const ENVELOPE_B = '22222222-2222-2222-2222-222222222222';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('agency_workforce', [
      'agency_workforce_mutex',
      'agency_workforce_receipt',
      'agency_workforce_outbox',
      'agency_workforce_invitation',
      'agency_signed_document_mapping',
      'agency_personnel_grant_enrollment',
      'agency_personnel_grant',
      'agency_personnel_grant_terminal',
      'agency_personnel_grant_disposition',
    ]);
  }

  /**
   * A second row with the same envelope reference is rejected by SQL.
   */
  public function testEnvelopeRefIsUnique(): void {
    $custody = $this->custody();
    $custody->insertPending($this->pending(self::ENVELOPE_A, 7));
    try {
      $custody->insertPending($this->pending(self::ENVELOPE_A, 8, 'contractor_nda'));
      $this->fail('Duplicate envelope must collide.');
    }
    catch (\UnexpectedValueException $error) {
      $this->assertSame('signed_document_mapping_collision', $error->getMessage());
    }
  }

  /**
   * A second open mapping for the same user and kind is rejected.
   */
  public function testOneOpenMappingPerUserAndKind(): void {
    $custody = $this->custody();
    $custody->insertPending($this->pending(self::ENVELOPE_A, 7));
    try {
      $custody->insertPending($this->pending(self::ENVELOPE_B, 7));
      $this->fail('Duplicate open slot must collide.');
    }
    catch (\UnexpectedValueException $error) {
      $this->assertSame('signed_document_mapping_collision', $error->getMessage());
    }
  }

  /**
   * After a terminal state the (user, kind) slot can be reused.
   */
  public function testTerminalMappingFreesTheOpenSlot(): void {
    $custody = $this->custody();
    $first = $custody->insertPending($this->pending(self::ENVELOPE_A, 7));
    $database = $this->container->get('database');
    $transaction = $database->startTransaction('signed_mapping_release');
    try {
      $custody->releaseOpenSlot($first);
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($database, $transaction);
      throw $error;
    }
    $row = $custody->load($first);
    $this->assertSame(DocumentState::ATTACHED, $row['state']);
    $this->assertNull($row['open_slot']);
    $second = $custody->insertPending($this->pending(self::ENVELOPE_B, 7));
    $this->assertSame(DocumentState::PENDING, $custody->load($second)['state']);
    $this->assertSame('7:employee_nda', $custody->load($second)['open_slot']);
  }

  /**
   * Duplicate idempotency keys refuse even across users and kinds.
   */
  public function testIdempotencyKeyIsUnique(): void {
    $custody = $this->custody();
    $custody->insertPending($this->pending(self::ENVELOPE_A, 7) + ['idempotency_key' => 'retry-one']);
    try {
      $custody->insertPending($this->pending(self::ENVELOPE_B, 8, 'contractor_nda') + [
        'idempotency_key' => 'retry-one',
      ]);
      $this->fail('Duplicate idempotency key must collide.');
    }
    catch (\UnexpectedValueException $error) {
      $this->assertSame('signed_document_mapping_collision', $error->getMessage());
    }
  }

  /**
   * Schema unique keys exist on a real engine.
   */
  public function testSchemaDeclaresUniqueKeys(): void {
    $connection = $this->container->get('database');
    $this->assertTrue($connection->schema()->tableExists(MappingCustody::TABLE));
    $this->assertNotSame('sqlite', $connection->driver());
    $table = '%' . $connection->escapeLike(MappingCustody::TABLE);
    $columns = $connection->query(
      'SELECT kcu.column_name
         FROM information_schema.table_constraints tc
         JOIN information_schema.key_column_usage kcu
           ON tc.constraint_name = kcu.constraint_name
          AND tc.table_schema = kcu.table_schema
          AND tc.table_name = kcu.table_name
        WHERE tc.constraint_type = :type
          AND tc.table_name LIKE :table',
      [
        ':type' => 'UNIQUE',
        ':table' => $table,
      ],
    )->fetchCol();
    $this->assertContains('envelope_ref', $columns);
    $this->assertContains('open_slot', $columns);
    $this->assertContains('idempotency_key', $columns);
    $this->assertContains('uuid', $columns);
  }

  /**
   * StateMachine compare-and-set works against Agency mapping custody.
   */
  public function testStateMachineUsesAgencyMappingTable(): void {
    $id = $this->custody()->insertPending($this->pending(self::ENVELOPE_A, 7));
    $machine = new StateMachine($this->container->get('database'), MappingCustody::TABLE);
    $this->assertTrue($machine->transition($id, DocumentState::PENDING, DocumentState::NOTIFIED, [
      'idempotency_key' => 'agency-mapping-retry',
    ]));
    $this->assertSame(DocumentState::NOTIFIED, $this->custody()->load($id)['state']);
    $this->assertFalse($machine->transition($id, DocumentState::PENDING, DocumentState::FAILED));
  }

  /**
   * Release refuses outside a transaction; malformed rows refuse before SQL.
   */
  public function testReleaseAndIdentityFailures(): void {
    $custody = $this->custody();
    $id = $custody->insertPending($this->pending(self::ENVELOPE_A, 7));
    try {
      $custody->releaseOpenSlot($id);
      $this->fail('Release without a transaction must refuse.');
    }
    catch (\UnexpectedValueException $error) {
      $this->assertSame('signed_document_transaction_boundary', $error->getMessage());
    }
    try {
      $custody->insertPending($this->pending('not-a-guid', 7));
      $this->fail('Malformed envelope must refuse.');
    }
    catch (\UnexpectedValueException $error) {
      $this->assertSame('signed_document_mapping_identity', $error->getMessage());
    }
  }

  /**
   * Populated mapping custody blocks routine uninstall.
   */
  public function testPopulatedMappingBlocksUninstall(): void {
    $this->custody()->insertPending($this->pending(self::ENVELOPE_A, 7));
    $reasons = $this->container->get('agency.recovery_uninstall_validator')
      ->validate('agency_workforce');
    $this->assertNotEmpty($reasons);
    $this->assertStringContainsString('recovery', implode(' ', $reasons));
  }

  /**
   * Builds portable mapping custody against the installed Agency table.
   */
  private function custody(): MappingCustody {
    return new MappingCustody($this->container->get('database'));
  }

  /**
   * Synthetic pending mapping values.
   *
   * @return array{envelope_ref: string, uid: int, document_kind: string, expires_at: int}
   *   Required insert fields.
   */
  private function pending(string $envelope, int $uid, string $kind = 'employee_nda'): array {
    return [
      'envelope_ref' => $envelope,
      'uid' => $uid,
      'document_kind' => $kind,
      'expires_at' => 1_900_000_000,
    ];
  }

}
