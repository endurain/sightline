// Visitors without consent, in a real browser (consent mode "Always wait", no
// consent given unless a step says so):
//   full  - nothing stored, no id cookie, no vt_anon_id; the landing page's
//           campaign goes in a vt_ctx field and the CRM fields; a CF7
//           submission is credited to it on a cookieless visitor; the visit is
//           counted once, without cookies, when the visitor leaves
//         - internal pages get no vt_ctx and send no count; reloads aren't counted
//         - consent given on the page: counted as "with consent" at once, and
//           the visitor id replaces vt_ctx
//   count - visit counted, no vt_ctx, no CRM values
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
  const saved = { mode: state('get', 'vantage_consent_mode'), without: state('get', 'vantage_without_consent') };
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
    for (const [k, v] of [['vantage_consent_mode', saved.mode], ['vantage_without_consent', saved.without]]) {
      if (v === 'null') { state('delete', k); } else { state('set', k, JSON.parse(v)); }
    }
  }
  done();
})();
