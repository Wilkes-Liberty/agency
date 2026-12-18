<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_proposal\Kernel;

use Drupal\agency_proposal\Entity\ProposalRecord;
use Drupal\agency_proposal\Exception\ProposalRefusal;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared kernel fixture for proposal storage and actions.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
abstract class ProposalKernelTestBase extends KernelTestBase {

  /**
   * Record entity types owned by agency_proposal.
   */
  protected const TYPES = [
    'agency_solicitation',
    'agency_compliance_requirement',
    'agency_proposal_response',
    'agency_proposal_submission',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'options',
    'taxonomy',
    'key',
    'encrypt',
    'audit_chain',
    'field_guard',
    'agency',
    'agency_proposal',
  ];

  /**
   * Coordinator who records solicitations and authors responses.
   */
  protected User $coordinator;

  /**
   * Reviewer who approves and submits, distinct from the author.
   */
  protected User $reviewer;

  /**
   * Holder of both grants, used to prove self-approval is denied.
   */
  protected User $both;

  /**
   * Synthetic submission channel term id.
   */
  protected int $channel;

  /**
   * Synthetic requirement category term id.
   */
  protected int $category;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('user', ['users_data']);
    foreach (self::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('agency_proposal', [
      'agency_proposal_outbox',
      'agency_proposal_intent',
      'agency_proposal_coverage',
    ]);
    $this->installConfig(['system', 'user', 'audit_chain', 'agency_proposal']);
    $this->container->get('module_handler')
      ->loadInclude('agency_proposal', 'install');
    agency_proposal_install();
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'proposal_coordinator',
      'label' => 'Proposal coordinator',
      'permissions' => ['coordinate agency proposals'],
    ])->save();
    Role::create([
      'id' => 'proposal_reviewer',
      'label' => 'Proposal reviewer',
      'permissions' => ['approve agency proposals'],
    ])->save();
    $this->coordinator = $this->user('example-coordinator', ['proposal_coordinator']);
    $this->reviewer = $this->user('example-reviewer', ['proposal_reviewer']);
    $this->both = $this->user('example-both', ['proposal_coordinator', 'proposal_reviewer']);
    $this->channel = $this->term('agency_submission_channel', 'Example channel');
    $this->category = $this->term('agency_requirement_category', 'Example category');
    $this->actAs($this->coordinator);
  }

  /**
   * Creates an active synthetic user.
   *
   * @param string $name
   *   User name.
   * @param list<string> $roles
   *   Role ids.
   */
  protected function user(string $name, array $roles = []): User {
    $user = User::create(['name' => $name, 'status' => 1, 'roles' => $roles]);
    $user->save();
    return $user;
  }

  /**
   * Creates a synthetic host term.
   */
  protected function term(string $vocabulary, string $name): int {
    $term = Term::create(['vid' => $vocabulary, 'name' => $name]);
    $term->save();
    return (int) $term->id();
  }

  /**
   * Switches the current user.
   */
  protected function actAs(AccountInterface $account): void {
    $this->container->get('current_user')->setAccount($account);
  }

  /**
   * Runs a named action service.
   *
   * @param string $action
   *   Service suffix, such as record_solicitation.
   * @param array<string, mixed> $input
   *   Action input.
   * @param string $key
   *   Idempotency key.
   *
   * @return array<string, mixed>
   *   The committed receipt.
   */
  protected function act(string $action, array $input, string $key): array {
    $result = $this->container->get('agency_proposal.' . $action)
      ->execute($input, $key);
    $this->assertSame('committed', $result['outcome']);
    return $result['receipt'];
  }

  /**
   * Asserts a named action refuses with the given reason.
   *
   * @param string $reason
   *   Expected reason.
   * @param string $action
   *   Service suffix.
   * @param array<string, mixed> $input
   *   Action input.
   * @param string $key
   *   Idempotency key.
   */
  protected function assertRefused(
    string $reason,
    string $action,
    array $input,
    string $key,
  ): void {
    try {
      $this->container->get('agency_proposal.' . $action)->execute($input, $key);
      $this->fail($action . ' must refuse with ' . $reason);
    }
    catch (ProposalRefusal $exception) {
      $this->assertSame($reason, $exception->reason);
    }
  }

  /**
   * Synthetic solicitation input.
   *
   * @param array<string, mixed> $overrides
   *   Overrides.
   *
   * @return array<string, mixed>
   *   Input for recordSolicitation.
   */
  protected function solicitationInput(array $overrides = []): array {
    return $overrides + [
      'title' => 'Example solicitation',
      'issuer' => 'Example issuer',
      'reference_number' => 'EX-0001',
      'source_document_reference' => '00000000-0000-4000-8000-000000000101',
      'source_document_digest' => hash('sha256', 'example-source-1'),
      'response_deadline' => $this->now() + 86400,
      'questions_deadline' => $this->now() + 3600,
      'requirements' => [
        [
          'requirement' => 'Example mandatory requirement',
          'mandatory' => TRUE,
          'source_section' => 'L.1',
          'category' => $this->category,
        ],
        [
          'requirement' => 'Example optional requirement',
          'mandatory' => FALSE,
        ],
      ],
    ];
  }

  /**
   * Records a solicitation and decides to pursue it.
   *
   * @param array<string, mixed> $overrides
   *   Solicitation input overrides.
   *
   * @return array<string, mixed>
   *   The record receipt with the decision revision as revision_id.
   */
  protected function pursuedSolicitation(array $overrides = []): array {
    $recorded = $this->act('record_solicitation', $this->solicitationInput($overrides), 'fixture-record');
    $decided = $this->act('decide_bid', [
      'solicitation_uuid' => $recorded['solicitation_id'],
      'revision_id' => $recorded['revision_id'],
      'decision' => 'pursue',
      'reason' => 'Synthetic fit.',
    ], 'fixture-decide');
    $recorded['decision_revision_id'] = $decided['revision_id'];
    return $recorded;
  }

  /**
   * Drafts a response covering the given requirements.
   *
   * @param array<string, mixed> $solicitation
   *   Record or amend receipt.
   * @param array<string, string> $coverage
   *   Status keyed by requirement uuid.
   * @param string $key
   *   Idempotency key.
   *
   * @return array<string, mixed>
   *   Draft receipt.
   */
  protected function draft(array $solicitation, array $coverage, string $key = 'fixture-draft'): array {
    $rows = [];
    foreach ($coverage as $uuid => $status) {
      $rows[] = ['requirement_uuid' => $uuid, 'status' => $status];
    }
    return $this->act('draft_response', [
      'solicitation_uuid' => $solicitation['solicitation_id'],
      'solicitation_revision_id' => $solicitation['revision_id'],
      'content_reference' => '00000000-0000-4000-8000-000000000201',
      'coverage' => $rows,
    ], $key);
  }

  /**
   * Submission input for a draft receipt.
   *
   * @param array<string, mixed> $draft
   *   Draft receipt.
   * @param array<string, mixed> $overrides
   *   Overrides.
   *
   * @return array<string, mixed>
   *   Input for submitResponse.
   */
  protected function submitInput(array $draft, array $overrides = []): array {
    return $overrides + [
      'response_uuid' => $draft['response_id'],
      'response_revision_id' => $draft['revision_id'],
      'channel' => $this->channel,
      'receipt_reference' => '00000000-0000-4000-8000-000000000301',
    ];
  }

  /**
   * Covers every requirement of a receipt with the given status.
   *
   * @param array<string, mixed> $solicitation
   *   Record or amend receipt.
   * @param string $status
   *   Coverage status.
   *
   * @return array<string, string>
   *   Coverage keyed by requirement uuid.
   */
  protected function all(array $solicitation, string $status = 'covered'): array {
    return array_fill_keys($solicitation['requirements'], $status);
  }

  /**
   * Counts stored rows of a type without entity access.
   */
  protected function stored(string $type): int {
    return (int) $this->container->get('entity_type.manager')
      ->getStorage($type)
      ->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

  /**
   * Counts rows of a local table.
   */
  protected function rows(string $table): int {
    return (int) $this->container->get('database')
      ->select($table)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Loads the default revision of a record by UUID, bypassing caches.
   */
  protected function record(string $type, string $uuid): ProposalRecord {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $storage->resetCache();
    $record = current($storage->loadByProperties(['uuid' => $uuid]));
    $this->assertInstanceOf(ProposalRecord::class, $record);
    return $record;
  }

  /**
   * Loads one revision of a revisionable record.
   */
  protected function revision(string $type, int $revision): ProposalRecord {
    $record = $this->revisions($type)->loadRevision($revision);
    $this->assertInstanceOf(ProposalRecord::class, $record);
    return $record;
  }

  /**
   * Returns revisionable storage for a record type.
   */
  protected function revisions(string $type): RevisionableStorageInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    return $storage;
  }

  /**
   * Current request time.
   */
  protected function now(): int {
    return $this->container->get('datetime.time')->getCurrentTime();
  }

}
