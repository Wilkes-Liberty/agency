<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\agency\Tenant\TenantContextInterface;
use Drupal\agency_commercial_contacts\PhoneDerivation;
use Drupal\agency_commercial_contacts\PhoneReview;
use Drupal\agency_commercial_contacts\UnreadablePhones;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Database\Connection;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Operator commands for contact phone normalization and review.
 */
final class ContactPhoneCommands extends DrushCommands {

  public function __construct(
    private readonly Connection $database,
    private readonly PhoneDerivation $derivation,
    private readonly PhoneReview $review,
    private readonly TenantContextInterface $tenants,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('database'),
      $container->get('agency_commercial_contacts.phone_derivation'),
      $container->get('agency_commercial_contacts.phone_review'),
      $container->get('agency.tenant_context'),
    );
  }

  /**
   * Derives missing E.164 numbers for current contacts that can be read.
   *
   * Runs in batches of 200 contacts and records each derived number in the
   * derivation ledger, like database update 10006. Stored values and older
   * revisions are not changed. Running it again derives nothing new.
   */
  #[CLI\Command(name: 'agency:contact-phones:derive')]
  #[CLI\Usage(name: 'drush agency:contact-phones:derive', description: 'Fill in E.164 numbers that can be derived.')]
  public function derive(): int {
    $sandbox = [];
    do {
      $summary = $this->derivation->backfill($sandbox);
      if ($summary === NULL && isset($sandbox['seen'], $sandbox['total'])) {
        $this->logger()->notice(strtr('Checked @seen of @total contacts.', [
          '@seen' => (string) $sandbox['seen'],
          '@total' => (string) $sandbox['total'],
        ]));
      }
    } while (($sandbox['#finished'] ?? 1) < 1);
    $this->logger()->success((string) $summary);
    return self::EXIT_SUCCESS;
  }

  /**
   * Lists a tenant's contact phones that cannot be read.
   *
   * Counts phones that cannot be read separately from phones that can be read
   * but have no E.164 number yet. The tenant is the installation tenant
   * unless --tenant names one.
   */
  #[CLI\Command(name: 'agency:contact-phones:report')]
  #[CLI\Option(name: 'tenant', description: 'Tenant UUID. Defaults to the installation tenant.')]
  #[CLI\Option(name: 'all', description: 'Also list phones that can be derived.')]
  #[CLI\FieldLabels(labels: ['contact_uuid' => 'Contact UUID', 'phone' => 'Phone as stored', 'status' => 'Status'])]
  #[CLI\DefaultTableFields(fields: ['contact_uuid', 'phone', 'status'])]
  #[CLI\Usage(name: 'drush agency:contact-phones:report --format=csv', description: 'Export the review list as CSV.')]
  public function report(array $options = ['tenant' => self::REQ, 'all' => FALSE, 'format' => 'table']): RowsOfFields {
    if (!$this->review->ready()) {
      throw new \RuntimeException('Contact phone storage is not converted yet. Run database updates first.');
    }
    $tenant = is_string($options['tenant']) && $options['tenant'] !== '' ? $options['tenant'] : $this->tenants->tenant();
    if ($tenant === NULL || !Uuid::isValid($tenant)) {
      throw new \RuntimeException('No tenant resolved. Pass --tenant, or set the installation tenant.');
    }
    $counts = $this->review->counts($tenant);
    $this->logger()->notice(strtr('@unreadable phones cannot be read and need review. @derivable can be derived with agency:contact-phones:derive.', [
      '@unreadable' => (string) $counts[PhoneReview::UNREADABLE],
      '@derivable' => (string) $counts[PhoneReview::DERIVABLE],
    ]));
    $rows = [];
    foreach (UnreadablePhones::query($this->database, $tenant)->execute() as $row) {
      $status = $this->review->status((string) $row->phone__value);
      if ($status === PhoneReview::UNREADABLE || $options['all']) {
        $rows[] = ['contact_uuid' => $row->uuid, 'phone' => $row->phone__value, 'status' => $status];
      }
    }
    return new RowsOfFields($rows);
  }

}
