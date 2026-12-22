---
section: Added
---
For #3648861 career postings have a `deadline_required` policy. Existing and new postings require a deadline by default. A posting with the policy turned off can be published without a close date and accepts role-bound applications until it is closed, paused or filled. A deadline that is present is still enforced. Run database updates to add the field (`agency_recruiting_update_11001`).
