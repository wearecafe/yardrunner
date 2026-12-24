# Link previews

Status: built (Dec 2026).

What shows when someone pastes a link into a text, Slack, LinkedIn or an
email: a title, a line of description and a 1200 x 630 image. Every public
page has its own.

## Scope

| Page                              | Image                                             | Look                       |
| --------------------------------- | ------------------------------------------------- | -------------------------- |
| Home                              | `public/og-image.png`                             | Dark, wordmark and tagline |
| Help center, categories, articles | `/share/help….png`: title, summary, category      | Dark                       |
| Log in, register, demo            | `/share/{page}.png`                               | Dark                       |
| Password reset, two-factor        | `public/og-image.png`                             | Dark                       |
| Booking page, portal sign-in      | `/share/yard/{slug}/booking.png`, `…/portal.png`  | The yard's brand           |
| Quote and rental agreement links  | `/share/yard/{slug}/quote.png`, `…/agreement.png` | The yard's brand           |
| Anything behind a sign-in         | No preview                                        |                            |

## How it's built

- `App\Share\ShareCards` holds every card's words. `App\Support\ShareMeta`
  puts them in the page's tags (`app.blade.php`), and
  `ShareImageController` draws the image from the same card, so the two
  always agree.
- `App\Share\CardImage` draws with PHP's GD extension (on Laravel Cloud by
  default) from `resources/share`: the background (`background.svg` is its
  source) and the fonts, Archivo for YardRunner and IBM Plex Sans for yards,
  both under the SIL Open Font License. About 20 ms and 40 KB an image.
- An image's address ends in `?v=` and a hash of its words and brand. Chat
  apps and the edge cache keep images by address, so a new title or logo gets
  a new address. Old or made-up addresses redirect to the current one without
  drawing anything.
- A yard's image follows its Settings → Branding: logo, primary colour and
  header style (light or brand). Without a logo, or with one over 12
  megapixels or unreadable, the yard's name carries it.

**To add a public page:** give it a card in `ShareCards` and its component in
`ShareMeta::card()`. New help articles need nothing. **To change the design:**
edit `CardImage` and bump `ShareCard::DESIGN`.

Chat apps keep a preview they've already fetched, some for days. LinkedIn's
Post Inspector and Facebook's Sharing Debugger refresh theirs.

## Decisions

- `decisions/2026-12-23-link-previews-dark-look.md`
- `decisions/2026-12-23-link-previews-yard-brand.md`
- `decisions/2026-12-23-link-previews-private-links.md`
- `decisions/2026-12-23-link-previews-drawn-on-request.md` (proposed)
- `decisions/2026-12-23-link-previews-general-image.md` (proposed)

## Access changes

None.

## Security notes

- Two guest routes, both GET, in the `marketing` group (no session or
  cookies, edge-cached, throttled 120/min). Listed in
  [security.md](security.md#guest-routes).
- A quote's or agreement's image address names the yard, never the token.
  Its tags and image leave out the customer, number and amount.
- The booking image answers 404 while Rentals is off, as the page does.
- Logos are decoded only from files the yard uploaded (PNG or JPG), with a
  size limit.
- Tests: `tests/Feature/ShareImageTest.php`, `tests/Feature/ShareMetaTest.php`.

## UAT rows

Results are Jon's to fill in. IDs: `demo-and-uat.md` → UAT row IDs.

| #    | What to check                                                                                                                                                                   | Who | Result |
| ---- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --- | ------ |
| MK-2 | On yardrunner.ca, paste a help article, the demo yard's booking page and a quote link into iMessage, Slack and LinkedIn: each shows its own image, and the text is easy to read | Jon |        |
| MK-3 | A real yard's logo looks right on its booking preview, with both the Light and Brand header styles                                                                              | Jon |        |
