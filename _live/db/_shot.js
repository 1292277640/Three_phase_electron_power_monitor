// 用 Edge(msedge) 驱动，验证 powermon 顶栏用户悬停菜单的实际渲染与交互
const { chromium } = require('playwright-core');
const path = require('path');

const BASE = 'http://192.168.188.8/powermon/';
const OUT = 'C:/Users/admin.PHIAI-OFFICE/WorkBuddy/2026-09-19-16-07-32/powermon/_shots';

(async () => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  const ctx = await browser.newContext({ viewport: { width: 1600, height: 950 } });
  const page = await ctx.newPage();

  // 登录
  await page.goto(BASE + 'login.php', { waitUntil: 'domcontentloaded' });
  await page.fill('#username', 'admin');
  await page.fill('#password', 'Power@2026');
  await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle' }), page.click('button[type=submit]')]);
  console.log('登录后 URL:', page.url());

  // 菜单默认收起
  const collapsed = await page.evaluate(() => {
    const p = document.querySelector('#userMenu .um-panel');
    return p ? getComputedStyle(p).visibility : 'NO_PANEL';
  });
  console.log('未悬停时面板 visibility:', collapsed);
  await page.screenshot({ path: path.join(OUT, '1-dashboard.png') });

  // 悬停用户名
  await page.hover('#userMenu .um-trigger');
  await page.waitForTimeout(500);
  const opened = await page.evaluate(() => {
    const box = document.getElementById('userMenu');
    const p = box.querySelector('.um-panel');
    const items = Array.from(box.querySelectorAll('.um-item')).map(a => a.textContent.trim());
    return {
      openClass: box.classList.contains('open'),
      visibility: getComputedStyle(p).visibility,
      opacity: getComputedStyle(p).opacity,
      triggerBg: getComputedStyle(box.querySelector('.um-trigger')).backgroundColor,
      items: items,
      hrefs: Array.from(box.querySelectorAll('.um-item')).map(a => a.getAttribute('href')),
      headName: box.querySelector('.um-head-name').textContent.trim(),
      headSub: box.querySelector('.um-head-sub').textContent.trim(),
    };
  });
  console.log('悬停后面板:', JSON.stringify(opened, null, 2));

  // 裁剪头部区域截图（悬停态）
  await page.screenshot({ path: path.join(OUT, '2-hover-menu.png'), clip: { x: 900, y: 0, width: 700, height: 260 } });
  await page.screenshot({ path: path.join(OUT, '3-hover-full.png') });

  // 鼠标移开 → 自动收起
  await page.mouse.move(400, 500);
  await page.waitForTimeout(600);
  const closed = await page.evaluate(() => document.getElementById('userMenu').classList.contains('open'));
  console.log('移开鼠标后仍展开?', closed);

  // 管理后台 + 改密页
  await page.goto(BASE + 'admin.php', { waitUntil: 'networkidle' });
  await page.hover('#userMenu .um-trigger');
  await page.waitForTimeout(450);
  await page.screenshot({ path: path.join(OUT, '4-admin-hover.png'), clip: { x: 900, y: 0, width: 700, height: 260 } });
  await page.goto(BASE + 'profile.php', { waitUntil: 'networkidle' });
  await page.hover('#userMenu .um-trigger');
  await page.waitForTimeout(450);
  await page.screenshot({ path: path.join(OUT, '5-profile-hover.png') });

  await browser.close();
  console.log('DONE');
})().catch(e => { console.error('ERR', e.message); process.exit(1); });
