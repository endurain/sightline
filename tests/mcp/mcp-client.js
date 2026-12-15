// The AI assistant endpoint, tested with the official MCP TypeScript SDK client:
// the same code path real assistants use. Covers the protocol (initialize, tool
// list, calls), auth (missing / wrong / revoked key), input errors, privacy of
// the output, the call log, GET, the per-key rate limit, and per-conversion
// paths only for keys allowed them (#81).
// Usage: node tests/mcp/mcp-client.js
const { Client } = require('@modelcontextprotocol/sdk/client/index.js');
const { StreamableHTTPClientTransport } = require('@modelcontextprotocol/sdk/client/streamableHttp.js');
const { SITE, check, done, php } = require('../browser/lib');

const URL_ = new URL(SITE + '/wp-json/vantage/v1/mcp');

async function connect(key) {
  const client = new Client({ name: 'vantage-test', version: '1.0.0' });
  const headers = key ? { Authorization: 'Bearer ' + key } : {};
  await client.connect(new StreamableHTTPClientTransport(URL_, { requestInit: { headers } }));
  return client;
}

(async () => {
  const made = JSON.parse(php('api-key', ['create', 'mcp test ' + Date.now(), 'rows']));
  const plain = JSON.parse(php('api-key', ['create', 'mcp no rows test']));
  const spare = JSON.parse(php('api-key', ['create', 'mcp rate test']));
  const batchKey = JSON.parse(php('api-key', ['create', 'mcp batch test']));
  try {
    /* Protocol */
    const client = await connect(made.key);
    check('initialize: connected, server named', client.getServerVersion().name === 'vantage', JSON.stringify(client.getServerVersion()));
    check('initialize: tools capability', !!client.getServerCapabilities().tools);
    check('initialize: instructions given', /describe_data/.test(client.getInstructions() || ''));

    const tools = (await client.listTools()).tools;
    const names = tools.map(t => t.name).sort();
    check('tools/list: 10 tools', names.join(',') === 'describe_data,get_attribution,get_dropoff,get_paths,get_summary,get_top_pages,get_traffic,get_visits,list_conversions,list_filters', names.join(','));
    check('tools/list: all read-only', tools.every(t => t.annotations && t.annotations.readOnlyHint === true));

    /* Calls match the reports */
    const sum = await client.callTool({ name: 'get_summary', arguments: {} });
    const direct = JSON.parse(php('api-key', ['summary']));
    check('get_summary matches the report', !sum.isError && sum.structuredContent.conversions === direct.conversions && sum.structuredContent.people === direct.people,
      sum.structuredContent && (sum.structuredContent.people + ' people / ' + sum.structuredContent.conversions + ' conversions'));
    check('get_summary: text content is the same JSON', JSON.parse(sum.content[0].text).conversions === direct.conversions);

    const filt = await client.callTool({ name: 'list_filters', arguments: {} });
    const camp = filt.structuredContent.campaigns[0].campaign;
    const byCamp = await client.callTool({ name: 'get_attribution', arguments: { campaign: camp, group_by: 'campaign' } });
    check('get_attribution with campaign filter', !byCamp.isError && byCamp.structuredContent.meta.campaign === camp && byCamp.structuredContent.rows.length > 0, camp);

    const conv = await client.callTool({ name: 'list_conversions', arguments: { per_page: 500 } });
    const rows = conv.structuredContent.rows;
    check('list_conversions: capped at 50 per page', rows.length === 50, String(rows.length));
    check('list_conversions: no visitor id, page as path', rows.every(r => !('visitor_id' in r) && !('page_url' in r) && (r.page_path === null || r.page_path.startsWith('/'))));

    /* Per-conversion paths are off unless allowed for the key (#81) */
    const plainClient = await connect(plain.key);
    const plainNames = (await plainClient.listTools()).tools.map(t => t.name).sort();
    check('key without per-conversion paths: 9 tools, no list_conversions', plainNames.length === 9 && !plainNames.includes('list_conversions'), plainNames.join(','));
    const refused = await plainClient.callTool({ name: 'list_conversions', arguments: {} });
    check('key without per-conversion paths: list_conversions refused, says how to allow it', refused.isError === true && !refused.structuredContent && /off for this key/.test(refused.content[0].text) && /Settings/.test(refused.content[0].text), JSON.stringify(refused).slice(0, 200));
    const plainSum = await plainClient.callTool({ name: 'get_summary', arguments: {} });
    check('key without per-conversion paths: summaries still work', !plainSum.isError && plainSum.structuredContent.conversions > 0);
    await plainClient.close();
    php('api-key', ['rows', plain.id, 'on']);
    const allowedClient = await connect(plain.key);
    const allowedConv = await allowedClient.callTool({ name: 'list_conversions', arguments: { per_page: 1 } });
    check('allowing per-conversion paths later: list_conversions works', !allowedConv.isError && allowedConv.structuredContent.rows.length === 1);
    await allowedClient.close();

    const tp = await client.callTool({ name: 'get_top_pages', arguments: {} });
    const tpRows = (tp.structuredContent && tp.structuredContent.rows) || [];
    const tpSum = tpRows.reduce((n, r) => n + r.conversions, 0);
    check('get_top_pages: ranked, paths without queries', !tp.isError && tpRows.length > 0 &&
      tpRows.every((r, i) => r.rank === i + 1 && !r.page.includes('?') && (i === 0 || tpRows[i - 1].conversions >= r.conversions)),
      tpRows.slice(0, 3).map(r => r.page + ' ' + r.conversions).join(', '));
    check('get_top_pages: conversions add up to the summary', tp.structuredContent.meta.pages_total > tpRows.length || tpSum === direct.conversions,
      tpSum + ' vs ' + direct.conversions);

    for (const name of ['get_paths', 'get_traffic', 'get_dropoff', 'describe_data']) {
      const r = await client.callTool({ name, arguments: {} });
      check(name + ' runs', !r.isError && r.structuredContent && typeof r.structuredContent === 'object');
    }

    /* Privacy: nothing that identifies a person anywhere in the output */
    const all = [];
    const texts = [];
    for (const t of names) {
      const res = await client.callTool({ name: t, arguments: {} });
      all.push(JSON.stringify(res.structuredContent));
      texts.push(res.content[0].text);
    }
    const blob = all.join('\n');
    // Server-encoded text, as the assistant reads it: no float noise like
    // 2.0800000000000001 (hosts with serialize_precision = 17).
    const noisy = texts.join('\n').match(/\d\.\d{10,}/g);
    check('output: numbers printed short (no 2.0800000000000001)', !noisy, noisy ? noisy.slice(0, 3).join(' ') : '');
    check('output: no emails', !/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i.test(blob));
    check('output: no hashes or internal ids', !/hashed_email|visitor_id|anon_id|[0-9a-f]{64}/.test(blob));

    /* Input errors come back as readable tool errors */
    const bad = await client.callTool({ name: 'get_summary', arguments: { start: 'last week' } });
    check('bad date: isError with a message', bad.isError === true && /YYYY-MM-DD/.test(bad.content[0].text), bad.content[0].text);
    const badEnum = await client.callTool({ name: 'get_traffic', arguments: { group_by: 'medium' } });
    check('bad enum: isError', badEnum.isError === true, badEnum.content[0].text);
    let unknown = '';
    try { await client.callTool({ name: 'delete_everything', arguments: {} }); } catch (e) { unknown = e.message; }
    check('unknown tool: protocol error', /Unknown tool/.test(unknown), unknown);

    /* Log */
    const log = JSON.parse(php('api-key', ['log']));
    check('calls are logged with key name and tool', log.some(l => l.key === made.id && l.tool === 'get_attribution' && l.args.campaign === camp));
    await client.close();

    /* Auth */
    const post = (key, body, method) => fetch(URL_, { method: method || 'POST', headers: Object.assign({ 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' }, key ? { Authorization: 'Bearer ' + key } : {}), body: method === 'GET' ? undefined : JSON.stringify(body || { jsonrpc: '2.0', id: 1, method: 'ping' }) });
    let r = await post(null);
    check('no key: 401 with WWW-Authenticate', r.status === 401 && /Bearer/.test(r.headers.get('www-authenticate') || ''), String(r.status));
    r = await post('vtk_' + 'a'.repeat(40));
    check('wrong key: 401', r.status === 401, String(r.status));
    r = await fetch(URL_ + '?key=' + made.key, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
    check('key in URL is not accepted', r.status === 401, String(r.status));
    r = await fetch(URL_, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Vantage-Key': made.key }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping' }) });
    check('X-Vantage-Key header works (for hosts that strip Authorization)', r.status === 200, String(r.status));
    r = await post(made.key, null, 'GET');
    check('GET: 405', r.status === 405, String(r.status));
    r = await post(made.key, { jsonrpc: '2.0', method: 'notifications/initialized' });
    check('notification: 202', r.status === 202, String(r.status));
    r = await post(made.key, { jsonrpc: '2.0', id: 9, method: 'resources/list' });
    const j = await r.json();
    check('unknown method: -32601', j.error && j.error.code === -32601, JSON.stringify(j));

    php('api-key', ['revoke', made.id]);
    r = await post(made.key);
    check('revoked key: 401 immediately', r.status === 401, String(r.status));

    /* Rate limit: 60 per key per minute */
    let first429 = 0;
    for (let i = 1; i <= 62 && !first429; i++) {
      const x = await post(spare.key);
      if (x.status === 429) { first429 = i; }
    }
    check('rate limit: 61st call in a minute gets 429', first429 === 61, String(first429));

    /* Batches: at most 10 messages, each counts toward the limit (#75) */
    const pings = n => Array.from({ length: n }, (_, i) => ({ jsonrpc: '2.0', id: i + 1, method: 'ping' }));
    r = await post(batchKey.key, pings(11));
    const big = await r.json();
    check('batch of 11: refused with 400 / -32600', r.status === 400 && big.error && big.error.code === -32600, r.status + ' ' + JSON.stringify(big));
    const statuses = [];
    for (let i = 0; i < 4; i++) { statuses.push((await post(batchKey.key, pings(10))).status); }
    check('batches of 10: answered while under the limit', statuses.every(s => s === 200), statuses.join(','));
    // 11 (the refused batch still costs) + 40 = 51 used: a batch of 10 would make 61.
    r = await post(batchKey.key, pings(10));
    check('batch that would pass 60 messages: 429', r.status === 429, String(r.status));
    r = await post(batchKey.key, pings(9));
    check('... while 9 more still fit', r.status === 200, String(r.status));
  } finally {
    php('api-key', ['revoke', made.id]);
    php('api-key', ['revoke', plain.id]);
    php('api-key', ['revoke', spare.id]);
    php('api-key', ['revoke', batchKey.id]);
  }
  done();
})().catch(e => { console.log('FAIL crashed: ' + e.message); process.exitCode = 1; });
