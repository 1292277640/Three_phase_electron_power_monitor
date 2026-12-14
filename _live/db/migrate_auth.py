#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
权限体系数据库迁移（可重复执行）：
  1) 新建 users 表（管理员 / 业主账号）
  2) devices 表补充归属与基本信息字段
仅做结构变更；初始账号请执行 php db/seed_users.php
"""
import json
import os
import sys

import pymysql

BASE = os.path.dirname(os.path.abspath(__file__))
CFG = json.load(open(os.path.join(BASE, '..', 'config', 'settings.json'), encoding='utf-8'))['db']

conn = pymysql.connect(host=CFG['host'], port=int(CFG['port']), user=CFG['user'],
                       password=CFG['pass'], database=CFG['name'], charset='utf8', autocommit=True)
cur = conn.cursor()

cur.execute("""CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(64) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role VARCHAR(16) NOT NULL DEFAULT 'owner',
  display_name VARCHAR(64) NOT NULL DEFAULT '',
  phone VARCHAR(32) NOT NULL DEFAULT '',
  status TINYINT NOT NULL DEFAULT 1,
  last_login DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8""")
print('OK  users 表就绪')

cur.execute("SELECT column_name FROM information_schema.columns "
            "WHERE table_schema=%s AND table_name='devices'", (CFG['name'],))
have = {r[0].lower() for r in cur.fetchall()}

ADD_COLS = [
    ('owner_id',    'INT NULL'),
    ('model',       "VARCHAR(64) NOT NULL DEFAULT ''"),
    ('sn',          "VARCHAR(64) NOT NULL DEFAULT ''"),
    ('ct_ratio',    "VARCHAR(32) NOT NULL DEFAULT ''"),
    ('install_date', 'DATE NULL'),
    ('remark',      "VARCHAR(255) NOT NULL DEFAULT ''"),
]
for col, ddl in ADD_COLS:
    if col in have:
        print('skip devices.%s（已存在）' % col)
        continue
    cur.execute('ALTER TABLE devices ADD COLUMN %s %s' % (col, ddl))
    print('OK  devices.%s 已添加' % col)

cur.execute("SELECT index_name FROM information_schema.statistics "
            "WHERE table_schema=%s AND table_name='devices' AND index_name='idx_owner'", (CFG['name'],))
if not cur.fetchall():
    cur.execute('ALTER TABLE devices ADD INDEX idx_owner (owner_id)')
    print('OK  devices.idx_owner 索引已添加')

print('迁移完成。下一步: php db/seed_users.php')
