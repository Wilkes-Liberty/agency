<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Unit;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Slice 5 types stay proposed; unimplemented transitions have no action.
 *
 * Host scan at webcms b12940a3 listed zero Slice 5 classes as to-port.
 * Campaign, expense and agreement are built in this package, not migrated.
 *
 * @group agency
 */
#[Group('agency')]
final class SliceFiveTransitionTest extends TestCase {

  /**
   * Loads the published ontology contract.
   *
   * @return array<string, mixed>
   *   Decoded YAML.
   */
  private function contract(): array {
    $path = dirname(__DIR__, 3) . '/ontology/ontology.yml';
    $this->assertFileExists($path);
    $contract = Yaml::parseFile($path);
    $this->assertIsArray($contract);
    return $contract;
  }

  /**
   * Objects keyed by ontology id.
   *
   * @return array<string, array<string, mixed>>
   *   Object rows.
   */
  private function objects(): array {
    $by_id = [];
    foreach ($this->contract()['objects'] as $object) {
      $this->assertIsArray($object);
      $this->assertIsString($object['id']);
      $by_id[$object['id']] = $object;
    }
    return $by_id;
  }

  /**
   * Action ids from the published contract.
   *
   * @return list<string>
   *   Action identifiers.
   */
  private function actionIds(): array {
    $ids = [];
    foreach ($this->contract()['actions'] as $action) {
      $this->assertIsArray($action);
      $this->assertIsString($action['id']);
      $ids[] = $action['id'];
    }
    return $ids;
  }

  /**
   * Package service definition files, including test doubles.
   *
   * @return list<string>
   *   Absolute paths.
   */
  private function serviceDefinitionFiles(): array {
    $root = dirname(__DIR__, 3);
    $files = [$root . '/agency.services.yml'];
    foreach (['modules', 'tests'] as $dir) {
      $path = $root . '/' . $dir;
      if (!is_dir($path)) {
        continue;
      }
      $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator(
          $path,
          \FilesystemIterator::SKIP_DOTS,
        ),
      );
      foreach ($iterator as $file) {
        if (str_ends_with($file->getFilename(), '.services.yml')) {
          $files[] = $file->getPathname();
        }
      }
    }
    sort($files);
    return $files;
  }

  /**
   * Campaign and agreement stay proposed.
   *
   * Expense is implemented by agency_expense.
   */
  public function testSliceFiveTypesRemainProposed(): void {
    $objects = $this->objects();
    $this->assertSame('implemented', $objects['Expense']['status']);
    foreach ([
      'Campaign',
      'Agreement',
    ] as $id) {
      $this->assertArrayHasKey($id, $objects, $id);
      $this->assertSame('proposed', $objects[$id]['status'], $id);
      $this->assertSame('S5', $objects[$id]['slice'], $id);
    }
    $this->assertArrayNotHasKey('Roster', $objects);
  }

  /**
   * Pause and complete have no campaign action. Launch is the only write.
   */
  public function testCampaignPauseAndCompleteHaveNoAction(): void {
    $campaign = $this->objects()['Campaign'];
    $actions = [];
    foreach ($campaign['lifecycle']['transitions'] as $transition) {
      $actions[] = $transition['action'];
    }
    $this->assertSame(['launchCampaign', 'launchCampaign'], $actions);
    $ids = $this->actionIds();
    $this->assertContains('launchCampaign', $ids);
    $this->assertNotContains('pauseCampaign', $ids);
    $this->assertNotContains('completeCampaign', $ids);
  }

  /**
   * Approval is not reimbursement. No Agency action marks an expense paid.
   *
   * Only the payment engine's normalized outcome sets reimbursed.
   */
  public function testExpenseReimbursedHasNoAgencyAction(): void {
    $expense = $this->objects()['Expense'];
    foreach ($expense['lifecycle']['transitions'] as $transition) {
      $this->assertNotSame('reimbursed', $transition['to'], $transition['action']);
    }
    $ids = $this->actionIds();
    $this->assertContains('requestReimbursement', $ids);
    $this->assertNotContains('reimburseExpense', $ids);
    $this->assertNotContains('markExpenseReimbursed', $ids);
  }

  /**
   * Agreement lifecycle lists states and no transitions.
   */
  public function testAgreementHasEmptyTransitions(): void {
    $agreement = $this->objects()['Agreement'];
    $this->assertSame([], $agreement['lifecycle']['transitions']);
    $ids = $this->actionIds();
    $this->assertNotContains('draftAgreement', $ids);
    $this->assertNotContains('signAgreement', $ids);
    $this->assertNotContains('activateAgreement', $ids);
    $this->assertNotContains('terminateAgreement', $ids);
  }

  /**
   * Availability types and actions ship in agency_availability.
   */
  public function testAvailabilityIsImplemented(): void {
    $by_id = [];
    foreach ($this->contract()['actions'] as $action) {
      $by_id[$action['id']] = $action;
    }
    foreach (['offerAvailability', 'withdrawAvailability', 'placeHold', 'releaseHold'] as $id) {
      $this->assertSame('implemented', $by_id[$id]['status'], $id);
      $this->assertSame('S5', $by_id[$id]['slice'], $id);
    }
    $objects = $this->objects();
    foreach (['Availability', 'AvailabilityHold'] as $id) {
      $this->assertSame('implemented', $objects[$id]['status'], $id);
      $this->assertSame('existing', $objects[$id]['owning_submodule']['status'], $id);
    }
  }

  /**
   * Credential types, links and actions are implemented by one service.
   */
  public function testCredentialIsImplementedByItsOwnModule(): void {
    $objects = $this->objects();
    foreach (['Credential', 'CredentialVerification'] as $id) {
      $this->assertSame('implemented', $objects[$id]['status'], $id);
      $this->assertSame('agency_credential', $objects[$id]['owning_submodule']['name']);
    }
    foreach ($this->contract()['actions'] as $action) {
      if (in_array($action['target_type'], ['Credential', 'CredentialVerification'], TRUE)) {
        $this->assertSame('implemented', $action['status'], $action['id']);
        $this->assertSame('agency_credential.commands', $action['owning_service'] ?? NULL, $action['id']);
      }
    }
    $module = dirname(__DIR__, 3) . '/modules/agency_workforce/modules/agency_credential';
    $this->assertFileExists($module . '/agency_credential.services.yml');
    $this->assertFileDoesNotExist($module . '/agency_credential.routing.yml');
  }

  /**
   * Expired is terminal; renewal from it links a successor, not a transition.
   */
  public function testCredentialRenewalLeavesExpiredTerminal(): void {
    $credential = $this->objects()['Credential'];
    $states = array_column($credential['lifecycle']['states'], NULL, 'id');
    $this->assertTrue($states['expired']['terminal']);
    $this->assertStringContainsString('supersedes', $states['expired']['notes'] ?? '');
    foreach ($credential['lifecycle']['transitions'] as $transition) {
      $this->assertNotSame('expired', $transition['from'], $transition['action']);
    }
    $criteria = [];
    foreach ($this->contract()['actions'] as $action) {
      if (in_array($action['id'], ['submitCredential', 'renewCredential'], TRUE)) {
        foreach ($action['submission_criteria'] ?? [] as $criterion) {
          $criteria[$action['id']][$criterion['id']] = $criterion['denial_reason'];
        }
      }
    }
    foreach (['submitCredential', 'renewCredential'] as $id) {
      $this->assertSame(
        'authoritative_reference_required',
        $criteria[$id]['kind_allows_evidence_form'] ?? NULL,
        $id,
      );
    }
  }

  /**
   * Credential and availability have no submodule at the package root.
   *
   * Both live under agency_workforce.
   */
  public function testCredentialAvailabilityRosterModulesAreAbsent(): void {
    $root = dirname(__DIR__, 3) . '/modules';
    foreach ([
      'agency_credential',
      'agency_availability',
    ] as $module) {
      $this->assertFalse(is_dir($root . '/' . $module), $module);
      $this->assertFalse(
        file_exists($root . '/' . $module . '/' . $module . '.info.yml'),
        $module,
      );
    }
  }

  /**
   * Proposed Slice 5 write ids that no module may register yet.
   *
   * Campaign registers storage and its named action without flipping YAML
   * status, so its ids are not needles. Agreement has no action.
   *
   * @return list<string>
   *   Action identifiers.
   */
  private function unregisteredSliceFiveWrites(): array {
    $registered_while_proposed = ['Campaign', 'Agreement'];
    $needles = [];
    foreach ($this->contract()['actions'] as $action) {
      if (($action['slice'] ?? NULL) !== 'S5' || $action['status'] !== 'proposed') {
        continue;
      }
      if (in_array($action['target_type'], $registered_while_proposed, TRUE)) {
        continue;
      }
      $needles[] = $action['id'];
    }
    return $needles;
  }

  /**
   * Service YAML omits unregistered Slice 5 writes.
   */
  public function testPackageServicesOmitUnregisteredSliceFiveWrites(): void {
    $needles = $this->unregisteredSliceFiveWrites();
    $files = $this->serviceDefinitionFiles();
    $this->assertNotEmpty($files);
    foreach ($files as $path) {
      $contents = file_get_contents($path);
      $this->assertNotFalse($contents, $path);
      foreach ($needles as $needle) {
        $this->assertStringNotContainsString($needle, $contents, $path);
      }
    }
  }

  /**
   * Production routing, permissions, info, install and PHP omit those ids.
   *
   * Ontology YAML may still name proposed actions.
   * Tests and docs may mention the ids as absence proofs.
   */
  public function testPackageSurfaceOmitsUnregisteredSliceFiveIds(): void {
    $needles = $this->unregisteredSliceFiveWrites();
    $root = dirname(__DIR__, 3);
    $skip = [
      $root . '/ontology',
      $root . '/docs',
      $root . '/changelog.d',
    ];
    $suffixes = [
      '.yml',
      '.yaml',
      '.install',
      '.module',
      '.php',
    ];
    $files = [];
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator(
        $root,
        \FilesystemIterator::SKIP_DOTS,
      ),
    );
    foreach ($iterator as $file) {
      if (!$file->isFile()) {
        continue;
      }
      $path = $file->getPathname();
      if (str_contains($path, '/tests/') || str_contains($path, '/.git/')) {
        continue;
      }
      foreach ($skip as $prefix) {
        if (str_starts_with($path, $prefix . '/')) {
          continue 2;
        }
      }
      $match = FALSE;
      foreach ($suffixes as $suffix) {
        if (str_ends_with($path, $suffix)) {
          $match = TRUE;
          break;
        }
      }
      if (!$match) {
        continue;
      }
      $files[] = $path;
    }
    sort($files);
    $this->assertNotEmpty($files);
    foreach ($files as $path) {
      $contents = file_get_contents($path);
      $this->assertNotFalse($contents, $path);
      foreach ($needles as $needle) {
        $this->assertStringNotContainsString($needle, $contents, $path);
      }
    }
  }

  /**
   * Every implemented Slice 5 permission id is a permission a module defines.
   *
   * Failure mode: the ontology names a dotted id while the module checks a
   * different string, so the contract no longer says which grant an action
   * needs.
   */
  public function testImplementedPermissionIdsAreDefinedPermissions(): void {
    $root = dirname(__DIR__, 3);
    $defined = [];
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/modules'));
    foreach ($files as $file) {
      if (str_ends_with($file->getFilename(), '.permissions.yml')) {
        $defined += Yaml::parseFile($file->getPathname()) ?? [];
      }
    }
    $checked = 0;
    foreach ($this->contract()['actions'] as $action) {
      if (($action['slice'] ?? NULL) !== 'S5' || $action['status'] !== 'implemented'
        || !in_array($action['permission']['kind'], ['drupal_permission', 'maintenance_permission'], TRUE)) {
        continue;
      }
      $this->assertArrayHasKey($action['permission']['id'], $defined, $action['id']);
      $this->assertDoesNotMatchRegularExpression('/^agency_[a-z_]+\./', $action['permission']['id'], $action['id']);
      $checked++;
    }
    $this->assertGreaterThan(20, $checked);
  }

  /**
   * Roster is not a stored container. Roster actions target participation.
   */
  public function testRosterHasNoContainerType(): void {
    $this->assertArrayNotHasKey('Roster', $this->objects());
    foreach ($this->contract()['actions'] as $action) {
      if (stripos($action['id'], 'roster') !== FALSE) {
        $this->assertSame('RosterParticipation', $action['target_type'], $action['id']);
      }
    }
  }

  /**
   * Roster participation and its four actions are implemented together.
   */
  public function testRosterParticipationIsImplemented(): void {
    $objects = $this->objects();
    $this->assertSame('implemented', $objects['RosterParticipation']['status']);
    $this->assertSame('agency_roster', $objects['RosterParticipation']['owning_submodule']['name']);
    $by_id = [];
    foreach ($this->contract()['actions'] as $action) {
      $by_id[$action['id']] = $action;
    }
    foreach ([
      'joinRoster',
      'pauseParticipation',
      'resumeParticipation',
      'departRoster',
    ] as $id) {
      $this->assertSame('implemented', $by_id[$id]['status'], $id);
      $this->assertSame('coordinate agency roster', $by_id[$id]['permission']['id'], $id);
    }
  }

}
