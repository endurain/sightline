// Visitors without consent, in a real browser (consent mode "Always wait", no
// consent given unless a step says so):
//   full  - nothing stored, no id cookie, no vt_anon_id; the landing page's
//           campaign goes in a vt_ctx field and the CRM fields; a CF7
//           submission is credited to it on a cookieless visitor; the visit is
//           counted once, without cookies, when the visitor leaves
//         - internal pages get no vt_ctx and send no count; reloads aren't counted
//         - consent given on the page: counted as "with consent" at once, and
//           the visitor id replaces vt_ctx
//         - iframe forms (Pardot, on the iframe allowlist) load at once with
//           the landing campaign in their URL, also when added later; other
//           iframes untouched; internal pages load them bare; also with the
//           WP Consent API, where capture.js decides after the iframe script
//           has started waiting (turns the API plugin on for that step)
//   count - visit counted, no vt_ctx, no CRM values, iframe forms bare
//   none  - nothing at all
// Requests a page sends while unloading are invisible to Puppeteer, so the
// request body is checked by firing pagehide on the live page (the same
// handler), and real navigations are checked in the database.
// Restores the consent settings afterwards.
// Usage: node tests/browser/cookieless-client.js
const { SITE, sleep, check, done, launch, newVisitor, php } = require('./lib');

const state = (...a) => php('wp-state', a).trim();
const PAGE = SITE + '/vantage-form-test/';
const OTHER = SITE + '/vantage-wpforms-test/?vt_selftest=1';
const db = src => JSON.parse(php('cookieless-for', [src]));
const IFRAME = SITE + '/vantage-iframe-test/';
const API = 'wp-consent-api/wp-consent-api.php';
const frames = page => page.evaluate(() => {
  const p = document.getElementById('sl-pardot');
  return {
    pardot: { src: p.getAttribute('src') || '', pending: p.hasAttribute('data-vt-pending') },
    yt: document.getElementById('sl-yt').getAttribute('src'),
    evil: document.getElementById('sl-evil').getAttribute('src'),
  };
});
const leave = page => page.evaluate(() => window.dispatchEvent(new Event('pagehide')));

function hits(page) {
  const list = [];
  page.on('request', r => {
    if (r.url().includes('/vantage/v1/hit')) { list.push({ body: JSON.parse(r.postData() || '{}'), headers: r.headers() }); }
    if (r.url().includes('/vantage/v1/collect')) { list.collects = (list.collects || 0) + 1; }
  });
  return list;
}
const snapshot = page => page.evaluate(() => {
  const ctx = document.querySelector('input[name="vt_ctx"]');
  return {
    storage: Object.keys(localStorage).filter(k => k.indexOf('vt_') === 0),
    cookie: /(?:^|; )vt_/.test(document.cookie),
    anonInput: !!document.querySelector('input[name="vt_anon_id"]'),
    ctx: ctx ? JSON.parse(ctx.value) : null,
    field: (document.querySelector('[name="vt_first_utm_source"]') || {}).value || '',
  };
});
const clean = s => s.storage.length === 0 && !s.cookie && !s.anonInput;

(async () => {
  const saved = { mode: state('get', 'vantage_consent_mode'), without: state('get', 'vantage_without_consent'), api: state('plugin-active', API) };
  const run = Date.now().toString(36);
  const browser = await launch();
  try {
    state('set', 'vantage_consent_mode', 'require');

    /* ---- full (default) ---- */
    state('delete', 'vantage_without_consent');
    const src = 'vt_clb_full_' + run;
    {
      const { ctx, page } = await newVisitor(browser);
      const sent = hits(page);
      await page.goto(PAGE + '?utm_source=' + src + '&utm_medium=cpc&utm_campaign=vt_cl&gclid=x1&vt_selftest=1', { waitUntil: 'load', referer: 'http://www.google.com/' });
      await sleep(900);
      let s = await snapshot(page);
      check('full: nothing stored, no id cookie, no visitor id field', clean(s), JSON.stringify(s));
      check('full: landing campaign in vt_ctx', s.ctx && s.ctx.utm_source === src && s.ctx.click_ids && s.ctx.click_ids.gclid === 'x1' && !('anon_id' in s.ctx), JSON.stringify(s.ctx));
      check('full: CRM field filled from the landing page', s.field === src, s.field);
      check('full: no visitor data sent while on the page', sent.length === 0 && !sent.collects, sent.length + ' hits');

      await page.type('input[name=your-name]', 'Cookieless');
      await page.type('input[name=your-email]', 'cl.' + run + '@example.com');
      await page.click('input.wpcf7-submit');
      await sleep(4000);
      s = await snapshot(page);
      check('full: still nothing stored after submitting', clean(s), JSON.stringify(s));

      await leave(page);
      await sleep(600);
      check('full: visit counted on leaving, without consent', sent.length === 1 && sent[0].body.consent === false && sent[0].body.utm_source === src && sent[0].body.click === 'gclid', JSON.stringify(sent.map(x => x.body)));
      check('full: the count carries no visitor id', sent.length === 1 && !('anon_id' in sent[0].body) && Object.keys(sent[0].body).sort().join() === 'click,consent,referrer,utm_campaign,utm_medium,utm_source', JSON.stringify(sent[0] && sent[0].body));
      check('full: the count has no page URL', sent.length === 1 && !('landing_url' in sent[0].body), JSON.stringify(sent[0] && sent[0].body));
      await page.goto(OTHER, { waitUntil: 'load', referer: PAGE });
      await sleep(900);
      check('full: counted only once (leaving for real sends nothing more)', sent.length === 1, sent.length + ' hits');
      s = await snapshot(page);
      check('internal page: no vt_ctx, no CRM value', !s.ctx && s.field === '' && clean(s), JSON.stringify(s));
      await leave(page);
      await sleep(600);
      check('internal page: not counted', sent.length === 1, sent.length + ' hits');
      await ctx.close();
      await sleep(500);

      const got = db(src);
      const v = got.visitors;
      check('full: CF7 submission credited to the campaign on a cookieless visitor', v.length === 1 && v[0].cookieless && v[0].email_hash && v[0].touches === 1 && v[0].conversions.join() === 'cf7', JSON.stringify(got));
      check('full: stored as one visit without consent', got.visits.without === 1 && got.visits.with === 0, JSON.stringify(got.visits));
    }

    /* ---- Ninja Forms (renders with JS, submits its own models) ---- */
    {
      const srcN = 'vt_clb_ninja_' + run;
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/vantage-ninja-test/?utm_source=' + srcN + '&vt_selftest=1', { waitUntil: 'load' });
      await page.waitForSelector('.nf-form-content input[type=email]', { timeout: 15000 });
      await sleep(1000);
      const s = await snapshot(page);
      check('ninja: vt_ctx added to the JS-rendered form, nothing stored', !!s.ctx && s.ctx.utm_source === srcN && clean(s), JSON.stringify(s));
      await page.type('.nf-form-content input[type=email]', 'ninja.' + run + '@example.com');
      await page.click('.nf-form-content input[type=submit], .nf-form-content input[type=button]');
      await sleep(4000);
      await ctx.close();
      const v = db(srcN).visitors;
      check('ninja: submission credited on a cookieless visitor', v.length === 1 && v[0].cookieless && v[0].conversions.join() === 'ninjaforms', JSON.stringify(v));
    }

    /* ---- iframe forms (Pardot): the landing campaign in their URL ---- */
    {
      const srcI = 'vt_clb_iframe_' + run;
      const { ctx, page } = await newVisitor(browser);
      await page.goto(IFRAME + '?utm_source=' + srcI + '&utm_medium=cpc&utm_campaign=vt_if&vt_selftest=1', { waitUntil: 'domcontentloaded' });
      await sleep(400); // well under iframe-attribution's 1.5 s fallback
      const f = await frames(page);
      const q = f.pardot.pending ? null : new URL(f.pardot.src).searchParams;
      check('iframe: Pardot form released at once with the landing campaign', !!q && q.get('vt_first_utm_source') === srcI && q.get('vt_last_utm_source') === srcI && q.get('vt_first_utm_campaign') === 'vt_if' && q.get('existing') === '1', JSON.stringify(f.pardot));
      check('iframe: other sites\' iframes untouched', !f.yt.includes('vt_') && !f.evil.includes('vt_'), JSON.stringify(f));
      await page.evaluate(() => { const i = document.createElement('iframe'); i.id = 'vt-late'; i.src = 'https://go.pardot.com/l/1/late'; document.body.appendChild(i); });
      await sleep(300);
      const late = await page.$eval('#vt-late', e => e.getAttribute('src'));
      check('iframe: a form added later gets it too', late.includes('vt_first_utm_source=' + srcI), late);
      const s = await snapshot(page);
      check('iframe: still nothing stored', clean(s), JSON.stringify(s));
      await page.goto(IFRAME + '?vt_selftest=1', { waitUntil: 'domcontentloaded', referer: PAGE });
      await sleep(400);
      const g = await frames(page);
      check('iframe, internal page: released at once, no campaign', !g.pardot.pending && g.pardot.src.includes('go.pardot.com') && !g.pardot.src.includes('vt_'), JSON.stringify(g.pardot));
      await ctx.close();
    }

    /* ---- iframe forms with the WP Consent API (Complianz, CookieYes...):
       capture.js decides after the page is parsed, when the iframe script
       is already waiting for its event ---- */
    {
      const on = state('plugin-on', API);
      check('WP Consent API plugin activated for the iframe check', on === 'ok', on);
      const srcA = 'vt_clb_ifapi_' + run;
      const { ctx, page } = await newVisitor(browser);
      await page.evaluateOnNewDocument(() => { window.wp_consent_type = 'optin'; }); // opt-in banner, no choice yet
      await page.goto(IFRAME + '?utm_source=' + srcA + '&vt_selftest=1', { waitUntil: 'domcontentloaded' });
      await sleep(400);
      const f = await frames(page);
      const s = await snapshot(page);
      check('iframe, WP Consent API banner: Pardot form gets the landing campaign', !f.pardot.pending && f.pardot.src.includes('vt_first_utm_source=' + srcA), JSON.stringify(f.pardot));
      check('iframe, WP Consent API banner: nothing stored', clean(s), JSON.stringify(s));
      await ctx.close();
      if (saved.api !== '1') { state('plugin-off', API); }
    }

    /* ---- reload isn't a new visit ---- */
    {
      const src2 = 'vt_clb_reload_' + run;
      const { ctx, page } = await newVisitor(browser);
      const sent = hits(page);
      await page.goto(PAGE + '?utm_source=' + src2 + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(500);
      await page.reload({ waitUntil: 'load' });
      await sleep(500);
      await page.goto(OTHER, { waitUntil: 'load', referer: PAGE });
      await sleep(900);
      await ctx.close();
      await sleep(300);
      const got = db(src2).visits;
      check('reload, then a real navigation away: counted once', got.without === 1 && got.with === 0, JSON.stringify(got));
    }

    /* ---- consent given on the page ---- */
    {
      const src3 = 'vt_clb_yes_' + run;
      const { ctx, page } = await newVisitor(browser);
      const sent = hits(page);
      await page.goto(PAGE + '?utm_source=' + src3 + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(700);
      await page.evaluate(() => document.dispatchEvent(new CustomEvent('vantage:consent', { detail: { granted: true } })));
      await sleep(900);
      const s = await snapshot(page);
      check('consent on the page: counted at once, as with consent', sent.length === 1 && sent[0].body.consent === true, JSON.stringify(sent.map(x => x.body)));
      check('consent on the page: visitor id replaces vt_ctx', s.anonInput && !s.ctx && s.field === src3, JSON.stringify(s));
      await page.goto(OTHER, { waitUntil: 'load', referer: PAGE });
      await sleep(700);
      check('consent on the page: not counted again on leaving', sent.length === 1, sent.length + ' hits');
      await ctx.close();
    }

    /* ---- count only ---- */
    state('set', 'vantage_without_consent', 'count');
    {
      const src4 = 'vt_clb_count_' + run;
      const { ctx, page } = await newVisitor(browser);
      const sent = hits(page);
      await page.goto(PAGE + '?utm_source=' + src4 + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      const s = await snapshot(page);
      check('count only: no vt_ctx, no CRM value, nothing stored', !s.ctx && s.field === '' && clean(s), JSON.stringify(s));
      await page.goto(OTHER, { waitUntil: 'load', referer: PAGE });
      await sleep(900);
      await ctx.close();
      await sleep(300);
      const got = db(src4).visits;
      check('count only: visit counted (real navigation away)', got.without === 1 && got.with === 0, JSON.stringify(got));
    }
    {
      const { ctx, page } = await newVisitor(browser);
      await page.goto(IFRAME + '?utm_source=vt_clb_ifcount_' + run + '&vt_selftest=1', { waitUntil: 'domcontentloaded' });
      await sleep(400);
      const f = await frames(page);
      check('count only: iframe form released at once, no campaign', !f.pardot.pending && f.pardot.src.includes('go.pardot.com') && !f.pardot.src.includes('vt_'), JSON.stringify(f.pardot));
      await ctx.close();
    }

    /* ---- nothing ---- */
    state('set', 'vantage_without_consent', 'none');
    {
      const src5 = 'vt_clb_none_' + run;
      const { ctx, page } = await newVisitor(browser);
      const sent = hits(page);
      await page.goto(PAGE + '?utm_source=' + src5 + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      const s = await snapshot(page);
      await leave(page);
      await page.goto(OTHER, { waitUntil: 'load', referer: PAGE });
      await sleep(900);
      await ctx.close();
      await sleep(300);
      const got = db(src5);
      check('nothing: no vt_ctx, no CRM value, nothing stored, nothing sent', !s.ctx && s.field === '' && clean(s) && sent.length === 0 && !sent.collects && got.visits.without === 0, JSON.stringify(s) + ' ' + sent.length + ' ' + JSON.stringify(got.visits));
    }
  } finally {
    await browser.close();
    if (saved.api !== '1') { state('plugin-off', API); }
    for (const [k, v] of [['vantage_consent_mode', saved.mode], ['vantage_without_consent', saved.without]]) {
      if (v === 'null') { state('delete', k); } else { state('set', k, JSON.parse(v)); }
    }
  }
  done();
})();
