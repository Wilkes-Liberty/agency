<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Commits bounded intake, its original receipt and required evidence.
 *
 * Host ports retain identifiers and current record/contact authorization.
 * The writer must enforce entry permission and persist its required evidence on
 * this connection. No default port, route or storage authority is installed.
 */
final class OpportunityRequests {

  private const FIELDS = ['title', 'owner', 'source', 'organization_name', 'contact', 'next_action', 'next_action_at'];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly string $receipts,
    private readonly string $lockPrefix,
    private readonly string $externalField,
    private readonly \Closure $loadRecord,
    private readonly \Closure $recordAllowed,
    private readonly \Closure $contactAllowed,
    private readonly \Closure $writeRecord,
    private readonly \Closure $resetRecords,
  ) {
    if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $receipts)
      || !preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $lockPrefix)
      || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $externalField)
      || in_array($externalField, self::FIELDS, TRUE)) {
      throw new \InvalidArgumentException('Invalid opportunity intake storage contract.');
    }
  }

  /**
   * Preserves the first input fingerprint even after an operator edits the row.
   *
   * Ports load fresh records and enforce current access on every replay. The
   * source-review caller supplies its server-owned linkage field; agent calls
   * cannot provide that field. PostgreSQL locks serialize first arrivals.
   */
  public function persist(array $values, string $key, bool $agent, string $request): ContentEntityInterface {
    $allowed = $agent ? self::FIELDS : [...self::FIELDS, $this->externalField];
    if (array_diff(array_keys($values), $allowed)
      || !preg_match('/^[A-Za-z0-9-]{16,100}$/D', $request)
      || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
      throw new \InvalidArgumentException('Invalid opportunity intake fields or request key.');
    }
    foreach ($values as $name => $value) {
      if (in_array($name, ['owner', 'contact'], TRUE) ? !is_int($value) || $value < 1 : !is_string($value) || strlen($value) > 1024) {
        throw new \InvalidArgumentException('Invalid opportunity intake value.');
      }
    }
    if ($this->database->driver() !== 'pgsql') {
      throw new \LogicException('Opportunity intake requires PostgreSQL writer exclusion.');
    }
    ksort($values);
    $fingerprint = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    $transaction = $this->database->startTransaction();
    try {
      $this->database->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [':key' => $this->lockPrefix . $key]);
      $receipt = $this->database->select($this->receipts, 'r')->fields('r')->condition('request_key', $key)->execute()->fetchAssoc();
      if ($receipt) {
        if (!hash_equals($receipt['input_hash'], $fingerprint)) {
          throw new \InvalidArgumentException('This intake request key was already used with different input.');
        }
        $record = ($this->loadRecord)((int) $receipt['opportunity_id']);
        if (!$record instanceof ContentEntityInterface || ($this->recordAllowed)($record, $agent) !== TRUE) {
          throw new AccessDeniedHttpException('Opportunity is no longer available to this credential.');
        }
      }
      else {
        if (isset($values['contact']) && ($this->contactAllowed)($values['contact'], $agent) !== TRUE) {
          throw new AccessDeniedHttpException('Contact is not available for automated intake.');
        }
        $record = ($this->writeRecord)($values + ['stage' => 'inbound'], $agent);
        if (!$record instanceof ContentEntityInterface || (int) $record->id() < 1) {
          throw new \LogicException('Opportunity writer did not persist a record.');
        }
        $this->database->insert($this->receipts)->fields([
          'request_key' => $key,
          'input_hash' => $fingerprint,
          'opportunity_id' => (int) $record->id(),
          'created' => $this->time->getCurrentTime(),
        ])->execute();
      }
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
