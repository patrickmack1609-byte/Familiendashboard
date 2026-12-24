#!/usr/bin/env python3
"""Nimmt die Demodaten für die Klick-Demo (website/demo/) vom lokalen Demo-Server auf.

Voraussetzung: App (Stand main) nach ergaenzen.py mit Demo-Datenbank (Kathrin, Herbert, Lena, Adrian) läuft lokal:
    php -S 127.0.0.1:8080 -t public backend/dev-router.php
Aufruf: python3 aufnehmen.py http://127.0.0.1:8080 ../../../website/demo/app
Schreibt demo-daten.js (window.DEMO_DATEN) und die Beleg-/Excel-Dateien nach dateien/.
"""
import json, sys, os, datetime, http.cookiejar, urllib.request

BASE, OUT = sys.argv[1].rstrip('/'), sys.argv[2]
jar = http.cookiejar.CookieJar()
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def call(path, method='GET', body=None, raw=False):
    req = urllib.request.Request(BASE + '/api' + path, method=method,
                                 data=json.dumps(body).encode() if body is not None else None,
                                 headers={'Content-Type': 'application/json'})
    with op.open(req) as r:
        data = r.read()
        return data if raw else json.loads(data)

call('/auth/login', 'POST', {'password': 'familie-demo'})
call('/auth/profile', 'POST', {'profile_id': 1, 'pin': '1234', 'remember': True})

d = {}
today = datetime.date.fromisoformat(call('/meals?days=1')['today'])
d['today'] = today.isoformat()
d['profiles'] = call('/profiles')

def windows():
    start = today - datetime.timedelta(days=70)
    while start < today + datetime.timedelta(days=125):
        yield start.isoformat()
        start += datetime.timedelta(days=31)

events = {}
for f in windows():
    for e in call(f'/calendar?from={f}&days=31'):
        if not e['id'].startswith('bday-'):
            events[e['id']] = e
d['events'] = sorted(events.values(), key=lambda e: e['start'])

meals = {}
for f in windows():
    for m in call(f'/meals?from={f}&days=31')['meals']:
        meals[m['id']] = m
d['meals'] = sorted(meals.values(), key=lambda m: (m['day'], m['slot'] == 'abend', m['id']))

d['lists'] = [call(f"/lists/{l['id']}") for l in call('/lists')]
wishes = {}
for s in ('open', 'accepted', 'declined'):
    for w in call(f'/wishes?status={s}'):
        wishes[w['id']] = w
d['wishes'] = sorted(wishes.values(), key=lambda w: -w['id'])

d['budget_categories'] = call('/budget/categories')
expenses = {}
m = today.replace(day=1)
for _ in range(14):
    for e in call(f'/budget/expenses?month={m:%Y-%m}'):
        expenses[e['id']] = e
    m = (m - datetime.timedelta(days=1)).replace(day=1)
d['expenses'] = sorted(expenses.values(), key=lambda e: (e['spent_on'], e['id']), reverse=True)
d['receipts'] = call('/receipts')
d['purchases'] = {k: call(f'/purchases/{k}') for k in ('stats', 'suggestions', 'kid-favorites')}

# KiTa-Speiseplan (Tage aus der Demo-Datenbank, siehe ergaenzen.py)
kita = {'children': [], 'days': {}}
for f in windows():
    k = call(f'/kita?from={f}&days=31&parser=1')
    kita['children'] = k['children']
    for x in k['days']:
        kita['days'][(x['profile_id'], x['day'])] = x
d['kita'] = {'children': kita['children'], 'days': sorted(kita['days'].values(), key=lambda x: (x['day'], x['profile_id']))}

d['planning'] = {}
for y in range(today.year - 1, today.year + 2):
    for spread in ('', '&spread=1'):
        d['planning'][f'{y}{spread}'] = call(f'/planning?year={y}{spread}')
d['planning_categories'] = call('/planning/categories')
d['planning_exports'] = {str(y): call(f'/planning/exports?year={y}') for y in range(today.year - 1, today.year + 2)}
d['payslips'] = {str(y): call(f'/planning/payslips?year={y}') for y in range(today.year - 1, today.year + 2)}

os.makedirs(f'{OUT}/dateien', exist_ok=True)
for r in d['receipts']['receipts']:
    open(f"{OUT}/dateien/beleg-{r['id']}.pdf", 'wb').write(call(f"/receipts/{r['id']}/image", raw=True))
for ex in {e['id']: e for y in d['planning_exports'].values() for e in y['exports']}.values():
    open(f"{OUT}/dateien/abschluss-{ex['id']}.xlsx", 'wb').write(call(f"/planning/exports/{ex['id']}/file", raw=True))

text = json.dumps(d, ensure_ascii=False, separators=(',', ':'))
for bad in ('Patrick', 'Anika', 'Frieda', 'Valeria', 'Mack', 'Landshut'):
    assert bad not in text, f'Echter Name in den Demodaten: {bad}'
open(f'{OUT}/demo-daten.js', 'w', encoding='utf-8').write(
    '// Demodaten für die Klick-Demo (erfundene Familie), aufgenommen mit tools/website/demo/aufnehmen.py\nwindow.DEMO_DATEN = ' + text + ';\n')
print('ok', len(text), 'Zeichen,', len(d['events']), 'Termine,', len(d['meals']), 'Essen,', len(d['expenses']), 'Ausgaben')
