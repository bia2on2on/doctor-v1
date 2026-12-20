<?php

declare(strict_types=1);

namespace ClinicCore\Application\Booking;

use ClinicCore\Domain\Booking\BookingWindow;
use ClinicCore\Domain\Slots\SlotGenerator;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\LocationRepository;
use ClinicCore\Infrastructure\Repository\ScheduleRepository;
use ClinicCore\Infrastructure\Repository\SlotRepository;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;

/**
 * C1 — open/closed state of one day's Slot rows (data side only).
 *
 * Contract:
 *  - `list_day()` lists one day of one Location of one Clinic for one
 *    professional, with the state of each row: free, booked, held, closed,
 *    past. A closed row is listed only while the Schedule + exceptions of that
 *    day still produce its start time (reopening a row the generator no longer
 *    produces would leave a Slot no operator asked for).
 *  - `close()` closes the given rows and `reopen()` reopens them. The durable
 *    decision is a single conditional UPDATE per row whose WHERE carries the
 *    tenant (clinic, location, professional) plus the empty-and-state
 *    predicates, so a row that gained a booking or a hold between the read and
 *    the write is refused instead of closed.
 *  - A refusal is reported per id, not raised: the caller gets
 *    `['closed' => int[], 'refused' => [int => code]]` (close) or
 *    `['reopened' => int[], 'refused' => [int => code]]` (reopen).
 *  - `close_empty_rows_for_exception()` is the whole-day / time-range variant
 *    used by the Schedule exception path inside its own transaction.
 *
 * "Later than now" uses the Location-local wall clock of the row (the same
 * rule the public availability path applies in
 * `BookingService::filterNotLocallyPast()`), not the UTC date of the server.
 *
 * The start times a day produces are derived exactly like
 * `SlotsGenerateHandler::generateDaySlots()` does: the ACTIVE shifts of that
 * weekday at that Location, the Clinic's exceptions of that date scoped to the
 * Location (NULL = the whole Clinic), `SlotGenerator::generateDay()`,
 * and the `BookingWindow::slotUtcInstant()` filter for nonexistent wall times.
 */
final class SlotOpenStateService {
    /** Upper bound of Slot ids accepted by one close/reopen call. */
    public const MAX_SLOT_IDS = 100;

    /** State of a row that is open, empty and still ahead of the Location clock. */
    public const STATE_FREE = 'free';

    /** State of a row that carries a booking. */
    public const STATE_BOOKED = 'booked';

    /** State of a row that carries a hold. */
    public const STATE_HELD = 'held';

    /** State of a row whose is_open flag is 0. */
    public const STATE_CLOSED = 'closed';

    /** State of a row that is open and empty but behind the Location clock. */
    public const STATE_PAST = 'past';

    /** Refusal code: the id is not a row of this Clinic/Location/professional. */
    public const REFUSED_NOT_FOUND = 'not_found';

    /** Refusal code: the row carries a booking. */
    public const REFUSED_HAS_BOOKING = 'has_booking';

    /** Refusal code: the row carries a hold. */
    public const REFUSED_HAS_HOLD = 'has_hold';

    /** Refusal code: the row starts behind the Location clock. */
    public const REFUSED_PAST = 'past';

    /** Refusal code (close): the row is already closed. */
    public const REFUSED_ALREADY_CLOSED = 'already_closed';

    /** Refusal code (reopen): the row is already open. */
    public const REFUSED_ALREADY_OPEN = 'already_open';

    /** Refusal code (reopen): the Schedule of that day does not produce the start. */
    public const REFUSED_NOT_IN_SCHEDULE = 'not_in_schedule';

    /** Audit action of one close call. */
    public const AUDIT_CLOSED = 'SCHEDULE_SLOTS_CLOSED';

    /** Audit action of one reopen call. */
    public const AUDIT_REOPENED = 'SCHEDULE_SLOTS_REOPENED';

    /** Audit resource type of a close/reopen call. */
    public const AUDIT_RESOURCE = 'schedule_slot_set';

    public function __construct(
        private readonly CpmsDb $db,
        private readonly SlotRepository $slots,
        private readonly ScheduleRepository $schedules,
        private readonly LocationRepository $locations,
        private readonly AuditLogger $audit
    ) {
    }

    /**
     * One day of one Location, ordered by start time.
     *
     * @param string $date Location-local calendar date, `Y-m-d`.
     *
     * @return list<array{id: int, time: string, duration_min: int, capacity: int, booked_count: int, held_count: int, is_open: bool, state: string}>
     *
     * @throws InvalidArgumentException On a malformed tenant or date.
     */
    public function list_day( int $clinic_id, int $location_id, int $clinician_id, string $date ): array {
        $this->assert_tenant( $clinic_id, $location_id, $clinician_id );
        $this->assert_date( $date );

        $rows = $this->slots->list_day_rows( $clinic_id, $location_id, $clinician_id, $date );
        if ( $rows === [] ) {
            return [];
        }

        $generated = array_fill_keys( $this->generated_starts( $clinic_id, $location_id, $clinician_id, $date ), true );

        [ $local_today, $local_now ] = $this->location_clock( $clinic_id, $location_id );

        $listed = [];
        foreach ( $rows as $row ) {
            $time    = $this->normalize_stored_time( (string) ( $row['slot_time'] ?? '' ) );
            $booked  = (int) ( $row['booked_count'] ?? 0 );
            $held    = (int) ( $row['held_count'] ?? 0 );
            $is_open = 1 === (int) ( $row['is_open'] ?? 0 );

            if ( $booked > 0 ) {
                $state = self::STATE_BOOKED;
            } elseif ( $held > 0 ) {
                $state = self::STATE_HELD;
            } elseif ( ! $is_open ) {
                if ( ! isset( $generated[ substr( $time, 0, 5 ) ] ) ) {
                    continue;
                }
                $state = self::STATE_CLOSED;
            } elseif ( $this->is_behind_clock( $date, $time, $local_today, $local_now ) ) {
                $state = self::STATE_PAST;
            } else {
                $state = self::STATE_FREE;
            }

            $listed[] = [
                'id'           => (int) ( $row['id'] ?? 0 ),
                'time'         => substr( $time, 0, 5 ),
                'duration_min' => (int) ( $row['duration_min'] ?? 0 ),
                'capacity'     => (int) ( $row['capacity'] ?? 0 ),
                'booked_count' => $booked,
                'held_count'   => $held,
                'is_open'      => $is_open,
                'state'        => $state,
            ];
        }

        return $listed;
    }

    /**
     * Close the given rows of one day.
     *
     * @param list<int|string> $slot_ids At most MAX_SLOT_IDS distinct row ids.
     *
     * @return array{closed: list<int>, refused: array<int, string>}
     *
     * @throws InvalidArgumentException On a malformed tenant or id list.
     */
    public function close( int $clinic_id, int $location_id, int $clinician_id, int $actor_user_id, array $slot_ids ): array {
        $this->assert_tenant( $clinic_id, $location_id, $clinician_id );
        $ids = $this->assert_slot_ids( $slot_ids );

        return $this->db->transactional(
            function () use ( $clinic_id, $location_id, $clinician_id, $actor_user_id, $ids ): array {
                [ $local_today, $local_now ] = $this->location_clock( $clinic_id, $location_id );

                $closed  = [];
                $refused = [];
                $day     = null;

                foreach ( $ids as $slot_id ) {
                    $row = $this->slots->find_scoped_for_update( $slot_id, $clinic_id, $location_id, $clinician_id );
                    if ( $row === null ) {
                        $refused[ $slot_id ] = self::REFUSED_NOT_FOUND;
                        continue;
                    }

                    $row_date = (string) ( $row['slot_date'] ?? '' );
                    $row_time = $this->normalize_stored_time( (string) ( $row['slot_time'] ?? '' ) );
                    if ( $this->is_behind_clock( $row_date, $row_time, $local_today, $local_now ) ) {
                        $refused[ $slot_id ] = self::REFUSED_PAST;
                        continue;
                    }

                    if ( 1 !== $this->slots->close_if_empty( $slot_id, $clinic_id, $location_id, $clinician_id ) ) {
                        $refused[ $slot_id ] = $this->close_refusal_code( $slot_id, $clinic_id, $location_id, $clinician_id );
                        continue;
                    }

                    $closed[] = $slot_id;
                    $day      = null === $day ? $row_date : $day;
                    if ( $day !== $row_date ) {
                        $day = '';
                    }
                }

                if ( $closed !== [] ) {
                    $this->audit->log(
                        self::AUDIT_CLOSED,
                        [ 'wp_user_id' => $actor_user_id, 'role' => 'staff' ],
                        self::AUDIT_RESOURCE,
                        null,
                        null,
                        null,
                        [ 'date' => (string) $day, 'slot_ids' => $closed ],
                        [],
                        $clinic_id
                    );
                }

                return [ 'closed' => $closed, 'refused' => $refused ];
            }
        );
    }

    /**
     * Reopen the given rows of one day.
     *
     * @param list<int|string> $slot_ids At most MAX_SLOT_IDS distinct row ids.
     *
     * @return array{reopened: list<int>, refused: array<int, string>}
     *
     * @throws InvalidArgumentException On a malformed tenant or id list.
     */
    public function reopen( int $clinic_id, int $location_id, int $clinician_id, int $actor_user_id, array $slot_ids ): array {
        $this->assert_tenant( $clinic_id, $location_id, $clinician_id );
        $ids = $this->assert_slot_ids( $slot_ids );

        return $this->db->transactional(
            function () use ( $clinic_id, $location_id, $clinician_id, $actor_user_id, $ids ): array {
                [ $local_today, $local_now ] = $this->location_clock( $clinic_id, $location_id );

                $generated = null;

                $reopened = [];
                $refused  = [];
                $day      = null;

                foreach ( $ids as $slot_id ) {
                    $row = $this->slots->find_scoped_for_update( $slot_id, $clinic_id, $location_id, $clinician_id );
                    if ( $row === null ) {
                        $refused[ $slot_id ] = self::REFUSED_NOT_FOUND;
                        continue;
                    }
                    if ( 1 === (int) ( $row['is_open'] ?? 0 ) ) {
                        $refused[ $slot_id ] = self::REFUSED_ALREADY_OPEN;
                        continue;
                    }

                    $row_date = (string) ( $row['slot_date'] ?? '' );
                    $row_time = $this->normalize_stored_time( (string) ( $row['slot_time'] ?? '' ) );
                    if ( $this->is_behind_clock( $row_date, $row_time, $local_today, $local_now ) ) {
                        $refused[ $slot_id ] = self::REFUSED_PAST;
                        continue;
                    }

                    if ( $generated === null ) {
                        $generated = array_fill_keys(
                            $this->generated_starts( $clinic_id, $location_id, $clinician_id, $row_date ),
                            true
                        );
                    }
                    if ( ! isset( $generated[ substr( $row_time, 0, 5 ) ] ) ) {
                        $refused[ $slot_id ] = self::REFUSED_NOT_IN_SCHEDULE;
                        continue;
                    }

                    if ( 1 !== $this->slots->reopen_if_closed( $slot_id, $clinic_id, $location_id, $clinician_id ) ) {
                        $after               = $this->slots->find_scoped( $slot_id, $clinic_id, $location_id, $clinician_id );
                        $refused[ $slot_id ] = null === $after ? self::REFUSED_NOT_FOUND : self::REFUSED_ALREADY_OPEN;
                        continue;
                    }

                    $reopened[] = $slot_id;
                    $day        = null === $day ? $row_date : $day;
                    if ( $day !== $row_date ) {
                        $day = '';
                    }
                }

                if ( $reopened !== [] ) {
                    $this->audit->log(
                        self::AUDIT_REOPENED,
                        [ 'wp_user_id' => $actor_user_id, 'role' => 'staff' ],
                        self::AUDIT_RESOURCE,
                        null,
                        null,
                        null,
                        [ 'date' => (string) $day, 'slot_ids' => $reopened ],
                        [],
                        $clinic_id
                    );
                }

                return [ 'reopened' => $reopened, 'refused' => $refused ];
            }
        );
    }

    /**
     * Close the empty rows of one day that start later than the Location clock
     * and fall inside the given window (whole day when both bounds are null).
     *
     * @param int|null    $location_id Null means the Locations of the Clinic that
     *                                 hold rows for this professional on that date.
     * @param string|null $from_hhmm   Inclusive lower bound, `H:i` or `H:i:s`.
     * @param string|null $to_hhmm     Exclusive upper bound, `H:i` or `H:i:s`.
     *
     * @return int Number of rows closed.
     *
     * @throws InvalidArgumentException On a malformed tenant, date or time.
     */
    public function close_empty_rows_for_exception( int $clinic_id, ?int $location_id, int $clinician_id, string $date, ?string $from_hhmm, ?string $to_hhmm ): int {
        if ( $clinic_id <= 0 || $clinician_id <= 0 ) {
            throw new InvalidArgumentException( 'clinic_id and clinician_id are required' );
        }
        if ( $location_id !== null && $location_id <= 0 ) {
            throw new InvalidArgumentException( 'location_id is malformed' );
        }
        $this->assert_date( $date );

        $from = $this->normalize_bound( $from_hhmm );
        $to   = $this->normalize_bound( $to_hhmm );

        $location_ids = $location_id === null
            ? $this->slots->distinct_location_ids_for_day( $clinic_id, $clinician_id, $date )
            : [ $location_id ];

        $closed = 0;
        foreach ( $location_ids as $one_location_id ) {
            [ $local_today, $local_now ] = $this->location_clock( $clinic_id, $one_location_id );
            // The caller works on the Clinic floor; a Location east or west of it
            // can still sit on another local day, and such a day is not "today".
            if ( $date !== $local_today ) {
                continue;
            }
            $closed += $this->slots->close_empty_in_window(
                $clinic_id,
                $one_location_id,
                $clinician_id,
                $date,
                $from,
                $to,
                $local_now
            );
        }

        return $closed;
    }

    // ==================== internals ====================

    private function assert_tenant( int $clinic_id, int $location_id, int $clinician_id ): void {
        if ( $clinic_id <= 0 ) {
            throw new InvalidArgumentException( 'clinic_id is required' );
        }
        if ( $location_id <= 0 ) {
            throw new InvalidArgumentException( 'location_id is required' );
        }
        if ( $clinician_id <= 0 ) {
            throw new InvalidArgumentException( 'clinician_id is required' );
        }
    }

    private function assert_date( string $date ): void {
        if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) !== 1 ) {
            throw new InvalidArgumentException( 'date must be Y-m-d' );
        }
        if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            throw new InvalidArgumentException( 'date is not a calendar date' );
        }
    }

    /**
     * @param array<int|string, mixed> $slot_ids
     *
     * @return list<int>
     */
    private function assert_slot_ids( array $slot_ids ): array {
        if ( $slot_ids === [] ) {
            throw new InvalidArgumentException( 'slot_ids is empty' );
        }
        if ( count( $slot_ids ) > self::MAX_SLOT_IDS ) {
            throw new InvalidArgumentException( 'slot_ids holds more than ' . self::MAX_SLOT_IDS . ' entries' );
        }

        $ids = [];
        foreach ( $slot_ids as $raw_id ) {
            if ( ! is_int( $raw_id ) && ! ( is_string( $raw_id ) && preg_match( '/^\d+$/', $raw_id ) === 1 ) ) {
                throw new InvalidArgumentException( 'slot_ids holds a non-numeric id' );
            }
            $slot_id = (int) $raw_id;
            if ( $slot_id <= 0 ) {
                throw new InvalidArgumentException( 'slot_ids holds a non-positive id' );
            }
            $ids[ $slot_id ] = true;
        }

        if ( count( $ids ) > self::MAX_SLOT_IDS ) {
            throw new InvalidArgumentException( 'slot_ids holds more than ' . self::MAX_SLOT_IDS . ' ids' );
        }

        return array_keys( $ids );
    }

    /**
     * @return array{0: string, 1: string} Local calendar date and wall clock of
     *                                     one Location.
     */
    private function location_clock( int $clinic_id, int $location_id ): array {
        $timezone = $this->location_timezone( $clinic_id, $location_id );
        $local    = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->setTimezone( $timezone );

        return [ $local->format( 'Y-m-d' ), $local->format( 'H:i:s' ) ];
    }

    private function location_timezone( int $clinic_id, int $location_id ): DateTimeZone {
        $row = $this->locations->find( $location_id );
        if ( $row === null || (int) ( $row['clinic_id'] ?? 0 ) !== $clinic_id ) {
            throw new InvalidArgumentException( 'location_id is not a Location of this Clinic' );
        }

        $name = trim( (string) ( $row['timezone'] ?? '' ) );
        if ( '' === $name || ! in_array( $name, timezone_identifiers_list(), true ) ) {
            throw new InvalidArgumentException( 'Location timezone is not a valid IANA identifier' );
        }

        return new DateTimeZone( $name );
    }

    private function is_behind_clock( string $date, string $time, string $local_today, string $local_now ): bool {
        return $date < $local_today || ( $date === $local_today && $time <= $local_now );
    }

    private function close_refusal_code( int $slot_id, int $clinic_id, int $location_id, int $clinician_id ): string {
        // The UPDATE carried the predicates; this read only names the reason it
        // found no row, so a concurrent writer is reported, not overwritten.
        $row = $this->slots->find_scoped( $slot_id, $clinic_id, $location_id, $clinician_id );
        if ( $row === null ) {
            return self::REFUSED_NOT_FOUND;
        }
        if ( (int) ( $row['booked_count'] ?? 0 ) > 0 ) {
            return self::REFUSED_HAS_BOOKING;
        }
        if ( (int) ( $row['held_count'] ?? 0 ) > 0 ) {
            return self::REFUSED_HAS_HOLD;
        }
        if ( 0 === (int) ( $row['is_open'] ?? 1 ) ) {
            return self::REFUSED_ALREADY_CLOSED;
        }

        return self::REFUSED_PAST;
    }

    private function normalize_stored_time( string $time ): string {
        $time = substr( $time, 0, 8 );
        if ( preg_match( '/^\d{2}:\d{2}$/', $time ) === 1 ) {
            return $time . ':00';
        }

        return $time;
    }

    private function normalize_bound( ?string $hhmm ): ?string {
        if ( $hhmm === null ) {
            return null;
        }
        $value = trim( $hhmm );
        if ( $value === '' ) {
            return null;
        }
        if ( preg_match( '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value ) !== 1 ) {
            throw new InvalidArgumentException( 'time bound must be H:i or H:i:s' );
        }

        return strlen( $value ) === 5 ? $value . ':00' : $value;
    }

    /**
     * The start times that day produces for that Location, exactly like
     * `SlotsGenerateHandler::generateDaySlots()` derives them.
     *
     * Visibility: `ScheduleService::regenerate()` reuses this single source of
     * truth (design B, defect 1) when it closes empty future rows whose start
     * the SAVED schedule no longer produces — one definition of "produced", so
     * the reopen path of this service and regeneration stay in sync.
     *
     * @return list<string> "H:i"
     */
    public function generated_starts( int $clinic_id, int $location_id, int $clinician_id, string $date ): array {
        $timezone = $this->location_timezone( $clinic_id, $location_id );
        $dow      = $this->iranian_dow( $date );

        $exceptions = [];
        foreach ( $this->schedules->listExceptionsInClinic( $clinician_id, $clinic_id, $date, $date ) as $exception ) {
            $pinned = $exception['location_id'] ?? null;
            if ( $pinned !== null && (int) $pinned !== $location_id ) {
                continue;
            }
            $exceptions[] = [
                'type'  => (string) ( $exception['type'] ?? '' ),
                'start' => $exception['start_time'] !== null ? substr( (string) $exception['start_time'], 0, 5 ) : null,
                'end'   => $exception['end_time'] !== null ? substr( (string) $exception['end_time'], 0, 5 ) : null,
            ];
        }

        $starts = [];
        foreach ( $this->schedules->listByClinicianInClinic( $clinician_id, $clinic_id ) as $shift ) {
            if ( (int) ( $shift['day_of_week'] ?? -1 ) !== $dow ) {
                continue;
            }
            if ( (int) ( $shift['location_id'] ?? 0 ) !== $location_id ) {
                continue;
            }
            if ( 1 !== (int) ( $shift['is_active'] ?? 0 ) ) {
                continue;
            }

            try {
                $slots = SlotGenerator::generateDay(
                    [
                        'start'       => substr( (string) ( $shift['start_time'] ?? '' ), 0, 5 ),
                        'end'         => substr( (string) ( $shift['end_time'] ?? '' ), 0, 5 ),
                        'break_start' => $shift['break_start'] !== null ? substr( (string) $shift['break_start'], 0, 5 ) : null,
                        'break_end'   => $shift['break_end'] !== null ? substr( (string) $shift['break_end'], 0, 5 ) : null,
                    ],
                    (int) ( $shift['appointment_duration_min'] ?? 0 ),
                    $exceptions
                );
            } catch ( DomainException $e ) {
                // A shift the pure generator rejects produces no start time.
                continue;
            }

            foreach ( $slots as $start ) {
                if ( null === BookingWindow::slotUtcInstant( $date, $start, $timezone ) ) {
                    continue;
                }
                $starts[ $start ] = true;
            }
        }

        ksort( $starts );

        return array_keys( $starts );
    }

    private function iranian_dow( string $date ): int {
        $weekday = (int) ( new DateTimeImmutable( $date . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'w' );
        $map     = [ 0 => 1, 1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6, 6 => 0 ];

        return $map[ $weekday ];
    }
}
