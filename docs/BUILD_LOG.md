# Vantage — Build Log

Running record of phase status, decisions, and issues. Update as you go.
See `BUILD_PLAN.md` (repo root) for the full phase plan.

## Phase status

| Phase | What | Status | Tested |
|-------|------|--------|--------|
| 0 | Scaffold, schema, seeder | Done | Yes — seeded 2,000 visitors / 4,165 touches / 428 conversions |
| 1 | Client-side capture (framework-agnostic JS) | Done | Yes — getTouches() showed 2 touches, first preserved, dedupe ok |
| 2 | REST ingestion endpoint + sink pattern | Done | Yes — POST /collect returned 200, `{"ok":true,"visitor_id":2002,"inserted":1}` |
| 3 | Forms + identity resolution + iframe attribution | Done (pass 1 forms/identity, pass 2 iframe attribution) | Yes — pass 1: CF7 + WPForms; pass 2: 14/14 headless-Chrome checks with stubbed Pardot/HubSpot (2026-11-19). Not yet tried against a live Pardot/HubSpot account; Gravity Forms not tested |
| 4 | Reporting backend (incl. traffic/drop-off) | Done | Yes — 51/51 fixture assertions; all 423 seed conversions match raw SQL; REST auth/validation checked (2026-11-20) |
| 5 | Admin dashboard (Sankey + traffic view) | Done | Yes: 23/23 headless-Chrome checks (tiles/Sankey/traffic match the API under every filter, fold keeps column totals, XSS probe inert) + 19/19 filter-API checks vs raw SQL (2026-11-24) |
| 6 | Privacy, settings, retention, deletion | Done (0.10.0), except a per-form tracking choice (#45) | Yes: `data-rights-test.php` 41 checks (retention, erasure/export, pepper states, uninstall), `consent-client.js` 26 browser checks against the WP Consent API 2.1.0 with a simulated banner, `admin-privacy.js` 12 (2026-12-03). Each new test shown to fail against deliberately broken code. Real banners (Complianz, CookieYes) not yet tried (#46) |
| F2 | Form fields use the customer's own names: mapping in Settings > Form fields, standard utm_* (last touch) and click ids by default, vt_* kept; iframe URLs get the same (0.12.0) | Done | Yes: `fields-test.php` 20, `fields-client.js` 21 browser checks (2026-12-04; first logged as 22 and 23, corrected 2026-12-14, #77). Each shown to fail against broken code. Real form plugins submitting plain names: same matching as the tested vt_* names, not resubmitted per plugin; Ninja Field Keys with custom names untested |
| C1 | Visitors without consent: cookieless visit counts, landing-page form credit (0.11.0) | Done, except estimated totals (#55) | Yes: `cookieless-test.php` 33 checks (counter, visits report, form credit via $_POST / Fluent / Ninja, settings, summary, erasure, retention, schema upgrade 1 to 2 on a throwaway prefix), `cookieless-client.js` 22 browser checks (CF7 and Ninja submissions, reloads, internal pages, consent on the page, each setting), `admin-privacy.js` extended for the new setting (2026-12-03). Each new test shown to fail against deliberately broken code. Other form plugins in this mode #54; legal basis #57. 0.11.1 (2026-12-04): All visits tile, demo data without consent, journey stats leave those conversions out (#59-#60): `seeder-test.php` 12, `admin-dashboard.js` 8 |
| R1 | Top converting pages: pages ranked by conversions sent from them; REST `reports/pages`, dashboard card, AI tool `get_top_pages` (0.13.0, #68) | Done | Yes: `pages-report-test.php` 17, `admin-dashboard.js` +2, `mcp-client.js` +2 (2026-12-04). Each shown to fail against broken code |
| R2 | AI chats as a channel type: medium "ai" (chatgpt / ai, perplexity / ai...) by referrer, Android app or ChatGPT's utm_source (0.14.0, #69) | Done | Yes: `channels-test.php` 32 (2026-12-06), first tests of the channel rules since Phase 4's were lost. Each AI rule shown to fail against broken code |
| U1 | Updates from GitHub releases, signed: the Updates screen and auto-updates install only a release whose zip matches a manifest signed with the owner's Ed25519 key (0.15.0, #71) | Done (owner key added 2026-12-08) | Yes: `updater-test.php` 26 (2026-12-06), through WordPress's own update check with mocked HTTP. Each check shown to fail against broken code. Not yet run against a real GitHub release or a real install |
| S1 | Security review (#34): manual line-by-line review of the whole plugin, 2026-12-08; fixes #72-#75 (0.15.1); #76 open | Done, except #76 (seed button, owner: remove before going live) | Yes: `security-test.php` 13, `capture-cookie.js` 4, `mcp-client.js` +4 (2026-12-08). Each fix shown to fail against the old code |
| 7 | Hosted dashboard / SaaS | Parked | — |
| T1 | Risk register Tier 1 (#1-#6): cache, Safari, click ids, bots, timezone, spoofing | Done (0.8.0) | Yes: 82 server + 30 HTTP + 17 browser checks (2026-11-24); limits logged as #16-#27 |
| A1 | AI assistant endpoint (MCP server, API keys) | Done (0.9.0), v1: API keys | Yes: official MCP SDK client 29 checks, PHP 10, settings UI 10 (2026-12-02). Not yet tried from Claude/ChatGPT apps against a public HTTPS site (#38) |
| P1 | No personal data in stored URLs / UTMs (#32) | Done (0.8.4) | Yes: privacy 34 checks (rules, /collect, forms, old-row scrub) + 16 browser checks (browser copy of the rules matches PHP; real visit clean in storage and DB) (2026-12-02) |
| T1b | Tier 1 brief leftovers: staff exclusion, maintained bot list, /collect body cap, form-path UUID check (#30); found and fixed the backlog-loss bug (#37) | Done (0.8.3) | Yes: `tests/` (bots 42, ingest 17, client 8 checks; all form tests re-run) (2026-12-02) |
| F1 | More form plugins: Formidable, Fluent Forms, Ninja Forms, Elementor Pro; CRM fields filled in all of them (0.8.2) | Done (0.8.1, 0.8.2) | Yes for Formidable 7.1.1, Fluent 6.2.17, Ninja 3.16.2 (+ CF7/WPForms regression), valid and rejected submissions in headless Chrome (2026-12-02). Elementor Pro: stand-in record only (#35) |

## Current version: 0.15.1

## Decisions log

- **Updates come from GitHub releases, signed** (owner, 2026-12-06). The
  plugin header `Update URI` points at the repo, so wordpress.org never
  updates it; `Vantage_Updater` offers the latest release through the normal
  Updates screen and auto-updates. A release is offered and installed only if
  `vantage-X.Y.Z.zip.sig` holds { version, SHA-256 of the zip } signed with
  the owner's Ed25519 key, which never goes on GitHub. So a taken-over GitHub
  account can publish a release but can't get sites to install it. The owner
  signs each release locally with `tools/sign-release.php`. Requests to GitHub
  send "Vantage/x.y.z", not the site's address. wordpress.org doesn't allow
  self-updaters in plugins it hosts: remove this if the plugin is ever listed there.
- **Sink pattern.** REST controller never writes to the DB directly; it calls a
  `Vantage_Sink`. Default is `Vantage_DB_Sink`; filter `vantage_sink` swaps
  it. This is what lets Phase 7 (hosted) reuse ingestion unchanged.
- **Email hashing.** `HMAC-SHA256(pepper, normalized_email)`. Email is normalized
  (lowercase + trim only — no gmail dot/plus stripping, too opinionated), hashed,
  and discarded. Never stored.
- **Converters only.** Only visitors who submit a form get a hashed_email.
  Anonymous visitors stay anon_id-only (cleaner privacy, nothing to tie to a name).
- **Pepper storage.** Prefer `VANTAGE_PEPPER` constant (wp-config) when the host
  allows it; otherwise an autoload=off option. Honest trade-off: option storage puts
  the pepper in the same DB as the hashes. Hosted version removes this.
- **Hosted hashing (Phase 7).** Layered: per-site key hashes on the client (email
  never leaves the site), global pepper hashes again server-side (global key never
  touches the client). Neither secret fully crosses the boundary.
- **CMS independence.** capture.js is framework-agnostic (no WP refs, verified in
  build). Headless = the hosted service, not a plugin mode.
- **Iframe attribution.** Pardot: pre-load `src` rewrite with query params (invisible
  if set before first load), on a domain allowlist. HubSpot: prefer postMessage.
  Admin toggle, off by default.
- **Code protection.** Client plugin is GPL/copyable by nature; the moat is the
  server-side logic + hosted service + data, not the plugin code.
- **Endpoint protection.** (0.8.0, replaces nonce.) No nonce: a nonce baked into a
  full-page-cached page goes stale and WP core rejects the request (403) before
  Vantage runs, silently dropping anonymous traffic. Instead: Origin (or Referer)
  must be this site; bots and prefetch dropped (200, nothing stored); anon_id must
  be a UUID v4; landing_url must be on this site; touch time clamped to
  [now - 30 days, now]; 20 touches per request; 100 touches per visitor per day;
  600 requests per IP per minute. Honest limit: a script forging Origin and a
  browser UA is accepted (anything a browser can send, a script can).
- **Cache and optimizers.** capture.js and its inline config carry `nowprocket`,
  `data-no-optimize`, `data-no-defer`, `data-noptimize`, `data-cfasync="false"`
  so "delay JS until interaction" doesn't skip bounced visitors.
- **Identity on Safari.** /collect re-sets `vt_anon` with HTTP Set-Cookie (365
  days, host-only, path /, SameSite=Lax, readable by JS). ITP's 7-day cap applies
  to cookies created by `document.cookie`, not to first-party server cookies.
- **Bots.** Server: user-agent filter (`Vantage_Bots`, filterable) chosen so
  in-app browsers (Facebook, Instagram, LinkedIn, X, TikTok, Snapchat, Gmail app)
  pass; `Sec-Purpose`/`Purpose: prefetch` dropped. Client: skip when
  `navigator.webdriver`; wait for `prerenderingchange` on prerendered pages.
  Link unfurlers never run JS, so they never created touches.
- **Click ids** (0.8.0) map to what they prove: gclid / wbraid / gbraid ->
  `google / cpc`, dclid -> `google / display`, msclkid -> `bing / cpc`, other
  ad-platform ids -> `<platform> / cpc`. fbclid -> `facebook / social` (Facebook
  adds it to organic clicks too). UTMs win; a missing utm_medium is filled from a
  same-source click id.
- **Return visits from other sites are touches** (0.8.0). Before, a no-UTM visit
  was only recorded on the first ever visit, so later organic / social / referral
  returns were lost. Now any visit with an external referrer is a touch (client
  and server dedupe compare referrer host when there are no UTMs). Payment and
  sign-in returns (PayPal, Stripe, Google/Apple/Microsoft sign-in) are excluded;
  add more with the `vantage_ignore_referrers` filter.
- **Referrer classification order** (0.8.0): Android app ids first (Gmail ->
  email, Google app -> organic, YouTube -> social), then webmail hosts (email),
  then Google's non-search subdomains (docs, drive, accounts... -> referral), then
  search engines. Before, any host containing "google" was organic search.
- **Timezone.** All date ranges are whole days in the site timezone (verified in
  America/New_York across the Nov 1 DST change against an independent count);
  durations are timezone-free. The dashboard header names the timezone and links
  to Settings > General.
- **CF7 conversion = valid submission, not delivered email.** Conversions are
  recorded on both `wpcf7_mail_sent` and `wpcf7_mail_failed` (CF7 fires exactly
  one). A broken mail setup on the host must not erase attribution. (0.4.1)
- **Iframe attribution = server defers, browser fills.** (0.5.0) An output buffer
  rewrites allowlisted iframes from `src` to `data-vt-src` + `data-vt-pending`;
  `iframe-attribution.js` adds params and sets `src`, so the iframe loads once.
  The server never injects attribution itself: touches live in the browser, and
  server-side values would leak between visitors through full-page caches (the
  deferred HTML is identical for everyone, so it caches safely).
- **Iframes must never stay blank.** No JS: a `<noscript>` copy (id stripped)
  loads and a noscript style hides the deferred one. JS blocked or broken: an
  inline fail-safe releases pending iframes with the original `src` after 2.5s;
  `iframe-attribution.js` also releases them itself if `capture.js` never loads.
- **What goes in the iframe URL:** first + last `utm_source/medium/campaign`
  only (`vt_first_*`, `vt_last_*`), for URL length limits. Existing params are
  never overwritten. Native forms get the fuller set filled into any existing
  `vt_*` fields (term, content, `vt_first_landing`, `vt_last_referrer`,
  `vt_touch_count`). Vantage fills fields that exist; it never creates them.
- **Allowlist matching:** exact host or a true subdomain (`go.pardot.com` matches
  `x.go.pardot.com`, not `go.pardot.com.evil.test`). Defaults: `go.pardot.com`,
  `pi.pardot.com`, `share.hsforms.com`, `share-eu1.hsforms.com`. Toggle off by default.
- **HubSpot postMessage:** on `hsFormCallback` / `onFormReady`, fill `vt_*` fields
  in any same-origin iframe (HubSpot's script-built embed) and in the page itself
  (raw embed). Cross-origin iframes are skipped; share links use the `src` rewrite.
- **Late-loading iframes and forms:** a MutationObserver handles iframes and forms
  added after load. A late allowlisted iframe that already has a `src` may load
  twice (once bare, once with params); only server-deferred iframes avoid that.
- **Reports: person = hashed email.** (0.6.0) Visitor rows sharing a
  `hashed_email` are one person in every report, so cross-device journeys merge
  (issue #4). Stitching happens at read time; the tables are not rewritten.
  Visitors with no hash are a person each. Reports never return the hash.
- **Channel labels.** UTM touch: `source / medium` (lowercased; `· campaign`
  appended with `group_by=campaign`). Click id with no UTMs: see "Click ids"
  below (0.8.0; was `google / (click id)`). Referrer only: search engines -> `google / organic`, social sites ->
  `facebook / social`, anything else -> `host / referral`; the site's own host
  counts as direct. Nothing at all: `(direct)`.
- **A conversion's path** = all of that person's touches at or before the
  conversion time (touches before the date range included; touches after the
  conversion excluded). Repeat conversions each get the full journey to that
  point. A conversion with no touches gets `(no touch recorded)`.
- **Attribution models:** first touch, last touch, linear, position-based
  (40/40 to first/last, 20% split over the middle; 50/50 for two touches).
- **Sankey:** consecutive repeat channels collapse (A A B -> A B); paths longer
  than `max_steps` (default 5) keep the first touch + the last `max_steps-1`.
  Node ids are `step|label` (unique per column, so no cycles); final node
  `end|Converted`, plus `end|No conversion` with `include_nonconverters`.
- **Traffic:** a person counts for a channel if they had a touch from it in range,
  and as a converter for it if they converted in range at or after that touch.
- **Drop-off:** people active in range, bucketed by all-time touch count (1..6+),
  split converted (ever) / still active / went quiet (no touch for `quiet_days`,
  default 14, and never converted). On-site behavior only.
- **Date ranges** are whole days in the site timezone (default: last 90 days,
  max ~2 years); every time returned is UTC ISO-8601.
- **Dashboard** (0.7.0, Phase 5). Vantage > Dashboard (`page=vantage`); the old
  admin page moved to Vantage > Settings (`page=vantage-settings`). Filter row
  (date presets + custom, campaign, channel, group by) above tiles and two
  equal-weight tabs: Conversion paths (Sankey, credit by model, top paths) and
  Traffic & drop-off (traffic by channel, drop-off split, last channel before
  going quiet). Filters live in the URL hash, so a view can be bookmarked.
- **Dashboard rendering.** Only the Sankey uses ECharts; everything else is
  HTML/CSS (crisper, accessible, a table by construction). Sankey node order is
  fixed (same channel, same rank, every column; `layoutIterations: 0`); labels
  only where the node is tall enough, truncated to the column width; full values
  in tooltips and the Table toggle. Long tail: the 7 biggest channels by name,
  the rest "Other". Hover focuses the adjacent path (`focus: 'adjacency'`).
- **Color means channel, everywhere** (0.7.1). Fixed 8-hue palette (blue,
  orange, aqua, yellow, magenta, green, violet, red; validated on salt `#F6F5F2`:
  worst adjacent CVD dE 9.1, normal-vision 19.6; four hues under 3:1, so every
  channel also has a text label or the Table view). Used on Sankey nodes and
  links (`color: 'source'`), traffic bars, "went quiet" bars, attribution
  swatches and path chips. A channel's slot is assigned once (alphabetical for
  newcomers) and remembered in localStorage, so filters never repaint; which
  channels get a color comes from the range's unfiltered channel list; past 8,
  the 7 biggest keep a color and the rest are "Other" gray. Under group by
  campaign, a node takes its base channel's color.
- **Reserved colors.** Brand orange `#C2561F` = the goal: Sankey Converted node
  and drop-off "Converted". Drop-off states (validated, worst dE 22.0): converted
  `#C2561F`, still active `#4E9FD8`, went quiet `#1F5A8C`. (0.7.0 had went quiet
  in orange; swapped so orange always means converted.) Brand navy `#122A3F` fails
  the categorical-fill gates (too dark, too gray): it stays for ink, chrome and
  the top-paths bars (a path is not a channel).
- **Traffic table notes.** Visitors and Converted count a visitor once per
  channel touched, so columns exceed the totals; First touch only counts
  visitors whose first-ever touch is in range (seed: sums to 1,962 of 1,985; the
  other 23 first arrived before the window, verified in SQL). Both stated under
  the table, with the live numbers.
- **ECharts 6.1.0 bundled** in `assets/vendor/echarts/` (WP.org disallows CDN
  libraries), enqueued only on the dashboard screen (verified on four admin
  hooks). Apache-2.0 (GPLv3-compatible, so fine under GPL-2.0-or-later); the dist
  also embeds zrender and d3 parts (BSD-3-Clause). LICENSE, NOTICE,
  LICENSE-zrender and LICENSE-d3 ship next to it. Full build (1.1 MB); a custom
  sankey-only build is a later size optimization.
- **Report API** is admin-only (`manage_options`), GET, standard WP REST cookie
  auth, `Cache-Control: no-store`. Computed per request in PHP (0.12s for the
  2,000-visitor seed); pre-aggregation is the upgrade path if sites get large.
- **Filters** (0.7.0, Phase 5). `campaign` (exact utm_campaign) and `channel`
  (exact `source / medium` label, e.g. `google / cpc` or `(direct)`, independent
  of `group_by`) keep a person if ANY of their touches matches, at any time; both
  together = AND. So a filtered traffic row can count slightly fewer people than
  the filter kept (traffic only counts in-range touches). `reports/filters` lists
  the campaigns and channels on people active in range, with people counts, and
  ignores the active filters so every option stays listed.
- **AI assistant endpoint** (0.9.0). An MCP server at `/wp-json/vantage/v1/mcp`
  (`Vantage_MCP`) so a site owner's assistant can query Vantage without wp-admin.
  - Transport: Streamable HTTP, stateless, JSON replies only (GET = 405, no
    event stream); protocol versions 2025-03-26 / 2025-06-18 / 2025-11-25.
    Hand-written (~440 lines) rather than a PHP SDK: no Composer dependency in a
    WordPress plugin, and the stateless subset is small.
  - Tools (read-only, annotated so): `describe_data`, `get_summary`,
    `get_attribution`, `list_conversions` (max 50/page; no visitor id; page as a
    path), `get_paths`, `get_traffic`, `get_dropoff`, `list_filters`. Same
    arguments as the dashboard. Bad input comes back as a readable tool error.
  - Auth: per-person API keys (`Vantage_API_Keys`): `vtk_` + 160 random bits,
    only the SHA-256 stored, shown once (via a 5-minute per-user transient, never
    a URL), revocable. Sent as `Authorization: Bearer`, or `X-Vantage-Key` where
    the host strips Authorization. Never accepted in a URL.
  - HTTPS required except on local/development sites (filter
    `vantage_mcp_allow_http`); 60 calls per key per minute; last 200 calls logged
    (key, tool, arguments) and shown in Settings.
  - v2 (not built): OAuth sign-in, which the web chat apps' "add connector"
    screens expect. v1 works with tools that take a header: Claude Code / Desktop,
    Cursor, n8n and similar.
- **No personal data in stored URLs** (0.8.4, #32). One rule set
  (`Vantage_Privacy`), applied in capture.js (so browser storage and CRM fields
  are clean) and again on the server (authoritative; old cached JS or forged
  requests). Query params are dropped by name (list passed to capture.js in its
  config) or when their value holds an email; values are replaced, not hashed,
  because nothing downstream needs them. Rows stored before 0.8.4 are scrubbed by
  a self-rescheduling cron job, 500 rows per run (`vantage_pii_scrub` option
  holds the cursor).
- **Staff exclusion** (0.8.3). Logged-in users who can `edit_posts` get no capture
  script (filter `vantage_exclude_user`). Their page gets a static inline script
  that sets the `vt_optout` marker in localStorage, which capture.js checks, so the
  same browser stays excluded after logging out. Anyone can set or clear it with
  `?vantage_optout=1` / `=0` (staff phones that never log in). Logged-in pages are
  not page-cached, so this doesn't leak to visitors. Staff browsing logged out on
  a device that never visited logged in are still counted.
- **Bot list** (0.8.3). The maintained crawler-user-agents list (1,520 regexes) runs
  after the hand-picked substrings, compiled into 6 combined regexes (~0.1 ms per
  request). `Vantage_Bots::LIST_EXCLUDE` drops patterns that match real people
  (`Sonic`: Slack desktop). Filter `vantage_use_crawler_list` turns it off.
- **/collect limits** (0.8.3): request bodies over 64 KB get 413 before parsing
  (matches the browser's keepalive cap); capture.js batches to fit (#37).
- **More form plugins** (0.8.1). Each plugin's own "submission saved" hook, so
  rejected submissions never count: Formidable `frm_after_create_entry` (skips
  repeater child rows and drafts), Fluent `fluentform/submission_inserted`
  (underscore name only before 5.0, never both: that would double-count), Ninja
  `ninja_forms_after_submission`, Elementor Pro `elementor_pro/forms/new_record`
  (form id `{post_id}:{widget_id}`). The anon id travels differently per plugin:
  - Formidable and Elementor post the whole form, so the injected `vt_anon_id`
    input arrives in `$_POST` like CF7/WPForms.
  - Fluent posts the form as one url-encoded `data` string and drops unknown keys
    from its parsed data, so the id (and page URL) are parsed from the raw string.
  - Ninja builds its request from its own field models, so the injected input is
    never sent. Instead of adding a field to every Ninja form (HandL's approach),
    a static inline script on NF's `nf-front-end` handle copies the injected
    input's value into the submission's `extra` data on NF's global
    `before:submit` event. No form edits, cache-safe, and a no-op when
    capture.js didn't run. Attached on `nf_display_enqueue_scripts`, not
    `wp_footer`: on block themes NF's scripts print in the head, before the footer.
- **Consent (Phase 6, #33).** Decided in the browser, never on the server: pages
  are cached, so the server can't know each visitor's choice. Standard: the WP
  Consent API (one integration covers the banners that support it), plus a plain
  JS signal (`window.vantageConsent` / `vantage:consent`) for banners that don't.
  Default mode "auto" follows the API when present and changes nothing on sites
  without it, so upgrading never stops capture silently. Default category
  "statistics" (first-party, pseudonymous, like site analytics); owners can pick
  "marketing". Before consent: no storage, no id cookie, no request, no form field
  (so no conversion either). Withdrawal deletes the browser copy; server data is
  left to retention and erasure requests. (0.11.0 relaxes "no request, no form
  field": see the next entry.)
- **Field names adapt to the customer (0.12.0).** Owner's rule: never ask a
  customer to rename a field, and never overwrite. Vantage used to fill only its
  own `vt_*` names, so a Pardot form or CRM with `utm_source` or
  `Original_Source` fields got nothing. Now a name gets a value if it is the
  customer's (mapped per value in settings, wins over built-ins), a standard one,
  or a `vt_*` one. Standard `utm_*` carry the **last touch**: that is what they
  mean in GA4, HubSpot and URL-reading scripts, so an existing field keeps its
  meaning (first touch would silently shift credit in the customer's CRM
  reports, e.g. Google Ads leads re-labelled LinkedIn). Click ids by their own
  names carry the latest one seen (offline conversion imports). Non-`vt_` names
  match exactly (name, name[k], id, form-field-k, field_k, class), never by
  suffix, so `utm_source` can't fill `original_utm_source`. Iframe URLs get the
  own first/last names, standard source/medium/campaign and customer names only
  (length limits). Names typed with spaces are refused, not split (#63).
- **Visitors without consent (0.11.0).** The owner's ask: keep attributing people
  who decline or ignore the banner. Tracking them with an id or browser storage
  is ruled out (ePrivacy needs consent for any device storage, and it would break
  the privacy-first pitch). Instead, three layers, two built:
  1. *Cookieless counts* (`vt_entries`, `POST /hit`): one request per site entry
     with source fields only, no id, sent with `credentials: 'omit'`; stored
     aggregated per hour and source, so no row is one visit. Referrer reduced to
     its host. Same model as Plausible / Fathom; no landing URL or path kept (not
     needed yet, and paths can carry personal data). Counts visitors with consent
     too, so the consent rate is known (needed for layer 3).
  2. *Landing-page form credit*: on an entry page the campaign goes in a hidden
     `vt_ctx` field (JSON, one touch) and the CRM fields; a submission without a
     visitor id but with a valid ctx creates a server-side visitor (random id
     never sent to the browser, `cookieless = 1`) with that touch and the
     conversion. Legal basis is legitimate interest, not consent; setting
     (full / count / none, default full) and user-guide text say so. Reading the
     page's own URL into a form field is not device storage.
  3. *Estimated totals* (consented channel mix scaled by the counts): not built
     (#55), wait for real numbers.
  Rejected: decorating internal links to carry UTMs to the next page (more
  conversions, but regulators read it as tracking).
  The count is sent once consent is known: at once with consent; otherwise when
  the visitor consents on the page, leaves (pagehide / hidden), or after 30 s. So
  the consent split reflects the answer on that page, not only earlier answers.
  Cookieless visitors stitch with the same email's other visitors like any
  visitor (same first-party purpose; erasure finds them the same way).
  The server re-checks the setting on /hit and on forms (cached pages can carry
  an old config). Schema 2: `vt_visitors.cookieless`, `vt_entries`. Sinks get
  the new call through an optional interface, `Vantage_Cookieless_Sink`, so
  custom sinks written against `Vantage_Sink` keep working (#58).
- **Releases (2026-12-04).** Each version is a git tag `vX.Y.Z` on `main` with
  a GitHub release holding `vantage-X.Y.Z.zip` (+ SHA-256), built by
  `.github/workflows/release.yml` after the full suite passes on that commit.
  What ships is set by `.gitattributes` (`git archive`, so the zip is exactly
  the tagged code minus dev files). Tags and releases are never moved or
  deleted, so every past version stays downloadable for rollback. Undo
  changes with a revert pull request, never a reset or force-push. Runbook in
  CLAUDE.md "Releases and rollback".
- **Retention (Phase 6).** Fixed choices (3 months to 3 years, or forever), not a
  free number: fewer ways to delete data by typo. Default forever, so an upgrade
  never deletes anything. Batched deletes so a first purge on a big site can't
  time out.
- **Erasure and export (Phase 6).** Plugged into WordPress's own privacy tools
  instead of a Vantage form: they verify the request with the person, keep a log,
  and are what agencies and DPOs already use.
- **Pepper move (#31).** No automatic move: the owner pastes the exact current
  value into wp-config.php, then removes the database copy with a button that
  only works once the two match. A fingerprint (16-hex HMAC, reveals nothing
  usable) of the pepper that made the stored hashes detects a mismatch or a lost
  pepper, and erasure checks every candidate pepper so a mismatch can't hide a
  person. The value is in the Settings page source (a collapsed field) while it's
  in the database; accepted, since an admin can read the database anyway.
- **Uninstall (Phase 6).** Deleting the plugin deletes its data by default
  (WordPress tells the user "and its data"); a "keep data" box opts out.
  Deactivating deletes nothing.

## Issues log

| # | Issue | Status |
|---|-------|--------|
| 1 | Chrome blocks console paste (self-XSS guard) during testing | Resolved — use Application > Storage panel, or type `allow pasting` |
| 2 | Full-page caches can serve a stale REST nonce to anonymous visitors | Resolved in 0.8.0: no nonce on ingestion; verified with a static cached copy (stale nonce baked in) served to two visitors |
| 3 | anon_id hidden field injected at load only; forms added later (popups/AJAX) miss it | Resolved in 0.5.0 — `capture.js` MutationObserver prepares forms added after load (verified) |
| 4 | Cross-device identity: same hashed_email on two anon_ids = two visitor rows | Resolved in 0.6.0 at reporting — reports treat one hash as one person (verified with a two-device fixture). Rows stay separate in the DB by design |
| 5 | CF7 conversions only hook `wpcf7_mail_sent`; if the notification email fails (`mail_failed`), the conversion is silently dropped (reproduced 2026-11-19) | Resolved in 0.4.1 — `Vantage_Forms` now also hooks `wpcf7_mail_failed`; verified a forced mail failure records the conversion |
| 6 | Current CF7 (6.2+) requires PHP 8.3; Local test site runs PHP 8.2, so testing used CF7 6.1.4 | Note — bump site PHP to test against current CF7 |
| 7 | Pass 1 never filled the `vt_first_*` / `vt_last_*` CRM fields the user guide promised; only `vt_anon_id` was injected | Resolved in 0.5.0 — `capture.js` `fillFields()` fills existing fields (verified on CF7 `[hidden]` fields) |
| 8 | Iframe attribution only tested against stubbed Pardot/HubSpot responses | Open, **pre-ship blocker**: verify with a real Pardot form (prefill from URL) and a HubSpot share link / embed before shipping |
| 9 | Iframes outside the main HTML response (added by page-builder JS) aren't deferred, so they may load twice | Known limit — documented; acceptable |
| 10 | Reports load all touches for in-range people per request | Watch — fine at seed scale (0.12s); add caching or pre-aggregation if a real site is slow. Measured at 10x the seed in #80: now pre-ship there |
| 11 | Seeder timestamps can run past "now": journeys start 1-90 days ago and each touch adds up to 10 days with no cap (current seed: 169 of 4,149 touches and 20 of 466 conversions are in the future, so default "last 90 days" reports drop them). Also `current_time('timestamp')` + `gmdate()` shifts seed times by the UTC offset on non-UTC sites (this site is UTC, so latent here) | Resolved 2026-11-24: gaps scale down to fit before now; `time()` replaces `current_time()`. Re-seeded: 0 future touches / conversions |
| 12 | No report lists the campaigns / channels present in a date range, so dashboard filter dropdowns have no data source (deriving them from `traffic?group_by=campaign` labels would mean parsing display strings) | Resolved in 0.7.0: `reports/filters` (verified against raw SQL) |
| 13 | No `source` / channel filter param on the reports (only `campaign`, exact match) | Resolved in 0.7.0: `channel` param on every report (verified against raw SQL) |
| 14 | Sankey has no long-tail cap: `group_by=campaign` on the seed returns 67 nodes / 313 links (by source: 40 / 182; with non-converters: 42 / 286) | Resolved in 0.7.0: dashboard folds all but the 7 biggest channels into "Other" in every column (display only, column totals verified) |
| 15 | Gravity Forms hook is wired but has never been run (paid plugin, not installed); README now says so | Open, **pre-ship**: test it or keep the claim softened |
| 16 | Optimizer exclusion attributes (`nowprocket` etc.) not verified against real WP Rocket / LiteSpeed / Perfmatters / Cloudflare Rocket Loader | Open: install one, enable delay-JS, confirm capture runs without interaction |
| 17 | Server-set cookie not verified on real Safari (no Safari automation here) | Open: Safari, visit, check cookie expiry in Web Inspector > Storage |
| 18 | Safari can wipe localStorage after 7 idle days: the client touch list resets, so `vt_first_*` CRM fields report the post-wipe first touch and the return visit is recorded as a "first visit" (direct) touch. Server history is intact | Open: read first touch from the server or keep it in the server cookie |
| 19 | Per-IP rate limit uses REMOTE_ADDR. Behind a CDN/proxy that the host doesn't unwrap, every visitor shares the CDN IP's 600/min bucket and busy sites drop touches. Trusting X-Forwarded-For would make it spoofable | Open: trusted-proxy setting |
| 20 | /collect accepts scripted requests that forge Origin + a browser UA; rotating ids/IPs can inject fake visitors at volume (each id capped at 100/day) | Known limit, documented. Later: anomaly flags, hosted ingestion |
| 21 | Bots that run JS with a normal UA and no webdriver flag are not filtered | Open: behavioral heuristics (no interaction, impossible timing) |
| 22 | Origin under `Referrer-Policy: no-referrer` verified in Chrome only (Chrome still sends it; spec says "null"). capture.js pins `referrerPolicy: same-origin` as a guard | Open: confirm in Firefox and Safari |
| 23 | Some lost referrers are unfixable client-side: HTTPS -> HTTP downgrade, in-app browsers and email clients that strip referrers, no UTMs. These land in (direct) | Known limit, documented (use UTMs on owned links) |
| 24 | fbclid-only clicks are `facebook / social`: paid vs organic can't be told apart without UTMs | Known limit, documented (tag Meta ads with UTMs) |
| 25 | The referral exclusion list is a starting set; checkout, booking and SSO hosts differ per site | Documented: `vantage_ignore_referrers` filter |
| 26 | Return visits from other sites were not captured before 0.8.0, so earlier data under-counts organic / social / referral touches; cannot be backfilled | Known, historic only |
| 27 | Vantage can't detect a GA4 / CRM timezone mismatch; the dashboard names the site timezone and links to the setting | Documented |
| 28 | **Security:** /collect stores a `vt_cap_*` transient per visitor id per day (and `vt_rl_*` per IP). Without a persistent object cache these are `wp_options` rows: rotating random ids adds thousands of rows a day (expired ones only purged daily), and the visitors table grows with every fake id. Cheap nuisance / DB-bloat attack, not a takeover | Partly resolved in 0.15.1 (#74): a new id's first request writes no cap row, and IPv6 is rate-limited per /64, so made-up ids and rotating IPv6 addresses no longer add option rows. Still open: the visitors table grows with every fake id (#20), and each IPv4 address still gets a rate-limit row |
| 29 | **Security:** capture.js copies UTM values from the URL straight into the hidden `vt_first_*` / `vt_last_*` CRM fields. A crafted link can push HTML/script text into Pardot/HubSpot records (stored XSS there depends on how the CRM renders it) | Resolved in 0.8.2: `getAttribution()` strips tags and control characters, collapses whitespace and caps values (255; landing/referrer 2000) before any field or iframe URL is filled. Verified with a crafted `<img onerror>` link |
| 30 | **Security:** the form handler (`Vantage_Forms::handle`) accepts any `vt_anon_id` up to 64 chars, while /collect requires a UUID v4. A crafted form post can create oddly shaped visitor rows | Resolved in 0.8.3: `handle()` requires `Vantage_REST::UUID_RE` (lower-cased first). Tested in `tests/php/ingest-test.php` |
| 31 | **Privacy (register #19):** the option-stored pepper sits in the same DB as the hashes, so a stolen DB lets an attacker test guessed emails against them. "No email stored" is true; "anonymous" is not | Resolved in 0.10.0 as far as a plugin can: Settings > Privacy shows the exact wp-config line, then removes the database copy once they match; warns on a mismatch or a lost pepper. Hosts that forbid wp-config edits keep it in the database (documented). Keep the "pseudonymous" wording |
| 32 | **Privacy (register #20):** `landing_url`, `referrer` and `utm_*` are stored as received; people put emails and names in URLs, breaking the no-PII promise | Resolved in 0.8.4 (`Vantage_Privacy`): URLs lose the fragment and PII / contact-token / secret query params (filter `vantage_pii_params`) and any param with an email; emails in paths and UTM / click-id values become `[email]`; referrers keep host + path only. Applied in capture.js and on the server; old rows scrubbed by a background cron job. Not caught: names or phone numbers in free text or under unlisted params |
| 33 | **Privacy (register #21):** capture fires before any consent banner is answered | Resolved in 0.10.0: consent mode (auto / require / off) via the WP Consent API or a JS signal; nothing stored, sent or added to forms before consent; withdrawal clears the browser. Tested with a simulated banner; real banners #46 |
| 35 | Elementor Pro and Gravity Forms hooks are untested against the real plugins (paid; no license here). Elementor's handler passed a stand-in `Form_Record` test (email picked by field type, `post:widget` id) | Open: test with a licensed install before claiming support |
| 36 | CRM pass-through fields (`vt_first_*` / `vt_last_*`) are only filled when the form input's `name` matches, which works in CF7 and Fluent. Gravity (`input_N`), WPForms (`wpforms[fields][N]`), Formidable (`item_meta[N]`), Ninja and Elementor (`form_fields[id]`) rename inputs. Attribution itself is unaffected | Resolved in 0.8.2: fields also match on `name$="[k]"`, `id` = k / ends `-k` / `_k`, class k on the input, or class k on a wrapper with exactly one input; Ninja by Field Key on its JS model. Verified in CF7, Fluent, Formidable, WPForms, Ninja and Elementor/Gravity-style markup |
| 37 | capture.js sent the whole unsent backlog in one request, but the server keeps 20 touches per request, and the client then marked all of them sent: touches past 20 were lost. A large backlog could also exceed the browser's 64 KB keepalive limit and fail on every page | Resolved in 0.8.3: batches of up to 20 touches and under 60 KB, sent one after another; values cut to the server's lengths at capture. Test proven against the old code (stored 20 of 45; now 45 of 45). Historic data: only visitors with more than 20 unsent touches at once (rare) lost touches; can't be backfilled |
| 38 | The AI endpoint is tested with the official MCP SDK client against the http dev site, but not yet from Claude.ai / ChatGPT / Claude Desktop against a public HTTPS site, and the web apps' connector screens need OAuth (v2) | Open: test on a staging site with HTTPS; build OAuth when a customer needs the web apps |
| 34 | **Security:** no dedicated line-by-line security review had been done (the 2026-11-26 assessment was informed, not an audit) | Done 2026-12-08: manual review of every file that ships (public endpoints, form hooks, admin actions, API keys and the AI endpoint, all SQL, dashboard and chart output, iframe rewriting, pepper, erasure, uninstall, updater). No SQL injection, XSS, CSRF or missing permission checks found. Findings #72-#76. Not covered: the form plugins' own code, the automated `/security-review` (was blocked on `origin/HEAD`; that is set as of 2026-12-14, not yet run), a professional audit (worth doing before a wide launch) |
| 39 | **Testing gap:** `tests/` only runs on the dev machine against a live Local site. Nothing runs on push, so a break is caught only if someone runs `run.sh` | Resolved 2026-12-04: `.github/workflows/tests.yml` runs the whole suite (all 406 checks, PHP and browser) on every pull request and on pushes to `phase-5` / `main`, on a throwaway WordPress built by `tests/ci/setup-wp.sh` (form plugins pinned to the dev site's versions, PHP 8.2, the runner's MySQL and Chrome). About 5 minutes. A deliberate break (standard `utm_*` names given the first touch) failed it in the PHP and browser tests |
| 40 | **Testing gap:** only PHP 8.2 + current WordPress are tested. The plugin header claims PHP 7.4+ and WP 6.0+; nothing checks those (e.g. a PHP 8-only function would break 7.4 sites) | Open: CI matrix over PHP 7.4 / 8.1 / 8.3 and WP 6.0 / latest, or raise the stated minimums |
| 42 | Found while testing consent (0.10.0 dev): after consent was withdrawn, any call to the browser API (`Vantage.sync()`, `getAnonId()`) re-created the `vt_anon` id cookie, because reading the id creates one when missing. Nothing was sent, but a withdrawn visitor got a new identifier | Resolved in 0.10.0: no id is created while capture isn't active; `Vantage.sync()` is a no-op then. Caught by `tests/browser/consent-client.js` ("next page without a signal stays off") |
| 47 | Found in self-review (0.10.0 dev): the first consent build made capture.js depend on the WP Consent API's script handle so it ran first. If any plugin deregisters that handle (some banners ship their own copy), WordPress silently drops every script that depends on it, so capture would stop with no error | Resolved before commit: no dependency; config `consent.api` tells capture.js to decide at DOMContentLoaded when the API's script (printed later) isn't loaded yet. Test checks capture.js prints first and the opt-in cases still pass |
| 48 | Found in self-review (0.10.0 dev): the first pepper fingerprint was recorded from the *active* pepper on first use. On a site upgrading from 0.9.x whose owner had already put a different `VANTAGE_PEPPER` in wp-config, Vantage would have recorded the wrong one and never warned | Resolved before commit: the first fingerprint comes from the database copy when one exists (it made the existing hashes). Test: "on upgrade the fingerprint records the pepper that made the existing hashes", shown to fail against the first version |
| 49 | Found in self-review (0.10.0 dev): the retention job's "more rows left, run again" step checked a hook name that never exists, so it was harmless but wrong | Resolved before commit (WordPress already ignores a duplicate run within 10 minutes). Test: with the loop cut to one batch, the "deletes past one batch" check fails |
| 43 | Consent: a visitor who agrees only after moving to another page loses the landing page's campaign (nothing may be stored before consent, so it can't be carried over) | Known limit, documented in the user guide |
| 44 | Consent: Google Consent Mode signals (`gtag('consent', ...)`, e.g. from banners that only speak Google's API) are not read. Such sites must use "Always wait" plus `window.vantageConsent` | Open: read `analytics_storage` / `ad_storage` from the dataLayer if customers ask |
| 45 | Phase 6 plan listed "which forms to track" in Settings; not built (every supported form plugin is tracked) | Open, build on demand |
| 46 | Consent tested against the WP Consent API 2.1.0 with a simulated banner (the test calls the API's own `wp_set_consent` and sets `wp_consent_type`, as banners do), not against Complianz / CookieYes themselves. WP Consent API plugin is installed but inactive on the dev site | Open, **pre-ship**: install one real banner, check allow / deny / region opt-out |
| 50 | Found while testing 0.11.0: the counter request sent while a page unloads arrived with the user agent "HeadlessChrome" and was dropped as a bot, so the browser test saw no counts. Puppeteer's `page.setUserAgent()` doesn't reach requests sent during unload (keepalive fetch, sendBeacon). Test-rig bug, not a product bug (real browsers send their normal UA) | Resolved: `tests/browser/lib.js` launches Chrome with `--user-agent`. Found by logging the raw requests on the server |
| 51 | Found while testing 0.11.0: `cookieless-test.php` expected 8 visits where it had added 9 (test arithmetic) | Resolved in the test; code was right |
| 58 | Found by the full suite (0.11.0 dev): the first build added `record_cookieless()` to the `Vantage_Sink` interface. `privacy-test.php`'s test sink then died with a fatal error (it was missed when updating the other test sinks), and so would any custom sink a site registered with the `vantage_sink` filter | Resolved before commit: separate optional interface `Vantage_Cookieless_Sink` (the DB sink implements both); forms check `instanceof`. Test: a sink implementing only `Vantage_Sink` loads and a no-consent form is skipped quietly (with the method back on `Vantage_Sink` the file dies) |
| 59 | Found by the owner (2026-12-04): the new counts weren't visible. The visits card sat on the second dashboard tab, and the demo data had no conversions without consent, so the Conversions tile never showed its "without consent" line. I'd only tested that path with throwaway submissions | Resolved in 0.11.1: All visits tile on the main row (links to the card); the seeder makes ~4% cookieless converters and counts their visit as without consent; `seeder-test.php`, `admin-dashboard.js` |
| 60 | Found while fixing #59: conversions credited without consent (one touch by design) were in touches per conversion, days to convert, top paths and top first touch. On the seed data the median days to convert fell from about 0.4 to 0, and one-touch paths moved up the top list. Affects real sites, not just demo data | Resolved in 0.11.1: the summary leaves them out of those stats (still in conversions and last touch), adds `journey_conversions`; tiles say "conversions with consent". Test: removing those conversions leaves the stats identical |
| 61 | Same cause as #60, not fixed: the Sankey and the attribution models include conversions without consent as one-step journeys. Last touch is right for them; first touch, linear and position-based give the landing campaign full credit, though earlier visits may have happened | Open: decide whether to leave them out of the Sankey / models, or mark them (a "without consent" filter or node) |
| 52 | Without consent, iframe forms (Pardot, HubSpot embeds) get no campaign: iframe attribution needs the visitor id | **Wrong as written** (owner challenged it, 2026-12-04): URL params need no id or storage, and in the default script order iframe forms already got the landing campaign in 0.11.0. Never tested then. The real gap is #62. Guide corrected in 0.11.2 |
| 89 | Fresh review (2026-12-14), nit: `Vantage_Uninstall` deletes `vantage_*` options and transients but not the site transient `vantage_update_release` (the updater's 6-hour cache), and a docblock for `vantage_ignore_referrers` in `Vantage_Capture::enqueue()` sits above `piiParams` instead of its own line | Open, nit. The transient expires by itself |
| 88 | Fresh review (2026-12-14): `Vantage_DB_Sink::record()` looks a visitor up and then inserts it. Two first requests for the same new `anon_id` at once both miss, the second insert fails on the unique key, and that request's touches are dropped (it still answers 200). capture.js sends one batch at a time, so this needs two tabs opened in the same instant | Open, low. Fix: `INSERT ... ON DUPLICATE KEY UPDATE` and re-read the id |
| 87 | Fresh review (2026-12-14): the bot filter's `bot` fragment also matches real phones whose model name contains it (Cubot Android phones send "CUBOT" in the user agent), so their visits are dropped as bots | Open, low. Fix: match `bot` only as a word or with the common suffixes (`bot/`, `bot;`, `-bot`), and add a Cubot user agent to `bots-test.php` |
| 86 | Fresh review (2026-12-14): capture.js keeps the touch list in localStorage and falls back to a cookie when storage throws. The list only grows, so in that fallback the `vt_touches` cookie passes the browser's ~4 KB limit after a few long landing URLs and then silently stops saving; until then it is sent with every request to the site | Open, low (localStorage is rarely blocked). Fix: in the cookie fallback keep only the first touch and the last few |
| 85 | Fresh review (2026-12-14): two options are read from the database on every page load because they are saved with autoload off: `vantage_pii_scrub` (checked on `init` even after the one-time scrub is done) and `vantage_retention_days` (checked on `init` to schedule the purge) | Open, low. Fix: autoload both (they are tiny), or check them only in cron / admin |
| 84 | Fresh review (2026-12-14): the plugin header's `Plugin URI` is `https://getcompario.com/vantage`; the brand domain is getcomperio.com | Open. One-line fix |
| 83 | Fresh review (2026-12-14): "Visitors without consent" defaults to **full** (count the visit and credit a form sent from the landing page) and the settings page labels it "recommended". Crediting links a campaign to an email without consent on legitimate interest, which is not lawyer-confirmed (#57); the marketing site calls "Count only" the conservative choice | Open, **owner decision**: keep full as the default (and say why in the user guide), or default to count and let sites opt in |
| 82 | Fresh review (2026-12-14): the marketing site (endurain/throughline, `vantage.astro` consent section) says form credit without consent "is tested with Contact Form 7, Ninja Forms, Fluent Forms and Elementor". Elementor is only tested with a stand-in record (#35, #54); the real plugin needs a Pro license. The site's own CLAUDE.md lists Elementor as tested too | Open. Fix in the site repo: drop Elementor from the tested list (or say "in testing") until #35 is done |
| 81 | Fresh review (2026-12-14): the AI endpoint is described as aggregate-only (marketing site: "aggregate reports only: never raw rows, URLs or anything about one person"; Settings: "aggregated reports"; user guide: "the same aggregated numbers as the dashboard"), but `list_conversions` returns one row per conversion with its full touch path and exact times, form type and id, and page path. Pseudonymous (no email, hash or visitor id), but it is row-level data about one person | Fixed. Owner (2026-12-15): keep it, make it opt-in, fix the wording. Each key has a "per-conversion paths" setting, off by default (keys made earlier count as off): without it `list_conversions` is left out of `tools/list` and a call to it gets a tool error saying how to allow it. Settings: a checkbox when creating a key and Allow / Turn off per key, with wording on what the rows contain and that they go to the assistant's provider. User guide updated. The marketing site's wording is fixed in its own repo. Tests: `mcp-test.php` (default off, on/off, old keys), `mcp-client.js` (9 tools without it, refused with a message, summaries still work, allowed later), `admin-keys.js` (UI toggle changes what the key can call) |
| 80 | Fresh review (2026-12-14), measuring #10: **reports load every person and touch in the date range into PHP for each request**, and the dashboard makes about 8 report requests per load. Measured on this site: 4,043 touches = ~100 ms and ~7 MB per report; 40,494 touches (20k seeded visitors) = ~1.4 s and ~67 MB per report, so ~12 s of server time per dashboard load. Linear, so at a common 128 MB PHP limit a report fails at roughly 75k touches in range: a B2B site with ~25k visits a month, on the default 90 days | Open, **pre-ship**. Fix in steps: (1) one endpoint that builds all dashboard reports from a single load, cached briefly per range; (2) load only the columns each report needs; (3) later, SQL aggregation or a pre-aggregated table. Add a 40k-touch timing check to the suite |
| 79 | Owner (2026-12-14): the dashboard's two view tabs ("Conversion paths", "Traffic & drop-off") did not look clickable: plain text with an orange underline, tight to the tiles above | Resolved 2026-12-14 in `dashboard.css`: the tabs are bordered buttons with room above and below; the selected one is navy-filled with an orange base line (the segmented controls' language), the other gets an arrow and a navy border on hover. Forced colors: the selected tab gets a heavier border. Markup and ARIA unchanged |
| 78 | Found reviewing dashboard screenshots for the marketing site (2026-12-14): attribution credit dropped the decimal on whole numbers, so a column showed "54" next to "54.7"; a share above zero that rounds to nothing showed "0%" (1 of 291 conversions) | Resolved 2026-12-14 in `dashboard.js`: credit always shows one decimal (`fmtCredit`), and `fmtPct` shows "<1%" (or "<0.1%") for a share above zero that would round to 0. Display only; no data or API change |
| 77 | Found in a fresh-session audit of this log against the code (2026-12-14): the full suite (506 checks) passed and the code matched every claim checked, but the log had drifted: `fields-test.php` / `fields-client.js` counts overstated (22 / 23, really 20 / 21, unchanged since they were added); the `phase-5` required check and `origin/HEAD` were listed as not done; #34, #31, #33 listed as open in the next-work notes; #28 not updated after #74; a stale "iframe forms (#52)" to-do | Resolved 2026-12-14: entries corrected. Counts now taken from the suite output |
| 76 | Found in the security review (#34): Settings > "Seed demo data" shows on every site. Fresh review (2026-12-14): "Clear data" beside it deletes every visitor, touch and conversion after one browser confirm, and should go with it; both stay available as `wp vantage seed` / `wp vantage clear` (WP-CLI). On a live site one click adds 2,000 fake visitors that can't be told from real ones, and empties and rebuilds the cookieless visit counts from real plus fake touches. Admin only (permission + nonce), so not an outside attack | Open, **pre-ship blocker**. Owner (2026-12-08): seeding is a development-only feature and will be removed before going live. A trial release on someone else's site counts as live |
| 75 | Found in the security review (#34): the AI endpoint's limit of 60 per key per minute counted HTTP requests, but one request may carry a JSON-RPC batch of any size, so one request could run thousands of reports. Needs a valid key (a leaked key or a runaway agent) | Resolved in 0.15.1: each message in a batch counts, at most 10 per batch (larger: 400, -32600). `mcp-client.js` +4; batch-costs-one and no-cap mutations each fail |
| 74 | Found in the security review (#34): every new visitor id and every IPv6 address made rows in the options table (daily-cap and rate-limit transients), so a flood of made-up ids or rotating IPv6 addresses grew it without limit | Resolved in 0.15.1: a new id's first request (at most 20 touches) writes no cap row; the sink says whether the visitor is new (optional `new`, a sink without it is capped as before). IPv6 is rate-limited by /64 network. `security-test.php`; mutations fail 2-3 checks each |
| 73 | Found in the security review (#34): cookies written by capture.js (vt_anon, the cookie fallback for touches, vt_optout) had no Secure flag on https pages; the server's copy of vt_anon did | Resolved in 0.15.1: Secure on https pages. `tests/unit/capture-cookie.js` runs capture.js in Node on a stand-in page (the dev site is http); fails on the old code |
| 72 | Found in the security review (#34): /collect returned the internal visitor row id, which counts up, so anyone could read roughly how many visitors a site has had. capture.js never used it | Resolved in 0.15.1: removed from the response. `security-test.php`; fails with it put back |
| 71 | **Feature: updates from GitHub releases, signed** (owner request 2026-12-06). See the decisions log. Fails closed: no public key, no `.sig`, another key, a broken signature, a signature for another version (an old release re-tagged as newer), a `.sig` hosted elsewhere, or a download that doesn't match: nothing is offered or installed. GitHub errors are retried after an hour, successes cached 6 hours | Done in 0.15.0. Owner key made 2026-12-08 with `tools/signing-key.php`, public key in `Vantage_Updater::$public_keys`. Not tested: a real release and real install, key rotation, sites that block outgoing requests to GitHub (no updates offered; manual zip still works). Unauthenticated GitHub API is 60 requests an hour per IP: shared hosts with many sites on one IP may miss a check (retried an hour later) |
| 70 | Found while building #69: clicks from Gemini (gemini.google.com) were counted as `google / organic`: the search rule matches "google" in any host label and "gemini" wasn't in the non-search subdomains. Inflated Google organic and hid Gemini traffic | Resolved in 0.14.0: AI hosts are checked before search hosts. Test fails on the old code |
| 69 | **Feature: AI chats as a channel** (owner request 2026-12-06). Medium `ai` for ChatGPT (chatgpt.com, chat.openai.com, utm_source=chatgpt.com), Perplexity, Claude, Gemini, Copilot, DeepSeek, Meta AI, Grok, Mistral, You.com, Poe, Phind and their Android apps. A utm_source alone becomes AI only when there's no utm_medium (an owner-set medium is kept). Applies to every report and the visits counts, old data included (classification happens at report time). Demo data: about 4% AI touches | Done in 0.14.0. Limits: AI desktop/phone apps often send no referrer (counted as direct); bing.com/chat can't be told from Bing search; CRM fields get only the raw utm_source, no "ai" medium; AI crawlers and fetchers aren't counted (no JS) and AI browsers/agents look like people |
| 68 | **Feature: top converting pages** (owner request 2026-12-04). Which pages conversions happen on, as a ranked list. Uses the existing `vt_conversions.page_url` (the page the form was sent from), no schema change. Query strings and trailing slashes ignored; another host keeps its host; missing page is "(page not recorded)". Includes conversions without consent (their page is real). Demo data now spreads conversions over six pages (it was almost all /contact) | Done in 0.13.0. Not done: conversion rate per page (needs page views per page, which Vantage doesn't record: touches store only the landing page); ranking by landing page instead of form page |
| 64 | **Planned: headless WordPress support** (WP as CMS, separate frontend such as Next.js or Astro). Not tested. capture.js is already framework-agnostic and /collect and /hit are REST, but on a headless site: nothing enqueues capture.js or prints `VantageConfig` (a hand copy goes stale); the frontend domain must be added via `vantage_allowed_hosts` or requests get 403; with WP on another domain the server-set `vt_anon` cookie doesn't apply (capture.js sends `credentials: 'same-origin'`), so ids fall back to script storage (Safari 7-day wipe, #18); conversions are recorded only when forms submit through WP (CF7 / Gravity REST with `vt_anon_id`), not when they post straight to HubSpot / Pardot; iframe deferral (output buffer) doesn't run, so iframe forms load twice; staff exclusion needs `?vantage_optout=1`; the WP Consent API isn't on the frontend (use `vantage:consent`). Recommended setup today: proxy `/wp-json/vantage/*` through the frontend domain (one origin: no allowed-host setting, no CORS, server cookie works) | Planned. Scope: (1) public cacheable config endpoint `/vantage/v1/config`, maybe an npm loader; (2) "allowed frontend domains" setting; (3) server-to-server conversion endpoint with API key for forms that skip WP (auth, rate limits, forgery); (4) headless setup guide (proxy, forms); (5) tests: static frontend on a second domain, proxied and cross-domain, in Chrome. Estimate: 1-4 about a day, 3 another day or so |
| 65 | Found by the first CI run (#39): on a fresh site, `setup-forms.php` made the WPForms test form with `form->add()`, whose stored settings have no form id. WPForms renders `wpforms[id]` from them, so the form posted id 0 and every submission came back `{"success":false}`, no conversion. The dev site's form was older and had its id, so it never showed. A test-fixture bug; Vantage was not involved | Resolved 2026-12-04: `setup-forms.php` stores the id in the form's settings |
| 66 | Found setting up CI (#39), environment only: right after a form plugin is activated, the next WP-CLI command can exit 0 having done nothing (an install, then an activation, were swallowed), and the first wp-admin visit shows WPForms' setup wizard instead of the page asked for (it took over the dashboard test). Likely the plugins' redirect-after-activation | Handled in CI: install everything, activate everything in one command, check each plugin is active and the iframe setting stuck, and visit wp-admin once as admin before the tests |
| 67 | **Testing gap:** downgrading (installing an older zip over a newer version) is untested. An older version re-runs its table setup because `vantage_db_version` differs (`!==`); `dbDelta` only adds, so newer columns and tables stay and data should survive, then the newer version re-upgrades on reinstall. Not verified, and an older version writing rows without a newer column relies on that column's default | Open: add a downgrade case to the upgrade test (#41) |
| 63 | Found by `fields-test.php` while building 0.12.0: the settings parser split names on spaces too, so "Lead Source" would have been saved as two names, `Lead` and `Source`, filling any field with those names | Resolved before commit: split on commas and new lines only; a name with a space is refused with a reason. Test added |
| 62 | Found while fixing #52: on sites with the WP Consent API (Complianz, CookieYes...), capture.js decides at DOMContentLoaded, after iframe-attribution.js has started waiting; it fired `vantage:waiting`, so iframe forms loaded without the campaign | Resolved in 0.11.2: in "full" mode on an entry page it fires `vantage:ready` (the API gives only this page's touch). Browser test with the API and an opt-in banner fails on the old code |
| 53 | Without consent, the visit count is sent on consent, page leave or after 30 s. A browser killed without a pagehide / visibilitychange event (some mobile cases) loses the count, and a visitor who consents after 30 s is counted "without consent" | Known limit, in the user guide |
| 54 | **Testing gap:** form credit without consent is browser-tested for CF7 and Ninja Forms, and PHP-tested for Fluent's data string and Elementor's $_POST path. WPForms, Formidable and Gravity Forms read the same `$_POST` field as CF7 and Elementor but weren't submitted in this mode | Open: add a no-consent pass to `forms-conversions.js` |
| 55 | Estimated totals (layer 3 of the no-consent plan: scale the consented channel mix by the cookieless counts) not built | Open, after a few weeks of real counts |
| 56 | Cleanup can't tell test visits without a campaign from real ones in `vt_entries` (no URL is stored), so direct test visits stay in the dev counts | Known, dev only |
| 57 | **Legal:** form credit without consent rests on legitimate interest. Not reviewed by a lawyer | Open, **pre-ship**: legal check before it's marketed; until then the default could be "Count their visits only" |
| 41 | **Testing gap:** no upgrade test. Nothing checks that updating from an older version keeps data and settings, runs migrations once, and leaves cron jobs scheduled. Phase 6 changes stored data (retention, erasure), raising the stakes | Partly done in 0.11.0: `cookieless-test.php` builds schema 1 on a throwaway prefix, runs the upgrade and checks the new column, the new table and the old rows. Still open: installing the previous tagged release with real data, options and cron |

## Test environment

- Local WordPress (Local by WP Engine), PHP 8.2. Form plugins for testing:
  Contact Form 7 6.1.4, WPForms Lite, Formidable 7.1.1, Fluent Forms 6.2.17,
  Ninja Forms 3.16.2. Test pages: `/vantage-form-test/` (CF7),
  `/vantage-wpforms-test/`, `/vantage-formidable-test/`, `/vantage-fluent-test/`,
  `/vantage-ninja-test/`, `/vantage-iframe-test/` (renamed from `/sightline-*/`
  on 2026-11-24).
- DB inspection via TablePlus / Adminer, or Local's bundled `mysql` + WP-CLI.
- Browser tests: headless Chrome via puppeteer-core, with request interception
  stubbing Pardot/HubSpot/YouTube so iframe loads can be counted.
- CI (#39, 2026-12-04): GitHub Actions runs the same suite on a throwaway
  WordPress for every pull request (`.github/workflows/tests.yml`,
  `tests/ci/setup-wp.sh`). Plugin versions there are pinned; change them in
  that script and on the dev site together.

---

## Rename note (2026-11-24)

The plugin was renamed Sightline to Vantage at v0.6.0 (prefix `sl_` to `vt_`).
Historical names in this log were rewritten by the rename: the Phase 3 pass 1
build shipped as `sightline-phase3pass1.zip`, and earlier test results refer to
`wp_sl_*` tables and `sl_*` fields. The dev DB was not migrated: reactivation
created fresh `wp_vt_*` tables and a new pepper, re-seeded. The old `wp_sl_*`
tables and `sightline_*` options are still in the dev DB and can be dropped.

## Testing checklist (state of each item)

### Phase 0 — scaffold / schema / seeder  — VERIFIED
- [x] Plugin activates with no errors; Vantage admin menu appears.
- [x] Tables created: `{prefix}_vt_visitors`, `_vt_touches`, `_vt_conversions`.
- [x] Seed button creates ~2,000 visitors / ~4,165 touches / ~428 conversions.
- [x] Pepper status shows "Database"; converters have 64-char hash, others NULL.
- [x] Clear button empties tables.

### Phase 1 — client capture  — VERIFIED
- [x] Visiting `?utm_source=...` sets an `vt_anon` cookie.
- [x] `Vantage.getTouches()` shows the touch; first touch preserved on 2nd campaign.
- [x] Refresh within 30 min does NOT add a duplicate touch.
- [x] `capture.js` contains zero WordPress references (build-checked).

### Phase 2 — REST ingestion  — VERIFIED
- [x] `POST /wp-json/vantage/v1/collect` returns 200 with
      `{"ok":true,"visitor_id":N,"inserted":M}`.
- [x] A real browser visit creates a NEW visitor row (id > 2000) and touch rows.
- [x] Server dedupes identical consecutive touches.

### Phase 3 pass 1 — forms + identity  — VERIFIED 2026-11-19 (CF7 6.1.4, WPForms Lite 2.0.5.1, headless Chrome)
- [x] After reinstall, a page with a CF7 form contains a hidden
      `<input name="vt_anon_id" value="<uuid>">` (injected by capture.js).
- [x] Submitting the form inserts a row in `_vt_conversions` with
      `form_type = 'cf7'` and a valid `visitor_id`.
- [x] That visitor row now has a 64-char `hashed_email`.
- [x] **PRIVACY CHECK:** search the ENTIRE database for the email you submitted.
      It must NOT appear in any Vantage table. (It may appear in the form
      plugin's own tables — that's the form plugin, not Vantage.)
- [x] Re-submitting with a different email on the same browser does NOT overwrite
      the existing `hashed_email` (first identity wins).
- [ ] Repeat for Gravity Forms (`form_type = 'gravityforms'`) if available. *(Not tested — paid plugin, not installed.)*
- [x] Repeat for WPForms (`form_type = 'wpforms'`) if available.
- [x] Submit with JS disabled / no `vt_anon_id`: handler bails cleanly, no PHP error.

### More form plugins (0.8.1)  — VERIFIED 2026-12-02 (headless Chrome, fresh visitor per form via a UTM link)
- [x] Formidable, Fluent, Ninja: one submission -> exactly one `_vt_conversions`
      row (`formidable` / `fluentforms` / `ninjaforms`), on the visitor who
      carried the test campaign, with a hashed email and the page URL.
- [x] CF7 and WPForms re-run after the `handle()` change: still one conversion each.
- [x] Rejected submissions (browser validation off, invalid email) in all five:
      zero conversions.
- [x] Ninja bridge script is printed after `nf-front-end` only on pages with a
      Ninja form.
- [x] Elementor Pro handler with a stand-in record: correct email hash and form id.
- [ ] Elementor Pro and Gravity Forms against the real plugins (#35).

### CRM pass-through fields in every form plugin (0.8.2)  — VERIFIED 2026-12-02 (headless Chrome, 17/17)
- [x] Field filled after arriving via a UTM link, and the value is in the plugin's
      own submit request: CF7 (name), Fluent (name), Formidable (field key ->
      `id="field_k"`), WPForms (CSS class on the field wrapper), Ninja (Field Key,
      set on NF's model by the bridge; NF submits models, not the DOM).
- [x] Elementor-style (`form_fields[k]`, `id="form-field-k"`) and Gravity-style
      (class on the `gfield` wrapper) markup filled.
- [x] A pre-filled field is not overwritten; a marked wrapper holding two inputs
      is skipped (ambiguous).
- [x] Crafted link `<img src=x onerror=...>Spring\n\tSale<b>` -> `Spring Sale`;
      400-char campaign -> 255.
- [x] Conversions re-run in all five plugins: one each.
- Limit: Formidable renders hidden fields with no wrapper, so a CSS class on a
  Formidable hidden field does nothing; use the Field Key.

### Cross-cutting checks
- [x] No PHP notices/warnings with `WP_DEBUG` on during any of the above.
- [x] Deactivate + reactivate keeps data intact (no teardown until Phase 6).
- [x] Confirm `capture.js` loads with `?ver=0.4.0` (bust browser cache after reinstall).
      (Re-verified at `?ver=0.5.0`.)

### Phase 3 pass 2 — iframe attribution  — VERIFIED 2026-11-19 (stubbed CRM endpoints)
- [x] Toggle off (default): no iframe rewritten, `iframe-attribution.js` not enqueued.
- [x] Toggle on: allowlisted Pardot iframe is served as `data-vt-src` + `<noscript>` copy.
- [x] Pardot iframe loads **exactly once**, with `vt_first_utm_*` / `vt_last_utm_*`
      (source/medium/campaign) after two campaign visits; existing query param kept.
- [x] YouTube iframe and lookalike domain `go.pardot.com.evil.test` untouched.
- [x] CF7 `[hidden vt_first_utm_source]` etc. filled with first/last touch.
- [x] Iframe added after load (HubSpot share link) gets params.
- [x] Form added after load gets `vt_anon_id` + CRM fields (issue #3).
- [x] HubSpot `onFormReady` postMessage fills fields in a same-origin form iframe.
- [x] Vantage JS blocked (ad blocker): Pardot still loads once with original URL.
- [x] JS disabled: `<noscript>` copy loads once, deferred blank iframe hidden.
- [x] Admin settings save/render; bad nonce rejected; domain input sanitized.
- [x] No JS errors; no PHP notices with `WP_DEBUG` on; pass 1 form tests still pass.
- [ ] Real Pardot form with "prefill from URL" receives the values (issue #8).
- [ ] Real HubSpot share link / embed receives the values (issue #8).

### Phase 4 — reporting backend  — VERIFIED 2026-11-20
Fixture test: six hand-built people in Jan 2020 inside a rolled-back transaction
(51 assertions, all exact values). Seed test: every report against 2,000 seeded visitors.
- [x] Conversions: first/last touch and full path per conversion; newest first;
      pagination; post-conversion touches excluded; pre-range touches included.
- [x] Cross-device: two visitor rows with one hash form one path (`devices: 2`).
- [x] Repeat conversions by one person each get their own row.
- [x] Classification: click id only, organic search, social, referral, internal
      referrer (= direct), direct.
- [x] Attribution: exact credit per model; each model sums to total conversions.
- [x] Sankey: exact links; Converted node = conversions; `max_steps` truncation;
      `include_nonconverters` adds "No conversion".
- [x] Traffic: people/touches/first-touch/converters/avg touches/active days per
      channel (incl. a touch after conversion not counted as converting).
- [x] Drop-off: buckets by touch count; quiet vs still active; `quiet_days`.
- [x] Summary: people, touches, conversions, rate, avg touches, median days, top paths.
- [x] Filters: date range, swapped dates, invalid date, `campaign`, `group_by=campaign`.
- [x] Seed data: all 423 in-range conversions' first/last touch and touch count
      match an independent raw-SQL computation.
- [x] Hashed email never appears in any report output.
- [x] REST: anonymous 401, subscriber 403, unknown report 404, bad args 400,
      admin 200 for all six reports; no PHP notices with `WP_DEBUG` on.

### Phase 5 — admin dashboard  — VERIFIED 2026-11-24 (headless Chrome, seed data)
- [x] Smoke test: six reports return 200, ~0.1s each, shapes match the views.
- [x] `reports/filters` + `channel` param: 19/19 checks against raw SQL.
- [x] Seeder no longer writes future timestamps (#11); re-seeded.
- [x] Dashboard renders both tabs with no console errors; Settings page intact.
- [x] Tiles (visitors, conversions, rate, touches per conversion, top path)
      equal the API for: no filter, campaign, campaign + channel, custom range.
- [x] Sankey Converted total = API under a campaign filter; non-converters toggle
      adds "No conversion"; node tooltip shows value + column.
- [x] Group by campaign: long tail folds into "Other"; every column total in the
      Table view equals the API's.
- [x] Traffic rows follow the filters; drop-off segments show tooltips on hover
      and keyboard focus.
- [x] Filters, tab and view persist in the URL hash; editing the hash reloads.
- [x] Empty state when filters match nobody; seed prompt when there is no data.
- [x] XSS probe (`<img onerror>` campaign, `<b>` source) renders as text in
      selects, tables and tooltips; no element injected, nothing executes.
- [x] ECharts + dashboard assets load only on Vantage > Dashboard.
- [x] No horizontal overflow at 900px wide.
- [x] 0.7.1 punch-list: each channel has the same color in attribution swatches
      and traffic bars; 8 channels get 8 distinct colors; a campaign filter
      changes counts without repainting any channel; a 9th channel folds to gray.
- [x] Tile values align across all six tiles at 1600 / 1440 / 1280px (subgrid).
- [ ] Check in a real browser at your usual screen size (all checks so far ran
      headless).

### Phase 6 privacy controls (0.10.0): VERIFIED 2026-12-03
- [x] Retention: only rows older than the window; emptied visitors removed; a
      visitor with a kept conversion stays; 5,051 rows deleted past one batch;
      real data untouched; daily job scheduled / unscheduled with the setting.
- [x] Erasure and export through WordPress's privacy tools: both devices, other
      people untouched, case and spaces ignored, no email or hash in the export,
      repeat finds nothing.
- [x] Pepper: database / both / constant / mismatch / changed detected; copy
      removable only when matching; erasure works under a mismatched wp-config
      pepper; upgrade records the pepper that made the existing hashes.
- [x] Uninstall on a throwaway table prefix: tables, `vantage_*` options, `vt_` /
      `vantage_` transients and cron removed, other options kept; "keep data" keeps.
- [x] Consent in headless Chrome: 26 checks (see tests/README).
- [x] Settings > Privacy saves, refuses crafted values and logged-out posts.
- [x] AI endpoint numbers printed short on `serialize_precision = 17` hosts.
- Proven: each new test fails against broken code (one-batch retention,
  active-pepper-only erasure, old fingerprint logic: 6 failures; consent gate
  off: 13 failures; precision fix off: 1 failure).
- Found and fixed while building: #42 (withdrawn visitor's id re-created), #47
  (script dependency could drop capture.js), #48 (upgrade fingerprint), #49. The
  existing `admin-keys.js` test picked up the new pepper field instead of the new
  key (selector scoped to the AI section; product unaffected).

### Visitors without consent (0.11.0): VERIFIED 2026-12-03
- [x] /hit: counted per hour and source; repeat adds to the row; referrer host
      only; no id / IP / URL column; bots, other sites and the "nothing" setting
      ignored; a consented visit counted in its own row.
- [x] Visits report: click id, referrer, UTM and direct classified like touches;
      consent split; channel and campaign filters; other days excluded. MCP tool
      `get_visits`; dashboard card on the Traffic tab.
- [x] Forms: vt_ctx without a visitor id gives a cookieless visitor with one
      touch and the conversion at the same time, email hashed, personal-data rules
      applied; Fluent and Ninja paths; foreign / invalid / oversized / missing ctx
      and the count / none settings record nothing; a visitor id wins over ctx.
- [x] Summary counts conversions without consent; erasure deletes cookieless
      visitors; retention deletes old counts.
- [x] Schema 1 to 2 upgrade on a throwaway prefix keeps old rows.
- [x] Headless Chrome (22): nothing stored, no id, vt_ctx and CRM field on the
      landing page; CF7 and Ninja submissions credited; counted once on leaving
      (also on a real navigation); internal pages and reloads not counted; consent
      on the page counts at once as "with consent" and swaps vt_ctx for the id;
      "count only" and "nothing".
- [x] Existing suites updated: consent test runs with "nothing" (its old
      meaning), MCP tool list, uninstall table count, default config.
- Proven: each new test fails against broken code (every page an entry: 2;
  count always "with consent": 5; reloads counted: 1; passive mode stores the
  touch: 3; server ignores the setting: 2; full referrer stored: 5; ctx beats a
  visitor id: 1; retention skips counts: 1; Ninja bridge without vt_ctx: 1).
- Found while building: #50 (test rig), #51 (test arithmetic), #58 (interface
  change would break custom sinks; caught by the full suite run).

### Form fields with the customer's names (0.12.0): VERIFIED 2026-12-04
- [x] Server (22): default names (utm_* last touch, click ids, vt_*); saving
      keeps valid names in order and refuses bad characters, names with spaces
      (#63), vt_* names, duplicates across values (any case) and more than 10 per
      value, each with a reason; unknown values ignored; customer names win over
      standard ones; tampered option values ignored; standard names off keeps
      vt_* and customer names; iframe parameter list; browser config matches.
- [x] Headless Chrome (23): settings save, refuse with reasons and show saved
      names; LinkedIn then Google journey: utm_source = Google (last),
      Original_Source = LinkedIn (first), gclid = the earlier click (latest seen),
      Elementor-style `form_fields[utm_campaign]`, wrapper class; a pre-filled
      field kept; `original_utm_source` and `x_utm_source` untouched; vt_* still
      filled; Pardot iframe URL has utm_* and customer names, `existing=1` kept
      even when a customer name maps to it, no gclid unless named; standard off;
      without consent the landing campaign fills utm_source, nothing stored.
- Proven: suffix matching for every name: 1 failure; filling over values: 1;
  click id from the last touch only: 1; iframe overwrites params: 1; iframe
  ignores the configured list: 2; standard names carry first touch: 1; built-in
  names beat the customer's: 1.
- Not tested: each real form plugin submitting a plain-named field (the
  matching rules are the same ones forms-crm.js proves per plugin for vt_*
  names); Ninja Field Keys with customer names; HubSpot's script-built embed.

### Security review fixes (0.15.1, #34, #72-#75): VERIFIED 2026-12-08
- [x] `security-test.php` (13): /collect response has no visitor_id; a new
      id's first request and 5 made-up ids write no cap rows; a known id does;
      the cap of 100 counted touches holds; a sink without `new` is capped as
      before; IPv6 rate key by /64 (same network, other spelling, other
      network), IPv4 and junk unchanged.
- [x] `tests/unit/capture-cookie.js` (4): capture.js on a stand-in https page
      writes every cookie with Secure and SameSite=Lax; on http without Secure.
- [x] `mcp-client.js` +4: batch of 11 refused (400, -32600); batches of 10
      answered under the limit; a batch that would pass 60 messages gets 429;
      a smaller one that fits still runs.
- Proven: each fix put back to the old code fails its checks (cookie 1,
      visitor_id 1, cap always written 3, cap never written 3, IPv6 by address
      2, batch costs one 1, no batch cap 1).
- Not tested: Secure in a real browser on https (dev site is http), IPv6
      clients for real, the vt_optout fallback cookie (one-line inline script).
- Open: #76 (seed button on live sites).

### Updates from GitHub releases, signed (0.15.0, #71): VERIFIED 2026-12-06
- [x] `updater-test.php` (26): Update URI header; a valid public key shipped; no key means nothing offered
      and GitHub not asked; a signed release appears in the real
      `wp_update_plugins()` data with the GitHub zip as package; user agent
      "Vantage/x.y.z" without the site address; cached; install: signed zip
      passes, changed download refused and its temp file removed, package from
      anywhere else refused, other plugins and other filters untouched; not
      offered: no .sig, another key, signature for another version, old
      release re-tagged as newer, .sig hosted elsewhere, one bit of the
      signature changed; older version listed as no update; GitHub error: not
      offered, retried after an hour; `signing-key.php`: secret file mode 600,
      not printed, never overwritten, refused inside the plugin.
- Proven: signature not checked: 4 failures; download hash not checked: 1;
      asset host not pinned: 1; version not bound to the signature: 1 (the
      re-tag case, added after this mutation first passed); failures cached 6
      hours: 1; no Update URI header: 5.
- Not tested: `sign-release.php` end to end (needs a real release; usage and
      bad-key paths only), a real update installed by WordPress, key rotation.

### AI chats as a channel (0.14.0, #69, #70): VERIFIED 2026-12-06
- [x] `channels-test.php` (32): ChatGPT (both hosts, utm_source in any case),
      Perplexity, Claude, Gemini, Copilot, DeepSeek, ChatGPT and Claude Android
      apps; campaign grouping; owner-set medium kept; UTMs beat an AI referrer;
      look-alike hosts and subdomains are referrals; openai.com is a referral;
      earlier rules: Google (incl. country domains), Bing, Google Docs, Gmail web
      and app, LinkedIn, gclid, other site, own site, nothing; visits report
      merges referrer and utm_source AI visits into one channel.
- Proven: old code fails all 15 AI checks; loose host match: 2 failures; AI
      rule overriding the owner's medium: 1; AI checked after search: 2.
- Not tested: real clicks from each AI app (rules are host lists; the apps'
      referrer behavior changes without notice).

### Top converting pages (0.13.0, #68): VERIFIED 2026-12-04
- [x] Report (17, `pages-report-test.php`, own visitors dated 2001, deleted
      after): ranked by conversions, ties by name; `?x=1` and trailing slash
      fold into one page; "/" for home; other host kept without www; no page
      recorded is its own row; share; people stitched across devices count once
      and a repeat converter counts once; distinct forms; top last-touch channel;
      channel filter; out-of-range conversions left out; empty range; title and
      link for site pages; REST admin-only and same rows.
- [x] Dashboard (`admin-dashboard.js` +2): card on the paths tab, ranks 1..n,
      non-increasing, at most 10 rows by default, sums no more than the
      Conversions tile, no horizontal overflow. Screenshots at 1440 and 600 px.
- [x] AI tool (`mcp-client.js` +2): `get_top_pages` listed, ranked, no query
      strings, conversions add up to the summary.
- Proven: trailing slash not folded: 10 failures; people counted per
      conversion: 1; people counted per device: 1; ranked by name only: 2.
- Full suite 427 passed (2026-12-04, local).
- Not tested: "Show all" button (seed data has 7 pages, under the 10 shown);
      more than 100 pages; titles for custom post types and subdirectory installs.

### Dashboard and demo data for visitors without consent (0.11.1): VERIFIED 2026-12-04
- [x] Seeder on a throwaway prefix (12): ~4% cookieless converters with one
      touch and a conversion on the landing page within 15 minutes; counts with
      consent match consenting touches exactly; summary and visits report agree;
      journey stats identical after removing the conversions without consent;
      clear() empties the counts too; real tables untouched.
- [x] 0.11.2 iframe forms without consent (cookieless-client.js, +9): Pardot
      iframe released at once with the landing campaign, existing params kept;
      YouTube and a look-alike domain untouched; an iframe added later gets it;
      nothing stored; internal page and "count only" load it bare; with the WP
      Consent API and an opt-in banner it still gets the campaign. Proven: the
      0.11.1 code fails the Consent API check (#62); the other iframe checks pass
      on 0.11.1 too, which is how #52 turned out to be wrong.
- [x] Headless Chrome on the seed data (8): All visits tile on the default tab
      matches the Traffic card total; By channel opens the card; Conversions tile
      shows "79 without consent"; journey tiles labeled; 7 tiles in one row at
      1440px (2 columns below 1100px, checked by screenshot); no console errors.
- Proven: no cookieless converters: 2 failures; counted as consented: 1;
  multi-touch cookieless: 1; conversion off the landing page: 1; tile never
  shown: 3; link doesn't switch tab: 1; column count not set: 1; journey stats
  include them: 2.
- Not tested: the tile hidden when there are no counts (counting off or a
  mid-range upgrade); it shares the card's condition, which is tested.

### CI on GitHub (#39): VERIFIED 2026-12-04
- [x] The whole suite runs on a GitHub runner: 406 checks pass, same count as
  the dev site (run 47435529927).
- [x] A deliberate break fails it: standard `utm_*` names given the first
  touch failed `fields-test.php` and `fields-client.js`; the run went red.
- [x] The changed `setup-forms.php` (iframe page, WPForms id) still sets up the
  dev site; full suite there passes.
- [x] Required status check `tests` on `phase-5` (confirmed in branch protection 2026-12-14).
- [ ] Not done: PHP / WP versions other than 8.2 / latest (#40).

### Risk register Tier 1 (#1-#6): VERIFIED 2026-11-24 (0.8.0)
Each fix was attacked, not just exercised. Server checks (PHP, 82), HTTP against
the live endpoint (30), headless Chrome (17); dashboard (26) and filter (19)
suites re-run green. Test rows tagged `vt_selftest`, removed after.
- [x] #1 No-nonce POST accepted; a stale nonce header is still a WP-core 403 (why
      capture.js never sends one); page HTML has no nonce; a static cached copy
      with a stale nonce injected records two distinct visitors; logged-in admin
      on the front end records; optimizer-exclusion attributes on both tags.
- [x] #2 /collect Set-Cookie: same id, ~365 days, path /, SameSite=Lax, not
      HttpOnly, host-only; the browser ends up with exactly one vt_anon.
- [x] #3 gclid / wbraid / msclkid / dclid / fbclid / mixed-UTM cases; empty,
      unknown and malformed click ids; 18 referrer cases (webmail, Android apps,
      Google non-search subdomains, real search engines, lookalike hosts). Browser:
      first, Google, reload, PayPal return, internal, direct return, HN, gclid
      sequence records exactly first + Google + HN + gclid.
- [x] #4 19 bot UAs flagged, 20 human UAs (in-app browsers, TV, console) not;
      bot and prefetch POSTs store nothing; Slack/Facebook/WhatsApp/Twitter unfurls
      create no touch; webdriver browser sends nothing; a prerendered page records
      nothing until opened, then exactly one touch.
- [x] #5 New York: four days incl. the 25-hour DST day match an independent count;
      boundaries 04:00Z / 04:59:59Z; default range ends on New York's today;
      durations identical in Tokyo and New York; timezone option restored.
- [x] #6 No/foreign/lookalike Origin 403; Referer fallback; malformed and
      injection-shaped ids 400; foreign and javascript: landing URLs dropped;
      future and 2020 times clamped, 3-day backlog kept; 20 per request; 100 per
      visitor per day; non-scalar fields; tags stripped; different-origin page
      (fetch, no-cors fetch, sendBeacon) stores nothing; Referrer-Policy
      no-referrer page still records. LIMIT confirmed: forged Origin + UA gets in.
- [x] Regression: CF7 conversion with hidden CRM fields, 64-char hash, raw email
      in no Vantage table.
- Found and fixed while proving: any "google" host (Gmail, Docs, the YouTube app)
  counted as organic search; server dedupe dropped referral touches; return visits
  from other sites were never captured; the CF7 test form still used `sl_` field
  names (rename leftover, fixed in the dev DB).

## Known gaps / next work

### Open owner decisions (index, logged 2026-12-04)
Parked on purpose, to come back to. Each has a recommendation; nothing is built
until the owner decides. Details are in the entries further down.

| # | Decision | Recommendation |
|---|---|---|
| D1 | How the Sankey and attribution models treat one-touch conversions without consent (#61) | Leave them out of both, show the count beside them |
| D2 | Beyond WordPress: own-site plugins (Craft, Drupal) or a hosted Vantage (Webflow, HubSpot CMS)? | See the entry below; design #64 as a CMS-neutral API either way |
| D3 | The brief's bootstrap endpoint (`/hello`) | Don't build it |
| D4 | Plugin repo workflow | **Decided 2026-12-04:** one pull request per item into `phase-5`; `phase-5` and `main` protected (pull requests only). Required test checks follow with CI (#39) |
| D5 | When to start the agent-run support goal (entry below) | First step done: the tests run in GitHub CI (#39). Next would be the mailbox and a private ticket store |
| D6 | Site (endurain/throughline): hide from search engines (noindex) until the placeholders are filled? | Yes, if the site URL will be shared before then |
| D7 | Site: point getcomperio.com at it, and stay on GitHub Pages or move to Cloudflare Pages? | Cloudflare Pages once agents propose changes (a preview link per pull request) |
| D8 | Site content: founder name and story, pronunciation, CTA destinations, Vantage availability wording, real Labs posts | Owner supplies; listed in the site's `CLAUDE.md` |

Owner to-do (not a decision): apply the corrections to the messaging doc
(iframe forms get the campaign, the caching wording, pass-through verified,
the no-renaming line).

- **Planned goal (owner, 2026-12-04, not now): an agent runs support.** Mail to
  the support address gets a reply (owner on CC), the issue is logged, and a fix
  is proposed as a pull request the owner merges. Design points:
  - The agent that reads email can reply (limited templates) and open issues,
    nothing else. Email is untrusted input. A separate agent does the fix from
    the issue only, and the owner merges.
  - Customer details never go in this public repo: tickets in a private store,
    only a cleaned-up bug report here.
  - Escalated to the owner with a holding reply: pricing, refunds, legal or
    GDPR questions, security reports, angry mail.
  - Needs the plugin tests running on a WordPress in GitHub CI: done (#39,
    2026-12-04).
  - Phase in: owner approves drafts, then automatic how-to replies, then
    automatic fix pull requests.
- **Visitors without consent** (0.11.0, 2026-12-03; dashboard tile and demo data
  0.11.1): counts and landing-page form credit built. Open: how the Sankey and
  attribution models treat one-touch conversions without consent (#61).
  Iframe forms get the landing campaign too (0.11.2, #52 corrected, #62). **Before shipping:** legal check of the form credit (#57), a real
  banner (#46). Later: estimated totals (#55), other form plugins in this mode
  (#54). (Iframe forms already get the landing campaign: #52 was wrong, #62 fixed.)
- **Phase 6 is complete** (0.10.0, 2026-12-03) except the per-form choice (#45).
  **Next:** test hardening: CI on GitHub is done (#39, 2026-12-04); then the
  PHP / WP version matrix (#40, a matrix on the CI job), upgrade test (#41); then a real consent banner (#46) and the pre-ship blockers
  (#8, #15, #57, #76). The security review (#34) is done.
- **Phase 5 is complete** (0.7.0) and **Tier 1 of the risk register** (0.8.0).
  **Next:** Phase 6 (privacy, settings, retention, deletion), or the register's
  quick wins (#17 UTM case-normalizing) and Tier 4 (#20 PII in URLs, #21 consent).
- **Security / privacy (2026-11-26 assessment):** WP-side basics are solid
  (capabilities + nonces on admin actions, prepared SQL, escaped output, XSS probe
  inert). Open: #20 forged requests, #28 transient/DB bloat, #31 pepper location,
  #33 consent, #34 formal review before a paying client. Since then #31, #33 and #34 are resolved and #28 partly (#74); #20 stays a known limit.
- **Roadmap ideas:** `docs/internal/ROADMAP.md` (agent API, coverage, trust,
  data out, findings, privacy; priorities P1-P3) and
  `docs/internal/COMPETITIVE_REVIEW.md` (HandL and LeadSource, incl. the HandL deep
  review). `docs/internal/` is gitignored on purpose: the repo is public and these
  hold strategy and unreported competitor bugs. They exist on the dev machine only.
- **Tier 1 brief reconciliation** (`VANTAGE_TIER1_FIXES.md`, external doc set):
  0.8.0 already covers most of it by different means; 0.8.3 did staff exclusion,
  the maintained bot list, the /collect body cap and the form-path UUID check (#30).
  0.8.4 did the last item, PII out of stored UTMs and URLs (#32). Nothing left.
  Kept deliberately different: `fbclid` = `facebook / social` (the brief says
  paid_social, but fbclid is on organic clicks too).
- **Open decision: the brief's bootstrap endpoint** (`/hello` minting a signed
  anon_id and a rotating ingest token). 0.8.0 already gets cache safety and a
  server-set cookie from /collect itself. Because /hello must be public, anyone can
  fetch tokens and signed ids from it, so it adds little against forgery while
  adding a request per visitor and a first-visit ordering problem. Recommendation:
  don't build it. Note `VANTAGE_MESSAGING.md`'s caching FAQ is written for the
  bootstrap design and should be reworded to the 0.8.0 design before publishing.
- **Revisit list from Tier 1:** #16-#22 open (real-plugin and real-Safari checks,
  localStorage wipe, proxy IPs, forged requests, JS bots, non-Chrome Origin);
  #23-#27 documented limits.
- **Form plugins:** 0.8.1 records conversions from Formidable, Fluent and Ninja
  (tested) and Elementor Pro (untested, #35); 0.8.2 fills CRM pass-through fields
  in all of them. Next (optional): a one-click "add CRM fields to this form"
  admin screen (HandL has one; notes in
  `docs/internal/COMPETITIVE_REVIEW.md`).
- **Pre-ship blockers:** live Pardot/HubSpot iframe test (#8); Gravity Forms
  untested (#15); seed and clear buttons (#76); report memory and time on
  larger sites (#80, measured from #10). Owner decision from the fresh review:
  the default for visitors without consent (#83).
- **Open limits:** CF7 6.2+ needs PHP 8.3 (#6).
- **Open decision, near term (owner, logged 2026-12-04): beyond WordPress, stay
  "runs on your own site" or add a hosted Vantage?** Not decided; decide before
  building past #64.
  - Market (W3Techs via Search Engine Journal, Nov 2026): WordPress ~58% of
    known-CMS sites and slipping; then Shopify ~7.9%, Wix ~6.2%, Squarespace,
    then Joomla, Drupal, Webflow in low single digits; Craft and Statamic a
    fraction of a percent each.
  - Hosted builders (Shopify, Wix, Squarespace, Webflow, HubSpot CMS) allow
    scripts but no server code: capture.js runs, but endpoints, storage, form
    hooks and the dashboard need a hosted Vantage (Phase 7). Self-hosted CMSs
    (Drupal, Craft, Statamic, Joomla) can take a native plugin and keep data in
    the customer's database.
  - Fit for B2B lead gen (Pardot / HubSpot): Webflow and HubSpot CMS are likely
    the largest non-WordPress pools (hosted only). Drupal: enterprise,
    higher-ed, long sales cycles. Craft: small, agency-built marketing sites,
    paid plugin store; best second native plugin. Shopify: purchases, not
    leads (a different product). Joomla: skip.
  - Option A, own-site only: WordPress, then Craft (then maybe Drupal).
    Extract a CMS-neutral PHP core (classification, privacy rules, hashing,
    models, reports) with thin per-CMS adapters (endpoints, storage, form
    hooks, settings, dashboard). Roughly 1-2 weeks per CMS after the core,
    plus a full test suite each. Keeps "your data stays in your database".
  - Option B, add hosted ingestion: one build covers every platform incl.
    Webflow and HubSpot CMS, but data leaves the customer's database (or that
    stays a WordPress-only promise); much bigger build (accounts, hosting,
    security, billing).
  - Either way: design #64's config and API-key conversion endpoints as a
    CMS-neutral API (they are most of a hosted ingestion API), and keep new
    logic out of WordPress-specific code where easy.
- **Planned: headless WordPress support (#64).** Config endpoint, allowed
  frontend domains setting, API-key conversion endpoint, setup guide (proxy
  recommended), cross-domain tests.
- Phase 7 (hosted) stays parked.

## How to resume in a code tool
Paste `BUILD_PLAN.md` (the phase you're on) + this `BUILD_LOG.md` into the tool
for full context. `docs/DEV_NOTES.md` has the architecture and file map. Keep the
sink pattern (controller never writes the DB directly) and the capture.js
"no WordPress references" rule intact.
