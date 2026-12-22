<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\ContactMigration;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Update\UpdateHookRegistry;

/**
 * Clears the stale Telephone Validation module entry after Telephone 2.x.
 *
 * Telephone 2.x includes Telephone Validation and replaces its Composer
 * package, so a Composer update removes the old module's code while
 * core.extension still lists it. Drupal cannot uninstall a module without its
 * code. The entry is removed only when the code is gone and the Telephone 2.x
 * module is installed to take over. Settings are left in place for Telephone's
 * own post-updates, which migrate them.
 */
final class TelephoneValidationRetirement {

  /**
   * The module that Telephone 2.x replaces.
   */
  public const MODULE = 'telephone_validation';

  /**
   * A class that exists only in Telephone 2.x.
   */
  private const REPLACEMENT = 'Drupal\telephone\Service\TelephoneValidatorInterface';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleExtensionList $modules,
    private readonly UpdateHookRegistry $updates,
  ) {}

  /**
   * Removes the stale entry when it is safe to do so.
   *
   * @return bool
   *   TRUE when the entry was removed.
   */
  public function retire(): bool {
    $extension = $this->configFactory->getEditable('core.extension');
    $installed = $extension->get('module') ?? [];
    if (!array_key_exists(self::MODULE, $installed)
      || $this->modules->exists(self::MODULE)
      || !array_key_exists('telephone', $installed)
      || !interface_exists(self::REPLACEMENT)) {
      return FALSE;
    }
    $extension->clear('module.' . self::MODULE)->save();
    $this->updates->deleteInstalledVersion(self::MODULE);
    return TRUE;
  }

}
