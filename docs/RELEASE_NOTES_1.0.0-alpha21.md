# Agency 1.0.0-alpha21 — release preparation

This candidate moves reusable opportunity and activity value definitions into
Agency Commercial. It follows alpha20 preparation
`1f1f765b9c0c6d9a2795e9001156e44f999553c3` and includes reviewed source
`e38e67d80fdff7bdb38f6c642fd740c8f25f3b92`.

`PipelineFieldDefinitions` preserves revisionable values, validation, form
widgets, vocabularies and read-only intake attribution. Reference targets are
explicit. Consumers retain entity identity, access policy, installed names,
integration-specific labels and selection handlers. Document and content
references do not transfer ownership; absent financial values are not inferred.

The existing consumer pipeline journeys and complete field-definition comparison
pass eight tests / 201 assertions on Drupal 11.4 with PostgreSQL. A disposable
Drupal 10.6 qualification passes one test / 83 assertions for definitions and
non-reference SQL schemas; reference targets are exercised by the complete
consumer installation. PHPCS, targeted static analysis and Composer validation
pass. Independent findings review is clear, and the runtime passed all six
required Drupal/database lanes. Final preparation checks and archive comparison
must also pass before tagging.

The factory registers no entity, route, permission or storage schema. Native
opportunity/activity history, business writers, caller adoption and operational
qualification remain separate work. This release does not establish source
authority transfer, production writer exclusion or a completed CRM provider.

Canonical record: [commercial extraction](https://www.drupal.org/project/agency/issues/3637787).
See [Agency Commercial](../modules/agency_commercial/README.md).
