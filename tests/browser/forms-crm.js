// CRM pass-through fields: after arriving via a UTM link, are the vt_* fields filled
// in each form plugin, and is the value in the plugin's own submit request?
// Also: values from crafted links are cleaned (no markup / control chars, capped).
// Usage: node tests/browser/forms-crm.js
const { SITE, sleep, check, done, launch, newVisitor } = require('./lib');

// dom: selector -> expected value ('SRC' = utm_source, 'CAMP' = utm_campaign, else literal).
const CASES = [
  { name: 'cf7', page: '/vantage-form-test/', dom: { 'input[name=vt_first_utm_source]': 'SRC' }, email: 'input[name=your-email]', fill: { 'input[name=your-name]': 'T' }, submit: 'input.wpcf7-submit', postUrl: '/contact-form-7/' },
  { name: 'fluent', page: '/vantage-fluent-test/', dom: { 'form.frm-fluent-form input[name=vt_first_utm_source]': 'SRC' }, email: 'form.frm-fluent-form input[name=email]', submit: 'form.frm-fluent-form button[type=submit]', postUrl: 'admin-ajax.php' },
  { name: 'formidable', page: '/vantage-formidable-test/', dom: { '#field_vt_first_utm_source': 'SRC' }, email: '#form_vantagetest input[type=email]', submit: '#form_vantagetest button[type=submit], #form_vantagetest input[type=submit]', postUrl: 'admin-ajax.php' },
  { name: 'wpforms', page: '/vantage-wpforms-test/', dom: { '.vt_first_utm_source input': 'SRC' }, email: 'form.wpforms-form input[type=email]', fill: { 'form.wpforms-form .wpforms-field-name input[type=text]': 'T' }, submit: 'form.wpforms-form button[type=submit]', postUrl: 'admin-ajax.php' },
  // Ninja submits its JS models, not the DOM: only the outgoing request proves it.
  { name: 'ninja', page: '/vantage-ninja-test/', dom: {}, ready: '.nf-form-content input[type=email]', email: '.nf-form-content input[type=email]', submit: '.nf-form-content input[type=submit], .nf-form-content input[type=button]', postUrl: 'admin-ajax.php' },
  // Elementor-like and Gravity-like markup (paid plugins). A pre-filled field must be
  // kept; a marked wrapper holding two inputs is ambiguous and must be skipped.
  { name: 'markup', page: '/vantage-markup-test/', dom: {
      '#form-field-vt_first_utm_source': 'SRC', '#form-field-vt_last_utm_campaign': 'CAMP',
      '#input_1_5': 'SRC', '#input_1_6': 'keep-me', 'input[name=input_7]': '', 'input[name=input_8]': '' } },
];

(async () => {
  const browser = await launch();
  try {
    for (const c of CASES) {
      const { ctx, page } = await newVisitor(browser);
      const SRC = 'src' + c.name + Date.now();
      const CAMP = 'camp' + c.name;
      await page.goto(SITE + '/?utm_source=' + SRC + '&utm_medium=email&utm_campaign=' + CAMP + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(600);
      await page.goto(SITE + c.page + '?vt_selftest=1', { waitUntil: 'load' });
      if (c.ready) { await page.waitForSelector(c.ready, { timeout: 15000 }); }
      await sleep(1200);
      for (const [sel, want] of Object.entries(c.dom)) {
        const exp = want === 'SRC' ? SRC : want === 'CAMP' ? CAMP : want;
        const got = await page.$eval(sel, e => e.value).catch(() => '(missing)');
        check(c.name + ' field ' + sel, got === exp, 'got ' + JSON.stringify(got) + ', want ' + JSON.stringify(exp));
      }
      if (c.submit) {
        const bodies = [];
        page.on('request', r => { if (r.method() === 'POST' && r.url().includes(c.postUrl)) { bodies.push(r.postData() || ''); } });
        for (const [sel, val] of Object.entries(c.fill || {})) { if (await page.$(sel)) { await page.type(sel, val); } }
        await page.type(c.email, c.name + '@example.com');
        await page.click(c.submit);
        await sleep(4000);
        check(c.name + ' value sent on submit', bodies.some(b => b.includes(SRC)), bodies.length + ' POST(s)');
      }
      await ctx.close();
    }

    {
      const { ctx, page } = await newVisitor(browser);
      const evil = encodeURIComponent('<img src=x onerror=alert(1)>Spring\n\tSale<b>') + '&utm_campaign=' + 'x'.repeat(400);
      await page.goto(SITE + '/vantage-markup-test/?utm_source=' + evil + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(1200);
      const src = await page.$eval('#form-field-vt_first_utm_source', e => e.value);
      const camp = await page.$eval('#form-field-vt_last_utm_campaign', e => e.value);
      check('sanitize: tags and control chars stripped', src === 'Spring Sale', JSON.stringify(src));
      // capture.js keeps UTMs at the server's 191 chars; the CRM-field cap (255) is a backstop.
      check('sanitize: long values cut (191, as stored)', camp.length === 191, String(camp.length));
      await ctx.close();
    }
  } finally {
    await browser.close();
  }
  done();
})();
