<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\PersonnelGrant;

use Drupal\agency_workforce\Exception\PersonnelGrantRefusal;

/**
 * Encodes and checks private baseline and rollback decisions.
 *
 * @internal
 */
final class GrantEvidence {

  /**
   * Encodes stable evidence of ordered grant coordinates and decisions.
   */
  public static function encode(string $kind, int $generation, int $cutoff, array $decisions, GrantReceiptFormat $format = new GrantReceiptFormat()): string {
    return GrantControl::encode([
      $kind, GrantControl::DOMAIN, $generation, $format->provider, $cutoff, $decisions,
    ]);
  }

  /**
   * Verifies canonical stored evidence and derives decision counts.
   *
   * @return array{counts: array<string, int>, observations: array<string, \Drupal\agency_workforce\PersonnelGrant\GrantObservation>}
   *   The decision totals and immutable observations in canonical order.
   */
  public static function verify(string $payload, string $kind, int $generation, GrantReceiptFormat $format = new GrantReceiptFormat()): array {
    if ($payload === '' || strlen($payload) > GrantControl::MAX_DECISION_BYTES) {
      throw new PersonnelGrantRefusal('evidence');
    }
    $data = json_decode($payload, TRUE, 16, JSON_THROW_ON_ERROR);
    $header = [$kind, GrantControl::DOMAIN, $generation, $format->provider];
    if (!is_array($data) || !array_is_list($data) || count($data) !== 6
      || array_slice($data, 0, 4) !== $header
      || !is_int($data[4]) || $data[4] < 1
      || !is_array($data[5]) || !array_is_list($data[5]) || count($data[5]) > GrantControl::MAX_GRANTS
      || self::encode($kind, $generation, $data[4], $data[5], $format) !== $payload) {
      throw new PersonnelGrantRefusal('evidence');
    }
    $counts = $kind === 'baseline'
      ? ['baseline' => 0]
      : ['preserved' => 0, 'revoked' => 0, 'already_closed' => 0];
    $previous = '';
    $observations = [];
    foreach ($data[5] as $row) {
      $observation = self::verifyDecision($row, $kind, $generation, $data[4], $format);
      $jti = $observation->record->grant->jti;
      if (strcmp($previous, $jti) >= 0 || !array_key_exists($observation->decision, $counts)) {
        throw new PersonnelGrantRefusal('evidence');
      }
      $previous = $jti;
      $counts[$observation->decision]++;
      $observations[$jti] = $observation;
    }
    return ['counts' => $counts, 'observations' => $observations];
  }

  /**
   * Checks the original coordinates, origin, counters and decision.
   */
  private static function verifyDecision(array $row, string $kind, int $generation, int $cutoff, GrantReceiptFormat $format): GrantObservation {
    if (!array_is_list($row) || count($row) !== 6 || !is_array($row[0])) {
      throw new PersonnelGrantRefusal('evidence');
    }
    [$coords, $issued, $origin, $decision, $uses, $kill] = $row;
    $grant = self::grant($coords, $format);
    $closed = $uses === $grant->maxUses || $kill !== NULL;
    if ($grant->expiresAt <= $cutoff
      || !is_int($issued) || $issued < 1 || $issued > $generation
      || !in_array($origin, ['baseline', 'legacy', 'agency'], TRUE)
      || ($origin === 'baseline') !== ($grant->gateMethod === NULL)
      || ($origin !== 'agency' && $issued === $generation)
      || ($kill === NULL && (!is_int($uses) || $uses < 0 || $uses > $grant->maxUses))
      || ($kill !== NULL && ($uses !== PHP_INT_MAX || !is_int($kill) || $kill < $grant->expiresAt + $format->killMargin))) {
      throw new PersonnelGrantRefusal('evidence');
    }

    $expected = match (TRUE) {
      $kind === 'baseline' && $issued < $generation && ($origin !== 'agency' || $closed) => 'baseline',
      $kind === 'rollback' && $origin !== 'agency' => 'preserved',
      $kind === 'rollback' && $closed => 'already_closed',
      $kind === 'rollback' && $issued === $generation => 'revoked',
      default => NULL,
    };
    if ($expected === NULL || $decision !== $expected) {
      throw new PersonnelGrantRefusal('evidence');
    }
    return new GrantObservation(new RecordedGrant($grant, $issued, $origin), $uses, $kill, $expected);
  }

  /**
   * Accepts only exact ordered coordinates with no additional claims.
   */
  private static function grant(array $coords, GrantReceiptFormat $format): GrantCoordinates {
    $grant = new GrantCoordinates(
      $coords['jti'] ?? '',
      $coords['f'] ?? '',
      $coords['field'] ?? '',
      $coords['k'] ?? '',
      $coords['exp'] ?? 0,
      $coords['max'] ?? 0,
      $coords['method'] ?? NULL,
    );
    GrantControl::assertGrant($grant, $format);
    if ($format->coordinates($grant) !== $coords) {
      throw new PersonnelGrantRefusal('evidence');
    }
    return $grant;
  }

}
