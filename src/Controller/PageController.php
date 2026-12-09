<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\Database;

class PageController
{
    private static function view(string $name, array $data = []): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require $GLOBALS['config']['views_dir'] . '/' . $name . '.php';
        return ob_get_clean();
    }

    private static function layout(string $title, string $content, bool $auth = false, string $page = ''): void
    {
        require $GLOBALS['config']['views_dir'] . '/layout.php';
    }

    public static function index(): void
    {
        if (!Auth::hasAdmin()) { header('Location: /setup'); }
        elseif (Auth::check()) { header('Location: /dashboard'); }
        else { header('Location: /login'); }
        exit;
    }

    public static function setup(): void
    {
        if (Auth::hasAdmin()) { header('Location: /'); exit; }
        self::layout('初始化', self::view('setup'));
    }

    public static function login(): void
    {
        Auth::guestOrRedirect();
        self::layout('登录', self::view('login'));
    }

    public static function dashboard(): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $folderId = $_GET['folder'] ?? null;

        // Validate folder
        $currentFolder = null;
        if ($folderId) {
            $stmt = $pdo->prepare('SELECT * FROM projects WHERE id=? AND is_folder=1');
            $stmt->execute([$folderId]);
            $currentFolder = $stmt->fetch();
            if (!$currentFolder) { header('Location: /dashboard'); exit; }
        }

        // Breadcrumb
        $breadcrumb = [];
        if ($currentFolder) {
            $cur = (int)$folderId;
            while ($cur) {
                $s = $pdo->prepare('SELECT id, name, parent_id FROM projects WHERE id=?');
                $s->execute([$cur]);
                $f = $s->fetch();
                if (!$f) break;
                array_unshift($breadcrumb, $f);
                $cur = $f['parent_id'] ? (int)$f['parent_id'] : 0;
            }
        }

        // Items
        if ($folderId) {
            $stmt = $pdo->prepare("
                SELECT p.*,
                  (SELECT COUNT(*) FROM versions WHERE project_id=p.id) AS vcount,
                  (SELECT COUNT(*) FROM downloads WHERE project_id=p.id) AS dcount,
                  (SELECT version FROM versions WHERE project_id=p.id AND is_live=1 LIMIT 1) AS live_ver
                FROM projects p WHERE p.parent_id=?
                ORDER BY p.is_folder DESC, p.name ASC
            ");
            $stmt->execute([$folderId]);
        } else {
            $stmt = $pdo->query("
                SELECT p.*,
                  (SELECT COUNT(*) FROM versions WHERE project_id=p.id) AS vcount,
                  (SELECT COUNT(*) FROM downloads WHERE project_id=p.id) AS dcount,
                  (SELECT version FROM versions WHERE project_id=p.id AND is_live=1 LIMIT 1) AS live_ver
                FROM projects p WHERE p.parent_id IS NULL
                ORDER BY p.is_folder DESC, p.name ASC
            ");
        }
        $items = $stmt->fetchAll();

        self::layout('项目管理', self::view('dashboard', compact('items', 'currentFolder', 'breadcrumb')), true, 'dashboard');
    }

    public static function projectDetail(string $id): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $project = $pdo->prepare('SELECT * FROM projects WHERE id=? AND is_folder=0');
        $project->execute([$id]);
        $project = $project->fetch();
        if (!$project) { header('Location: /dashboard'); exit; }

        $versions = $pdo->prepare('SELECT * FROM versions WHERE project_id=? ORDER BY created_at DESC');
        $versions->execute([$id]);
        $versions = $versions->fetchAll();

        // Breadcrumb for project
        $breadcrumb = [];
        $cur = $project['parent_id'] ? (int)$project['parent_id'] : 0;
        while ($cur) {
            $s = $pdo->prepare('SELECT id, name, parent_id FROM projects WHERE id=?');
            $s->execute([$cur]);
            $f = $s->fetch();
            if (!$f) break;
            array_unshift($breadcrumb, $f);
            $cur = $f['parent_id'] ? (int)$f['parent_id'] : 0;
        }

        self::layout($project['name'], self::view('project_detail', compact('project', 'versions', 'breadcrumb')), true, 'dashboard');
    }

    public static function changelogPage(string $slug): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $p = $pdo->prepare('SELECT id, name, slug, description FROM projects WHERE slug=? AND is_folder=0');
        $p->execute([$slug]);
        $project = $p->fetch();
        if (!$project) { header('Location: /dashboard'); exit; }

        $versions = $pdo->prepare('SELECT * FROM versions WHERE project_id=? ORDER BY created_at DESC');
        $versions->execute([$project['id']]);
        $versions = $versions->fetchAll();

        self::layout($project['name'] . ' - 更新日志', self::view('changelog_page', compact('project', 'versions')), true, 'logs');
    }

    public static function logs(): void
    {
        Auth::guard();
        self::layout('下载日志', self::view('logs'), true, 'logs');
    }

    public static function security(): void
    {
        Auth::guard();
        self::layout('安全中心', self::view('security'), true, 'security');
    }

    public static function settings(): void
    {
        Auth::guard();
        $projects = Database::pdo()->query(
            "SELECT id, name, slug, is_enabled, is_folder FROM projects WHERE is_folder=0 ORDER BY name ASC"
        )->fetchAll();
        $maintenance = \UpdateHub\Settings::get('maintenance_mode');
        $exts   = \UpdateHub\Settings::uploadPolicy();
        $limits = [
            'login'  => \UpdateHub\Settings::limit('login'),
            'dl'     => \UpdateHub\Settings::limit('dl'),
            'check'  => \UpdateHub\Settings::limit('check'),
            'access' => \UpdateHub\Settings::limit('access'),
        ];
        $flags  = [
            'attack_guard'       => \UpdateHub\Settings::getBool('attack_guard', true),
            'honeypot_enabled'   => \UpdateHub\Settings::getBool('honeypot_enabled', true),
            'block_proxy_ua'     => \UpdateHub\Settings::getBool('block_proxy_ua', true),
            'csrf_enforce'       => \UpdateHub\Settings::getBool('csrf_enforce', true),
            'ext_whitelist_strict' => $exts['strict'],
        ];
        $ints = [
            'max_upload_mb'         => \UpdateHub\Settings::getInt('max_upload_mb', 0),
            'keep_versions'         => \UpdateHub\Settings::getInt('keep_versions', 10),
            'auto_ban_threshold'    => \UpdateHub\Settings::getInt('auto_ban_threshold', 3),
            'auto_ban_hours'        => \UpdateHub\Settings::getInt('auto_ban_hours', 24),
            'attack_lock_threshold' => \UpdateHub\Settings::getInt('attack_lock_threshold', 20),
        ];
        $trustedProxies = implode(',', \UpdateHub\Settings::getList('trusted_proxies', []));

        self::layout('系统设置', self::view('settings', compact(
            'projects', 'maintenance', 'exts', 'limits', 'flags', 'ints', 'trustedProxies'
        )), true, 'settings');
    }

    public static function apiConsole(): void
    {
        Auth::guard();
        $scopes = \UpdateHub\ApiKey::SCOPES;
        $keys   = \UpdateHub\ApiKey::all();
        $logs   = \UpdateHub\ApiKey::recentLogs(60);
        $apiEnabled = \UpdateHub\Settings::getBool('api_enabled', true);
        self::layout('API 接口', self::view('api', compact('scopes', 'keys', 'logs', 'apiEnabled')), true, 'api');
    }

    public static function whitelist(): void
    {
        Auth::guard();
        self::layout('白名单', self::view('whitelist'), true, 'whitelist');
    }
}
