// Vantage > Dashboard, as an administrator, on the seed data (needs visit
// counts and cookieless conversions: Settings > Seed demo data):
//   - the "All visits" tile shows the counted visits and the consent rate,
//     matching the visits card on the Traffic tab
//   - "By channel" opens the Traffic tab on that card
//   - the Conversions tile says how many came without consent; the journey
//     tiles say they cover conversions with consent only
//   - all tiles sit in one row on a wide screen; no console errors
//   - Top converting pages: ranked rows, within the Conversions total (#68)
// Usage: node tests/browser/admin-dashboard.js
const { SITE, sleep, check, done, launch, newVisitor, php } = require('./lib');

const num = s => parseInt(String(s).replace(/[^0-9]/g, ''), 10);

(async () => {
  const browser = await launch();
  try {
    const { page } = await newVisitor(browser);
    const errors = [];
    page.on('console', m => { if (m.type() === 'error') { errors.push(m.text()); } });
    page.on('pageerror', e => errors.push(String(e)));
    await page.setViewport({ width: 1440, height: 900 });
    const auth = JSON.parse(php('auth-cookie'));
    const host = new URL(SITE).hostname;
    for (const c of auth.admin) { await page.setCookie(Object.assign({ domain: host, path: '/' }, c)); }
    await page.setCookie({ name: auth.name, value: auth.value, domain: host, path: '/' });

    await page.goto(SITE + '/wp-admin/admin.php?page=vantage#tab=paths', { waitUntil: 'load' });
    await page.waitForSelector('.vt-tile', { timeout: 20000 }).catch(async e => {
      // Say why, not just "timeout": where the page ended up and what it says.
      const text = await page.evaluate(() => document.body ? document.body.innerText.slice(0, 600) : '').catch(() => '');
      console.log('No dashboard tiles. URL: ' + page.url() + '\nTitle: ' + (await page.title()) + '\nErrors: ' + JSON.stringify(errors) + '\nPage text: ' + text);
      throw e;
    });
    await sleep(500);

    const tile = await page.$eval('#vt-tile-visits', el => ({
      value: el.querySelector('.vt-tile-value').textContent,
      sub: el.querySelector('.vt-tile-sub').textContent,
      label: el.querySelector('.vt-tile-label').textContent,
    })).catch(() => null);
    check('All visits tile on the default tab', !!tile && tile.label === 'All visits' && num(tile.value) > 0, JSON.stringify(tile));
    check('tile shows the consent rate and a link by channel', !!tile && /\d+(\.\d+)?% with consent/.test(tile.sub) && !!(await page.$('#vt-tile-visits button.vt-tile-link')), tile && tile.sub);

    const conv = await page.$$eval('.vt-tile', els => {
      const t = els.find(e => e.querySelector('.vt-tile-label').textContent === 'Conversions');
      return t ? t.querySelector('.vt-tile-sub').textContent : '';
    });
    check('Conversions tile counts conversions without consent', /\d+ without consent/.test(conv), conv);
    const journey = await page.$$eval('.vt-tile', els => els.filter(e => /Touches per conversion|Days to convert/.test(e.textContent)).map(e => e.querySelector('.vt-tile-sub').textContent));
    check('journey tiles say they cover conversions with consent', journey.length === 2 && journey.every(t => /conversions with consent/.test(t)), journey.join(' | '));

    const tops = await page.$$eval('.vt-tile', els => els.map(e => Math.round(e.getBoundingClientRect().top)));
    check('all tiles in one row at 1440px', tops.length === 7 && new Set(tops).size === 1, tops.join(','));

    // Top converting pages (#68), on the paths tab.
    const pagesCard = await page.evaluate(() => {
      const card = document.getElementById('vt-pages-card');
      if (!card) { return null; }
      const rows = [...card.querySelectorAll('tbody tr')].map(tr => ({
        rank: parseInt(tr.querySelector('.vt-rank').textContent, 10),
        page: tr.querySelector('.vt-page').textContent,
        conv: parseInt(tr.querySelector('.vt-bar-val').textContent.replace(/,/g, ''), 10),
      }));
      return { visible: card.offsetParent !== null, rows, overflow: card.scrollWidth > card.clientWidth + 1, sub: card.querySelector('.vt-card-sub').textContent };
    });
    const convTotal = await page.$$eval('.vt-tile', els => {
      const t = els.find(e => e.querySelector('.vt-tile-label').textContent === 'Conversions');
      return t ? parseInt(t.querySelector('.vt-tile-value').textContent.replace(/[^0-9]/g, ''), 10) : NaN;
    });
    const pr = (pagesCard && pagesCard.rows) || [];
    check('Top converting pages: ranked rows on the paths tab', !!pagesCard && pagesCard.visible && pr.length > 0 && pr.length <= 10 &&
      pr.every((r, i) => r.rank === i + 1 && r.page.length > 0 && (i === 0 || pr[i - 1].conv >= r.conv)),
      pr.slice(0, 3).map(r => r.rank + '. ' + r.page + ' ' + r.conv).join(' | '));
    check('Top converting pages: no more than the Conversions tile, no overflow', pr.reduce((n, r) => n + r.conv, 0) <= convTotal && !pagesCard.overflow &&
      pagesCard.sub.indexOf('Share of ' + convTotal.toLocaleString('en-US') + ' conversions') !== -1, pagesCard && pagesCard.sub.slice(0, 90));

    const before = await page.$eval('#vt-panel-traffic', el => el.hidden);
    const link = await page.$('#vt-tile-visits button.vt-tile-link');
    if (link) { await link.click(); }
    await sleep(900);
    const after = await page.evaluate(() => {
      const card = document.getElementById('vt-visits-card');
      const r = card.getBoundingClientRect();
      return {
        selected: document.getElementById('vt-tab-traffic').getAttribute('aria-selected'),
        panelHidden: document.getElementById('vt-panel-traffic').hidden,
        cardHidden: card.hidden,
        inView: r.top < window.innerHeight && r.bottom > 0,
        hash: location.hash,
        sub: card.querySelector('.vt-card-sub').textContent,
      };
    });
    check('By channel opens the Traffic tab on the visits card', before && after.selected === 'true' && !after.panelHidden && !after.cardHidden && after.inView && /tab=traffic/.test(after.hash), JSON.stringify(after));
    check('tile and card show the same total', !!tile && after.sub.indexOf(tile.value + ' visits') === 0, tile && tile.value + ' | ' + after.sub.slice(0, 40));
    check('no console errors', errors.length === 0, errors.join(' | '));
  } finally {
    await browser.close();
  }
  done();
})();
