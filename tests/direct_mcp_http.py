#!/usr/bin/env python3
"""Actual PHP HTTP entry point with synthetic DB boundary, no live data."""
import json, os, pathlib, shutil, socket, subprocess, tempfile, time, urllib.error, urllib.request
root=pathlib.Path(__file__).resolve().parents[1]
php=os.environ.get('PHP_BIN','php')
with tempfile.TemporaryDirectory(prefix='ppmc-mcp-') as d:
    p=pathlib.Path(d)
    shutil.copytree(root/'app',p/'app')
    shutil.copy(root/'mcp.php',p/'mcp.php')
    shutil.copy(root/'tests/direct_mcp_fixture.php',p/'app/bootstrap.php')
    (p/'storage/uploads').mkdir(parents=True)
    (p/'storage/uploads/fixture.bin').write_bytes(b'fixture')
    (p/'router.php').write_text("<?php if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/mcp') {require __DIR__.'/mcp.php';return true;} http_response_code(404);")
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
        assert len(tools)==len({t['name'] for t in tools})==62
        assert call('whoami')['structuredContent']['role']=='inspector'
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
        print('Direct MCP HTTP: auth/revocation, origin, protocol, schema, 62 tools, scopes, confirmation, media integrity, notifications passed')
    finally:
        server.terminate()
        _,err=server.communicate(timeout=5)
        if server.returncode not in (-15,0):print(err.decode())
