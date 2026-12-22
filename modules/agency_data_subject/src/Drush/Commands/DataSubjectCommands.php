<?php

declare(strict_types=1);

namespace Drupal\agency_data_subject\Drush\Commands;

use Drupal\agency_data_subject\DataSubjectOperations;
use Drupal\agency_data_subject\Exception\DataSubjectRefusal;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\user\UserInterface;
use Psr\Container\ContainerInterface;

/**
 * Drush entry points for data-subject operations.
 *
 * Each command runs as the named operator, who needs the restricted
 * permission. The class does not extend DrushCommands so PHPStan can analyse
 * the package without Drush installed.
 */
final class DataSubjectCommands {

  /**
   * Options shared by every command.
   */
  private const OPTIONS = [
    'tenant' => '',
    'email' => '',
    'phone' => '',
    'reference' => '',
    'operator' => '',
  ];

  public function __construct(
    private readonly DataSubjectOperations $operations,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
  ) {}

  /**
   * Constructs the discovered command with the configured Drupal services.
   */
  public static function create(ContainerInterface $container): self {
    return $container->get('agency_data_subject.commands');
  }

  /**
   * Lists the tenant's contact records and revisions that match a person.
   *
   * Prints record IDs, UUIDs and revision IDs only. Writes a receipt.
   *
   * @param array $options
   *   CLI options.
   *
   * @command agency:data-subject:locate
   * @option tenant Tenant UUID. Required.
   * @option email Email address, matched case-insensitively.
   * @option phone Phone number, matched as E.164 with the site region.
   * @option reference Request reference for the receipt, such as a ticket number. No personal data.
   * @option operator Active user ID with the data-subject permission. User 1 is excluded.
   * @usage agency:data-subject:locate --tenant=00000000-0000-4000-8000-000000000001 --email=person@example.com --operator=42
   */
  public function locate(array $options = self::OPTIONS): int {
    return $this->run($options, fn($request): array => $this->operations->locate($request));
  }

  /**
   * Prints a JSON export of the located personal data.
   *
   * The output contains personal data. Redirect it to a protected file and
   * deliver it securely. Writes a receipt without the exported values.
   *
   * @param array $options
   *   CLI options.
   *
   * @command agency:data-subject:export
   * @option tenant Tenant UUID. Required.
   * @option email Email address, matched case-insensitively.
   * @option phone Phone number, matched as E.164 with the site region.
   * @option reference Request reference for the receipt, such as a ticket number. No personal data.
   * @option operator Active user ID with the data-subject permission. User 1 is excluded.
   * @usage agency:data-subject:export --tenant=00000000-0000-4000-8000-000000000001 --phone=+12025550143 --operator=42 > export.json
   */
  public function export(array $options = self::OPTIONS): int {
    return $this->run($options, fn($request): array => $this->operations->export($request));
  }

  /**
   * Plans erasure, or redacts current and revision rows with --execute.
   *
   * Contacts under legal hold are skipped and listed. Writes a receipt.
   *
   * @param array $options
   *   CLI options.
   *
   * @command agency:data-subject:erase
   * @option tenant Tenant UUID. Required.
   * @option email Email address, matched case-insensitively.
   * @option phone Phone number, matched as E.164 with the site region.
   * @option reference Request reference for the receipt, such as a ticket number. No personal data.
   * @option operator Active user ID with the data-subject permission. User 1 is excluded.
   * @option execute Redact. Without this flag the command is a dry run.
   * @usage agency:data-subject:erase --tenant=00000000-0000-4000-8000-000000000001 --email=person@example.com --operator=42
   * @usage agency:data-subject:erase --tenant=00000000-0000-4000-8000-000000000001 --email=person@example.com --operator=42 --execute
   */
  public function erase(array $options = self::OPTIONS + ['execute' => FALSE]): int {
    $execute = $this->flag($options['execute'] ?? FALSE);
    return $this->run($options, fn($request): array => $this->operations->erase($request, $execute));
  }

  /**
   * Runs one operation as the named operator and prints JSON.
   */
  private function run(array $options, \Closure $operation): int {
    $options += self::OPTIONS;
    $id = filter_var($options['operator'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
    if ($id === FALSE) {
      return $this->emit(['refused' => 'forbidden'], 1);
    }
    $operator = $this->entityTypeManager->getStorage('user')->loadUnchanged($id);
    if (!$operator instanceof UserInterface || !$operator->isActive()) {
      return $this->emit(['refused' => 'forbidden'], 1);
    }
    $this->accountSwitcher->switchTo($operator);
    try {
      $request = $this->operations->request(
        (string) $options['tenant'],
        (string) $options['email'],
        (string) $options['phone'],
        (string) $options['reference'],
      );
      $result = $operation($request);
    }
    catch (DataSubjectRefusal $refusal) {
      return $this->emit(['refused' => $refusal->getMessage()], 1);
    }
    catch (\Throwable) {
      // Database exceptions may carry the identifiers; print a fixed reason.
      return $this->emit(['refused' => 'storage_unavailable'], 1);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
    $status = match ($result['outcome'] ?? '') {
      'completed', 'none_found' => 0,
      default => 2,
    };
    return $this->emit($result, $status);
  }

  /**
   * Prints a JSON document.
   */
  private function emit(array $payload, int $status = 0): int {
    print json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
    return $status;
  }

  /**
   * Normalizes a CLI flag that Drush may pass as TRUE, 1 or "1".
   */
  private function flag(mixed $value): bool {
    return $value === TRUE || $value === 1 || $value === '1' || $value === 'TRUE';
  }

}
