<?php

declare(strict_types=1);

namespace Drupal\agency_triage\Jira;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * GET-only Jira Cloud Service Management client.
 *
 * Credentials stay in settings.php, the process environment or an optional
 * Key module key. The browser never receives them. This class issues GET
 * requests only; later MCP draft writes live in Drupal, not here.
 */
final class JiraGateway implements JiraGatewayInterface {

  /**
   * Queue page size requested from Jira.
   */
  private const QUEUE_PAGE = 50;

  /**
   * Hard cap matching the island render budget.
   */
  private const QUEUE_MAX = 200;

  /**
   * Bounded JSON body size for Jira responses.
   */
  private const BODY_LIMIT = 1048576;

  public function __construct(
    private readonly ClientInterface $http,
    private readonly Settings $settings,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
    private readonly mixed $keys = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function queue(string $workspaceId): JiraResult {
    $connection = $this->connection($workspaceId);
    if ($connection instanceof JiraResult) {
      return $connection;
    }
    $queue = $this->readQueue($connection);
    if ($queue instanceof JiraResult) {
      return $queue;
    }

    $withSla = $this->attachSlaSummaries($connection, $queue['issues']);
    if ($withSla instanceof JiraResult) {
      return $withSla;
    }

    return JiraResult::ok([
      'workspaceId' => $connection['workspaceId'],
      'deskId' => $connection['serviceDeskId'],
      'queueId' => $connection['queueId'],
      'issues' => $withSla,
      'hasMore' => $queue['hasMore'],
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function request(string $workspaceId, string $issue): JiraResult {
    $connection = $this->connection($workspaceId);
    if ($connection instanceof JiraResult) {
      return $connection;
    }
    if (!$this->validIssueKey($issue)) {
      return JiraResult::notFound();
    }
    $refusal = $this->queueRefusal($connection, $issue);
    if ($refusal !== NULL) {
      return $refusal;
    }
    $path = '/rest/servicedeskapi/request/' . rawurlencode($issue);
    $result = $this->get($connection, $path, [], 'request');
    if ($result->kind !== JiraResult::OK) {
      return $result;
    }
    // Jira answers a moved issue's old key with the issue at its new key,
    // which the queue check above did not cover.
    if (($result->payload['issueKey'] ?? NULL) !== $issue) {
      return JiraResult::notFound();
    }
    $normalized = $this->normalizeRequest($result->payload, $issue);
    if ($normalized === NULL) {
      return JiraResult::unavailable();
    }
    return JiraResult::ok($normalized);
  }

  /**
   * {@inheritdoc}
   */
  public function sla(string $workspaceId, string $issue): JiraResult {
    $connection = $this->connection($workspaceId);
    if ($connection instanceof JiraResult) {
      return $connection;
    }
    if (!$this->validIssueKey($issue)) {
      return JiraResult::notFound();
    }
    $refusal = $this->queueRefusal($connection, $issue);
    if ($refusal !== NULL) {
      return $refusal;
    }
    $path = '/rest/servicedeskapi/request/' . rawurlencode($issue) . '/sla';
    $result = $this->get($connection, $path, [], 'sla');
    if ($result->kind !== JiraResult::OK) {
      return $result;
    }
    return JiraResult::ok([
      'key' => $issue,
      'sla' => $this->summarizeSla($result->payload),
    ]);
  }

  /**
   * Reads the configured queue, up to the island's render budget.
   *
   * @param array<string, string> $connection
   *   Resolved workspace connection.
   * @param string|null $until
   *   Issue key that ends the read once found, or NULL to read every page.
   *
   * @return array<string, mixed>|\Drupal\agency_triage\Jira\JiraResult
   *   The 'issues' rows and a 'hasMore' flag, or a failure from Jira.
   */
  private function readQueue(
    array $connection,
    ?string $until = NULL,
  ): array|JiraResult {
    $path = sprintf(
      '/rest/servicedeskapi/servicedesk/%s/queue/%s/issue',
      rawurlencode($connection['serviceDeskId']),
      rawurlencode($connection['queueId']),
    );
    $issues = [];
    $start = 0;
    do {
      $result = $this->get($connection, $path, [
        'start' => (string) $start,
        'limit' => (string) self::QUEUE_PAGE,
      ], 'queue');
      if ($result->kind !== JiraResult::OK) {
        return $result;
      }
      $page = $this->issueRows($result->payload);
      foreach ($page as $row) {
        if (count($issues) >= self::QUEUE_MAX) {
          return ['issues' => $issues, 'hasMore' => TRUE];
        }
        $issues[] = $row;
        if ($until !== NULL && $row['key'] === $until) {
          return ['issues' => $issues, 'hasMore' => FALSE];
        }
      }
      $isLast = ($result->payload['isLastPage'] ?? FALSE) === TRUE;
      $start += self::QUEUE_PAGE;
    } while (!$isLast && $page !== []);
    return ['issues' => $issues, 'hasMore' => FALSE];
  }

  /**
   * Refuses an issue that the configured queue does not list.
   *
   * The service account can read more than this queue, so an issue key alone
   * does not show that the coordinator may see the issue. The check covers the
   * same rows as the dashboard.
   *
   * @param array<string, string> $connection
   *   Resolved workspace connection.
   * @param string $issue
   *   Requested issue key.
   *
   * @return \Drupal\agency_triage\Jira\JiraResult|null
   *   Not found, the failure that prevented the check, or NULL when listed.
   */
  private function queueRefusal(array $connection, string $issue): ?JiraResult {
    $queue = $this->readQueue($connection, $issue);
    if ($queue instanceof JiraResult) {
      return $queue;
    }
    return in_array($issue, array_column($queue['issues'], 'key'), TRUE)
      ? NULL
      : JiraResult::notFound();
  }

  /**
   * Resolves the single slice-1 workspace and shared credential.
   *
   * @return array{
   *   workspaceId: string,
   *   baseUrl: string,
   *   serviceDeskId: string,
   *   queueId: string,
   *   email: string,
   *   token: string
   * }|\Drupal\agency_triage\Jira\JiraResult
   *   Connection values, or misconfigured/not found.
   */
  private function connection(string $workspaceId): array|JiraResult {
    if (!$this->validWorkspaceId($workspaceId)) {
      return JiraResult::notFound();
    }
    $config = $this->configFactory->get('agency_triage.settings');
    $defaultId = $this->firstString([
      $this->settingsBag()['workspace_id'] ?? NULL,
      $config->get('workspace_id'),
    ]);
    // Slice 1 serves only the configured default workspace. Extra map
    // keys stay in config for later slices and are not exposed here.
    if ($defaultId === NULL || $workspaceId !== $defaultId) {
      return JiraResult::notFound();
    }
    $settingsWorkspaces = $this->settingsBag()['workspaces'] ?? [];
    $fromSettings = is_array($settingsWorkspaces)
      ? ($settingsWorkspaces[$workspaceId] ?? [])
      : [];
    if (!is_array($fromSettings)) {
      $fromSettings = [];
    }
    $configWorkspaces = $config->get('workspaces');
    $fromConfig = is_array($configWorkspaces)
      ? ($configWorkspaces[$workspaceId] ?? [])
      : [];
    if (!is_array($fromConfig)) {
      $fromConfig = [];
    }
    $baseUrl = $this->validBaseUrl($this->firstString([
      $fromSettings['base_url'] ?? NULL,
      getenv('AGENCY_TRIAGE_BASE_URL') ?: NULL,
      $fromConfig['base_url'] ?? NULL,
    ]));
    $deskId = $this->validId($this->firstString([
      $fromSettings['service_desk_id'] ?? NULL,
      $fromConfig['service_desk_id'] ?? NULL,
    ]));
    $queueId = $this->validId($this->firstString([
      $fromSettings['queue_id'] ?? NULL,
      $fromConfig['queue_id'] ?? NULL,
    ]));
    $email = $this->validEmail($this->firstString([
      $this->settingsBag()['email'] ?? NULL,
      getenv('AGENCY_TRIAGE_EMAIL') ?: NULL,
      $config->get('email'),
    ]));
    $token = $this->token($config->get('api_token_key'));
    if ($baseUrl === NULL || $deskId === NULL || $queueId === NULL
      || $email === NULL || $token === NULL) {
      return JiraResult::misconfigured();
    }
    return [
      'workspaceId' => $workspaceId,
      'baseUrl' => $baseUrl,
      'serviceDeskId' => $deskId,
      'queueId' => $queueId,
      'email' => $email,
      'token' => $token,
    ];
  }

  /**
   * Reads the API token from settings, the environment or Key.
   */
  private function token(mixed $keyId): ?string {
    $fromSettings = $this->firstString([
      $this->settingsBag()['api_token'] ?? NULL,
    ]);
    if ($fromSettings !== NULL) {
      return $fromSettings;
    }
    $fromEnv = $this->firstString([getenv('AGENCY_TRIAGE_API_TOKEN') ?: NULL]);
    if ($fromEnv !== NULL) {
      return $fromEnv;
    }
    if (!is_string($keyId) || $keyId === '' || !is_object($this->keys)
      || !method_exists($this->keys, 'getKey')) {
      return NULL;
    }
    $key = $this->keys->getKey($keyId);
    if (!is_object($key) || !method_exists($key, 'getKeyValue')) {
      return NULL;
    }
    return $this->firstString([$key->getKeyValue()]);
  }

  /**
   * Loads SLA summaries concurrently so a full queue stays inside one poll.
   *
   * @param array<string, string> $connection
   *   Resolved workspace connection.
   * @param list<array<string, mixed>> $issues
   *   Public queue rows.
   *
   * @return list<array<string, mixed>>|\Drupal\agency_triage\Jira\JiraResult
   *   Rows with SLA, or a hard failure from Jira.
   */
  private function attachSlaSummaries(
    array $connection,
    array $issues,
  ): array|JiraResult {
    if ($issues === []) {
      return $issues;
    }
    $promises = [];
    foreach ($issues as $index => $row) {
      $path = '/rest/servicedeskapi/request/'
        . rawurlencode($row['key']) . '/sla';
      $promises[$index] = $this->http->requestAsync(
        'GET',
        $connection['baseUrl'] . $path,
        $this->requestOptions($connection, []),
      );
    }
    $settled = Utils::settle($promises)->wait();
    foreach ($settled as $index => $outcome) {
      if (($outcome['state'] ?? '') !== 'fulfilled'
        || !$outcome['value'] instanceof ResponseInterface) {
        $this->logger->warning('Jira sla request failed.');
        $issues[$index]['sla'] = NULL;
        continue;
      }
      $result = $this->interpret($outcome['value'], 'sla');
      if (in_array($result->kind, [
        JiraResult::DENIED,
        JiraResult::RATE_LIMITED,
        JiraResult::MISCONFIGURED,
      ], TRUE)) {
        return $result;
      }
      $issues[$index]['sla'] = $result->kind === JiraResult::OK
        ? $this->summarizeSla($result->payload)
        : NULL;
    }
    return $issues;
  }

  /**
   * Performs one GET against Jira and maps transport failures.
   *
   * @param array<string, string> $connection
   *   Resolved workspace connection.
   * @param array<string, string> $query
   *   Query string values.
   */
  private function get(
    array $connection,
    string $path,
    array $query,
    string $template,
  ): JiraResult {
    try {
      $response = $this->http->request(
        'GET',
        $connection['baseUrl'] . $path,
        $this->requestOptions($connection, $query),
      );
    }
    catch (GuzzleException) {
      $this->logger->warning('Jira @template request failed.', [
        '@template' => $template,
      ]);
      return JiraResult::unavailable();
    }
    return $this->interpret($response, $template);
  }

  /**
   * Shared GET options. Never used for POST, PUT or DELETE.
   *
   * @param array<string, string> $connection
   *   Resolved workspace connection.
   * @param array<string, string> $query
   *   Query string values.
   *
   * @return array<string, mixed>
   *   Guzzle request options.
   */
  private function requestOptions(array $connection, array $query): array {
    return [
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
      'connect_timeout' => 5,
      'timeout' => 20,
      'query' => $query,
      'headers' => [
        'Accept' => 'application/json',
        'Authorization' => 'Basic ' . base64_encode(
          $connection['email'] . ':' . $connection['token'],
        ),
      ],
    ];
  }

  /**
   * Maps a Jira HTTP response to a public result.
   */
  private function interpret(
    ResponseInterface $response,
    string $template,
  ): JiraResult {
    $status = $response->getStatusCode();
    if ($status === 401 || $status === 403) {
      $this->logger->notice('Jira @template returned @status.', [
        '@template' => $template,
        '@status' => (string) $status,
      ]);
      return JiraResult::denied();
    }
    if ($status === 404) {
      return JiraResult::notFound();
    }
    if ($status === 429) {
      return JiraResult::rateLimited($this->retryAfter($response));
    }
    if ($status < 200 || $status >= 300) {
      $this->logger->warning('Jira @template returned @status.', [
        '@template' => $template,
        '@status' => (string) $status,
      ]);
      return JiraResult::unavailable();
    }
    $payload = $this->decode($response);
    if ($payload === NULL) {
      return JiraResult::unavailable();
    }
    return JiraResult::ok($payload);
  }

  /**
   * Reads Retry-After as a whole number of seconds.
   */
  private function retryAfter(ResponseInterface $response): ?int {
    $header = $response->getHeaderLine('Retry-After');
    if ($header !== '' && preg_match('/^[0-9]{1,6}$/D', $header)) {
      return (int) $header;
    }
    return NULL;
  }

  /**
   * Decodes a bounded JSON object.
   *
   * @return array<string, mixed>|null
   *   Decoded object, or NULL when the body is unusable.
   */
  private function decode(ResponseInterface $response): ?array {
    $stream = $response->getBody();
    $body = '';
    while (!$stream->eof() && strlen($body) <= self::BODY_LIMIT) {
      $chunk = $stream->read(min(8192, self::BODY_LIMIT + 1 - strlen($body)));
      // An empty read is treated as the end of the body. A stuck stream
      // that never signals EOF would otherwise loop without progress.
      if ($chunk === '') {
        break;
      }
      $body .= $chunk;
    }
    if (strlen($body) > self::BODY_LIMIT) {
      return NULL;
    }
    try {
      $value = json_decode($body, TRUE, 32, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return NULL;
    }
    return is_array($value) ? $value : NULL;
  }

  /**
   * Extracts public queue rows from a Jira page.
   *
   * @param array<string, mixed> $payload
   *   Jira queue JSON.
   *
   * @return list<array<string, mixed>>
   *   Normalized rows without requester emails.
   */
  private function issueRows(array $payload): array {
    $values = $payload['values'] ?? [];
    if (!is_array($values)) {
      return [];
    }
    $rows = [];
    foreach ($values as $issue) {
      if (!is_array($issue)) {
        continue;
      }
      $key = is_string($issue['key'] ?? NULL) ? $issue['key'] : '';
      if (!$this->validIssueKey($key)) {
        continue;
      }
      $fields = is_array($issue['fields'] ?? NULL) ? $issue['fields'] : [];
      $status = is_array($fields['status'] ?? NULL) ? $fields['status'] : [];
      $reporter = is_array($fields['reporter'] ?? NULL)
        ? $fields['reporter'] : [];
      $rows[] = [
        'key' => $key,
        'summary' => $this->plain($fields['summary'] ?? NULL),
        'status' => $this->plain($status['name'] ?? NULL),
        'requester' => $this->plain($reporter['displayName'] ?? NULL),
        'created' => $this->plain($fields['created'] ?? NULL),
        'updated' => $this->plain($fields['updated'] ?? NULL),
        'sla' => NULL,
      ];
    }
    return $rows;
  }

  /**
   * Builds the read-only request panel payload.
   *
   * @param array<string, mixed> $payload
   *   Jira request JSON.
   *
   * @return array<string, mixed>|null
   *   Public fields, or NULL when the key is missing.
   */
  private function normalizeRequest(array $payload, string $issue): ?array {
    $key = is_string($payload['issueKey'] ?? NULL)
      ? $payload['issueKey'] : $issue;
    if (!$this->validIssueKey($key)) {
      return NULL;
    }
    $status = is_array($payload['currentStatus'] ?? NULL)
      ? $payload['currentStatus'] : [];
    $reporter = is_array($payload['reporter'] ?? NULL)
      ? $payload['reporter'] : [];
    $created = is_array($payload['createdDate'] ?? NULL)
      ? $payload['createdDate'] : [];
    $fields = is_array($payload['requestFieldValues'] ?? NULL)
      ? $payload['requestFieldValues'] : [];
    $byId = [];
    foreach ($fields as $field) {
      if (!is_array($field) || !is_string($field['fieldId'] ?? NULL)) {
        continue;
      }
      $byId[$field['fieldId']] = $field['value'] ?? NULL;
    }
    $type = is_array($payload['requestType'] ?? NULL)
      ? $payload['requestType'] : [];
    return [
      'key' => $key,
      'summary' => $this->plain($byId['summary'] ?? NULL),
      'description' => $this->plain($byId['description'] ?? NULL),
      'status' => $this->plain($status['status'] ?? NULL),
      'requester' => $this->plain($reporter['displayName'] ?? NULL),
      'created' => $this->plain(
        $created['iso8601'] ?? $created['friendly'] ?? NULL,
      ),
      'requestType' => $this->plain($type['name'] ?? NULL),
    ];
  }

  /**
   * Picks the most urgent SLA cycle for the table and panel.
   *
   * @param array<string, mixed> $payload
   *   Jira SLA JSON.
   *
   * @return array<string, mixed>|null
   *   Public SLA summary, or NULL when none are present.
   */
  private function summarizeSla(array $payload): ?array {
    $values = $payload['values'] ?? [];
    if (!is_array($values)) {
      return NULL;
    }
    $best = NULL;
    foreach ($values as $row) {
      if (!is_array($row)) {
        continue;
      }
      $ongoing = is_array($row['ongoingCycle'] ?? NULL)
        ? $row['ongoingCycle'] : NULL;
      if ($ongoing === NULL) {
        continue;
      }
      $remaining = is_array($ongoing['remainingTime'] ?? NULL)
        ? $ongoing['remainingTime'] : [];
      $candidate = [
        'name' => $this->plain($row['name'] ?? NULL) ?: 'SLA',
        'breached' => ($ongoing['breached'] ?? FALSE) === TRUE,
        'paused' => ($ongoing['paused'] ?? FALSE) === TRUE,
        'remainingMillis' => is_int($remaining['millis'] ?? NULL)
          ? $remaining['millis'] : NULL,
        'remainingFriendly' => $this->plain($remaining['friendly'] ?? NULL),
      ];
      if ($this->slaIsMoreUrgent($candidate, $best)) {
        $best = $candidate;
      }
    }
    return $best;
  }

  /**
   * Prefers a breached cycle, then the shortest remaining time.
   *
   * @param array<string, mixed> $candidate
   *   SLA under consideration.
   * @param array<string, mixed>|null $current
   *   Winner so far.
   */
  private function slaIsMoreUrgent(array $candidate, ?array $current): bool {
    if ($current === NULL) {
      return TRUE;
    }
    if ($candidate['breached'] && !$current['breached']) {
      return TRUE;
    }
    if ($current['breached'] && !$candidate['breached']) {
      return FALSE;
    }
    $next = $candidate['remainingMillis'];
    $held = $current['remainingMillis'];
    if (!is_int($next)) {
      return FALSE;
    }
    return !is_int($held) || $next < $held;
  }

  /**
   * Host-only settings bag for the triage connector.
   *
   * @return array<string, mixed>
   *   `$settings['agency_triage']` when it is a mapping.
   */
  private function settingsBag(): array {
    $bag = $this->settings->get('agency_triage', []);
    return is_array($bag) ? $bag : [];
  }

  /**
   * Returns the first non-empty string in a list of mixed values.
   *
   * @param list<mixed> $values
   *   Candidate values.
   */
  private function firstString(array $values): ?string {
    foreach ($values as $value) {
      if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed !== '') {
          return $trimmed;
        }
      }
    }
    return NULL;
  }

  /**
   * Restricts workspace IDs to a short machine name.
   */
  private function validWorkspaceId(string $id): bool {
    return (bool) preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $id);
  }

  /**
   * Restricts issue keys to PROJECT-123 form.
   */
  private function validIssueKey(string $key): bool {
    return (bool) preg_match('/^[A-Z][A-Z0-9]+-[0-9]+$/D', $key);
  }

  /**
   * Restricts desk and queue IDs to digits.
   */
  private function validId(?string $id): ?string {
    if ($id === NULL || !preg_match('/^[0-9]{1,18}$/D', $id)) {
      return NULL;
    }
    return $id;
  }

  /**
   * Accepts an https Jira origin without credentials in the URL.
   */
  private function validBaseUrl(?string $url): ?string {
    if ($url === NULL) {
      return NULL;
    }
    $url = rtrim($url, '/');
    $parts = parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
      || empty($parts['host']) || isset($parts['user'])
      || isset($parts['pass']) || isset($parts['query'])
      || isset($parts['fragment']) || isset($parts['path'])) {
      return NULL;
    }
    return $url;
  }

  /**
   * Accepts a bounded service-account email.
   */
  private function validEmail(?string $email): ?string {
    if ($email === NULL || strlen($email) > 254
      || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return NULL;
    }
    return $email;
  }

  /**
   * Flattens a Jira field to a short public string.
   */
  private function plain(mixed $value): string {
    if (is_string($value)) {
      return trim($value);
    }
    if (is_array($value) && isset($value['content'])
      && is_array($value['content'])) {
      $parts = [];
      array_walk_recursive(
        $value['content'],
        function ($item) use (&$parts): void {
          if (is_string($item)) {
            $parts[] = $item;
          }
        },
      );
      return trim(implode(' ', $parts));
    }
    return '';
  }

}
