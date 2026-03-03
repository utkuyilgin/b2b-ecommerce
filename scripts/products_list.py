#!/usr/bin/env python3
import json, sys
d = json.load(sys.stdin)
items = d.get('data', [])
total = d.get('meta', {}).get('total', len(items))
print(f'Toplam: {total} ürün\n')
for p in items:
    stock = p.get('stock', {})
    qty   = stock.get('available', '?') if isinstance(stock, dict) else '?'
    print(f'  [{p["sku"]:<12}] {p["name"]:<35}  {p["base_price"]:>8} TRY  Stok: {qty}')
