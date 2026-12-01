# Scoped commercial tool queries

`ToolRecordQueries` owns bounded opportunity listing and current billing
completeness lookup inside an authenticated ToolSession operation. Hosts supply
installed entity/field mappings, current credential and owner assignment, time,
queue age, current client-role authority and the private checklist projection.
The default commercial hatches remain unchanged and no provider is activated.

Listing validates the same ToolSession vocabulary, builds an AND-root queue,
applies assigned-owner and prospect restrictions, bounds the cursor/page and
reloads source records after clearing their caches. The projection callback must
check current record access and the active ToolSession disclosure budget. Current
credential and configured owners are rechecked between records and before return.
A finance credential cannot list opportunities, even when the result would be empty.

Completeness requires exactly one current mapped client profile. It reloads the
profile, verifies its bundle and client identity, requires current client-role
authority, and confines the engagement seat to its assigned account manager.
The missing-fields adapter returns field names only. Results contain fixed review
booleans and those names; no tax identifiers, account values or private documents.
Credential or assignment drift refuses a prepared result. These reads do not
approve billing, create invoices or execute a payment.

Six portable real-storage cases cover owner/prospect filters, invalid and
financial-seat reads, current profile changes, duplicate profiles, manager
reassignment and credential drift. The retained host Pipeline suite supplies
integration coverage alongside the tool-session rollback and disclosure checks.
