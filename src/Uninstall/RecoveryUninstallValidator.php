<?php

declare(strict_types=1);

namespace Drupal\agency\Uninstall;

use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Preserves recovery and evidence tables through routine module removal.
 */
final class RecoveryUninstallValidator implements ModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  /**
   * Recovery records remain protected whether evidence was delivered or not.
   *
   * Slice 5 modules list their append-only history, intent and evidence
   * tables, so a module that holds records refuses uninstall with one
   * reason. An empty install still uninstalls.
   */
  private const TABLES = [
    'agency' => [
      'agency_correction_request',
      'agency_correction_outbox',
      'agency_correction_intent',
    ],
    'agency_roster' => [
      'agency_roster_participation',
      'agency_roster_participation_revision',
      'agency_roster_outbox',
      'agency_roster_intent',
      'agency_roster_open',
    ],
    'agency_availability' => [
      'agency_availability',
      'agency_availability_hold',
      'agency_availability_outbox',
      'agency_availability_intent',
    ],
    'agency_credential' => [
      'agency_credential',
      'agency_credential_revision',
      'agency_credential_verification',
      'agency_credential_outbox',
      'agency_credential_intent',
      'agency_credential_head',
    ],
    'agency_expense' => [
      'agency_expense',
      'agency_expense_revision',
      'agency_expense_outbox',
      'agency_expense_intent',
      'agency_expense_obligation',
    ],
    'agency_personnel' => [
      'agency_arrangement',
      'agency_arrangement_revision',
      'agency_arrangement_outbox',
      'agency_arrangement_intent',
    ],
    'agency_proposal' => [
      'agency_solicitation',
      'agency_solicitation_revision',
      'agency_compliance_requirement',
      'agency_proposal_response',
      'agency_proposal_response_revision',
      'agency_proposal_submission',
      'agency_proposal_coverage',
      'agency_proposal_outbox',
      'agency_proposal_intent',
    ],
    'agency_commercial' => [
      'agency_activity_request',
      'agency_account_number_request',
      'agency_account_number_registry',
      'agency_operating_clock',
      'agency_operating_run',
      'agency_billing_instruction',
      'agency_billing_instruction_dispatch',
      'agency_billing_review',
      'agency_intake_request',
    ],
    'agency_migrate' => [
      'agency_migrate_identity_reservation',
      'agency_migrate_lineage',
      'agency_migrate_run',
      'agency_migrate_outbox',
      'agency_migrate_write_log',
      'agency_migrate_rollback_receipt',
      'agency_migrate_disposition_binding',
      'agency_migrate_rollback_record',
      'agency_migrate_authority_event',
      'agency_migrate_authority_state',
    ],
    'agency_engagement' => [
      'agency_client_access_request',
      'agency_client_access_context_history',
      'agency_client_access_approval',
      'agency_client_access_operation',
      'agency_client_access_generation',
      'agency_client_access_notification',
      'agency_client_access_grant',
      'agency_client_access_identity',
      'agency_client_access_outbox',
      'agency_client_access_inbox',
      'agency_time_command',
      'agency_engagement',
      'agency_engagement_revision',
      'agency_assignment',
      'agency_assignment_revision',
      'agency_time_entry',
      'agency_time_entry_revision',
      'agency_time_session',
      'agency_time_session_revision',
      'agency_time_submission',
      'agency_time_submission_revision',
      'agency_statement',
      'agency_statement_revision',
      'agency_time_edit',
      'agency_time_edit_revision',
      'agency_time_amendment',
      'agency_time_amendment_revision',
      'agency_time_invoice',
      'agency_time_invoice_revision',
      'agency_time_invoice_claim',
      'agency_time_statement_work',
    ],
    'agency_commercial_contacts' => [
      'agency_commercial_contact',
      'agency_commercial_contact_revision',
      'agency_organization_commerce',
      'agency_contact_source_claim',
    ],
    'agency_organization' => [
      'agency_organization',
      'agency_organization_revision',
    ],
    'agency_workforce' => [
      'agency_workforce_receipt',
      'agency_workforce_outbox',
      'agency_workforce_invitation',
      'agency_signed_document_mapping',
      'agency_personnel_grant_enrollment',
      'agency_personnel_grant',
      'agency_personnel_grant_terminal',
      'agency_personnel_grant_disposition',
    ],
  ];

  public function __construct(
    private readonly Connection $database,
    TranslationInterface $translation,
    private readonly ModuleHandlerInterface $moduleHandler,
  ) {
    $this->stringTranslation = $translation;
  }

  /**
   * {@inheritdoc}
   */
  public function validate($module): array {
    $tables = self::TABLES[$module] ?? [];
    if ($module === 'agency') {
      foreach (self::TABLES as $child => $child_tables) {
        if ($child !== 'agency' && $this->moduleHandler->moduleExists($child)) {
          $tables = array_merge($tables, $child_tables);
        }
      }
    }
    try {
      foreach ($tables as $table) {
        if (!$this->database->schema()->tableExists($table)) {
          return $this->unverified();
        }
        $query = $this->database->select($table, 'recovery')->range(0, 1);
        $query->addExpression('1');
        if ($query->execute()->fetchField() !== FALSE) {
          return [(string) $this->t('Agency recovery or evidence records must be retained; complete a reviewed retention and recovery procedure before removing this module')];
        }
      }
    }
    catch (\Throwable) {
      return $this->unverified();
    }
    return [];
  }

  /**
   * Reports a storage failure without exposing database details.
   *
   * @return list<string>
   *   The refusal reason.
   */
  private function unverified(): array {
    return [(string) $this->t('Agency recovery storage could not be verified; resolve storage and update errors before uninstalling this module')];
  }

}
