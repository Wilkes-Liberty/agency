<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_host\Unit;

use Drupal\agency_host\Identity\ContactLookupInterface;
use Drupal\agency_host\Identity\EmailContactPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Host contact restrictions, role mailboxes and duplicates fail closed.
 */
#[CoversClass(EmailContactPolicy::class)]
#[Group('agency_host')]
final class EmailContactPolicyTest extends UnitTestCase {

  private const CONTACT = ['kind' => 'email', 'value' => 'person@example.test'];

  /**
   * Malformed contacts are refused before any host lookup.
   */
  public function testMalformedContactNeverReachesLookup(): void {
    $contacts = $this->createMock(ContactLookupInterface::class);
    $contacts->expects($this->never())->method('lookup');
    $policy = new EmailContactPolicy($contacts);
    $this->assertFalse($policy->mayContact(['kind' => 'email', 'value' => 'not-an-email']));
    $this->assertFalse($policy->mayContact(['kind' => 'url', 'value' => 'https://example.test']));
    $this->assertFalse($policy->mayContact(['kind' => 'email', 'value' => ['person@example.test']]));
  }

  /**
   * Without a host lookup, and for an unknown email, a valid email passes.
   */
  public function testUnknownEmailIsPermitted(): void {
    $this->assertTrue((new EmailContactPolicy())->mayContact(self::CONTACT));
    $this->assertTrue($this->policy(NULL)->mayContact(self::CONTACT));
  }

  /**
   * A known record must be single, personal, unrestricted and consented.
   */
  #[DataProvider('restrictedMatches')]
  public function testRestrictedRecordIsRefused(array $match): void {
    $result = $this->policy($match)->mayContact(self::CONTACT);
    $this->assertFalse($result);
  }

  /**
   * Each case changes one fact of an otherwise permitted record.
   */
  public static function restrictedMatches(): array {
    $allowed = [
      'contact_id' => 8,
      'do_not_contact' => FALSE,
      'role' => FALSE,
      'merge_hint' => [],
      'contact_allowed' => TRUE,
    ];
    $cases = [
      'do not contact' => ['do_not_contact' => TRUE],
      'role mailbox' => ['role' => TRUE],
      'ambiguous' => ['merge_hint' => [6, 7]],
      'no selected record' => ['contact_id' => NULL],
      'consent false' => ['contact_allowed' => FALSE],
      'consent unknown' => ['contact_allowed' => NULL],
    ];
    $data = [];
    foreach ($cases as $label => $change) {
      $data[$label] = [$change + $allowed];
    }
    foreach (array_keys($allowed) as $key) {
      $missing = $allowed;
      unset($missing[$key]);
      if ($key !== 'merge_hint') {
        $data['missing ' . $key] = [$missing];
      }
    }
    $data['unavailable owner'] = [['contact_allowed' => FALSE]];
    return $data;
  }

  /**
   * One unrestricted personal record with consent is permitted.
   */
  public function testConsentedRecordIsPermitted(): void {
    $this->assertTrue($this->policy([
      'contact_id' => 8,
      'do_not_contact' => FALSE,
      'role' => FALSE,
      'merge_hint' => [],
      'contact_allowed' => TRUE,
    ])->mayContact(self::CONTACT));
  }

  /**
   * Builds the policy over a fixed lookup result.
   */
  private function policy(?array $match): EmailContactPolicy {
    $contacts = $this->createMock(ContactLookupInterface::class);
    $contacts->method('lookup')->willReturn($match);
    return new EmailContactPolicy($contacts);
  }

}
