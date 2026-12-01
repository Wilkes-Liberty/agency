<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_engagement\ClientAccess\AccessReads;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Core\Database\Database;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies current client grants and minimized invitation status on real SQL.
 *
 * Failure modes: identity confusion, stale approval, simulation escape,
 * revocation caching, host denial bypass and a read consuming an invitation.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientAccessReadsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Explicit installed storage map.
   */
  private array $tables = [];

  /**
   * Current host account/profile eligibility.
   */
  private bool $readable = TRUE;

  /**
   * Current fixture time.
   */
  private int $now = 1000;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $text = ['type' => 'varchar', 'length' => 255, 'not null' => TRUE];
    $integer = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $definitions = [
      'request' => ['id' => $text, 'uid' => $integer, 'revision' => $integer, 'digest' => $text, 'state' => $text],
      'grant' => [
        'id' => $text,
        'request_id' => $text,
        'uid' => $integer,
        'profile_id' => $integer,
        'state' => $text,
        'simulation' => $integer,
      ],
      'identity' => [
        'id' => $text,
        'uid' => $integer,
        'issuer' => $text,
        'subject' => $text,
        'verified' => $integer,
        'simulation' => $integer,
      ],
      'approval' => ['id' => $text, 'request_id' => $text, 'revision' => $integer, 'digest' => $text],
      'generation' => ['id' => $text, 'request_id' => $text, 'state' => $text, 'expires' => $integer],
    ];
    foreach ($definitions as $name => $fields) {
      $this->tables[$name] = 'access_fixture_' . $name;
      $this->container->get('database')->schema()->createTable($this->tables[$name], [
        'fields' => $fields,
        'primary key' => ['id'],
      ]);
    }
    $this->insert('request', [
      'id' => 'request',
      'uid' => 7,
      'revision' => 2,
      'digest' => 'reviewed',
      'state' => 'approved',
    ]);
    $this->insert('grant', [
      'id' => 'request',
      'request_id' => 'request',
      'uid' => 7,
      'profile_id' => 9,
      'state' => 'active',
      'simulation' => 0,
    ]);
    $this->insert('identity', [
      'id' => 'identity',
      'uid' => 7,
      'issuer' => 'https://issuer.example.invalid',
      'subject' => 'subject',
      'verified' => 1,
      'simulation' => 0,
    ]);
    $this->insert('approval', ['id' => 'approval', 'request_id' => 'request', 'revision' => 2, 'digest' => 'reviewed']);
    $this->insert('generation', [
      'id' => str_repeat('a', 32),
      'request_id' => 'request',
      'state' => 'consumed',
      'expires' => 900,
    ]);
  }

  /**
   * Every material stored predicate is re-read before a protected projection.
   */
  public function testCurrentGrantPredicates(): void {
    $reads = $this->reads();
    self::assertTrue($reads->protectedRead('https://issuer.example.invalid', 'subject', 9));
    foreach ([
      ['identity', 'verified', 0, 1],
      ['identity', 'simulation', 1, 0],
      ['grant', 'simulation', 1, 0],
      ['grant', 'state', 'suspended', 'active'],
      ['request', 'state', 'cancelled', 'approved'],
      ['request', 'revision', 3, 2],
      ['request', 'digest', 'changed', 'reviewed'],
      ['generation', 'state', 'revoked', 'consumed'],
      ['grant', 'profile_id', 10, 9],
    ] as [$table, $field, $denied, $restored]) {
      $this->change($table, [$field => $denied]);
      self::assertFalse($reads->protectedRead('https://issuer.example.invalid', 'subject', 9), "$table.$field must deny");
      $this->change($table, [$field => $restored]);
      self::assertTrue($reads->protectedRead('https://issuer.example.invalid', 'subject', 9));
    }
    self::assertFalse($reads->protectedRead('https://other.example.invalid', 'subject', 9));
    self::assertFalse($reads->protectedRead('https://issuer.example.invalid', 'other', 9));
    $this->readable = FALSE;
    self::assertFalse($reads->protectedRead('https://issuer.example.invalid', 'subject', 9));
  }

  /**
   * Production and explicitly qualified simulation remain separate domains.
   */
  public function testSimulationCannotAuthorizeProduction(): void {
    $this->change('identity', ['simulation' => 1]);
    $this->change('grant', ['simulation' => 1]);
    self::assertTrue($this->reads()->protectedRead('https://issuer.example.invalid', 'subject', 9, TRUE));
    self::assertFalse($this->reads()->protectedRead('https://issuer.example.invalid', 'subject', 9));
    self::assertFalse($this->reads()->readableSubject(7, 'subject', 'https://issuer.example.invalid'));
  }

  /**
   * Delegated reads require the current UID, subject and configured issuer.
   */
  public function testSubjectBindingAndHostPolicy(): void {
    $reads = $this->reads();
    self::assertTrue($reads->readableSubject(7, 'subject', 'https://issuer.example.invalid'));
    self::assertFalse($reads->readableSubject(8, 'subject', 'https://issuer.example.invalid'));
    self::assertFalse($reads->readableSubject(7, 'other', 'https://issuer.example.invalid'));
    self::assertFalse($reads->readableSubject(7, 'subject', 'https://other.example.invalid'));
    $this->readable = FALSE;
    self::assertFalse($reads->readableSubject(7, 'subject', 'https://issuer.example.invalid'));
    $this->container->get('database')->schema()->dropTable($this->tables['identity']);
    self::assertFalse($reads->readableSubject(7, 'subject', 'https://issuer.example.invalid'));
    self::assertSame('UNAVAILABLE', $reads->invitationStatus(str_repeat('a', 32), 'subject'));
  }

  /**
   * Status preserves the existing closed vocabulary and performs no writes.
   */
  public function testInvitationStatusAndReadOnlyBoundary(): void {
    $reads = $this->reads();
    $generation = str_repeat('a', 32);
    self::assertSame('ALREADY_BOUND', $reads->invitationStatus($generation, 'subject'));
    $this->change('grant', ['state' => 'pending']);
    $this->change('generation', ['state' => 'active', 'expires' => 1001]);
    $before = $this->snapshot();
    self::assertSame('OPEN', $reads->invitationStatus($generation, 'subject'));
    self::assertSame('DENY', $reads->invitationStatus($generation, 'other'));
    self::assertSame('UNAVAILABLE', $reads->invitationStatus('', 'subject'));
    self::assertSame('UNAVAILABLE', $reads->invitationStatus('invalid', 'subject'));
    self::assertSame('UNAVAILABLE', $reads->invitationStatus(str_repeat('b', 32), 'subject'));
    self::assertSame('UNAVAILABLE', $reads->invitationStatus($generation, str_repeat('x', 256)));
    self::assertSame($before, $this->snapshot());
    $this->now = 1001;
    self::assertSame('EXPIRED', $reads->invitationStatus($generation, 'subject'));
    $this->change('grant', ['state' => 'suspended']);
    self::assertSame('DENY', $reads->invitationStatus($generation, 'subject'));
    $this->insert('identity', [
      'id' => 'other',
      'uid' => 8,
      'issuer' => 'https://issuer.example.invalid',
      'subject' => 'other',
      'verified' => 1,
      'simulation' => 0,
    ]);
    self::assertSame('ALREADY_BOUND', $reads->invitationStatus($generation, 'other'));
  }

  /**
   * Case-insensitive SQL collation cannot authenticate another OIDC identifier.
   */
  public function testIdentityBytes(): void {
    $reads = $this->reads();
    self::assertFalse($reads->protectedRead('https://issuer.example.invalid', 'SUBJECT', 9));
    self::assertFalse($reads->protectedRead('https://ISSUER.example.invalid', 'subject', 9));
    self::assertFalse($reads->readableSubject(7, 'SUBJECT', 'https://issuer.example.invalid'));
    $generation = str_repeat('a', 32);
    self::assertSame('DENY', $reads->invitationStatus($generation, 'subject '));
    $this->change('identity', ['subject' => 'subject ']);
    self::assertSame('ALREADY_BOUND', $reads->invitationStatus($generation, 'subject '));
    self::assertSame('DENY', $reads->invitationStatus($generation, 'subject'));
    $this->insert('identity', [
      'id' => 'other',
      'uid' => 8,
      'issuer' => 'https://issuer.example.invalid',
      'subject' => 'other',
      'verified' => 1,
      'simulation' => 0,
    ]);
    self::assertSame('DENY', $reads->invitationStatus($generation, 'OTHER'));
    self::assertSame('DENY', $reads->invitationStatus($generation, 'other '));
    self::assertSame('ALREADY_BOUND', $reads->invitationStatus($generation, 'other'));
  }

  /**
   * An unverified UID cannot borrow another UID's valid grant or host policy.
   */
  public function testSuppliedUidCannotBorrowGrant(): void {
    $this->insert('identity', [
      'id' => 'other',
      'uid' => 8,
      'issuer' => 'https://issuer.example.invalid',
      'subject' => 'subject',
      'verified' => 0,
      'simulation' => 0,
    ]);
    $this->insert('grant', [
      'id' => 'other',
      'request_id' => 'request',
      'uid' => 8,
      'profile_id' => 9,
      'state' => 'pending',
      'simulation' => 0,
    ]);
    self::assertFalse($this->reads()->readableSubject(8, 'subject', 'https://issuer.example.invalid'));
  }

  /**
   * Historical denied grants cannot mask a current eligible profile.
   */
  public function testHistoricalGrantDoesNotHideActiveGrant(): void {
    $database = $this->container->get('database');
    $database->delete($this->tables['grant'])->execute();
    $this->insert('grant', [
      'id' => 'a-history',
      'request_id' => 'old',
      'uid' => 7,
      'profile_id' => 8,
      'state' => 'revoked',
      'simulation' => 0,
    ]);
    $this->insert('grant', [
      'id' => 'request',
      'request_id' => 'request',
      'uid' => 7,
      'profile_id' => 9,
      'state' => 'active',
      'simulation' => 0,
    ]);
    self::assertTrue($this->reads()->readableSubject(7, 'subject', 'https://issuer.example.invalid'));
  }

  /**
   * A committed revocation cannot be hidden by a caller's prior snapshot.
   */
  public function testCommittedRevocationRejectsOldSnapshot(): void {
    $database = $this->container->get('database');
    Database::addConnectionInfo('access_revoker', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'access_revoker');
    if ($database->driver() === 'mysql') {
      $database->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $transaction = $database->startTransaction();
    try {
      if ($database->driver() === 'pgsql') {
        $database->getClientConnection()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
      }
      $state = fn() => $database->select($this->tables['grant'], 'g')->fields('g', ['state'])->execute()->fetchField();
      self::assertSame('active', $state());
      $other->update($this->tables['grant'])->fields(['state' => 'suspended'])->execute();
      self::assertSame('suspended', $other->select($this->tables['grant'], 'g')->fields('g', ['state'])->execute()->fetchField());
      self::assertSame('active', $state(), 'The caller really retains its stale snapshot.');
      self::assertFalse($this->reads()->readableSubject(7, 'subject', 'https://issuer.example.invalid'));
      $this->expectException(\LogicException::class);
      $this->reads()->protectedRead('https://issuer.example.invalid', 'subject', 9);
    }
    finally {
      $transaction->rollBack();
      Database::closeConnection('default', 'access_revoker');
    }
  }

  /**
   * Invalid or aliased table maps must refuse before querying storage.
   */
  public function testInvalidMapping(): void {
    $tables = $this->tables;
    $tables['identity'] = $tables['grant'];
    $this->expectException(\InvalidArgumentException::class);
    new AccessReads($this->container->get('database'), $tables, fn() => TRUE, fn() => 1000);
  }

  /**
   * Provides current host eligibility without importing an identity provider.
   */
  private function reads(): AccessReads {
    return new AccessReads($this->container->get('database'), $this->tables,
      fn(int $uid, int $profile, bool $simulation): bool => $this->readable && $uid === 7 && $profile === 9,
      fn(): int => $this->now);
  }

  /**
   * Adds a synthetic row to a mapped fixture table.
   */
  private function insert(string $table, array $row): void {
    $this->container->get('database')->insert($this->tables[$table])->fields($row)->execute();
  }

  /**
   * Changes the fixture's current stored decision.
   */
  private function change(string $table, array $fields): void {
    $this->container->get('database')->update($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Captures all stored rows to detect read-side effects.
   */
  private function snapshot(): array {
    $result = [];
    foreach ($this->tables as $name => $table) {
      $result[$name] = array_map(static fn(object $row): array => (array) $row,
        $this->container->get('database')->select($table, 'r')->fields('r')->orderBy('id')->execute()->fetchAll());
    }
    return $result;
  }

}
