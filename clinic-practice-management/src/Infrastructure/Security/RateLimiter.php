<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Security;

use ClinicCore\Infrastructure\Db\CpmsDb;

/**
 * Rate Limit با Window ثابت و اتمیک (INSERT ... ON DUPLICATE KEY UPDATE).
 *
 * جدول cpms_rate_limits (جدول زیرساختی #37 — گزارش F1).
 * کلیدها: 'otp:{mobile}', 'otp-ip:{ip}', 'booking:{userId}', 'login:{ip}', 'upload:{userId}', ...
 */
final class RateLimiter
{
    /** Sentinel for a failed counter read: callers comparing hits to a ceiling deny. */
    public const READ_FAILED = PHP_INT_MAX;

    /** Persian text for the internal unavailable signal; driver text stays out. */
    public const UNAVAILABLE_MESSAGE = 'سرویس محدودیت در دسترس نیست — کمی بعد دوباره تلاش کنید';

    public function __construct(private readonly CpmsDb $db)
    {
    }

    /**
     * @return array{allowed: bool, remaining: int, reset_at: int}
     */
    public function hit( string $key, int $max_per_window, int $window_sec ): array
    {
        $max_per_window = max( 1, $max_per_window );
        $window_sec     = max( 1, $window_sec );
        $window_id      = intdiv( time(), $window_sec );
        $reset_at       = ( $window_id + 1 ) * $window_sec;

        // window_sec هم‌ردیف ذخیره می‌شود تا cleanup مستقل از واحد پنجره
        // عمل کند (F1-1)؛ در UPDATE هم self-heal می‌شود (ردیف‌های قدیمی).
        $written = $this->db->query(
            'INSERT INTO ' . $this->db->table('cpms_rate_limits') . ' (window_key, window_id, window_sec, hits)
             VALUES (%s, %d, %d, 1)
             ON DUPLICATE KEY UPDATE
                 window_sec = VALUES(window_sec),
                 hits = hits + 1',
            [$key, $window_id, $window_sec]
        );

        // A failed UPSERT or an unreadable counter is a denial, not an empty bucket.
        $hits = $written ? $this->read_hits( $key, $window_id ) : null;
        if ( null === $hits ) {
            return [
                'allowed'   => false,
                'remaining' => 0,
                'reset_at'  => $reset_at,
            ];
        }

        return [
            'allowed'   => $hits <= $max_per_window,
            'remaining' => max( 0, $max_per_window - $hits ),
            'reset_at'  => $reset_at,
        ];
    }

    /**
     * خواندن شمارندهٔ پنجرهٔ جاری بدون افزایش آن.
     *
     * Phase 1A: برای کنترل‌هایی مثل ورود که باید «پیش از» انجام کار
     * بررسی شوند لازم است؛ اگر با hit() بررسی کنیم، خودِ بررسی شمارنده را
     * بالا می‌برد و کاربر بی‌گناه هم قفل می‌شود.
     */
    public function peek( string $key, int $window_sec ): int
    {
        $window_sec = max( 1, $window_sec );
        $window_id  = intdiv( time(), $window_sec );
        $hits       = $this->read_hits( $key, $window_id );

        return null === $hits ? self::READ_FAILED : $hits;
    }

    /**
     * Strict counter read through the existing DB API: null means the read
     * failed, zero means no row exists in the current window yet. The strict
     * reader distinguishes an empty result from a database error.
     */
    private function read_hits( string $key, int $window_id ): ?int {
        try {
            $rows = $this->db->fetch_all_strict(
                'SELECT hits FROM ' . $this->db->table( 'cpms_rate_limits' ) . ' WHERE window_key = %s AND window_id = %d',
                [ $key, $window_id ]
            );
        } catch ( \Throwable ) {
            return null;
        }

        if ( [] === $rows ) {
            return 0;
        }

        return isset( $rows[0]['hits'] ) ? (int) $rows[0]['hits'] : null;
    }

    /**
     * پاک‌سازی پنجره‌های قدیمی (Job روزانه).
     *
     * F1-1: window_id در واحدِ windowSecِ هر limiter محاسبه می‌شود (نه ساعت
     * ثابت)، پس cutoff باید مستقل از واحد باشد: شروع پنجره
     * (window_id * window_sec) باید قبل از (now - olderThanSec) باشد.
     */
    public function cleanup(int $olderThanSec = 86400): int
    {
        $cutoffTs = time() - max(1, $olderThanSec);

        return $this->db->execute(
            'DELETE FROM ' . $this->db->table('cpms_rate_limits') . ' WHERE window_id * window_sec < %d',
            [$cutoffTs]
        );
    }
}
