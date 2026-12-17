<?php

declare(strict_types=1);

namespace Drupal\agency_staff\Identity;

use Drupal\agency\Identity\PersonBindingInterface;
use Drupal\agency_staff\Storage\DomainStore;
use Drupal\Component\Uuid\Uuid;

/**
 * Resolves the fresh, exactly bound principal to an existing person.
 */
final class BoundPersonBinding implements PersonBindingInterface {

  public function __construct(
    private readonly IdentityProviderInterface $identity,
    private readonly DomainStore $store,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function currentPerson(): ?string {
    $principal = $this->identity->current();
    if (!$principal || !$principal->active) {
      return NULL;
    }
    $binding = $this->store->find('agency_principal', ['principal_key' => $principal->key()]);
    if (!$binding || $binding->scalar('status') !== 'active'
      || $binding->scalar('issuer') !== $principal->issuer
      || $binding->scalar('subject') !== $principal->subject) {
      return NULL;
    }
    $person = $binding->scalar('person_uuid');
    if (!Uuid::isValid($person) || !$this->store->find('agency_person', ['uuid' => $person])) {
      return NULL;
    }
    return $person;
  }

}
