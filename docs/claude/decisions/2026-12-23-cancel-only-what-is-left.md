# Cancelling a part-shipped order cancels only what’s left

Status: confirmed
Date: 2026-12-23
Area: Orders
Decided by: Jon Moore

**Decision:** Once any of an order has shipped, cancelling it cancels only the unshipped part. What went out stays on the invoice. The rest is credited with its tax, deposits and pallet usage fees, and the credit comes off what the order still owes.

**Turned down:** Blocking the cancel until the shipped goods come back as a return; letting owners and admins cancel everything with a logged reason.

**Source:** `docs/claude/e2e-audit.md`.
