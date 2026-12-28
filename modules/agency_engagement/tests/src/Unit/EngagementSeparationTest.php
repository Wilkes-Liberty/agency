<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Engagement PHP must not reference Discovery, workforce or later slices.
 *
 * @group agency
 */
#[Group('agency')]
final class EngagementSeparationTest extends TestCase {

  /**
   * Forbidden class and module fragments inside Drupal\agency_engagement\.
   */
  private const FORBIDDEN = [
    'Drupal\\agency_staff\\RelationshipCommands',
    'Drupal\\agency_staff\\InvitationCommands',
    'Drupal\\agency_staff\\RelationshipReads',
    'Drupal\\agency_staff\\',
    'Drupal\\agency_workforce\\',
    'Drupal\\agency_recruiting\\',
    'Drupal\\agency_commercial\\',
    'Drupal\\agency_intake\\',
    'agency_entitlement',
  ];

  /**
   * Source files in the submodule do not reference those classes.
   */
  public function testSourceDoesNotReferenceForbiddenClasses(): void {
    $root = dirname(__DIR__, 3);
    $this->assertDirectoryExists($root . '/src');
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($root),
    );
    $scanned = 0;
    foreach ($iterator as $file) {
      if (!$file->isFile()) {
        continue;
      }
      $path = $file->getPathname();
      if (!preg_match('/\\.(php|module|install|yml)$/', $path)) {
        continue;
      }
      if (str_contains($path, '/tests/')) {
        continue;
      }
      $source = file_get_contents($path);
      $this->assertNotFalse($source, $path);
      $scanned++;
      foreach (self::FORBIDDEN as $needle) {
        $this->assertStringNotContainsString(
          $needle,
          $source,
          $path . ' must not reference ' . $needle,
        );
      }
    }
    $this->assertGreaterThan(0, $scanned);
    // Only the personal time page and its timer may expose engagement UI.
    $routes = Yaml::parseFile($root . '/agency_engagement.routing.yml');
    $this->assertSame([
      'agency_engagement.personal_time',
      'agency_engagement.personal_timer',
    ], array_keys($routes));
    foreach (['personal_time' => 'GET', 'personal_timer' => 'POST'] as $name => $method) {
      $route = $routes['agency_engagement.' . $name];
      $this->assertSame([$method], $route['methods']);
      $this->assertSame(['cookie'], $route['options']['_auth']);
      $this->assertTrue($route['options']['no_cache']);
      $this->assertSame(
        '\Drupal\agency_engagement\Controller\PersonalTimeController::' . ($method === 'GET' ? 'access' : 'timerAccess'),
        $route['requirements']['_custom_access'],
      );
    }
    foreach ([
      'agency_engagement.permissions.yml',
      'agency_engagement.links.menu.yml',
      'agency_engagement.links.task.yml',
      'agency_engagement.links.action.yml',
    ] as $ui_file) {
      $this->assertFileDoesNotExist($root . '/' . $ui_file);
    }
    $this->assertDirectoryDoesNotExist($root . '/config');
    // Keep the persistence boundary limited to engagement and time records.
    $this->assertEqualsCanonicalizing([
      'Assignment.php',
      'Engagement.php',
      'Statement.php',
      'TimeAmendment.php',
      'TimeEdit.php',
      'TimeEntry.php',
      'TimeInvoice.php',
      'TimeRecord.php',
      'TimeSession.php',
      'TimeSubmission.php',
    ], array_map('basename', glob($root . '/src/Entity/*.php')));
  }

}
