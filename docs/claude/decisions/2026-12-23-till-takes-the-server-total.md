# The counter takes the total the server works out

Status: proposed
Date: 2026-12-23
Area: Orders
Decided by: Claude, at build

**Decision:** The counter asks the server to price the cart as it changes (account prices, pallet usage fees, tax and deposits) and shows that total before payment. Checkout sends the total back, and the sale is refused if it no longer matches. With Stripe Tax on, the tax for a cart is remembered for 10 minutes, because Stripe bills per calculation.

**Turned down:** Working tax and deposits out in the browser; adding deposits at checkout after the cashier has taken the money.

**Source:** `docs/claude/e2e-audit.md`.
