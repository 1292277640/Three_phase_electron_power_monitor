<?php
/**
 * 数据库连接（PDO / MariaDB）+ 通用工具
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $cfg = json_decode(file_get_contents(__DIR__ . '/../config/settings.json'), true);
        $d = $cfg['db'];
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', $d['host'], $d['port'], $d['name']);
        $pdo = new PDO($dsn, $d['user'], $d['pass'], array(
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ));
    }
    return $pdo;
}

/** HTML 转义 */
function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** 空值显示 */
function dash($v)
{
    return ($v === null || $v === '') ? '—' : $v;
}
