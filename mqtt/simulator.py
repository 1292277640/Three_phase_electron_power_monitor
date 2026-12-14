#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
powermon 演示数据源（模拟三相电表）—— 真实设备没接通时给平台喂"像真的"负荷数据。

设计原则：
  1. 用独立的 device_id（PM-001 / PM-002），与真实设备完全隔离，随时可停；
  2. 帧结构与固件完全一致（含 mc / 窗口峰值 ppk,spk,ipk / 电度 16 字段），
     这样演示看到的就是真实设备将来的样子，不用为演示改平台代码；
  3. 负荷模型带"电机启动尖峰"：尖峰只持续 2~8 秒，10s 瞬时采样经常抓不到，
     而固件 2s 窗口峰值能抓到 —— 页面上 ppk 明显大于 p_total，正是这套系统的卖点。

用法：
  python3 simulator.py                 # 常驻：2s 采样、10s 一帧 data、整点+半点一帧 energy
  python3 simulator.py --once          # 只发一轮（每设备 1 帧 data + 1 帧 energy），验证链路用
  python3 simulator.py --interval 10   # 覆盖发布间隔（秒，默认 10）
  python3 simulator.py --device PM-001 # 只跑指定设备
  python3 simulator.py --scale 1.5     # 整体负荷放大 1.5 倍
  python3 simulator.py --no-spike      # 关掉启动尖峰（对比"抓峰值/不抓峰值"的差异）
  python3 simulator.py seed 7          # 直接写库补 7 天历史（hourly + daily_peak + history），
                                       # 让"日峰值趋势 / 负荷曲线"页签一上来就有内容
  python3 simulator.py seed 7 --no-history   # 只补 hourly + daily_peak，不写明细

停：systemctl stop powermon-simulator
真实设备接入后：systemctl disable powermon-simulator
"""
import argparse
import datetime as dt
import json
import math
import os
import random
import sys
import time

import paho.mqtt.client as mqtt

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
with open(os.path.join(BASE_DIR, '..', 'config', 'settings.json'), encoding='utf-8') as f:
    CFG = json.load(f)

MQTT_CFG = CFG['mqtt']
DB_CFG = CFG['db']
PREFIX = str(MQTT_CFG.get('topic_prefix', 'powermon')).strip('/')

# ---------------------------------------------------------------------------
# 设备与负荷模型
# ---------------------------------------------------------------------------
DEVICES = [
    {'id': 'PM-001', 'base_kw': 120.0, 'phase': 0.0},   # 1#配电房（主进线）
    {'id': 'PM-002', 'base_kw': 72.0, 'phase': 2.1},    # 2#配电房（车间）
]

# 24 小时负荷系数：两班制工厂 + 夜间保安负荷（0~23 点）
HOURLY_FACTOR = [
    0.18, 0.16, 0.15, 0.15, 0.16, 0.22,          # 0-5  夜间保安
    0.38, 0.65, 0.90, 0.96, 0.99, 0.93,          # 6-11 早班
    0.55, 0.80, 0.96, 0.98, 0.94, 0.86,          # 12-17 下午班（12 点午休掉下来）
    0.62, 0.54, 0.49, 0.41, 0.31, 0.22,          # 18-23 晚间收尾
]

SAMPLE_SEC = 2          # 内部采样周期（与固件 TASK_METER_POLL_SEC 一致）
SPIKE_P_PER_SAMPLE = 0.025  # 每个采样点发生"电机启动"的概率（约每 80s 一次）


def load_factor(hour, minute, phase=0.0):
    """按时刻插值出负荷系数，再加一点正弦扰动，避免整点台阶太生硬"""
    h = (hour + minute / 60.0) % 24.0
    i = int(h)
    nxt = (i + 1) % 24
    frac = h - i
    base = HOURLY_FACTOR[i] * (1 - frac) + HOURLY_FACTOR[nxt] * frac
    ripple = 0.03 * math.sin(h / 24.0 * 2 * math.pi * 3 + phase)
    return max(0.05, base + ripple)


class Dev(object):
    """一台模拟电表的运行时状态"""

    def __init__(self, spec, scale=1.0, spike=True):
        self.id = spec['id']
        self.base_kw = spec['base_kw'] * scale
        self.phase = spec['phase']
        self.spike_on = spike
        # 尖峰状态
        self.spike_left = 0.0        # 剩余持续秒数
        self.spike_amp = 1.0
        self.spike_ph = 'a'
        # 电度累计（kWh），起始值给得像一块跑了很久的表
        self.epf = {'a': 41230.0, 'b': 39880.0, 'c': 40510.0}
        self.eqr = 0.0
        self.eqf = {'a': 7420.0, 'b': 7190.0, 'c': 7300.0}
        self.last_slot = None
        # 峰值窗口
        self.win = []

    @staticmethod
    def day_factor(ts):
        """按日期给出 0.88~1.12 的负荷系数，模拟排产/天气造成的日间差异。
        用日期序数做确定性取值 —— 否则 seed 每次重跑数字都不一样。"""
        return 0.88 + (dt.date.fromtimestamp(ts).toordinal() % 29) / 29.0 * 0.24

    # ---- 采样 ----
    def sample(self, ts):
        """生成一个采样点（等效固件 2s 读一次表）"""
        lt = time.localtime(ts)
        lf = load_factor(lt.tm_hour, lt.tm_min, self.phase)

        # 启动尖峰：短时、大概率落在某一相，10s 采样经常整个错过
        if self.spike_on and self.spike_left <= 0 and random.random() < SPIKE_P_PER_SAMPLE:
            if random.random() < 0.10:
                self.spike_amp = random.uniform(1.35, 1.65)    # 大电机/压缩机启动
            else:
                self.spike_amp = random.uniform(1.06, 1.25)    # 普通启停
            self.spike_left = random.uniform(2.0, 8.0)
            self.spike_ph = random.choice(('a', 'b', 'c'))
        amp = 1.0
        if self.spike_left > 0:
            amp = self.spike_amp
            self.spike_left -= SAMPLE_SEC

        # 日间差异（排产/天气）：按日期确定性取值，seed 重跑结果才一致
        p_kw = self.base_kw * lf * amp * self.day_factor(ts) * (1 + random.uniform(-0.025, 0.025))
        # 轻载时功率因数偏低（感性负载占比高）
        pf = 0.86 + 0.11 * min(1.0, lf / 0.9) + random.uniform(-0.008, 0.008)
        pf = max(0.75, min(0.99, pf))

        # 三相不平衡：B 相略重、C 相略轻，尖峰相再叠一份
        w = {'a': 0.340, 'b': 0.335, 'c': 0.325}
        if amp > 1.0:
            w[self.spike_ph] += 0.16
            s = sum(w.values())
            for k in w:
                w[k] /= s
        s = sum(w.values())
        w = {k: v / s for k, v in w.items()}

        out = {'p': {}, 'i': {}, 'u': {}, 'q': {}}
        p_sum = 0.0
        s_sum = 0.0
        for i, ph in enumerate(('a', 'b', 'c')):
            p_ph = p_kw * w[ph] * (1 + random.uniform(-0.02, 0.02))
            u_ph = 220.0 * (1 + random.uniform(-0.012, 0.012)) + (1.2 if i == 1 else -0.8 if i == 2 else 0.0)
            i_ph = p_ph * 1000.0 / (u_ph * pf)
            s_ph = p_ph / pf
            q_ph = math.sqrt(max(s_ph * s_ph - p_ph * p_ph, 0.0))
            out['p'][ph] = p_ph
            out['q'][ph] = q_ph
            out['i'][ph] = i_ph
            out['u'][ph] = u_ph
            p_sum += p_ph
            s_sum += s_ph

        s_tot = p_sum / pf
        q_tot = math.sqrt(max(s_tot * s_tot - p_sum * p_sum, 0.0))
        out.update({
            'p_total': p_sum, 'q_total': q_tot, 's_total': s_tot, 'pf': pf,
            'freq': 50.0 + random.uniform(-0.05, 0.05),
            'i_max': max(out['i'].values()),
            'u_line': math.sqrt(3) * sum(out['u'].values()) / 3.0,
        })
        # 电度按实际功率积分（kWh）
        dt_h = SAMPLE_SEC / 3600.0
        for ph in ('a', 'b', 'c'):
            self.epf[ph] += out['p'][ph] * dt_h
            self.eqf[ph] += out['q'][ph] * dt_h
        return out

    # ---- 帧构造 ----
    def data_frame(self, now_ts, mt_ts):
        """一帧遥测：瞬时值 + 10s 窗口内的峰值（与固件口径一致）"""
        s = self.win[-1]
        w = self.win
        p_pk = max(x['p_total'] for x in w)
        s_pk = max(x['s_total'] for x in w)
        i_pk = max(x['i_max'] for x in w)
        # 峰值发生时刻 = 窗口里第一个达到峰值的采样点时间
        n = len(w)
        idx = next(i for i, x in enumerate(w) if x['p_total'] >= p_pk - 1e-9)
        pk_at = int(mt_ts - (n - 1 - idx) * SAMPLE_SEC)

        d = {
            'ua': r3(s['u']['a']), 'ub': r3(s['u']['b']), 'uc': r3(s['u']['c']),
            'ia': r2(s['i']['a']), 'ib': r2(s['i']['b']), 'ic': r2(s['i']['c']),
            'pa': r3(s['p']['a']), 'pb': r3(s['p']['b']), 'pc': r3(s['p']['c']),
            'p_total': r3(s['p_total']),
            'qa': r3(s['q']['a']), 'qb': r3(s['q']['b']), 'qc': r3(s['q']['c']),
            'q_total': r3(s['q_total']),
            'pf': r3(s['pf']), 'freq': r3(s['freq']),
            'uab': r2(s['u_line']), 'ubc': r2(s['u_line']), 'uca': r2(s['u_line']),
            'mc': 1,
            'ts': int(now_ts), 'mt': int(mt_ts),
            # 窗口峰值段（2s 采样，10s 上报）：ppk 通常大于 p_total，这就是抓峰值的价值
            'ppk': r3(p_pk), 'spk': r3(s_pk),
            'pka': r3(max(x['p']['a'] for x in w)),
            'pkb': r3(max(x['p']['b'] for x in w)),
            'pkc': r3(max(x['p']['c'] for x in w)),
            'ipk': r2(i_pk),
            'pkat': pk_at, 'ns': n,
        }
        self.win = []
        return d

    def energy_frame(self, now_ts):
        e = {'mc': 1, 'ts': int(now_ts)}
        for suf, src in (('epf', self.epf), ('eqf', self.eqf)):
            tot = 0.0
            for ph in ('a', 'b', 'c'):
                e['%s_%s' % (suf, ph)] = r3(src[ph])
                tot += src[ph]
            e['%s_t' % suf] = r3(tot)
        for suf in ('epr', 'eqr'):
            for ph in ('a', 'b', 'c', 't'):
                e['%s_%s' % (suf, ph)] = 0.0     # 无光伏/无回馈，反向为 0
        return e

    def slot(self, ts):
        lt = time.localtime(ts)
        return (lt.tm_hour, 0 if lt.tm_min < 30 else 30)


def r2(v):
    return round(float(v), 2)


def r3(v):
    return round(float(v), 3)


# ---------------------------------------------------------------------------
# 实时发布
# ---------------------------------------------------------------------------
def run(args):
    devs = [Dev(d, args.scale, not args.no_spike) for d in DEVICES]
    if args.device:
        devs = [d for d in devs if d.id == args.device]
        if not devs:
            print('no such device: %s' % args.device)
            return 1

    client = mqtt.Client(client_id='powermon-simulator')
    if MQTT_CFG.get('user'):
        client.username_pw_set(MQTT_CFG['user'], MQTT_CFG.get('pass'))
    client.connect(MQTT_CFG['host'], int(MQTT_CFG['port']), keepalive=60)
    client.loop_start()
    print('simulator: %s -> %s/{%s}/data  interval=%ss scale=%.2f spike=%s'
          % (MQTT_CFG['host'], PREFIX, ','.join(d.id for d in devs),
             args.interval, args.scale, (not args.no_spike)))

    n = 0
    try:
        while True:
            now = time.time()
            if args.once:
                # 先攒满一个窗口再发，否则那一帧只有 1 个采样、峰值段没有意义
                for _ in range(max(1, args.interval // SAMPLE_SEC)):
                    for d in devs:
                        d.win.append(d.sample(now))
            for d in devs:
                d.win.append(d.sample(now))
                if len(d.win) * SAMPLE_SEC >= args.interval:
                    payload = json.dumps(d.data_frame(now, now - (len(d.win) - 1) * SAMPLE_SEC))
                    client.publish('%s/%s/data' % (PREFIX, d.id), payload, qos=1)
                sl = d.slot(now)
                if d.last_slot != sl:
                    d.last_slot = sl
                    client.publish('%s/%s/energy' % (PREFIX, d.id),
                                   json.dumps(d.energy_frame(now)), qos=1)
            n += 1
            if args.once:
                break
            if n % 150 == 0:
                print('published %d samples (~%d min)' % (n, n * SAMPLE_SEC // 60))
            time.sleep(SAMPLE_SEC)
    except KeyboardInterrupt:
        pass
    finally:
        client.loop_stop()
        client.disconnect()
    return 0


# ---------------------------------------------------------------------------
# 历史补数：让"日峰值趋势 / 负荷曲线"页签一上来就有内容
# ---------------------------------------------------------------------------
def seed(days, with_history=True):
    import pymysql

    conn = pymysql.connect(host=DB_CFG['host'], port=int(DB_CFG['port']),
                           user=DB_CFG['user'], password=DB_CFG['pass'],
                           database=DB_CFG['name'], charset='utf8mb4', autocommit=True)
    cur = conn.cursor()
    today = dt.date.today()

    for spec in DEVICES:
        dev = Dev(spec)
        cur.execute('INSERT IGNORE INTO devices (device_id, name, status) VALUES (%s,%s,%s)',
                    (dev.id, dev.id, 'online'))
        for k in range(days, 0, -1):
            day = today - dt.timedelta(days=k)
            hr_vals = []          # 每小时的 (p_avg, p_max, p_min, ...)
            day_p, day_s, day_i = 0.0, 0.0, 0.0
            day_pk_at = None
            p_samples = []
            buckets = {}         # 15 分钟桶 -> [p, ...]，用于算 MD

            for h in range(24):
                p_list, i_list, q_list, pf_list = [], [], [], []
                pk_p, pk_s, pk_i = 0.0, 0.0, 0.0
                for m in range(0, 60, 1):        # 每分钟一个代表值
                    ts = time.mktime(dt.datetime.combine(day, dt.time(h, m)).timetuple())
                    s = dev.sample(ts)
                    if not with_history:
                        # 只补聚合：把尖峰概率提高，保证小时 max 里能体现尖峰
                        for _ in range(30):
                            s2 = dev.sample(ts)
                            pk_p = max(pk_p, s2['p_total'])
                            pk_s = max(pk_s, s2['s_total'])
                            pk_i = max(pk_i, s2['i_max'])
                    p_list.append(s['p_total'])
                    i_list.append(s['i_max'])
                    q_list.append(s['q_total'])
                    pf_list.append(s['pf'])
                    pk_p = max(pk_p, s['p_total'])
                    pk_s = max(pk_s, s['s_total'])
                    pk_i = max(pk_i, s['i_max'])
                    b = (h * 60 + m) // 15
                    buckets.setdefault(b, []).append(s['p_total'])
                    p_samples.append(s['p_total'])

                    if with_history:
                        cur.execute(
                            'INSERT INTO history (device_id, ts, ua,ub,uc, ia,ib,ic, '
                            'pa,pb,pc,p_total, qa,qb,qc,q_total, pf,freq, uab,ubc,uca, '
                            'p_total_peak,s_total_peak,pa_peak,pb_peak,pc_peak,i_peak, '
                            'peak_at, sample_n, mc) VALUES '
                            '(%s,%s, %s,%s,%s, %s,%s,%s, %s,%s,%s,%s, %s,%s,%s,%s, %s,%s, '
                            '%s,%s,%s, %s,%s,%s,%s,%s,%s, %s,%s, 1)',
                            (dev.id, dt.datetime.combine(day, dt.time(h, m)),
                             r2(s['u']['a']), r2(s['u']['b']), r2(s['u']['c']),
                             r2(s['i']['a']), r2(s['i']['b']), r2(s['i']['c']),
                             r3(s['p']['a']), r3(s['p']['b']), r3(s['p']['c']), r3(s['p_total']),
                             r3(s['q']['a']), r3(s['q']['b']), r3(s['q']['c']), r3(s['q_total']),
                             r3(s['pf']), r3(s['freq']),
                             r2(s['u_line']), r2(s['u_line']), r2(s['u_line']),
                             r3(pk_p), r3(pk_s), r3(s['p']['a']), r3(s['p']['b']), r3(s['p']['c']),
                             r2(pk_i),
                             dt.datetime.combine(day, dt.time(h, m)), 30))

                cur.execute(
                    'REPLACE INTO hourly (device_id, hr, mc_max, samples, '
                    'ua_avg,ub_avg,uc_avg, ia_avg,ib_avg,ic_avg, ia_max,ib_max,ic_max, '
                    'p_avg,p_max,p_min, q_avg,q_max, pf_avg, p_peak,s_peak,i_peak) VALUES '
                    '(%s,%s,1,%s, %s,%s,%s, %s,%s,%s, %s,%s,%s, %s,%s,%s, %s,%s,%s, %s,%s,%s)',
                    (dev.id, dt.datetime.combine(day, dt.time(h)), len(p_list),
                     220.0, 220.0, 220.0,
                     r2(sum(i_list) / len(i_list)), r2(sum(i_list) / len(i_list)),
                     r2(sum(i_list) / len(i_list)),
                     r2(max(i_list)), r2(max(i_list)), r2(max(i_list)),
                     r3(sum(p_list) / len(p_list)), r3(max(p_list)), r3(min(p_list)),
                     r3(sum(q_list) / len(q_list)), r3(max(q_list)),
                     r3(sum(pf_list) / len(pf_list)),
                     r3(pk_p), r3(pk_s), r2(pk_i)))

                if pk_p > day_p:
                    day_p, day_s, day_i = pk_p, pk_s, pk_i
                    day_pk_at = dt.datetime.combine(day, dt.time(h, 30))

            md15 = max(sum(v) / len(v) for v in buckets.values())
            md15_at = dt.datetime.combine(day, dt.time(
                max(buckets, key=lambda b: sum(buckets[b]) / len(buckets[b])) // 4, 0))
            cur.execute(
                'REPLACE INTO daily_peak (device_id, day, peak_p, peak_p_at, peak_s, peak_s_at, '
                'peak_i, peak_i_at, pa_peak, pb_peak, pc_peak, md15, md15_at, avg_p, valley_p, '
                'sum_p, samples, src) VALUES '
                '(%s,%s, %s,%s, %s,%s, %s,%s, %s,%s,%s, %s,%s, %s,%s, %s,%s, 2)',
                (dev.id, day,
                 r3(day_p), day_pk_at, r3(day_s), day_pk_at, r2(day_i), day_pk_at,
                 r3(day_p / 3.0), r3(day_p / 3.0), r3(day_p / 3.0),
                 r3(md15), md15_at,
                 r3(sum(p_samples) / len(p_samples)), r3(min(p_samples)),
                 r3(sum(p_samples) / 60.0), len(p_samples)))
            print('%s %s  peak=%.1f kW  md15=%.1f kW  avg=%.1f kW'
                  % (dev.id, day, day_p, md15, sum(p_samples) / len(p_samples)))
    cur.close()
    conn.close()
    print('seed done')
    return 0


def main():
    ap = argparse.ArgumentParser(description='powermon 演示数据源')
    ap.add_argument('cmd', nargs='?', default='run', choices=['run', 'seed'])
    ap.add_argument('days', nargs='?', type=int, default=7)
    ap.add_argument('--once', action='store_true', help='只发一轮就退出')
    ap.add_argument('--interval', type=int, default=10, help='发布间隔（秒）')
    ap.add_argument('--device', default='', help='只跑指定设备')
    ap.add_argument('--scale', type=float, default=1.0, help='负荷倍率')
    ap.add_argument('--no-spike', action='store_true', help='关闭启动尖峰')
    ap.add_argument('--no-history', action='store_true', help='seed 时不写明细')
    args = ap.parse_args()

    if args.cmd == 'seed':
        return seed(args.days, not args.no_history)
    return run(args)


if __name__ == '__main__':
    sys.exit(main())
