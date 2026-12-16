<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;

/**
 * Supplies immutable authorized sources for transactional presentation.
 */
trait TimeDocumentCapture {

  /**
   * Captures presentation on a first mutation, never on an exact retry.
   */
  private function captureDocument(TimeActor $actor, string $kind, array $receipt, array $body, string $organization, array $works, array $entries): void {
    if (!$this->environment instanceof TimeDocumentPresentationInterface) {
      return;
    }
    $type = match ($kind) {
      'statement' => 'agency_statement',
      'invoice' => 'agency_time_invoice',
      default => throw new \LogicException('Unknown document presentation kind.'),
    };
    $this->assertReceiptIdentity($type, $receipt, $actor);
    $document = $this->readRevision($this->load($type, $receipt['id'], $actor), $receipt['revision']);
    $this->assertTimeFields($document, ['created'], $actor);
    $sources = [
      'document_created' => (int) $document->get('created')->value,
      'organization_uuid' => $organization,
      'engagements' => [],
      'entries' => [],
    ];
    foreach ($works as $work) {
      $sources['engagements'][] = $this->documentSource($work, $actor, $kind);
    }
    foreach ($entries as [$engagementUuid, $entry]) {
      $sources['entries'][] = $this->documentSource($entry, $actor, $kind) + ['engagement_uuid' => $engagementUuid];
    }
    $this->environment->captureDocument($actor, $kind, $receipt, $body, $sources);
  }

  /**
   * Source language is the actual native fact, never the recipient locale.
   */
  private function documentSource(TimeRecord $record, TimeActor $actor, string $kind): array {
    $names = match ($record->getEntityTypeId()) {
      'agency_engagement' => ['title'],
      'agency_time_entry' => $kind === 'invoice' ? ['public_summary', 'task_label'] : ['public_summary'],
      default => throw new \LogicException('Unknown public document source.'),
    };
    $this->assertTimeFields($record, array_merge(['id', 'uuid', 'revision_id'], $names), $actor);
    $source = ['entity_type' => $record->getEntityTypeId()] + $this->receipt($record) + [
      'langcode' => $record->language()->getId(),
      'fields' => [],
    ];
    foreach ($names as $name) {
      $field = $record->get($name);
      $source['fields'][$name] = [
        'value' => $field->value,
        'source_hash' => hash('sha256', json_encode($field->getValue(), JSON_THROW_ON_ERROR)),
      ];
    }
    if ($kind === 'invoice' && $record->getEntityTypeId() === 'agency_time_entry') {
      $this->assertTimeFields($record, ['person_uuid'], $actor);
      $source['person_uuid'] = $record->get('person_uuid')->value;
    }
    return $source;
  }

}
