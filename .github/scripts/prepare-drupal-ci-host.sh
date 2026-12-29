#!/usr/bin/env bash
# Prepare a disposable Drupal host before Composer installs it.
#
# Composer refuses packages with published security advisories. Current Drupal
# core-recommended releases still pin masterminds/html5 ~2.12.0, and 2.12.0 is
# covered by those advisories. Keep the recommended constraint set, drop that
# metapackage, and alias patched html5 2.14.0 as 2.12.0. Stay on 2.14.0: 2.15
# regresses Drupal Html::load() on complete documents. Other recommended
# tilde constraints can still take patch-level security releases.
#
# GitHub CI runs this after composer create-project --no-install, with a
# lockfile and an explicit core constraint. Drupal.org CI expands composer.json
# without a lockfile; pass --from-composer-json in that case. After Composer
# resolves the host, --assert-installed confirms the lock recorded 2.14.0.
set -euo pipefail

mode="${1:?Drupal core constraint, --from-composer-json, or --assert-installed required}"

if [[ "$mode" == "--assert-installed" ]]; then
  php -r '
    $lock = json_decode(file_get_contents("composer.lock"), TRUE, 512, JSON_THROW_ON_ERROR);
    $installed = NULL;
    foreach (array_merge($lock["packages"] ?? [], $lock["packages-dev"] ?? []) as $package) {
      if (($package["name"] ?? "") === "masterminds/html5") {
        $installed = $package["version"] ?? NULL;
        break;
      }
    }
    if ($installed !== "2.14.0") {
      $found = $installed === NULL ? "none" : $installed;
      fwrite(STDERR, "CI host must install masterminds/html5 2.14.0, found {$found}.\n");
      exit(1);
    }
  '
  exit 0
fi

php -r '
  $mode = $argv[1];
  $root = json_decode(file_get_contents("composer.json"), TRUE, 512, JSON_THROW_ON_ERROR);
  $from_json = $mode === "--from-composer-json";
  $recommended_constraint = $root["require"]["drupal/core-recommended"]
    ?? $root["require-dev"]["drupal/core-recommended"]
    ?? NULL;
  if ($from_json && $recommended_constraint === NULL) {
    exit(0);
  }

  $composer = getenv("AGENCY_REAL_COMPOSER") ?: "composer";
  $locked = [];
  $recommended = NULL;
  $core = "";
  $constraint = $from_json ? (string) $recommended_constraint : $mode;

  if ($from_json) {
    $listed = json_decode(shell_exec(
      escapeshellarg($composer) . " show -a drupal/core-recommended --format=json --no-interaction 2>/dev/null"
    ) ?: "", TRUE);
    $versions = is_array($listed["versions"] ?? NULL) ? $listed["versions"] : [];
    $candidates = [];
    foreach ($versions as $version) {
      $ok = match (TRUE) {
        $constraint === "11.x-dev" => $version === "11.x-dev",
        $constraint === "~11.0" || $constraint === "^11" || $constraint === "^11.0" => (bool) preg_match("/^11\\.\\d+\\.\\d+$/", $version),
        (bool) preg_match("/^~11\\.(\\d+)\\.0$/", $constraint, $minor) => (bool) preg_match("/^11\\." . $minor[1] . "\\.\\d+$/", $version),
        default => FALSE,
      };
      if ($ok) {
        $candidates[] = $version;
      }
    }
    if ($candidates === []) {
      fwrite(STDERR, "No drupal/core-recommended release matches {$constraint}.\n");
      exit(1);
    }
    usort($candidates, "version_compare");
    $selected = $candidates[array_key_last($candidates)];
    $shown = json_decode(shell_exec(
      escapeshellarg($composer) . " show -a drupal/core-recommended " . escapeshellarg($selected) . " --format=json --no-interaction 2>/dev/null"
    ) ?: "", TRUE);
    $requires = $shown["requires"] ?? $shown["require"] ?? NULL;
    if (!is_array($requires) || $requires === []) {
      fwrite(STDERR, "Unable to read drupal/core-recommended {$selected} constraints.\n");
      exit(1);
    }
    $recommended = ["require" => $requires, "version" => $selected];
    $core = $requires["drupal/core"] ?? $selected;
  }
  else {
    $lock = json_decode(file_get_contents("composer.lock"), TRUE, 512, JSON_THROW_ON_ERROR);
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
  }

  unset($root["require"]["drupal/core-recommended"], $root["require-dev"]["drupal/core-recommended"]);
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
  $root["require"]["masterminds/html5"] = "2.14.0 as 2.12.0";
  file_put_contents(
    "composer.json",
    json_encode($root, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
  );
' -- "$mode"
