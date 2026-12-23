<?php

declare(strict_types=1);

namespace ClinicCore\Domain\Sms;

/**
 * وضعیت پیام‌های SMS (ADR-0025، الزام §19).
 */
final class SmsMessageStatus
{
    public const QUEUED = 'QUEUED';
    public const SENDING = 'SENDING';
    public const SENT = 'SENT';
    public const DELIVERED = 'DELIVERED';
    public const FAILED = 'FAILED';
    public const RETRYING = 'RETRYING';

    /** وضعیت‌های پایانی — Retry مجدد انجام نمی‌شود. */
    public const TERMINAL = [self::SENT, self::DELIVERED, self::FAILED];

    /** وضعیت‌هایی که «در مسیر» هستند (برای Dedupe). */
    public const IN_FLIGHT = [self::QUEUED, self::SENDING, self::RETRYING];

    public static function isTerminal(string $status): bool
    {
        return in_array($status, self::TERMINAL, true);
    }

    public static function isInFlight(string $status): bool
    {
        return in_array($status, self::IN_FLIGHT, true);
    }

    /**
     * Persian presentation of each stored status (SMS archive, v1.1).
     *
     * The map is the single source for the admin page and for the status filter:
     * the option list and the row cell read the same keys, so a status that has
     * no label is not silently left untranslated in one place and translated in
     * the other. A value outside this map is shown as it is (escaped) by the page.
     *
     * @return array<string, string>
     */
    public static function status_labels(): array {
        return [
            self::QUEUED    => 'در صف',
            self::SENDING   => 'در حال ارسال',
            self::SENT      => 'ارسال‌شده',
            self::DELIVERED => 'تحویل‌شده',
            self::FAILED    => 'ناموفق',
            self::RETRYING  => 'در تلاش دوباره',
        ];
    }

    /**
     * Statuses offered by the archive filter.
     *
     * DELIVERED is a valid status but this build does not write it, so offering it
     * would filter an archive that is empty by construction. The list is a subset
     * of status_labels() and not a separate set of keys.
     *
     * @return list<string>
     */
    public static function filterable(): array {
        return [self::QUEUED, self::SENDING, self::SENT, self::FAILED, self::RETRYING];
    }

    public static function isValid(string $status): bool
    {
        return in_array(
            $status,
            [self::QUEUED, self::SENDING, self::SENT, self::DELIVERED, self::FAILED, self::RETRYING],
            true
        );
    }
}
