<?php

declare(strict_types=1);

namespace Drupal\agency_triage\Jira;

/**
 * Read-only Jira Service Management client for one support queue.
 */
interface JiraGatewayInterface {

  /**
   * Lists issues in the workspace's configured queue, with SLA summaries.
   *
   * @param string $workspaceId
   *   Workspace machine name from the proxy route.
   *
   * @return \Drupal\agency_triage\Jira\JiraResult
   *   Normalized queue payload or a typed failure.
   */
  public function queue(string $workspaceId): JiraResult;

  /**
   * Reads one request in the workspace's desk.
   *
   * @param string $workspaceId
   *   Workspace machine name from the proxy route.
   * @param string $issue
   *   Jira issue key.
   *
   * @return \Drupal\agency_triage\Jira\JiraResult
   *   Normalized request payload or a typed failure.
   */
  public function request(string $workspaceId, string $issue): JiraResult;

  /**
   * Reads SLA cycles for one request.
   *
   * @param string $workspaceId
   *   Workspace machine name from the proxy route.
   * @param string $issue
   *   Jira issue key.
   *
   * @return \Drupal\agency_triage\Jira\JiraResult
   *   Normalized SLA payload or a typed failure.
   */
  public function sla(string $workspaceId, string $issue): JiraResult;

}
