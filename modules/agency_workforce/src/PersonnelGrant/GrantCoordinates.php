<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\PersonnelGrant;

/**
 * Exact native grant coordinates retained without File Gate class coupling.
 *
 * @internal
 */
final readonly class GrantCoordinates {

  public function __construct(
    public string $jti,
    public string $fileUuid,
    public string $field,
    public string $grantClass,
    public int $expiresAt,
    public int $maxUses,
    public ?string $gateMethod,
  ) {}

  /**
   * Ordered coordinate map matching the host File Gate evidence contract.
   *
   * @return array{jti: string, f: string, field: string, k: string, exp: int, max: int, method: ?string}
   *   Canonical coordinate payload.
   */
  public function coordinates(): array {
    return [
      'jti' => $this->jti,
      'f' => $this->fileUuid,
      'field' => $this->field,
      'k' => $this->grantClass,
      'exp' => $this->expiresAt,
      'max' => $this->maxUses,
      'method' => $this->gateMethod,
    ];
  }

}
