<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\Component\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Immutable approved-time drafts and exclusive claims, without payment actions.
 */
trait TimeInvoices {

  /**
   * Exact inspected or written claim rows, retained through required callbacks.
   *
   * @var array<string, array{string, string, ?array}>
   */
  private array $invoiceClaimChecks = [];

  /**
   * Prices exact approved revisions and atomically claims their complete set.
   */
  public function draftInvoice(string $key, int $engagement, int $revision, array $versions, array $terms, ?int $supersedes = NULL): array {
    $versions = $this->invoiceVersions($versions);
    TimeInvoiceDraft::validateTerms($terms);
    ksort($terms);
    if ($supersedes !== NULL && $supersedes < 1) {
      throw new \InvalidArgumentException('Use an inspected prior invoice.');
    }
    $operation = $supersedes === NULL ? 'invoice_drafted' : 'invoice_revised';
    return $this->command($operation, $key, [$engagement, $revision, $versions, $terms, $supersedes], 'invoice',
      function (TimeActor $actor) use ($engagement, $versions): void {
        $work = $this->invoiceWork($engagement, $actor);
        foreach ($versions as $version) {
          [, $entryWork] = $this->statementEntry($version['id'], $actor);
          if ($entryWork->uuid() !== $work->uuid()) {
            throw new AccessDeniedHttpException();
          }
        }
      }, function (TimeActor $actor) use ($engagement, $revision, $versions, $terms, $supersedes, $operation): array {
        $work = $this->invoiceWork($engagement, $actor);
        if ((int) $work->getRevisionId() !== $revision || $work->get('commercial_kind')->value !== 'hourly') {
          throw new ConflictHttpException('Only inspected hourly work can be invoiced.');
        }
        $this->assertTimeFields($work, ['id', 'uuid', 'revision_id', 'title', 'organization_uuid'], $actor);
        $prior = $supersedes === NULL ? NULL : $this->invoiceRecord($supersedes, $actor);
        if ($prior !== NULL && $prior->get('engagement_uuid')->value !== $work->uuid()) {
          throw new ConflictHttpException('A revised draft must retain its work.');
        }
        $priorPins = $prior === NULL ? [] : $this->storedInvoicePins($prior, $actor);
        $previous = $prior === NULL ? NULL : array_column($priorPins, 'id');
        $previousRevisions = array_column($priorPins, 'revision', 'uuid');
        $lines = $claims = $pins = $sources = [];
        foreach ($versions as $version) {
          [$entry, $entryWork] = $this->statementEntry($version['id'], $actor);
          if ($entryWork->uuid() !== $work->uuid()) {
            throw new ConflictHttpException('Invoice entries must retain one work.');
          }
          $this->expected($entry, $version['revision'], 'accepted');
          $this->assertTimeFields($entry, [
            'id', 'uuid', 'revision_id', 'person_uuid', 'task_label',
            'entry_date', 'public_summary', 'seconds', 'billable',
          ], $actor);
          $claim = $this->invoiceClaim($actor->tenant, $entry->uuid());
          if ($claim !== NULL && ($claim['entry_id'] !== (int) $entry->id() || $claim['invoice_uuid'] !== $prior?->uuid())) {
            throw new ConflictHttpException('Approved work is already claimed by another draft.');
          }
          if ($claim !== NULL && $claim['entry_revision'] !== ($previousRevisions[$entry->uuid()] ?? NULL)) {
            throw new ConflictHttpException('Retained claim revision changed.');
          }
          $claims[(int) $entry->id()] = $claim === NULL ? NULL : $supersedes;
          $pins[] = $this->receipt($entry);
          $sources[] = [$entryWork->uuid(), $entry];
          $lines[] = [
            'id' => (int) $entry->id(),
            'revision' => (int) $entry->getRevisionId(),
            'person' => (string) $entry->get('person_uuid')->value,
            'task' => (string) ($entry->get('task_label')->value ?? ''),
            'date' => (string) $entry->get('entry_date')->value,
            'public_summary' => (string) ($entry->get('public_summary')->value ?? ''),
            'seconds' => (int) $entry->get('seconds')->value,
            'billable' => (bool) $entry->get('billable')->value,
          ];
        }
        try {
          $body = TimeInvoiceDraft::snapshot($engagement, (string) $work->get('title')->value,
            $work->get('organization_uuid')->value, $lines, $claims, $terms, $supersedes, $previous);
        }
        catch (\DomainException $error) {
          throw new ConflictHttpException($error->getMessage(), $error);
        }
        $receipt = $this->save($this->create('agency_time_invoice', $actor, [
          'status' => 'draft',
          'organization_uuid' => $work->get('organization_uuid')->value,
          'engagement_uuid' => $work->uuid(),
          'engagement_revision' => $revision,
          'body' => json_encode($body, JSON_THROW_ON_ERROR),
          'entry_revisions' => json_encode($pins, JSON_THROW_ON_ERROR),
          'supersedes_uuid' => $prior?->uuid(),
        ]), $actor, $operation);
        foreach ($pins as $pin) {
          $row = [
            'tenant_uuid' => $actor->tenant,
            'entry_uuid' => $pin['uuid'],
            'entry_id' => $pin['id'],
            'entry_revision' => $pin['revision'],
            'invoice_uuid' => $receipt['uuid'],
          ];
          if ($prior === NULL) {
            $this->database->insert('agency_time_invoice_claim')->fields($row)->execute();
          }
          else {
            $changed = $this->database->update('agency_time_invoice_claim')->fields($row)
              ->condition('tenant_uuid', $actor->tenant)->condition('entry_uuid', $pin['uuid'])
              ->condition('invoice_uuid', $prior->uuid())->execute();
            if ($changed !== 1) {
              throw new ConflictHttpException('Invoice claim ownership changed.');
            }
          }
          $this->invoiceClaimChecks[$actor->tenant . ':' . $pin['uuid']] = [$actor->tenant, $pin['uuid'], $row];
        }
        $this->captureDocument($actor, 'invoice', $receipt, $body, $work->get('organization_uuid')->value, [$work], $sources);
        return $receipt;
      });
  }

  /**
   * Reads an immutable draft under current invoice and assigned work authority.
   */
  public function readInvoice(int $id, ?\Closure $project = NULL): array {
    return $this->timeRead('invoice', function (TimeActor $actor) use ($id, $project): array {
      $record = $this->invoiceRecord($id, $actor);
      $result = $this->invoiceProjection($record, $actor);
      if ($project !== NULL) {
        $display = $project($result);
        if ($result !== $this->invoiceProjection($this->invoiceRecord($id, $actor), $actor)) {
          throw new ConflictHttpException('Invoice changed during presentation.');
        }
        return $display;
      }
      $this->invoiceRecord($id, $actor);
      return $result;
    });
  }

  /**
   * Lists only approved current entries with no invoice claim.
   */
  public function listUnbilledApprovedEntries(int $engagement, int $after = 0, int $limit = 50): array {
    return $this->approvedPublicEntryPage($engagement, $after, $limit, 'invoice', TRUE);
  }

  /**
   * Previews current approved revisions while retaining a draft's exact claims.
   */
  public function previewInvoiceRevision(int $id): array {
    return $this->timeRead('invoice', fn(TimeActor $actor): array => $this->revisionPreview($actor, $id));
  }

  /**
   * Collects current sources under the exact prior invoice claim.
   */
  private function revisionPreview(TimeActor $actor, int $id): array {
    $record = $this->invoiceRecord($id, $actor);
    $result = $this->invoiceProjection($record, $actor);
    $result['entries'] = [];
    foreach ($result['entry_revisions'] as $pin) {
      $claim = $this->invoiceClaim($actor->tenant, $pin['uuid']);
      if ($claim === NULL || $claim['invoice_uuid'] !== $record->uuid()
        || $claim['entry_id'] !== $pin['id'] || $claim['entry_revision'] !== $pin['revision']) {
        throw new ConflictHttpException('Only the current complete invoice claim can be revised.');
      }
      [$entry, $work] = $this->statementEntry($pin['id'], $actor);
      if ($work->uuid() !== $record->get('engagement_uuid')->value || $entry->get('status')->value !== 'accepted') {
        throw new ConflictHttpException('Invoice source is no longer approved.');
      }
      $result['entries'][] = $this->publicDocumentEntry($entry, $actor);
    }
    $this->invoiceRecord($id, $actor);
    return $result;
  }

  /**
   * Newest-first bounded draft identities for an assigned work selector.
   */
  public function listInvoices(int $engagement, int $before = 0, int $limit = 25): array {
    $this->readPage($before, $limit);
    return $this->timeRead('invoice', fn(TimeActor $actor): array => $this->invoicePage($actor, $engagement, $before, $limit));
  }

  /**
   * Collects draft identities for a reviewed engagement.
   */
  private function invoicePage(TimeActor $actor, int $engagement, int $before, int $limit): array {
    $work = $this->invoiceWork($engagement, $actor);
    $query = $this->database->select('agency_time_invoice', 'i')->fields('i', ['id'])
      ->condition('tenant_uuid', $actor->tenant)->condition('engagement_uuid', $work->uuid())
      ->orderBy('id', 'DESC')->range(0, $limit);
    if ($before > 0) {
      $query->condition('id', $before, '<');
    }
    $result = [];
    foreach ($query->execute()->fetchCol() as $id) {
      $record = $this->invoiceRecord((int) $id, $actor);
      $this->assertTimeFields($record, ['id', 'uuid', 'revision_id', 'created', 'supersedes_uuid'], $actor);
      $result[] = $this->receipt($record) + [
        'created' => (int) $record->get('created')->value,
        'supersedes_uuid' => $record->get('supersedes_uuid')->value,
      ];
    }
    $this->invoiceWork($engagement, $actor);
    return $result;
  }

  /**
   * Projects immutable draft values without silently recomputing presentation.
   */
  private function invoiceProjection(TimeRecord $record, TimeActor $actor): array {
    $this->assertTimeFields($record, [
      'id', 'uuid', 'revision_id', 'status', 'organization_uuid', 'engagement_uuid',
      'engagement_revision', 'body', 'entry_revisions', 'supersedes_uuid', 'created',
    ], $actor);
    $work = $this->byUuid('agency_engagement', $record->get('engagement_uuid')->value, $actor);
    $this->assertTimeFields($work, ['id'], $actor);
    $result = $this->receipt($record) + [
      'created' => (int) $record->get('created')->value,
      'status' => $record->get('status')->value,
      'engagement' => (int) $work->id(),
      'engagement_revision' => (int) $record->get('engagement_revision')->value,
      'organization_uuid' => $record->get('organization_uuid')->value,
      'supersedes_uuid' => $record->get('supersedes_uuid')->value,
      'body' => json_decode($record->get('body')->value, TRUE, 32, JSON_THROW_ON_ERROR),
      'entry_revisions' => $this->storedInvoicePins($record, $actor),
    ];
    return $result;
  }

  /**
   * Retains the current same-tenant organization and reviewer assignment.
   */
  private function invoiceWork(int $id, TimeActor $actor): TimeRecord {
    $work = $this->workForRead($id, $actor, 'reviewer');
    $organization = $work->get('organization_uuid')->value;
    if (!is_string($organization) || !Uuid::isValid($organization)) {
      throw new AccessDeniedHttpException();
    }
    $this->environment->organization($actor->tenant, $organization);
    return $work;
  }

  /**
   * A retained invoice never grants access after its current work is rebound.
   */
  private function invoiceRecord(int $id, TimeActor $actor): TimeRecord {
    $record = $this->load('agency_time_invoice', $id, $actor);
    if ($record->get('status')->value !== 'draft') {
      throw new ConflictHttpException('Unsupported retained invoice state.');
    }
    $work = $this->byUuid('agency_engagement', $record->get('engagement_uuid')->value, $actor);
    $this->invoiceWork((int) $work->id(), $actor);
    if ($work->get('organization_uuid')->value !== $record->get('organization_uuid')->value) {
      throw new AccessDeniedHttpException();
    }
    $this->readRevision($work, (int) $record->get('engagement_revision')->value);
    return $record;
  }

  /**
   * Normalizes a bounded distinct inspected membership before fingerprinting.
   */
  private function invoiceVersions(array $versions): array {
    if (!$versions || !array_is_list($versions) || count($versions) > 100) {
      throw new \InvalidArgumentException('Use bounded invoice revision pins.');
    }
    $result = [];
    foreach ($versions as $pin) {
      if (!is_array($pin) || count($pin) !== 2 || array_diff(array_keys($pin), ['id', 'revision'])
        || !is_int($pin['id'] ?? NULL) || $pin['id'] < 1
        || !is_int($pin['revision'] ?? NULL) || $pin['revision'] < 1 || isset($result[$pin['id']])) {
        throw new \InvalidArgumentException('Use distinct positive invoice revision pins.');
      }
      $result[$pin['id']] = ['id' => $pin['id'], 'revision' => $pin['revision']];
    }
    ksort($result);
    return array_values($result);
  }

  /**
   * Validates every immutable source pin without requiring an old current head.
   */
  private function storedInvoicePins(TimeRecord $invoice, TimeActor $actor): array {
    $pins = json_decode($invoice->get('entry_revisions')->value, TRUE, 16, JSON_THROW_ON_ERROR);
    if (!is_array($pins) || !array_is_list($pins) || !$pins || count($pins) > 100) {
      throw new ConflictHttpException('Invalid retained invoice membership.');
    }
    $seen = [];
    foreach ($pins as $pin) {
      if (!is_array($pin)) {
        throw new ConflictHttpException('Invalid retained invoice membership.');
      }
      $this->assertReceiptIdentity('agency_time_entry', $pin, $actor);
      if (isset($seen[$pin['id']])) {
        throw new ConflictHttpException('Duplicate retained invoice member.');
      }
      $seen[$pin['id']] = TRUE;
      $entry = $this->readRevision($this->load('agency_time_entry', $pin['id'], $actor), $pin['revision']);
      $assignment = $this->byUuid('agency_assignment', $entry->get('assignment_uuid')->value, $actor);
      if ($assignment->get('person_uuid')->value !== $entry->get('person_uuid')->value
        || $assignment->get('capability')->value !== 'contributor'
        || $assignment->get('engagement_uuid')->value !== $invoice->get('engagement_uuid')->value) {
        throw new ConflictHttpException('Retained invoice member identity changed.');
      }
    }
    return $pins;
  }

  /**
   * Reads and locks an existing claim while the native global mutex is held.
   */
  private function invoiceClaim(string $tenant, string $entry, bool $remember = TRUE): ?array {
    $query = $this->database->select('agency_time_invoice_claim', 'c')->fields('c');
    $query->condition('tenant_uuid', $tenant)->condition('entry_uuid', $entry);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if ($row) {
      $row['entry_id'] = (int) $row['entry_id'];
      $row['entry_revision'] = (int) $row['entry_revision'];
    }
    $row = $row ?: NULL;
    if ($remember) {
      $this->invoiceClaimChecks[$tenant . ':' . $entry] ??= [$tenant, $entry, $row];
    }
    return $row;
  }

  /**
   * Refuses callbacks replacing inspected or newly written claims.
   */
  private function assertInvoiceClaimChecks(): void {
    foreach ($this->invoiceClaimChecks as [$tenant, $entry, $expected]) {
      if ($this->invoiceClaim($tenant, $entry, FALSE) !== $expected) {
        throw new ConflictHttpException('Invoice claims changed during required completion.');
      }
    }
  }

}
