<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_triage\Kernel;

use Drupal\agency_triage\Jira\JiraGateway;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Shared kernel fixture for the support triage proxy.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
abstract class TriageKernelTestBase extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'agency',
    'agency_triage',
  ];

  /**
   * Account holding the support-queue permission.
   */
  protected User $reader;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'agency_triage']);
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'triage_reader',
      'label' => 'Triage reader',
      'permissions' => ['view agency triage support queue'],
    ])->save();
    $this->reader = User::create([
      'name' => 'example-triage-reader',
      'status' => 1,
      'roles' => ['triage_reader'],
    ]);
    $this->reader->save();
    $this->setSetting('agency_triage', [
      'api_token' => 'synthetic-token',
      'email' => 'bot@example.test',
      'workspace_id' => 'default',
      'workspaces' => [
        'default' => [
          'base_url' => 'https://jira.example.test',
          'service_desk_id' => '1',
          'queue_id' => '10',
        ],
      ],
    ]);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Replaces the HTTP client and gateway with a mock Jira stack.
   *
   * @param array<int, mixed> $responses
   *   Queued Guzzle responses.
   *
   * @return array<int, array<string, mixed>>
   *   Request history.
   */
  protected function bindHttp(array $responses): array {
    $history = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack]);
    $this->container->set('http_client', $client);
    $this->container->set('agency_triage.jira', new JiraGateway(
      $client,
      $this->container->get('settings'),
      $this->container->get('config.factory'),
      $this->container->get('logger.channel.agency_triage'),
    ));
    return $history;
  }

  /**
   * Authenticated account without the support-queue permission.
   */
  protected function authenticatedUser(): User {
    $account = User::create([
      'name' => 'example-triage-bystander',
      'status' => 1,
    ]);
    $account->save();
    return $account;
  }

  /**
   * Anonymous session.
   */
  protected function anonymousUser(): AnonymousUserSession {
    return new AnonymousUserSession();
  }

}
