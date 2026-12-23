<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Kernel;

use Drupal\agency\Readiness\AssignmentReadinessInterface;
use Drupal\agency_engagement\Controller\PersonalTimeController;
use Drupal\agency_engagement\PersonalTimeAccessInterface;
use Drupal\agency_engagement\TimeActor;
use Drupal\agency_engagement\TimeEnvironmentInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Drupal\agency_engagement\TimeRecords;
use Drupal\agency_engagement\Exception\EngagementRefusal;
use Drupal\agency_engagement\ReviewPathPolicy;
use Drupal\agency_engagement\UnavailableEngagementPorts;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Proves private journals grant no authority and unavailable ports stay closed.
 *
 * @group agency
 *
 * @runTestsInSeparateProcesses
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class EngagementScaffoldingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'taxonomy',
    'agency',
    'agency_engagement',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_handler')->loadInclude('agency_engagement', 'install');
    $this->installSchema('agency_engagement', array_keys(agency_engagement_schema()));
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    foreach (TimeRecords::TYPES as $type) {
      $this->installEntitySchema($type);
    }
    agency_engagement_install();
  }

  /**
   * Slice 4 types tracked by installation and removal checks.
   */
  private const TRACKED_TYPES = [
    'agency_engagement',
    'agency_assignment',
    'agency_time_entry',
    'agency_time_session',
    'agency_time_submission',
    'agency_statement',
    'agency_time_edit',
    'agency_time_amendment',
    'agency_time_invoice',
  ];

  /**
   * Enabling native stores creates no records or granting environment.
   */
  public function testInstallCreatesNoAuthority(): void {
    $handler = $this->container->get('module_handler');
    $this->assertTrue($handler->moduleExists('agency'));
    $this->assertTrue($handler->moduleExists('agency_engagement'));
    $definitions = $this->container
      ->get('entity_type.manager')
      ->getDefinitions();
    $this->assertArrayHasKey('agency_statement', $definitions);
    foreach (TimeRecords::TYPES as $type) {
      $this->assertArrayHasKey($type, $definitions);
      $this->assertSame(0, (int) $this->container->get('entity_type.manager')
        ->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute());
    }
    foreach ($this->container->getDefinitions() as $id => $definition) {
      $class = $definition->getClass();
      if ($class === ReviewPathPolicy::class) {
        $this->fail($id . ' must not register ReviewPathPolicy.');
      }
    }
    $this->expectException(AccessDeniedHttpException::class);
    $this->container->get('agency_engagement.time')->createEngagement('unconfigured', 'Work');
  }

  /**
   * An opted-in page cannot select another account or disclose entry prose.
   */
  public function testPersonalTime(): void {
    $user = User::create(['uid' => 9, 'name' => 'Contributor', 'status' => 1]);
    $user->save();
    $this->container->get('current_user')->setAccount($user);
    $this->config('agency.settings')->set('display_name', 'Example')->save();
    $this->container->get('router.builder')->rebuild();
    $this->assertFalse($this->container->get('access_manager')->checkNamedRoute('agency_engagement.personal_time', [], $user));

    $policy = $this->createStub(PersonalTimeAccessInterface::class);
    $policy->method('allows')->willReturn(TRUE);
    $disabled = new PersonalTimeController($this->container->get('agency_engagement.time'), $policy);
    $this->assertTrue($disabled->access($user)->isAllowed());
    try {
      $disabled->page(new Request());
      $this->fail('Route permission alone cannot authorize a native read.');
    }
    catch (AccessDeniedHttpException) {
    }
    $environment = $this->createStub(TimeEnvironmentInterface::class);
    $actor = new TimeActor(9, $this->container->get('uuid')->generate(), $user->uuid());
    $environment->method('actor')->willReturn($actor);
    $ready = $this->createStub(AssignmentReadinessInterface::class);
    $ready->method('lockedReadinessFor')->willReturn(['ready' => TRUE, 'reasons' => []]);
    $records = new TimeRecords($this->container->get('database'), $this->container->get('entity_type.manager'), $environment, $this->container->get('datetime.time'), $ready);
    $this->container->set('agency_engagement.time', $records);
    $work = $records->createEngagement('example-work-001', 'My work');
    $other = $records->createEngagement('example-work-002', 'Unassigned work');
    $offer = $records->offerAssignment('example-offer-001', $work['id'], $actor->person, 'contributor');
    $records->acceptAssignment('example-accept-001', $offer['id'], $offer['revision']);
    $records->createEntry('example-entry-001', $offer['id'], [
      'mode' => 'duration',
      'date' => '2026-09-30',
      'timezone' => 'UTC',
      'seconds' => 3727,
      'note' => 'Private source prose',
    ]);
    $controller = new PersonalTimeController($records, $policy);
    $this->assertFalse($controller->access(new AnonymousUserSession())->isAllowed());
    $this->assertTrue($controller->access($user)->isAllowed());
    $page = $controller->page(new Request(['engagement' => (string) $work['id']]));
    $this->assertSame(0, $page['#cache']['max-age']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($page);
    $this->assertStringContainsString('My work', $html);
    $this->assertStringContainsString('1:02:07', $html);
    $this->assertStringNotContainsString('Private source prose', $html);
    $this->assertStringNotContainsString('Unassigned work', $html);
    try {
      $controller->page(new Request(['uid' => '10']));
      $this->fail('Account selectors must be rejected.');
    }
    catch (BadRequestHttpException) {
    }
    $this->expectException(AccessDeniedHttpException::class);
    $controller->page(new Request(['engagement' => (string) $other['id']]));
  }

  /**
   * Registered ports refuse and share the unavailable implementation.
   */
  public function testPortsRefuse(): void {
    $ids = [
      'agency_engagement.engagement_assignment_reader',
      'agency_engagement.time_submission_review',
      'agency_engagement.statement_snapshot_reader',
    ];
    foreach ($ids as $id) {
      $this->assertTrue($this->container->has($id));
      $port = $this->container->get($id);
      $this->assertSame(
        UnavailableEngagementPorts::class,
        get_class($port),
      );
    }
    $reader = $this->container->get(
      'agency_engagement.engagement_assignment_reader',
    );
    try {
      $reader->readEngagementAssignments('engagement-1');
      $this->fail('Engagement reads must refuse.');
    }
    catch (EngagementRefusal $exception) {
      $this->assertSame('unavailable', $exception->reason);
    }
    $review = $this->container->get(
      'agency_engagement.time_submission_review',
    );
    try {
      $review->reviewTimeSubmission('submission-1');
      $this->fail('Time-submission review must refuse.');
    }
    catch (EngagementRefusal $exception) {
      $this->assertSame('unavailable', $exception->reason);
    }
    $snapshot = $this->container->get(
      'agency_engagement.statement_snapshot_reader',
    );
    try {
      $snapshot->readStatementSnapshot('snapshot-1');
      $this->fail('Statement-snapshot reads must refuse.');
    }
    catch (EngagementRefusal $exception) {
      $this->assertSame('unavailable', $exception->reason);
    }
  }

  /**
   * An empty install can be removed and leaves no Slice 4 types.
   */
  public function testEmptyModuleCanBeUninstalled(): void {
    $this->container->get('module_installer')->uninstall(['agency_engagement']);
    $this->assertFalse(
      $this->container
        ->get('module_handler')
        ->moduleExists('agency_engagement'),
    );
    $definitions = $this->container
      ->get('entity_type.manager')
      ->getDefinitions();
    foreach (self::TRACKED_TYPES as $type) {
      $this->assertArrayNotHasKey($type, $definitions);
    }
    $schema = $this->container->get('database')->schema();
    foreach (self::TRACKED_TYPES as $type) {
      $this->assertFalse($schema->tableExists($type));
    }
    $this->assertFalse(
      $this->container->has('agency_engagement.engagement_assignment_reader'),
    );
    $this->assertFalse(
      $this->container->has('agency_engagement.time_submission_review'),
    );
    $this->assertFalse(
      $this->container->has('agency_engagement.statement_snapshot_reader'),
    );
  }

}
