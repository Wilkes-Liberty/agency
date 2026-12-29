<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_triage\Unit;

use Drupal\agency_triage\Jira\JiraGateway;
use Drupal\agency_triage\Jira\JiraResult;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;

/**
 * Mocks Jira HTTP for the read-only support-queue gateway.
 *
 * @group agency
 */
#[CoversClass(JiraGateway::class)]
#[Group('agency')]
final class JiraGatewayTest extends UnitTestCase {

  /**
   * Synthetic service-account token. Never a real credential.
   */
  private const TOKEN = 'synthetic-token';

  /**
   * A populated queue returns public fields and an SLA summary.
   */
  public function testQueueSuccess(): void {
    $history = [];
    $gateway = $this->gateway($history, [
      $this->json(200, $this->queuePayload([
        $this->issue('EX-1', 'Printer jam', 'Waiting for support'),
      ])),
      $this->json(200, $this->slaPayload(FALSE, 3600000, '1h')),
    ]);
    $result = $gateway->queue('default');
    $this->assertSame(JiraResult::OK, $result->kind);
    $this->assertSame(200, $result->status);
    $this->assertSame('default', $result->payload['workspaceId']);
    $this->assertSame('1', $result->payload['deskId']);
    $this->assertSame('10', $result->payload['queueId']);
    $this->assertFalse($result->payload['hasMore']);
    $this->assertCount(1, $result->payload['issues']);
    $row = $result->payload['issues'][0];
    $this->assertSame('EX-1', $row['key']);
    $this->assertSame('Printer jam', $row['summary']);
    $this->assertSame('Waiting for support', $row['status']);
    $this->assertSame('Alex Example', $row['requester']);
    $this->assertArrayNotHasKey('emailAddress', $row);
    $this->assertFalse($row['sla']['breached']);
    $this->assertSame('1h', $row['sla']['remainingFriendly']);
    $this->assertCount(2, $history);
    $this->assertSame('GET', $history[0]['request']->getMethod());
    $this->assertStringContainsString(
      '/rest/servicedeskapi/servicedesk/1/queue/10/issue',
      (string) $history[0]['request']->getUri(),
    );
    $this->assertStringContainsString(
      '/rest/servicedeskapi/request/EX-1/sla',
      (string) $history[1]['request']->getUri(),
    );
    $this->assertStringNotContainsString(
      self::TOKEN,
      json_encode($result->payload),
    );
  }

  /**
   * An empty Jira page is a successful empty queue.
   */
  public function testQueueEmpty(): void {
    $history = [];
    $gateway = $this->gateway($history, [
      $this->json(200, $this->queuePayload([])),
    ]);
    $result = $gateway->queue('default');
    $this->assertSame(JiraResult::OK, $result->kind);
    $this->assertSame([], $result->payload['issues']);
    $this->assertCount(1, $history);
  }

  /**
   * Jira 401 and 403 become a public denied result, not a browser 401.
   */
  public function testQueueDenied(): void {
    foreach ([401, 403] as $status) {
      $history = [];
      $gateway = $this->gateway($history, [new Response($status)]);
      $result = $gateway->queue('default');
      $this->assertSame(JiraResult::DENIED, $result->kind, (string) $status);
      $this->assertSame(403, $result->status);
      $this->assertSame(['error' => 'denied'], $result->payload);
    }
  }

  /**
   * Jira 429 passes Retry-After seconds through.
   */
  public function testQueueRateLimitedPassesRetryAfter(): void {
    $history = [];
    $gateway = $this->gateway($history, [
      new Response(429, ['Retry-After' => '27']),
    ]);
    $result = $gateway->queue('default');
    $this->assertSame(JiraResult::RATE_LIMITED, $result->kind);
    $this->assertSame(429, $result->status);
    $this->assertSame(27, $result->retryAfter);
    $this->assertSame(['error' => 'rate_limited'], $result->payload);
  }

  /**
   * Jira 5xx and connection failures become unavailable.
   */
  public function testQueueUnavailable(): void {
    $history = [];
    $gateway = $this->gateway($history, [new Response(503)]);
    $result = $gateway->queue('default');
    $this->assertSame(JiraResult::UNAVAILABLE, $result->kind);
    $this->assertSame(503, $result->status);

    $connect = [];
    $gateway = $this->gateway($connect, [
      new ConnectException(
        'synthetic down',
        new Request('GET', 'https://jira.example.test/'),
      ),
    ]);
    $result = $gateway->queue('default');
    $this->assertSame(JiraResult::UNAVAILABLE, $result->kind);
  }

  /**
   * Missing credentials fail closed without calling Jira.
   */
  public function testQueueMisconfigured(): void {
    $history = [];
    $gateway = $this->gateway($history, [], ['api_token' => '']);
    $result = $gateway->queue('default');
    $this->assertSame(JiraResult::MISCONFIGURED, $result->kind);
    $this->assertSame(503, $result->status);
    $this->assertSame([], $history);
  }

  /**
   * Slice 1 does not serve a workspace other than the configured default.
   */
  public function testUnknownWorkspaceIsNotFound(): void {
    $history = [];
    $gateway = $this->gateway($history, []);
    $result = $gateway->queue('other');
    $this->assertSame(JiraResult::NOT_FOUND, $result->kind);
    $this->assertSame([], $history);
  }

  /**
   * Request reads stay GET and omit comment bodies.
   */
  public function testRequestSuccess(): void {
    $history = [];
    $gateway = $this->gateway($history, [
      $this->json(200, $this->queuePayload([
        $this->issue('EX-1', 'Printer jam', 'Open'),
      ])),
      $this->json(200, [
        'issueKey' => 'EX-1',
        'currentStatus' => ['status' => 'Waiting for support'],
        'reporter' => ['displayName' => 'Alex Example'],
        'createdDate' => ['iso8601' => '2024-01-02T10:00:00+0000'],
        'requestType' => ['name' => 'Get IT help'],
        'requestFieldValues' => [
          ['fieldId' => 'summary', 'value' => 'Printer jam'],
          ['fieldId' => 'description', 'value' => 'The hall printer jammed.'],
        ],
        'comments' => ['values' => [['body' => 'should not appear']]],
      ]),
    ]);
    $result = $gateway->request('default', 'EX-1');
    $this->assertSame(JiraResult::OK, $result->kind);
    $this->assertSame('EX-1', $result->payload['key']);
    $this->assertSame('Printer jam', $result->payload['summary']);
    $this->assertSame(
      'The hall printer jammed.',
      $result->payload['description'],
    );
    $this->assertArrayNotHasKey('comments', $result->payload);
    $this->assertSame('GET', $history[0]['request']->getMethod());
  }

  /**
   * SLA reads report a breach with remaining time.
   */
  public function testSlaBreached(): void {
    $history = [];
    $gateway = $this->gateway($history, [
      $this->json(200, $this->queuePayload([
        $this->issue('EX-1', 'Printer jam', 'Open'),
      ])),
      $this->json(200, $this->slaPayload(TRUE, -60000, '-1m')),
    ]);
    $result = $gateway->sla('default', 'EX-1');
    $this->assertSame(JiraResult::OK, $result->kind);
    $this->assertTrue($result->payload['sla']['breached']);
    $this->assertSame('-1m', $result->payload['sla']['remainingFriendly']);
  }

  /**
   * An issue outside the queue is not found and is never requested.
   */
  public function testIssueOutsideQueueIsNotFound(): void {
    foreach (['request', 'sla'] as $method) {
      $history = [];
      $gateway = $this->gateway($history, [
        $this->json(200, $this->queuePayload([
          $this->issue('EX-1', 'Printer jam', 'Open'),
        ])),
      ]);
      // Another queue on the same desk, then another desk.
      $result = $gateway->{$method}('default', $method === 'sla' ? 'SEC-1' : 'EX-9');
      $this->assertSame(JiraResult::NOT_FOUND, $result->kind, $method);
      $this->assertSame(404, $result->status);
      $this->assertCount(1, $history);
      $this->assertStringContainsString(
        '/servicedesk/1/queue/10/issue',
        (string) $history[0]['request']->getUri(),
      );
    }
  }

  /**
   * An issue on a later queue page is still served.
   */
  public function testIssueOnLaterQueuePageIsServed(): void {
    $history = [];
    $first = $this->queuePayload([$this->issue('EX-1', 'First', 'Open')]);
    $first['isLastPage'] = FALSE;
    $gateway = $this->gateway($history, [
      $this->json(200, $first),
      $this->json(200, $this->queuePayload([
        $this->issue('EX-60', 'Later', 'Open'),
      ])),
      $this->json(200, $this->slaPayload(FALSE, 120000, '2m')),
    ]);
    $result = $gateway->sla('default', 'EX-60');
    $this->assertSame(JiraResult::OK, $result->kind);
    $this->assertCount(3, $history);
  }

  /**
   * A failed queue read refuses the issue instead of skipping the check.
   */
  public function testUnknownQueueMembershipFailsClosed(): void {
    $kinds = [
      403 => JiraResult::DENIED,
      429 => JiraResult::RATE_LIMITED,
      500 => JiraResult::UNAVAILABLE,
    ];
    foreach (['request', 'sla'] as $method) {
      foreach ($kinds as $status => $kind) {
        $history = [];
        $gateway = $this->gateway($history, [new Response($status)]);
        $result = $gateway->{$method}('default', 'EX-1');
        $this->assertSame($kind, $result->kind, $method . ' ' . $status);
        $this->assertCount(1, $history);
      }
    }
  }

  /**
   * A detail response for a different issue is refused.
   */
  public function testMovedIssueIsNotFound(): void {
    $history = [];
    $gateway = $this->gateway($history, [
      $this->json(200, $this->queuePayload([
        $this->issue('EX-1', 'Printer jam', 'Open'),
      ])),
      $this->json(200, ['issueKey' => 'SEC-7']),
    ]);
    $result = $gateway->request('default', 'EX-1');
    $this->assertSame(JiraResult::NOT_FOUND, $result->kind);
  }

  /**
   * The gateway never uses a write method against Jira.
   */
  public function testGatewayNeverWritesToJira(): void {
    $history = [];
    $gateway = $this->gateway($history, [
      $this->json(200, $this->queuePayload([])),
      $this->json(200, $this->queuePayload([
        $this->issue('EX-2', 'Badge reader', 'Open'),
      ])),
      $this->json(200, [
        'issueKey' => 'EX-2',
        'currentStatus' => ['status' => 'Open'],
        'reporter' => ['displayName' => 'Pat Example'],
        'createdDate' => ['iso8601' => '2024-01-03T10:00:00+0000'],
        'requestType' => ['name' => 'Help'],
        'requestFieldValues' => [
          ['fieldId' => 'summary', 'value' => 'Badge reader'],
        ],
      ]),
      $this->json(200, $this->queuePayload([
        $this->issue('EX-2', 'Badge reader', 'Open'),
      ])),
      $this->json(200, $this->slaPayload(FALSE, 120000, '2m')),
    ]);
    $gateway->queue('default');
    $gateway->request('default', 'EX-2');
    $gateway->sla('default', 'EX-2');
    $this->assertCount(5, $history);
    foreach ($history as $item) {
      $this->assertSame('GET', $item['request']->getMethod());
    }
  }

  /**
   * Builds a gateway over queued Jira responses.
   *
   * @param array<int, array<string, mixed>> $history
   *   Guzzle request history, filled by reference.
   * @param array<int, \GuzzleHttp\Psr7\Response|\Throwable> $responses
   *   Queued Jira responses or transport faults.
   * @param array<string, mixed> $overrides
   *   Settings overlay.
   */
  private function gateway(
    array &$history,
    array $responses,
    array $overrides = [],
  ): JiraGateway {
    $stack = HandlerStack::create(new MockHandler($responses));
    // Guzzle types this container as array|ArrayAccess, which is invariant
    // with the recorded-request array the tests read.
    // @phpstan-ignore parameterByRef.type
    $stack->push(Middleware::history($history));
    $settings = new Settings([
      'agency_triage' => $overrides + [
        'api_token' => self::TOKEN,
        'email' => 'bot@example.test',
        'workspace_id' => 'default',
        'workspaces' => [
          'default' => [
            'base_url' => 'https://jira.example.test',
            'service_desk_id' => '1',
            'queue_id' => '10',
          ],
        ],
      ],
    ]);
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')->willReturnMap([
      ['workspace_id', 'default'],
      ['email', ''],
      ['api_token_key', ''],
      [
        'workspaces',
        [
          'default' => [
            'base_url' => '',
            'service_desk_id' => '',
            'queue_id' => '',
          ],
        ],
      ],
    ]);
    $factory = $this->createMock(ConfigFactoryInterface::class);
    $factory->method('get')
      ->with('agency_triage.settings')
      ->willReturn($config);
    return new JiraGateway(
      new Client(['handler' => $stack]),
      $settings,
      $factory,
      new NullLogger(),
    );
  }

  /**
   * JSON response helper.
   *
   * @param array<string, mixed> $payload
   *   Body.
   */
  private function json(int $status, array $payload): Response {
    return new Response($status, [
      'Content-Type' => 'application/json',
    ], json_encode($payload, JSON_THROW_ON_ERROR));
  }

  /**
   * Synthetic queue page.
   *
   * @param list<array<string, mixed>> $issues
   *   Issue objects.
   *
   * @return array<string, mixed>
   *   Jira queue JSON.
   */
  private function queuePayload(array $issues): array {
    return [
      'size' => count($issues),
      'start' => 0,
      'limit' => 50,
      'isLastPage' => TRUE,
      'values' => $issues,
    ];
  }

  /**
   * Synthetic Jira issue.
   *
   * @return array<string, mixed>
   *   Issue JSON.
   */
  private function issue(string $key, string $summary, string $status): array {
    return [
      'id' => '10001',
      'key' => $key,
      'fields' => [
        'summary' => $summary,
        'status' => ['name' => $status],
        'reporter' => [
          'displayName' => 'Alex Example',
          'emailAddress' => 'alex@example.test',
        ],
        'created' => '2024-01-02T10:00:00.000+0000',
        'updated' => '2024-01-02T11:00:00.000+0000',
      ],
    ];
  }

  /**
   * Synthetic SLA document with one ongoing cycle.
   *
   * @return array<string, mixed>
   *   Jira SLA JSON.
   */
  private function slaPayload(
    bool $breached,
    int $millis,
    string $friendly,
  ): array {
    return [
      'size' => 1,
      'start' => 0,
      'limit' => 50,
      'isLastPage' => TRUE,
      'values' => [
        [
          'id' => '2',
          'name' => 'Time to first response',
          'ongoingCycle' => [
            'breached' => $breached,
            'paused' => FALSE,
            'remainingTime' => [
              'millis' => $millis,
              'friendly' => $friendly,
            ],
          ],
        ],
      ],
    ];
  }

}
