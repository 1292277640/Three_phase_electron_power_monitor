# -*- coding: utf-8 -*-
"""验证 powermon 顶栏用户悬停菜单（um-* 组件）"""
import re, sys, urllib.error, urllib.parse, urllib.request, http.cookiejar

BASE = 'http://192.168.188.8/powermon/'
OK = FAIL = 0
def check(name, cond, extra=''):
    global OK, FAIL
    if cond: OK += 1; print('  PASS  %-42s %s' % (name, extra))
    else:    FAIL += 1; print('  FAIL  %-42s %s' % (name, extra))

class NR(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, h, newurl): return None
def sess(): return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NR())
def raw(op, url, data=None):
    try:
        r = op.open(urllib.request.Request(url, data=data), timeout=12)
        return r.status, r.headers.get('Location',''), r.read().decode('utf-8','replace')
    except urllib.error.HTTPError as e:
        return e.code, e.headers.get('Location',''), e.read().decode('utf-8','replace')
def login(u, p):
    op = sess()
    raw(op, BASE+'login.php', urllib.parse.urlencode({'username':u,'password':p}).encode())
    return op

def menu_ok(html, who):
    """检查用户菜单结构与内容"""
    parts = {
        'id="userMenu"':       'id="userMenu"' in html,
        'um-trigger':          'class="um-trigger' in html,
        'um-avatar':           'um-avatar' in html,
        'um-caret':            'um-caret' in html,
        'um-panel':            'class="um-panel"' in html,
        'um-head(名字+角色)':   who in html,
        '修改密码项':           'href="profile.php"' in html and '修改密码' in html,
        '退出登录项':           'href="logout.php"' in html and '退出登录' in html,
        '悬停JS(mouseenter)':   "addEventListener('mouseenter'" in html,
        '延迟关闭240ms':        'setTimeout(close, 240)' in html,
        'Esc关闭':              "e.key === 'Escape'" in html,
        '旧平铺退出按钮已移除':   '>退出</a>' not in html,
    }
    return parts

print('== 1) 未登录 / 敏感文件 ==')
op0 = sess()
s, loc, _ = raw(op0, BASE+'index.php');   check('未登录 index.php 跳登录', s==302 and 'login.php' in loc)
s, _, _   = raw(op0, BASE+'inc/userbox.php'); check('inc/userbox.php Web 访问被拒', s==403, '-> %s' % s)

print('== 2) 管理员三页 ==')
oa = login('admin', 'Power@2026')
for page in ['index.php', 'admin.php', 'profile.php']:
    s, _, html = raw(oa, BASE+page)
    r = menu_ok(html, '系统管理员')
    bad = [k for k, v in r.items() if not v]
    check('admin %-12s -> %s' % (page, s), s == 200 and not bad, ('缺失: '+', '.join(bad)) if bad else '')

print('== 3) 业主两页 ==')
o1 = login('owner1', 'Owner@2026')
for page in ['index.php', 'profile.php']:
    s, _, html = raw(o1, BASE+page)
    r = menu_ok(html, '业主A')
    bad = [k for k, v in r.items() if not v]
    check('owner1 %-11s -> %s' % (page, s), s == 200 and not bad, ('缺失: '+', '.join(bad)) if bad else '')
s, _, html = raw(o1, BASE+'index.php')
check('业主菜单含角色文本「业主 · owner1」', '业主 · owner1' in html)
check('业主无管理按钮（仍隔离）', 'id="btnArchive"' not in html)

print('== 4) 菜单项可用性 ==')
s, _, _ = raw(oa, BASE+'profile.php'); check('点「修改密码」页可达', s == 200)
s, loc, _ = raw(oa, BASE+'logout.php'); check('点「退出登录」跳登录页', s == 302 and 'login.php' in loc, '-> %s %s' % (s, loc))

print('\n==== PASS %d / FAIL %d ====' % (OK, FAIL))
sys.exit(0 if FAIL == 0 else 1)
