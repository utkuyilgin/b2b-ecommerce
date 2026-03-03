#!/usr/bin/env python3
import json, sys
d = json.load(sys.stdin)
total = d['hits']['total']['value']
print(f'Toplam: {total} log\n')
print('Seviyeler:')
for b in d['aggregations']['by_level']['buckets']:
    bar = '█' * min(25, b['doc_count'] * 25 // max(1, total))
    print(f'  {b["key"]:<12} {b["doc_count"]:>5}  {bar}')
print('\nEn çok istek alan path\'ler:')
for b in d['aggregations']['by_path']['buckets']:
    print(f'  {b["key"]:<38} {b["doc_count"]:>5}')
