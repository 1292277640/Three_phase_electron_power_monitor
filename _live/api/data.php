<?php
/**
 * 三相用电功率监控 - 数据接口
 * GET api/data.php?action=latest              全部设备最新数据
 * GET api/data.php?action=history&device=PM-001&minutes=60  历史曲线
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

date_default_timezone_set('Asia/Shanghai');

$configFile = __DIR__ . '/../config/settings.json';
if (!is_readable($configFile)) {
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => 'config not readable']));
}
$cfg = json_decode(file_get_contents($configFile), true);
$c = $cfg['db'];

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($c['host'], $c['user'], $c['pass'], $c['name'], (int)$c['port']);
    $db->set_charset('utf8');
} catch (Throwable $e) {
    http_response_code(500);
    exit(json_encode(['ok' => false, 'error' => 'db connect failed']));
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = $_POST['action'] ?? $_GET['action'] ?? 'latest';
$device = isset($_POST['device']) ? trim($_POST['device'])
          : (isset($_GET['device']) ? trim($_GET['device']) : '');

/* ---------------- 权限控制 ----------------
 * 未登录 → 401（前端会跳登录页）
 * 管理员 → 全部电表；业主 → 仅 devices.owner_id = 自己 的电表
 * 清库/归档/库状态属于破坏性或运维级操作，仅管理员可用
 */
require_once __DIR__ . '/../inc/auth.php';
$user    = require_login_api();
$isAdmin = is_admin($user);

if ($device !== '' && !can_access_device($user, $device)) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'forbidden: 无权访问该电表'], JSON_UNESCAPED_UNICODE));
}
if (in_array($action, array('purge', 'archive', 'dbstats'), true)) {
    require_admin_api($user);
}

$METRICS = ['ua','ub','uc','ia','ib','ic','pa','pb','pc','p_total','qa','qb','qc','q_total','pf','freq','uab','ubc','uca'];
// 窗口峰值：固件 2s 采样、10s 一帧带窗口内 max。配储能看的是这些，不是瞬时值
$PEAK_METRICS = ['p_total_peak','s_total_peak','pa_peak','pb_peak','pc_peak','i_peak'];
// 电度：epf 正向有功 / epr 反向有功 / eqf 正向无功 / eqr 反向无功；_a_b_c 分相，_t 合相
$ENERGY_METRICS = ['epf_a','epf_b','epf_c','epf_t','epr_a','epr_b','epr_c','epr_t',
                   'eqf_a','eqf_b','eqf_c','eqf_t','eqr_a','eqr_b','eqr_c','eqr_t'];

function out($data) { echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE); }

/**
 * 15 分钟最大需量（MD）—— 供电局需量电费/变压器容量的口径
 * 做法：按 900s 分桶求平均功率，取最大的那个桶。
 * 与瞬时峰值的区别：瞬时峰值会被电机启动这类秒级冲击拉高，
 * 配储能时 PCS 功率按瞬时峰值（peak_s）选，容量/需量按 md15 核，两个都要看。
 */
function md15($db, $device, $start, $end) {
    $st = $db->prepare(
        "SELECT MAX(avg_p) AS md,
                SUBSTRING_INDEX(GROUP_CONCAT(b ORDER BY avg_p DESC SEPARATOR '|'), '|', 1) AS at
         FROM (SELECT AVG(p_total) AS avg_p,
                      UNIX_TIMESTAMP(ts) DIV 900 AS b
               FROM history
               WHERE device_id=? AND ts BETWEEN ? AND ? AND p_total IS NOT NULL
               GROUP BY UNIX_TIMESTAMP(ts) DIV 900) x");
    $st->bind_param('iss', $device, $start, $end);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    if (!$r || $r['md'] === null) {
        return ['md15' => null, 'md15_at' => null];
    }
    return ['md15' => round((float)$r['md'], 3),
            'md15_at' => date('Y-m-d H:i:s', (int)$r['at'] * 900)];
}

/* ---------------- 维护动作：清除 / 归档 ---------------- */
/* 这些都是破坏性操作，三条防线：
 *   1) 必须 POST（GET 链接、爬虫、预加载都不会误触发）
 *   2) 必须带 confirm=YES（防表单误提交）
 *   3) 前端弹窗展示将影响的行数并二次确认
 */
function require_post_confirm() {
    global $method;
    if ($method !== 'POST') {
        http_response_code(405);
        exit(json_encode(['ok' => false, 'error' => 'POST required']));
    }
    $c = strtoupper(trim((string)($_POST['confirm'] ?? '')));
    if ($c !== 'YES') {
        http_response_code(400);
        exit(json_encode(['ok' => false, 'error' => 'confirm=YES required']));
    }
}

function table_count($db, $t) {
    $r = $db->query("SELECT COUNT(*) n FROM `$t`");
    return $r ? (int)$r->fetch_assoc()['n'] : 0;
}

/** 归档表名冲突时加 _2 / _3 ...（同一天归档多次不会覆盖） */
function unique_table($db, $name) {
    $st = $db->prepare("SELECT COUNT(*) n FROM information_schema.tables
                        WHERE table_schema=DATABASE() AND table_name=?");
    $st->bind_param('s', $name);
    $st->execute();
    if ((int)$st->get_result()->fetch_assoc()['n'] === 0) return $name;
    for ($i = 2; $i < 100; $i++) {
        $try = $name . '_' . $i;
        $st->bind_param('s', $try);
        $st->execute();
        if ((int)$st->get_result()->fetch_assoc()['n'] === 0) return $try;
    }
    return $name . '_' . time();
}

/** 清空表：优先 TRUNCATE（快、重置自增），没 DROP 权限则退化为 DELETE */
function wipe($db, $t) {
    try {
        $db->query("TRUNCATE TABLE `$t`");
        return 'truncate';
    } catch (Throwable $e) {
        $db->query("DELETE FROM `$t`");
        return 'delete';
    }
}

/** 单日统计：有功峰值/时刻、无功峰值/时刻、谷值/时刻、平均值 */
function day_stat($db, $device, $start, $end) {
    $res = ['peak_p' => null, 'peak_p_time' => null,
            'peak_q' => null, 'peak_q_time' => null,
            'valley_p' => null, 'valley_p_time' => null, 'avg_p' => null];

    $st = $db->prepare("SELECT ts, p_total FROM history
        WHERE device_id=? AND ts BETWEEN ? AND ? AND p_total IS NOT NULL
        ORDER BY p_total DESC LIMIT 1");
    $st->bind_param('iss', $device, $start, $end);
    $st->execute();
    if ($r = $st->get_result()->fetch_assoc()) {
        $res['peak_p'] = round((float)$r['p_total'], 3);
        $res['peak_p_time'] = $r['ts'];
    }

    $st = $db->prepare("SELECT ts, q_total FROM history
        WHERE device_id=? AND ts BETWEEN ? AND ? AND q_total IS NOT NULL
        ORDER BY q_total DESC LIMIT 1");
    $st->bind_param('iss', $device, $start, $end);
    $st->execute();
    if ($r = $st->get_result()->fetch_assoc()) {
        $res['peak_q'] = round((float)$r['q_total'], 3);
        $res['peak_q_time'] = $r['ts'];
    }

    $st = $db->prepare("SELECT ts, p_total FROM history
        WHERE device_id=? AND ts BETWEEN ? AND ? AND p_total IS NOT NULL
        ORDER BY p_total ASC LIMIT 1");
    $st->bind_param('iss', $device, $start, $end);
    $st->execute();
    if ($r = $st->get_result()->fetch_assoc()) {
        $res['valley_p'] = round((float)$r['p_total'], 3);
        $res['valley_p_time'] = $r['ts'];
    }

    $st = $db->prepare("SELECT AVG(p_total) a FROM history
        WHERE device_id=? AND ts BETWEEN ? AND ? AND p_total IS NOT NULL");
    $st->bind_param('iss', $device, $start, $end);
    $st->execute();
    if ($r = $st->get_result()->fetch_assoc()) {
        $res['avg_p'] = $r['a'] === null ? null : round((float)$r['a'], 3);
    }
    return $res;
}

try {
    if ($action === 'latest') {
        // 业主只能看到自己名下的电表（管理员看全部）
        $ownerFilter = $isAdmin ? '' : ' WHERE d.owner_id = ' . (int)$user['id'];
        $sql = "SELECT d.device_id, d.name, d.location,
                       d.owner_id, d.model, d.sn, d.ct_ratio, d.install_date, d.remark,
                       u.username AS owner_username, u.display_name AS owner_name,
                       r.updated_at, r.ua, r.ub, r.uc, r.ia, r.ib, r.ic,
                       r.pa, r.pb, r.pc, r.p_total, r.qa, r.qb, r.qc, r.q_total,
                       r.pf, r.freq, r.uab, r.ubc, r.uca, d.last_seen,
                       r.mc,
                       r.p_total_peak, r.s_total_peak, r.pa_peak, r.pb_peak, r.pc_peak,
                       r.i_peak, r.peak_at, r.sample_n
                FROM devices d
                LEFT JOIN realtime r ON r.device_id = d.device_id
                LEFT JOIN users u ON u.id = d.owner_id" . $ownerFilter . "
                ORDER BY d.device_id";
        $res = $db->query($sql);
        $devices = [];
        $now = time();
        // 演示模式：没接电表的设备（mc=0）默认不出现在设备列表里。
        // 客户看到一台"在线但全是 0"的设备，第一反应是系统坏了，解释成本极高。
        // 自己排查时加 &all=1 就能全部显示。
        // 注意：只对管理员生效 —— 业主必须能看到自己名下的电表，哪怕它当前没读到数
        $showAll = !empty($_GET['all']);
        $hideUnmetered = !empty($cfg['demo']['hide_unmetered']) && !$showAll && $isAdmin;
        $hidden = 0;
        while ($row = $res->fetch_assoc()) {
            $ts = $row['last_seen'] ? strtotime($row['last_seen']) : 0;
            $row['online'] = ($now - $ts) <= 30 && $ts > 0;
            if ($hideUnmetered && $row['mc'] !== null && (int)$row['mc'] === 0) {
                $hidden++;
                continue;
            }
            foreach ($METRICS as $m) {
                $row[$m] = $row[$m] === null ? null : round((float)$row[$m], 3);
            }
            foreach ($PEAK_METRICS as $m) {
                $row[$m] = $row[$m] === null ? null : round((float)$row[$m], 3);
            }
            $row['sample_n'] = $row['sample_n'] === null ? null : (int)$row['sample_n'];
            $devices[] = $row;
        }
        out(['devices' => $devices, 'server_time' => date('Y-m-d H:i:s'),
             'hidden_unmetered' => $hidden, 'show_all' => $showAll ? 1 : 0]);

    } elseif ($action === 'history') {
        if ($device === '') {
            http_response_code(400);
            exit(json_encode(['ok' => false, 'error' => 'device required']));
        }
        $minutes = isset($_GET['minutes']) ? (int)$_GET['minutes'] : 60;
        if ($minutes < 1) $minutes = 60;
        if ($minutes > 1440) $minutes = 1440;

        // 数据点过多时按时间粒度聚合（最多返回约 720 点）
        $span = $minutes * 60;
        $step = max(1, (int)ceil($span / 720));
        $st = $db->prepare(
            "SELECT DATE_FORMAT(FROM_UNIXTIME(UNIX_TIMESTAMP(ts) DIV ? * ?), '%H:%i:%s') AS t,
                    MAX(ts) AS ts,
                    AVG(ua) ua, AVG(ub) ub, AVG(uc) uc,
                    AVG(ia) ia, AVG(ib) ib, AVG(ic) ic,
                    AVG(pa) pa, AVG(pb) pb, AVG(pc) pc, AVG(p_total) p_total,
                    AVG(qa) qa, AVG(qb) qb, AVG(qc) qc, AVG(q_total) q_total,
                    AVG(pf) pf, AVG(freq) freq,
                    AVG(uab) uab, AVG(ubc) ubc, AVG(uca) uca
             FROM history
             WHERE device_id = ? AND ts >= NOW() - INTERVAL ? MINUTE
             GROUP BY UNIX_TIMESTAMP(ts) DIV ? * ?
             ORDER BY ts");
        $div = $step; $mul = $step;
        $st->bind_param('iisiii', $div, $mul, $device, $minutes, $div, $mul);
        $st->execute();
        $res = $st->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $item = ['t' => $r['ts']];
            foreach ($METRICS as $m) {
                $item[$m] = $r[$m] === null ? null : round((float)$r[$m], 3);
            }
            $rows[] = $item;
        }
        out(['device' => $device, 'minutes' => $minutes, 'points' => $rows]);

    } elseif ($action === 'daily') {
        // 按日查看：全天曲线（2分钟聚合）+ 峰值/谷值/均值统计
        if ($device === '') {
            http_response_code(400);
            exit(json_encode(['ok' => false, 'error' => 'device required']));
        }
        $date = isset($_GET['date']) ? trim($_GET['date']) : date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            http_response_code(400);
            exit(json_encode(['ok' => false, 'error' => 'bad date']));
        }
        $start = $date . ' 00:00:00';
        $end   = $date . ' 23:59:59';

        $step = 120; // 全天约720点
        // 总功率按区间最大值聚合（与峰值统计口径一致），电压/电流/功率因数按均值
        $st = $db->prepare(
            "SELECT DATE_FORMAT(MIN(ts), '%H:%i') t,
                    AVG(ua) ua, AVG(ub) ub, AVG(uc) uc,
                    AVG(ia) ia, AVG(ib) ib, AVG(ic) ic,
                    MAX(p_total) p_total, MAX(q_total) q_total, AVG(pf) pf
             FROM history
             WHERE device_id = ? AND ts BETWEEN ? AND ?
             GROUP BY UNIX_TIMESTAMP(ts) DIV ? * ?
             ORDER BY MIN(ts)");
        $st->bind_param('issii', $device, $start, $end, $step, $step);
        $st->execute();
        $res = $st->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $item = ['t' => $r['t']];
            foreach (['ua','ub','uc','ia','ib','ic','p_total','q_total','pf'] as $m) {
                $item[$m] = $r[$m] === null ? null : round((float)$r[$m], 3);
            }
            $rows[] = $item;
        }
        $stat = day_stat($db, $device, $start, $end);
        $stat['date'] = $date;
        $stat['points'] = $rows;
        out($stat);

    } elseif ($action === 'daily_peaks') {
        // 近 N 天每日峰值（默认7天）
        if ($device === '') {
            http_response_code(400);
            exit(json_encode(['ok' => false, 'error' => 'device required']));
        }
        $days = isset($_GET['days']) ? (int)$_GET['days'] : 7;
        $days = max(1, min(31, $days));
        $rows = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i day"));
            $s = $d . ' 00:00:00';
            $e = $d . ' 23:59:59';
            $st = day_stat($db, $device, $s, $e);
            $rows[] = ['date' => $d,
                       'peak_p' => $st['peak_p'], 'peak_p_time' => $st['peak_p_time'],
                       'valley_p' => $st['valley_p'], 'avg_p' => $st['avg_p']];
        }
        out(['device' => $device, 'days' => $rows]);

    } elseif ($action === 'peak') {
        // 储能容量配置专用：窗口峰值 / 15 分钟最大需量 / 日峰值长期趋势 / 尖峰 Top10
        if ($device === '') {
            http_response_code(400);
            exit(json_encode(['ok' => false, 'error' => 'device required']));
        }
        $days = isset($_GET['days']) ? (int)$_GET['days'] : 30;
        $days = max(1, min(365, $days));
        $start = date('Y-m-d 00:00:00');
        $end   = date('Y-m-d 23:59:59');

        // --- 今日：history 明细实时算（当日完整） ---
        $st = $db->prepare("SELECT MAX(p_total_peak) peak_p, MAX(s_total_peak) peak_s,
                                   MAX(i_peak) peak_i, MAX(pa_peak) pa_peak,
                                   MAX(pb_peak) pb_peak, MAX(pc_peak) pc_peak,
                                   AVG(p_total) avg_p, MIN(p_total) valley_p
                            FROM history WHERE device_id=? AND ts BETWEEN ? AND ?");
        $st->bind_param('iss', $device, $start, $end);
        $st->execute();
        $today = $st->get_result()->fetch_assoc() ?: [];

        // 峰值发生时刻：按峰值排序取第一条（MAX() 只能拿到值，拿不到时刻）
        $st = $db->prepare("SELECT peak_at FROM history
                            WHERE device_id=? AND ts BETWEEN ? AND ? AND p_total_peak IS NOT NULL
                            ORDER BY p_total_peak DESC LIMIT 1");
        $st->bind_param('iss', $device, $start, $end);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $today['peak_p_at'] = $r ? $r['peak_at'] : null;

        // 与 daily_peak 当日累计值取大：daily_peak 从当天第一帧就开始记，
        // 若 history 明细被清理过（或设备跨天运行）不会漏掉更早的峰值
        $st = $db->prepare("SELECT peak_p, peak_p_at, peak_s, peak_s_at, peak_i, peak_i_at,
                                   pa_peak, pb_peak, pc_peak, avg_p, valley_p, samples
                            FROM daily_peak WHERE device_id=? AND day=CURDATE()");
        $st->bind_param('s', $device);
        $st->execute();
        if ($dp = $st->get_result()->fetch_assoc()) {
            foreach (['peak_p' => 'peak_p_at', 'peak_s' => 'peak_s_at', 'peak_i' => 'peak_i_at'] as $k => $atk) {
                if ($dp[$k] !== null && ($today[$k] === null || (float)$dp[$k] > (float)$today[$k])) {
                    $today[$k] = $dp[$k];
                    $today[$atk] = $dp[$atk];
                }
            }
            foreach (['pa_peak', 'pb_peak', 'pc_peak'] as $k) {
                if ($dp[$k] !== null && ($today[$k] === null || (float)$dp[$k] > (float)$today[$k])) {
                    $today[$k] = $dp[$k];
                }
            }
            $today['samples'] = $dp['samples'];
        }

        $md = md15($db, $device, $start, $end);
        $today['md15'] = $md['md15'];
        $today['md15_at'] = $md['md15_at'];

        // --- 日峰值趋势：daily_peak 长期留存（不受 history 清理影响）---
        $st = $db->prepare("SELECT day, peak_p, peak_p_at, peak_s, peak_s_at, peak_i, peak_i_at,
                                   pa_peak, pb_peak, pc_peak, md15, md15_at, avg_p, valley_p
                            FROM daily_peak
                            WHERE device_id=? AND day >= CURDATE() - INTERVAL ? DAY
                            ORDER BY day");
        $st->bind_param('si', $device, $days);
        $st->execute();
        $res = $st->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            foreach (['peak_p','peak_s','peak_i','pa_peak','pb_peak','pc_peak','md15','avg_p','valley_p'] as $m) {
                $r[$m] = $r[$m] === null ? null : round((float)$r[$m], 3);
            }
            $rows[] = $r;
        }

        // --- 尖峰 Top10（明细，近 N 天）---
        $st = $db->prepare("SELECT ts, peak_at, p_total_peak, s_total_peak, i_peak,
                                   pa_peak, pb_peak, pc_peak
                            FROM history
                            WHERE device_id=? AND ts >= NOW() - INTERVAL ? DAY
                              AND p_total_peak IS NOT NULL
                            ORDER BY p_total_peak DESC LIMIT 10");
        $st->bind_param('si', $device, $days);
        $st->execute();
        $res = $st->get_result();
        $top = [];
        while ($r = $res->fetch_assoc()) {
            foreach (['p_total_peak','s_total_peak','i_peak','pa_peak','pb_peak','pc_peak'] as $m) {
                $r[$m] = $r[$m] === null ? null : round((float)$r[$m], 3);
            }
            $top[] = $r;
        }

        foreach (['peak_p','peak_s','peak_i','pa_peak','pb_peak','pc_peak','avg_p','valley_p'] as $m) {
            $today[$m] = !isset($today[$m]) || $today[$m] === null ? null : round((float)$today[$m], 3);
        }
        out(['device' => $device, 'today' => $today, 'days' => $rows, 'top' => $top]);

    } elseif ($action === 'energy') {
        // 各设备最新电度（单位 kWh / kvarh，固件已换算，不是寄存器原始值）
        if ($device === '') {
            $sql = "SELECT d.device_id, d.name, e.updated_at, e.mc, e." . implode(', e.', $ENERGY_METRICS) . "
                    FROM devices d LEFT JOIN energy e ON e.device_id = d.device_id
                    ORDER BY d.device_id";
            $res = $db->query($sql);
            $rows = [];
            while ($row = $res->fetch_assoc()) {
                foreach ($ENERGY_METRICS as $m) {
                    $row[$m] = $row[$m] === null ? null : round((float)$row[$m], 3);
                }
                $row['mc'] = $row['mc'] === null ? null : (int)$row['mc'];
                $rows[] = $row;
            }
            out(['devices' => $rows, 'server_time' => date('Y-m-d H:i:s')]);
        } else {
            $st = $db->prepare("SELECT e.updated_at, e.mc, e." . implode(', e.', $ENERGY_METRICS) . "
                                FROM energy e WHERE e.device_id = ?");
            $st->bind_param('s', $device);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            if (!$row) {
                out(['device' => $device, 'energy' => null]);
                exit;
            }
            foreach ($ENERGY_METRICS as $m) {
                $row[$m] = $row[$m] === null ? null : round((float)$row[$m], 3);
            }
            $row['mc'] = (int)$row['mc'];
            out(['device' => $device, 'energy' => $row]);
        }

    } elseif ($action === 'energy_history') {
        // 电度时序：合相累计值 + 相邻上报之间的区间增量（d_epf_t 即该时段用电量 kWh）
        if ($device === '') {
            http_response_code(400);
            exit(json_encode(['ok' => false, 'error' => 'device required']));
        }
        $hours = isset($_GET['hours']) ? (int)$_GET['hours'] : 24;
        if ($hours < 1) $hours = 24;
        if ($hours > 720) $hours = 720;

        $st = $db->prepare("SELECT ts, mc, epf_t, epr_t, eqf_t, eqr_t
                            FROM energy_history
                            WHERE device_id = ? AND ts >= NOW() - INTERVAL ? HOUR
                            ORDER BY ts");
        $st->bind_param('si', $device, $hours);
        $st->execute();
        $res = $st->get_result();
        $keys = ['epf_t', 'epr_t', 'eqf_t', 'eqr_t'];
        $rows = [];
        $prev = null;
        while ($r = $res->fetch_assoc()) {
            $item = ['t' => $r['ts'], 'mc' => (int)$r['mc']];
            $cur = [];
            foreach ($keys as $k) {
                $v = $r[$k] === null ? null : (float)$r[$k];
                $cur[$k] = $v;
                $item[$k] = $v === null ? null : round($v, 3);
                // 区间增量：电表换表/溢出导致变小则给 null，不画成负电量
                $item['d_' . $k] = ($v !== null && $prev !== null && $prev[$k] !== null && $v >= $prev[$k])
                                   ? round($v - $prev[$k], 3) : null;
            }
            $rows[] = $item;
            $prev = $cur;
        }
        out(['device' => $device, 'hours' => $hours, 'points' => $rows]);

    } elseif ($action === 'dbstats') {
        // 维护弹窗用：各工作表当前行数 + 已存在的归档表清单
        $work = ['history', 'energy_history', 'realtime', 'energy', 'daily_peak', 'hourly', 'devices'];
        $rows = [];
        foreach ($work as $t) {
            $rows[$t] = table_count($db, $t);
        }
        $st = $db->query("SELECT table_name, table_rows
                          FROM information_schema.tables
                          WHERE table_schema=DATABASE()
                            AND (table_name LIKE 'history\_%'
                              OR table_name LIKE 'energy\_history\_%'
                              OR table_name LIKE 'daily\_peak\_%'
                              OR table_name LIKE 'hourly\_%')
                          ORDER BY table_name");
        $arch = [];
        while ($r = $st->fetch_assoc()) {
            $arch[] = ['table' => $r['table_name'], 'rows' => (int)$r['table_rows']];
        }
        // table_rows 是估算值，给个精确行数更靠谱
        foreach ($arch as $i => $a) {
            $arch[$i]['rows'] = table_count($db, $a['table']);
        }
        out(['tables' => $rows, 'archives' => $arch, 'stamp' => date('Y-m-d')]);

    } elseif ($action === 'purge') {
        // 清除所有工作数据（清测试数据的主入口）。devices 设备档案默认保留。
        require_post_confirm();
        $keepDevices = !isset($_POST['keep_devices']) || (int)$_POST['keep_devices'] !== 0;
        $targets = ['history', 'energy_history', 'daily_peak', 'hourly', 'realtime', 'energy'];
        if (!$keepDevices) $targets[] = 'devices';
        $before = [];
        foreach ($targets as $t) $before[$t] = table_count($db, $t);
        $how = [];
        foreach ($targets as $t) { $how[$t] = wipe($db, $t); }
        out(['purged' => $before, 'how' => $how,
             'kept_devices' => $keepDevices ? 1 : 0,
             'at' => date('Y-m-d H:i:s')]);

    } elseif ($action === 'archive') {
        // 归档：把明细搬进 <表>_YYYYMMDD，校验行数一致后才清空工作表
        require_post_confirm();
        $stamp = date('Ymd');
        $incSummary = !empty($_POST['include_summary']);

        // 明细表：归档 + 清空。daily_peak / hourly 是长期汇总（体积极小、
        // 配储能要看跨月趋势），默认不动；传 include_summary=1 才一起归档。
        $pairs = ['history' => 'history_' . $stamp,
                  'energy_history' => 'energy_history_' . $stamp];
        if ($incSummary) {
            $pairs['daily_peak'] = 'daily_peak_' . $stamp;
            $pairs['hourly'] = 'hourly_' . $stamp;
        }

        $moved = [];
        foreach ($pairs as $src => $dstBase) {
            $n = table_count($db, $src);
            if ($n === 0) {                       // 空表不建壳，免得堆一堆空归档
                $moved[$src] = ['rows' => 0, 'archive' => null, 'skipped' => 'empty'];
                continue;
            }
            $dst = unique_table($db, $dstBase);
            $db->query("CREATE TABLE `$dst` LIKE `$src`");
            $db->query("INSERT INTO `$dst` SELECT * FROM `$src`");
            $copied = table_count($db, $dst);
            if ($copied !== $n) {                 // 副本行数对不上就绝不删源表
                http_response_code(500);
                exit(json_encode(['ok' => false,
                    'error' => 'archive verify failed',
                    'table' => $src, 'src_rows' => $n, 'archived_rows' => $copied,
                    'note' => '源表未清空，数据完好']));
            }
            $db->query("DELETE FROM `$src`");
            $moved[$src] = ['rows' => $n, 'archive' => $dst, 'left' => table_count($db, $src)];
        }

        // 快照表（每设备一行的最新值）不归档，直接随明细一起腾空，
        // 否则页面会继续显示归档前的旧数值。下一帧上报会立刻重建。
        $snap = [];
        foreach (['realtime', 'energy'] as $t) {
            $snap[$t] = ['rows' => table_count($db, $t), 'how' => wipe($db, $t)];
        }
        out(['stamp' => date('Y-m-d H:i:s'), 'archived' => $moved,
             'snapshots' => $snap, 'include_summary' => $incSummary ? 1 : 0]);

    } else {
        http_response_code(400);
        exit(json_encode(['ok' => false, 'error' => 'unknown action']));
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'query failed']);
}
