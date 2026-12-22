<?php

declare(strict_types=1);

namespace Drupal\agency_commercial_contacts\Controller;

use Drupal\agency_commercial_contacts\UnreadablePhones;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists contact phones that could not be read as phone numbers.
 */
final class PhoneReportController extends ControllerBase {

  /**
   * Rows per page.
   */
  private const LIMIT = 50;

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('database'));
  }

  /**
   * Builds the report.
   */
  public function report(): array {
    $build['intro'] = [
      '#markup' => '<p>' . $this->t('These contact phones were kept exactly as received, but they could not be read as phone numbers, so they have no normalized form. Correct each one through your contact editing workflow. Agency contacts are private records with no edit form of their own.') . '</p>',
    ];
    if (!$this->database->schema()->fieldExists('agency_commercial_contact', 'phone__e164')) {
      $build['pending'] = ['#markup' => '<p>' . $this->t('Run database updates to convert contact phone storage first.') . '</p>'];
      return $build;
    }
    $query = UnreadablePhones::query($this->database)->extend(PagerSelectExtender::class);
    assert($query instanceof PagerSelectExtender);
    $query->limit(self::LIMIT);
    $rows = [];
    foreach ($query->execute() as $row) {
      $rows[] = [
        $row->label,
        $row->phone__value,
        $row->tenant_uuid,
        $row->uuid,
      ];
    }
    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Contact'),
        $this->t('Phone as stored'),
        $this->t('Tenant'),
        $this->t('Contact UUID'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('Every stored contact phone has a normalized number.'),
    ];
    $build['pager'] = ['#type' => 'pager'];
    $build['settings'] = [
      '#markup' => '<p>' . $this->t('Numbers typed without a country code are read in the region set on the <a href=":url">contact phone settings</a>.', [
        ':url' => Url::fromRoute('agency_commercial.phone_settings')->toString(),
      ]) . '</p>',
    ];
    $build['#cache']['max-age'] = 0;
    return $build;
  }

}
