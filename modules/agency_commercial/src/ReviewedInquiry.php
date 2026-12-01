<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Commits an explicitly reviewed source, its opportunity and required evidence.
 *
 * The host retains the writer's identifiers and policies. Delivery observation
 * is read-only; this boundary never dispatches external work.
 */
final class ReviewedInquiry {

  public function __construct(
    private readonly Connection $database,
    private readonly InquirySource $source,
    private readonly string $externalField,
    private readonly \Closure $persist,
    private readonly \Closure $evidence,
    private readonly \Closure $resetRecords,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $externalField) || $externalField === 'source') {
      throw new \InvalidArgumentException('Invalid inquiry linkage field.');
    }
  }

  /**
   * Rechecks source and authorization before replaying a shared receipt.
   */
  public function approve(int $id, string $token, array $values, bool $sales): ContentEntityInterface {
    if ($this->database->driver() !== 'pgsql') {
      throw new \LogicException('Inquiry review requires PostgreSQL writer exclusion.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select('webform_submission', 's')->fields('s', ['sid'])->condition('sid', $id);
      $query->forUpdate();
      $query->execute();
      $inspection = $this->source->inspect($id);
      $source = $inspection['source'];
      if (!$sales || !hash_equals($inspection['token'], $token)
        || array_key_exists($this->externalField, $values) || array_key_exists('source', $values)) {
        throw new \InvalidArgumentException('Review the current source; linkage is server-owned.');
      }
      $values += ['source' => 'inbound', $this->externalField => $inspection['reference']];
      $record = ($this->persist)($values, hash('sha256', 'source:' . $source->uuid()), FALSE, $source->uuid());
      if (!$record instanceof ContentEntityInterface || (int) $record->id() < 1) {
        throw new \LogicException('Inquiry writer did not persist a record.');
      }
      ($this->evidence)($record, $source->uuid(), $token);
      IntakeTransaction::commit($transaction);
      return $record;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      ($this->resetRecords)();
      throw $error;
    }
  }

}
