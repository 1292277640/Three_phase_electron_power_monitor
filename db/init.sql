-- 三相用电功率实时监控 - 数据库初始化脚本
-- 适用 MariaDB 5.5+，在服务器上以 root 执行

CREATE DATABASE IF NOT EXISTS power_monitor DEFAULT CHARACTER SET utf8 COLLATE utf8_general_ci;

-- MariaDB 5.5 兼容：GRANT ... IDENTIFIED BY 可在用户不存在时自动创建
GRANT ALL PRIVILEGES ON power_monitor.* TO 'power_app'@'localhost' IDENTIFIED BY 'PowerApp_2026';
FLUSH PRIVILEGES;

USE power_monitor;

-- 监控设备（三相电表/采集网关）
CREATE TABLE IF NOT EXISTS devices (
  device_id  VARCHAR(64) PRIMARY KEY,
  name       VARCHAR(128) NOT NULL DEFAULT '',
  location   VARCHAR(128) NOT NULL DEFAULT '',
  status     VARCHAR(16)  NOT NULL DEFAULT 'offline',
  last_seen  DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 实时数据（每设备一行，最新值）
CREATE TABLE IF NOT EXISTS realtime (
  device_id  VARCHAR(64) PRIMARY KEY,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ua FLOAT, ub FLOAT, uc FLOAT,            -- 相电压 V
  ia FLOAT, ib FLOAT, ic FLOAT,            -- 相电流 A
  pa FLOAT, pb FLOAT, pc FLOAT,            -- 相有功 kW
  p_total FLOAT,                           -- 总有功 kW
  qa FLOAT, qb FLOAT, qc FLOAT,            -- 相无功 kvar
  q_total FLOAT,                           -- 总无功 kvar
  pf FLOAT,                                -- 功率因数
  freq FLOAT,                              -- 频率 Hz
  uab FLOAT, ubc FLOAT, uca FLOAT,         -- 线电压 V
  mc TINYINT NULL,                         -- 1=读到电表  0=全零填充帧（区分"真停了"和"表没读到"）
  -- 以下为窗口峰值（固件 2s 采样、10s 上报一帧带窗口内最大值）
  p_total_peak FLOAT,                      -- 合相有功峰值 kW   决定电池/PCS 的 kW
  s_total_peak FLOAT,                      -- 合相视在峰值 kVA  决定 PCS 的 kVA
  pa_peak FLOAT, pb_peak FLOAT, pc_peak FLOAT,
  i_peak FLOAT,                            -- 三相电流峰值最大者 A
  peak_at DATETIME,                        -- 峰值发生时刻
  sample_n INT UNSIGNED                    -- 窗口内有效采样次数
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 历史数据
CREATE TABLE IF NOT EXISTS history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id VARCHAR(64) NOT NULL,
  ts TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ua FLOAT, ub FLOAT, uc FLOAT,
  ia FLOAT, ib FLOAT, ic FLOAT,
  pa FLOAT, pb FLOAT, pc FLOAT, p_total FLOAT,
  qa FLOAT, qb FLOAT, qc FLOAT, q_total FLOAT,
  pf FLOAT, freq FLOAT,
  uab FLOAT, ubc FLOAT, uca FLOAT,
  mc TINYINT NULL,                         -- 1=读到电表  0=全零填充帧
  p_total_peak FLOAT, s_total_peak FLOAT,
  pa_peak FLOAT, pb_peak FLOAT, pc_peak FLOAT,
  i_peak FLOAT, peak_at DATETIME, sample_n INT UNSIGNED,
  KEY idx_dev_ts (device_id, ts),
  KEY idx_dev_peak (device_id, p_total_peak)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 日峰值汇总（长期留存，配储能容量用）
-- history 明细有清理策略，峰值绝不能跟着明细一起被删，所以按天单独存一行。
-- 由 mqtt/subscriber.py 每帧 upsert；历史回填走 tools/peak_jobs.py backfill。
CREATE TABLE IF NOT EXISTS daily_peak (
  device_id  VARCHAR(64) NOT NULL,
  day        DATE NOT NULL,
  peak_p     FLOAT NULL COMMENT '当日有功峰值 kW —— 选电池/PCS kW',
  peak_p_at  DATETIME NULL,
  peak_s     FLOAT NULL COMMENT '当日视在峰值 kVA —— 选 PCS kVA',
  peak_s_at  DATETIME NULL,
  peak_i     FLOAT NULL COMMENT '当日电流峰值 A —— 核对开关/线径',
  peak_i_at  DATETIME NULL,
  pa_peak    FLOAT NULL, pb_peak FLOAT NULL, pc_peak FLOAT NULL,
  md15       FLOAT NULL COMMENT '当日 15 分钟最大需量 kW —— 需量电费口径',
  md15_at    DATETIME NULL,
  avg_p      FLOAT NULL,
  valley_p   FLOAT NULL,
  sum_p      DOUBLE NULL COMMENT '累加用，avg_p = sum_p / samples',
  samples    INT UNSIGNED NOT NULL DEFAULT 0,
  src        TINYINT NOT NULL DEFAULT 1 COMMENT '1=窗口峰值(2s采样) 2=历史回填(10s瞬时口径)',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (device_id, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 小时聚合（长期负荷曲线）
-- 明细只留 30 天，但负荷形状要能看一年：季节差异、典型日曲线、扩容依据都靠它。
-- 成本极低：1 行/小时/设备 = 8760 行/年/设备 ≈ 1.6 MB。
-- 由 tools/peak_jobs.py hourly 每小时生成（cron: 5 * * * *）。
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
  p_peak FLOAT, s_peak FLOAT, i_peak FLOAT,          -- 窗口峰值 有功kW / 视在kVA / 电流A
  PRIMARY KEY (device_id, hr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 电度（最新值，每设备一行）
-- 上报节奏：整点 + 半点各一次（一天 48 次），由固件 TASK_ENERGY_PERIOD_MIN=30 决定
-- 字段口径（固件 build_energy()）：
--   epf_* 正向有功 kWh   epr_* 反向有功 kWh
--   eqf_* 正向无功 kvarh eqr_* 反向无功 kvarh
--   后缀 _a/_b/_c 为分相，_t 为合相
-- 单位是 kWh / kvarh（固件已按 0.001 分辨率换算成物理量），不是原始寄存器值
CREATE TABLE IF NOT EXISTS energy (
  device_id  VARCHAR(64) PRIMARY KEY,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  mc         TINYINT UNSIGNED NOT NULL DEFAULT 0,   -- 1=读到表, 0=未读到（数值为全零填充）
  epf_a DECIMAL(18,3), epf_b DECIMAL(18,3), epf_c DECIMAL(18,3), epf_t DECIMAL(18,3),
  epr_a DECIMAL(18,3), epr_b DECIMAL(18,3), epr_c DECIMAL(18,3), epr_t DECIMAL(18,3),
  eqf_a DECIMAL(18,3), eqf_b DECIMAL(18,3), eqf_c DECIMAL(18,3), eqf_t DECIMAL(18,3),
  eqr_a DECIMAL(18,3), eqr_b DECIMAL(18,3), eqr_c DECIMAL(18,3), eqr_t DECIMAL(18,3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 电度历史（每次上报插一行，用于算区间用电量/画电量曲线）
CREATE TABLE IF NOT EXISTS energy_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  device_id VARCHAR(64) NOT NULL,
  ts TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  mc TINYINT UNSIGNED NOT NULL DEFAULT 0,
  epf_a DECIMAL(18,3), epf_b DECIMAL(18,3), epf_c DECIMAL(18,3), epf_t DECIMAL(18,3),
  epr_a DECIMAL(18,3), epr_b DECIMAL(18,3), epr_c DECIMAL(18,3), epr_t DECIMAL(18,3),
  eqf_a DECIMAL(18,3), eqf_b DECIMAL(18,3), eqf_c DECIMAL(18,3), eqf_t DECIMAL(18,3),
  eqr_a DECIMAL(18,3), eqr_b DECIMAL(18,3), eqr_c DECIMAL(18,3), eqr_t DECIMAL(18,3),
  KEY idx_dev_ts (device_id, ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 演示设备
INSERT IGNORE INTO devices (device_id, name, location) VALUES
('PM-001', '1#配电房三相电表', 'A区配电室'),
('PM-002', '2#配电房三相电表', 'B区配电室');

-- 历史数据自动清理（保留 30 天）
-- 注意：本机 MariaDB 的 event_scheduler 是 OFF，且 SET GLOBAL 需要 SUPER 权限，
-- 业务账号 power_app 做不到。所以清理与每日需量计算实际走 Linux cron：
--   10 0  * * *  python3 /var/www/powermon/tools/peak_jobs.py md15
--   20 3  * * 0  python3 /var/www/powermon/tools/peak_jobs.py purge 30
-- 下面的 EVENT 保留仅为"调度器已开启"的环境准备的。
SET GLOBAL event_scheduler = ON;
CREATE EVENT IF NOT EXISTS power_history_purge
ON SCHEDULE EVERY 1 HOUR
DO DELETE FROM history WHERE ts < NOW() - INTERVAL 30 DAY;

-- 电度历史清理（累计量，保留180天）
CREATE EVENT IF NOT EXISTS power_energy_purge
ON SCHEDULE EVERY 1 DAY
DO DELETE FROM energy_history WHERE ts < NOW() - INTERVAL 180 DAY;
