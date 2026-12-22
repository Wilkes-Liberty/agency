<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts\Install\Requirements;

use Drupal\Core\Database\Database;
use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Checks the database driver before installation and on the status report.
 */
final class AgencyCommercialContactsRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    // An installation profile can be checked before database selection.
    $driver = Database::getConnectionInfo()['default']['driver'] ?? NULL;
    if ($driver === NULL || in_array($driver, ['mysql', 'pgsql'], TRUE)) {
      return [];
    }
    return [
      'agency_commercial_contacts_database' => [
        'title' => new TranslatableMarkup('Agency Commercial Contacts database'),
        'severity' => RequirementSeverity::Error,
        'description' => new TranslatableMarkup('Agency Commercial Contacts requires MySQL or MariaDB using the mysql driver, or PostgreSQL using the pgsql driver. Contact source claims need row locks with NOWAIT to detect competing writes immediately.'),
      ],
    ];
  }

}
