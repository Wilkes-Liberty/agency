<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\PersonnelGrant;

use Drupal\agency_workforce\Exception\PersonnelGrantRefusal;
use Drupal\Component\Uuid\Uuid;

/**
 * Reviewed coordinates for Agency-owned workforce grant ledger custody.
 *
 * File Gate remains the mint/redeem/revoke authority. These constants qualify
 * ledger rows without transferring host grant writers or enabling
 * client-access.
 *
 * @internal
 */
final class GrantControl {

  public const DOMAIN = 'workforce';

  public const PROVIDER = 'agency_workforce.staff_grants';

  public const FIELD = 'paragraph.field_evidence_file';

  public const GRANT_CLASS = 'staff';

  public const METHOD = 'assurance';

  public const MAX_GRANTS = 1024;

  public const MAX_DECISION_BYTES = 524288;

  /**
   * Portable File Gate kill-margin seconds used only for evidence parity
   * checks.
   */
  public const KILL_MARGIN = 86400;

  /**
   * Portable expiry ceiling; native File Gate store limits remain
   * authoritative.
   */
  public const MAX_EXPIRES_AT = 4102444800;

  /**
   * Refuses unsupported coordinates before they touch the Agency ledger.
   */
  public static function assertGrant(GrantCoordinates $grant): void {
    if (!preg_match('/^[a-f0-9]{24}$/D', $grant->jti)
      || !Uuid::isValid($grant->fileUuid)
      || $grant->field !== self::FIELD
      || $grant->grantClass !== self::GRANT_CLASS
      || $grant->maxUses !== 1
      || $grant->expiresAt < 1
      || $grant->expiresAt > self::MAX_EXPIRES_AT - self::KILL_MARGIN
      || !in_array($grant->gateMethod, [NULL, self::METHOD], TRUE)) {
      throw new PersonnelGrantRefusal('invalid_grant');
    }
  }

  /**
   * Creates a deterministic digest of ordered, non-secret data.
   */
  public static function digest(array $values): string {
    return hash('sha256', self::encode($values));
  }

  /**
   * Encodes ordered grant control data within its private storage limit.
   */
  public static function encode(array $values): string {
    $encoded = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    if (strlen($encoded) > self::MAX_DECISION_BYTES) {
      throw new PersonnelGrantRefusal('evidence');
    }
    return $encoded;
  }

}
