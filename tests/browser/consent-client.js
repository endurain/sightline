// Consent mode (#33) in a real browser:
//   - "Always wait": nothing stored, sent or added to forms until the site's own
//     signal (vantage:consent / window.vantageConsent); withdrawing clears it all
//   - WP Consent API (opt-in banner simulated the way banners do it): waits,
//     captures on "allow", remembers it on the next page, clears on "deny",
//     honors the chosen category, waits for a late-decided consent type
//   - WP Consent API without any banner: captures (the API's own default)
//   - "auto" without the API: captures as before
//   - iframe forms load immediately (unchanged) while capture waits
// Runs with "Visitors without consent: nothing", so "nothing before consent"
// means nothing at all; cookieless-client.js covers the other settings.
// Turns the WP Consent API plugin on for the middle part and restores the
// plugin and settings afterwards.
// Usage: node tests/browser/consent-client.js
const { SITE, sleep, check, done, launch, newVisitor, php } = require('./lib');

const API = 'wp-consent-api/wp-consent-api.php';
const state = (...a) => php('wp-state', a).trim();
const PAGE = SITE + '/vantage-form-test/';

/** Open a page as a fresh or existing visitor; returns /collect requests seen. */
async function visit(page, url, collects) {
  await page.goto(url, { waitUntil: 'load' });
  await sleep(900);
  return collects;
}
const snapshot = page => page.evaluate(() => ({
  touches: localStorage.getItem('vt_touches'),
  anonCookie: /(?:^|; )vt_anon=/.test(document.cookie),
  input: !!document.querySelector('input[name="vt_anon_id"]'),
  field: (document.querySelector('[name="vt_first_utm_source"]') || {}).value || '',
  waiting: window.vantageWaiting === true,
  anon: window.Vantage && window.Vantage.getAnonId ? (document.cookie.match(/(?:^|; )vt_anon=([^;]*)/) || [])[1] : null,
}));
function track(page) {
  const list = [];
  // Any Vantage request: with "nothing" set, not even a visit count.
  page.on('request', r => { if (/\/vantage\/v1\/(collect|hit)/.test(r.url())) { list.push(r.url()); } });
  return list;
}
const nothing = s => !s.touches && !s.anonCookie && !s.input && s.field === '';

(async () => {
  const saved = { mode: state('get', 'vantage_consent_mode'), cat: state('get', 'vantage_consent_category'), without: state('get', 'vantage_without_consent'), api: state('plugin-active', API) };
  const browser = await launch();
  try {
    state('set', 'vantage_without_consent', 'none');
    /* ---- "Always wait", no WP Consent API: the site's own signal ---- */
    state('plugin-off', API);
    state('set', 'vantage_consent_mode', 'require');
    {
      const { ctx, page } = await newVisitor(browser);
      const collects = track(page);
      await visit(page, PAGE + '?utm_source=vt_consent_req&vt_selftest=1', collects);
      let s = await snapshot(page);
      check('require: before consent nothing stored, no id cookie, no form field', nothing(s), JSON.stringify(s));
      check('require: before consent nothing sent', collects.length === 0, String(collects.length));
      check('require: add-ons told capture is waiting', s.waiting);

      const resp = page.waitForResponse(r => r.url().includes('/vantage/v1/collect'), { timeout: 5000 }).catch(() => null);
      await page.evaluate(() => document.dispatchEvent(new CustomEvent('vantage:consent', { detail: { granted: true } })));
      const r = await resp;
      await sleep(300);
      s = await snapshot(page);
      check('require: consent signal starts capture (stored, id, form field, CRM field)', !!s.touches && s.anonCookie && s.input && s.field === 'vt_consent_req', JSON.stringify(s));
      check('require: ... and sends it (200)', r && r.status() === 200, r ? String(r.status()) : 'no request');
      const rows = JSON.parse(php('touches-for', [s.anon]))[s.anon] || [];
      check('require: touch stored on the server', rows.some(t => t.utm_source === 'vt_consent_req'), JSON.stringify(rows));

      await page.evaluate(() => document.dispatchEvent(new CustomEvent('vantage:consent', { detail: { granted: false } })));
      await sleep(300);
      s = await snapshot(page);
      check('require: withdrawing clears storage, id cookie, form field and filled CRM field', nothing(s), JSON.stringify(s));
      const before = collects.length;
      await page.evaluate(() => window.Vantage.sync());
      await sleep(400);
      check('require: nothing sent after withdrawal', collects.length === before);

      await visit(page, PAGE + '?utm_source=vt_consent_req2&vt_selftest=1', collects);
      s = await snapshot(page);
      check('require: next page without a signal stays off', nothing(s) && collects.length === before, JSON.stringify(s));
      await ctx.close();
    }

    /* ---- iframe forms load at once while capture waits ---- */
    {
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/vantage-iframe-test/?utm_source=vt_consent_if&vt_selftest=1', { waitUntil: 'domcontentloaded' });
      await sleep(400); // well under the 1.5 s fallback
      const f = await page.$eval('#sl-pardot', e => ({ src: e.getAttribute('src') || '', pending: e.hasAttribute('data-vt-pending') }));
      check('require: held iframe form released immediately, without attribution', !f.pending && f.src.includes('go.pardot.com') && !f.src.includes('vt_first'), JSON.stringify(f));
      await ctx.close();
    }

    /* ---- "auto" without the API: captures as before ---- */
    state('set', 'vantage_consent_mode', 'auto');
    {
      const { ctx, page } = await newVisitor(browser);
      const collects = track(page);
      await visit(page, PAGE + '?utm_source=vt_consent_auto&vt_selftest=1', collects);
      const s = await snapshot(page);
      check('auto, no consent API: captures', !!s.touches && s.input && collects.length > 0, JSON.stringify(s));
      await ctx.close();
    }

    /* ---- WP Consent API ---- */
    const on = state('plugin-on', API);
    check('WP Consent API plugin activated for the test', on === 'ok', on);
    {
      const html = await (await fetch(PAGE + '?vt_selftest=1')).text();
      // capture.js must not depend on the API's script (a deregistered
      // dependency would drop capture.js); it prints first and waits instead.
      const a = html.indexOf('wp-consent-api.min.js'), c = html.indexOf('/vantage/assets/js/capture.js');
      check('capture.js has no script dependency: prints before the consent API script (and waits for it)', a > -1 && c > -1 && c < a, c + ' / ' + a);
      check('config tells capture.js the API is present', /"api":"?(true|1)"?/.test(html.slice(html.indexOf('VantageConfig'), html.indexOf('VantageConfig') + 4000)));
    }
    {
      // No banner sets a consent type: the API allows everything.
      const { ctx, page } = await newVisitor(browser);
      const collects = track(page);
      await visit(page, PAGE + '?utm_source=vt_consent_nobanner&vt_selftest=1', collects);
      const s = await snapshot(page);
      check('API without a banner: captures (API default)', !!s.touches && collects.length > 0, JSON.stringify(s));
      await ctx.close();
    }
    {
      // An opt-in banner, simulated the way banners do it.
      const { ctx, page } = await newVisitor(browser);
      await page.evaluateOnNewDocument(() => { window.wp_consent_type = 'optin'; });
      const collects = track(page);
      await visit(page, PAGE + '?utm_source=vt_consent_optin&vt_selftest=1', collects);
      let s = await snapshot(page);
      check('opt-in banner, no choice yet: nothing stored or sent', nothing(s) && collects.length === 0, JSON.stringify(s));

      await page.evaluate(() => window.wp_set_consent('statistics', 'allow'));
      await sleep(900);
      s = await snapshot(page);
      check('"allow": capture starts on the same page', !!s.touches && s.input && s.field === 'vt_consent_optin' && collects.length > 0, JSON.stringify(s));

      await visit(page, PAGE + '?utm_source=vt_consent_optin2&vt_selftest=1', collects);
      s = await snapshot(page);
      check('next page: remembered, captures at once', JSON.parse(s.touches || '[]').some(t => t.utm_source === 'vt_consent_optin2'), s.touches);

      const n = collects.length;
      await page.evaluate(() => window.wp_set_consent('statistics', 'deny'));
      await sleep(200);
      // The browser API must not bring the id back (#42).
      await page.evaluate(() => { window.Vantage.getAnonId(); window.Vantage.sync(); window.Vantage.getAttribution(); });
      await sleep(400);
      s = await snapshot(page);
      check('"deny": stops and clears this browser', nothing(s), JSON.stringify(s));
      await visit(page, PAGE + '?utm_source=vt_consent_optin3&vt_selftest=1', collects);
      s = await snapshot(page);
      check('after "deny": later pages capture nothing', nothing(s) && collects.length === n, JSON.stringify(s));
      await ctx.close();
    }
    state('set', 'vantage_consent_category', 'marketing');
    {
      const { ctx, page } = await newVisitor(browser);
      await page.evaluateOnNewDocument(() => { window.wp_consent_type = 'optin'; });
      const collects = track(page);
      await visit(page, PAGE + '?utm_source=vt_consent_mkt&vt_selftest=1', collects);
      await page.evaluate(() => window.wp_set_consent('statistics', 'allow'));
      await sleep(700);
      let s = await snapshot(page);
      check('category "marketing": statistics consent is not enough', nothing(s) && collects.length === 0, JSON.stringify(s));
      await page.evaluate(() => window.wp_set_consent('marketing', 'allow'));
      await sleep(900);
      s = await snapshot(page);
      check('category "marketing": marketing consent starts capture', !!s.touches && collects.length > 0, JSON.stringify(s));
      await ctx.close();
    }
    state('set', 'vantage_consent_category', 'statistics');
    {
      // A banner that decides the consent type later (after a region lookup).
      const { ctx, page } = await newVisitor(browser);
      await page.evaluateOnNewDocument(() => { Object.defineProperty(window, 'waitfor_consent_hook', { get: () => true, set: () => {} }); });
      const collects = track(page);
      await visit(page, PAGE + '?utm_source=vt_consent_late&vt_selftest=1', collects);
      let s = await snapshot(page);
      check('consent type not decided yet: waits', nothing(s) && collects.length === 0, JSON.stringify(s));
      await page.evaluate(() => { window.wp_consent_type = 'optin'; document.dispatchEvent(new CustomEvent('wp_consent_type_defined')); });
      await sleep(500);
      s = await snapshot(page);
      check('type decided as opt-in, no choice: still waits', nothing(s), JSON.stringify(s));
      await page.evaluate(() => window.wp_set_consent('statistics', 'allow'));
      await sleep(900);
      s = await snapshot(page);
      check('then "allow": captures', !!s.touches && collects.length > 0, JSON.stringify(s));
      await ctx.close();
    }
    state('set', 'vantage_consent_mode', 'off');
    {
      const { ctx, page } = await newVisitor(browser);
      await page.evaluateOnNewDocument(() => { window.wp_consent_type = 'optin'; });
      const collects = track(page);
      await visit(page, PAGE + '?utm_source=vt_consent_off&vt_selftest=1', collects);
      const s = await snapshot(page);
      check('"ignore consent signals": captures without consent', !!s.touches && collects.length > 0, JSON.stringify(s));
      await ctx.close();
    }
  } finally {
    await browser.close();
    if (saved.api === '1') { state('plugin-on', API); } else { state('plugin-off', API); }
    for (const [k, v] of [['vantage_consent_mode', saved.mode], ['vantage_consent_category', saved.cat], ['vantage_without_consent', saved.without]]) {
      if (v === 'null') { state('delete', k); } else { state('set', k, JSON.parse(v)); }
    }
  }
  done();
})();
