<?php

declare(strict_types=1);

namespace Drupal\agency_contact_phone_review\Form;

use Drupal\agency_commercial\ContactMigration\PhoneNormalizer;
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
   * Resolves the phone region the empty option stands for.
   */
  protected PhoneNormalizer $phones;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->countries = $container->get('country_manager');
    $form->phones = $container->get(PhoneNormalizer::SERVICE);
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
    // Only regions with a telephone calling code can read a number, so the
    // list leaves out places such as Antarctica.
    $options = array_intersect_key($this->countries->getList(), array_flip(PhoneNormalizer::regions()));
    $form['default_region'] = [
      '#type' => 'select',
      '#title' => $this->t('Region for numbers typed without a country code'),
      '#options' => $options,
      '#empty_option' => $this->t('Site default country (@region)', [
        '@region' => $this->phones->siteRegion() ?? PhoneNormalizer::FALLBACK,
      ]),
      '#empty_value' => '',
      '#config_target' => 'agency_commercial.phone:default_region',
      '#description' => $this->t('A number such as (202) 555-0143 is read in this region. When the site has no default country, or its country has no telephone calling code, the United States is used. A change applies to the next save.'),
    ];
    $form['validate_changed_input'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Refuse new or changed phone input that cannot be read as a phone number'),
      '#config_target' => 'agency_commercial.phone:validate_changed_input',
      '#description' => $this->t('Common formats are accepted and kept as typed. Values kept from a source system are never checked, and an edit that leaves the phone unchanged is never refused. A number that cannot be read is stored without a normalized form either way.'),
    ];
    return parent::buildForm($form, $form_state);
  }

}
