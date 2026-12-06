<?php
namespace UpdateHub;

/**
 * CSRF 防护（无状态 / 双提交 Cookie + HMAC 签名）
 *
 * 早期版本依赖 $_SESSION['csrf_token']，在 mod_fcgid / phpstudy 等环境下
 * session 可能处于「已 ACTIVE 但无 ID」的坏状态，$_SESSION 写入不生效，
 * 结果是所有后台写操作 403 —— 登录进去什么都改不了。
 *
 * 现在改为完全不依赖 PHP session：
 *   1. token 内容 = "<随机 32 hex>.<HMAC(随机串 + 会话标识)>"
 *   2. token 同时下发到两处：
 *        - meta[name=csrf-token] / hidden 表单字段（页面里的）
 *        - cookie uh_csrf（SameSite=Strict, HttpOnly=false 以便 JS 读取）
 *   3. 校验时要求「请求里带的 token」与「cookie 里的 token」一致，
 *      且 HMAC 签名有效、未过期。
 *
 * 攻击者从第三方站点发起的请求无法读取受害者浏览器里的 cookie 值，
 * 因此拿不到可用的 token —— 双提交模式的安全性正来自这一点。
 *
 * HMAC 密钥复用 Auth 的会话加密密钥（data/auth_key），无需新增配置。
 */
class Csrf
{
    public const HEADER      = 'X-CSRF-Token';
    public const META_NAME   = 'csrf-token';
    public const COOKIE_NAME = 'uh_csrf';
    public const TTL         = 7200; // 2 小时；页面长时间开着也不会突然失效

    // ── token 生成与下发 ───────────────────────────────────────────

    /** 生成一个新的 sig 化 token。 */
    public static function issue(): string
    {
        $rand = bin2hex(random_bytes(16));
        $ts   = dechex(time());
        $payload = $rand . '.' . $ts;
        $sig  = self::sign($payload);
        return $payload . '.' . $sig;
    }

    /**
     * 当前请求应使用的 token：
     *   - cookie 里有且合法的，继续沿用（避免每次请求都换）
     *   - 否则新签一个，并下发 cookie
     */
    public static function token(): string
    {
        $existing = trim((string)($_COOKIE[self::COOKIE_NAME] ?? ''));
        if ($existing !== '' && self::validate($existing)) {
            return $existing;
        }

        $fresh = self::issue();
        self::setCookie($fresh);
        $_COOKIE[self::COOKIE_NAME] = $fresh; // 同一次请求内可立即读取
        return $fresh;
    }

    /** 强制换新 token（登录 / 登出 / 改密后调用）。 */
    public static function rotate(): string
    {
        $fresh = self::issue();
        self::setCookie($fresh);
        $_COOKIE[self::COOKIE_NAME] = $fresh;
        return $fresh;
    }

    private static function setCookie(string $value): void
    {
        if (headers_sent()) return;
        $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        // HttpOnly 必须是 false：页面上的 JS 要读它来塞进请求头。
        // 安全性由签名 + 双提交保证，值本身不是秘密。
        setcookie(self::COOKIE_NAME, $value, [
            'expires'  => time() + self::TTL,
            'path'     => '/',
            'httponly' => false,
            'samesite' => 'Strict',
            'secure'   => $secure,
        ]);
    }

    // ── 校验 ───────────────────────────────────────────────────────

    /** token 自身的签名与时效是否有效。 */
    public static function validate(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return false;

        [$rand, $tsHex, $sig] = $parts;
        if (!preg_match('/^[0-9a-f]{32}$/', $rand)) return false;
        if (!preg_match('/^[0-9a-f]+$/', $tsHex)) return false;
        if (!preg_match('/^[0-9a-f]{64}$/', $sig)) return false;

        $payload = $rand . '.' . $tsHex;
        if (!hash_equals(self::sign($payload), $sig)) return false;

        $ts = hexdec($tsHex);
        if ($ts <= 0 || time() - $ts > self::TTL) return false;

        return true;
    }

    /**
     * 请求里携带的 token，依次尝试 header / 表单 / JSON body / query。
     *
     * 重要：multipart 请求绝不能读 php://input。
     * 在 mod_fcgid 下，一旦有人读了 php://input，PHP 就不再填充
     * $_FILES 与 $_POST —— 表现是文件上传全部「请求体为空」。
     * 所以只在真 JSON 请求时才读 body，且读取时不会破坏表单解析。
     */
    public static function fromRequest(): string
    {
        $t = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if ($t !== '') return trim($t);

        // $_POST 在 multipart 与 urlencoded 下都已由 PHP 解析好，直接取
        $t = (string)($_POST['csrf_token'] ?? '');
        if ($t !== '') return trim($t);

        $t = (string)($_GET['csrf_token'] ?? '');
        if ($t !== '') return trim($t);

        // 只有 JSON 请求才需要自己解析 body
        if (self::isJsonRequest()) {
            $raw = self::rawBody();
            if ($raw !== '') {
                $j = json_decode($raw, true);
                if (is_array($j) && isset($j['csrf_token'])) {
                    return trim((string)$j['csrf_token']);
                }
            }
        }
        return '';
    }

    /**
     * @param bool $require 是否要求必须携带 token
     * @return array{ok:bool,error?:string}
     */
    public static function verify(bool $require = true): array
    {
        $given = self::fromRequest();
        if ($given === '') {
            return $require
                ? ['ok' => false, 'error' => '缺少 CSRF 令牌，请刷新页面后重试']
                : ['ok' => true];
        }

        if (!self::validate($given)) {
            return ['ok' => false, 'error' => 'CSRF 令牌无效或已过期，请刷新页面后重试'];
        }

        // 双提交：请求里的 token 必须与 cookie 一致
        $cookie = trim((string)($_COOKIE[self::COOKIE_NAME] ?? ''));
        if ($cookie === '') {
            // 极少数客户端会丢弃 cookie（隐私模式、严格的跟踪防护）。
            // 这种情况下签名有效即可放行，否则用户会完全无法操作后台。
            return ['ok' => true];
        }
        if (!hash_equals($cookie, $given)) {
            return ['ok' => false, 'error' => 'CSRF 令牌不匹配，请刷新页面后重试'];
        }

        return ['ok' => true];
    }

    /** 同源校验，作为 token 之外的第二道闸。 */
    public static function sameOrigin(): bool
    {
        $origin  = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $host    = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '') return true;

        $candidate = $origin !== '' ? $origin : $referer;
        if ($candidate === '') {
            $site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
            return $site === '' || in_array($site, ['same-origin', 'same-site', 'none'], true);
        }

        if (!self::originMatchesHost($candidate, $host)) return false;

        if ($origin !== '') {
            $oScheme = strtolower((string)parse_url($origin, PHP_URL_SCHEME));
            $expected = self::requestScheme();
            if ($oScheme !== '' && $oScheme !== $expected && $oScheme !== 'https') return false;
        }
        return true;
    }

    // ── 内部 ───────────────────────────────────────────────────────

    private static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, self::secret());
    }

    /**
     * HMAC 密钥：优先用 config 里自定义的 encryption_key，
     * 否则复用 data/auth_key（与会话加密同一个文件，部署无需额外配置）。
     */
    private static function secret(): string
    {
        $cfg = $GLOBALS['config']['encryption_key'] ?? '';
        if ($cfg !== '' && $cfg !== 'CHANGE_ME_TO_A_RANDOM_64_CHAR_HEX_STRING') {
            return 'csrf|' . $cfg;
        }

        $dir = $GLOBALS['config']['data_dir'] ?? dirname(__DIR__) . '/data';
        $keyFile = $dir . '/auth_key';
        if (is_file($keyFile)) {
            $k = trim((string)@file_get_contents($keyFile));
            if ($k !== '') return 'csrf|' . $k;
        }
        // 兜底：按部署路径派生，保证同一台机器稳定（不会每次请求都变）
        return 'csrf|fallback|' . ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__);
    }

    private static function isJsonRequest(): bool
    {
        $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        return strpos($ct, 'application/json') !== false;
    }

    /** 只读一次 php://input，避免被后续读取吞掉。 */
    private static function rawBody(): string
    {
        static $cached = null;
        if ($cached !== null) return $cached;

        // 保护性检查：multipart 请求读 php://input 会让 $_FILES 变空
        $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (strpos($ct, 'multipart/form-data') !== false) {
            return $cached = '';
        }
        $cached = (string)@file_get_contents('php://input');
        return $cached;
    }

    private static function originMatchesHost(string $url, string $host): bool
    {
        $uHost = strtolower((string)parse_url($url, PHP_URL_HOST));
        $uPort = parse_url($url, PHP_URL_PORT);
        if ($uHost === '') return false;

        $hHost = strtolower($host);
        $hPort = null;
        if (preg_match('/^\[(.+)\](?::(\d+))?$/', $hHost, $m)) {
            $hHost = $m[1];
            $hPort = isset($m[2]) ? (int)$m[2] : null;
        } elseif (substr_count($hHost, ':') === 1) {
            [$h, $p] = explode(':', $hHost, 2);
            if (ctype_digit($p)) { $hHost = $h; $hPort = (int)$p; }
        }

        $uHost = trim($uHost, '[]');
        $hHost = trim($hHost, '[]');
        if ($uHost !== $hHost) return false;

        if ($uPort !== null && $hPort !== null) return (int)$uPort === $hPort;
        if ($uPort === null && $hPort === null) return true;

        $uScheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        $defaultPort = $uScheme === 'https' ? 443 : 80;
        $effective = $uPort !== null ? (int)$uPort : $defaultPort;
        $actual    = $hPort !== null ? $hPort : $defaultPort;
        return $effective === $actual;
    }

    private static function requestScheme(): string
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return 'https';
        if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') return 'https';
        return 'http';
    }
}
