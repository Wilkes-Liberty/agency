<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\user\UserInterface;

/**
 * Binds automatic draft commands to one configured owner for a stored source.
 *
 * The trusted intake composition opens this scope around its source-driven
 * transaction. It never changes the effective request account.
 *
 * @internal
 */
final class InquiryDraftOwner {

  /**
   * The trusted coordinator owns an active source transaction.
   */
  private bool $active = FALSE;

  /**
   * The selected stored owner stays identical throughout the operation.
   */
  private ?array $binding = NULL;

  public function __construct(
    private readonly Connection $database,
    private readonly \Closure $authorize,
    private readonly \Closure $resolve,
    private readonly \Closure $recordAccess,
  ) {}

  /**
   * Serializes native authority before the intake coordinator locks the source.
   */
  public function run(\Closure $intake, \Closure $terminal): array {
    if ($this->active) {
      throw new \LogicException('Intake is already running.');
    }
    $scope = new NativeCommandScope($this->database);
    return $scope->run(function () use ($intake, $terminal, $scope): array {
      $this->active = TRUE;
      try {
        ($this->authorize)();
        $scope->check();
        $result = $intake();
        $scope->check();
        ($this->authorize)();
        if ($this->binding !== NULL) {
          $this->current();
        }
        $terminal($result);
        return $result;
      }
      finally {
        $this->active = FALSE;
        $this->binding = NULL;
      }
    });
  }

  /**
   * Rechecks the same active owner between writes and at commit.
   */
  public function current(): UserInterface {
    if (!$this->active || !$this->database->inTransaction()) {
      throw new \LogicException('Automatic intake requires an active source transaction.');
    }
    ($this->authorize)();
    $owner = ($this->resolve)();
    if (!$owner instanceof UserInterface || $owner->isAnonymous() || !$owner->isActive()) {
      throw new \LogicException('An active Intake Owner with CRM access is required.');
    }
    $binding = [(int) $owner->id(), $owner->uuid()];
    if ($this->binding !== NULL && $this->binding !== $binding) {
      throw new \LogicException('The Intake Owner changed during drafting.');
    }
    $this->binding = $binding;
    return $owner;
  }

  /**
   * Applies only the installed source worker policy to the bound owner.
   */
  public function allows(ContentEntityInterface $record, UserInterface $actor, bool $write, ?array $commerce = NULL): bool {
    $owner = $this->current();
    return $owner->id() === $actor->id() && $owner->uuid() === $actor->uuid()
      && ($this->recordAccess)($record, $owner, $write, $commerce) === TRUE;
  }

}
