# Commercial record validation

`RecordValidation` enforces commercial field and reference invariants over
explicitly mapped installed content types. The mapping names each type as
contact, opportunity or activity. Unknown mappings fail closed. The class
installs no schema, service or permission and does not save the record.

Drupal field constraints remain active. Explicitly verified reference fields
may bypass only `ValidReferenceConstraint`; length, required and other
constraints still refuse invalid input. Agent references must resolve to
existing entities, and mapped commercial references must pass the supplied
current-access adapter. Owner eligibility is a separate current-policy adapter.

An opportunity requires a contact or organization, a next action while active,
a review date while active or parked, a reason when lost or parked, and client,
signed-document and revision references when won. Activities select exactly one
opportunity or client parent. Provider-specific reference formats remain in a
required metadata adapter, invoked for every mapped kind after its shape checks;
failures propagate without disclosing values.
Signed-document verification and authority to write protected fields remain
separate controls; satisfying record shape does not grant either authority.

The host must invoke validation from its guarded persistence path, including
imports and tools. `CommercialRecordValidationTest` uses installed Drupal field
definitions and actual entities to exercise current owner revocation, agent
reference denial, unrelated field constraints, stage requirements, document
references, operator reference exemptions, activity parent cardinality and
provider refusal for both opportunities and activities.
