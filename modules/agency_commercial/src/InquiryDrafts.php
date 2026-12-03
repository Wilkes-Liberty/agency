<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Component\Utility\EmailValidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\webform\WebformSubmissionInterface;
use Psr\Log\LoggerInterface;

/**
 * Drafts saved receipts with durable replay and required evidence.
 *
 * Host adapters supply current policy, contact claims and guarded Entity API
 * writes. No caller payload, route or default authority binding is installed.
 */
final class InquiryDrafts {

  /**
   * The selected record owner retains its exact storage and write policy.
   */
  private readonly InquiryDraftStorageInterface $storage;

  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly EmailValidatorInterface $emailValidator,
    private readonly LoggerInterface $logger,
    private readonly InquiryDraftContextInterface $context,
    InquiryDraftRecordsInterface $records,
    array $types,
    private readonly string $receipts,
    string $claims,
    private readonly string $lockPrefix,
    ?InquiryDraftStorageInterface $storage = NULL,
  ) {
    if (array_diff(['contact', 'opportunity', 'activity'], array_keys($types)) || count($types) !== 3) {
      throw new \InvalidArgumentException('A complete intake entity map is required.');
    }
    foreach ([...array_values($types), $receipts, $claims] as $name) {
      if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name)) {
        throw new \InvalidArgumentException('Invalid intake storage contract.');
      }
    }
    if (!preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/D', $lockPrefix)) {
      throw new \InvalidArgumentException('Invalid intake lock namespace.');
    }
    $this->storage = $storage ?? new MappedInquiryDraftStorage($database, $entities, $records, $types, $claims);
  }

  /**
   * Consumes a saved source ID or UUID without granting caller write authority.
   */
  public function draftFromSubmission(int|string $sourceId): array {
    $empty = ['state' => 'skipped', 'contact_id' => 0, 'opportunity_id' => 0];
    if ($this->database->driver() !== 'pgsql') {
      throw new \LogicException('Automatic intake requires PostgreSQL writer exclusion.');
    }
    $sources = $this->entities->getStorage('webform_submission');
    if (is_string($sourceId) && !ctype_digit($sourceId)) {
      $ids = $sources->getQuery()->accessCheck(FALSE)->condition('uuid', $sourceId)->execute();
      $sourceId = $ids ? (int) reset($ids) : 0;
    }
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select('webform_submission', 's')->fields('s', ['sid'])->condition('sid', $sourceId);
      $query->forUpdate();
      $query->execute();
      // Webform element data is hydrated only by a fresh storage load.
      $sources->resetCache([$sourceId]);
      $source = $sources->load($sourceId);
      $form = $source instanceof WebformSubmissionInterface ? $this->context->declaration($source) : NULL;
      if (!$source instanceof WebformSubmissionInterface || $source->isDraft() || !$source->hasField('intake_state')
        || !in_array($source->get('intake_state')->value, ['received', 'released'], TRUE)
        || !$form || !$this->context->allows($source)) {
        if ($source instanceof WebformSubmissionInterface && !$source->isDraft() && !$form && $this->context->allows($source)) {
          // The policy expects CRM writes; no site module declares the form.
          $this->logger->warning('CRM intake skipped @form: the intake policy allows CRM writes but no site module declares the form.', ['@form' => $source->getWebform()->id()]);
        }
        return $empty;
      }
      $request = hash('sha256', 'draft:' . $source->uuid());
      $receipt = $this->database->select($this->receipts, 'r')->fields('r')->condition('request_key', $request)->execute()->fetchAssoc();
      if ($receipt) {
        $this->storage->observeReceipt($receipt);
        return [
          'state' => $receipt['result_state'],
          'contact_id' => (int) $receipt['contact_id'],
          'opportunity_id' => (int) $receipt['opportunity_id'],
        ];
      }
      $data = $this->context->values($source);
      $email = $data['email'] ?? NULL;
      if (!is_string($email) || strlen($email) > 1024) {
        return $empty;
      }
      $key = ContactEmail::key($email);
      if (strlen($key) > 254 || !$this->emailValidator->isValid($key)) {
        return $empty;
      }
      // Serialize first arrivals as well as same-key and hint-family retries.
      $this->database->query('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [
        ':key' => $this->lockPrefix . (ContactEmail::hint($key) ?? $key),
      ]);
      $exact = $this->storage->exactContact($key);
      $mode = $this->context->mode($source);
      // An unset or ineligible owner throws, so the outbox keeps the receipt
      // queued for retry instead of dead-lettering a lead.
      $owner = $this->context->owner();
      if (!$owner) {
        throw new \LogicException('An active Intake Owner with CRM access is required.');
      }
      if (!$exact && $mode !== 'activity_on_linked_only') {
        $name = trim(implode(' ', array_filter([$data['first_name'] ?? '', $data['last_name'] ?? ''], 'is_string')));
        $name = $name !== '' ? $name : (is_string($data['name'] ?? NULL) ? trim($data['name']) : '');
        $this->storage->create('contact', [
          'label' => mb_substr($name !== '' ? $name : $key, 0, 255),
          'organization_name' => is_string($data['organization'] ?? NULL) ? mb_substr($data['organization'], 0, 255) : '',
          'email' => $email,
          'owner' => (int) $owner->id(),
          'source' => 'inbound',
        ], (int) $owner->id());
      }
      // Records immutable claims and locks/re-reads a uniquely matched contact.
      $match = $this->context->claim((int) $source->id());
      if ($match === NULL) {
        if ($mode === 'activity_on_linked_only' && !$exact) {
          // No match is a completed no-op in linked-only mode. Persist that
          // outcome so a later contact or policy change cannot draft a lead.
          $this->receipt($request, $data, $empty);
          IntakeTransaction::commit($transaction);
          return $empty;
        }
        throw new \LogicException('The intake claim result is unavailable; retry the source.');
      }
      $contact = $this->storage->matchedContact($match);
      $result = [
        'state' => !empty($match['merge_hint']) ? 'pending_reconcile' : 'succeeded',
        'contact_id' => $contact ? (int) $contact->id() : 0,
      ];
      $snapshot = $this->context->attribution($source->uuid());
      if ($contact && !$match['merge_hint']) {
        $contact = $this->storage->attributeContact($contact, $source->uuid());
      }
      // A flagged form drafts only when its declared condition holds.
      $when = array_filter($form['opportunity_when'], static fn (string $value, string $element): bool => ($data[$element] ?? NULL) !== $value, ARRAY_FILTER_USE_BOTH) === [];
      // A claim-only form never links, flags or drafts an opportunity.
      $linked = $form['trail'] === 'activity';
      $canDraft = $contact && $linked && $match['allow_opportunity'] && !$match['link_only'] && !$match['merge_hint'] && $when
        && ($mode === 'contact_activity_opportunity' || ($mode === 'flag_opportunity' && $form['opportunity_when'] !== []));
      $opportunity = $contact && !$match['merge_hint'] && $linked
        ? $this->storage->inbound($contact, $canDraft) : NULL;
      if (!$opportunity && $canDraft && $contact) {
        $values = [
          'title' => mb_substr('Inbound: ' . $contact->label(), 0, 255),
          'contact' => (int) $contact->id(),
          'organization_name' => (string) $contact->get('organization_name')->value,
          'owner' => (int) $owner->id(),
          'source' => 'inbound',
          'stage' => 'inbound',
          'next_action' => 'Review inbound draft',
          'next_action_at' => gmdate('Y-m-d\TH:i:s'),
        ];
        if ($snapshot['touch']) {
          $values['first_touch'] = $contact->get('first_touch')->value;
          $values['converting_touch'] = json_encode($snapshot['touch'], JSON_THROW_ON_ERROR);
          $values['content_context'] = json_encode($snapshot['content'], JSON_THROW_ON_ERROR);
          if (!empty($snapshot['content']['nid']) && $this->entities->getStorage('node')->load($snapshot['content']['nid'])) {
            $values['originating_content'] = $snapshot['content']['nid'];
          }
        }
        $opportunity = $this->storage->create('opportunity', $values, (int) $owner->id());
      }
      // Claims are the trail when neither legitimate activity parent exists.
      $parent = $opportunity ? ['opportunity' => (int) $opportunity->id()]
        : ($contact && !$match['merge_hint'] && !$contact->get('client_user')->isEmpty() ? ['client_user' => (int) $contact->get('client_user')->target_id] : []);
      if ($parent && $linked) {
        $claim = $this->storage->claim($source->uuid());
        $values = $parent + [
          'type' => 'note',
          'summary' => 'Intake ' . $source->getWebform()->id() . ' (' . $source->uuid() . "): claimed name: " . ($claim['name'] ?? '') . '; organization: ' . ($claim['organization'] ?? ''),
          'occurred_at' => gmdate('Y-m-d\TH:i:s', (int) $source->getCreatedTime()),
          'idempotency_key' => $request,
        ];
        if ($snapshot['touch']) {
          $values['intake_touch'] = json_encode($snapshot['touch'], JSON_THROW_ON_ERROR);
          $values['content_context'] = json_encode($snapshot['content'], JSON_THROW_ON_ERROR);
        }
        $this->storage->create('activity', $values, (int) $owner->id());
      }
      $result['opportunity_id'] = $opportunity ? (int) $opportunity->id() : 0;
      $this->receipt($request, $data, $result);
      IntakeTransaction::commit($transaction);
      return $result;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      $this->storage->reset();
      throw $error;
    }
  }

  /**
   * Records the completed outcome in the caller's active transaction.
   */
  private function receipt(string $request, array $data, array $result): void {
    $receipt = [
      'request_key' => $request,
      'input_hash' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)),
      'contact_id' => $result['contact_id'],
      'opportunity_id' => $result['opportunity_id'],
      'result_state' => $result['state'],
      'created' => time(),
    ];
    $this->database->insert($this->receipts)->fields($receipt)->execute();
    $this->storage->observeReceipt($receipt);
  }

}
