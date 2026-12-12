<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_host\Unit;

use Composer\InstalledVersions;
use Drupal\agency_host\Identity\BindingHistory;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the reviewed Externalauth and OpenID Connect writers after operator pin moves.
 *
 * Findings live in docs/EXTERNALAUTH_2.0.15.md and
 * docs/OPENID_CONNECT_3.0.0-alpha11.md.
 *
 * @group agency_host
 *
 * @see \Drupal\agency_host\Identity\BindingHistory
 */
#[CoversClass(BindingHistory::class)]
#[Group('agency_host')]
final class BindingHistoryFingerprintTest extends UnitTestCase {

  /**
   * Observed SHA-256 of the two fingerprinted writers on 2.0.13, 2.0.14 and 2.0.15.
   */
  private const EXTERNALAUTH_WRITER_HASHES = [
    'src/Authmap.php' => 'e6c98dd790128410e07f05ad0ae54aa4b8e05850fc1fa8bad8a9491d9126c93a',
    'src/Form/AuthmapDeleteForm.php' => 'aebd9185d105c9f1445baf532a33c6419459d28914d5da6f808921ccf1543500',
  ];

  /**
   * Observed SHA-256 of the two fingerprinted writers on 3.0.0-alpha11.
   */
  private const OPENID_WRITER_HASHES = [
    'openid_connect.install' => 'f84dbf4d2ab892234e42e3f2061f90e2c0f2ef92acfca1228d4df47583a6c076',
    'src/Entity/OpenIDConnectClientEntity.php' => '2639548f069323aeeb4a701fe2d2aba649cbebfeec54d2453505612ef6618d20',
  ];

  /**
   * The reviewed reference string is 2.0.15 so the digest matches that pin.
   *
   * Mutating it back to 2.0.13, or to an unreviewed 2.0.16, fails this case.
   */
  public function testReviewedReferenceIsTwoZeroFifteen(): void {
    $source = file_get_contents($this->bindingHistoryPath());
    $this->assertNotFalse($source);
    $this->assertStringContainsString("'drupal/externalauth' => '2.0.15'", $source);
    $this->assertStringContainsString("InstalledVersions::getReference(\$package)", $source);
    $this->assertDoesNotMatchRegularExpression(
      "/'drupal\\/externalauth'\\s*=>\\s*'2\\.0\\.1[346]'/",
      $source,
      'The reviewed Externalauth reference must be 2.0.15, not 2.0.13 or an unreviewed 2.0.x.',
    );
  }

  /**
   * The reviewed OpenID Connect reference string is 3.0.0-alpha11.
   *
   * Mutating it back to 3.0.0-alpha9 fails this case.
   */
  public function testReviewedOpenIdConnectReferenceIsAlphaEleven(): void {
    $source = file_get_contents($this->bindingHistoryPath());
    $this->assertNotFalse($source);
    $this->assertStringContainsString("'drupal/openid_connect' => '3.0.0-alpha11'", $source);
    $this->assertDoesNotMatchRegularExpression(
      "/'drupal\\/openid_connect'\\s*=>\\s*'3\\.0\\.0-alpha9'/",
      $source,
      'The reviewed OpenID Connect reference must be 3.0.0-alpha11, not alpha9.',
    );
  }

  /**
   * Releases 2.0.13, 2.0.14 and 2.0.15 keep the same writer bytes already bound.
   */
  public function testReviewedWriterHashesMatchTwoOhFifteen(): void {
    $writers = (new \ReflectionClass(BindingHistory::class))->getConstant('REVIEWED_WRITERS');
    $this->assertIsArray($writers);
    $observed = [];
    foreach ($writers as $row) {
      $this->assertIsArray($row);
      [$package, $file, $hash] = $row;
      if ($package !== 'drupal/externalauth') {
        continue;
      }
      $this->assertArrayHasKey($file, self::EXTERNALAUTH_WRITER_HASHES);
      $this->assertSame(self::EXTERNALAUTH_WRITER_HASHES[$file], $hash);
      $observed[$file] = $hash;
    }
    $this->assertSame(self::EXTERNALAUTH_WRITER_HASHES, $observed);
  }

  /**
   * OpenID Connect 3.0.0-alpha11 writer bytes match the reviewed hashes.
   */
  public function testReviewedOpenIdConnectWriterHashesMatchAlphaEleven(): void {
    $writers = (new \ReflectionClass(BindingHistory::class))->getConstant('REVIEWED_WRITERS');
    $this->assertIsArray($writers);
    $observed = [];
    foreach ($writers as $row) {
      $this->assertIsArray($row);
      [$package, $file, $hash] = $row;
      if ($package !== 'drupal/openid_connect') {
        continue;
      }
      $this->assertArrayHasKey($file, self::OPENID_WRITER_HASHES);
      $this->assertSame(self::OPENID_WRITER_HASHES[$file], $hash);
      $observed[$file] = $hash;
    }
    $this->assertSame(self::OPENID_WRITER_HASHES, $observed);
  }

  /**
   * The installed writers still match the hashes bound into coverage.
   *
   * CI always installs Externalauth 2.0.15 and OpenID Connect 3.0.0-alpha11 on
   * agency_host unit and kernel lanes. This assertion must not skip.
   */
  public function testInstalledWritersMatchReviewedHashes(): void {
    $this->assertTrue(class_exists(InstalledVersions::class));
    $this->assertTrue(
      InstalledVersions::isInstalled('drupal/externalauth'),
      'Reviewed Externalauth must be installed; this assertion is not skippable.',
    );
    $this->assertTrue(
      InstalledVersions::isInstalled('drupal/openid_connect'),
      'Reviewed OpenID Connect must be installed; this assertion is not skippable.',
    );
    $this->assertSame('2.0.15', InstalledVersions::getReference('drupal/externalauth'));
    $this->assertSame('3.0.0-alpha11', InstalledVersions::getReference('drupal/openid_connect'));
    $externalauth_root = InstalledVersions::getInstallPath('drupal/externalauth');
    foreach (self::EXTERNALAUTH_WRITER_HASHES as $file => $expected) {
      $path = $externalauth_root . '/' . $file;
      $this->assertFileExists($path);
      $actual = hash_file('sha256', $path);
      $this->assertIsString($actual);
      $this->assertTrue(hash_equals($expected, $actual), $file);
    }
    $openid_root = InstalledVersions::getInstallPath('drupal/openid_connect');
    foreach (self::OPENID_WRITER_HASHES as $file => $expected) {
      $path = $openid_root . '/' . $file;
      $this->assertFileExists($path);
      $actual = hash_file('sha256', $path);
      $this->assertIsString($actual);
      $this->assertTrue(hash_equals($expected, $actual), $file);
    }
  }

  /**
   * Absolute path to the history class that owns the fingerprint.
   */
  private function bindingHistoryPath(): string {
    return dirname(__DIR__, 3) . '/src/Identity/BindingHistory.php';
  }

}
