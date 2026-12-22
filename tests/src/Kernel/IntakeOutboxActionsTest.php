<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_intake\Exception\UncertainRequestDelivery;
use Drupal\agency_intake\OutboxActions;
use Drupal\agency_intake\OutboxReceipts;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Submitted, retried, failed and recovered outbox delivery without duplicates.
 *
 * Failure modes: retryable effect errors, uncertain transport, terminal denial,
 * interrupted local work, contended locks, drain isolation and stale finish.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class IntakeOutboxActionsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'agency', 'agency_intake'];

  /**
   * Controllable lease clock shared by the receipts adapter.
   */
  private int $now = 1000;

  /**
   * Writer over actual SQL receipt storage.
   */
  private OutboxReceipts $receipts;

  /**
   * Portable claim/effect coordinator under test.
   */
  private OutboxActions $actions;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $fields = [];
    $lengths = [
      'submission_uuid' => 128,
      'action' => 32,
      'state' => 32,
      'idempotency_key' => 192,
      'request_type_id' => 128,
      'last_error_class' => 255,
      'result_ref' => 255,
    ];
    foreach ($lengths as $name => $length) {
      $fields[$name] = [
        'type' => 'varchar',
        'length' => $length,
        'not null' => TRUE,
        'default' => $name === 'state' ? 'queued' : '',
      ];
    }
    foreach (['submission_id', 'attempt', 'actor_uid', 'effective_uid', 'available'] as $name) {
      $fields[$name] = ['type' => 'int', 'not null' => TRUE, 'default' => 0];
    }
    $this->container->get('database')->schema()->createTable('intake_outbox', [
      'fields' => $fields,
      'primary key' => ['submission_uuid', 'action'],
      'unique keys' => ['idempotency' => ['idempotency_key']],
    ]);
    $this->receipts = $this->store($this->container->get('database'));
    $this->actions = new OutboxActions(
      $this->container->get('database'),
      $this->receipts,
      $this->container->get('lock'),
      $this->clock(),
      'synthetic.outbox:',
    );
  }

  /**
   * A successful effect submits once; replay finishes without a second effect.
   */
  public function testSubmittedDeliveryIsIdempotent(): void {
    $this->receipts->record($this->intent('deliver'));
    $effects = 0;
    $run = function () use (&$effects): void {
      $this->actions->process('receipt-a', 'deliver', static fn () => ['payload' => ['n' => 1]],
        static function () use (&$effects): array {
          $effects++;
          return ['state' => 'succeeded', 'result' => 'EXT-1'];
        });
    };
    $run();
    $run();
    $this->assertSame(1, $effects);
    $row = $this->receipts->load('receipt-a', 'deliver');
    $this->assertSame('succeeded', $row->state);
    $this->assertSame('EXT-1', $row->result_ref);
    $this->assertSame(1, (int) $row->attempt);
    $this->assertSame([], $this->receipts->due(10));
  }

  /**
   * Definitive failure releases for retry; recovery succeeds with one effect.
   */
  public function testRetriedAfterDefinitiveFailure(): void {
    $this->receipts->record($this->intent('deliver'));
    $effects = 0;
    $this->actions->process('receipt-a', 'deliver', static fn () => ['payload' => TRUE],
      static function () use (&$effects): array {
        $effects++;
        throw new \RuntimeException('Synthetic transport rejection.');
      });
    $row = $this->receipts->load('receipt-a', 'deliver');
    $this->assertSame('queued', $row->state);
    $this->assertSame(1, (int) $row->attempt);
    $this->assertSame(\RuntimeException::class, $row->last_error_class);
    $this->now += 301;
    $this->actions->process('receipt-a', 'deliver', static fn () => ['payload' => TRUE],
      static function () use (&$effects): array {
        $effects++;
        return ['state' => 'succeeded', 'result' => 'EXT-2'];
      });
    $this->assertSame(2, $effects);
    $done = $this->receipts->load('receipt-a', 'deliver');
    $this->assertSame('succeeded', $done->state);
    $this->assertSame('EXT-2', $done->result_ref);
    $this->assertSame(2, (int) $done->attempt);
  }

  /**
   * Terminal denial finishes dead without running the effect.
   */
  public function testFailedTerminalSkipsEffect(): void {
    $this->receipts->record($this->intent('deliver'));
    $effects = 0;
    $this->actions->process(
      'receipt-a',
      'deliver',
      static fn () => ['state' => 'dead', 'error' => 'policy_denied'],
      static function () use (&$effects): array {
        $effects++;
        return ['state' => 'succeeded'];
      },
    );
    $this->assertSame(0, $effects);
    $row = $this->receipts->load('receipt-a', 'deliver');
    $this->assertSame('dead', $row->state);
    $this->assertSame('policy_denied', $row->last_error_class);
    $this->assertSame(0, (int) $row->attempt);
    $this->now += 1000;
    $this->assertSame([], $this->receipts->due(10));
  }

  /**
   * Uncertain transport and interrupted local work recover without duplicates.
   */
  public function testRecoveredUncertainAndInterrupted(): void {
    $this->receipts->record($this->intent('remote'));
    $effects = 0;
    $this->actions->process('receipt-a', 'remote', static fn () => ['payload' => TRUE],
      static function () use (&$effects): array {
        $effects++;
        throw new UncertainRequestDelivery('Synthetic timeout.');
      });
    $this->actions->process('receipt-a', 'remote', static fn () => ['payload' => TRUE],
      static function () use (&$effects): array {
        $effects++;
        return ['state' => 'succeeded', 'result' => 'SHOULD-NOT'];
      });
    $this->assertSame(1, $effects);
    $remote = $this->receipts->load('receipt-a', 'remote');
    $this->assertSame('pending_reconcile', $remote->state);
    $this->assertSame(UncertainRequestDelivery::class, $remote->last_error_class);

    $this->receipts->record($this->intent('notify'));
    $claimed = $this->receipts->claim($this->receipts->load('receipt-a', 'notify'));
    $this->assertNotNull($claimed);
    $this->now += 181;
    $localEffects = 0;
    $this->actions->process(
      'receipt-a',
      'notify',
      static function (object $row): array {
        if ($row->state === 'running') {
          return ['state' => 'pending_reconcile', 'error' => 'interrupted_action'];
        }
        return ['payload' => TRUE];
      },
      static function () use (&$localEffects): array {
        $localEffects++;
        return ['state' => 'succeeded'];
      },
    );
    $this->assertSame(0, $localEffects);
    $notify = $this->receipts->load('receipt-a', 'notify');
    $this->assertSame('pending_reconcile', $notify->state);
    $this->assertSame('interrupted_action', $notify->last_error_class);
    $this->now += 1000;
    $this->assertSame([], $this->receipts->due(10));
  }

  /**
   * A notification sent before a failed finish needs review, never a resend.
   */
  public function testNotificationCompletionFailure(): void {
    $this->receipts->record($this->intent('notify'));
    $sent = 0;
    $process = function (string $uuid, string $action) use (&$sent): void {
      $this->actions->process(
        $uuid,
        $action,
        static fn (object $row): array => $row->state === 'running'
          ? ['state' => 'pending_reconcile', 'error' => 'interrupted_action']
          : ['payload' => TRUE],
        static function () use (&$sent): array {
          $sent++;
          // The transport succeeded but the result exceeds the receipt limit.
          return ['state' => 'succeeded', 'result' => str_repeat('x', 256)];
        },
      );
    };
    $this->actions->drain(10, $process);
    $interrupted = $this->receipts->load('receipt-a', 'notify');
    $this->now += 301;
    $this->actions->drain(10, $process);
    $this->assertSame(1, $sent);
    $this->assertSame('running', $interrupted->state);
    $row = $this->receipts->load('receipt-a', 'notify');
    $this->assertSame('pending_reconcile', $row->state);
    $this->assertSame(1, (int) $row->attempt);
  }

  /**
   * Drain isolates one action failure and leaves independent intents queued.
   */
  public function testDrainIsolatesFailures(): void {
    $this->receipts->record($this->intent('audit'));
    $this->receipts->record($this->intent('remote'));
    $this->receipts->record($this->intent('crm'));
    $seen = [];
    $this->actions->drain(10, function (string $uuid, string $action) use (&$seen): void {
      $seen[] = $action;
      $this->actions->process($uuid, $action, static fn () => ['payload' => TRUE],
        static function (object $row, mixed $payload) use ($action): array {
          if ($action === 'remote') {
            throw new UncertainRequestDelivery('Synthetic timeout.');
          }
          if ($action === 'crm') {
            throw new \RuntimeException('Synthetic CRM writer outage.');
          }
          return ['state' => 'succeeded', 'result' => 'audit-ok'];
        });
    });
    $this->assertSame(['audit', 'crm', 'remote'], $seen);
    $this->assertSame('succeeded', $this->receipts->load('receipt-a', 'audit')->state);
    $this->assertSame('pending_reconcile', $this->receipts->load('receipt-a', 'remote')->state);
    $crm = $this->receipts->load('receipt-a', 'crm');
    $this->assertSame('queued', $crm->state);
    $this->assertSame(1, (int) $crm->attempt);
    $this->assertSame(\RuntimeException::class, $crm->last_error_class);
  }

  /**
   * Contended locks leave the original attempt untouched.
   *
   * Future availability also refuses premature work.
   */
  public function testLockAndAvailabilityRefusePrematureWork(): void {
    $this->receipts->record($this->intent('deliver'));
    $this->container->get('database')->update('intake_outbox')
      ->fields(['available' => $this->now + 300])
      ->condition('submission_uuid', 'receipt-a')->condition('action', 'deliver')->execute();
    $effects = 0;
    $this->actions->process('receipt-a', 'deliver', static fn () => ['payload' => TRUE],
      static function () use (&$effects): array {
        $effects++;
        return ['state' => 'succeeded'];
      });
    $this->assertSame(0, $effects);
    $this->assertSame(0, (int) $this->receipts->load('receipt-a', 'deliver')->attempt);

    $this->container->get('database')->update('intake_outbox')
      ->fields(['available' => 0])
      ->condition('submission_uuid', 'receipt-a')->condition('action', 'deliver')->execute();
    // Same-request DatabaseLockBackend re-acquires; simulate a foreign holder.
    $busy = $this->createMock(LockBackendInterface::class);
    $busy->method('acquire')->willReturn(FALSE);
    $contended = new OutboxActions(
      $this->container->get('database'),
      $this->receipts,
      $busy,
      $this->clock(),
      'synthetic.outbox:',
    );
    $contended->process('receipt-a', 'deliver', static fn () => ['payload' => TRUE],
      static function () use (&$effects): array {
        $effects++;
        return ['state' => 'succeeded'];
      });
    $this->assertSame(0, $effects);
    $this->assertSame('queued', $this->receipts->load('receipt-a', 'deliver')->state);
  }

  /**
   * Quarantine-style prepare NULL skips without claiming or finishing.
   */
  public function testPrepareNullPreservesQueuedIntent(): void {
    $this->receipts->record($this->intent('deliver'));
    $this->actions->process('receipt-a', 'deliver', static fn () => NULL,
      static function (): array {
        throw new \LogicException('Skipped intents must not run.');
      });
    $row = $this->receipts->load('receipt-a', 'deliver');
    $this->assertSame('queued', $row->state);
    $this->assertSame(0, (int) $row->attempt);
  }

  /**
   * Constructs receipts over the synthetic table and controllable clock.
   */
  private function store(Connection $database): OutboxReceipts {
    return new OutboxReceipts($database, $this->clock(), 'intake_outbox');
  }

  /**
   * Shared clock for lease and availability decisions.
   */
  private function clock(): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    return $time;
  }

  /**
   * Returns metadata-only synthetic receipt fields.
   */
  private function intent(string $action): array {
    return [
      'submission_uuid' => 'receipt-a',
      'action' => $action,
      'submission_id' => 4,
      'idempotency_key' => 'receipt-a:' . $action,
      'request_type_id' => 'request-a',
      'actor_uid' => 7,
      'effective_uid' => 8,
    ];
  }

}
