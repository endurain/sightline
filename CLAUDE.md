# Vantage: notes for Claude Code

Privacy-first multi-touch attribution plugin for WordPress (renamed from
"Sightline" at 0.6.0). Read this first, then `docs/BUILD_LOG.md`.

## Where things are

| Doc | What it's for |
|---|---|
| `docs/BUILD_LOG.md` | **Source of truth for status.** Phase table, decisions log, issues log (#1-#34), test checklists, "Known gaps / next work" at the bottom |
| `BUILD_PLAN.md` | Original phased plan (Phases 0-7) and architecture rules |
| `docs/DEV_NOTES.md` | Architecture diagrams, file map, conventions |
| `docs/USER_GUIDE.md` | Customer-facing guide, incl. "Accuracy and known limits" |
| `docs/internal/` | Roadmap + competitor review. **Gitignored** (repo is public); exists on the dev machine only |

Planning briefs, the risk register (`VANTAGE_RISKS.md`), messaging and business docs
live outside the repo; the owner pastes them in when relevant. The risk register's
numbers appear in BUILD_LOG as "R#" or "register #".

## Status (2026-12-02)

- Version **0.8.2** on branch `phase-5` (pushed; `main` is still at 0.5.0, not merged).
- Built: Phases 0-5 (capture, ingestion, forms, iframe attribution, reports API,
  admin dashboard) + risk-register Tier 1 hardening + conversions from
  Formidable / Fluent / Ninja / Elementor Pro (0.8.1) + CRM fields filled in
  all form plugins, values sanitized (0.8.2).
- Next: see "Known gaps / next work" in BUILD_LOG (Tier 1 brief leftovers, the
  bootstrap-endpoint decision, Phase 6, pre-ship blockers #8 #15 #34).
- `includes/data/crawler-patterns.php` is generated but **not wired in yet**.

## Architecture rules (don't break these)

- **Sink pattern:** the REST controller never writes the DB; it hands data to a
  `Vantage_Sink` (default `Vantage_DB_Sink`). Keeps a hosted version possible.
- **`capture.js` and `iframe-attribution.js` contain no WordPress code.** Config
  arrives via `window.VantageConfig`.
- **Nothing per-visitor in page HTML** (no nonce, no visitor values): pages are
  served from full-page caches. /collect is cache-safe by design.
- **Email is never stored**, only `HMAC-SHA256(pepper, email)`. Say
  "pseudonymous", never "anonymous".
- Reports never return `hashed_email`. Visitor labels (campaigns etc.) are
  untrusted: build DOM with `textContent`, `esc_*` in PHP.
- Channel colors are assigned once per channel and persisted; never color by rank.

## Conventions

- Prefixes: tables `vt_`, classes `Vantage_`, options/hooks `vantage_`.
- Bump `VANTAGE_VERSION` per phase/fix batch; `VANTAGE_DB_VERSION` only on schema change.
- Owner style for docs/copy: plain, technical, **no em dashes**.
- Commit to a branch, not `main`; the owner decides merges.

## Testing: how and the gotchas

`tests/` has end-to-end checks for the form integrations (see `tests/README.md`;
run `sh tests/run.sh` with the env vars set; this machine's values are in the
site-level CLAUDE.md). Older phases were verified with suites that were lost, so
they have no automated tests yet. How things are verified:

- PHP: load `wp-load.php` from the CLI and call classes / `rest_do_request()`.
- Live HTTP: POST to `/wp-json/vantage/v1/collect` with an `Origin` of the site.
- Browser: headless Chrome via `puppeteer-core`.
- Tag test traffic with `vt_selftest` in the landing URL and delete it after;
  the seed data is 2,000 visitors / 4,132 touches / 431 conversions.

Gotchas that each cost real time:
- **Headless Chrome is filtered by Vantage itself** (UA "HeadlessChrome",
  `navigator.webdriver`). Set a normal UA and launch with
  `--disable-blink-features=AutomationControlled` (per-page overrides don't
  reach prerendered pages).
- **`networkidle0` never fires**: CDP never marks capture.js's `keepalive` fetch
  finished. Wait for `load` plus the /collect response.
- **Puppeteer request interception breaks every subresource** after a
  `respond()`ed navigation. Serve test pages as static files in the web root
  instead (that is also how page caches serve HTML).
- **The dev site is http**, so `https://` referrers arrive empty (browser
  downgrade rule). Use `http://` referrers in tests.
- `crypto.randomUUID` doesn't exist on http pages; capture.js has a fallback.
- The shell is zsh: unquoted `$var` lists don't word-split; macOS grep `-Z`
  doesn't NUL-separate. Use `find -exec`.
- The REST admin cookie for tests expires after 2 hours.
