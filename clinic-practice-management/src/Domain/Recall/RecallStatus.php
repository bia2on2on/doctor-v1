<?php

declare(strict_types=1);

namespace ClinicCore\Domain\Recall;

/**
 * The four states a return reminder can be in (box B3).
 *
 * `waiting`   — recorded, the SMS has not gone out yet.
 * `sent`      — the reminder SMS was accepted by the provider.
 * `failed`    — the send was attempted and did not succeed; it stays visible so
 *               the clinic can act on it rather than losing it.
 * `cancelled` — cancelled by hand, or cancelled automatically because the
 *               patient booked with the same doctor (box B4).
 */
final class RecallStatus {

    public const WAITING   = 'waiting';
    public const SENT      = 'sent';
    public const FAILED    = 'failed';
    public const CANCELLED = 'cancelled';

    /** Cancelled because the patient booked with the same doctor. */
    public const CANCEL_REASON_BOOKED = 'booked';
    /** Cancelled by a doctor or a secretary. */
    public const CANCEL_REASON_MANUAL = 'manual';

    public static function exists( string $status ): bool {
        return in_array( $status, self::all(), true );
    }

    /** @return list<string> */
    public static function all(): array {
        return [ self::WAITING, self::SENT, self::FAILED, self::CANCELLED ];
    }

    /** @return array<string, string> */
    public static function labels(): array {
        return [
            self::WAITING   => 'در انتظار ارسال',
            self::SENT      => 'ارسال‌شده',
            self::FAILED    => 'ناموفق',
            self::CANCELLED => 'لغوشده',
        ];
    }

    public static function label( string $status ): string {
        return self::labels()[ $status ] ?? $status;
    }
}
