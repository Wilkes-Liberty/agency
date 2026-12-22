<?php

declare(strict_types=1);

namespace Drupal\agency_contact_phone_review\Form;

use Drupal\agency_commercial\ContactMigration\PhoneRegion;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\RedundantEditableConfigNamesTrait;
use Drupal\Core\Locale\CountryManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sets how contact phone numbers are read and checked.
 */
final class PhoneSettingsForm extends ConfigFormBase {

  use RedundantEditableConfigNamesTrait;

  /**
   * Lists countries for the region selector.
   */
  protected CountryManagerInterface $countries;

  /**
   * Clears field definitions after the region changes.
   */
  protected EntityFieldManagerInterface $fields;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->countries = $container->get('country_manager');
    $form->fields = $container->get('entity_field.manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'agency_commercial_phone_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $site = $this->config('system.date')->get('country.default');
    $fallback = is_string($site) && $site !== '' ? $site : PhoneRegion::FALLBACK;
    $form['default_region'] = [
      '#type' => 'select',
      '#title' => $this->t('Region for numbers typed without a country code'),
      '#options' => $this->countries->getList(),
      '#empty_option' => $this->t('Site default country (@region)', ['@region' => $fallback]),
      '#empty_value' => '',
      '#config_target' => 'agency_commercial.phone:default_region',
      '#description' => $this->t('A number such as (202) 555-0143 is read in this region. When the site has no default country, the United States is used.'),
    ];
    $form['validate_changed_input'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Refuse new or changed phone input that cannot be read as a phone number'),
      '#config_target' => 'agency_commercial.phone:validate_changed_input',
      '#description' => $this->t('Common formats are accepted and kept as typed. Values kept from a source system are never checked, and an edit that leaves the phone unchanged is never refused.'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    // The region is a field setting, so cached field definitions must reload.
    $this->fields->clearCachedFieldDefinitions();
  }

}
