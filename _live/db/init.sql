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
  uab FLOAT, ubc FLOAT, uca FLOAT          -- 线电压 V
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
  KEY idx_dev_ts (device_id, ts)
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

-- 历史数据自动清理（保留7天）
SET GLOBAL event_scheduler = ON;
CREATE EVENT IF NOT EXISTS power_history_purge
ON SCHEDULE EVERY 1 HOUR
DO DELETE FROM history WHERE ts < NOW() - INTERVAL 7 DAY;

-- 电度历史清理（累计量，保留180天）
CREATE EVENT IF NOT EXISTS power_energy_purge
ON SCHEDULE EVERY 1 DAY
DO DELETE FROM energy_history WHERE ts < NOW() - INTERVAL 180 DAY;
