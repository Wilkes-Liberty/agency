<?php

declare(strict_types=1);

namespace Drupal\agency_migrate\Install\Requirements;

use Drupal\Core\Database\Database;
use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Checks the database driver before installation and on the status report.
 */
final class AgencyMigrateRequirements implements InstallRequirementsInterface {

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
      'agency_migrate_database' => [
        'title' => new TranslatableMarkup('Agency Migrate database'),
        'severity' => RequirementSeverity::Error,
        'description' => new TranslatableMarkup('Agency Migrate requires MySQL or MariaDB using the mysql driver, or PostgreSQL using the pgsql driver. Migration authority changes must lock the current domain row.'),
      ],
    ];
  }

}
