<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Migration;

use Drupal\agency_engagement\TimeInput;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Reconstructs closed native amendment fields for inverse proof.
 *
 * Host adapters restore tracker context and legacy actor columns outside this
 * helper. Agency never carries tracker identifiers in proposed values.
 *
 * @internal
 */
final class TimeAmendmentInverse {

  /**
   * Revalidates stored proposal bytes against the closed TimeInput schema.
   *
   * @param string|array<string, mixed> $encoded
   *   JSON proposal bytes or an already-decoded associative array.
   *
   * @return array<string, mixed>
   *   Normalized Agency proposal without host tracker keys.
   */
  public static function proposedValues(string|array|null $encoded): array {
    if ($encoded === NULL) {
      throw new ConflictHttpException('Amendment proposal is unavailable.');
    }
    if (is_string($encoded)) {
      try {
        $values = json_decode($encoded, TRUE, 16, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException) {
        throw new ConflictHttpException('Amendment proposal is unavailable.');
      }
    }
    else {
      $values = $encoded;
    }
    if (!is_array($values)) {
      throw new ConflictHttpException('Amendment proposal is unavailable.');
    }
    $input = [
      'mode' => $values['input_mode'] ?? NULL,
      'date' => $values['entry_date'] ?? NULL,
      'timezone' => $values['timezone'] ?? NULL,
      'note' => $values['note'] ?? NULL,
    ];
    if ($input['mode'] === 'interval') {
      $input += ['start' => $values['started_at'] ?? NULL, 'end' => $values['ended_at'] ?? NULL];
    }
    else {
      $input['seconds'] = $values['seconds'] ?? NULL;
    }
    foreach (['public_summary', 'task_label', 'billable'] as $name) {
      if (array_key_exists($name, $values)) {
        $input[$name] = $values[$name];
      }
    }
    try {
      $normalized = TimeInput::normalize($input);
    }
    catch (\InvalidArgumentException) {
      throw new ConflictHttpException('Amendment proposal contains unqualified fields.');
    }
    ksort($normalized);
    ksort($values);
    if ($normalized !== $values) {
      throw new ConflictHttpException('Amendment proposal contains unqualified fields.');
    }
    return $normalized;
  }

  /**
   * Builds the closed native inverse shape from retained amendment fields.
   *
   * @param array<string, mixed> $native
   *   Exact native amendment fields: id, revision, source_revision, status,
   *   reason, proposed_values, review_reason, reviewed_at and entry_revision.
   *
   * @return array<string, mixed>
   *   Byte-comparable Agency inverse without host actor or tracker columns.
   */
  public static function fromNative(array $native): array {
    $status = (string) ($native['status'] ?? '');
    if (!in_array($status, ['pending', 'approved', 'returned'], TRUE)) {
      throw new \UnexpectedValueException('amendment_status_unmapped');
    }
    foreach (['id', 'revision', 'source_revision'] as $key) {
      if (!is_int($native[$key] ?? NULL) || $native[$key] < 1) {
        throw new \UnexpectedValueException('amendment_identity_unmapped');
      }
    }
    if (!is_string($native['reason'] ?? NULL)) {
      throw new \UnexpectedValueException('amendment_reason_unmapped');
    }
    $reviewedAt = $native['reviewed_at'] ?? NULL;
    $entryRevision = $native['entry_revision'] ?? NULL;
    if ($reviewedAt !== NULL && (!is_int($reviewedAt) || $reviewedAt < 1)) {
      throw new \UnexpectedValueException('amendment_review_unmapped');
    }
    if ($entryRevision !== NULL && (!is_int($entryRevision) || $entryRevision < 1)) {
      throw new \UnexpectedValueException('amendment_entry_revision_unmapped');
    }
    return [
      'id' => $native['id'],
      'revision' => $native['revision'],
      'source_revision' => $native['source_revision'],
      'status' => $status,
      'reason' => $native['reason'],
      'proposed' => self::proposedValues($native['proposed_values'] ?? NULL),
      'review_reason' => (string) ($native['review_reason'] ?? ''),
      'reviewed_at' => $reviewedAt,
      'entry_revision' => $entryRevision,
    ];
  }

  /**
   * Refuses unless native fields reconstruct the exact expected inverse.
   *
   * @param array<string, mixed> $native
   *   Retained native amendment fields.
   * @param array<string, mixed> $expected
   *   Closed Agency inverse shape from fromNative().
   */
  public static function prove(array $native, array $expected): void {
    if (self::fromNative($native) !== $expected) {
      throw new \UnexpectedValueException('amendment_inverse_drift');
    }
  }

}
