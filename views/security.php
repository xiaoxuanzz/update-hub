<div class="dp-dashboard" id="secApp">
<style>
/* ── 安全中心：本页私有样式（不动 style.css） ───────────────── */
.sec-topbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:18px}
.sec-topbar h3{font-size:18px;font-weight:600;margin-right:4px}
.sec-lock-badge{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:20px;font-size:12px;font-weight:600;border:1px solid}
.sec-lock-badge.locked{background:var(--err-bg);color:var(--err);border-color:rgba(239,68,68,.25)}
.sec-lock-badge.normal{background:var(--ok-bg);color:var(--ok);border-color:rgba(16,185,129,.25)}
.sec-lock-badge.off{background:var(--warn-bg);color:var(--warn);border-color:rgba(245,158,11,.25)}
.sec-lock-dot{width:7px;height:7px;border-radius:50%;background:currentColor;box-shadow:0 0 0 3px rgba(0,0,0,.04);animation:secPulse 1.8s infinite}
@keyframes secPulse{0%,100%{opacity:1}50%{opacity:.35}}
.sec-topbar .spacer{margin-left:auto}
.sec-scroll{max-height:340px;overflow-y:auto}
.sec-scroll::-webkit-scrollbar{width:6px}
.sec-scroll::-webkit-scrollbar-thumb{background:var(--bd2);border-radius:3px}
.sec-form{display:grid;grid-template-columns:1.4fr 2fr .7fr auto;gap:10px;align-items:end;padding:16px 18px}
.sec-form label{display:block;font-size:11px;color:var(--t3);margin-bottom:5px;text-transform:uppercase;letter-spacing:.4px;font-weight:500}
.sec-form .input{height:36px;font-size:12.5px}
.sec-hint{font-size:11px;color:var(--t3);padding:0 18px 14px}
.sec-badge-ok{background:var(--ok-bg);color:var(--ok)}
.sec-badge-warn{background:var(--warn-bg);color:var(--warn)}
.sec-badge-info{background:var(--ac-bg2);color:var(--ac)}
.sec-badge-mute{background:var(--s3);color:var(--t2)}
.sec-empty{padding:34px 16px;text-align:center;color:var(--t3);font-size:12.5px}
.sec-kv{display:flex;gap:4px;align-items:center;flex-wrap:wrap}
.sec-policy{padding:16px 18px}
.sec-policy-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px 20px}
.sec-field{min-width:0}
.sec-field .lab{font-size:12px;color:var(--t2);margin-bottom:5px;display:flex;align-items:center;gap:6px}
.sec-field .desc{font-size:11px;color:var(--t3);margin-top:4px;line-height:1.45}
.sec-field .input{height:34px;font-size:12.5px}
.sec-switch{position:relative;display:inline-flex;align-items:center;gap:8px;cursor:pointer;user-select:none}
.sec-switch input{position:absolute;opacity:0;width:0;height:0}
.sec-switch .track{width:38px;height:20px;border-radius:10px;background:var(--bd2);transition:.18s;position:relative;flex-shrink:0}
.sec-switch .track::after{content:'';position:absolute;top:2px;left:2px;width:16px;height:16px;border-radius:50%;background:#fff;transition:.18s;box-shadow:0 1px 3px rgba(0,0,0,.2)}
.sec-switch input:checked + .track{background:var(--ac)}
.sec-switch input:checked + .track::after{transform:translateX(18px)}
.sec-switch .txt{font-size:12.5px;color:var(--t1)}
.sec-subhead{margin:20px 0 10px;font-size:11px;font-weight:600;color:var(--t3);text-transform:uppercase;letter-spacing:.6px;display:flex;align-items:center;gap:8px}
.sec-subhead::after{content:'';flex:1;height:1px;background:var(--bd)}
.sec-limit-row{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px}
.sec-limit-row .input{height:32px;font-size:12px}
.sec-policy-actions{display:flex;align-items:center;gap:10px;margin-top:18px;padding-top:16px;border-top:1px solid var(--bd)}
.sec-status{font-size:12px;color:var(--t3);margin-left:auto}
.sec-status.ok{color:var(--ok)}
.sec-status.err{color:var(--err)}
.sec-btn-xs{font-size:11px;padding:3px 9px;border-radius:5px;border:1px solid var(--bd);background:var(--s1);cursor:pointer;color:var(--t2);transition:.15s;white-space:nowrap}
.sec-btn-xs:hover{border-color:var(--ac);color:var(--ac)}
.sec-btn-xs.danger{color:var(--err);border-color:rgba(239,68,68,.25)}
.sec-btn-xs.danger:hover{background:var(--err-bg);border-color:var(--err);color:var(--err)}
.sec-btn-xs[disabled]{opacity:.5;cursor:not-allowed}
.sec-mono{font-family:var(--mono);font-size:11.5px}
.sec-events td{white-space:normal}
.sec-trunc{max-width:280px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;vertical-align:bottom}
@media(max-width:900px){
  .sec-form{grid-template-columns:1fr}
  .sec-limit-row{grid-template-columns:1fr 1fr 1fr}
  .sec-policy-grid{grid-template-columns:1fr}
  .sec-topbar .spacer{margin-left:0;width:100%}
  .sec-scroll{max-height:260px}
}
</style>

  <!-- ① 页头：攻击锁状态 + 快捷操作 -->
  <div class="pg-head">
    <div class="pg-head-main">
      <p class="pg-head-sub">实时查看攻击状态、封禁与限流，处置动作即时生效</p>
    </div>
    <div class="pg-head-actions">
      <span class="sec-lock-badge normal" id="secLockBadge"><span class="sec-lock-dot"></span><span id="secLockText">加载中…</span></span>
      <span class="text-muted text-sm" id="secLockMeta"></span>
      <button class="btn sm" id="secBtnLock" onclick="secSetLock(true)">🔒 手动锁定</button>
      <button class="btn sm" id="secBtnUnlock" onclick="secSetLock(false)">🔓 解除锁定</button>
      <button class="btn sm" onclick="secUnbanAll()">一键解封</button>
      <button class="btn sm" onclick="secCleanup()">清理过期数据</button>
    </div>
  </div>

  <!-- 标签栏 -->
  <div class="tabs" id="secTabs">
    <button class="tab active" data-tab="dash">总览</button>
    <button class="tab" data-tab="ban">封禁与限流</button>
    <button class="tab" data-tab="policy">安全策略</button>
  </div>

  <!-- ══════ 面板 1：总览 ══════ -->
  <div class="tab-panel active" id="panel-dash">

  <!-- ② 指标卡片 -->
  <div class="dp-metrics">
    <div class="dp-card"><div class="dp-card-icon dp-blue"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">今日下载</div><div class="dp-card-num" id="secDownloads">--</div></div></div>
    <div class="dp-card"><div class="dp-card-icon dp-orange"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">今日限制</div><div class="dp-card-num" id="secBlocked">--</div></div></div>
    <div class="dp-card"><div class="dp-card-icon dp-red"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">今日爬虫</div><div class="dp-card-num" id="secCrawlers">--</div></div></div>
    <div class="dp-card"><div class="dp-card-icon dp-purple"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="4" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="18" x2="12" y2="21"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">今日工具 UA</div><div class="dp-card-num" id="secToolUa">--</div></div></div>
    <div class="dp-card"><div class="dp-card-icon dp-red"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">今日登录失败</div><div class="dp-card-num" id="secLoginFail">--</div></div></div>
    <div class="dp-card"><div class="dp-card-icon dp-red"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">当前封禁</div><div class="dp-card-num" id="secBanned">--</div></div></div>
    <div class="dp-card"><div class="dp-card-icon dp-blue"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 6L9 17l-5-5"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">白名单</div><div class="dp-card-num" id="secWhite">--</div></div></div>
    <div class="dp-card"><div class="dp-card-icon dp-orange"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg></div>
      <div class="dp-card-body"><div class="dp-card-label">攻击指数</div><div class="dp-card-num" id="secAttack">--</div></div></div>
  </div>

  </div><!-- /panel-dash -->

  <!-- ══════ 面板 2：封禁与限流 ══════ -->
  <div class="tab-panel" id="panel-ban">

  <!-- ③ 手动封禁 -->
  <div class="dp-panel">
    <div class="dp-panel-head">手动封禁 IP / 网段</div>
    <form class="sec-form" id="secBanForm" onsubmit="return secDoBan(event)">
      <div><label>IP 或网段</label><input class="input mono" name="ip" id="secBanIp" placeholder="1.2.3.4 或 10.0.0.0/8" autocomplete="off" required></div>
      <div><label>原因</label><input class="input" name="reason" id="secBanReason" placeholder="例如：恶意扫描" maxlength="200"></div>
      <div><label>时长（小时，0=永久）</label><input class="input mono" name="hours" id="secBanHours" type="number" min="0" max="87600" value="24"></div>
      <div><button class="btn primary" type="submit" id="secBanSubmit">封禁</button></div>
    </form>
    <div class="sec-hint">支持 CIDR 网段（如 <span class="sec-mono">10.0.0.0/8</span>）。若该 IP 已在白名单中，封禁会一并移除对应白名单条目。</div>
  </div>

  <!-- ④+⑤ 封禁表 / 限流表 -->
  <div class="dp-row">
    <div class="dp-col-7">
      <div class="dp-panel" style="margin-bottom:0">
        <div class="dp-panel-head">被封禁 IP <span class="text-muted text-sm" id="secBannedCount"></span></div>
        <div class="sec-scroll"><div class="dp-panel-body" id="secBannedList"><div class="dp-loading">加载中…</div></div></div>
      </div>
    </div>
    <div class="dp-col-5">
      <div class="dp-panel" style="margin-bottom:0">
        <div class="dp-panel-head">限流中 IP</div>
        <div class="sec-scroll"><div class="dp-panel-body" id="secRateList"><div class="dp-loading">加载中…</div></div></div>
      </div>
    </div>
  </div>

  <!-- ⑥ 来源 TOP10 + 最近事件 -->
  <div class="dp-row" style="margin-top:16px">
    <div class="dp-col-5">
      <div class="dp-panel" style="margin-bottom:0">
        <div class="dp-panel-head">攻击来源 TOP10 <span class="text-muted text-sm">近 30 天</span></div>
        <div class="sec-scroll"><div class="dp-panel-body" id="secTopIps"><div class="dp-loading">加载中…</div></div></div>
      </div>
    </div>
    <div class="dp-col-7">
      <div class="dp-panel" style="margin-bottom:0">
        <div class="dp-panel-head">最近安全事件</div>
        <div class="sec-scroll"><div class="dp-panel-body" id="secEvents"><div class="dp-loading">加载中…</div></div></div>
      </div>
    </div>
  </div>

  </div><!-- /panel-ban -->

  <!-- ══════ 面板 3：安全策略 ══════ -->
  <div class="tab-panel" id="panel-policy">

  <!-- ⑦ 安全策略 -->
  <div class="dp-panel" style="margin-top:0">
    <div class="dp-panel-head">安全策略 <span class="text-muted text-sm">保存后立即生效</span></div>
    <div class="sec-policy">
      <div class="sec-policy-grid">
        <div class="sec-field">
          <div class="lab">攻击锁 <span class="text-muted text-sm">检测到攻击时隔离公网</span></div>
          <label class="sec-switch"><input type="checkbox" id="setAttackGuard" data-key="attack_guard"><span class="track"></span><span class="txt" id="setAttackGuardTxt">关闭</span></label>
        </div>
        <div class="sec-field">
          <div class="lab">工具 UA 拦截 <span class="text-muted text-sm">curl / python / 无头浏览器</span></div>
          <label class="sec-switch"><input type="checkbox" id="setBlockProxyUa" data-key="block_proxy_ua"><span class="track"></span><span class="txt" id="setBlockProxyUaTxt">关闭</span></label>
        </div>
        <div class="sec-field">
          <div class="lab">CSRF 强制校验</div>
          <label class="sec-switch"><input type="checkbox" id="setCsrfEnforce" data-key="csrf_enforce"><span class="track"></span><span class="txt" id="setCsrfEnforceTxt">关闭</span></label>
        </div>
        <div class="sec-field">
          <div class="lab">爬虫陷阱（假文件）</div>
          <label class="sec-switch"><input type="checkbox" id="setHoneypot" data-key="honeypot_enabled"><span class="track"></span><span class="txt" id="setHoneypotTxt">关闭</span></label>
        </div>
        <div class="sec-field">
          <div class="lab">自动封禁阈值 <span class="text-muted text-sm">24h 内限流轮次</span></div>
          <input class="input mono" type="number" min="1" max="100" id="setAutoBanThreshold" data-key="auto_ban_threshold">
        </div>
        <div class="sec-field">
          <div class="lab">自动封禁时长（小时，0=永久）</div>
          <input class="input mono" type="number" min="0" max="8760" id="setAutoBanHours" data-key="auto_ban_hours">
        </div>
        <div class="sec-field">
          <div class="lab">攻击锁阈值 <span class="text-muted text-sm">60s 内 rate_block 数</span></div>
          <input class="input mono" type="number" min="1" max="100000" id="setAttackLockThreshold" data-key="attack_lock_threshold">
          <div class="desc">达到即自动锁定公网访问；回落到阈值一半以下自动解除。</div>
        </div>
        <div class="sec-field" style="grid-column:1/-1">
          <div class="lab">可信代理（只有这些地址的 X-Forwarded-For / CF-Connecting-IP 才被采信）</div>
          <input class="input mono" id="setTrustedProxies" data-key="trusted_proxies" placeholder="127.0.0.1, 10.0.0.0/8（留空则不信任任何代理头）">
          <div class="desc">逗号或空格分隔，支持单 IP 与 CIDR。</div>
        </div>
      </div>

      <div class="sec-subhead">限流参数</div>
      <div class="sec-policy-grid">
        <div class="sec-field">
          <div class="lab">登录 login：次数 / 窗口(s) / 封禁(s)</div>
          <div class="sec-limit-row">
            <input class="input mono" type="number" id="setLoginMax" data-key="login_max">
            <input class="input mono" type="number" id="setLoginWindow" data-key="login_window">
            <input class="input mono" type="number" id="setLoginBlock" data-key="login_block">
          </div>
        </div>
        <div class="sec-field">
          <div class="lab">下载 dl：次数 / 窗口(s) / 封禁(s)</div>
          <div class="sec-limit-row">
            <input class="input mono" type="number" id="setDlMax" data-key="dl_max">
            <input class="input mono" type="number" id="setDlWindow" data-key="dl_window">
            <input class="input mono" type="number" id="setDlBlock" data-key="dl_block">
          </div>
        </div>
        <div class="sec-field">
          <div class="lab">检测 check：次数 / 窗口(s) / 封禁(s)</div>
          <div class="sec-limit-row">
            <input class="input mono" type="number" id="setCheckMax" data-key="check_max">
            <input class="input mono" type="number" id="setCheckWindow" data-key="check_window">
            <input class="input mono" type="number" id="setCheckBlock" data-key="check_block">
          </div>
        </div>
        <div class="sec-field">
          <div class="lab">全站 access：次数 / 窗口(s) / 封禁(s)</div>
          <div class="sec-limit-row">
            <input class="input mono" type="number" id="setAccessMax" data-key="access_max">
            <input class="input mono" type="number" id="setAccessWindow" data-key="access_window">
            <input class="input mono" type="number" id="setAccessBlock" data-key="access_block">
          </div>
        </div>
      </div>

      <div class="sec-policy-actions">
        <button class="btn primary" type="button" onclick="secSaveSettings()" id="secSaveBtn">保存策略</button>
        <button class="btn" type="button" onclick="secLoadSettings()">重新载入</button>
        <span class="sec-status" id="secSaveStatus"></span>
      </div>
    </div>
  </div>

  </div><!-- /panel-policy -->

  <!-- 清理弹窗 -->
  <div class="modal-overlay" id="secCleanupModal">
    <div class="modal">
      <h3>清理过期数据</h3>
      <div class="sec-policy-grid" style="grid-template-columns:1fr 1fr">
        <div class="sec-field"><div class="lab">安全事件（天）</div><input class="input mono" type="number" id="clnEventsDays" value="30" min="1" max="3650"></div>
        <div class="sec-field"><div class="lab">限流记录（分钟）</div><input class="input mono" type="number" id="clnRateMinutes" value="60" min="5" max="43200"></div>
        <div class="sec-field"><div class="lab">设备记录（天）</div><input class="input mono" type="number" id="clnDevicesDays" value="90" min="1" max="3650"></div>
        <div class="sec-field"><div class="lab">归属地缓存（天）</div><input class="input mono" type="number" id="clnGeoDays" value="30" min="1" max="3650"></div>
      </div>
      <div class="sec-hint" style="padding:12px 0 0">白名单里过期条目会被一并删除；被白名单覆盖的设备不会被清掉。</div>
      <div class="modal-actions">
        <button class="btn" type="button" onclick="closeModal('secCleanupModal')">取消</button>
        <button class="btn danger" type="button" onclick="secRunCleanup()">开始清理</button>
      </div>
    </div>
  </div>
</div>

<script>
(function () {
  var timer = null, loading = false, paused = false;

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
  function left(sec) {
    sec = Math.max(0, parseInt(sec, 10) || 0);
    if (sec < 60) return sec + ' 秒';
    if (sec < 3600) return Math.ceil(sec / 60) + ' 分钟';
    if (sec < 86400) return Math.ceil(sec / 3600) + ' 小时';
    return Math.ceil(sec / 86400) + ' 天';
  }
  function leftIso(t) {
    if (!t) return '永久';
    var s = Math.floor((new Date(String(t).replace(/-/g, '/')).getTime() - Date.now()) / 1000);
    if (isNaN(s)) return esc(t);
    if (s <= 0) return '已过期';
    return left(s) + '后';
  }
  function $(id) { return document.getElementById(id); }
  function setText(id, v) { var el = $(id); if (el) el.textContent = v; }

  var EVT = {
    rate_block:   ['限流', 'sec-badge-mute'],
    failed_login: ['登录失败', 'sec-bad'],
    tool_ua:      ['工具UA', 'sec-badge-warn'],
    attack_lock:  ['攻击锁', 'sec-badge-info'],
    manual_ban:   ['手动封禁', 'sec-bad'],
    auto_ban:     ['自动封禁', 'sec-bad']
  };

  function renderLock(d) {
    var badge = $('secLockBadge'), txt = $('secLockText'), meta = $('secLockMeta');
    if (!badge) return;
    badge.className = 'sec-lock-badge';
    if (d.guardOff) {
      badge.classList.add('off'); txt.textContent = '管理员已关闭自动上锁';
      meta.textContent = '阈值 ' + (d.attackThreshold || '-') + ' · 近 60s 限流 ' + (d.recentBlocks || 0);
    } else if (d.locked) {
      badge.classList.add('locked'); txt.textContent = '🔒 已锁定';
      meta.textContent = '起始 ' + (d.lockedSince || '-') + ' · 近 60s 限流 ' + (d.recentBlocks || 0);
    } else if (!d.attackGuard) {
      badge.classList.add('off'); txt.textContent = '攻击锁已停用';
      meta.textContent = '设置里 attack_guard = 0';
    } else {
      badge.classList.add('normal'); txt.textContent = '🔓 正常';
      meta.textContent = '阈值 ' + (d.attackThreshold || '-') + ' · 近 60s 限流 ' + (d.recentBlocks || 0);
    }
    var bl = $('secBtnLock'), bu = $('secBtnUnlock');
    if (bl) bl.disabled = d.locked;
    if (bu) bu.disabled = !d.locked && !d.guardOff;
  }

  function renderBanned(d) {
    var list = d.bannedList || [], h = '';
    h += '<table><thead><tr><th>IP / 网段</th><th>类型</th><th>原因</th><th>封禁时间</th><th>到期</th><th>操作</th></tr></thead><tbody>';
    if (!list.length) {
      h += '<tr><td colspan="6" class="sec-empty">暂无被封禁 IP</td></tr>';
    } else {
      list.forEach(function (b) {
        var ipk = esc(b.ip);
        h += '<tr><td class="sec-mono">' + ipk + '</td>'
          + '<td><span class="sec-badge sec-badge-' + (b.kind === '网段' ? 'warn' : 'info') + '">' + esc(b.kind || '-') + '</span></td>'
          + '<td class="text-sm">' + esc(b.reason || '-') + '</td>'
          + '<td class="text-sm text-muted">' + ago(b.banned_at) + '</td>'
          + '<td class="text-sm text-muted">' + leftIso(b.expires_at) + '</td>'
          + '<td><button class="sec-btn-xs danger" data-ip="' + ipk + '" onclick="secUnban(this)">解封</button></td></tr>';
      });
    }
    h += '</tbody></table>';
    $('secBannedList').innerHTML = h;
    setText('secBannedCount', '(' + (d.bannedCount || 0) + ' 个' + (d.expiredBanned ? ' · 已过期 ' + d.expiredBanned : '') + ')');
  }

  function renderRate(d) {
    var list = d.rateBlocked || [], h = '';
    h += '<table><thead><tr><th>IP</th><th>次数</th><th>剩余</th><th>操作</th></tr></thead><tbody>';
    if (!list.length) {
      h += '<tr><td colspan="4" class="sec-empty">暂无限流 IP</td></tr>';
    } else {
      list.forEach(function (r) {
        var ip = esc(r.ip || r.key || '');
        h += '<tr><td class="sec-mono">' + ip + '</td><td>' + (r.attempts || 0) + '</td>'
          + '<td class="text-sm text-muted">' + left(r.left || 0) + '</td>'
          + '<td><button class="sec-btn-xs" data-ip="' + ip + '" onclick="secUnrate(this)">解除</button></td></tr>';
      });
    }
    h += '</tbody></table>';
    $('secRateList').innerHTML = h;
  }

  function renderTop(d) {
    var list = d.topIps || [], h = '';
    h += '<table><thead><tr><th>IP</th><th>事件</th><th>类型</th></tr></thead><tbody>';
    if (!list.length) {
      h += '<tr><td colspan="3" class="sec-empty">近 30 天无安全事件</td></tr>';
    } else {
      list.forEach(function (t) {
        var tags = '';
        if (String(t.has_block) === '1') tags += '<span class="sec-badge sec-bad" style="margin-right:3px">限流</span>';
        if (String(t.has_login) === '1') tags += '<span class="sec-badge sec-bad" style="margin-right:3px">登录</span>';
        if (String(t.has_tool) === '1') tags += '<span class="sec-badge sec-badge-warn">工具UA</span>';
        h += '<tr><td class="sec-mono">' + esc(t.ip) + '</td><td>' + (t.cnt || 0) + '</td><td>' + (tags || '-') + '</td></tr>';
      });
    }
    h += '</tbody></table>';
    $('secTopIps').innerHTML = h;
  }

  function renderEvents(d) {
    var list = d.events || [], h = '';
    h += '<table class="sec-events"><thead><tr><th>时间</th><th>类型</th><th>IP</th><th>详情</th></tr></thead><tbody>';
    if (!list.length) {
      h += '<tr><td colspan="4" class="sec-empty">暂无安全事件</td></tr>';
    } else {
      list.forEach(function (e) {
        var t = EVT[e.event_type] || [e.event_type, 'sec-badge-mute'];
        var det = '';
        try {
          var o = JSON.parse(e.details || '{}');
          det = o.reason || o.ua || o.action || '';
          if (o.ua && o.reason) det = o.reason + ' · ' + o.ua;
        } catch (ex) { det = ''; }
        if (!det) det = String(e.details || '').substring(0, 80);
        h += '<tr><td class="text-sm text-muted sec-mono">' + ago(e.created_at) + '</td>'
          + '<td><span class="sec-badge ' + t[1] + '">' + esc(t[0]) + '</span></td>'
          + '<td class="sec-mono">' + esc(e.ip) + '</td>'
          + '<td class="text-sm text-muted"><span class="sec-trunc" title="' + esc(det) + '">' + esc(det) + '</span></td></tr>';
      });
    }
    h += '</tbody></table>';
    $('secEvents').innerHTML = h;
  }

  function loadStats() {
    if (loading) return;
    loading = true;
    apiGet('/api/security/stats').then(function (d) {
      loading = false;
      if (d && d.error) { setText('secLockText', '加载失败'); return; }
      setText('secDownloads', d.todayDownloads);
      setText('secBlocked', d.todayBlocked);
      setText('secCrawlers', d.todayCrawlers);
      setText('secToolUa', d.toolUaToday);
      setText('secLoginFail', d.todayFailedLogin);
      setText('secBanned', d.bannedCount);
      setText('secWhite', d.whitelistCount);
      var a = $('secAttack');
      a.textContent = d.attackLabel + ' (' + d.attackScore + ')';
      a.style.color = d.attackStatus === 'normal' ? 'var(--ok)'
        : (d.attackStatus === 'defending' ? 'var(--warn)' : 'var(--err)');
      renderLock(d);
      renderBanned(d);
      renderRate(d);
      renderTop(d);
      renderEvents(d);
    }).catch(function () { loading = false; }).then(schedule);
  }

  function schedule() {
    if (timer) clearTimeout(timer);
    // 页面失焦 / 隐藏时不拉数据，回来立刻补一次。
    if (document.hidden || paused) return;
    timer = setTimeout(loadStats, 5000);
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { if (timer) clearTimeout(timer); timer = null; }
    else { schedule(); }
  });

  // ── 封禁 / 解封 ─────────────────────────────────────────────
  window.secDoBan = function (ev) {
    ev.preventDefault();
    var ip = $('secBanIp').value.trim();
    var reason = $('secBanReason').value.trim();
    var hours = parseInt($('secBanHours').value, 10);
    if (!ip) { toast('请填写 IP 或网段', 'error'); return false; }
    if (isNaN(hours) || hours < 0) hours = 0;
    var btn = $('secBanSubmit'); btn.disabled = true; btn.textContent = '提交中…';
    api('/api/security/ban', { method: 'POST', body: { ip: ip, reason: reason, hours: hours } })
      .then(function (r) {
        btn.disabled = false; btn.textContent = '封禁';
        if (!r.ok) { toast(r.error || '封禁失败', 'error'); return; }
        toast('已封禁 ' + r.ip + (r.permanent ? '（永久）' : '（' + hours + ' 小时）'));
        if (r.self_covered) toast('注意：你当前的 IP 也在此范围内', 'error');
        $('secBanIp').value = ''; $('secBanReason').value = '';
        loadStats();
      }).catch(function () { btn.disabled = false; btn.textContent = '封禁'; });
    return false;
  };

  window.secUnban = function (btn) {
    var ip = btn.getAttribute('data-ip');
    btn.disabled = true; btn.textContent = '…';
    api('/api/security/unban', { method: 'POST', body: { ip: ip } }).then(function (r) {
      if (!r.ok) { btn.disabled = false; btn.textContent = '解封'; toast(r.error || '解封失败', 'error'); return; }
      toast('已解封 ' + ip);
      loadStats();
    }).catch(function () { btn.disabled = false; btn.textContent = '解封'; });
  };

  window.secUnrate = function (btn) {
    var ip = btn.getAttribute('data-ip');
    btn.disabled = true; btn.textContent = '…';
    api('/api/security/unrate', { method: 'POST', body: { ip: ip } }).then(function (r) {
      if (!r.ok) { btn.disabled = false; btn.textContent = '解除'; toast(r.error || '操作失败', 'error'); return; }
      toast('已解除 ' + ip + ' 的限流');
      loadStats();
    }).catch(function () { btn.disabled = false; btn.textContent = '解除'; });
  };

  window.secUnbanAll = function () {
    if (!confirm('解封全部 IP？将清空封禁表与限流表，并删除 1 小时前的限流事件（最近 1 小时的事件保留）。')) return;
    paused = true;
    api('/api/security/unban-all', { method: 'POST', body: {} }).then(function (r) {
      paused = false;
      if (!r.ok) { toast(r.error || '操作失败', 'error'); return; }
      toast('已解封 ' + (r.bans || 0) + ' 条封禁、' + (r.rate_rows || 0) + ' 条限流');
      loadStats();
    }).catch(function () { paused = false; });
  };

  // ── 攻击锁 ─────────────────────────────────────────────────
  window.secSetLock = function (locked) {
    var msg = locked
      ? '立即锁定：公网访问将被切到维护页（已登录管理员不受影响）。继续？'
      : '解除锁定并关闭自动上锁（写入 guard_off，之后不再自动锁定）。继续？';
    if (!confirm(msg)) return;
    paused = true;
    api('/api/security/lock', { method: 'POST', body: { locked: !!locked } }).then(function (r) {
      paused = false;
      if (!r.ok) { toast(r.error || '操作失败', 'error'); return; }
      toast(locked ? '已锁定公网访问' : '已解除锁定，自动上锁已关闭');
      loadStats();
    }).catch(function () { paused = false; });
  };

  // ── 清理 ──────────────────────────────────────────────────
  window.secCleanup = function () { openModal('secCleanupModal'); };

  window.secRunCleanup = function () {
    var body = {
      events_days: parseInt($('clnEventsDays').value, 10) || 30,
      rate_minutes: parseInt($('clnRateMinutes').value, 10) || 60,
      devices_days: parseInt($('clnDevicesDays').value, 10) || 90,
      geo_days: parseInt($('clnGeoDays').value, 10) || 30
    };
    paused = true;
    api('/api/security/cleanup', { method: 'POST', body: body }).then(function (r) {
      paused = false;
      if (!r.ok) { toast(r.error || '清理失败', 'error'); return; }
      closeModal('secCleanupModal');
      var m = r.removed || {};
      toast('已清理：事件 ' + (m.events || 0) + ' · 限流 ' + (m.rate_limits || 0)
        + ' · 设备 ' + (m.devices || 0) + ' · 归属地 ' + (m.geo || 0) + ' · 白名单 ' + (m.whitelist || 0));
      loadStats();
    }).catch(function () { paused = false; });
  };

  // ── 策略面板 ───────────────────────────────────────────────
  var BOOL_FIELDS = {
    attack_guard:     ['setAttackGuard', 'setAttackGuardTxt'],
    block_proxy_ua:   ['setBlockProxyUa', 'setBlockProxyUaTxt'],
    csrf_enforce:     ['setCsrfEnforce', 'setCsrfEnforceTxt'],
    honeypot_enabled: ['setHoneypot', 'setHoneypotTxt']
  };
  var INT_FIELDS = ['auto_ban_threshold', 'auto_ban_hours', 'attack_lock_threshold',
    'login_max', 'login_window', 'login_block',
    'dl_max', 'dl_window', 'dl_block',
    'check_max', 'check_window', 'check_block',
    'access_max', 'access_window', 'access_block'];
  var IDMAP = {
    auto_ban_threshold: 'setAutoBanThreshold', auto_ban_hours: 'setAutoBanHours',
    attack_lock_threshold: 'setAttackLockThreshold',
    login_max: 'setLoginMax', login_window: 'setLoginWindow', login_block: 'setLoginBlock',
    dl_max: 'setDlMax', dl_window: 'setDlWindow', dl_block: 'setDlBlock',
    check_max: 'setCheckMax', check_window: 'setCheckWindow', check_block: 'setCheckBlock',
    access_max: 'setAccessMax', access_window: 'setAccessWindow', access_block: 'setAccessBlock'
  };

  function syncBoolTxt(id, txtId) {
    var el = $(id), t = $(txtId);
    if (!el || !t) return;
    t.textContent = el.checked ? '已启用' : '关闭';
    t.style.color = el.checked ? 'var(--ok)' : 'var(--t3)';
  }
  Object.keys(BOOL_FIELDS).forEach(function (k) {
    var el = $(BOOL_FIELDS[k][0]);
    if (el) el.addEventListener('change', function () { syncBoolTxt(BOOL_FIELDS[k][0], BOOL_FIELDS[k][1]); });
  });

  window.secLoadSettings = function () {
    var st = $('secSaveStatus');
    if (st) { st.className = 'sec-status'; st.textContent = '载入中…'; }
    apiGet('/api/security/settings').then(function (d) {
      if (!d || d.error) { if (st) { st.className = 'sec-status err'; st.textContent = d && d.error || '载入失败'; } return; }
      var v = d.values || {};
      Object.keys(BOOL_FIELDS).forEach(function (k) {
        var el = $(BOOL_FIELDS[k][0]);
        if (!el) return;
        el.checked = String(v[k] || '0') === '1' || v[k] === true || v[k] === '1';
        syncBoolTxt(BOOL_FIELDS[k][0], BOOL_FIELDS[k][1]);
      });
      INT_FIELDS.forEach(function (k) {
        var el = $(IDMAP[k]);
        if (el) el.value = v[k] === undefined ? '' : v[k];
      });
      var tp = $('setTrustedProxies');
      if (tp) tp.value = v.trusted_proxies || '';
      if (st) { st.className = 'sec-status ok'; st.textContent = '已载入'; }
    }).catch(function () { if (st) { st.className = 'sec-status err'; st.textContent = '载入失败'; } });
  };

  window.secSaveSettings = function () {
    var values = {}, bad = null;
    Object.keys(BOOL_FIELDS).forEach(function (k) {
      var el = $(BOOL_FIELDS[k][0]);
      values[k] = el && el.checked ? '1' : '0';
    });
    INT_FIELDS.forEach(function (k) {
      var el = $(IDMAP[k]);
      if (!el) return;
      var raw = String(el.value).trim();
      if (raw === '' || isNaN(parseInt(raw, 10))) { bad = k; return; }
      values[k] = String(parseInt(raw, 10));
    });
    var tp = $('setTrustedProxies');
    if (tp) values.trusted_proxies = tp.value.trim();
    if (bad) { toast('“' + bad + '”必须是数字', 'error'); return; }

    var btn = $('secSaveBtn'), st = $('secSaveStatus');
    btn.disabled = true; btn.textContent = '保存中…';
    if (st) { st.className = 'sec-status'; st.textContent = '保存中…'; }
    api('/api/security/settings', { method: 'POST', body: { values: values } }).then(function (r) {
      btn.disabled = false; btn.textContent = '保存策略';
      if (!r.ok) {
        if (st) { st.className = 'sec-status err'; st.textContent = r.error || '保存失败'; }
        toast(r.error || '保存失败', 'error');
        return;
      }
      if (st) { st.className = 'sec-status ok'; st.textContent = '已保存 · ' + new Date().toLocaleTimeString(); }
      toast('安全策略已保存');
      loadStats();
    }).catch(function () {
      btn.disabled = false; btn.textContent = '保存策略';
      if (st) { st.className = 'sec-status err'; st.textContent = '保存失败'; }
    });
  };

  // ── 标签切换 ──────────────────────────────────────────────
  var SEC_TAB_KEY = 'uh_security_tab';

  function secSwitchTab(name) {
    var tabs = document.querySelectorAll('#secTabs .tab');
    var panels = document.querySelectorAll('.tab-panel');
    for (var i = 0; i < tabs.length; i++) {
      tabs[i].classList.toggle('active', tabs[i].getAttribute('data-tab') === name);
    }
    for (var j = 0; j < panels.length; j++) {
      panels[j].classList.toggle('active', panels[j].id === 'panel-' + name);
    }
    try { localStorage.setItem(SEC_TAB_KEY, name); } catch (e) {}
    // 策略表单只在第一次进入该页时载入，避免首屏多一次请求
    if (name === 'policy' && !window.__secPolicyLoaded) {
      window.__secPolicyLoaded = true;
      secLoadSettings();
    }
  }

  window.secSwitchTab = secSwitchTab;

  var secTabsEl = document.getElementById('secTabs');
  if (secTabsEl) {
    secTabsEl.addEventListener('click', function (e) {
      var btn = e.target.closest('.tab');
      if (btn) secSwitchTab(btn.getAttribute('data-tab'));
    });
  }

  // ── 启动 ──────────────────────────────────────────────────
  var wantTab = (location.hash || '').replace('#', '');
  if (!wantTab) { try { wantTab = localStorage.getItem(SEC_TAB_KEY) || 'dash'; } catch (e) { wantTab = 'dash'; } }
  if (!document.getElementById('panel-' + wantTab)) wantTab = 'dash';
  secSwitchTab(wantTab);
  loadStats();
  // 若恢复到的就是策略页，立刻载入表单
  if (wantTab === 'policy') { window.__secPolicyLoaded = true; secLoadSettings(); }
})();
</script>
