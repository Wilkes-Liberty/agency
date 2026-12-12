<?php

declare(strict_types=1);

namespace Drupal\agency_intake;

use Drupal\agency_intake\Exception\IntakeRefusal;

/**
 * Tenant-scoped outbox hatch over qualified receipt storage and actions.
 *
 * The host supplies resolve/prepare/effect closures. Missing or foreign
 * receipts share not_found. Remote transport stays inside the effect callback.
 */
final class MappedIntakeOutbox implements IntakeOutboxInterface {

  /**
   * Constructs a tenant-scoped mapped outbox hatch.
   *
   * @param \Drupal\agency_intake\OutboxReceipts $receipts
   *   Qualified receipt storage for this mapping.
   * @param \Drupal\agency_intake\OutboxActions $actions
   *   Qualified action processor for this mapping.
   * @param \Closure(\Drupal\agency_intake\IntakePrincipal, string):(?array) $resolve
   *   Returns ['actions' => list<string>, 'fields' => array] or NULL when the
   *   opaque id is missing or not visible to this tenant.
   * @param \Closure(string, string, object):(?array) $prepare
   *   OutboxActions prepare callback bound to the opaque id and action.
   * @param \Closure(string, string, object, mixed):array $effect
   *   OutboxActions effect callback bound to the opaque id and action.
   */
  public function __construct(
    private readonly OutboxReceipts $receipts,
    private readonly OutboxActions $actions,
    private readonly \Closure $resolve,
    private readonly \Closure $prepare,
    private readonly \Closure $effect,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function enqueue(IntakePrincipal $principal, string $id): array {
    $principal->requireTenant();
    if ($id === '') {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $resolved = ($this->resolve)($principal, $id);
    if (!is_array($resolved) || !isset($resolved['actions'], $resolved['fields'])
      || !is_array($resolved['actions']) || !is_array($resolved['fields'])) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    foreach ($resolved['actions'] as $action) {
      if (!is_string($action) || $action === '') {
        throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
      }
      $fields = $resolved['fields'];
      $fields['action'] = $action;
      if (!isset($fields['idempotency_key']) && isset($fields['submission_uuid'])) {
        $fields['idempotency_key'] = $fields['submission_uuid'] . ':' . $action;
      }
      $this->receipts->record($fields);
    }
    return ['outcome' => 'queued', 'id' => $id];
  }

  /**
   * {@inheritdoc}
   */
  public function process(
    IntakePrincipal $principal,
    string $id,
    string $action,
  ): array {
    $principal->requireTenant();
    if ($id === '' || $action === '') {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $resolved = ($this->resolve)($principal, $id);
    if (!is_array($resolved)) {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $uuid = $resolved['fields']['submission_uuid'] ?? NULL;
    if (!is_string($uuid) || $uuid === '') {
      throw new IntakeRefusal(IntakeRefusal::NOT_FOUND);
    }
    $this->actions->process(
      $uuid,
      $action,
      fn (object $row): ?array => ($this->prepare)($id, $action, $row),
      fn (object $claimed, mixed $payload): array => ($this->effect)($id, $action, $claimed, $payload),
    );
    return ['outcome' => 'processed', 'id' => $id];
  }

}
