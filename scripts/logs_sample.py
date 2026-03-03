#!/usr/bin/env python3
import json, sys
d = json.load(sys.stdin)
print(f'Son {len(d["hits"]["hits"])} log:\n')
for hit in d['hits']['hits']:
    s = hit['_source']
    ts    = s.get('@timestamp', '')[:19]
    level = s.get('level', '?')
    msg   = s.get('message', '')
    ctx   = s.get('context', {})
    path  = ctx.get('path', '')   if isinstance(ctx, dict) else ''
    code  = ctx.get('status_code','') if isinstance(ctx, dict) else ''
    ms    = ctx.get('duration_ms','') if isinstance(ctx, dict) else ''
    print(f'  {ts}  [{level:<8}]  {path:<35}  HTTP {code}  {ms}ms')
