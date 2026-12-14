#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""峰值运维任务

    python3 peak_jobs.py backfill [days]      # 从 history 回填日峰值（老数据，10s 瞬时口径）
    python3 peak_jobs.py md15 [YYYY-MM-DD]    # 算某日 15 分钟最大需量，写回 daily_peak（默认昨天）
    python3 peak_jobs.py purge [days]         # 清理 N 天前的 history 明细（默认 30）
    python3 peak_jobs.py hourly [hours]       # 明细按整点聚合成 hourly 长期曲线（默认最近 2 小时）

为什么这些活不在数据库里用 EVENT 做：
  本机 MariaDB 的 event_scheduler = OFF，而 SET GLOBAL 需要 SUPER 权限，
  业务账号 power_app 只有库级权限（CREATE EVENT 能建、但调度器不开就不会跑）。
  所以改走 Linux cron，用 power_app 连接，权限刚好够。
"""
import os
import sys
import json
import datetime

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
with open(os.path.join(BASE, 'config', 'settings.json'), 'r', encoding='utf-8') as f:
    DB = json.load(f)['db']

import pymysql


def conn():
    return pymysql.connect(host=DB['host'], port=int(DB['port']), user=DB['user'],
                           password=DB['pass'], database=DB['name'],
                           charset='utf8mb4', autocommit=True)


def devices(cur):
    cur.execute("SELECT device_id FROM devices")
    return [r[0] for r in cur.fetchall()]


def day_range(d):
    return d.strftime('%Y-%m-%d 00:00:00'), d.strftime('%Y-%m-%d 23:59:59')


def backfill(days=30):
    """把 history 里已有的明细按天聚合成 daily_peak。

    注意口径：老固件是「10s 采一次、上报的就是这一次的瞬时值」，
    所以这里的 peak 是 10s 采样峰值，会比真实峰值偏低（尖峰可能落在两次采样之间）。
    新固件（2s 采样取窗口 max）上线后用 src=1 的数据，比这个准。
    INSERT IGNORE：当天已有 src=1 的记录时不覆盖，别把准的数据冲掉。
    """
    days = int(days)
    today = datetime.date.today()
    c = conn()
    cur = c.cursor()
    n = 0
    for dev in devices(cur):
        for i in range(days, -1, -1):
            d = today - datetime.timedelta(days=i)
            s, e = day_range(d)
            sql = """
                INSERT IGNORE INTO daily_peak
                    (device_id, day, peak_p, peak_p_at, peak_i,
                     pa_peak, pb_peak, pc_peak, avg_p, valley_p, sum_p, samples, src)
                SELECT %s, %s,
                       MAX(p_total),
                       (SELECT ts FROM history h2
                        WHERE h2.device_id = %s AND h2.ts >= %s AND h2.ts <= %s
                          AND h2.p_total IS NOT NULL
                        ORDER BY h2.p_total DESC LIMIT 1),
                       MAX(GREATEST(COALESCE(ia,0), COALESCE(ib,0), COALESCE(ic,0))),
                       MAX(pa), MAX(pb), MAX(pc),
                       AVG(p_total), MIN(p_total), SUM(p_total), COUNT(*), 2
                FROM history
                WHERE device_id = %s AND ts >= %s AND ts <= %s AND p_total IS NOT NULL
                HAVING COUNT(*) > 0 AND MAX(COALESCE(ua, 0)) > 1
            """
            # 两个 HAVING 条件都是必须的：
            #   1) 聚合查询没有 GROUP BY 时，即使 WHERE 匹配 0 行也会返回一行
            #      （MAX=NULL / COUNT=0），不加的话每天都会插一条空记录
            #   2) 电压 > 1V 才算"表真的在线"—— 历史行没有 mc 标记，
            #      而表没接时上报的是全零帧，用电压能可靠地把它们排除掉
            #      （接了表就算没负载，相电压也是 220V 左右）
            n += cur.execute(sql, (dev, d.isoformat(), dev, s, e, dev, s, e))
    cur.close()
    print('backfill done, %d day-rows written/kept' % n)


def md15(day=None):
    """15 分钟最大需量：按 900s 分桶求平均功率，取最大的那个桶。

    这是供电局需量电费 / 变压器容量的口径，和瞬时峰值不是一回事：
    瞬时峰值会被电机启动这类秒级冲击拉高，配储能时 PCS 功率按瞬时峰值选、
    容量与需量按 md15 核。
    """
    d = datetime.datetime.strptime(day, '%Y-%m-%d').date() if day else \
        datetime.date.today() - datetime.timedelta(days=1)
    s, e = day_range(d)
    c = conn()
    cur = c.cursor()
    n = 0
    for dev in devices(cur):
        cur.execute(
            "SELECT MAX(avg_p) AS md, b FROM ("
            "  SELECT AVG(p_total) AS avg_p, UNIX_TIMESTAMP(ts) DIV 900 AS b"
            "  FROM history WHERE device_id=%s AND ts>=%s AND ts<=%s AND p_total IS NOT NULL"
            "       AND (ua IS NULL OR ua > 1)"   # 排除表没接时的全零帧
            "  GROUP BY UNIX_TIMESTAMP(ts) DIV 900) x"
            " ORDER BY avg_p DESC LIMIT 1", (dev, s, e))
        r = cur.fetchone()
        if not r or r[0] is None:
            continue
        cur.execute(
            "UPDATE daily_peak SET md15=%s, md15_at=FROM_UNIXTIME(%s)"
            " WHERE device_id=%s AND day=%s", (r[0], int(r[1]) * 900, dev, d.isoformat()))
        n += 1
    cur.close()
    print('md15 done for %s, %d device(s)' % (d.isoformat(), n))


def purge(days=30):
    """history 明细只留 N 天；日峰值在 daily_peak、小时曲线在 hourly，都不受影响。

    注意：本机 innodb_file_per_table = OFF，所有表都在共享表空间 ibdata1 里，
    DELETE 不会把空间还给文件系统（会被 ibdata1 复用，所以稳态只会停在峰值大小，
    不会无限涨）。真要回收只能 mysqldump + 重建库，需要 root。
    """
    c = conn()
    cur = c.cursor()
    n = cur.execute("DELETE FROM history WHERE ts < NOW() - INTERVAL %s DAY", (int(days),))
    cur.close()
    print('purge done, %d rows deleted' % n)


def hourly(hours=2):
    """把明细按整点聚合成 hourly 表 —— 长期负荷曲线。

    明细留 30 天就够了（再久意义不大且占地方），但"负荷形状"要能看一年：
    季节差异、典型日曲线、扩容依据都靠它。
    成本极低：1 行/小时/设备 = 8760 行/年/设备 ≈ 1.6 MB，几乎是免费的。
    REPLACE INTO：整点过后重算一次即可覆盖，不用写一堆 ON DUPLICATE。
    """
    now = datetime.datetime.now().replace(minute=0, second=0, microsecond=0)
    c = conn()
    cur = c.cursor()
    n = 0
    for k in range(int(hours), 0, -1):
        s = now - datetime.timedelta(hours=k)
        e = s + datetime.timedelta(hours=1)
        sql = """
            REPLACE INTO hourly
                (device_id, hr, mc_max, samples,
                 ua_avg, ub_avg, uc_avg,
                 ia_avg, ib_avg, ic_avg, ia_max, ib_max, ic_max,
                 p_avg, p_max, p_min, q_avg, q_max, pf_avg,
                 p_peak, s_peak, i_peak)
            SELECT device_id, %s, MAX(mc), COUNT(*),
                   AVG(ua), AVG(ub), AVG(uc),
                   AVG(ia), AVG(ib), AVG(ic), MAX(ia), MAX(ib), MAX(ic),
                   AVG(p_total), MAX(p_total), MIN(p_total),
                   AVG(q_total), MAX(q_total), AVG(pf),
                   MAX(p_total_peak), MAX(s_total_peak), MAX(i_peak)
            FROM history
            WHERE ts >= %s AND ts < %s AND (ua IS NULL OR ua > 1)
            GROUP BY device_id
            HAVING COUNT(*) > 0
        """
        n += cur.execute(sql, (s.strftime('%Y-%m-%d %H:00:00'),
                               s.strftime('%Y-%m-%d %H:%M:%S'),
                               e.strftime('%Y-%m-%d %H:%M:%S')))
    cur.close()
    print('hourly done, %d hour-row(s) written' % n)


if __name__ == '__main__':
    cmd = sys.argv[1] if len(sys.argv) > 1 else 'md15'
    if cmd == 'backfill':
        backfill(int(sys.argv[2]) if len(sys.argv) > 2 else 30)
    elif cmd == 'md15':
        md15(sys.argv[2] if len(sys.argv) > 2 else None)
    elif cmd == 'purge':
        purge(int(sys.argv[2]) if len(sys.argv) > 2 else 30)
    elif cmd == 'hourly':
        hourly(int(sys.argv[2]) if len(sys.argv) > 2 else 2)
    else:
        print(__doc__)
