<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Public statement snapshot. Private notes and rates stay unread.
 *
 * Host PDF, bearer transport and GraphQL stay on the adapter.
 */
final class PublicStatementProjection {

  /**
   * Public line keys a statement feed may emit.
   */
  public const KEYS = [
    'public_summary',
    'seconds',
    'date',
  ];

  /**
   * Private time keys that must never appear on a public statement.
   */
  public const PRIVATE_KEYS = [
    'note',
    'hourly_rate_minor',
    'rate_reference',
    'filename',
  ];

  /**
   * Maps one caller-supplied line to public scalars.
   *
   * @param array<string, mixed> $line
   *   Snapshot line from the host adapter.
   *
   * @return array<string, mixed>
   *   Allowlisted public keys only.
   */
  public static function line(array $line): array {
    $seconds = $line['seconds'] ?? NULL;
    return [
      'public_summary' => self::text($line['public_summary'] ?? NULL),
      'seconds' => is_int($seconds) && $seconds > 0 ? $seconds : NULL,
      'date' => self::text($line['date'] ?? NULL),
    ];
  }

  /**
   * Non-empty string, or NULL.
   *
   * @param mixed $value
   *   Caller-supplied text.
   */
  private static function text(mixed $value): ?string {
    return is_string($value) && trim($value) !== '' ? trim($value) : NULL;
  }

  /**
   * Projects an already authorized immutable statement into the client feed.
   */
  public static function statement(int $id, int $created, array $body): array {
    if (empty($body['groups']) || !is_array($body['groups']) || !array_is_list($body['groups']) || count($body['groups']) > 100
      || !is_int($body['used_seconds'] ?? NULL) || $body['used_seconds'] < 0
      || (isset($body['remaining_seconds']) && !is_int($body['remaining_seconds']))) {
      throw new \UnexpectedValueException('Invalid statement snapshot.');
    }
    $groups = [];
    $lineCount = 0;
    foreach ($body['groups'] as $groupIndex => $group) {
      if (!is_array($group) || !is_int($group['engagement'] ?? NULL)
        || !is_string($group['title'] ?? NULL) || empty($group['lines']) || !is_array($group['lines']) || !array_is_list($group['lines'])) {
        throw new \UnexpectedValueException('Invalid statement group.');
      }
      foreach ($group['lines'] as $line) {
        if (++$lineCount > 100 || !is_array($line) || !is_string($line['public_summary'] ?? NULL)
          || !is_string($line['date'] ?? NULL) || !is_int($line['seconds'] ?? NULL) || $line['seconds'] < 0) {
          throw new \UnexpectedValueException('Invalid statement line.');
        }
      }
      $publicGroup = [
        'title' => $group['title'],
        'lines' => array_map(static function (array $line): array {
          $projected = self::line($line);
          if ($line['seconds'] === 0) {
            $projected['seconds'] = 0;
          }
          if ($projected['public_summary'] === NULL
            || $projected['date'] === NULL
            || $projected['seconds'] === NULL) {
            throw new \UnexpectedValueException('Invalid statement line.');
          }
          return $projected;
        }, $group['lines']),
      ];
      if (($body['presentation']['version'] ?? NULL) === 2) {
        $prose = $body['presentation']['prose'][$groupIndex] ?? NULL;
        if (!is_array($prose) || !is_array($prose['lines'] ?? NULL)
          || count($prose['lines']) !== count($group['lines'])) {
          throw new \UnexpectedValueException('Invalid statement presentation.');
        }
        $publicGroup['title_presentation'] = self::clientStatementProse($prose['title'] ?? NULL);
        foreach ($group['lines'] as $lineIndex => $line) {
          $publicGroup['lines'][$lineIndex]['public_summary_presentation'] = self::clientStatementProse($prose['lines'][$lineIndex]['public_summary'] ?? NULL);
        }
      }
      $groups[] = $publicGroup;
    }
    return [
      'id' => (string) $id,
      'frozen_at' => gmdate(\DateTimeInterface::ATOM, $created),
      'groups' => $groups,
      'used_seconds' => $body['used_seconds'],
      'remaining_seconds' => $body['remaining_seconds'] ?? NULL,
    ];
  }

  /**
   * Allowlist frozen public prose; never expose provenance or retranslate it.
   */
  private static function clientStatementProse(mixed $prose): array {
    if (!is_array($prose) || !is_string($prose['text'] ?? NULL)
      || !is_string($prose['langcode'] ?? NULL)
      || !preg_match('/^[a-z]{2,8}(?:-[a-z0-9]{1,8})*$/iD', $prose['langcode'])) {
      throw new \UnexpectedValueException('Invalid statement prose.');
    }
    return ['text' => $prose['text'], 'langcode' => $prose['langcode']];
  }

}
