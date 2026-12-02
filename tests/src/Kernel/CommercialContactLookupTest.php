<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ContactLookup;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exact contact lookup refuses ambiguity, suggestions and stale restrictions.
 *
 * Failure modes: stale caches after a restriction update, ambiguous exact keys,
 * role mailboxes, merged losers and suggestion-only matches granting authority.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialContactLookupTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_contact_merge_test',
  ];

  /**
   * Reads current restrictions and returns hints without selecting a principal.
   */
  public function testExactLookupAndRestrictionChanges(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_rev');
    $manager = $this->container->get('entity_type.manager');
    $storage = $manager->getStorage('entity_test_rev');
    $lookup = new ContactLookup($manager, 'entity_test_rev');
    $this->assertNull($lookup->lookup('not an email'));
    $this->assertNull($lookup->lookup('jane@gmail.com'));
    $contact = $storage->create([
      'name' => 'Exact contact',
      'email_match_key' => 'jane@gmail.com',
      'email_merge_hint' => 'jane@gmail.com',
      'mailbox_kind' => 'person',
    ]);
    $contact->save();
    $result = $lookup->lookup('JANE@gmail.com');
    $this->assertSame((int) $contact->id(), $result['contact_id']);
    $this->assertTrue($result['allow_opportunity']);
    $this->assertTrue($result['allow_marketing']);
    $this->assertFalse($result['portal_linked']);
    // An independent committed restriction must invalidate a cached allow.
    $db = $this->container->get('database');
    foreach (['entity_test_rev', 'entity_test_rev_revision'] as $table) {
      $db->update($table)->fields(['contact_restriction' => 'do_not_contact'])
        ->condition('id', $contact->id())->execute();
    }
    $result = $lookup->lookup('jane@gmail.com');
    $this->assertTrue($result['do_not_contact']);
    $this->assertFalse($result['allow_opportunity']);
    $this->assertFalse($result['allow_marketing']);
    $suggestion = $lookup->lookup('j.ane@gmail.com');
    $this->assertNull($suggestion['contact_id']);
    $this->assertSame([(int) $contact->id()], $suggestion['merge_hint']);
    $this->assertFalse($suggestion['allow_opportunity']);
    $duplicate = $storage->create([
      'name' => 'Duplicate',
      'email_match_key' => 'jane@gmail.com',
      'email_merge_hint' => 'jane@gmail.com',
      'mailbox_kind' => 'role',
    ]);
    $duplicate->save();
    $result = $lookup->lookup('jane@gmail.com');
    $this->assertNull($result['contact_id']);
    $this->assertSame([(int) $contact->id(), (int) $duplicate->id()], $result['merge_hint']);
    $this->assertFalse($result['allow_opportunity']);
    $db->update('entity_test_rev')->fields(['merged_into' => $duplicate->id()])
      ->condition('id', $contact->id())->execute();
    $result = $lookup->lookup('jane@gmail.com');
    $this->assertSame((int) $duplicate->id(), $result['contact_id']);
    $this->assertTrue($result['role']);
    $this->assertFalse($result['allow_opportunity']);
    $this->assertSame([], $result['merge_hint']);
    $this->assertSame(2, (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute());
  }

}
