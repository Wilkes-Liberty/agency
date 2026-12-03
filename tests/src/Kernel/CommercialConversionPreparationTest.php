<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\agency_commercial\ConversionPreparation;
use Drupal\agency_commercial\IntakeTransaction;
use Drupal\Core\Database\Database;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\entity_test\Entity\EntityTestRev;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Qualifies existing conversion subjects using installed SQL entities.
 *
 * Failure modes: missing caller transaction, stale identity/document caches,
 * missing or ambiguous profile, wrong document owner/revision/kind/publication,
 * inaccessible or non-private/temporary file, issuance failure and concurrent
 * source changes. A reviewed subject proof must survive legitimate account
 * issuance while still rejecting changed identity, SOW or private bytes.
 * Account issuance must share the caller rollback boundary.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialConversionPreparationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'file', 'entity_test', 'agency',
    'agency_commercial', 'agency_conversion_test', 'agency_billing_evidence_test',
  ];

  /**
   * Synthetic identity, profile, document and private file.
   */
  private User $client;
  /**
   * Current mapped commercial profile.
   */
  private EntityTestRev $profile;
  /**
   * Current mapped signed agreement.
   */
  private EntityTestRev $document;
  /**
   * Private permanent agreement file.
   */
  private File $file;

  /**
   * Current relationship and access adapter decisions.
   */
  private bool $owned = TRUE;
  /**
   * Current private-file access adapter.
   */
  private bool $reachable = TRUE;
  /**
   * Required issuance evidence failure injection.
   */
  private bool $issueFails = FALSE;
  /**
   * Identity-owned signed document revision.
   */
  private int $ownedRevision;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if ($this->container->get('database')->driver() === 'mysql') {
      $this->container->get('database')->query('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    }
    foreach (['user', 'entity_test_rev', 'file'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'file']);
    $this->client = User::create(['name' => 'Synthetic evidence client', 'status' => 1]);
    $this->client->save();
    $this->profile = EntityTestRev::create([
      'type' => 'client',
      'user_id' => $this->client->id(),
      'account_number' => 'AC-001',
      'legal_name' => 'Synthetic client',
    ]);
    $this->profile->save();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    mkdir($this->siteDirectory . '/private');
    $this->container->get('stream_wrapper_manager')->registerWrapper('private', PrivateStream::class, StreamWrapperInterface::LOCAL_NORMAL);
    file_put_contents('private://signed.txt', 'Synthetic executed agreement');
    $this->file = File::create(['uri' => 'private://signed.txt', 'status' => 1]);
    $this->file->save();
    $this->document = EntityTestRev::create([
      'type' => 'agreement',
      'published' => 1,
      'document_kind' => 'sow',
      'document_file' => $this->file->id(),
    ]);
    $this->document->save();
    $this->ownedRevision = (int) $this->document->getRevisionId();
    $this->container->get('database')->schema()->createTable('preparation_issues', [
      'fields' => [
        'profile_id' => ['type' => 'int', 'not null' => TRUE],
        'request_key' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
      ],
      'primary key' => ['profile_id'],
    ]);
  }

  /**
   * Only a qualified subject reaches issuance, within the caller transaction.
   */
  public function testConversionPreparationAtomicIssuance(): void {
    $db = $this->container->get('database');
    $tx = $db->startTransaction();
    $review = $this->preparer()->documentProof((int) $this->client->id(), (int) $this->document->id());
    $this->assertArrayHasKey('stable_verify', $review);
    $revision = $this->preparer()->prepare((int) $this->client->id(), (int) $this->document->id(), 'original');
    $this->assertSame((int) $this->document->getRevisionId(), $revision);
    $row = $db->select('preparation_issues', 'i')->fields('i')->execute()->fetchAssoc();
    $this->assertSame((int) $this->profile->id(), (int) $row['profile_id']);
    $this->assertSame('original', $row['request_key']);
    $this->profile->setNewRevision(TRUE);
    $this->profile->set('account_number', 'AC-002')->save();
    $review['stable_verify']();
    try {
      $review['verify']();
      $this->fail('The full profile proof must detect the legitimate issuance change.');
    }
    catch (\LogicException $error) {
      $this->assertSame('conversion_provider_predicates_changed', $error->getMessage());
    }
    file_put_contents('private://signed.txt', 'Changed after review');
    try {
      $review['stable_verify']();
      $this->fail('Issuance cannot excuse changed signed bytes.');
    }
    catch (\LogicException $error) {
      $this->assertSame('conversion_document_bytes_changed', $error->getMessage());
    }
    finally {
      file_put_contents('private://signed.txt', 'Synthetic executed agreement');
    }

    IntakeTransaction::rollBack($db, $tx);
    $this->assertSame(0, (int) $db->select('preparation_issues')->countQuery()->execute()->fetchField());
    $this->issueFails = TRUE;
    $this->refused('issuance');
    $this->assertSame(0, (int) $db->select('preparation_issues')->countQuery()->execute()->fetchField());
  }

  /**
   * Unlocked reads and stale identity snapshots never authorize conversion.
   */
  public function testConversionPreparationCurrentIdentity(): void {
    try {
      $this->preparer()->prepare((int) $this->client->id(), (int) $this->document->id(), 'request');
      $this->fail('A caller transaction is mandatory.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('transaction', $error->getMessage());
    }
    $db = $this->container->get('database');
    $this->container->get('entity_type.manager')->getStorage('user')->load($this->client->id());
    $db->update('users_field_data')->fields(['status' => 0])->condition('uid', $this->client->id())->execute();
    $this->refused('identity');
    $tx = $db->startTransaction();
    $this->assertFalse($this->preparer()->eligible((int) $this->client->id()));
    IntakeTransaction::commit($tx);
  }

  /**
   * Missing and ambiguous account profiles refuse before issuance.
   */
  public function testConversionPreparationUniqueProfile(): void {
    $other = EntityTestRev::create(['type' => 'client', 'user_id' => $this->client->id()]);
    $other->save();
    $this->refused('exactly one');
    $other->delete();
    $this->profile->delete();
    $this->refused('exactly one');
  }

  /**
   * Relationship, current document revision, kind and publication are required.
   */
  public function testConversionPreparationOwnedDocument(): void {
    $this->owned = FALSE;
    $this->refused('signed');
    $this->owned = TRUE;
    $this->document->set('published', 0)->save();
    $this->refused('signed');
    $this->document->set('published', 1)->set('document_kind', 'other')->save();
    $this->refused('signed');
    $this->document->set('document_kind', 'sow')->setNewRevision(TRUE);
    $this->document->save();
    // The relationship remains pinned to the previous revision.
    $this->refused('signed');
  }

  /**
   * Current private-file access is independent from document approval.
   */
  public function testConversionPreparationPrivateFile(): void {
    $this->reachable = FALSE;
    $this->refused('private');
    $this->reachable = TRUE;
    $this->file->setTemporary();
    $this->file->save();
    $this->refused('private');
    $this->file->setPermanent();
    unlink('private://signed.txt');
    $this->file->save();
    $this->refused('bytes');
    $this->file->setFileUri('public://signed.txt');
    $this->file->save();
    $this->refused('private');
  }

  /**
   * A warm document cache cannot hide a subsequent stored withdrawal.
   */
  public function testConversionPreparationRefreshesDocument(): void {
    $this->container->get('entity_type.manager')->getStorage('entity_test_rev')->load($this->document->id());
    $definition = $this->document->getEntityType();
    foreach ([$definition->getBaseTable(), $definition->getRevisionTable()] as $table) {
      $this->container->get('database')->update($table)->fields(['published' => 0])
        ->condition('id', $this->document->id())->execute();
    }
    $this->refused('signed');
  }

  /**
   * Independent changes to identity/profile/document/file wait for completion.
   */
  public function testConversionPreparationIndependentWriter(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Independent writer timeout requires PostgreSQL.');
    }
    $tx = $db->startTransaction();
    $this->preparer()->prepare((int) $this->client->id(), (int) $this->document->id(), 'locked');
    Database::addConnectionInfo('preparation_competitor', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'preparation_competitor');
    try {
      $other->query("SET lock_timeout = '100ms'");
      foreach ([$this->client, $this->profile, $this->document, $this->file] as $entity) {
        $definition = $entity->getEntityType();
        $key = $definition->getKey('id');
        try {
          $other->update($definition->getBaseTable())->fields([$key => $entity->id()])->condition($key, $entity->id())->execute();
          $this->fail('Source changes must wait for conversion completion.');
        }
        catch (DatabaseExceptionWrapper $error) {
          $this->assertStringContainsString('lock timeout', $error->getMessage());
        }
      }
      $profileValues = $db->select('entity_test_rev', 'p')->fields('p')->condition('id', $this->profile->id())->execute()->fetchAssoc();
      unset($profileValues['id'], $profileValues['revision_id']);
      $profileValues['uuid'] = '11111111-2222-4333-8444-555555555555';
      foreach ([
        fn() => $other->insert('entity_test_rev')->fields($profileValues)->execute(),
        fn() => $other->update('users_field_data')->fields(['status' => 0])->condition('uid', $this->client->id())->execute(),
      ] as $write) {
        try {
          $write();
          $this->fail('Field withdrawal and duplicate-profile insertion must wait.');
        }
        catch (DatabaseExceptionWrapper $error) {
          $this->assertStringContainsString('lock timeout', $error->getMessage());
        }
      }
      IntakeTransaction::commit($tx);
      $this->assertSame(1, $other->update('users')->fields(['uid' => $this->client->id()])->condition('uid', $this->client->id())->execute());
      $this->assertSame(1, $other->update('users_field_data')->fields(['status' => 0])->condition('uid', $this->client->id())->execute());
      $other->insert('entity_test_rev')->fields($profileValues)->execute();
      $this->assertSame(2, (int) $other->select('entity_test_rev', 'p')->condition('type', 'client')->condition('user_id', $this->client->id())->countQuery()->execute()->fetchField());
    }
    finally {
      Database::closeConnection('default', 'preparation_competitor');
      Database::removeConnection('preparation_competitor');
    }
  }

  /**
   * An existing stale snapshot is refused before it can authorize issuance.
   */
  public function testConversionPreparationRejectsSnapshotIsolation(): void {
    $db = $this->container->get('database');
    if ($db->driver() === 'mysql') {
      $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    if ($db->driver() === 'pgsql') {
      $db->query('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $tx = $db->startTransaction();
    // Establish the caller snapshot before another connection withdraws access.
    $this->assertSame(1, (int) $db->select('users_field_data', 'u')->fields('u', ['status'])->condition('uid', $this->client->id())->execute()->fetchField());
    Database::addConnectionInfo('snapshot_writer', 'default', Database::getConnectionInfo()['default']);
    $other = Database::getConnection('default', 'snapshot_writer');
    try {
      $other->update('users_field_data')->fields(['status' => 0])->condition('uid', $this->client->id())->execute();
      try {
        $this->preparer()->prepare((int) $this->client->id(), (int) $this->document->id(), 'stale-snapshot');
        $this->fail('An earlier stale snapshot must not issue an account.');
      }
      catch (\LogicException $error) {
        $this->assertStringContainsString('before starting conversion', $error->getMessage());
      }
      $this->assertSame(0, (int) $db->select('preparation_issues')->countQuery()->execute()->fetchField());
    }
    finally {
      IntakeTransaction::rollBack($db, $tx);
      Database::closeConnection('default', 'snapshot_writer');
      Database::removeConnection('snapshot_writer');
      if ($db->driver() === 'mysql') {
        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE');
      }
      else {
        $db->query('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');
      }
    }
  }

  /**
   * A failed qualification rolls back and has no account issue receipt.
   */
  private function refused(string $message): void {
    $db = $this->container->get('database');
    $tx = $db->startTransaction();
    try {
      $this->preparer()->prepare((int) $this->client->id(), (int) $this->document->id(), 'request');
      $this->fail('Unqualified conversion must be refused.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString($message, $error->getMessage());
    }
    finally {
      IntakeTransaction::rollBack($db, $tx);
    }
    $this->assertSame(0, (int) $db->select('preparation_issues')->countQuery()->execute()->fetchField());
  }

  /**
   * Explicit installed schema and current identity, file and issuance ports.
   */
  private function preparer(): ConversionPreparation {
    return new ConversionPreparation($this->container->get('database'), $this->container->get('entity_type.manager'), [
      'identity_type' => 'user',
      'profile_type' => 'entity_test_rev',
      'profile_bundle' => 'client',
      'profile_owner_field' => 'user_id',
      'document_type' => 'entity_test_rev',
      'document_bundle' => 'agreement',
      'document_published_field' => 'published',
      'document_kind_field' => 'document_kind',
      'document_file_field' => 'document_file',
    ], fn(User $client): bool => $client->isActive(),
      fn(): array => $this->owned ? [[
        'target_id' => $this->document->id(),
        'target_revision_id' => $this->ownedRevision,
      ],
      ] : [],
      fn(): bool => $this->reachable,
      function (int $id, string $request): void {
        $this->container->get('database')->insert('preparation_issues')->fields([
          'profile_id' => $id,
          'request_key' => $request,
        ])->execute();
        if ($this->issueFails) {
          throw new \LogicException('Required issuance evidence failed.');
        }
      },
    );
  }

}
