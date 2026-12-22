<?php

declare(strict_types=1);

namespace Drupal\agency_recruiting\Access;

/**
 * Posting state supplied by the authoritative recruiting adapter.
 *
 * This value object performs no writes and confers no authority.
 */
final class PostingWindow {

  public function __construct(
    public readonly string $uuid,
    public readonly int $revision,
    public readonly string $status,
    public readonly string $hiringStatus,
    public readonly ?int $validThrough,
    public readonly bool $deadlineRequired = TRUE,
  ) {}

  /**
   * Plans the transition at the reviewed revision, preserving the deadline.
   *
   * The deadline policy is preserved too.
   *
   * The caller must authorize the coordinator and persist the result as a
   * new revision with required evidence under the same lock as submission.
   */
  public function close(int $expectedRevision): ?self {
    if ($expectedRevision < 1 || $expectedRevision !== $this->revision
      || $this->status !== 'published') {
      return NULL;
    }
    return new self($this->uuid, $this->revision, 'closed', $this->hiringStatus, $this->validThrough, $this->deadlineRequired);
  }

  /**
   * Tests the posting state and deadline using the adapter's current time.
   *
   * A deadline, when present, is exclusive under either policy. Without a
   * deadline, only a posting that does not require one accepts applications.
   * A zero deadline counts as missing, as in publication validation.
   * Closing, pausing or filling the role stops them.
   */
  public function acceptsApplications(int $now): bool {
    if ($this->revision < 1 || $this->status !== 'published'
      || $this->hiringStatus !== 'open' || $now < 1) {
      return FALSE;
    }
    if ($this->validThrough === NULL || $this->validThrough === 0) {
      return !$this->deadlineRequired;
    }
    return $now < $this->validThrough;
  }

}
