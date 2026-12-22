<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency\Tenant\TenantSourceInterface;
use Drupal\Core\Database\Connection;

/**
 * Lists the tenants named by stored commercial contacts.
 */
final class ContactTenantSource implements TenantSourceInterface {

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function tenants(int $limit): array {
    if ($limit < 1 || !$this->database->schema()->tableExists('agency_commercial_contact')) {
      return [];
    }
    $query = $this->database->select('agency_commercial_contact', 'c');
    $query->addField('c', 'tenant_uuid');
    $query->isNotNull('c.tenant_uuid')->distinct()->range(0, $limit);
    return array_values(array_map('strval', $query->execute()->fetchCol()));
  }

}
