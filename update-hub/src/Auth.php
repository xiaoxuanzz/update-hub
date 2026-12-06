<?php
namespace UpdateHub;

class Auth
{
    private static ?int $aid = null;
    private static ?string $auser = null;

    public static function check(): bool
    {
        $raw = $_COOKIE['uh_token'] ?? '';
        if ($raw === '') return false;
        $token = self::decrypt($raw);
        if ($token === null) return false;
        $hash = hash('sha256', $token);
        $stmt = Database::pdo()->prepare(
            "SELECT s.*, a.username, a.id AS aid
             FROM sessions s
             JOIN admins a ON a.id = s.admin_id
             WHERE s.token_hash = ? AND s.expires_at > NOW()"
        );
        $stmt->execute([$hash]);
        $s = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$s) return false;
        // IP binding: the cookie must come from the same IP that created it.
        $reqIp  = Net::normalize($_SERVER['REMOTE_ADDR'] ?? '');
        $sessIp = Net::normalize((string)($s['ip'] ?? ''));
        if ($sessIp !== '' && $sessIp !== $reqIp) {
            // IP mismatch — likely a stolen cookie, destroy the session.
            $stmt2 = Database::pdo()->prepare('DELETE FROM sessions WHERE id=?');
            $stmt2->execute([$s['id']]);
            return false;
        }
        self::$aid = (int)$s['aid'];
        self::$auser = $s['username'];
        return true;
    }

    public static function adminId(): ?int
    {
        return self::$aid;
    }

    public static function username(): ?string
    {
        return self::$auser;
    }

    public static function guard(): void
    {
        if (!self::check()) {
            header('Location: /login');
            exit;
        }
    }

    public static function guestOrRedirect(): void
    {
        if (self::check()) {
            header('Location: /dashboard');
            exit;
        }
    }

    public static function hasAdmin(): bool
    {
        return (bool)Database::pdo()->query('SELECT 1 FROM admins LIMIT 1')->fetch();
    }

    public static function createSession(int $adminId): string
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $ttl = $GLOBALS['config']['token_ttl'] ?? 86400;
        $exp = date('Y-m-d H:i:s', time() + $ttl);
        $ip = \UpdateHub\Net::normalize($_SERVER['REMOTE_ADDR'] ?? '');
        $ua = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 512);

        // Drop expired leftovers for this admin before issuing a new one.
        try {
            self::pdo()->prepare('DELETE FROM sessions WHERE expires_at < NOW()')->execute();
        } catch (\Throwable $e) {}

        self::pdo()->prepare(
            'INSERT INTO sessions(admin_id, token_hash, ip, user_agent, expires_at) VALUES(?,?,?,?,?)'
        )->execute([$adminId, $hash, $ip, $ua, $exp]);

        $encrypted = self::encrypt($token);
        setcookie('uh_token', $encrypted, [
            'expires'  => time() + $ttl,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);

        // New privilege level → new CSRF token, and a fresh session id.
        \UpdateHub\Csrf::rotate();
        return $token;
    }

    public static function logout(): void
    {
        $raw = $_COOKIE['uh_token'] ?? '';
        if ($raw) {
            $token = self::decrypt($raw);
            if ($token !== null) {
                self::pdo()->prepare('DELETE FROM sessions WHERE token_hash=?')
                    ->execute([hash('sha256', $token)]);
            }
        }
        setcookie('uh_token', '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Strict',
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        \UpdateHub\Csrf::rotate();
    }

    private static function pdo(): \PDO
    {
        return Database::pdo();
    }

    private static function encryptionKey(): string
    {
        // Use config key if set (and not the placeholder)
        $cfg = $GLOBALS['config']['encryption_key'] ?? '';
        if ($cfg !== '' && $cfg !== 'CHANGE_ME_TO_A_RANDOM_64_CHAR_HEX_STRING') {
            return $cfg;
        }
        // Otherwise auto-generate and persist to data dir
        $keyFile = ($GLOBALS['config']['data_dir'] ?? dirname(__DIR__) . '/data') . '/auth_key';
        if (file_exists($keyFile)) {
            return trim(file_get_contents($keyFile));
        }
        $key = bin2hex(random_bytes(32));
        @file_put_contents($keyFile, $key, LOCK_EX);
        return $key;
    }

    private static function encrypt(string $data): string
    {
        $key = self::encryptionKey();
        $iv = random_bytes(16);
        $enc = openssl_encrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $enc);
    }

    private static function decrypt(string $payload): ?string
    {
        $key = self::encryptionKey();
        $decoded = base64_decode($payload, true);
        if ($decoded === false || strlen($decoded) < 32) return null;
        $iv  = substr($decoded, 0, 16);
        $enc = substr($decoded, 16);
        $res = openssl_decrypt($enc, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $res === false ? null : $res;
    }

    /** Public wrapper used by the password-change flow to keep the current token. */
    public static function decryptPublic(string $payload): ?string
    {
        return self::decrypt($payload);
    }

    /** Public wrapper so tooling (tests/render_check.php) can mint a cookie. */
    public static function encryptPublic(string $data): string
    {
        return self::encrypt($data);
    }
}
