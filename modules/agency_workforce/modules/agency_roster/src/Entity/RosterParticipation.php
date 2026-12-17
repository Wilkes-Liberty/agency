<?php

declare(strict_types=1);

namespace Drupal\agency_roster\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * One person's continuing roster participation, with no direct access.
 *
 * Every transition appends a revision. A revision records the state, the
 * acting coordinator, the reason and the date the transition took effect.
 * There is no roster container; the roster is a read over active rows.
 *
 * Drupal 10 uses the annotation; Drupal 11 uses the attribute below.
 *
 * @\Drupal\Core\Entity\Annotation\ContentEntityType(
 *   id = "agency_roster_participation",
 *   label = @Translation("Roster participation"),
 *   handlers = {
 *     "access" = "Drupal\agency_roster\Access\DenyAccess",
 *     "storage" = "Drupal\agency_roster\Storage\ParticipationStorage"
 *   },
 *   base_table = "agency_roster_participation",
 *   revision_table = "agency_roster_participation_revision",
 *   entity_keys = {"id" = "id", "uuid" = "uuid", "revision" = "revision_id"},
 *   revision_metadata_keys = {
 *     "revision_created" = "revision_created",
 *     "revision_user" = "revision_user",
 *     "revision_log_message" = "revision_log_message"
 *   },
 *   internal = TRUE
 * )
 */
#[ContentEntityType(
  id: 'agency_roster_participation',
  label: new TranslatableMarkup('Roster participation'),
  handlers: [
    'access' => 'Drupal\\agency_roster\\Access\\DenyAccess',
    'storage' => 'Drupal\\agency_roster\\Storage\\ParticipationStorage',
  ],
  base_table: 'agency_roster_participation',
  revision_table: 'agency_roster_participation_revision',
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'revision' => 'revision_id'],
  revision_metadata_keys: [
    'revision_created' => 'revision_created',
    'revision_user' => 'revision_user',
    'revision_log_message' => 'revision_log_message',
  ],
  internal: TRUE,
)]
final class RosterParticipation extends ContentEntityBase {

  /**
   * Entity type id, named in evidence.
   */
  public const ENTITY_TYPE = 'agency_roster_participation';

  /**
   * Lifecycle states from the ontology.
   */
  public const STATES = ['active', 'paused', 'departed'];

  /**
   * Vocabulary holding installation-defined transition reason codes.
   */
  public const REASON_VOCABULARY = 'agency_roster_transition_reason';

  /**
   * Field Guard markings for ontology properties, keyed by field name.
   *
   * @var array<string, string>
   */
  public const MARKINGS = [
    'id' => 'internal',
    'uuid' => 'internal',
    'created' => 'internal',
    'changed' => 'internal',
    'revision_id' => 'internal',
    'person_uuid' => 'internal',
    'owner_uid' => 'internal',
    'effective_from' => 'internal',
    'effective_until' => 'internal',
    'status' => 'internal',
    'revision_user' => 'internal',
    'revision_created' => 'internal',
    'revision_log_message' => 'confidential',
    'reason_code' => 'internal',
  ];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(
    EntityTypeInterface $entity_type,
  ): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Created'));
    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(t('Changed'));
    $fields['person_uuid'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Person'))
      ->setSetting('max_length', 36);
    $fields['owner_uid'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Accountable owner'))
      ->setSetting('target_type', 'user');
    $fields['effective_from'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Effective from'));
    $fields['effective_until'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Effective until'));
    // A closed list of the ontology states. Only the typed actions in
    // RosterActions change it, each checking its from and to states.
    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Status'))
      ->setSetting('allowed_values', array_combine(self::STATES, self::STATES));
    $fields['revision_user'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Revision actor'))
      ->setSetting('target_type', 'user');
    $fields['revision_created'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(t('Revision time'));
    $fields['revision_log_message'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Transition reason'));
    $fields['reason_code'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Transition reason code'))
      ->setSetting('target_type', 'taxonomy_term')
      ->setSetting('handler', 'default:taxonomy_term')
      ->setSetting('handler_settings', [
        'target_bundles' => [self::REASON_VOCABULARY => self::REASON_VOCABULARY],
      ]);
    $skip = ['id', 'uuid', 'revision_id'];
    foreach (array_diff(array_keys($fields), $skip) as $name) {
      if ($fields[$name] instanceof BaseFieldDefinition) {
        $fields[$name]->setRevisionable(TRUE);
      }
    }
    return $fields;
  }

}
