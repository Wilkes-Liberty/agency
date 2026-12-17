<?php

declare(strict_types=1);

namespace Drupal\agency_proposal\Plugin\QueueWorker;

use Drupal\agency_proposal\ProposalOutbox;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Delivers committed proposal evidence to Audit Chain on cron.
 *
 * Items are enqueued in the same transaction as the domain write, so a
 * rolled-back write leaves no item. The outbox row stays the durable
 * record; an item only schedules a drain.
 */
#[QueueWorker(
  id: 'agency_proposal_outbox',
  title: new TranslatableMarkup('Agency proposal evidence delivery'),
  cron: ['time' => 30],
)]
final class OutboxDrain extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected ProposalOutbox $outbox,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('agency_proposal.outbox'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $this->outbox->drain();
  }

}
