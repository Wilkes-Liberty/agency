#!/usr/bin/env bash
# Prepare a disposable Drupal host after composer create-project --no-install.
#
# Composer refuses packages with published security advisories. Current Drupal
# core-recommended releases still pin masterminds/html5 ~2.12.0, and 2.12.0 is
# covered by those advisories. Keep the recommended constraint set, drop that
# metapackage, and allow the patched html5 2.13.1 release. Other recommended
# tilde constraints can still take patch-level security releases.
set -euo pipefail

constraint="${1:?Drupal core constraint required}"

php -r '
  $constraint = $argv[1];
  $lock = json_decode(file_get_contents("composer.lock"), TRUE, 512, JSON_THROW_ON_ERROR);
  $root = json_decode(file_get_contents("composer.json"), TRUE, 512, JSON_THROW_ON_ERROR);
  $locked = [];
  $recommended = NULL;
  foreach (array_merge($lock["packages"], $lock["packages-dev"] ?? []) as $package) {
    $locked[$package["name"]] = $package["version"];
    if ($package["name"] === "drupal/core-recommended") {
      $recommended = $package;
    }
  }
  if ($recommended === NULL) {
    fwrite(STDERR, "composer.lock does not contain drupal/core-recommended.\n");
    exit(1);
  }
  $core = $locked["drupal/core"] ?? "";
  $ok = match ($constraint) {
    "~11.4.0" => str_starts_with($core, "11.4."),
    "~11.5.0" => str_starts_with($core, "11.5."),
    "11.x-dev" => $core === "11.x-dev",
    default => FALSE,
  };
  if (!$ok) {
    fwrite(STDERR, "Locked Drupal core {$core} does not match {$constraint}.\n");
    exit(1);
  }
  unset($root["require"]["drupal/core-recommended"]);
  foreach ($recommended["require"] as $name => $package_constraint) {
    $root["require"][$name] = $package_constraint;
  }
  $root["require"]["drupal/core"] = $core;
  foreach ([
    "drupal/core-composer-scaffold",
    "drupal/core-project-message",
    "drupal/core-recipe-unpack",
  ] as $name) {
    if (isset($root["require"][$name], $locked[$name])) {
      $root["require"][$name] = $locked[$name];
    }
  }
  $root["require"]["masterminds/html5"] = "^2.13.1";
  file_put_contents(
    "composer.json",
    json_encode($root, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
  );
' "$constraint"
