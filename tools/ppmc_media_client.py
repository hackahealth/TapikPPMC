#!/usr/bin/env python3
"""Deterministic, user-invoked PPMC upload adapter. Model never generates base64."""
import argparse, base64, datetime, getpass, hashlib, json, os, pathlib, ssl, sys, urllib.parse, urllib.request

MAX_BYTES = 25 * 1024 * 1024
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **kw):
        raise RuntimeError('Redirect refused: credentials are never forwarded.')

def endpoint(url):
    p=urllib.parse.urlsplit(url)
    if p.scheme!='https' or not p.hostname or p.username or p.password or p.query or p.fragment or not p.path.endswith('/mcp.php'):
        raise ValueError('Enter the explicit HTTPS full endpoint ending in /mcp.php (no token in URL).')
    return url

def rpc(opener, url, token, name, args):
    body=json.dumps({'jsonrpc':'2.0','id':1,'method':'tools/call','params':{'name':name,'arguments':args}},ensure_ascii=False).encode()
    req=urllib.request.Request(url,body,headers={'Authorization':'Bearer '+token,'Content-Type':'application/json','Accept':'application/json'},method='POST')
    with opener.open(req,timeout=120) as r: response=json.load(r)
    result=response.get('result',{})
    if response.get('error') or result.get('isError') or not isinstance(result.get('structuredContent'),dict):
        code=result.get('structuredContent',{}).get('error','rpc_failed')
        raise RuntimeError('Tool failed: '+str(code))
    return result['structuredContent']

def read_visits(rpc_call,visit_id):
    cursor=0
    while True:
        page=rpc_call('get_visit',{'id':visit_id,'limit':100,'after':cursor})
        yield page
        new=page.get('next_after')
        if new is None:return
        if not isinstance(new,int) or new<=cursor:raise RuntimeError('Invalid media pagination cursor')
        cursor=new

def upload(rpc_call, args):
    pages=read_visits(rpc_call,args.visit_id)
    initial=next(pages); v=initial['visit']
    if int(v['project_id'])!=args.project_id or str(v['checkin_at'])[:10]!=args.date or v.get('status') in ('rejected','approved'):
        raise RuntimeError('Visit project/date/status does not match; upload stopped before any write.')
    existing={m.get('sha256'):m for page in [initial,*pages] for m in page.get('media',[]) if m.get('sha256') and m.get('quarantine')!='rejected'}
    failures=0
    for path in args.files:
        try:
            if not path.is_file() or path.stat().st_size>MAX_BYTES or path.stat().st_size==0:raise ValueError('Invalid/oversized file')
            with path.open('rb') as f:raw=f.read(MAX_BYTES+1)
            if not raw or len(raw)>MAX_BYTES:raise ValueError('Invalid/oversized file')
            digest=hashlib.sha256(raw).hexdigest()
            if digest in existing:
                print(json.dumps({'file':path.name,'status':'already_present','media_id':existing[digest]['id'],'sha256':digest},ensure_ascii=False));continue
            if not args.confirm:
                print(json.dumps({'file':path.name,'status':'preview_only','sha256':digest,'bytes':len(raw)},ensure_ascii=False));continue
            data={'visit_id':args.visit_id,'filename':path.name,'data_base64':base64.b64encode(raw).decode('ascii'),'already_stamped':args.already_stamped}
            if args.caption:data['caption']=args.caption
            result=rpc_call('upload_visit_media',data)
            mid=result.get('media',{}).get('id')
            if not result.get('ok') or not isinstance(mid,int):raise RuntimeError('No verified upload receipt; inspect visit before retrying')
            matches=[m for page in read_visits(rpc_call,args.visit_id) for m in page.get('media',[]) if m.get('id')==mid]
            if len(matches)!=1 or not matches[0].get('has_file'):raise RuntimeError('Upload receipt received but readback missing; inspect visit before retrying')
            stored=matches[0].get('sha256')
            if not stored:raise RuntimeError('Stored file hash is missing; inspect visit before retrying')
            state='verified_exact_bytes' if stored==digest else 'stored_hash_differs_review_required'
            if stored!=digest:failures+=1
            existing[stored]=matches[0]
            print(json.dumps({'file':path.name,'status':state,'media_id':mid,'input_sha256':digest,'stored_sha256':stored,'quarantine':matches[0].get('quarantine')},ensure_ascii=False))
        except Exception as e:
            failures+=1
            # No automatic retry: a timed out response may have already created media.
            print(json.dumps({'file':path.name,'status':'failed_or_unverified','error':str(e)},ensure_ascii=False))
    return 1 if failures else 0

def main():
    p=argparse.ArgumentParser(description=__doc__)
    p.add_argument('--url',required=True,type=endpoint);p.add_argument('--visit-id',required=True,type=int);p.add_argument('--project-id',required=True,type=int)
    p.add_argument('--date',required=True,type=lambda s:datetime.date.fromisoformat(s).isoformat())
    p.add_argument('--already-stamped',action='store_true',help='Only when photos already have date/UTM stamped.')
    p.add_argument('--caption');p.add_argument('--confirm',action='store_true',help='Actually upload after checking visit; default preview-only.')
    p.add_argument('files',nargs='+',type=pathlib.Path);a=p.parse_args()
    if a.visit_id<1 or a.project_id<1:p.error('IDs must be positive')
    token=os.environ.get('PPMC_API_TOKEN') or getpass.getpass('PPMC API Bearer token: ')
    if not token or any(c.isspace() for c in token):p.error('Invalid token')
    opener=urllib.request.build_opener(NoRedirect(),urllib.request.HTTPSHandler(context=ssl.create_default_context()))
    try:return upload(lambda name,args:rpc(opener,a.url,token,name,args),a)
    except Exception as e:print('Stopped: '+str(e),file=sys.stderr);return 1
if __name__=='__main__':sys.exit(main())
