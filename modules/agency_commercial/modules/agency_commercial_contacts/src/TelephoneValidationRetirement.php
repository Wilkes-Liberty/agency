<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Extension\Dependency;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Update\UpdateHookRegistry;
use Drupal\Core\Utility\UpdateException;

/**
 * Removes the stale Telephone Validation entry after the move to Telephone 2.
 *
 * Telephone 2 includes Telephone Validation and replaces its Composer
 * package. After the Composer update the module's code is gone while
 * core.extension still lists it, and Drupal cannot uninstall a module without
 * its code. Neither Telephone 2 nor core removes the entry.
 *
 * The entry is removed only when every guard holds: the code is absent,
 * Telephone 2 is installed, no installed module or configuration still
 * depends on the old module, and Telephone's settings migration has run. That
 * migration runs first if it is still pending. Otherwise nothing changes and
 * the reason is returned.
 */
final class TelephoneValidationRetirement {

  /**
   * The module that Telephone 2 replaces.
   */
  public const MODULE = 'telephone_validation';

  /**
   * A class that exists only in Telephone 2.
   */
  public const REPLACEMENT = 'Drupal\telephone\Service\TelephoneValidatorInterface';

  /**
   * The Agency post-update that removes the entry.
   */
  public const POST_UPDATE = 'agency_commercial_contacts_post_update_retire_telephone_validation';

  /**
   * Telephone's post-updates that migrate the old module's settings.
   */
  public const MIGRATIONS = [
    'telephone_post_update_migrate_telephone_validation_config',
    'telephone_post_update_migrate_telephone_validation_settings',
  ];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ModuleExtensionList $modules,
    private readonly UpdateHookRegistry $updates,
    private readonly KeyValueFactoryInterface $keyValue,
    private ?ConfigManagerInterface $configManager = NULL,
  ) {
    // Callers written before the configuration check was added still work.
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
    $this->configManager ??= \Drupal::service('config.manager');
  }

  /**
   * A completed or unavailable post-update cannot repair a missing module.
   */
  public function pending(): bool {
    $owner = 'agency_commercial_contacts';
    $installed = $this->configFactory->get('core.extension')->get('module') ?? [];
    $done = $this->keyValue->get('post_update')->get('existing_updates', []);
    return array_key_exists($owner, $installed) && $this->modules->exists($owner)
      && !in_array(self::POST_UPDATE, $done, TRUE)
      && is_file($this->modules->getPath($owner) . '/' . $owner . '.post_update.php');
  }

  /**
   * Explains why the entry must stay, or returns NULL when it can go.
   */
  public function blocker(): ?string {
    $installed = $this->configFactory->get('core.extension')->get('module') ?? [];
    if (!array_key_exists(self::MODULE, $installed)) {
      return 'Telephone Validation is not installed.';
    }
    if ($this->modules->exists(self::MODULE)) {
      return 'Telephone Validation code is still present; uninstall it normally.';
    }
    if (!array_key_exists('telephone', $installed) || !interface_exists(self::REPLACEMENT)) {
      return 'Telephone 2 is not installed, so nothing replaces Telephone Validation.';
    }
    $dependents = [];
    foreach (array_keys($installed) as $module) {
      if ($module === self::MODULE || !$this->modules->exists($module)) {
        continue;
      }
      foreach ($this->modules->get($module)->info['dependencies'] ?? [] as $dependency) {
        if (Dependency::createFromString($dependency)->getName() === self::MODULE) {
          $dependents[] = $module;
        }
      }
    }
    if ($dependents !== []) {
      sort($dependents);
      return sprintf('Installed modules still require Telephone Validation: %s.', implode(', ', $dependents));
    }
    $configs = $this->configDependents(TRUE);
    if ($configs !== []) {
      return sprintf('Configuration still depends on Telephone Validation: %s. Remove that dependency, then run the updates again.', implode(', ', $configs));
    }
    return NULL;
  }

  /**
   * Lists configuration entities that depend on the old module directly.
   *
   * Configuration that depends on it only through another entity is resolved
   * with that entity.
   *
   * @param bool $beforeMigration
   *   TRUE to leave out telephone fields whose validation settings Telephone's
   *   migration moves; they stop depending on the module once it runs.
   *
   * @return string[]
   *   Sorted configuration names.
   */
  private function configDependents(bool $beforeMigration): array {
    $names = [];
    foreach ($this->configManager->findConfigEntityDependencies('module', [self::MODULE]) as $name => $dependency) {
      if (!in_array(self::MODULE, $dependency->getDependencies('module'), TRUE)) {
        continue;
      }
      if ($beforeMigration && str_starts_with($name, 'field.field.')) {
        $field = $this->configFactory->get($name);
        if ($field->get('field_type') === 'telephone' && $field->get('third_party_settings.' . self::MODULE) !== NULL) {
          continue;
        }
      }
      $names[] = $name;
    }
    sort($names);
    return $names;
  }

  /**
   * Removes the entry when every guard holds.
   *
   * @return string
   *   What was done, or why nothing changed.
   */
  public function retire(): string {
    $blocker = $this->blocker();
    if ($blocker !== NULL) {
      $message = 'Telephone Validation entry kept. ' . $blocker;
      // A stale entry whose code is gone leaves the site broken. Fail so the
      // post-update stays pending and runs again once the blocker is fixed.
      if ($this->stale()) {
        throw new UpdateException($message);
      }
      return $message;
    }
    // Preserve the original settings across an interrupted migration. Once
    // Telephone clears its source, a retry cannot reconstruct that baseline.
    $store = $this->keyValue->get('agency_commercial_contacts');
    $key = 'telephone_validation_migration';
    $store->setIfNotExists($key, $this->legacySettings());
    $expected = $store->get($key);
    if (!is_array($expected)) {
      throw new \RuntimeException('Telephone validation settings could not be retained.');
    }
    $this->migrateSettings();
    $this->verifySettings($expected);
    $remaining = $this->configDependents(FALSE);
    if ($remaining !== []) {
      throw new UpdateException(sprintf('Telephone Validation entry kept. Configuration still depends on Telephone Validation after the settings migration: %s.', implode(', ', $remaining)));
    }
    $this->configFactory->getEditable('core.extension')->clear('module.' . self::MODULE)->save();
    $this->updates->deleteInstalledVersion(self::MODULE);
    $store->delete($key);
    return 'Removed the stale Telephone Validation module entry. Telephone 2 now provides phone validation.';
  }

  /**
   * Captures the persisted validation policy before Telephone moves it.
   */
  private function legacySettings(): array {
    $expected = [];
    $global = $this->configFactory->getEditable('telephone_validation.settings');
    if (!$global->isNew()) {
      $expected['telephone.settings'] = [
        'format' => $global->get('format'),
        'country' => $global->get('country') ?: [],
      ];
    }
    foreach ($this->configFactory->listAll('field.field.') as $name) {
      $field = $this->configFactory->getEditable($name);
      $settings = $field->get('third_party_settings.' . self::MODULE);
      if ($settings === NULL) {
        if (in_array(self::MODULE, $field->get('dependencies.module') ?? [], TRUE)) {
          throw new \RuntimeException('A field still depends on Telephone Validation without settings.');
        }
        continue;
      }
      if ($field->get('field_type') !== 'telephone' || !is_array($settings)
        || array_diff_key($settings, ['format' => TRUE, 'country' => TRUE])) {
        throw new \RuntimeException('Unrecognized Telephone Validation field settings.');
      }
      $expected[$name] = $settings;
    }
    return $expected;
  }

  /**
   * Verifies migrated values and dependencies before removing the module.
   */
  private function verifySettings(array $expected): void {
    if ($this->legacySettings() !== []) {
      throw new \RuntimeException('Telephone Validation settings remain after migration.');
    }
    foreach ($expected as $name => $settings) {
      $config = $this->configFactory->getEditable($name);
      if ($config->isNew() || in_array(self::MODULE, $config->get('dependencies.module') ?? [], TRUE)) {
        throw new \RuntimeException('Telephone settings migration did not finish.');
      }
      $prefix = $name === 'telephone.settings' ? '' : 'settings.';
      foreach ($settings as $key => $value) {
        if ($config->get($prefix . $key) !== $value) {
          throw new \RuntimeException('Telephone settings migration changed the validation policy.');
        }
      }
    }
  }

  /**
   * Reports whether core.extension lists the module while its code is gone.
   */
  public function stale(): bool {
    $installed = $this->configFactory->get('core.extension')->get('module') ?? [];
    return array_key_exists(self::MODULE, $installed) && !$this->modules->exists(self::MODULE);
  }

  /**
   * Runs Telephone's settings migration first when it is still pending.
   *
   * Both functions are idempotent, so the update system running them again
   * later changes nothing.
   */
  private function migrateSettings(): void {
    $done = $this->keyValue->get('post_update')->get('existing_updates', []);
    $pending = array_diff(self::MIGRATIONS, $done);
    if ($pending === []) {
      return;
    }
    $file = $this->modules->getPath('telephone') . '/telephone.post_update.php';
    if (is_file($file)) {
      require_once $file;
    }
    foreach ($pending as $function) {
      if (!function_exists($function)) {
        throw new \RuntimeException(sprintf('Telephone settings migration %s is unavailable.', $function));
      }
      $sandbox = [];
      do {
        $function($sandbox);
      } while (isset($sandbox['#finished']) && $sandbox['#finished'] < 1);
    }
  }

}
