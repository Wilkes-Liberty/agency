<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_engagement\ClientAccess\ProfileReplacementJournal;
use Drupal\agency_engagement\ClientAccess\RequestJournal;
use Drupal\agency_engagement\ClientAccess\ApprovalJournal;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Terminal replacement refusals, callback drift and atomic history.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class ClientProfileReplacementJournalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'encrypt', 'audit_chain', 'agency', 'agency_engagement'];

  /**
   * Installed synthetic storage.
   */
  private array $tables = [];

  /**
   * Current operator and adversarial callback controls.
   */
  private int $actor = 7;

  /**
   * Replacement Profile revision.
   */
  private int $revision = 2;

  /**
   * Fault applied during required evidence persistence.
   */
  private string $fault = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $id = ['type' => 'varchar', 'length' => 128, 'not null' => TRUE];
    $int = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    $text = ['type' => 'text', 'not null' => TRUE];
    $schemas = [
      'request' => [
        'id' => $id,
        'state' => $id,
        'revision' => $int,
        'uid' => $int,
        'profile_id' => $int,
        'payload' => $text,
        'digest' => $id,
        'key_hash' => $id,
        'requester' => $int,
      ],
      'grant' => [
        'id' => $id,
        'request_id' => $id,
        'state' => $id,
        'uid' => $int,
        'profile_id' => $int,
        'simulation' => $int,
        'audit_pending' => $int,
        'version' => $int,
      ],
      'identity' => [
        'id' => $id,
        'uid' => $int,
        'issuer' => $id,
        'subject' => $id,
        'verified' => $int,
        'simulation' => $int,
      ],
      'generation' => ['id' => $id, 'request_id' => $id, 'state' => $id],
      'notification' => ['id' => $id, 'generation_id' => $id, 'state' => $id],
      'context_history' => [
        'id' => $id,
        'request_id' => $id,
        'revision' => $int,
        'previous_request' => $text,
        'previous_grant' => $text,
        'new_digest' => $id,
        'profile_id' => $int,
        'profile_revision' => $int,
        'actor' => $int,
        'created' => $int,
      ],
      'operation' => [
        'id' => $id,
        'request_id' => $id,
        'state' => $id,
        'fence' => $int,
        'lease_until' => $int,
        'executor' => $int,
      ],
      'approval' => [
        'id' => $id,
        'request_id' => $id,
        'digest' => $id,
        'revision' => $int,
        'approver' => $int,
        'expires' => $int,
        'policy' => $id,
      ],
      'outbox' => ['id' => $id, 'request_id' => $id, 'kind' => $id, 'state' => $id, 'payload' => $text],
      'audit' => ['id' => $id, 'operation' => $id, 'request_id' => $id],
    ];
    foreach ($schemas as $name => $fields) {
      $this->tables[$name] = 'replacement_fixture_' . $name;
      $this->container->get('database')->schema()->createTable($this->tables[$name], [
        'fields' => $fields,
        'primary key' => ['id'],
      ]);
    }
    $this->insert('request', [
      'id' => 'request',
      'state' => 'approved',
      'revision' => 3,
      'uid' => 9,
      'profile_id' => 8,
      'requester' => 7,
      'digest' => hash('sha256', '{}'),
      'key_hash' => hash('sha256', 'original-preparation'),
      'payload' => json_encode([
        'uid' => 9,
        'profile_id' => 8,
        'origin' => 'manual',
        'package' => 'client_portal',
        'policy' => 'policy',
        'destination' => 'client@example.invalid',
        'locale' => 'en',
      ], JSON_THROW_ON_ERROR),
    ]);
    $request = $this->row('request', 'request');
    $this->update('request', 'request', ['digest' => hash('sha256', $request['payload'])]);
    $this->insert('grant', [
      'id' => 'request',
      'request_id' => 'request',
      'state' => 'suspended',
      'uid' => 9,
      'profile_id' => 8,
      'version' => 4,
    ]);
    $this->insert('identity', [
      'id' => 'identity',
      'uid' => 9,
      'issuer' => 'issuer',
      'subject' => 'subject',
      'verified' => 1,
    ]);
    $this->insert('generation', ['id' => 'generation', 'request_id' => 'request', 'state' => 'consumed']);
    $this->insert('notification', ['id' => 'generation', 'generation_id' => 'generation', 'state' => 'accepted']);
  }

  /**
   * Replacement archives exact previous context and never reactivates a grant.
   */
  public function testReplacementAndStaleReview(): void {
    $journal = $this->journal();
    $review = $journal->review(10);
    $this->revision++;
    $this->refused(fn() => $journal->replace('request', 3, 10, $review['digest']));
    $review = $journal->review(10);
    $before = $this->row('request', 'request');
    $journal->replace('request', 3, 10, $review['digest']);
    $this->assertSame('submitted', $this->row('request', 'request')['state']);
    $this->assertSame('suspended', $this->row('grant', 'request')['state']);
    $this->assertSame(10, (int) $this->row('grant', 'request')['profile_id']);
    $this->assertSame('revoked', $this->row('generation', 'generation')['state']);
    $history = $this->container->get('database')->select($this->tables['context_history'], 'h')->fields('h')->execute()->fetchAssoc();
    $this->assertSame($before, json_decode($history['previous_request'], TRUE, 512, JSON_THROW_ON_ERROR));
    $this->refused(fn() => $journal->replace('request', 3, 10, $review['digest']));
  }

  /**
   * Live grants, pending evidence and unknown delivery are never transferable.
   */
  public function testUnsafeStoredContextRefused(): void {
    foreach ([['state' => 'active'], ['audit_pending' => 1], ['simulation' => 1]] as $changes) {
      $this->update('grant', 'request', $changes);
      $this->refused(fn() => $this->journal()->review(10));
      $this->update('grant', 'request', ['state' => 'suspended', 'audit_pending' => 0, 'simulation' => 0]);
    }
    $this->update('notification', 'generation', ['state' => 'unknown']);
    $this->refused(fn() => $this->journal()->review(10));
    $this->update('notification', 'generation', ['state' => 'accepted']);
    $this->update('identity', 'identity', ['verified' => 0]);
    $this->refused(fn() => $this->journal()->review(10));
  }

  /**
   * Evidence failure and changed actor or Profile roll back every local effect.
   */
  public function testEvidenceAndCallbackDriftRollback(): void {
    foreach (['evidence', 'actor', 'profile'] as $fault) {
      $this->fault = '';
      $review = $this->journal()->review(10);
      $before = $this->row('request', 'request');
      $this->fault = $fault;
      $this->refused(fn() => $this->journal()->replace('request', 3, 10, $review['digest']));
      $this->assertSame($before, $this->row('request', 'request'));
      $this->assertSame(8, (int) $this->row('grant', 'request')['profile_id']);
      $this->assertSame('consumed', $this->row('generation', 'generation')['state']);
      foreach (['audit', 'context_history', 'outbox'] as $table) {
        $this->assertSame(0, (int) $this->container->get('database')->select($this->tables[$table], 'r')->countQuery()->execute()->fetchField());
      }
      $this->actor = 7;
    }
  }

  /**
   * Replacement cannot change which original payload and actor a key accepts.
   */
  public function testOriginalPreparationRetrySurvivesReplacement(): void {
    $db = $this->container->get('database');
    $original = json_decode($this->row('request', 'request')['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    foreach (['request', 'grant', 'generation', 'notification'] as $name) {
      $db->delete($this->tables[$name])->execute();
    }
    $tables = array_intersect_key($this->tables, array_flip([
      'request', 'grant', 'generation', 'notification', 'identity', 'outbox', 'operation',
    ]));
    $evidence = static function (): void {};
    $clock = static fn(): int => 1800000000;
    $requests = new RequestJournal($db, $tables, fn(): int => $this->actor, $evidence, $clock);
    $id = $requests->prepare('original-preparation', static fn(): array => $original);
    $approvals = new ApprovalJournal($db, array_intersect_key($this->tables, array_flip([
      'request', 'approval', 'grant', 'operation', 'outbox', 'generation', 'notification', 'context_history',
    ])), 'policy', fn(string $command, ?int $actor = NULL): int => $actor ?? $this->actor,
      $evidence, $evidence, $clock);
    $approvals->submit($id, 1);
    $this->actor = 11;
    $approvals->approve($id, 2, 1800003600);
    $this->update('grant', $id, ['state' => 'suspended']);
    $review = $this->journal()->review(10);
    $this->journal()->replace($id, 3, 10, $review['digest']);
    $replacement = json_decode($this->row('request', $id)['payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->refused(fn() => $requests->prepare('original-preparation', static fn(): array => $replacement));
    $this->actor = 7;
    $this->assertSame($id, $requests->prepare('original-preparation', static fn(): array => $original));
    // A legacy replacement without its receipt recovers from original history.
    $db->delete($this->tables['outbox'])->condition('kind', 'preparation_receipt')->execute();
    $this->update('request', $id, ['state' => 'approved', 'revision' => 5]);
    $this->actor = 12;
    $review = $this->journal()->review(11);
    $this->journal()->replace($id, 5, 11, $review['digest']);
    $this->actor = 7;
    $this->assertSame($id, $requests->prepare('original-preparation', static fn(): array => $original));
  }

  /**
   * Association receipts remain immutable and corrupt receipts fail closed.
   */
  public function testExistingReceiptPreserved(): void {
    $receiptId = hash('sha256', 'preparation:request');
    $payload = json_encode([
      'key_hash' => hash('sha256', 'original-preparation'),
      'digest' => hash('sha256', 'original-inbox-context'),
      'requester' => 19,
    ], JSON_THROW_ON_ERROR);
    $this->insert('outbox', [
      'id' => $receiptId,
      'request_id' => 'request',
      'kind' => 'preparation_receipt',
      'state' => 'queued',
      'payload' => $payload,
    ]);
    $review = $this->journal()->review(10);
    $this->refused(fn() => $this->journal()->replace('request', 3, 10, $review['digest']));
    $this->update('outbox', $receiptId, ['state' => 'observed']);
    $this->journal()->replace('request', 3, 10, $review['digest']);
    $this->assertSame($payload, $this->row('outbox', $receiptId)['payload']);
  }

  /**
   * Supplies current host facts and transactional evidence.
   */
  private function journal(): ProfileReplacementJournal {
    $tables = array_diff_key($this->tables, ['audit' => 1, 'approval' => 1, 'operation' => 1]);
    return new ProfileReplacementJournal($this->container->get('database'), $tables, 'policy', FALSE,
      fn(): int => $this->actor,
      fn(int $profile): array => [
        'uid' => 9,
        'profile_id' => $profile,
        'profile_revision' => $this->revision,
        'profile_uuid' => 'profile-uuid',
        'login_email' => 'client@example.invalid',
      ],
      static function (array &$snapshot, array &$grant, array &$identity, array &$payload): void {
        // Deliberately attempt to replace every callback comparison baseline.
        $snapshot['uid'] = $grant['uid'] = 99;
        $identity['subject'] = 'different';
        $payload['destination'] = 'other@example.invalid';
      },
      function (string $operation, string $id): void {
        $this->insert('audit', ['id' => uniqid(), 'operation' => $operation, 'request_id' => $id]);
        if ($this->fault === 'evidence') {
          throw new \RuntimeException('Evidence unavailable.');
        }
        if ($this->fault === 'actor') {
          $this->actor = 11;
        }
        if ($this->fault === 'profile') {
          $this->revision++;
        }
      },
      static fn(): int => 1800000000,
    );
  }

  /**
   * Catches actual refusals without swallowing assertion failures.
   */
  private function refused(\Closure $operation): void {
    try {
      $operation();
    }
    catch (\LogicException | \RuntimeException $error) {
      $this->assertNotSame('', $error->getMessage());
      return;
    }
    $this->fail('Unsafe profile replacement was accepted.');
  }

  /**
   * Reads stored fixture rows.
   */
  private function row(string $table, string $id): array {
    return $this->container->get('database')->select($this->tables[$table], 'r')->fields('r')->condition('id', $id)->execute()->fetchAssoc();
  }

  /**
   * Seeds fixture state.
   */
  private function insert(string $table, array $fields): void {
    $this->container->get('database')->insert($this->tables[$table])->fields($fields)->execute();
  }

  /**
   * Changes adversarial source state.
   */
  private function update(string $table, string $id, array $fields): void {
    $this->container->get('database')->update($this->tables[$table])->fields($fields)->condition('id', $id)->execute();
  }

}
