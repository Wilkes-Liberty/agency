<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Reads legal holds from agency_data_subject.settings:legal_holds.
 *
 * A malformed entry makes every answer fail, so a typo never lifts a hold.
 */
final class ConfiguredLegalHolds implements LegalHoldInterface {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function holds(string $tenant, array $contacts): array {
    $entries = $this->configFactory->get('agency_data_subject.settings')->get('legal_holds');
    if ($entries === NULL) {
      $entries = [];
    }
    if (!is_array($entries)) {
      throw new \UnexpectedValueException('legal_holds_invalid');
    }
    $now = $this->time->getCurrentTime();
    $held = [];
    foreach ($entries as $entry) {
      if (!is_array($entry)
        || !is_string($entry['tenant_uuid'] ?? NULL) || !Uuid::isValid($entry['tenant_uuid'])
        || !is_string($entry['contact_uuid'] ?? '')
        || (($entry['contact_uuid'] ?? '') !== '' && !Uuid::isValid($entry['contact_uuid']))
        || !is_string($entry['reference'] ?? NULL) || !DataSubjectRequest::isReference($entry['reference'])
        || !is_int($entry['expires'] ?? 0) || ($entry['expires'] ?? 0) < 0) {
        throw new \UnexpectedValueException('legal_holds_invalid');
      }
      $expires = $entry['expires'] ?? 0;
      if ($entry['tenant_uuid'] !== $tenant || ($expires !== 0 && $expires <= $now)) {
        continue;
      }
      $target = $entry['contact_uuid'] ?? '';
      foreach ($contacts as $contact) {
        if ($target === '' || $target === $contact) {
          $held[$contact][] = $entry['reference'];
        }
      }
    }
    ksort($held, SORT_STRING);
    return $held;
  }

}
