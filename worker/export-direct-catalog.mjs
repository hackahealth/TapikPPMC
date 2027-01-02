import { readFileSync, writeFileSync } from 'node:fs';
const source = readFileSync(new URL('./src/index.js', import.meta.url));
const { default: worker } = await import('data:text/javascript;base64,'+source.toString('base64'));
const response = await worker.fetch(new Request('https://fixture.invalid/mcp',{
  method:'POST', headers:{Authorization:'Bearer fixture','Content-Type':'application/json'},
  body:JSON.stringify({jsonrpc:'2.0',id:1,method:'tools/list'})
}), {ORIGIN:'https://fixture.invalid'});
const {result:{tools}} = await response.json();
for (const tool of tools) {
  if (tool.name === 'upload_visit_media') {
    // Direct PHP must not fetch arbitrary URLs (SSRF or egress dependency).
    delete tool.inputSchema.properties.url;
    tool.inputSchema.required.push('data_base64');
    tool.description = 'بارگذاری فایل بازدید از base64 تا ۲۵ MiB؛ دریافت URL در مسیر مستقیم مجاز نیست. کنترل قرنطینه و نقش‌ها همان REST است.';
  }
  if (['delete_user','delete_project','apply_update'].includes(tool.name)) {
    tool.inputSchema.properties.confirm = {type:'boolean',enum:[true],description:'فقط با درخواست صریح کاربر'};
    tool.inputSchema.required.push('confirm');
  }
}
const target = new URL('../app/Mcp/catalog.json',import.meta.url);
const content = JSON.stringify(tools,null,2)+'\n';
if(process.argv.includes('--check')) {
  if(readFileSync(target,'utf8')!==content) throw new Error('Direct MCP catalogue is stale');
} else writeFileSync(target,content);
console.log(tools.length+' tool schemas');
