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

// Issues #5–7: exercise actual Streamable HTTP tools/list and tools/call against
// a synthetic upstream. No production data, no network.
const exposure = ['approve_field_progress','get_field_progress_history','get_visit_minutes','download_visit_minutes_docx','download_visit_minutes_pdf','get_visit','get_project_gallery','view_visit_media'];
for (const n of exposure) assert(tools.find(t=>t.name===n),n);
const approve = tools.find(t=>t.name==='approve_field_progress').inputSchema;
assert(approve.required.includes('confirm') && approve.required.includes('request_id'));
assert.equal(approve.properties.items.items.properties.progress.minimum,0);
assert.equal(approve.properties.items.items.properties.progress.maximum,100);
const args = { id:'LAB-001',visit_id:42,date:'2026-01-02',confirm:true,request_id:'fixture-run-000001',items:[{wbs:'A',progress:0,reason:'synthetic correction'},{wbs:'B',progress:88,reason:'synthetic progress'}] };
let count=0;
globalThis.fetch=async (url,opts)=>{
  count++;
  assert.equal(url,'https://site.invalid/api/v1/projects/LAB-001/field-progress');
  assert.equal(opts.headers.Authorization,'Bearer test');
  assert.equal(opts.method,'POST');
  const {id,...expected}=args;
  assert.deepEqual(JSON.parse(opts.body),expected);
  return Response.json({ok:true,items:[{wbs:'A',approved:0},{wbs:'B',approved:88}],progress:{actual:44}});
};
let result=await rpc('tools/call',{name:'approve_field_progress',arguments:{...args,confirm:false}});
assert(result.isError);
assert.equal(count,0);
result=await rpc('tools/call',{name:'approve_field_progress',arguments:args});
assert.equal(result.structuredContent.items[0].approved,0);
assert.equal(result.structuredContent.progress.actual,44);
const paths = [
  ['get_field_progress_history',{id:'LAB-001',limit:1,after:2},'/projects/LAB-001/field-progress?limit=1&after=2'],
  ['get_visit_minutes',{id:42},'/visits/42/minutes'],
  ['get_visit',{id:42,type:'audio',limit:1,after:2},'/visits/42?type=audio&limit=1&after=2'],
  ['get_project_gallery',{id:'LAB-001',type:'file',limit:10,after:12},'/projects/LAB-001/gallery?type=file&limit=10&after=12'],
];
for(const [name,arguments_,path] of paths){
  globalThis.fetch=async (url,opts)=>{
    assert.equal(url,'https://site.invalid/api/v1'+path);
    assert.equal(opts.headers.Authorization,'Bearer test');
    assert.equal(opts.method,'GET');
    return Response.json({checks:[{progress:null},{progress:0}],next_after:42});
  };
  result=await rpc('tools/call',{name,arguments:arguments_});
  assert.deepEqual(result.structuredContent.checks,[{progress:null},{progress:0}]);
}
const contentTypes=[['image/png','image'],['audio/mpeg','audio'],['video/mp4','resource'],['application/pdf','resource']];
for(const [mime,type] of contentTypes){
  globalThis.fetch=async(url,opts)=>{
    assert.equal(url,'https://site.invalid/api/v1/media/42');
    assert.equal(opts.headers.Authorization,'Bearer test');
    assert.equal(opts.redirect,'manual');
    return new Response(new Uint8Array([0,1,2]),{headers:{'Content-Type':mime}});
  };
  result=await rpc('tools/call',{name:'view_visit_media',arguments:{id:42}});
  assert.equal(result.content[0].type,type);
  assert.equal(type==='resource'?result.content[0].resource.blob:result.content[0].data,'AAEC');
}
globalThis.fetch=async()=>new Response(new Uint8Array(5*1024*1024+1),{headers:{'Content-Type':'video/mp4'}});
result=await rpc('tools/call',{name:'view_visit_media',arguments:{id:42}});
assert.equal(result.content.length,1); assert(result.content[0].text.includes('exceeds'));
globalThis.fetch=async()=>Response.json({error:'forbidden'},{status:403});
result=await rpc('tools/call',{name:'view_visit_media',arguments:{id:42}});
assert(result.isError); assert.equal(result.content.length,1);
globalThis.fetch=async(url,opts)=>{
  assert.equal(url,'https://site.invalid/api/v1/visits/42/minutes.docx');
  assert.equal(opts.headers.Authorization,'Bearer test');
  return new Response(new Uint8Array([80,75,3,4]),{headers:{'Content-Type':'application/vnd.openxmlformats-officedocument.wordprocessingml.document'}});
};
result=await rpc('tools/call',{name:'download_visit_minutes_docx',arguments:{id:42}});
assert.equal(result.content[0].resource.blob,'UEsDBA==');
console.log('MCP field approval, minutes, media, pagination, bounded read and 403 tests OK');

// Issue #8: actual MCP HTTP handler with isolated synthetic upstream and workflow.
for (const name of ['create_visit','reschedule_visit','set_visit_checks','write_visit_report']) assert(tools.find(t=>t.name===name),name);
const visitCheckSchema=tools.find(t=>t.name==='set_visit_checks').inputSchema.properties.checks.items;
assert(visitCheckSchema.required.includes('check_id'));
assert.deepEqual(visitCheckSchema.properties.progress.type,['number','null']);
const labVisit={id:81,project_id:7,status:'quarantined',checkin_at:'2026-01-02 09:00:00',summary:'Synthetic',checks:[{id:1,wbs:'A',progress:null},{id:2,wbs:'B',progress:null}]};
let updates=0;
globalThis.fetch=async (url,opts)=>{
  assert.equal(opts.headers.Authorization,'Bearer test');
  const b=opts.body?JSON.parse(opts.body):null;
  if(url.endsWith('/projects/LAB-001/visits') && opts.method==='POST') { assert.deepEqual(b,{date:'2026-01-02',summary:'Synthetic'}); return Response.json({visit:labVisit,checks:labVisit.checks}); }
  if(url.endsWith('/visits/81/reschedule') && opts.method==='POST') { if(b.date==='2026-02-31') return Response.json({error:'bad_date'},{status:422}); labVisit.checkin_at=b.date+' 09:00:00'; updates++; }
  if(url.endsWith('/visits/81/checks') && opts.method==='POST') {
    if(b.checks.some(c=>!labVisit.checks.some(x=>x.id===c.check_id&&x.wbs===c.wbs))) return Response.json({error:'check_not_in_visit'},{status:422});
    for (const c of b.checks) Object.assign(labVisit.checks.find(x=>x.id===c.check_id),{progress:c.progress});
    updates++;
  }
  return Response.json({visit:labVisit,checks:labVisit.checks});
};
result=await rpc('tools/call',{name:'create_visit',arguments:{project_id:'LAB-001',date:'2026-01-02',summary:'Synthetic'}});
assert.equal(result.structuredContent.visit.id,81);
result=await rpc('tools/call',{name:'reschedule_visit',arguments:{id:81,date:'2026-01-03',reason:'Synthetic correction'}});
assert.equal(result.structuredContent.visit.checkin_at,'2026-01-03 09:00:00');
result=await rpc('tools/call',{name:'reschedule_visit',arguments:{id:81,date:'2026-02-31',reason:'bad'}});
assert(result.isError);assert.equal(updates,1);
result=await rpc('tools/call',{name:'set_visit_checks',arguments:{id:81,checks:[{check_id:1,wbs:'A',progress:0,result:'nok'},{check_id:2,wbs:'B',progress:null,note:'unknown'}]}});
assert.equal(result.structuredContent.checks[0].progress,0); assert.equal(result.structuredContent.checks[1].progress,null);
result=await rpc('tools/call',{name:'set_visit_checks',arguments:{id:81,checks:[{check_id:1,wbs:'A',progress:25},{check_id:999,wbs:'B',progress:50}]}});
assert(result.isError); assert.equal(updates,2); assert.equal(labVisit.checks[0].progress,0);
result=await rpc('tools/call',{name:'get_visit',arguments:{id:81}});
assert.deepEqual(result.structuredContent.checks.map(x=>x.progress),[0,null]);
console.log('MCP visit creation, reschedule, atomic batch/null-vs-zero and read-back transport tests OK');

globalThis.fetch=async(url,opts)=>{
  assert.equal(url,'https://site.invalid/api/v1/visits/42/minutes.pdf');
  assert.equal(opts.headers.Authorization,'Bearer test');
  assert.equal(opts.redirect,'manual');
  return new Response(new TextEncoder().encode('%PDF-1.7 fixture'),{headers:{'Content-Type':'application/pdf'}});
};
result=await rpc('tools/call',{name:'download_visit_minutes_pdf',arguments:{id:42}});
assert.equal(result.content[0].resource.mimeType,'application/pdf');
assert.equal(Buffer.from(result.content[0].resource.blob,'base64').toString(),'%PDF-1.7 fixture');
globalThis.fetch=async()=>Response.json({error:'minutes_pdf_renderer_unavailable'},{status:503});
result=await rpc('tools/call',{name:'download_visit_minutes_pdf',arguments:{id:42}});
assert(result.isError);
assert.equal(result.content.length,1);
console.log('Minutes PDF binary transport and explicit unavailable response OK');

// Cloudflare-compatible mode and fail-closed behavior on every redirected private binary.
for (const name of ['view_visit_media','download_visit_minutes_docx','download_visit_minutes_pdf']) {
  for (const status of [300,301,302,303,304,305,307,308,399]) {
    let calls=0;
    globalThis.fetch=async (url,opts)=>{
      calls++;
      assert.equal(calls,1,'must not follow redirects');
      assert(url.startsWith('https://site.invalid/api/v1/'));
      assert.equal(opts.headers.Authorization,'Bearer test');
      assert.equal(opts.redirect,'manual');
      const body=status===304?null:new TextEncoder().encode('%PDF-1.7 redirected-content');
      return new Response(body,{status,headers:{Location:'https://other.invalid/private', 'Content-Type':'application/pdf'}});
    };
    result=await rpc('tools/call',{name,arguments:{id:42}});
    assert.equal(calls,1);
    assert(result.isError);
    assert.equal(result.content.length,1);
    assert.equal(result.content[0].type,'text');
    assert(result.content[0].text.includes('redirect refused'));
    assert(!result.content[0].text.includes('other.invalid'));
  }
}
console.log('27 private binary redirect cases refused without following Location or returning binary');


// Manager direct tool must not require visit or attachments and must preserve zero/corrections.
const adminTool = tools.find(t=>t.name==='approve_admin_progress');
assert(adminTool);
assert(!adminTool.inputSchema.required.includes('visit_id'));
assert(adminTool.inputSchema.required.includes('confirm'));
assert(new RegExp(adminTool.inputSchema.properties.date.pattern).test('2026-01-02'));
const managerArgs = {id:'LAB-001',date:'2026-01-02',confirm:true,request_id:'admin-fixture-0001',
  items:[{wbs:'A',progress:100,reason:'manager assessment'},{wbs:'B',progress:0,reason:'manager correction'}]};
let adminCalls=0;
globalThis.fetch=async (url,opts)=>{
  adminCalls++;
  assert.equal(url,'https://site.invalid/api/v1/projects/LAB-001/admin-progress');
  assert.equal(opts.headers.Authorization,'Bearer test');
  assert.equal(opts.method,'POST');
  const {id,...expected}=managerArgs;assert.deepEqual(JSON.parse(opts.body),expected);
  return Response.json({ok:true,items:[{wbs:'B',approved:0,source:'admin_direct'}],progress:{actual:50}});
};
assert((await rpc('tools/call',{name:'approve_admin_progress',arguments:{...managerArgs,confirm:false}})).isError);
assert.equal(adminCalls,0);
const adminResult=await rpc('tools/call',{name:'approve_admin_progress',arguments:managerArgs});
assert.equal(adminResult.structuredContent.items[0].source,'admin_direct');
assert.equal(adminResult.structuredContent.items[0].approved,0);
assert.equal(adminCalls,1);
console.log('Admin direct MCP fixture OK');


// Issue #21: synthetic visit-media transport and metadata, not production uploads.
const upload = tools.find(t => t.name === 'upload_visit_media');
assert(upload.inputSchema.properties.taken_at);
const fixture = {visit_id:81, type:'photo', filename:'fixture.webp', data_base64:'UklGRg==',
  already_stamped:true, taken_at:'2026-01-02T13:20:42+03:30', lat:32.3, lng:54.1};
let uploadCalls = 0;
globalThis.fetch = async (url, opts) => {
  uploadCalls++;
  assert.equal(url,'https://site.invalid/api/v1/visits/81/media');
  assert.equal(opts.headers.Authorization,'Bearer test');
  const {visit_id,...body} = fixture;
  assert.deepEqual(JSON.parse(opts.body),body);
  return Response.json({ok:true,media:{quarantine:'pending'}});
};
const uploadRpc = arguments_ => rpc('tools/call',{name:'upload_visit_media',arguments:arguments_});
assert.equal((await uploadRpc(fixture)).structuredContent.media.quarantine,'pending');
assert.equal((await uploadRpc({...fixture,data_base64:'data:image/webp;base64,UklGRg=='})).structuredContent.ok,true);
for (const bad of [{url:'/mnt/data/photo.webp'}, {url:'http://example.invalid/a.jpg'}, {url:'https://127.0.0.1/a.jpg'},
  {url:'https://user:pass@example.invalid/a.jpg'}, {url:'https://example.internal/a.jpg'}, {data_base64:'file_123'},
  {data_base64:'AAAA',url:'https://example.invalid/x'}, {data_base64:'A'.repeat(4*Math.ceil(25*1024*1024/3)+4)}]) {
  const res = await uploadRpc({visit_id:81,...bad});
  assert(res.isError,JSON.stringify(Object.keys(bad)));
}
assert.equal(uploadCalls,2);
for (const mime of ['image/webp','image/jpeg']) {
  let remoteCalls=0, apiCalls=0;
  globalThis.fetch=async (url,opts)=>{
    if(url.startsWith('https://files.invalid/')){
      remoteCalls++; assert.equal(opts.redirect,'manual'); assert.equal(opts.headers,undefined);
      return new Response(new Uint8Array([0,1,2]),{headers:{'Content-Type':mime}});
    }
    apiCalls++; const b=JSON.parse(opts.body); assert.equal(b.data_base64,'AAEC');
    assert.equal(b.filename,mime==='image/webp'?'fixture.webp':'fixture.jpg');
    return Response.json({ok:true,media:{quarantine:'pending'}});
  };
  assert.equal((await uploadRpc({visit_id:81,url:'https://files.invalid/fixture',type:'photo'})).structuredContent.ok,true);
  assert.equal(remoteCalls,1); assert.equal(apiCalls,1);
}
for (const response of [
  () => new Response(null,{status:302,headers:{Location:'https://other.invalid/private'}}),
  () => new Response(null,{status:403}),
  () => new Response('<html>login</html>',{headers:{'Content-Type':'text/html'}}),
  () => new Response(null,{headers:{'Content-Length':String(25*1024*1024+1)}}),
  () => new Response(new Uint8Array(25*1024*1024+1),{headers:{'Content-Type':'image/webp'}}),
]) {
  let calls=0;
  globalThis.fetch=async (url,opts)=>{calls++;assert(url.startsWith('https://files.invalid/'));return response();};
  const res=await uploadRpc({visit_id:81,url:'https://files.invalid/file?secret=hidden'});
  assert(res.isError);assert.equal(calls,1);assert(!res.content[0].text.includes('secret=hidden'));
}
globalThis.fetch=async()=>{throw new Error('network error with private URL');};
const failedUpload = await uploadRpc({visit_id:81,url:'https://files.invalid/file'});
assert(failedUpload.isError);assert(!failedUpload.content[0].text.includes('private URL'));
console.log('Issue #21: attachment Base64, WebP/JPEG URL, metadata, size, URL errors and redirect tests OK');
