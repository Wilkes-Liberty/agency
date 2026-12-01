<?php

declare(strict_types=1);

namespace Drupal\agency_engagement\ClientAccess;

use Drupal\Core\Database\Connection;

/**
 * Current client-grant reads and minimized invitation status on mapped storage.
 *
 * @internal
 */
final class AccessReads {

  public const STATUS_DENY = 'DENY';
  public const STATUS_EXPIRED = 'EXPIRED';
  public const STATUS_ALREADY_BOUND = 'ALREADY_BOUND';
  public const STATUS_OPEN = 'OPEN';
  public const STATUS_UNAVAILABLE = 'UNAVAILABLE';

  /**
   * Constructs a reader without installing records or granting authority.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Installed PostgreSQL or MySQL connection.
   * @param array $tables
   *   Distinct identity, grant, request, approval and generation table names.
   * @param \Closure $readable
   *   Current host eligibility: UID, profile ID and explicit simulation mode.
   *   Must return TRUE. Identity binding and account policy stay local.
   * @param \Closure $now
   *   Current integer wall-clock time for invitation classification.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly array $tables,
    private readonly \Closure $readable,
    private readonly \Closure $now,
  ) {
    $required = ['identity', 'grant', 'request', 'approval', 'generation'];
    if (array_diff($required, array_keys($tables)) || array_diff(array_keys($tables), $required)
      || !in_array($database->driver(), ['pgsql', 'mysql'], TRUE)) {
      throw new \InvalidArgumentException('Invalid client read storage mapping.');
    }
    foreach ($tables as $table) {
      if (!is_string($table) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
        throw new \InvalidArgumentException('Invalid client read table.');
      }
    }
    if (count(array_unique($tables)) !== count($tables)) {
      throw new \InvalidArgumentException('Client read tables must be distinct.');
    }
  }

  /**
   * Classifies a subject-only invitation display without consuming a token.
   *
   * This preserves the existing display contract, not identity authentication.
   */
  public function invitationStatus(string $generation, string $subject): string {
    try {
      $generation = trim($generation);
      $subject = trim($subject);
      if ($generation === '' || $subject === '' || strlen($subject) > 255
        || !preg_match('/^[a-f0-9]{32}$/D', $generation)) {
        return self::STATUS_UNAVAILABLE;
      }
      $invite = $this->database->select($this->tables['generation'], 'g')
        ->fields('g')->condition('id', $generation)->execute()->fetchAssoc();
      if (!$invite) {
        return self::STATUS_UNAVAILABLE;
      }
      $request = $this->database->select($this->tables['request'], 'r')
        ->fields('r')->condition('id', $invite['request_id'])->execute()->fetchAssoc();
      $grant = $this->database->select($this->tables['grant'], 'g')
        ->fields('g')->condition('id', $invite['request_id'])->execute()->fetchAssoc();
      if (!$request || !$grant) {
        return self::STATUS_UNAVAILABLE;
      }
      $intended = $this->database->select($this->tables['identity'], 'i')
        ->fields('i')->condition('uid', $request['uid'])->execute()->fetchAssoc();
      $claimed = $this->database->select($this->tables['identity'], 'i')
        ->fields('i')->condition('subject', $subject)->execute()->fetchAssoc();
      $matches = is_array($intended) && hash_equals((string) $intended['subject'], $subject);
      if (!$matches) {
        if (is_array($claimed) && (int) $claimed['uid'] !== (int) $request['uid']) {
          return self::STATUS_ALREADY_BOUND;
        }
        return self::STATUS_DENY;
      }
      if ($invite['state'] === 'consumed' || $grant['state'] === 'active') {
        return self::STATUS_ALREADY_BOUND;
      }
      if ($invite['state'] === 'revoked' || $request['state'] === 'cancelled'
        || in_array($grant['state'], ['revoked', 'suspended'], TRUE)) {
        return self::STATUS_DENY;
      }
      if ($invite['state'] !== 'active' || $grant['state'] !== 'pending'
        || $request['state'] !== 'approved') {
        return self::STATUS_DENY;
      }
      $now = ($this->now)();
      if (!is_int($now)) {
        return self::STATUS_UNAVAILABLE;
      }
      if ((int) $invite['expires'] <= $now) {
        return self::STATUS_EXPIRED;
      }
      return self::STATUS_OPEN;
    }
    catch (\Throwable) {
      return self::STATUS_UNAVAILABLE;
    }
  }

  /**
   * Reads a current consumed grant with matching request approval and identity.
   *
   * Hosts must qualify simulation before passing TRUE. Policy/storage failures
   * propagate; no application or identity-provider effects are performed here.
   */
  public function protectedRead(string $issuer, string $subject, int $profileId, bool $simulation = FALSE): bool {
    $query = $this->database->select($this->tables['identity'], 'i');
    $query->join($this->tables['grant'], 'g', 'g.uid = i.uid');
    $query->join($this->tables['request'], 'r', 'r.id = g.request_id');
    $query->join($this->tables['approval'], 'a', 'a.request_id = r.id AND a.digest = r.digest AND a.revision = r.revision');
    $query->join($this->tables['generation'], 'n', 'n.request_id = r.id');
    $uid = $query->fields('g', ['uid'])->condition('i.issuer', $issuer)->condition('i.subject', $subject)
      ->condition('i.verified', 1)->condition('i.simulation', (int) $simulation)->condition('g.simulation', (int) $simulation)
      ->condition('g.profile_id', $profileId)->condition('g.state', 'active')->condition('r.state', 'approved')->condition('n.state', 'consumed')->execute()->fetchField();
    return $uid !== FALSE && (($this->readable)((int) $uid, $profileId, $simulation) === TRUE);
  }

  /**
   * Re-derives delegated read authority using the host's current issuer.
   */
  public function readableSubject(int $uid, string $subject, string $issuer): bool {
    try {
      $link = $this->database->select($this->tables['identity'], 'i')->fields('i')
        ->condition('uid', $uid)->condition('subject', $subject)->condition('simulation', 0)->execute()->fetchAssoc();
      $profile = $this->database->select($this->tables['grant'], 'g')->fields('g', ['profile_id'])
        ->condition('uid', $uid)->condition('simulation', 0)->execute()->fetchField();
      return $link && $profile !== FALSE && $issuer === $link['issuer']
        && $this->protectedRead($issuer, $subject, (int) $profile);
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

}
