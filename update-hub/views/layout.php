<?php
$auth = $auth ?? false;
$page = $page ?? '';
$au = \UpdateHub\Auth::username() ?? '';
$csrfToken = \UpdateHub\Csrf::token();

// 静态资源版本号：取文件 mtime，改了样式 URL 就变，浏览器必然重新拉取。
// 没有它，升级后用户会继续用缓存里的旧 CSS —— 新类（.tab-panel / .blk）不存在，
// 页面就会「标签能点但面板全堆着」。
// 注意：不能依赖 DOCUMENT_ROOT，php -S 与部分 FPM 下它并不指向 public/。
$assetVer = static function (string $rel): string {
    $root = dirname(__DIR__) . '/public';
    $f = $root . $rel;
    $m = @filemtime($f);
    return $m ? (string)$m : '1';
};
$cssV = $assetVer('/assets/css/style.css');
$jsV  = $assetVer('/assets/js/app.js');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="<?= htmlspecialchars($csrfToken) ?>">
<title><?= htmlspecialchars($title) ?> - UpdateHub</title>
<link rel="icon" href="/favicon.ico" type="image/x-icon">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@300;400;500;600&family=Noto+Sans+SC:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/style.css?v=<?= htmlspecialchars($cssV) ?>">
<style>
/* ─── 移动端侧边栏 ─── */
.sidebar-toggle{display:none;position:fixed;left:0;top:50%;transform:translateY(-50%);z-index:101;width:24px;height:56px;border-radius:0 28px 28px 0;background:#f8f9fc;border:1px solid var(--bd);border-left:none;cursor:pointer;align-items:center;justify-content:center;color:var(--t3);transition:.2s;font-size:13px;font-weight:600;font-family:var(--mono);padding:0;line-height:1}
.sidebar-toggle:hover{color:var(--ac);background:var(--s1)}
.sidebar-toggle.open{left:200px;background:var(--s1);color:var(--ac)}
@media(max-width:768px){
  .sidebar{position:fixed;left:0;top:0;bottom:0;width:200px;z-index:100;transform:translateX(-100%);transition:transform .25s;box-shadow:4px 0 20px rgba(0,0,0,.08)}
  .sidebar.open{transform:translateX(0)}
  .sidebar-toggle{display:flex}
  .main{margin-left:0;width:100%}
  .topbar{padding:0 16px;height:50px}
  .topbar h2{font-size:15px}
  .content{padding:16px;overflow:auto}
  .explorer-grid{grid-template-columns:repeat(auto-fill,minmax(100px,1fr))}
  .card-grid{grid-template-columns:1fr}
  .dp-metrics{grid-template-columns:repeat(auto-fill,minmax(140px,1fr))}
  .dp-row{flex-direction:column}
  th,td{padding:8px 10px}
  .modal{width:95vw;padding:20px}
}
@media(max-width:480px){
  .explorer-grid{grid-template-columns:repeat(auto-fill,minmax(80px,1fr))}
  .explorer-item{padding:12px 6px}
  .explorer-item .item-icon{width:36px;height:36px}
  .explorer-item .item-icon svg{width:32px;height:32px}
  .content{padding:12px}
  .topbar h2{font-size:14px}
  .dp-metrics{grid-template-columns:1fr 1fr}
}
.sidebar-overlay{position:fixed;inset:0;background:rgba(0,0,0,.2);z-index:99;opacity:0;visibility:hidden;transition:.25s}
.sidebar-overlay.show{opacity:1;visibility:visible}
</style>
<script>
// Generate persistent client ID for device tracking
(function(){
  var cid=localStorage.getItem('uh_cid');
  if(!cid){cid='xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,function(c){var r=Math.random()*16|0,v=c=='x'?r:(r&0x3|0x8);return v.toString(16)});localStorage.setItem('uh_cid',cid)}
  document.cookie='uh_cid='+cid+';path=/;max-age=31536000';
  // Detect OS & browser client-side for accuracy
  var ua=navigator.userAgent,os='',br='';
  if(/Windows NT 10/.test(ua)){
    // Win10 vs Win11: check platformVersion via Client Hints
    if(navigator.userAgentData&&navigator.userAgentData.getHighEntropyValues){
      navigator.userAgentData.getHighEntropyValues(['platformVersion']).then(function(h){
        var v=parseInt(h.platformVersion);os=v>=14?'Windows 11':'Windows 10';
        document.cookie='uh_os='+os+';path=/;max-age=3600';
      });
    }else{os='Windows'}
  }else if(/Windows NT 6\.3/.test(ua)){os='Windows 8.1'}
  else if(/Windows NT 6\.2/.test(ua)){os='Windows 8'}
  else if(/Windows NT 6\.1/.test(ua)){os='Windows 7'}
  else if(/Mac OS X/.test(ua)){os='macOS'}
  else if(/Linux/.test(ua)&&!/Android/.test(ua)){os='Linux'}
  else if(/Android/.test(ua)){os='Android'}
  else if(/iPhone|iPad/.test(ua)){os='iOS'}
  if(/Chrome\//.test(ua)&&!/Edg\//.test(ua)&&!/OPR\//.test(ua)&&!/Brave/.test(ua)){br='Chrome'}
  else if(/Edg\//.test(ua)){br='Edge'}
  else if(/Firefox\//.test(ua)){br='Firefox'}
  else if(/OPR\//.test(ua)||/Opera/.test(ua)){br='Opera'}
  else if(/Safari\//.test(ua)&&!/Chrome\//.test(ua)){br='Safari'}
  // Set cookies so server can read them
  if(os&&document.cookie.indexOf('uh_os=')<0)document.cookie='uh_os='+os+';path=/;max-age=3600';
  if(br){document.cookie='uh_br='+br+';path=/;max-age=3600'}
  // Send client ID as header with every fetch
  var orig=fetch;fetch=function(u,o){o=o||{};o.headers=o.headers||{};
    if(cid&&!o.headers['X-Client-ID'])o.headers['X-Client-ID']=cid;
    if(os&&!o.headers['X-Client-OS'])o.headers['X-Client-OS']=os;
    if(br&&!o.headers['X-Client-Browser'])o.headers['X-Client-Browser']=br;
    return orig.call(this,u,o)}
})();
function toggleSidebar(){
  var s=document.getElementById('sidebar'),b=document.getElementById('sidebarToggle'),o=document.getElementById('sidebarOverlay'),n=document.getElementById('toggleIcon');
  if(!s)return;
  var i=s.classList.toggle('open');
  if(b)b.classList.toggle('open',i);
  if(o)o.classList.toggle('show',i);
  if(n)n.textContent=i?'<':'>';
}
function checkMenuToggle(){
  var m=window.innerWidth<=768,x=document.getElementById('sidebarToggle');
  if(x)x.style.display=m?'flex':'none';
  if(!m){var s=document.getElementById('sidebar');if(s)s.classList.remove('open');var b=document.getElementById('sidebarToggle');if(b)b.classList.remove('open');var o=document.getElementById('sidebarOverlay');if(o)o.classList.remove('show');var n=document.getElementById('toggleIcon');if(n)n.textContent='>';}
}
document.addEventListener('DOMContentLoaded',function(){
  var o=document.createElement('div');o.className='sidebar-overlay';o.id='sidebarOverlay';document.body.appendChild(o);o.addEventListener('click',toggleSidebar);
  checkMenuToggle();window.addEventListener('resize',checkMenuToggle);
});
document.addEventListener('click',function(e){var s=document.getElementById('sidebar'),b=document.getElementById('sidebarToggle');if(window.innerWidth>768||!s||!s.classList.contains('open'))return;if(!s.contains(e.target)&&!(b&&b.contains(e.target))){toggleSidebar();var n=document.getElementById('toggleIcon');if(n)n.textContent='>';}});
</script>
</head>
<body>
<?php if ($auth): ?>
<div class="shell">
    <button class="sidebar-toggle" id="sidebarToggle" onclick="toggleSidebar()" aria-label="切换侧边栏"><span id="toggleIcon">&gt;</span></button>
    <aside class="sidebar" id="sidebar">
        <div class="sb-head">
            <h1><a href="/dashboard" style="color:inherit;text-decoration:none"><span>Update</span>Hub</a></h1>
        </div>
        <nav class="sb-nav">
            <a href="/dashboard" class="nav-item<?= $page==='dashboard' ? ' active' : '' ?>">项目管理</a>
            <a href="/logs" class="nav-item<?= $page==='logs' ? ' active' : '' ?>">下载日志</a>
            <a href="/security" class="nav-item<?= $page==='security' ? ' active' : '' ?>">安全中心</a>
            <a href="/whitelist" class="nav-item<?= $page==='whitelist' ? ' active' : '' ?>">白名单</a>
            <a href="/api-console" class="nav-item<?= $page==='api' ? ' active' : '' ?>">API 接口</a>
            <a href="/settings" class="nav-item<?= $page==='settings' ? ' active' : '' ?>">系统设置</a>
        </nav>
        <div class="sb-foot">
            <div class="avatar"><?= htmlspecialchars(strtoupper(mb_substr($au !== '' ? $au : 'A', 0, 1))) ?></div>
            <div class="uinfo">
                <div class="name"><?= htmlspecialchars($au) ?></div>
                <div class="role">管理员</div>
            </div>
            <button class="logout-btn" onclick="doLogout()" title="退出登录">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
            </button>
        </div>
    </aside>
    <div class="main">
        <div class="topbar"><h2><?= htmlspecialchars($title) ?></h2></div>
        <div class="content"><?= $content ?></div>
    </div>
</div>
<?php else: ?>
<?= $content ?>
<?php endif; ?>
<div id="toasts"></div>
<script src="/assets/js/app.js?v=<?= htmlspecialchars($jsV) ?>"></script>
</body>
</html>
