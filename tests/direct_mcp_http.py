#!/usr/bin/env python3
"""Actual PHP HTTP entry point with synthetic DB boundary, no live data."""
import json, os, pathlib, shutil, socket, subprocess, tempfile, time, urllib.error, urllib.request
root=pathlib.Path(__file__).resolve().parents[1]
php=os.environ.get('PHP_BIN','php')
with tempfile.TemporaryDirectory(prefix='ppmc-mcp-') as d:
    p=pathlib.Path(d)
    shutil.copytree(root/'app',p/'app')
    shutil.copy(root/'mcp.php',p/'mcp.php')
    shutil.copy(root/'mcp-lite.php',p/'mcp-lite.php')
    shutil.copy(root/'tests/direct_mcp_fixture.php',p/'app/bootstrap.php')
    (p/'storage/uploads').mkdir(parents=True)
    (p/'storage/uploads/fixture.bin').write_bytes(b'fixture')
    (p/'router.php').write_text("<?php if (in_array(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),['/mcp','/mcp.php'])) {require __DIR__.'/mcp.php';return true;} if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/mcp-lite.php') {require __DIR__.'/mcp-lite.php';return true;} http_response_code(404);")
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
    env=dict(os.environ,PPMC_TEST_HTTP='1')
    server=subprocess.Popen([php,'-S',f'127.0.0.1:{port}',str(p/'router.php')],cwd=p,env=env,stdout=subprocess.DEVNULL,stderr=subprocess.PIPE)
    try:
        for i in range(60):
            try:
                with socket.create_connection(('127.0.0.1',port),timeout=.1):break
            except OSError:time.sleep(.1)
        def request(msg=None,token='read-token',headers=None,method='POST',path='/mcp'):
            h={'Content-Type':'application/json'}
            if token is not None:h['Authorization']='Bearer '+token
            h.update(headers or {})
            body=json.dumps(msg).encode() if msg is not None else None
            try:r=urllib.request.urlopen(urllib.request.Request(f'http://127.0.0.1:{port}'+path,data=body,headers=h,method=method),timeout=10)
            except urllib.error.HTTPError as e:r=e
            with r:
                data=r.read()
                return r.status,json.loads(data) if data else None,dict(r.headers)
        def rpc(method,params=None,**kw):
            return request({'jsonrpc':'2.0','id':1,'method':method,'params':params or {}},**kw)
        def call(name,args=None,**kw):
            status,response,_=rpc('tools/call',{'name':name,'arguments':args or {}},**kw)
            assert status==200,response
            return response['result']
        assert rpc('initialize',token=None)[0]==401
        assert rpc('initialize',token='revoked-token')[0]==401
        assert rpc('initialize',token='inactive-token')[0]==401
        assert rpc('initialize',token='invalid')[0]==401
        assert rpc('initialize',token=None,path='/mcp?token=read-token')[0]==401
        assert rpc('initialize',headers={'Origin':'https://evil.invalid'})[0]==403
        assert rpc('initialize',headers={'MCP-Protocol-Version':'bad'})[0]==400
        assert rpc('initialize',headers={'Content-Type':'text/plain'})[0]==415
        status,body,headers=rpc('initialize',{'protocolVersion':'2025-11-25'})
        assert status==200 and body['result']['protocolVersion']=='2025-11-25'
        assert headers.get('Cache-Control')=='no-store' and 'Mcp-Session-Id' not in headers
        assert request(method='GET')[0]==405
        assert request({'jsonrpc':'2.0','method':'notifications/initialized'})[0]==202
        _,body,_=rpc('tools/list');tools=body['result']['tools']
        assert len(tools)==len({t['name'] for t in tools})==66
        assert call('whoami')['structuredContent']['role']=='inspector'
        assert 'get_tool_guide' in body['result']['tools'][-4]['name']
        assert 'get_tool_guide' in rpc('initialize')[1]['result']['instructions']
        guide=call('get_tool_guide')['structuredContent']; assert len(guide['topics'])==7
        for t in tools:
            info=call('get_tool_guide',{'tool':t['name']})['structuredContent']; assert info['inputSchema']==t['inputSchema'] and info['example_warning']
        found=call('find_project',{'query':'نیروگاه ۱۰ م راستين مهر آرمان نوين'})['structuredContent']; assert found['count']==1 and found['matches'][0]['id']==7
        assert call('find_project',{'query':'راستین مهر','capacity_mw':15})['structuredContent']['count']==0
        lite=rpc('tools/list',path='/mcp-lite.php')[1]['result']['tools']; lite_names={t['name'] for t in lite}
        assert len(lite_names)<20 and 'get_tool_guide' in lite_names and 'delete_project' not in lite_names and 'create_visit' not in lite_names
        assert call('delete_project',{'id':'LAB-9','confirm':True},path='/mcp-lite.php')['isError']
        write_names={t['name'] for t in rpc('tools/list',path='/mcp-lite.php',token='write-token')[1]['result']['tools']}
        assert 'preview_visit' in write_names
        preview=call('preview_visit',{'project_id':'LAB-7','date':'2026-01-15','inspector_id':2},path='/mcp-lite.php',token='write-token')['structuredContent']; assert preview['preview_only'] and preview['can_create'] and preview['candidate']['project_id']==7 and len(preview['preview_hash'])==64
        bad=call('create_visit',{'project_id':'LAB-7','date':'2026-01-16','inspector_id':2,'confirm':True,'preview_hash':preview['preview_hash']},path='/mcp-lite.php',token='write-token');assert bad['structuredContent']['error']=='preview_confirmation_required'
        dup={'project_id':'LAB-7','date':'2026-01-17','inspector_id':2}; dp=call('preview_visit',dup,path='/mcp-lite.php',token='write-token')['structuredContent']; assert not dp['can_create'] and dp['existing'][0]['id']==99
        assert call('create_visit',{**dup,'confirm':True,'preview_hash':dp['preview_hash']},path='/mcp-lite.php',token='write-token')['structuredContent']['error']=='possible_duplicate_visit'
        assert 'create_visit' in write_names and 'delete_project' not in write_names and 'create_report' not in write_names
        assert call('create_visit',{'project_id':'LAB-7','date':'2026-01-01'},path='/mcp-lite.php',token='write-token')['structuredContent']['error']=='invalid_arguments'
        assert 'arguments.id' in call('get_visit',{'id':'42'})['structuredContent']['message']
        assert rpc('initialize',path='/mcp-lite.php',token=None)[0]==401
        assert rpc('initialize',path='/mcp.php')[0]==200
        assert call('find_inspector',{'query':'Synthetic inspector'})['isError'] # existing API authorization unchanged
        
        assert call('get_project',{'id':'LAB-9'})['isError'] # outside scope
        assert call('create_visit',{'project_id':'LAB-9','date':'2026-01-01'})['isError'] # read token
        assert call('create_visit',{'project_id':'LAB-9','date':'2026-01-01'},token='write-token')['isError'] # out of scope
        assert call('delete_project',{'id':'LAB-9'},token='write-token')['isError'] # absent explicit confirmation
        assert call('upload_visit_media',{'visit_id':42,'url':'https://localhost/'},token='write-token')['isError']
        assert call('get_visit',{'id':42,'unknown':1})['isError']
        assert call('view_visit_media',{'id':42})['content'][0]['resource']['blob']=='Zml4dHVyZQ=='
        (p/'storage/uploads/fixture.bin').write_bytes(b'tamper')
        assert call('view_visit_media',{'id':42})['isError']
        assert call('reset_data',{'confirm':'DELETE-ALL'},token='write-token')['isError'] # inspector is not admin
        assert call('unknown')['isError']
        status,body,_=request([{'jsonrpc':'2.0','id':1,'method':'ping'}])
        assert status==200 and body['error']['code']==-32600
        assert request({'jsonrpc':'2.0','method':'tools/call','params':{'name':'delete_project','arguments':{'id':9,'confirm':True}}})[0]==202
        print('Direct MCP HTTP: auth/revocation, origin, protocol, schema, 66 tools (62 existing + guide/resolvers/preview), Lite scopes, confirmation, media integrity, notifications passed')
    finally:
        server.terminate()
        _,err=server.communicate(timeout=5)
        if server.returncode not in (-15,0):print(err.decode())
