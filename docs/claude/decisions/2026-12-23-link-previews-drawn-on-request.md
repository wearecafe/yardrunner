# Preview images are drawn on request and cached by content

Status: proposed
Date: 2026-12-23
Area: Link previews
Decided by: Claude, at build

**Decision:** The app draws each image with PHP's GD extension when it's first asked for. Its address carries a hash of its content, the edge caches it, and any other address redirects to the current one.

**Turned down:** Drawing them at build time (yards change their brand between deploys); a headless browser or an outside image service.

**Source:** `docs/claude/link-previews.md`.
