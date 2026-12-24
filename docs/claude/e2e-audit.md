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

## Second pass: actions no test had run

Server test coverage was 86%, and the everyday actions below had never been
run by a test. Testing them found:

| Area       | Problem                                                                                                              | Fix                                                    | Tests                  |
| ---------- | -------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------ | ---------------------- |
| Prices     | Removing a category discount from a price list was a server error                                                    | Route name matches the relation                        | `EverydaySettingsTest` |
| Accounts   | Editing or removing a job site was a server error                                                                    | The same, and a test over every nested route           | `EverydaySettingsTest` |
| Accounts   | Sales could give a new account a credit limit and terms                                                              | `OrganizationController::withoutCredit`                | `EverydaySettingsTest` |
| Yards      | Saving the default yard with Default unticked left no default                                                        | `LocationController::save`                             | `EverydaySettingsTest` |
| Delivery   | A full postal code in a zone took in its whole area (L9H 7L6 became L9H)                                             | `RentalSettingsController::prefixes`                   | `EverydaySettingsTest` |
| Rentals    | A reservation edited or dragged onto a booked unit stayed double-booked; two people could book the last unit at once | `SaveRental` and `ReserveRental` guard inside the save | `RentalEditingTest`    |
| Rentals    | Dragging a delivery dropped a zone picked by hand                                                                    | `SaveRental`                                           | `RentalEditingTest`    |
| Rentals    | A cancelled rental could still be charged; more than the balance could be recorded                                   | `RentalPayments`                                       | `RentalEditingTest`    |
| Rentals    | A signed rental could change with nothing said                                                                       | `AgreementChanges`                                     | `RentalEditingTest`    |
| Fleet      | Finishing a repair twice overwrote its cost                                                                          | `Maintenance::complete`                                | `RentalEditingTest`    |
| Files      | Any staff member with the link could open a licence; an upload kept the ending it came with                          | `FileController`, `Files::storeUpload`                 | `PrivateFilesTest`     |
| Purchasing | Purchase orders weren't limited to a person's yards                                                                  | `PurchaseOrder` is `HasYard`                           | `EverydaySettingsTest` |

## Third pass: the main flows in a browser

Building the browser runs ([browser-tests.md](browser-tests.md)) found:

- **Rentals:** "Record counter payment" on a reserved rental reloaded the
  page and saved nothing, so a cash customer couldn't be checked out. Its
  form sat inside the rental's own form. Every screen was then checked for
  the same mistake; there were no others.
- **Rentals:** the amount to record stayed at the old balance after a
  price change or part payment.
- **Forms:** some messages named fields by their input names ("The
  delivery address.line1 field is required."). Plain names are in
  `lang/en/validation.php`, and `FieldNamesTest` keeps them complete.

## Records made before this

Nothing already saved was changed, except that existing order lines had
their container deposits filled in. Records that may need a look:

- quotes and reservations for rentals over a weekend or picked up in the
  evening (opening one that hasn't gone out and saving it re-prices it);
- part-shipped orders that were cancelled (their invoices are void);
- pallet balances on accounts whose orders shipped in several loads;
- reserved rentals still showing a balance, where cash was taken at the
  counter but couldn't be recorded;
- reservations that were edited or dragged and may share a unit;
- accounts Sales created, for credit limits nobody approved;
- delivery zones typed with full postal codes (saving the zone again with
  the codes retyped fixes it).

## Access changes

`rentals.agreement.changed` goes with the other rental routes (Rental desk).
Purchase orders follow yard assignments. One more new route,
`orders.cancel-rest`, is for the roles that can cancel orders
(Owner, Admin, Sales). See costs and margins now also covers page data.

## Security notes

- `counter.prices` checks the yard with `YardScope`.
- `FileController` checks who may open licences, agreements, signatures and
  clock-in photos. Uploads are named for their contents.
- `CostVisibilityTest` sweeps every demo-yard page for costs, as Sales.

## Decisions

- `decisions/2026-12-23-cancel-only-what-is-left.md`
- `decisions/2026-12-23-pallet-credit-at-rate-charged.md`
- `decisions/2026-12-23-changed-after-signing.md`
- `decisions/2026-12-23-purchasing-by-yard.md`
- Proposed: `decisions/2026-12-23-till-takes-the-server-total.md`,
  `decisions/2026-12-23-empty-containers-come-back-alone.md`,
  `decisions/2026-12-23-dates-follow-the-yards-clock.md`,
  `decisions/2026-12-23-charge-only-the-accounts-contacts.md`,
  `decisions/2026-12-23-no-rental-overpayment.md`,
  `decisions/2026-12-23-private-files-by-role.md`

## UAT rows

| #     | Feature | What to check                                                                                                           | Who        | Result |
| ----- | ------- | ----------------------------------------------------------------------------------------------------------------------- | ---------- | ------ |
| PAY-2 | Counter | With Stripe Tax on, the counter's total for a pallet sale matches the receipt, and the card terminal took that much     | Jon        |        |
| TAX-2 | Returns | HST on a cancelled remainder, and on a return mixing taxed and untaxed goods, is credited the way an accountant expects | Accountant |        |
| RN-1  | Rentals | Whether keeping a signature after the price, dates or equipment change is enough under the yard's rental terms          | Lawyer     |        |
