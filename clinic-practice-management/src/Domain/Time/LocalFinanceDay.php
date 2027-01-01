<?php

declare(strict_types=1);

namespace ClinicCore\Domain\Time;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Local-day boundaries for finance dates (CPMS-20261224-215 F3).
 *
 * Stored timestamps stay UTC. Display dates, void deadlines and report ranges
 * use the Clinic or invoice Location IANA zone on UTC instants.
 */
final class LocalFinanceDay {

    private const FALLBACK_ZONE = 'Asia/Tehran';

    /** A missing or unsupported IANA identifier falls back to the product zone. */
    public static function zone( string $identifier ): DateTimeZone {
        $identifier = trim( $identifier );
        if ( $identifier === '' || ! in_array( $identifier, timezone_identifiers_list(), true ) ) {
            return new DateTimeZone( self::FALLBACK_ZONE );
        }
        try {
            return new DateTimeZone( $identifier );
        } catch ( Throwable ) {
            return new DateTimeZone( self::FALLBACK_ZONE );
        }
    }

    /** Parse a stored UTC DATETIME(3) string; an empty string selects the epoch. */
    public static function utc_instant( string $utc_sql ): DateTimeImmutable {
        $clean = preg_replace( '/\.\d+$/', '', $utc_sql ) ?? $utc_sql;
        $text  = $clean !== '' ? $clean : '1970-01-01 00:00:00';

        return new DateTimeImmutable( $text, new DateTimeZone( 'UTC' ) );
    }

    public static function local_date( string $utc_sql, DateTimeZone $zone ): string {
        return self::utc_instant( $utc_sql )->setTimezone( $zone )->format( 'Y-m-d' );
    }

    public static function today( DateTimeZone $zone, ?int $now = null ): string {
        $stamp = $now ?? time();

        return ( new DateTimeImmutable( '@' . $stamp ) )->setTimezone( $zone )->format( 'Y-m-d' );
    }

    /**
     * Inclusive start and exclusive end of one local day, expressed as UTC
     * DATETIME(3) strings for comparisons against stored UTC timestamps.
     *
     * @return array{0: string, 1: string}
     */
    public static function utc_bounds( string $local_date, DateTimeZone $zone ): array {
        $start = new DateTimeImmutable( $local_date . ' 00:00:00', $zone );
        $end   = $start->modify( '+1 day' );
        $utc   = new DateTimeZone( 'UTC' );

        return [
            $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) . '.000',
            $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) . '.000',
        ];
    }
}
