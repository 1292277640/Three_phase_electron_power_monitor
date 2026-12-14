<?php
require_once __DIR__ . '/inc/auth.php';
$user    = require_login();     // 未登录跳 login.php
$isAdmin = is_admin($user);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>三相用电功率实时监控系统</title>
<link rel="icon" href="data:,">
<script src="assets/echarts.min.js"></script>
<style>
  :root {
    --bg: #0d1526; --panel: #131e35; --panel2: #182643; --line: #22345c;
    --txt: #d7e3f7; --sub: #7f93b8; --ua: #ff5f57; --ub: #33d17a; --uc: #f6c344;
    --blue: #4d9fff; --cyan: #38c6d9; --purple: #9d7bff; --red: #ff5f57; --green: #33d17a;
  }
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { background: var(--bg); color: var(--txt);
         font-family: "Microsoft YaHei", "PingFang SC", "Segoe UI", sans-serif; min-height: 100vh; }
  header { display: flex; align-items: center; gap: 16px; padding: 14px 22px;
           background: linear-gradient(90deg, #101b32, #16244a 60%, #101b32);
           border-bottom: 1px solid var(--line); flex-wrap: wrap; }
  header h1 { font-size: 20px; letter-spacing: 2px; }
  header .sub { color: var(--sub); font-size: 12px; }
  .spacer { flex: 1; }
  .conn { display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--sub); }
  .dot { width: 10px; height: 10px; border-radius: 50%; background: #555; }
  .dot.on { background: var(--green); box-shadow: 0 0 8px var(--green); }
  .dot.off { background: var(--red); box-shadow: 0 0 8px var(--red); }
  select, .rng button { background: var(--panel2); color: var(--txt); border: 1px solid var(--line);
                        border-radius: 6px; padding: 6px 12px; font-size: 13px; cursor: pointer; }
  .rng button.active { background: #2453a8; border-color: #3572d8; }
  #clock { font-size: 13px; color: var(--sub); min-width: 150px; text-align: right; }

  main { padding: 14px 22px 30px; max-width: 1500px; margin: 0 auto; }
  .kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; }
  .kpi { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 12px 16px; }
  .kpi .label { font-size: 12px; color: var(--sub); }
  .kpi .value { font-size: 26px; font-weight: 600; margin-top: 4px; font-variant-numeric: tabular-nums; }
  .kpi .unit { font-size: 12px; color: var(--sub); margin-left: 4px; font-weight: 400; }
  .kpi .ok { color: var(--green); font-size: 11px; }
  .kpi .bad { color: var(--red); font-size: 11px; }

  .row { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; margin-top: 12px; }
  .gauges { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-top: 12px; }
  .panel { background: var(--panel); border: 1px solid var(--line); border-radius: 10px; padding: 8px; }
  .panel h3 { font-size: 13px; color: var(--sub); padding: 6px 10px 0; font-weight: 500; }
  .gauge { height: 190px; }
  .charts { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 12px; }
  .chart { height: 300px; }
  .chart-tall { height: 320px; }

  table.linev { width: 100%; border-collapse: collapse; font-size: 14px; }
  table.linev td { padding: 9px 12px; border-bottom: 1px solid var(--line); }
  table.linev td:last-child { text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; }
  table.linev tr:last-child td { border-bottom: none; }

  .offline-tip { display: none; margin: 10px 0; padding: 10px 16px; border-radius: 8px;
                 background: #3a1a1c; border: 1px solid #7a2e33; color: #ff9a9a; font-size: 14px; }

  .tabs { display: flex; gap: 8px; margin-bottom: 14px; }
  .tab { background: var(--panel); border: 1px solid var(--line); color: var(--sub);
         padding: 8px 20px; border-radius: 8px; font-size: 14px; cursor: pointer; }
  .tab.active { background: #2453a8; border-color: #3572d8; color: #fff; }
  .kpi .sub { font-size: 11px; color: var(--sub); margin-top: 3px; }
  .kpi.peak { border-color: #8a6d1d; background: linear-gradient(135deg, #1a2340, #2a2410); }
  .kpi.peak .value { color: #ffd75e; text-shadow: 0 0 14px rgba(255,215,94,.4); }
  .daily-bar { display: flex; gap: 8px; align-items: center; padding: 10px 14px; flex-wrap: wrap; }
  .daily-bar input[type=date] { background: var(--panel2); color: var(--txt);
         border: 1px solid var(--line); border-radius: 6px; padding: 6px 10px; font-size: 13px;
         color-scheme: dark; }
  .daily-bar button { background: var(--panel2); color: var(--txt); border: 1px solid var(--line);
         border-radius: 6px; padding: 6px 12px; cursor: pointer; font-size: 13px; }
  .daily-bar button:hover { border-color: #3572d8; }

  /* 维护按钮 + 确认弹窗 */
  .btn-maint { background: var(--panel2); color: var(--txt); border: 1px solid var(--line);
               border-radius: 6px; padding: 6px 12px; cursor: pointer; font-size: 13px; }
  .btn-maint:hover { border-color: #3572d8; }
  .btn-maint.danger { border-color: #6b2b2b; color: #ff9b93; }
  .btn-maint.danger:hover { border-color: #b04141; background: #2a1620; }
  .mask { position: fixed; inset: 0; background: rgba(4,8,18,.72); display: none;
          align-items: center; justify-content: center; z-index: 50; }
  .mask.on { display: flex; }
  .modal { background: var(--panel); border: 1px solid var(--line); border-radius: 12px;
           width: min(560px, 92vw); padding: 20px 22px; box-shadow: 0 18px 50px rgba(0,0,0,.5); }
  .modal h2 { font-size: 16px; margin: 0 0 10px; }
  .modal .warn { background: #2a1620; border: 1px solid #6b2b2b; color: #ffb4ae;
                 border-radius: 8px; padding: 10px 12px; font-size: 13px; line-height: 1.7; margin: 10px 0; }
  .modal .warn.soft { background: #1a2340; border-color: #2f4a86; color: #a9c4ee; }
  .modal table { width: 100%; font-size: 13px; border-collapse: collapse; margin: 8px 0; }
  .modal td { padding: 5px 8px; border-bottom: 1px solid var(--line); }
  .modal td.n { text-align: right; font-variant-numeric: tabular-nums; color: var(--sub); }
  .modal .foot { display: flex; gap: 10px; justify-content: flex-end; margin-top: 14px; flex-wrap: wrap; }
  .modal .foot button { padding: 8px 18px; border-radius: 8px; cursor: pointer; font-size: 14px;
                        border: 1px solid var(--line); background: var(--panel2); color: var(--txt); }
  .modal .foot button.doit { background: #8d2f2f; border-color: #b04141; color: #fff; }
  .modal .foot button.doit.archive { background: #2453a8; border-color: #3572d8; }
  .modal .tip { font-size: 12px; color: var(--sub); line-height: 1.7; margin-top: 8px; }

  @media (max-width: 980px) {
    .row, .gauges, .charts { grid-template-columns: 1fr; }
  }
</style>
</head>
<body>
<header>
  <h1>⚡ 三相用电功率实时监控</h1>
  <span class="sub">MQTT · MariaDB · Apache/PHP</span>
  <div class="spacer"></div>
  <select id="deviceSel"></select>
  <a href="#" id="showAllDev" title="未接电表的设备（mc=0）默认隐藏，点这里显示全部"
     style="display:none;font-size:12px;color:#c88;margin-left:6px;text-decoration:underline;">显示全部设备</a>
  <div class="conn"><span class="dot" id="connDot"></span><span id="connTxt">连接中…</span></div>
  <?php if ($isAdmin): ?>
  <button class="btn-maint" id="btnArchive" title="把明细表搬进按日期新建的归档表，再清空工作表">📦 归档数据</button>
  <button class="btn-maint danger" id="btnPurge" title="直接清除全部历史数据（清测试用）">🗑 清除数据</button>
  <a class="btn-maint" href="admin.php" style="text-decoration:none"
     title="管理电表归属、基本信息与用户账号">⚙ 电表管理</a>
  <?php endif; ?>
  <?php require __DIR__ . '/inc/userbox.php'; ?>
  <div id="clock"></div>
</header>

<main>
  <div class="tabs">
    <button class="tab active" data-tab="realtime">⚡ 实时监控</button>
    <button class="tab" data-tab="daily">📊 历史日报</button>
    <button class="tab" data-tab="energy">🔋 电度</button>
    <button class="tab" data-tab="peak">🏔 峰值 / 需量</button>
    <button class="tab" data-tab="info">📋 电表信息</button>
  </div>

  <section id="tab-realtime">
  <div class="offline-tip" id="offlineTip">⚠ 设备数据超时，可能已离线或采集服务未运行。</div>
  <div class="offline-tip" id="noMeterTip" style="display:none;background:#3a2f12;border-color:#7a6320;color:#ffd766">
    ⚠ 该设备在线但<b>未读到电表</b>（mc=0，上报值为全 0 填充帧）。请检查 RS485：A/B 是否接反、从机地址、9600-8N1、自动流向模块供电。<b>当前显示不是真实负荷。</b>
  </div>

  <div class="kpis" id="kpis">
    <div class="kpi"><div class="label">总有功功率</div><div class="value" id="kP">--<span class="unit">kW</span></div></div>
    <div class="kpi"><div class="label">总无功功率</div><div class="value" id="kQ">--<span class="unit">kvar</span></div></div>
    <div class="kpi"><div class="label">功率因数</div><div class="value" id="kPF">--</div><div id="kPFtip" class="ok">正常</div></div>
    <div class="kpi"><div class="label">电网频率</div><div class="value" id="kF">--<span class="unit">Hz</span></div></div>
    <div class="kpi"><div class="label">更新时间</div><div class="value" id="kT" style="font-size:16px;line-height:34px">--</div></div>
  </div>

  <div class="gauges">
    <div class="panel"><h3>A 相电压</h3><div class="gauge" id="gUa"></div></div>
    <div class="panel"><h3>B 相电压</h3><div class="gauge" id="gUb"></div></div>
    <div class="panel"><h3>C 相电压</h3><div class="gauge" id="gUc"></div></div>
  </div>

  <div class="row">
    <div class="panel">
      <h3>三相电流</h3>
      <table class="linev">
        <tr><td style="color:var(--ua)">● A 相电流</td><td id="cIa">-- A</td></tr>
        <tr><td style="color:var(--ub)">● B 相电流</td><td id="cIb">-- A</td></tr>
        <tr><td style="color:var(--uc)">● C 相电流</td><td id="cIc">-- A</td></tr>
      </table>
    </div>
    <div class="panel">
      <h3>线电压（相间）</h3>
      <table class="linev">
        <tr><td>Uab（A-B）</td><td id="cUab">-- V</td></tr>
        <tr><td>Ubc（B-C）</td><td id="cUbc">-- V</td></tr>
        <tr><td>Uca（C-A）</td><td id="cUca">-- V</td></tr>
      </table>
    </div>
    <div class="panel">
      <h3>分相有功 / 无功</h3>
      <table class="linev">
        <tr><td style="color:var(--ua)">P<sub>a</sub> / Q<sub>a</sub></td><td id="cPa">-- / --</td></tr>
        <tr><td style="color:var(--ub)">P<sub>b</sub> / Q<sub>b</sub></td><td id="cPb">-- / --</td></tr>
        <tr><td style="color:var(--uc)">P<sub>c</sub> / Q<sub>c</sub></td><td id="cPc">-- / --</td></tr>
      </table>
    </div>
  </div>

  <div class="rng" id="rangeBar" style="margin-top: 12px; display: flex; gap: 8px;">
    <button data-min="10">近10分钟</button>
    <button data-min="60" class="active">近1小时</button>
    <button data-min="360">近6小时</button>
    <button data-min="1440">近24小时</button>
  </div>

  <div class="charts">
    <div class="panel"><h3>相电压趋势</h3><div class="chart chart-tall" id="chU"></div></div>
    <div class="panel"><h3>相电流趋势</h3><div class="chart chart-tall" id="chI"></div></div>
    <div class="panel"><h3>有功 / 无功功率趋势</h3><div class="chart chart-tall" id="chP"></div></div>
    <div class="panel"><h3>功率因数趋势</h3><div class="chart chart-tall" id="chPF"></div></div>
  </div>
  </section>

  <section id="tab-daily" style="display:none">
    <div class="panel daily-bar">
      <button id="prevDay">← 前一日</button>
      <input type="date" id="dayPick">
      <button id="nextDay">后一日 →</button>
      <button id="todayBtn">今天</button>
      <div class="spacer"></div>
      <span id="dailySummary" style="color:var(--sub); font-size:13px;"></span>
    </div>

    <div class="kpis" style="margin-top:12px">
      <div class="kpi peak">
        <div class="label">★ 当日最大总功率</div>
        <div class="value" id="dPeak">--<span class="unit">kW</span></div>
        <div class="sub" id="dPeakT">峰值时刻 --:--:--</div>
      </div>
      <div class="kpi">
        <div class="label">当日最大无功功率</div>
        <div class="value" id="dPeakQ">--<span class="unit">kvar</span></div>
        <div class="sub" id="dPeakQT">峰值时刻 --:--:--</div>
      </div>
      <div class="kpi">
        <div class="label">当日谷值总有功</div>
        <div class="value" id="dValley">--<span class="unit">kW</span></div>
        <div class="sub" id="dValleyT">谷值时刻 --:--:--</div>
      </div>
      <div class="kpi">
        <div class="label">当日平均总有功</div>
        <div class="value" id="dAvg">--<span class="unit">kW</span></div>
        <div class="sub">全天平均值</div>
      </div>
    </div>

    <div class="charts">
      <div class="panel"><h3>全天功率曲线（总功率按区间峰值绘制，金色图钉 = 当日最大总功率）</h3><div class="chart chart-tall" id="chDay"></div></div>
      <div class="panel"><h3>近 7 日每日峰值功率（悬停查看峰值时刻）</h3><div class="chart chart-tall" id="chPeaks"></div></div>
    </div>
  </section>

  <section id="tab-energy" style="display:none">
    <div class="offline-tip" id="eTip" style="display:none">⚠ 该设备暂无电度数据（电度按整点+半点上报，一天 48 次）。</div>

    <div class="kpis">
      <div class="kpi">
        <div class="label">合相正向有功总电度</div>
        <div class="value" id="ePtf">--<span class="unit">kWh</span></div>
        <div class="sub" id="ePtfT">更新时间 --</div>
      </div>
      <div class="kpi">
        <div class="label">合相反向有功总电度</div>
        <div class="value" id="ePtr">--<span class="unit">kWh</span></div>
        <div class="sub">反向送电 / 上网电量</div>
      </div>
      <div class="kpi">
        <div class="label">合相正向无功总电度</div>
        <div class="value" id="eQtf">--<span class="unit">kvarh</span></div>
        <div class="sub">感性无功</div>
      </div>
      <div class="kpi">
        <div class="label">合相反向无功总电度</div>
        <div class="value" id="eQtr">--<span class="unit">kvarh</span></div>
        <div class="sub">容性无功</div>
      </div>
      <div class="kpi">
        <div class="label">最近一个区间用电量</div>
        <div class="value" id="eLast">--<span class="unit">kWh</span></div>
        <div class="sub" id="eLastT">--</div>
      </div>
    </div>

    <div class="row" style="margin-top:12px">
      <div class="panel">
        <h3>分相有功电度（kWh）</h3>
        <table class="linev">
          <tr><td style="color:var(--ua)">● A 相 正向</td><td id="eEpfA">--</td></tr>
          <tr><td style="color:var(--ub)">● B 相 正向</td><td id="eEpfB">--</td></tr>
          <tr><td style="color:var(--uc)">● C 相 正向</td><td id="eEpfC">--</td></tr>
          <tr><td>A 相 反向</td><td id="eEprA">--</td></tr>
          <tr><td>B 相 反向</td><td id="eEprB">--</td></tr>
          <tr><td>C 相 反向</td><td id="eEprC">--</td></tr>
        </table>
      </div>
      <div class="panel">
        <h3>分相无功电度（kvarh）</h3>
        <table class="linev">
          <tr><td style="color:var(--ua)">● A 相 正向</td><td id="eEqfA">--</td></tr>
          <tr><td style="color:var(--ub)">● B 相 正向</td><td id="eEqfB">--</td></tr>
          <tr><td style="color:var(--uc)">● C 相 正向</td><td id="eEqfC">--</td></tr>
          <tr><td>A 相 反向</td><td id="eEqrA">--</td></tr>
          <tr><td>B 相 反向</td><td id="eEqrB">--</td></tr>
          <tr><td>C 相 反向</td><td id="eEqrC">--</td></tr>
        </table>
      </div>
    </div>

    <div class="charts">
      <div class="panel"><h3>近 24 小时区间用电量（相邻两次上报的电度增量，kWh）</h3><div class="chart chart-tall" id="chEB"></div></div>
      <div class="panel"><h3>合相电度累计曲线（正向有功 kWh / 正向无功 kvarh）</h3><div class="chart chart-tall" id="chEC"></div></div>
    </div>
  </section>

  <section id="tab-peak" style="display:none">
    <div class="offline-tip" id="pkTip" style="display:none">⚠ 还没有峰值数据。峰值字段由新版固件上报（2s 采样取窗口 max），老固件请升级后再看。</div>

    <div class="kpis">
      <div class="kpi peak">
        <div class="label">★ 今日有功峰值 P<sub>max</sub></div>
        <div class="value" id="pkP">--<span class="unit">kW</span></div>
        <div class="sub" id="pkPAt">峰值时刻 --</div>
      </div>
      <div class="kpi peak">
        <div class="label">★ 今日视在峰值 S<sub>max</sub></div>
        <div class="value" id="pkS">--<span class="unit">kVA</span></div>
        <div class="sub" id="pkSAt">峰值时刻 --</div>
      </div>
      <div class="kpi">
        <div class="label">今日 15 分钟最大需量 MD</div>
        <div class="value" id="pkMD">--<span class="unit">kW</span></div>
        <div class="sub" id="pkMDAt">需量窗口 --</div>
      </div>
      <div class="kpi">
        <div class="label">今日电流峰值 I<sub>max</sub></div>
        <div class="value" id="pkI">--<span class="unit">A</span></div>
        <div class="sub" id="pkIAt">峰值时刻 --</div>
      </div>
      <div class="kpi">
        <div class="label">今日平均 / 谷值</div>
        <div class="value" id="pkAvg" style="font-size:20px">--</div>
        <div class="sub" id="pkValley">谷值 --</div>
      </div>
    </div>

    <div class="row" style="margin-top:12px">
      <div class="panel">
        <h3>分相有功峰值（看单相是否严重不平衡）</h3>
        <table class="linev">
          <tr><td style="color:var(--ua)">● A 相峰值</td><td id="pkPa">-- kW</td></tr>
          <tr><td style="color:var(--ub)">● B 相峰值</td><td id="pkPb">-- kW</td></tr>
          <tr><td style="color:var(--uc)">● C 相峰值</td><td id="pkPc">-- kW</td></tr>
          <tr><td>三相不平衡度</td><td id="pkBal">--</td></tr>
        </table>
      </div>
      <div class="panel">
        <h3>尖峰 Top10（按窗口有功峰值排序）</h3>
        <table class="linev" id="pkTopTable"><tr><td colspan="4" style="color:var(--sub)">加载中…</td></tr></table>
      </div>
    </div>

    <div class="charts" style="margin-top:12px">
      <div class="panel"><h3>日峰值趋势（有功 kW / 视在 kVA / 15min 需量 kW）</h3><div class="chart chart-tall" id="chPeakDays"></div></div>
    </div>

    <div class="panel" style="margin-top:12px">
      <h3>储能容量配置参考</h3>
      <div id="pkAdvice" style="font-size:13px; line-height:1.9; color:var(--sub)">加载中…</div>
    </div>
  </section>

  <section id="tab-info" style="display:none">
    <div class="panel" style="max-width:820px">
      <h3>电表基本信息</h3>
      <table class="linev" id="infoTable">
        <tr><td>设备编号（MQTT 主题标识）</td><td id="iId">--</td></tr>
        <tr><td>电表名称</td><td id="iName">--</td></tr>
        <tr><td>安装位置</td><td id="iLoc">--</td></tr>
        <tr><td>电表型号</td><td id="iModel">--</td></tr>
        <tr><td>出厂序列号</td><td id="iSn">--</td></tr>
        <tr><td>CT 变比</td><td id="iCt">--</td></tr>
        <tr><td>安装日期</td><td id="iDate">--</td></tr>
        <tr><td>归属业主</td><td id="iOwner">--</td></tr>
        <tr><td>通讯状态</td><td id="iStatus">--</td></tr>
        <tr><td>最后上报时间</td><td id="iSeen">--</td></tr>
        <tr><td>备注</td><td id="iRemark">--</td></tr>
      </table>
      <?php if ($isAdmin): ?>
        <div style="font-size:12px;color:var(--sub);margin-top:10px;line-height:1.8">
          如需修改归属或基本信息，请到 <a href="admin.php" style="color:var(--blue)">⚙ 电表管理</a> 页面。
        </div>
      <?php else: ?>
        <div style="font-size:12px;color:var(--sub);margin-top:10px;line-height:1.8">
          信息有误请联系管理员修改。您当前只能查看自己名下的电表。
        </div>
      <?php endif; ?>
    </div>
  </section>
</main>

<?php if ($isAdmin): /* 清库/归档弹窗仅管理员渲染 */ ?>
<div class="mask" id="maintMask">
  <div class="modal">
    <h2 id="mtTitle">数据维护</h2>
    <div id="mtBody" style="font-size:13px;line-height:1.8;color:var(--sub)">读取中…</div>
    <div class="foot">
      <button id="mtCancel">取消</button>
      <button id="mtDo" class="doit">确认执行</button>
    </div>
    <div class="tip" id="mtTip"></div>
  </div>
</div>
<?php endif; ?>

<script>
var METRICS = ['ua','ub','uc','ia','ib','ic','pa','pb','pc','p_total','qa','qb','qc','q_total','pf','freq','uab','ubc','uca'];
var C = { ua:'#ff5f57', ub:'#33d17a', uc:'#f6c344', p:'#4d9fff', q:'#9d7bff', pf:'#38c6d9' };
var curDevice = '', firstLoad = true;

function fmt(v, d) { return v === null || v === undefined ? '--' : Number(v).toFixed(d === undefined ? 2 : d); }

/* ---------- ECharts 初始化 ---------- */
var axisStyle = { axisLine:{lineStyle:{color:'#31466f'}}, axisLabel:{color:'#7f93b8', fontSize:11},
                  splitLine:{lineStyle:{color:'rgba(34,52,92,.5)'}} };
function mkTimeAxis() { return { type:'category', data:[], boundaryGap:false,
  axisLine:axisStyle.axisLine, axisLabel:axisStyle.axisLabel }; }
function mkValAxis(name) { return { type:'value', name:name, nameTextStyle:{color:'#7f93b8'},
  axisLine:axisStyle.axisLine, axisLabel:axisStyle.axisLabel, splitLine:axisStyle.splitLine }; }
function seriesLine(name, color) {
  return { name:name, type:'line', smooth:true, showSymbol:false, lineStyle:{width:2, color:color},
           itemStyle:{color:color} };
}

var chU = echarts.init(document.getElementById('chU'), null, {renderer:'canvas'});
chU.setOption({ tooltip:{trigger:'axis'}, legend:{textStyle:{color:'#a9bcdc'}, top:2},
  grid:{left:48, right:16, top:34, bottom:26},
  xAxis:mkTimeAxis(), yAxis:mkValAxis('V'),
  series:[seriesLine('A相',C.ua), seriesLine('B相',C.ub), seriesLine('C相',C.uc)] });

var chI = echarts.init(document.getElementById('chI'), null, {renderer:'canvas'});
chI.setOption({ tooltip:{trigger:'axis'}, legend:{textStyle:{color:'#a9bcdc'}, top:2},
  grid:{left:48, right:16, top:34, bottom:26},
  xAxis:mkTimeAxis(), yAxis:mkValAxis('A'),
  series:[seriesLine('A相',C.ua), seriesLine('B相',C.ub), seriesLine('C相',C.uc)] });

var chP = echarts.init(document.getElementById('chP'), null, {renderer:'canvas'});
chP.setOption({ tooltip:{trigger:'axis'}, legend:{textStyle:{color:'#a9bcdc'}, top:2},
  grid:{left:52, right:16, top:34, bottom:26},
  xAxis:mkTimeAxis(), yAxis:mkValAxis('kW / kvar'),
  series:[seriesLine('总有功',C.p), seriesLine('总无功',C.q)] });

var chPF = echarts.init(document.getElementById('chPF'), null, {renderer:'canvas'});
chPF.setOption({ tooltip:{trigger:'axis'},
  grid:{left:44, right:16, top:20, bottom:26},
  xAxis:mkTimeAxis(),
  yAxis:Object.assign(mkValAxis('PF'), {min:0, max:1}),
  series:[Object.assign(seriesLine('功率因数',C.pf), {areaStyle:{color:'rgba(56,198,217,.15)'}})] });

function gauge(color) {
  return echarts.init(document.getElementById(color.id));
}
var gauges = {};
['gUa','gUb','gUc'].forEach(function(id, i) {
  var colors = [C.ua, C.ub, C.uc], names = ['Ua','Ub','Uc'];
  gauges[id] = echarts.init(document.getElementById(id));
  gauges[id].setOption({
    series:[{ type:'gauge', min:0, max:260, splitNumber:5, radius:'92%',
      startAngle:210, endAngle:-30,
      axisLine:{lineStyle:{width:10, color:[[0.85,'#2c4a86'],[0.92,'#c9a227'],[1,'#a33']], }},
      pointer:{width:4, itemStyle:{color:colors[i]}},
      axisTick:{distance:-10, lineStyle:{color:'#5a7dbd'}},
      splitLine:{distance:-10, length:10, lineStyle:{color:'#5a7dbd', width:2}},
      axisLabel:{distance:14, color:'#7f93b8', fontSize:10},
      detail:{valueAnimation:true, formatter:'{value} V', color:colors[i], fontSize:18, offsetCenter:[0,'62%']},
      title:{offsetCenter:[0,'88%'], color:'#7f93b8', fontSize:12},
      data:[{value:0, name:names[i] + '电压'}]
    }]
  });
});

window.addEventListener('resize', function() {
  [chU, chI, chP, chPF].forEach(function(c){ c.resize(); });
  Object.keys(gauges).forEach(function(k){ gauges[k].resize(); });
});

/* ---------- 数据拉取 ---------- */
function getJSON(url, cb) {
  fetch(url, {cache:'no-store'}).then(function(r){
    // 会话过期 / 未登录：统一跳登录页，避免页面静默变成"连接异常"
    if (r.status === 401) { location.href = 'login.php?to=' + encodeURIComponent(location.pathname.split('/').pop()); return null; }
    return r.json();
  }).then(function(j){ if (j) cb(j); })
    .catch(function(){ setConn(false); });
}

/* 电表基本信息页签 */
function infoSet(id, v) {
  var el = document.getElementById(id);
  if (el) el.textContent = (v === null || v === undefined || v === '') ? '—' : v;
}
function renderDeviceInfo(d) {
  if (!d) return;
  infoSet('iId', d.device_id);
  infoSet('iName', d.name);
  infoSet('iLoc', d.location);
  infoSet('iModel', d.model);
  infoSet('iSn', d.sn);
  infoSet('iCt', d.ct_ratio);
  infoSet('iDate', d.install_date);
  infoSet('iOwner', d.owner_name ? (d.owner_name + (d.owner_username ? '（' + d.owner_username + '）' : '')) : '未分配');
  infoSet('iSeen', d.last_seen || '从未上报');
  infoSet('iRemark', d.remark);
  var st = document.getElementById('iStatus');
  if (st) {
    var meter = (d.mc === 0) ? '（未读到电表）' : '';
    if (d.online) { st.innerHTML = '<span style="color:var(--green)">在线</span>' + meter; }
    else { st.innerHTML = '<span style="color:var(--red)">离线</span>' + meter; }
  }
}

function setConn(on, txt) {
  var dot = document.getElementById('connDot');
  dot.className = 'dot ' + (on ? 'on' : 'off');
  document.getElementById('connTxt').textContent = txt || (on ? '在线' : '连接异常');
}

function pickDevice(devs) {
  var sel = document.getElementById('deviceSel');
  if (sel.options.length !== devs.length) {
    sel.innerHTML = '';
    devs.forEach(function(d) {
      var o = document.createElement('option');
      o.value = d.device_id; o.textContent = d.name + '（' + d.device_id + '）';
      sel.appendChild(o);
    });
  }
  if (firstLoad && devs.length) { curDevice = devs[0].device_id; firstLoad = false; }
}

function renderLatest(j) {
  if (!j.ok) { setConn(false); return; }
  setConn(true, '数据正常');
  // 演示模式把"在线但没读到电表"的设备藏起来了，这里给个入口能翻出来，
  // 免得现场排查时以为设备凭空消失
  var sa = document.getElementById('showAllDev');
  if (j.show_all) { sa.style.display = 'none'; }
  else if (j.hidden_unmetered > 0) {
    sa.style.display = '';
    sa.textContent = '+' + j.hidden_unmetered + ' 台未接电表（显示）';
  } else { sa.style.display = 'none'; }
  pickDevice(j.devices);
  var d = null;
  j.devices.forEach(function(x){ if (x.device_id === curDevice) d = x; });
  if (!d) return;
  renderDeviceInfo(d);   // 电表信息页签随设备切换实时更新

  var online = !!d.online;
  document.getElementById('offlineTip').style.display = online ? 'none' : 'block';
  // mc=0 = 设备在线但没读到电表（全零填充帧）。不明说的话，客户会把全 0 当成系统故障
  document.getElementById('noMeterTip').style.display =
      (online && d.mc === 0) ? 'block' : 'none';
  document.getElementById('kP').innerHTML = fmt(d.p_total) + '<span class="unit">kW</span>';
  document.getElementById('kQ').innerHTML = fmt(d.q_total) + '<span class="unit">kvar</span>';
  document.getElementById('kPF').innerHTML = fmt(d.pf, 3);
  var pfTip = document.getElementById('kPFtip');
  if (d.pf === null) { pfTip.textContent = ''; }
  else if (d.pf >= 0.9) { pfTip.textContent = '● 合格'; pfTip.className = 'ok'; }
  else { pfTip.textContent = '● 偏低（<0.9）'; pfTip.className = 'bad'; }
  document.getElementById('kF').innerHTML = fmt(d.freq, 2) + '<span class="unit">Hz</span>';
  document.getElementById('kT').textContent = online ? (d.updated_at || '--') : '离线';

  gauges.gUa.setOption({series:[{data:[{value: d.ua === null ? 0 : d.ua, name:'Ua电压'}]}]});
  gauges.gUb.setOption({series:[{data:[{value: d.ub === null ? 0 : d.ub, name:'Ub电压'}]}]});
  gauges.gUc.setOption({series:[{data:[{value: d.uc === null ? 0 : d.uc, name:'Uc电压'}]}]});

  document.getElementById('cIa').textContent = fmt(d.ia) + ' A';
  document.getElementById('cIb').textContent = fmt(d.ib) + ' A';
  document.getElementById('cIc').textContent = fmt(d.ic) + ' A';
  document.getElementById('cUab').textContent = fmt(d.uab, 1) + ' V';
  document.getElementById('cUbc').textContent = fmt(d.ubc, 1) + ' V';
  document.getElementById('cUca').textContent = fmt(d.uca, 1) + ' V';
  document.getElementById('cPa').textContent = fmt(d.pa) + ' / ' + fmt(d.qa);
  document.getElementById('cPb').textContent = fmt(d.pb) + ' / ' + fmt(d.qb);
  document.getElementById('cPc').textContent = fmt(d.pc) + ' / ' + fmt(d.qc);
}

function renderHistory(j) {
  if (!j.ok || !j.points) return;
  var pts = j.points;
  var T = pts.map(function(p){ return p.t; });
  function col(m){ return pts.map(function(p){ return p[m]; }); }
  chU.setOption({xAxis:{data:T}, series:[
    Object.assign(seriesLine('A相',C.ua),{data:col('ua')}),
    Object.assign(seriesLine('B相',C.ub),{data:col('ub')}),
    Object.assign(seriesLine('C相',C.uc),{data:col('uc')})]});
  chI.setOption({xAxis:{data:T}, series:[
    Object.assign(seriesLine('A相',C.ua),{data:col('ia')}),
    Object.assign(seriesLine('B相',C.ub),{data:col('ib')}),
    Object.assign(seriesLine('C相',C.uc),{data:col('ic')})]});
  chP.setOption({xAxis:{data:T}, series:[
    Object.assign(seriesLine('总有功',C.p),{data:col('p_total')}),
    Object.assign(seriesLine('总无功',C.q),{data:col('q_total')})]});
  chPF.setOption({xAxis:{data:T}, series:[Object.assign(seriesLine('功率因数',C.pf),{data:col('pf')})]});
}

document.getElementById('deviceSel').addEventListener('change', function() {
  curDevice = this.value;
  refreshHistory(true);
  if (document.getElementById('tab-daily').style.display !== 'none') { loadDaily(); loadPeaks(); }
  if (document.getElementById('tab-energy').style.display !== 'none') { loadEnergy(); loadEnergyHist(); }
  if (document.getElementById('tab-peak').style.display !== 'none') { initPeak(); loadPeak(); }
});

/* ---------- 轮询 ---------- */
var SHOW_ALL_DEV = /[?&]all=1/.test(location.search);
function refreshLatest() {
  getJSON('api/data.php?action=latest' + (SHOW_ALL_DEV ? '&all=1' : ''), renderLatest);
}
document.getElementById('showAllDev').addEventListener('click', function(e) {
  e.preventDefault();
  location.href = location.pathname + '?all=1';
});
function refreshHistory(force) {
  if (!curDevice) return;
  getJSON('api/data.php?action=history&device=' + encodeURIComponent(curDevice) + '&minutes=' + RANGE_MIN, renderHistory);
}
var RANGE_MIN = 60;
refreshLatest();
setInterval(refreshLatest, 2000);
setInterval(function(){ refreshHistory(); }, 5000);

/* ---------- 页签切换 ---------- */
var dailyInited = false;
document.querySelectorAll('.tab').forEach(function(b) {
  b.addEventListener('click', function() {
    document.querySelectorAll('.tab').forEach(function(x){ x.classList.remove('active'); });
    b.classList.add('active');
    var name = b.dataset.tab;
    ['realtime', 'daily', 'energy', 'peak', 'info'].forEach(function(n) {
      document.getElementById('tab-' + n).style.display = (n === name) ? '' : 'none';
    });
    if (name === 'daily') { initDaily(); loadDaily(); loadPeaks(); }
    else if (name === 'energy') { initEnergy(); loadEnergy(); loadEnergyHist(); }
    else if (name === 'peak') { initPeak(); loadPeak(); }
    else {
      [chU, chI, chP, chPF].forEach(function(c){ c.resize(); });
      Object.keys(gauges).forEach(function(k){ gauges[k].resize(); });
    }
  });
});

/* ---------- 实时趋势时间范围 ---------- */
document.querySelectorAll('#rangeBar button').forEach(function(b) {
  b.addEventListener('click', function() {
    document.querySelectorAll('#rangeBar button').forEach(function(x){ x.classList.remove('active'); });
    b.classList.add('active');
    RANGE_MIN = parseInt(b.dataset.min, 10);
    refreshHistory(true);
  });
});

/* ---------- 历史日报 ---------- */
function todayStr() {
  var d = new Date(); function p(n){ return (n<10?'0':'')+n; }
  return d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate());
}
function shiftDay(n) {
  var el = document.getElementById('dayPick');
  var v = el.value || todayStr();
  var t = new Date(v.replace(/-/g, '/'));
  t.setDate(t.getDate() + n);
  function p(x){ return (x<10?'0':'')+x; }
  el.value = t.getFullYear()+'-'+p(t.getMonth()+1)+'-'+p(t.getDate());
  loadDaily();
}
document.getElementById('dayPick').value = todayStr();
document.getElementById('dayPick').addEventListener('change', loadDaily);
document.getElementById('prevDay').addEventListener('click', function(){ shiftDay(-1); });
document.getElementById('nextDay').addEventListener('click', function(){ shiftDay(1); });
document.getElementById('todayBtn').addEventListener('click', function(){
  document.getElementById('dayPick').value = todayStr(); loadDaily();
});

var chDay = null, chPeaks = null;

function initDaily() {
  if (dailyInited) { chDay.resize(); chPeaks.resize(); return; }
  dailyInited = true;

  chDay = echarts.init(document.getElementById('chDay'));
  chDay.setOption({
    tooltip: { trigger:'axis' },
    legend: { textStyle:{color:'#a9bcdc'}, top:2 },
    grid: { left:52, right:20, top:40, bottom:26 },
    xAxis: mkTimeAxis(),
    yAxis: mkValAxis('kW / kvar'),
    series: [seriesLine('总有功', C.p), seriesLine('总无功', C.q)]
  });

  chPeaks = echarts.init(document.getElementById('chPeaks'));
  chPeaks.setOption({
    tooltip: { trigger:'axis', formatter: peakTip },
    grid: { left:52, right:20, top:34, bottom:26 },
    xAxis: { type:'category', data:[], boundaryGap:true,
             axisLine:axisStyle.axisLine, axisLabel:axisStyle.axisLabel },
    yAxis: mkValAxis('kW'),
    series: [{ type:'bar', name:'日峰值', barMaxWidth:38,
               itemStyle:{color:'#ffd75e', borderRadius:[4,4,0,0]},
               label:{show:true, position:'top', color:'#ffd75e', fontSize:11,
                      formatter:function(p){ return p.value === null ? '-' : p.value; }},
               data:[] }]
  });
}

function colOf(pts, m) { return pts.map(function(p){ return p[m]; }); }

function loadDaily() {
  if (!curDevice) return;
  var d = document.getElementById('dayPick').value || todayStr();
  getJSON('api/data.php?action=daily&device=' + encodeURIComponent(curDevice) + '&date=' + d, renderDaily);
}

function renderDaily(j) {
  if (!j || !j.ok) return;
  var pts = j.points || [];
  document.getElementById('dPeak').innerHTML = (j.peak_p === null ? '--' : j.peak_p) + '<span class="unit">kW</span>';
  document.getElementById('dPeakT').textContent = '峰值时刻 ' + (j.peak_p_time || '--:--:--');
  document.getElementById('dPeakQ').innerHTML = (j.peak_q === null ? '--' : j.peak_q) + '<span class="unit">kvar</span>';
  document.getElementById('dPeakQT').textContent = '峰值时刻 ' + (j.peak_q_time || '--:--:--');
  document.getElementById('dValley').innerHTML = (j.valley_p === null ? '--' : j.valley_p) + '<span class="unit">kW</span>';
  document.getElementById('dValleyT').textContent = '谷值时刻 ' + (j.valley_p_time || '--:--:--');
  document.getElementById('dAvg').innerHTML = (j.avg_p === null ? '--' : j.avg_p) + '<span class="unit">kW</span>';
  document.getElementById('dailySummary').textContent =
    pts.length ? (j.date + ' · ' + pts.length + ' 个数据点') : (j.date + ' · 无数据');

  var T = pts.map(function(p){ return p.t; });
  chDay.setOption({
    xAxis: { data: T },
    series: [
      { name:'总有功(区间峰值)', type:'line', smooth:true, showSymbol:false,
        lineStyle:{width:2, color:C.p}, itemStyle:{color:C.p},
        areaStyle:{color:'rgba(77,159,255,.12)'},
        data: colOf(pts, 'p_total'),
        markPoint: pts.length ? {
          symbol:'pin', symbolSize:56, itemStyle:{color:'#ffd75e'},
          label:{show:true, color:'#1a2233', fontWeight:'bold', fontSize:11, formatter:'{c} kW'},
          data:[{type:'max', name:'峰值'}]
        } : { data: [] } },
      { name:'总无功(区间峰值)', type:'line', smooth:true, showSymbol:false,
        lineStyle:{width:2, color:C.q}, itemStyle:{color:C.q},
        data: colOf(pts, 'q_total') }
    ]
  });
}

function loadPeaks() {
  if (!curDevice) return;
  getJSON('api/data.php?action=daily_peaks&device=' + encodeURIComponent(curDevice) + '&days=7', renderPeaks);
}

function peakTip(params) {
  var p = params && params[0];
  if (!p) return '';
  var d = (p.data && p.data.meta) || {};
  if (d.peak_p === null || d.peak_p === undefined) return (d.date || '') + '<br>无数据';
  return d.date + '<br/>峰值: <b>' + d.peak_p + ' kW</b><br/>时刻: ' + d.peak_p_time +
         '<br/>谷值: ' + d.valley_p + ' kW<br/>平均: ' + d.avg_p + ' kW';
}

function renderPeaks(j) {
  if (!j || !j.ok) return;
  var days = j.days || [];
  chPeaks.setOption({
    xAxis: { data: days.map(function(d){ return d.date.substring(5); }) },
    series: [{ type:'bar', name:'日峰值', barMaxWidth:38,
               itemStyle:{color:'#ffd75e', borderRadius:[4,4,0,0]},
               label:{show:true, position:'top', color:'#ffd75e', fontSize:11,
                      formatter:function(p){ return p.value === null ? '-' : p.value; }},
               data: days.map(function(d){ return { value: d.peak_p, meta: d }; }) }]
  });
}

/* ---------- 电度（整点 + 半点上报，一天 48 次） ---------- */
var chEB = null, chEC = null, energyInited = false;

function initEnergy() {
  if (energyInited) { chEB.resize(); chEC.resize(); return; }
  energyInited = true;

  chEB = echarts.init(document.getElementById('chEB'));
  chEB.setOption({
    tooltip: { trigger:'axis' },
    grid: { left:56, right:20, top:34, bottom:26 },
    xAxis: mkTimeAxis(),
    yAxis: mkValAxis('kWh'),
    series: [{ type:'bar', name:'区间用电量', barMaxWidth:26,
               itemStyle:{color:'#4d9fff', borderRadius:[3,3,0,0]}, data:[] }]
  });

  chEC = echarts.init(document.getElementById('chEC'));
  chEC.setOption({
    tooltip: { trigger:'axis' },
    legend: { textStyle:{color:'#a9bcdc'}, top:2 },
    grid: { left:60, right:20, top:34, bottom:26 },
    xAxis: mkTimeAxis(),
    yAxis: mkValAxis('kWh / kvarh'),
    series: [seriesLine('正向有功', C.p), seriesLine('正向无功', C.q)]
  });
}

function loadEnergy() {
  if (!curDevice) return;
  getJSON('api/data.php?action=energy&device=' + encodeURIComponent(curDevice), renderEnergy);
}

function loadEnergyHist() {
  if (!curDevice) return;
  getJSON('api/data.php?action=energy_history&device=' + encodeURIComponent(curDevice) + '&hours=24', renderEnergyHist);
}

function eTxt(id, v, unit) {
  document.getElementById(id).textContent = (v === null || v === undefined) ? '--' : Number(v).toFixed(3) + (unit ? ' ' + unit : '');
}

function renderEnergy(j) {
  if (!j || !j.ok) return;
  var e = j.energy;
  var tip = document.getElementById('eTip');
  var ids = ['eEpfA','eEpfB','eEpfC','eEprA','eEprB','eEprC','eEqfA','eEqfB','eEqfC','eEqrA','eEqrB','eEqrC'];
  if (!e) {
    tip.style.display = 'block';
    document.getElementById('ePtf').innerHTML = '--<span class="unit">kWh</span>';
    document.getElementById('ePtr').innerHTML = '--<span class="unit">kWh</span>';
    document.getElementById('eQtf').innerHTML = '--<span class="unit">kvarh</span>';
    document.getElementById('eQtr').innerHTML = '--<span class="unit">kvarh</span>';
    ids.forEach(function(id){ document.getElementById(id).textContent = '--'; });
    return;
  }
  tip.style.display = (e.mc === 0) ? 'block' : 'none';
  document.getElementById('ePtf').innerHTML = fmt(e.epf_t, 3) + '<span class="unit">kWh</span>';
  document.getElementById('ePtr').innerHTML = fmt(e.epr_t, 3) + '<span class="unit">kWh</span>';
  document.getElementById('eQtf').innerHTML = fmt(e.eqf_t, 3) + '<span class="unit">kvarh</span>';
  document.getElementById('eQtr').innerHTML = fmt(e.eqr_t, 3) + '<span class="unit">kvarh</span>';
  document.getElementById('ePtfT').textContent = '更新时间 ' + (e.updated_at || '--');
  eTxt('eEpfA', e.epf_a, ''); eTxt('eEpfB', e.epf_b, ''); eTxt('eEpfC', e.epf_c, '');
  eTxt('eEprA', e.epr_a, ''); eTxt('eEprB', e.epr_b, ''); eTxt('eEprC', e.epr_c, '');
  eTxt('eEqfA', e.eqf_a, ''); eTxt('eEqfB', e.eqf_b, ''); eTxt('eEqfC', e.eqf_c, '');
  eTxt('eEqrA', e.eqr_a, ''); eTxt('eEqrB', e.eqr_b, ''); eTxt('eEqrC', e.eqr_c, '');
}

function renderEnergyHist(j) {
  if (!j || !j.ok || !energyInited) return;
  var pts = j.points || [];
  var T = pts.map(function(p){ return (p.t || '').substring(11, 16); });
  var last = pts.length ? pts[pts.length - 1] : null;
  document.getElementById('eLast').innerHTML =
    (last && last.d_epf_t !== null ? Number(last.d_epf_t).toFixed(3) : '--') + '<span class="unit">kWh</span>';
  document.getElementById('eLastT').textContent = last ? ('截至 ' + (last.t || '--')) : '--';

  chEB.setOption({ xAxis:{ data:T }, series:[{ type:'bar', name:'区间用电量',
    itemStyle:{color:'#4d9fff', borderRadius:[3,3,0,0]},
    data: pts.map(function(p){ return p.d_epf_t; }) }] });
  chEC.setOption({ xAxis:{ data:T }, series:[
    Object.assign(seriesLine('正向有功', C.p), { data: pts.map(function(p){ return p.epf_t; }) }),
    Object.assign(seriesLine('正向无功', C.q), { data: pts.map(function(p){ return p.eqf_t; }) })] });
}

/* 电度每 5 分钟自动刷新（上报本身是 30 分钟一次） */
setInterval(function() {
  if (document.getElementById('tab-energy').style.display !== 'none') { loadEnergy(); loadEnergyHist(); }
}, 300000);

/* 今日日报每分钟自动刷新 */
setInterval(function() {
  if (document.getElementById('tab-daily').style.display !== 'none' &&
      document.getElementById('dayPick').value === todayStr()) { loadDaily(); loadPeaks(); }
}, 60000);

/* ---------- 峰值 / 需量（储能容量配置） ---------- */
var chPeakDays = null, peakInited = false;

function initPeak() {
  if (peakInited) { chPeakDays.resize(); return; }
  peakInited = true;
  chPeakDays = echarts.init(document.getElementById('chPeakDays'));
  chPeakDays.setOption({
    tooltip: { trigger:'axis' },
    legend: { textStyle:{color:'#a9bcdc'}, top:2 },
    grid: { left:62, right:20, top:34, bottom:26 },
    xAxis: mkTimeAxis(),
    yAxis: mkValAxis('kW / kVA'),
    series: [
      Object.assign(seriesLine('日有功峰值 kW',  '#ffd75e'), { data: [] }),
      Object.assign(seriesLine('日视在峰值 kVA', '#ff8a5b'), { data: [] }),
      Object.assign(seriesLine('15min 需量 kW',  '#4d9fff'), { data: [] })
    ]
  });
}

function loadPeak() {
  if (!curDevice) return;
  getJSON('api/data.php?action=peak&device=' + encodeURIComponent(curDevice) + '&days=30', renderPeak);
}

function setKv(id, v, unit) {
  var ok = (v !== null && v !== undefined && isFinite(Number(v)));
  document.getElementById(id).innerHTML =
    (ok ? Number(v).toFixed(3) : '--') + (unit ? '<span class="unit">' + unit + '</span>' : '');
  return ok ? Number(v) : null;
}
function setSub(id, txt) { document.getElementById(id).textContent = txt; }

function renderPeak(j) {
  if (!j || !j.ok) return;
  var t = j.today || {};
  var has = (t.peak_p !== null && t.peak_p !== undefined) ||
            (t.peak_s !== null && t.peak_s !== undefined);
  document.getElementById('pkTip').style.display = has ? 'none' : 'block';

  var P = setKv('pkP', t.peak_p, 'kW');   setSub('pkPAt', '峰值时刻 ' + (t.peak_p_at || '--'));
  var S = setKv('pkS', t.peak_s, 'kVA');  setSub('pkSAt', '峰值时刻 ' + (t.peak_s_at || '--'));
  var M = setKv('pkMD', t.md15, 'kW');    setSub('pkMDAt', '需量窗口 ' + (t.md15_at || '--'));
  var I = setKv('pkI', t.peak_i, 'A');    setSub('pkIAt', '峰值时刻 ' + (t.peak_i_at || '--'));

  var avgOk = isFinite(Number(t.avg_p));
  document.getElementById('pkAvg').innerHTML =
    (avgOk ? Number(t.avg_p).toFixed(3) : '--') + '<span class="unit">kW 平均</span>';
  setSub('pkValley', '谷值 ' + (isFinite(Number(t.valley_p)) ? Number(t.valley_p).toFixed(3) : '--') + ' kW');

  var pa = setKv('pkPa', t.pa_peak, 'kW');
  var pb = setKv('pkPb', t.pb_peak, 'kW');
  var pc = setKv('pkPc', t.pc_peak, 'kW');
  var ph = [pa, pb, pc].filter(function(x){ return x !== null; });
  var bal = null;
  if (ph.length === 3) {
    var mx = Math.max.apply(null, ph), mn = Math.min.apply(null, ph);
    bal = mx > 0 ? (mx - mn) / mx * 100 : 0;
    document.getElementById('pkBal').textContent = bal.toFixed(1) + ' %';
  } else {
    document.getElementById('pkBal').textContent = '--';
  }

  /* 尖峰 Top10 */
  var top = j.top || [];
  var tb = document.getElementById('pkTopTable');
  if (!top.length) {
    tb.innerHTML = '<tr><td colspan="4" style="color:var(--sub)">暂无尖峰记录</td></tr>';
  } else {
    tb.innerHTML = '<tr style="color:var(--sub);font-size:12px"><td>时刻</td><td>有功 kW</td><td>视在 kVA</td><td>电流 A</td></tr>' +
      top.map(function(r) {
        var at = (r.peak_at || r.ts || '--');
        return '<tr><td>' + at.substring(5) + '</td><td>' + fmt(r.p_total_peak, 3) +
               '</td><td>' + fmt(r.s_total_peak, 3) + '</td><td>' + fmt(r.i_peak, 2) + '</td></tr>';
      }).join('');
  }

  /* 日峰值趋势 */
  var days = j.days || [];
  if (peakInited) {
    chPeakDays.setOption({
      xAxis: { data: days.map(function(d){ return String(d.day).substring(5); }) },
      series: [
        Object.assign(seriesLine('日有功峰值 kW',  '#ffd75e'), { data: days.map(function(d){ return d.peak_p; }) }),
        Object.assign(seriesLine('日视在峰值 kVA', '#ff8a5b'), { data: days.map(function(d){ return d.peak_s; }) }),
        Object.assign(seriesLine('15min 需量 kW',  '#4d9fff'), { data: days.map(function(d){ return d.md15; }) })
      ]
    });
  }

  /* ---- 储能容量配置参考 ---- */
  var lines = [];
  function kw(v) { return Number(v).toFixed(2) + ' kW'; }
  // 老固件没报视在功率时用 P / pf 估算，避免直接给不出建议
  if (S === null && P !== null) { S = P / 0.9; }
  if (P !== null) {
    lines.push('• <b>PCS 视在容量</b>：按今日视在峰值 <b>' + Number(S).toFixed(2) + ' kVA</b> × 1.15 余量 → 选 <b>≥ ' +
               (S * 1.15).toFixed(1) + ' kVA</b>。功率因数偏低时 kVA 明显大于 kW，按 kW 选型会过载。');
    // 电池功率按"持续口径"配（15 min 需量），不按瞬时启动尖峰配：
    // 尖峰只持续数秒，按它配电池会把功率放大 1.5~2 倍，成本直接失控
    if (M !== null && M > 0) {
      lines.push('• <b>电池持续功率</b>：按 15 分钟最大需量 <b>' + Number(M).toFixed(2) + ' kW</b> × 1.1 → <b>≥ ' +
                 (M * 1.1).toFixed(1) + ' kW</b>。' +
                 '⚠ 不要按瞬时峰值 ' + Number(P).toFixed(2) + ' kW 配电池 —— 峰值/需量比 ' +
                 (P / M).toFixed(2) + '，启动尖峰只持续数秒，' +
                 '按它选型电池功率会放大约 ' + (P / M).toFixed(1) + ' 倍；' +
                 '尖峰应由 PCS 短时过载能力承担（PCS 按上面的 kVA 选）。');
    } else {
      lines.push('• <b>电池 / 逆变有功</b>：按今日有功峰值 <b>' + Number(P).toFixed(2) + ' kW</b> × 1.1 → <b>≥ ' +
                 (P * 1.1).toFixed(1) + ' kW</b>（今日需量尚未算出，暂按峰值口径，偏保守）。');
    }
  }
  if (M !== null) {
    lines.push('• <b>削峰目标</b>：今日 15 分钟最大需量 <b>' + Number(M).toFixed(2) + ' kW</b>（供电局需量电费口径）。' +
               '若目标把需量压到 ' + (M * 0.7).toFixed(1) + ' kW（约 70%），' +
               '储能需具备 <b>≥ ' + (M * 0.3).toFixed(1) + ' kW</b> 的放电能力。');
    lines.push('• <b>电池容量</b>：放电功率 × 需维持时长。以削峰 ' + (M * 0.3).toFixed(1) +
               ' kW、维持 2 h 为例 → ' + (M * 0.3 * 2).toFixed(1) + ' kWh，' +
               '再按 90% 放电深度与 0.9 系统效率折算 → 标称 <b>≥ ' +
               (M * 0.3 * 2 / 0.9 / 0.9).toFixed(1) + ' kWh</b>。');
  }
  if (I !== null) {
    lines.push('• <b>进线核对</b>：今日电流峰值 ' + Number(I).toFixed(1) + ' A，' +
               '并网点开关与电缆载流需 ≥ ' + (I * 1.25).toFixed(0) + ' A（1.25 倍余量）。');
  }
  if (bal !== null) {
    lines.push('• <b>三相不平衡度 ' + bal.toFixed(1) + '%</b>' +
               (bal > 15 ? ' —— 超过 15%，建议分相配置储能或先做相间负荷调整，否则单相过载风险高。'
                         : ' —— 在可接受范围内。'));
  }
  lines.push('• <b>采样口径</b>：固件 2 s 采样、10 s 上报一帧带窗口内最大值，' +
             '峰值分辨率 2 s；15 min 需量为按 900 s 分桶求平均后的最大桶。');
  lines.push('<span style="color:#7f93b8">• 建议至少连续观察 <b>7~30 天</b>再定方案：' +
             '单日峰值容易受临时工况影响，看「日峰值趋势」里的最高点更稳妥。</span>');
  document.getElementById('pkAdvice').innerHTML = lines.length ? lines.join('<br>') : '暂无足够数据给出建议。';
}

/* 峰值页签每 30 秒刷新 */
setInterval(function() {
  if (document.getElementById('tab-peak').style.display !== 'none') { loadPeak(); }
}, 30000);

/* ---------- 数据维护：清除 / 归档 ---------- */
var MT_LABEL = {history:'功率明细', energy_history:'电度明细', realtime:'实时快照',
                energy:'电度快照', daily_peak:'日峰值', hourly:'小时聚合', devices:'设备档案'};
var mtKind = null, mtBusy = false, mtArmed = false, mtArmTimer = null;

function mtOpen(kind) {
  mtKind = kind; mtArmed = false;
  var isArc = (kind === 'archive');
  var btn = document.getElementById('mtDo');
  btn.className = 'doit' + (isArc ? ' archive' : '');
  btn.textContent = isArc ? '确认归档' : '确认清除';
  btn.onclick = function(){ mtRun(); };   /* 上次执行完被改成了"关闭"，这里复位 */
  document.getElementById('mtTitle').textContent =
    isArc ? '📦 归档历史数据' : '🗑 清除历史数据';
  document.getElementById('mtBody').innerHTML = '读取中…';
  document.getElementById('mtTip').innerHTML = '';
  document.getElementById('maintMask').classList.add('on');
  getJSON('api/data.php?action=dbstats', mtRender);
}

function mtRows(t, rows) {
  return '<tr><td>' + (MT_LABEL[t] || t) + ' <span style="color:var(--sub)">' + t + '</span></td>' +
         '<td class="n">' + rows.toLocaleString() + ' 行</td></tr>';
}

function mtRender(j) {
  if (!j || !j.ok) {
    document.getElementById('mtBody').innerHTML = '<div class="warn">读取数据库状态失败。</div>';
    return;
  }
  var t = j.tables, h = '';
  if (mtKind === 'archive') {
    var arcN = (t.history || 0) + (t.energy_history || 0);
    h += '<div class="warn soft">把明细表完整复制一份到按今天日期新建的归档表' +
         '（<b>history_' + j.stamp.replace(/-/g, '') + '</b> 等），' +
         '核对行数一致后再清空工作表。设备档案和日峰值/小时聚合<b>保留</b>。</div>';
    h += '<table>' + mtRows('history', t.history) + mtRows('energy_history', t.energy_history) + '</table>';
    h += '<div style="color:var(--sub)">同时腾空：实时快照 ' + (t.realtime || 0) +
         ' 行、电度快照 ' + (t.energy || 0) + ' 行（每设备一行，下一帧上报立刻重建）</div>';
    h += '<label style="display:block;margin-top:10px;font-size:13px">' +
         '<input type="checkbox" id="mtIncSum"> 连同日峰值(' + (t.daily_peak || 0) +
         ' 行)、小时聚合(' + (t.hourly || 0) + ' 行)一起归档并清空' +
         '<span style="color:var(--sub)">（默认不动：这两张表很小，是配储能看长期趋势用的，清了页面就没历史了）</span></label>';
    if (arcN === 0) h += '<div class="warn">当前没有明细数据可归档。</div>';
  } else {
    h += '<div class="warn">将<b>永久删除</b>下列表里的全部数据，不可恢复（主要用于清除测试数据）。' +
         '设备档案默认保留，设备重新上报时会自动重建。</div>';
    h += '<table>' + mtRows('history', t.history) + mtRows('energy_history', t.energy_history) +
         mtRows('daily_peak', t.daily_peak) + mtRows('hourly', t.hourly) +
         mtRows('realtime', t.realtime) + mtRows('energy', t.energy) + '</table>';
    h += '<label style="display:block;margin-top:8px;font-size:13px">' +
         '<input type="checkbox" id="mtDelDev"> 连设备档案（' + (t.devices || 0) + ' 台）一起删除</label>';
  }
  if (j.archives && j.archives.length) {
    h += '<div class="tip">已有归档表：' + j.archives.map(function(a) {
      return a.table + '(' + a.rows + ')';
    }).join('、') + '</div>';
  }
  document.getElementById('mtBody').innerHTML = h;
  document.getElementById('mtTip').innerHTML =
    '提示：若模拟器/设备正在上报，清完会立刻写入新数据。' +
    '想保持干净，先在服务器上 <code>systemctl stop powermon-simulator</code>。';
}

function mtRun() {
  if (mtBusy) return;
  if (!mtArmed) {                       /* 两道确认：第一次点只是"上膛" */
    mtArmed = true;
    var b = document.getElementById('mtDo');
    b.textContent = '⚠ 再点一次确认';
    clearTimeout(mtArmTimer);
    mtArmTimer = setTimeout(function() {
      mtArmed = false;
      b.textContent = (mtKind === 'archive') ? '确认归档' : '确认清除';
    }, 5000);
    return;
  }
  mtBusy = true;
  var body = 'action=' + mtKind + '&confirm=YES';
  if (mtKind === 'purge') {
    var d = document.getElementById('mtDelDev');
    body += '&keep_devices=' + (d && d.checked ? '0' : '1');
  }
  if (mtKind === 'archive') {
    var s = document.getElementById('mtIncSum');
    if (s && s.checked) body += '&include_summary=1';
  }
  document.getElementById('mtBody').innerHTML = '执行中…';
  fetch('api/data.php', {method:'POST', cache:'no-store',
        headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: body})
    .then(function(r){ return r.json(); })
    .then(function(j){ mtDone(j); })
    .catch(function(){ mtDone({ok:false, error:'网络错误'}); });
}

function mtDone(j) {
  mtBusy = false; mtArmed = false;
  var b = document.getElementById('mtDo');
  b.textContent = '关闭';
  b.className = 'doit';
  b.onclick = function(){ document.getElementById('maintMask').classList.remove('on'); location.reload(); };
  if (!j || !j.ok) {
    document.getElementById('mtBody').innerHTML =
      '<div class="warn">执行失败：' + ((j && j.error) || '未知错误') + '</div>';
    return;
  }
  var h = '';
  if (j.purged) {
    h += '<div class="warn">已清除：</div><table>';
    for (var k in j.purged) h += mtRows(k, j.purged[k]);
    h += '</table>';
  }
  if (j.archived) {
    h += '<div class="warn soft">已归档：</div><table>';
    for (var k2 in j.archived) {
      var m = j.archived[k2];
      h += '<tr><td>' + (MT_LABEL[k2] || k2) + '</td><td class="n">' +
           (m.archive ? ('→ ' + m.archive + '，' + m.rows.toLocaleString() + ' 行') :
            ('0 行，' + m.skipped)) + '</td></tr>';
    }
    h += '</table>';
  }
  h += '<div class="tip">执行时间 ' + (j.stamp || j.at || '') + '，点「关闭」刷新页面。</div>';
  document.getElementById('mtBody').innerHTML = h;
}

/* 维护弹窗只在管理员页面渲染，业主页面元素不存在，这里全部做存在性判断 */
(function() {
  function bind(id, fn) { var el = document.getElementById(id); if (el) el.onclick = fn; }
  bind('btnPurge',   function(){ mtOpen('purge'); });
  bind('btnArchive', function(){ mtOpen('archive'); });
  bind('mtCancel',   function(){ document.getElementById('maintMask').classList.remove('on'); });
  bind('mtDo',       function(){ mtRun(); });
  bind('maintMask',  function(e){ if (e.target === this) this.classList.remove('on'); });
})();

/* 时钟 */
setInterval(function() {
  var d = new Date();
  function p(n){ return (n<10?'0':'')+n; }
  document.getElementById('clock').textContent =
    d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate())+' '+p(d.getHours())+':'+p(d.getMinutes())+':'+p(d.getSeconds());
}, 500);
</script>
</body>
</html>
