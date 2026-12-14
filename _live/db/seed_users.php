<?php
/**
 * 初始化权限账号（可重复执行，已存在则跳过）
 * 用法：php /var/www/powermon/db/seed_users.php
 *
 * 初始账号：
 *   admin  / Power@2026   管理员
 *   owner1 / Owner@2026   业主A（演示用，可改名或删除）
 *   owner2 / Owner@2026   业主B（演示用）
 * 首次登录后请立即修改密码（后台「用户管理」里重置）。
 */
require_once __DIR__ . '/../inc/auth.php';

$accounts = array(
    array('admin',  'Power@2026', 'admin', '系统管理员'),
    array('owner1', 'Owner@2026', 'owner', '业主A'),
    array('owner2', 'Owner@2026', 'owner', '业主B'),
);

$pdo = db();
foreach ($accounts as $a) {
    list($username, $password, $role, $display) = $a;
    $st = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $st->execute(array($username));
    if ($st->fetchColumn()) {
        echo "skip   {$username}（已存在）\n";
        continue;
    }
    $pdo->prepare('INSERT INTO users (username, password_hash, role, display_name) VALUES (?,?,?,?)')
        ->execute(array($username, password_hash($password, PASSWORD_DEFAULT), $role, $display));
    echo "create {$username} / {$password}  [{$role}]\n";
}

// 演示归属：把尚未分配业主的电表划给 owner1（管理员可在后台随时改）
$st = $pdo->prepare("SELECT id FROM users WHERE username = 'owner1'");
$st->execute();
$owner1 = (int)$st->fetchColumn();
if ($owner1 > 0) {
    $n = $pdo->prepare('UPDATE devices SET owner_id = ? WHERE owner_id IS NULL');
    $n->execute(array($owner1));
    echo 'assign 未分配电表 → owner1：' . $n->rowCount() . " 台\n";
}
echo "完成。\n";
