<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactMigration\PhoneNormalizer;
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
   * @return array{unreadable: int, derivable: int}
   *   The counts.
   */
  public function counts(string $tenant): array {
    $unreadable = 0;
    $derivable = 0;
    $after = 0;
    while ($this->ready()) {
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
      if (count($rows) < self::CHUNK) {
        break;
      }
    }
    return [self::UNREADABLE => $unreadable, self::DERIVABLE => $derivable];
  }

  /**
   * Fingerprints the stored phones that have no E.164 number.
   *
   * A sweep that found nothing to derive records this value; the next one is
   * skipped until a write changes it.
   */
  public function signature(): string {
    if (!$this->ready()) {
      return '';
    }
    $query = $this->database->select('agency_commercial_contact', 'c')
      ->isNotNull('c.phone__value')->condition('c.phone__value', '', '<>')->isNull('c.phone__e164');
    $query->addExpression('COUNT(*)', 'pending');
    $query->addExpression('MAX(c.revision_id)', 'latest');
    $row = $query->execute()->fetchAssoc() ?: [];
    return sprintf('%d:%d', (int) ($row['pending'] ?? 0), (int) ($row['latest'] ?? 0));
  }

}
