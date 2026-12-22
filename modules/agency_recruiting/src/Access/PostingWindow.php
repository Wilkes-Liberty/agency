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
  ) {}

  /**
   * Plans the transition at the reviewed revision, preserving the deadline.
   *
   * The caller must authorize the coordinator and persist the result as a
   * new revision with required evidence under the same lock as submission.
   */
  public function close(int $expectedRevision): ?self {
    if ($expectedRevision < 1 || $expectedRevision !== $this->revision
      || $this->status !== 'published') {
      return NULL;
    }
    return new self($this->uuid, $this->revision, 'closed', $this->hiringStatus, $this->validThrough);
  }

  /**
   * Tests the exclusive deadline using the adapter's current time.
   */
  public function acceptsApplications(int $now): bool {
    return $this->revision > 0 && $this->status === 'published'
      && $this->hiringStatus === 'open' && $this->validThrough !== NULL
      && $now > 0 && $now < $this->validThrough;
  }

}
