<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts\Plugin\QueueWorker;

use Drupal\agency_commercial_contacts\PhoneSweep;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Derives missing E.164 numbers for contact phones that can be read.
 */
#[QueueWorker(
  id: PhoneSweep::QUEUE,
  title: new TranslatableMarkup('Agency contact phone normalization'),
  cron: ['time' => 30],
)]
final class PhoneDerivationWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected PhoneSweep $sweep,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('agency_commercial_contacts.phone_sweep'));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $this->sweep->process(is_array($data) && is_array($data['sandbox'] ?? NULL) ? $data['sandbox'] : []);
  }

}
