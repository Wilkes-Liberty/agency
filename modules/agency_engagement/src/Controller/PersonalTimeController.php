<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Controller;

use Drupal\agency_engagement\PersonalTimeAccessInterface;
use Drupal\agency_engagement\TimeRecords;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Displays the signed-in contributor's current work and recorded time.
 */
final class PersonalTimeController extends ControllerBase {

  public function __construct(
    private readonly TimeRecords $records,
    private readonly PersonalTimeAccessInterface $policy,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('agency_engagement.time'),
      $container->get('agency_engagement.personal_time_access'),
    );
  }

  /**
   * Both route discovery and requests follow current host authority.
   */
  public function access(AccountInterface $account): AccessResultInterface {
    $allowed = $account->isAuthenticated() && $this->policy->allows($account);
    if ($allowed) {
      try {
        agency_require_display_name();
      }
      catch (\LogicException) {
        $allowed = FALSE;
      }
    }
    return AccessResult::allowedIf($allowed)->setCacheMaxAge(0);
  }

  /**
   * Reads one authorized page. Identity comes from the locked time service.
   */
  public function page(Request $request): array {
    if (!$this->access($this->currentUser())->isAllowed()) {
      throw new AccessDeniedHttpException();
    }
    $query = $request->query->all();
    if (array_diff(array_keys($query), ['engagement', 'work_after', 'entry_after'])
      || (isset($query['entry_after']) && !isset($query['engagement']))) {
      throw new BadRequestHttpException();
    }
    foreach ($query as $value) {
      if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) {
        throw new BadRequestHttpException();
      }
    }
    return $this->records->withWorkspaceData(
      isset($query['engagement']) ? (int) $query['engagement'] : NULL,
      NULL, (int) ($query['work_after'] ?? 0), (int) ($query['entry_after'] ?? 0), 0, 0,
      $this->build(...),
    );
  }

  /**
   * Exposes only navigation titles and an entry's date, duration and status.
   */
  private function build(array $page): array {
    $build = ['#cache' => ['max-age' => 0]];
    $items = [];
    foreach ($page['work'] as $work) {
      $items[] = Link::fromTextAndUrl($work['title'], $this->urlFor(['engagement' => $work['id']]))->toRenderable();
    }
    $build['work'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('My engagements'),
      '#items' => $items,
      '#empty' => $this->t('No current assignments.'),
    ];
    if ($page['work_next'] !== NULL) {
      $build['more'] = [
        '#type' => 'link',
        '#title' => $this->t('Next engagements'),
        '#url' => $this->urlFor(['work_after' => $page['work_next']]),
      ];
    }
    if ($work = $page['selected_work']) {
      $rows = [];
      foreach ($page['entries'] as $entry) {
        $seconds = $entry['seconds'];
        $rows[] = [
          ['data' => ['#plain_text' => $entry['entry_date']]],
          sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60),
          match ($entry['status']) {
            'drafted' => $this->t('Draft'),
            'submitted' => $this->t('Submitted'),
            'accepted' => $this->t('Accepted'),
            default => throw new AccessDeniedHttpException(),
          },
        ];
      }
      $build['entries'] = [
        '#type' => 'table',
        '#caption' => $this->t('Time for @title', ['@title' => $work['title']]),
        '#header' => [$this->t('Date'), $this->t('Duration (hours:minutes:seconds)'), $this->t('Status')],
        '#rows' => $rows,
        '#empty' => $this->t('No recorded time.'),
      ];
      if ($page['entries_next'] !== NULL) {
        $build['next'] = [
          '#type' => 'link',
          '#title' => $this->t('Next entries'),
          '#url' => $this->urlFor(['engagement' => $work['id'], 'entry_after' => $page['entries_next']]),
        ];
      }
    }
    return $build;
  }

  /**
   * Keeps navigation on the personal page without forwarding request data.
   */
  private function urlFor(array $query): Url {
    return Url::fromRoute('agency_engagement.personal_time', [], ['query' => $query]);
  }

}
