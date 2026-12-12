# Intake composition

Default `agency_intake.*` container services stay unavailable. Hosts qualify
installed mappings through `IntakeComposition` before replacing a hatch.

| Helper | Requires | Returns |
| --- | --- | --- |
| `assertOutboxTable` / `outboxReceipts` | Existing table with the outbox receipt columns | `OutboxReceipts` |
| `outboxActions` | Qualified receipts plus lock prefix | `OutboxActions` |
| `requestDelivery` | Host key-value collection plus lock prefix | `RequestDelivery` |
| `tools` | Delivery marker collection | `MappedIntakeTools` |

`MappedIntakeOutbox` binds resolve/prepare/effect closures to the outbox writers
and keeps missing or foreign receipts as `not_found`. `MappedIntakeTools`
confirms occupancy without returning vendor identifiers or submission payloads.

Enabling `agency_intake` still copies no host data and transfers no authority.
Webform presentation and JSM gateways remain host adapters.
