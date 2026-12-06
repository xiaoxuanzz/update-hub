<?php
$rows = \UpdateHub\Database::pdo()->query("
    SELECT d.*, p.name AS pname, p.slug, v.version AS ver
    FROM downloads d
    LEFT JOIN projects p ON d.project_id=p.id
    LEFT JOIN versions v ON d.version_id=v.id
    ORDER BY d.created_at DESC LIMIT 200
")->fetchAll(PDO::FETCH_ASSOC);

function dispVer(array $r): string
{
    if (!empty($r['version_text'])) return $r['version_text'];
    return $r['ver'] ?? '-';
}

function shortUA(string $ua): string
{
    $ua = trim($ua);
    if ($ua === '' || $ua === '-') return '-';

    // OS
    $os = '';
    if (preg_match('/Windows NT 10/', $ua))        $os = 'Win10';
    elseif (preg_match('/Windows NT 6.3/', $ua))   $os = 'Win8.1';
    elseif (preg_match('/Windows NT 6.1/', $ua))   $os = 'Win7';
    elseif (preg_match('/Windows/', $ua))           $os = 'Windows';
    elseif (preg_match('/Mac OS X ([0-9_]+)/', $ua, $m)) $os = 'macOS ' . str_replace('_', '.', $m[1]);
    elseif (preg_match('/Linux/', $ua))             $os = 'Linux';
    elseif (preg_match('/Android ([0-9.]+)/', $ua, $m))  $os = 'Android ' . $m[1];
    elseif (preg_match('/iPhone|iPad/', $ua))       $os = 'iOS';

    // Browser
    $br = '';
    if (preg_match('/Edg\/([0-9.]+)/', $ua, $m))        $br = 'Edge ' . explode('.', $m[1])[0];
    elseif (preg_match('/OPR\/([0-9.]+)/', $ua, $m))    $br = 'Opera ' . explode('.', $m[1])[0];
    elseif (preg_match('/Chrome\/([0-9.]+)/', $ua, $m))  $br = 'Chrome ' . explode('.', $m[1])[0];
    elseif (preg_match('/Firefox\/([0-9.]+)/', $ua, $m)) $br = 'Firefox ' . explode('.', $m[1])[0];
    elseif (preg_match('/Safari\/([0-9.]+)/', $ua) && !preg_match('/Chrome/', $ua)) $br = 'Safari';
    elseif (preg_match('/curl/', $ua))                    $br = 'curl';
    elseif (preg_match('/wget/', $ua))                    $br = 'wget';
    elseif (preg_match('/Python/', $ua))                  $br = 'Python';
    elseif (preg_match('/Go-http/', $ua))                 $br = 'Go';

    if ($os && $br) return $os . ' / ' . $br;
    if ($br) return $br;
    if ($os) return $os;
    return mb_substr($ua, 0, 30) . '...';
}
?>

<div class="toolbar">
  <span class="text-muted text-sm">最近 200 条下载记录</span>
  <a href="/logs" class="btn">刷新</a>
</div>
<div class="table-wrap">
  <table>
    <thead><tr><th>时间</th><th>项目</th><th>版本</th><th>IP / 地区</th><th>来源</th><th>客户端</th></tr></thead>
    <tbody>
    <?php if (empty($rows)): ?>
      <tr><td colspan="6" class="text-center text-muted" style="padding:40px">暂无下载记录</td></tr>
    <?php else: foreach ($rows as $l): ?>
      <?php $risk = ($l['is_crawler'] ?? 0) ? '1' : ''; ?>
      <tr<?= $risk ? ' class="risk"' : '' ?>>
        <td class="text-muted text-sm mono"><?= htmlspecialchars($l['created_at']) ?></td>
        <td><?= htmlspecialchars($l['pname'] ?? '-') ?> <span class="text-muted text-sm">/<?= htmlspecialchars($l['slug'] ?? '') ?></span></td>
        <td class="mono"><?= htmlspecialchars(dispVer($l)) ?></td>
        <td class="mono text-sm">
          <?= htmlspecialchars($l['ip'] ?? '-') ?>
          <?php if (!empty($l['country'])): ?>
            <span class="tag"><?= htmlspecialchars($l['country']) ?></span>
          <?php endif; ?>
          <?php if ($risk): ?>
            <span class="tag tag-risk">爬虫</span>
          <?php endif; ?>
        </td>
        <td class="text-sm" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= htmlspecialchars($l['referer'] ?? '') ?>">
          <?= htmlspecialchars($l['referer'] ? (mb_strlen($l['referer']) > 40 ? mb_substr($l['referer'], 0, 40) . '...' : $l['referer']) : '-') ?>
        </td>
        <td class="text-muted text-sm" title="<?= htmlspecialchars($l['user_agent'] ?? '') ?>"><?= htmlspecialchars(shortUA($l['user_agent'] ?? '')) ?></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
</div>
