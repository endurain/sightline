// capture.js client rules:
//   - staff: a logged-in editor/admin gets no capture and an opt-out marker that
//     keeps working after they log out
//   - ?vantage_optout=1 opts a browser out; ?vantage_optout=0 undoes it
//   - a large unsent backlog is delivered in full, in batches (the server keeps
//     20 touches per request; before 0.8.3 the rest were marked sent and lost)
// Usage: node tests/browser/capture-client.js
const { SITE, sleep, check, done, launch, newVisitor, php } = require('./lib');

const captureRan = page => page.evaluate(() => !!(window.Vantage && window.Vantage.getAnonId) && !!document.querySelector('input[name="vt_anon_id"]'));

(async () => {
  const browser = await launch();
  const anons = [];
  try {
    /* Staff marker */
    {
      const { ctx, page } = await newVisitor(browser);
      const auth = JSON.parse(php('auth-cookie'));
      const host = new URL(SITE).hostname;
      await page.setCookie({ name: auth.name, value: auth.value, domain: host, path: '/' });
      await page.goto(SITE + '/vantage-form-test/?vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      check('staff (logged in): capture does not run', !(await captureRan(page)));
      check('staff: opt-out marker set', (await page.evaluate(() => localStorage.getItem('vt_optout'))) === '1');
      await page.deleteCookie({ name: auth.name, domain: host, path: '/' });
      await page.goto(SITE + '/vantage-form-test/?utm_source=stafftest&vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      check('staff after logging out: still skipped', !(await captureRan(page)));
      await page.goto(SITE + '/vantage-form-test/?vantage_optout=0&utm_source=staffback&vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      check('?vantage_optout=0 turns capture back on', await captureRan(page));
      await ctx.close();
    }

    /* URL opt-out */
    {
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/vantage-form-test/?vantage_optout=1&vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      check('?vantage_optout=1: capture does not run', !(await captureRan(page)));
      await page.goto(SITE + '/?utm_source=optouttest&vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      check('... and stays off on later pages', !(await captureRan(page)) && (await page.evaluate(() => localStorage.getItem('vt_touches'))) === null);
      await ctx.close();
    }

    /* Batching: 45 unsent touches must all reach the server */
    {
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/?vt_selftest=1', { waitUntil: 'load' });
      await sleep(1500);
      const anon = await page.evaluate(() => window.Vantage.getAnonId());
      anons.push(anon);
      await page.evaluate(site => {
        const now = Date.now();
        const list = [];
        for (let i = 0; i < 45; i++) {
          list.push({ utm_source: 'batchtest', utm_medium: 'email', utm_campaign: 'batch' + i, utm_term: null, utm_content: null, click_ids: null,
            referrer: null, landing_url: site + '/?utm_campaign=batch' + i + '&vt_selftest=1', time: new Date(now - (45 - i) * 3600e3).toISOString() });
        }
        localStorage.setItem('vt_touches', JSON.stringify(list));
        localStorage.setItem('vt_sent', '0');
      }, SITE);
      await page.goto(SITE + '/vantage-form-test/?vt_selftest=1', { waitUntil: 'load' });
      await sleep(5000);
      const state = await page.evaluate(() => ({ list: JSON.parse(localStorage.getItem('vt_touches')).length, sent: Number(localStorage.getItem('vt_sent')) }));
      check('client: every touch marked sent', state.sent === state.list, JSON.stringify(state));
      const db = JSON.parse(php('conversions-for', [anon]))[anon];
      const got = db ? db.campaigns.filter(c => /^batch\d+$/.test(c)).length : 0;
      check('server: all 45 backlog touches stored', got === 45, got + ' of 45');
      await ctx.close();
    }
  } finally {
    await browser.close();
  }
  done();
})();
