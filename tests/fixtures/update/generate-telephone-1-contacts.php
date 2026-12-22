<?php

/**
 * @file
 * Builds the Telephone 1 update-path fixture for Commercial Contacts.
 *
 * Run it from the web root of a disposable Drupal codebase that has Agency,
 * Address and Telephone 2 installed with Composer, against an empty MySQL or
 * MariaDB database:
 *
 * @code
 * php modules/contrib/agency/tests/fixtures/update/generate-telephone-1-contacts.php \
 *   mysql://user:password@host/database
 * @endcode
 *
 * The script installs the minimal profile, enables Commercial Contacts, then
 * puts the site back into the state a site on Telephone 1 and Telephone
 * Validation has before it updates: a single-column contact phone, the
 * Telephone Validation entry and settings, pending Telephone 2 and Agency
 * updates, and synthetic contacts. It writes telephone-1-contacts.php.gz next
 * to this file. See README.md.
 */

declare(strict_types=1);

use Drupal\Core\Database\Database;
use Drupal\Core\DrupalKernel;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\agency_commercial\ContactMigration\ContactFieldDefinitions;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_commercial_contacts\TelephoneValidationRetirement;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') {
  return;
}

$root = getcwd();
if (!is_file($root . '/core/includes/install.core.inc')) {
  fwrite(STDERR, "Run this script from the Drupal web root.\n");
  exit(1);
}
[$script, $url, $phase] = $argv + [NULL, NULL, 'all'];
if (!is_string($url) || !str_starts_with($url, 'mysql://')) {
  fwrite(STDERR, "Usage: php generate-telephone-1-contacts.php mysql://user:password@host/database\n");
  exit(1);
}
$autoloader = require $root . '/autoload.php';

switch ($phase) {
  case 'all':
    if (file_exists($root . '/sites/default/settings.php')) {
      fwrite(STDERR, "sites/default/settings.php exists. Use a disposable codebase.\n");
      exit(1);
    }
    foreach (['install', 'prepare'] as $step) {
      passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($url) . ' ' . $step, $status);
      if ($status !== 0) {
        exit($status);
      }
    }
    $dump = shell_exec(escapeshellarg(PHP_BINARY) . ' core/scripts/db-tools.php dump-database-d8-mysql --database-url=' . escapeshellarg($url));
    if (!is_string($dump) || !str_starts_with($dump, '<?php')) {
      fwrite(STDERR, "The database dump failed.\n");
      exit(1);
    }
    $target = __DIR__ . '/telephone-1-contacts.php.gz';
    file_put_contents($target, gzencode($dump, 9));
    echo "Wrote $target\n";
    exit(0);

  case 'install':
    require_once $root . '/core/includes/install.core.inc';
    $info = Database::convertDbUrlToConnectionInfo($url, $root);
    $namespace = $info['namespace'];
    $form = array_intersect_key($info, array_flip(['database', 'username', 'password', 'host', 'port', 'prefix']));
    install_drupal($autoloader, [
      'interactive' => FALSE,
      'parameters' => ['profile' => 'minimal', 'langcode' => 'en'],
      'forms' => [
        'install_settings_form' => ['driver' => $namespace, $namespace => $form],
        'install_configure_form' => [
          'site_name' => 'Agency update fixture',
          'site_mail' => 'site@example.com',
          'account' => [
            'name' => 'admin',
            'mail' => 'admin@example.com',
            'pass' => ['pass1' => 'fixture-only', 'pass2' => 'fixture-only'],
          ],
          'enable_update_status_module' => NULL,
          'enable_update_status_emails' => NULL,
        ],
      ],
    ]);
    exit(0);

  case 'prepare':
    $request = Request::create('/', 'GET', [], [], [], [
      'SCRIPT_NAME' => '/index.php',
      'SCRIPT_FILENAME' => $root . '/index.php',
    ]);
    $kernel = DrupalKernel::createFromRequest($request, $autoloader, 'prod');
    $kernel->boot();
    $kernel->preHandle($request);
    agency_fixture_prepare();
    exit(0);
}
fwrite(STDERR, "Unknown phase $phase.\n");
exit(1);

/**
 * Rewinds a current install to a site on Telephone 1 and Telephone Validation.
 */
function agency_fixture_prepare(): void {
  // Every database driver module is installed, as in core's own fixtures, so
  // the fixture loads on each driver the update test runs on.
  \Drupal::service('module_installer')->install(['mysql', 'pgsql', 'sqlite', 'field', 'agency_commercial_contacts']);
  $database = \Drupal::database();
  $config = \Drupal::configFactory();
  $keyValue = \Drupal::keyValue('post_update');
  $registry = \Drupal::service('update.update_hook_registry');

  // A configurable telephone field that carries Telephone Validation settings.
  FieldStorageConfig::create(['field_name' => 'field_phone', 'entity_type' => 'user', 'type' => 'telephone'])->save();
  FieldConfig::create(['field_name' => 'field_phone', 'entity_type' => 'user', 'bundle' => 'user', 'label' => 'Phone'])->save();
  $field = $config->getEditable('field.field.user.user.field_phone');
  $modules = $field->get('dependencies.module') ?? [];
  $modules[] = TelephoneValidationRetirement::MODULE;
  sort($modules);
  $field->set('settings', [])
    ->set('dependencies.module', $modules)
    ->set('third_party_settings.' . TelephoneValidationRetirement::MODULE, ['format' => 1, 'country' => ['US', 'CA']])
    ->save(TRUE);

  // Telephone Validation is still listed, with its global settings, but
  // Telephone 2 replaced its package, so its code is gone.
  $config->getEditable('core.extension')->set('module.' . TelephoneValidationRetirement::MODULE, 0)->save(TRUE);
  $registry->setInstalledVersion(TelephoneValidationRetirement::MODULE, 8201);
  $config->getEditable('telephone_validation.settings')->setData(['format' => 1, 'country' => ['US', 'CA']])->save(TRUE);
  $config->getEditable('telephone.settings')->delete();

  // Telephone 2 and Agency updates have not run yet.
  $done = $keyValue->get('existing_updates', []);
  $pending = array_filter($done, static fn(string $name): bool => str_starts_with($name, 'telephone_post_update_')
    || $name === TelephoneValidationRetirement::POST_UPDATE);
  $keyValue->set('existing_updates', array_values(array_diff($done, $pending)));
  $registry->setInstalledVersion('agency_commercial_contacts', 10001);
  $registry->setInstalledVersion('agency_commercial', 10005);
  $config->getEditable('agency_commercial.phone')->delete();
  $schema = $database->schema();
  $schema->dropTable(PhoneDerivation::TABLE);
  foreach (['phone_e164', 'phone_e164_present'] as $column) {
    $schema->dropField('agency_organization_commerce', $column);
  }

  // The contact phone in the Telephone 1 layout: one shared column.
  $updates = \Drupal::entityDefinitionUpdateManager();
  $updates->uninstallFieldStorageDefinition($updates->getFieldStorageDefinition('phone', 'agency_commercial_contact'));
  $legacy = clone ContactFieldDefinitions::build()['phone'];
  $legacy->setName('phone')->setTargetEntityTypeId('agency_commercial_contact')->setProvider('agency_commercial_contacts');
  $layout = $legacy->getSchema();
  unset($layout['columns']['e164'], $layout['indexes']['e164']);
  (new \ReflectionProperty(BaseFieldDefinition::class, 'schema'))->setValue($legacy, $layout);
  $updates->installFieldStorageDefinition('phone', 'agency_commercial_contact', 'agency_commercial_contacts', $legacy);

  // Synthetic contacts, written as a transfer writes them.
  $tenant = '10000000-0000-4000-8000-000000000001';
  $contacts = [
    1 => [1 => '(202) 555-0100', 2 => '(202) 555-0143'],
    2 => [3 => 'ask reception'],
    3 => [4 => ''],
    4 => [5 => ' +44 20 7946 0958 '],
    5 => [6 => NULL],
  ];
  foreach ($contacts as $id => $revisions) {
    $current = array_key_last($revisions);
    $database->insert('agency_commercial_contact')->fields([
      'id' => $id,
      'revision_id' => $current,
      'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
      'label' => 'Contact ' . $id,
      'tenant_uuid' => $tenant,
      'owner_uuid' => $tenant,
      'phone' => $revisions[$current],
    ])->execute();
    foreach ($revisions as $revision => $phone) {
      $database->insert('agency_commercial_contact_revision')->fields([
        'id' => $id,
        'revision_id' => $revision,
        'phone' => $phone,
      ])->execute();
    }
  }
  drupal_flush_all_caches();
}
