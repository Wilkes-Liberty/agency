<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\agency_commercial\SignedBillingEvidence;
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
 * Qualifies signed commercial evidence against real entities and private bytes.
 *
 * Failure modes: missing transaction, disabled policy, changed won source or
 * identity, ambiguous/incomplete profile, retired or mismatched account,
 * unowned/stale/unpublished/wrong-kind document, inaccessible/temporary/public
 * or missing bytes, stale cached entities, and independent writer contention.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialBillingEvidenceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'file', 'entity_test', 'agency',
    'agency_commercial', 'agency_conversion_test', 'agency_billing_evidence_test',
  ];

  /**
   * Synthetic installed identity.
   */
  private User $client;
  /**
   * Current commercial profile.
   */
  private EntityTestRev $profile;
  /**
   * Existing revisioned agreement.
   */
  private EntityTestRev $document;
  /**
   * Won commercial source.
   */
  private EntityTestRev $opportunity;
  /**
   * Private permanent evidence.
   */
  private File $file;
  /**
   * Current identity adapter result.
   */
  private bool $eligible = TRUE;
  /**
   * Current private-file adapter result.
   */
  private bool $reachable = TRUE;

  /**
   * Independent current staff access to private evidence.
   */
  private bool $staffReachable = TRUE;
  /**
   * Current relationship adapter result.
   */
  private bool $owned = TRUE;
  /**
   * Explicit document-field mapping for native reference qualification.
   */
  private bool $nativeReferences = FALSE;
  /**
   * Current configured review policy.
   */
  private array $policy = ['enabled' => TRUE, 'policy_version' => 'synthetic-v1'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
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
    $this->opportunity = EntityTestRev::create([
      'stage' => 'won',
      'won_client' => $this->client->id(),
      'won_client_uuid' => $this->client->uuid(),
      'sow_document' => $this->document->id(),
      'sow_revision' => $this->document->getRevisionId(),
    ]);
    $this->opportunity->save();
    $db = $this->container->get('database');
    $db->schema()->createTable('evidence_accounts', [
      'fields' => [
        'profile_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'canonical_number' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'retired_at' => ['type' => 'int'],
      ],
      'primary key' => ['profile_uuid'],
    ]);
    $db->insert('evidence_accounts')->fields(['profile_uuid' => $this->profile->uuid(), 'canonical_number' => 'AC-001'])->execute();
  }

  /**
   * A stable digest binds existing revisions, policy and actual private bytes.
   */
  public function testSignedEvidenceDigestAndBytes(): void {
    $facts = $this->facts();
    $expected = hash('sha256', serialize([
      $this->policy, $this->profile->uuid(), $this->profile->getRevisionId(),
      $this->opportunity->uuid(), $this->opportunity->getRevisionId(),
      $this->document->uuid(), $this->document->getRevisionId(),
      $this->file->uuid(), $this->file->getFileUri(), $this->file->getSize(),
      $this->file->getChangedTime(), hash_file('sha256', 'private://signed.txt'),
    ]));
    $this->assertSame($expected, $facts['token']);
    $this->assertSame('AC-001', $facts['account_number']);
    $this->assertSame($facts, $this->facts());
    file_put_contents('private://signed.txt', 'Changed agreement bytes');
    $this->assertNotSame($facts['token'], $this->facts()['token']);
    unlink('private://signed.txt');
    $this->refused('bytes');
  }

  /**
   * Mapped references preserve evidence and refuse numeric-ID substitutions.
   */
  public function testNativeDocumentReferences(): void {
    $reference = [
      'target_type' => 'entity_test_rev',
      'target_id' => $this->document->id(),
      'target_uuid' => $this->document->uuid(),
    ];
    $this->opportunity->set('native_document', $reference)
      ->set('native_revision', $this->document->getRevisionId())->save();
    $source = $this->facts();
    $this->nativeReferences = TRUE;
    $this->assertSame($source, $this->facts());
    foreach (['target_type' => 'user', 'target_uuid' => $this->client->uuid()] as $key => $value) {
      $this->opportunity->set('native_document', array_replace($reference, [$key => $value]))->save();
      $this->refused('document reference');
    }
    $this->opportunity->set('native_document', $reference)
      ->set('native_revision', 0)->save();
    $this->refused('client-owned');
    $this->opportunity->set('native_revision', $this->document->getRevisionId())
      ->set('won_client_uuid', $this->document->uuid())->save();
    $this->refused('identity reference');
    $this->opportunity->set('won_client_uuid', NULL)->save();
    $this->refused('identity reference');
  }

  /**
   * Reads require caller-held locks and current policy/identity, not caches.
   */
  public function testSignedEvidenceTransactionPolicyAndIdentity(): void {
    try {
      $this->reader()->facts((int) $this->profile->id(), (int) $this->opportunity->id(), TRUE);
      $this->fail('Unlocked evidence must be refused.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('transaction', $error->getMessage());
    }
    $this->policy['enabled'] = FALSE;
    $this->refused('policy');
    $this->policy['enabled'] = TRUE;
    $this->eligible = FALSE;
    $this->refused('identity');
    $this->eligible = TRUE;
    $this->opportunity->set('stage', 'sow')->save();
    $this->refused('won');
  }

  /**
   * Conflicting profiles, missing facts and retired accounts cannot qualify.
   */
  public function testSignedEvidenceProfileAndAccount(): void {
    $this->profile->set('legal_name', '')->save();
    $this->refused('facts');
    $this->profile->set('legal_name', 'Restored')->save();
    $this->container->get('database')->update('evidence_accounts')->fields(['retired_at' => 1])->execute();
    $this->refused('reconciliation');
    $this->container->get('database')->update('evidence_accounts')->fields([
      'retired_at' => NULL,
      'canonical_number' => 'OTHER',
    ])->execute();
    $this->refused('reconciliation');
    $this->container->get('database')->update('evidence_accounts')->fields(['canonical_number' => 'AC-001'])->execute();
    $other = EntityTestRev::create(['type' => 'client', 'user_id' => $this->client->id()]);
    $other->save();
    $this->refused('ambiguous');
  }

  /**
   * Exact owned revision, publication and agreement kind are all mandatory.
   */
  public function testSignedEvidenceDocumentOwnershipAndRevision(): void {
    $this->owned = FALSE;
    $this->refused('client-owned');
    $this->owned = TRUE;
    $this->document->set('published', 0)->save();
    $this->refused('client-owned');
    $this->document->set('published', 1)->set('document_kind', 'other')->save();
    $this->refused('client-owned');
    $this->document->set('document_kind', 'sow')->setNewRevision(TRUE);
    $this->document->save();
    $this->refused('client-owned');
  }

  /**
   * Private-file policy remains a current host adapter for both call paths.
   */
  public function testSignedEvidenceFileAccessAndPersistence(): void {
    $this->reachable = FALSE;
    $this->refused('File');
    $this->reachable = TRUE;
    $this->file->setTemporary();
    $this->file->save();
    $this->refused('File');
    $this->file->setPermanent();
    $this->file->setFileUri('public://signed.txt');
    $this->file->save();
    $this->refused('File');
  }

  /**
   * Machine recheck uses client authority without impersonating staff.
   */
  public function testSignedEvidenceMachineAccess(): void {
    $this->staffReachable = FALSE;
    $this->refused('File');
    $this->assertSame('AC-001', $this->facts(FALSE)['account_number']);
    $this->reachable = FALSE;
    try {
      $this->facts(FALSE);
      $this->fail('Machine access still requires client reach.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString('File', $error->getMessage());
    }
  }

  /**
   * A cached won record cannot hide a current database stage change.
   */
  public function testSignedEvidenceRefreshesLockedEntities(): void {
    $this->facts();
    $definition = $this->opportunity->getEntityType();
    foreach ([$definition->getBaseTable(), $definition->getRevisionTable()] as $table) {
      $this->container->get('database')->update($table)
        ->fields(['stage' => 'sow'])->condition('id', $this->opportunity->id())->execute();
    }
    $this->refused('won');
  }

  /**
   * Source row locks exclude an independent writer until caller completion.
   */
  public function testSignedEvidenceIndependentWriter(): void {
    $db = $this->container->get('database');
    if ($db->driver() !== 'pgsql') {
      $this->markTestSkipped('Independent writer timeout requires PostgreSQL.');
    }
    $transaction = $db->startTransaction();
    $this->reader()->facts((int) $this->profile->id(), (int) $this->opportunity->id(), FALSE);
    $options = Database::getConnectionInfo()['default'];
    Database::addConnectionInfo('evidence_competitor', 'default', $options);
    $other = Database::getConnection('default', 'evidence_competitor');
    try {
      $other->query("SET lock_timeout = '100ms'");
      try {
        $other->update($this->opportunity->getEntityType()->getBaseTable())
          ->fields(['stage' => 'sow'])->condition('id', $this->opportunity->id())->execute();
        $this->fail('Competing source writer must block.');
      }
      catch (DatabaseExceptionWrapper $error) {
        $this->assertStringContainsString('lock timeout', $error->getMessage());
      }
      IntakeTransaction::commit($transaction);
      $this->assertSame(1, $other->update($this->opportunity->getEntityType()->getBaseTable())
        ->fields(['stage' => 'sow'])->condition('id', $this->opportunity->id())->execute());
    }
    finally {
      Database::closeConnection('default', 'evidence_competitor');
      Database::removeConnection('evidence_competitor');
    }
  }

  /**
   * Reads in the caller transaction used by review and instruction creation.
   */
  private function facts(bool $staff = TRUE): array {
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    try {
      $facts = $this->reader()->facts((int) $this->profile->id(), (int) $this->opportunity->id(), $staff);
      IntakeTransaction::commit($transaction);
      return $facts;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($db, $transaction);
      throw $error;
    }
  }

  /**
   * Asserts the business refusal instead of accepting unrelated fixture errors.
   */
  private function refused(string $message): void {
    try {
      $this->facts();
      $this->fail('Unqualified evidence must be refused.');
    }
    catch (\LogicException $error) {
      $this->assertStringContainsString($message, $error->getMessage());
    }
  }

  /**
   * Maps synthetic storage and current independent authority adapters.
   */
  private function reader(): SignedBillingEvidence {
    return new SignedBillingEvidence($this->container->get('database'), $this->container->get('entity_type.manager'), [
      'opportunity_type' => 'entity_test_rev',
      'identity_type' => 'user',
      'profile_type' => 'entity_test_rev',
      'profile_bundle' => 'client',
      'profile_owner_field' => 'user_id',
      'account_field' => 'account_number',
      'registry_table' => 'evidence_accounts',
      'document_type' => 'entity_test_rev',
      'document_bundle' => 'agreement',
      'document_published_field' => 'published',
      'document_kind_field' => 'document_kind',
      'document_file_field' => 'document_file',
      'tax_field' => 'tax_id',
      'po_field' => 'po_number',
    ] + ($this->nativeReferences ? [
      'opportunity_document_field' => 'native_document',
      'opportunity_document_revision_field' => 'native_revision',
    ] : []), ['account_number', 'legal_name'], fn(): array => $this->policy,
      fn(): bool => $this->eligible,
      fn(): array => $this->owned ? [[
        'target_id' => $this->document->id(),
        'target_revision_id' => $this->document->getRevisionId(),
      ],
      ] : [],
      fn($file, $client, bool $staff): bool => $this->reachable && (!$staff || $this->staffReachable),
    );
  }

}
