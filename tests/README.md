# Vantage tests

End-to-end checks against a running dev site: real form plugins, a real browser
(headless Chrome), and the real database. Nothing here runs in production; every
PHP script exits unless run from the command line.

## One-time setup

1. A dev WordPress site with Vantage active and any of the free form plugins you
   want covered: Contact Form 7, WPForms Lite, Formidable, Fluent Forms, Ninja Forms.
   For the consent test, install (don't activate) the free WP Consent API plugin
   (`wp-consent-api`); the test switches it on and back off.
2. `cd tests && PUPPETEER_SKIP_DOWNLOAD=1 npm install` (uses your installed Chrome).
3. Set the env vars below, then create the test forms and pages:
   `php tests/php/setup-forms.php` (idempotent).
4. Switch on iframe attribution (Settings > Iframe forms, or option
   `vantage_iframe_enabled` = 1) and seed demo data for the dashboard test
   (Settings > Seed demo data, or `php tests/php/seed-demo.php`).

GitHub Actions does all of this on a throwaway site for every pull request:
`.github/workflows/tests.yml` and `tests/ci/setup-wp.sh` (pinned plugin versions).

| Env var | What | Default |
|---|---|---|
| `VT_WP_ROOT` | WordPress root (folder with `wp-load.php`) | required |
| `VT_SITE` | Site URL for the browser | `http://localhost` |
| `VT_HOST` | Host name PHP pretends to be | `localhost` |
| `VT_PHP` | PHP binary (the site's PHP version) | `php` |
| `VT_DB_SOCKET` | MySQL socket, if PHP CLI can't find it by default | unset |
| `VT_CHROME` | Chrome executable | macOS default path |

## Run

    sh tests/run.sh

Runs `php/*-test.php`, then `unit/*.js`, `browser/*.js` and `mcp/*.js`, then deletes the test traffic. Every
check prints PASS/FAIL; the exit status is non-zero if any failed. Single files
can be run directly, e.g. `node tests/browser/forms-conversions.js ninja`.

| Test | Checks |
|---|---|
| `php/bots-test.php` | 27 real and in-app browsers pass the bot filter; known crawlers, AI fetchers, tools and HTTP libraries don't; the maintained list is in use; speed |
| `php/ingest-test.php` | /collect 64 KB body cap; form submissions need a UUID v4 visitor id; staff get no capture (admins, the `vantage_exclude_user` filter) while subscribers do |
| `php/channels-test.php` | Channel rules: AI chats as medium "ai" by referrer, Android app and utm_source (#69), Gemini not Google search (#70), owner-set medium kept, look-alike hosts, the earlier search / email / social / click-id / direct rules, visits report |
| `php/security-test.php` | Security review fixes (#72, #74): no visitor id in /collect responses; no daily-cap rows for new or made-up ids, cap still holds; IPv6 rate limit by /64 |
| `unit/capture-cookie.js` | capture.js cookies get Secure on https pages (#73): runs capture.js in Node on a stand-in page, no browser or site needed |
| `php/updater-test.php` | Signed updates from GitHub releases (#71), mocked HTTP: offered through the real WordPress update check only when signed by our key for that version; refused: unsigned, other key, broken or re-tagged signature, .sig elsewhere, changed download, package from elsewhere; GitHub errors retried hourly; no site address sent; the key tool |
| `php/pages-report-test.php` | Top converting pages (#68): ranking, page folding (query, trailing slash, home, other host, no page), people across devices, forms, top channel, filters, range, REST admin-only |
| `php/privacy-test.php` | No personal data stored (#32): URL/value rules incl. tricky inputs, /collect and form paths, background scrub of old rows |
| `php/data-rights-test.php` | Retention (only old rows, emptied visitors, past one batch, refuses if real data is older than its window); erasure and export through WordPress's privacy tools (both devices, others untouched, no email in output); pepper states incl. the upgrade case and erasure under a mismatched wp-config pepper; uninstall on a throwaway table prefix, with and without "keep data" |
| `browser/consent-client.js` | Consent mode (run with "Visitors without consent: nothing"): nothing stored/sent/added before consent; the site's own signal; WP Consent API allow / remember / deny / category / late consent type; withdrawal clears the browser and the API can't recreate the id (#42); iframe forms released at once |
| `php/cookieless-test.php` | Visitors without consent, server side: /hit counts (aggregation, host-only referrer, no id / URL columns, bots, other sites, settings), visits report (classification, consent split, filters), form credit from vt_ctx ($_POST, Fluent, Ninja; invalid / foreign / switched off; visitor id wins), summary count, erasure, retention, schema 1 to 2 upgrade on a throwaway prefix |
| `browser/cookieless-client.js` | Visitors without consent in Chrome: nothing stored and no id; vt_ctx + CRM field on the landing page; CF7 and Ninja submissions credited; Pardot iframe gets the landing campaign (also with the WP Consent API), other iframes untouched; counted once (also on a real navigation), internal pages and reloads not; consent on the page; "count only" and "nothing" |
| `php/seeder-test.php` | Demo data on a throwaway table prefix: about 4% cookieless converters (one touch, conversion on the landing page), visit counts split by consent to match, summary and visits report, journey stats unaffected by conversions without consent, clear() empties every table |
| `browser/admin-dashboard.js` | Dashboard on the seed data: All visits tile matches the Traffic card, By channel opens it, conversions without consent shown, journey tiles labeled, tiles in one row, Top converting pages card ranked and within the Conversions total, no console errors |
| `php/fields-test.php` | Form field names: defaults (utm_* last touch, click ids, vt_*), the customer's names saved cleaned (bad characters, spaces, vt_*, duplicates, too many refused with a reason) and winning over built-in names, standard names off, iframe parameter list |
| `browser/fields-client.js` | Settings > Form fields saves and refuses; a two-visit journey fills utm_source (last), the customer's Original_Source (first), gclid (latest), Elementor-style and wrapper-class fields; never overwrites; look-alike names untouched; Pardot iframe URL gets utm_* and customer names, keeps existing params; standard names off; without consent |
| `browser/admin-privacy.js` | Settings > Privacy: saves, refuses crafted values and logged-out posts, pepper line matches the stored value |
| `php/mcp-test.php` | AI endpoint: HTTPS required outside local/dev; key format, hashing, verification and revocation |
| `mcp/mcp-client.js` | AI endpoint with the official MCP SDK client: initialize, 10 tools, results match the reports (incl. top pages), no personal data in any output, numbers printed short, input errors, auth (none / wrong / URL / revoked), call log, GET 405, rate limit |
| `browser/admin-keys.js` | Settings: create a key, shown once and never in a URL, works, last-used updates, revoke cuts it off |
| `php/elementor-stub-test.php` | Elementor Pro handler with a stand-in record (Pro isn't installable without a license) |
| `browser/capture-client.js` | Staff opt-out marker survives logging out; `?vantage_optout=1/0`; capture.js's copy of the PII rules matches PHP and a real visit stores no PII; a 45-touch backlog reaches the server in full |
| `browser/forms-conversions.js` | Each form plugin: a valid submission records exactly one conversion on the right visitor with an email hash; a rejected one records nothing |
| `browser/forms-crm.js` | CRM pass-through fields filled in each plugin and present in its submit request; Elementor/Gravity-style markup; sanitizing of crafted links |

## Test traffic

Test visits carry `vt_selftest` in the URL. `php/cleanup-selftest.php` deletes every
visitor with such a touch (and their touches and conversions); `run.sh` calls it
at the end.

## Gotchas

- Vantage filters headless Chrome as a bot, by design. `lib.js` sets a normal user
  agent and launches with `--disable-blink-features=AutomationControlled`.
- Don't wait for `networkidle0`: capture.js's `keepalive` fetch never shows as
  finished. Wait for `load` plus a delay.
- On an `http://` dev site, `https://` referrers arrive empty (browser rule).
