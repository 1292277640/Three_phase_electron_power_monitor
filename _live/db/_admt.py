#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""管理员操作流程测试：错误密码 / 信息编辑 / 归属变更生效（临时脚本）"""
import json
import re
import urllib.error
import urllib.parse
import urllib.request
import http.cookiejar

BASE = 'http://192.168.188.8/powermon/'
DEV = '864269079781700'


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def session():
    cj = http.cookiejar.CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj), NoRedirect())


def login(user, pw):
    op = session()
    try:
        r = op.open(urllib.request.Request(BASE + 'login.php',
                   data=urllib.parse.urlencode({'username': user, 'password': pw}).encode()), timeout=10)
        return op, r.status, r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return op, e.code, e.read().decode('utf-8', 'replace')


def get(op, path):
    try:
        r = op.open(BASE + path, timeout=10)
        return r.status, r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace')


def post(op, path, fields):
    try:
        r = op.open(urllib.request.Request(BASE + path, data=urllib.parse.urlencode(fields).encode()), timeout=10)
        return r.status, r.headers.get('Location', ''), r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.headers.get('Location', ''), e.read().decode('utf-8', 'replace')


# 1) 错误密码
opb = session()
s, _, body = post(opb, 'login.php', {'username': 'admin', 'password': 'wrong'})
print('[错误密码] POST ->', s, '| 提示错误:', '用户名或密码错误' in body, '| 未跳转:', 'Location' not in body)

# 2) 管理员：?all=1 应能看到未接电表的设备，且带基本信息字段
opa, s, body = login('admin', 'Power@2026')
print('[管理员登录] ->', s)
s, body = get(opa, 'api/data.php?action=latest&all=1')
j = json.loads(body)
d = j['devices'][0] if j['devices'] else {}
print('[管理员 all=1] 设备数:', len(j['devices']), '| 字段 model/sn/owner_name:',
      'model' in d, 'sn' in d, d.get('owner_name'))

# 3) 取 CSRF 令牌，编辑电表信息
s, page = get(opa, 'admin.php')
m = re.search(r'name="csrf" value="([0-9a-f]+)"', page)
token = m.group(1)
print('[admin.php] CSRF 令牌:', token[:12] + '...')

s, loc, body = post(opa, 'admin.php', {
    'csrf': token, 'op': 'save_device', 'device_id': DEV,
    'name': '1#配电房三相电表', 'location': 'A区配电室', 'model': 'DTSD1352',
    'sn': 'SN20260901001', 'ct_ratio': '400/5', 'install_date': '2026-09-01',
    'remark': '主线进线计量', 'owner_id': '2',
})
print('[保存电表信息] ->', s, '跳转:', loc)

s, body = get(opa, 'api/data.php?action=latest&all=1')
d = [x for x in json.loads(body)['devices'] if x['device_id'] == DEV][0]
print('   库中 info ->', d['name'], '|', d['location'], '|', d['model'], '|', d['sn'],
      '|', d['ct_ratio'], '|', d['install_date'], '| 归属:', d['owner_name'], '|', d['remark'])

# 4) 归属改成 owner2，验证两侧可见性
s, page = get(opa, 'admin.php')
token = re.search(r'name="csrf" value="([0-9a-f]+)"', page).group(1)
post(opa, 'admin.php', {'csrf': token, 'op': 'save_device', 'device_id': DEV,
                        'name': d['name'], 'location': d['location'], 'model': d['model'],
                        'sn': d['sn'], 'ct_ratio': d['ct_ratio'], 'install_date': d['install_date'],
                        'remark': d['remark'], 'owner_id': '3'})
o1, _, _ = login('owner1', 'Owner@2026')
o2, _, _ = login('owner2', 'Owner@2026')
print('[改归属→业主B] 业主A设备数:', len(json.loads(get(o1, 'api/data.php?action=latest')[1])['devices']),
      '| 业主B设备数:', len(json.loads(get(o2, 'api/data.php?action=latest')[1])['devices']))
s, body = get(o2, 'api/data.php?action=history&device=' + DEV + '&minutes=60')
print('   业主B 查该表历史 ->', s, 'ok=', json.loads(body).get('ok'))

# 5) 改回 owner1
post(opa, 'admin.php', {'csrf': token, 'op': 'save_device', 'device_id': DEV,
                        'name': d['name'], 'location': d['location'], 'model': d['model'],
                        'sn': d['sn'], 'ct_ratio': d['ct_ratio'], 'install_date': d['install_date'],
                        'remark': d['remark'], 'owner_id': '2'})
print('[改回业主A] 业主A设备数:', len(json.loads(get(o1, 'api/data.php?action=latest')[1])['devices']),
      '| 业主B设备数:', len(json.loads(get(o2, 'api/data.php?action=latest')[1])['devices']))

# 6) 新增业主账号 + 停用测试
s, page = get(opa, 'admin.php')
token = re.search(r'name="csrf" value="([0-9a-f]+)"', page).group(1)
s, loc, body = post(opa, 'admin.php', {'csrf': token, 'op': 'add_user', 'username': 'owner3test',
                                       'display_name': '测试业主C', 'password': 'Test@2026', 'role': 'owner'})
print('[新增账号] ->', s, loc)
o3, s2, _ = login('owner3test', 'Test@2026')
print('   新账号登录 ->', s2, '| 设备数:', len(json.loads(get(o3, 'api/data.php?action=latest')[1])['devices']))
