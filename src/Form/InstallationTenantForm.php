<?php

declare(strict_types=1);

namespace Drupal\agency\Form;

use Drupal\agency\Tenant\InstallationTenantContext;
use Drupal\agency\Tenant\TenantContextInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sets the tenant this installation serves.
 *
 * Only this setting is validated and saved, so other Agency settings that a
 * site has not configured yet never block it.
 */
final class InstallationTenantForm extends FormBase {

  /**
   * Validates the setting against its schema.
   */
  protected TypedConfigManagerInterface $typedConfig;

  /**
   * Reports how the tenant currently resolves.
   */
  protected TenantContextInterface $tenants;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = new static();
    $form->setConfigFactory($container->get('config.factory'));
    $form->typedConfig = $container->get('config.typed');
    $form->tenants = $container->get('agency.tenant_context');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'agency_installation_tenant';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['status'] = [
      '#type' => 'item',
      '#title' => $this->t('Current tenant'),
      '#markup' => $this->describe(),
    ];
    $form['installation_tenant'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Tenant UUID'),
      '#default_value' => (string) $this->config('agency.settings')->get('installation_tenant'),
      // Room for spaces around a pasted UUID; they are trimmed.
      '#maxlength' => 64,
      '#size' => 40,
      '#description' => $this->t('The tenant whose records this site manages. Leave empty to use the only tenant found in Agency records. When records name several tenants and none is set here, tenant-wide tools such as the contact phone review stay unavailable.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save configuration'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $tenant = strtolower(trim((string) $form_state->getValue('installation_tenant')));
    $form_state->setValue('installation_tenant', $tenant);
    if ($tenant === '') {
      return;
    }
    $data = $this->config('agency.settings')->getRawData();
    $data['installation_tenant'] = $tenant;
    $violations = $this->typedConfig->createFromNameAndData('agency.settings', $data)->validate();
    foreach ($violations as $violation) {
      if ($violation->getPropertyPath() === 'installation_tenant') {
        $form_state->setErrorByName('installation_tenant', $this->t('Enter a tenant UUID, such as 123e4567-e89b-42d3-a456-426614174000.'));
        return;
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $tenant = (string) $form_state->getValue('installation_tenant');
    $config = $this->configFactory()->getEditable('agency.settings');
    if ($tenant === '') {
      $config->clear('installation_tenant');
    }
    else {
      $config->set('installation_tenant', $tenant);
    }
    $config->save();
    $this->messenger()->addStatus($this->t('The configuration options have been saved.'));
  }

  /**
   * Describes how the tenant resolves now.
   */
  private function describe(): string {
    $tenant = $this->tenants->tenant();
    return (string) match ($this->tenants->resolution()) {
      InstallationTenantContext::CONFIGURED => $this->t('@tenant, set below.', ['@tenant' => $tenant]),
      InstallationTenantContext::ONLY_TENANT => $this->t('@tenant, the only tenant found in Agency records.', ['@tenant' => $tenant]),
      InstallationTenantContext::AMBIGUOUS => $this->t('None. Agency records name more than one tenant. Set the tenant below.'),
      InstallationTenantContext::NO_TENANT => $this->t('None yet. No Agency records name a tenant.'),
      default => $tenant === NULL ? $this->t('None. The site resolves the tenant another way, and it found none.') : $this->t('@tenant, resolved by the site.', ['@tenant' => $tenant]),
    };
  }

}
