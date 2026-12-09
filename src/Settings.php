<?php
namespace UpdateHub;

/**
 * Central runtime configuration service.
 *
 * Every setting that used to be a constant in config.php and therefore
 * needed a code edit + redeploy can now be read/written from the admin UI and
 * is stored in the `settings` table. config.php values remain the seed /
 * fallback so an existing install keeps working unchanged.
 */
class Settings
{
    /** In-process cache so a single request does not hammer the DB. */
    private static array $cache = [];

    /** Settings keys managed here, with their seed source and validator. */
    public const DEFS = [
        // ── upload policy ───────────────────────────────────────────
        'allowed_exts'   => ['type' => 'list',  'config' => 'allowed_exts'],
        'blocked_exts'   => ['type' => 'list',  'config' => 'blocked_exts'],
        'max_upload_mb'  => ['type' => 'int',   'config' => 'max_upload_mb', 'default' => '0', 'min' => 0, 'max' => 102400],
        'keep_versions'  => ['type' => 'int',   'config' => 'keep_versions', 'default' => '10', 'min' => 1, 'max' => 500],
        'ext_whitelist_strict' => ['type' => 'bool', 'config' => 'ext_whitelist_strict', 'default' => '0'],

        // ── security policy ─────────────────────────────────────────
        'maintenance_mode'    => ['type' => 'bool', 'default' => '0'],
        'attack_guard'        => ['type' => 'bool', 'config' => 'attack_guard', 'default' => '1'],
        'honeypot_enabled'    => ['type' => 'bool', 'config' => 'honeypot_enabled', 'default' => '1'],
        'block_proxy_ua'      => ['type' => 'bool', 'config' => 'block_proxy_ua', 'default' => '1'],
        'trusted_proxies'     => ['type' => 'list', 'config' => 'trusted_proxies'],
        'csrf_enforce'        => ['type' => 'bool', 'config' => 'csrf_enforce', 'default' => '1'],
        'api_enabled'         => ['type' => 'bool', 'default' => '1'],
        'api_allow_query_key' => ['type' => 'bool', 'default' => '0'],
        'api_rate_max'        => ['type' => 'int',  'default' => '120', 'min' => 1, 'max' => 100000],
        'api_rate_window'     => ['type' => 'int',  'default' => '60',  'min' => 1, 'max' => 86400],
        'api_rate_block'      => ['type' => 'int',  'default' => '60',  'min' => 1, 'max' => 86400],
        'login_max'           => ['type' => 'int',  'config' => 'login_limit.max', 'default' => '10', 'min' => 3, 'max' => 200],
        'login_window'        => ['type' => 'int',  'config' => 'login_limit.window', 'default' => '300', 'min' => 10, 'max' => 86400],
        'login_block'         => ['type' => 'int',  'config' => 'login_limit.block', 'default' => '120', 'min' => 10, 'max' => 86400],
        'dl_max'              => ['type' => 'int',  'config' => 'dl_limit.max', 'default' => '60', 'min' => 1, 'max' => 10000],
        'dl_window'           => ['type' => 'int',  'config' => 'dl_limit.window', 'default' => '60', 'min' => 1, 'max' => 86400],
        'dl_block'            => ['type' => 'int',  'config' => 'dl_limit.block', 'default' => '120', 'min' => 1, 'max' => 86400],
        'check_max'           => ['type' => 'int',  'config' => 'check_limit.max', 'default' => '40', 'min' => 1, 'max' => 10000],
        'check_window'        => ['type' => 'int',  'config' => 'check_limit.window', 'default' => '60', 'min' => 1, 'max' => 86400],
        'check_block'         => ['type' => 'int',  'config' => 'check_limit.block', 'default' => '60', 'min' => 1, 'max' => 86400],
        'access_max'          => ['type' => 'int',  'config' => 'access_limit.max', 'default' => '60', 'min' => 1, 'max' => 10000],
        'access_window'       => ['type' => 'int',  'config' => 'access_limit.window', 'default' => '60', 'min' => 1, 'max' => 86400],
        'access_block'        => ['type' => 'int',  'config' => 'access_limit.block', 'default' => '120', 'min' => 1, 'max' => 86400],
        'auto_ban_threshold'  => ['type' => 'int',  'config' => 'auto_ban_threshold', 'default' => '3', 'min' => 1, 'max' => 100],
        'auto_ban_hours'      => ['type' => 'int',  'config' => 'auto_ban_hours', 'default' => '24', 'min' => 0, 'max' => 8760],
        'attack_lock_threshold' => ['type' => 'int', 'config' => 'attack_lock_threshold', 'default' => '20', 'min' => 1, 'max' => 100000],
    ];

    // ── read ────────────────────────────────────────────────────────

    /** Raw string value, seeded from config.php on first read. */
    public static function get(string $key, ?string $default = null): string
    {
        if (array_key_exists($key, self::$cache)) return self::$cache[$key];

        $seed = $default !== null ? $default : self::seedValue($key);
        try {
            $stmt = Database::pdo()->prepare("SELECT `value` FROM `settings` WHERE `key`=?");
            $stmt->execute([$key]);
            $row = $stmt->fetch();
            $val = $row ? (string)$row['value'] : $seed;
        } catch (\Throwable $e) {
            $val = $seed;
        }
        self::$cache[$key] = $val;
        return $val;
    }

    public static function getInt(string $key, ?int $default = null): int
    {
        $d = $default !== null ? (string)$default : null;
        return (int)self::get($key, $d);
    }

    public static function getBool(string $key, ?bool $default = null): bool
    {
        $d = $default === null ? null : ($default ? '1' : '0');
        $v = strtolower(trim(self::get($key, $d)));
        return in_array($v, ['1', 'true', 'on', 'yes'], true);
    }

    /** @return string[] */
    public static function getList(string $key, array $default = []): array
    {
        $raw = self::get($key, implode(',', $default));
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $item) {
            $item = strtolower(trim($item));
            $item = ltrim($item, '.');
            if ($item !== '') $out[] = $item;
        }
        return array_values(array_unique($out));
    }

    public static function set(string $key, string $value): void
    {
        Database::setSetting($key, $value);
        self::$cache[$key] = $value;
    }

    /** Drop the cache (after a bulk update, or for tests). */
    public static function flush(): void
    {
        self::$cache = [];
    }

    // ── seeding from config.php ────────────────────────────────────

    /**
     * Resolve the config.php seed for a key. Supports dotted paths such as
     * "login_limit.max" and list keys that config.php stores as arrays.
     */
    private static function seedValue(string $key): string
    {
        $def = self::DEFS[$key] ?? null;
        $path = $def['config'] ?? $key;
        $value = self::configPath($path);

        if ($value === null) {
            return (string)($def['default'] ?? '');
        }
        if (is_array($value)) {
            return implode(',', array_map('strval', $value));
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return (string)$value;
    }

    private static function configPath(string $path)
    {
        $cfg = $GLOBALS['config'] ?? [];
        $cur = $cfg;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) return null;
            $cur = $cur[$seg];
        }
        return $cur;
    }

    // ── validation / coercion ──────────────────────────────────────

    /**
     * Coerce + validate a raw admin input for $key.
     * @return array{ok:bool,value?:string,error?:string}
     */
    public static function normalize(string $key, $raw): array
    {
        $def = self::DEFS[$key] ?? ['type' => 'string'];

        switch ($def['type']) {
            case 'bool':
                $v = is_bool($raw) ? $raw
                    : in_array(strtolower(trim((string)$raw)), ['1', 'true', 'on', 'yes'], true);
                return ['ok' => true, 'value' => $v ? '1' : '0'];

            case 'int':
                if (!is_numeric($raw)) return ['ok' => false, 'error' => "$key 必须是数字"];
                $n = (int)$raw;
                $min = $def['min'] ?? PHP_INT_MIN;
                $max = $def['max'] ?? PHP_INT_MAX;
                if ($n < $min || $n > $max) {
                    return ['ok' => false, 'error' => "$key 须在 $min ~ $max 之间"];
                }
                return ['ok' => true, 'value' => (string)$n];

            case 'list':
                $items = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw);
                $out = [];
                foreach ($items ?: [] as $item) {
                    $item = strtolower(trim((string)$item));
                    $item = ltrim($item, '.');
                    if ($item === '') continue;
                    if (!preg_match('/^[a-z0-9]{1,16}$/', $item)) {
                        return ['ok' => false, 'error' => "非法扩名：$item（仅字母数字，1-16 位）"];
                    }
                    $out[] = $item;
                }
                return ['ok' => true, 'value' => implode(',', array_values(array_unique($out)))];

            default:
                return ['ok' => true, 'value' => (string)$raw];
        }
    }

    // ── upload policy specifics ────────────────────────────────────

    /**
     * Effective extension policy.
     * @return array{allowed:string[],blocked:string[],maxBytes:int,strict:bool,keep:int}
     */
    public static function uploadPolicy(): array
    {
        $allowed = self::getList('allowed_exts', (array)($GLOBALS['config']['allowed_exts'] ?? []));
        $blocked = self::getList('blocked_exts', [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht',
            'cgi', 'pl', 'py', 'jsp', 'jspx', 'asp', 'aspx', 'ashx', 'asmx', 'cer',
            'swf', 'htaccess', 'htpasswd', 'ini', 'sh', 'bat', 'cmd', 'exe', 'dll', 'so',
        ]);

        // Hard floor: these can never be allowed, no matter what the UI stores.
        $alwaysBlocked = ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'pht',
            'htaccess', 'htpasswd'];
        $blocked = array_values(array_unique(array_merge($blocked, $alwaysBlocked)));
        $allowed = array_values(array_diff($allowed, $blocked));

        $mb = self::getInt('max_upload_mb');
        return [
            'allowed'  => $allowed,
            'blocked'  => $blocked,
            'maxBytes' => $mb > 0 ? $mb * 1024 * 1024 : 0,
            'strict'   => self::getBool('ext_whitelist_strict'),
            'keep'     => max(1, self::getInt('keep_versions')),
        ];
    }

    /**
     * Decide whether an extension may be uploaded.
     * @return array{ok:bool,reason?:string}
     */
    public static function checkExtension(string $ext): array
    {
        $ext = strtolower(ltrim(trim($ext), '.'));
        $pol = self::uploadPolicy();

        if ($ext === '') {
            return ['ok' => false, 'reason' => '文件缺少扩展名'];
        }
        if (in_array($ext, $pol['blocked'], true)) {
            return ['ok' => false, 'reason' => "禁止上传 .$ext 类型的文件"];
        }
        if (in_array($ext, $pol['allowed'], true)) {
            return ['ok' => true];
        }
        // Not in allow-list and not explicitly blocked: strict mode rejects.
        if ($pol['strict']) {
            return ['ok' => false, 'reason' => '仅支持: ' . implode(', ', $pol['allowed'])];
        }
        return ['ok' => false, 'reason' => '仅支持: ' . implode(', ', $pol['allowed'])];
    }

    /** Rate-limit config for a named bucket. */
    public static function limit(string $name): array
    {
        return [
            'max'    => max(1, self::getInt($name . '_max', 30)),
            'window' => max(1, self::getInt($name . '_window', 60)),
            'block'  => max(1, self::getInt($name . '_block', 120)),
        ];
    }

    /** Everything the settings page needs, as a flat map. */
    public static function snapshot(): array
    {
        $out = [];
        foreach (self::DEFS as $key => $def) {
            $out[$key] = self::get($key);
        }
        $out['allowed_exts'] = implode(',', self::uploadPolicy()['allowed']);
        $out['blocked_exts'] = implode(',', self::uploadPolicy()['blocked']);
        return $out;
    }
}
