# End-to-end audit, December 2026

Status: built. A full test of the app (every screen as each demo role, the
counter in a browser, and calculations checked against independent
arithmetic), and the fixes for what it found.

## What was wrong and what changed

| Area        | Problem                                                                                                   | Fix                                                           | Tests                 |
| ----------- | --------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------- | --------------------- |
| Counter     | Deposits, pallet usage fees and tax exemptions weren't in the total; with Stripe Tax on, no tax was shown | `CounterQuote`; the sale is refused if the total moved        | `CounterTotalsTest`   |
| Counter     | No way to give an override reason; $0 sales refused; "$NaN" on junk quantities                            | Reason field, `ApplyPayments`, `typedQuantity`                | `CounterTotalsTest`   |
| Orders      | Cancelling a part-shipped order voided the invoice for goods that had gone                                | `CancelRemainder` ("Cancel the rest")                         | `CancelRemainderTest` |
| Orders      | Cancelling left the pick list in the queue, where it could still be loaded                                | `CancelOrder::dropPickLists`                                  | `CancelRemainderTest` |
| Orders      | Any customer could be named as the contact on an account charge                                           | `Customer::buysFor` at confirmation                           | `CounterTotalsTest`   |
| Rentals     | Saved in UTC, so weekend rates and free Sundays were wrong and could differ from the preview              | `RentalPricer` counts on the yard's wall clock                | `BusinessDayTest`     |
| Dates       | From about 7 pm the server used tomorrow's date                                                           | `BusinessDay`                                                 | `BusinessDayTest`     |
| Dates       | Calendar dates (due dates, credit dates, quote expiry) showed a day early in the browser                  | `formatDate`                                                  | `format.test.ts`      |
| Receivables | The statement page, and invoices for accounts with no street address, were blank                          | Addresses sent as lists                                       | `BusinessDayTest`     |
| Receivables | Container deposits were never credited                                                                    | `order_lines.container_deposit_cents`, "Empty container only" | `DepositReturnsTest`  |
| Receivables | A pallet split over loads counted more than once; pallets were credited at today's rate                   | `PalletCount`, `PalletLedger::held`                           | `DepositReturnsTest`  |
| Receivables | Restocking fee tax was spread over untaxed goods; returns in parts could credit a cent too much           | `ProcessReturn`, `ReverseSalesTax`, `QuickBooksPusher`        | `DepositReturnsTest`  |
| Access      | Costs were in the page data of orders, products and stock for people without See costs and margins        | Hidden from the props                                         | `CostVisibilityTest`  |
| Stock       | The product editor counted goods that had already shipped as committed                                    | `ProductEditor`                                               |                       |
| Driver app  | Stop cards ran off the right edge of a phone                                                              | Layout                                                        | Browser run           |
| Packages    | Three npm advisories (1 critical, 2 high)                                                                 | vite-plus 1.5.1, es-toolkit, ws                               | `npm audit`           |

## Records made before this

Nothing already saved was changed, except that existing order lines had
their container deposits filled in. Records that may need a look:

- quotes and reservations for rentals over a weekend or picked up in the
  evening (opening one that hasn't gone out and saving it re-prices it);
- part-shipped orders that were cancelled (their invoices are void);
- pallet balances on accounts whose orders shipped in several loads.

## Access changes

One new route, `orders.cancel-rest`, for the roles that can cancel orders
(Owner, Admin, Sales). See costs and margins now also covers page data.

## Security notes

- `counter.prices` checks the yard with `YardScope`.
- `CostVisibilityTest` sweeps every demo-yard page for costs, as Sales.

## Decisions

- `decisions/2026-12-23-cancel-only-what-is-left.md`
- `decisions/2026-12-23-pallet-credit-at-rate-charged.md`
- Proposed: `decisions/2026-12-23-till-takes-the-server-total.md`,
  `decisions/2026-12-23-empty-containers-come-back-alone.md`,
  `decisions/2026-12-23-dates-follow-the-yards-clock.md`,
  `decisions/2026-12-23-charge-only-the-accounts-contacts.md`

## UAT rows

| #     | Feature | What to check                                                                                                           | Who        | Result |
| ----- | ------- | ----------------------------------------------------------------------------------------------------------------------- | ---------- | ------ |
| PAY-2 | Counter | With Stripe Tax on, the counter's total for a pallet sale matches the receipt, and the card terminal took that much     | Jon        |        |
| TAX-2 | Returns | HST on a cancelled remainder, and on a return mixing taxed and untaxed goods, is credited the way an accountant expects | Accountant |        |
