<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_workforce\Exception\PersonnelGrantRefusal;
use Drupal\agency_workforce\PersonnelGrant\GrantControl;
use Drupal\agency_workforce\PersonnelGrant\GrantCoordinates;
use Drupal\agency_workforce\PersonnelGrant\GrantEvidence;
use Drupal\agency_workforce\PersonnelGrant\GrantLedger;
use Drupal\agency_workforce\PersonnelGrant\GrantReceiptFormat;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Failure-first proofs for Agency-owned personnel grant ledger custody.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class PersonnelGrantLedgerCustodyTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_workforce',
  ];

  private const JTI_A = 'aaaaaaaaaaaaaaaaaaaaaaaa';

  private const JTI_B = 'bbbbbbbbbbbbbbbbbbbbbbbb';

  private const FILE = '11111111-1111-4111-8111-111111111111';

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
   * Append refuses outside a root transaction.
   */
  public function testAppendOutsideTransactionRefuses(): void {
    try {
      $this->ledger()->append($this->grant(self::JTI_A), 1, 'agency');
      $this->fail('Append without a transaction must refuse.');
    }
    catch (PersonnelGrantRefusal $error) {
      $this->assertSame('transaction_boundary', $error->reason);
    }
  }

  /**
   * Duplicate JTI collisions refuse; find returns the stored coordinates.
   */
  public function testAppendCollisionAndFind(): void {
    $ledger = $this->ledger();
    $grant = $this->grant(self::JTI_A);
    $this->inTransaction(function () use ($ledger, $grant): void {
      $ledger->append($grant, 2, 'agency');
    });
    $loaded = $ledger->find(self::JTI_A);
    $this->assertNotNull($loaded);
    $this->assertTrue($loaded->matches($grant));
    $this->assertSame(2, $loaded->generation);
    try {
      $this->inTransaction(function () use ($ledger, $grant): void {
        $ledger->append($grant, 3, 'agency');
      });
      $this->fail('Duplicate grant key must collide.');
    }
    catch (PersonnelGrantRefusal $error) {
      $this->assertSame('collision', $error->reason);
    }
  }

  /**
   * Malformed coordinates refuse before SQL.
   */
  public function testInvalidCoordinatesRefuse(): void {
    try {
      $this->inTransaction(function (): void {
        $this->ledger()->append($this->grant('not-a-jti'), 1, 'agency');
      });
      $this->fail('Malformed JTI must refuse.');
    }
    catch (PersonnelGrantRefusal $error) {
      $this->assertSame('invalid_grant', $error->reason);
    }
  }

  /**
   * Terminal confirmation stores kill horizon; duplicates collide.
   */
  public function testTerminateAndKillThrough(): void {
    $ledger = $this->ledger();
    $grant = $this->grant(self::JTI_A);
    $this->inTransaction(function () use ($ledger, $grant): void {
      $ledger->append($grant, 1, 'agency');
      $ledger->terminate($grant, 'revoked', $grant->expiresAt + GrantControl::KILL_MARGIN);
    });
    $this->assertSame($grant->expiresAt + GrantControl::KILL_MARGIN, $ledger->killThrough($grant));
    try {
      $this->inTransaction(function () use ($ledger, $grant): void {
        $ledger->terminate($grant, 'rollback', $grant->expiresAt + GrantControl::KILL_MARGIN + 1);
      });
      $this->fail('Duplicate terminal row must collide.');
    }
    catch (PersonnelGrantRefusal $error) {
      $this->assertSame('collision', $error->reason);
    }
  }

  /**
   * Empty baseline enrollment and empty rollback seal verify digests.
   */
  public function testEnrollAndSealEmptyEvidence(): void {
    $ledger = $this->ledger();
    $coverage = hash('sha256', 'synthetic-coverage');
    $baseline = GrantEvidence::encode('baseline', 1, 1_700_000_000, []);
    $this->inTransaction(function () use ($ledger, $coverage, $baseline): void {
      $ledger->enroll(1, $coverage, $baseline);
    });
    $enrollment = $ledger->enrollment();
    $this->assertNotNull($enrollment);
    $this->assertSame(1, $enrollment['generation']);
    $this->assertSame($coverage, $enrollment['coverage']);
    $this->assertSame([], $enrollment['baseline']);

    $payload = GrantEvidence::encode('rollback', 1, 1_700_000_000, []);
    $counts = ['preserved' => 0, 'revoked' => 0, 'already_closed' => 0];
    $digest = NULL;
    $this->inTransaction(function () use ($ledger, $payload, $counts, &$digest): void {
      $digest = $ledger->seal(1, $payload, $counts);
    });
    $this->assertSame(hash('sha256', $payload), $digest);
    $this->assertSame($digest, $ledger->dispositionDigest(1));
  }

  /**
   * Live inventory excludes expired rows and refuses unqualified origins.
   */
  public function testLiveFiltersExpiryAndOriginRules(): void {
    $ledger = $this->ledger();
    $live = $this->grant(self::JTI_A, expires: 1_900_000_000);
    $expired = $this->grant(self::JTI_B, expires: 1_600_000_000);
    $this->inTransaction(function () use ($ledger, $live, $expired): void {
      $ledger->append($live, 2, 'agency');
      $ledger->append($expired, 1, 'legacy');
    });
    $rows = $ledger->live(1_700_000_000);
    $this->assertSame([self::JTI_A], array_keys($rows));
    try {
      $this->inTransaction(function () use ($ledger): void {
        $ledger->append($this->grant('cccccccccccccccccccccccc', method: NULL), 3, 'agency');
      });
      $this->fail('Baseline origin rules must refuse agency without gate method.');
    }
    catch (PersonnelGrantRefusal $error) {
      $this->assertSame('invalid_grant', $error->reason);
    }
  }

  /**
   * Populated grant ledger rows block routine uninstall.
   */
  public function testPopulatedLedgerBlocksUninstall(): void {
    $this->inTransaction(function (): void {
      $this->ledger()->append($this->grant(self::JTI_A), 1, 'agency');
    });
    $reasons = $this->container->get('agency.recovery_uninstall_validator')
      ->validate('agency_workforce');
    $this->assertNotEmpty($reasons);
    $this->assertStringContainsString('recovery', implode(' ', $reasons));
  }

  /**
   * Retained File Gate receipts preserve bytes, provider and kill horizon.
   */
  public function testFileGateReceiptPreservation(): void {
    $format = new GrantReceiptFormat('example.staff_grants');
    $coords = [
      'jti' => self::JTI_A,
      'f' => self::FILE,
      'field' => GrantControl::FIELD,
      'exp' => 1900000000,
      'k' => 'staff',
      'max' => 1,
    ];
    $decision = [$coords, 1, 'baseline', 'baseline', PHP_INT_MAX, 1900003600];
    $values = ['baseline', 'workforce', 2, 'example.staff_grants', 1800000000, [$decision]];
    $payload = GrantControl::encode($values);
    $proof = GrantEvidence::verify($payload, 'baseline', 2, $format);
    $this->assertSame(1, $proof['counts']['baseline']);
    $this->assertSame(1900003600, $proof['observations'][self::JTI_A]->killThrough);
    $this->assertSame($payload, GrantEvidence::encode('baseline', 2, 1800000000, [$decision], $format));

    $database = $this->container->get('database');
    $table = 'fixture_personnel_grant';
    foreach (GrantLedger::TABLES as $original) {
      $database->schema()->renameTable($original, $table . substr($original, strlen(GrantLedger::GRANTS)));
    }
    $ledger = new GrantLedger($database, $format, $table);
    $rollback = GrantEvidence::encode('rollback', 2, $values[4], [
      [$coords, 1, 'baseline', 'preserved', PHP_INT_MAX, 1900003600],
    ], $format);
    $this->inTransaction(function () use ($ledger, $payload, $rollback): void {
      $ledger->enroll(2, hash('sha256', 'fixture'), $payload);
      $this->assertSame(hash('sha256', $rollback), $ledger->seal(2, $rollback, [
        'preserved' => 1,
        'revoked' => 0,
        'already_closed' => 0,
      ]));
    });
    $this->assertSame(hash('sha256', $payload), $ledger->enrollment()['baseline_digest']);
    $this->assertSame(hash('sha256', $rollback), $ledger->dispositionDigest(2));
    $grant = $this->grant(self::JTI_A, method: NULL);
    $this->inTransaction(function () use ($ledger, $grant): void {
      $ledger->append($grant, 1, 'baseline');
      $ledger->terminate($grant, 'revoked', 1900003600);
    });
    $this->assertSame(1900003600, $ledger->killThrough($grant));
    $this->assertTrue($ledger->live(1800000000)[self::JTI_A]->matches($grant));

    $native = $values;
    $native[3] = GrantControl::PROVIDER;
    $wrongShape = $values;
    $wrongShape[5][0][0]['method'] = NULL;
    $shortKill = $values;
    $shortKill[5][0][5]--;
    $wrongOrder = $values;
    $wrongOrder[5][0][0] = $this->grant(self::JTI_A, method: NULL)->coordinates();
    foreach ([$native, $wrongShape, $shortKill, $wrongOrder] as $invalid) {
      try {
        GrantEvidence::verify(GrantControl::encode($invalid), 'baseline', 2, $format);
        $this->fail('Mixed receipt formats or insufficient kill horizons must refuse.');
      }
      catch (PersonnelGrantRefusal $error) {
        $this->assertSame('evidence', $error->reason);
      }
    }
    $this->expectException(PersonnelGrantRefusal::class);
    GrantEvidence::verify($payload, 'baseline', 2);
  }

  /**
   * Builds portable grant ledger custody against installed Agency tables.
   */
  private function ledger(): GrantLedger {
    return new GrantLedger($this->container->get('database'));
  }

  /**
   * Synthetic qualified grant coordinates.
   */
  private function grant(string $jti, int $expires = 1_900_000_000, ?string $method = GrantControl::METHOD): GrantCoordinates {
    return new GrantCoordinates(
      $jti,
      self::FILE,
      GrantControl::FIELD,
      GrantControl::GRANT_CLASS,
      $expires,
      1,
      $method,
    );
  }

  /**
   * Runs a callback inside an Agency transaction scope.
   */
  private function inTransaction(callable $callback): void {
    $database = $this->container->get('database');
    $transaction = $database->startTransaction('personnel_grant_custody');
    try {
      $callback();
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($database, $transaction);
      throw $error;
    }
  }

}
