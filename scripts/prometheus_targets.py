#!/usr/bin/env python3
import json, sys
d = json.load(sys.stdin)
for t in d['data']['activeTargets']:
    icon = '✅ UP  ' if t['health'] == 'up' else '❌ DOWN'
    print(f'  [{icon}] {t["labels"]["job"]:<22} {t["scrapeUrl"]}')
    if t.get('lastError'):
        print(f'         ERROR: {t["lastError"]}')
