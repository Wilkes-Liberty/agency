<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

/**
 * Storage-free ownership plus current billing evidence for collection reads.
 *
 * Not a paid mutation, provider intent, engine dispatch or receipt allocation.
 * Ownership deny wins so billing existence is not disclosed. Missing billing
 * after an allow is unavailable.
 */
final class PaymentCollectionPolicy {

  /**
   * Ownership evaluator reused before any billing probe.
   */
  public function __construct(
    private readonly PaymentReadPolicy $read = new PaymentReadPolicy(),
  ) {}

  /**
   * Binds token UID, ownership and current billing-collection evidence.
   *
   * @param array<string, mixed> $facts
   *   Adapter facts for PaymentReadPolicy plus optional billing_collection.
   *
   * @return string
   *   allow, deny or unavailable.
   */
  public function evaluateDelegated(array $facts): string {
    $ownership = $this->read->evaluateDelegated($facts);
    if ($ownership !== PaymentReadPolicy::ALLOW) {
      return $ownership;
    }
    $billing = $facts['billing_collection'] ?? NULL;
    if ($billing === PaymentReadPolicy::ALLOW
      || $billing === PaymentReadPolicy::DENY
      || $billing === PaymentReadPolicy::UNAVAILABLE) {
      return $billing;
    }
    return PaymentReadPolicy::UNAVAILABLE;
  }

}
