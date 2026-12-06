<?php
/** @var array $items */
/** @var array|null $currentFolder */
/** @var array $breadcrumb */
$currentFolderId = $currentFolder['id'] ?? '';
?>

<!-- Breadcrumb -->
<div class="breadcrumb">
  <a href="/dashboard" class="bc-item">根目录</a>
  <?php foreach ($breadcrumb as $bc): ?>
    <span class="bc-sep">/</span>
    <a href="/dashboard?folder=<?= (int)$bc['id'] ?>" class="bc-item<?= (isset($currentFolder) && $currentFolder['id'] == $bc['id']) ? ' current' : '' ?>">
      <?= htmlspecialchars($bc['name']) ?>
    </a>
  <?php endforeach; ?>
</div>

<!-- Toolbar -->
<div class="toolbar">
  <span class="text-muted text-sm">
    <?php if ($currentFolder): ?>
      <?= htmlspecialchars($currentFolder['name']) ?> &middot; <?= count($items) ?> 项
    <?php else: ?>
      根目录 &middot; <?= count($items) ?> 项
    <?php endif; ?>
  </span>
  <div class="btn-group">
    <button class="btn" onclick="openCreateFolder()">新建文件夹</button>
    <button class="btn primary" onclick="openCreateProject()">新建项目</button>
  </div>
</div>

<!-- Items -->
<div class="explorer-area">
<?php if (empty($items)): ?>
<div class="empty-state" id="emptyState">
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>
  <p>此处暂无内容</p>
</div>
<?php else: ?>
<div class="explorer-grid" id="explorerGrid">
  <?php foreach ($items as $item): ?>
    <?php if ($item['is_folder']): ?>
    <!-- 文件夹：双击进入 -->
    <div class="explorer-item folder"
         data-id="<?= (int)$item['id'] ?>"
         data-type="folder"
         data-name="<?= htmlspecialchars($item['name']) ?>"
         ondblclick="location.href='/dashboard?folder=<?= (int)$item['id'] ?>'">
      <div class="item-icon">
        <svg viewBox="0 0 24 24" fill="none"><path d="M2 6a2 2 0 0 1 2-2h5l2 2h9a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V6z" fill="var(--ac)" opacity=".12" stroke="var(--ac)" stroke-width="1.5"/></svg>
      </div>
      <div class="item-name"><?= htmlspecialchars($item['name']) ?></div>
      <div class="item-meta">文件夹</div>
    </div>
    <?php else: ?>
    <!-- 项目：单击名称或双击卡片进入 -->
    <div class="explorer-item project<?= $item['is_enabled'] ? '' : ' disabled' ?>"
         data-id="<?= (int)$item['id'] ?>"
         data-type="project"
         data-name="<?= htmlspecialchars($item['name']) ?>"
         data-slug="<?= htmlspecialchars($item['slug']) ?>"
         data-enabled="<?= (int)$item['is_enabled'] ?>"
         ondblclick="location.href='/project/<?= (int)$item['id'] ?>'">
      <div class="item-icon">
        <svg viewBox="0 0 24 24" fill="none" stroke="<?= $item['is_enabled'] ? 'var(--ok)' : 'var(--t3)' ?>" stroke-width="1.5"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>
      </div>
      <!-- 单击名称进入 -->
      <a href="/project/<?= (int)$item['id'] ?>" class="item-name" onclick="event.stopPropagation()"><?= htmlspecialchars($item['name']) ?></a>
      <div class="item-meta">
        <?php if (!$item['is_enabled']): ?>
          <span class="tag off" style="font-size:9px">已禁用</span>
        <?php else: ?>
          <?= htmlspecialchars($item['live_ver'] ?: '无版本') ?> &middot; <?= (int)$item['dcount'] ?>次
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  <?php endforeach; ?>
</div>
<?php endif; ?>
</div>

<!-- Create Folder Modal -->
<div class="modal-overlay" id="createFolderModal">
  <div class="modal">
    <h3>新建文件夹</h3>
    <form id="folderForm" onsubmit="return createFolder(event)">
      <input type="hidden" name="parent_id" value="<?= htmlspecialchars($currentFolderId) ?>">
      <div class="form-group"><label>文件夹名称</label><input class="input" name="name" placeholder="输入名称" required autofocus></div>
      <div class="modal-actions">
        <button type="button" class="btn" onclick="closeModal('createFolderModal')">取消</button>
        <button type="submit" class="btn primary">创建</button>
      </div>
    </form>
  </div>
</div>

<!-- Create Project Modal -->
<div class="modal-overlay" id="createProjectModal">
  <div class="modal">
    <h3>新建项目</h3>
    <form id="createForm" onsubmit="return createProject(event)">
      <input type="hidden" name="parent_id" value="<?= htmlspecialchars($currentFolderId) ?>">
      <div class="form-group"><label>项目名称</label><input class="input" name="name" placeholder="我的应用" required></div>
      <div class="form-group"><label>唯一标识（牌号）</label><input class="input mono" name="slug" required pattern="[-a-zA-Z0-9_]{2,32}" placeholder="my-app"></div>
      <div class="form-group"><label>描述</label><input class="input" name="description" placeholder="可选"></div>
      <div class="modal-actions">
        <button type="button" class="btn" onclick="closeModal('createProjectModal')">取消</button>
        <button type="submit" class="btn primary">创建</button>
      </div>
    </form>
  </div>
</div>

<!-- Rename Modal -->
<div class="modal-overlay" id="renameModal">
  <div class="modal">
    <h3>重命名</h3>
    <form id="renameForm" onsubmit="return doRename(event)">
      <input type="hidden" name="id" id="renameId">
      <div class="form-group"><label>新名称</label><input class="input" name="name" id="renameName" required></div>
      <div class="modal-actions">
        <button type="button" class="btn" onclick="closeModal('renameModal')">取消</button>
        <button type="submit" class="btn primary">确认</button>
      </div>
    </form>
  </div>
</div>
