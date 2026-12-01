<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Flood\FloodInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Bounded commercial request, disclosure and required evidence transaction.
 */
final class ToolSession {

  /**
   * Identity bound to the active request; projections outside it are refused.
   */
  private ?array $active = NULL;

  /**
   * Constructs a request boundary with explicit installed adapters.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by domain writes and required completion evidence.
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   Persistent request and record counters.
   * @param array $events
   *   Trusted requests, records and actor_prefix namespaces for one tenant.
   * @param \Closure $settings
   *   Current budget settings; each value may tighten a fixed upper ceiling.
   * @param \Closure $credential
   *   Current authorized credential with positive integer id and string seat.
   * @param \Closure $acquire
   *   Non-expiring exclusive credential lock; takes ID and returns a boolean.
   * @param \Closure $release
   *   Releases the acquired credential ID lock, after commit or rollback.
   * @param \Closure $execute
   *   Invokes the mapped operation with this session and validated input.
   * @param \Closure $evidence
   *   Required local evidence for completed or denied; completion joins the
   *   domain transaction, denial is recorded after rollback.
   * @param \Closure $resetCaches
   *   Clears all mapped entity caches after failed writes or commit.
   * @param \Closure $mayRead
   *   Current record disclosure policy, applied before each projection.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly FloodInterface $flood,
    private readonly array $events,
    private readonly \Closure $settings,
    private readonly \Closure $credential,
    private readonly \Closure $acquire,
    private readonly \Closure $release,
    private readonly \Closure $execute,
    private readonly \Closure $evidence,
    private readonly \Closure $resetCaches,
    private readonly \Closure $mayRead,
  ) {
    foreach (['requests', 'records', 'actor_prefix'] as $name) {
      if (!is_string($events[$name] ?? NULL) || $events[$name] === '') {
        throw new \InvalidArgumentException('Invalid commercial budget namespace.');
      }
    }
  }

  /**
   * Completes an ingress request before releasing its credential lock.
   */
  public function run(string $seat, string $operation, array $input): array {
    if ($this->active !== NULL || $this->database->inTransaction()) {
      throw new \LogicException('Commercial tools require an independent request transaction.');
    }
    $identity = $this->identity();
    if ($identity['seat'] !== $seat) {
      throw new AccessDeniedHttpException('CRM credential roles are not valid.');
    }
    if (!($this->acquire)($identity['id'])) {
      throw new AccessDeniedHttpException('Another CRM request is in progress. Retry later.');
    }
    try {
      $this->active = $identity;
      $this->assertIdentity();
      $this->consume('requests', 'requests_per_minute', 60, 'request');
      $transaction = $this->database->startTransaction();
      try {
        self::validate($seat, $operation, $input);
        $result = ($this->execute)($this, $operation, $input);
        if (!is_array($result) || strlen(json_encode($result, JSON_THROW_ON_ERROR)) > $this->budget('response_bytes', 65536)) {
          throw new \LengthException('CRM response budget exceeded.');
        }
        $this->assertIdentity();
        ($this->evidence)('completed');
        IntakeTransaction::commit($transaction);
        return $result;
      }
      catch (\Throwable $error) {
        IntakeTransaction::rollBack($this->database, $transaction);
        ($this->resetCaches)();
        ($this->evidence)('denied');
        throw $error;
      }
    }
    finally {
      $this->active = NULL;
      ($this->release)($identity['id']);
    }
  }

  /**
   * Discloses only the fixed contact/opportunity field vocabulary.
   */
  public function project(ContentEntityInterface $record, bool $contact): array {
    $this->assertIdentity();
    if (!($this->mayRead)($record)) {
      throw new AccessDeniedHttpException('CRM record is not available.');
    }
    $this->consume('records', 'records_per_minute', 50, 'record');
    $result = ['id' => (int) $record->id(), 'revision' => (int) $record->getRevisionId()];
    $fields = $contact ? ['label', 'source', 'contact_restriction'] : [
      'title', 'stage', 'source', 'next_action', 'next_action_at',
    ];
    foreach ($fields as $field) {
      $result[$field] = $record->get($field)->value;
    }
    return $result;
  }

  /**
   * Rejects unknown operations, scalar types, protected fields and seat scope.
   */
  public static function validate(string $seat, string $operation, array $input): void {
    $keys = match ($operation) {
      'opportunity_list' => ['after', 'limit', 'queue'],
      'opportunity_get' => ['id'],
      'opportunity_update', 'contact_update' => ['id', 'revision', 'fields'],
      'opportunity_transition' => ['id', 'revision', 'stage', 'reason'],
      'contact_create' => ['fields'],
      'activity_create', 'opportunity_create' => ['fields', 'request'],
      'billing_completeness' => ['client'],
      default => throw new \InvalidArgumentException('Unknown CRM operation.'),
    };
    if (array_diff(array_keys($input), $keys)) {
      throw new \InvalidArgumentException('Unknown CRM input field.');
    }
    foreach (array_intersect(['id', 'revision', 'client'], $keys) as $key) {
      if (!isset($input[$key]) || !is_int($input[$key]) || $input[$key] < 1) {
        throw new \InvalidArgumentException('CRM identifiers must be positive integers.');
      }
    }
    foreach (['stage', 'reason', 'request', 'queue'] as $key) {
      if (array_key_exists($key, $input) && !is_string($input[$key])) {
        throw new \InvalidArgumentException('CRM text inputs must be strings.');
      }
    }
    if (in_array('fields', $keys, TRUE) && !is_array($input['fields'] ?? NULL)) {
      throw new \InvalidArgumentException('CRM fields must be an object.');
    }
    if ($operation === 'opportunity_list') {
      $limit = $input['limit'] ?? 20;
      $after = $input['after'] ?? 0;
      if (!is_int($limit) || $limit < 1 || $limit > 50 || !is_int($after) || $after < 0
        || !in_array($input['queue'] ?? 'all', OpportunityQueueFilter::QUEUES, TRUE)) {
        throw new \InvalidArgumentException('Invalid CRM page or queue.');
      }
    }
    if (in_array($operation, ['contact_create', 'contact_update', 'opportunity_update'], TRUE)) {
      $fields = $input['fields'];
      $allowed = str_starts_with($operation, 'contact_') ? [
        'label', 'organization_name', 'email', 'phone', 'source', 'contact_restriction', 'owner',
      ] : ['next_action', 'next_action_at', 'source'];
      if (str_ends_with($operation, '_update') && array_key_exists('owner', $fields)) {
        throw new AccessDeniedHttpException('Tools cannot reassign record ownership.');
      }
      if (array_diff(array_keys($fields), $allowed)) {
        throw new \InvalidArgumentException('Unknown or protected CRM field.');
      }
    }
    if (!in_array($operation, ToolOperations::forSeat($seat), TRUE)) {
      throw new AccessDeniedHttpException();
    }
  }

  /**
   * Resolves only the current authorized, well-formed credential.
   */
  private function identity(): array {
    $identity = ($this->credential)();
    if (!is_array($identity) || !is_int($identity['id'] ?? NULL) || $identity['id'] < 1
      || !is_string($identity['seat'] ?? NULL) || ToolOperations::forSeat($identity['seat']) === []) {
      throw new AccessDeniedHttpException('CRM credential roles are not valid.');
    }
    return ['id' => $identity['id'], 'seat' => $identity['seat']];
  }

  /**
   * Refuses projections or completion after credential authority changes.
   */
  private function assertIdentity(): void {
    if ($this->active === NULL || $this->identity() !== $this->active) {
      throw new AccessDeniedHttpException('CRM credential authority changed.');
    }
  }

  /**
   * Serializes finite persistent counters under the credential lock.
   */
  private function consume(string $event, string $setting, int $ceiling, string $label): void {
    $actor = $this->events['actor_prefix'] . $this->active['id'];
    if (!$this->flood->isAllowed($this->events[$event], $this->budget($setting, $ceiling), 60, $actor)) {
      throw new AccessDeniedHttpException('CRM ' . $label . ' budget exceeded.');
    }
    $this->flood->register($this->events[$event], 60, $actor);
  }

  /**
   * Configuration may tighten but never widen the request safety ceilings.
   */
  private function budget(string $name, int $ceiling): int {
    $value = ($this->settings)()[$name] ?? NULL;
    return is_int($value) ? max(1, min($ceiling, $value)) : $ceiling;
  }

}
