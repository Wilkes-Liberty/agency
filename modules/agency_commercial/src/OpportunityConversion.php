<?php

declare(strict_types=1);

namespace Drupal\agency_commercial;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Atomic opportunity conversion through qualified identity/document adapters.
 */
final class OpportunityConversion {

  /**
   * Constructs a mapped conversion writer without provisioning or transport.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   Connection shared by all local business writes and required evidence.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   Installed entity definitions and storage.
   * @param string $opportunityType
   *   Installed revisioned source with stage, won_client, sow_document,
   *   sow_revision and contact fields.
   * @param string $contactType
   *   Installed contact with the client_user reference field.
   * @param \Closure $authorize
   *   Current authorization receiving the freshly locked opportunity.
   * @param \Closure $eligible
   *   Current client eligibility for an exact replay.
   * @param \Closure $prepare
   *   Locks and qualifies the existing client, signed document and account
   *   subject, issues the local account once and returns the document revision.
   *   Receives client ID, document ID and original account request key.
   * @param \Closure $persist
   *   Guarded save with required evidence; receives record and revision reason.
   * @param list<string> $relatedTypes
   *   Adapter storage caches cleared at transaction completion.
   */
  public function __construct(
    private readonly Connection $database,
    private readonly EntityTypeManagerInterface $entities,
    private readonly string $opportunityType,
    private readonly string $contactType,
    private readonly \Closure $authorize,
    private readonly \Closure $eligible,
    private readonly \Closure $prepare,
    private readonly \Closure $persist,
    private readonly array $relatedTypes = [],
  ) {}

  /**
   * Commits an existing client/document linkage or returns its exact retry.
   */
  public function convert(int $id, int $revision, int $clientId, int $documentId, string $request): ContentEntityInterface {
    $storages = [];
    foreach (array_unique([$this->opportunityType, $this->contactType, ...$this->relatedTypes]) as $type) {
      $storages[] = $this->entities->getStorage($type);
    }
    $clear = static function () use ($storages): void {
      foreach ($storages as $storage) {
        $storage->resetCache();
      }
    };
    $transaction = $this->database->startTransaction();
    $this->database->transactionManager()->addPostTransactionCallback($clear);
    try {
      $record = $this->locked($this->opportunityType, $id);
      if (!(($this->authorize)($record))) {
        throw new AccessDeniedHttpException();
      }
      if ($record->get('stage')->value === 'won') {
        if ((int) $record->get('won_client')->target_id !== $clientId || (int) $record->get('sow_document')->target_id !== $documentId) {
          throw new \LogicException('This opportunity is already linked to another conversion.');
        }
        if (!(($this->eligible)($clientId))) {
          throw new \InvalidArgumentException('Choose an unprivileged client account.');
        }
        IntakeTransaction::commit($transaction);
        return $record;
      }
      if ((int) $record->getRevisionId() !== $revision || $record->get('stage')->value !== 'sow') {
        throw new \LogicException('Reload the opportunity and complete the SOW stage before conversion.');
      }
      $documentRevision = ($this->prepare)($clientId, $documentId, $request);
      if (!is_int($documentRevision) || $documentRevision < 1) {
        throw new \LogicException('Conversion requires a qualified document revision.');
      }
      $record->set('won_client', $clientId)->set('sow_document', $documentId)
        ->set('sow_revision', $documentRevision)->set('stage', 'won');
      ($this->persist)($record, 'Operator confirmed executed SOW and client identity.');
      $contactIds = array_map('intval', array_column($record->get('contact')->getValue(), 'target_id'));
      sort($contactIds, SORT_NUMERIC);
      foreach ($contactIds as $contactId) {
        $contact = $this->locked($this->contactType, $contactId);
        if (!$contact->get('client_user')->isEmpty() && (int) $contact->get('client_user')->target_id !== $clientId) {
          throw new \LogicException('Reconcile the contact’s existing client link before conversion.');
        }
        if ($contact->get('client_user')->isEmpty()) {
          $contact->set('client_user', $clientId);
          ($this->persist)($contact, 'Linked by operator-confirmed opportunity conversion.');
        }
      }
      IntakeTransaction::commit($transaction);
      return $record;
    }
    catch (\Throwable $error) {
      IntakeTransaction::rollBack($this->database, $transaction);
      $clear();
      throw $error;
    }
  }

  /**
   * Locks the installed SQL row and loads its authoritative current values.
   */
  private function locked(string $type, int $id): ContentEntityInterface {
    $definition = $this->entities->getDefinition($type);
    $table = $definition->getBaseTable();
    $key = $definition->getKey('id');
    if (!$table || !$key || ($type === $this->opportunityType && !$definition->isRevisionable())) {
      throw new \LogicException('Conversion requires mapped SQL content storage.');
    }
    $query = $this->database->select($table, 'r')->fields('r', [$key])->condition($key, $id);
    $query->forUpdate();
    if (!$query->execute()->fetchField()) {
      throw new \InvalidArgumentException('Conversion record is unavailable.');
    }
    // A locked read must not reuse a persistent pre-lock snapshot.
    $this->entities->getStorage($type)->resetCache([$id]);
    $record = $this->entities->getStorage($type)->loadUnchanged($id);
    if (!$record instanceof ContentEntityInterface) {
      throw new \LogicException('Conversion storage returned an invalid record.');
    }
    return $record;
  }

}
