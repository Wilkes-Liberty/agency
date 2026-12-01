<?php

declare(strict_types=1);

namespace Drupal\agency_workforce\SignedDocument;

/**
 * Mapping states for the signed-document attach flow.
 */
class DocumentState {

  public const PENDING = 'pending';

  public const NOTIFIED = 'notified';

  public const SCANNING = 'scanning';

  public const VERIFIED = 'verified';

  public const ATTACHING = 'attaching';

  public const ATTACHED = 'attached';

  public const FAILED = 'failed';

  public const DEAD = 'dead';

  public const REVOKED = 'revoked';

  /**
   * States that still occupy the one-open-mapping slot.
   */
  public const NON_TERMINAL = [
    self::PENDING,
    self::NOTIFIED,
    self::SCANNING,
    self::VERIFIED,
    self::ATTACHING,
    self::FAILED,
  ];

  /**
   * States that free the (user, kind) slot.
   */
  public const TERMINAL = [
    self::ATTACHED,
    self::DEAD,
    self::REVOKED,
  ];

  /**
   * Whether the state still occupies the open (user, kind) slot.
   */
  public static function isNonTerminal(string $state): bool {
    return in_array($state, self::NON_TERMINAL, TRUE);
  }

  /**
   * Whether the state is terminal.
   */
  public static function isTerminal(string $state): bool {
    return in_array($state, self::TERMINAL, TRUE);
  }

}
