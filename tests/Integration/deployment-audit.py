#!/usr/bin/env python3
"""Isolated deployment fixture; only synthetic sessions and credentials."""
import json
import sys
import time
import http.client
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import Request, urlopen
from urllib.parse import urlsplit

base, root, mode = sys.argv[1:]
root=Path(root)
token=(root/'api-token').read_text().strip()
headers={'Authorization':'Bearer '+token,'Content-Type':'application/json','X-Trace-Id':'deployment-probe'}
def call(method,path,data=None,*,auth=True,expected=200,paced=True,extra=None,raw=None):
    if paced: time.sleep(.115)
    h=dict(headers)
    if not auth:h.pop('Authorization')
    if extra:h.update(extra)
    req=Request(base+path,data=raw if raw is not None else None if data is None else json.dumps(data).encode(),headers=h,method=method)
    try:r=urlopen(req,timeout=8)
    except HTTPError as e:r=e
    with r:
        payload=r.read()
        assert r.status in ([expected] if isinstance(expected,int) else expected),(method,r.status,expected)
        for k,v in [('X-Content-Type-Options','nosniff'),('X-Frame-Options','DENY'),('Cache-Control','no-store')]:
            assert r.headers.get(k)==v,(r.status,k,r.headers.get(k))
        assert "default-src 'none'" in r.headers.get('Content-Security-Policy',''),r.status
        if r.headers.get_content_type()=='application/json':
            b=json.loads(payload)
            t=r.headers.get('X-Trace-Id')
            if 'error' in b:
                assert b['error']['details']['trace_id']==t and b['error']['details']['http']==r.status
            elif 'trace_id' in b:assert b['trace_id']==t
            return r.status,b
        return r.status,None
def assert_metrics_hidden():
    for path in ['/internal/metrics','/%69nternal/metrics','/internal/%6detrics']:
        for auth in [False, True]:
            call('GET',path,auth=auth,expected=404)

if mode=='seed':
    assert call('GET','/healthz',auth=False)[1]['status']=='ok'
    for path in ['/','/demo.js','/demo.css','/index.html']:
        call('GET',path,auth=False,expected=404)
    assert call('POST','/execkernel/session/start',{'flow':'demo-flow'},auth=False,expected=401)[1]['error']['code']=='EK-API-003'
    assert call('POST','/execkernel/session/start',{'flow':'demo-flow'},expected=401,extra={'Authorization':'Bearer synthetic-wrong'})[1]['error']['code']=='EK-API-003'
    assert_metrics_hidden()
    for path in ['/deploy/runtime.php','/vendor/autoload.php','/composer.lock','/.env','/database/migrations/001_create_execkernel_sessions.sql']:
        call('GET',path,expected=404)
    assert call('POST','/execkernel/graph/inspect',{'flow':'unknown-fixture'},expected=404)[1]['error']['code']=='EK-API-004'
    for trace in ['invalid trace', 'a'*129, 'one,two']:
        _,b=call('POST','/execkernel/graph/inspect',{'flow':'demo-flow'},extra={'X-Trace-Id':trace})
        assert len(b['trace_id'])==32 and b['trace_id']!=trace
    # A true duplicate header through Nginx/FastCGI must not be reflected as an ambiguous value.
    u=urlsplit(base);c=http.client.HTTPConnection(u.hostname,u.port,timeout=8)
    raw=b'{"flow":"demo-flow"}'; c.putrequest('POST','/execkernel/graph/inspect')
    c.putheader('Authorization','Bearer '+token);c.putheader('Content-Type','application/json')
    c.putheader('X-Trace-Id','first');c.putheader('X-Trace-Id','second');c.putheader('Content-Length',str(len(raw)));c.endheaders(raw)
    r=c.getresponse();b=json.loads(r.read());assert r.status==200
    t=r.getheader('X-Trace-Id'); assert len(t)==32 and b['trace_id']==t and t not in ('first','second');c.close()
    assert call('POST','/execkernel/session/start',raw=b'x'*(129*1024),expected=413)[1]['error']['code']=='EK-INPUT-400'
    _,b=call('POST','/execkernel/session/start',{'flow':'demo-flow','context':{'v':1.0,'marker':'fixture-private-context'}})
    assert type(b['state']['context']['v']) is float
    (root/'state.json').write_text(json.dumps({'id':b['session_id'],'state':b['state']}))
    print('Ingress: auth/hidden files/security headers/trace validation/413 and typed start PASS')
elif mode in ('demo-on','demo-off'):
    expected=200 if mode=='demo-on' else 404
    assert call('GET','/healthz',auth=False)[1]['status']=='ok'
    for path in ['/','/demo.js','/demo.css']:
        call('GET',path,auth=False,expected=expected)
    assert_metrics_hidden()
    for path in ['/index.html','/deploy/runtime.php','/public/index.php','/src/Http/app_demo.php']:
        call('GET',path,auth=False,expected=404)
    assert call('POST','/execkernel/session/start',{'flow':'demo-flow'},auth=False,expected=401)[1]['error']['code']=='EK-API-003'
    saved=json.loads((root/'state.json').read_text())
    _,body=call('POST','/execkernel/session/resume',{'session_id':saved['id']})
    assert body['state']==saved['state'] and type(body['state']['context']['v']) is float
    print('Browser demo '+mode+': routes, authorization, health and unchanged persisted session PASS')
elif mode=='recover':
    assert call('GET','/healthz',auth=False)[1]['status']=='ok'
    saved=json.loads((root/'state.json').read_text())
    sid=saved['id']; _,r=call('POST','/execkernel/session/resume',{'session_id':sid})
    assert r['state']==saved['state'] and type(r['state']['context']['v']) is float
    _,r=call('POST','/execkernel/session/next',{'session_id':sid,'edge_id':10})
    assert r['state']['current_node']==2 and type(r['state']['context']['v']) is float
    assert call('GET','/execkernel/sessions/'+sid+'/status')[1]['node_status']=='terminal'
    for _ in range(2): assert call('DELETE','/execkernel/session/'+sid)[1]['deleted'] is True
    assert call('POST','/execkernel/session/resume',{'session_id':sid},expected=404)[1]['error']['code']=='EK-SESSION-001'
    print('Restart: exact typed state recovered, transition/status/idempotent delete PASS')
elif mode=='unavailable':
    s,b=call('GET','/healthz',auth=False,expected=503)
    assert b['error']['code']=='EK-ENGINE-500'
    print('Unavailable backend or ledger: safe correlated JSON 503 PASS')
elif mode=='rate':
    blocked=0
    for _ in range(90):
        status,b=call('POST','/execkernel/graph/inspect',{'flow':'demo-flow'},auth=False,expected=[401,429],paced=False)
        if status==429:
            assert b['error']['code']=='EK-RATE-429'
            blocked+=1
    assert blocked>0
    print('Ingress burst: 429 observed with security headers and matching correlation PASS')
else:raise ValueError(mode)
