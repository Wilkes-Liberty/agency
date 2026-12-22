<?php

declare(strict_types=1);

namespace Drupal\Tests\agency\Kernel\DataSubject;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_data_subject\CommercialContactSubjects;
use Drupal\agency_data_subject\DataSubjectOperations;
use Drupal\agency_data_subject\DataSubjectReceipts;
use Drupal\agency_data_subject\Exception\DataSubjectRefusal;
use Drupal\agency_data_subject\LegalHoldInterface;
use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Data-subject locate, export and erase for commercial contacts.
 *
 * Failures: a past revision is missed, another tenant's contact is found or
 * changed, a dry run writes, erasure leaves a value in a revision or the
 * derived-phone ledger, a hold is ignored or a failing hold check lets
 * erasure through, a receipt or audit entry holds a personal value, or an
 * operator without the permission gets a result.
 *
 * @group agency
 */
#[Group('agency')]
#[RunTestsInSeparateProcesses]
final class DataSubjectOperationsTest extends KernelTestBase {

  /**
   * Tenant under test.
   */
  private const TENANT = '10000000-0000-4000-8000-000000000001';

  /**
   * A different tenant holding the same person.
   */
  private const OTHER_TENANT = '10000000-0000-4000-8000-000000000002';

  /**
   * Personal values seeded into fixtures; none may reach a receipt.
   */
  private const PERSONAL = [
    'Person@Example.com',
    'person@example.com',
    'new.address@example.org',
    'Pat Example',
    'Pat Q. Example',
    '(202) 555-0143',
    '2025550143',
    '+12025550143',
    '+12025550188',
    '1 Synthetic Way',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'options',
    'telephone',
    'address',
    'key',
    'encrypt',
    'audit_chain',
    'agency',
    'agency_migrate',
    'agency_workforce',
    'agency_organization',
    'agency_commercial',
    'agency_commercial_contacts',
    'agency_data_subject',
  ];

  /**
   * Audit Chain entries appended during the test.
   *
   * @var list<array{channel: string, operation: string, metadata: array}>
   */
  private array $chained = [];

  /**
   * Operator holding the data-subject permission.
   */
  private UserInterface $operator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('agency_organization');
    $this->installEntitySchema('agency_commercial_contact');
    $this->installSchema('agency_commercial_contacts', [PhoneDerivation::TABLE]);
    $this->installSchema('agency_data_subject', [DataSubjectReceipts::TABLE]);
    $this->installConfig(['agency_commercial', 'agency_data_subject']);
    $logger = $this->createMock(AuditChainLoggerInterface::class);
    $logger->method('logKeyed')->willReturnCallback(function (string $channel, string $operation, array $metadata): void {
      $this->chained[] = ['channel' => $channel, 'operation' => $operation, 'metadata' => $metadata];
    });
    $this->container->set('audit_chain.logger', $logger);
    User::create(['name' => 'reserved', 'status' => 1])->save();
    Role::create([
      'id' => 'privacy_operator',
      'label' => 'Privacy operator',
      'permissions' => [DataSubjectOperations::PERMISSION],
    ])->save();
    $this->operator = User::create(['name' => 'privacy', 'status' => 1, 'roles' => ['privacy_operator']]);
    $this->operator->save();
    $this->container->get('current_user')->setAccount($this->operator);

    // Contact 1 changed its email; the old address lives only in revision 10.
    $this->contact(1, self::TENANT, [
      10 => ['email' => 'Person@Example.com', 'phone' => '(202) 555-0143', 'label' => 'Pat Example'],
      11 => [
        'email' => 'new.address@example.org',
        'phone' => '+1 202 555 0188',
        'e164' => '+12025550188',
        'label' => 'Pat Q. Example',
      ],
    ]);
    $this->database()->insert(PhoneDerivation::TABLE)->fields([
      'id' => 1,
      'revision_id' => 11,
      'e164' => '+12025550188',
      'derived' => 1,
    ])->execute();
    // Same person in another tenant.
    $this->contact(2, self::OTHER_TENANT, [
      20 => ['email' => 'person@example.com', 'phone' => '(202) 555-0143', 'label' => 'Pat Example'],
    ]);
    // An unrelated contact in the same tenant.
    $this->contact(3, self::TENANT, [
      30 => ['email' => 'someone.else@example.net', 'phone' => '+1 415 555 0100', 'label' => 'Unrelated'],
    ]);
  }

  /**
   * Locate finds current and past rows, follows merges, and returns no values.
   */
  public function testLocateAcrossRevisionsAndMerges(): void {
    $operations = $this->operations();
    $result = $operations->locate($operations->request(self::TENANT, ' PERSON@example.COM ', NULL, 'DSAR-0001'));
    $this->assertSame('completed', $result['outcome']);
    $this->assertSame([1], array_column($result['located'], 'id'));
    $this->assertSame([10], $result['located'][0]['revision_ids']);
    $this->assertSame(['email'], $result['located'][0]['matched_on']);
    $this->assertNoPersonalValues($result);

    // A national-format phone with no stored E.164 is read with the region.
    $result = $operations->locate($operations->request(self::TENANT, NULL, '+1 (202) 555-0143'));
    $this->assertSame([1], array_column($result['located'], 'id'));
    $this->assertSame([10], $result['located'][0]['revision_ids']);
    // The derived-phone ledger also matches.
    $result = $operations->locate($operations->request(self::TENANT, NULL, '202-555-0188'));
    $this->assertSame([1], array_column($result['located'], 'id'));
    $this->assertSame([11], $result['located'][0]['revision_ids']);

    // A person contact merged into the located one is included.
    $this->contact(
      4,
      self::TENANT,
      [40 => ['email' => 'alias@example.com', 'label' => 'Pat Example']],
      ['merged_into_id' => 1, 'merged_into_kind' => 'person'],
    );
    $result = $operations->locate($operations->request(self::TENANT, 'person@example.com', NULL));
    $this->assertSame([1, 4], array_column($result['located'], 'id'));
    $this->assertSame(['merge'], $result['located'][1]['matched_on']);
  }

  /**
   * Scanning continues past one batch of stored phones.
   */
  public function testPhoneScanCrossesBatches(): void {
    $base = 100;
    for ($i = 0; $i < CommercialContactSubjects::BATCH_SIZE + 5; $i++) {
      $this->contact($base + $i, self::TENANT, [($base + $i) * 10 => ['phone' => '+1 415 555 0100', 'label' => 'Bulk']]);
    }
    $last = $base + CommercialContactSubjects::BATCH_SIZE + 5;
    $this->contact($last, self::TENANT, [$last * 10 => ['phone' => '202.555.0199', 'label' => 'Late']]);
    $operations = $this->operations();
    $result = $operations->locate($operations->request(self::TENANT, NULL, '+12025550199'));
    $this->assertSame([$last], array_column($result['located'], 'id'));
  }

  /**
   * Export lists every revision's personal values and flags the matches.
   */
  public function testExportShape(): void {
    $operations = $this->operations();
    $export = $operations->export($operations->request(self::TENANT, 'person@example.com', NULL, 'DSAR-0002'));
    $this->assertSame(DataSubjectOperations::EXPORT_FORMAT, $export['format']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT/', $export['generated_at']);
    $this->assertCount(1, $export['records']);
    $record = $export['records'][0];
    $this->assertSame('agency_commercial_contact', $record['entity_type']);
    $this->assertSame(1, $record['id']);
    $this->assertSame([10, 11], array_column($record['revisions'], 'revision_id'));
    $this->assertSame([TRUE, FALSE], array_column($record['revisions'], 'matched'));
    $this->assertSame([FALSE, TRUE], array_column($record['revisions'], 'current'));
    $first = $record['revisions'][0]['fields'];
    $this->assertSame('Person@Example.com', $first['email']);
    $this->assertSame('Pat Example', $first['label']);
    $this->assertSame('(202) 555-0143', $first['phone']['value']);
    $this->assertSame('1 Synthetic Way', $first['address']['address_line1']);
    $this->assertSame('Example Org', $first['organization_name']);
    $this->assertSame([['revision_id' => 11, 'e164' => '+12025550188']], $record['derived_phone_numbers']);
    $this->assertContains('recruiting_applications', $export['not_covered']);
    // The export's receipt holds no values.
    $receipt = $this->container->get('agency_data_subject.receipts')->load($export['receipt_id']);
    $this->assertSame('export', $receipt['operation']);
    $this->assertSame('DSAR-0002', $receipt['request_reference']);
    $this->assertNoPersonalValues($receipt);
  }

  /**
   * A dry run changes nothing; execution redacts current and past rows.
   */
  public function testEraseDryRunThenExecute(): void {
    $operations = $this->operations();
    $request = $operations->request(self::TENANT, 'person@example.com', NULL, 'DSAR-0003');
    $before = $this->rows(1);
    $plan = $operations->erase($request, FALSE);
    $this->assertSame('dry_run', $plan['mode']);
    $this->assertSame('would_erase', $plan['located'][0]['status']);
    $this->assertSame([10, 11], $plan['located'][0]['revision_ids']);
    $this->assertSame(1, $plan['located'][0]['ledger_rows']);
    $this->assertSame($before, $this->rows(1));
    $this->assertSame([11 => '+12025550188'], PhoneDerivation::derived($this->database(), 1));

    $contact = $this->container->get('entity_type.manager')->getStorage('agency_commercial_contact')->load(1);
    $this->assertSame('Pat Q. Example', $contact->label());

    $done = $operations->erase($request, TRUE);
    $this->assertSame('execute', $done['mode']);
    $this->assertSame('completed', $done['outcome']);
    $this->assertSame('erased', $done['located'][0]['status']);
    $this->assertContains('email', $done['located'][0]['fields']);
    $this->assertContains('revision_log_message', $done['located'][0]['fields']);
    $this->assertNoPersonalValues($done);

    $current = $this->database()->select('agency_commercial_contact', 'c')->fields('c')->condition('id', 1)->execute()->fetchAssoc();
    $this->assertSame(CommercialContactSubjects::REDACTED_LABEL, $current['label']);
    $columns = [
      'email',
      'email_original',
      'email_match_key',
      'phone__value',
      'phone__e164',
      'address__address_line1',
      'address__given_name',
    ];
    foreach ($columns as $column) {
      $this->assertNull($current[$column], $column);
    }
    // Business and reference values survive.
    $this->assertSame(self::TENANT, $current['tenant_uuid']);
    $this->assertSame('Example Org', $current['organization_name']);
    $this->assertSame('do_not_contact', $current['contact_restriction']);
    $this->assertSame('00000000-0000-4000-8000-000000000001', $current['uuid']);
    foreach ($this->database()->select('agency_commercial_contact_revision', 'r')->fields('r')->condition('id', 1)->execute()->fetchAll(FetchAs::Associative) as $revision) {
      $this->assertSame(CommercialContactSubjects::REDACTED_LABEL, $revision['label']);
      $this->assertNull($revision['email']);
      $this->assertNull($revision['phone__value']);
      $this->assertNull($revision['revision_log_message']);
      $this->assertSame('Example Org', $revision['organization_name']);
    }
    $this->assertSame([], PhoneDerivation::derived($this->database(), 1));
    // Cached copies are cleared.
    $contact = $this->container->get('entity_type.manager')->getStorage('agency_commercial_contact')->load(1);
    $this->assertSame(CommercialContactSubjects::REDACTED_LABEL, $contact->label());
    // The person can no longer be found, and the unrelated contact is intact.
    $this->assertSame('none_found', $operations->locate($request)['outcome']);
    $this->assertSame('someone.else@example.net', $this->rows(3)[0]['email']);
  }

  /**
   * Holds keep contacts and a failing hold check refuses everything.
   */
  public function testLegalHoldBlocksErasure(): void {
    $this->contact(5, self::TENANT, [50 => ['email' => 'person@example.com', 'label' => 'Pat Example']]);
    $this->config('agency_data_subject.settings')->set('legal_holds', [
      [
        'tenant_uuid' => self::TENANT,
        'contact_uuid' => '00000000-0000-4000-8000-000000000005',
        'reference' => 'MATTER-7',
        'expires' => 0,
      ],
      [
        'tenant_uuid' => self::TENANT,
        'contact_uuid' => '00000000-0000-4000-8000-000000000001',
        'reference' => 'EXPIRED',
        'expires' => 1,
      ],
    ])->save();
    $operations = $this->operations();
    $request = $operations->request(self::TENANT, 'person@example.com', NULL);
    $result = $operations->erase($request, TRUE);
    $this->assertSame('partial', $result['outcome']);
    $statuses = array_column($result['located'], 'status', 'id');
    $this->assertSame([1 => 'erased', 5 => 'held'], $statuses);
    $this->assertSame(['MATTER-7'], $result['located'][1]['holds']);
    $this->assertSame('person@example.com', $this->rows(5)[0]['email']);

    // A tenant-wide hold keeps every contact.
    $this->config('agency_data_subject.settings')->set('legal_holds', [
      ['tenant_uuid' => self::TENANT, 'contact_uuid' => '', 'reference' => 'LITIGATION', 'expires' => 0],
    ])->save();
    $result = $operations->erase($request, TRUE);
    $this->assertSame('refused', $result['outcome']);
    $this->assertSame('person@example.com', $this->rows(5)[0]['email']);

    // A malformed hold fails closed for dry runs and execution.
    $this->config('agency_data_subject.settings')->set('legal_holds', [
      ['tenant_uuid' => 'not-a-uuid', 'contact_uuid' => '', 'reference' => 'X', 'expires' => 0],
    ])->save();
    foreach ([FALSE, TRUE] as $execute) {
      try {
        $operations->erase($request, $execute);
        $this->fail('An unreadable hold must refuse erasure.');
      }
      catch (DataSubjectRefusal $refusal) {
        $this->assertSame('legal_hold_unavailable', $refusal->getMessage());
      }
    }
    $this->assertSame('person@example.com', $this->rows(5)[0]['email']);

    // A replaced hold service that throws also refuses, leaving no changes.
    $this->config('agency_data_subject.settings')->set('legal_holds', [])->save();
    $this->contact(6, self::TENANT, [60 => ['email' => 'person@example.com', 'label' => 'Pat Example']]);
    $failing = $this->createStub(LegalHoldInterface::class);
    $failing->method('holds')->willThrowException(new \RuntimeException('records system offline'));
    $this->container->set('agency_data_subject.legal_holds', $failing);
    $this->container->set('agency_data_subject.operations', NULL);
    $operations = $this->operations();
    try {
      $operations->erase($request, TRUE);
      $this->fail('A failing hold check must refuse erasure.');
    }
    catch (DataSubjectRefusal $refusal) {
      $this->assertSame('legal_hold_unavailable', $refusal->getMessage());
    }
    $this->assertSame('person@example.com', $this->rows(6)[0]['email']);
    $refused = $this->database()->select(DataSubjectReceipts::TABLE, 'r')->fields('r', ['outcome', 'reason'])
      ->condition('reason', 'legal_hold_unavailable')->execute()->fetchAll(FetchAs::Associative);
    $this->assertCount(3, $refused);
  }

  /**
   * A hold on one contact keeps every contact merged with it.
   */
  public function testHoldCoversMergedContacts(): void {
    $this->contact(
      7,
      self::TENANT,
      [70 => ['email' => 'alias@example.com', 'label' => 'Pat Example']],
      ['merged_into_id' => 1, 'merged_into_kind' => 'person'],
    );
    $this->config('agency_data_subject.settings')->set('legal_holds', [
      [
        'tenant_uuid' => self::TENANT,
        'contact_uuid' => '00000000-0000-4000-8000-000000000007',
        'reference' => 'MATTER-9',
        'expires' => 0,
      ],
    ])->save();
    $operations = $this->operations();
    $result = $operations->erase($operations->request(self::TENANT, 'person@example.com', NULL), TRUE);
    $this->assertSame('refused', $result['outcome']);
    $this->assertSame([1 => 'held', 7 => 'held'], array_column($result['located'], 'status', 'id'));
    $this->assertSame(['MATTER-9'], $result['located'][0]['holds']);
    $this->assertSame('Person@Example.com', $this->revision(10)['email']);

    // A hold reference that is not an opaque reference fails closed.
    $this->config('agency_data_subject.settings')->set('legal_holds', [
      ['tenant_uuid' => self::TENANT, 'contact_uuid' => '', 'reference' => 'Pat Example', 'expires' => 0],
    ])->save();
    $this->expectException(DataSubjectRefusal::class);
    $this->expectExceptionMessage('legal_hold_unavailable');
    $operations->erase($operations->request(self::TENANT, 'person@example.com', NULL), FALSE);
  }

  /**
   * Stored addresses with stray whitespace or another normalization match.
   */
  public function testEmailMatchingNormalizesStoredValues(): void {
    $this->contact(8, self::TENANT, [80 => ['email' => "  PERSON@example.COM\n", 'label' => 'Pat Example']]);
    $this->contact(9, self::TENANT, [90 => ['email' => "Ze\u{0301}lie@example.com\u{00A0}", 'label' => 'Zelie']]);
    $operations = $this->operations();
    $located = $operations->locate($operations->request(self::TENANT, 'person@example.com', NULL));
    $this->assertSame([1, 8], array_column($located['located'], 'id'));
    $located = $operations->locate($operations->request(self::TENANT, "z\u{00E9}lie@example.com", NULL));
    $this->assertSame([9], array_column($located['located'], 'id'));
  }

  /**
   * A storage failure refuses with a fixed reason that holds no identifier.
   */
  public function testStorageFailureDoesNotExposeIdentifiers(): void {
    $operations = $this->operations();
    $request = $operations->request(self::TENANT, 'person@example.com', '(202) 555-0143');
    $this->database()->schema()->dropTable('agency_commercial_contact_revision');
    foreach (['locate', 'export'] as $operation) {
      try {
        $operations->$operation($request);
        $this->fail('A storage failure must refuse.');
      }
      catch (DataSubjectRefusal $refusal) {
        $this->assertSame('storage_unavailable', $refusal->getMessage());
        $this->assertNull($refusal->getPrevious());
      }
    }
    $reasons = $this->database()->select(DataSubjectReceipts::TABLE, 'r')->fields('r', ['reason'])
      ->execute()->fetchCol();
    $this->assertSame(['storage_unavailable', 'storage_unavailable'], $reasons);
  }

  /**
   * No receipt or Audit Chain entry contains a personal value.
   */
  public function testReceiptsHoldNoPersonalData(): void {
    $operations = $this->operations();
    $request = $operations->request(self::TENANT, 'Person@Example.com', '(202) 555-0143', 'DSAR-0004');
    $located = $operations->locate($request);
    $exported = $operations->export($request);
    $preview = $operations->erase($request, FALSE);
    $result = $operations->erase($request, TRUE);
    // Calls may share a timestamp. Match each receipt to its returned UUID.
    $expected = [
      $located['receipt_id'] => ['locate', 'read'],
      $exported['receipt_id'] => ['export', 'read'],
      $preview['receipt_id'] => ['erase', 'dry_run'],
      $result['receipt_id'] => ['erase', 'execute'],
    ];
    $rows = $this->database()->select(DataSubjectReceipts::TABLE, 'r')->fields('r')->execute()->fetchAll(FetchAs::Associative);
    $this->assertCount(4, $rows);
    foreach ($rows as $row) {
      $this->assertSame($expected[$row['id']] ?? NULL, [$row['operation'], $row['mode']]);
      $this->assertSame(self::TENANT, $row['tenant_uuid']);
      $this->assertSame((int) $this->operator->id(), (int) $row['actor_uid']);
      $this->assertSame('email,phone', $row['identifier_kinds']);
      $this->assertNotNull($row['chained']);
      $this->assertNoPersonalValues($row);
    }
    $this->assertSame([10, 11], $result['located'][0]['revision_ids']);
    $this->assertCount(4, $this->chained);
    foreach ($this->chained as $entry) {
      $this->assertSame(DataSubjectReceipts::CHANNEL, $entry['channel']);
      $this->assertSame(['receipt_id', 'mode', 'outcome', 'tenant_uuid', 'record_count'], array_keys($entry['metadata']));
      $this->assertNoPersonalValues($entry);
    }

    // A request reference may not carry the identifiers.
    foreach (['person@example.com', '2025550143', 'ref-202-555-0143'] as $reference) {
      try {
        $operations->request(self::TENANT, 'person@example.com', '2025550143', $reference);
        $this->fail('A reference holding an identifier must be refused.');
      }
      catch (DataSubjectRefusal $refusal) {
        $this->assertSame('reference_invalid', $refusal->getMessage());
      }
    }
  }

  /**
   * Another tenant's copy of the person is neither found nor changed.
   */
  public function testTenantIsolation(): void {
    $operations = $this->operations();
    $located = $operations->locate($operations->request(self::TENANT, 'person@example.com', '(202) 555-0143'));
    $this->assertSame([1], array_column($located['located'], 'id'));
    $other = $this->rows(2);
    $operations->erase($operations->request(self::TENANT, 'person@example.com', '(202) 555-0143'), TRUE);
    $this->assertSame($other, $this->rows(2));
    $located = $operations->locate($operations->request(self::OTHER_TENANT, 'person@example.com', NULL));
    $this->assertSame([2], array_column($located['located'], 'id'));
    try {
      $operations->request('not-a-tenant', 'person@example.com', NULL);
      $this->fail('A malformed tenant must be refused.');
    }
    catch (DataSubjectRefusal $refusal) {
      $this->assertSame('tenant_invalid', $refusal->getMessage());
    }
  }

  /**
   * Operators without an explicit grant, anonymous and user 1 are refused.
   */
  public function testPermissionDenied(): void {
    $plain = User::create(['name' => 'plain', 'status' => 1]);
    $plain->save();
    Role::create(['id' => 'site_admin', 'label' => 'Site admin', 'is_admin' => TRUE])->save();
    $admin = User::create(['name' => 'admin', 'status' => 1, 'roles' => ['site_admin']]);
    $admin->save();
    $this->assertTrue($admin->hasPermission(DataSubjectOperations::PERMISSION));
    $root = User::load(1);
    $this->assertInstanceOf(UserInterface::class, $root);
    $operations = $this->operations();
    $request = $operations->request(self::TENANT, 'person@example.com', NULL);
    foreach ([$plain, $admin, new AnonymousUserSession(), $root] as $account) {
      $this->container->get('current_user')->setAccount($account);
      foreach (['locate', 'export', 'erase'] as $operation) {
        try {
          $operation === 'erase' ? $operations->erase($request, TRUE) : $operations->$operation($request);
          $this->fail($operation . ' must be refused.');
        }
        catch (DataSubjectRefusal $refusal) {
          $this->assertSame('forbidden', $refusal->getMessage());
        }
      }
    }
    $this->assertSame(0, (int) $this->database()->select(DataSubjectReceipts::TABLE)->countQuery()->execute()->fetchField());
    $this->assertSame('Person@Example.com', $this->revision(10)['email']);
  }

  /**
   * The Drush commands run as a named operator and refuse anyone else.
   */
  public function testCommandsRequireNamedOperator(): void {
    $commands = $this->container->get('agency_data_subject.commands');
    $options = [
      'tenant' => self::TENANT,
      'email' => 'person@example.com',
      'phone' => '',
      'reference' => '',
      'operator' => '',
    ];
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    foreach (['', '1', 'abc', '999'] as $operator) {
      ob_start();
      $status = $commands->locate(['operator' => $operator] + $options);
      $output = json_decode((string) ob_get_clean(), TRUE);
      $this->assertSame(1, $status);
      $this->assertSame(['refused' => 'forbidden'], $output);
    }
    ob_start();
    $status = $commands->erase(['operator' => (string) $this->operator->id()] + $options);
    $output = json_decode((string) ob_get_clean(), TRUE);
    $this->assertSame(0, $status);
    $this->assertSame('dry_run', $output['mode']);
    $this->assertSame('Person@Example.com', $this->revision(10)['email']);
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
  }

  /**
   * Inserts a contact with current and revision rows, bypassing the writer.
   *
   * @param int $id
   *   Contact ID.
   * @param string $tenant
   *   Tenant UUID.
   * @param array<int, array<string, string>> $revisions
   *   Values keyed by revision ID; the last is current.
   * @param array<string, mixed> $extra
   *   Extra current-row columns.
   */
  private function contact(int $id, string $tenant, array $revisions, array $extra = []): void {
    $current = array_key_last($revisions);
    $row = fn(array $values, bool $isCurrent): array => [
      'id' => $id,
      'revision_id' => array_search($values, $revisions, TRUE),
      'label' => $values['label'],
      'tenant_uuid' => $tenant,
      'email' => $values['email'] ?? NULL,
      'email_match_key' => isset($values['email']) ? mb_strtolower($values['email']) : NULL,
      'phone__value' => $values['phone'] ?? NULL,
      'phone__e164' => $values['e164'] ?? NULL,
      'address__country_code' => 'US',
      'address__given_name' => 'Pat',
      'address__address_line1' => '1 Synthetic Way',
      'organization_name' => 'Example Org',
      'contact_restriction' => 'do_not_contact',
      'mailbox_kind' => 'person',
      'source' => 'manual',
    ];
    $this->database()->insert('agency_commercial_contact')->fields($row($revisions[$current], TRUE) + [
      'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
    ] + $extra)->execute();
    foreach ($revisions as $values) {
      $this->database()->insert('agency_commercial_contact_revision')->fields($row($values, FALSE) + [
        'revision_log_message' => 'Updated by ' . $values['label'],
      ])->execute();
    }
  }

  /**
   * Returns the current row of one contact.
   *
   * @return list<array<string, mixed>>
   *   Current and revision rows.
   */
  private function rows(int $id): array {
    $rows = [$this->database()->select('agency_commercial_contact', 'c')->fields('c')->condition('id', $id)->execute()->fetchAssoc()];
    foreach ($this->database()->select('agency_commercial_contact_revision', 'r')->fields('r')->condition('id', $id)->orderBy('revision_id')->execute()->fetchAll(FetchAs::Associative) as $revision) {
      $rows[] = $revision;
    }
    return $rows;
  }

  /**
   * Returns one revision row.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function revision(int $revision): array {
    return $this->database()->select('agency_commercial_contact_revision', 'r')->fields('r')->condition('revision_id', $revision)->execute()->fetchAssoc();
  }

  /**
   * Asserts that a value contains none of the seeded personal values.
   */
  private function assertNoPersonalValues(mixed $value): void {
    $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    foreach (self::PERSONAL as $personal) {
      $this->assertStringNotContainsStringIgnoringCase($personal, $encoded);
    }
  }

  /**
   * Returns the operations service.
   */
  private function operations(): DataSubjectOperations {
    return $this->container->get('agency_data_subject.operations');
  }

  /**
   * Returns the database connection.
   */
  private function database(): Connection {
    return $this->container->get('database');
  }

}
