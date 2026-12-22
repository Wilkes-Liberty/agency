<?php

declare(strict_types=1);

namespace Drupal\agency_commercial\Plugin\Validation\Constraint;

use Drupal\agency_commercial\ContactMigration\PhoneInputBaseline;
use Drupal\agency_commercial\ContactMigration\PhoneRegion;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Field\FieldItemListInterface;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the AgencyContactPhoneInput constraint.
 */
final class ContactPhoneInputConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entities,
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'), $container->get('database'));
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    assert($constraint instanceof ContactPhoneInputConstraint);
    if (!$value instanceof FieldItemListInterface || $value->isEmpty() || !PhoneRegion::validatesInput()) {
      return;
    }
    $phone = (string) $value->first()?->get('value')->getValue();
    if ($phone === '' || $this->unchanged($value, $phone)) {
      return;
    }
    $region = PhoneRegion::resolve();
    $util = PhoneNumberUtil::getInstance();
    try {
      $readable = trim($phone) !== '' && $util->isPossibleNumber($util->parse($phone, $region));
    }
    catch (NumberParseException) {
      $readable = FALSE;
    }
    if (!$readable) {
      $example = $util->getExampleNumber($region);
      $this->context->addViolation($constraint->message, [
        '@example' => $example === NULL ? '+1 202 555 0143' : $util->format($example, PhoneNumberFormat::INTERNATIONAL),
      ]);
    }
  }

  /**
   * Reports whether the write keeps the stored value of its loaded revision.
   *
   * The stored value is read from the database, not the entity cache, which
   * may hold the object being edited. A record without a stored revision is
   * new input and is always checked.
   */
  private function unchanged(FieldItemListInterface $items, string $phone): bool {
    $entity = $items->getEntity();
    [$known, $baseline] = PhoneInputBaseline::lookup($entity);
    if ($known) {
      return $baseline === $phone;
    }
    if ($entity->isNew() || !$entity instanceof RevisionableInterface || $entity->getLoadedRevisionId() === NULL) {
      return FALSE;
    }
    $type = $entity->getEntityType();
    $storage = $this->entities->getStorage($entity->getEntityTypeId());
    $table = $type->getRevisionDataTable() ?: $type->getRevisionTable();
    if (!$storage instanceof SqlEntityStorageInterface || !is_string($table) || $table === '') {
      return FALSE;
    }
    $mapping = $storage->getTableMapping();
    if (!$mapping instanceof DefaultTableMapping || !in_array($items->getName(), $mapping->getFieldNames($table), TRUE)) {
      return FALSE;
    }
    $query = $this->database->select($table, 'r');
    $query->addField('r', $mapping->getFieldColumnName($items->getFieldDefinition()->getFieldStorageDefinition(), 'value'), 'phone');
    $query->condition('r.' . $type->getKey('revision'), $entity->getLoadedRevisionId());
    if ($type->getRevisionDataTable()) {
      $query->condition('r.langcode', $entity->language()->getId());
    }
    $stored = $query->execute()->fetchField();
    return $stored !== FALSE && $stored === $phone;
  }

}
