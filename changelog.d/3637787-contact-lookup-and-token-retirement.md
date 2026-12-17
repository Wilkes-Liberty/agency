---
section: Added
---
Agency Host accepts an optional `agency_host.contact_lookup` service (`ContactLookupInterface`). When a host defines one, the default contact policy refuses a known contact unless exactly one personal, unrestricted record allows contact. Unknown emails are still allowed, and without a lookup the policy is unchanged.

Binding history reads identity tokens from `agency_host.identity_tokens` once the former `chronicle_agency.identity_tokens` object no longer exists. A host that keeps its issuer in a runtime override can now complete the governed adapter retirement after uninstalling the former module.
