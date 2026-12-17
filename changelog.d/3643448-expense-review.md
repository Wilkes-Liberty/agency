---
section: Added
---
Expense submission, review and reimbursement requests. `agency_expense` adds `submitExpense`, `approveExpense`, `rejectExpense` and `requestReimbursement`, local grants `record agency expenses` and `review agency expenses`, a list-field status, a File Gate receipt reference, an expense category vocabulary with no terms, and a payment-engine obligation queue. Only a normalized settled payment outcome marks an expense reimbursed. `recordExpense` now requires an active assignment. On upgrade, roles holding `coordinate agency expenses` receive `record agency expenses`; the review grant must be granted explicitly. Installations supply the assignment and engagement review answers through the `agency_expense.assignment_authority` service; the default refuses.
