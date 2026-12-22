<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;

/**
 * Finds where a site edits one commercial contact.
 *
 * Agency contacts are private records with no edit form of their own. A host
 * that edits contacts in its own screen or API replaces the
 * `agency_commercial_contacts.contact_edit_link` service, so review reports
 * can link to that screen. The default returns no link.
 */
interface ContactEditLinkResolverInterface {

  /**
   * Returns the edit URL for a contact, or NULL when there is none.
   *
   * Implementations must return NULL when the account may not edit the
   * contact. A link is a convenience; the edit screen still checks access.
   */
  public function editUrl(string $contactUuid, string $tenantUuid, AccountInterface $account): ?Url;

}
