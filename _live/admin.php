<?php
/**
 * 管理员后台：电表管理（归属 + 基本信息）、用户管理
 * owner 角色访问 → 403
 */
require_once __DIR__ . '/inc/auth.php';
date_default_timezone_set('Asia/Shanghai');

$user = require_admin_page();
$pdo  = db();
$msg  = '';
$err  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $op = (string)($_POST['op'] ?? '');
    try {
        /* ---------- 电表基本信息 + 归属 ---------- */
        if ($op === 'save_device') {
            $deviceId = trim((string)($_POST['device_id'] ?? ''));
            if ($deviceId === '') {
                throw new RuntimeException('缺少设备编号');
            }
            $ownerId = (string)($_POST['owner_id'] ?? '');
            $ownerId = ($ownerId === '' || $ownerId === '0') ? null : (int)$ownerId;
            $install = trim((string)($_POST['install_date'] ?? ''));
            if ($install !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $install)) {
                $install = null;
            }
            $st = $pdo->prepare(
                'UPDATE devices SET name=?, location=?, model=?, sn=?, ct_ratio=?,
                        install_date=?, remark=?, owner_id=? WHERE device_id=?');
            $st->execute(array(
                trim((string)($_POST['name'] ?? '')),
                trim((string)($_POST['location'] ?? '')),
                trim((string)($_POST['model'] ?? '')),
                trim((string)($_POST['sn'] ?? '')),
                trim((string)($_POST['ct_ratio'] ?? '')),
                $install === '' ? null : $install,
                trim((string)($_POST['remark'] ?? '')),
                $ownerId,
                $deviceId,
            ));
            header('Location: admin.php?msg=' . urlencode('已保存 ' . $deviceId . ' 的信息'));
            exit;

        /* ---------- 新增用户 ---------- */
        } elseif ($op === 'add_user') {
            $username = trim((string)($_POST['username'] ?? ''));
            $pw       = (string)($_POST['password'] ?? '');
            $role     = ($_POST['role'] ?? 'owner') === 'admin' ? 'admin' : 'owner';
            if (!preg_match('/^[A-Za-z0-9_.\-]{3,32}$/', $username)) {
                throw new RuntimeException('用户名只能使用 3-32 位字母、数字、_ . -');
            }
            if (strlen($pw) < 6) {
                throw new RuntimeException('密码至少 6 位');
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username=?');
            $st->execute(array($username));
            if ((int)$st->fetchColumn() > 0) {
                throw new RuntimeException('用户名已存在');
            }
            $pdo->prepare('INSERT INTO users (username, password_hash, role, display_name, phone) VALUES (?,?,?,?,?)')
                ->execute(array($username, password_hash($pw, PASSWORD_DEFAULT), $role,
                              trim((string)($_POST['display_name'] ?? '')), trim((string)($_POST['phone'] ?? ''))));
            header('Location: admin.php?msg=' . urlencode('已创建账号 ' . $username));
            exit;

        /* ---------- 重置密码 ---------- */
        } elseif ($op === 'reset_pw') {
            $uid = (int)($_POST['user_id'] ?? 0);
            $pw  = (string)($_POST['password'] ?? '');
            if (strlen($pw) < 6) {
                throw new RuntimeException('新密码至少 6 位');
            }
            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                ->execute(array(password_hash($pw, PASSWORD_DEFAULT), $uid));
            header('Location: admin.php?msg=' . urlencode('已重置该账号密码'));
            exit;

        /* ---------- 启用 / 停用 ---------- */
        } elseif ($op === 'toggle_user') {
            $uid = (int)($_POST['user_id'] ?? 0);
            if ($uid === (int)$user['id']) {
                throw new RuntimeException('不能停用当前登录的账号');
            }
            $pdo->prepare('UPDATE users SET status = 1 - status WHERE id=?')->execute(array($uid));
            header('Location: admin.php?msg=' . urlencode('账号状态已切换'));
            exit;
        }
        throw new RuntimeException('未知操作');
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

if (isset($_GET['msg'])) {
    $msg = (string)$_GET['msg'];
}

$devices = $pdo->query(
    'SELECT d.*, r.mc, d.last_seen AS seen, u.username AS owner_username, u.display_name AS owner_display
     FROM devices d
     LEFT JOIN realtime r ON r.device_id = d.device_id
     LEFT JOIN users u ON u.id = d.owner_id
     ORDER BY d.device_id')->fetchAll();

$users = $pdo->query('SELECT * FROM users ORDER BY (role="admin") DESC, username')->fetchAll();
$owners = array_values(array_filter($users, function ($u) { return $u['role'] === 'owner'; }));

$now = time();
function seen_text($seen, $now)
{
    if (!$seen) {
        return '从未上报';
    }
    $diff = $now - strtotime($seen);
    if ($diff <= 30) {
        return '在线（' . $seen . '）';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' 分钟前';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' 小时前';
    }
    return round($diff / 86400, 1) . ' 天前';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>电表管理 · 三相用电功率监控系统</title>
<link rel="icon" href="data:,">
<style>
  :root { --bg:#0d1526; --panel:#131e35; --panel2:#182643; --line:#22345c;
          --txt:#d7e3f7; --sub:#7f93b8; --green:#33d17a; --red:#ff5f57; --blue:#4d9fff; }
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
  h2 { font-size: 15px; color: #a9bcdc; margin: 22px 0 10px; font-weight: 600; }
  .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 14px 16px; }
  .alert { margin: 12px 0; padding: 10px 14px; border-radius: 8px; font-size: 14px; }
  .alert.ok { background: #12301f; border: 1px solid #2c6b45; color: #8fe3b4; }
  .alert.err { background: #3a1a1c; border: 1px solid #7a2e33; color: #ff9a9a; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { padding: 8px 6px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: middle; }
  th { color: var(--sub); font-weight: 500; white-space: nowrap; }
  td input, td select { width: 100%; min-width: 70px; padding: 6px 8px; font-size: 13px;
        background: var(--panel2); border: 1px solid var(--line); border-radius: 6px; color: var(--txt); }
  td input[type=date] { color-scheme: dark; }
  .mono { font-family: Consolas, monospace; font-size: 12px; color: #a9bcdc; }
  button.save { padding: 7px 14px; border-radius: 6px; cursor: pointer; font-size: 13px;
        background: #2453a8; border: 1px solid #3572d8; color: #fff; white-space: nowrap; }
  button.mini { padding: 5px 10px; font-size: 12px; border-radius: 6px; cursor: pointer;
        background: var(--panel2); border: 1px solid var(--line); color: var(--txt); }
  .tag { font-size: 11px; padding: 2px 8px; border-radius: 10px; }
  .tag.admin { background: #2a3a6b; color: #a9c4ee; }
  .tag.owner { background: #1d3b2c; color: #8fe3b4; }
  .tag.off { background: #3a1a1c; color: #ff9a9a; }
  .grid2 { display: grid; grid-template-columns: 1.6fr 1fr; gap: 18px; align-items: start; }
  form.inline { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
  form.inline input { min-width: 110px; }
  @media (max-width: 1100px) { .grid2 { grid-template-columns: 1fr; } }
</style>
</head>
<body>
<header>
  <h1>⚙ 电表管理后台</h1>
  <div class="spacer"></div>
  <a class="btn" href="index.php">← 返回监控大屏</a>
  <?php require __DIR__ . '/inc/userbox.php'; ?>
</header>

<main>
  <?php if ($msg !== ''): ?><div class="alert ok"><?php echo h($msg); ?></div><?php endif; ?>
  <?php if ($err !== ''): ?><div class="alert err">操作失败：<?php echo h($err); ?></div><?php endif; ?>

  <div class="grid2">
    <div>
      <h2>电表管理（共 <?php echo count($devices); ?> 台）</h2>
      <div class="panel" style="overflow-x:auto">
        <table>
          <tr>
            <th>设备编号 / 通讯</th><th>名称</th><th>安装位置</th><th>型号</th><th>序列号</th>
            <th>CT变比</th><th>安装日期</th><th>归属业主</th><th>备注</th><th></th>
          </tr>
          <?php foreach ($devices as $i => $d): $did = h($d['device_id']); $fid = 'fd_' . $i; ?>
          <tr>
            <td style="min-width:170px">
              <div class="mono"><?php echo $did; ?></div>
              <div style="font-size:11px;color:<?php
                    echo ($d['seen'] && (time() - strtotime($d['seen'])) <= 30) ? 'var(--green)' : 'var(--sub)'; ?>">
                <?php echo h(seen_text($d['seen'], $now)); ?>
                <?php if ($d['mc'] !== null && (int)$d['mc'] === 0): ?>
                  <span class="tag off">未读到电表</span>
                <?php endif; ?>
              </div>
            </td>
            <td><input form="<?php echo $fid; ?>" name="name" value="<?php echo h($d['name']); ?>" placeholder="如 1#配电房电表"></td>
            <td><input form="<?php echo $fid; ?>" name="location" value="<?php echo h($d['location']); ?>" placeholder="如 A区配电室"></td>
            <td><input form="<?php echo $fid; ?>" name="model" value="<?php echo h($d['model']); ?>" placeholder="如 DTSD1352"></td>
            <td><input form="<?php echo $fid; ?>" name="sn" value="<?php echo h($d['sn']); ?>" placeholder="出厂编号"></td>
            <td><input form="<?php echo $fid; ?>" name="ct_ratio" value="<?php echo h($d['ct_ratio']); ?>" placeholder="如 400/5"></td>
            <td><input form="<?php echo $fid; ?>" type="date" name="install_date" value="<?php echo h($d['install_date']); ?>"></td>
            <td>
              <select form="<?php echo $fid; ?>" name="owner_id">
                <option value="">（未分配）</option>
                <?php foreach ($owners as $u): ?>
                  <option value="<?php echo (int)$u['id']; ?>"
                    <?php echo ((int)$d['owner_id'] === (int)$u['id']) ? 'selected' : ''; ?>>
                    <?php echo h(($u['display_name'] !== '' ? $u['display_name'] : $u['username'])
                                 . '（' . $u['username'] . '）'); ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </td>
            <td><input form="<?php echo $fid; ?>" name="remark" value="<?php echo h($d['remark']); ?>" placeholder="备注"></td>
            <td><button form="<?php echo $fid; ?>" class="save" type="submit">保存</button></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$devices): ?>
            <tr><td colspan="10" style="color:var(--sub);padding:18px">
              暂无电表。设备首次通过 MQTT 上报（主题 powermon/&lt;设备号&gt;/data）后会自动登记。
            </td></tr>
          <?php endif; ?>
        </table>
        <?php /* 每台电表一个隐藏表单，行内输入框用 form="id" 关联（HTML5，避免 form 直接嵌 tr 的非法结构） */ ?>
        <?php foreach ($devices as $i => $d): ?>
          <form id="fd_<?php echo $i; ?>" method="post" action="admin.php" style="display:none">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="op" value="save_device">
            <input type="hidden" name="device_id" value="<?php echo h($d['device_id']); ?>">
          </form>
        <?php endforeach; ?>
      </div>
      <div style="font-size:12px;color:var(--sub);margin-top:8px;line-height:1.8">
        说明：设备编号即 MQTT 主题中的设备标识（一般为 IMEI），不可修改；<b>归属业主</b>决定该业主登录后能看到的电表。
      </div>
    </div>

    <div>
      <h2>用户管理（共 <?php echo count($users); ?> 个）</h2>
      <div class="panel">
        <table>
          <tr><th>用户名</th><th>姓名</th><th>角色</th><th>名下电表</th><th>最后登录</th><th>操作</th></tr>
          <?php
          $cnt = array();
          foreach ($devices as $d) {
              if ($d['owner_id']) {
                  $cnt[(int)$d['owner_id']] = ($cnt[(int)$d['owner_id']] ?? 0) + 1;
              }
          }
          foreach ($users as $u): $uid = (int)$u['id']; ?>
          <tr>
            <td class="mono"><?php echo h($u['username']); ?>
              <?php if (!(int)$u['status']): ?><span class="tag off">已停用</span><?php endif; ?>
            </td>
            <td><?php echo h(dash($u['display_name'])); ?></td>
            <td><span class="tag <?php echo $u['role'] === 'admin' ? 'admin' : 'owner'; ?>">
              <?php echo $u['role'] === 'admin' ? '管理员' : '业主'; ?></span></td>
            <td style="text-align:center"><?php echo (int)($cnt[$uid] ?? 0); ?></td>
            <td style="font-size:12px;color:var(--sub)"><?php echo h(dash($u['last_login'])); ?></td>
            <td>
              <form method="post" action="admin.php" class="inline">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="user_id" value="<?php echo $uid; ?>">
                <input type="password" name="password" placeholder="新密码" style="min-width:90px">
                <button class="mini" name="op" value="reset_pw" type="submit">重置</button>
                <?php if ($uid !== (int)$user['id']): ?>
                  <button class="mini" name="op" value="toggle_user" type="submit"
                    onclick="return confirm('确认切换该账号的启用状态？')">
                    <?php echo (int)$u['status'] ? '停用' : '启用'; ?>
                  </button>
                <?php endif; ?>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>

      <h2>新增账号</h2>
      <div class="panel">
        <form method="post" action="admin.php" class="inline" style="display:grid;gap:8px">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="op" value="add_user">
          <input name="username" placeholder="用户名（字母/数字/_.-）" required>
          <input name="display_name" placeholder="姓名 / 单位简称">
          <input name="phone" placeholder="联系电话（可选）">
          <input type="password" name="password" placeholder="初始密码（≥6位）" required>
          <select name="role">
            <option value="owner">业主（仅看自己的电表）</option>
            <option value="admin">管理员（可看全部电表）</option>
          </select>
          <button class="save" type="submit">创建账号</button>
        </form>
        <div style="font-size:12px;color:var(--sub);margin-top:10px;line-height:1.8">
          创建业主账号后，在上方电表列表里把电表「归属业主」设成该账号，业主登录即可看到自己的电表。
        </div>
      </div>
    </div>
  </div>
</main>
</body>
</html>
