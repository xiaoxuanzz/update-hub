<?php
/** @var array $project */
/** @var array|null $live */
/** @var array $allVersions */
/** @var array $changelogs */
/** @var bool $maintMode */
/** @var bool $disabled */

function dlFmtSize(int $bt): string {
    if ($bt <= 0) return '0 B';
    $u = ['B','KB','MB','GB']; $i = 0; $s = (float)$bt;
    while ($s >= 1024 && $i < 3) { $s /= 1024; $i++; }
    return number_format($s, $i ? 1 : 0) . ' ' . $u[$i];
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= htmlspecialchars($project['name']) ?> - 下载</title>
<link rel="icon" href="<?= $GLOBALS['base'] ?>/favicon.ico" type="image/x-icon">
<link href="https://fonts.font.im/css2?family=JetBrains+Mono:wght@300;400;500;600&family=Noto+Sans+SC:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<?php $__cssV = @filemtime(dirname(__DIR__) . '/public/assets/css/style.css') ?: 1; ?>
<link rel="stylesheet" href="<?= $GLOBALS['base'] ?>/assets/css/style.css?v=<?= $__cssV ?>">
</head>
<body class="dl-page-body">

<div class="dl-container">
  <!-- Header -->
  <div class="dl-header">
    <h1><?= htmlspecialchars($project['name']) ?></h1>
    <?php if ($project['description']): ?>
      <p class="dl-desc"><?= nl2br(htmlspecialchars($project['description'])) ?></p>
    <?php endif; ?>
  </div>

  <!-- Status notices -->
  <?php if ($maintMode): ?>
  <div class="dl-notice warn">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
    <span>系统维护中，下载暂时关闭</span>
  </div>
  <?php elseif ($disabled): ?>
  <div class="dl-notice warn">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="18" height="18"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
    <span>此项目下载已暂停</span>
  </div>
  <?php endif; ?>

  <!-- Download section -->
  <?php if ($live && !$maintMode && !$disabled): ?>
  <div class="dl-card">
    <div class="dl-card-top">
      <div class="dl-ver-badge">v<?= htmlspecialchars($live['version']) ?></div>
      <div class="dl-file-info">
        <span class="dl-filename"><?= htmlspecialchars($live['filename']) ?></span>
        <span class="dl-meta"><?= dlFmtSize((int)$live['filesize']) ?> &middot; <?= htmlspecialchars($live['created_at']) ?></span>
      </div>
    </div>
    <a href="<?= route('/api/' . $project['slug'] . '/latest') ?>" class="dl-btn">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="20" height="20"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      立即下载
    </a>
  </div>
  <?php elseif (!$live): ?>
  <div class="dl-card empty">
    <p>暂无可下载版本</p>
  </div>
  <?php endif; ?>

  <!-- Version history -->
  <?php if (!empty($allVersions)): ?>
  <div class="dl-history">
    <h3>版本历史</h3>
    <div class="dl-version-list">
      <?php foreach ($allVersions as $v): ?>
      <div class="dl-version-item <?= $v['is_live'] ? 'live' : '' ?>">
        <div class="dl-vr-left">
          <span class="dl-vr-num"><?= htmlspecialchars($v['version']) ?></span>
          <?php if ($v['is_live']): ?>
            <span class="dl-vr-tag">最新</span>
          <?php endif; ?>
        </div>
        <div class="dl-vr-right">
          <span><?= dlFmtSize((int)$v['filesize']) ?></span>
          <span class="dl-vr-time"><?= htmlspecialchars($v['created_at']) ?></span>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- Changelog -->
  <?php if (!empty($changelogs)): ?>
  <div class="dl-changelog" style="margin-top:24px">
    <h3 style="font-size:14px;font-weight:600;margin-bottom:12px">更新日志</h3>
    <div style="display:flex;flex-direction:column;gap:8px">
    <?php foreach ($changelogs as $c): ?>
      <details style="background:var(--s1);border:1px solid var(--bd);border-radius:8px;padding:12px 16px">
        <summary style="cursor:pointer;font-size:13px;font-weight:500;list-style:none;display:flex;align-items:center;gap:8px">
          <span class="mono" style="color:var(--ac);font-weight:600">v<?= htmlspecialchars($c['version']) ?></span>
          <?php if ($c['is_live']): ?>
            <span class="tag live" style="font-size:10px;margin-left:2px">已发布</span>
          <?php else: ?>
            <span class="tag off" style="font-size:10px;margin-left:2px">未发布</span>
          <?php endif; ?>
          <span style="margin-left:auto;color:var(--t3);font-size:11px"><?= htmlspecialchars($c['created_at']) ?></span>
          <span style="color:var(--t3);font-size:11px">点击展开 ▾</span>
        </summary>
        <div style="margin-top:8px;font-size:12.5px;color:var(--t2);line-height:1.7;white-space:pre-wrap"><?= htmlspecialchars($c['changelog']) ?></div>
      </details>
    <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- Footer -->
  <div class="dl-footer">
    <span>Powered by UpdateHub</span>
  </div>
</div>

</body>
</html>
