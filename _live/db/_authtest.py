#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""powermon 权限控制回归测试（临时脚本，不属于交付物）"""
import json
import urllib.error
import urllib.parse
import urllib.request
import http.cookiejar

BASE = 'http://192.168.188.8/powermon/'


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def session():
    cj = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj), NoRedirect())


def get(op, path):
    try:
        r = op.open(BASE + path, timeout=10)
        return r.status, r.headers.get('Location', ''), r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.headers.get('Location', ''), e.read().decode('utf-8', 'replace')


def login(user, pw):
    op = session()
    data = urllib.parse.urlencode({'username': user, 'password': pw}).encode()
    try:
        r = op.open(urllib.request.Request(BASE + 'login.php', data=data), timeout=10)
        return op, r.status, r.headers.get('Location', '')
    except urllib.error.HTTPError as e:
        return op, e.code, e.headers.get('Location', '')


op0 = session()
s, loc, body = get(op0, 'index.php')
print('[未登录] index.php        ->', s, ('跳转 ' + loc) if loc else body[:60].replace('\n', ' '))
s, _, body = get(op0, 'api/data.php?action=latest')
print('[未登录] api latest       ->', s, body[:80])

opa, s, loc = login('admin', 'Power@2026')
print('[管理员登录]              ->', s, loc)
s, _, body = get(opa, 'api/data.php?action=latest')
j = json.loads(body)
d0 = j['devices'][0] if j['devices'] else {}
print('[管理员] latest 设备数    ->', len(j['devices']), '| 归属业主:', d0.get('owner_name'),
      '| 型号字段:', 'model' in d0)
s, _, body = get(opa, 'api/data.php?action=dbstats')
print('[管理员] dbstats          ->', s, 'ok=', json.loads(body).get('ok'))
s, _, body = get(opa, 'admin.php')
print('[管理员] admin.php        ->', s, '| 是管理页:', '电表管理后台' in body)

o1, s, loc = login('owner1', 'Owner@2026')
print('[业主A登录]               ->', s, loc)
s, _, body = get(o1, 'api/data.php?action=latest')
j = json.loads(body)
print('[业主A] latest 设备数     ->', len(j['devices']), [d['device_id'] for d in j['devices']])
s, _, body = get(o1, 'api/data.php?action=history&device=864269079781700&minutes=60')
print('[业主A] 查自己电表历史    ->', s, 'ok=', json.loads(body).get('ok'))
s, _, body = get(o1, 'api/data.php?action=dbstats')
print('[业主A] dbstats（应禁）   ->', s, body[:60])
s, _, body = get(o1, 'admin.php')
print('[业主A] admin.php（应禁） ->', s, body[:40])

o2, s, loc = login('owner2', 'Owner@2026')
print('[业主B登录]               ->', s, loc)
s, _, body = get(o2, 'api/data.php?action=latest')
j = json.loads(body)
print('[业主B] latest 设备数     ->', len(j['devices']), '（应为 0）')
for act in ['history&minutes=60', 'daily', 'daily_peaks']:
    s, _, body = get(o2, 'api/data.php?action=' + act + '&device=864269079781700')
    print('[业主B] 越权 %-22s ->' % act, s, body[:60])

opx = session()
try:
    opx.open(urllib.request.Request(BASE + 'login.php',
             data=urllib.parse.urlencode({'username': 'admin', 'password': 'wrong'}).encode()), timeout=10)
    r = opx.open(BASE + 'login.php', timeout=10)
    print('[错误密码]                -> 页面提示:', '用户名或密码错误' in r.read().decode())
except urllib.error.HTTPError as e:
    print('[错误密码]                ->', e.code)
