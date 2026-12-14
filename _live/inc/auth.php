<?php
/**
 * 会话与权限控制
 *   admin  管理员：可设置电表归属、维护电表基本信息与用户，可查看全部电表
 *   owner  业主  ：只能查看自己名下（devices.owner_id = 自己）的电表
 *
 * 两条防线：
 *   页面层  require_login() / require_admin_page()
 *   接口层  require_login_api() / require_admin_api() + can_access_device()
 */
require_once __DIR__ . '/db.php';

function app_session_start()
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('POWERMONSESS');
        session_set_cookie_params(0, '/', '', false, true); // HttpOnly
        session_start();
    }
}

function current_user()
{
    app_session_start();
    return isset($_SESSION['user']) ? $_SESSION['user'] : null;
}

function is_admin($user = null)
{
    $u = $user ?: current_user();
    return $u && $u['role'] === 'admin';
}

/** 页面：未登录跳登录页 */
function require_login()
{
    $u = current_user();
    if (!$u) {
        header('Location: login.php');
        exit;
    }
    return $u;
}

/** 页面：仅管理员 */
function require_admin_page()
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        exit('无权限访问：该页面仅管理员可用');
    }
    return $u;
}

/** 接口：未登录返回 401 JSON（前端据此跳登录页） */
function require_login_api()
{
    $u = current_user();
    if (!$u) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => false, 'error' => 'unauthorized', 'login' => 'login.php']));
    }
    return $u;
}

/** 接口：仅管理员 */
function require_admin_api($user = null)
{
    $u = $user ?: require_login_api();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => false, 'error' => 'forbidden: admin only']));
    }
    return $u;
}

/** 当前用户可见的设备ID列表；管理员返回 null（= 全部） */
function allowed_device_ids($user = null)
{
    $u = $user ?: current_user();
    if (!$u) {
        return array();
    }
    if ($u['role'] === 'admin') {
        return null;
    }
    $st = db()->prepare('SELECT device_id FROM devices WHERE owner_id = ?');
    $st->execute(array((int)$u['id']));
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** 单台电表访问校验 */
function can_access_device($user, $deviceId)
{
    if (!$user || $deviceId === '' || $deviceId === null) {
        return false;
    }
    if ($user['role'] === 'admin') {
        return true;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM devices WHERE device_id = ? AND owner_id = ?');
    $st->execute(array($deviceId, (int)$user['id']));
    return (int)$st->fetchColumn() > 0;
}

/** 账号密码校验，成功则写入会话并返回用户信息 */
function attempt_login($username, $password)
{
    $st = db()->prepare('SELECT * FROM users WHERE username = ? AND status = 1');
    $st->execute(array($username));
    $u = $st->fetch();
    if (!$u || !password_verify($password, $u['password_hash'])) {
        return null;
    }
    db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute(array((int)$u['id']));
    app_session_start();
    session_regenerate_id(true);   // 防会话固定
    $_SESSION['user'] = array(
        'id'           => (int)$u['id'],
        'username'     => $u['username'],
        'role'         => $u['role'],
        'display_name' => $u['display_name'] !== '' ? $u['display_name'] : $u['username'],
    );
    return $_SESSION['user'];
}

/* ---------------- CSRF ---------------- */
function csrf_token()
{
    app_session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field()
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check()
{
    app_session_start();
    $t = isset($_POST['csrf']) ? (string)$_POST['csrf'] : '';
    if ($t === '' || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        http_response_code(400);
        exit('CSRF 校验失败，请返回重新提交');
    }
}
