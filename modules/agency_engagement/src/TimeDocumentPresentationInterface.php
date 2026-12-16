<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Freezes installation-owned document presentation in the native transaction.
 */
interface TimeDocumentPresentationInterface {

  /**
   * Stores reviewed presentation once, after the immutable native document.
   *
   * Uses the same database connection and owned root transaction. Sources are
   * already authorized public descriptors with exact identity/revision, actual
   * language (including und), field values and full-field hashes. The host must
   * resolve verified identity labels and recipient preferences without changing
   * native prices, body or sources, replacing/committing the transaction, or
   * performing external effects. Required adapters throw when unavailable.
   *
   * Each entry includes engagement_uuid and retains its order within that work.
   * This identifies its statement group even when input revisions interleave.
   *
   * Exact retries do not call capture again. A host requiring presentation must
   * implement TimeCommandCompletionInterface and verify the retained matching
   * presentation before commit on both mutation and retry. Its absence refuses
   * the operation; presentation is never silently optional for that host.
   */
  public function captureDocument(TimeActor $actor, string $kind, array $receipt, array $snapshot, array $sources): void;

}
