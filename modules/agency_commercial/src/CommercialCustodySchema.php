<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

/**
 * Durable commercial reservations, intake, operating and billing custody.
 *
 * Schema installation grants no writer or execution authority. No source rows
 * are copied, numbers allocated, leases renewed or instructions dispatched.
 *
 * @internal
 */
final class CommercialCustodySchema {

  /**
   * Returns the native stores used by explicitly composed commercial writers.
   */
  public static function tables(): array {
    return [
      'agency_account_number_request' => [
        'description' => 'Successful actor-bound account issuance request subjects.',
        'fields' => [
          'request_key' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'subject_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        ],
        'primary key' => ['request_key'],
      ],
      'agency_operating_clock' => [
        'description' => 'Transactionally committed schedule cursor.',
        'fields' => [
          'id' => ['type' => 'int', 'not null' => TRUE],
          'through' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        ],
        'primary key' => ['id'],
      ],
      'agency_operating_run' => [
        'description' => 'Durable scheduled reviews; one result per scheduled occurrence.',
        'fields' => [
          'id' => ['type' => 'serial', 'not null' => TRUE],
          'routine' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'seat' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'scheduled_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
          'status' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE, 'default' => 'queued'],
          'attempts' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'available_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
          'lease_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
          'lease_until' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0],
          'claimant' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'result_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
          'context_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
          'context_reads' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'finished_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0],
          'reviewed_at' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE, 'default' => 0],
          'draft' => ['type' => 'text', 'size' => 'big'],
          'failure_code' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE, 'default' => ''],
          'review_status' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE, 'default' => 'pending'],
          'reviewer' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'created' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
          'changed' => ['type' => 'int', 'size' => 'big', 'not null' => TRUE],
        ],
        'primary key' => ['id'],
        'unique keys' => ['occurrence' => ['routine', 'scheduled_at']],
        'indexes' => [
          'claim' => ['seat', 'status', 'available_at'],
          'expiry' => ['status', 'lease_until'],
          'review' => ['review_status', 'status', 'id'],
        ],
      ],
      'agency_billing_instruction' => [
        'description' => 'Immutable private commercial snapshots and minimal source instructions.',
        'fields' => [
          'id' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
          'version' => ['type' => 'int', 'not null' => TRUE],
          'digest' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'profile_id' => ['type' => 'int', 'not null' => TRUE],
          'opportunity_id' => ['type' => 'int', 'not null' => TRUE],
          'review_id' => ['type' => 'int', 'not null' => TRUE],
          'issuer' => ['type' => 'int', 'not null' => TRUE],
          'command_key' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'input_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'instruction' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
          'snapshot' => ['type' => 'text', 'size' => 'big', 'not null' => TRUE],
          'created' => ['type' => 'int', 'not null' => TRUE],
        ],
        'primary key' => ['id'],
        'unique keys' => ['command' => ['command_key']],
        'indexes' => ['profile' => ['profile_id', 'created']],
      ],
      'agency_billing_instruction_dispatch' => [
        'description' => 'Separate delivery intent; disabled dispatch holds all new instructions.',
        'fields' => [
          'instruction_id' => ['type' => 'varchar', 'length' => 36, 'not null' => TRUE],
          'state' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE, 'default' => 'held'],
          'attempts' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'changed' => ['type' => 'int', 'not null' => TRUE],
          'command_key' => ['type' => 'varchar', 'length' => 128, 'not null' => FALSE],
          'outcome' => ['type' => 'varchar', 'length' => 64, 'not null' => FALSE],
          'obligation_id' => ['type' => 'varchar', 'length' => 128, 'not null' => FALSE],
          'obligation_version' => ['type' => 'int', 'not null' => FALSE],
        ],
        'primary key' => ['instruction_id'],
      ],
      'agency_billing_review' => [
        'description' => 'Immutable operator billing decisions; no copied billing values.',
        'fields' => [
          'id' => ['type' => 'serial', 'not null' => TRUE],
          'profile_id' => ['type' => 'int', 'not null' => TRUE],
          'opportunity_id' => ['type' => 'int', 'not null' => TRUE],
          'reviewer' => ['type' => 'int', 'not null' => TRUE],
          'decision' => ['type' => 'varchar', 'length' => 8, 'not null' => TRUE],
          'evidence_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'tax_review' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE],
          'po_review' => ['type' => 'varchar', 'length' => 16, 'not null' => TRUE],
          'created' => ['type' => 'int', 'not null' => TRUE],
        ],
        'primary key' => ['id'],
        'indexes' => ['profile_review' => ['profile_id', 'id']],
      ],
      'agency_intake_request' => [
        'description' => 'Actor-bound and source-event retry receipts without intake content.',
        'fields' => [
          'request_key' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'input_hash' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'contact_id' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'result_state' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE, 'default' => 'succeeded'],
          'opportunity_id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
          'created' => ['type' => 'int', 'not null' => TRUE],
        ],
        'primary key' => ['request_key'],
        'indexes' => ['opportunity' => ['opportunity_id']],
      ],
      'agency_account_number_registry' => [
        'description' => 'Immutable reservations, retained after profile deletion.',
        'fields' => [
          'id' => ['type' => 'serial', 'not null' => TRUE],
          'canonical_number' => ['type' => 'varchar', 'length' => 255],
          'profile_uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
          'idempotency_key' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
          'issued_at' => ['type' => 'int', 'not null' => TRUE],
          'issued_by' => ['type' => 'int', 'not null' => TRUE],
          'retired_at' => ['type' => 'int'],
        ],
        'primary key' => ['id'],
        'unique keys' => [
          'number' => ['canonical_number'],
          'profile' => ['profile_uuid'],
          'request' => ['idempotency_key'],
        ],
      ],
    ];
  }

}
