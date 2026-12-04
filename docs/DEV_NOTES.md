# Vantage — Developer Notes

## Architecture at a glance

```
Browser (capture.js, framework-agnostic)
   | POST /wp-json/vantage/v1/collect  { anon_id, touches[] }
   v
REST controller (class-vantage-rest.php)   <- validate + sanitize only
   | hands batch to
   v
Sink (Vantage_Sink)                          <- destination-agnostic
   - Vantage_DB_Sink (default): writes local WP tables
   - filter: vantage_sink  (Phase 7 swaps in a remote-API sink)
```

The controller never touches the DB. Everything destination-specific lives behind
the sink. Keep it that way.

### Forms and iframe attribution (Phase 3)

```
capture.js            vt_anon_id hidden field + fills existing CRM fields whose
                      name is in VantageConfig.fields.names (Vantage_Fields: the
                      customer's names, standard utm_* = last touch and click
                      ids, vt_*). Matched by name, name[k], id / form-field-k /
                      field_k, class, or wrapper class; vt_* names also by id
                      ending -k / _k. Empty fields only. Values sanitized +
                      capped in attributionValues()
                      (MutationObserver covers forms added later); fires
                      `vantage:ready`; exposes Vantage.getAttribution()/fillFields()
class-vantage-forms submit hooks -> hash email -> sink. CF7 (wpcf7_mail_sent
                      + wpcf7_mail_failed), Gravity, WPForms, Formidable, Fluent
                      (anon id parsed from the raw `data` string), Ninja (anon id
                      sent as `extra` by an inline bridge script), Elementor Pro

Iframe attribution (toggle: vantage_iframe_enabled, allowlist: vantage_iframe_domains)
class-vantage-iframe  output buffer: allowlisted <iframe src> -> data-vt-src +
                        data-vt-pending, + <noscript> copy, + inline 2.5s fail-safe
iframe-attribution.js   appends VantageConfig.iframe.params (Vantage_Fields::
                        iframe_params()) not already in the URL, sets src;
                        rewrites late-added iframes; HubSpot onFormReady -> fillFields
```

Never put attribution into server-rendered HTML: it would be cached and served to
other visitors. The server only defers; the browser fills.

### Reporting (Phase 4)

```
GET /wp-json/vantage/v1/reports/{summary|conversions|attribution|sankey|traffic|dropoff|filters}
    common: start, end (YYYY-MM-DD, site tz), group_by=source|campaign,
            campaign (exact utm_campaign), channel (exact "source / medium")
    filters: campaign + channel options in range, people counts (ignores filters)
    conversions: page, per_page   sankey: max_steps, include_nonconverters
    dropoff: quiet_days           auth: manage_options (cookie + X-WP-Nonce)

class-vantage-rest-admin  route + arg validation -> Vantage_Reports::{report}()
class-vantage-reports     load_people(): people touched/converted in range, all
                            their touches + conversions, stitched by hashed_email
                            classify(): touch -> source/medium/campaign/channel
                            journeys(): conversion + path (touches <= conversion)
```

Reports read the local tables directly (they are not on the ingestion path, so
the sink rule doesn't apply). Never return `hashed_email` from a report.
Sankey nodes: `{id: "step|label", label, step, value}`; links reference ids.

### Dashboard (Phase 5)

```
Vantage > Dashboard (toplevel_page_vantage)   Vantage_Admin::render_dashboard(): mount point
  enqueue (this hook only): dashboard.css, vendor/echarts, dashboard.js
  window.VantageDashboard = { api, nonce, today, timezone, settingsUrl }
dashboard.js  filters (URL hash) -> 6 parallel GETs (summary, sankey, attribution,
              traffic, dropoff, filters) -> tiles + two tabs
              Sankey: foldSankey() keeps the 7 biggest channels, rest -> "Other"
              (sums only); fixed node order; labels by node height
              everything else: HTML/CSS tables + bars, shared .vt-tip tooltip
Vantage > Settings (vantage_page_vantage-settings)  the pre-0.7 admin page
```

Channel colors: `CHANNEL_PALETTE` + `assignSlots()` / `colorOf()` in dashboard.js.
Slots persist in localStorage (`vantage.channelSlots.v1`); never color by rank.

Labels are visitor data: build DOM with `textContent` (the `h()` helper), and
`esc()` anything handed to an ECharts tooltip formatter. Brand tokens and the
validated data colors are CSS variables at the top of `dashboard.css`.

## Data model

- `vt_visitors` — `id`, `anon_id` (unique), `hashed_email` (null until convert),
  `cookieless` (1 = made on the server for a form submitted without consent;
  its id never reached the browser), `first_seen`, `last_seen`.
- `vt_touches` — `id`, `visitor_id`, `utm_*`, `click_ids` (json), `referrer`,
  `landing_url`, `touch_time`.
- `vt_conversions` — `id`, `visitor_id`, `form_id`, `form_type`, `page_url`,
  `conversion_time`.
- `vt_entries` (schema 2): visit counts without ids: `hour`, `dims` (md5 of the
  source columns; unique with hour), `utm_source/medium/campaign`, `click_key`,
  `ref_host`, `consented`, `visits`. Written by `Vantage_Entries` with INSERT ...
  ON DUPLICATE KEY UPDATE visits = visits + 1.

Identity resolution: `anon_id` links touches before a form submit. On submit, the
hashed email is written to that visitor row, merging their history. Phase 3.

## Hashing

- `Vantage_Pepper::hash_email($email)` = `hash_hmac('sha256', strtolower(trim($email)), pepper)`.
- Raw email is discarded by the caller immediately. Never log it, never store it,
  never put it in an error message.
- Pepper: `VANTAGE_PEPPER` constant preferred, else autoload=off option.
- Rotating the pepper breaks all historical matching. Treat as permanent.
  `vantage_pepper_check` holds a 16-hex HMAC fingerprint of the pepper that made
  the stored hashes (set on first use; on upgrade, from the database copy).
  `Vantage_Pepper::check()` reports database / constant / both / mismatch /
  changed for the settings page; `candidates()` lists every pepper that may have
  made stored hashes, and erasure checks all of them.

## Privacy controls (Phase 6)

- **Consent** (`Vantage_Consent`, capture.js `consentGranted()`): decided in the
  browser (pages are cached). Order: mode `off` -> granted; `window.vantageConsent`
  boolean; WP Consent API `wp_has_consent(category)` (waits while
  `waitfor_consent_hook` is set and `wp_consent_type` isn't); else granted unless
  mode is `require`. Re-evaluated on `wp_listen_for_consent_change`,
  `wp_consent_type_defined` and `vantage:consent`. Not active = no storage, no
  id cookie (getAnonId() won't create one), no sync, no form fields; withdrawal
  clears storage, the id cookie, injected inputs and CRM fields it filled.
  No script dependency on `wp-consent-api` (a deregistered dependency would make
  WordPress drop capture.js silently): config `consent.api` tells capture.js the
  API is active, and it decides at DOMContentLoaded if `wp_has_consent` isn't
  defined yet (the API's script prints after capture.js). While waiting it fires `vantage:waiting` and sets
  `window.vantageWaiting`, and iframe-attribution.js releases held iframes at once
  (bare, unless the no-consent form credit applies; see below).
- **Without consent** (0.11.0, option `vantage_without_consent` = full / count /
  none, in `consent.without`). capture.js computes `here` once at start (this
  page's touch and whether it's an entry: campaign, external or no referrer, and
  not a reload / back-forward). Counter: `sendHit()` POSTs source fields only to
  `/hit` with `credentials: 'omit'`, once per entry page: at once with consent,
  else on consent, pagehide / hidden, or a 30 s timer (`armHit()`). Form credit
  (`passive()`, full only, entry pages only): hidden `vt_ctx` (JSON touch) on
  every form incl. later ones, CRM fields from that one touch, `window.Vantage`
  API exposed (Ninja's bridge and iframe-attribution.js read it); in full mode
  on an entry page `evaluate()` fires `vantage:ready` instead of
  `vantage:waiting`, so iframe forms get `getAttribution()` (this page's touch)
  in their URL even when the iframe script was already waiting (WP Consent API
  sites, #62). `begin()` removes `vt_ctx`.
  Server: `Vantage_Forms::handle()` uses `context_touch()` only when there is no
  valid `vt_anon_id`; a sink implementing `Vantage_Cookieless_Sink` makes the
  visitor (`record_cookieless()`); other sinks don't get these conversions. The
  server re-checks the setting on /hit and forms.
- **Retention** (`Vantage_Retention`): option `vantage_retention_days` (0 =
  forever; only `CHOICES` accepted). Daily cron `vantage_retention`, LIMITed
  DELETE loops of 5,000 (up to 100k rows per table per run, then a follow-up run
  a minute later). Emptied visitors are removed with NOT EXISTS checks.
- **Erasure / export** (`Vantage_Erasure`): WordPress's
  `wp_privacy_personal_data_erasers` / `_exporters`. Email -> hash under every
  candidate pepper -> visitor rows -> delete or list their touches and conversions.
- **Uninstall** (`uninstall.php` -> `Vantage_Uninstall`): drops the vt_ tables,
  deletes `vantage_%` options and `vt_` / `vantage_` transients, clears cron; per
  site on multisite. Option `vantage_keep_data` keeps everything but cron.
  Deactivation only clears cron.

## Capture script rules

- No WordPress references in `capture.js` or `iframe-attribution.js` (code only;
  the explanatory header comment in `capture.js` mentions WordPress by name).
- Config comes in via `window.VantageConfig` (endpoint, debug, iframe,
  piiParams, consent, extraIgnoreReferrers), injected with `wp_localize_script` and filterable with
  `vantage_capture_config`. Defaults make it run with no config at all.
- **Nothing per-visitor in the page** (no nonce): pages are served from
  full-page caches. Never add one back.
- Transport is a no-op when `cfg.endpoint` is absent. The POST pins
  `referrerPolicy: 'same-origin'` so the endpoint's Origin check always works.
- What records a touch: a campaign hit (UTMs or click id), the first-ever visit,
  and a return visit with an external referrer (not in `ignoreReferrers`).
- Skips `navigator.webdriver` browsers; prerendered pages wait for
  `prerenderingchange`.

## File map

```
vantage.php                         main loader, hooks
includes/
  class-vantage-schema.php          tables (dbDelta)
  class-vantage-pepper.php          pepper + hash_email + change detection (#31)
  class-vantage-privacy.php         no PII in stored URLs / UTMs (#32) + old-row scrub
  class-vantage-consent.php         consent mode settings, WP Consent API registration
  class-vantage-retention.php       retention window + daily purge
  class-vantage-erasure.php         WordPress privacy tools: erase / export by email
  class-vantage-uninstall.php       what uninstall.php removes
  class-vantage-api-keys.php        API keys for the AI endpoint
  class-vantage-mcp.php             AI assistant endpoint (MCP)
  class-vantage-activator.php       activate/deactivate
  class-vantage-seeder.php          synthetic data
  class-vantage-capture.php         enqueue capture.js + config
  interface-vantage-sink.php        Vantage_Sink
  class-vantage-db-sink.php         local-DB sink (+ dedupe)
  class-vantage-sinks.php           sink resolver (filter)
  class-vantage-rest.php            /collect endpoint: origin check, validation,
                                      caps, server-set vt_anon cookie (no nonce)
  class-vantage-entries.php         /hit endpoint: cookieless visit counts
  class-vantage-bots.php            bot / preview / prefetch detection
  class-vantage-forms.php           form hooks + identity resolution
  class-vantage-fields.php          which field / iframe parameter names get which value
  class-vantage-iframe.php          iframe deferral (output buffer) + settings helpers
  class-vantage-reports.php         report computations (Phase 4)
  class-vantage-rest-admin.php      admin-only /reports/* endpoints
  class-vantage-cli.php             wp vantage seed|clear
admin/
  class-vantage-admin.php           Dashboard page + Settings page (counts, privacy:
                                      consent / retention / erasure links / uninstall /
                                      pepper, iframe settings, AI access, demo data)
uninstall.php                       runs Vantage_Uninstall when the plugin is deleted
assets/js/
  capture.js                          framework-agnostic capture + form prep
  iframe-attribution.js               framework-agnostic iframe src rewrite + HubSpot fill
  dashboard.js                        admin dashboard (Phase 5)
assets/css/
  dashboard.css                       dashboard styles + brand tokens
assets/vendor/echarts/                ECharts 6.1.0 + LICENSE/NOTICE files
docs/                                 this folder
```

## Bot list

`includes/data/crawler-patterns.php` is generated from the crawler-user-agents
project (MIT; `crawler-patterns-LICENSE`). To update:

1. Download a release: `npm pack crawler-user-agents@<version>` (or the JSON
   from GitHub) and unpack it.
2. `php tools/generate-crawler-patterns.php package/crawler-user-agents.json <version>`
3. Run `php tests/php/bots-test.php`. A new pattern that matches a real browser
   fails a "person:" check; add it to `Vantage_Bots::LIST_EXCLUDE` with a comment.

## Tests

See `tests/README.md`. `sh tests/run.sh` with the env vars set.

## Conventions

- Tables via `Vantage_Schema::table('visitors')`.
- Prepared statements for all queries with variables.
- Prefix: tables `vt_`, classes `Vantage_`, options `vantage_`.
- Bump `VANTAGE_VERSION` each phase; `VANTAGE_DB_VERSION` only on schema change.
