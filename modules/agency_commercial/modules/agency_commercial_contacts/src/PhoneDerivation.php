<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Storage\TransactionScope;
use Drupal\agency_commercial\ContactMigration\PhoneRegion;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Derives E.164 numbers for current contact rows kept as received.
 *
 * Only the current revision of each contact is filled, in its base and
 * revision rows. Older revisions stay as recorded and stored phone values are
 * never changed. Each derived number is written to a ledger, so history
 * projections can tell a derived value from one that was received.
 */
final class PhoneDerivation {

  /**
   * The ledger of derived numbers, keyed by contact revision.
   */
  public const TABLE = 'agency_contact_phone_derivation';

  /**
   * Contacts processed per batch pass.
   */
  public const BATCH_SIZE = 200;

  private const BASE = 'agency_commercial_contact';

  private const REVISION = 'agency_commercial_contact_revision';

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Returns the ledger table definition.
   */
  public static function schema(): array {
    return [
      'description' => 'E.164 numbers derived for contact revisions that were stored without one.',
      'fields' => [
        'revision_id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
        'id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
        'e164' => ['type' => 'varchar', 'length' => 20, 'not null' => TRUE],
        'derived' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
      ],
      'primary key' => ['revision_id'],
      'indexes' => ['id' => ['id']],
    ];
  }

  /**
   * Fills one batch and advances the update sandbox.
   *
   * @return string|null
   *   A summary once finished, otherwise NULL.
   */
  public function backfill(array &$sandbox): ?string {
    $schema = $this->database->schema();
    if (!$schema->tableExists(self::TABLE) || !$schema->fieldExists(self::BASE, 'phone__e164')
      || !$schema->fieldExists(self::REVISION, 'phone__e164')) {
      $sandbox['#finished'] = 1;
      return 'Contact phone storage is not converted yet; no numbers were derived.';
    }
    // A released savepoint could still be rolled back after the update
    // sandbox has advanced. Only publish progress for a committed batch.
    if ($this->database->inTransaction()) {
      throw new \LogicException('Contact phone derivation requires its own transaction.');
    }
    $next = $sandbox;
    if (!isset($next['last'])) {
      $next['last'] = 0;
      $next['derived'] = 0;
      $next['unreadable'] = 0;
      $next['total'] = (int) $this->pending(0)->countQuery()->execute()->fetchField();
      $next['seen'] = 0;
    }
    $rows = $this->pending((int) $next['last'])->range(0, self::BATCH_SIZE)->execute()->fetchAll();
    if ($rows === []) {
      $next['#finished'] = 1;
      $sandbox = $next;
      return sprintf('Derived E.164 numbers for %d contacts. %d stored phones could not be read and are listed on the contact phone report.', $next['derived'], $next['unreadable']);
    }
    $region = PhoneRegion::resolve();
    $util = PhoneNumberUtil::getInstance();
    $transaction = $this->database->startTransaction();
    try {
      foreach ($rows as $row) {
        $next['last'] = (int) $row->id;
        $next['seen']++;
        try {
          $e164 = $util->format($util->parse((string) $row->phone__value, $region), PhoneNumberFormat::E164);
        }
        catch (NumberParseException) {
          $next['unreadable']++;
          continue;
        }
        // Each write repeats the read conditions, so a concurrent change wins.
        $base = $this->database->update(self::BASE)->fields(['phone__e164' => $e164])
          ->condition('id', $row->id)->condition('revision_id', $row->revision_id)
          ->condition('phone__value', $row->phone__value)->isNull('phone__e164')->execute();
        $revision = $this->database->update(self::REVISION)->fields(['phone__e164' => $e164])
          ->condition('revision_id', $row->revision_id)
          ->condition('phone__value', $row->phone__value)->isNull('phone__e164')->execute();
        if ($base !== 1 || $revision !== 1) {
          throw new \RuntimeException('Contact phone rows changed during derivation; run the update again.');
        }
        $this->database->insert(self::TABLE)->fields([
          'revision_id' => $row->revision_id,
          'id' => $row->id,
          'e164' => $e164,
          'derived' => $this->time->getRequestTime(),
        ])->execute();
        $next['derived']++;
      }
      TransactionScope::commit($transaction);
    }
    catch (\Throwable $error) {
      TransactionScope::rollBack($this->database, $transaction);
      throw $error;
    }
    $next['#finished'] = $next['total'] > 0 ? min(0.99, $next['seen'] / $next['total']) : 0.99;
    $sandbox = $next;
    return NULL;
  }

  /**
   * Returns derived numbers for one contact, keyed by revision ID.
   *
   * @return array<int, string>
   *   Derived E.164 numbers.
   */
  public static function derived(Connection $database, int $id): array {
    if (!$database->schema()->tableExists(self::TABLE)) {
      return [];
    }
    $rows = $database->select(self::TABLE, 'd')->fields('d', ['revision_id', 'e164'])
      ->condition('id', $id)->execute()->fetchAllKeyed();
    return array_combine(array_map('intval', array_keys($rows)), array_map('strval', $rows));
  }

  /**
   * Selects current rows with a stored phone and no E.164 number.
   */
  private function pending(int $after): SelectInterface {
    return $this->database->select(self::BASE, 'c')->fields('c', ['id', 'revision_id', 'phone__value'])
      ->isNotNull('c.phone__value')->condition('c.phone__value', '', '<>')->isNull('c.phone__e164')
      ->condition('c.id', $after, '>')->orderBy('c.id');
  }

}
