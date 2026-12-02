<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Internal exact contact lookup; never selects a fuzzy identity or writes.
 *
 * The trusted caller supplies authorization and the installed contact mapping.
 * This class does not provide a public or machine transport permission.
 */
final class ContactLookup {

  /**
   * Constructs a reader over a trusted installed contact entity type.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly string $contactType,
  ) {}

  /**
   * Returns restrictions and hints without writing or selecting a fuzzy match.
   *
   * @phpstan-impure
   */
  public function lookup(string $email): ?array {
    $key = ContactEmail::key($email);
    if ($key === '') {
      return NULL;
    }
    $storage = $this->entities->getStorage($this->contactType);
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('email_match_key', $key)->notExists('merged_into')->sort('id')->execute();
    $hints = [];
    $hint = ContactEmail::hint($key);
    if ($hint !== NULL) {
      $hintIds = $storage->getQuery()->accessCheck(FALSE)->notExists('merged_into')
        ->condition('email_merge_hint', $hint)->sort('id')->execute();
      $hints = array_map('intval', array_values(array_diff($hintIds, $ids)));
    }
    if (!$ids && !$hints) {
      return NULL;
    }
    // Entity queries see current storage; entity caches must agree with them.
    if (count($ids) === 1) {
      $storage->resetCache(array_values($ids));
    }
    $contact = count($ids) === 1 ? $storage->loadUnchanged(reset($ids)) : NULL;
    if ($contact !== NULL && !$contact instanceof ContentEntityInterface) {
      throw new \LogicException('Contact lookup requires content records.');
    }
    $dnc = $contact?->get('contact_restriction')->value === 'do_not_contact';
    $role = $contact?->get('mailbox_kind')->value === 'role';
    $linked = $contact && !$contact->get('client_user')->isEmpty();
    return [
      'contact_id' => $contact ? (int) $contact->id() : NULL,
      'do_not_contact' => $dnc,
      'role' => $role,
      'portal_linked' => $linked,
      'link_only' => $linked,
      'allow_opportunity' => $contact !== NULL && !$dnc && !$role,
      'allow_marketing' => $contact !== NULL && !$dnc && !$role,
      'merge_hint' => array_values(array_unique(array_merge(count($ids) > 1 ? array_map('intval', array_values($ids)) : [], $hints))),
    ];
  }

}
