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
    const listed = await page.evaluate(n => [...document.querySelectorAll('#vantage-keys tbody tr')].some(tr => tr.textContent.includes(n)), name);
    check('key listed by name', listed);

    const r = await fetch(SITE + '/wp-json/vantage/v1/mcp', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + key }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
    check('the shown key works', r.status === 200, String(r.status));

    await page.reload({ waitUntil: 'load' });
    check('key not shown again on reload', !(await page.$('#vantage-ai ~ .notice input[readonly].code')));
    const used = await page.evaluate(n => { const tr = [...document.querySelectorAll('#vantage-keys tbody tr')].find(t => t.textContent.includes(n)); return tr ? tr.children[3].textContent : ''; }, name);
    check('last used updated', /ago/.test(used), used);

    /* Per-conversion paths: off for a new key, toggled per key (#81) */
    const rowsCell = n => page.evaluate(n => { const tr = [...document.querySelectorAll('#vantage-keys tbody tr')].find(t => t.textContent.includes(n)); return tr ? tr.querySelector('.vt-key-rows').textContent.replace(/\s+/g, ' ').trim() : ''; }, n);
    check('per-conversion paths: off for a new key', /^Off Allow$/.test(await rowsCell(name)), await rowsCell(name));
    const ask = body => fetch(SITE + '/wp-json/vantage/v1/mcp', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: 'Bearer ' + key }, body: JSON.stringify(body) }).then(x => x.json());
    const callConv = () => ask({ jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: 'list_conversions', arguments: { per_page: 1 } } });
    check('per-conversion paths off: the key is refused list_conversions', (await callConv()).result.isError === true);
    const toggle = async () => {
      const tr = await page.evaluateHandle(n => [...document.querySelectorAll('#vantage-keys tbody tr')].find(t => t.textContent.includes(n)), name);
      const b = await tr.$('.vt-key-rows button');
      await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), b.click()]);
    };
    await toggle();
    check('Allow: shows allowed', /^Allowed Turn off$/.test(await rowsCell(name)), await rowsCell(name));
    const conv = await callConv();
    check('Allow: the key gets list_conversions', !conv.result.isError && conv.result.structuredContent.rows.length === 1, JSON.stringify(conv).slice(0, 160));
    await toggle();
    check('Turn off: off again and refused', /^Off Allow$/.test(await rowsCell(name)) && (await callConv()).result.isError === true);

    let confirmed = false;
    page.on('dialog', d => { confirmed = true; d.accept(); });
    await page.goto(SITE + '/wp-admin/admin.php?page=vantage-settings', { waitUntil: 'load' });
    const row = await page.evaluateHandle(n => [...document.querySelectorAll('#vantage-keys tbody tr')].find(t => t.textContent.includes(n)), name);
    // requestSubmit runs the form's confirm() like a click does, without
    // depending on where the button sits in a narrow window.
    await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), row.$eval('form input[value=vantage_revoke_key]', i => i.form.requestSubmit())]);
    check('revoke asks for confirmation', confirmed);
    const gone = await page.evaluate(n => ![...document.querySelectorAll('#vantage-keys tbody tr')].some(t => t.textContent.includes(n)), name);
    check('revoke removes it from the list', gone);
    const r2 = await fetch(SITE + '/wp-json/vantage/v1/mcp', { method: 'POST', headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + key }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
    check('revoked key stops working', r2.status === 401, String(r2.status));
    await ctx.close();
  } finally {
    await browser.close();
  }
  done();
})();
