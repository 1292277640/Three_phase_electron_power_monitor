<?php
require_once __DIR__ . '/inc/auth.php';
date_default_timezone_set('Asia/Shanghai');

if (current_user()) {
    header('Location: index.php');
    exit;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        $err = '请输入用户名和密码';
    } else {
        try {
            $sess = attempt_login($username, $password);
        } catch (Throwable $e) {
            $sess = null;
            $err = '系统未初始化（缺少 users 表），请联系管理员';
        }
        if ($sess) {
            $to = (string)($_POST['to'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_\-]+\.php$/', $to)) {
                $to = 'index.php';
            }
            header('Location: ' . $to);
            exit;
        } elseif ($err === '') {
            $err = '用户名或密码错误';
            usleep(300000); // 轻微延时，抑制暴力枚举
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>登录 · 三相用电功率监控系统</title>
<link rel="icon" href="data:,">
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { min-height: 100vh; display: flex; align-items: center; justify-content: center;
         background: radial-gradient(1200px 600px at 50% -10%, #16264a 0%, #0d1526 60%);
         color: #d7e3f7; font-family: "Microsoft YaHei", "PingFang SC", "Segoe UI", sans-serif; }
  .card { width: min(400px, 92vw); background: #131e35; border: 1px solid #22345c;
          border-radius: 14px; padding: 30px 28px; box-shadow: 0 24px 60px rgba(0,0,0,.45); }
  h1 { font-size: 19px; letter-spacing: 1px; margin-bottom: 4px; }
  .sub { font-size: 12px; color: #7f93b8; margin-bottom: 22px; }
  label { display: block; font-size: 13px; color: #93a8cc; margin: 14px 0 6px; }
  input[type=text], input[type=password] { width: 100%; padding: 10px 12px; font-size: 14px;
          background: #182643; border: 1px solid #22345c; border-radius: 8px; color: #d7e3f7; }
  input:focus { outline: none; border-color: #3572d8; }
  button { width: 100%; margin-top: 22px; padding: 11px; font-size: 15px; border: none;
           border-radius: 8px; background: linear-gradient(135deg, #2f6fdd, #2453a8);
           color: #fff; cursor: pointer; letter-spacing: 2px; }
  button:hover { filter: brightness(1.1); }
  .err { margin-top: 16px; padding: 9px 12px; border-radius: 8px; font-size: 13px;
         background: #3a1a1c; border: 1px solid #7a2e33; color: #ff9a9a; }
  .foot { margin-top: 18px; font-size: 12px; color: #5f7398; line-height: 1.7; }
</style>
</head>
<body>
<form class="card" method="post" action="login.php">
  <h1>⚡ 三相用电功率监控</h1>
  <div class="sub">请登录后查看电表数据</div>

  <label for="username">用户名</label>
  <input type="text" id="username" name="username" autocomplete="username" autofocus
         value="<?php echo h($_POST['username'] ?? ''); ?>">

  <label for="password">密码</label>
  <input type="password" id="password" name="password" autocomplete="current-password">

  <?php if (isset($_GET['to'])): ?>
    <input type="hidden" name="to" value="<?php echo h($_GET['to']); ?>">
  <?php endif; ?>

  <button type="submit">登 录</button>
  <?php if ($err !== ''): ?><div class="err"><?php echo h($err); ?></div><?php endif; ?>

  <div class="foot">
    管理员可管理电表归属与基本信息；业主账号仅能查看自己名下的电表。<br>
    登录后可在右上角「🔑 修改密码」自行修改密码；忘记密码请联系管理员在「电表管理 → 用户管理」中重置。
  </div>
</form>
</body>
</html>
