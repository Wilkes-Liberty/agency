<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\Controller;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Link;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\agency_engagement\PersonalTimeAccessInterface;
use Drupal\agency_engagement\PersonalTimerInterface;
use Drupal\agency_engagement\TimeRecords;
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
    private readonly PersonalTimerInterface $timers,
    private readonly CsrfTokenGenerator $tokens,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('agency_engagement.time'),
      $container->get('agency_engagement.personal_time_access'),
      $container->get('agency_engagement.personal_timer'),
      $container->get('csrf_token'),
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
    $page = $this->records->withWorkspaceData(
      isset($query['engagement']) ? (int) $query['engagement'] : NULL,
      NULL, (int) ($query['work_after'] ?? 0), (int) ($query['entry_after'] ?? 0), 0, 0,
      $this->build(...),
    );
    if (isset($page['timer'])) {
      [$command, $scope, $title] = $page['timer'];
      $page['timer'] = $this->timerForm($command, $scope, $title);
    }
    return $page;
  }

  /**
   * Exposes only navigation titles and an entry's date, duration and status.
   */
  private function build(array $page): array {
    $build = ['#cache' => ['max-age' => 0]];
    $command = NULL;
    if ($timer = $page['timer']) {
      $command = ['stop', $timer['id'], $timer['revision']];
    }
    elseif (($page['selected_work']['status'] ?? NULL) === 'active'
      && $page['selected_work']['commercial_state'] === 'open') {
      $command = ['start', $page['selected_work']['id'], $this->currentUser()->getTimeZone() ?: 'UTC'];
    }
    if ($command !== NULL) {
      $scope = $this->timerScope($this->currentUser());
      if ($scope !== '') {
        $build['timer'] = [$command, $scope, $page['selected_work']['title'] ?? ''];
      }
    }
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
   * Requires both the personal view and the independent timer permission.
   */
  public function timerAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->timerScope($account) !== '')
      ->setCacheMaxAge(0);
  }

  /**
   * Resolves a fresh binding only when the host permits both capabilities.
   */
  private function timerScope(AccountInterface $account): string {
    if (!$this->access($account)->isAllowed() || !$this->timers->allows($account)) {
      return '';
    }
    return $this->timers->scope($account);
  }

  /**
   * Binds one explicit action and its retry key to the signed-in session.
   */
  private function timerForm(array $command, string $scope, string $title): array {
    $command[] = Crypt::randomBytesBase64();
    $intent = json_encode($command, JSON_THROW_ON_ERROR);
    $proof = $this->tokens->get($this->tokenScope($intent, $scope));
    return [
      '#type' => 'form',
      '#action' => Url::fromRoute('agency_engagement.personal_timer')->toString(),
      '#method' => 'post',
      '#cache' => ['max-age' => 0],
      'intent' => ['#type' => 'hidden', '#name' => 'intent', '#value' => $intent],
      'proof' => ['#type' => 'hidden', '#name' => 'proof', '#value' => $proof],
      'submit' => [
        '#type' => 'submit',
        '#name' => NULL,
        '#value' => $command[0] === 'start'
          ? $this->t('Start timer for @title', ['@title' => $title])
          : $this->t('Stop timer for my running session'),
      ],
    ];
  }

  /**
   * Validates the original intent before invoking the host's replay-safe port.
   */
  public function timer(Request $request): LocalRedirectResponse {
    $scope = $this->timerScope($this->currentUser());
    $fields = $request->request->all();
    $intent = $fields['intent'] ?? NULL;
    $proof = $fields['proof'] ?? NULL;
    if (!$request->isMethod('POST') || $scope === ''
      || $request->query->count() || count($fields) !== 2
      || !is_string($intent) || strlen($intent) > 512 || !is_string($proof)
      || !$this->tokens->validate($proof, $this->tokenScope($intent, $scope))) {
      throw new AccessDeniedHttpException();
    }
    [$action, $target, $parameter, $key] = json_decode($intent, TRUE, 4, JSON_THROW_ON_ERROR);
    match ($action) {
      'start' => $this->timers->startTimer($scope, $key, $target, $parameter),
      'stop' => $this->timers->stopTimer($scope, $key, $target, $parameter),
      default => throw new AccessDeniedHttpException(),
    };
    $this->messenger()->addStatus($action === 'start'
      ? $this->t('Timer start recorded.')
      : $this->t('Timer stop recorded. Stopped sessions are separate from submitted time.'));
    $response = new LocalRedirectResponse(Url::fromRoute('agency_engagement.personal_time')->toString(), 303);
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

  /**
   * Separates commands by user, action, exact target and retry key.
   */
  private function tokenScope(string $intent, string $scope): string {
    return 'agency_engagement.personal_timer:' . json_encode([$this->currentUser()->id(), $scope, $intent], JSON_THROW_ON_ERROR);
  }

  /**
   * Keeps navigation on the personal page without forwarding request data.
   */
  private function urlFor(array $query): Url {
    return Url::fromRoute('agency_engagement.personal_time', [], ['query' => $query]);
  }

}
