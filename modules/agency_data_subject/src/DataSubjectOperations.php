<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\PhoneRegion;
use Drupal\agency_data_subject\Exception\DataSubjectRefusal;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\user\RoleInterface;
use Psr\Log\LoggerInterface;

/**
 * Locates, exports and erases one person's commercial contact data.
 *
 * Every operation is tenant-scoped, requires the restricted permission and
 * writes a receipt. Erasure is a dry run unless executed, skips contacts under
 * legal hold and refuses everything when holds cannot be checked.
 */
final class DataSubjectOperations {

  /**
   * Restricted permission for every operation.
   */
  public const PERMISSION = 'perform agency data subject operations';

  /**
   * Export format identifier.
   */
  public const EXPORT_FORMAT = 'agency.data_subject.export.v1';

  /**
   * Personal data this version does not locate, export or erase.
   */
  public const NOT_COVERED = [
    'organization_commerce_contacts',
    'contact_source_claims',
    'activities_and_opportunities',
    'people_and_staff_invitations',
    'recruiting_applications',
    'intake_and_onboarding_submissions',
    'client_user_accounts',
    'host_records_and_backups',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly AccountProxyInterface $currentUser,
    private readonly CommercialContactSubjects $contacts,
    private readonly LegalHoldInterface $holds,
    private readonly DataSubjectReceipts $receipts,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Builds a validated request using the site's phone region.
   */
  public function request(string $tenant, ?string $email, ?string $phone, string $reference = ''): DataSubjectRequest {
    $this->authorize();
    return DataSubjectRequest::create($tenant, $email, $phone, $reference, PhoneRegion::resolve());
  }

  /**
   * Lists located contacts and revisions without their values.
   *
   * @return array<string, mixed>
   *   Receipt ID, tenant and located records.
   */
  public function locate(DataSubjectRequest $request): array {
    $actor = $this->authorize();
    $hits = $this->locateOrRefuse('locate', 'read', $request, $actor);
    $records = [];
    foreach ($hits as $hit) {
      $records[] = $this->recordEntry($hit, [
        'revision_ids' => $hit['matched_revisions'],
        'status' => 'located',
      ]);
    }
    $receipt = $this->receipts->record('locate', 'read', $records ? 'completed' : 'none_found', NULL,
      $request->tenant, $actor, $request->reference, $request->kinds(), $records);
    return $this->result($receipt, $request, 'read', $records ? 'completed' : 'none_found', $records);
  }

  /**
   * Exports the located personal data as a machine-readable document.
   *
   * @return array<string, mixed>
   *   The export. It contains personal data; deliver it securely.
   */
  public function export(DataSubjectRequest $request): array {
    $actor = $this->authorize();
    $hits = $this->locateOrRefuse('export', 'read', $request, $actor);
    return $this->guard('export', 'read', $request, $actor, fn(): array => $this->buildExport($request, $actor, $hits));
  }

  /**
   * Reads the export and stores its receipt.
   *
   * @param \Drupal\agency_data_subject\DataSubjectRequest $request
   *   The validated request.
   * @param int $actor
   *   Operator user ID.
   * @param array<int, array<string, mixed>> $hits
   *   Located contacts.
   *
   * @return array<string, mixed>
   *   The export.
   */
  private function buildExport(DataSubjectRequest $request, int $actor, array $hits): array {
    $records = [];
    $exported = [];
    foreach ($hits as $hit) {
      $revisions = $this->contacts->exportRevisions($hit['id']);
      $matched = array_flip($hit['matched_revisions']);
      foreach ($revisions as &$revision) {
        $revision['current'] = $revision['revision_id'] === $hit['revision_id'];
        $revision['matched'] = isset($matched[$revision['revision_id']]);
      }
      unset($revision);
      $ledger = $this->contacts->ledger($hit['id']);
      $exported[] = [
        'entity_type' => CommercialContactSubjects::ENTITY_TYPE,
        'id' => $hit['id'],
        'uuid' => $hit['uuid'],
        'matched_on' => $hit['matched_on'],
        'revisions' => $revisions,
        'derived_phone_numbers' => array_map(
          static fn(int $revision, string $number): array => ['revision_id' => $revision, 'e164' => $number],
          array_keys($ledger),
          array_values($ledger),
        ),
      ];
      $records[] = $this->recordEntry($hit, [
        'revision_ids' => array_column($revisions, 'revision_id'),
        'fields' => array_merge(CommercialContactSubjects::PERSONAL_FIELDS, CommercialContactSubjects::CONTEXT_FIELDS),
        'ledger_rows' => count($ledger),
        'status' => 'exported',
      ]);
    }
    $outcome = $records ? 'completed' : 'none_found';
    $receipt = $this->receipts->record('export', 'read', $outcome, NULL,
      $request->tenant, $actor, $request->reference, $request->kinds(), $records);
    return [
      'format' => self::EXPORT_FORMAT,
      'generated_at' => gmdate('c', $this->time->getCurrentTime()),
      'records' => $exported,
    ] + $this->result($receipt, $request, 'read', $outcome, $records);
  }

  /**
   * Plans or performs erasure of the located personal data.
   *
   * @param \Drupal\agency_data_subject\DataSubjectRequest $request
   *   The validated request.
   * @param bool $execute
   *   FALSE reports the plan only.
   *
   * @return array<string, mixed>
   *   Receipt ID, outcome and per-record status, without values.
   */
  public function erase(DataSubjectRequest $request, bool $execute): array {
    $actor = $this->authorize();
    $mode = $execute ? 'execute' : 'dry_run';
    if (!$execute) {
      $hits = $this->locateOrRefuse('erase', $mode, $request, $actor);
      $held = $this->holdsOrRefuse($request, $actor, $mode, $hits);
      $records = $this->guard('erase', $mode, $request, $actor, fn(): array => $this->plan($hits, $held, 'would_erase'));
      $outcome = $this->outcome($records);
      $receipt = $this->receipts->record('erase', $mode, $outcome, $outcome === 'refused' ? 'legal_hold' : NULL,
        $request->tenant, $actor, $request->reference, $request->kinds(), $records);
      return $this->result($receipt, $request, $mode, $outcome, $records);
    }

    $transaction = $this->database->startTransaction();
    try {
      $hits = $this->contacts->locate($request->tenant, $request->email, $request->phone, PhoneRegion::resolve());
      $this->lock(array_keys($hits));
      // Locate again under the row locks so the erased set is current.
      $hits = $this->contacts->locate($request->tenant, $request->email, $request->phone, PhoneRegion::resolve());
      try {
        $held = $this->clusterHolds($request->tenant, $hits);
      }
      catch (\Throwable) {
        throw new DataSubjectRefusal('legal_hold_unavailable');
      }
      $records = [];
      $erased = [];
      foreach ($hits as $hit) {
        if (isset($held[$hit['uuid']])) {
          $records[] = $this->recordEntry($hit, ['holds' => $held[$hit['uuid']], 'status' => 'held']);
          continue;
        }
        $result = $this->contacts->redact($request->tenant, $hit['id']);
        if ($this->contacts->remainingValues($hit['id']) !== 0) {
          throw new DataSubjectRefusal('erasure_incomplete');
        }
        $erased[] = $hit['id'];
        $records[] = $this->recordEntry($hit, [
          'revision_ids' => $result['revision_ids'],
          'fields' => $result['fields'],
          'ledger_rows' => $result['ledger_rows'],
          'status' => 'erased',
        ]);
      }
      $outcome = $this->outcome($records);
      $receipt = $this->receipts->record('erase', $mode, $outcome, $outcome === 'refused' ? 'legal_hold' : NULL,
        $request->tenant, $actor, $request->reference, $request->kinds(), $records);
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      unset($transaction);
      if ($error instanceof DataSubjectRefusal) {
        $this->refusal('erase', $mode, $request, $actor, $error->getMessage());
        throw $error;
      }
      $this->refusal('erase', $mode, $request, $actor, 'storage_unavailable');
      throw new DataSubjectRefusal('storage_unavailable');
    }
    $this->invalidate($erased);
    return $this->result($receipt, $request, $mode, $outcome, $records);
  }

  /**
   * Requires the restricted permission from a named operator.
   *
   * User 1 bypasses permission checks, so it cannot act as the operator.
   */
  private function authorize(): int {
    $actor = (int) $this->currentUser->id();
    if ($actor < 2 || !$this->currentUser->hasPermission(self::PERMISSION) || !$this->explicitlyGranted()) {
      $this->logger->warning('Refused a data-subject operation for user @uid.', ['@uid' => $actor]);
      throw new DataSubjectRefusal('forbidden');
    }
    return $actor;
  }

  /**
   * Requires a role that lists the permission, not only an admin role.
   */
  private function explicitlyGranted(): bool {
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple($this->currentUser->getRoles(TRUE));
    foreach ($roles as $role) {
      if ($role instanceof RoleInterface && in_array(self::PERMISSION, $role->getPermissions(), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Locates contacts, recording a refusal receipt when locating fails.
   *
   * @return array<int, array<string, mixed>>
   *   Located contacts.
   */
  private function locateOrRefuse(string $operation, string $mode, DataSubjectRequest $request, int $actor): array {
    return $this->guard($operation, $mode, $request, $actor,
      fn(): array => $this->contacts->locate($request->tenant, $request->email, $request->phone, PhoneRegion::resolve()));
  }

  /**
   * Runs a read step; any failure becomes a fixed refusal with a receipt.
   *
   * Database exceptions carry query arguments, which may include the
   * identifiers, so they are never rethrown.
   */
  private function guard(string $operation, string $mode, DataSubjectRequest $request, int $actor, \Closure $step): mixed {
    try {
      return $step();
    }
    catch (\Throwable $error) {
      $reason = $error instanceof DataSubjectRefusal ? $error->getMessage() : 'storage_unavailable';
      $this->refusal($operation, $mode, $request, $actor, $reason);
      throw new DataSubjectRefusal($reason);
    }
  }

  /**
   * Reads holds, refusing the whole request when they cannot be read.
   *
   * @param \Drupal\agency_data_subject\DataSubjectRequest $request
   *   The validated request.
   * @param int $actor
   *   Operator user ID.
   * @param string $mode
   *   Receipt mode.
   * @param array<int, array<string, mixed>> $hits
   *   Located contacts.
   *
   * @return array<string, list<string>>
   *   Hold references keyed by contact UUID.
   */
  private function holdsOrRefuse(DataSubjectRequest $request, int $actor, string $mode, array $hits): array {
    try {
      return $hits ? $this->clusterHolds($request->tenant, $hits) : [];
    }
    catch (\Throwable) {
      $this->refusal('erase', $mode, $request, $actor, 'legal_hold_unavailable');
      throw new DataSubjectRefusal('legal_hold_unavailable');
    }
  }

  /**
   * Reads holds and extends each one to contacts merged with the held one.
   *
   * Merged contacts describe one person, so a hold on one keeps them all.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param array<int, array<string, mixed>> $hits
   *   Located contacts.
   *
   * @return array<string, list<string>>
   *   Hold references keyed by contact UUID.
   */
  private function clusterHolds(string $tenant, array $hits): array {
    $held = $this->holds->holds($tenant, array_column($hits, 'uuid'));
    foreach ($held as $references) {
      if (!is_array($references)) {
        throw new \UnexpectedValueException('legal_holds_invalid');
      }
      foreach ($references as $reference) {
        if (!is_string($reference) || !DataSubjectRequest::isReference($reference)) {
          throw new \UnexpectedValueException('legal_holds_invalid');
        }
      }
    }
    $roots = $this->contacts->mergeClusters($tenant, array_keys($hits));
    $byRoot = [];
    foreach ($hits as $id => $hit) {
      foreach ($held[$hit['uuid']] ?? [] as $reference) {
        $byRoot[$roots[$id]][] = $reference;
      }
    }
    $result = [];
    foreach ($hits as $id => $hit) {
      if (isset($byRoot[$roots[$id]])) {
        $references = array_values(array_unique($byRoot[$roots[$id]]));
        sort($references);
        $result[$hit['uuid']] = $references;
      }
    }
    return $result;
  }

  /**
   * Builds dry-run entries.
   *
   * @param array<int, array<string, mixed>> $hits
   *   Located contacts.
   * @param array<string, list<string>> $held
   *   Holds by contact UUID.
   * @param string $status
   *   Status for records that are not held.
   *
   * @return list<array<string, mixed>>
   *   Receipt record entries.
   */
  private function plan(array $hits, array $held, string $status): array {
    $records = [];
    foreach ($hits as $hit) {
      if (isset($held[$hit['uuid']])) {
        $records[] = $this->recordEntry($hit, ['holds' => $held[$hit['uuid']], 'status' => 'held']);
        continue;
      }
      $records[] = $this->recordEntry($hit, [
        'revision_ids' => $this->contacts->revisionIds($hit['id']),
        'fields' => CommercialContactSubjects::PERSONAL_FIELDS,
        'ledger_rows' => count($this->contacts->ledger($hit['id'])),
        'status' => $status,
      ]);
    }
    return $records;
  }

  /**
   * Derives the erase outcome from record statuses.
   *
   * @param list<array<string, mixed>> $records
   *   Record entries.
   */
  private function outcome(array $records): string {
    if (!$records) {
      return 'none_found';
    }
    $held = count(array_filter($records, static fn(array $record): bool => $record['status'] === 'held'));
    return match (TRUE) {
      $held === 0 => 'completed',
      $held === count($records) => 'refused',
      default => 'partial',
    };
  }

  /**
   * Builds one receipt record entry.
   *
   * @param array<string, mixed> $hit
   *   Located contact.
   * @param array<string, mixed> $extra
   *   Operation details.
   *
   * @return array<string, mixed>
   *   Entry without personal values.
   */
  private function recordEntry(array $hit, array $extra): array {
    return [
      'entity_type' => CommercialContactSubjects::ENTITY_TYPE,
      'id' => $hit['id'],
      'uuid' => $hit['uuid'],
      'matched_on' => $hit['matched_on'],
    ] + $extra;
  }

  /**
   * Stores a refusal receipt outside any rolled-back transaction.
   */
  private function refusal(string $operation, string $mode, DataSubjectRequest $request, int $actor, string $reason): void {
    try {
      $this->receipts->record($operation, $mode, 'refused', $reason,
        $request->tenant, $actor, $request->reference, $request->kinds(), []);
      $this->deliver();
    }
    catch (\Throwable) {
      // The caller still receives the fixed refusal. Its own exception may
      // carry query arguments, so it is not surfaced.
    }
  }

  /**
   * Locks the located current rows where the database supports it.
   *
   * @param list<int> $ids
   *   Contact IDs.
   */
  private function lock(array $ids): void {
    if (!$ids) {
      return;
    }
    $query = $this->database->select('agency_commercial_contact', 'c')
      ->fields('c', ['id'])
      ->condition('c.id', $ids, 'IN')
      ->orderBy('c.id');
    $query->forUpdate();
    $query->execute()->fetchCol();
  }

  /**
   * Clears cached copies of erased contacts.
   *
   * @param list<int> $ids
   *   Erased contact IDs.
   */
  private function invalidate(array $ids): void {
    if (!$ids) {
      return;
    }
    $this->entityTypeManager->getStorage(CommercialContactSubjects::ENTITY_TYPE)->resetCache($ids);
    $type = $this->entityTypeManager->getDefinition(CommercialContactSubjects::ENTITY_TYPE);
    $tags = $type->getListCacheTags();
    foreach ($ids as $id) {
      $tags[] = CommercialContactSubjects::ENTITY_TYPE . ':' . $id;
    }
    $this->cacheTagsInvalidator->invalidateTags($tags);
  }

  /**
   * Builds the common result and delivers pending receipts.
   *
   * @param string $receipt
   *   Receipt UUID.
   * @param \Drupal\agency_data_subject\DataSubjectRequest $request
   *   The validated request.
   * @param string $mode
   *   Receipt mode.
   * @param string $outcome
   *   Receipt outcome.
   * @param list<array<string, mixed>> $records
   *   Receipt record entries.
   *
   * @return array<string, mixed>
   *   Result without personal values.
   */
  private function result(string $receipt, DataSubjectRequest $request, string $mode, string $outcome, array $records): array {
    return [
      'receipt_id' => $receipt,
      'tenant_uuid' => $request->tenant,
      'mode' => $mode,
      'outcome' => $outcome,
      'located' => $records,
      'not_covered' => self::NOT_COVERED,
      'audit_chain' => $this->deliver(),
    ];
  }

  /**
   * Delivers pending receipts unless a caller's transaction is still open.
   *
   * @return array{delivered: int, pending: int}
   *   Delivery counts.
   */
  private function deliver(): array {
    if ($this->database->inTransaction()) {
      return ['delivered' => 0, 'pending' => $this->receipts->pending()];
    }
    return $this->receipts->drain();
  }

}
