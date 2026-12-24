# Browser runs

Status: built. The main flows, done in Chrome as the demo yard's people on
every pull request. They catch what the PHP tests can't: a button that
sends nothing, a total on screen that differs from the sale, a blank page.

| Flow       | File                             | What it does                                                                                                               |
| ---------- | -------------------------------- | -------------------------------------------------------------------------------------------------------------------------- |
| Till       | `tests/Browser/counter.spec.ts`  | Cash with a deposit and change, pallets and layers, account price, credit hold and override, junk quantity                 |
| Returns    | `tests/Browser/returns.spec.ts`  | An empty bulk bag, then full ones; the credit on screen is the credit recorded                                             |
| Rentals    | `tests/Browser/rental.spec.ts`   | Quote, licence, signature, a change after signing, cash, check-out, check-in with fuel out of the deposit                  |
| Deliveries | `tests/Browser/delivery.spec.ts` | Order with a zone fee, picking, loading, dragging onto a truck, proof of delivery on the driver's phone, the invoice total |

Any script error, server error or form inside a form fails the flow it
happens in (`tests/Browser/support/yard.ts`).

## Run them

```bash
npm run build
npm run test:browser                    # all, or add a name: -- rental
npm run test:browser -- --ui            # step through one
```

- Each run rebuilds the demo yard in the database your `.env` names, then
  starts its own server on port 8123. Payments, tax, texts and email are
  stand-ins (`support/app-env.ts`); nothing is sent.
- It uses the Chrome on the machine. Elsewhere, set
  `PLAYWRIGHT_CHROME_PATH`.
- Results of a failure (screenshot, trace) are in
  `storage/browser-tests/results`.

## Adding one

Add a flow when a feature has a job people do from start to finish. Work as
a demo person (`signIn`), find controls by their labels, and check the
amounts. Write the sum in a comment. Rules and edge cases stay in PHP
tests, which are faster.

## Not covered

Real Stripe and QuickBooks, the contractor portal, online booking, time
clock, purchasing and phones other than Chrome's phone size.
