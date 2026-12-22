<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;

/**
 * Default resolver: the site has not said where it edits contacts.
 */
final class NoContactEditLinks implements ContactEditLinkResolverInterface {

  /**
   * {@inheritdoc}
   */
  public function editUrl(string $contactUuid, string $tenantUuid, AccountInterface $account): ?Url {
    return NULL;
  }

}
