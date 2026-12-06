<?php
namespace UpdateHub;

/**
 * CSRF token issuing + verification.
 *
 * The old code only compared tokens when `$_SESSION['csrf_token']` happened to
 * be set, which meant first-visit logins and every fetch() call without a token
 * silently passed. This class makes the token explicit:
 *   - issue() puts a token in the session and returns it
 *   - verify() compares with hash_equals and can require presence
 *   - the layout injects a <meta name="csrf-token"> and app.js sends the header
 */
class Csrf
{
    public const HEADER = 'X-CSRF-Token';
    public const SESSION_KEY = 'csrf_token';
    public const META_NAME = 'csrf-token';

    public static function bootstrap(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
    }

    /** Current token, creating one if necessary. */
    public static function token(): string
    {
        self::bootstrap();
        if (empty($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::SESSION_KEY];
    }

    /** Rotate the token (called on login / logout). */
    public static function rotate(): string
    {
        self::bootstrap();
        $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        return $_SESSION[self::SESSION_KEY];
    }

    /** Token supplied by the request, from header / form / JSON body / query. */
    public static function fromRequest(): string
    {
        $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($t === '') $t = $_POST['csrf_token'] ?? '';
        if ($t === '' && isset($_SERVER['HTTP_X_CSRF_TOKEN']) === false) {
            // JSON body fallback — read once, rewinding is impossible on php://input
            $raw = file_get_contents('php://input');
            if ($raw !== '' && ($j = json_decode($raw, true)) && is_array($j)) {
                $t = $j['csrf_token'] ?? '';
            }
        }
        if ($t === '') $t = $_GET['csrf_token'] ?? '';
        return is_string($t) ? trim($t) : '';
    }

    /**
     * @param bool $require When true a missing token is a failure too.
     * @return array{ok:bool,error?:string}
     */
    public static function verify(bool $require = true): array
    {
        self::bootstrap();
        $expected = $_SESSION[self::SESSION_KEY] ?? '';
        $given = self::fromRequest();

        if ($expected === '') {
            // No session token exists yet (fresh browser). Nothing to compare —
            // unless the caller insists, in which case we reject (a cross-site
            // POST never carries our cookie-bound session either way).
            return $require
                ? ['ok' => false, 'error' => '会话已失效，请刷新页面后重试']
                : ['ok' => true];
        }
        if ($given === '') {
            return ['ok' => false, 'error' => '缺少 CSRF 令牌'];
        }
        if (!hash_equals($expected, $given)) {
            return ['ok' => false, 'error' => 'CSRF 校验失败，请刷新页面后重试'];
        }
        return ['ok' => true];
    }

    /**
     * Same-origin check used in addition to the token.
     *
     * Compares scheme + host + port, not just host. HTTP_HOST carries the port
     * ("example.com:8080") while parse_url()'s host component never does, so a
     * plain host comparison rejects every deployment that is not on :80/:443
     * — including the default `php -S 127.0.0.1:8000` dev setup.
     */
    public static function sameOrigin(): bool
    {
        $origin  = $_SERVER['HTTP_ORIGIN'] ?? '';
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        $host    = $_SERVER['HTTP_HOST'] ?? '';
        if ($host === '') return true;

        $candidate = $origin !== '' ? $origin : $referer;
        if ($candidate === '') {
            // Some privacy tools strip both headers. Fall back to Sec-Fetch-Site.
            $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
            return $site === '' || in_array($site, ['same-origin', 'same-site', 'none'], true);
        }

        if (!self::originMatchesHost($candidate, $host)) return false;

        // When an Origin header is present its scheme must match ours too,
        // otherwise https://site and http://site would count as one origin.
        if ($origin !== '') {
            $oScheme = strtolower((string)parse_url($origin, PHP_URL_SCHEME));
            $expected = self::requestScheme();
            // Allow the usual proxy/termination cases: an https origin behind a
            // TLS-terminating proxy still arrives over http from the proxy.
            if ($oScheme !== '' && $oScheme !== $expected && $oScheme !== 'https') {
                return false;
            }
        }
        return true;
    }

    /** Compare a full origin/referer URL against HTTP_HOST including port. */
    private static function originMatchesHost(string $url, string $host): bool
    {
        $uHost = strtolower((string)parse_url($url, PHP_URL_HOST));
        $uPort = parse_url($url, PHP_URL_PORT);
        if ($uHost === '') return false;

        // Split HTTP_HOST into host + optional port.
        // Brackets are stripped because parse_url() returns IPv6 hosts without them.
        $hHost = strtolower($host);
        $hPort = null;
        if (preg_match('/^\[(.+)\](?::(\d+))?$/', $hHost, $m)) {          // [::1]:8080
            $hHost = $m[1];
            $hPort = isset($m[2]) ? (int)$m[2] : null;
        } elseif (substr_count($hHost, ':') === 1) {                      // host:port
            [$h, $p] = explode(':', $hHost, 2);
            if (ctype_digit($p)) { $hHost = $h; $hPort = (int)$p; }
        }

        // parse_url() keeps brackets on IPv6 too — normalise both sides.
        $uHost = trim($uHost, '[]');
        $hHost = trim($hHost, '[]');

        if ($uHost !== $hHost) return false;

        // A missing port in the URL means "the default for that scheme".
        if ($uPort !== null && $hPort !== null) return (int)$uPort === $hPort;
        if ($uPort === null && $hPort === null) return true;

        // One side omitted its port: only equivalent when it is the default.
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
