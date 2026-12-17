<?php

declare(strict_types=1);

namespace Drupal\agency_credential\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A credential claim made by or for one person.
 *
 * The claim stores a File Gate reference and version digest, never file
 * bytes. Verification outcomes live in CredentialVerification records.
 */
#[ContentEntityType(
  id: 'agency_credential',
  label: new TranslatableMarkup('Credential'),
  handlers: [
    'access' => 'Drupal\\agency_credential\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_credential\\Storage\\CredentialStorage',
  ],
  base_table: 'agency_credential',
  revision_table: 'agency_credential_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_created' => 'revision_created',
    'revision_user' => 'revision_user',
  ],
  internal: TRUE,
)]
final class Credential extends CredentialRecord {

  /**
   * {@inheritdoc}
   */
  protected const FIELDS = [
    'created' => 'created',
    'changed' => 'changed',
    'person_uuid' => 'uuid',
    'kind' => 'entity_reference:taxonomy_term',
    'issuer' => 'string',
    'scope' => 'string',
    'valid_from' => 'timestamp',
    'valid_until' => 'timestamp',
    'evidence_reference' => 'string',
    'evidence_digest' => 'string',
    'authoritative_reference' => 'string',
    'supersedes_uuid' => 'uuid',
    'status' => 'list_string',
  ];

  /**
   * {@inheritdoc}
   */
  public const STATES = [
    'status' => ['submitted', 'superseded', 'expired'],
  ];

  /**
   * {@inheritdoc}
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'revision_id' => 'internal',
    'person_uuid' => 'internal',
    'kind' => 'confidential',
    'issuer' => 'confidential',
    'scope' => 'confidential',
    'valid_from' => 'confidential',
    'valid_until' => 'confidential',
    'evidence_reference' => 'confidential',
    'evidence_digest' => 'internal',
    'authoritative_reference' => 'confidential',
    'supersedes_uuid' => 'internal',
    'status' => 'internal',
  ];

  /**
   * {@inheritdoc}
   */
  public const IDENTITY_FIELDS = [
    'owner_uid' => 'internal',
    'revision_created' => 'internal',
    'revision_user' => 'internal',
  ];

  /**
   * {@inheritdoc}
   */
  protected const IDENTITY_STORAGE = [
    'owner_uid' => 'integer',
    'revision_created' => 'timestamp',
    'revision_user' => 'entity_reference:user',
  ];

}
