<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Tenant\TenantContextInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\PluralTranslatableMarkup;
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
    private readonly TenantContextInterface $tenants,
    private readonly PhoneReview $review,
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
    if ($missing !== [TelephoneValidationRetirement::MODULE] || !$this->retirement->pending()) {
      return;
    }
    $blocker = $this->retirement->blocker();
    if ($blocker !== NULL) {
      // Core's error stands; say what keeps the retired module's entry.
      $requirements['invalid_module']['description'] = new TranslatableMarkup('Telephone 2 replaced Telephone Validation, but Agency Commercial Contacts cannot remove the stale entry yet. @blocker', [
        '@blocker' => $blocker,
      ]);
      return;
    }
    $requirements['invalid_module']['severity'] = RequirementSeverity::Warning;
    $requirements['invalid_module']['description'] = new TranslatableMarkup('Telephone 2 replaced Telephone Validation, so its code is gone. Agency Commercial Contacts removes the stale entry when these updates run. You can continue. From the command line, run: @command', [
      '@command' => 'drush updatedb -y',
    ]);
  }

  /**
   * Reports contact phones without a normalized number, as counts only.
   *
   * Anyone who can see the status report sees the counts for the
   * installation tenant. Values and contact identifiers appear only on the
   * review report, which needs the review permission and tenant grant. When
   * no tenant resolves, the row says why.
   */
  public function runtime(): array {
    if (!$this->database->schema()->fieldExists('agency_commercial_contact', 'phone__e164')) {
      return [];
    }
    $title = new TranslatableMarkup('Agency contact phones');
    $tenant = $this->tenants->tenant();
    if ($tenant === NULL) {
      return ['agency_commercial_contacts_phones' => $this->unresolved($title)];
    }
    $counts = $this->review->counts($tenant);
    $unreadable = $counts[PhoneReview::UNREADABLE];
    $derivable = $counts[PhoneReview::DERIVABLE];
    $requirement = [
      'title' => $title,
      'value' => $this->formatPlural($unreadable, '1 phone number needs review', '@count phone numbers need review'),
      'severity' => $unreadable === 0 ? RequirementSeverity::OK : RequirementSeverity::Warning,
    ];
    $description = [];
    if ($unreadable > 0) {
      $description[] = $this->moduleHandler->moduleExists('agency_contact_phone_review')
        ? new TranslatableMarkup('These stored numbers could not be read, so they have no normalized form. They were kept as received. <a href=":url">Review contact phones</a>.', [
          ':url' => Url::fromRoute('agency_contact_phone_review.report')->toString(),
        ])
        : new TranslatableMarkup('These stored numbers could not be read, so they have no normalized form. They were kept as received. Enable Agency Contact Phone Review to list them.');
    }
    if ($derivable > 0) {
      $description[] = $this->formatPlural($derivable, '1 more stored number can be read but has no normalized form yet. Cron fills it in, or run: @command', '@count more stored numbers can be read but have no normalized form yet. Cron fills them in, or run: @command', [
        '@command' => 'drush agency:contact-phones:derive',
      ]);
    }
    if ($description !== []) {
      $requirement['description'] = ['#markup' => implode(' ', array_map('strval', $description))];
    }
    return ['agency_commercial_contacts_phones' => $requirement];
  }

  /**
   * Explains why the phone counts are not shown.
   */
  private function unresolved(TranslatableMarkup $title): array {
    $settings = Url::fromRoute('agency.installation_tenant')->toString();
    return match ($this->tenants->resolution()) {
      TenantContextInterface::NO_TENANT => [
        'title' => $title,
        'value' => new TranslatableMarkup('No contacts yet'),
        'severity' => RequirementSeverity::OK,
        'description' => new TranslatableMarkup('No Agency contacts name a tenant yet, so there are no phones to review.'),
      ],
      TenantContextInterface::AMBIGUOUS => [
        'title' => $title,
        'value' => new TranslatableMarkup('Installation tenant not set'),
        'severity' => RequirementSeverity::Warning,
        'description' => new TranslatableMarkup('Agency contacts belong to more than one tenant, so phone review cannot choose one. <a href=":url">Set the installation tenant</a>.', [':url' => $settings]),
      ],
      default => [
        'title' => $title,
        'value' => new TranslatableMarkup('Tenant not resolved'),
        'severity' => RequirementSeverity::Warning,
        'description' => new TranslatableMarkup('The tenant service returned no tenant, so phone review is unavailable. <a href=":url">Set the installation tenant</a>, or check the service that replaces it.', [':url' => $settings]),
      ],
    };
  }

  /**
   * Formats a plural count.
   */
  private function formatPlural(int $count, string $singular, string $plural, array $args = []): PluralTranslatableMarkup {
    return new PluralTranslatableMarkup($count, $singular, $plural, $args);
  }

  /**
   * Warns when exported configuration still lists the retired module.
   *
   * The retirement removes Telephone Validation from the active
   * configuration only. A site that deploys exported configuration still has
   * it in core.extension.yml, so the next configuration import, including
   * the one in drush deploy, fails because the module's code is gone.
   *
   * @param \Drupal\Core\Config\StorageInterface|null $sync
   *   The configuration sync storage, or NULL when the site has none.
   */
  public function configSync(?StorageInterface $sync): array {
    $module = TelephoneValidationRetirement::MODULE;
    if ($sync === NULL || $this->modules->exists($module)) {
      return [];
    }
    $exported = $sync->read('core.extension');
    if (!is_array($exported) || !array_key_exists($module, $exported['module'] ?? [])) {
      return [];
    }
    $active = array_key_exists($module, $this->configFactory->get('core.extension')->get('module') ?? []);
    $steps = $active
      ? 'Run the database updates first (drush updatedb -y), then export the configuration (drush config:export -y) and commit the changes.'
      : 'Export the configuration (drush config:export -y) and commit the changes.';
    return [
      'agency_commercial_contacts_config_sync' => [
        'title' => new TranslatableMarkup('Agency contact phones: exported configuration'),
        'value' => new TranslatableMarkup('Exported configuration lists Telephone Validation'),
        'severity' => RequirementSeverity::Warning,
        'description' => new TranslatableMarkup('Telephone 2 replaced Telephone Validation, but core.extension.yml in the configuration sync directory still lists telephone_validation. Configuration import, including the one in drush deploy, will fail until it is removed. @steps The export removes telephone_validation from core.extension.yml, deletes telephone_validation.settings.yml and moves field validation settings to Telephone. Deploy that commit to every environment.', [
          '@steps' => $steps,
        ]),
      ],
    ];
  }

}
