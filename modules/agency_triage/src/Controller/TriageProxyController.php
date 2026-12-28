<?php

declare(strict_types=1);

namespace Drupal\agency_triage\Controller;

use Drupal\agency_triage\Jira\JiraGatewayInterface;
use Drupal\agency_triage\Jira\JiraResult;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Same-origin JSON proxy. GET only; never writes to Jira or Drupal drafts.
 */
final class TriageProxyController extends ControllerBase {

  public function __construct(
    private readonly JiraGatewayInterface $jira,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('agency_triage.jira'));
  }

  /**
   * Returns the workspace queue.
   */
  public function queue(string $workspace): JsonResponse {
    return $this->respond($this->jira->queue($workspace));
  }

  /**
   * Returns one request. Comments and write actions are omitted.
   */
  public function request(string $workspace, string $issue): JsonResponse {
    return $this->respond($this->jira->request($workspace, $issue));
  }

  /**
   * Returns SLA summary for one request.
   */
  public function sla(string $workspace, string $issue): JsonResponse {
    return $this->respond($this->jira->sla($workspace, $issue));
  }

  /**
   * Converts a gateway result into a public JSON response.
   */
  private function respond(JiraResult $result): JsonResponse {
    $response = new JsonResponse($result->payload, $result->status);
    $response->headers->set('Cache-Control', 'no-store');
    if ($result->retryAfter !== NULL) {
      $response->headers->set('Retry-After', (string) $result->retryAfter);
    }
    return $response;
  }

}
