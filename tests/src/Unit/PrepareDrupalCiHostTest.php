<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Proves the CI host script pins patched html5 without weakening advisories.
 *
 * Drupal core-recommended 11.4.15 still requires masterminds/html5 ~2.12.0.
 * Composer refuses 2.12.0 after the 2026-12-28 advisories. A caret range
 * such as ^2.13.1 can resolve to 2.15, which regresses Drupal Html::load()
 * on complete documents. The host must alias 2.14.0 as 2.12.0.
 *
 * @group agency
 */
#[Group('agency')]
final class PrepareDrupalCiHostTest extends TestCase {

  /**
   * Constraint Composer should record for the patched parser.
   */
  private const HTML5_ALIAS = '2.14.0 as 2.12.0';

  /**
   * Installed version that satisfies the alias and the Drupal core pin.
   */
  private const HTML5_VERSION = '2.14.0';

  /**
   * Disposable recommended-project stand-in.
   */
  private string $host = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->host = sys_get_temp_dir() . '/agency-ci-host-' . uniqid('', TRUE);
    $this->assertTrue(mkdir($this->host), 'Unable to create the host fixture.');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->host !== '' && is_dir($this->host)) {
      $this->removeDirectory($this->host);
    }
    parent::tearDown();
  }

  /**
   * Preparation aliases patched html5 2.14.0 as the recommended 2.12.0 pin.
   */
  public function testPrepareAliasesPatchedHtml5AsRecommendedPin(): void {
    $this->writeRecommendedHost('11.4.15', '2.12.0');
    [$code, $stderr] = $this->runScript('~11.4.0');
    $this->assertSame(0, $code, $stderr);
    $root = $this->readComposerJson();
    $this->assertSame(
      self::HTML5_ALIAS,
      $root['require']['masterminds/html5'] ?? NULL,
      'The disposable host must alias html5 2.14.0 as 2.12.0.',
    );
    $this->assertArrayNotHasKey('drupal/core-recommended', $root['require']);
    $this->assertSame('11.4.15', $root['require']['drupal/core'] ?? NULL);
    $this->assertSame('~3.4.4', $root['require']['composer/semver'] ?? NULL);
  }

  /**
   * Preparation must not ignore advisories or disable blocking.
   */
  public function testPrepareDoesNotDisableAdvisoryBlocking(): void {
    $this->writeRecommendedHost('11.4.15', '2.12.0');
    [$code, $stderr] = $this->runScript('~11.4.0');
    $this->assertSame(0, $code, $stderr);
    $root = $this->readComposerJson();
    $this->assertArrayNotHasKey('audit', $root['config'] ?? []);
    $encoded = json_encode($root, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('block-insecure', $encoded);
    $this->assertStringNotContainsString('ignore-security', $encoded);
  }

  /**
   * An installed 2.12.0 lock must fail the post-install assertion.
   */
  public function testAssertInstalledRejectsAdvisoryBlockedHtml5(): void {
    $this->writeRecommendedHost('11.4.15', '2.12.0');
    [$code, $stderr] = $this->runScript('--assert-installed');
    $this->assertSame(1, $code, $stderr);
    $this->assertStringContainsString(self::HTML5_VERSION, $stderr);
    $this->assertStringContainsString('2.12.0', $stderr);
  }

  /**
   * An installed 2.14.0 lock is the accepted patched parser.
   */
  public function testAssertInstalledAcceptsPatchedHtml5(): void {
    $this->writeRecommendedHost('11.4.15', self::HTML5_VERSION);
    [$code, $stderr] = $this->runScript('--assert-installed');
    $this->assertSame(0, $code, $stderr);
  }

  /**
   * Phone storage CI must assert the patched html5 after Composer resolves.
   */
  public function testPhoneStorageJobAssertsPatchedHtml5(): void {
    $workflow = $this->packageFile('.github/workflows/ci.yml');
    $matched = preg_match(
      '/^  phone-storage:\n.*?(?=\n  [a-z]|\z)/ms',
      $workflow,
      $matches,
    );
    $this->assertSame(1, $matched, 'The Phone storage job must exist.');
    $this->assertStringContainsString(
      'prepare-drupal-ci-host.sh --assert-installed',
      $matches[0],
      'Phone storage must assert the installed html5 version.',
    );
    $ci_files = $workflow
      . $this->packageFile('.github/scripts/prepare-drupal-ci-host.sh')
      . $this->packageFile('.github/scripts/drupal-ci-composer.sh');
    $this->assertDoesNotMatchRegularExpression(
      '/block-insecure\s+false|--no-audit|audit\.ignore'
      . '|ignore-security-advisories|COMPOSER_NO_AUDIT/',
      $ci_files,
    );
  }

  /**
   * Writes a recommended-project composer.json and lock for one core release.
   *
   * @param string $core
   *   Locked Drupal core version, such as 11.4.15.
   * @param string $html5
   *   Locked masterminds/html5 version.
   */
  private function writeRecommendedHost(string $core, string $html5): void {
    $composer = [
      'name' => 'drupal/recommended-project',
      'require' => [
        'drupal/core-recommended' => '~11.4.0',
      ],
    ];
    $this->writeJson('composer.json', $composer);
    $lock = [
      'packages' => [
        [
          'name' => 'drupal/core',
          'version' => $core,
        ],
        [
          'name' => 'drupal/core-recommended',
          'version' => $core,
          'require' => [
            'drupal/core' => $core,
            'composer/semver' => '~3.4.4',
            'masterminds/html5' => '~2.12.0',
          ],
        ],
        [
          'name' => 'masterminds/html5',
          'version' => $html5,
        ],
      ],
      'packages-dev' => [],
    ];
    $this->writeJson('composer.lock', $lock);
  }

  /**
   * Runs the host preparation script in the fixture directory.
   *
   * @param string $mode
   *   Core constraint or --assert-installed.
   *
   * @return array{0: int, 1: string}
   *   Exit code and combined stderr.
   */
  private function runScript(string $mode): array {
    $root = dirname(__DIR__, 3);
    $script = $root . '/.github/scripts/prepare-drupal-ci-host.sh';
    $command = 'bash ' . escapeshellarg($script) . ' ' . escapeshellarg($mode);
    $stderr = '';
    $pipes = [];
    $process = proc_open($command, [
      0 => ['pipe', 'r'],
      1 => ['pipe', 'w'],
      2 => ['pipe', 'w'],
    ], $pipes, $this->host);
    $this->assertIsResource($process);
    fclose($pipes[0]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[2]);
    return [proc_close($process), $stderr];
  }

  /**
   * Reads the fixture composer.json after preparation.
   *
   * @return array<string, mixed>
   *   Decoded composer.json.
   */
  private function readComposerJson(): array {
    $decoded = json_decode(
      file_get_contents($this->host . '/composer.json') ?: '',
      TRUE,
      512,
      JSON_THROW_ON_ERROR,
    );
    $this->assertIsArray($decoded);
    return $decoded;
  }

  /**
   * Writes JSON into the fixture host.
   *
   * @param string $name
   *   Relative filename.
   * @param array<string, mixed> $data
   *   Value to encode.
   */
  private function writeJson(string $name, array $data): void {
    $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    $written = file_put_contents($this->host . '/' . $name, $encoded . "\n");
    $this->assertNotFalse($written);
  }

  /**
   * Reads a package file from the Agency checkout.
   *
   * @param string $relative
   *   Path from the package root.
   *
   * @return string
   *   File contents.
   */
  private function packageFile(string $relative): string {
    $path = dirname(__DIR__, 3) . '/' . $relative;
    $contents = file_get_contents($path);
    $this->assertIsString($contents, $relative . ' must exist.');
    return $contents;
  }

  /**
   * Recursively removes a directory created for a fixture.
   *
   * @param string $directory
   *   Absolute directory path.
   */
  private function removeDirectory(string $directory): void {
    $files = scandir($directory);
    if ($files === FALSE) {
      return;
    }
    foreach ($files as $name) {
      if ($name === '.' || $name === '..') {
        continue;
      }
      $path = $directory . '/' . $name;
      if (is_dir($path)) {
        $this->removeDirectory($path);
        continue;
      }
      unlink($path);
    }
    rmdir($directory);
  }

}
