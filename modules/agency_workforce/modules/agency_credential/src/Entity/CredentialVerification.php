<?php

declare(strict_types=1);

namespace Drupal\agency_credential\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * An append-only verification decision on one credential claim.
 *
 * A new decision is a new record. Storage refuses edits and deletes.
 */
#[ContentEntityType(
  id: 'agency_credential_verification',
  label: new TranslatableMarkup('Credential verification'),
  handlers: [
    'access' => 'Drupal\\agency_credential\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_credential\\Storage\\CredentialStorage',
  ],
  base_table: 'agency_credential_verification',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid'],
  internal: TRUE,
)]
final class CredentialVerification extends CredentialRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'created' => 'created',
    'credential_uuid' => 'uuid',
    'decision' => 'list_string',
    'source' => 'string',
    'verifier_uid' => 'entity_reference:user',
    'scope' => 'string',
    'evidence_digest' => 'string',
    'effective_at' => 'timestamp',
  ];

  /**
   * {@inheritdoc}
   */
  public const STATES = [
    'decision' => ['verified', 'rejected'],
  ];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'credential_uuid' => 'internal',
    'decision' => 'internal',
    'source' => 'confidential',
    'verifier_uid' => 'internal',
    'scope' => 'confidential',
    'evidence_digest' => 'internal',
    'effective_at' => 'internal',
  ];

}
