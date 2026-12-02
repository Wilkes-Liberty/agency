<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ContactClaims;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Component\Uuid\Php;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Core\Database\Database;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Installed immutable source claims, current readers and caller rollback.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialContactClaimsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_contact_merge_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $db = $this->container->get('database');
    $db->schema()->createTable('synthetic_contact_claims', [
      'fields' => [
        'source_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'contact_id' => ['type' => 'int', 'not null' => TRUE],
        'claims' => ['type' => 'text', 'not null' => TRUE],
        'created' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['source_uuid'],
    ]);
  }

  /**
   * Refused sources write nothing; original claims survive retries unchanged.
   */
  public function testImmutableClaimsAndCallerRollback(): void {
    $db = $this->container->get('database');
    $manager = $this->container->get('entity_type.manager');
    $storage = $manager->getStorage('entity_test_rev');
    $contact = $storage->create([
      'name' => 'Original',
      'email_match_key' => 'person@example.test',
      'mailbox_kind' => 'person',
    ]);
    $contact->save();
    $claims = new ContactClaims($db, $manager, $this->container->get('datetime.time'), 'entity_test_rev', 'synthetic_contact_claims', 'name');
    $this->assertNull($claims->fromSource(static fn () => NULL));
    $this->assertNull($claims->fromSource(static fn () => ['token' => 'invalid', 'data' => ['email' => []]]));
    $this->assertSame(0, (int) $db->select('synthetic_contact_claims', 'c')->countQuery()->execute()->fetchField());
    $source = [
      'token' => 'source-event:001',
      'data' => ['email' => 'PERSON@example.test', 'name' => 'New claim', 'organization' => 'Example'],
    ];
    $result = $claims->fromSource(function () use ($db, &$source): array {
      $this->assertTrue($db->inTransaction(), 'Host source locking shares the transaction.');
      return $source;
    });
    $this->assertSame((int) $contact->id(), $result['contact_id']);
    $original = $db->select('synthetic_contact_claims', 'c')->fields('c')->execute()->fetchAssoc();
    $payload = json_decode($original['claims'], TRUE, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('PERSON@example.test', $payload['email_original']);
    $this->assertSame('New claim', $payload['name']);
    $this->assertTrue($payload['conflict']);
    $source['data']['name'] = 'Different retry';
    $this->assertSame($result, $claims->fromSource(static fn () => $source));
    $this->assertSame($original, $db->select('synthetic_contact_claims', 'c')->fields('c')->execute()->fetchAssoc());
    $transaction = $db->startTransaction();
    $source['token'] = 'rolled-back';
    $claims->fromSource(static fn () => $source);
    $this->assertSame(2, (int) $db->select('synthetic_contact_claims', 'c')->countQuery()->execute()->fetchField());
    IntakeTransaction::rollBack($db, $transaction);
    unset($transaction);
    $this->assertSame(1, (int) $db->select('synthetic_contact_claims', 'c')->countQuery()->execute()->fetchField());
    $this->assertSame(1, (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute());
    $this->assertSame('Original', $storage->loadUnchanged($contact->id())->label());
    $checks = 0;
    $rows = $claims->read((int) $contact->id(), function () use (&$checks): void {
      $checks++;
    });
    $this->assertSame(2, $checks);
    $this->assertSame('source-event:001', $rows[0]['source_uuid']);
    $this->assertSame('New claim', $rows[0]['name']);
    try {
      $claims->read((int) $contact->id(), static function (): void {
        throw new AccessDeniedHttpException();
      });
      $this->fail('A denied reader must not receive claims.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertCount(1, $rows);
    }
    $checks = 0;
    try {
      $claims->read((int) $contact->id(), static function () use (&$checks): void {
        if (++$checks === 2) {
          throw new AccessDeniedHttpException();
        }
      });
      $this->fail('Changed authority must not expose a completed read.');
    }
    catch (AccessDeniedHttpException) {
      $this->assertSame(2, $checks);
    }
  }

  /**
   * A locking read must reject an older repeatable-read contact revision.
   */
  public function testConcurrentRestrictionCannotUseAnOlderSnapshot(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'mysql') {
      $this->markTestSkipped('Exercises the MySQL repeatable-read snapshot.');
    }
    $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $manager = $this->container->get('entity_type.manager');
    $storage = $manager->getStorage('entity_test_rev');
    $contact = $storage->create([
      'name' => 'Original',
      'email_match_key' => 'person@example.test',
      'mailbox_kind' => 'person',
    ]);
    $this->assertInstanceOf(ContentEntityInterface::class, $contact);
    $contact->save();
    Database::addConnectionInfo('contact_claim_race', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'contact_claim_race');
    $claims = new ContactClaims($db, $manager, $this->container->get('datetime.time'), 'entity_test_rev', 'synthetic_contact_claims', 'name');
    try {
      $claims->fromSource(function () use ($db, $other, $contact): array {
        // The source reader establishes a snapshot before the competing commit.
        $db->select('entity_test_rev', 'c')->fields('c')->execute()->fetchAll();
        $revision = $other->select('entity_test_rev_revision', 'r')->fields('r')
          ->condition('revision_id', $contact->getRevisionId())->execute()->fetchAssoc();
        $revision['revision_id'] = (int) $contact->getRevisionId() + 1;
        $revision['contact_restriction'] = 'do_not_contact';
        $other->insert('entity_test_rev_revision')->fields($revision)->execute();
        $other->update('entity_test_rev')->fields([
          'revision_id' => $revision['revision_id'],
          'contact_restriction' => 'do_not_contact',
        ])->condition('id', $contact->id())->execute();
        return ['token' => 'concurrent-source', 'data' => ['email' => 'person@example.test']];
      });
      $this->fail('A stale permissive snapshot must not produce a claim.');
    }
    catch (ConflictHttpException $error) {
      $this->assertSame('Contact selection changed during source review.', $error->getMessage());
    }
    finally {
      Database::closeConnection('default', 'contact_claim_race');
      Database::removeConnection('contact_claim_race');
    }
    $this->assertSame(0, (int) $db->select('synthetic_contact_claims', 'c')->countQuery()->execute()->fetchField());
    $storage->resetCache([$contact->id()]);
    $reloaded = $storage->loadUnchanged($contact->id());
    $this->assertInstanceOf(ContentEntityInterface::class, $reloaded);
    $this->assertSame('do_not_contact', $reloaded->get('contact_restriction')->value);
  }

  /**
   * A second committed exact match cannot keep the snapshot's unique contact.
   */
  public function testConcurrentExactMatchRefusesStaleSelection(): void {
    $this->race(function ($other, ContentEntityInterface $contact): void {
      $base = $other->select('entity_test_rev', 'c')->fields('c')
        ->condition('id', $contact->id())->execute()->fetchAssoc();
      $revision = $other->select('entity_test_rev_revision', 'r')->fields('r')
        ->condition('revision_id', $contact->getRevisionId())->execute()->fetchAssoc();
      $revision['id'] = (int) $contact->id() + 1;
      $revision['revision_id'] = (int) $contact->getRevisionId() + 1;
      $revision['name'] = 'Second exact';
      $uuid = (new Php())->generate();
      if (array_key_exists('uuid', $revision)) {
        $revision['uuid'] = $uuid;
      }
      $other->insert('entity_test_rev_revision')->fields($revision)->execute();
      $base['id'] = $revision['id'];
      $base['revision_id'] = $revision['revision_id'];
      $base['uuid'] = $uuid;
      $base['name'] = 'Second exact';
      $other->insert('entity_test_rev')->fields($base)->execute();
    }, TRUE);
  }

  /**
   * An in-place restriction change is current even when the revision id is not.
   */
  public function testSameRevisionRestrictionRefusesStaleSnapshot(): void {
    $this->race(function ($other, ContentEntityInterface $contact): void {
      $other->update('entity_test_rev')->fields([
        'contact_restriction' => 'do_not_contact',
      ])->condition('id', $contact->id())->execute();
      $other->update('entity_test_rev_revision')->fields([
        'contact_restriction' => 'do_not_contact',
      ])->condition('revision_id', $contact->getRevisionId())->execute();
    });
  }

  /**
   * Runs a committed competing write after this connection's snapshot starts.
   */
  private function race(callable $mutate, bool $ambiguous = FALSE): void {
    $db = $this->container->get('database');
    if ($db->driver() === 'mysql') {
      $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $manager = $this->container->get('entity_type.manager');
    $storage = $manager->getStorage('entity_test_rev');
    $contact = $storage->create([
      'name' => 'Original',
      'email_match_key' => 'person@example.test',
      'mailbox_kind' => 'person',
    ]);
    $this->assertInstanceOf(ContentEntityInterface::class, $contact);
    $contact->save();
    Database::addConnectionInfo('contact_claim_match_race', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'contact_claim_match_race');
    $claims = new ContactClaims($db, $manager, $this->container->get('datetime.time'), 'entity_test_rev', 'synthetic_contact_claims', 'name');
    try {
      $result = $claims->fromSource(function () use ($db, $other, $contact, $mutate): array {
        $db->select('entity_test_rev', 'c')->fields('c')->execute()->fetchAll();
        $mutate($other, $contact);
        return ['token' => 'concurrent-match', 'data' => ['email' => 'person@example.test']];
      });
      if ($db->driver() === 'mysql') {
        $this->fail('A stale contact selection must not produce a claim.');
      }
      // PostgreSQL READ COMMITTED sees the competing change before lookup:
      // ambiguity stays unbound and a current restriction stays restrictive.
      $this->assertSame($ambiguous ? NULL : (int) $contact->id(), $result['contact_id']);
      $this->assertFalse($result['allow_opportunity']);
      $this->assertFalse($result['allow_marketing']);
      $this->assertSame(!$ambiguous, $result['do_not_contact']);
    }
    catch (ConflictHttpException $error) {
      $this->assertSame('Contact selection changed during source review.', $error->getMessage());
    }
    finally {
      Database::closeConnection('default', 'contact_claim_match_race');
      Database::removeConnection('contact_claim_match_race');
    }
    $stored = $db->select('synthetic_contact_claims', 'c')->fields('c')->execute()->fetchAll();
    $this->assertCount($db->driver() === 'mysql' ? 0 : 1, $stored);
    if ($stored) {
      $this->assertSame($ambiguous ? 0 : (int) $contact->id(), (int) $stored[0]->contact_id);
    }
    if (!$ambiguous) {
      // Even a refused snapshot must not leave a permissive cached contact.
      $reloaded = $storage->load($contact->id());
      $this->assertInstanceOf(ContentEntityInterface::class, $reloaded);
      $this->assertSame('do_not_contact', $reloaded->get('contact_restriction')->value);
    }
  }

}
