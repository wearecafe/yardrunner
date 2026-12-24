# Browser runs use Playwright, in their own CI job

Status: proposed
Date: 2026-12-23
Area: Process
Decided by: Claude, at build

**Decision:** Playwright drives the Chrome already on the runner, in a `Browser run` job beside the suite, against the demo yard.

**Turned down:** Laravel Dusk (its tests can't share the app's TypeScript checks); running inside the `ci` job, which would make every pull request wait longer.

**Source:** `docs/claude/browser-tests.md`.
