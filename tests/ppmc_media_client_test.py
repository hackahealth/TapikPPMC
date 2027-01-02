import contextlib, importlib.util, io, pathlib, tempfile, types, hashlib, base64
p=pathlib.Path(__file__).resolve().parents[1]/'tools'/'ppmc_media_client.py'
spec=importlib.util.spec_from_file_location('adapter',p);m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
with tempfile.TemporaryDirectory() as d:
 f=pathlib.Path(d)/'a.jpg';f.write_bytes(b'actual bytes');h=hashlib.sha256(f.read_bytes()).hexdigest()
 args=types.SimpleNamespace(visit_id=8,project_id=4,date='2026-01-15',files=[f],confirm=False,already_stamped=True,caption=None)
 media=[]; writes=[]
 def rpc(n,a):
  if n=='get_visit':return {'visit':{'project_id':4,'checkin_at':'2026-01-15 09:00:00','status':'quarantined'},'media':media,'next_after':None}
  assert n=='upload_visit_media';assert args.confirm and base64.b64decode(a['data_base64'])==f.read_bytes();writes.append(a);media.append({'id':16,'has_file':True,'sha256':h,'quarantine':'pending'});return {'ok':True,'media':{'id':16}}
 with contextlib.redirect_stdout(io.StringIO()):
  assert m.upload(rpc,args)==0 and not writes
  args.confirm=True;assert m.upload(rpc,args)==0 and len(writes)==1
  assert m.upload(rpc,args)==0 and len(writes)==1
  args.project_id=9
  try:m.upload(rpc,args);raise AssertionError('wrong project allowed')
  except RuntimeError:pass
 assert len(writes)==1
 try:m.endpoint('http://example.test/mcp.php');raise AssertionError('HTTP allowed')
 except ValueError:pass
print('Host adapter: exact byte upload, preview, duplicate detection, wrong project/date guard, HTTPS passed')
