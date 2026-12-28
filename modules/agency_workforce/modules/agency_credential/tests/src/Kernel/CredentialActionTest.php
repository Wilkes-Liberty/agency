<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_credential\Kernel;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_credential\Entity\Credential;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Credential actions: journey, denials, criteria, replay and rollback.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CredentialActionTest extends CredentialKernelTestBase {

  /**
   * Submit, verify, expire, renew and verify again keeps every record.
   */
  public function testJourneyKeepsHistory(): void {
    $commands = $this->container->get('agency_credential.commands');
    $reads = $this->container->get('agency_credential.reads');
    $this->assertSame('unknown', $reads->currentVerification(self::PERSON, $this->kind)['state']);

    $first = $commands->submitCredential($this->claim([
      'valid_until' => $this->now() + 3600,
    ]), 'journey-submit-1');
    $first_id = $first['receipt']['credential_id'];
    $this->assertSame('submitted', $first['receipt']['state']);
    $this->assertSame('pending', $reads->currentVerification(self::PERSON, $this->kind)['state']);

    $this->actAs($this->verifier);
    $commands->verifyCredential($first_id, $this->ruling(hash('sha256', 'evidence-v1')), 'journey-verify-1');
    $state = $reads->currentVerification(self::PERSON, $this->kind);
    $this->assertSame('verified', $state['state']);
    $this->assertSame($first_id, $state['credential_id']);

    // Past the window the claim reads expired before maintenance runs.
    $this->advance(7200);
    $this->assertSame('expired', $reads->currentVerification(self::PERSON, $this->kind)['state']);
    $this->actAs($this->maintainer);
    $expired = $commands->expireCredential($first_id, [], 'journey-expire-1');
    $this->assertSame('expired', $expired['receipt']['state']);

    $this->actAs($this->participant);
    $renewed = $commands->renewCredential($first_id, $this->renewal('evidence-v2'), 'journey-renew-1');
    $second_id = $renewed['receipt']['credential_id'];
    $this->assertNotSame($first_id, $second_id);
    $state = $reads->currentVerification(self::PERSON, $this->kind);
    $this->assertSame('pending', $state['state']);
    $this->assertSame($second_id, $state['credential_id']);

    $this->actAs($this->verifier);
    $commands->verifyCredential($second_id, $this->ruling(hash('sha256', 'evidence-v2')), 'journey-verify-2');
    $state = $reads->currentVerification(self::PERSON, $this->kind);
    $this->assertSame('verified', $state['state']);
    $this->assertSame($second_id, $state['credential_id']);

    // History: both claims and both decisions remain; the first claim kept
    // its submitted revision and gained an expired revision.
    $this->assertSame(2, $this->rowCount('agency_credential'));
    $this->assertSame(2, $this->rowCount('agency_credential_verification'));
    $old = $this->claimByUuid($first_id);
    $this->assertSame('expired', $old->scalar('status'));
    $new = $this->claimByUuid($second_id);
    $this->assertSame($first_id, $new->scalar('supersedes_uuid'));
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_credential');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $revisions = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('id', $old->id())
      ->sort('revision_id')
      ->execute();
    $statuses = [];
    foreach (array_keys($revisions) as $revision_id) {
      $statuses[] = $storage->loadRevision($revision_id)->get('status')->value;
    }
    $this->assertSame(['submitted', 'expired'], $statuses);
    $this->assertSame(5, $this->evidenceCount());
  }

  /**
   * Renewing a submitted claim supersedes it in a new revision.
   */
  public function testRenewSupersedesSubmittedClaim(): void {
    $commands = $this->container->get('agency_credential.commands');
    $first = $commands->submitCredential($this->claim(), 'supersede-submit');
    $first_id = $first['receipt']['credential_id'];
    $commands->renewCredential($first_id, $this->renewal('evidence-v2'), 'supersede-renew');
    $this->assertSame('superseded', $this->claimByUuid($first_id)->scalar('status'));
    // A second renewal of the replaced claim is refused.
    $this->assertRefusal('conflict', fn () => $commands->renewCredential(
      $first_id,
      $this->renewal('evidence-v3'),
      'supersede-renew-again',
    ));
    $this->assertSame(2, $this->rowCount('agency_credential'));
  }

  /**
   * A verifier who is the claim's person is refused.
   */
  public function testSubmitterCannotVerifyOwnClaim(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $commands->submitCredential($this->claim(), 'self-verify-submit');
    $this->bind([
      (int) $this->participant->id() => self::PERSON,
      (int) $this->verifier->id() => self::PERSON,
    ]);
    $this->actAs($this->verifier);
    $this->assertRefusal('self_verification_denied', fn () => $commands->verifyCredential(
      $claim['receipt']['credential_id'],
      $this->ruling(hash('sha256', 'evidence-v1')),
      'self-verify-key',
    ));
    $this->assertSame(0, $this->rowCount('agency_credential_verification'));
  }

  /**
   * The submitting account cannot verify even when granted and unbound.
   */
  public function testSubmittingAccountCannotVerify(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $commands->submitCredential($this->claim(), 'self-account-submit');
    $this->participant->addRole('credential_verifier');
    $this->participant->save();
    $this->assertRefusal('self_verification_denied', fn () => $commands->rejectCredential(
      $claim['receipt']['credential_id'],
      $this->ruling(hash('sha256', 'evidence-v1')),
      'self-account-key',
    ));
  }

  /**
   * A ruling on a digest that is not the claim's current evidence is refused.
   */
  public function testStaleDigestIsRefused(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $commands->submitCredential($this->claim(), 'stale-submit');
    $this->actAs($this->verifier);
    $this->assertRefusal('evidence_digest_stale', fn () => $commands->verifyCredential(
      $claim['receipt']['credential_id'],
      $this->ruling(hash('sha256', 'evidence-v0')),
      'stale-digest-key',
    ));
    $this->assertSame(0, $this->rowCount('agency_credential_verification'));
  }

  /**
   * A ruling against a claim whose evidence was replaced by renewal fails.
   */
  public function testRulingOnReplacedEvidenceIsRefused(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $commands->submitCredential($this->claim(), 'replaced-submit');
    $first_id = $claim['receipt']['credential_id'];
    $commands->renewCredential($first_id, $this->renewal('evidence-v2'), 'replaced-renew');
    $this->actAs($this->verifier);
    $this->assertRefusal('evidence_digest_stale', fn () => $commands->verifyCredential(
      $first_id,
      $this->ruling(hash('sha256', 'evidence-v1')),
      'replaced-verify',
    ));
    $this->assertSame(0, $this->rowCount('agency_credential_verification'));
  }

  /**
   * Verify, reject and expire need their explicit local grants.
   */
  public function testMissingPermissionIsForbidden(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $commands->submitCredential($this->claim(), 'grant-submit');
    $id = $claim['receipt']['credential_id'];
    $ruling = $this->ruling(hash('sha256', 'evidence-v1'));
    $this->actAs($this->otherParticipant);
    $this->assertRefusal('forbidden', fn () => $commands->verifyCredential($id, $ruling, 'grant-verify'));
    $this->assertRefusal('forbidden', fn () => $commands->rejectCredential($id, $ruling, 'grant-reject'));
    $this->actAs($this->verifier);
    $this->assertRefusal('forbidden', fn () => $commands->expireCredential($id, [], 'grant-expire'));
    $admin = User::load(1);
    $this->assertInstanceOf(User::class, $admin);
    $this->actAs($admin);
    $this->assertRefusal('forbidden', fn () => $commands->verifyCredential($id, $ruling, 'grant-admin'));
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertRefusal('forbidden', fn () => $commands->expireCredential($id, [], 'grant-anon'));
    $this->assertSame(0, $this->rowCount('agency_credential_verification'));
  }

  /**
   * A principal cannot submit or renew for another person's record.
   */
  public function testCrossPersonSubmitIsForbidden(): void {
    $commands = $this->container->get('agency_credential.commands');
    $this->assertRefusal('forbidden', fn () => $commands->submitCredential(
      $this->claim(['person_uuid' => self::OTHER_PERSON]),
      'cross-submit-key',
    ));
    $this->actAs($this->otherParticipant);
    $other = $commands->submitCredential(
      $this->claim(['person_uuid' => self::OTHER_PERSON]),
      'cross-own-submit',
    );
    $this->actAs($this->participant);
    $this->assertRefusal('not_found', fn () => $commands->renewCredential(
      $other['receipt']['credential_id'],
      $this->renewal('evidence-v2'),
      'cross-renew-key',
    ));
    $this->assertSame(1, $this->rowCount('agency_credential'));
  }

  /**
   * An account without a host person binding cannot submit.
   */
  public function testUnboundAccountIsForbidden(): void {
    $this->bind([]);
    $this->assertRefusal('forbidden', fn () => $this->container
      ->get('agency_credential.commands')
      ->submitCredential($this->claim(), 'unbound-key'));
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertRefusal('forbidden', fn () => $this->container
      ->get('agency_credential.commands')
      ->submitCredential($this->claim(), 'anonymous-key'));
    $this->assertSame(0, $this->rowCount('agency_credential'));
  }

  /**
   * Evidence must be a File Gate reference; bytes and URLs are refused.
   */
  public function testEvidenceMustBeReference(): void {
    $commands = $this->container->get('agency_credential.commands');
    foreach ([
      'data-uri' => ['evidence_reference' => 'data:application/pdf;base64,AAAA'],
      'remote' => ['evidence_reference' => 'https://example.com/file.pdf'],
      'not-uuid' => ['evidence_reference' => 'file-1'],
      'both' => ['authoritative_reference' => 'example-registry:answer-1'],
      'neither' => ['evidence_reference' => ''],
      'bad-digest' => ['evidence_digest' => 'abc'],
    ] as $case => $override) {
      $this->assertRefusal('invalid', fn () => $commands->submitCredential(
        $this->claim($override),
        'evidence-ref-' . $case,
      ));
    }
    $bytes = $this->claim() + ['file' => 'AAAA'];
    $this->assertRefusal('invalid', fn () => $commands->submitCredential($bytes, 'evidence-ref-bytes'));
    $this->assertSame(0, $this->rowCount('agency_credential'));
  }

  /**
   * A clearance is recorded only as a reference to an authoritative answer.
   */
  public function testClearanceIsAnAuthoritativeReference(): void {
    $result = $this->container->get('agency_credential.commands')
      ->submitCredential($this->claim([
        'evidence_reference' => '',
        'authoritative_reference' => 'example-registry:answer-1',
      ]), 'clearance-key');
    $claim = $this->claimByUuid($result['receipt']['credential_id']);
    $this->assertSame('', $claim->scalar('evidence_reference'));
    $this->assertSame('example-registry:answer-1', $claim->scalar('authoritative_reference'));
  }

  /**
   * Kinds come from the credential kind vocabulary only.
   */
  public function testKindMustBePublishedVocabularyTerm(): void {
    $commands = $this->container->get('agency_credential.commands');
    Vocabulary::create(['vid' => 'example_tags', 'name' => 'Example tags'])->save();
    $other = Term::create(['vid' => 'example_tags', 'name' => 'Example tag']);
    $other->save();
    $hidden = Term::create([
      'vid' => 'agency_credential_kind',
      'name' => 'Example retired kind',
      'status' => 0,
    ]);
    $hidden->save();
    foreach ([
      'free-text' => 'license',
      'other-vocabulary' => (int) $other->id(),
      'unpublished' => (int) $hidden->id(),
      'missing' => 999999,
    ] as $case => $kind) {
      $this->assertRefusal('invalid', fn () => $commands->submitCredential(
        $this->claim(['kind' => $kind]),
        'kind-' . $case,
      ));
    }
    $this->assertSame(0, $this->rowCount('agency_credential'));
  }

  /**
   * An authoritative-only kind refuses File Gate evidence on submit and renew.
   */
  public function testAuthoritativeOnlyKindRefusesEvidenceReference(): void {
    $commands = $this->container->get('agency_credential.commands');
    $clearance = Term::create([
      'vid' => 'agency_credential_kind',
      'name' => 'Example clearance',
      'agency_authoritative_only' => TRUE,
    ]);
    $clearance->save();
    $kind = (int) $clearance->id();
    $this->assertRefusal('authoritative_reference_required', fn () => $commands->submitCredential(
      $this->claim(['kind' => $kind]),
      'clearance-file-submit',
    ));
    $this->assertSame(0, $this->rowCount('agency_credential'));
    $answer = [
      'kind' => $kind,
      'evidence_reference' => '',
      'authoritative_reference' => 'example-registry:answer-1',
    ];
    $claim = $commands->submitCredential($this->claim($answer), 'clearance-answer-submit');
    $this->assertSame('submitted', $claim['receipt']['state']);
    $this->assertRefusal('authoritative_reference_required', fn () => $commands->renewCredential(
      $claim['receipt']['credential_id'],
      $this->renewal('evidence-v2'),
      'clearance-file-renew',
    ));
    $this->assertSame(1, $this->rowCount('agency_credential'));
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * A second current claim of the same kind must go through renewal.
   */
  public function testSecondSubmitOfSameKindConflicts(): void {
    $commands = $this->container->get('agency_credential.commands');
    $commands->submitCredential($this->claim(), 'second-submit-1');
    $this->assertRefusal('conflict', fn () => $commands->submitCredential(
      $this->claim(['evidence_digest' => hash('sha256', 'evidence-other')]),
      'second-submit-2',
    ));
    $this->assertSame(1, $this->rowCount('agency_credential'));
  }

  /**
   * A writer whose claim was replaced after it read the claim is refused.
   *
   * The fence row moving to another claim stands in for a concurrent
   * renewal that committed between this writer's read and its write.
   */
  public function testConcurrentWriterLosesTheFence(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $commands->submitCredential($this->claim(), 'fence-submit');
    $this->container->get('database')->update('agency_credential_head')
      ->fields(['credential_uuid' => '00000000-0000-4000-8000-00000000dead'])
      ->execute();
    $this->assertRefusal('conflict', fn () => $commands->renewCredential(
      $claim['receipt']['credential_id'],
      $this->renewal('evidence-v2'),
      'fence-renew',
    ));
    $this->actAs($this->verifier);
    $this->assertRefusal('conflict', fn () => $commands->verifyCredential(
      $claim['receipt']['credential_id'],
      $this->ruling(hash('sha256', 'evidence-v1')),
      'fence-verify',
    ));
    $this->assertSame(1, $this->rowCount('agency_credential'));
    $this->assertSame(0, $this->rowCount('agency_credential_verification'));
    $this->assertSame(1, $this->evidenceCount());
  }

  /**
   * The same key and payload returns the first receipt without a new write.
   */
  public function testReplayReturnsOriginalReceipt(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $this->claim();
    $first = $commands->submitCredential($claim, 'replay-submit');
    $this->advance(1);
    $second = $commands->submitCredential($claim, 'replay-submit');
    $this->assertSame($first, $second);
    $this->actAs($this->verifier);
    $ruling = $this->ruling(hash('sha256', 'evidence-v1'));
    $id = $first['receipt']['credential_id'];
    $verified = $commands->verifyCredential($id, $ruling, 'replay-verify');
    $this->assertSame($verified, $commands->verifyCredential($id, $ruling, 'replay-verify'));
    $this->assertSame(1, $this->rowCount('agency_credential'));
    $this->assertSame(1, $this->rowCount('agency_credential_verification'));
    $this->assertSame(2, $this->evidenceCount());
  }

  /**
   * The same key with a different payload is refused.
   */
  public function testReplayWithDifferentPayloadIsRefused(): void {
    $commands = $this->container->get('agency_credential.commands');
    $commands->submitCredential($this->claim(), 'drift-submit');
    $this->assertRefusal('invalid', fn () => $commands->submitCredential(
      $this->claim(['scope' => 'Another example region']),
      'drift-submit',
    ));
    $this->assertSame(1, $this->rowCount('agency_credential'));
  }

  /**
   * Request-shape refusals: tenant, deadline, key and unknown fields.
   */
  public function testRequestShapeRefusals(): void {
    $commands = $this->container->get('agency_credential.commands');
    $this->assertRefusal('forbidden', fn () => $commands->submitCredential(
      $this->claim(['tenant' => 'other']),
      'shape-tenant',
    ));
    $this->assertRefusal('timeout', fn () => $commands->submitCredential(
      $this->claim(['not_after' => $this->now() - 1]),
      'shape-timeout',
    ));
    $this->assertRefusal('invalid', fn () => $commands->submitCredential($this->claim(), 'short'));
    $this->assertRefusal('invalid', fn () => $commands->submitCredential(
      $this->claim(['valid_until' => $this->now() - 10]),
      'shape-past-window',
    ));
    $this->assertSame(0, $this->rowCount('agency_credential'));
  }

  /**
   * Expiry is refused while the validity window is still open.
   */
  public function testExpireBeforeWindowEndsConflicts(): void {
    $commands = $this->container->get('agency_credential.commands');
    $claim = $commands->submitCredential($this->claim(), 'early-submit');
    $this->actAs($this->maintainer);
    $this->assertRefusal('conflict', fn () => $commands->expireCredential(
      $claim['receipt']['credential_id'],
      [],
      'early-expire',
    ));
    $this->assertSame('submitted', $this->claimByUuid($claim['receipt']['credential_id'])->scalar('status'));
  }

  /**
   * A rejection is the current state until a later decision replaces it.
   */
  public function testRejectionIsAppendOnly(): void {
    $commands = $this->container->get('agency_credential.commands');
    $reads = $this->container->get('agency_credential.reads');
    $claim = $commands->submitCredential($this->claim(), 'reject-submit');
    $id = $claim['receipt']['credential_id'];
    $this->actAs($this->verifier);
    $ruling = $this->ruling(hash('sha256', 'evidence-v1'));
    $commands->rejectCredential($id, $ruling, 'reject-1');
    $this->assertSame('rejected', $reads->currentVerification(self::PERSON, $this->kind)['state']);
    $this->advance(10);
    $commands->verifyCredential($id, $ruling, 'reject-then-verify');
    $this->assertSame('verified', $reads->currentVerification(self::PERSON, $this->kind)['state']);
    $this->assertSame(2, $this->rowCount('agency_credential_verification'));
  }

  /**
   * A locked read sees a rejection another connection committed meanwhile.
   *
   * Failure mode: assignment acceptance reads a verified credential from a
   * snapshot taken earlier in its transaction and accepts, although a
   * rejection had already committed. Outside a transaction the locked read
   * is refused. The concurrent case runs on MySQL and PostgreSQL; on MySQL
   * it also proves the plain read would have missed the rejection.
   */
  public function testLockedReadSeesCommittedRejection(): void {
    $commands = $this->container->get('agency_credential.commands');
    $reads = $this->container->get('agency_credential.reads');
    $claim = $commands->submitCredential($this->claim(), 'locked-submit');
    $id = $claim['receipt']['credential_id'];
    $this->actAs($this->verifier);
    $ruling = $this->ruling(hash('sha256', 'evidence-v1'));
    $commands->verifyCredential($id, $ruling, 'locked-verify');
    try {
      $reads->currentVerification(self::PERSON, $this->kind, TRUE);
      $this->fail('A locked read outside a transaction must be refused.');
    }
    catch (\LogicException) {
    }
    $db = $this->container->get('database');
    $transaction = $db->startTransaction();
    $this->assertSame('verified', $reads->currentVerification(self::PERSON, $this->kind, TRUE)['state']);
    TransactionScope::commit($transaction);
    // A second connection needs a server database. SQLite lanes stop here.
    if (!in_array($db->driver(), ['mysql', 'pgsql'], TRUE)) {
      return;
    }
    $snapshot = $db->driver() === 'mysql';
    if ($snapshot) {
      $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    Database::addConnectionInfo('credential_reject_race', 'default', $db->getConnectionOptions());
    $other = Database::getConnection('default', 'credential_reject_race');
    $transaction = $db->startTransaction();
    try {
      // The caller's snapshot is taken while the claim reads verified.
      $this->assertSame('verified', $reads->currentVerification(self::PERSON, $this->kind)['state']);
      $other->insert('agency_credential_verification')->fields([
        'uuid' => '00000000-0000-4000-8000-0000000000d9',
        'credential_uuid' => $id,
        'decision' => 'rejected',
        'source' => 'issuer_registry',
        'verifier_uid' => $this->verifier->id(),
        'scope' => 'Example region',
        'evidence_digest' => hash('sha256', 'evidence-v1'),
        'effective_at' => $this->now(),
        'created' => $this->now(),
      ])->execute();
      if ($snapshot) {
        // Repeatable read keeps the earlier snapshot for a plain read.
        $this->assertSame('verified', $reads->currentVerification(self::PERSON, $this->kind)['state']);
      }
      $this->assertSame('rejected', $reads->currentVerification(self::PERSON, $this->kind, TRUE)['state']);
    }
    finally {
      TransactionScope::commit($transaction);
      Database::closeConnection('default', 'credential_reject_race');
      Database::removeConnection('credential_reject_race');
    }
  }

  /**
   * An evidence outbox failure rolls back the claim and the fence.
   */
  public function testEvidenceFailureRollsBackTheWrite(): void {
    $schema = $this->container->get('database')->schema();
    $schema->renameTable('agency_credential_outbox', 'agency_credential_outbox_hidden');
    try {
      $this->assertRefusal('failed', fn () => $this->container
        ->get('agency_credential.commands')
        ->submitCredential($this->claim(), 'rollback-key'));
    }
    finally {
      $schema->renameTable('agency_credential_outbox_hidden', 'agency_credential_outbox');
    }
    $this->assertSame(0, $this->rowCount('agency_credential'));
    $head = $this->container->get('database')
      ->select('agency_credential_head', 'h')
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, (int) $head);
    // The same key succeeds once evidence can be stored again.
    $result = $this->container->get('agency_credential.commands')
      ->submitCredential($this->claim(), 'rollback-key');
    $this->assertSame('submitted', $result['receipt']['state']);
  }

  /**
   * Evidence metadata carries only the allowlisted fields.
   */
  public function testEvidenceIsMinimized(): void {
    $this->container->get('agency_credential.commands')
      ->submitCredential($this->claim(), 'minimized-key');
    $row = $this->container->get('database')
      ->select('agency_credential_outbox', 'o')
      ->fields('o')
      ->execute()
      ->fetchAssoc();
    $metadata = json_decode($row['metadata'], TRUE, 16, JSON_THROW_ON_ERROR);
    $this->assertSame([
      'event_id',
      'entity_type',
      'entity_uuid',
      'revision_id',
      'operation',
      'actor_hash',
      'state',
      'effective_at',
    ], array_keys($metadata));
    $encoded = $row['metadata'];
    foreach ([self::EVIDENCE, self::PERSON, 'Example licensing board', 'Example region'] as $private) {
      $this->assertStringNotContainsString($private, $encoded);
    }
  }

  /**
   * Builds a renewal payload for a new evidence version.
   *
   * @return array<string, mixed>
   *   Renew input.
   */
  private function renewal(string $version): array {
    $claim = $this->claim([
      'evidence_digest' => hash('sha256', $version),
      'valid_from' => $this->now(),
      'valid_until' => $this->now() + 86400 * 365,
    ]);
    unset($claim['person_uuid'], $claim['kind']);
    return $claim;
  }

  /**
   * Loads a claim by UUID.
   */
  private function claimByUuid(string $uuid): Credential {
    $storage = $this->container->get('entity_type.manager')->getStorage('agency_credential');
    $storage->resetCache();
    $loaded = $storage->loadByProperties(['uuid' => $uuid]);
    $claim = reset($loaded);
    $this->assertInstanceOf(Credential::class, $claim);
    return $claim;
  }

  /**
   * Current synthetic time.
   */
  private function now(): int {
    return (int) $this->container->get('datetime.time')->getCurrentTime();
  }

}
