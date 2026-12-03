<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts;

use Drupal\agency_commercial\NativeCommandScope;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Retains eligible stored-source claims without changing reviewed contacts.
 *
 * No service or transport is registered. The trusted source adapter locks and
 * reloads stored eligibility; the custody guard serializes this tenant scope
 * and supplies required transactional evidence. Neither grants contact writes.
 */
final class NativeSourceClaims {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $clock,
    private readonly NativeContactLookup $lookup,
    private readonly SourceClaimHistory $history,
    private readonly array $scope,
  ) {}

  /**
   * Resolves one eligible source twice, retaining only its immutable claim.
   *
   * The source callback returns NULL or {token: string, data: array}. It must
   * assert current installation authority before locking the source record.
   */
  public function fromSource(\Closure $source): ?array {
    $boundary = new NativeCommandScope($this->database);
    return $boundary->run(function () use ($source, $boundary): ?array {
      $snapshot = $source();
      $boundary->check();
      if ($snapshot === NULL) {
        return NULL;
      }
      if (!is_array($snapshot) || !is_string($snapshot['token'] ?? NULL)
        || $snapshot['token'] === '' || mb_strlen($snapshot['token']) > 128
        || !is_array($snapshot['data'] ?? NULL)) {
        throw new \InvalidArgumentException('contact_claim_source_invalid');
      }
      $data = $snapshot['data'];
      $email = $data['email'] ?? NULL;
      if (!is_string($email) || strlen($email) > 1024) {
        return NULL;
      }
      $result = $this->lookup->lookup($email);
      $boundary->check();
      if ($result === NULL) {
        return NULL;
      }
      $subject = $this->subject($result);
      $name = trim(implode(' ', array_filter([$data['first_name'] ?? '', $data['last_name'] ?? ''], 'is_string')));
      if ($name === '' && is_string($data['name'] ?? NULL)) {
        $name = $data['name'];
      }
      $organization = is_string($data['organization'] ?? NULL) ? $data['organization'] : '';
      $claim = [
        'email_original' => $email,
        'name' => mb_substr($name, 0, 255),
        'organization' => mb_substr($organization, 0, 255),
        'conflict' => $subject !== NULL && (($name !== '' && $name !== $subject['label'])
          || ($organization !== '' && $organization !== $subject['organization'])),
        'merge_hint' => $result['merge_hint'],
      ];
      $this->history->append($this->scope, [
        'source_uuid' => $snapshot['token'],
        'contact_id' => $result['contact_id'] ?? 0,
        'claims' => json_encode($claim, JSON_THROW_ON_ERROR),
        'created' => $this->clock->getCurrentTime(),
      ], function () use ($source, $snapshot, $email, $result, $subject, $boundary): void {
        $current = $source();
        $boundary->check(FALSE);
        if ($current !== $snapshot || $this->lookup->lookup($email) !== $result
          || $this->subject($result) !== $subject) {
          throw new \LogicException('contact_claim_source_changed');
        }
      });
      $boundary->check();
      return $result;
    });
  }

  /**
   * Reads private comparison values against the exact selected root revision.
   */
  private function subject(array $match): ?array {
    if ($match['contact_id'] === NULL) {
      return NULL;
    }
    $organization = $match['contact_kind'] === 'organization';
    $query = $this->database->select($organization ? 'agency_organization' : 'agency_commercial_contact', 'r');
    $query->condition('r.id', $match['contact_id'])->condition('r.uuid', $match['contact_uuid'])
      ->condition('r.revision_id', $match['revision_id'])->condition('r.tenant_uuid', $this->scope['tenant_uuid']);
    if ($organization) {
      $query->innerJoin('agency_organization_commerce', 'c', 'c.organization_uuid = r.uuid AND c.revision_id = r.revision_id');
    }
    $query->addField($organization ? 'c' : 'r', $organization ? 'label_value' : 'label', 'label');
    $query->addField($organization ? 'c' : 'r', $organization ? 'organization_name_value' : 'organization_name', 'organization');
    $query->forUpdate();
    $sql = (string) $query;
    $rows = $this->database->query($sql . ' NOWAIT', $query->getArguments());
    $row = $rows ? $rows->fetchAssoc() : FALSE;
    if ($row === FALSE) {
      throw new \LogicException('contact_claim_subject_changed');
    }
    return $row;
  }

}
