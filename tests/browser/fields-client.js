// Form field names in a real browser: Vantage fills the names a customer's
// forms already use, and never overwrites.
//   - Settings > Form fields saves the customer's names, refuses bad ones with
//     a reason, and can switch the standard names off
//   - a two-visit journey (LinkedIn then Google): utm_source gets the last
//     touch, the customer's Original_Source the first, gclid the latest click
//     id; Elementor-style and class-wrapper fields; a pre-filled field kept;
//     look-alike names (original_utm_source, x_utm_source) left alone; vt_*
//     names still work
//   - Pardot iframe: utm_* and the customer's names in the URL, a parameter
//     already in the URL kept
//   - standard names off: utm_source left empty, customer names still filled
//   - without consent: the landing page's campaign in utm_source
// Restores the settings afterwards.
// Usage: node tests/browser/fields-client.js
const { SITE, sleep, check, done, launch, newVisitor, php } = require('./lib');

const state = (...a) => php('wp-state', a).trim();
const SETTINGS = SITE + '/wp-admin/admin.php?page=vantage-settings';
const FORM = `<form id="vt-names" onsubmit="return false">
  <input type="hidden" name="utm_source">
  <input type="hidden" name="utm_medium" value="keep-me">
  <input type="hidden" name="form_fields[utm_campaign]" id="form-field-utm_campaign">
  <input type="hidden" name="Original_Source">
  <input type="hidden" name="item_meta[9]" id="field_original_utm_source">
  <input type="hidden" name="x_utm_source">
  <div class="lead_campaign"><input type="hidden" name="input_3"></div>
  <input type="hidden" name="gclid">
  <input type="hidden" name="vt_first_utm_source">
</form>`;

async function addForm(page) {
  await page.evaluate(html => { const d = document.createElement('div'); d.innerHTML = html; document.body.appendChild(d); }, FORM);
  await sleep(400);
  return page.evaluate(() => {
    const f = document.getElementById('vt-names');
    const v = s => (f.querySelector(s) || {}).value;
    return {
      utm_source: v('[name="utm_source"]'), utm_medium: v('[name="utm_medium"]'), elementor_campaign: v('#form-field-utm_campaign'),
      Original_Source: v('[name="Original_Source"]'), original_utm_source: v('#field_original_utm_source'), x_utm_source: v('[name="x_utm_source"]'),
      lead_campaign: v('[name="input_3"]'), gclid: v('[name="gclid"]'), vt_first: v('[name="vt_first_utm_source"]'),
    };
  });
}
const params = page => page.$eval('#sl-pardot', e => Object.fromEntries(new URL(e.getAttribute('src') || e.getAttribute('data-vt-src')).searchParams));

(async () => {
  const keys = ['vantage_field_map', 'vantage_fields_standard', 'vantage_consent_mode'];
  const saved = Object.fromEntries(keys.map(k => [k, state('get', k)]));
  const browser = await launch();
  const run = Date.now().toString(36);
  try {
    /* ---- settings ---- */
    const admin = await newVisitor(browser);
    const auth = JSON.parse(php('auth-cookie'));
    const host = new URL(SITE).hostname;
    for (const c of auth.admin) { await admin.page.setCookie(Object.assign({ domain: host, path: '/' }, c)); }
    await admin.page.setCookie({ name: auth.name, value: auth.value, domain: host, path: '/' });
    const save = async (fill, standard) => {
      await admin.page.goto(SETTINGS, { waitUntil: 'load' });
      for (const [k, v] of Object.entries(fill)) {
        await admin.page.$eval('input[name="field_map[' + k + ']"]', (e, val) => { e.value = val; }, v);
      }
      const box = await admin.page.$('input[name=fields_standard]');
      if ((await box.evaluate(e => e.checked)) !== standard) { await box.click(); }
      await Promise.all([admin.page.waitForNavigation({ waitUntil: 'load' }), admin.page.click('#vantage-fields ~ form input[type=submit], #vantage-fields ~ form button[type=submit]')]);
      return admin.page.content();
    };
    const html = await save({ first_utm_source: 'Original_Source, Lead Source', last_utm_campaign: 'lead_campaign, vt_hack', first_utm_medium: 'existing' }, true);
    check('settings: section and table render', html.includes('id="vantage-fields"') && html.includes('vantage-fields-table'));
    check('settings: saved notice', html.includes('Form field settings saved.'));
    check('settings: bad names refused with a reason', /Lead Source \(letters/.test(html) && /vt_hack \(vt_ names/.test(html), '');
    const map = JSON.parse(state('get', 'vantage_field_map'));
    check('settings: valid names stored, refused ones not', JSON.stringify(map) === JSON.stringify({ first_utm_source: ['Original_Source'], first_utm_medium: ['existing'], last_utm_campaign: ['lead_campaign'] }), JSON.stringify(map));
    check('settings: form shows the saved names', (await admin.page.$eval('input[name="field_map[first_utm_source]"]', e => e.value)) === 'Original_Source');
    check('no PHP warnings on the settings page', !/(Warning|Notice|Fatal error|Deprecated)<\/b>:/.test(html));

    /* ---- a two-visit journey ---- */
    {
      const a = 'li_' + run, b = 'gg_' + run;
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/?utm_source=' + a + '&utm_medium=social&utm_campaign=first_c&gclid=G1' + run + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(700);
      await page.goto(SITE + '/vantage-form-test/?utm_source=' + b + '&utm_medium=cpc&utm_campaign=last_c&vt_selftest=1', { waitUntil: 'load' });
      await sleep(900);
      const f = await addForm(page);
      check('utm_source gets the last touch', f.utm_source === b, JSON.stringify(f));
      check('a pre-filled field is never overwritten', f.utm_medium === 'keep-me', f.utm_medium);
      check('Elementor-style name form_fields[utm_campaign] filled', f.elementor_campaign === 'last_c', f.elementor_campaign);
      check('customer name Original_Source gets the first touch', f.Original_Source === a, f.Original_Source);
      check('customer name on a wrapper class (Gravity / WPForms style)', f.lead_campaign === 'last_c', f.lead_campaign);
      check('look-alike names left alone (original_utm_source, x_utm_source)', f.original_utm_source === '' && f.x_utm_source === '', JSON.stringify(f));
      check('gclid: the latest one seen, though the last touch had none', f.gclid === 'G1' + run, f.gclid);
      check('Vantage\'s own vt_ names still filled', f.vt_first === a, f.vt_first);

      await page.goto(SITE + '/vantage-iframe-test/?vt_selftest=1', { waitUntil: 'load' });
      await sleep(600);
      const p = await params(page);
      check('iframe: utm_source / utm_campaign (last touch) in the URL', p.utm_source === b && p.utm_campaign === 'last_c', JSON.stringify(p));
      check('iframe: customer names in the URL', p.Original_Source === a && p.lead_campaign === 'last_c', JSON.stringify(p));
      check('iframe: a parameter already in the URL is kept', p.existing === '1', p.existing);
      check('iframe: click ids not added unless named', !('gclid' in p), JSON.stringify(Object.keys(p)));
      await ctx.close();
    }

    /* ---- standard names off ---- */
    await save({}, false);
    check('settings: standard names switched off', state('get', 'vantage_fields_standard') === '0' || state('get', 'vantage_fields_standard') === '"0"', state('get', 'vantage_fields_standard'));
    {
      const c = 'off_' + run;
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/vantage-form-test/?utm_source=' + c + '&gclid=G2&vt_selftest=1', { waitUntil: 'load' });
      await sleep(900);
      const f = await addForm(page);
      check('standard off: utm_source and gclid left empty, customer and vt_ names filled', f.utm_source === '' && f.gclid === '' && f.Original_Source === c && f.vt_first === c, JSON.stringify(f));
      await ctx.close();
    }
    await save({}, true);

    /* ---- without consent: the landing page's campaign ---- */
    state('set', 'vantage_consent_mode', 'require');
    {
      const d = 'nc_' + run;
      const { ctx, page } = await newVisitor(browser);
      await page.goto(SITE + '/vantage-form-test/?utm_source=' + d + '&vt_selftest=1', { waitUntil: 'load' });
      await sleep(900);
      const f = await addForm(page);
      const stored = await page.evaluate(() => Object.keys(localStorage).filter(k => k.indexOf('vt_') === 0).length + (/(?:^|; )vt_/.test(document.cookie) ? 1 : 0));
      check('without consent: utm_source and Original_Source get the landing campaign, nothing stored', f.utm_source === d && f.Original_Source === d && stored === 0, JSON.stringify(f) + ' stored ' + stored);
      await ctx.close();
    }
    await admin.ctx.close();
  } finally {
    await browser.close();
    // The dev site normally has none of these set; a saved mapping (an array)
    // can't be restored through wp-state, so it is reported instead.
    for (const [k, v] of Object.entries(saved)) {
      if (v === 'null') { state('delete', k); } else if (typeof JSON.parse(v) === 'string' || typeof JSON.parse(v) === 'number') { state('set', k, String(JSON.parse(v))); } else { console.log('NOTE: ' + k + ' was set before the test and is now changed: ' + v); }
    }
  }
  done();
})();
