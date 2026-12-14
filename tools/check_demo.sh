#!/bin/bash
# 端到端冒烟：页面/接口状态码 + 服务状态 + 最新数据 + 演示模式过滤
for u in "index.php" "api/data.php?action=latest" "api/data.php?action=peak&device=PM-001&days=7" \
         "api/data.php?action=energy_history&device=PM-001&hours=24"; do
  printf "%-56s %s\n" "$u" "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1/powermon/$u")"
done
echo "--- 服务 ---"
systemctl is-active mariadb httpd mosquitto powermon-subscriber powermon-simulator | tr '\n' ' '
echo; echo "--- 最新数据（演示模式） ---"
curl -s "http://127.0.0.1/powermon/api/data.php?action=latest" | python3 -c "
import sys, json
d = json.load(sys.stdin)
for x in d['devices']:
    print('  %-16s P=%8s kW  mc=%s  %s' % (x['device_id'], x['p_total'], x['mc'], x['name']))
print('  hidden_unmetered =', d['hidden_unmetered'])
"
echo "--- 现场设备（未接表）明细降频情况 ---"
mysql -u power_app -p'PowerApp_2026' power_monitor -e \
  "SELECT COUNT(*) rows_last_hour FROM history WHERE device_id='864269079781700' AND ts >= NOW() - INTERVAL 1 HOUR;
   SELECT device_id, status, last_seen FROM devices WHERE device_id='864269079781700';"
