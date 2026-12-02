<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Issues account numbers atomically and owns their only assignment path.
 *
 * Callers map an existing record and registry, current authorization,
 * subject eligibility, prefix configuration, immutable identity and required
 * evidence. No default service, permission or storage authority is installed.
 */
class AccountNumbers {

  /**
   * Assignment authorization exists only around the service's own save.
   *
   * @var array<string, string>
   */
  private array $assigning = [];

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountProxyInterface $account,
    private readonly TimeInterface $time,
    private readonly string $type,
    private readonly string $bundle,
    private readonly string $field,
    private readonly string $registry,
    private readonly string $requests,
    private readonly \Closure $authorize,
    private readonly \Closure $eligible,
    private readonly \Closure $prefix,
    private readonly \Closure $evidence,
    private readonly \Closure $identity,
    private readonly ?SharedCommercialSequence $sequence = NULL,
    private readonly ?\Closure $operationAuthority = NULL,
  ) {
    foreach ([$type, $bundle, $field, $registry, $requests] as $name) {
      if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name)) {
        throw new \InvalidArgumentException('Invalid account storage mapping.');
      }
    }
  }

  /**
   * Issues once for a saved subject; retries return its same number.
   */
  public function issue(int $profileId, string $requestId): string {
    if (!(($this->authorize)($this->account))) {
      throw new AccessDeniedHttpException('Account issuance is not permitted.');
    }
    if (!preg_match('/^[a-zA-Z0-9-]{16,100}$/D', $requestId)) {
      throw new \InvalidArgumentException('A valid idempotency key is required.');
    }
    $requestKey = hash('sha256', $this->account->id() . ':' . $requestId);
    $transaction = $this->database->startTransaction();
    try {
      ($this->operationAuthority)?->__invoke();
      $profile = $this->lockProfile($profileId);
      $request = $this->database->select($this->registry, 'r')->fields('r')->condition('idempotency_key', $requestKey)->execute()->fetchAssoc();
      if ($request && $request['profile_uuid'] !== $profile->uuid()) {
        throw new \InvalidArgumentException('This request key already belongs to another profile.');
      }
      $this->bindRequest($requestKey, $profile->uuid());
      $registered = $this->reservation($profile->uuid());
      $existing = (string) $profile->get($this->field)->value;
      if ($registered) {
        if ($registered['retired_at'] !== NULL || $existing === '' || self::canonical($existing) !== $registered['canonical_number']) {
          throw new \RuntimeException('Account reservation requires reconciliation.');
        }
        IntakeTransaction::commit($transaction);
        return $existing;
      }
      if ($existing !== '') {
        throw new \RuntimeException('Register existing numbers before issuing new accounts.');
      }
      $number = $this->reserve($profile->uuid(), $requestKey);
      $this->assigning[$profile->uuid()] = $number;
      try {
        $profile->set($this->field, $number);
        $profile->setNewRevision(TRUE);
        $profile->save();
      }
      finally {
        unset($this->assigning[$profile->uuid()]);
      }
      ($this->evidence)($profile);
      IntakeTransaction::commit($transaction);
      return $number;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      $this->entityTypeManager->getStorage($this->type)->resetCache([$profileId]);
      // Do not leak SQL parameters, account numbers or client values.
      throw new \RuntimeException('Account issuance failed; no assignment was committed.', 0, $error);
    }
  }

  /**
   * Retains existing issuance for terminal verification without repairing it.
   *
   * The original registry/request bindings are read from storage, independent
   * of a later retry's actor or request key. The returned verifier invokes no
   * entity, policy or evidence callbacks and performs no writes.
   */
  public function verification(int $profileId, ?string $expectedNumber = NULL): \Closure {
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Account verification requires a caller transaction.');
    }
    ($this->operationAuthority)?->__invoke();
    $definition = $this->entityTypeManager->getDefinition($this->type);
    $storage = $this->entityTypeManager->getStorage($this->type);
    if (!$storage instanceof SqlEntityStorageInterface || !$storage->getTableMapping() instanceof DefaultTableMapping
      || !$definition->isRevisionable()) {
      throw new \LogicException('Account verification requires mapped revisioned SQL storage.');
    }
    $mapping = $storage->getTableMapping();
    $idKey = $definition->getKey('id');
    $uuidKey = $definition->getKey('uuid');
    $revisionKey = $definition->getKey('revision');
    $query = $this->database->select($definition->getBaseTable(), 'p')
      ->fields('p', [$idKey, $uuidKey, $revisionKey])->condition($idKey, $profileId);
    $query->forUpdate();
    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      throw new \LogicException('Account issuance proof is unavailable.');
    }
    $table = $mapping->getFieldTableName($this->field);
    $column = $mapping->getColumnNames($this->field)['value'];
    $idColumn = in_array($table, [$definition->getBaseTable(), $definition->getDataTable()], TRUE) ? $idKey : 'entity_id';
    $query = $this->database->select($table, 'n')->fields('n', [$column])->condition($idColumn, $profileId);
    $query->forUpdate();
    $numbers = array_unique($query->execute()->fetchCol());
    if (count($numbers) !== 1 || !is_string(reset($numbers)) || reset($numbers) === '') {
      throw new \LogicException('Account issuance proof is unavailable.');
    }
    $storedNumber = reset($numbers);
    $proofs = [
      ConversionSubjectProof::entity($this->database, $this->entityTypeManager, $this->type, $profileId, (int) $row[$revisionKey]),
      ConversionSubjectProof::capture($this->database, [
        [$this->registry, ['profile_uuid' => $row[$uuidKey]]],
        [$this->requests, ['subject_uuid' => $row[$uuidKey]]],
      ]),
    ];
    if (!(($this->authorize)($this->account))) {
      throw new AccessDeniedHttpException('Account verification is not permitted.');
    }
    $profile = $this->lockProfile($profileId);
    $number = (string) $profile->get($this->field)->value;
    if ((int) $profile->id() !== $profileId || $profile->uuid() !== $row[$uuidKey] || (int) $profile->getRevisionId() !== (int) $row[$revisionKey]
      || $number !== $storedNumber) {
      throw new \LogicException('Account issuance proof is unavailable.');
    }
    $registered = $this->reservation($profile->uuid());
    if (($expectedNumber !== NULL && $number !== $expectedNumber)
      || !$registered || $registered['retired_at'] !== NULL || self::canonical($number) !== $registered['canonical_number']) {
      throw new \LogicException('Account issuance proof is unavailable.');
    }
    // Legacy registration may precede request receipts. Normal issuance always
    // retains its original request, even when another operator verifies it.
    if (!str_starts_with($registered['idempotency_key'], 'legacy:')) {
      $subject = $this->database->select($this->requests, 'r')->fields('r', ['subject_uuid'])
        ->condition('request_key', $registered['idempotency_key'])->execute()->fetchField();
      if ($subject !== $profile->uuid()) {
        throw new \LogicException('Account issuance proof is unavailable.');
      }
    }
    $verify = static function () use ($proofs): void {
      foreach ($proofs as $proof) {
        $proof->verify();
      }
    };
    $verify();
    return $verify;
  }

  /**
   * Serializes issuance on the durable subject, then reads its current value.
   */
  private function lockProfile(int $profileId): ContentEntityInterface {
    $definition = $this->entityTypeManager->getDefinition($this->type);
    $base = $definition->getBaseTable();
    $idKey = $definition->getKey('id');
    if (!$base || !$idKey || !$definition->isRevisionable()) {
      throw new \LogicException('Account issuance requires revisioned SQL records.');
    }
    $query = $this->database->select($base, 'p')->fields('p', [$idKey])->condition($idKey, $profileId);
    $query->forUpdate();
    $found = $query->execute()->fetchField();
    $storage = $this->entityTypeManager->getStorage($this->type);
    $storage->resetCache([$profileId]);
    $profile = $found ? $storage->loadUnchanged($profileId) : NULL;
    if (!$profile instanceof ContentEntityInterface || $profile->getEntityTypeId() !== $this->type || $profile->bundle() !== $this->bundle || !$profile->hasField($this->field)) {
      throw new \InvalidArgumentException('A saved eligible account record is required.');
    }
    if (!(($this->eligible)($profile))) {
      throw new \InvalidArgumentException('The account subject is not eligible.');
    }
    return $profile;
  }

  /**
   * Allocates a database sequence value, skipping preserved legacy numbers.
   */
  private function reserve(string $profileUuid, string $requestKey): string {
    $prefix = ($this->prefix)();
    if (!preg_match('/^[A-Z][A-Z0-9]{0,11}-$/D', $prefix)) {
      throw new \RuntimeException('Invalid account prefix configuration.');
    }
    // Serial allocation uses the database sequence. Skip legacy collisions.
    for ($attempt = 0; $attempt < 100; $attempt++) {
      $id = $this->insertReservation([
        'profile_uuid' => $profileUuid,
        'idempotency_key' => $requestKey,
        'issued_at' => $this->time->getCurrentTime(),
        'issued_by' => (int) $this->account->id(),
      ]);
      if ($id > 99999999) {
        throw new \RuntimeException('Account number sequence exhausted.');
      }
      $number = $prefix . sprintf('%08d', $id);
      $used = $this->database->select($this->registry, 'r')->condition('canonical_number', $number)->countQuery()->execute()->fetchField();
      if (!$used) {
        break;
      }
      // Only an unissued, transaction-local reservation is discarded.
      $this->database->delete($this->registry)->condition('id', $id)->execute();
    }
    if ($used) {
      throw new \RuntimeException('Legacy number collisions require reconciliation.');
    }
    $this->database->update($this->registry)->fields(['canonical_number' => $number])->condition('id', $id)->execute();
    return $number;
  }

  /**
   * Uses the selected shared stream for both issuance and legacy registration.
   */
  private function insertReservation(array $values): int {
    return $this->sequence !== NULL
      ? $this->sequence->insert($this->database, $this->registry, $values)
      : (int) $this->database->insert($this->registry)->fields($values)->execute();
  }

  /**
   * Enforces immutable numbers even when a caller bypasses field access.
   */
  public function assertSave(ContentEntityInterface $profile): void {
    if ($profile->getEntityTypeId() !== $this->type || $profile->bundle() !== $this->bundle || !$profile->hasField($this->field)) {
      return;
    }
    // SQL content storage opens the save transaction before presave hooks.
    // Hold the same row lock as issuance until that enclosing save commits.
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Account save guards require the save transaction.');
    }
    if (!$profile->isNew()) {
      $definition = $this->entityTypeManager->getDefinition($this->type);
      $query = $this->database->select($definition->getBaseTable(), 'p')
        ->fields('p', [$definition->getKey('id')])
        ->condition($definition->getKey('id'), $profile->id());
      $query->forUpdate();
      if (!$query->execute()->fetchField()) {
        throw new \LogicException('The saved account record is unavailable.');
      }
      $this->entityTypeManager->getStorage($this->type)->resetCache([$profile->id()]);
    }
    $original = $profile->isNew() ? NULL : $this->entityTypeManager->getStorage($this->type)->loadUnchanged($profile->id());
    if ($original !== NULL && !$original instanceof ContentEntityInterface) {
      throw new \LogicException('Account storage must load content records.');
    }
    $before = $original ? (string) $original->get($this->field)->value : '';
    $after = (string) $profile->get($this->field)->value;
    if ($before !== $after && ($before !== '' || ($this->assigning[$profile->uuid()] ?? NULL) !== $after)) {
      throw new \LogicException('Account numbers may only be assigned by the issuance service and cannot be changed.');
    }
    if ($after !== '') {
      $reservation = $this->reservation($profile->uuid());
      if (!$reservation || $reservation['retired_at'] !== NULL || $reservation['canonical_number'] !== self::canonical($after)) {
        throw new \LogicException('Account reservation requires reconciliation before saving.');
      }
    }
    if ($before !== '' && $original && (($this->identity)($original) !== ($this->identity)($profile) || $original->uuid() !== $profile->uuid())) {
      throw new \LogicException('An issued account cannot be reassigned to another identity.');
    }
  }

  /**
   * Keeps the number reserved after deleting its subject.
   */
  public function retire(ContentEntityInterface $profile): void {
    if ($profile->getEntityTypeId() === $this->type && $profile->bundle() === $this->bundle) {
      $transaction = $this->database->startTransaction();
      try {
        ($this->operationAuthority)?->__invoke();
        $this->database->update($this->registry)->fields(['retired_at' => $this->time->getCurrentTime()])->condition('profile_uuid', $profile->uuid())->execute();
        IntakeTransaction::commit($transaction);
      }
      catch (\Throwable $error) {
        IntakeTransaction::rollBack($this->database, $transaction);
        throw $error;
      }
    }
  }

  /**
   * Reserves existing issued values without changing or printing them.
   */
  public function registerExisting(): void {
    $storage = $this->entityTypeManager->getStorage($this->type);
    $bundleKey = $this->entityTypeManager->getDefinition($this->type)->getKey('bundle');
    if (!$bundleKey) {
      throw new \LogicException('Account records require a bundle key.');
    }
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition($bundleKey, $this->bundle)->execute();
    $transaction = $this->database->startTransaction();
    try {
      ($this->operationAuthority)?->__invoke();
      foreach ($storage->loadMultiple($ids) as $profile) {
        if (!$profile instanceof ContentEntityInterface) {
          throw new \LogicException('Account storage must load content records.');
        }
        $number = $profile->hasField($this->field) ? (string) $profile->get($this->field)->value : '';
        if ($number === '') {
          continue;
        }
        $canonical = self::canonical($number);
        if ($canonical === '') {
          throw new \RuntimeException('A legacy number is blank after normalization.');
        }
        $existing = $this->reservation($profile->uuid());
        if ($existing) {
          if ($existing['canonical_number'] !== $canonical || $existing['retired_at'] !== NULL) {
            throw new \RuntimeException('Legacy reservation mismatch.');
          }
          continue;
        }
        $this->insertReservation([
          'canonical_number' => $canonical,
          'profile_uuid' => $profile->uuid(),
          'idempotency_key' => 'legacy:' . $profile->uuid(),
          'issued_at' => $this->time->getCurrentTime(),
          'issued_by' => (int) $this->account->id(),
        ]);
      }
      IntakeTransaction::commit($transaction);
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      throw new \RuntimeException('Legacy account numbers conflict; reconcile before installation.', 0, $error);
    }
  }

  /**
   * Binds every successful actor/request key, including repeat assignments.
   */
  private function bindRequest(string $key, string $uuid): void {
    $bound = $this->database->select($this->requests, 'r')->fields('r', ['subject_uuid'])
      ->condition('request_key', $key)->execute()->fetchField();
    if ($bound !== FALSE) {
      if ($bound !== $uuid) {
        throw new \InvalidArgumentException('This request key belongs to another subject.');
      }
      return;
    }
    $this->database->insert($this->requests)->fields([
      'request_key' => $key,
      'subject_uuid' => $uuid,
    ])->execute();
  }

  /**
   * Loads one reservation without projecting the account record.
   */
  private function reservation(string $uuid): array|false {
    return $this->database->select($this->registry, 'r')->fields('r')->condition('profile_uuid', $uuid)->execute()->fetchAssoc();
  }

  /**
   * Normalizes only the uniqueness key; legacy display values are preserved.
   */
  private static function canonical(string $number): string {
    return mb_strtoupper(trim($number));
  }

}
