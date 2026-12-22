<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\system\Install\Requirements\SystemRequirements;

/**
 * Status and update requirements for contact phones.
 */
final class PhoneRequirements {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleExtensionList $modules,
    private readonly Connection $database,
    private readonly TelephoneValidationRetirement $retirement,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Lets updates run when the only missing module is the retired one.
   *
   * Core stops update.php when core.extension lists a module without code.
   * When that module is exactly Telephone Validation and every retirement
   * guard holds, the error becomes a warning that says what the updates do.
   * Any other missing module keeps core's error unchanged.
   */
  public function alterUpdate(array &$requirements): void {
    if (!isset($requirements['invalid_module'])) {
      return;
    }
    $missing = [];
    foreach (array_keys($this->configFactory->get('core.extension')->get('module') ?? []) as $module) {
      if (!$this->modules->exists($module) && !array_key_exists($module, SystemRequirements::DRUPAL_CORE_REMOVED_MODULE_LIST)) {
        $missing[] = $module;
      }
    }
    if ($missing !== [TelephoneValidationRetirement::MODULE]
      || !$this->retirement->pending()
      || $this->retirement->blocker() !== NULL) {
      return;
    }
    $requirements['invalid_module']['severity'] = RequirementSeverity::Warning;
    $requirements['invalid_module']['description'] = new TranslatableMarkup('Telephone 2 replaced Telephone Validation, so its code is gone. Agency Commercial Contacts removes the stale entry when these updates run. You can continue. From the command line, run: @command', [
      '@command' => 'drush updatedb -y',
    ]);
  }

  /**
   * Reports contact phones that could not be read as phone numbers.
   */
  public function runtime(): array {
    $schema = $this->database->schema();
    if (!$schema->fieldExists('agency_commercial_contact', 'phone__e164')) {
      return [];
    }
    $tenant = UnreadablePhones::tenant();
    if ($tenant === NULL) {
      return [];
    }
    $count = (int) UnreadablePhones::query($this->database, $tenant)->countQuery()->execute()->fetchField();
    $requirement = [
      'title' => new TranslatableMarkup('Agency contact phones'),
      'value' => new TranslatableMarkup('@count phone numbers need review', ['@count' => $count]),
      'severity' => $count === 0 ? RequirementSeverity::OK : RequirementSeverity::Warning,
    ];
    if ($count > 0 && $this->moduleHandler->moduleExists('agency_contact_phone_review')) {
      $requirement['description'] = new TranslatableMarkup('These stored numbers could not be read, so they have no normalized form. They were kept as received. <a href=":url">Review contact phones</a>.', [
        ':url' => Url::fromRoute('agency_contact_phone_review.report')->toString(),
      ]);
    }
    elseif ($count > 0) {
      $requirement['description'] = new TranslatableMarkup('These stored numbers could not be read, so they have no normalized form. They were kept as received. Enable Agency Contact Phone Review to list them.');
    }
    return ['agency_commercial_contacts_phones' => $requirement];
  }

}
