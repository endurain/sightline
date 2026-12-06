// Conversions from each form plugin. For each form: a fresh visitor arrives via a
// UTM link, goes to the form page and submits. Then the DB is checked:
//   valid submission    -> exactly one conversion of the right form_type, an email
//                          hash, on the visitor who carried the campaign
//   rejected submission -> no conversion (browser validation turned off, bad email)
// Usage: node tests/browser/forms-conversions.js [cf7 wpforms formidable fluent ninja]
const { SITE, sleep, check, done, launch, newVisitor, php } = require('./lib');

const FORMS = {
  cf7: { type: 'cf7', page: '/vantage-form-test/', email: 'input[name=your-email]', fill: { 'input[name=your-name]': 'Test' }, submit: 'input.wpcf7-submit' },
  wpforms: { type: 'wpforms', page: '/vantage-wpforms-test/', email: 'form.wpforms-form input[type=email]', fill: { 'form.wpforms-form .wpforms-field-name input[type=text]': 'Test' }, submit: 'form.wpforms-form button[type=submit]' },
  formidable: { type: 'formidable', page: '/vantage-formidable-test/', email: '#form_vantagetest input[type=email]', submit: '#form_vantagetest button[type=submit], #form_vantagetest input[type=submit]' },
  fluent: { type: 'fluentforms', page: '/vantage-fluent-test/', email: 'form.frm-fluent-form input[name=email]', submit: 'form.frm-fluent-form button[type=submit]' },
  ninja: { type: 'ninjaforms', page: '/vantage-ninja-test/', email: '.nf-form-content input[type=email]', submit: '.nf-form-content input[type=submit], .nf-form-content input[type=button]' },
};

(async () => {
  const which = process.argv.slice(2).length ? process.argv.slice(2) : Object.keys(FORMS);
  const browser = await launch();
  const runs = [];
  try {
    for (const name of which) {
      for (const invalid of [false, true]) {
        const f = FORMS[name];
        const { ctx, page } = await newVisitor(browser);
        // POSTs and failed requests, shown when a check fails.
        const net = [];
        page.on('response', r => { if (r.request().method() === 'POST' || r.status() >= 400) { r.text().then(t => net.push(r.request().method() + ' ' + r.status() + ' ' + r.url().replace(SITE, '') + ' ' + t.replace(/\s+/g, ' ').slice(0, 160) + (r.request().method() === 'POST' ? ' sent: ' + String(r.request().postData() || '(no body visible)').replace(/\s+/g, ' ').slice(0, 400) : '')), () => net.push(r.status() + ' ' + r.url())); } });
        page.on('requestfailed', r => net.push('FAILED ' + r.url().replace(SITE, '') + ' ' + (r.failure() || {}).errorText));
        page.on('pageerror', e => net.push('JS ' + String(e).slice(0, 160)));
        const campaign = name + (invalid ? 'bad' : 'ok') + Date.now();
        await page.goto(SITE + '/?utm_source=vtformtest&utm_medium=email&utm_campaign=' + campaign + '&vt_selftest=1', { waitUntil: 'load' });
        await sleep(800);
        await page.goto(SITE + f.page + '?vt_selftest=1', { waitUntil: 'load' });
        await page.waitForSelector(f.email, { timeout: 15000 });
        await sleep(1000);
        const anon = await page.evaluate(() => window.Vantage && window.Vantage.getAnonId());
        for (const [sel, val] of Object.entries(f.fill || {})) { if (await page.$(sel)) { await page.type(sel, val); } }
        const el = await page.$(f.email);
        if (invalid) {
          await page.evaluate(() => document.querySelectorAll('form').forEach(fm => { fm.noValidate = true; fm.querySelectorAll('[required]').forEach(i => i.removeAttribute('required')); }));
          await el.evaluate(e => { e.type = 'text'; });
          await el.type('not-an-email');
        } else {
          await el.type(name + '.' + Date.now() + '@example.com');
        }
        await page.click(f.submit);
        await sleep(invalid ? 5000 : 4000);
        // What the page says after submitting (a thank-you, a validation or
        // spam message), shown when a check fails.
        const after = await page.evaluate(() => (document.querySelector('.entry-content, main') || document.body).innerText.replace(/\s+/g, ' ').trim().slice(0, 240)).catch(() => '');
        runs.push({ name, invalid, anon, campaign, type: f.type, after, net: net.filter(n => !/\/wp-json\/vantage\//.test(n)) });
        await ctx.close();
      }
    }
  } finally {
    await browser.close();
  }

  const db = JSON.parse(php('conversions-for', runs.map(r => r.anon)));
  for (const r of runs) {
    const got = db[r.anon];
    if (r.invalid) {
      check(r.name + ' rejected submission records nothing', got && got.conversions.length === 0, JSON.stringify(got && got.conversions));
    } else {
      const ok = got && got.conversions.length === 1 && got.conversions[0] === r.type && got.email_hash && got.campaigns.includes(r.campaign);
      check(r.name + ' one conversion, email hash, right visitor', !!ok, JSON.stringify(got) + (ok ? '' : ' page after submit: ' + r.after + ' | requests: ' + JSON.stringify(r.net)));
    }
  }
  done();
})();
