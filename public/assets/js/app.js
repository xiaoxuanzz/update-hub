// ============================================================
//  Core Utilities
// ============================================================

async function api(url, opts) {
  opts = opts || {};
  var isForm = opts.body instanceof FormData;
  var headers = isForm ? {} : { "Content-Type": "application/json" };
  var tok = csrfToken();
  if (tok) headers["X-CSRF-Token"] = tok;
  var cfg = {
    method: opts.method || "POST",
    headers: headers,
    credentials: "same-origin",
    body: isForm ? opts.body : (opts.body ? JSON.stringify(opts.body) : undefined)
  };
  var res = await fetch(url, cfg);
  var data;
  try { data = await res.json(); } catch (e) { data = { error: "响应解析失败 (HTTP " + res.status + ")" }; }
  if (!res.ok && !data.error) data.error = "请求失败 (HTTP " + res.status + ")";
  return data;
}

function csrfToken() {
  var m = document.querySelector('meta[name="csrf-token"]');
  return m ? m.getAttribute("content") : "";
}

/** GET helper — attaches the CSRF header so admin GETs never 403. */
async function apiGet(url) {
  var tok = csrfToken();
  var res = await fetch(url, {
    credentials: "same-origin",
    headers: tok ? { "X-CSRF-Token": tok } : {}
  });
  var data;
  try { data = await res.json(); } catch (e) { data = { error: "响应解析失败 (HTTP " + res.status + ")" }; }
  if (!res.ok && !data.error) data.error = "请求失败 (HTTP " + res.status + ")";
  return data;
}

function toast(msg, type) {
  type = type || "success";
  var el = document.createElement("div");
  el.className = "toast " + type;
  el.textContent = msg;
  document.getElementById("toasts").appendChild(el);
  setTimeout(function() {
    el.style.opacity = "0";
    el.style.transform = "translateX(40px)";
    el.style.transition = ".3s";
    setTimeout(function() { el.remove(); }, 300);
  }, 3000);
}

function openModal(id) { var el = document.getElementById(id); if (el) el.classList.add("show"); }
function closeModal(id) { var el = document.getElementById(id); if (el) el.classList.remove("show"); }

function copyText(elId) {
  navigator.clipboard.writeText(document.getElementById(elId).textContent)
    .then(function() { toast("已复制到剪贴板"); });
}

// ============================================================
//  Auth
// ============================================================

async function doSetup(e) {
  e.preventDefault();
  var f = e.target;
  var csrfToken = f.csrf_token ? f.csrf_token.value : '';
  var r = await api("/api/setup", {
    body: { username: f.username.value.trim(), password: f.password.value, csrf_token: csrfToken }
  });
  if (r.ok) { toast("初始化成功"); setTimeout(function() { location.href = "/login"; }, 800); }
  else toast(r.error || "失败", "error");
  return false;
}

async function doLogin(e) {
  e.preventDefault();
  var f = e.target;
  var csrfToken = f.csrf_token ? f.csrf_token.value : '';
  var r = await api("/api/login", {
    body: { username: f.username.value.trim(), password: f.password.value, csrf_token: csrfToken }
  });
  if (r.ok) location.href = "/dashboard";
  else toast(r.error || "登录失败", "error");
  return false;
}

async function doLogout() {
  await api("/api/logout", { method: "POST" });
  location.href = "/login";
}

async function changePassword(e) {
  e.preventDefault();
  var f = e.target;
  var r = await api("/api/change-password", {
    body: { old_password: f.old_password.value, new_password: f.new_password.value }
  });
  if (r.ok) { toast("密码已修改"); f.reset(); }
  else toast(r.error || "失败", "error");
  return false;
}

// ============================================================
//  Projects & Folders
// ============================================================

function currentFolderId() {
  var p = new URLSearchParams(location.search);
  return p.get("folder") || null;
}

function openCreateFolder() {
  var fid = currentFolderId();
  var form = document.getElementById("folderForm");
  if (form) form.querySelector('[name="parent_id"]').value = fid || "";
  openModal("createFolderModal");
}

function openCreateProject() {
  var fid = currentFolderId();
  var form = document.getElementById("createForm");
  if (form) form.querySelector('[name="parent_id"]').value = fid || "";
  openModal("createProjectModal");
}

async function createFolder(e) {
  e.preventDefault();
  var f = e.target;
  var r = await api("/api/folders", {
    body: { name: f.name.value.trim(), parent_id: f.parent_id.value || null }
  });
  if (r.ok) { toast("文件夹已创建"); closeModal("createFolderModal"); location.reload(); }
  else toast(r.error || "失败", "error");
  return false;
}

async function createProject(e) {
  e.preventDefault();
  var f = e.target;
  var r = await api("/api/projects", {
    body: {
      name: f.name.value.trim(),
      slug: f.slug.value.trim(),
      description: f.description.value.trim(),
      parent_id: f.parent_id.value || null
    }
  });
  if (r.ok) {
    toast("项目已创建");
    closeModal("createProjectModal");
    setTimeout(function() { location.reload(); }, 500);
  } else {
    toast(r.error || "失败", "error");
  }
  return false;
}



async function deleteProject(id) {
  if (!confirm("确认删除？子项和文件将一并清除。")) return;
  var r = await api("/api/projects/" + id + "/delete");
  if (r.ok) {
    toast("已删除");
    var fid = currentFolderId();
    setTimeout(function() { location.href = fid ? "/dashboard?folder=" + fid : "/dashboard"; }, 500);
  } else toast(r.error || "失败", "error");
}

async function doRename(e) {
  e.preventDefault();
  var id = document.getElementById("renameId").value;
  var name = document.getElementById("renameName").value.trim();
  if (!name) return false;
  var r = await api("/api/projects/" + id + "/rename", { body: { name: name } });
  if (r.ok) { toast("已重命名"); closeModal("renameModal"); location.reload(); }
  else toast(r.error || "失败", "error");
  return false;
}

// ============================================================
//  Version Management
// ============================================================

async function pushVer(pid, vid) {
  var r = await api("/api/projects/" + pid + "/versions/" + vid + "/push");
  if (r.ok) { toast("已发布"); setTimeout(function() { location.reload(); }, 500); }
}

async function unpush(pid, vid) {
  var r = await api("/api/projects/" + pid + "/versions/" + vid + "/unpush");
  if (r.ok) { toast("已取消发布"); setTimeout(function() { location.reload(); }, 500); }
}

async function deleteVer(pid, vid) {
  if (!confirm("确认删除此版本？")) return;
  var r = await api("/api/projects/" + pid + "/versions/" + vid + "/delete");
  if (r.ok) { toast("已删除"); setTimeout(function() { location.reload(); }, 500); }
}

async function doUpload(e, pid) {
  e.preventDefault();
  var f = e.target;
  var fi = f.querySelector("input[type=file]");
  if (!fi.files[0]) { toast("请选择文件", "error"); return false; }
  var fd = new FormData();
  fd.append("file", fi.files[0]);
  fd.append("version", f.version.value.trim());
  fd.append("changelog", f.changelog ? f.changelog.value.trim() : "");
  var btn = document.getElementById("uploadBtn");
  btn.disabled = true; btn.textContent = "上传中...";
  try {
    // multipart 上传不走 api()，必须手动带 CSRF 头，否则会被 403 拦下
    var _ct = csrfToken();
    var _h = _ct ? { "X-CSRF-Token": _ct } : {};
    var res = await fetch("/api/projects/" + pid + "/upload", {
      method: "POST",
      body: fd,
      headers: _h,
      credentials: "same-origin"
    });
    var ct = res.headers.get("content-type") || "";
    var data;
    if (ct.includes("application/json")) {
      data = await res.json();
    } else if (res.status === 413) {
        data = { ok: false, error: "文件过大，请检查服务器 Nginx 上传限制（client_max_body_size）" };
    } else {
        var txt = await res.text();
        try { data = JSON.parse(txt); } catch(e) { data = { ok: false, error: "服务器返回非JSON响应: " + res.status }; }
    }
    if (data.ok) {
      // 先给明确的成功反馈，再刷新；刷新太快会让用户看不到任何提示
      toast('上传成功：' + (f.version.value.trim() || '') + '，正在刷新…');
      closeModal('uploadModal');
      btn.textContent = '上传成功';
      setTimeout(function() { location.reload(); }, 1400);
      return false;
    }
    toast(data.error || '上传失败', 'error', 5000);
  } catch (err) { toast("上传出错: " + err.message, "error", 5000); }
  btn.disabled = false; btn.textContent = "上传";
  return false;
}

// ============================================================
//  Project Toggle (enable/disable)
// ============================================================

async function toggleProject(id, el) {
  var r = await api("/api/projects/" + id + "/toggle");
  if (r.ok) {
    toast(r.is_enabled ? "已启用下载" : "已禁用下载");
    if (el && el.tagName === "BUTTON") {
      el.textContent = r.is_enabled ? "禁用下载" : "启用下载";
      el.className = "btn " + (r.is_enabled ? "" : "ok");
    }
    setTimeout(function() { location.reload(); }, 600);
  }
}

// ============================================================
//  Settings
// ============================================================

async function toggleMaintenance(el) {
  var val = el.checked ? "1" : "0";
  var r = await api("/api/settings", { body: { maintenance_mode: val } });
  if (r.ok) {
    var st = document.getElementById("maintStatus");
    if (el.checked) {
      st.textContent = "维护模式已开启，所有下载已暂停";
      st.className = "settings-status warn";
    } else {
      st.textContent = "正常运行中";
      st.className = "settings-status";
    }
    toast(el.checked ? "维护模式已开启" : "维护模式已关闭");
  }
}

// ============================================================
//  Context Menu
// ============================================================

var ctxMenu = null;

function hideCtxMenu() {
  if (ctxMenu) { ctxMenu.remove(); ctxMenu = null; }
}

function showCtxMenu(e, items) {
  e.preventDefault();
  e.stopPropagation();
  hideCtxMenu();

  ctxMenu = document.createElement("div");
  ctxMenu.className = "ctx-menu";
  ctxMenu.style.left = e.clientX + "px";
  ctxMenu.style.top = e.clientY + "px";

  items.forEach(function(item) {
    if (item.sep) {
      var s = document.createElement("div");
      s.className = "ctx-sep";
      ctxMenu.appendChild(s);
    } else {
      var btn = document.createElement("div");
      btn.className = "ctx-item" + (item.danger ? " danger" : "");
      if (item.icon) btn.innerHTML = item.icon;
      btn.innerHTML += '<span>' + item.label + '</span>';
      btn.addEventListener("click", function() { hideCtxMenu(); item.action(); });
      ctxMenu.appendChild(btn);
    }
  });

  document.body.appendChild(ctxMenu);

  // Block browser context menu on our custom menu
  ctxMenu.addEventListener("contextmenu", function(ev) {
    ev.preventDefault();
    ev.stopPropagation();
  });

  // Adjust position if off-screen
  var rect = ctxMenu.getBoundingClientRect();
  if (rect.right > window.innerWidth) ctxMenu.style.left = (e.clientX - rect.width) + "px";
  if (rect.bottom > window.innerHeight) ctxMenu.style.top = (e.clientY - rect.height) + "px";
}


function showFolderCtx(e, el) {
  var id = el.dataset.id;
  var name = el.dataset.name;
  showCtxMenu(e, [
    { label: "打开", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>', action: function() { location.href = "/dashboard?folder=" + id; } },
    { sep: true },
    { label: "重命名", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg>', action: function() {
      document.getElementById("renameId").value = id;
      document.getElementById("renameName").value = name;
      openModal("renameModal");
    }},
    { label: "新建子文件夹", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>', action: function() {
      var form = document.getElementById("folderForm");
      form.querySelector('[name="parent_id"]').value = id;
      openModal("createFolderModal");
    }},
    { label: "在此新建项目", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg>', action: function() {
      var form = document.getElementById("createForm");
      form.querySelector('[name="parent_id"]').value = id;
      openModal("createProjectModal");
    }},
    { sep: true },
    { label: "删除文件夹", danger: true, icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>', action: function() { deleteProject(id); } }
  ]);
}

function showProjectCtx(e, el) {
  e.stopPropagation();
  var id = el.dataset.id;
  var name = el.dataset.name;
  var enabled = el.dataset.enabled === "1";
  showCtxMenu(e, [
    { label: "查看详情", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>', action: function() { location.href = "/project/" + id; } },
    { label: "上传版本", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>', action: function() { location.href = "/project/" + id; } },
    { sep: true },
    { label: enabled ? "禁用下载" : "启用下载", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' + (enabled ? '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>' : '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/>') + '</svg>', action: function() { toggleProject(id); } },
    { sep: true },
    { label: "重命名", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"/></svg>', action: function() {
      document.getElementById("renameId").value = id;
      document.getElementById("renameName").value = name;
      openModal("renameModal");
    }},
    { label: "删除项目", danger: true, icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>', action: function() { deleteProject(id); } }
  ]);
}

function showGridBgCtx(e) {
  showCtxMenu(e, [
    { label: "新建文件夹", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/><line x1="12" y1="11" x2="12" y2="17"/><line x1="9" y1="14" x2="15" y2="14"/></svg>', action: openCreateFolder },
    { label: "新建项目", icon: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/><line x1="12" y1="11" x2="12" y2="17"/><line x1="9" y1="14" x2="15" y2="14"/></svg>', action: openCreateProject }
  ]);
}

// ============================================================
//  Init
// ============================================================

document.addEventListener("DOMContentLoaded", function() {
  // Hide context menu on click anywhere
  document.addEventListener("click", hideCtxMenu);

// ── 事件委托：统一在 explorerArea 上处理右键菜单 ──
    var area = document.querySelector(".explorer-area");
    var grid = document.getElementById("explorerGrid");
    function handleCtx(e) {
      var targetItem = e.target.closest(".explorer-item");
      if (targetItem) {
        e.preventDefault();
        var isFolder = targetItem.classList.contains("folder");
        var isProject = targetItem.classList.contains("project");
        if (isFolder) {
          showFolderCtx(e, targetItem);
        } else if (isProject) {
          showProjectCtx(e, targetItem);
        }
      } else if (e.target.closest("a.item-name")) {
        e.preventDefault();
      } else {
        e.preventDefault();
        showGridBgCtx(e);
      }
    }
    if (area) {
      area.addEventListener("contextmenu", handleCtx);
    }
    if (grid) {
      grid.addEventListener("contextmenu", handleCtx);
    }

    // 空状态区域也支持右键
    var emptyState = document.querySelector(".empty-state");
    if (emptyState) {
      emptyState.addEventListener("contextmenu", function(e) {
        e.preventDefault();
        showGridBgCtx(e);
      });
    }

  // 阻止整个页面的浏览器默认右键菜单（仅限 dashboard 区域）
  document.addEventListener("contextmenu", function(e) {
    // 如果不在 dashboard 内，不阻止
    if (!grid && !emptyState) return;
    // 如果右键目标在 explorer-grid 或空状态区域内，已在上面处理
  });

  // Drag & drop upload
  var zone = document.getElementById("dropZone");
  var fi = document.getElementById("fileInput");
  var dt = document.getElementById("dropText");
  if (zone && fi) {
    zone.addEventListener("dragover", function(e) { e.preventDefault(); zone.style.borderColor = "var(--ac)"; });
    zone.addEventListener("dragleave", function() { zone.style.borderColor = ""; });
    zone.addEventListener("drop", function(e) {
      e.preventDefault(); zone.style.borderColor = "";
      if (e.dataTransfer.files[0]) { fi.files = e.dataTransfer.files; showFile(e.dataTransfer.files[0]); }
    });
    fi.addEventListener("change", function() { if (fi.files[0]) showFile(fi.files[0]); });
  }

  function showFile(f) {
    var sz = f.size < 1048576 ? (f.size / 1024).toFixed(1) + " KB" : (f.size / 1048576).toFixed(1) + " MB";
    if (dt) dt.textContent = f.name + " (" + sz + ")";
  }

  // Rename modal auto-focus
  var renameModal = document.getElementById("renameModal");
  if (renameModal) {
    var observer = new MutationObserver(function() {
      if (renameModal.classList.contains("show")) {
        var input = document.getElementById("renameName");
        if (input) { input.focus(); input.select(); }
      }
    });
    observer.observe(renameModal, { attributes: true, attributeFilter: ["class"] });
  }

// ── 项目详情/独立 changelog 页面：动态更新日志 ──
    var sections = document.querySelectorAll(".changelog-section");
    sections.forEach(function(section) {
      var existingList = section.querySelector(".changelog-list");
      var hasStaticContent = existingList && existingList.children.length > 0;
      var paginate = section.dataset.paginate === "1";
      // data-paginate="1"：独立 changelog 页面，启用完整动态加载 + 分页
      // 无 data-paginate 或 "0"：项目详情页，已有静态内容时只添加筛选 Tab
      if (paginate) {
        initChangelogTab(section);
      } else if (hasStaticContent) {
        addChangelogFilters(section, existingList);
      }
    });
});

/**
 * 为已有静态内容的 changelog 区域添加筛选 Tab
 */
function addChangelogFilters(section, container) {
   var header = section.querySelector("h3");
   var filterHtml =
     '<div class="changelog-filters" style="margin-bottom:12px">' +
       '<button class="changelog-filter active" data-filter="all" style="padding:4px 10px;font-size:11px;border-radius:5px;border:1px solid var(--bd);background:var(--s1);cursor:pointer;margin-right:4px">全部</button>' +
       '<button class="changelog-filter" data-filter="live" style="padding:4px 10px;font-size:11px;border-radius:5px;border:1px solid var(--bd);background:var(--s1);cursor:pointer;margin-right:4px">已发布</button>' +
       '<button class="changelog-filter" data-filter="unpush" style="padding:4px 10px;font-size:11px;border-radius:5px;border:1px solid var(--bd);background:var(--s1);cursor:pointer">未发布</button>' +
     '</div>';
   header.insertAdjacentHTML("afterend", filterHtml);

   var allEntries = container.querySelectorAll(".changelog-entry, details");

   section.querySelectorAll(".changelog-filter").forEach(function(btn) {
     btn.addEventListener("click", function() {
       section.querySelectorAll(".changelog-filter").forEach(function(b) {
         b.classList.remove("active");
         b.style.borderColor = "var(--bd)";
         b.style.background = "var(--s1)";
       });
       this.classList.add("active");
       this.style.borderColor = "var(--ac)";
       this.style.background = "var(--ac-bg)";

       var filter = this.dataset.filter;
       allEntries.forEach(function(entry) {
         var el = entry.closest ? entry : entry;
         var isLive = el.querySelector(".tag.live");
         var isUnpush = el.querySelector(".tag.off");
         var shouldShow = true;
         if (filter === "live") shouldShow = !!isLive;
         if (filter === "unpush") shouldShow = !!isUnpush;
         el.style.display = shouldShow ? "" : "none";
       });
     });
   });
}

/**
 * 初始化独立页面的完整 changelog 功能（动态加载 + 分页）
 */
function initChangelogTab(sectionOverride) {
   var section = sectionOverride || document.querySelector(".changelog-section");
   if (!section) return;

   var projectId = section.dataset.projectId;
   var slug = section.dataset.slug;
   if (!projectId && !slug) return;

   // 构建 Tab 切换 UI
   var header = section.querySelector("h3");
   var filterHtml =
     '<div class="changelog-filters">' +
       '<button class="ctx-item changelog-filter active" data-filter="all" style="padding:5px 12px;font-size:12px;border-radius:6px;border:1px solid var(--bd);background:var(--s1);cursor:pointer;display:inline-flex;align-items:center;gap:4px;color:var(--t1);transition:.15s;margin-right:4px">' +
         '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="13" height="13"><circle cx="12" cy="12" r="3"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/></svg>' +
         '全部' +
       '</button>' +
       '<button class="ctx-item changelog-filter" data-filter="live" style="padding:5px 12px;font-size:12px;border-radius:6px;border:1px solid var(--bd);background:var(--s1);cursor:pointer;display:inline-flex;align-items:center;gap:4px;color:var(--t1);transition:.15s;margin-right:4px">' +
         '<svg viewBox="0 0 24 24" fill="none" stroke="var(--ok)" stroke-width="2" width="13" height="13"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>' +
         '已发布' +
       '</button>' +
       '<button class="ctx-item changelog-filter" data-filter="unpush" style="padding:5px 12px;font-size:12px;border-radius:6px;border:1px solid var(--bd);background:var(--s1);cursor:pointer;display:inline-flex;align-items:center;gap:4px;color:var(--t1);transition:.15s;margin-right:4px">' +
         '<svg viewBox="0 0 24 24" fill="none" stroke="var(--t3)" stroke-width="2" width="13" height="13"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>' +
         '未发布' +
       '</button>' +
       '<span class="changelog-count" style="margin-left:auto;font-size:11px;color:var(--t3)"></span>' +
     '</div>';

   header.insertAdjacentHTML("afterend", filterHtml);

   var container = document.getElementById("changelogList");
   if (!container) {
     container = document.createElement("div");
     container.className = "changelog-list";
     container.id = "changelogList";
     section.appendChild(container);
   }

   var pager = document.getElementById("changelogPager");
   if (!pager) {
     pager = document.createElement("div");
     pager.className = "changelog-pager";
     pager.id = "changelogPager";
     pager.style.cssText = "display:flex;justify-content:center;margin-top:16px;gap:8px";
     section.appendChild(pager);
   }

   var state = { filter: "all", page: 1, loading: false, hasMore: true, total: 0 };

   section.querySelectorAll(".changelog-filter").forEach(function(btn) {
     btn.addEventListener("click", function() {
       section.querySelectorAll(".changelog-filter").forEach(function(b) { b.classList.remove("active"); b.style.borderColor = "var(--bd)"; b.style.background = "var(--s1)"; });
       this.classList.add("active");
       this.style.borderColor = "var(--ac)";
       this.style.background = "var(--ac-bg)";
       state.filter = this.dataset.filter;
       state.page = 1;
       state.hasMore = true;
       container.innerHTML = "";
       document.getElementById("changelogPager").innerHTML = "";
       loadChangelog();
     });
   });

   loadChangelog();

   function loadChangelog() {
     if (state.loading || !state.hasMore) return;
     state.loading = true;

     var url = "/api/" + (slug || "slug-placeholder") + "/changelog?limit=10&page=" + state.page;
     if (state.filter === "live") url += "&is_live=1";
     if (state.filter === "unpush") url += "&is_live=0";

     var loading = document.createElement("div");
     loading.className = "changelog-loading";
     loading.style.cssText = "text-align:center;padding:24px;color:var(--t3);font-size:13px";
     loading.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="20" height="20" style="animation:spin 1s linear infinite"><circle cx="12" cy="12" r="10" stroke-dasharray="4" stroke-dashoffset="0"/><path d="M12 22C6.477 22 2 17.523 2 12S6.477 2 12 2" stroke-linecap="round" opacity=".3"/></svg> 加载中...';
     container.appendChild(loading);

     fetch(url)
       .then(function(res) { return res.json(); })
       .then(function(data) {
         loading.remove();
         state.loading = false;

         if (!data || !data.logs || data.logs.length === 0) {
           if (state.page === 1) {
             container.innerHTML = '<div class="text-center text-muted" style="padding:24px;font-size:13px">暂无更新日志</div>';
           }
           state.hasMore = false;
           updatePager();
           return;
         }

         state.total = data.count || data.logs.length;
         var countEl = section.querySelector(".changelog-count");
         if (countEl) countEl.textContent = "共 " + state.total + " 条";

         data.logs.forEach(function(log) {
           var el = document.createElement("details");
           el.className = "changelog-entry";
           el.style.cssText = "margin-bottom:8px;background:var(--s1);border:1px solid var(--bd);border-radius:8px;padding:12px 16px;transition:border-color .15s";

           var isLive = log.is_live || log.version_is_live;
           var badge = isLive ? '<span class="tag live" style="font-size:10px;margin-left:6px">已发布</span>' : '<span class="tag off" style="font-size:10px;margin-left:6px">未发布</span>';

           el.innerHTML =
             '<summary style="cursor:pointer;font-size:13px;font-weight:500;list-style:none;display:flex;align-items:center;gap:8px;padding:2px 0">' +
               '<span class="mono" style="color:var(--ac);font-size:14px;font-weight:600">v' + (log.version || log.ver) + '</span>' +
               badge +
               '<span style="margin-left:auto;color:var(--t3);font-size:11px">' + (log.created_at || "") + '</span>' +
               '<span style="color:var(--t3);font-size:11px">点击展开</span>' +
             '</summary>' +
             '<div style="margin-top:8px;font-size:12.5px;color:var(--t2);line-height:1.7;white-space:pre-wrap">' + (log.changelog || "（暂无说明）") + '</div>';

           el.querySelector("summary").addEventListener("click", function(e) {
             e.preventDefault();
             var details = this.closest("details");
             if (details.hasAttribute("open")) {
               details.removeAttribute("open");
             } else {
               details.setAttribute("open", "");
             }
           });

           container.appendChild(el);
         });

         state.page++;
         state.hasMore = data.logs.length >= 10;
         updatePager();
       })
       .catch(function() {
         loading.remove();
         state.loading = false;
         container.innerHTML = '<div class="text-center text-muted" style="padding:24px;font-size:13px">加载失败，请重试</div>';
       });
   }

   function updatePager() {
     var pager = document.getElementById("changelogPager");
     if (!pager) return;
     pager.innerHTML = "";
     if (state.hasMore) {
       var btn = document.createElement("button");
       btn.className = "btn sm";
       btn.textContent = "加载更多";
       btn.onclick = loadChangelog;
       pager.appendChild(btn);
     } else if (state.total > 0) {
       var noMore = document.createElement("span");
       noMore.style.cssText = "font-size:12px;color:var(--t3)";
       noMore.textContent = "—— 已加载全部 " + state.total + " 条 ——";
       pager.appendChild(noMore);
     }
   }
 }
