<?php

/**
 * @file
 * Competes for one receipt using only an isolated kernel-test connection.
 */

declare(strict_types=1);

use Drupal\agency_commercial\ActivityReceipts;
use Drupal\agency_commercial\NativeCommandScope;
use Drupal\Core\Database\Database;
use Drupal\Core\Site\Settings;

if (PHP_SAPI !== 'cli') {
  exit(1);
}
$loader = require $argv[2] . '/autoload.php';
$root = $argv[1];
chdir($root);
require_once $root . '/core/includes/bootstrap.inc';
$input = json_decode(stream_get_contents(STDIN), TRUE, 32, JSON_THROW_ON_ERROR);
$prefix = $input['database']['prefix'] ?? '';
$prefix = is_array($prefix) ? ($prefix['default'] ?? '') : $prefix;
if (!preg_match('/^(?:test[0-9]+)+$/D', $prefix)) {
  throw new RuntimeException('An isolated kernel-test site is required.');
}
foreach (['mysql', 'pgsql'] as $driver) {
  $loader->addPsr4('Drupal\\' . $driver . '\\', $root . '/core/modules/' . $driver . '/src');
}
$package = dirname(__DIR__, 3);
$loader->addPsr4('Drupal\\agency\\', $package . '/src');
foreach (['agency_commercial', 'agency_migrate'] as $module) {
  $loader->addPsr4('Drupal\\' . $module . '\\', $package . '/modules/' . $module . '/src');
}
new Settings(['hash_salt' => 'synthetic-activity-receipt-worker']);
Database::addConnectionInfo('default', 'default', $input['database']);
$database = Database::getConnection();
$receipts = new ActivityReceipts($database);
$result = (new NativeCommandScope($database))->run(static function () use ($receipts, $input): array {
  touch($input['ready']);
  $row = $receipts->claim($input['key'], $input['hash']);
  if ($row === NULL) {
    $receipts->complete($input['key'], $input['hash'], 777);
  }
  return ['owned' => $row === NULL, 'id' => $row['activity_id'] ?? 777];
});
print json_encode($result, JSON_THROW_ON_ERROR);
