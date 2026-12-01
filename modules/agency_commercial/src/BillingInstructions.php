<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;

/**
 * Operator-issued immutable instructions with explicit current evidence ports.
 */
final class BillingInstructions {

  /**
   * Constructs explicit storage, authorization, source and audit adapters.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly string $instructions,
    private readonly string $dispatch,
    private readonly string $lockPrefix,
    private readonly \Closure $authorizeActor,
    private readonly \Closure $configuration,
    private readonly \Closure $sourceEvidence,
    private readonly \Closure $actorId,
    private readonly \Closure $uuid,
    private readonly \Closure $confirmationKey,
    private readonly \Closure $evidence,
  ) {
    foreach ([$instructions, $dispatch] as $table) {
      if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid billing instruction storage mapping.');
      }
    }
    if (!preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $lockPrefix)) {
      throw new \InvalidArgumentException('Invalid instruction lock namespace.');
    }
  }

  /**
   * Parses familiar decimal input without floats and loads current authority.
   */
  public function prepare(int $profileId, int $opportunityId, string $amount, string $currency, int $expectedReview): array {
    ($this->authorizeActor)();
    $settings = $this->settings();
    $scale = $settings['currency_scales'][$currency] ?? NULL;
    if (!preg_match('/^[A-Z]{3}$/D', $currency) || !is_int($scale) || $scale < 0 || $scale > 3 || !preg_match('/^(0|[1-9][0-9]{0,15})(?:\.([0-9]{1,3}))?$/D', $amount, $parts)
      || strlen($parts[2] ?? '') > $scale) {
      throw new \InvalidArgumentException('Enter an exact positive amount in a configured currency.');
    }
    $units = ltrim($parts[1] . str_pad($parts[2] ?? '', $scale, '0'), '0');
    if ($units === '' || strlen($units) > 16 || strlen($units) === 16 && strcmp($units, '9007199254740991') > 0) {
      throw new \InvalidArgumentException('Amount is outside supported exact minor units.');
    }
    $transaction = $this->database->startTransaction();
    try {
      $facts = $this->facts($profileId, $opportunityId, $expectedReview);
      $draft = [
        'profile_id' => $profileId,
        'opportunity_id' => $opportunityId,
        'review_id' => $expectedReview,
        'prepared_by' => $this->actor(),
        'expires_at' => time() + 900,
        'amount' => ['currency' => $currency, 'minorUnits' => $units, 'scale' => $scale],
        'settings' => $settings,
        'facts' => $facts,
      ];
      $draft['token'] = $this->confirmationToken($draft);
      IntakeTransaction::commit($transaction);
      return $draft;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Serializes actor/key and profile authority, with required atomic audit.
   */
  public function issue(array $draft, int $expectedReview, string $commandKey): array {
    ($this->authorizeActor)();
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $commandKey)) {
      throw new \InvalidArgumentException('A valid command key is required.');
    }
    $this->validateDraft($draft, $expectedReview);
    $token = $draft['token'];
    unset($draft['token']);
    if (!is_string($token) || !hash_equals($this->confirmationToken($draft), $token)
      || ($draft['prepared_by'] ?? NULL) !== $this->actor()
      || ($draft['review_id'] ?? NULL) !== $expectedReview) {
      throw new \LogicException('Reload the instruction confirmation.');
    }
    $input = $draft;
    unset($input['expires_at']);
    $inputHash = hash('sha256', self::json($input));
    $key = hash('sha256', $this->actor() . ':' . $commandKey);
    $transaction = $this->database->startTransaction();
    try {
      if ($this->database->driver() !== 'pgsql') {
        throw new \LogicException('Instruction issuance requires PostgreSQL serialization.');
      }
      $this->database->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [':key' => $this->lockPrefix . $key]);
      ($this->authorizeActor)();
      $prior = $this->database->select($this->instructions, 'i')->fields('i')->condition('command_key', $key)->execute()->fetchAssoc();
      if ($prior) {
        if (!hash_equals($prior['input_hash'], $inputHash)) {
          throw new \LogicException('Command key has different instruction facts.');
        }
        IntakeTransaction::commit($transaction);
        return [
          'instruction' => json_decode($prior['instruction'], TRUE, flags: JSON_THROW_ON_ERROR),
          'digest' => $prior['digest'],
        ];
      }
      $facts = $this->facts($draft['profile_id'], $draft['opportunity_id'], $expectedReview);
      if ($draft['expires_at'] < time() || $draft['expires_at'] > time() + 900 || !hash_equals(self::json($facts), self::json($draft['facts']))
        || !hash_equals(self::json($this->settings()), self::json($draft['settings']))) {
        throw new \LogicException('Current evidence changed. Prepare and confirm again.');
      }
      $settings = $draft['settings'];
      $id = ($this->uuid)();
      if (!is_string($id) || !Uuid::isValid($id)) {
        throw new \LogicException('Instruction identity is unavailable.');
      }
      $instruction = [
        'schemaVersion' => '1',
        'instructionId' => $id,
        'instructionVersion' => 1,
        'merchantId' => $settings['merchant_id'],
        'buyer' => ['profileId' => $facts['profile_uuid'], 'accountNumber' => $facts['account_number']],
        'origin' => [
          'kind' => 'one_off',
          'sourceId' => $settings['source_id'] . ':' . $facts['opportunity_uuid'],
          'sourceRevision' => $facts['opportunity_revision'],
          'agreementId' => $facts['sow_uuid'],
        ],
        'authorization' => [
          'reviewId' => (string) $expectedReview,
          'digest' => $facts['token'],
          'policyVersion' => $facts['policy_version'],
        ],
        'amount' => $draft['amount'],
        'issuedAt' => gmdate('Y-m-d\TH:i:s\Z'),
      ];
      $wire = self::json($instruction);
      $digest = hash('sha256', $wire);
      $this->database->insert($this->instructions)->fields([
        'id' => $id,
        'version' => 1,
        'digest' => $digest,
        'profile_id' => $draft['profile_id'],
        'opportunity_id' => $draft['opportunity_id'],
        'review_id' => $expectedReview,
        'issuer' => $this->actor(),
        'command_key' => $key,
        'input_hash' => $inputHash,
        'instruction' => $wire,
        'snapshot' => self::json(['facts' => $facts, 'settings' => $settings]),
        'created' => time(),
      ])->execute();
      $this->database->insert($this->dispatch)->fields([
        'instruction_id' => $id,
        'state' => 'held',
        'attempts' => 0,
        'changed' => time(),
      ])->execute();
      ($this->evidence)($draft['profile_id'], $id, $digest);
      IntakeTransaction::commit($transaction);
      return ['instruction' => json_decode($wire, TRUE, flags: JSON_THROW_ON_ERROR), 'digest' => $digest];
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw $error;
    }
  }

  /**
   * Trusted source seam: returns only the exact minimal current instruction.
   */
  public function authority(string $id, int $version, string $digest, string $merchant, string $source, string $environment, ?array $profileUuids = NULL): array {
    if (!Uuid::isValid($id) || $version !== 1 || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
      return ['decision' => 'deny'];
    }
    try {
      $transaction = $this->database->startTransaction();
      try {
        $result = $this->authorityResult($id, $version, $digest, $merchant, $source, $environment, $profileUuids);
        IntakeTransaction::commit($transaction);
        return $result;
      }
      catch (\Throwable $error) {
        IntakeTransaction::rollBack($this->database, $transaction);
        throw $error;
      }
    }
    catch (\LogicException | \InvalidArgumentException) {
      return ['decision' => 'deny'];
    }
    catch (\Throwable) {
      return ['decision' => 'unavailable'];
    }
  }

  /**
   * Evaluates current source authority inside the owned transaction scope.
   */
  private function authorityResult(string $id, int $version, string $digest, string $merchant, string $source, string $environment, ?array $profileUuids): array {
    $row = $this->database->select($this->instructions, 'i')->fields('i')->condition('id', $id)->execute()->fetchAssoc();
    if (!$row || (int) $row['version'] !== $version || !hash_equals($row['digest'], $digest)) {
      return ['decision' => 'deny'];
    }
    $instruction = json_decode($row['instruction'], TRUE, flags: JSON_THROW_ON_ERROR);
    if ($profileUuids !== NULL && !in_array($instruction['buyer']['profileId'], $profileUuids, TRUE)) {
      return ['decision' => 'deny'];
    }
    $snapshot = json_decode($row['snapshot'], TRUE, flags: JSON_THROW_ON_ERROR);
    $settings = $this->settings();
    if ($merchant !== $settings['merchant_id'] || $source !== $settings['source_id'] || $environment !== $settings['environment']
      || !hash_equals(self::json($settings), self::json($snapshot['settings']))) {
      return ['decision' => 'deny'];
    }
    $facts = $this->facts((int) $row['profile_id'], (int) $row['opportunity_id'], (int) $row['review_id'], FALSE);
    if (!hash_equals(self::json($facts), self::json($snapshot['facts'])) || !hash_equals(hash('sha256', $row['instruction']), $digest)) {
      return ['decision' => 'deny'];
    }
    return [
      'decision' => 'allow',
      'instruction' => json_decode($row['instruction'], TRUE, flags: JSON_THROW_ON_ERROR),
      'digest' => $digest,
    ];
  }

  /**
   * Configuration is inactive until a merchant and test source are enrolled.
   */
  private function settings(): array {
    $settings = ($this->configuration)();
    if (!is_array($settings) || ($settings['enabled'] ?? NULL) !== TRUE
      || !is_string($settings['merchant_id'] ?? NULL) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$/D', $settings['merchant_id'])
      || !is_string($settings['source_id'] ?? NULL) || !Uuid::isValid($settings['source_id'])
      || !in_array($settings['environment'] ?? NULL, ['local', 'staging', 'test'], TRUE)
      || !is_array($settings['currency_scales'] ?? NULL)) {
      throw new \LogicException('Instruction issuance is not configured.');
    }
    return $settings;
  }

  /**
   * Resolves the current explicit issuer without assuming a global account.
   */
  private function actor(): int {
    $id = ($this->actorId)();
    if (!is_int($id) || $id < 1) {
      throw new \LogicException('Current instruction issuer is unavailable.');
    }
    return $id;
  }

  /**
   * Rechecks prepared input bounds independently of confirmation signing.
   */
  private function validateDraft(array $draft, int $review): void {
    foreach (['profile_id', 'opportunity_id', 'review_id', 'prepared_by', 'expires_at'] as $field) {
      if (!is_int($draft[$field] ?? NULL) || $draft[$field] < 1) {
        throw new \InvalidArgumentException('Invalid prepared instruction identity.');
      }
    }
    if ($review < 1 || !is_string($draft['token'] ?? NULL) || !is_array($draft['settings'] ?? NULL)
      || !is_array($draft['facts'] ?? NULL) || !is_array($draft['amount'] ?? NULL)) {
      throw new \InvalidArgumentException('Invalid prepared instruction.');
    }
    $amount = $draft['amount'];
    $currency = $amount['currency'] ?? NULL;
    $units = $amount['minorUnits'] ?? NULL;
    $scale = $amount['scale'] ?? NULL;
    if (count($amount) !== 3 || !is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)
      || !is_string($units) || !preg_match('/^[1-9][0-9]{0,15}$/D', $units)
      || strlen($units) === 16 && strcmp($units, '9007199254740991') > 0
      || !is_int($scale) || $scale < 0 || $scale > 3
      || ($draft['settings']['currency_scales'][$currency] ?? NULL) !== $scale) {
      throw new \InvalidArgumentException('Invalid exact instruction amount.');
    }
  }

  /**
   * Requires current source evidence before any new instruction can be issued.
   */
  private function facts(int $profile, int $opportunity, int $review, bool $operator = TRUE): array {
    if ($profile < 1 || $opportunity < 1 || $review < 1) {
      throw new \LogicException('Current commercial review is required.');
    }
    $facts = ($this->sourceEvidence)($profile, $opportunity, $review, $operator);
    if (!is_array($facts)) {
      throw new \LogicException('Current source evidence is unavailable.');
    }
    foreach (['profile_uuid', 'opportunity_uuid', 'sow_uuid'] as $field) {
      if (!is_string($facts[$field] ?? NULL) || !Uuid::isValid($facts[$field])) {
        throw new \LogicException('Current source identity is unavailable.');
      }
    }
    if (!is_string($facts['token'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $facts['token'])
      || !is_string($facts['account_number'] ?? NULL) || trim($facts['account_number']) === ''
      || !is_int($facts['opportunity_revision'] ?? NULL) || $facts['opportunity_revision'] < 1
      || !is_string($facts['policy_version'] ?? NULL) || trim($facts['policy_version']) === '') {
      throw new \LogicException('Current source evidence is incomplete.');
    }
    return $facts;
  }

  /**
   * Authenticates the complete confirmation, including its original expiry.
   */
  private function confirmationToken(array $draft): string {
    $key = ($this->confirmationKey)();
    if (!is_string($key) || strlen($key) < 32) {
      throw new \LogicException('Instruction confirmation signing is unavailable.');
    }
    return hash_hmac('sha256', "agency.billing.confirmation.v1:" . self::json($draft), $key);
  }

  /**
   * Portable canonical JSON for digests; arrays preserve their item order.
   */
  private static function json(array $value): string {
    $sort = static function (mixed $item) use (&$sort): mixed {
      if (is_array($item)) {
        if (!array_is_list($item)) {
          ksort($item, SORT_STRING);
        }
        return array_map($sort, $item);
      }
      return $item;
    };
    return json_encode($sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

}
