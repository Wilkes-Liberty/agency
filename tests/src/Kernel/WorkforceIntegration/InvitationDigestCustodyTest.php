<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\WorkforceIntegration;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_workforce\Exception\InvitationRefusal;
use Drupal\agency_workforce\InvitationDigestCopy;
use Drupal\agency_workforce\InvitationDigestCustody;
use Drupal\agency_workforce\InvitationRecord;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Failure-first proofs for Agency-owned invitation digest custody.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class InvitationDigestCustodyTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_workforce',
  ];

  private const COLLECTION = 'synthetic.staff.invitation';

  private const DIGEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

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
   * Inserts refuse outside a root transaction.
   */
  public function testInsertOutsideTransactionRefuses(): void {
    $store = $this->store();
    try {
      $store->insertDigest($this->record());
      $this->fail('Insert without a transaction must refuse.');
    }
    catch (InvitationRefusal $error) {
      $this->assertSame('transaction_boundary', $error->reason);
    }
    $this->assertNull($store->lookupDigest(self::DIGEST));
  }

  /**
   * Locked lookups refuse without the caller transaction.
   */
  public function testLockedLookupRequiresTransaction(): void {
    try {
      $this->store()->lookupDigest(self::DIGEST, TRUE);
      $this->fail('A locked lookup without a transaction must refuse.');
    }
    catch (InvitationRefusal $error) {
      $this->assertSame('transaction_boundary', $error->reason);
    }
  }

  /**
   * Missing digests stay null; malformed digests never become keys.
   */
  public function testMissingAndMalformedDigestsRefuseLookup(): void {
    $this->assertNull($this->store()->lookupDigest(self::DIGEST));
    try {
      // Hex of a 64-char digest is 128 chars and must fail the exact-key check.
      $this->store()->lookupDigest(bin2hex(self::DIGEST));
      $this->fail('A hex-encoded digest must not be accepted as a storage key.');
    }
    catch (InvitationRefusal $error) {
      $this->assertSame('invalid_invitation', $error->reason);
    }
  }

  /**
   * Insert preserves digest, absolute expiry and payload without rehashing.
   */
  public function testInsertPreservesDigestExpiryAndPayload(): void {
    $store = $this->store();
    $record = $this->record(expires: 1_900_000_000, language: 'es');
    $this->inTransaction(function () use ($store, $record): void {
      $store->insertDigest($record);
    });
    $loaded = $store->lookupDigest(self::DIGEST);
    $this->assertNotNull($loaded);
    $this->assertSame(self::COLLECTION, $loaded->collection);
    $this->assertSame(self::DIGEST, $loaded->digest);
    $this->assertSame('worker@example.test', $loaded->contact);
    $this->assertSame('employee', $loaded->classification);
    $this->assertSame('es', $loaded->language);
    $this->assertSame(1_900_000_000, $loaded->expires);
    $row = $this->container->get('database')->select(InvitationDigestCustody::TABLE, 'i')
      ->fields('i')
      ->condition('digest', self::DIGEST)
      ->execute()
      ->fetchAssoc();
    $this->assertSame(self::DIGEST, $row['digest']);
    $this->assertSame(1_900_000_000, (int) $row['expire']);
  }

  /**
   * A second insert for the same identity fails closed.
   */
  public function testInsertCollisionRefuses(): void {
    $store = $this->store();
    $this->inTransaction(function () use ($store): void {
      $store->insertDigest($this->record());
    });
    try {
      $this->inTransaction(function () use ($store): void {
        $store->insertDigest($this->record(classification: 'contractor'));
      });
      $this->fail('A colliding digest must refuse.');
    }
    catch (InvitationRefusal $error) {
      $this->assertSame('collision', $error->reason);
    }
    $this->assertSame('employee', $store->lookupDigest(self::DIGEST)?->classification);
  }

  /**
   * Consume requires the exact version and removes only that row.
   */
  public function testConsumeRequiresExactVersionAndRemovesOnce(): void {
    $store = $this->store();
    $this->inTransaction(function () use ($store): void {
      $store->insertDigest($this->record());
    });
    $loaded = $store->lookupDigest(self::DIGEST);
    $this->assertNotNull($loaded);
    $stale = new InvitationRecord(
      $loaded->collection,
      $loaded->digest,
      $loaded->contact,
      $loaded->classification,
      $loaded->language,
      $loaded->expires,
      'stale-version',
    );
    $this->inTransaction(function () use ($store, $stale, $loaded): void {
      $this->assertSame(0, $store->consume($stale));
      $this->assertSame(1, $store->consume($loaded));
      $this->assertSame(0, $store->consume($loaded));
    });
    $this->assertNull($store->lookupDigest(self::DIGEST));
  }

  /**
   * Legacy copy preserves bytes and expiry; collisions and bad digests refuse.
   */
  public function testLegacyCopyPreservesBytesAndRefusesCollision(): void {
    $copy = new InvitationDigestCopy($this->container->get('database'));
    $value = serialize([
      'email' => 'legacy@example.test',
      'type' => 'contractor',
      'langcode' => 'en',
    ]);
    $legacy = [
      'collection' => self::COLLECTION,
      'digest' => self::DIGEST,
      'value' => $value,
      'expire' => 1_800_000_100,
    ];
    $this->inTransaction(function () use ($copy, $legacy): void {
      $copy->copyLegacyRow($legacy);
    });
    $copy->reconcile($legacy);
    $store = $this->store();
    $loaded = $store->lookupDigest(self::DIGEST);
    $this->assertInstanceOf(InvitationRecord::class, $loaded);
    $this->assertSame('legacy@example.test', $loaded->contact);
    $this->assertSame(1_800_000_100, $loaded->expires);
    try {
      $this->inTransaction(function () use ($copy, $legacy): void {
        $copy->copyLegacyRow($legacy);
      });
      $this->fail('A second copy of the same digest must collide.');
    }
    catch (InvitationRefusal $error) {
      $this->assertSame('collision', $error->reason);
    }
    try {
      $this->inTransaction(function () use ($copy, $legacy): void {
        $copy->copyLegacyRow([
          'collection' => $legacy['collection'],
          // Hex of a digest is 128 chars and must fail the exact-key check.
          'digest' => bin2hex($legacy['digest']),
          'value' => $legacy['value'],
          'expire' => $legacy['expire'],
        ]);
      });
      $this->fail('A hex-encoded digest must refuse copy.');
    }
    catch (InvitationRefusal $error) {
      $this->assertSame('invalid_invitation', $error->reason);
    }
    try {
      // array_merge overlays expire; array + would keep the left-hand value.
      $copy->reconcile(array_merge($legacy, ['expire' => 1]));
      $this->fail('Changed expiry must fail reconciliation.');
    }
    catch (InvitationRefusal $error) {
      $this->assertSame('storage_conflict', $error->reason);
    }
  }

  /**
   * Populated invitation custody blocks routine uninstall.
   */
  public function testPopulatedCustodyBlocksUninstall(): void {
    $this->inTransaction(function (): void {
      $this->store()->insertDigest($this->record());
    });
    $reasons = $this->container->get('agency.recovery_uninstall_validator')
      ->validate('agency_workforce');
    $this->assertNotEmpty($reasons);
    $this->assertStringContainsString('recovery', implode(' ', $reasons));
  }

  /**
   * Builds the Agency custody adapter for the synthetic collection.
   */
  private function store(): InvitationDigestCustody {
    return new InvitationDigestCustody($this->container->get('database'), self::COLLECTION);
  }

  /**
   * Builds one synthetic invitation record.
   */
  private function record(
    string $classification = 'employee',
    ?string $language = 'en',
    int $expires = 1_800_000_000,
  ): InvitationRecord {
    return new InvitationRecord(
      self::COLLECTION,
      self::DIGEST,
      'worker@example.test',
      $classification,
      $language,
      $expires,
    );
  }

  /**
   * Runs work inside a root transaction and commits on success.
   *
   * @param callable(): void $work
   *   Mutating store work.
   */
  private function inTransaction(callable $work): void {
    $database = $this->container->get('database');
    $transaction = $database->startTransaction('agency_invitation_custody_test');
    try {
      $work();
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($database, $transaction);
      throw $error;
    }
  }

}
