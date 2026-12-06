<?php
/** @var array $project */
?>

<!-- Breadcrumb -->
<div class="breadcrumb">
  <a href="<?= route('/dashboard') ?>" class="bc-item">根目录</a>
  <span class="bc-sep">/</span>
  <a href="<?= route('/dl/' . $project['slug']) ?>" class="bc-item"><?= htmlspecialchars($project['name']) ?></a>
  <span class="bc-sep">/</span>
  <span class="bc-item current">更新日志</span>
</div>

<!-- Project header -->
<div class="pj-head">
  <div class="left">
    <h2><?= htmlspecialchars($project['name']) ?></h2>
    <div class="slug">/<?= htmlspecialchars($project['slug']) ?></div>
  </div>
  <div class="right">
    <a href="<?= route('/dl/' . $project['slug']) ?>" class="btn">公开下载页</a>
    <a href="<?= route('/project/' . $project['id']) ?>" class="btn">返回项目</a>
  </div>
</div>

<!-- Changelog filter & list -->
<div class="changelog-section" style="margin-top:24px" data-project-id="<?= (int)$project['id'] ?>" data-slug="<?= htmlspecialchars($project['slug']) ?>" data-paginate="1">
  <h3 style="font-size:14px;font-weight:600;margin-bottom:12px">更新日志</h3>
  <div class="changelog-list" id="changelogList">
  <?php
  $withLogs = array_filter($versions, fn($v) => !empty($v['changelog']));
  if (empty($withLogs)): ?>
    <div class="text-center text-muted" style="padding:24px;font-size:13px">暂无更新日志</div>
  <?php else: foreach ($withLogs as $v): ?>
    <details style="margin-bottom:6px;background:var(--s1);border:1px solid var(--bd);border-radius:8px;padding:12px 16px">
      <summary style="cursor:pointer;font-size:13px;font-weight:500;list-style:none;display:flex;align-items:center;gap:8px">
        <span class="mono" style="color:var(--ac);font-weight:600">v<?= htmlspecialchars($v['version']) ?></span>
        <?php if ($v['is_live']): ?>
          <span class="tag live" style="font-size:10px;margin-left:2px">已发布</span>
        <?php else: ?>
          <span class="tag off" style="font-size:10px;margin-left:2px">未发布</span>
        <?php endif; ?>
        <span style="margin-left:auto;color:var(--t3);font-size:11px"><?= htmlspecialchars($v['created_at']) ?></span>
        <span style="color:var(--t3);font-size:11px">点击展开</span>
      </summary>
      <div style="margin-top:8px;font-size:12.5px;color:var(--t2);line-height:1.7;white-space:pre-wrap"><?= htmlspecialchars($v['changelog']) ?></div>
    </details>
  <?php endforeach; endif; ?>
  </div>
  <div class="changelog-pager" id="changelogPager" style="display:flex;justify-content:center;margin-top:16px;gap:8px"></div>
</div>