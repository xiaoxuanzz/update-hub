<?php
namespace UpdateHub\Controller;

use UpdateHub\Auth;
use UpdateHub\Database;
use UpdateHub\Settings;

class VersionController
{
    /** GET /api/projects/{id}/versions */
    public static function index(string $pid): void
    {
        Auth::guard();
        $rows = Database::pdo()->prepare(
            'SELECT id,version,filename,filepath,filesize,changelog,is_live,created_at
             FROM versions WHERE project_id=? ORDER BY created_at DESC'
        );
        $rows->execute([$pid]);
        self::json(200, $rows->fetchAll());
    }

    /** POST /api/projects/{id}/upload */
    public static function upload(string $pid): void
    {
        try {
            Auth::guard();
            @ini_set('upload_max_filesize', '0');
            @ini_set('post_max_size', '0');

            if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                $errMsg = '上传失败';
                if (isset($_FILES['file'])) {
                    $code = $_FILES['file']['error'];
                    $errMap = [1=>'文件超过php.ini限制',2=>'文件超过表单限制',3=>'文件部分上传',4=>'没有选择文件',6=>'临时目录缺失',7=>'写入磁盘失败',8=>'PHP扩展中断'];
                    $errMsg = $errMap[$code] ?? ('上传错误码: '.$code);
                }
                self::json(400, ['error' => $errMsg]);
                return;
            }

            $version = trim($_POST['version'] ?? '');
            if ($version === '') {
                self::json(400, ['error' => '版本号必填']);
                return;
            }
            if (mb_strlen($version) > 64) {
                self::json(400, ['error' => '版本号最长 64 字符']);
                return;
            }

            $changelog = trim($_POST['changelog'] ?? '');
            if (mb_strlen($changelog) > 20000) {
                self::json(400, ['error' => '更新日志过长']);
                return;
            }

            $file = $_FILES['file'];
            $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            // ── 后台可管理的后缀策略 ──────────────────────────────
            $check = Settings::checkExtension($ext);
            if (!$check['ok']) {
                Database::audit('upload_reject', $ext, ['reason' => $check['reason'] ?? '', 'name' => $file['name']]);
                self::json(400, ['error' => $check['reason'] ?? '不支持的文件类型']);
                return;
            }

            $policy = Settings::uploadPolicy();
            if ($policy['maxBytes'] > 0 && $file['size'] > $policy['maxBytes']) {
                self::json(413, ['error' => '文件超过上限 ' . round($policy['maxBytes'] / 1048576, 1) . ' MB']);
                return;
            }

            // 双扩展名 / 伪装文件：真实 MIME 不能是脚本相关
            if (!self::mimeLooksSafe($file['tmp_name'])) {
                Database::audit('upload_reject', $ext, ['reason' => 'MIME 不匹配', 'name' => $file['name']]);
                self::json(400, ['error' => '文件内容与类型不符，已拒绝']);
                return;
            }

            $uploadDir = self::resolveUploadDir();
            if ($uploadDir === null) {
                self::json(500, ['error' => '找不到可写的上传目录，请检查 public/uploads 权限']);
                return;
            }

            $safe = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $file['name']);
            $dest = $uploadDir . DIRECTORY_SEPARATOR . $safe;

            if (!move_uploaded_file($file['tmp_name'], $dest)) {
                self::json(500, ['error' => '文件保存失败，目标目录: ' . $uploadDir]);
                return;
            }
            @chmod($dest, 0644);

            $pdo = Database::pdo();
            $pdo->prepare(
                'INSERT INTO versions(project_id,version,filename,filepath,filesize,changelog) VALUES(?,?,?,?,?,?)'
            )->execute([$pid, $version, $file['name'], $dest, $file['size'], $changelog]);
            $newId = (int)$pdo->lastInsertId();

            self::cleanOld($pdo, (int)$pid);
            Database::audit('version_upload', $pid, [
                'version' => $version, 'name' => $file['name'], 'size' => $file['size'],
            ]);
            self::json(200, ['ok' => true, 'id' => $newId]);
        } catch (\PDOException $e) {
            self::json(500, ['error' => '数据库错误']);
        } catch (\Throwable $e) {
            self::json(500, ['error' => '服务器内部错误']);
        }
    }

    /** POST /api/projects/{pid}/versions/{vid}/push */
    public static function push(string $pid, string $vid): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $ok = $pdo->prepare('SELECT 1 FROM versions WHERE id=? AND project_id=?');
        $ok->execute([$vid, $pid]);
        if (!$ok->fetch()) { self::json(404, ['error' => '版本不存在']); return; }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE versions SET is_live=0 WHERE project_id=?')->execute([$pid]);
            $pdo->prepare('UPDATE versions SET is_live=1 WHERE id=? AND project_id=?')->execute([$vid, $pid]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            self::json(500, ['error' => '推送失败']);
            return;
        }
        Database::audit('version_push', $pid, ['version_id' => $vid]);
        self::json(200, ['ok' => true]);
    }

    /** POST /api/projects/{pid}/versions/{vid}/unpush */
    public static function unpush(string $pid, string $vid): void
    {
        Auth::guard();
        Database::pdo()->prepare('UPDATE versions SET is_live=0 WHERE id=? AND project_id=?')
            ->execute([$vid, $pid]);
        Database::audit('version_unpush', $pid, ['version_id' => $vid]);
        self::json(200, ['ok' => true]);
    }

    /** POST /api/projects/{pid}/versions/{vid}/delete */
    public static function destroy(string $pid, string $vid): void
    {
        Auth::guard();
        $pdo = Database::pdo();
        $v = $pdo->prepare('SELECT filepath, filename, version FROM versions WHERE id=? AND project_id=?');
        $v->execute([$vid, $pid]);
        $v = $v->fetch();
        if (!$v) { self::json(404, ['error' => '版本不存在']); return; }

        if ($v['filepath'] && file_exists($v['filepath'])) {
            @unlink($v['filepath']);
        }
        $pdo->prepare('DELETE FROM versions WHERE id=? AND project_id=?')->execute([$vid, $pid]);
        Database::audit('version_delete', $pid, ['version_id' => $vid, 'version' => $v['version']]);
        self::json(200, ['ok' => true]);
    }

    // ── helpers ────────────────────────────────────────────────────

    private static function cleanOld(\PDO $pdo, int $pid): void
    {
        $keepCount = max(1, Settings::uploadPolicy()['keep']);
        $stmt = $pdo->prepare(
            'SELECT id, filepath FROM versions WHERE project_id=? ORDER BY created_at DESC'
        );
        $stmt->execute([$pid]);
        $rows = $stmt->fetchAll();

        foreach (array_slice($rows, $keepCount) as $old) {
            if (!empty($old['filepath']) && file_exists($old['filepath'])) @unlink($old['filepath']);
            $pdo->prepare('DELETE FROM versions WHERE id=?')->execute([$old['id']]);
        }
    }

    /** Pick the first writable upload directory, creating it if needed. */
    private static function resolveUploadDir(): ?string
    {
        $candidates = [$GLOBALS['config']['upload_dir'] ?? ''];
        $candidates[] = ($GLOBALS['config']['data_dir'] ?? dirname(__DIR__, 2) . '/data') . '/uploads';

        foreach ($candidates as $dir) {
            if ($dir === '') continue;
            if (is_dir($dir) && is_writable($dir)) return $dir;
            if (!is_dir($dir) && @mkdir($dir, 0755, true) && is_writable($dir)) return $dir;
        }
        return null;
    }

    /**
     * Reject obviously executable payloads. Archives are fine (that is the
     * product), but a .php sent with a .zip extension must not land in a
     * web-servable directory.
     */
    private static function mimeLooksSafe(string $tmp): bool
    {
        if (!is_file($tmp)) return false;
        if (!class_exists('\finfo')) return true; // finfo missing — extension policy already applied
        $fi = new \finfo(FILEINFO_MIME_TYPE);
        $mime = @$fi->file($tmp) ?: '';
        $bad = [
            'text/x-php', 'application/x-php', 'text/x-httpd-php',
            'application/x-httpd-php', 'text/html', 'application/x-sh',
        ];
        return !in_array($mime, $bad, true);
    }

    private static function json(int $code, $data): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    }
}
