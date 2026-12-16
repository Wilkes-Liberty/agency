<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\PersonnelGrant;

use Drupal\agency_workforce\Exception\PersonnelGrantRefusal;

/**
 * Pins the original provider and ordered encoding of workforce grant evidence.
 *
 * Supply the registered provider from trusted host configuration for File Gate
 * 1.x receipts. Never choose a format from the evidence under verification.
 */
final readonly class GrantReceiptFormat {

  /**
   * The registered provider that owns the evidence.
   *
   * @var string
   */
  public string $provider;

  /**
   * Seconds for which a kill must remain effective beyond grant expiry.
   *
   * @var int
   */
  public int $killMargin;

  /**
   * Latest expiry supported by the provider after reserving its kill margin.
   *
   * @var int
   */
  public int $maxGrantExpiry;

  /**
   * Defaults to native Agency evidence.
   */
  public function __construct(?string $fileGateProvider = NULL) {
    if ($fileGateProvider !== NULL && ($fileGateProvider === GrantControl::PROVIDER
      || !preg_match('/^[a-z][a-z0-9_.]{0,127}$/D', $fileGateProvider))) {
      throw new PersonnelGrantRefusal('configuration');
    }
    $this->provider = $fileGateProvider ?? GrantControl::PROVIDER;
    $this->killMargin = $fileGateProvider === NULL ? GrantControl::KILL_MARGIN : 3600;
    $this->maxGrantExpiry = ($fileGateProvider === NULL ? GrantControl::MAX_EXPIRES_AT : 2147483647) - $this->killMargin;
  }

  /**
   * Produces the provider's exact key order, including optional method shape.
   */
  public function coordinates(GrantCoordinates $grant): array {
    if ($this->provider === GrantControl::PROVIDER) {
      return $grant->coordinates();
    }
    $coordinates = [
      'jti' => $grant->jti,
      'f' => $grant->fileUuid,
      'field' => $grant->field,
      'exp' => $grant->expiresAt,
      'k' => $grant->grantClass,
      'max' => $grant->maxUses,
    ];
    if ($grant->gateMethod !== NULL) {
      $coordinates['method'] = $grant->gateMethod;
    }
    return $coordinates;
  }

}
