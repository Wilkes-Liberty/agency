<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_engagement\ClientAccess\AssociationJournal;
use Drupal\agency_engagement\ClientAccess\RequestJournal;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Qualifies association refusals and atomic draft persistence on real SQL.
 *
 * Failure modes preceded implementation: stale context, identity substitution,
 * changed authority, ambiguous signals, audit failure and caller rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientAssociationJournalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Explicit table mappings.
   */
  private array $tables = [];

  /**
   * Current operator; changed by the context adapter in an adversarial case.
   */
  private int $actor = 7;

  /**
   * Fail after the evidence insert to prove rollback of partial writes.
   */
  private bool $failEvidence = FALSE;

  /**
   * Adversarial evidence callback changes the current actor.
   */
  private bool $changeEvidenceActor = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $id = ['type' => 'varchar', 'length' => 64, 'not null' => TRUE];
    $text = ['type' => 'text', 'not null' => TRUE];
    $int = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $schemas = [
      'request' => [
        'id' => $id,
        'state' => $id,
        'revision' => $int,
        'uid' => $int,
        'profile_id' => $int,
        'payload' => $text,
        'digest' => $id,
        'requester' => $int,
        'key_hash' => $id + ['default' => ''],
      ],
      'inbox' => ['id' => $id, 'request_id' => $id, 'state' => $id, 'issuer' => $id, 'subject' => $id],
      'identity' => ['id' => $id, 'uid' => $int, 'issuer' => $id, 'subject' => $id],
      'audit' => ['id' => $id, 'operation' => $id, 'request_id' => $id],
      'outbox' => ['id' => $id, 'request_id' => $id, 'kind' => $id, 'state' => $id, 'payload' => $text],
    ];
    foreach ($schemas as $name => $fields) {
      $this->tables[$name] = 'association_fixture_' . $name;
      $this->container->get('database')->schema()->createTable($this->tables[$name], [
        'fields' => $fields,
        'primary key' => ['id'],
      ]);
    }
    $this->insert('request', [
      'id' => 'request',
      'state' => 'needs_context',
      'revision' => 1,
      'payload' => '{"origin":"verified_inbox"}',
      'digest' => hash('sha256', '{"origin":"verified_inbox"}'),
      'requester' => 7,
      'key_hash' => hash('sha256', 'fixture-key'),
    ]);
    $this->insert('inbox', [
      'id' => 'signal',
      'request_id' => 'request',
      'state' => 'needs_context',
      'issuer' => 'https://identity.invalid',
      'subject' => 'Subject',
    ]);
  }

  /**
   * Association drafts exactly one revision without binding an identity.
   */
  public function testDraftAndReplay(): void {
    $this->journal()->associate('request', 1, fn(array $request, array $signal): array => $this->payload($signal));
    $request = $this->row('request');
    self::assertSame('draft', $request['state']);
    self::assertSame(2, (int) $request['revision']);
    self::assertSame(12, (int) $request['uid']);
    self::assertSame(23, (int) $request['profile_id']);
    self::assertSame(hash('sha256', $request['payload']), $request['digest']);
    self::assertSame('associated', $this->row('inbox', 'signal')['state']);
    self::assertSame(0, $this->rows('identity'));
    self::assertSame(1, $this->rows('audit'));
    $this->refuses(fn() => $this->associate());
    self::assertSame($request, $this->row('request'));
  }

  /**
   * Stale requests and ambiguous signals cannot become a draft.
   */
  public function testStaleAndAmbiguousContext(): void {
    $this->refuses(fn() => $this->journal()->associate('request', 2, fn() => []));
    $this->insert('inbox', [
      'id' => 'second',
      'request_id' => 'request',
      'state' => 'needs_context',
      'issuer' => 'https://identity.invalid',
      'subject' => 'Other',
    ]);
    $this->refuses(fn() => $this->associate());
    $this->container->get('database')->delete($this->tables['inbox'])->execute();
    $this->refuses(fn() => $this->associate());
    self::assertSame('needs_context', $this->row('request')['state']);
    self::assertSame(0, $this->rows('audit'));
  }

  /**
   * Ordinary requests and already consumed signals are not verified proposals.
   */
  public function testWrongOriginAndConsumedSignal(): void {
    $database = $this->container->get('database');
    $database->update($this->tables['request'])->fields(['payload' => '{"origin":"manual"}'])->condition('id', 'request')->execute();
    $this->refuses(fn() => $this->associate());
    $database->update($this->tables['request'])->fields(['payload' => '{"origin":"verified_inbox"}'])->condition('id', 'request')->execute();
    $database->update($this->tables['inbox'])->fields(['state' => 'associated'])->condition('id', 'signal')->execute();
    $this->refuses(fn() => $this->associate());
    self::assertSame('needs_context', $this->row('request')['state']);
    self::assertSame(0, $this->rows('audit'));
  }

  /**
   * Current host policy cannot substitute another principal or malformed IDs.
   */
  public function testContextSubstitutionRefused(): void {
    foreach ([
      'uid' => 1,
      'profile_id' => 0,
      'issuer' => 'https://other.invalid',
      'subject' => 'subject',
      'origin' => 'manual',
    ] as $key => $value) {
      $this->refuses(fn() => $this->journal()->associate('request', 1, fn(array $request, array $signal): array => [
        $key => $value,
      ] + $this->payload($signal)));
    }
    self::assertSame('needs_context', $this->row('request')['state']);
    self::assertSame('needs_context', $this->row('inbox', 'signal')['state']);
    self::assertSame(0, $this->rows('audit'));
  }

  /**
   * Both directions of retained identity ownership must match exactly.
   */
  public function testExistingBindingCollision(): void {
    foreach ([
      ['uid' => 12, 'subject' => 'Other'],
      ['uid' => 99, 'subject' => 'Subject'],
    ] as $binding) {
      $this->insert('identity', ['id' => 'binding', 'issuer' => 'https://identity.invalid'] + $binding);
      $this->refuses(fn() => $this->associate());
      $this->container->get('database')->delete($this->tables['identity'])->execute();
    }
    $this->insert('identity', [
      'id' => 'binding',
      'uid' => 12,
      'issuer' => 'https://identity.invalid',
      'subject' => 'Subject',
    ]);
    $this->associate();
    self::assertSame(1, $this->rows('identity'));
    self::assertSame('draft', $this->row('request')['state']);
  }

  /**
   * Current authorization is checked after the host context callback.
   */
  public function testAuthorityChanges(): void {
    $this->actor = 0;
    $this->refuses(fn() => $this->associate());
    $this->actor = 7;
    $this->refuses(fn() => $this->journal()->associate('request', 1, function (array $request, array $signal): array {
      $this->actor = 8;
      return $this->payload($signal);
    }));
    self::assertSame('needs_context', $this->row('request')['state']);
    self::assertSame(0, $this->rows('audit'));
  }

  /**
   * Evidence failure and an enclosing rollback preserve both original records.
   */
  public function testEvidenceFailureAndOuterRollback(): void {
    $before = $this->row('request');
    $this->failEvidence = TRUE;
    $this->refuses(fn() => $this->associate());
    self::assertSame($before, $this->row('request'));
    self::assertSame('needs_context', $this->row('inbox', 'signal')['state']);
    self::assertSame(0, $this->rows('audit'));
    $this->failEvidence = FALSE;
    $database = $this->container->get('database');
    $outer = $database->startTransaction();
    if ($database->driver() === 'mysql') {
      $this->refuses(fn() => $this->associate());
      self::assertTrue($database->inTransaction());
    }
    else {
      $this->associate();
      self::assertSame('draft', $this->row('request')['state']);
    }
    TransactionScope::rollBack($database, $outer);
    self::assertSame($before, $this->row('request'));
    self::assertSame('needs_context', $this->row('inbox', 'signal')['state']);
    self::assertSame(0, $this->rows('audit'));
  }

  /**
   * An independent committed binding cannot hide behind a caller snapshot.
   */
  public function testCurrentBindingBeyondSnapshot(): void {
    $database = $this->container->get('database');
    Database::addConnectionInfo('association_other', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'association_other');
    $outer = $database->startTransaction();
    self::assertSame(0, $this->rows('identity'));
    $other->insert($this->tables['identity'])->fields([
      'id' => 'binding',
      'uid' => 12,
      'issuer' => 'https://identity.invalid',
      'subject' => 'Other',
    ])->execute();
    $this->refuses(fn() => $this->associate());
    TransactionScope::commit($outer);
    self::assertSame('needs_context', $this->row('request')['state']);
    self::assertSame(0, $this->rows('audit'));
    Database::closeConnection('default', 'association_other');
    Database::removeConnection('association_other');
  }

  /**
   * Evidence callbacks cannot revoke or replace the preparing actor at commit.
   */
  public function testEvidenceAuthorityDrift(): void {
    $this->changeEvidenceActor = TRUE;
    $this->refuses(fn() => $this->associate());
    self::assertSame('needs_context', $this->row('request')['state']);
    self::assertSame('needs_context', $this->row('inbox', 'signal')['state']);
    self::assertSame(0, $this->rows('audit'));
  }

  /**
   * Reviewed numeric types survive association and reject object coercion.
   */
  public function testExactPayloadTypes(): void {
    $this->refuses(fn() => $this->journal()->associate('request', 1, fn(array $request, array $signal): array => $this->payload($signal) + ['rate' => (object) ['value' => 1.0]]));
    self::assertSame('needs_context', $this->row('request')['state']);
    $this->journal()->associate('request', 1, fn(array $request, array $signal): array => $this->payload($signal) + ['rate' => 1.0]);
    self::assertSame(1.0, json_decode($this->row('request')['payload'], TRUE, 512, JSON_THROW_ON_ERROR)['rate']);
  }

  /**
   * An exact original preparation retry survives the changed context digest.
   */
  public function testPrepareAssociatePrepareRetry(): void {
    $tables = array_intersect_key($this->tables, array_flip(['request', 'identity', 'outbox']));
    foreach (['operation', 'grant', 'generation', 'notification'] as $name) {
      $tables[$name] = 'association_fixture_' . $name;
    }
    $requests = new RequestJournal($this->container->get('database'), $tables, fn(): int => $this->actor, static function (): void {}, static fn(): int => 1000);
    $original = ['uid' => 0, 'profile_id' => 0, 'destination' => '', 'origin' => 'verified_inbox'];
    $id = $requests->prepare('original-preparation', static fn(): array => $original);
    $this->container->get('database')->update($this->tables['inbox'])->fields(['request_id' => $id])->condition('id', 'signal')->execute();
    $this->journal()->associate($id, 1, fn(array $request, array $signal): array => $this->payload($signal));
    self::assertSame($id, $requests->prepare('original-preparation', static fn(): array => $original));
    $this->refuses(fn() => $requests->prepare('original-preparation', static fn(): array => ['destination' => 'changed@example.invalid'] + $original));
    $this->actor = 8;
    $this->refuses(fn() => $requests->prepare('original-preparation', static fn(): array => $original));
    $this->actor = 7;
    $this->container->get('database')->update($this->tables['outbox'])->fields(['payload' => '{}'])->condition('kind', 'preparation_receipt')->execute();
    $this->refuses(fn() => $requests->prepare('original-preparation', static fn(): array => $original));
    self::assertSame('draft', $this->row('request', $id)['state']);
    self::assertSame(2, (int) $this->row('request', $id)['revision']);
  }

  /**
   * A caller snapshot cannot hide an identity inserted on another connection.
   */
  public function testUnsafeCallerSnapshot(): void {
    $database = $this->container->get('database');
    Database::addConnectionInfo('association_snapshot', 'default', $database->getConnectionOptions());
    $other = Database::getConnection('default', 'association_snapshot');
    $outer = $database->startTransaction();
    if ($database->driver() === 'pgsql') {
      $database->getClientConnection()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    self::assertSame(0, $this->rows('identity'));
    $other->insert($this->tables['identity'])->fields([
      'id' => 'late',
      'uid' => 12,
      'issuer' => 'https://identity.invalid',
      'subject' => 'Other',
    ])->execute();
    try {
      $this->associate();
      self::fail('An unsafe enclosing snapshot must refuse association.');
    }
    catch (\LogicException $error) {
      self::assertNotSame('', $error->getMessage());
    }
    self::assertTrue($database->inTransaction());
    TransactionScope::rollBack($database, $outer);
    self::assertSame('needs_context', $this->row('request')['state']);
    self::assertSame(0, $this->rows('audit'));
    Database::closeConnection('default', 'association_snapshot');
    Database::removeConnection('association_snapshot');
  }

  /**
   * Constructs the journal with controlled current authority and evidence.
   */
  private function journal(): AssociationJournal {
    return new AssociationJournal($this->container->get('database'), array_diff_key($this->tables, [
      'audit' => TRUE,
    ]), 'verified_inbox', fn(): int => $this->actor, function (string $operation, string $id, array $metadata): void {
      $this->insert('audit', ['id' => bin2hex(random_bytes(16)), 'operation' => $operation, 'request_id' => $id]);
      if ($this->changeEvidenceActor) {
        $this->actor = 8;
      }
      if ($this->failEvidence) {
        throw new \RuntimeException('Required evidence unavailable.');
      }
    });
  }

  /**
   * Supplies one valid synthetic context.
   */
  private function payload(array $signal): array {
    return [
      'uid' => 12,
      'profile_id' => 23,
      'origin' => 'verified_inbox',
      'issuer' => $signal['issuer'],
      'subject' => $signal['subject'],
      'destination' => 'synthetic@example.invalid',
    ];
  }

  /**
   * A by-reference context cannot replace the verified signal baseline.
   */
  public function testReferenceSignalSubstitution(): void {
    $this->refuses(fn() => $this->journal()->associate('request', 1, function (array &$request, array &$signal): array {
      $signal['subject'] = 'substituted';
      return $this->payload($signal);
    }));
    $this->assertSame('needs_context', $this->row('request', 'request')['state']);
    $this->assertSame('needs_context', $this->row('inbox', 'signal')['state']);
  }

  /**
   * Associates with the current synthetic host context.
   */
  private function associate(): void {
    $this->journal()->associate('request', 1, fn(array $request, array $signal): array => $this->payload($signal));
  }

  /**
   * Requires refusal without swallowing a failed PHPUnit assertion.
   */
  private function refuses(\Closure $action): void {
    try {
      $action();
      self::fail('Expected association refusal.');
    }
    catch (\LogicException | AccessDeniedHttpException $error) {
      self::assertNotSame('', $error->getMessage());
    }
    catch (\RuntimeException $error) {
      if ($error->getMessage() !== 'Required evidence unavailable.') {
        throw $error;
      }
      self::assertSame('Required evidence unavailable.', $error->getMessage());
    }
  }

  /**
   * Inserts only explicit fixture fields.
   */
  private function insert(string $name, array $fields): void {
    $this->container->get('database')->insert($this->tables[$name])->fields($fields)->execute();
  }

  /**
   * Reads a fixture record independently of the journal API.
   */
  private function row(string $name, string $id = 'request'): array {
    return $this->container->get('database')->select($this->tables[$name], 'r')->fields('r')->condition('id', $id)->execute()->fetchAssoc();
  }

  /**
   * Counts persisted fixture rows.
   */
  private function rows(string $name): int {
    return (int) $this->container->get('database')->select($this->tables[$name])->countQuery()->execute()->fetchField();
  }

}
