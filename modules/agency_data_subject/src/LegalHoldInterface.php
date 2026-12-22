<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject;

/**
 * Reports legal holds and retention rules that block erasure.
 *
 * Replace or decorate the agency_data_subject.legal_holds service to consult
 * a records-management system. An implementation that cannot answer must
 * throw: erasure then refuses for every record.
 */
interface LegalHoldInterface {

  /**
   * Returns the holds that apply to the given contacts.
   *
   * @param string $tenant
   *   Tenant UUID.
   * @param list<string> $contacts
   *   Contact UUIDs located for one request.
   *
   * @return array<string, list<string>>
   *   Hold references keyed by held contact UUID. Contacts without a hold are
   *   omitted. References are opaque and never contain personal data.
   *
   * @throws \Throwable
   *   When holds cannot be determined.
   */
  public function holds(string $tenant, array $contacts): array;

}
