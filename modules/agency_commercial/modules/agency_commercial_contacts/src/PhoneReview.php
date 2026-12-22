<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactMigration\PhoneNormalizer;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;

/**
 * Sorts stored phones without an E.164 number into two groups.
 *
 * "Unreadable" phones cannot be read as phone numbers and need a person to
 * correct them. "Derivable" phones can be read; they were written without a
 * number, for example by a transfer, and the derivation fills them in.
 */
final class PhoneReview {

  /**
   * The phone cannot be read as a phone number.
   */
  public const UNREADABLE = 'unreadable';

  /**
   * The phone can be read; its E.164 number has not been derived yet.
   */
  public const DERIVABLE = 'derivable';

  /**
   * Rows read per query while counting.
   */
  private const CHUNK = 500;

  public function __construct(
    private readonly Connection $database,
    private readonly PhoneNormalizer $phones,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Reports whether contact phone storage has been converted.
   */
  public function ready(): bool {
    return $this->database->schema()->fieldExists('agency_commercial_contact', 'phone__e164');
  }

  /**
   * Classifies one stored phone that has no E.164 number.
   */
  public function status(string $phone): string {
    return $this->phones->readable($phone) ? self::DERIVABLE : self::UNREADABLE;
  }

  /**
   * Counts a tenant's phones without an E.164 number, by group.
   *
   * Reading every pending phone is the costly part, so the result is cached
   * under a fingerprint of the tenant's pending rows and the phone region.
   * Any write that changes those rows, or a region change, misses the cache.
   *
   * @return array{unreadable: int, derivable: int}
   *   The counts.
   */
  public function counts(string $tenant): array {
    if (!$this->ready()) {
      return [self::UNREADABLE => 0, self::DERIVABLE => 0];
    }
    $key = 'agency_commercial_contacts:phone_review:' . $tenant . ':' . $this->signature($tenant);
    $cached = $this->cache->get($key);
    if ($cached !== FALSE && is_array($cached->data)) {
      return [
        self::UNREADABLE => (int) ($cached->data[self::UNREADABLE] ?? 0),
        self::DERIVABLE => (int) ($cached->data[self::DERIVABLE] ?? 0),
      ];
    }
    $unreadable = 0;
    $derivable = 0;
    $after = 0;
    do {
      $rows = UnreadablePhones::query($this->database, $tenant)
        ->condition('c.id', $after, '>')
        ->range(0, self::CHUNK)
        ->execute()
        ->fetchAll();
      foreach ($rows as $row) {
        $after = (int) $row->id;
        if ($this->status((string) $row->phone__value) === self::UNREADABLE) {
          $unreadable++;
        }
        else {
          $derivable++;
        }
      }
    } while (count($rows) === self::CHUNK);
    $counts = [self::UNREADABLE => $unreadable, self::DERIVABLE => $derivable];
    $this->cache->set($key, $counts);
    return $counts;
  }

  /**
   * Fingerprints the stored phones that have no E.164 number.
   *
   * The fingerprint covers the phone region, the number of such rows and the
   * newest revision among them, optionally for one tenant. It is empty when
   * there are none. A sweep that found nothing more to derive records it;
   * the next sweep is skipped until a write or a region change alters it.
   */
  public function signature(?string $tenant = NULL): string {
    if (!$this->ready()) {
      return '';
    }
    $query = $this->database->select('agency_commercial_contact', 'c')
      ->isNotNull('c.phone__value')->condition('c.phone__value', '', '<>')->isNull('c.phone__e164');
    if ($tenant !== NULL) {
      $query->condition('c.tenant_uuid', $tenant);
    }
    $query->addExpression('COUNT(*)', 'pending');
    $query->addExpression('MAX(c.revision_id)', 'latest');
    $row = $query->execute()->fetchAssoc() ?: [];
    $pending = (int) ($row['pending'] ?? 0);
    return $pending === 0 ? '' : sprintf('%s:%d:%d', $this->phones->region(), $pending, (int) ($row['latest'] ?? 0));
  }

}
