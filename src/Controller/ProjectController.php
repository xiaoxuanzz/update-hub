<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\Database;

class ProjectController
{
    /** GET /api/projects — 列表（可按文件夹筛选） */
    public static function index(): void
    {
        Auth::guard();
        $parentId = $_GET['parent_id'] ?? null;
        $pdo = Database::pdo();

        if ($parentId === '' || $parentId === null) {
            $rows = $pdo->query("
                SELECT p.*,
                  (SELECT COUNT(*) FROM versions WHERE project_id=p.id) AS vcount,
                  (SELECT COUNT(*) FROM downloads WHERE project_id=p.id) AS dcount,
                  (SELECT version FROM versions WHERE project_id=p.id AND is_live=1 LIMIT 1) AS live_ver
                FROM projects p WHERE p.parent_id IS NULL
                ORDER BY p.is_folder DESC, p.name ASC
            ")->fetchAll();
        } else {
            $stmt = $pdo->prepare("
                SELECT p.*,
                  (SELECT COUNT(*) FROM versions WHERE project_id=p.id) AS vcount,
                  (SELECT COUNT(*) FROM downloads WHERE project_id=p.id) AS dcount,
                  (SELECT version FROM versions WHERE project_id=p.id AND is_live=1 LIMIT 1) AS live_ver
                FROM projects p WHERE p.parent_id=?
                ORDER BY p.is_folder DESC, p.name ASC
            ");
            $stmt->execute([$parentId]);
            $rows = $stmt->fetchAll();
        }
        self::json(200, $rows);
    }

    /** POST /api/projects — 创建项目（不需要先进文件夹） */
    public static function create(): void
    {
        Auth::guard();
        $b = self::body();
        $name = trim($b['name'] ?? '');
        $slug = trim($b['slug'] ?? '');
        $desc = trim($b['description'] ?? '');
        $parentId = $b['parent_id'] ?: null;

        if ($name === '' || $slug === '') {
            self::json(400, ['error' => '名称和标识必填']);
            return;
        }
        if (!preg_match('/^[a-zA-Z0-9_-]{2,32}$/', $slug)) {
            self::json(400, ['error' => '标识仅允许字母数字_-，2-32位']);
            return;
        }

        try {
            Database::pdo()->prepare(
                'INSERT INTO projects(name, slug, description, parent_id, is_folder) VALUES(?,?,?,?,0)'
            )->execute([$name, $slug, $desc, $parentId]);
            self::json(200, ['ok' => true, 'id' => (int)Database::pdo()->lastInsertId()]);
        } catch (\PDOException $e) {
            self::json(409, ['error' => '标识已存在']);
        }
    }



    /** POST /api/folders — 创建文件夹 */
    public static function createFolder(): void
    {
        Auth::guard();
        $b = self::body();
        $name = trim($b['name'] ?? '');
        $parentId = $b['parent_id'] ?? null;

        if ($name === '') {
            self::json(400, ['error' => 'Folder name required']);
            return;
        }
        $slug = 'folder_' . time() . '_' . mt_rand(100, 999);
        Database::pdo()->prepare(
            'INSERT INTO projects(name, slug, is_folder, parent_id) VALUES(?,?,1,?)'
        )->execute([$name, $slug, $parentId]);
        self::json(200, ['ok' => true, 'id' => (int)Database::pdo()->lastInsertId()]);
    }

    /** POST /api/projects/{id}/rename — 重命名 */
    public static function rename(string $id): void
    {
        Auth::guard();
        $b = self::body();
        $name = trim($b['name'] ?? '');
        if ($name === '') { self::json(400, ['error' => 'Name required']); return; }

        Database::pdo()->prepare('UPDATE projects SET name=? WHERE id=?')->execute([$name, $id]);
        self::json(200, ['ok' => true]);
    }

    /** POST /api/projects/{id}/move — 移动到文件夹 */
    public static function move(string $id): void
    {
        Auth::guard();
        $b = self::body();
        $targetFolder = $b['parent_id'] ?? null;
        // Prevent moving folder into itself
        if ($targetFolder && (int)$targetFolder === (int)$id) {
            self::json(400, ['error' => 'Cannot move into itself']); return;
        }
        Database::pdo()->prepare('UPDATE projects SET parent_id=? WHERE id=?')
            ->execute([$targetFolder ?: null, $id]);
        self::json(200, ['ok' => true]);
    }

    /** POST /api/projects/{id}/edit */
    public static function update(string $id): void
    {
        Auth::guard();
        $b = self::body();
        $name = trim($b['name'] ?? '');
        $desc = trim($b['description'] ?? '');
        if ($name === '') { self::json(400, ['error' => 'Name required']); return; }
        Database::pdo()->prepare('UPDATE projects SET name=?,description=? WHERE id=?')
            ->execute([$name, $desc, $id]);
        self::json(200, ['ok' => true]);
    }

    /** POST /api/projects/{id}/delete — 删除（含子项递归） */
    public static function destroy(string $id): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        self::deleteRecursive($pdo, (int)$id);
        self::json(200, ['ok' => true]);
    }

    private static function deleteRecursive(\PDO $pdo, int $id): void
    {
        // Delete children first
        $children = $pdo->prepare('SELECT id FROM projects WHERE parent_id=?');
        $children->execute([$id]);
        foreach ($children->fetchAll() as $c) {
            self::deleteRecursive($pdo, (int)$c['id']);
        }
        // Delete version files
        $vers = $pdo->prepare('SELECT filepath FROM versions WHERE project_id=?');
        $vers->execute([$id]);
        foreach ($vers->fetchAll() as $v) @unlink($v['filepath']);
        @rmdir($GLOBALS['config']['upload_dir'] . '/' . $id);
        $pdo->prepare('DELETE FROM projects WHERE id=?')->execute([$id]);
    }

    /** GET /api/projects/{id}/breadcrumb — 获取面包屑路径 */
    public static function breadcrumb(string $id): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $path = [];
        $current = (int)$id;
        while ($current) {
            $stmt = $pdo->prepare('SELECT id, name, parent_id FROM projects WHERE id=?');
            $stmt->execute([$current]);
            $f = $stmt->fetch();
            if (!$f) break;
            array_unshift($path, $f);
            $current = $f['parent_id'] ? (int)$f['parent_id'] : 0;
        }
        self::json(200, $path);
    }

    private static function body(): array
    {
        $r = \UpdateHub\Request::json();
        if (!$r['ok']) {
            self::json(400, ['error' => (string)$r['error']]);
            exit; // 已输出响应，终止，避免调用方再输出一次
        }
        return $r['data'];
    }

    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}
