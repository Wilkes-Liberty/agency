<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\Core\KeyValueStore\KeyValueStoreInterface;

/**
 * Reads delivery markers without loading submission payloads.
 *
 * The host supplies an existing key-value collection written by
 * {@see RequestDelivery}. This class reads that collection only: no
 * submission is loaded, so submitted data cannot reach a caller through
 * it. No default hatch or service is installed.
 */
final class DeliveryStatus {

  /**
   * No delivery record: never queued, not yet attempted, or a failed attempt.
   */
  public const ABSENT = 'absent';

  /**
   * A create was started and its outcome is not recorded.
   */
  public const PENDING = 'pending';

  /**
   * The backend accepted the request.
   */
  public const DELIVERED = 'delivered';

  /**
   * A ticket key as a service desk issues it: a short token, not a URL.
   */
  public const EXTERNAL_KEY = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D';

  /**
   * Maximum pending ids returned by {@link listPending()}.
   */
  public const PENDING_LIST_LIMIT = 50;

  /**
   * Maximum delivery records examined in one lookup scan.
   */
  public const SCAN_CAP = 10000;

  public function __construct(
    private readonly KeyValueStoreInterface $delivery,
    private readonly string $pendingMarker = RequestDelivery::PENDING_MARKER,
  ) {}

  /**
   * Reports the delivery state of one submission.
   *
   * @param int $submissionId
   *   Positive source submission id.
   *
   * @return array{status: string, external_key: string|null, withheld: bool}
   *   The status, the ticket key when it is a plain key, and whether a stored
   *   value was withheld because it was not one.
   */
  public function lookup(int $submissionId): array {
    if ($submissionId < 1) {
      throw new \InvalidArgumentException('Invalid delivery submission id.');
    }
    $stored = $this->delivery->get((string) $submissionId);
    if ($stored === NULL) {
      return ['status' => self::ABSENT, 'external_key' => NULL, 'withheld' => FALSE];
    }
    if ($stored === $this->pendingMarker) {
      return ['status' => self::PENDING, 'external_key' => NULL, 'withheld' => FALSE];
    }
    if (is_string($stored) && preg_match(self::EXTERNAL_KEY, $stored) === 1) {
      return ['status' => self::DELIVERED, 'external_key' => $stored, 'withheld' => FALSE];
    }
    // Something is recorded, so a request exists; what is recorded is not a
    // key, so it is not repeated.
    return ['status' => self::DELIVERED, 'external_key' => NULL, 'withheld' => TRUE];
  }

  /**
   * Finds the submission whose stored ticket key equals $externalKey.
   *
   * Comparison is exact. A stored URL, token, array or substring match is
   * not a hit. Keys that are not submission ids are skipped.
   *
   * @param string $externalKey
   *   Ticket key as a service desk issues it.
   *
   * @return array{status: string, submission: int|null, external_key: string|null, withheld: bool}
   *   Delivered with the submission id and key, or absent. Stored URLs,
   *   tokens and arrays never match.
   *
   * @throws \InvalidArgumentException
   *   When $externalKey is not a plain ticket key.
   */
  public function lookupByExternalKey(string $externalKey): array {
    if (preg_match(self::EXTERNAL_KEY, $externalKey) !== 1) {
      throw new \InvalidArgumentException('Invalid external key.');
    }
    $n = 0;
    foreach ($this->sortedRecords() as $id => $stored) {
      if ($n++ >= self::SCAN_CAP) {
        break;
      }
      $submission = $this->submissionId($id);
      if ($submission === NULL) {
        continue;
      }
      if (is_string($stored) && $stored === $externalKey) {
        return [
          'status' => self::DELIVERED,
          'submission' => $submission,
          'external_key' => $stored,
          'withheld' => FALSE,
        ];
      }
    }
    return [
      'status' => self::ABSENT,
      'submission' => NULL,
      'external_key' => NULL,
      'withheld' => FALSE,
    ];
  }

  /**
   * Lists submission ids whose delivery record is the pending marker.
   *
   * @return list<int>
   *   At most {@link PENDING_LIST_LIMIT} ids, in ascending numeric order.
   */
  public function listPending(): array {
    $out = [];
    $n = 0;
    foreach ($this->sortedRecords() as $id => $stored) {
      if ($n++ >= self::SCAN_CAP) {
        break;
      }
      if ($stored !== $this->pendingMarker) {
        continue;
      }
      $submission = $this->submissionId($id);
      if ($submission === NULL) {
        continue;
      }
      $out[] = $submission;
      if (count($out) >= self::PENDING_LIST_LIMIT) {
        break;
      }
    }
    return $out;
  }

  /**
   * Delivery records keyed by store key, in stable numeric-ish order.
   *
   * @return array<string, mixed>
   *   The bounded collection.
   */
  private function sortedRecords(): array {
    $all = $this->delivery->getAll();
    $ids = array_keys($all);
    natsort($ids);
    $ordered = [];
    foreach ($ids as $id) {
      $ordered[(string) $id] = $all[$id];
    }
    return $ordered;
  }

  /**
   * Parses a store key as a submission id.
   */
  private function submissionId(mixed $key): ?int {
    $id = filter_var($key, FILTER_VALIDATE_INT, [
      'options' => ['min_range' => 1, 'max_range' => 2147483647],
    ]);
    return $id === FALSE ? NULL : $id;
  }

}
