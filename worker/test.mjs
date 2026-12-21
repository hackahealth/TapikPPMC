import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const source = readFileSync(new URL('./src/index.js', import.meta.url));
const { default: worker } = await import('data:text/javascript;base64,' + source.toString('base64'));
const rpc = async (method, params) => {
  const request = new Request('https://worker.invalid/mcp', {
    method: 'POST', headers: { Authorization: 'Bearer test', 'Content-Type': 'application/json' },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
  });
  const response = await worker.fetch(request, { ORIGIN: 'https://site.invalid' });
  return (await response.json()).result;
};
const { tools } = await rpc('tools/list');
assert.equal(tools.length, new Set(tools.map(t => t.name)).size);
const routes = readFileSync(new URL('../index.php', import.meta.url), 'utf8');
for (const [, path] of routes.matchAll(/'\/api\/v1([^']+)'/g)) {
  assert(source.includes("'" + path.split('{')[0]), path);
}
let calls = 0;
for (const name of ['sms_status','sms_credit','sms_lines','sms_history','sms_delivery','sms_test',
  'sms_test_otp','sms_send','sms_configure','list_backups','run_backup','verify_activity','list_activity','ai_models']) {
  assert(tools.some(t => t.name === name));
  globalThis.fetch = async (url, opts) => {
    calls++;
    assert.equal(url, 'https://site.invalid/api/v1/admin/actions');
    assert.equal(opts.headers.Authorization, 'Bearer test');
    assert.equal(opts.method, 'POST');
    assert.equal(JSON.parse(opts.body).action, name);
    return Response.json({ ok: true });
  };
  const result = await rpc('tools/call', { name, arguments: { action: 'other' } });
  assert.equal(result.structuredContent?.ok, true);
}
assert.equal(calls, 14);
console.log(tools.length, 'tools,', calls, 'mocked calls OK');
