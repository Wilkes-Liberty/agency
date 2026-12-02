<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel;

use Drupal\agency_commercial\ContactMerge;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Exercises reviewed merges against installed revision storage and claims.
 *
 * Failures: stale preview, portal transfer, denied replay, evidence outage,
 * callback drift and caller rollback; history and order must survive.
 *
 * @group agency
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class CommercialContactMergeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'entity_test', 'agency',
    'agency_commercial', 'agency_contact_merge_test',
  ];

  /**
   * Current synthetic authorization.
   */
  private bool $allowed = TRUE;

  /**
   * Required evidence fault.
   */
  private bool $evidenceFails = FALSE;

  /**
   * Persistence callback tries to change reviewed fields.
   */
  private bool $drift = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'entity_test_rev', 'entity_test_mulrev'] as $type) {
      $this->installEntitySchema($type);
    }
    $db = $this->container->get('database');
    $db->schema()->createTable('merge_claims', [
      'fields' => [
        'token' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'contact_id' => ['type' => 'int', 'not null' => TRUE],
      ],
      'primary key' => ['token'],
    ]);
    $db->schema()->createTable('merge_evidence', [
      'fields' => [
        'keep_id' => ['type' => 'int'],
        'lose_id' => ['type' => 'int'],
      ],
    ]);
  }

  /**
   * Failed evidence and caller rollback preserve the entire source history.
   */
  public function testAtomicHistoryAndReplay(): void {
    $manager = $this->container->get('entity_type.manager');
    $contacts = $manager->getStorage('entity_test_rev');
    $opportunities = $manager->getStorage('entity_test_mulrev');
    $keep = $contacts->create(['name' => 'Survivor']);
    $keep->save();
    $lose = $contacts->create(['name' => 'Retained loser', 'contact_restriction' => 'do_not_contact']);
    $lose->save();
    $other = $contacts->create(['name' => 'Other']);
    $other->save();
    $ids = [$other->id(), $lose->id(), $keep->id()];
    $opportunity = $opportunities->create(['name' => 'Opportunity', 'contact' => $ids]);
    $this->assertInstanceOf(ContentEntityInterface::class, $opportunity);
    $opportunity->save();
    $originalRevision = $opportunity->getRevisionId();
    $db = $this->container->get('database');
    $db->insert('merge_claims')->fields(['token' => 'exact source token', 'contact_id' => $lose->id()])->execute();
    $writer = $this->writer();
    $preview = $writer->preview((int) $keep->id(), (int) $lose->id());
    $this->assertSame(['Survivor', 'Retained loser'], $preview['fields']['name']);
    $apply = fn() => $writer->execute((int) $keep->id(), (int) $lose->id(), $preview['token']);
    $this->refuses(fn() => $writer->execute((int) $keep->id(), (int) $lose->id(), 'stale'), 'Contacts changed');
    $this->evidenceFails = TRUE;
    $this->refuses($apply, 'Evidence unavailable');
    $this->evidenceFails = FALSE;
    $this->assertSame($ids, array_column($this->loadRecord('entity_test_mulrev', (int) $opportunity->id())->get('contact')->getValue(), 'target_id'));
    $this->assertTrue($this->loadRecord('entity_test_rev', (int) $lose->id())->get('merged_into')->isEmpty());
    $this->assertSame((int) $lose->id(), (int) $db->select('merge_claims')->fields('merge_claims', ['contact_id'])->execute()->fetchField());
    $outer = $db->startTransaction();
    $apply();
    $outer->rollBack();
    unset($outer);
    $this->assertTrue($this->loadRecord('entity_test_rev', (int) $lose->id())->get('merged_into')->isEmpty());
    $apply();
    $mergedRevision = $this->loadRecord('entity_test_rev', (int) $lose->id())->getRevisionId();
    $apply();
    $this->assertSame($mergedRevision, $this->loadRecord('entity_test_rev', (int) $lose->id())->getRevisionId());
    $this->assertSame('Survivor', $this->loadRecord('entity_test_rev', (int) $keep->id())->label());
    $this->assertSame('do_not_contact', $this->loadRecord('entity_test_rev', (int) $keep->id())->get('contact_restriction')->value);
    $this->assertSame($keep->id(), $this->loadRecord('entity_test_rev', (int) $lose->id())->get('merged_into')->target_id);
    $this->assertSame([$other->id(), $keep->id()], array_column($this->loadRecord('entity_test_mulrev', (int) $opportunity->id())->get('contact')->getValue(), 'target_id'));
    $this->assertSame($ids, array_column($this->loadRecord('entity_test_mulrev', (int) $originalRevision, TRUE)->get('contact')->getValue(), 'target_id'));
    $this->assertSame((int) $keep->id(), (int) $db->select('merge_claims')->fields('merge_claims', ['contact_id'])->execute()->fetchField());
    $this->assertSame(1, (int) $db->select('merge_evidence')->countQuery()->execute()->fetchField());
    $this->allowed = FALSE;
    $this->expectException(AccessDeniedHttpException::class);
    $apply();
  }

  /**
   * Portal links, missing records and changed callback fields fail closed.
   */
  public function testBoundsAndCallbackDrift(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('entity_test_rev');
    $keep = $storage->create(['name' => 'Keep']);
    $keep->save();
    $lose = $storage->create(['name' => 'Lose', 'client_user' => 22]);
    $lose->save();
    $writer = $this->writer();
    $ids = [(int) $keep->id(), (int) $lose->id()];
    $token = $writer->preview(...$ids)['token'];
    $this->refuses(fn() => $writer->execute(...[...$ids, $token]), 'portal-linked');
    $this->refuses(fn() => $writer->preview($ids[0], $ids[0]), 'two different');
    $this->refuses(fn() => $writer->preview($ids[0], 999), 'two different');
    $this->assertInstanceOf(ContentEntityInterface::class, $lose);
    $lose->set('client_user', NULL)->setNewRevision(TRUE);
    $lose->save();
    $this->refuses(fn() => $writer->execute(...[...$ids, $token]), 'Contacts changed');
    $token = $writer->preview(...$ids)['token'];
    $this->drift = TRUE;
    $this->refuses(fn() => $writer->execute(...[...$ids, $token]), 'changed reviewed');
    $this->assertSame('Lose', $this->loadRecord('entity_test_rev', (int) $lose->id())->label());
    $this->assertTrue($this->loadRecord('entity_test_rev', (int) $lose->id())->get('merged_into')->isEmpty());
  }

  /**
   * Uses real entity persistence and same-connection evidence.
   */
  private function writer(): ContactMerge {
    $db = $this->container->get('database');
    return new ContactMerge($db, $this->container->get('entity_type.manager'),
      'entity_test_rev', 'entity_test_mulrev', 'merge_claims', ['name'],
      function (): void {
        if (!$this->allowed) {
          throw new AccessDeniedHttpException();
        }
      },
      function (ContentEntityInterface $record, string $operation): void {
        if ($this->drift) {
          $record->set('name', 'Unreviewed');
        }
        $record->setNewRevision(TRUE);
        $record->save();
        $this->container->get('entity_type.manager')->getStorage($record->getEntityTypeId())->load($record->id());
      },
      function (int $keep, int $lose) use ($db): void {
        if ($this->evidenceFails) {
          throw new \RuntimeException('Evidence unavailable');
        }
        $db->insert('merge_evidence')->fields(['keep_id' => $keep, 'lose_id' => $lose])->execute();
      },
    );
  }

  /**
   * Verifies actual storage returned a revisioned record, not a loose mock.
   */
  private function loadRecord(string $type, int $id, bool $revision = FALSE): ContentEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $record = $revision ? $storage->loadRevision($id) : $storage->load($id);
    $this->assertInstanceOf(ContentEntityInterface::class, $record);
    return $record;
  }

  /**
   * Does not catch its own assertion failure.
   */
  private function refuses(\Closure $call, string $message): void {
    $caught = NULL;
    try {
      $call();
    }
    catch (\Exception $error) {
      $caught = $error;
    }
    $this->assertNotNull($caught);
    $this->assertStringContainsString($message, $caught->getMessage());
  }

}
