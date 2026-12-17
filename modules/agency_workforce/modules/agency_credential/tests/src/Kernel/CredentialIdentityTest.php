<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\agency_credential\Entity\Credential;
use Drupal\agency_credential\Entity\CredentialVerification;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\RevisionableStorageInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Identifiers are preserved, occupied values refused, history kept.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CredentialIdentityTest extends CredentialKernelTestBase {

  /**
   * Restore keeps the identifiers and contents of a historical claim.
   */
  public function testExplicitIdentifiersArePreserved(): void {
    $uuid = '00000000-0000-4000-8000-000000000017';
    $claim = $this->claimRecord([
      'id' => 17,
      'uuid' => $uuid,
      'created' => 1700000000,
      'changed' => 1700000001,
      'owner_uid' => 9,
      'revision_created' => 1700000002,
    ]);
    $claim->enforceIsNew(TRUE);
    $claim->isDefaultRevision(TRUE);
    $claim->setNewRevision(FALSE);
    $claim->set('revision_id', 42);
    $claim->setSyncing(TRUE);
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_credential');
    $storage->restore($claim);
    $storage->resetCache([17]);
    $loaded = $storage->load(17);
    $this->assertInstanceOf(Credential::class, $loaded);
    $this->assertSame($uuid, $loaded->uuid());
    $this->assertSame(42, (int) $loaded->getRevisionId());
    $this->assertSame(1700000000, $loaded->integer('created'));
    $this->assertSame(1700000001, $loaded->integer('changed'));
    $this->assertSame(9, $loaded->integer('owner_uid'));
    $this->assertSame(1700000002, $loaded->integer('revision_created'));
    $this->assertSame(self::PERSON, $loaded->scalar('person_uuid'));
    $this->assertSame($this->kind, $loaded->integer('kind'));
  }

  /**
   * An occupied integer id is refused instead of being reused.
   */
  public function testOccupiedIdIsRefused(): void {
    $first = $this->claimRecord([
      'id' => 5,
      'uuid' => '00000000-0000-4000-8000-000000000005',
    ]);
    $first->enforceIsNew(TRUE);
    $first->save();
    $second = $this->claimRecord([
      'id' => 5,
      'uuid' => '00000000-0000-4000-8000-000000000006',
    ]);
    $second->enforceIsNew(TRUE);
    $this->assertStorageRefusal('collision', fn () => $second->save());
  }

  /**
   * An occupied UUID is refused instead of being reused.
   */
  public function testOccupiedUuidIsRefused(): void {
    $uuid = '00000000-0000-4000-8000-000000000007';
    $this->claimRecord(['uuid' => $uuid])->save();
    $second = $this->claimRecord(['uuid' => $uuid]);
    $second->enforceIsNew(TRUE);
    $this->assertStorageRefusal('collision', fn () => $second->save());
  }

  /**
   * An occupied revision id is refused on restore.
   */
  public function testOccupiedRevisionIdIsRefused(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_credential');
    foreach ([8 => '00000000-0000-4000-8000-000000000008', 9 => '00000000-0000-4000-8000-000000000009'] as $id => $uuid) {
      $claim = $this->claimRecord(['id' => $id, 'uuid' => $uuid]);
      $claim->enforceIsNew(TRUE);
      $claim->isDefaultRevision(TRUE);
      $claim->setNewRevision(FALSE);
      $claim->set('revision_id', 80);
      $claim->setSyncing(TRUE);
      if ($id === 8) {
        $storage->restore($claim);
        continue;
      }
      $this->assertStorageRefusal('collision', fn () => $storage->restore($claim));
    }
    $this->assertNull($storage->load(9));
  }

  /**
   * A claim edit that would overwrite its current revision is refused.
   */
  public function testClaimOverwriteIsRefused(): void {
    $claim = $this->claimRecord();
    $claim->save();
    $claim->set('status', 'expired');
    $claim->setNewRevision(FALSE);
    $this->assertStorageRefusal('history', fn () => $claim->save());
    $claim->setNewRevision(FALSE);
    $claim->setSyncing(TRUE);
    $this->assertStorageRefusal('history', fn () => $claim->save());
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_credential');
    $fresh = $storage->loadUnchanged($claim->id());
    $this->assertInstanceOf(Credential::class, $fresh);
    $this->assertSame('submitted', $fresh->scalar('status'));
  }

  /**
   * Verification decisions are never edited or deleted.
   */
  public function testVerificationIsAppendOnly(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('agency_credential_verification');
    $decision = $storage->create([
      'credential_uuid' => '00000000-0000-4000-8000-000000000011',
      'decision' => 'verified',
      'source' => 'issuer_registry',
      'verifier_uid' => $this->verifier->id(),
      'scope' => 'Example region',
      'evidence_digest' => hash('sha256', 'evidence-v1'),
      'effective_at' => 1700000000,
    ]);
    $this->assertInstanceOf(CredentialVerification::class, $decision);
    $decision->save();
    $decision->set('decision', 'rejected');
    $this->assertStorageRefusal('history', fn () => $decision->save());
    $this->assertStorageRefusal('history', fn () => $storage->delete([$decision]));
    $fresh = $storage->loadUnchanged($decision->id());
    $this->assertInstanceOf(CredentialVerification::class, $fresh);
    $this->assertSame('verified', $fresh->scalar('decision'));
  }

  /**
   * Claims and their revisions cannot be deleted.
   */
  public function testClaimHistoryCannotBeDeleted(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_credential');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $claim = $this->claimRecord();
    $claim->save();
    $first_revision = (int) $claim->getRevisionId();
    $claim->setNewRevision(TRUE);
    $claim->set('status', 'expired');
    $claim->save();
    $this->assertStorageRefusal('history', fn () => $storage->delete([$claim]));
    $this->assertStorageRefusal('history', fn () => $storage->deleteRevision($first_revision));
    $this->assertNotNull($storage->loadRevision($first_revision));
  }

  /**
   * Builds an unsaved synthetic claim.
   *
   * @param array<string, mixed> $overrides
   *   Field values.
   */
  private function claimRecord(array $overrides = []): Credential {
    $claim = $this->container->get('entity_type.manager')
      ->getStorage('agency_credential')
      ->create($overrides + [
        'person_uuid' => self::PERSON,
        'kind' => $this->kind,
        'issuer' => 'Example licensing board',
        'scope' => 'Example region',
        'valid_from' => 1700000000,
        'valid_until' => 0,
        'evidence_reference' => self::EVIDENCE,
        'evidence_digest' => hash('sha256', 'evidence-v1'),
        'authoritative_reference' => '',
        'supersedes_uuid' => '',
        'status' => 'submitted',
        'owner_uid' => (int) $this->participant->id(),
      ]);
    $this->assertInstanceOf(Credential::class, $claim);
    return $claim;
  }

  /**
   * Asserts a storage call refuses with the given message.
   */
  private function assertStorageRefusal(string $message, callable $call): void {
    try {
      $call();
      $this->fail('Storage must refuse with ' . $message . '.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame($message, $exception->getMessage());
    }
  }

}
