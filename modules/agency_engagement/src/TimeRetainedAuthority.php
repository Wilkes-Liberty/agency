<?php

declare(strict_types=1);

namespace Drupal\agency_engagement;

use Drupal\agency_engagement\Entity\TimeRecord;
use Drupal\Component\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Imported capabilities retain proven scope without inventing consent.
 */
trait TimeRetainedAuthority {

  /**
   * Required custody checks remain valid through final root commit.
   *
   * @var array<\Closure>
   */
  private array $retainedChecks = [];

  /**
   * Current actor checks repeated after the last required custody callback.
   *
   * @var array<array{TimeActor, string}>
   */
  private array $retainedActors = [];

  /**
   * Accepted grants and individually proven retained grants confer authority.
   */
  private function assertAssignmentAuthority(TimeRecord $record, TimeActor $actor): void {
    if ($record->get('status')->value === 'accepted') {
      return;
    }
    if ($record->get('status')->value !== 'retained_active') {
      throw new AccessDeniedHttpException();
    }
    $this->assertRetainedAssignment($record, $actor);
  }

  /**
   * A supplied digest never substitutes immutable, generation-bound custody.
   */
  private function assertRetainedAssignment(TimeRecord $record, TimeActor $actor): void {
    if (!$this->environment instanceof TimeRetainedAuthorityInterface) {
      throw new AccessDeniedHttpException('Retained assignment custody is unavailable.');
    }
    try {
      $provenance = json_decode($record->get('authority_provenance')->value ?? '', TRUE, 8, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      throw new AccessDeniedHttpException('Retained assignment provenance is invalid.');
    }
    if (!is_array($provenance) || count($provenance) !== 4
      || array_diff(array_keys($provenance), ['source_type', 'source_uuid', 'source_revision', 'crosswalk_digest'])
      || !is_string($provenance['source_type'] ?? NULL) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $provenance['source_type'])
      || !is_string($provenance['source_uuid'] ?? NULL) || !Uuid::isValid($provenance['source_uuid'])
      || !is_int($provenance['source_revision'] ?? NULL) || $provenance['source_revision'] < 1
      || !is_string($provenance['crosswalk_digest'] ?? NULL) || !preg_match('/^[a-f0-9]{64}$/D', $provenance['crosswalk_digest'])) {
      throw new AccessDeniedHttpException('Retained assignment provenance is invalid.');
    }
    $descriptor = $this->receipt($record) + [
      'tenant' => $record->get('tenant_uuid')->value,
      'person' => $record->get('person_uuid')->value,
      'engagement_uuid' => $record->get('engagement_uuid')->value,
      'capability' => $record->get('capability')->value,
    ];
    $check = fn() => $this->environment->retainedAssignment($actor, $descriptor, $provenance);
    $check();
    $this->retainedChecks[] = $check;
  }

  /**
   * Original imported revisions require proof of their exact source relation.
   */
  private function assertRetainedHistory(string $purpose, TimeRecord $subject, TimeRecord $entry, TimeActor $actor): void {
    if (!$this->environment instanceof TimeRetainedHistoryInterface) {
      throw new AccessDeniedHttpException('Retained history custody is unavailable.');
    }
    $descriptor = function (TimeRecord $record): array {
      return $this->receipt($record) + [
        'tenant' => $record->get('tenant_uuid')->value,
        'person' => $record->get('person_uuid')->value,
        'assignment_uuid' => $record->get('assignment_uuid')->value,
      ];
    };
    $left = $descriptor($subject);
    $right = $descriptor($entry);
    if ($purpose === 'amendment_result' && !$this->environment instanceof TimeRetainedAmendmentResultInterface) {
      throw new AccessDeniedHttpException('Retained amendment result custody is unavailable.');
    }
    $check = match ($purpose) {
      'amendment_result' => fn() => $this->environment->retainedAmendmentResult($actor, $left, $right),
      'submission' => fn() => $this->environment->retainedSubmissionPin($actor, $left, $right),
      'amendment' => fn() => $this->environment->retainedAmendmentSource($actor, $left, $right),
      default => throw new \LogicException('Unknown retained history relation.'),
    };
    $check();
    $this->retainedChecks[] = $check;
  }

}
