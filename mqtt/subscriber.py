#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
三相用电功率监控 - MQTT 数据入库服务
订阅 powermon/+/data（实时量）与 powermon/+/energy（电度），写入 MariaDB。
实时量 -> realtime / history；电度 -> energy / energy_history。
建议注册为 systemd 服务常驻运行。
"""
import json
import logging
import os
import time

import pymysql
import paho.mqtt.client as mqtt

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(BASE_DIR, '..', 'config', 'settings.json'), encoding='utf-8') as f:
    CFG = json.load(f)

DB_CFG, MQTT_CFG = CFG['db'], CFG['mqtt']
PREFIX = str(MQTT_CFG.get('topic_prefix', 'powermon')).strip('/')
OFFLINE_AFTER_SEC = 30   # 超过该时长未上报则前端标记离线

logging.basicConfig(level=logging.INFO, format='%(asctime)s [%(levelname)s] %(message)s')
log = logging.getLogger('powermon-subscriber')

# 数值字段定义：(字段名, 默认值)
FIELDS = ['ua', 'ub', 'uc', 'ia', 'ib', 'ic',
          'pa', 'pb', 'pc', 'p_total',
          'qa', 'qb', 'qc', 'q_total',
          'pf', 'freq', 'uab', 'ubc', 'uca']

# 电度字段（固件 build_energy()，单位 kWh / kvarh）
#   epf=正向有功  epr=反向有功  eqf=正向无功  eqr=反向无功
#   后缀 _a/_b/_c 分相，_t 合相
ENERGY_FIELDS = ['epf_a', 'epf_b', 'epf_c', 'epf_t',
                 'epr_a', 'epr_b', 'epr_c', 'epr_t',
                 'eqf_a', 'eqf_b', 'eqf_c', 'eqf_t',
                 'eqr_a', 'eqr_b', 'eqr_c', 'eqr_t']

# 峰值字段（固件 build_telemetry() 的窗口峰值段）
#   固件用短名省流量，这里映射到 DB 列名：
#     ppk -> p_total_peak 合相有功峰值 kW   决定电池/PCS 的 kW
#     spk -> s_total_peak 合相视在峰值 kVA  决定 PCS 的 kVA（功率因数低时 kVA >> kW）
#     pka/pkb/pkc -> pa_peak/pb_peak/pc_peak 分相有功峰值 kW
#     ipk -> i_peak 三相电流峰值最大者 A
#     pkat -> peak_at 峰值发生时刻（UTC 秒）  ns -> sample_n 窗口采样数
PEAK_MAP = {'ppk': 'p_total_peak', 'spk': 's_total_peak',
            'pka': 'pa_peak', 'pkb': 'pb_peak', 'pkc': 'pc_peak',
            'ipk': 'i_peak'}
PEAK_FIELDS = ['p_total_peak', 's_total_peak',
               'pa_peak', 'pb_peak', 'pc_peak', 'i_peak']

# 没读到电表（mc=0）的保活帧，history 明细最短落库间隔（秒）。
# 在线状态仍然每帧刷新，只是不在明细里堆垃圾。
MC0_HISTORY_SEC = 300

_conn = None
_mc0_last = {}      # device_id -> 上次因 mc=0 写入 history 的时间（进程内节流）


def _num_or_none(v):
    try:
        return float(v)
    except (TypeError, ValueError):
        return None


def _peak_dt(v):
    """固件 pkat 是 UTC 秒。未授时/时钟未同步时会是荒谬值，先做范围校验再转本地时间。
    直接入库会写出 1970-xx 这种脏数据，前端排序就全乱了。"""
    try:
        t = int(float(v))
    except (TypeError, ValueError):
        return None
    if t < 946684800 or t > 4102444800:      # 2000-01-01 ~ 2100-01-01
        return None
    return time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(t))


def get_conn():
    global _conn
    try:
        _conn.ping(reconnect=True)
    except Exception:
        _conn = pymysql.connect(
            host=DB_CFG['host'], port=int(DB_CFG['port']), user=DB_CFG['user'],
            password=DB_CFG['pass'], database=DB_CFG['name'],
            charset='utf8mb4', autocommit=True)
    return _conn


def save_data(device_id, d):
    """写入实时表（upsert）和历史表，并自动登记设备/刷新在线状态"""
    def _num(v):
        try:
            return float(v)
        except (TypeError, ValueError):
            return None

    # 总功率：优先采用设备上报值（兼容 p_total/total_p/pt 别名），缺失时按分相求和
    p_rep = next((_num(d.get(k)) for k in ('p_total', 'total_p', 'pt')
                  if _num(d.get(k)) is not None), None)
    q_rep = next((_num(d.get(k)) for k in ('q_total', 'total_q', 'qt')
                  if _num(d.get(k)) is not None), None)
    if p_rep is not None:
        d['p_total'] = round(p_rep, 4)
    else:
        d['p_total'] = round(sum(x for x in (d['pa'], d['pb'], d['pc'])
                                 if isinstance(x, (int, float))), 4)
    if q_rep is not None:
        d['q_total'] = round(q_rep, 4)
    else:
        d['q_total'] = round(sum(x for x in (d['qa'], d['qb'], d['qc'])
                                 if isinstance(x, (int, float))), 4)

    # 固件上报的窗口峰值（短名 -> DB 列名）。老固件没有这段，保持 NULL 即可，
    # 下面的日汇总会用瞬时值兜底，不会让峰值统计直接消失。
    for src, col in PEAK_MAP.items():
        v = _num_or_none(d.get(src))
        if v is not None:
            d[col] = round(v, 4)
    peak_at = _peak_dt(d.get('pkat'))
    sample_n = _num_or_none(d.get('ns'))
    sample_n = int(sample_n) if sample_n is not None else None

    # mc（1=读到电表 / 0=全零填充帧）一起入库：
    # 没有它就没法区分"负载真的停了"和"表没读到"，日均值会被后者整段拉低
    cols_all = FIELDS + PEAK_FIELDS + ['mc']
    vals = [None if d.get(k) is None else round(float(d.get(k)), 4) for k in cols_all]
    # peak_at / sample_n 追加在最后，单独拼进 SQL
    tail_cols = ', peak_at, sample_n'
    tail_ph = ', %s, %s'

    conn = get_conn()
    cur = conn.cursor()

    cur.execute('INSERT IGNORE INTO devices (device_id, name, status) VALUES (%s, %s, %s)',
                (device_id, device_id, 'online'))
    cur.execute('UPDATE devices SET status="online", last_seen=NOW() WHERE device_id=%s', (device_id,))

    cols = ', '.join(cols_all)
    ph = ', '.join(['%s'] * len(cols_all))
    upd = ', '.join(k + '=VALUES(' + k + ')' for k in cols_all)
    # 两条 INSERT 的列顺序一致，参数也一致：device_id + 数值列 + peak_at + sample_n
    params = [device_id] + vals + [peak_at, sample_n]

    cur.execute(
        'INSERT INTO realtime (device_id, updated_at, ' + cols + tail_cols + ') '
        'VALUES (%s, NOW(), ' + ph + tail_ph + ') '
        'ON DUPLICATE KEY UPDATE updated_at=NOW(), ' + upd +
        ', peak_at=VALUES(peak_at), sample_n=VALUES(sample_n)',
        params)

    # mc=0（没读到电表）的帧只用来保活，明细降频写入。
    # 现场出现过"表没接、设备每 60s 发一帧全零"，一天 1400 多条纯垃圾，
    # 30 天就是 4 万行，还会把日均值/负荷曲线整段拉向 0。
    # 但完全不写也不行 —— 否则设备在页面上就是"离线"，现场排查时看不出它其实活着。
    # 折中：realtime/在线状态照常更新，history 明细每 MC0_HISTORY_SEC 秒才落一条。
    mc0 = False
    try:
        mc0 = int(float(d.get('mc'))) == 0 if d.get('mc') is not None else False
    except (TypeError, ValueError):
        mc0 = False
    if mc0:
        now_s = time.time()
        if now_s - _mc0_last.get(device_id, 0) < MC0_HISTORY_SEC:
            conn.commit()
            cur.close()
            return
        _mc0_last[device_id] = now_s

    cur.execute(
        'INSERT INTO history (device_id, ts, ' + cols + tail_cols + ') '
        'VALUES (%s, NOW(), ' + ph + tail_ph + ')',
        params)

    save_daily_peak(cur, device_id, d, peak_at)

    conn.commit()
    cur.close()


def save_daily_peak(cur, device_id, d, peak_at):
    """当日峰值汇总 upsert（长期留存）。

    history 明细表有清理事件，而"配多大的储能"要看过去一个月甚至一年的最大负荷 ——
    峰值绝不能跟着明细一起被删掉，所以按天单独存一行，只保留极值，成本极低
    （一天一行，一年 365 行/设备）。

    取数口径：
      peak_p 合相有功峰值 kW  -> 电池 kWh / PCS kW
      peak_s 合相视在峰值 kVA -> PCS kVA（功率因数低时 kVA 明显大于 kW，按 kW 选会过载）
      peak_i 电流峰值 A       -> 核对进线开关与电缆
    """
    # mc=0 表示这一帧没读到电表，数值全是被填充的 0。
    # 这种帧必须跳过：它会把日均值/谷值整段拉低，还会让"今日峰值"看起来是 0。
    # （固件 METER_PUBLISH_WHEN_OFFLINE=1 时离线也会发帧，就是为了保持在线状态可见）
    mc = d.get('mc')
    if mc is not None:
        try:
            if int(float(mc)) == 0:
                return
        except (TypeError, ValueError):
            pass

    def g(k):
        return _num_or_none(d.get(k))

    p = g('p_total_peak')
    if p is None:
        p = g('p_total')          # 老固件没有峰值段时退回瞬时值，别让统计直接断档
    s = g('s_total_peak')
    if s is None:
        s = g('st')
    i = g('i_peak')
    if i is None:
        ics = [x for x in (g('ia'), g('ib'), g('ic')) if x is not None]
        i = max(ics) if ics else None
    cur_p = g('p_total')
    if p is None and s is None and i is None and cur_p is None:
        return

    # -999999999 / 999999999 当"负无穷/正无穷"用：
    # 列值为 NULL 时比较结果是 NULL，IF 走 else 分支保持原值，天然处理了空表首次插入。
    sql = """
        INSERT INTO daily_peak
            (device_id, day, peak_p, peak_p_at, peak_s, peak_s_at, peak_i, peak_i_at,
             pa_peak, pb_peak, pc_peak, sum_p, samples, valley_p)
        VALUES (%s, CURDATE(), %s,%s, %s,%s, %s,%s, %s,%s,%s, %s, 1, %s)
        ON DUPLICATE KEY UPDATE
            peak_p    = IF(VALUES(peak_p) > IFNULL(peak_p, -999999999), VALUES(peak_p),    peak_p),
            peak_p_at = IF(VALUES(peak_p) > IFNULL(peak_p, -999999999), VALUES(peak_p_at), peak_p_at),
            peak_s    = IF(VALUES(peak_s) > IFNULL(peak_s, -999999999), VALUES(peak_s),    peak_s),
            peak_s_at = IF(VALUES(peak_s) > IFNULL(peak_s, -999999999), VALUES(peak_s_at), peak_s_at),
            peak_i    = IF(VALUES(peak_i) > IFNULL(peak_i, -999999999), VALUES(peak_i),    peak_i),
            peak_i_at = IF(VALUES(peak_i) > IFNULL(peak_i, -999999999), VALUES(peak_i_at), peak_i_at),
            pa_peak   = IF(VALUES(pa_peak) > IFNULL(pa_peak, -999999999), VALUES(pa_peak), pa_peak),
            pb_peak   = IF(VALUES(pb_peak) > IFNULL(pb_peak, -999999999), VALUES(pb_peak), pb_peak),
            pc_peak   = IF(VALUES(pc_peak) > IFNULL(pc_peak, -999999999), VALUES(pc_peak), pc_peak),
            valley_p  = IF(VALUES(valley_p) < IFNULL(valley_p,  999999999), VALUES(valley_p), valley_p),
            sum_p     = IFNULL(sum_p, 0) + IFNULL(VALUES(sum_p), 0),
            samples   = samples + 1,
            avg_p     = (IFNULL(sum_p, 0) + IFNULL(VALUES(sum_p), 0)) / NULLIF(samples + 1, 0)
    """
    cur.execute(sql, (device_id,
                      p, peak_at if p is not None else None,
                      s, peak_at if s is not None else None,
                      i, peak_at if i is not None else None,
                      g('pa_peak'), g('pb_peak'), g('pc_peak'),
                      cur_p, cur_p))


def save_energy(device_id, d):
    """写入电度最新表（upsert）和电度历史表。单位 kWh / kvarh"""
    def _num(v):
        try:
            return float(v)
        except (TypeError, ValueError):
            return None

    vals = [_num(d.get(k)) for k in ENERGY_FIELDS]
    if all(v is None for v in vals):
        log.warning('energy frame has no readable field, device=%s', device_id)
        return

    try:
        mc = 1 if int(float(d.get('mc') or 0)) else 0
    except (TypeError, ValueError):
        mc = 0

    conn = get_conn()
    cur = conn.cursor()

    cur.execute('INSERT IGNORE INTO devices (device_id, name, status) VALUES (%s, %s, %s)',
                (device_id, device_id, 'online'))

    cols = ', '.join(ENERGY_FIELDS)
    ph = ', '.join(['%s'] * len(ENERGY_FIELDS))
    upd = ', '.join(k + '=VALUES(' + k + ')' for k in ENERGY_FIELDS)
    cur.execute(
        'INSERT INTO energy (device_id, updated_at, mc, ' + cols + ') '
        'VALUES (%s, NOW(), %s, ' + ph + ') '
        'ON DUPLICATE KEY UPDATE updated_at=NOW(), mc=VALUES(mc), ' + upd,
        [device_id, mc] + vals)

    cur.execute(
        'INSERT INTO energy_history (device_id, ts, mc, ' + cols + ') '
        'VALUES (%s, NOW(), %s, ' + ph + ')',
        [device_id, mc] + vals)

    conn.commit()
    cur.close()


def on_connect(client, userdata, flags, rc):
    log.info('MQTT connected rc=%s, subscribe %s/+/data, %s/+/energy', rc, PREFIX, PREFIX)
    client.subscribe(PREFIX + '/+/data', qos=1)
    client.subscribe(PREFIX + '/+/energy', qos=1)


def on_message(client, userdata, msg):
    topic = msg.topic
    try:
        parts = topic[len(PREFIX) + 1:].split('/')
        device_id = parts[0]
        suffix = parts[1] if len(parts) > 1 else ''
        if not device_id:
            return
        d = json.loads(msg.payload.decode('utf-8'))
        if not isinstance(d, dict):
            raise ValueError('payload is not a json object')
        if suffix == 'data':
            for k in FIELDS:
                d.setdefault(k, None)
            save_data(device_id, d)
        elif suffix == 'energy':
            for k in ENERGY_FIELDS:
                d.setdefault(k, None)
            save_energy(device_id, d)
    except Exception as e:
        # 打印 payload 片段：JSON 解析错只报 "column N" 很难定位，
        # 看到原始内容才能一眼认出（例如固件缺了浮点 printf 会输出 "ua":,）
        try:
            raw = msg.payload.decode('utf-8', 'replace')[:160]
        except Exception:
            raw = repr(msg.payload)[:160]
        log.warning('bad message %s: %s | payload=%s', topic, e, raw)


def main():
    log.info('powermon subscriber starting...')
    client = mqtt.Client(client_id='powermon-subscriber', clean_session=True)
    if MQTT_CFG.get('user'):
        client.username_pw_set(MQTT_CFG['user'], MQTT_CFG.get('pass'))
    client.on_connect = on_connect
    client.on_message = on_message
    client.reconnect_delay_set(1, 30)
    while True:
        try:
            client.connect(MQTT_CFG['host'], int(MQTT_CFG['port']), keepalive=60)
            client.loop_forever(retry_first_connection=True)
        except Exception as e:
            log.error('MQTT connection error: %s, retry in 5s', e)
            time.sleep(5)


if __name__ == '__main__':
    main()
