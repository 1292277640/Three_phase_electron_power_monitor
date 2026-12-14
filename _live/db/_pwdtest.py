# -*- coding: utf-8 -*-
"""powermon 自助改密功能回归测试（测试后恢复原密码）"""
import re, sys, urllib.error, urllib.parse, urllib.request, http.cookiejar

BASE = 'http://192.168.188.8/powermon/'
OK = FAIL = 0

def check(name, cond, extra=''):
    global OK, FAIL
    if cond:
        OK += 1; print('  PASS  %-40s %s' % (name, extra))
    else:
        FAIL += 1; print('  FAIL  %-40s %s' % (name, extra))

class NR(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, h, newurl):
        return None

def sess():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NR())

def raw(op, url, data=None):
    req = urllib.request.Request(url, data=data)
    try:
        r = op.open(req, timeout=12)
        return r.status, r.headers.get('Location', ''), r.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as e:
        return e.code, e.headers.get('Location', ''), e.read().decode('utf-8', 'replace')

def login(u, p, to='index.php'):
    op = sess()
    s, loc, _ = raw(op, BASE + 'login.php',
                    urllib.parse.urlencode({'username': u, 'password': p, 'to': to}).encode())
    return op, s, loc

def csrf_of(html):
    m = re.search(r'name="csrf" value="([^"]+)"', html)
    return m.group(1) if m else ''

def chpwd(op, old, new, confirm):
    _, _, page = raw(op, BASE + 'profile.php')
    tok = csrf_of(page)
    data = urllib.parse.urlencode({'csrf': tok, 'old_password': old,
                                   'new_password': new, 'confirm_password': confirm}).encode()
    return raw(op, BASE + 'profile.php', data)

print('== 1) 未登录访问 ==')
op0 = sess()
s, loc, _ = raw(op0, BASE + 'profile.php')
check('未登录 profile.php 跳登录', s == 302 and 'login.php' in loc, '-> %s %s' % (s, loc))

print('== 2) owner1 改密分支校验 ==')
o1, s, loc = login('owner1', 'Owner@2026')
check('owner1 登录成功', s == 302, '-> %s %s' % (s, loc))
s, _, page = raw(o1, BASE + 'profile.php')
check('登录后 profile.php 200', s == 200 and '修改密码' in page, '-> %s' % s)
check('页面显示当前账号', 'owner1' in page)

s, _, page = chpwd(o1, 'wrongold', 'TempPass@2026', 'TempPass@2026')
check('当前密码错误被拒', '当前密码不正确' in page)
s, _, page = chpwd(o1, 'Owner@2026', '12345', '12345')
check('新密码过短被拒', '新密码至少 6 位' in page)
s, _, page = chpwd(o1, 'Owner@2026', 'TempPass@2026', 'TempPass@999')
check('两次不一致被拒', '两次输入的新密码不一致' in page)
s, _, page = chpwd(o1, 'Owner@2026', 'Owner@2026', 'Owner@2026')
check('新旧密码相同被拒', '新密码不能与当前密码相同' in page)
s, _, page = chpwd(o1, 'Owner@2026', 'TempPass@2026', 'TempPass@2026')
check('改密成功', '密码修改成功' in page)

print('== 3) 改密后登录验证 ==')
_, s, loc = login('owner1', 'Owner@2026')
check('旧密码已失效', s == 200 and not loc, '-> %s %s' % (s, loc or '-'))
_, s, loc = login('owner1', 'TempPass@2026')
check('新密码可登录', s == 302, '-> %s %s' % (s, loc))

print('== 4) 恢复原密码 ==')
o1b, s, loc = login('owner1', 'TempPass@2026')
s, _, page = chpwd(o1b, 'TempPass@2026', 'Owner@2026', 'Owner@2026')
check('已改回原密码', '密码修改成功' in page)
_, s, loc = login('owner1', 'Owner@2026')
check('原密码恢复可用', s == 302, '-> %s %s' % (s, loc))

print('== 5) 管理员改密页与入口 ==')
oa, s, loc = login('admin', 'Power@2026')
check('admin 登录成功', s == 302, '-> %s %s' % (s, loc))
s, _, page = raw(oa, BASE + 'profile.php')
check('admin 可打开改密页', s == 200 and '系统管理员' in page, '-> %s' % s)
s, _, page = chpwd(oa, 'nope', 'x', 'y')
check('admin 错误密码也被拒', '当前密码不正确' in page)
_, _, idx = raw(oa, BASE + 'index.php')
check('大屏有改密入口', 'profile.php' in idx and '修改密码' in idx)
_, _, adm = raw(oa, BASE + 'admin.php')
check('管理后台有改密入口', 'profile.php' in adm)

print('\n==== PASS %d / FAIL %d ====' % (OK, FAIL))
sys.exit(0 if FAIL == 0 else 1)
