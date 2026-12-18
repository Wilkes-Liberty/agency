<?php

declare(strict_types=1);

namespace Drupal\agency_host\Identity;

/**
 * Reads contact restrictions from a host directory or CRM.
 *
 * Hosts implement this port as the agency_host.contact_lookup service. A
 * lookup is read-only: it never creates a contact or records consent.
 */
interface ContactLookupInterface {

  /**
   * Returns restriction facts for an email, or NULL when no record matches.
   *
   * @param string $email
   *   A well-formed email address.
   *
   * @return array<string, mixed>|null
   *   NULL when the email is unknown. Otherwise the keys contact_id,
   *   do_not_contact, role, merge_hint and contact_allowed. A missing key is
   *   treated as a restriction.
   */
  public function lookup(string $email): ?array;

}
