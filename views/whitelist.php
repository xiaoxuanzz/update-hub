<div class="dp-dashboard" id="wlApp">
<style>
/* ── 白名单页：页面内私有样式（不改 style.css） ─────────────── */
.wl-notice{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:18px}
.wl-notice-item{background:var(--s1);border:1px solid var(--bd);border-radius:var(--r);padding:12px 14px;display:flex;gap:10px;align-items:flex-start}
.wl-notice-item .dot{width:8px;height:8px;border-radius:50%;margin-top:6px;flex-shrink:0}
.wl-notice-item .t{font-size:12.5px;font-weight:600;margin-bottom:2px}
.wl-notice-item .d{font-size:11.5px;color:var(--t3);line-height:1.5}
.wl-notice-item.full .dot{background:var(--ok)}
.wl-notice-item.rate .dot{background:var(--ac)}
.wl-notice-item.login .dot{background:var(--warn)}

.wl-addform{display:grid;grid-template-columns:1.4fr .9fr .7fr 1.4fr auto;gap:10px;align-items:end;padding:16px 18px}
.wl-addform label{display:block;font-size:11px;color:var(--t3);margin-bottom:5px;text-transform:uppercase;letter-spacing:.4px;font-weight:500}
.wl-addform .input,.wl-addform select{height:36px;font-size:12.5px}
.wl-addform select{padding:0 10px;background:var(--s1);border:1px solid var(--bd);border-radius:8px;color:var(--t1);outline:none;height:36px}
.wl-addform select:focus{border-color:var(--ac);box-shadow:0 0 0 3px var(--ac-bg)}

.wl-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.wl-stat{background:var(--s1);border:1px solid var(--bd);border-radius:var(--r);padding:12px 16px}
.wl-stat .lab{font-size:11px;color:var(--t3);margin-bottom:3px;text-transform:uppercase;letter-spacing:.4px}
.wl-stat .num{font-size:22px;font-weight:700;font-family:var(--mono);line-height:1.2}
.wl-stat.full .num{color:var(--ok)}
.wl-stat.rate .num{color:var(--ac)}
.wl-stat.login .num{color:var(--warn)}

.wl-wrap{display:grid;grid-template-columns:1fr 1.15fr;gap:16px}
.wl-section{background:var(--s1);border:1px solid var(--bd);border-radius:var(--rl);display:flex;flex-direction:column;min-height:0;overflow:hidden}
.wl-section h3{margin:0;padding:13px 16px;font-size:13px;color:var(--t1);border-bottom:1px solid var(--bd);flex-shrink:0;display:flex;align-items:center;gap:10px;font-weight:600}
.wl-section h3 .h3-right{margin-left:auto;font-size:11px;font-weight:400;color:var(--t3);display:flex;gap:6px;align-items:center}
.wl-toolbar{padding:10px 14px;border-bottom:1px solid var(--bd);display:flex;gap:8px;align-items:center;flex-wrap:wrap;flex-shrink:0}
.wl-toolbar input{flex:1;min-width:120px;padding:7px 12px;border:1px solid var(--bd);border-radius:6px;font-size:12.5px;outline:0;transition:.15s;background:var(--s1);color:var(--t1)}
.wl-toolbar input:focus{border-color:var(--ac);box-shadow:0 0 0 2px var(--ac-bg)}
.wl-toolbar input::placeholder{color:var(--t3)}
.wl-fbtn{padding:6px 12px;border:1px solid var(--bd);border-radius:6px;background:var(--s1);color:var(--t2);font-size:11.5px;cursor:pointer;transition:.12s;white-space:nowrap}
.wl-fbtn:hover{border-color:var(--ac);color:var(--ac)}
.wl-fbtn.active{background:var(--ac);color:#fff;border-color:var(--ac)}
.wl-scroll{overflow:auto;max-height:520px;flex:1}
.wl-table{width:100%;border-collapse:collapse;font-size:12.5px}
.wl-table th{padding:9px 12px;text-align:left;background:var(--s3);color:var(--t3);font-size:11px;font-weight:500;text-transform:uppercase;letter-spacing:.4px;border-bottom:1px solid var(--bd);position:sticky;top:0;z-index:2;white-space:nowrap}
.wl-table td{padding:9px 12px;text-align:left;border-bottom:1px solid var(--bd);color:var(--t1);white-space:nowrap;max-width:170px;overflow:hidden;text-overflow:ellipsis}
.wl-table tr:last-child td{border-bottom:none}
.wl-table tr:hover td{background:var(--ac-bg)}
.wl-empty{color:var(--t3);text-align:center;padding:36px 0;font-size:12.5px}
.wl-mono{font-family:var(--mono);font-size:11.5px}
.wl-badge{display:inline-block;font-size:10px;padding:2px 8px;border-radius:4px;font-weight:500;white-space:nowrap}
.wl-badge.full{background:var(--ok-bg);color:var(--ok)}
.wl-badge.rate{background:var(--ac-bg2);color:var(--ac)}
.wl-badge.login{background:var(--warn-bg);color:var(--warn)}
.wl-badge.mute{background:var(--s3);color:var(--t2)}
.wl-badge.exp{background:var(--err-bg);color:var(--err)}
.wl-btn-xs{font-size:11px;padding:3px 8px;border-radius:5px;border:1px solid var(--bd);background:var(--s1);cursor:pointer;color:var(--t2);transition:.15s;white-space:nowrap}
.wl-btn-xs:hover{border-color:var(--ac);color:var(--ac)}
.wl-btn-xs.del{color:var(--err);border-color:rgba(239,68,68,.25)}
.wl-btn-xs.del:hover{background:var(--err-bg);border-color:var(--err);color:var(--err)}
.wl-btn-xs.add{color:var(--ok);border-color:rgba(16,185,129,.3)}
.wl-btn-xs.add:hover{background:var(--ok-bg);border-color:var(--ok)}
.wl-btn-xs[disabled]{opacity:.5;cursor:not-allowed}
.wl-ops{display:flex;gap:5px;flex-wrap:wrap}
.wl-tip{font-size:11px;color:var(--t3);padding:0 18px 14px}
.wl-levelpick{display:grid;gap:8px;margin-top:6px}
.wl-levelpick button{text-align:left;padding:11px 14px;border:1px solid var(--bd);background:var(--s1);border-radius:8px;cursor:pointer;transition:.15s}
.wl-levelpick button:hover{border-color:var(--ac);background:var(--ac-bg)}
.wl-levelpick .lt{font-size:12.5px;font-weight:600;margin-bottom:2px}
.wl-levelpick .ld{font-size:11.5px;color:var(--t3)}
.wl-modactions{display:flex;justify-content:flex-end;gap:8px;margin-top:18px}
@media(max-width:900px){
  .wl-wrap{grid-template-columns:1fr}
  .wl-notice{grid-template-columns:1fr}
  .wl-stats{grid-template-columns:1fr 1fr}
  .wl-addform{grid-template-columns:1fr}
  .wl-scroll{max-height:340px}
  .wl-table th,.wl-table td{padding:7px 8px;font-size:11.5px}
  .wl-table td{max-width:110px}
}
</style>

  <!-- 页头 -->
  <div class="pg-head">
    <div class="pg-head-main">
      <p class="pg-head-sub">白名单设备免除限流与自动封禁，支持单 IP 与 CIDR 网段，可分级、可设有效期</p>
    </div>
    <div class="pg-head-actions">
      <span class="sec-badge sec-badge-info" id="wlHeadCount">共 -- 条</span>
    </div>
  </div>

  <!-- ① 等级说明条（默认收起，需要时展开） -->
  <div class="wl-notice" id="wlNotice">
    <div class="wl-notice-item full"><span class="dot"></span><div>
      <div class="t">完全信任 · full</div>
      <div class="d">免除限流、免封禁、免登录限流，视为内部可信设备。</div></div></div>
    <div class="wl-notice-item rate"><span class="dot"></span><div>
      <div class="t">仅免限流 · rate</div>
      <div class="d">免访问/下载/检测限流与自动封禁，登录仍受限流。</div></div></div>
    <div class="wl-notice-item login"><span class="dot"></span><div>
      <div class="t">仅免登录限流 · login</div>
      <div class="d">只免除登录接口的限流，其它限流照常生效。</div></div></div>
  </div>

  <!-- ② 手动添加 -->
  <div class="wl-section" style="margin-bottom:16px">
    <h3>手动添加白名单 <span class="h3-right">支持 CIDR 网段</span></h3>
    <form class="wl-addform" id="wlAddForm" onsubmit="return wlAdd(event)">
      <div><label>IP 或网段</label><input class="input wl-mono" id="wlAddIp" placeholder="1.2.3.4 或 10.0.0.0/8" autocomplete="off" required></div>
      <div><label>等级</label>
        <select id="wlAddLevel">
          <option value="full">完全信任 (full)</option>
          <option value="rate">仅免限流 (rate)</option>
          <option value="login">仅免登录限流 (login)</option>
        </select></div>
      <div><label>有效期（天，0=永久）</label><input class="input wl-mono" id="wlAddDays" type="number" min="0" max="3650" value="0"></div>
      <div><label>备注</label><input class="input" id="wlAddLabel" placeholder="例如：办公室出口" maxlength="120"></div>
      <div style="display:flex;gap:6px"><button class="btn primary" type="submit" id="wlAddBtn">添加</button></div>
    </form>
    <div class="wl-tip">被加入白名单的设备不会触发限流与自动封禁；若该 IP 目前被封禁，仍需先解封。</div>
  </div>

  <!-- ③ 统计卡片 -->
  <div class="wl-stats">
    <div class="wl-stat"><div class="lab">白名单总数</div><div class="num" id="wlTotal">--</div></div>
    <div class="wl-stat full"><div class="lab">完全信任</div><div class="num" id="wlFull">--</div></div>
    <div class="wl-stat rate"><div class="lab">仅免限流</div><div class="num" id="wlRate">--</div></div>
    <div class="wl-stat login"><div class="lab">仅免登录</div><div class="num" id="wlLogin">--</div></div>
  </div>

  <!-- ④+⑤ 设备 / 白名单 -->
  <div class="wl-wrap">
    <div class="wl-section">
      <h3>设备列表 <span class="h3-right" id="wlDevCount"></span></h3>
      <div class="wl-toolbar">
        <input type="text" id="wlDevSearch" placeholder="搜索 IP、Client ID、系统…" autocomplete="off">
        <button class="wl-fbtn active" id="wlFilterNormal" onclick="wlSetFilter('normal')">未添加</button>
        <button class="wl-fbtn" id="wlFilterAll" onclick="wlSetFilter('all')">全部</button>
        <button class="wl-fbtn" onclick="wlClearDevices()" style="color:var(--err);border-color:rgba(239,68,68,.25)">清除未添加</button>
      </div>
      <div class="wl-scroll">
        <table class="wl-table">
          <thead><tr><th>IP</th><th>系统</th><th>浏览器</th><th>Client ID</th><th>次数</th><th>最后访问</th><th>操作</th></tr></thead>
          <tbody id="wlDevBody"><tr><td colspan="7" class="wl-empty">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>

    <div class="wl-section">
      <h3>当前白名单 <span class="h3-right"><input type="text" id="wlSearch" placeholder="搜索 IP / 备注" style="padding:4px 9px;border:1px solid var(--bd);border-radius:5px;font-size:11.5px;outline:0;width:130px"></span></h3>
      <div class="wl-scroll">
        <table class="wl-table">
          <thead><tr><th>IP / 网段</th><th>类型</th><th>等级</th><th>备注</th><th>命中</th><th>最后命中</th><th>到期</th><th>操作</th></tr></thead>
          <tbody id="wlBody"><tr><td colspan="8" class="wl-empty">加载中…</td></tr></tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- 选等级弹窗（添加设备时用） -->
  <div class="modal-overlay" id="wlLevelModal">
    <div class="modal">
      <h3>为 <span id="wlPickIp" class="wl-mono"></span> 选择白名单等级</h3>
      <div class="wl-levelpick">
        <button type="button" onclick="wlPickLevel('full')"><div class="lt">完全信任 · full</div><div class="ld">免限流、免封禁、免登录限流</div></button>
        <button type="button" onclick="wlPickLevel('rate')"><div class="lt">仅免限流 · rate</div><div class="ld">免限流与自动封禁，登录仍受限流</div></button>
        <button type="button" onclick="wlPickLevel('login')"><div class="lt">仅免登录限流 · login</div><div class="ld">只免登录接口限流</div></button>
      </div>
      <div class="wl-modactions">
        <button class="btn" type="button" onclick="closeModal('wlLevelModal')">取消</button>
      </div>
    </div>
  </div>

  <!-- 改等级弹窗 -->
  <div class="modal-overlay" id="wlEditModal">
    <div class="modal">
      <h3>修改白名单</h3>
      <div class="wl-addform" style="grid-template-columns:1fr;padding:0">
        <div><label>IP / 网段</label><input class="input wl-mono" id="wlEditIp" disabled></div>
        <div><label>等级</label>
          <select id="wlEditLevel">
            <option value="full">完全信任 (full)</option>
            <option value="rate">仅免限流 (rate)</option>
            <option value="login">仅免登录限流 (login)</option>
          </select></div>
        <div><label>备注</label><input class="input" id="wlEditLabel" maxlength="120"></div>
        <div><label>有效期（天，0=永久，留空不改）</label><input class="input wl-mono" id="wlEditDays" type="number" min="0" max="3650" placeholder="留空 = 不修改"></div>
      </div>
      <div class="wl-modactions">
        <button class="btn" type="button" onclick="closeModal('wlEditModal')">取消</button>
        <button class="btn primary" type="button" onclick="wlSaveEdit()">保存</button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var devFilter = 'normal';
  var devTimer = null;
  var wlRows = [];
  var editingId = 0;
  var pendingIp = '';

  function $(id) { return document.getElementById(id); }
  function esc(s) {
    return String(s === null || s === undefined ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function ago(t) {
    if (!t) return '-';
    var s = Math.floor((Date.now() - new Date(String(t).replace(/-/g, '/')).getTime()) / 1000);
    if (isNaN(s)) return esc(t);
    if (s < 0) s = 0;
    if (s < 60) return s + ' 秒前';
    if (s < 3600) return Math.floor(s / 60) + ' 分钟前';
    if (s < 86400) return Math.floor(s / 3600) + ' 小时前';
    return Math.floor(s / 86400) + ' 天前';
  }
  function leftDays(t) {
    if (!t) return '永久';
    var s = Math.floor((new Date(String(t).replace(/-/g, '/')).getTime() - Date.now()) / 1000);
    if (isNaN(s)) return esc(t);
    if (s <= 0) return '已过期';
    if (s < 86400) return Math.ceil(s / 3600) + ' 小时后';
    return Math.ceil(s / 86400) + ' 天后';
  }
  var LEVEL_TXT = { full: '完全信任', rate: '仅免限流', login: '仅免登录' };
  var LEVEL_CLS = { full: 'full', rate: 'rate', login: 'login' };

  // ── 设备列表 ──────────────────────────────────────────────
  function loadDevices() {
    var q = $('wlDevSearch').value.trim();
    var url = '/api/devices?filter=' + devFilter + (q ? '&q=' + encodeURIComponent(q) : '');
    apiGet(url).then(function (d) {
      var body = $('wlDevBody');
      if (!Array.isArray(d)) {
        body.innerHTML = '<tr><td colspan="7" class="wl-empty">' + esc((d && d.error) || '读取失败') + '</td></tr>';
        return;
      }
      $('wlDevCount').textContent = d.length + ' 条';
      if (!d.length) {
        body.innerHTML = '<tr><td colspan="7" class="wl-empty">未找到设备</td></tr>';
        return;
      }
      var h = '';
      d.forEach(function (r) {
        var badge = '';
        if (r.wid) {
          var lv = r.wlevel || 'full';
          badge = '<span class="wl-badge ' + (LEVEL_CLS[lv] || 'mute') + '">已添加 · ' + esc(LEVEL_TXT[lv] || lv) + '</span>';
        } else if (r.is_blocked) {
          badge = '<button class="wl-btn-xs add" data-ip="' + esc(r.ip) + '" onclick="wlPickOpen(this)">添加</button>'
            + ' <span class="wl-badge exp">限流中</span>';
        } else {
          badge = '<button class="wl-btn-xs add" data-ip="' + esc(r.ip) + '" onclick="wlPickOpen(this)">添加</button>';
        }
        h += '<tr>'
          + '<td class="wl-mono" title="' + esc(r.ip) + '">' + esc(r.ip) + '</td>'
          + '<td>' + esc(r.os || '-') + '</td>'
          + '<td>' + esc(r.browser || '-') + '</td>'
          + '<td title="' + esc(r.client_ids || '') + '">' + esc(String(r.client_ids || '-').substring(0, 14)) + '</td>'
          + '<td>' + (r.count || 0) + '</td>'
          + '<td class="text-muted" style="font-size:11.5px">' + ago(r.last_seen) + '</td>'
          + '<td><div class="wl-ops">' + badge + '</div></td>'
          + '</tr>';
      });
      body.innerHTML = h;
    }).catch(function () {
      $('wlDevBody').innerHTML = '<tr><td colspan="7" class="wl-empty">读取失败</td></tr>';
    });
  }

  window.wlSetFilter = function (f) {
    devFilter = (f === 'all') ? 'all' : 'normal';
    $('wlFilterNormal').className = 'wl-fbtn' + (devFilter === 'normal' ? ' active' : '');
    $('wlFilterAll').className = 'wl-fbtn' + (devFilter === 'all' ? ' active' : '');
    loadDevices();
  };

  $('wlDevSearch').addEventListener('input', function () {
    clearTimeout(devTimer);
    devTimer = setTimeout(loadDevices, 260);
  });
  $('wlDevSearch').addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { clearTimeout(devTimer); loadDevices(); }
  });

  // ── 添加：选等级 ──────────────────────────────────────────
  window.wlPickOpen = function (btn) {
    pendingIp = btn.getAttribute('data-ip') || '';
    $('wlPickIp').textContent = pendingIp;
    openModal('wlLevelModal');
  };

  window.wlPickLevel = function (level) {
    closeModal('wlLevelModal');
    if (!pendingIp) return;
    api('/api/whitelist/add', { method: 'POST', body: { ip: pendingIp, level: level } })
      .then(function (r) {
        if (!r.ok) { toast(r.error || '添加失败', 'error'); return; }
        toast('已添加 ' + r.ip + '（' + (LEVEL_TXT[r.level] || r.level) + '）');
        loadWhitelist(); loadDevices();
      }).catch(function () { toast('添加失败', 'error'); });
  };

  // ── 手动添加表单 ──────────────────────────────────────────
  window.wlAdd = function (ev) {
    ev.preventDefault();
    var ip = $('wlAddIp').value.trim();
    var level = $('wlAddLevel').value;
    var days = parseInt($('wlAddDays').value, 10);
    var label = $('wlAddLabel').value.trim();
    if (!ip) { toast('请填写 IP 或网段', 'error'); return false; }
    if (isNaN(days) || days < 0) days = 0;
    var btn = $('wlAddBtn'); btn.disabled = true; btn.textContent = '添加中…';
    api('/api/whitelist/add', { method: 'POST', body: { ip: ip, level: level, expires_days: days, label: label } })
      .then(function (r) {
        btn.disabled = false; btn.textContent = '添加';
        if (!r.ok) { toast(r.error || '添加失败', 'error'); return; }
        toast('已添加 ' + r.ip + '（' + (LEVEL_TXT[r.level] || r.level) + (r.expires_at ? ' · ' + leftDays(r.expires_at) : ' · 永久') + '）');
        $('wlAddIp').value = ''; $('wlAddLabel').value = ''; $('wlAddDays').value = '0';
        loadWhitelist(); loadDevices();
      }).catch(function () { btn.disabled = false; btn.textContent = '添加'; });
    return false;
  };

  // ── 白名单表 ──────────────────────────────────────────────
  function loadWhitelist() {
    var q = $('wlSearch').value.trim();
    apiGet('/api/whitelist' + (q ? '?q=' + encodeURIComponent(q) : '')).then(function (d) {
      var body = $('wlBody');
      if (!Array.isArray(d)) {
        body.innerHTML = '<tr><td colspan="8" class="wl-empty">' + esc((d && d.error) || '读取失败') + '</td></tr>';
        return;
      }
      wlRows = d;
      renderStats(d);
      if (!d.length) {
        body.innerHTML = '<tr><td colspan="8" class="wl-empty">暂无白名单条目</td></tr>';
        return;
      }
      var h = '';
      d.forEach(function (r) {
        var lv = LEVEL_CLS[r.level] || 'mute';
        var expBadge = r.is_expired ? ' <span class="wl-badge exp">已过期</span>' : '';
        h += '<tr>'
          + '<td class="wl-mono" title="' + esc(r.ip) + '">' + esc(r.ip) + '</td>'
          + '<td><span class="wl-badge mute">' + esc(r.ip_kind || '-') + '</span></td>'
          + '<td><span class="wl-badge ' + lv + '">' + esc(LEVEL_TXT[r.level] || r.level) + '</span>' + expBadge + '</td>'
          + '<td title="' + esc(r.label || r.reason || '') + '">' + esc(r.label || r.reason || '-') + '</td>'
          + '<td>' + (r.hits || 0) + '</td>'
          + '<td class="text-muted" style="font-size:11.5px">' + ago(r.last_hit_at) + '</td>'
          + '<td class="text-muted" style="font-size:11.5px">' + leftDays(r.expires_at) + '</td>'
          + '<td><div class="wl-ops">'
          + '<button class="wl-btn-xs" data-id="' + r.id + '" onclick="wlEditOpen(this)">改等级</button>'
          + '<button class="wl-btn-xs del" data-id="' + r.id + '" data-ip="' + esc(r.ip) + '" onclick="wlRemove(this)">移除</button>'
          + '<button class="wl-btn-xs del" data-id="' + r.id + '" data-ip="' + esc(r.ip) + '" onclick="wlBan(this)">封禁</button>'
          + '</div></td></tr>';
      });
      body.innerHTML = h;
    }).catch(function () {
      $('wlBody').innerHTML = '<tr><td colspan="8" class="wl-empty">读取失败</td></tr>';
    });
  }

  function renderStats(rows) {
    var c = { full: 0, rate: 0, login: 0 };
    rows.forEach(function (r) {
      if (r.is_expired) return;
      if (c[r.level] === undefined) c[r.level] = 0;
      c[r.level]++;
    });
    $('wlTotal').textContent = rows.length;
    $('wlFull').textContent = c.full || 0;
    $('wlRate').textContent = c.rate || 0;
    $('wlLogin').textContent = c.login || 0;
    var hc = $('wlHeadCount');
    if (hc) hc.textContent = '共 ' + rows.length + ' 条';
  }

  $('wlSearch').addEventListener('input', function () {
    clearTimeout(devTimer);
    devTimer = setTimeout(loadWhitelist, 260);
  });

  // ── 改等级 / 移除 / 封禁 ──────────────────────────────────
  window.wlEditOpen = function (btn) {
    var id = parseInt(btn.getAttribute('data-id'), 10);
    var row = null;
    wlRows.forEach(function (r) { if (r.id === id) row = r; });
    if (!row) return;
    editingId = id;
    $('wlEditIp').value = row.ip;
    $('wlEditLevel').value = row.level || 'full';
    $('wlEditLabel').value = row.label || '';
    $('wlEditDays').value = '';
    openModal('wlEditModal');
  };

  window.wlSaveEdit = function () {
    if (!editingId) return;
    var body = {
      id: editingId,
      level: $('wlEditLevel').value,
      label: $('wlEditLabel').value.trim()
    };
    var raw = String($('wlEditDays').value).trim();
    if (raw !== '' && !isNaN(parseInt(raw, 10))) body.expires_days = parseInt(raw, 10);
    api('/api/whitelist/update', { method: 'POST', body: body }).then(function (r) {
      if (!r.ok) { toast(r.error || '保存失败', 'error'); return; }
      closeModal('wlEditModal');
      toast('已更新');
      loadWhitelist();
    }).catch(function () { toast('保存失败', 'error'); });
  };

  window.wlRemove = function (btn) {
    var id = parseInt(btn.getAttribute('data-id'), 10);
    var ip = btn.getAttribute('data-ip');
    if (!confirm('确定从白名单移除 ' + ip + '？')) return;
    btn.disabled = true;
    api('/api/whitelist/delete', { method: 'POST', body: { id: id } }).then(function (r) {
      btn.disabled = false;
      if (!r.ok) { toast(r.error || '移除失败', 'error'); return; }
      toast('已移除 ' + ip);
      loadWhitelist(); loadDevices();
    }).catch(function () { btn.disabled = false; });
  };

  window.wlBan = function (btn) {
    var id = parseInt(btn.getAttribute('data-id'), 10);
    var ip = btn.getAttribute('data-ip');
    if (!confirm('将 ' + ip + ' 移出白名单并永久封禁？')) return;
    btn.disabled = true;
    api('/api/whitelist/ban', { method: 'POST', body: { id: id, reason: '从白名单手动封禁' } }).then(function (r) {
      btn.disabled = false;
      if (!r.ok) { toast(r.error || '封禁失败', 'error'); return; }
      toast('已封禁 ' + ip);
      loadWhitelist(); loadDevices();
    }).catch(function () { btn.disabled = false; });
  };

  window.wlClearDevices = function () {
    if (!confirm('清除所有未加入白名单的设备记录？白名单内的 IP 会被保留。')) return;
    api('/api/devices/clear', { method: 'POST', body: {} }).then(function (r) {
      if (!r.ok) { toast(r.error || '操作失败', 'error'); return; }
      toast(r.msg || ('已清除 ' + (r.deleted || 0) + ' 条设备记录'));
      loadDevices();
    }).catch(function () { toast('操作失败', 'error'); });
  };

  // ── 启动 ──────────────────────────────────────────────────
  loadDevices();
  loadWhitelist();
})();
</script>
