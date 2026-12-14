-- 峰值采集增强（配储能容量用）—— 增量脚本，在已建库上执行
-- 背景：
--   1) 固件改为「2s 采样 + 10s 上报一帧带窗口峰值」，一帧里同时有瞬时值和窗口峰值
--   2) history 表有 7 天清理事件，峰值若只落在 history 里会被删掉，
--      所以另建 daily_peak 长期汇总表（按天一行，upsert 维护），保留 3 年
-- 执行：mysql -u root power_monitor < db/peak_tables.sql
USE power_monitor;

-- ---------------------------------------------------------------------------
-- 1. 明细表加峰值列
--    命名口径：p_total_peak = 上报窗口内的合相有功峰值 kW（不是瞬时值）
--              p_total      = 窗口末尾的瞬时值（原有字段，含义不变）
-- ---------------------------------------------------------------------------
-- MariaDB 没有 ADD COLUMN IF NOT EXISTS 语法，所以本脚本重复执行会报
-- "Duplicate column name"（实测过）。用 --force 跑就会跳过继续，不影响结果：
--   mysql -u power_app -p power_monitor --force < db/peak_tables.sql
ALTER TABLE history
  ADD COLUMN p_total_peak FLOAT NULL COMMENT '窗口内合相有功峰值 kW',
  ADD COLUMN s_total_peak FLOAT NULL COMMENT '窗口内合相视在峰值 kVA',
  ADD COLUMN pa_peak      FLOAT NULL COMMENT '窗口内 A 相有功峰值 kW',
  ADD COLUMN pb_peak      FLOAT NULL COMMENT '窗口内 B 相有功峰值 kW',
  ADD COLUMN pc_peak      FLOAT NULL COMMENT '窗口内 C 相有功峰值 kW',
  ADD COLUMN i_peak       FLOAT NULL COMMENT '窗口内三相电流峰值最大者 A',
  ADD COLUMN peak_at      DATETIME NULL COMMENT '峰值发生时刻',
  ADD COLUMN sample_n     INT UNSIGNED NULL COMMENT '窗口内有效采样次数',
  ADD COLUMN mc           TINYINT NULL COMMENT '1=读到电表 0=全零填充帧';

ALTER TABLE realtime
  ADD COLUMN p_total_peak FLOAT NULL COMMENT '最近窗口合相有功峰值 kW',
  ADD COLUMN s_total_peak FLOAT NULL COMMENT '最近窗口合相视在峰值 kVA',
  ADD COLUMN pa_peak      FLOAT NULL COMMENT '最近窗口 A 相有功峰值 kW',
  ADD COLUMN pb_peak      FLOAT NULL COMMENT '最近窗口 B 相有功峰值 kW',
  ADD COLUMN pc_peak      FLOAT NULL COMMENT '最近窗口 C 相有功峰值 kW',
  ADD COLUMN i_peak       FLOAT NULL COMMENT '最近窗口三相电流峰值最大者 A',
  ADD COLUMN peak_at      DATETIME NULL COMMENT '峰值发生时刻',
  ADD COLUMN sample_n     INT UNSIGNED NULL COMMENT '窗口内有效采样次数',
  ADD COLUMN mc           TINYINT NULL COMMENT '1=读到电表 0=全零填充帧';

-- 峰值查询要按 (device_id, peak) 排序取 TopN，加个索引（重复执行报 Duplicate key）
ALTER TABLE history ADD KEY idx_dev_peak (device_id, p_total_peak);

-- ---------------------------------------------------------------------------
-- 2. 日峰值汇总（长期留存，不受 history 7 天清理影响）
--    由 subscriber 每帧 upsert：峰值取 GREATER、均值走 sum/count 增量
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS daily_peak (
  device_id  VARCHAR(64) NOT NULL,
  day        DATE NOT NULL,
  peak_p     FLOAT NULL COMMENT '当日有功峰值 kW —— 选 PCS kW 容量',
  peak_p_at  DATETIME NULL,
  peak_s     FLOAT NULL COMMENT '当日视在峰值 kVA —— 选 PCS kVA 容量',
  peak_s_at  DATETIME NULL,
  peak_i     FLOAT NULL COMMENT '当日电流峰值 A —— 核对开关/线径',
  peak_i_at  DATETIME NULL,
  pa_peak    FLOAT NULL,
  pb_peak    FLOAT NULL,
  pc_peak    FLOAT NULL COMMENT '分相峰值，看单相是否严重不平衡',
  md15       FLOAT NULL COMMENT '当日 15 分钟最大需量 kW —— 需量电费/变压器容量口径',
  md15_at    DATETIME NULL,
  avg_p      FLOAT NULL COMMENT '当日平均有功 kW',
  valley_p   FLOAT NULL COMMENT '当日谷值 kW',
  sum_p      DOUBLE NULL COMMENT '累加用，avg_p = sum_p / samples',
  samples    INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (device_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 2b. 小时聚合（长期负荷曲线）
--     明细只留 30 天，但"负荷形状"要能看一年（季节差异、典型日、扩容依据）。
--     成本极低：1 行/小时/设备 = 8760 行/年/设备 ≈ 1.6 MB。
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS hourly (
  device_id  VARCHAR(64) NOT NULL,
  hr         DATETIME NOT NULL COMMENT '整点，如 2026-09-26 16:00:00',
  mc_max     TINYINT NULL COMMENT '该小时内是否读到过电表',
  samples    INT UNSIGNED NOT NULL DEFAULT 0,
  ua_avg FLOAT, ub_avg FLOAT, uc_avg FLOAT,          -- 相电压均值 V
  ia_avg FLOAT, ib_avg FLOAT, ic_avg FLOAT,          -- 相电流均值 A
  ia_max FLOAT, ib_max FLOAT, ic_max FLOAT,          -- 相电流峰值 A
  p_avg  FLOAT, p_max  FLOAT, p_min  FLOAT,          -- 合相有功 均值/最大/最小 kW
  q_avg  FLOAT, q_max  FLOAT,                        -- 合相无功 kvar
  pf_avg FLOAT,                                      -- 功率因数均值
  p_peak FLOAT, s_peak FLOAT, i_peak FLOAT,          -- 窗口峰值：有功 kW / 视在 kVA / 电流 A
  PRIMARY KEY (device_id, hr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- ---------------------------------------------------------------------------
-- 3. history 保留期 7 天 -> 30 天
--    储能配置要看一个月的负荷形状，只留 7 天不够；
--    容量估算口径（日峰值）已由 daily_peak 永久留存，这里只是让明细多留一阵。
--    行数估算：1 条/10s = 8640 条/天/设备，30 天约 26 万行/设备，单设备 ~30MB。
-- ---------------------------------------------------------------------------
DROP EVENT IF EXISTS power_history_purge;
CREATE EVENT IF NOT EXISTS power_history_purge
ON SCHEDULE EVERY 1 HOUR
DO DELETE FROM history WHERE ts < NOW() - INTERVAL 30 DAY;

-- ---------------------------------------------------------------------------
-- 4. 每天 00:10 回填前一天的 15 分钟最大需量（md15）
--    口径：把当天按 900s 分桶求平均功率，取最大的那个桶 —— 即需量表/供电局的 MD 口径
--    （瞬时峰值会被短时冲击拉高，配储能时 PCS 按 peak_s 选、容量按 md15 核）
--    注：CREATE EVENT 需要 SUPER 权限，用 root 执行；power_app 没权限。
-- ---------------------------------------------------------------------------
DROP EVENT IF EXISTS power_daily_md15;
CREATE EVENT IF NOT EXISTS power_daily_md15
ON SCHEDULE EVERY 1 DAY
  STARTS (CURDATE() + INTERVAL 1 DAY + INTERVAL 10 MINUTE)
DO
  UPDATE daily_peak dp
  JOIN (
      SELECT device_id, MAX(avg_p) AS md,
             SUBSTRING_INDEX(GROUP_CONCAT(bucket ORDER BY avg_p DESC SEPARATOR '|'), '|', 1) AS at
      FROM (
          SELECT device_id,
                 UNIX_TIMESTAMP(ts) DIV 900 AS bucket,
                 AVG(p_total) AS avg_p
          FROM history
          WHERE ts >= CURDATE() - INTERVAL 1 DAY
            AND ts <  CURDATE()
            AND p_total IS NOT NULL
          GROUP BY device_id, UNIX_TIMESTAMP(ts) DIV 900
      ) b
      GROUP BY device_id
  ) x ON x.device_id = dp.device_id
  SET dp.md15 = x.md,
      dp.md15_at = FROM_UNIXTIME(CAST(x.at AS UNSIGNED) * 900)
  WHERE dp.day = CURDATE() - INTERVAL 1 DAY;
