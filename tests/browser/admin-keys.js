// Settings > AI assistant access, as an administrator: create a key, see it once,
// use it, revoke it.
// Usage: node tests/browser/admin-keys.js
const { SITE, sleep, check, done, launch, newVisitor, php } = require('./lib');

(async () => {
  const browser = await launch();
  try {
    const { ctx, page } = await newVisitor(browser);
    const auth = JSON.parse(php('auth-cookie'));
    const host = new URL(SITE).hostname;
    // wp-admin needs the auth cookie (scheme-specific) as well as logged_in.
    for (const c of auth.admin) { await page.setCookie(Object.assign({ domain: host, path: '/' }, c)); }
    await page.setCookie({ name: auth.name, value: auth.value, domain: host, path: '/' });

    await page.goto(SITE + '/wp-admin/admin.php?page=vantage-settings', { waitUntil: 'load' });
    check('settings page shows the AI section', !!(await page.$('#vantage-ai')));
    const endpoint = await page.$eval('#vantage-ai ~ p code', e => e.textContent);
    check('endpoint URL shown', /\/wp-json\/vantage\/v1\/mcp$/.test(endpoint), endpoint);

    const name = 'UI test ' + Date.now();
    await page.type('#vantage_key_name', name);
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.click('form input[value=vantage_create_key] ~ button')]);
    const key = await page.$eval('#vantage-ai ~ .notice input[readonly].code', e => e.value).catch(() => '');
    check('new key shown once after creating', /^vtk_[0-9a-f]{40}$/.test(key), key.slice(0, 10));
    check('key is not in the page URL', !page.url().includes(key));
    const listed = await page.evaluate(n => [...document.querySelectorAll('#vantage-ai ~ table tbody tr')].some(tr => tr.textContent.includes(n)), name);
    check('key listed by name', listed);

    const r = await fetch(SITE + '/wp-json/vantage/v1/mcp', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + key }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
    check('the shown key works', r.status === 200, String(r.status));

    await page.reload({ waitUntil: 'load' });
    check('key not shown again on reload', !(await page.$('#vantage-ai ~ .notice input[readonly].code')));
    const used = await page.evaluate(n => { const tr = [...document.querySelectorAll('#vantage-ai ~ table tbody tr')].find(t => t.textContent.includes(n)); return tr ? tr.children[3].textContent : ''; }, name);
    check('last used updated', /ago/.test(used), used);

    page.on('dialog', d => d.accept());
    const row = await page.evaluateHandle(n => [...document.querySelectorAll('#vantage-ai ~ table tbody tr')].find(t => t.textContent.includes(n)), name);
    const btn = await row.$('button');
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), btn.click()]);
    const gone = await page.evaluate(n => ![...document.querySelectorAll('#vantage-ai ~ table tbody tr')].some(t => t.textContent.includes(n)), name);
    check('revoke removes it from the list', gone);
    const r2 = await fetch(SITE + '/wp-json/vantage/v1/mcp', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + key }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
    check('revoked key stops working', r2.status === 401, String(r2.status));
    await ctx.close();
  } finally {
    await browser.close();
  }
  done();
})();
