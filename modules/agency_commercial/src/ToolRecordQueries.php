<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Current scoped opportunity listing and private billing checklist lookup.
 */
final class ToolRecordQueries {

  /**
   * Constructs explicitly mapped read operations inside a tool session.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed entity storage.
   * @param array $mapping
   *   Trusted types, profile_bundle, client and manager field mappings.
   *   Optionally supply the opportunity owner field and a native tenant UUID.
   * @param \Closure $credential
   *   Current authorized id, seat and integer owners from installed policy.
   * @param \Closure $clock
   *   Current integer UTC time.
   * @param \Closure $stalledDays
   *   Current queue age, bounded between one and 365 days.
   * @param \Closure $isClient
   *   Reloads current owner authority for the positive client ID.
   * @param \Closure $missing
   *   Returns only missing field names for the current authorized profile.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly array $mapping,
    private readonly \Closure $credential,
    private readonly \Closure $clock,
    private readonly \Closure $stalledDays,
    private readonly \Closure $isClient,
    private readonly \Closure $missing,
  ) {
    foreach (['opportunity', 'profile', 'profile_bundle', 'client', 'manager'] as $key) {
      if (!is_string($mapping[$key] ?? NULL) || $mapping[$key] === '') {
        throw new \InvalidArgumentException('Invalid commercial read mapping.');
      }
    }
    if ((array_key_exists('owner', $mapping) && (!is_string($mapping['owner']) || $mapping['owner'] === ''))
      || (array_key_exists('tenant_uuid', $mapping) && (!is_string($mapping['tenant_uuid']) || !Uuid::isValid($mapping['tenant_uuid'])))) {
      throw new \InvalidArgumentException('Invalid commercial read scope.');
    }
  }

  /**
   * Lists a finite page with current access and budget checks in projection.
   *
   * @phpstan-impure
   */
  public function listing(array $input, \Closure $project): array {
    $scope = $this->scope();
    ToolSession::validate($scope['seat'], 'opportunity_list', $input);
    $storage = $this->entities->getStorage($this->mapping['opportunity']);
    $id = $storage->getEntityType()->getKey('id');
    $query = (new OpportunityQueueFilter($this->mapping['stage_entered_field'] ?? 'changed'))->query($storage, $input['queue'] ?? 'all', ($this->clock)(), ($this->stalledDays)());
    $query->accessCheck(FALSE)->condition($id, $input['after'] ?? 0, '>')->sort($id)->range(0, $input['limit'] ?? 20);
    if (isset($this->mapping['tenant_uuid'])) {
      $query->condition('tenant_uuid', $this->mapping['tenant_uuid']);
    }
    if (in_array($scope['seat'], ['engagement', 'outbound'], TRUE)) {
      $query->condition($this->mapping['owner'] ?? 'owner', $scope['owners'] ?: [0], 'IN');
    }
    if (in_array($scope['seat'], ['outbound', 'marketing'], TRUE)) {
      $query->notExists('won_client')->condition('stage', ['inbound', 'qualified'], 'IN');
    }
    $ids = $query->execute();
    $items = $snapshots = [];
    foreach ($ids as $record_id) {
      $this->assertScope($scope);
      $record = $this->opportunity((int) $record_id, $scope);
      $snapshots[$record_id] = $record->toArray();
      $items[] = $project($record);
    }
    $this->assertScope($scope);
    foreach ($snapshots as $record_id => $snapshot) {
      if ($this->opportunity((int) $record_id, $scope)->toArray() !== $snapshot) {
        throw new AccessDeniedHttpException('Commercial record changed during projection.');
      }
    }
    $this->assertScope($scope);
    return ['items' => $items, 'after' => $items ? end($items)['id'] : NULL];
  }

  /**
   * Returns checklist booleans and field names after current profile authority.
   *
   * @phpstan-impure
   */
  public function completeness(int $client): array {
    $scope = $this->scope();
    ToolSession::validate($scope['seat'], 'billing_completeness', ['client' => $client]);
    $profile = $this->profile($client, $scope);
    $snapshot = $profile->toArray();
    $missing = ($this->missing)($profile);
    if (!is_array($missing) || array_filter($missing, static fn($value): bool => !is_string($value))) {
      throw new \UnexpectedValueException('Invalid commercial checklist projection.');
    }
    $this->assertScope($scope);
    $current = $this->profile($client, $scope);
    if ($current->id() !== $profile->id() || $current->toArray() !== $snapshot) {
      throw new AccessDeniedHttpException('Client checklist changed during projection.');
    }
    $this->assertScope($scope);
    return [
      'required_fields_complete' => !$missing,
      'missing_fields' => $missing,
      'finance_review_required' => TRUE,
      'tax_applicability_review_required' => TRUE,
      'po_applicability_review_required' => TRUE,
      'signed_sow_review_required' => TRUE,
    ];
  }

  /**
   * Rechecks current stored eligibility after selecting an opportunity ID.
   */
  private function opportunity(int $id, array $scope): ContentEntityInterface {
    $storage = $this->entities->getStorage($this->mapping['opportunity']);
    $storage->resetCache([$id]);
    $record = $storage->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface
      || (isset($this->mapping['tenant_uuid']) && $record->get('tenant_uuid')->value !== $this->mapping['tenant_uuid'])
      || in_array($scope['seat'], ['engagement', 'outbound'], TRUE)
        && !in_array($this->owner($record), $scope['owners'], TRUE)
      || in_array($scope['seat'], ['outbound', 'marketing'], TRUE)
        && (!$record->get('won_client')->isEmpty() || !in_array($record->get('stage')->value, ['inbound', 'qualified'], TRUE))) {
      throw new AccessDeniedHttpException('Commercial record is no longer in scope.');
    }
    return $record;
  }

  /**
   * Reads the current owner from a reference or an installed integer field.
   */
  private function owner(ContentEntityInterface $record): int {
    $field = $record->get($this->mapping['owner'] ?? 'owner');
    return (int) ($field->target_id ?? $field->value);
  }

  /**
   * Reloads the unique profile and its current client/manager authority.
   */
  private function profile(int $client, array $scope): ContentEntityInterface {
    $storage = $this->entities->getStorage($this->mapping['profile']);
    $bundle = $storage->getEntityType()->getKey('bundle');
    $ids = $storage->getQuery('AND')->accessCheck(FALSE)
      ->condition($bundle, $this->mapping['profile_bundle'])
      ->condition($this->mapping['client'], $client)->range(0, 2)->execute();
    if (count($ids) !== 1) {
      throw new AccessDeniedHttpException('Client checklist is not available.');
    }
    $storage->resetCache($ids);
    $profile = $storage->loadUnchanged(reset($ids));
    if (!$profile instanceof ContentEntityInterface || $profile->bundle() !== $this->mapping['profile_bundle']
      || (int) $profile->get($this->mapping['client'])->target_id !== $client || !($this->isClient)($client)
      || $scope['seat'] === 'engagement' && !in_array((int) $profile->get($this->mapping['manager'])->target_id, $scope['owners'], TRUE)) {
      throw new AccessDeniedHttpException('Client checklist is not available.');
    }
    return $profile;
  }

  /**
   * Resolves current credential and configured owner assignment.
   */
  private function scope(): array {
    $scope = ($this->credential)();
    if (!is_array($scope) || !is_int($scope['id'] ?? NULL) || $scope['id'] < 1
      || !is_string($scope['seat'] ?? NULL) || ToolOperations::forSeat($scope['seat']) === []
      || !is_array($scope['owners'] ?? NULL)
      || array_filter($scope['owners'], static fn($id): bool => !is_int($id) || $id < 1)) {
      throw new AccessDeniedHttpException('Commercial read authority is unavailable.');
    }
    return ['id' => $scope['id'], 'seat' => $scope['seat'], 'owners' => array_values($scope['owners'])];
  }

  /**
   * Owner reassignment and credential changes refuse a partly prepared result.
   */
  private function assertScope(array $expected): void {
    if ($this->scope() !== $expected) {
      throw new AccessDeniedHttpException('Commercial read authority changed.');
    }
  }

}
