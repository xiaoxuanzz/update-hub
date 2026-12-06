<?php
/**
 * 系统设置页（由 PageController::settings 渲染，被 views/layout.php 包裹）。
 *
 * 结构：4 个标签页
 *   1. 上传与后缀   文件后缀在线管理 + 上限/保留数
 *   2. 安全策略     攻击锁 / 蜜罐 / UA / CSRF / 自动封禁 / 可信代理
 *   3. 限流参数     登录·下载·检测·访问 四组
 *   4. 运维         维护模式 + 项目下载开关 + 修改密码 + 操作审计
 *
 * 可用变量：
 * @var array  $projects       [{id,name,slug,is_enabled,is_folder}]
 * @var string $maintenance    '0' | '1'
 * @var array  $exts           Settings::uploadPolicy() → allowed[], blocked[], maxBytes, strict, keep
 * @var array  $limits         ['login'=>[...],'dl'=>[...],'check'=>[...],'access'=>[...]]
 * @var array  $flags          attack_guard, honeypot_enabled, block_proxy_ua, csrf_enforce, ext_whitelist_strict
 * @var array  $ints           max_upload_mb, keep_versions, auto_ban_threshold, auto_ban_hours, attack_lock_threshold
 * @var string $trustedProxies 逗号分隔
 */

$maintOn = ((string)$maintenance === '1');

// PHP 家族硬黑名单：与 SettingController::BUILTIN_BLOCKED 一致，chip 上显示锁、不可移除
$builtinBlocked = ['php', 'php3', 'php4', 'php5', 'php7', 'php8',
                   'phtml', 'phar', 'pht', 'htaccess', 'htpasswd'];

$allowedList = is_array($exts['allowed'] ?? null) ? $exts['allowed'] : [];
$blockedList = is_array($exts['blocked'] ?? null) ? $exts['blocked'] : [];

$limitGroups = [
    'login'  => ['登录限流', '登录失败次数'],
    'dl'     => ['下载限流', '下载请求'],
    'check'  => ['检测限流', '版本检测'],
    'access' => ['访问限流', '全站访问'],
];

// 安全开关的默认值，用于「恢复默认」提示
$flagRows = [
    ['f_attack_guard',  '攻击锁',        '检测到批量攻击时隔离公网访问，后台仍可进入', 'attack_guard'],
    ['f_honeypot_enabled','蜜罐',        '对爬虫与可疑客户端返回假文件 / 假版本信息',   'honeypot_enabled'],
    ['f_block_proxy_ua','拦截工具 UA',   '拦截 curl / python / headless 等命令行与自动化 UA', 'block_proxy_ua'],
    ['f_csrf_enforce',  '强制 CSRF 校验','后台所有写操作必须携带同源 token，关闭后存在被跨站利用的风险', 'csrf_enforce'],
];

$h = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
?>

<style>
/* ── 系统设置页局部样式（不改 style.css） ───────────────────────── */
.set-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}
.set-field{display:flex;flex-direction:column;gap:6px}
.set-field label{font-size:12px;color:var(--t2);font-weight:500}
.set-field .hint{font-size:11px;color:var(--t3);line-height:1.45}
.set-field .input{padding:8px 12px}

.sw-row{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:12px 0;border-bottom:1px solid var(--bd)}
.sw-row:first-child{padding-top:0}
.sw-row:last-child{border-bottom:none;padding-bottom:0}
.sw-row .txt{min-width:0}
.sw-row .txt .n{font-size:12.5px;font-weight:500}
.sw-row .txt .d{font-size:11px;color:var(--t3);margin-top:2px;line-height:1.45}

.chip-wrap{display:flex;flex-wrap:wrap;gap:7px;min-height:30px;align-items:flex-start}
.chip{display:inline-flex;align-items:center;gap:6px;padding:4px 6px 4px 11px;border-radius:20px;
      font-size:11.5px;font-family:var(--mono);background:var(--ac-bg2);color:var(--ac);
      border:1px solid transparent;line-height:1.5;transition:.15s}
.chip:hover{border-color:var(--ac)}
.chip.deny{background:var(--err-bg);color:var(--err)}
.chip.deny:hover{border-color:var(--err)}
.chip .x{border:none;background:none;cursor:pointer;color:inherit;opacity:.55;font-size:13px;
         line-height:1;padding:0 3px;border-radius:50%;transition:.15s}
.chip .x:hover{opacity:1;background:rgba(0,0,0,.06)}
.chip.lock{padding:4px 11px;opacity:.9;cursor:help}
.chip.lock .ico{font-size:10px;opacity:.8}
.chip-empty{font-size:11.5px;color:var(--t3);font-family:var(--font);padding:4px 0}

.ext-add{display:flex;gap:8px;margin-top:12px;flex-wrap:wrap}
.ext-add .input{flex:1;min-width:200px}

.lim-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:14px}
.lim-box{border:1px solid var(--bd);border-radius:var(--r);padding:14px;background:var(--s1)}
.lim-box .t{font-size:12.5px;font-weight:600;margin-bottom:10px;display:flex;align-items:center;gap:6px}
.lim-box .t .sm{font-size:10.5px;color:var(--t3);font-weight:400}
.lim-box .r{display:flex;align-items:center;gap:8px;margin-bottom:8px}
.lim-box .r:last-child{margin-bottom:0}
.lim-box .r label{font-size:11px;color:var(--t3);width:52px;flex-shrink:0}
.lim-box .r .input{padding:6px 10px;font-size:12px;font-family:var(--mono)}

/* 审计表 */
.audit-wrap{border:1px solid var(--bd);border-radius:var(--r);overflow:auto;background:var(--s1);max-height:460px}
.audit-wrap table{width:100%;border-collapse:collapse}
.audit-wrap th{position:sticky;top:0;z-index:1}
.audit-wrap td{font-size:11.5px;vertical-align:top}
.audit-act{font-family:var(--mono);font-size:10.5px;padding:2px 7px;border-radius:4px;
           background:var(--ac-bg2);color:var(--ac);white-space:nowrap}
.audit-empty{padding:26px;text-align:center;color:var(--t3);font-size:12px}
.audit-detail{max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
              font-family:var(--mono);font-size:10.5px;color:var(--t2);cursor:help}

.proj-list{border:1px solid var(--bd);border-radius:var(--r);overflow:hidden}
.proj-item{display:flex;align-items:center;gap:12px;padding:11px 14px;border-bottom:1px solid var(--bd)}
.proj-item:last-child{border-bottom:none}
.proj-item .nm{font-size:12.5px;font-weight:500}
.proj-item .sl{font-family:var(--mono);font-size:10.5px;color:var(--t3)}

/* 账号设置 */
.acct-sec{max-width:420px}
.acct-sec-h{display:flex;align-items:center;gap:10px;margin-bottom:12px}
.acct-sec-h span{font-size:12.5px;font-weight:600;color:var(--t1)}
.acct-cur{font-size:11.5px;color:var(--t3);font-weight:400}
.acct-cur b{color:var(--ac);font-family:var(--mono);font-weight:600}
.acct-divider{height:1px;background:var(--bd);margin:20px 0}
</style>

<!-- ═══ 页头 ══════════════════════════════════════════════════════ -->
<div class="pg-head">
  <div class="pg-head-main">
    <p class="pg-head-sub">上传策略、安全策略、限流参数与运维操作，改动即时生效</p>
  </div>
  <div class="pg-head-actions">
    <span class="sec-badge" id="maintBadge" style="<?= $maintOn ? 'background:var(--warn-bg);color:var(--warn)' : 'background:var(--ok-bg);color:var(--ok)' ?>">
      <?= $maintOn ? '维护中' : '运行中' ?>
    </span>
  </div>
</div>

<!-- ═══ 标签栏 ════════════════════════════════════════════════════ -->
<div class="tabs" id="settingsTabs">
  <button class="tab active" data-tab="ext">上传与后缀 <span class="tab-count"><?= count($allowedList) ?></span></button>
  <button class="tab" data-tab="sec">安全策略</button>
  <button class="tab" data-tab="lim">限流参数</button>
  <button class="tab" data-tab="ops">运维</button>
</div>

<!-- ═══ 面板 1：上传与后缀 ════════════════════════════════════════ -->
<div class="tab-panel active" id="panel-ext">

  <div class="blk">
    <div class="blk-head">
      <h3>上传总开关</h3>
      <p>影响所有项目的版本上传</p>
    </div>
    <div class="blk-body">
      <div class="set-grid">
        <div class="set-field">
          <label>严格白名单模式</label>
          <div class="flex items-center gap10" style="height:36px">
            <label class="toggle">
              <input type="checkbox" id="strictToggle" <?= !empty($exts['strict']) ? 'checked' : '' ?> onchange="setStrict(this)">
              <span class="slider"></span>
            </label>
            <span class="text-sm text-muted" id="strictLabel"><?= !empty($exts['strict']) ? '仅允许列表内后缀' : '列表外后缀也拒绝' ?></span>
          </div>
          <span class="hint">开启后只接受「允许的扩展名」中的类型</span>
        </div>

        <div class="set-field">
          <label>允许上传上限（MB）</label>
          <input class="input mono" id="maxUploadMb" type="number" min="0" max="102400" step="1"
                 value="<?= (int)($ints['max_upload_mb'] ?? 0) ?>">
          <span class="hint">0 = 不限制；需 ≤ php.ini 的 upload_max_filesize</span>
        </div>

        <div class="set-field">
          <label>保留历史版本数</label>
          <input class="input mono" id="keepVersions" type="number" min="1" max="500" step="1"
                 value="<?= (int)($ints['keep_versions'] ?? 10) ?>">
          <span class="hint">每个项目超出该数量的旧版本会被清理</span>
        </div>
      </div>
    </div>
    <div class="blk-foot">
      <button class="btn primary" onclick="saveUploadOpts()">保存</button>
      <button class="btn" onclick="resetExts()">恢复默认后缀</button>
    </div>
  </div>

  <div class="blk">
    <div class="blk-head">
      <h3>允许的扩展名</h3>
      <p><span id="allowCount"><?= count($allowedList) ?></span> 项 · 点 × 移除</p>
    </div>
    <div class="blk-body">
      <div class="chip-wrap" id="allowChips"><?php
        if (empty($allowedList)) {
            echo '<span class="chip-empty">暂无允许的后缀，添加一个吧</span>';
        } else {
            foreach ($allowedList as $e) {
                $e = (string)$e;
                echo '<span class="chip" data-ext="' . $h($e) . '">.' . $h($e)
                   . '<button class="x" type="button" title="移除" onclick="removeExt(\'' . $h($e) . '\')">×</button></span>';
            }
        }
      ?></div>
      <div class="ext-add">
        <input class="input mono" id="extInput" placeholder="输入后缀，如 zip, apk, dmg（逗号/空格分隔，可批量）"
               onkeydown="if(event.key==='Enter'){event.preventDefault();addExts();}">
        <button class="btn primary" onclick="addExts()">添加</button>
      </div>
    </div>
  </div>

  <div class="blk">
    <div class="blk-head">
      <h3>禁止的扩展名</h3>
      <p><span id="denyCount"><?= count($blockedList) ?></span> 项 · 🔒 为系统硬保护，不可解禁</p>
    </div>
    <div class="blk-body">
      <div class="chip-wrap" id="denyChips"><?php
        foreach ($blockedList as $e) {
            $e = (string)$e;
            if (in_array($e, $builtinBlocked, true)) {
                echo '<span class="chip deny lock" data-ext="' . $h($e) . '" title="PHP 家族 / 服务器配置后缀，受系统硬保护">'
                   . '<span class="ico">🔒</span>.' . $h($e) . '</span>';
            } else {
                echo '<span class="chip deny" data-ext="' . $h($e) . '">.' . $h($e)
                   . '<button class="x" type="button" title="解禁" onclick="unblockExt(\'' . $h($e) . '\')">×</button></span>';
            }
        }
      ?></div>
      <div class="ext-add">
        <input class="input mono" id="denyInput" placeholder="输入要封禁的后缀，如 exe, msi"
               onkeydown="if(event.key==='Enter'){event.preventDefault();blockExts();}">
        <button class="btn danger" onclick="blockExts()">封禁</button>
      </div>
      <p class="text-muted text-sm" style="margin-top:12px">
        PHP 系扩展名（php / phtml / phar / pht / php3~php8 / htaccess / htpasswd）是系统硬黑名单，
        既不能加入允许列表、也不能解除封禁 —— 上传白名单怎么配都不会放开它们。
      </p>
    </div>
  </div>

</div>

<!-- ═══ 面板 2：安全策略 ══════════════════════════════════════════ -->
<div class="tab-panel" id="panel-sec">

  <div class="blk">
    <div class="blk-head">
      <h3>防护开关</h3>
      <p>改完点右下保存，实时生效</p>
    </div>
    <div class="blk-body">
      <?php foreach ($flagRows as [$fid, $fname, $fdesc, $fkey]): ?>
        <div class="sw-row">
          <div class="txt">
            <div class="n"><?= $h($fname) ?></div>
            <div class="d"><?= $h($fdesc) ?></div>
          </div>
          <label class="toggle">
            <input type="checkbox" id="<?= $h($fid) ?>" <?= !empty($flags[$fkey]) ? 'checked' : '' ?>>
            <span class="slider"></span>
          </label>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="blk">
    <div class="blk-head">
      <h3>自动处置阈值</h3>
      <p>超过阈值后由系统自动封禁 / 上锁</p>
    </div>
    <div class="blk-body">
      <div class="set-grid">
        <div class="set-field">
          <label>自动封禁阈值（次）</label>
          <input class="input mono" id="i_auto_ban_threshold" type="number" min="1" max="100"
                 value="<?= (int)($ints['auto_ban_threshold'] ?? 3) ?>">
          <span class="hint">24 小时内触发限流达到该次数即封 IP</span>
        </div>
        <div class="set-field">
          <label>封禁时长（小时）</label>
          <input class="input mono" id="i_auto_ban_hours" type="number" min="0" max="8760"
                 value="<?= (int)($ints['auto_ban_hours'] ?? 24) ?>">
          <span class="hint">0 = 永久封禁</span>
        </div>
        <div class="set-field">
          <label>攻击锁阈值（次）</label>
          <input class="input mono" id="i_attack_lock_threshold" type="number" min="1" max="100000"
                 value="<?= (int)($ints['attack_lock_threshold'] ?? 20) ?>">
          <span class="hint">60 秒内限流事件达到该值则上锁</span>
        </div>
      </div>
    </div>
  </div>

  <div class="blk">
    <div class="blk-head">
      <h3>外部 API 防护</h3>
      <p>限制密钥的调用频率与 key 的传递方式</p>
    </div>
    <div class="blk-body">
      <div class="sw-row">
        <div class="txt">
          <div class="n">允许 URL 参数传 key</div>
          <div class="d">默认关闭。开启后 ?api_key= 才可用；URL 里的 key 会进入访问日志与 Referer，不建议生产使用</div>
        </div>
        <label class="toggle">
          <input type="checkbox" id="f_api_allow_query_key" <?php echo \UpdateHub\Settings::getBool('api_allow_query_key') ? 'checked' : ''; ?>>
          <span class="slider"></span>
        </label>
      </div>
      <div class="set-grid" style="margin-top:14px">
        <div class="set-field">
          <label>单密钥调用上限（次）</label>
          <input class="input mono" data-apikey="api_rate_max" type="number" min="1" max="100000"
                 value="<?php echo \UpdateHub\Settings::getInt('api_rate_max', 120); ?>">
          <span class="hint">每把 key 独立的突发上限，与全站访问限流分开计</span>
        </div>
        <div class="set-field">
          <label>统计窗口（秒）</label>
          <input class="input mono" data-apikey="api_rate_window" type="number" min="1" max="86400"
                 value="<?php echo \UpdateHub\Settings::getInt('api_rate_window', 60); ?>">
          <span class="hint">默认 60 秒</span>
        </div>
        <div class="set-field">
          <label>超限封禁（秒）</label>
          <input class="input mono" data-apikey="api_rate_block" type="number" min="1" max="86400"
                 value="<?php echo \UpdateHub\Settings::getInt('api_rate_block', 60); ?>">
          <span class="hint">超限后该 key 暂停调用的秒数</span>
        </div>
      </div>
    </div>
  </div>

  <div class="blk">
    <div class="blk-head">
      <h3>可信代理</h3>
      <p>只有来自这些地址的 X-Forwarded-For 才被采信</p>
    </div>
    <div class="blk-body">
      <div class="field">
        <textarea class="input mono" id="trustedProxies" rows="3"
                  placeholder="127.0.0.1, 10.0.0.0/8, 172.16.0.0/12"
                  style="resize:vertical;padding:10px 14px;line-height:1.6"><?= $h($trustedProxies) ?></textarea>
        <span class="hint">支持 IPv4 / IPv6 / CIDR。用了 CDN 或反向代理时必须填写，否则取不到真实 IP</span>
      </div>
    </div>
    <div class="blk-foot">
      <button class="btn primary" onclick="saveSecurity()">保存安全策略</button>
    </div>
  </div>

</div>

<!-- ═══ 面板 3：限流参数 ══════════════════════════════════════════ -->
<div class="tab-panel" id="panel-lim">

  <div class="blk">
    <div class="blk-head">
      <h3>限流参数</h3>
      <p>每组三个参数：窗口内最大次数 / 窗口秒数 / 超限后封禁秒数</p>
    </div>
    <div class="blk-body">
      <div class="lim-grid">
        <?php foreach ($limitGroups as $key => $meta): ?>
          <?php $lv = $limits[$key] ?? ['max' => 0, 'window' => 0, 'block' => 0]; ?>
          <div class="lim-box">
            <div class="t"><?= $h($meta[0]) ?><span class="sm"><?= $h($meta[1]) ?></span></div>
            <div class="r">
              <label>次数</label>
              <input class="input" id="lim_<?= $h($key) ?>_max" type="number" min="1" max="10000"
                     value="<?= (int)($lv['max'] ?? 0) ?>">
            </div>
            <div class="r">
              <label>窗口</label>
              <input class="input" id="lim_<?= $h($key) ?>_window" type="number" min="1" max="86400"
                     value="<?= (int)($lv['window'] ?? 0) ?>">
            </div>
            <div class="r">
              <label>封禁</label>
              <input class="input" id="lim_<?= $h($key) ?>_block" type="number" min="1" max="86400"
                     value="<?= (int)($lv['block'] ?? 0) ?>">
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="blk-foot">
      <button class="btn primary" onclick="saveLimits()">保存限流参数</button>
      <button class="btn" onclick="resetKey('login_max')">登录限流恢复默认</button>
    </div>
  </div>

</div>

<!-- ═══ 面板 4：运维 ══════════════════════════════════════════════ -->
<div class="tab-panel" id="panel-ops">

  <div class="blk">
    <div class="blk-head">
      <h3>维护模式</h3>
      <p>开启后所有项目的下载接口暂停服务，返回 503</p>
      <div class="blk-head-right">
        <label class="toggle">
          <input type="checkbox" id="maintToggle" <?= $maintOn ? 'checked' : '' ?> onchange="toggleMaintenance(this)">
          <span class="slider"></span>
        </label>
      </div>
    </div>
    <div class="blk-body tight">
      <div id="maintStatus" class="settings-status <?= $maintOn ? 'warn' : '' ?>" style="margin:0;border:none;border-radius:0">
        <?= $maintOn ? '维护模式已开启，所有下载已暂停' : '正常运行中' ?>
      </div>
    </div>
  </div>

  <div class="blk">
    <div class="blk-head">
      <h3>项目下载控制</h3>
      <p>关闭后该项目的下载接口暂停服务，不影响其它项目</p>
    </div>
    <div class="blk-body tight">
      <?php if (empty($projects)): ?>
        <div class="empty">暂无项目</div>
      <?php else: ?>
        <div class="proj-list">
          <?php foreach ($projects as $p): ?>
            <div class="proj-item" id="proj-<?= (int)$p['id'] ?>">
              <div style="min-width:0;flex:1">
                <div class="nm trunc"><?= $h($p['name']) ?></div>
                <div class="sl trunc"><?= $h($p['slug']) ?></div>
              </div>
              <label class="toggle">
                <input type="checkbox" <?= !empty($p['is_enabled']) ? 'checked' : '' ?>
                       onchange="toggleProj(<?= (int)$p['id'] ?>, this)">
                <span class="slider"></span>
              </label>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="grid-2">
    <div class="blk" style="margin-bottom:0">
      <div class="blk-head">
        <h3>账号设置</h3>
        <p>修改登录用户名与密码</p>
      </div>
      <div class="blk-body">

        <!-- 修改用户名 -->
        <div class="acct-sec">
          <div class="acct-sec-h">
            <span class="acct-cur">当前用户名：<b id="curUsername"><?= $h(\UpdateHub\Auth::username() ?? '') ?></b></span>
          </div>
          <form id="unameForm" onsubmit="return changeUsername(event)">
            <div class="field" style="margin-bottom:10px">
              <label>新用户名</label>
              <input class="input" name="new_username" placeholder="3-64 位，字母/数字/下划线/点/横线"
                     required minlength="3" maxlength="64" autocomplete="username">
            </div>
            <div class="field" style="margin-bottom:14px">
              <label>当前密码（确认身份）</label>
              <input class="input" name="password" type="password" placeholder="请输入当前密码" required
                     autocomplete="current-password">
            </div>
            <button class="btn primary" type="submit">修改用户名</button>
          </form>
          <p class="text-muted text-sm" style="margin-top:10px">
            改完后下次登录请用新用户名；当前会话仍然有效。
          </p>
        </div>

        <div class="acct-divider"></div>

        <!-- 修改密码 -->
        <div class="acct-sec">
          <div class="acct-sec-h"><span>修改密码</span></div>
          <form id="pwdForm" onsubmit="return changePassword(event)">
            <div class="field" style="margin-bottom:10px">
              <label>当前密码</label>
              <input class="input" name="old_password" type="password" placeholder="请输入当前密码" required
                     autocomplete="current-password">
            </div>
            <div class="field" style="margin-bottom:14px">
              <label>新密码</label>
              <input class="input" name="new_password" type="password" placeholder="至少8位字符" required minlength="8"
                     autocomplete="new-password">
            </div>
            <button class="btn primary" type="submit">修改密码</button>
          </form>
          <p class="text-muted text-sm" style="margin-top:10px">修改密码后其它设备的登录会话会立即失效</p>
        </div>

      </div>
    </div>

    <div class="blk" style="margin-bottom:0">
      <div class="blk-head">
        <h3>快速入口</h3>
      </div>
      <div class="blk-body">
        <div class="flex gap10" style="flex-wrap:wrap">
          <a class="btn" href="/security">安全中心</a>
          <a class="btn" href="/whitelist">白名单</a>
          <a class="btn" href="/api-console">API 接口</a>
          <a class="btn" href="/logs">下载日志</a>
          <a class="btn" href="/diagnose.php" target="_blank">环境自检</a>
        </div>
        <p class="text-muted text-sm" style="margin-top:12px;line-height:1.6">
          环境自检仅在服务器本机可访问，会列出数据表、列、后缀策略与安全状态的实时情况。
        </p>
      </div>
    </div>
  </div>

  <div class="blk">
    <div class="blk-head">
      <h3>操作审计</h3>
      <p>管理员操作记录</p>
      <div class="blk-head-right">
        <select class="input" id="auditAction" onchange="loadAudit()" style="width:auto;min-width:130px;padding:6px 10px;font-size:12px">
          <option value="">全部操作</option>
        </select>
        <select class="input" id="auditLimit" onchange="loadAudit()" style="width:auto;padding:6px 10px;font-size:12px">
          <option value="20" selected>20 条</option>
          <option value="50">50 条</option>
          <option value="100">100 条</option>
        </select>
        <button class="btn sm" onclick="loadAudit()">刷新</button>
      </div>
    </div>
    <div class="blk-body tight">
      <div class="audit-wrap">
        <table>
          <thead>
            <tr>
              <th style="width:140px">时间</th>
              <th style="width:150px">操作</th>
              <th style="width:150px">目标</th>
              <th>详情</th>
              <th style="width:100px">管理员</th>
              <th style="width:110px">IP</th>
            </tr>
          </thead>
          <tbody id="auditBody">
            <tr><td colspan="6" class="audit-empty">加载中…</td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>

</div><!-- /panel-ops -->

<script>
/* ══ 工具 ══════════════════════════════════════════════════════ */
function esc(s) {
  if (s === null || s === undefined) return "";
  return String(s).replace(/[&<>"']/g, function (c) {
    return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
  });
}

var BUILTIN = <?= json_encode(array_values($builtinBlocked)) ?>;

/* ══ 标签切换 ══════════════════════════════════════════════════ */
var TAB_KEY = "uh_settings_tab";

function switchTab(name) {
  var tabs = document.querySelectorAll("#settingsTabs .tab");
  var panels = document.querySelectorAll(".tab-panel");
  var found = false;

  for (var i = 0; i < tabs.length; i++) {
    var on = tabs[i].getAttribute("data-tab") === name;
    tabs[i].classList.toggle("active", on);
    if (on) found = true;
  }
  for (var j = 0; j < panels.length; j++) {
    panels[j].classList.toggle("active", panels[j].id === "panel-" + name);
  }
  if (!found) return;
  try { localStorage.setItem(TAB_KEY, name); } catch (e) {}
  // 切到审计页时才拉数据，避免首屏空转
  if (name === "ops") loadAudit();
}

document.getElementById("settingsTabs").addEventListener("click", function (e) {
  var btn = e.target.closest(".tab");
  if (btn) switchTab(btn.getAttribute("data-tab"));
});

/* ══ 后缀 chips 渲染 ══════════════════════════════════════════ */
function renderExts(d) {
  if (!d) return;

  var allow = d.allowed || [];
  var deny  = d.blocked || [];

  var ac = document.getElementById("allowChips");
  if (allow.length === 0) {
    ac.innerHTML = '<span class="chip-empty">暂无允许的后缀，添加一个吧</span>';
  } else {
    ac.innerHTML = allow.map(function (e) {
      return '<span class="chip" data-ext="' + esc(e) + '">.' + esc(e) +
             '<button class="x" type="button" title="移除" onclick="removeExt(\'' + esc(e) + '\')">×</button></span>';
    }).join("");
  }
  document.getElementById("allowCount").textContent = allow.length;

  var dc = document.getElementById("denyChips");
  dc.innerHTML = deny.map(function (e) {
    if (BUILTIN.indexOf(e) !== -1) {
      return '<span class="chip deny lock" data-ext="' + esc(e) + '" title="PHP 家族 / 服务器配置后缀，受系统硬保护">' +
             '<span class="ico">🔒</span>.' + esc(e) + '</span>';
    }
    return '<span class="chip deny" data-ext="' + esc(e) + '">.' + esc(e) +
           '<button class="x" type="button" title="解禁" onclick="unblockExt(\'' + esc(e) + '\')">×</button></span>';
  }).join("");
  document.getElementById("denyCount").textContent = deny.length;

  if (typeof d.strict === "boolean") {
    var st = document.getElementById("strictToggle");
    st.checked = d.strict;
    document.getElementById("strictLabel").textContent =
      d.strict ? "仅允许列表内后缀" : "列表外后缀也拒绝";
  }
  if (typeof d.maxUploadMb === "number") {
    document.getElementById("maxUploadMb").value = d.maxUploadMb;
  }
  if (typeof d.keepVersions === "number") {
    document.getElementById("keepVersions").value = d.keepVersions;
  }
}

/* ══ 后缀操作 ═════════════════════════════════════════════════ */
async function addExts() {
  var el = document.getElementById("extInput");
  var raw = (el.value || "").trim();
  if (!raw) { toast("请输入要添加的后缀", "error"); return; }

  var r = await api("/api/exts/add", { body: { exts: raw } });
  if (r.ok) {
    el.value = "";
    renderExts(r);
    toast(r.msg || "已添加");
  } else {
    toast(r.error || "添加失败", "error");
  }
}

async function removeExt(ext) {
  var r = await api("/api/exts/remove", { body: { ext: ext } });
  if (r.ok) { renderExts(r); toast(r.msg || "已移除"); }
  else toast(r.error || "移除失败", "error");
}

async function blockExts() {
  var el = document.getElementById("denyInput");
  var raw = (el.value || "").trim();
  if (!raw) { toast("请输入要封禁的后缀", "error"); return; }

  var r = await api("/api/exts/block", { body: { exts: raw } });
  if (r.ok) {
    el.value = "";
    renderExts(r);
    toast(r.msg || "已封禁");
  } else {
    toast(r.error || "封禁失败", "error");
  }
}

async function unblockExt(ext) {
  var r = await api("/api/exts/unblock", { body: { ext: ext } });
  if (r.ok) { renderExts(r); toast(r.msg || "已解禁"); }
  else toast(r.error || "解禁失败", "error");
}

async function setStrict(el) {
  var r = await api("/api/exts/mode", { body: { strict: el.checked } });
  if (r.ok) {
    renderExts(r);
    toast(r.msg || "已切换");
  } else {
    el.checked = !el.checked;
    toast(r.error || "切换失败", "error");
  }
}

async function resetExts() {
  if (!confirm("恢复默认后缀列表？当前自定义的允许/禁止后缀都会丢失。")) return;
  var r = await api("/api/exts/reset", { body: {} });
  if (r.ok) { renderExts(r); toast(r.msg || "已恢复默认"); }
  else toast(r.error || "恢复失败", "error");
}

/* ══ 上传三项（严格模式由上方开关负责） ═══════════════════════ */
async function saveUploadOpts() {
  var body = {
    max_upload_mb: document.getElementById("maxUploadMb").value,
    keep_versions: document.getElementById("keepVersions").value
  };
  var r = await api("/api/settings", { body: body });
  reportSave(r, "上传参数已保存");
}

/* ══ 安全策略 ═════════════════════════════════════════════════ */
async function saveSecurity() {
  var body = {
    attack_guard:         document.getElementById("f_attack_guard").checked,
    honeypot_enabled:     document.getElementById("f_honeypot_enabled").checked,
    block_proxy_ua:       document.getElementById("f_block_proxy_ua").checked,
    csrf_enforce:         document.getElementById("f_csrf_enforce").checked,
    auto_ban_threshold:   document.getElementById("i_auto_ban_threshold").value,
    auto_ban_hours:       document.getElementById("i_auto_ban_hours").value,
    attack_lock_threshold: document.getElementById("i_attack_lock_threshold").value,
    trusted_proxies:      document.getElementById("trustedProxies").value,
    api_allow_query_key:  document.getElementById("f_api_allow_query_key").checked,
    api_rate_max:         document.querySelector('[data-apikey="api_rate_max"]').value,
    api_rate_window:      document.querySelector('[data-apikey="api_rate_window"]').value,
    api_rate_block:       document.querySelector('[data-apikey="api_rate_block"]').value
  };
  var r = await api("/api/settings", { body: body });
  reportSave(r, "安全策略已保存");
}

/* ══ 修改用户名 ═══════════════════════════════════════════════ */
async function changeUsername(e) {
  e.preventDefault();
  var f = e.target;
  var newName = (f.new_username.value || "").trim();
  var pwd = f.password.value || "";

  if (newName === "") { toast("请输入新用户名", "error"); return false; }
  if (pwd === "") { toast("请输入当前密码以确认身份", "error"); return false; }

  var btn = f.querySelector('button[type=submit]');
  var old = btn.textContent;
  btn.disabled = true; btn.textContent = "修改中…";

  var r = await api("/api/change-username", { body: { new_username: newName, password: pwd } });

  btn.disabled = false; btn.textContent = old;

  if (r && r.ok) {
    var cur = document.getElementById("curUsername");
    if (cur) cur.textContent = r.username || newName;
    f.reset();
    toast("用户名已改为 " + (r.username || newName));
    loadAudit();
  } else {
    toast((r && r.error) || "修改失败", "error");
  }
  return false;
}
/* ══ 限流参数 ═════════════════════════════════════════════════ */
async function saveLimits() {
  var groups = ["login", "dl", "check", "access"];
  var body = {};
  groups.forEach(function (g) {
    body[g + "_max"]    = document.getElementById("lim_" + g + "_max").value;
    body[g + "_window"] = document.getElementById("lim_" + g + "_window").value;
    body[g + "_block"]  = document.getElementById("lim_" + g + "_block").value;
  });
  var r = await api("/api/settings", { body: body });
  reportSave(r, "限流参数已保存");
}

/* ══ 单键恢复默认 ═════════════════════════════════════════════ */
async function resetKey(key) {
  var r = await api("/api/settings/reset", { body: { key: key } });
  if (r.ok) {
    toast("已恢复默认值：" + r.value);
    if (["login_max", "login_window", "login_block",
         "dl_max", "dl_window", "dl_block",
         "check_max", "check_window", "check_block",
         "access_max", "access_window", "access_block"].indexOf(key) !== -1) {
      var parts = key.split("_");
      var g = parts[0], f = parts[1];
      var target = document.getElementById("lim_" + g + "_" + f);
      if (target) target.value = r.value;
    }
    loadAudit();
  } else {
    toast(r.error || "恢复失败", "error");
  }
}

/* ══ 保存结果统一提示 ═════════════════════════════════════════ */
function reportSave(r, okMsg) {
  if (r && r.ok) {
    toast(okMsg || "已保存");
    loadAudit();
    return;
  }
  var msg = "";
  if (r && r.errors && r.errors.length) {
    msg = r.errors.map(function (e) { return (e.key ? e.key + ": " : "") + e.error; }).join("；");
  }
  toast(msg || (r && r.error) || "保存失败", "error");
}

/* ══ 项目下载开关 ═════════════════════════════════════════════ */
async function toggleProj(id, el) {
  var r = await api("/api/projects/" + id + "/toggle", { body: {} });
  if (r.ok) {
    el.checked = !!r.is_enabled;
    toast(r.is_enabled ? "已启用下载" : "已禁用下载");
    loadAudit();
  } else {
    el.checked = !el.checked;
    toast(r.error || "操作失败", "error");
  }
}

/* ══ 操作审计 ═════════════════════════════════════════════════ */
async function loadAudit() {
  var limitEl = document.getElementById("auditLimit");
  var actEl   = document.getElementById("auditAction");
  var tbody   = document.getElementById("auditBody");
  if (!limitEl || !tbody) return;

  var limit = limitEl.value || "20";
  var act   = (actEl && actEl.value) || "";
  var url   = "/api/audit?limit=" + encodeURIComponent(limit);
  if (act) url += "&action=" + encodeURIComponent(act);

  tbody.innerHTML = '<tr><td colspan="6" class="audit-empty">加载中…</td></tr>';

  var r = await apiGet(url);
  if (!r || !r.ok) {
    tbody.innerHTML = '<tr><td colspan="6" class="audit-empty">' +
      esc((r && r.error) || "加载失败") + '</td></tr>';
    return;
  }

  if (actEl) {
    var cur = actEl.value;
    var acts = r.actions || [];
    var opts = '<option value="">全部操作</option>';
    acts.forEach(function (a) {
      opts += '<option value="' + esc(a) + '"' + (a === cur ? " selected" : "") + '>' + esc(a) + '</option>';
    });
    actEl.innerHTML = opts;
  }

  if (!r.items || r.items.length === 0) {
    tbody.innerHTML = '<tr><td colspan="6" class="audit-empty">暂无记录</td></tr>';
    return;
  }

  tbody.innerHTML = r.items.map(function (it) {
    return "<tr>" +
      '<td class="mono">' + esc(it.created_at) + "</td>" +
      '<td><span class="audit-act">' + esc(it.action) + "</span></td>" +
      '<td class="mono">' + (it.target ? esc(it.target) : '<span class="text-muted">—</span>') + "</td>" +
      '<td><div class="audit-detail" title="' + esc(it.detail || "") + '">' +
        (it.detail ? esc(it.detail) : '<span class="text-muted">—</span>') + "</div></td>" +
      "<td>" + (it.admin_name ? esc(it.admin_name) : '<span class="text-muted">—</span>') + "</td>" +
      '<td class="mono">' + (it.ip ? esc(it.ip) : "—") + "</td>" +
      "</tr>";
  }).join("");
}

/* ══ 初始化 ═══════════════════════════════════════════════════ */
document.addEventListener("DOMContentLoaded", function () {
  // 恢复上次停留的标签页（URL hash 优先）
  var want = (location.hash || "").replace("#", "");
  if (!want) { try { want = localStorage.getItem(TAB_KEY) || ""; } catch (e) {} }
  if (want && document.getElementById("panel-" + want)) switchTab(want);
});
</script>
