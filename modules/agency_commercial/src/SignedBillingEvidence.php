<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;

/**
 * Qualifies current commercial facts and the exact client-owned signed source.
 *
 * Identity eligibility, document relationships and private-file reach remain
 * independent adapters. The caller owns the subject lock and transaction.
 */
final class SignedBillingEvidence {

  /**
   * Constructs explicit storage mappings and current authority adapters.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by review, instruction and required evidence.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed mapped entity storage.
   * @param array<string, string> $map
   *   Types, bundles and field names documented in SIGNED_BILLING_EVIDENCE.md.
   * @param list<string> $requiredFields
   *   Configured billing fields whose values must be present.
   * @param \Closure $policy
   *   Current enabled policy and its version, without credentials.
   * @param \Closure $eligible
   *   Current identity eligibility; receives the locked identity entity.
   * @param \Closure $documents
   *   Existing identity-owned document references; receives the locked identity
   *   and returns target_id and target_revision_id pairs.
   * @param \Closure $reachable
   *   Current private-file access; receives file, identity and whether staff
   *   access is also required. Machine checks must not impersonate a reviewer.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $map,
    private readonly array $requiredFields,
    private readonly \Closure $policy,
    private readonly \Closure $eligible,
    private readonly \Closure $documents,
    private readonly \Closure $reachable,
  ) {
    foreach ([
      'opportunity_type', 'identity_type', 'profile_type', 'profile_bundle',
      'profile_owner_field', 'account_field', 'registry_table', 'document_type',
      'document_bundle', 'document_published_field', 'document_kind_field',
      'document_file_field', 'tax_field', 'po_field',
    ] as $key) {
      if (!isset($map[$key]) || !is_string($map[$key])
        || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $map[$key])) {
        throw new \InvalidArgumentException('Invalid signed billing evidence mapping.');
      }
    }
    if (!in_array($map['account_field'], $requiredFields, TRUE)) {
      throw new \InvalidArgumentException('Required billing fields must include the account field.');
    }
    foreach ($requiredFields as $field) {
      if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $field)) {
        throw new \InvalidArgumentException('Invalid required billing field.');
      }
    }
    foreach (['opportunity_document_field', 'opportunity_document_revision_field'] as $key) {
      if (array_key_exists($key, $map)
        && (!is_string($map[$key]) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $map[$key]))) {
        throw new \InvalidArgumentException('Invalid opportunity document mapping.');
      }
    }
  }

  /**
   * Returns current facts under locks, preserving the existing digest contract.
   */
  public function facts(int $profileId, int $opportunityId, bool $staffFile): array {
    if (!$this->database->inTransaction() || $profileId < 1 || $opportunityId < 1) {
      throw new \LogicException('Signed billing evidence requires a transaction and subjects.');
    }
    $settings = ($this->policy)();
    if (!is_array($settings) || ($settings['enabled'] ?? NULL) !== TRUE
      || !is_string($settings['policy_version'] ?? NULL) || trim($settings['policy_version']) === '') {
      throw new \LogicException('Billing review policy is not configured.');
    }
    $opportunity = $this->locked($this->map['opportunity_type'], $opportunityId);
    if ($opportunity->get('stage')->value !== 'won') {
      throw new \LogicException('A current, accessible won opportunity is required.');
    }
    $client = $this->locked($this->map['identity_type'], (int) $opportunity->get('won_client')->target_id);
    if ($opportunity->hasField('won_client_uuid')
      && $opportunity->get('won_client_uuid')->value !== $client->uuid()) {
      throw new \LogicException('Current commercial identity reference is required.');
    }
    $profile = $this->locked($this->map['profile_type'], $profileId);
    if ($profile->bundle() !== $this->map['profile_bundle']
      || (int) $profile->get($this->map['profile_owner_field'])->target_id !== (int) $client->id()
      || !(($this->eligible)($client))) {
      throw new \LogicException('Reconcile the commercial identity.');
    }
    $bundleKey = $profile->getEntityType()->getKey('bundle');
    if (!$bundleKey) {
      throw new \LogicException('Commercial profile bundle mapping is unavailable.');
    }
    $profiles = $this->entities->getStorage($this->map['profile_type'])->getQuery()->accessCheck(FALSE)
      ->condition($bundleKey, $this->map['profile_bundle'])
      ->condition($this->map['profile_owner_field'], $client->id())->range(0, 2)->execute();
    if (count($profiles) !== 1) {
      throw new \LogicException('Reconcile ambiguous commercial profiles.');
    }
    foreach ($this->requiredFields as $field) {
      if (!$profile->hasField($field)) {
        throw new \LogicException('Client billing configuration is incomplete.');
      }
      if ($profile->get($field)->isEmpty()) {
        throw new \LogicException('Required billing facts are missing.');
      }
    }
    $reservation = $this->database->select($this->map['registry_table'], 'r')->fields('r')
      ->condition('profile_uuid', $profile->uuid())->execute()->fetchAssoc();
    if (!$reservation || $reservation['retired_at'] !== NULL
      || $reservation['canonical_number'] !== mb_strtoupper(trim((string) $profile->get($this->map['account_field'])->value))) {
      throw new \LogicException('Account issuance requires reconciliation.');
    }
    $documentReference = $opportunity->get($this->map['opportunity_document_field'] ?? 'sow_document');
    $sow = $this->locked($this->map['document_type'], (int) $documentReference->target_id);
    if ($documentReference->getFieldDefinition()->getType() === 'agency_provider_reference'
      && ($documentReference->target_type !== $this->map['document_type']
        || $documentReference->target_uuid !== $sow->uuid())) {
      throw new \LogicException('Current commercial document reference is required.');
    }
    $owned = FALSE;
    foreach (($this->documents)($client) as $item) {
      $owned = $owned || (int) ($item['target_id'] ?? 0) === (int) $sow->id()
        && (int) ($item['target_revision_id'] ?? 0) === (int) $sow->getRevisionId();
    }
    if (!$owned || $sow->bundle() !== $this->map['document_bundle']
      || !(bool) $sow->get($this->map['document_published_field'])->value
      || (int) $sow->getRevisionId() !== (int) $opportunity->get($this->map['opportunity_document_revision_field'] ?? 'sow_revision')->value
      || $sow->get($this->map['document_kind_field'])->value !== 'sow'
      || $sow->get($this->map['document_file_field'])->isEmpty()) {
      throw new \LogicException('Current client-owned signed SOW evidence is required.');
    }
    $file = $this->locked('file', (int) $sow->get($this->map['document_file_field'])->target_id);
    if (!$file instanceof FileInterface || !$file->isPermanent()
      || !str_starts_with($file->getFileUri(), 'private://')
      || !(($this->reachable)($file, $client, $staffFile))) {
      throw new \LogicException('File Gate SOW evidence is unavailable.');
    }
    $fileHash = @hash_file('sha256', $file->getFileUri());
    if (!is_string($fileHash)) {
      throw new \LogicException('Signed SOW bytes are unavailable.');
    }
    foreach ([$this->map['tax_field'], $this->map['po_field']] as $field) {
      if (!$profile->hasField($field)) {
        throw new \LogicException('Conditional billing field configuration is missing.');
      }
    }
    return [
      'token' => hash('sha256', serialize([
        $settings, $profile->uuid(), $profile->getRevisionId(), $opportunity->uuid(),
        $opportunity->getRevisionId(), $sow->uuid(), $sow->getRevisionId(),
        $file->uuid(), $file->getFileUri(), $file->getSize(), $file->getChangedTime(), $fileHash,
      ])),
      'profile_uuid' => $profile->uuid(),
      'account_number' => $reservation['canonical_number'],
      'opportunity_uuid' => $opportunity->uuid(),
      'opportunity_revision' => (int) $opportunity->getRevisionId(),
      'sow_uuid' => $sow->uuid(),
      'file_uuid' => $file->uuid(),
      'file_hash' => $fileHash,
      'policy_version' => $settings['policy_version'],
      'profile_revision' => (int) $profile->getRevisionId(),
      'sow_revision' => (int) $sow->getRevisionId(),
    ];
  }

  /**
   * Locks current SQL storage and discards any pre-lock entity cache snapshot.
   */
  private function locked(string $type, int $id): ContentEntityInterface {
    $definition = $this->entities->getDefinition($type);
    $table = $definition->getBaseTable();
    $key = $definition->getKey('id');
    if (!$table || !$key || $id < 1
      || in_array($type, [$this->map['opportunity_type'], $this->map['profile_type'], $this->map['document_type']], TRUE)
      && !$definition->isRevisionable()) {
      throw new \LogicException('Commercial evidence requires mapped SQL storage.');
    }
    $query = $this->database->select($table, 'e')->fields('e', [$key])->condition($key, $id);
    $query->forUpdate();
    $found = $query->execute()->fetchField();
    if (!$found) {
      throw new \LogicException('Commercial evidence is unavailable.');
    }
    $storage = $this->entities->getStorage($type);
    $storage->resetCache([$id]);
    $record = $storage->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Commercial evidence is unavailable.');
    }
    return $record;
  }

}
