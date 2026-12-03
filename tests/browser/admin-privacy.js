// Settings > Privacy, as an administrator: the section renders, saving stores
// consent / retention / keep-data, a bad retention value is refused, the pepper
// prompt shows the exact current value, and links go to WordPress's privacy
// tools. Settings are restored afterwards.
// Usage: node tests/browser/admin-privacy.js
const { SITE, check, done, launch, newVisitor, php } = require('./lib');

const state = (...a) => php('wp-state', a).trim();
const KEYS = ['vantage_consent_mode', 'vantage_consent_category', 'vantage_without_consent', 'vantage_retention_days', 'vantage_keep_data'];

(async () => {
  const saved = Object.fromEntries(KEYS.map(k => [k, state('get', k)]));
  const browser = await launch();
  try {
    const { ctx, page } = await newVisitor(browser);
    const auth = JSON.parse(php('auth-cookie'));
    const host = new URL(SITE).hostname;
    for (const c of auth.admin) { await page.setCookie(Object.assign({ domain: host, path: '/' }, c)); }
    await page.setCookie({ name: auth.name, value: auth.value, domain: host, path: '/' });

    const url = SITE + '/wp-admin/admin.php?page=vantage-settings';
    await page.goto(url, { waitUntil: 'load' });
    const body = await page.content();
    check('privacy section renders', !!(await page.$('#vantage-privacy')));
    check('no PHP warnings or notices on the page', !/(Warning|Notice|Fatal error|Deprecated)<\/b>:/.test(body));
    check('defaults: auto, statistics, full without consent, keep everything, delete on uninstall',
      await page.evaluate(() => document.querySelector('input[name=consent_mode]:checked').value === 'auto'
        && document.querySelector('#consent_category').value === 'statistics'
        && document.querySelector('input[name=without_consent]:checked').value === 'full'
        && document.querySelector('#retention_days').value === '0'
        && !document.querySelector('input[name=keep_data]').checked));

    const line = await page.$eval('#vantage-privacy ~ div details input', e => e.value).catch(() => '');
    const pepper = JSON.parse(php('wp-state', ['get', 'vantage_pepper']));
    check('pepper prompt shows the exact current value as a wp-config line', line === "define( 'VANTAGE_PEPPER', '" + pepper + "' );", line.slice(0, 30));
    const links = await page.$$eval('#vantage-privacy ~ p a', as => as.map(a => a.getAttribute('href')));
    check('links to Erase / Export Personal Data', links.some(h => h.endsWith('erase-personal-data.php')) && links.some(h => h.endsWith('export-personal-data.php')), links.join(' '));

    await page.click('input[name=consent_mode][value=require]');
    await page.select('#consent_category', 'marketing');
    await page.click('input[name=without_consent][value=count]');
    await page.select('#retention_days', '395');
    await page.click('input[name=keep_data]');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form input[value=vantage_save_privacy] ~ p.submit input, form input[value=vantage_save_privacy] ~ p.submit button')]);
    check('saved notice shown', (await page.content()).includes('Privacy settings saved.'));
    check('saved: consent require / marketing', state('get', 'vantage_consent_mode') === '"require"' && state('get', 'vantage_consent_category') === '"marketing"');
    check('saved: 13 months retention and daily job', ['395', '"395"'].includes(state('get', 'vantage_retention_days')));
    check('saved: without consent "count only"', state('get', 'vantage_without_consent') === '"count"');
    check('saved: keep data on uninstall', ['"1"', '1'].includes(state('get', 'vantage_keep_data')));
    check('form shows the saved values', await page.evaluate(() => document.querySelector('input[name=consent_mode]:checked').value === 'require' && document.querySelector('#retention_days').value === '395'));

    // A crafted POST with a value the form doesn't offer.
    await page.evaluate(() => {
      const s = document.querySelector('#retention_days');
      const o = document.createElement('option'); o.value = '1'; s.appendChild(o); s.value = '1';
      document.querySelector('input[name=consent_mode][value=require]').value = 'everything';
      document.querySelector('input[name=without_consent][value=count]').value = 'track_everyone';
    });
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form input[value=vantage_save_privacy] ~ p.submit input, form input[value=vantage_save_privacy] ~ p.submit button')]);
    check('crafted values refused (retention kept, modes fall back to auto / full)', ['395', '"395"'].includes(state('get', 'vantage_retention_days')) && state('get', 'vantage_consent_mode') === '"auto"' && state('get', 'vantage_without_consent') === '"full"');
    await ctx.close();

    // Without a nonce / as a visitor: refused.
    const r = await fetch(SITE + '/wp-admin/admin-post.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'action=vantage_save_privacy&retention_days=90', redirect: 'manual' });
    check('logged-out POST changes nothing', ['395', '"395"'].includes(state('get', 'vantage_retention_days')), String(r.status));
  } finally {
    await browser.close();
    for (const k of KEYS) {
      if (saved[k] === 'null') { state('delete', k); } else { state('set', k, JSON.parse(saved[k])); }
    }
    php('wp-state', ['get', 'vantage_retention_days']);
  }
  done();
})();
