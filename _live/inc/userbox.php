<?php
/**
 * 顶栏用户菜单：鼠标悬停 / 点击用户名，弹出「修改密码 / 退出登录」
 * 移植自 ess2 的 inc/header.php（um-* 组件），配色适配 powermon 深色主题。
 *
 * 用法：在各页面 <header> 中 <?php require __DIR__ . '/inc/userbox.php'; ?>
 * 依赖：inc/auth.php（$user 或 current_user()）
 */
$u = isset($user) && $user ? $user : current_user();
if (!$u) {
    return;
}
$uName = $u['display_name'] !== '' ? $u['display_name'] : $u['username'];
$uRole = ($u['role'] === 'admin') ? '管理员' : '业主';
$uInitial = '';
if (preg_match('/^./u', $uName, $m)) {
    $uInitial = $m[0];
}
$uOnProfile = (basename($_SERVER['PHP_SELF']) === 'profile.php') ? ' on' : '';
?>
<style>
  /* 顶栏用户菜单（悬停/点击用户名弹出「修改密码 / 退出登录」） */
  .usermenu { position: relative; }
  .um-trigger {
    display: flex; align-items: center; gap: 8px; cursor: pointer;
    background: rgba(255,255,255,.06); border: 1px solid var(--line, #22345c);
    color: var(--txt, #d7e3f7); font-family: inherit; font-size: 13px; line-height: 1;
    padding: 6px 12px 6px 6px; border-radius: 999px;
    transition: background .15s, border-color .15s;
  }
  .usermenu.open .um-trigger,
  .um-trigger:hover { background: rgba(77,159,255,.18); border-color: var(--blue, #4d9fff); color: #fff; }
  .um-trigger.on { background: rgba(47,111,221,.4); border-color: var(--blue, #4d9fff); color: #fff; }
  .um-avatar {
    width: 24px; height: 24px; border-radius: 50%; flex: 0 0 24px;
    background: linear-gradient(135deg,#3572d8,#2453a8); color: #fff;
    font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center;
  }
  .um-name { max-width: 110px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .um-caret {
    width: 0; height: 0; border-left: 4px solid transparent; border-right: 4px solid transparent;
    border-top: 5px solid var(--blue, #4d9fff); transition: transform .18s;
  }
  .usermenu.open .um-caret { transform: rotate(180deg); }

  .um-panel {
    position: absolute; right: 0; top: calc(100% + 10px); z-index: 300;
    min-width: 196px; background: var(--panel, #131e35); border: 1px solid var(--line, #22345c);
    border-radius: 10px; box-shadow: 0 14px 38px rgba(0,0,0,.55), 0 2px 8px rgba(0,0,0,.4);
    padding: 6px; opacity: 0; visibility: hidden; transform: translateY(-6px);
    transition: opacity .16s, transform .16s, visibility .16s;
  }
  .usermenu.open .um-panel { opacity: 1; visibility: visible; transform: translateY(0); }
  /* 悬停桥梁：面板与触发器之间的空隙不触发 mouseleave */
  .um-panel::before {
    content: ""; position: absolute; left: 0; right: 0; top: -10px; height: 10px;
  }
  .um-head { padding: 8px 10px 10px; border-bottom: 1px solid var(--line, #22345c); margin-bottom: 5px; }
  .um-head-name { font-size: 14px; font-weight: 700; color: var(--txt, #d7e3f7); }
  .um-head-sub { font-size: 12px; color: var(--sub, #7f93b8); margin-top: 2px; }
  .um-item {
    display: flex; align-items: center; gap: 9px;
    padding: 9px 10px; border-radius: 7px; font-size: 13px;
    color: var(--txt, #d7e3f7); text-decoration: none; transition: background .12s, color .12s;
  }
  .um-item:hover { background: rgba(77,159,255,.16); text-decoration: none; color: #fff; }
  .um-item-danger { color: #ff9a9a; }
  .um-item-danger:hover { background: rgba(200,50,50,.28); color: #ffc9c9; }
  .um-ico { font-size: 14px; width: 16px; text-align: center; }
  @media (max-width: 620px) { .um-name { display: none; } .um-trigger { padding: 6px; } }
</style>
<div class="usermenu" id="userMenu">
  <button type="button" class="um-trigger<?php echo $uOnProfile; ?>"
          aria-haspopup="true" aria-expanded="false">
    <span class="um-avatar"><?php echo h($uInitial); ?></span>
    <span class="um-name"><?php echo h($uName); ?></span>
    <span class="um-caret"></span>
  </button>
  <div class="um-panel" role="menu">
    <div class="um-head">
      <div class="um-head-name"><?php echo h($uName); ?></div>
      <div class="um-head-sub"><?php echo h($uRole); ?> · <?php echo h($u['username']); ?></div>
    </div>
    <a class="um-item" href="profile.php" role="menuitem">
      <span class="um-ico">🔑</span><span>修改密码</span>
    </a>
    <a class="um-item um-item-danger" href="logout.php" role="menuitem">
      <span class="um-ico">⏻</span><span>退出登录</span>
    </a>
  </div>
</div>
<script>
(function () {
  var box = document.getElementById('userMenu');
  if (!box) { return; }
  var btn = box.querySelector('.um-trigger');
  var timer = null;

  function open() {
    if (timer) { clearTimeout(timer); timer = null; }
    box.classList.add('open');
    btn.setAttribute('aria-expanded', 'true');
  }
  function close() {
    box.classList.remove('open');
    btn.setAttribute('aria-expanded', 'false');
  }
  function delayClose() {
    if (timer) { clearTimeout(timer); }
    timer = setTimeout(close, 240);   // 给鼠标留出从触发器移到面板的时间
  }

  box.addEventListener('mouseenter', open);
  box.addEventListener('mouseleave', delayClose);
  btn.addEventListener('click', function (e) {
    e.preventDefault();
    if (box.classList.contains('open')) { close(); } else { open(); }
  });
  document.addEventListener('click', function (e) {
    if (!box.contains(e.target)) { close(); }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { close(); }
  });
})();
</script>
