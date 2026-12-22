<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\ContactMigration\PhoneRegion;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\State\StateInterface;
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

  /**
   * State key listing contacts whose base and revision rows disagree.
   */
  public const MISMATCHES = 'agency_commercial_contacts.phone_derivation_mismatches';

  /**
   * Most contact IDs kept in the mismatch list; the count is always exact.
   */
  public const MISMATCH_LIMIT = 1000;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private ?StateInterface $state = NULL,
  ) {
    // Host update hooks written before the mismatch list was added still work.
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
    $this->state ??= \Drupal::state();
  }

  /**
   * Returns contacts the last backfill skipped because their rows disagree.
   *
   * @return array{count: int, ids: int[]}
   *   The exact number skipped and up to MISMATCH_LIMIT contact IDs.
   */
  public static function mismatches(StateInterface $state): array {
    $recorded = $state->get(self::MISMATCHES);
    if (!is_array($recorded) || !is_int($recorded['count'] ?? NULL) || !is_array($recorded['ids'] ?? NULL)) {
      return ['count' => 0, 'ids' => []];
    }
    return ['count' => $recorded['count'], 'ids' => array_values(array_map('intval', $recorded['ids']))];
  }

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
    if (!isset($sandbox['last'])) {
      $sandbox['last'] = 0;
      $sandbox['derived'] = 0;
      $sandbox['unreadable'] = 0;
      $sandbox['total'] = (int) $this->pending(0)->countQuery()->execute()->fetchField();
      $sandbox['seen'] = 0;
      $sandbox['mismatched'] = 0;
      $sandbox['mismatched_ids'] = [];
      $this->state->delete(self::MISMATCHES);
    }
    $rows = $this->pending((int) $sandbox['last'])->range(0, self::BATCH_SIZE)->execute()->fetchAll();
    if ($rows === []) {
      $sandbox['#finished'] = 1;
      $summary = sprintf('Derived E.164 numbers for %d contacts. %d stored phones could not be read and are listed on the contact phone report.', $sandbox['derived'], $sandbox['unreadable']);
      if ($sandbox['mismatched'] > 0) {
        $summary .= sprintf(' %d contacts were skipped because their current and revision phone rows disagree; they are listed on the contact phone report.', $sandbox['mismatched']);
      }
      return $summary;
    }
    $region = PhoneRegion::resolve();
    foreach ($rows as $row) {
      $e164 = self::normalize((string) $row->phone__value, $region);
      if ($e164 === NULL) {
        $sandbox['last'] = (int) $row->id;
        $sandbox['seen']++;
        $sandbox['unreadable']++;
        continue;
      }
      // One transaction per contact keeps base, revision and ledger together.
      $transaction = $this->database->startTransaction();
      try {
        // Each write repeats the read conditions, so a concurrent change wins.
        $base = $this->database->update(self::BASE)->fields(['phone__e164' => $e164])
          ->condition('id', $row->id)->condition('revision_id', $row->revision_id)
          ->condition('phone__value', $row->phone__value)->isNull('phone__e164')->execute();
        $revision = $this->database->update(self::REVISION)->fields(['phone__e164' => $e164])
          ->condition('revision_id', $row->revision_id)
          ->condition('phone__value', $row->phone__value)->isNull('phone__e164')->execute();
        $written = $base === 1 && $revision === 1;
        if ($written) {
          $this->database->insert(self::TABLE)->fields([
            'revision_id' => $row->revision_id,
            'id' => $row->id,
            'e164' => $e164,
            'derived' => $this->time->getRequestTime(),
          ])->execute();
        }
        else {
          $transaction->rollBack();
        }
      }
      catch (\Throwable $error) {
        $transaction->rollBack();
        throw $error;
      }
      unset($transaction);
      $sandbox['last'] = (int) $row->id;
      $sandbox['seen']++;
      if ($written) {
        $sandbox['derived']++;
      }
      elseif ($base !== 0 || $revision !== 0) {
        // The current row and its revision row hold different phones, so
        // neither can be filled safely. Record the contact for review and
        // continue; a rerun would meet the same rows again.
        $this->recordMismatch($sandbox, (int) $row->id);
      }
      // When neither row matched, a native write changed the contact after it
      // was read; it wins.
    }
    $sandbox['#finished'] = $sandbox['total'] > 0 ? min(0.99, $sandbox['seen'] / $sandbox['total']) : 0.99;
    return NULL;
  }

  /**
   * Adds one skipped contact to the list the review report reads.
   */
  private function recordMismatch(array &$sandbox, int $id): void {
    $sandbox['mismatched']++;
    if (count($sandbox['mismatched_ids']) < self::MISMATCH_LIMIT) {
      $sandbox['mismatched_ids'][] = $id;
    }
    $this->state->set(self::MISMATCHES, ['count' => $sandbox['mismatched'], 'ids' => $sandbox['mismatched_ids']]);
  }

  /**
   * Returns the E.164 form of a stored phone, or NULL when it cannot be read.
   *
   * Uses the same rule as interactive input: the number must parse in the
   * region and have a possible length.
   */
  public static function normalize(string $phone, string $region): ?string {
    $util = PhoneNumberUtil::getInstance();
    try {
      $number = $util->parse($phone, $region);
    }
    catch (NumberParseException) {
      return NULL;
    }
    return $util->isPossibleNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : NULL;
  }

  /**
   * Deletes ledger rows for a deleted contact or revision.
   */
  public static function forget(Connection $database, int $id, ?int $revision = NULL): void {
    if (!$database->schema()->tableExists(self::TABLE)) {
      return;
    }
    $delete = $database->delete(self::TABLE)->condition('id', $id);
    if ($revision !== NULL) {
      $delete->condition('revision_id', $revision);
    }
    $delete->execute();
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
    $query = $database->select(self::TABLE, 'd')->fields('d', ['revision_id', 'e164'])
      ->condition('id', $id)->orderBy('revision_id');
    if ($database->inTransaction()) {
      // Use a current read even inside a repeatable-read snapshot.
      $query->forUpdate();
    }
    $rows = $query->execute()->fetchAllKeyed();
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
