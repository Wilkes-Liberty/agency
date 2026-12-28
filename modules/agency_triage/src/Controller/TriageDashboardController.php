<?php

declare(strict_types=1);

namespace Drupal\agency_triage\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Mounts the read-only support triage island on an admin route.
 */
final class TriageDashboardController extends ControllerBase {

  public function __construct(
    private readonly Settings $settings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('settings'));
  }

  /**
   * Renders the island mount point. Credentials never reach this markup.
   *
   * @return array<string, mixed>
   *   Render array attaching the prebuilt island library.
   */
  public function page(): array {
    $config = $this->config('agency_triage.settings');
    $bag = $this->settings->get('agency_triage', []);
    $bag = is_array($bag) ? $bag : [];
    $workspace = $this->firstString([
      $bag['workspace_id'] ?? NULL,
      $config->get('workspace_id'),
    ]) ?? 'default';
    $workspaceConfig = [];
    if (isset($bag['workspaces'][$workspace])
      && is_array($bag['workspaces'][$workspace])) {
      $workspaceConfig = $bag['workspaces'][$workspace];
    }
    $installedWorkspaces = $config->get('workspaces');
    $installed = is_array($installedWorkspaces)
      ? ($installedWorkspaces[$workspace] ?? [])
      : [];
    if (!is_array($installed)) {
      $installed = [];
    }
    $deskId = $this->firstString([
      $workspaceConfig['service_desk_id'] ?? NULL,
      $installed['service_desk_id'] ?? NULL,
    ]) ?? '';
    $queueId = $this->firstString([
      $workspaceConfig['queue_id'] ?? NULL,
      $installed['queue_id'] ?? NULL,
    ]) ?? '';
    $queueUrl = Url::fromRoute('agency_triage.api_queue', [
      'workspace' => $workspace,
    ])->toString();
    $requestUrl = Url::fromRoute('agency_triage.api_request', [
      'workspace' => $workspace,
      'issue' => 'PLACEHOLDER-0',
    ])->toString();
    $slaUrl = Url::fromRoute('agency_triage.api_sla', [
      'workspace' => $workspace,
      'issue' => 'PLACEHOLDER-0',
    ])->toString();
    $basePath = Url::fromRoute('agency_triage.dashboard')->toString();
    return [
      '#type' => 'container',
      '#attributes' => [
        'id' => 'agency-triage-root',
        'class' => ['agency-triage'],
        'data-workspace-id' => $workspace,
        'data-desk-id' => $deskId,
        'data-queue-id' => $queueId,
        'data-base-path' => $basePath,
        'data-api-queue' => $queueUrl,
        'data-api-request' => str_replace(
          'PLACEHOLDER-0',
          '__KEY__',
          $requestUrl,
        ),
        'data-api-sla' => str_replace('PLACEHOLDER-0', '__KEY__', $slaUrl),
      ],
      'fallback' => [
        '#markup' => '<p>' . $this->t('Loading the support queue.') . '</p>',
      ],
      '#attached' => [
        'library' => ['agency_triage/dashboard'],
      ],
    ];
  }

  /**
   * Returns the first non-empty string.
   *
   * @param list<mixed> $values
   *   Candidate values.
   */
  private function firstString(array $values): ?string {
    foreach ($values as $value) {
      if (is_string($value) && trim($value) !== '') {
        return trim($value);
      }
    }
    return NULL;
  }

}
