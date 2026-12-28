<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_triage\Kernel;

use Drupal\agency_triage\Controller\TriageProxyController;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Controller mapping for mocked Jira success and failure states.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class TriageProxyTest extends TriageKernelTestBase {

  /**
   * A populated queue becomes public JSON with the workspace id.
   */
  public function testQueueSuccess(): void {
    $this->bindHttp([
      $this->json([
        'size' => 1,
        'start' => 0,
        'limit' => 50,
        'isLastPage' => TRUE,
        'values' => [
          [
            'key' => 'EX-1',
            'fields' => [
              'summary' => 'Printer jam',
              'status' => ['name' => 'Waiting for support'],
              'reporter' => ['displayName' => 'Alex Example'],
              'created' => '2024-01-02T10:00:00.000+0000',
              'updated' => '2024-01-02T11:00:00.000+0000',
            ],
          ],
        ],
      ]),
      $this->json([
        'values' => [
          [
            'name' => 'Time to first response',
            'ongoingCycle' => [
              'breached' => FALSE,
              'paused' => FALSE,
              'remainingTime' => [
                'millis' => 3600000,
                'friendly' => '1h',
              ],
            ],
          ],
        ],
      ]),
    ]);
    $response = $this->proxy()->queue('default');
    $this->assertSame(200, $response->getStatusCode());
    $body = json_decode($response->getContent(), TRUE);
    $this->assertSame('default', $body['workspaceId']);
    $this->assertSame('EX-1', $body['issues'][0]['key']);
    $this->assertSame('1h', $body['issues'][0]['sla']['remainingFriendly']);
  }

  /**
   * An empty Jira queue is 200 with no issues.
   */
  public function testQueueEmpty(): void {
    $this->bindHttp([
      $this->json([
        'size' => 0,
        'start' => 0,
        'limit' => 50,
        'isLastPage' => TRUE,
        'values' => [],
      ]),
    ]);
    $response = $this->proxy()->queue('default');
    $this->assertSame(200, $response->getStatusCode());
    $body = json_decode($response->getContent(), TRUE);
    $this->assertSame([], $body['issues']);
  }

  /**
   * Jira 403 becomes a denied JSON body.
   */
  public function testQueueDenied(): void {
    $this->bindHttp([new Response(403)]);
    $response = $this->proxy()->queue('default');
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame(
      ['error' => 'denied'],
      json_decode($response->getContent(), TRUE),
    );
  }

  /**
   * Jira 429 copies Retry-After onto the island response.
   */
  public function testQueueRateLimitedPassesRetryAfter(): void {
    $this->bindHttp([new Response(429, ['Retry-After' => '15'])]);
    $response = $this->proxy()->queue('default');
    $this->assertSame(429, $response->getStatusCode());
    $this->assertSame('15', $response->headers->get('Retry-After'));
    $this->assertSame(
      ['error' => 'rate_limited'],
      json_decode($response->getContent(), TRUE),
    );
  }

  /**
   * Jira 5xx becomes a clean unavailable payload.
   */
  public function testQueueUnavailable(): void {
    $this->bindHttp([new Response(502)]);
    $response = $this->proxy()->queue('default');
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame(
      ['error' => 'unavailable'],
      json_decode($response->getContent(), TRUE),
    );
  }

  /**
   * A workspace other than the configured default is not served.
   */
  public function testUnknownWorkspaceIsNotFound(): void {
    $history = $this->bindHttp([]);
    $response = $this->proxy()->queue('other');
    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame([], $history);
  }

  /**
   * Builds the proxy against the rebound gateway.
   */
  private function proxy(): TriageProxyController {
    return TriageProxyController::create($this->container);
  }

  /**
   * JSON 200 helper.
   *
   * @param array<string, mixed> $payload
   *   Body.
   */
  private function json(array $payload): Response {
    return new Response(200, [
      'Content-Type' => 'application/json',
    ], json_encode($payload, JSON_THROW_ON_ERROR));
  }

}
