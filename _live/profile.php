<?php
/**
 * 个人中心：当前登录用户修改自己的密码（管理员 / 业主均可）
 * 与 ess2 的 profile.php 功能对齐。
 */
require_once __DIR__ . '/inc/auth.php';
date_default_timezone_set('Asia/Shanghai');

$user = require_login();
$pdo  = db();
$msg  = '';
$err  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $old     = (string)($_POST['old_password'] ?? '');
    $new     = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');

    try {
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute(array((int)$user['id']));
        $row = $st->fetch();

        if (!$row || !password_verify($old, $row['password_hash'])) {
            throw new RuntimeException('当前密码不正确');
        } elseif (strlen($new) < 6) {
            throw new RuntimeException('新密码至少 6 位');
        } elseif ($new !== $confirm) {
            throw new RuntimeException('两次输入的新密码不一致');
        } elseif ($new === $old) {
            throw new RuntimeException('新密码不能与当前密码相同');
        }
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute(array(password_hash($new, PASSWORD_DEFAULT), (int)$user['id']));
        $msg = '密码修改成功，下次登录请使用新密码。';
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

$roleTxt = $user['role'] === 'admin' ? '管理员' : '业主';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>个人中心 · 修改密码</title>
<link rel="icon" href="data:,">
<style>
  :root {
    --bg: #0d1526; --panel: #131e35; --panel2: #182643; --line: #22345c;
    --txt: #d7e3f7; --sub: #7f93b8; --blue: #4d9fff;
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { background: var(--bg); color: var(--txt); min-height: 100vh;
         font-family: "Microsoft YaHei", "PingFang SC", "Segoe UI", sans-serif; }
  header { display: flex; align-items: center; gap: 14px; padding: 14px 22px; flex-wrap: wrap;
           background: linear-gradient(90deg,#101b32,#16244a 60%,#101b32); border-bottom: 1px solid var(--line); }
  header h1 { font-size: 18px; letter-spacing: 1px; }
  header .who { font-size: 13px; color: var(--sub); }
  .spacer { flex: 1; }
  a.btn { text-decoration: none; font-size: 13px; padding: 6px 14px; border-radius: 7px;
          background: var(--panel2); border: 1px solid var(--line); color: var(--txt); }
  a.btn:hover { border-color: #3572d8; }
  main { padding: 16px 22px 40px; max-width: 1500px; margin: 0 auto; }
  .alert { margin: 12px 0; padding: 10px 14px; border-radius: 8px; font-size: 14px; }
  .alert.ok { background: #12301f; border: 1px solid #2c6b45; color: #8fe3b4; }
  .alert.err { background: #3a1a1c; border: 1px solid #7a2e33; color: #ff9a9a; }
  .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 10px;
           padding: 18px 20px; max-width: 480px; }
  .who-row { font-size: 13px; color: var(--sub); margin-bottom: 16px; line-height: 1.9; }
  .who-row b { color: var(--txt); }
  label { display: block; font-size: 13px; color: #93a8cc; margin: 14px 0 6px; }
  input[type=password] { width: 100%; padding: 9px 12px; font-size: 14px;
          background: var(--panel2); border: 1px solid var(--line); border-radius: 8px; color: var(--txt); }
  input:focus { outline: none; border-color: #3572d8; }
  button.save { width: 100%; margin-top: 22px; padding: 11px; font-size: 15px; border: none;
          border-radius: 8px; background: linear-gradient(135deg, #2f6fdd, #2453a8);
          color: #fff; cursor: pointer; letter-spacing: 2px; }
  button.save:hover { filter: brightness(1.1); }
  .tip { font-size: 12px; color: var(--sub); line-height: 1.8; margin-top: 14px; }
</style>
</head>
<body>
<header>
  <h1>🔑 个人中心 · 修改密码</h1>
  <div class="spacer"></div>
  <a class="btn" href="index.php">← 返回监控大屏</a>
  <?php if (is_admin($user)): ?><a class="btn" href="admin.php">⚙ 电表管理</a><?php endif; ?>
  <?php require __DIR__ . '/inc/userbox.php'; ?>
</header>

<main>
  <?php if ($msg !== ''): ?><div class="alert ok"><?php echo h($msg); ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="alert err"><?php echo h($err); ?></div><?php endif; ?>

  <div class="panel">
    <div class="who-row">
      账号：<b><?php echo h($user['username']); ?></b>
      （<?php echo $roleTxt; ?>）<br>
      修改后当前登录仍然有效，下次登录请使用新密码。
    </div>
    <form method="post" autocomplete="off">
      <?php echo csrf_field(); ?>
      <label for="old_password">当前密码</label>
      <input type="password" id="old_password" name="old_password" required autofocus>

      <label for="new_password">新密码（至少 6 位）</label>
      <input type="password" id="new_password" name="new_password" minlength="6" required>

      <label for="confirm_password">确认新密码</label>
      <input type="password" id="confirm_password" name="confirm_password" minlength="6" required>

      <button class="save" type="submit">保存新密码</button>
    </form>
    <div class="tip">忘记密码且无法登录时，请联系管理员在「电表管理 → 用户管理」中重置。</div>
  </div>
</main>
</body>
</html>
