<?php
/**
 * API 控制台视图。
 *
 * @var array  $scopes    ApiKey::SCOPES
 * @var array  $keys      ApiKey::all()
 * @var array  $logs      ApiKey::recentLogs(60)
 * @var bool   $apiEnabled
 */
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

$scopesJson    = json_encode($scopes, $jsonFlags);
$keysJson      = json_encode($keys, $jsonFlags);
$logsJson      = json_encode($logs, $jsonFlags);
$apiEnabledJs  = $apiEnabled ? 'true' : 'false';
?>
<style>
/* ─── 容器 ─────────────────────────────────────────────── */
.api-wrap{display:flex;flex-direction:column;gap:16px;min-height:0}
/* 与 .tabs 同样的坑：overflow-x:auto 会隐式把 overflow-y 也设为 auto，
   导致 flex 容器被压缩、标签被裁成一条线。这里锁死纵向并给定高度。 */
.api-tabs{display:flex;align-items:stretch;gap:4px;border-bottom:1px solid var(--bd);
  padding-bottom:0;flex-shrink:0;overflow-x:auto;overflow-y:visible;min-height:38px}
.api-tab{padding:0 16px;border:none;background:none;cursor:pointer;font-size:13px;font-weight:500;
  color:var(--t2);border-bottom:2px solid transparent;transition:.15s;white-space:nowrap;
  font-family:var(--font);display:inline-flex;align-items:center;height:38px;box-sizing:border-box;flex:0 0 auto}
.api-tab:hover{color:var(--t1)}
.api-tab.active{color:var(--ac);border-bottom-color:var(--ac)}
.api-pane{display:none}
.api-pane.active{display:block}

/* ─── 卡片 / 指标 ──────────────────────────────────────── */
.api-card{background:var(--s1);border:1px solid var(--bd);border-radius:var(--rl);padding:20px;margin-bottom:16px}
.api-card-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.api-card-head h3{font-size:14px;font-weight:600;margin:0}
.api-metrics{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:16px}
.api-metric{background:var(--s1);border:1px solid var(--bd);border-radius:var(--r);padding:14px 16px}
.api-metric-label{font-size:11px;color:var(--t3);text-transform:uppercase;letter-spacing:.5px}
.api-metric-num{font-size:22px;font-weight:700;font-family:var(--mono);margin-top:4px;line-height:1.2}
.api-metric-num.ok{color:var(--ok)}
.api-metric-num.warn{color:var(--warn)}
.api-metric-num.err{color:var(--err)}
.api-metric-num.ac{color:var(--ac)}

/* ─── 徽章 ─────────────────────────────────────────────── */
.api-badge{display:inline-block;padding:2px 8px;border-radius:4px;font-size:10.5px;font-weight:600;font-family:var(--mono);letter-spacing:.3px}
.api-badge.get{background:var(--ok-bg);color:var(--ok)}
.api-badge.post{background:var(--ac-bg2);color:var(--ac)}
.api-badge.scope{background:var(--s3);color:var(--t2);font-weight:500}
.api-badge.scope.read{background:rgba(59,109,255,.09);color:#3b6dff}
.api-badge.scope.write{background:rgba(139,92,246,.1);color:#8b5cf6}
.api-badge.scope.upload{background:rgba(16,185,129,.1);color:#10b981}
.api-badge.scope.delete{background:rgba(239,68,68,.1);color:#ef4444}
.api-badge.scope.manage{background:rgba(245,158,11,.12);color:#d97706}
.api-st{display:inline-flex;align-items:center;gap:5px;font-size:11.5px;font-weight:500}
.api-st::before{content:'';width:6px;height:6px;border-radius:50%;background:currentColor;flex-shrink:0}
.api-st.active{color:var(--ok)}
.api-st.revoked{color:var(--err)}
.api-st.expired{color:var(--warn)}
.api-chip{display:inline-block;padding:1px 7px;border-radius:4px;font-size:10.5px;background:var(--s3);color:var(--t3);font-family:var(--mono)}
.api-stcode{display:inline-block;padding:1px 8px;border-radius:4px;font-size:11px;font-weight:600;font-family:var(--mono)}
.api-stcode.s2{background:var(--ok-bg);color:var(--ok)}
.api-stcode.s4{background:var(--warn-bg);color:var(--warn)}
.api-stcode.s5{background:var(--err-bg);color:var(--err)}
.api-stcode.s0{background:var(--s3);color:var(--t3)}

/* ─── 表格 ─────────────────────────────────────────────── */
.api-tbl{width:100%;border-collapse:collapse;font-size:12.5px}
.api-tbl th{text-align:left;padding:9px 12px;background:var(--s3);font-size:11px;color:var(--t3);font-weight:500;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid var(--bd);white-space:nowrap}
.api-tbl td{padding:10px 12px;border-bottom:1px solid var(--bd);vertical-align:middle}
.api-tbl tr:last-child td{border-bottom:none}
.api-tbl tbody tr:hover{background:var(--ac-bg)}
.api-tbl .mono{font-family:var(--mono);font-size:11.5px}
.api-scroll{overflow-x:auto;border:1px solid var(--bd);border-radius:var(--r);background:var(--s1)}
.api-empty{padding:36px;text-align:center;color:var(--t3);font-size:13px}

/* ─── 代码块 ───────────────────────────────────────────── */
.api-code{background:#151823;color:#c8d0e0;border-radius:8px;padding:14px 16px;font-family:var(--mono);font-size:11.5px;line-height:1.65;overflow-x:auto;white-space:pre;margin:0;border:1px solid #232838;tab-size:2}
.api-code .c-key{color:#7dd3fc}
.api-codewrap{position:relative}
.api-copy{position:absolute;top:8px;right:8px;padding:4px 10px;font-size:10.5px;border-radius:5px;border:1px solid #2f3648;background:#1e2331;color:#9aa4bb;cursor:pointer;font-family:var(--font);transition:.15s;z-index:2}
.api-copy:hover{background:#2a3144;color:#fff}

/* ─── 密钥列表 ─────────────────────────────────────────── */
.api-keyhint{font-family:var(--mono);font-size:11.5px;background:var(--s3);padding:2px 7px;border-radius:4px;color:var(--t2)}
.api-actions{display:flex;gap:5px;flex-wrap:nowrap}
.api-actions .btn{padding:4px 9px;font-size:11px;border-radius:5px}

/* ─── 文档 ─────────────────────────────────────────────── */
.api-docs{display:flex;gap:16px;align-items:flex-start;min-height:0}
.api-doc-nav{width:230px;flex-shrink:0;background:var(--s1);border:1px solid var(--bd);border-radius:var(--rl);overflow:hidden;position:sticky;top:0}
.api-doc-nav-head{padding:10px 14px;font-size:11px;color:var(--t3);text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid var(--bd);background:var(--s3)}
.api-doc-item{display:flex;align-items:center;gap:8px;padding:9px 14px;cursor:pointer;border-left:2px solid transparent;transition:.12s;font-size:12px}
.api-doc-item:hover{background:var(--ac-bg)}
.api-doc-item.active{background:var(--ac-bg2);border-left-color:var(--ac)}
.api-doc-item .p{font-family:var(--mono);font-size:11.5px;color:var(--t1);overflow:hidden;text-overflow:ellipsis}
.api-doc-body{flex:1;min-width:0}
.api-base-bar{display:flex;align-items:center;gap:10px;background:var(--s1);border:1px solid var(--bd);border-radius:var(--rl);padding:14px 18px;margin-bottom:16px;flex-wrap:wrap}
.api-base-bar .lbl{font-size:11px;color:var(--t3);text-transform:uppercase;letter-spacing:.5px;white-space:nowrap}
.api-base-bar code{font-family:var(--mono);font-size:12.5px;color:var(--ac);user-select:all;word-break:break-all;flex:1;min-width:180px}
.api-doc-title{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px}
.api-doc-title .path{font-family:var(--mono);font-size:15px;font-weight:600}
.api-doc-desc{color:var(--t2);font-size:12.5px;line-height:1.7;margin:10px 0 16px}
.api-sub{font-size:11px;color:var(--t3);text-transform:uppercase;letter-spacing:.6px;margin:20px 0 8px;font-weight:600}
.api-auth-list{display:flex;flex-direction:column;gap:6px}
.api-auth-list code{font-family:var(--mono);font-size:11.5px;background:var(--s3);padding:7px 10px;border-radius:6px;color:var(--t1);word-break:break-all}

/* ─── 弹窗内 ───────────────────────────────────────────── */
.api-scope-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px}
/* label.api-scope-opt 而不是 .api-scope-opt：
   style.css 里 .form-group label{display:block} 的优先级更高，
   会把这个 label 覆盖成 block，勾选框就跑到文字上方去了。 */
label.api-scope-opt{display:flex;align-items:center;gap:10px;padding:10px 12px;margin:0;
  border:1px solid var(--bd);border-radius:8px;cursor:pointer;transition:.12s;font-weight:400}
label.api-scope-opt:hover{border-color:var(--ac);background:var(--ac-bg)}
label.api-scope-opt input{margin:0;flex:0 0 auto;width:15px;height:15px;cursor:pointer;accent-color:var(--ac)}
/* 勾选框与两行文字顶部对齐；n/d 各自成行，不能挤在一行 */
.api-scope-opt .txt{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}
.api-scope-opt .n{display:block;font-family:var(--mono);font-size:11.5px;font-weight:600;line-height:1.3}
.api-scope-opt .d{display:block;font-size:10.5px;color:var(--t3);line-height:1.45}
.api-reveal-warn{background:var(--warn-bg);color:#b45309;border:1px solid rgba(245,158,11,.25);border-radius:8px;padding:11px 14px;font-size:12px;line-height:1.6;margin-bottom:14px}
.api-reveal-key{position:relative;margin-bottom:6px}
.api-reveal-key .api-code{font-size:13px;letter-spacing:.3px;padding:16px;color:#7dd3fc;word-break:break-all}
.api-inline{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.api-toggle-row{display:flex;justify-content:space-between;align-items:center;padding:10px 12px;border:1px solid var(--bd);border-radius:8px}
.api-toggle-row .t{font-size:12.5px;font-weight:500}
.api-toggle-row .s{font-size:10.5px;color:var(--t3);margin-top:1px}

/* ─── 日志工具条 ───────────────────────────────────────── */
.api-logbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.api-logbar select{padding:6px 10px;border-radius:7px;border:1px solid var(--bd);background:var(--s1);font-size:12px;color:var(--t1);outline:none;font-family:var(--font)}
.api-logbar select:focus{border-color:var(--ac)}
.api-ua{max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:11px;color:var(--t3);display:block}

@media(max-width:900px){
  .api-docs{flex-direction:column}
  .api-doc-nav{width:100%;position:static;max-height:220px;overflow-y:auto}
  .api-scope-grid{grid-template-columns:1fr}
  .api-tbl th,.api-tbl td{padding:8px 10px}
}
</style>

<div class="api-wrap" id="apiApp">

  <!-- ══════════ TAB 头 ══════════ -->
  <div class="api-tabs">
    <button class="api-tab active" data-tab="keys"   onclick="apiTab('keys')">密钥管理</button>
    <button class="api-tab"        data-tab="docs"   onclick="apiTab('docs')">接口文档</button>
    <button class="api-tab"        data-tab="errors" onclick="apiTab('errors')">错误码</button>
    <button class="api-tab"        data-tab="logs"   onclick="apiTab('logs')">调用日志</button>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       TAB 1 · 密钥管理
       ══════════════════════════════════════════════════════════ -->
  <div class="api-pane active" id="pane-keys">

    <!-- 总开关状态 -->
    <div class="api-card">
      <div class="api-card-head">
        <div>
          <h3>外部 API 总开关</h3>
          <p class="text-muted text-sm" style="margin:4px 0 0">关闭后所有 /api/v1 请求统一返回 503，密钥仍保留</p>
        </div>
        <div class="api-inline">
          <span id="apiSwitchBadge"></span>
          <a class="btn sm" href="/settings">前往系统设置</a>
        </div>
      </div>
    </div>

    <!-- 指标 -->
    <div class="api-metrics">
      <div class="api-metric"><div class="api-metric-label">密钥总数</div><div class="api-metric-num ac" id="mTotal">—</div></div>
      <div class="api-metric"><div class="api-metric-label">启用中</div><div class="api-metric-num ok" id="mActive">—</div></div>
      <div class="api-metric"><div class="api-metric-label">已撤销</div><div class="api-metric-num err" id="mRevoked">—</div></div>
      <div class="api-metric"><div class="api-metric-label">已过期</div><div class="api-metric-num warn" id="mExpired">—</div></div>
    </div>

    <!-- 密钥表 -->
    <div class="api-card">
      <div class="api-card-head" style="margin-bottom:14px">
        <div>
          <h3>API 密钥</h3>
          <p class="text-muted text-sm" style="margin:4px 0 0">明文只在创建时显示一次，服务端仅保存 SHA-256</p>
        </div>
        <button class="btn primary" onclick="openCreateKey()">+ 新建密钥</button>
      </div>
      <div class="api-scroll">
        <table class="api-tbl">
          <thead>
            <tr>
              <th>名称</th><th>Key</th><th>权限范围</th><th>状态</th>
              <th>过期时间</th><th>最后使用</th><th>调用</th><th style="text-align:right">操作</th>
            </tr>
          </thead>
          <tbody id="keyRows">
            <tr><td colspan="8"><div class="api-empty">加载中…</div></td></tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- 快速开始 -->
    <div class="api-card">
      <div class="api-card-head" style="margin-bottom:12px">
        <h3>快速开始</h3>
        <button class="btn sm" onclick="copyVal(document.getElementById('quickCurl').innerText)">复制</button>
      </div>
      <pre class="api-code" id="quickCurl"></pre>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       TAB 2 · 接口文档
       ══════════════════════════════════════════════════════════ -->
  <div class="api-pane" id="pane-docs">
    <div class="api-base-bar">
      <span class="lbl">Base URL</span>
      <code id="baseUrl">—</code>
      <button class="btn sm" onclick="copyVal(document.getElementById('baseUrl').innerText)">复制</button>
      <span style="flex:1"></span>
      <button class="btn sm" onclick="downloadDoc('md')" title="Markdown，可直接放进仓库 README">下载 .md</button>
      <button class="btn sm" onclick="downloadDoc('json')" title="机器可读的接口清单">下载 .json</button>
      <button class="btn sm primary" onclick="downloadDoc('postman')" title="Postman Collection v2.1，导入即用">下载 Postman</button>
      <button class="btn sm" onclick="downloadDoc('all')" title="打包 md + json + Postman + curl 脚本">下载全部 .zip</button>
    </div>

    <!-- 下载说明 -->
    <div class="api-card" style="padding:14px 16px;display:flex;gap:14px;align-items:flex-start;flex-wrap:wrap">
      <div style="flex:1;min-width:260px">
        <div style="font-size:12.5px;font-weight:600;margin-bottom:4px">一键带走整份文档</div>
        <p class="text-muted text-sm" style="margin:0;line-height:1.6">
          <b>Postman</b> 导入后即可发请求，环境变量 <code class="mono">{{baseUrl}}</code> 与 <code class="mono">{{apiKey}}</code> 已备好；
          <b>.md</b> 可直接放进项目 README；<b>.json</b> 适合生成 SDK 或做 CI 校验。
          下载的文档里密钥位置一律是占位符，不会包含任何真实 Token。
        </p>
      </div>
    </div>

    <div class="api-docs">
      <aside class="api-doc-nav">
        <div class="api-doc-nav-head">接口列表</div>
        <div id="docNav"><div class="api-empty" style="padding:20px;font-size:12px">加载中…</div></div>
      </aside>
      <div class="api-doc-body" id="docDetail">
        <div class="api-card"><div class="api-empty">加载中…</div></div>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       TAB 3 · 错误码
       ══════════════════════════════════════════════════════════ -->
  <div class="api-pane" id="pane-errors">
    <div class="api-card">
      <h3 style="margin-bottom:4px">统一错误结构</h3>
      <p class="text-muted text-sm" style="margin-bottom:12px">所有失败响应都是 <code class="mono">{ok:false, error:{code, message, hint}}</code>，hint 给出可执行的修复方向</p>
      <div class="api-scroll">
        <table class="api-tbl">
          <thead><tr><th style="width:80px">状态码</th><th style="width:180px">含义</th><th>典型场景</th></tr></thead>
          <tbody id="errorRows">
            <tr><td colspan="3"><div class="api-empty">加载中…</div></td></tr>
          </tbody>
        </table>
      </div>
    </div>
    <div class="api-card">
      <h3 style="margin-bottom:12px">响应示例</h3>
      <div class="api-codewrap">
        <button class="api-copy" onclick="copyVal(document.getElementById('errSample').innerText)">复制</button>
        <pre class="api-code" id="errSample">{
  "ok": false,
  "error": {
    "code": 403,
    "message": "权限不足",
    "hint": "该接口需要 write 权限，当前 key 只拥有: read"
  }
}</pre>
      </div>
    </div>
  </div>

  <!-- ══════════════════════════════════════════════════════════
       TAB 4 · 调用日志
       ══════════════════════════════════════════════════════════ -->
  <div class="api-pane" id="pane-logs">
    <div class="api-card">
      <div class="api-card-head" style="margin-bottom:14px">
        <div>
          <h3>调用日志</h3>
          <p class="text-muted text-sm" style="margin:4px 0 0">Router 自动记录每次 /api/v1 调用，最多回看 500 条</p>
        </div>
        <div class="api-logbar">
          <select id="logStatus" onchange="loadLogs()">
            <option value="">全部状态</option>
            <option value="2xx">2xx 成功</option>
            <option value="4xx">4xx 客户端错误</option>
            <option value="5xx">5xx 服务端错误</option>
          </select>
          <button class="btn sm" onclick="loadLogs()">刷新</button>
          <button class="btn sm danger" onclick="clearLogs()">清空日志</button>
        </div>
      </div>
      <div class="api-scroll">
        <table class="api-tbl">
          <thead>
            <tr><th style="width:150px">时间</th><th style="width:70px">方法</th><th>路径</th><th style="width:80px">状态</th><th style="width:80px">耗时</th><th style="width:130px">IP</th><th>UA</th></tr>
          </thead>
          <tbody id="logRows">
            <tr><td colspan="7"><div class="api-empty">加载中…</div></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- ══════════════ 新建密钥弹窗 ══════════════ -->
<div class="modal-overlay" id="keyCreateModal">
  <div class="modal">
    <h3>新建 API 密钥</h3>
    <form id="keyForm" onsubmit="return submitCreateKey(event)">
      <div class="form-group">
        <label>名称</label>
        <input class="input" name="name" id="kName" placeholder="例如 ci-release-bot" maxlength="64" required>
        <p class="text-muted text-sm" style="margin-top:5px">用来区分调用方，最长 64 字符</p>
      </div>

      <div class="form-group">
        <label>权限范围</label>
        <div class="api-scope-grid" id="scopeGrid"></div>
        <p class="text-muted text-sm" style="margin-top:6px">按最小权限原则勾选，只勾调用方真正需要的能力</p>
      </div>

      <div class="form-group">
        <label>有效期（天）</label>
        <input class="input mono" name="expires_days" id="kDays" type="number" min="0" max="3650" value="90">
        <p class="text-muted text-sm" style="margin-top:5px">0 = 永久有效，建议给 CI 用 90 天并定期轮换</p>
      </div>

      <div class="form-group">
        <label>备注</label>
        <input class="input" name="note" id="kNote" placeholder="可选，例如「GitHub Actions 发布流水线」" maxlength="255">
      </div>

      <div class="form-group">
        <label>限制来源 IP <span class="text-muted text-sm">（可选，留空则不限制）</span></label>
        <input class="input mono" name="allowed_ips" id="kAllowedIps" placeholder="例如 10.0.0.0/8, 1.2.3.4" maxlength="255">
        <p class="text-muted text-sm" style="margin-top:5px">
          支持单 IP 与 CIDR，逗号分隔。填了之后只有这些地址能用这把 key 调用，
          能显著降低 key 泄漏后的影响面。
        </p>
      </div>

      <div class="api-toggle-row">
        <div>
          <div class="t">测试模式</div>
          <div class="s">生成 uh_test_ 前缀的密钥，用于灰度验证</div>
        </div>
        <label class="toggle">
          <input type="checkbox" id="kTest">
          <span class="slider"></span>
        </label>
      </div>

      <div class="modal-actions">
        <button type="button" class="btn" onclick="closeModal('keyCreateModal')">取消</button>
        <button type="submit" class="btn primary" id="kSubmit">创建密钥</button>
      </div>
    </form>
  </div>
</div>

<!-- ══════════════ 一次性密钥展示弹窗 ══════════════ -->
<div class="modal-overlay" id="keyRevealModal">
  <div class="modal" style="width:600px">
    <h3>密钥已创建 · 仅显示这一次</h3>
    <div class="api-reveal-warn">
      关闭此窗口后将 <strong>无法再次查看</strong> 完整密钥。服务端只保存哈希，丢失只能撤销重建。
      请立即复制并写入你的密钥管理工具。
    </div>

    <div class="api-reveal-key">
      <div class="api-codewrap">
        <button class="api-copy" onclick="copyVal(document.getElementById('revealKeyText').innerText)">复制</button>
        <pre class="api-code" id="revealKeyText"></pre>
      </div>
    </div>
    <p class="text-muted text-sm" style="margin:0 0 6px">名称 <strong id="revealName">—</strong> · 权限 <span id="revealScopes">—</span> · 过期 <span id="revealExp">—</span></p>

    <div class="api-sub">命令行验证</div>
    <div class="api-codewrap">
      <button class="api-copy" onclick="copyVal(document.getElementById('revealCurl').innerText)">复制</button>
      <pre class="api-code" id="revealCurl"></pre>
    </div>

    <div class="modal-actions">
      <button type="button" class="btn" onclick="copyVal(document.getElementById('revealKeyText').innerText)">复制密钥</button>
      <button type="button" class="btn primary" onclick="dismissReveal()">我已保存，关闭</button>
    </div>
  </div>
</div>

<script>
/* ═══════════════════════════════════════════════════════════
   初始化数据（服务端注入，避免首屏空白）
   ═══════════════════════════════════════════════════════════ */
var API_SCOPES   = <?= $scopesJson ?>;
var API_KEYS     = <?= $keysJson ?>;
var API_LOGS     = <?= $logsJson ?>;
var API_ENABLED  = <?= $apiEnabledJs ?>;
var API_DOCS     = null;
var API_DOC_SEL  = 0;

/* ─── 工具函数 ─────────────────────────────────────────── */
function esc(s){
  var d = document.createElement('div');
  d.appendChild(document.createTextNode(s === null || s === undefined ? '' : String(s)));
  return d.innerHTML;
}
function errMsg(d){
  if (!d) return '请求失败';
  if (d.error && typeof d.error === 'object') return d.error.message || ('HTTP ' + (d.error.code || '?'));
  if (d.error) return String(d.error);
  return '请求失败';
}
function copyVal(text){
  text = String(text || '');
  if (!text) return;
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(text).then(function(){ toast('已复制到剪贴板'); },
      function(){ fallbackCopy(text); });
  } else {
    fallbackCopy(text);
  }
}
function fallbackCopy(text){
  var ta = document.createElement('textarea');
  ta.value = text;
  ta.style.position = 'fixed';
  ta.style.opacity = '0';
  document.body.appendChild(ta);
  ta.select();
  try { document.execCommand('copy'); toast('已复制到剪贴板'); }
  catch (e) { toast('复制失败，请手动选择', 'error'); }
  document.body.removeChild(ta);
}
function fmtTime(s){
  if (!s) return '—';
  return String(s).replace('T', ' ').substring(0, 19);
}
function scopeBadges(list){
  if (!list || !list.length) return '<span class="text-muted text-sm">无</span>';
  return list.map(function(s){
    return '<span class="api-badge scope ' + esc(s) + '">' + esc(s) + '</span>';
  }).join(' ');
}
function statusBadge(st){
  if (st === 'active')  return '<span class="api-st active">启用</span>';
  if (st === 'revoked') return '<span class="api-st revoked">已撤销</span>';
  return '<span class="api-st expired">已过期</span>';
}

/* ══════════════ 文档下载 ══════════════
 * 服务端生成文件，走 fetch + blob，避免 token 出现在 URL 里。
 * 文档内容里的密钥位置永远是占位符，不含真实 key。            */
async function downloadDoc(kind){
  var labels = { md:'Markdown', json:'JSON', postman:'Postman Collection', all:'压缩包' };
  toast('正在生成 ' + (labels[kind] || kind) + '…');
  try {
    var tok = csrfToken();
    var res = await fetch('/api/docs/export?format=' + encodeURIComponent(kind), {
      credentials: 'same-origin',
      headers: tok ? { 'X-CSRF-Token': tok } : {}
    });
    if (!res.ok) {
      var msg = '生成失败 (HTTP ' + res.status + ')';
      try { var j = await res.json(); if (j && j.error) msg = j.error; } catch (e) {}
      toast(msg, 'error');
      return;
    }
    // 文件名优先取服务端 Content-Disposition
    var name = 'updatehub-api-docs.' + (kind === 'all' ? 'zip' : (kind === 'postman' ? 'postman_collection.json' : kind));
    var cd = res.headers.get('Content-Disposition') || '';
    var m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd);
    if (m && m[1]) { try { name = decodeURIComponent(m[1]); } catch (e) { name = m[1]; } }

    var blob = await res.blob();
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url; a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(function(){ URL.revokeObjectURL(url); }, 4000);
    toast('已开始下载：' + name);
  } catch (e) {
    toast('下载失败：' + (e && e.message ? e.message : e), 'error');
  }
}
function statusClass(code){
  code = parseInt(code, 10) || 0;
  if (code >= 200 && code < 300) return 's2';
  if (code >= 400 && code < 500) return 's4';
  if (code >= 500) return 's5';
  return 's0';
}

/* ─── Tab 切换 ─────────────────────────────────────────── */
function apiTab(name){
  var tabs = document.querySelectorAll('.api-tab');
  for (var i = 0; i < tabs.length; i++) {
    tabs[i].classList.toggle('active', tabs[i].getAttribute('data-tab') === name);
  }
  ['keys', 'docs', 'errors', 'logs'].forEach(function(t){
    var p = document.getElementById('pane-' + t);
    if (p) p.classList.toggle('active', t === name);
  });
  if (name === 'docs' && !API_DOCS) loadDocs();
  if (name === 'logs') loadLogs();
}

/* ═══════════════════════════════════════════════════════════
   TAB 1 · 密钥
   ═══════════════════════════════════════════════════════════ */
function renderSwitchBadge(){
  var el = document.getElementById('apiSwitchBadge');
  if (!el) return;
  el.innerHTML = API_ENABLED
    ? '<span class="api-st active">已启用</span>'
    : '<span class="api-st revoked">已停用</span>';
}

function renderKeys(data){
  var keys = (data && data.keys) ? data.keys : [];
  var stats = (data && data.stats) ? data.stats : {total: keys.length, active: 0, revoked: 0, expired: 0};

  document.getElementById('mTotal').textContent   = stats.total;
  document.getElementById('mActive').textContent  = stats.active;
  document.getElementById('mRevoked').textContent = stats.revoked;
  document.getElementById('mExpired').textContent = stats.expired;

  var tb = document.getElementById('keyRows');
  if (!keys.length) {
    tb.innerHTML = '<tr><td colspan="8"><div class="api-empty">还没有密钥。点右上角「+ 新建密钥」生成第一把。</div></td></tr>';
    return;
  }

  var html = '';
  keys.forEach(function(k){
    var st = k.status || (k.is_revoked ? 'revoked' : (k.expired ? 'expired' : 'active'));
    var testBadge = k.is_test ? ' <span class="api-chip">TEST</span>' : '';
    var exp = k.expires_at ? fmtTime(k.expires_at) : '永久';
    var lastUsed = k.last_used_at
      ? fmtTime(k.last_used_at) + '<br><span class="text-muted text-sm mono">' + esc(k.last_used_ip || '') + '</span>'
      : '<span class="text-muted text-sm">从未调用</span>';

    var acts = '';
    if (st === 'revoked') {
      acts += '<button class="btn sm ok" onclick="doRestore(' + k.id + ')">恢复</button>';
    } else {
      acts += '<button class="btn sm" onclick="doRevoke(' + k.id + ')">撤销</button>';
    }
    acts += '<button class="btn sm danger" onclick="doDelete(' + k.id + ', \'' + esc(k.name).replace(/'/g, "\\'") + '\')">删除</button>';

    html += '<tr>'
      + '<td><strong>' + esc(k.name) + '</strong>' + testBadge
      + (k.note ? '<br><span class="text-muted text-sm">' + esc(k.note) + '</span>' : '') + '</td>'
      + '<td><span class="api-keyhint">' + esc(k.key_hint || '—') + '</span></td>'
      + '<td>' + scopeBadges(k.scope_list) + '</td>'
      + '<td>' + statusBadge(st) + '</td>'
      + '<td class="text-sm mono">' + esc(exp) + '</td>'
      + '<td class="text-sm">' + lastUsed + '</td>'
      + '<td class="mono">' + (parseInt(k.use_count, 10) || 0) + '</td>'
      + '<td style="text-align:right"><div class="api-actions" style="justify-content:flex-end">' + acts + '</div></td>'
      + '</tr>';
  });
  tb.innerHTML = html;
}

function loadKeys(){
  apiGet('/api/keys').then(function(d){
    if (d && d.ok) {
      API_ENABLED = !!d.data.api_enabled;
      renderSwitchBadge();
      renderKeys(d.data);
    } else {
      document.getElementById('keyRows').innerHTML =
        '<tr><td colspan="8"><div class="api-empty">' + esc(errMsg(d)) + '</div></td></tr>';
    }
  });
}

function openCreateKey(){
  var grid = document.getElementById('scopeGrid');
  if (!grid.dataset.built) {
    var h = '';
    Object.keys(API_SCOPES).forEach(function(s){
      h += '<label class="api-scope-opt">'
        +   '<input type="checkbox" name="scopes" value="' + esc(s) + '">'
        +   '<span class="txt"><span class="n">' + esc(s) + '</span><span class="d">' + esc(API_SCOPES[s]) + '</span></span>'
        + '</label>';
    });
    grid.innerHTML = h;
    grid.dataset.built = '1';
    // 默认勾上 read，减少误配
    var first = grid.querySelector('input[value="read"]');
    if (first) first.checked = true;
  }
  document.getElementById('keyForm').reset();
  var read = grid.querySelector('input[value="read"]');
  if (read) read.checked = true;
  document.getElementById('keyCreateModal').querySelectorAll('input[name="scopes"]').forEach(function(cb){
    if (cb.value !== 'read') cb.checked = false;
  });
  document.getElementById('kDays').value = 90;
  openModal('keyCreateModal');
}

function submitCreateKey(e){
  e.preventDefault();
  var scopes = [];
  document.querySelectorAll('#scopeGrid input[name="scopes"]:checked').forEach(function(cb){
    scopes.push(cb.value);
  });
  if (!scopes.length) { toast('至少选择一个权限范围', 'error'); return false; }

  var name = document.getElementById('kName').value.trim();
  if (!name) { toast('名称必填', 'error'); return false; }

  var btn = document.getElementById('kSubmit');
  btn.disabled = true;
  btn.textContent = '创建中…';

  api('/api/keys/create', {body: {
    name: name,
    scopes: scopes,
    expires_days: parseInt(document.getElementById('kDays').value, 10) || 0,
    note: document.getElementById('kNote').value.trim(),
    allowed_ips: document.getElementById('kAllowedIps').value.trim(),
    test_mode: document.getElementById('kTest').checked
  }}).then(function(d){
    btn.disabled = false;
    btn.textContent = '创建密钥';
    if (!d || !d.ok) { toast(errMsg(d), 'error'); return; }
    closeModal('keyCreateModal');
    revealKey(d.data);
    loadKeys();
  });
}

function revealKey(k){
  document.getElementById('revealKeyText').textContent = k.key || '';
  document.getElementById('revealName').textContent = k.name || '';
  document.getElementById('revealScopes').innerHTML =
    (k.scopes || []).map(function(s){ return '<span class="api-badge scope ' + esc(s) + '">' + esc(s) + '</span>'; }).join(' ');
  document.getElementById('revealExp').textContent = k.expires_at ? fmtTime(k.expires_at) : '永久';
  document.getElementById('revealCurl').textContent =
    'curl -s -H "X-Api-Key: ' + (k.key || '') + '" \\\n  ' + location.origin + '/api/v1/ping';
  openModal('keyRevealModal');
}

function dismissReveal(){
  document.getElementById('revealKeyText').textContent = '';
  document.getElementById('revealCurl').textContent = '';
  closeModal('keyRevealModal');
}

function doRevoke(id){
  if (!confirm('撤销后该密钥立即失效，正在使用它的调用方会开始收到 401。确认撤销？')) return;
  api('/api/keys/revoke', {body: {id: id}}).then(function(d){
    if (d && d.ok) { toast('已撤销'); loadKeys(); }
    else toast(errMsg(d), 'error');
  });
}
function doRestore(id){
  api('/api/keys/restore', {body: {id: id}}).then(function(d){
    if (d && d.ok) { toast('已恢复'); loadKeys(); }
    else toast(errMsg(d), 'error');
  });
}
function doDelete(id, name){
  if (!confirm('永久删除密钥「' + name + '」？该操作不可恢复，其调用记录会保留但不再能调用。')) return;
  api('/api/keys/delete', {body: {id: id}}).then(function(d){
    if (d && d.ok) { toast('已删除'); loadKeys(); }
    else toast(errMsg(d), 'error');
  });
}

/* ═══════════════════════════════════════════════════════════
   TAB 2 · 文档
   ═══════════════════════════════════════════════════════════ */
function loadDocs(){
  apiGet('/api/docs').then(function(d){
    if (!d || !d.ok) {
      document.getElementById('docDetail').innerHTML =
        '<div class="api-card"><div class="api-empty">' + esc(errMsg(d)) + '</div></div>';
      return;
    }
    API_DOCS = d.data;
    document.getElementById('baseUrl').textContent = API_DOCS.base || '';

    var nav = '';
    (API_DOCS.endpoints || []).forEach(function(ep, i){
      nav += '<div class="api-doc-item' + (i === 0 ? ' active' : '') + '" data-i="' + i + '" onclick="selectEndpoint(' + i + ')">'
           + '<span class="api-badge ' + (ep.method === 'GET' ? 'get' : 'post') + '">' + esc(ep.method) + '</span>'
           + '<span class="p">' + esc(ep.path) + '</span>'
           + '</div>';
    });
    document.getElementById('docNav').innerHTML = nav;
    renderErrors(API_DOCS.errors || []);
    selectEndpoint(0);
  });
}

function selectEndpoint(i){
  if (!API_DOCS || !API_DOCS.endpoints || !API_DOCS.endpoints[i]) return;
  API_DOC_SEL = i;

  document.querySelectorAll('.api-doc-item').forEach(function(el){
    el.classList.toggle('active', parseInt(el.getAttribute('data-i'), 10) === i);
  });

  var ep = API_DOCS.endpoints[i];
  var auth = API_DOCS.auth || {};

  var h = '<div class="api-card">';
  h += '<div class="api-doc-title">'
     +   '<span class="api-badge ' + (ep.method === 'GET' ? 'get' : 'post') + '">' + esc(ep.method) + '</span>'
     +   '<span class="path">' + esc(ep.path) + '</span>'
     +   '<span class="api-badge scope ' + esc(ep.scope) + '">' + esc(ep.scope) + '</span>'
     + '</div>';
  h += '<div class="api-doc-desc">' + esc(ep.desc || '') + '</div>';

  // 参数表
  h += '<div class="api-sub">请求参数</div>';
  if (!ep.params || !ep.params.length) {
    h += '<p class="text-muted text-sm">无参数</p>';
  } else {
    h += '<div class="api-scroll"><table class="api-tbl"><thead><tr>'
       + '<th style="width:150px">字段</th><th style="width:80px">类型</th><th style="width:80px">必填</th><th>说明</th>'
       + '</tr></thead><tbody>';
    ep.params.forEach(function(p){
      h += '<tr>'
         + '<td class="mono">' + esc(p.name) + '</td>'
         + '<td class="text-sm">' + esc(p.type) + '</td>'
         + '<td class="text-sm">' + (p.required ? '<span class="api-st revoked">必填</span>' : '<span class="text-muted">可选</span>') + '</td>'
         + '<td class="text-sm text-muted">' + esc(p.desc) + '</td>'
         + '</tr>';
    });
    h += '</tbody></table></div>';
  }

  // 鉴权说明
  h += '<div class="api-sub">鉴权</div>';
  h += '<div class="api-auth-list">';
  (auth.headers || []).forEach(function(hd){
    h += '<code>' + esc(hd) + '</code>';
  });
  h += '</div>';
  if (auth.note) h += '<p class="text-muted text-sm" style="margin-top:8px">' + esc(auth.note) + '</p>';
  if (auth.alt_method) h += '<p class="text-muted text-sm" style="margin-top:4px">' + esc(auth.alt_method) + '</p>';

  // curl
  h += '<div class="api-sub">curl 示例</div>';
  h += '<div class="api-codewrap">'
     +   '<button class="api-copy" onclick="copyVal(document.getElementById(\'curlBox\').innerText)">复制</button>'
     +   '<pre class="api-code" id="curlBox">' + esc(ep.example_curl || '') + '</pre>'
     + '</div>';

  // 响应
  h += '<div class="api-sub">响应示例</div>';
  h += '<div class="api-codewrap">'
     +   '<button class="api-copy" onclick="copyVal(document.getElementById(\'respBox\').innerText)">复制</button>'
     +   '<pre class="api-code" id="respBox">' + esc(ep.example_response || '') + '</pre>'
     + '</div>';

  h += '</div>';

  // 备注
  if (API_DOCS.notes && API_DOCS.notes.length) {
    h += '<div class="api-card"><h3 style="margin-bottom:10px">约定</h3><ul style="margin:0;padding-left:18px;color:var(--t2);font-size:12.5px;line-height:1.9">';
    API_DOCS.notes.forEach(function(n){ h += '<li>' + esc(n) + '</li>'; });
    h += '</ul></div>';
  }

  document.getElementById('docDetail').innerHTML = h;
}

function renderErrors(errors){
  var tb = document.getElementById('errorRows');
  if (!errors.length) { tb.innerHTML = '<tr><td colspan="3"><div class="api-empty">暂无</div></td></tr>'; return; }
  var h = '';
  errors.forEach(function(e){
    h += '<tr>'
       + '<td><span class="api-stcode ' + statusClass(e.code) + '">' + esc(e.code) + '</span></td>'
       + '<td><strong>' + esc(e.meaning) + '</strong></td>'
       + '<td class="text-sm text-muted">' + esc(e.detail || '') + '</td>'
       + '</tr>';
  });
  tb.innerHTML = h;
}

/* ═══════════════════════════════════════════════════════════
   TAB 4 · 日志
   ═══════════════════════════════════════════════════════════ */
function renderLogs(rows){
  var tb = document.getElementById('logRows');
  if (!rows || !rows.length) {
    tb.innerHTML = '<tr><td colspan="7"><div class="api-empty">没有匹配的调用记录</div></td></tr>';
    return;
  }
  var h = '';
  rows.forEach(function(r){
    var ua = r.ua || '';
    h += '<tr>'
       + '<td class="mono text-sm">' + esc(fmtTime(r.created_at)) + '</td>'
       + '<td><span class="api-badge ' + (r.method === 'GET' ? 'get' : 'post') + '">' + esc(r.method) + '</span></td>'
       + '<td class="mono">' + esc(r.path) + '</td>'
       + '<td><span class="api-stcode ' + statusClass(r.status) + '">' + esc(r.status) + '</span></td>'
       + '<td class="mono text-sm">' + esc(r.ms) + ' ms</td>'
       + '<td class="mono text-sm">' + esc(r.ip || '—') + '</td>'
       + '<td><span class="api-ua" title="' + esc(ua) + '">' + esc(ua.substring(0, 60)) + '</span></td>'
       + '</tr>';
  });
  tb.innerHTML = h;
}

function loadLogs(){
  var st = document.getElementById('logStatus').value;
  var url = '/api/keys/logs?limit=200' + (st ? '&status=' + encodeURIComponent(st) : '');
  apiGet(url).then(function(d){
    if (d && d.ok) renderLogs(d.data.logs);
    else {
      document.getElementById('logRows').innerHTML =
        '<tr><td colspan="7"><div class="api-empty">' + esc(errMsg(d)) + '</div></td></tr>';
    }
  });
}

function clearLogs(){
  if (!confirm('清空全部 API 调用日志？统计数据与密钥本身不受影响，但历史记录无法恢复。')) return;
  api('/api/keys/logs/clear', {body: {}}).then(function(d){
    if (d && d.ok) {
      toast('已清空 ' + (d.data.deleted || 0) + ' 条日志');
      loadLogs();
    } else toast(errMsg(d), 'error');
  });
}

/* ═══════════════════════════════════════════════════════════
   启动
   ═══════════════════════════════════════════════════════════ */
document.addEventListener('DOMContentLoaded', function(){
  renderSwitchBadge();
  renderKeys({keys: API_KEYS, stats: {
    total:   API_KEYS.length,
    active:  API_KEYS.filter(function(k){ return !k.is_revoked && !k.expired; }).length,
    revoked: API_KEYS.filter(function(k){ return !!k.is_revoked; }).length,
    expired: API_KEYS.filter(function(k){ return !k.is_revoked && k.expired; }).length
  }});
  loadKeys();

  // 快速开始里的 curl（用占位 key，避免泄露任何真实值）
  var quick = 'curl -s -H "X-Api-Key: uh_live_xxxxxxxxxxxxxxxx" \\\n'
    + '  ' + location.origin + '/api/v1/ping\n\n'
    + '# 上传并直接发布\n'
    + 'curl -s -X POST \\\n'
    + '  -H "X-Api-Key: uh_live_xxxxxxxxxxxxxxxx" \\\n'
    + '  -F "file=@release.zip" \\\n'
    + '  -F "slug=my-app" \\\n'
    + '  -F "version=1.2.0" \\\n'
    + '  -F "changelog=修复若干问题" \\\n'
    + '  -F "push=1" \\\n'
    + '  ' + location.origin + '/api/v1/upload';
  var qel = document.getElementById('quickCurl');
  if (qel) qel.textContent = quick;

  // 首次进日志 tab 才拉，减少无谓请求
  if (document.getElementById('pane-logs').classList.contains('active')) loadLogs();
});
</script>
