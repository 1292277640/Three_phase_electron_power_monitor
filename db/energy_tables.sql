-- 电度表增量脚本（power_app 权限即可执行，不需要 root）
-- 用法：mysql -u power_app -p power_monitor < db/energy_tables.sql
-- 说明：整表结构也在 db/init.sql 里，这里是"已在跑的库补建电度表"用的增量脚本

USE power_monitor;

-- 电度最新值（每设备一行，整点 + 半点上报，一天 48 次）
--   epf_* 正向有功 kWh   epr_* 反向有功 kWh
--   eqf_* 正向无功 kvarh eqr_* 反向无功 kvarh
--   _a/_b/_c 分相，_t 合相；mc=1 读到表，mc=0 未读到（数值为全零填充）
CREATE TABLE IF NOT EXISTS energy (
  device_id  VARCHAR(64) PRIMARY KEY,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  mc         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  epf_a DECIMAL(18,3), epf_b DECIMAL(18,3), epf_c DECIMAL(18,3), epf_t DECIMAL(18,3),
  epr_a DECIMAL(18,3), epr_b DECIMAL(18,3), epr_c DECIMAL(18,3), epr_t DECIMAL(18,3),
  eqf_a DECIMAL(18,3), eqf_b DECIMAL(18,3), eqf_c DECIMAL(18,3), eqf_t DECIMAL(18,3),
  eqr_a DECIMAL(18,3), eqr_b DECIMAL(18,3), eqr_c DECIMAL(18,3), eqr_t DECIMAL(18,3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- 电度历史（每次上报插一行，用于算区间用电量）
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

-- 电度历史保留 180 天（需要 EVENT 权限；无权限时忽略即可，手动清理同样有效）
-- SET GLOBAL event_scheduler = ON;
-- CREATE EVENT IF NOT EXISTS power_energy_purge
-- ON SCHEDULE EVERY 1 DAY
-- DO DELETE FROM energy_history WHERE ts < NOW() - INTERVAL 180 DAY;
