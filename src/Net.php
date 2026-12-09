<?php
namespace UpdateHub;

/**
 * IP / CIDR helpers.
 * All security checks that used to compare raw strings go through here so
 * that a ban / whitelist entry can be a single IP *or* a CIDR block.
 */
class Net
{
    /** Normalise an address: trim spaces, unwrap IPv4-mapped IPv6. */
    public static function normalize(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') return '';
        if (stripos($ip, '::ffff:') === 0) $ip = substr($ip, 7);
        return $ip;
    }

    public static function isValidIp(string $ip): bool
    {
        return $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    public static function isIpv4(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    /** Accepts "1.2.3.4", "10.0.0.0/8", "2001:db8::/32". */
    public static function isValidPattern(string $pattern): bool
    {
        $pattern = trim($pattern);
        if ($pattern === '') return false;
        if (strpos($pattern, '/') === false) return self::isValidIp($pattern);

        $parts = explode('/', $pattern, 2);
        $net = $parts[0];
        $len = $parts[1];
        if (!self::isValidIp($net)) return false;
        if ($len === '' || !ctype_digit($len)) return false;
        $len = (int)$len;
        $max = self::isIpv4($net) ? 32 : 128;
        return $len >= 0 && $len <= $max;
    }

    /**
     * True when $ip falls inside $pattern (single IP or CIDR).
     * Uses packed binary comparison, so it covers IPv4 and IPv6 alike.
     */
    public static function matches(string $ip, string $pattern): bool
    {
        $ip = self::normalize($ip);
        $pattern = trim($pattern);
        if ($ip === '' || $pattern === '') return false;

        if (strpos($pattern, '/') === false) {
            return $ip === self::normalize($pattern);
        }

        $parts = explode('/', $pattern, 2);
        $net = self::normalize($parts[0]);
        $len = (int)$parts[1];

        // Cross-family comparison can never match (except mapped v4, handled above)
        if (self::isIpv4($ip) !== self::isIpv4($net)) return false;

        $ipBin  = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if ($ipBin === false || $netBin === false) return false;
        if (strlen($ipBin) !== strlen($netBin)) return false;

        $max = strlen($ipBin) * 8;
        if ($len < 0) $len = 0;
        if ($len > $max) $len = $max;

        $whole = intdiv($len, 8);
        $rem   = $len % 8;

        if ($whole > 0 && substr($ipBin, 0, $whole) !== substr($netBin, 0, $whole)) {
            return false;
        }
        if ($rem === 0) return true;

        $mask = chr((0xFF << (8 - $rem)) & 0xFF);
        return (substr($ipBin, $whole, 1) & $mask) === (substr($netBin, $whole, 1) & $mask);
    }

    /** True when $ip matches any entry of a list of IP/CIDR patterns. */
    public static function matchesAny(string $ip, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (self::matches($ip, (string)$p)) return true;
        }
        return false;
    }

    /** Describe a pattern for UI: "10.0.0.0/8（网段）" / "1.2.3.4". */
    public static function describe(string $pattern): string
    {
        return strpos($pattern, '/') === false ? '单个 IP' : '网段';
    }
}
