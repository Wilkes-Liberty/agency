<?php

declare(strict_types=1);

namespace Drupal\agency_host\Identity;

/**
 * Permits a well-formed email that no host contact record restricts.
 *
 * Without a lookup, every well-formed email is permitted. With a lookup, an
 * unknown email is permitted; a known one needs exactly one unrestricted,
 * personal record with explicit permission to contact.
 */
final class EmailContactPolicy implements ContactPolicyInterface {

  public function __construct(private readonly ?ContactLookupInterface $contacts = NULL) {}

  /**
   * {@inheritdoc}
   */
  public function mayContact(array $contact): bool {
    $email = $contact['value'] ?? NULL;
    if (($contact['kind'] ?? NULL) !== 'email' || !is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return FALSE;
    }
    $match = $this->contacts?->lookup($email);
    if ($match === NULL) {
      return TRUE;
    }
    return ($match['contact_id'] ?? NULL) !== NULL
      && empty($match['merge_hint'])
      && !($match['do_not_contact'] ?? TRUE)
      && !($match['role'] ?? TRUE)
      && ($match['contact_allowed'] ?? FALSE) === TRUE;
  }

}
