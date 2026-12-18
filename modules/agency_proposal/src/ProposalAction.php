<?php

declare(strict_types=1);

namespace Drupal\agency_proposal;

use Drupal\agency_proposal\Entity\ComplianceRequirement;
use Drupal\agency_proposal\Entity\ProposalResponse;
use Drupal\agency_proposal\Entity\Solicitation;
use Drupal\agency_proposal\Exception\ProposalRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\field_guard\ExplicitPermissionChecker;
use Drupal\user\UserInterface;

/**
 * One named proposal action: deny first, replay, write and evidence together.
 *
 * Request shape, the explicit grant and input validation are checked before
 * the transaction opens. Inside it, a matching intent replays its receipt;
 * otherwise the action locks, re-reads, evaluates its criteria and writes
 * the record, its required evidence and the intent receipt atomically.
 */
abstract class ProposalAction {

  /**
   * Ontology action id.
   */
  protected const OPERATION = '';

  /**
   * Local Drupal permission the principal must hold explicitly.
   */
  protected const PERMISSION = 'coordinate agency proposals';

  /**
   * Input keys the action accepts, besides not_after.
   *
   * @var list<string>
   */
  protected const INPUT = [];

  /**
   * Longest accepted free-text value.
   */
  protected const TEXT_LIMIT = 4000;

  public function __construct(
    protected readonly Connection $database,
    protected readonly EntityTypeManagerInterface $entities,
    private readonly AccountProxyInterface $currentUser,
    private readonly ExplicitPermissionChecker $permissions,
    protected readonly ProposalOutbox $outbox,
    protected readonly TimeInterface $time,
    private readonly TransactionCommitter $committer,
  ) {}

  /**
   * Runs the action once per principal, operation and idempotency key.
   *
   * @param array<string, mixed> $input
   *   Action input.
   * @param string $key
   *   One user-intent idempotency key.
   *
   * @return array<string, mixed>
   *   Minimal committed receipt.
   */
  public function execute(array $input, string $key): array {
    $this->assertRequest($input, $key);
    $account = $this->principal();
    $actor = hash('sha256', 'principal:' . $account->id());
    unset($input['not_after']);
    $semantic = $this->semantic($input);
    $intent = hash('sha256', json_encode(
      [$actor, static::OPERATION, $key],
      JSON_THROW_ON_ERROR,
    ));
    $hash = hash('sha256', json_encode(
      $this->canonical($semantic),
      JSON_THROW_ON_ERROR,
    ));
    $transaction = $this->database->startTransaction();
    try {
      $replay = $this->replay($intent, $hash);
      if ($replay !== NULL) {
        $this->committer->commit($transaction);
        unset($transaction);
        return ['outcome' => 'committed', 'receipt' => $replay];
      }
      $receipt = $this->write($semantic, $account, $actor);
      $this->database->insert('agency_proposal_intent')->fields([
        'id' => $intent,
        'payload_hash' => $hash,
        'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR),
      ])->execute();
      $this->committer->commit($transaction);
      unset($transaction);
      return ['outcome' => 'committed', 'receipt' => $receipt];
    }
    catch (\Throwable $exception) {
      try {
        $transaction?->rollBack();
      }
      finally {
        unset($transaction);
      }
      if ($exception instanceof ProposalRefusal) {
        throw $exception;
      }
      throw new ProposalRefusal('failed');
    }
  }

  /**
   * Validates and canonicalizes the input without reading records.
   *
   * @param array<string, mixed> $input
   *   Action input without not_after.
   *
   * @return array<string, mixed>
   *   Canonical write input.
   */
  abstract protected function semantic(array $input): array;

  /**
   * Evaluates criteria on locked records and writes in the transaction.
   *
   * @param array<string, mixed> $semantic
   *   Canonical write input.
   * @param \Drupal\user\UserInterface $account
   *   Fresh, explicitly granted principal.
   * @param string $actor
   *   Principal hash for evidence.
   *
   * @return array<string, mixed>
   *   Receipt stored for replay.
   */
  abstract protected function write(
    array $semantic,
    UserInterface $account,
    string $actor,
  ): array;

  /**
   * Refuses tenant arguments, unknown keys, stale deadlines and bad keys.
   *
   * @param array<string, mixed> $input
   *   Caller payload.
   * @param string $key
   *   Idempotency key.
   */
  private function assertRequest(array $input, string $key): void {
    if (array_key_exists('tenant', $input)) {
      throw new ProposalRefusal('forbidden');
    }
    foreach (array_keys($input) as $field) {
      if ($field !== 'not_after' && !in_array($field, static::INPUT, TRUE)) {
        throw new ProposalRefusal('invalid');
      }
    }
    if (array_key_exists('not_after', $input)
      && (!is_int($input['not_after'])
      || $input['not_after'] <= $this->time->getCurrentTime())) {
      throw new ProposalRefusal('timeout');
    }
    if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/', $key)) {
      throw new ProposalRefusal('invalid');
    }
  }

  /**
   * Requires the explicit grant on a fresh, active, non-anonymous account.
   */
  private function principal(): UserInterface {
    $user = $this->entities->getStorage('user')
      ->loadUnchanged($this->currentUser->id());
    if (!$user instanceof UserInterface || !$user->isActive()
      || $user->isAnonymous()
      || !$this->permissions->hasExplicitPermission(
        $this->currentUser,
        static::PERMISSION,
      )
      || !$this->permissions->hasExplicitPermission(
        $user,
        static::PERMISSION,
      )) {
      throw new ProposalRefusal('forbidden');
    }
    return $user;
  }

  /**
   * Returns a stored receipt for a matching intent, or refuses drift.
   *
   * @return array<string, mixed>|null
   *   Stored receipt, or NULL for a new intent.
   */
  private function replay(string $intent, string $hash): ?array {
    $row = $this->database->select('agency_proposal_intent', 'i')
      ->fields('i')
      ->condition('id', $intent)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    if (!hash_equals($row['payload_hash'], $hash)) {
      throw new ProposalRefusal('invalid');
    }
    return json_decode($row['receipt'], TRUE, 16, JSON_THROW_ON_ERROR);
  }

  /**
   * Sorts associative keys recursively; list order is meaningful.
   */
  private function canonical(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (!array_is_list($value)) {
      ksort($value);
    }
    return array_map(fn($item) => $this->canonical($item), $value);
  }

  /**
   * Requires a trimmed, non-empty string within a length limit.
   */
  protected function text(mixed $value, int $limit = 255): string {
    if (!is_string($value) || trim($value) === ''
      || mb_strlen($value) > $limit) {
      throw new ProposalRefusal('invalid');
    }
    return trim($value);
  }

  /**
   * Requires a File Gate object reference or another record UUID.
   */
  protected function uuid(mixed $value): string {
    if (!is_string($value) || !Uuid::isValid($value)) {
      throw new ProposalRefusal('invalid');
    }
    return strtolower($value);
  }

  /**
   * Requires a positive integer.
   */
  protected function positive(mixed $value): int {
    if (!is_int($value) || $value < 1) {
      throw new ProposalRefusal('invalid');
    }
    return $value;
  }

  /**
   * Requires a lowercase hex SHA-256 digest.
   */
  protected function digest(mixed $value): string {
    if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/', $value)) {
      throw new ProposalRefusal('invalid');
    }
    return $value;
  }

  /**
   * Validates the source document and deadline block of a solicitation.
   *
   * @param array<string, mixed> $input
   *   Action input.
   *
   * @return array<string, mixed>
   *   Canonical source fields.
   */
  protected function source(array $input): array {
    $semantic = [
      'source_document_reference' => $this->uuid($input['source_document_reference'] ?? NULL),
      'source_document_digest' => $this->digest($input['source_document_digest'] ?? NULL),
      'response_deadline' => $this->positive($input['response_deadline'] ?? NULL),
      'questions_deadline' => NULL,
    ];
    if (isset($input['questions_deadline'])) {
      $questions = $this->positive($input['questions_deadline']);
      if ($questions > $semantic['response_deadline']) {
        throw new ProposalRefusal('invalid');
      }
      $semantic['questions_deadline'] = $questions;
    }
    return $semantic;
  }

  /**
   * Validates the full requirement list of one solicitation revision.
   *
   * @return list<array{requirement: string, mandatory: bool, source_section: string, category: int|null}>
   *   Canonical requirements in caller order.
   */
  protected function requirements(mixed $value): array {
    if (!is_array($value) || !array_is_list($value) || count($value) > 500) {
      throw new ProposalRefusal('invalid');
    }
    $requirements = [];
    foreach ($value as $row) {
      if (!is_array($row)
        || array_diff(array_keys($row), ['requirement', 'mandatory', 'source_section', 'category']) !== []
        || !is_bool($row['mandatory'] ?? NULL)) {
        throw new ProposalRefusal('invalid');
      }
      $requirements[] = [
        'requirement' => $this->text($row['requirement'] ?? NULL, static::TEXT_LIMIT),
        'mandatory' => $row['mandatory'],
        'source_section' => isset($row['source_section'])
          ? $this->text($row['source_section'])
          : '',
        'category' => isset($row['category'])
          ? $this->positive($row['category'])
          : NULL,
      ];
    }
    return $requirements;
  }

  /**
   * Stores the requirement rows of one solicitation revision.
   *
   * @param \Drupal\agency_proposal\Entity\Solicitation $solicitation
   *   The saved revision the rows belong to.
   * @param list<array{requirement: string, mandatory: bool, source_section: string, category: int|null}> $requirements
   *   Canonical requirements.
   *
   * @return list<string>
   *   Requirement UUIDs in caller order.
   */
  protected function storeRequirements(
    Solicitation $solicitation,
    array $requirements,
  ): array {
    $storage = $this->entities->getStorage('agency_compliance_requirement');
    $uuids = [];
    foreach ($requirements as $requirement) {
      if ($requirement['category'] !== NULL) {
        $this->assertTerm($requirement['category'], 'agency_requirement_category');
      }
      $row = $storage->create($requirement + [
        'solicitation_uuid' => $solicitation->uuid(),
        'solicitation_revision_id' => (int) $solicitation->getRevisionId(),
      ]);
      $row->save();
      $uuids[] = (string) $row->uuid();
    }
    return $uuids;
  }

  /**
   * Requires an existing term of the named host vocabulary.
   *
   * Terms are host or tenant configuration; the package ships none.
   */
  protected function assertTerm(int $tid, string $vocabulary): void {
    $term = $this->entities->getStorage('taxonomy_term')->load($tid);
    if ($term === NULL || $term->bundle() !== $vocabulary) {
      throw new ProposalRefusal('invalid');
    }
  }

  /**
   * Locks a record row and returns its fresh default revision.
   *
   * @param string $entityType
   *   Solicitation or response entity type.
   * @param string $uuid
   *   Record UUID.
   *
   * @return \Drupal\agency_proposal\Entity\Solicitation|\Drupal\agency_proposal\Entity\ProposalResponse
   *   The locked record.
   */
  protected function lock(string $entityType, string $uuid): Solicitation|ProposalResponse {
    $lock = $this->database->select($entityType, 'r')
      ->fields('r', ['id'])
      ->condition('uuid', $uuid);
    $lock->forUpdate();
    $id = $lock->execute()->fetchField();
    if ($id === FALSE) {
      throw new ProposalRefusal('not_found');
    }
    $record = $this->entities->getStorage($entityType)->loadUnchanged($id);
    if (!$record instanceof Solicitation && !$record instanceof ProposalResponse) {
      throw new ProposalRefusal('not_found');
    }
    return $record;
  }

  /**
   * Returns the revision that introduced the current source document.
   *
   * An amendment carries a new source document digest. Bid decisions keep
   * the digest, so the earliest revision of the latest digest run is the
   * authoritative amendment. Derived on read, never stored.
   */
  protected function amendmentRevisionId(Solicitation $solicitation): int {
    $storage = $this->entities->getStorage('agency_solicitation');
    if (!$storage instanceof RevisionableStorageInterface) {
      throw new ProposalRefusal('failed');
    }
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('uuid', $solicitation->uuid())
      ->sort('revision_id', 'DESC')
      ->execute();
    $digest = (string) $solicitation->get('source_document_digest')->value;
    $current = (int) $solicitation->getRevisionId();
    foreach (array_keys($ids) as $revision_id) {
      $revision = $storage->loadRevision($revision_id);
      if (!$revision instanceof Solicitation
        || (string) $revision->get('source_document_digest')->value !== $digest) {
        break;
      }
      $current = (int) $revision_id;
    }
    return $current;
  }

  /**
   * Loads the requirement rows of one solicitation revision.
   *
   * @return array<string, \Drupal\agency_proposal\Entity\ComplianceRequirement>
   *   Requirements keyed by UUID.
   */
  protected function revisionRequirements(string $solicitation, int $revision): array {
    $rows = $this->entities->getStorage('agency_compliance_requirement')
      ->loadByProperties([
        'solicitation_uuid' => $solicitation,
        'solicitation_revision_id' => $revision,
      ]);
    $keyed = [];
    foreach ($rows as $row) {
      if ($row instanceof ComplianceRequirement) {
        $keyed[(string) $row->uuid()] = $row;
      }
    }
    return $keyed;
  }

  /**
   * Reads the coverage rows of one response revision.
   *
   * @return array<string, string>
   *   Coverage status keyed by requirement UUID, sorted by UUID.
   */
  protected function coverage(int $responseRevision): array {
    $rows = $this->database->select('agency_proposal_coverage', 'c')
      ->fields('c', ['requirement_uuid', 'coverage'])
      ->condition('response_revision_id', $responseRevision)
      ->orderBy('requirement_uuid')
      ->execute()
      ->fetchAllKeyed();
    return array_map('strval', $rows);
  }

  /**
   * Stores the coverage rows of one response revision.
   *
   * @param \Drupal\agency_proposal\Entity\ProposalResponse $response
   *   The saved response revision.
   * @param array<string, string> $coverage
   *   Coverage status keyed by requirement UUID.
   */
  protected function storeCoverage(ProposalResponse $response, array $coverage): void {
    foreach ($coverage as $requirement => $status) {
      $this->database->insert('agency_proposal_coverage')->fields([
        'response_uuid' => $response->uuid(),
        'response_revision_id' => (int) $response->getRevisionId(),
        'requirement_uuid' => $requirement,
        'coverage' => $status,
      ])->execute();
    }
  }

}
