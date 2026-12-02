// capture.js client rules:
//   - staff: a logged-in editor/admin gets no capture and an opt-out marker that
//     keeps working after they log out
//   - ?vantage_optout=1 opts a browser out; ?vantage_optout=0 undoes it
//   - URLs and UTMs are stored without personal data, in the browser and the DB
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

    /* Personal data out of stored values (#32): browser copy of the rules, then a real visit */
    {
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/?vt_selftest=1', { waitUntil: 'load' });
      await sleep(800);
      const cases = [
        ['https://ex.com/p?utm_source=news&email=jane%40ex.com&utm_campaign=spring', true, 'https://ex.com/p?utm_source=news&utm_campaign=spring'],
        ['https://ex.com/p?ref=jane%2Bnews%40gmail.com&x=1', true, 'https://ex.com/p?x=1'],
        ['https://ex.com/?utm_source=hs&_hsenc=p2ANqtz&_hsmi=99', true, 'https://ex.com/?utm_source=hs'],
        ['https://ex.com/cb#access_token=secret', true, 'https://ex.com/cb'],
        ['https://ex.com/unsubscribe/jane%40ex.com/confirm', true, 'https://ex.com/unsubscribe/[email]/confirm'],
        ['https://ex.com/p?gclid=Cj0K&utm_medium=cpc', true, 'https://ex.com/p?gclid=Cj0K&utm_medium=cpc'],
        ['https://www.google.com/search?q=jane%40ex.com', false, 'https://www.google.com/search'],
        ['android-app://com.google.android.gm/', false, 'android-app://com.google.android.gm/'],
      ];
      const got = await page.evaluate(cs => cs.map(c => window.Vantage.cleanUrl(c[0], c[1])), cases);
      cases.forEach((c, i) => check('browser cleanUrl ' + c[0], got[i] === c[2], got[i]));
      await ctx.close();
    }
    {
      const { ctx, page } = await newVisitor(browser);
      const url = SITE + '/?utm_source=pii&utm_term=jane%40example.com&email=jane%40example.com&_hsenc=abc&vt_selftest=1#access_token=xyz';
      await page.goto(url, { waitUntil: 'load', referer: 'http://mail.example.org/read?to=jane%40example.com' });
      await sleep(2500);
      const anon = await page.evaluate(() => window.Vantage.getAnonId());
      const local = await page.evaluate(() => JSON.parse(localStorage.getItem('vt_touches'))[0]);
      const stored = JSON.parse(php('touches-for', [anon]))[anon][0] || {};
      for (const [where, t] of [['browser storage', local], ['database', stored]]) {
        const all = JSON.stringify(t);
        check(where + ': no email, token or fragment', !/jane|example\.com\b(?!\/)|_hsenc|access_token|#/.test(all.replace(SITE, '')), all);
        check(where + ': utm_term is [email]', t.utm_term === '[email]', t.utm_term);
        // Chrome's default policy already cuts a cross-site referrer to the origin;
        // the query rule matters for sites that send full referrers.
        check(where + ': referrer has no query', /^http:\/\/mail\.example\.org\/(read)?$/.test(t.referrer || ''), t.referrer);
        check(where + ': campaign params kept', /utm_source=pii/.test(t.landing_url) && /vt_selftest=1/.test(t.landing_url), t.landing_url);
      }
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
