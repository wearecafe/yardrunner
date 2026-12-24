# Calendar dates follow the yard’s time zone

Status: proposed
Date: 2026-12-23
Area: Orders
Decided by: Claude, at build

**Decision:** Anything that writes or compares a calendar date (prices in effect, invoices, credit notes, quotes, aging, rental days) uses today in the business’s time zone, through `App\Tenancy\BusinessDay`. Rental days are counted on the wall clock, so 9 to 9 is one day when the clocks change.

**Turned down:** Changing the app’s time zone from UTC, since tenants can be in different zones.

**Source:** `docs/claude/e2e-audit.md`.
