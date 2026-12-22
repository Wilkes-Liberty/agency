<?php

declare(strict_types=1);

namespace Drupal\agency_contact_phone_review\Controller;

use Drupal\agency_commercial_contacts\ContactEditLinkResolverInterface;
use Drupal\agency_commercial_contacts\PhoneReview;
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
 * Lists a tenant's contact phones that have no normalized number.
 *
 * Shows each phone as stored, whether it can be derived or needs a person to
 * correct it, and the contact UUID, linked to the site's edit screen when the
 * site provides one.
 */
final class PhoneReportController extends ControllerBase {

  /**
   * Rows per page.
   */
  private const LIMIT = 50;

  public function __construct(
    private readonly Connection $database,
    private readonly PhoneReview $review,
    private readonly ContactEditLinkResolverInterface $links,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('agency_commercial_contacts.phone_review'),
      $container->get('agency_commercial_contacts.contact_edit_link'),
    );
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
      '#markup' => '<p>' . $this->t('These contact phones were kept exactly as received, but they could not be read as phone numbers, so they have no normalized form.') . '</p><p>' . $this->t('<strong>To fix one:</strong> open the contact where your site edits contacts and enter the number again, with its country code if it is outside your phone region. That save goes through the Agency contact update command, which checks the number and stores its normalized form. The contact then leaves this list.') . '</p>',
    ];
    if (!$this->review->ready()) {
      $build['pending'] = ['#markup' => '<p>' . $this->t('Run database updates to convert contact phone storage first.') . '</p>'];
      return $build;
    }
    $counts = $this->review->counts($tenant);
    $build['summary'] = [
      '#markup' => '<p>' . $this->formatPlural($counts[PhoneReview::UNREADABLE], '1 contact phone needs review.', '@count contact phones need review.') . '</p>',
    ];
    if ($counts[PhoneReview::DERIVABLE] > 0) {
      $build['derivable'] = [
        '#markup' => '<p>' . $this->formatPlural($counts[PhoneReview::DERIVABLE], '1 more stored number can be read but has no normalized form yet. Cron fills it in, or run <code>@command</code>. It is marked below.', '@count more stored numbers can be read but have no normalized form yet. Cron fills them in, or run <code>@command</code>. They are marked below.', [
          '@command' => 'drush agency:contact-phones:derive',
        ]) . '</p>',
      ];
    }
    $query = UnreadablePhones::query($this->database, $tenant)->extend(PagerSelectExtender::class);
    assert($query instanceof PagerSelectExtender);
    $query->limit(self::LIMIT);
    $account = $this->currentUser();
    $rows = [];
    foreach ($query->execute() as $row) {
      $url = $this->links->editUrl((string) $row->uuid, $tenant, $account);
      $rows[] = [
        $row->phone__value,
        $this->review->status((string) $row->phone__value) === PhoneReview::UNREADABLE
          ? $this->t('Cannot be read')
          : $this->t('Can be derived'),
        $url !== NULL && $url->access($account)
          ? ['data' => ['#type' => 'link', '#title' => $row->uuid, '#url' => $url]]
          : $row->uuid,
      ];
    }
    $build['table'] = [
      '#type' => 'table',
      '#caption' => $this->t('Contact phones without a normalized number'),
      '#header' => [
        $this->t('Phone as stored'),
        $this->t('Status'),
        $this->t('Contact UUID'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('Every stored contact phone has a normalized number.'),
    ];
    $build['pager'] = ['#type' => 'pager'];
    $build['export'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Export this list'),
      '#items' => [],
    ];
    foreach (['csv' => $this->t('CSV'), 'json' => $this->t('JSON')] as $format => $label) {
      $build['export']['#items'][] = [
        '#type' => 'link',
        '#title' => $label,
        '#url' => Url::fromRoute('agency_contact_phone_review.export', ['format' => $format]),
      ];
    }
    $build['settings'] = [
      '#markup' => '<p>' . $this->t('Numbers typed without a country code are read in the region set on the <a href=":url">contact phone settings</a>.', [
        ':url' => Url::fromRoute('agency_contact_phone_review.settings')->toString(),
      ]) . '</p>',
    ];
    $build['#cache']['max-age'] = 0;
    return $build;
  }

}
