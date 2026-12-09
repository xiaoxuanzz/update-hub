<?php
/** @var array $project */
/** @var array $versions */
/** @var array $breadcrumb */
$origin = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
$dlPageUrl = $origin . route('/dl/' . $project['slug']);
$apiUrl    = $origin . route('/api/' . $project['slug'] . '/latest');

function fmtSize(int $bt): string {
    if ($bt <= 0) return '0 B';
    $u = ['B','KB','MB','GB']; $i = 0; $s = (float)$bt;
    while ($s >= 1024 && $i < 3) { $s /= 1024; $i++; }
    return number_format($s, $i ? 1 : 0) . ' ' . $u[$i];
}
?>

<div class="breadcrumb">
  <a href="<?= route('/dashboard') ?>" class="bc-item">根目录</a>
  <?php foreach ($breadcrumb as $bc): ?>
    <span class="bc-sep">/</span>
    <a href="<?= route('/dashboard') ?>?folder=<?= (int)$bc['id'] ?>" class="bc-item"><?= htmlspecialchars($bc['name']) ?></a>
  <?php endforeach; ?>
  <span class="bc-sep">/</span>
  <span class="bc-item current"><?= htmlspecialchars($project['name']) ?></span>
</div>

<!-- Description -->
<?php if ($project['description']): ?>
<div class="pj-desc"><?= nl2br(htmlspecialchars($project['description'])) ?></div>
<?php endif; ?>

<div class="pj-head">
  <div class="left">
    <h2><?= htmlspecialchars($project['name']) ?></h2>
    <div class="slug">/<?= htmlspecialchars($project['slug']) ?>
      <?php if (!$project['is_enabled']): ?>
        <span class="tag off" style="margin-left:8px">已禁用</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="right">
    <button class="btn" onclick="openModal('uploadModal')">上传版本</button>
    <button class="btn <?= $project['is_enabled'] ? '' : 'ok' ?>" onclick="toggleProject(<?= (int)$project['id'] ?>, this)" data-enabled="<?= (int)$project['is_enabled'] ?>">
      <?= $project['is_enabled'] ? '禁用下载' : '启用下载' ?>
    </button>
    <button class="btn danger" onclick="deleteProject(<?= (int)$project['id'] ?>)">删除项目</button>
    <a href="<?= route('/dashboard') ?><?= $project['parent_id'] ? '?folder='.$project['parent_id'] : '' ?>" class="btn">返回</a>
  </div>
</div>

<!-- Two URL boxes -->
<div class="api-box">
  <span class="label">下载页面</span>
  <code id="dlPageUrl"><?= htmlspecialchars($dlPageUrl) ?></code>
  <button class="btn sm" onclick="copyText('dlPageUrl')">复制</button>
</div>

<div class="api-box" style="margin-top:-16px">
  <span class="label">直链地址</span>
  <code id="apiUrl"><?= htmlspecialchars($apiUrl) ?></code>
  <button class="btn sm" onclick="copyText('apiUrl')">复制</button>
</div>

<!-- 版本 / 更新日志 左右分栏：各自独立滚动，展开日志不会挤压版本列表 -->
<div class="pj-split">

  <section class="pj-col pj-col-versions">
    <div class="pj-col-head">
      <h3>已上传版本</h3>
      <span class="pj-col-count"><?= count($versions) ?> 个</span>
    </div>
    <div class="pj-col-body">
      <div class="table-wrap pj-table-wrap">
        <table>
          <thead><tr><th>版本号</th><th>文件名</th><th>大小</th><th>上传时间</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>
    <?php if (empty($versions)): ?>
      <tr><td colspan="6" class="text-center text-muted" style="padding:40px">暂无版本</td></tr>
    <?php else: foreach ($versions as $v): ?>
      <tr>
        <td><span class="mono"><?= htmlspecialchars($v['version']) ?></span></td>
        <td><?= htmlspecialchars($v['filename']) ?></td>
        <td class="text-muted"><?= fmtSize((int)$v['filesize']) ?></td>
        <td class="text-muted text-sm"><?= htmlspecialchars($v['created_at']) ?></td>
        <td><?= $v['is_live'] ? '<span class="tag live">已发布</span>' : '<span class="tag off">未发布</span>' ?></td>
        <td>
          <div class="btn-group">
            <?php if ($v['is_live']): ?>
              <button class="btn sm" onclick="unpush(<?= (int)$project['id'] ?>,<?= (int)$v['id'] ?>)">取消发布</button>
            <?php else: ?>
              <button class="btn sm ok" onclick="pushVer(<?= (int)$project['id'] ?>,<?= (int)$v['id'] ?>)">发布</button>
            <?php endif; ?>
            <button class="btn sm danger" onclick="deleteVer(<?= (int)$project['id'] ?>,<?= (int)$v['id'] ?>)">删除</button>
          </div>
        </td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
          </table>
        </div>
    </div>
  </section>

  <section class="pj-col pj-col-changelog">
    <div class="pj-col-head">
      <h3>更新日志</h3>
      <span class="pj-col-count" id="changCount"></span>
    </div>
    <div class="pj-col-body changelog-section" data-project-id="<?= (int)$project['id'] ?>" data-slug="<?= htmlspecialchars($project['slug']) ?>">
  <?php
  // 分离有日志和没有的版本
  $withLogs = [];
  $withoutLogs = [];
  foreach ($versions as $v) {
    if (!empty($v['changelog'])) {
      $withLogs[] = $v;
    } else {
      $withoutLogs[] = $v;
    }
  }
  ?>
  <?php if (empty($versions)): ?>
    <div class="text-center text-muted" style="padding:24px;font-size:13px">暂无版本，也暂无更新日志</div>
  <?php elseif (empty($withLogs) && !empty($withoutLogs)): ?>
    <div class="text-center text-muted" style="padding:24px;font-size:13px">已有 <?= count($withoutLogs) ?> 个版本，但均未填写更新日志</div>
  <?php else: ?>
    <div class="changelog-list" id="changelogList">
    <?php foreach ($withLogs as $v): ?>
      <details style="margin-bottom:6px;background:var(--s1);border:1px solid var(--bd);border-radius:8px;padding:12px 16px">
        <summary style="cursor:pointer;font-size:13px;font-weight:500;list-style:none;display:flex;align-items:center;gap:8px">
          <span class="mono" style="color:var(--ac)">v<?= htmlspecialchars($v['version']) ?></span>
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
    <?php endforeach; ?>
    </div>
  <?php endif; ?>
    </div><!-- /pj-col-body -->
  </section>

</div><!-- /pj-split -->

<div class="modal-overlay" id="uploadModal">
  <div class="modal">
    <h3>上传版本</h3>
    <form id="uploadForm" onsubmit="return doUpload(event,<?= (int)$project['id'] ?>)">
      <div class="form-group"><label>版本号</label><input class="input mono" name="version" placeholder="1.0.0" required></div>
      <div class="form-group"><label>更新日志（可选）</label><textarea class="input" name="changelog" rows="4" placeholder="列出本次更新的内容，每行一条&#10;例如：&#10;修复：用户权限校验逻辑错误&#10;新增：批量导出功能"></textarea></div>
      <div class="upload-zone" id="dropZone">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
        <p id="dropText">点击选择或拖拽压缩包到此处</p>
        <input type="file" name="file" id="fileInput" accept=".zip,.tar,.gz,.tgz,.7z,.rar" required>
      </div>
      <div class="modal-actions">
        <button type="button" class="btn" onclick="closeModal('uploadModal')">取消</button>
        <button type="submit" class="btn primary" id="uploadBtn">上传</button>
      </div>
    </form>
  </div>
</div>
