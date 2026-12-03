// Shared helpers for the headless-Chrome tests. Config comes from env vars
// (see tests/README.md); nothing machine-specific is hard-coded here.
const path = require('path');
const { execFileSync } = require('child_process');
const puppeteer = require('puppeteer-core');

const SITE = (process.env.VT_SITE || 'http://localhost').replace(/\/$/, '');
const CHROME = process.env.VT_CHROME || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
// A normal desktop UA: Vantage itself filters "HeadlessChrome" as a bot.
const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
const sleep = ms => new Promise(r => setTimeout(r, ms));

let fails = 0;
function check(label, ok, detail) {
  if (!ok) { fails++; }
  console.log((ok ? 'PASS ' : 'FAIL ') + label + (detail ? '  [' + detail + ']' : ''));
}
function done() {
  console.log(fails ? fails + ' FAILED' : 'ALL PASSED');
  process.exitCode = fails ? 1 : 0;
}

function launch() {
  // AutomationControlled off: otherwise navigator.webdriver is true and capture.js
  // (correctly) skips the visit. A per-page override doesn't reach prerendered pages.
  // --user-agent too: page.setUserAgent() doesn't reach requests a page sends
  // while unloading (keepalive fetch, sendBeacon), which then say
  // "HeadlessChrome" and are dropped as bots.
  return puppeteer.launch({ executablePath: CHROME, headless: 'new', args: ['--disable-blink-features=AutomationControlled', '--user-agent=' + UA] });
}

/** A fresh visitor (own cookies/storage). */
async function newVisitor(browser) {
  const ctx = await browser.createBrowserContext();
  const page = await ctx.newPage();
  await page.setUserAgent(UA);
  return { ctx, page };
}

/** Run a PHP test helper (tests/php/<name>.php) with the configured PHP and socket. */
function php(name, args) {
  const bin = process.env.VT_PHP || 'php';
  const flags = ['-d', 'error_reporting=E_ERROR'];
  if (process.env.VT_DB_SOCKET) { flags.push('-d', 'mysqli.default_socket=' + process.env.VT_DB_SOCKET); }
  return execFileSync(bin, flags.concat([path.join(__dirname, '..', 'php', name + '.php')], args || []), { env: process.env }).toString();
}

module.exports = { SITE, UA, sleep, check, done, launch, newVisitor, php };
