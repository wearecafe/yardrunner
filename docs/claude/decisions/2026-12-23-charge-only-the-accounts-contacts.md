# Only an account’s own contacts can charge to it

Status: proposed
Date: 2026-12-23
Area: Orders
Decided by: Claude, at build

**Decision:** An order on account with a contact is refused when that person isn’t a contact on the account. The order can still go through with no contact.

**Turned down:** Accepting any customer, which skipped the contact’s charge rights.

**Source:** `docs/claude/e2e-audit.md`.
