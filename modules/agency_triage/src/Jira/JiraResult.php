<?php

declare(strict_types=1);

namespace Drupal\agency_triage\Jira;

/**
 * Normalized Jira read outcome for the triage proxy.
 */
final class JiraResult {

  public const OK = 'ok';
  public const DENIED = 'denied';
  public const NOT_FOUND = 'not_found';
  public const RATE_LIMITED = 'rate_limited';
  public const UNAVAILABLE = 'unavailable';
  public const MISCONFIGURED = 'misconfigured';

  /**
   * @param array<string, mixed> $payload
   *   Public JSON body. Never includes credentials or raw Jira errors.
   */
  private function __construct(
    public readonly string $kind,
    public readonly int $status,
    public readonly array $payload = [],
    public readonly ?int $retryAfter = NULL,
  ) {}

  /**
   * Successful read.
   *
   * @param array<string, mixed> $payload
   *   Normalized body.
   */
  public static function ok(array $payload): self {
    return new self(self::OK, 200, $payload);
  }

  /**
   * Missing or unusable Jira connection settings.
   */
  public static function misconfigured(): self {
    return new self(self::MISCONFIGURED, 503, [
      'error' => self::MISCONFIGURED,
    ]);
  }

  /**
   * Jira refused the service account (401 or 403).
   */
  public static function denied(): self {
    return new self(self::DENIED, 403, ['error' => self::DENIED]);
  }

  /**
   * Workspace, queue or issue was not found.
   */
  public static function notFound(): self {
    return new self(self::NOT_FOUND, 404, ['error' => self::NOT_FOUND]);
  }

  /**
   * Jira rate-limited the service account.
   *
   * @param int|null $retryAfter
   *   Seconds from Retry-After, when present and valid.
   */
  public static function rateLimited(?int $retryAfter): self {
    return new self(self::RATE_LIMITED, 429, [
      'error' => self::RATE_LIMITED,
    ], $retryAfter);
  }

  /**
   * Jira was down, timed out or returned an unexpected status.
   */
  public static function unavailable(): self {
    return new self(self::UNAVAILABLE, 503, [
      'error' => self::UNAVAILABLE,
    ]);
  }

}
