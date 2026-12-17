---
section: Added
---
The `agency_proposal` module now stores solicitations, compliance requirements, response drafts and submissions. Five actions write them: `recordSolicitation`, `amendSolicitation`, `decideBid`, `draftResponse` and `submitResponse`. An amendment is a new solicitation revision with a new set of requirement rows; earlier rows are kept. Submission requires an approver who is not the author, coverage of every mandatory requirement, and either an open deadline or a recorded late reason. Submissions are immutable and pin the response revision digest; the only adapter is a manual verified receipt. Requirement categories and submission channels are host taxonomy terms. Enabling the module creates no records.
