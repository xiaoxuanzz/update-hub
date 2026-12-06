<?php
namespace UpdateHub;

class RateLimiter
{
    /**
     * Atomic rate-limit check using INSERT…ON DUPLICATE KEY UPDATE.
     * No race conditions — single MySQL query handles the entire counter update.
     */
    public static function check(string $key, int $max, int $window, int $block): array
    {
        if ($max <= 0) $max = 60;
        if ($window <= 0) $window = 60;
        if ($block <= 0) $block = 120;

        $pdo = Database::pdo();
        $now = time();
        $blockedUntil = 0;

        // Atomic upsert: insert row or increment, reset window if expired
        $pdo->prepare(
            "INSERT INTO rate_limits(`key`, `attempts`, `window_start`, `blocked_until`)
             VALUES(?, 1, ?, 0)
             ON DUPLICATE KEY UPDATE
               `attempts` = IF(`blocked_until` > ?, `attempts`, IF(? - `window_start` > ?, 1, `attempts` + 1)),
               `window_start` = IF(`blocked_until` > ?, `window_start`, IF(? - `window_start` > ?, ?, `window_start`)),
               `blocked_until` = IF(`blocked_until` > ?, `blocked_until`, 0)"
        )->execute([$key, $now, $now, $now, $window, $now, $now, $window, $now, $now]);

        // Re-read to get final values
        $stmt = $pdo->prepare('SELECT attempts, blocked_until, window_start FROM rate_limits WHERE `key`=?');
        $stmt->execute([$key]);
        $r = $stmt->fetch(\PDO::FETCH_ASSOC);

        // If still blocked, return
        if ($r['blocked_until'] > $now) {
            return ['ok' => false, 'wait' => $r['blocked_until'] - $now, 'new_block' => false];
        }

        // Check if over limit
        if ($r['attempts'] > $max) {
            $bu = $now + $block;
            $pdo->prepare('UPDATE rate_limits SET blocked_until=? WHERE `key`=?')->execute([$bu, $key]);
            return ['ok' => false, 'wait' => $block, 'new_block' => true];
        }

        return ['ok' => true, 'left' => $max - $r['attempts'], 'new_block' => false];
    }
}
