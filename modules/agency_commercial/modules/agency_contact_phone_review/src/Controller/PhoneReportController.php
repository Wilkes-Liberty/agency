<?php

declare(strict_types=1);

namespace Drupal\agency_contact_phone_review\Controller;

use Drupal\agency_commercial_contacts\UnreadablePhones;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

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
   * Requires an explicit tenant grant even for privileged operators.
   */
  public function access(): AccessResultInterface {
    return AccessResult::allowedIf(UnreadablePhones::tenant() !== NULL)->setCacheMaxAge(0);
  }

  /**
   * Builds the report.
   */
  public function report(): array {
    $tenant = UnreadablePhones::tenant();
    if ($tenant === NULL) {
      throw new AccessDeniedHttpException();
    }
    $build['intro'] = [
      '#markup' => '<p>' . $this->t('These contact phones were kept exactly as received, but they could not be read as phone numbers, so they have no normalized form.') . '</p><p>' . $this->t('<strong>To fix one:</strong> find the contact by its UUID in the screen or API your site uses to edit contacts, and enter the number again, with its country code if it is outside your phone region. That save goes through the Agency contact update command, which checks the number and stores its normalized form. The contact then leaves this list. Agency contacts are private records, so Agency has no edit form of its own.') . '</p>',
    ];
    if (!$this->database->schema()->fieldExists('agency_commercial_contact', 'phone__e164')) {
      $build['pending'] = ['#markup' => '<p>' . $this->t('Run database updates to convert contact phone storage first.') . '</p>'];
      return $build;
    }
    $query = UnreadablePhones::query($this->database, $tenant)->extend(PagerSelectExtender::class);
    assert($query instanceof PagerSelectExtender);
    $query->limit(self::LIMIT);
    $rows = [];
    foreach ($query->execute() as $row) {
      $rows[] = [
        $row->phone__value,
        $row->tenant_uuid,
        $row->uuid,
      ];
    }
    $build['table'] = [
      '#type' => 'table',
      '#header' => [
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
        ':url' => Url::fromRoute('agency_contact_phone_review.settings')->toString(),
      ]) . '</p>',
    ];
    $build['#cache']['max-age'] = 0;
    return $build;
  }

}
