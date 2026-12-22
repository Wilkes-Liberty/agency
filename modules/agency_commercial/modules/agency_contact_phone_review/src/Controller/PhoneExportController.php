<?php

declare(strict_types=1);

namespace Drupal\agency_contact_phone_review\Controller;

use Drupal\agency_commercial_contacts\UnreadablePhones;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Exports the contact phones that need review as CSV or JSON.
 *
 * The export has the same rows as the report and requires the same
 * permission and tenant grant. Each export is logged with its row count and
 * format, never its values.
 */
final class PhoneExportController extends ControllerBase {

  /**
   * Rows read per query while streaming.
   */
  private const CHUNK = 500;

  /**
   * Leading characters that spreadsheets treat as a formula.
   */
  private const FORMULA = ['=', '+', '-', '@', "\t", "\r"];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('database'), $container->get('datetime.time'));
  }

  /**
   * Streams the review list.
   */
  public function export(string $format): StreamedResponse {
    $tenant = UnreadablePhones::tenant();
    if ($tenant === NULL) {
      throw new AccessDeniedHttpException();
    }
    if (!in_array($format, ['csv', 'json'], TRUE)
      || !$this->database->schema()->fieldExists('agency_commercial_contact', 'phone__e164')) {
      throw new NotFoundHttpException();
    }
    $count = (int) UnreadablePhones::query($this->database, $tenant)->countQuery()->execute()->fetchField();
    $this->getLogger('agency_contact_phone_review')->notice('Exported @count contact phones needing review as @format.', [
      '@count' => $count,
      '@format' => strtoupper($format),
    ]);
    $filename = sprintf('agency-contact-phones-%s.%s', gmdate('Ymd', $this->time->getRequestTime()), $format);
    $response = new StreamedResponse(fn() => $format === 'csv' ? $this->csv($tenant) : $this->json($tenant));
    $response->headers->set('Content-Type', $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json');
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
    $response->headers->set('Cache-Control', 'no-store, private');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    return $response;
  }

  /**
   * Writes CSV rows.
   *
   * A value that starts like a formula gets a leading apostrophe, so a
   * spreadsheet shows it as text. The JSON export has the exact values.
   */
  private function csv(string $tenant): void {
    $out = fopen('php://output', 'wb');
    if ($out === FALSE) {
      return;
    }
    fputcsv($out, ['contact_uuid', 'phone_as_stored'], escape: '');
    foreach ($this->rows($tenant) as $row) {
      $phone = (string) $row->phone__value;
      if ($phone !== '' && in_array($phone[0], self::FORMULA, TRUE)) {
        $phone = "'" . $phone;
      }
      fputcsv($out, [(string) $row->uuid, $phone], escape: '');
    }
    fclose($out);
  }

  /**
   * Writes one JSON document without holding every row in memory.
   *
   * The count comes last, after the rows it counts. Invalid UTF-8 in a stored
   * value is replaced, because an encoding error after the headers are sent
   * would leave a truncated document.
   */
  private function json(string $tenant): void {
    $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    echo '{"tenant_uuid":' . json_encode($tenant, $flags) . ',"contacts":[';
    $count = 0;
    foreach ($this->rows($tenant) as $row) {
      echo ($count === 0 ? '' : ',') . json_encode([
        'contact_uuid' => (string) $row->uuid,
        'phone_as_stored' => (string) $row->phone__value,
      ], $flags);
      $count++;
    }
    echo '],"count":' . $count . '}';
  }

  /**
   * Reads the review rows in ID order, one chunk at a time.
   *
   * @return \Generator<object>
   *   Rows with uuid and phone__value.
   */
  private function rows(string $tenant): \Generator {
    $after = 0;
    do {
      $rows = UnreadablePhones::query($this->database, $tenant)
        ->condition('c.id', $after, '>')
        ->range(0, self::CHUNK)
        ->execute()
        ->fetchAll();
      foreach ($rows as $row) {
        $after = (int) $row->id;
        yield $row;
      }
    } while (count($rows) === self::CHUNK);
  }

}
