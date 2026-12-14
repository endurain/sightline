// capture.js cookies get the Secure flag on https pages (#73), not on http.
// The dev site is http only, so capture.js runs here in Node against a small
// stand-in page (no browser, no site): every document.cookie write is recorded.
// Usage: node tests/unit/capture-cookie.js
const vm = require('vm');
const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(path.join(__dirname, '../../assets/js/capture.js'), 'utf8');
let fails = 0;
function check(label, ok, detail) {
  if (!ok) { fails++; }
  console.log((ok ? 'PASS ' : 'FAIL ') + label + (detail ? '  [' + detail + ']' : ''));
}

function run(protocol) {
  const writes = [];
  let jar = '';
  const store = {};
  const document = {
    get cookie() { return jar; },
    set cookie(v) { writes.push(v); const kv = v.split(';')[0]; jar = jar ? jar + '; ' + kv : kv; },
    readyState: 'complete', referrer: '', visibilityState: 'visible', prerendering: false, documentElement: {},
    addEventListener() {}, removeEventListener() {}, dispatchEvent() {},
    querySelectorAll() { return []; }, getElementsByTagName() { return []; },
    createEvent() { return { initEvent() {} }; },
  };
  const search = '?utm_source=cookietest&utm_medium=test';
  const window = {
    document,
    location: { protocol, href: protocol + '//example.test/' + search, hostname: 'example.test', host: 'example.test', search, pathname: '/' },
    // localStorage that refuses writes: the touch list falls back to cookies too.
    localStorage: { getItem: k => (k in store ? store[k] : null), setItem() { throw new Error('quota'); }, removeItem: k => { delete store[k]; } },
    navigator: { userAgent: 'Mozilla/5.0', webdriver: false, sendBeacon: () => true, doNotTrack: null },
    VantageConfig: { endpoint: protocol + '//example.test/collect', hitEndpoint: protocol + '//example.test/hit', consent: { mode: 'off' } },
    addEventListener() {}, removeEventListener() {}, setTimeout: () => 0, clearTimeout() {},
    fetch: () => Promise.resolve({ ok: true, json: () => Promise.resolve({}) }),
    CustomEvent: function () {}, Event: function () {},
    URL, URLSearchParams, JSON, Math, Date, Promise, encodeURIComponent, decodeURIComponent,
    crypto: { getRandomValues: a => { for (let i = 0; i < a.length; i++) { a[i] = (Math.random() * 256) | 0; } return a; } },
  };
  window.window = window;
  window.self = window;
  vm.runInNewContext(src, window);
  return writes;
}

const https = run('https:');
const http = run('http:');
const anon = w => w.find(c => /^vt_anon=/.test(c));
// Cookie names and flags only (values are long and random).
const brief = w => w.map(c => c.split('=')[0] + (/;\s*Secure\b/.test(c) ? ' Secure' : '')).join(', ');
check('https: visitor id cookie written', !!anon(https), brief(https));
check('https: every cookie has Secure', https.length > 0 && https.every(c => /;\s*Secure\b/.test(c)), brief(https));
check('https: SameSite=Lax kept', https.every(c => /SameSite=Lax/.test(c)));
check('http: visitor id cookie written, without Secure (browsers would drop it)', !!anon(http) && http.every(c => !/Secure/.test(c)), brief(http));

console.log(fails ? fails + ' FAILED' : 'ALL PASSED');
process.exitCode = fails ? 1 : 0;
