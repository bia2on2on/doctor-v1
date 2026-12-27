<?php
declare( strict_types=1 );

namespace ClinicCore\Application\Scheduling;

use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Infrastructure\Db\CpmsDb;
use RuntimeException;

/**
 * CPMS-20261224-059 (box F) — the Clinic-wide holiday calendar.
 *
 * One row per closed date per Clinic. The practice manager adds, edits and
 * removes a row; booking asks this class whether a date is closed; and the
 * management screen asks for the appointments that already sit on that date so
 * they can be listed beside a warning. This class cancels nothing.
 *
 * Dates arrive as Jalali text from the screen and are stored as a Gregorian DATE,
 * in line with the rest of the schema (box E: stored values stay as they are).
 */
final class ClinicHolidayCalendar {

	/** Longest Persian title kept, in characters. */
	public const TITLE_MAX = 160;

	/** Longest note kept, in characters. */
	public const NOTE_MAX = 500;

	public function __construct( private readonly CpmsDb $db ) {
	}

	/**
	 * Whether the holiday table exists in this site's database.
	 *
	 * CPMS-20261224-065 part C2 — the single tolerated reason for a holiday read to
	 * be unreadable is a site that has not run migration 2026_12_25_0038 yet. That
	 * case is answered here, explicitly, from information_schema, so callers can
	 * tell "not migrated" apart from "the read failed".
	 */
	public function calendar_is_installed(): bool {
		try {
			$found = $this->db->fetchValue(
				'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
				[ $this->db->table( 'cpms_clinic_holidays' ) ]
			);
		} catch ( \Throwable ) {
			return false;
		}

		return (int) $found > 0;
	}

	/**
	 * Record a closed date.
	 *
	 * @param string $jalali_date Jalali date as the reader typed it, e.g. ۱۴۰۴/۰۱/۰۱.
	 *
	 * @throws RuntimeException when the date is unreadable or is already recorded.
	 */
	public function add( int $clinic_id, string $jalali_date, string $title, string $note, int $actor_user_id ): int {
		$gregorian  = $this->to_gregorian( $jalali_date );
		$clean      = $this->clean_title( $title );
		$clean_note = $this->clean_note( $note );
		$now        = $this->db->nowUtcSql();

		if ( $this->find_by_date( $clinic_id, $gregorian ) !== null ) {
			throw new RuntimeException( 'برای این تاریخ قبلاً تعطیلی ثبت شده است.' );
		}

		$this->db->insert(
			'cpms_clinic_holidays',
			[
				'clinic_id'             => $clinic_id,
				'holiday_date'          => $gregorian,
				'title'                 => $clean,
				'note'                  => $clean_note === '' ? null : $clean_note,
				'created_by_wp_user_id' => $actor_user_id > 0 ? $actor_user_id : null,
				'created_at'            => $now,
				'updated_at'            => $now,
			]
		);

		return (int) $this->db->wpdb_last_insert_id();
	}

	/**
	 * Change the title and note of one recorded holiday.
	 *
	 * @throws RuntimeException when the row is absent for this Clinic.
	 */
	public function update( int $clinic_id, int $holiday_id, string $title, string $note ): bool {
		$row = $this->find( $clinic_id, $holiday_id );
		if ( $row === null ) {
			throw new RuntimeException( 'این تعطیلی در این مطب پیدا نشد.' );
		}

		$clean      = $this->clean_title( $title );
		$clean_note = $this->clean_note( $note );

		$changed = $this->db->execute(
			'UPDATE ' . $this->db->table( 'cpms_clinic_holidays' )
				. ' SET title = %s, note = ' . ( $clean_note === '' ? 'NULL' : '%s' ) . ', updated_at = %s'
				. ' WHERE id = %d AND clinic_id = %d',
			$clean_note === ''
				? [ $clean, $this->db->nowUtcSql(), $holiday_id, $clinic_id ]
				: [ $clean, $clean_note, $this->db->nowUtcSql(), $holiday_id, $clinic_id ]
		);

		return $changed >= 0;
	}

	/** Remove one recorded holiday. Appointments on that date are not touched. */
	public function remove( int $clinic_id, int $holiday_id ): bool {
		return $this->db->execute(
			'DELETE FROM ' . $this->db->table( 'cpms_clinic_holidays' ) . ' WHERE id = %d AND clinic_id = %d',
			[ $holiday_id, $clinic_id ]
		) > 0;
	}

	/** One holiday row of this Clinic, or null. */
	public function find( int $clinic_id, int $holiday_id ): ?array {
		$row = $this->db->fetchRow(
			'SELECT * FROM ' . $this->db->table( 'cpms_clinic_holidays' ) . ' WHERE id = %d AND clinic_id = %d',
			[ $holiday_id, $clinic_id ]
		);

		return is_array( $row ) ? $row : null;
	}

	/** One holiday row by Gregorian date, or null. */
	public function find_by_date( int $clinic_id, string $gregorian_date ): ?array {
		$row = $this->db->fetchRow(
			'SELECT * FROM ' . $this->db->table( 'cpms_clinic_holidays' ) . ' WHERE clinic_id = %d AND holiday_date = %s',
			[ $clinic_id, $gregorian_date ]
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Whether this Clinic is closed on a Gregorian date. Booking calls this.
	 */
	public function is_closed( int $clinic_id, string $gregorian_date ): bool {
		return $this->find_by_date( $clinic_id, $gregorian_date ) !== null;
	}

	/**
	 * The closed dates of this Clinic inside an inclusive Gregorian range.
	 *
	 * CPMS-20261224-065 part C1 — the availability surfaces ask once per request
	 * instead of once per day. Returns a map of `Y-m-d` => the stored row.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function closed_dates_between( int $clinic_id, string $from_gregorian, string $to_gregorian ): array {
		$rows = $this->db->fetchAll(
			'SELECT * FROM ' . $this->db->table( 'cpms_clinic_holidays' )
				. ' WHERE clinic_id = %d AND holiday_date >= %s AND holiday_date <= %s ORDER BY holiday_date ASC',
			[ $clinic_id, $from_gregorian, $to_gregorian ]
		);

		$map = [];
		foreach ( ( is_array( $rows ) ? $rows : [] ) as $row ) {
			$map[ (string) $row['holiday_date'] ] = $row;
		}

		return $map;
	}

	/**
	 * CPMS-20261224-065 (part C2) — the same read as `closure_message()`, but a
	 * failed query is raised instead of being reported as an open day.
	 *
	 * `CpmsDb` runs non-strict unless `setStrict(true)` is called, so a SQL error
	 * inside `fetchRow()` comes back as an empty result and throws nothing. For a
	 * booking gate that is not enough: a holiday calendar that could not be read
	 * must not be reported as "the practice is open". The `wpdb->last_error` check
	 * is the pattern this codebase already uses (AuditLogger, migration 0027).
	 *
	 * @throws \RuntimeException when the calendar row could not be read.
	 */
	public function closure_message_strict( int $clinic_id, string $gregorian_date ): string {
		$this->db->wpdb()->last_error = '';
		$message                      = $this->closure_message( $clinic_id, $gregorian_date );
		$error                        = (string) $this->db->wpdb()->last_error;
		if ( '' !== $error ) {
			throw new \RuntimeException( 'clinic holiday read failed: ' . $error );
		}

		return $message;
	}

	/**
	 * CPMS-20261224-065 (part C1/C2) — the same read as `closed_dates_between()`,
	 * with a failed query raised rather than returned as an empty range.
	 *
	 * @return array<string, array<string, mixed>>
	 *
	 * @throws \RuntimeException when the calendar rows could not be read.
	 */
	public function closed_dates_between_strict( int $clinic_id, string $from_gregorian, string $to_gregorian ): array {
		$this->db->wpdb()->last_error = '';
		$map                          = $this->closed_dates_between( $clinic_id, $from_gregorian, $to_gregorian );
		$error                        = (string) $this->db->wpdb()->last_error;
		if ( '' !== $error ) {
			throw new \RuntimeException( 'clinic holiday range read failed: ' . $error );
		}

		return $map;
	}

	/**
	 * The short Persian note a closed day carries in an availability listing.
	 *
	 * CPMS-20261224-065 part C1 — shorter than the refusal sentence of
	 * {@see closure_message()}, because it labels a day in a calendar rather than
	 * answering a rejected request.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function closed_note( array $row ): string {
		$jalali = Jalali::format_display_ymd( (string) $row['holiday_date'] );
		$title  = trim( (string) ( $row['title'] ?? '' ) );

		return '' === $title
			? 'تعطیل — ' . $jalali . ' مطب تعطیل است و نوبت‌دهی ندارد.'
			: 'تعطیل — ' . $jalali . ' مطب تعطیل است (' . $title . ') و نوبت‌دهی ندارد.';
	}

	/**
	 * The Persian sentence a refused booking shows, naming the holiday.
	 */
	public function closure_message( int $clinic_id, string $gregorian_date ): string {
		$row = $this->find_by_date( $clinic_id, $gregorian_date );
		if ( $row === null ) {
			return '';
		}
		$jalali = Jalali::format_display_ymd( (string) $row['holiday_date'] );

		return 'مطب‌بان در تاریخ ' . $jalali . ' تعطیل است (' . (string) $row['title'] . ')؛ برای این تاریخ نوبت ثبت نمی‌شود. تاریخ دیگری انتخاب کنید.';
	}

	/**
	 * The holidays of this Clinic, newest date first, with a Jalali label added.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function all_for_clinic( int $clinic_id ): array {
		$rows = $this->db->fetchAll(
			'SELECT * FROM ' . $this->db->table( 'cpms_clinic_holidays' )
				. ' WHERE clinic_id = %d ORDER BY holiday_date DESC',
			[ $clinic_id ]
		);

		$list = [];
		foreach ( ( is_array( $rows ) ? $rows : [] ) as $row ) {
			$row['holiday_jalali'] = Jalali::format_display_ymd( (string) $row['holiday_date'] );
			$list[]                = $row;
		}

		return $list;
	}

	/**
	 * The appointments already booked on a closed date, for the warning list.
	 *
	 * Nothing here cancels or changes an appointment. The screen shows them and
	 * the practice manager decides what to do.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function appointments_on( int $clinic_id, string $gregorian_date ): array {
		$rows = $this->db->fetchAll(
			'SELECT a.id, a.slot_date, a.slot_time, a.status,'
				. ' TRIM(CONCAT(COALESCE(p.first_name, \'\'), \' \', COALESCE(p.last_name, \'\'))) AS patient_name,'
				. ' c.full_name AS clinician_name'
				. ' FROM ' . $this->db->table( 'cpms_appointments' ) . ' a'
				. ' LEFT JOIN ' . $this->db->table( 'cpms_patients' ) . ' p ON p.id = a.patient_id'
				. ' LEFT JOIN ' . $this->db->table( 'cpms_clinicians' ) . ' c ON c.id = a.clinician_id'
				. ' WHERE a.clinic_id = %d AND a.slot_date = %s'
				. ' AND a.status IN (\'pending\', \'confirmed\')'
				. ' ORDER BY a.slot_time ASC',
			[ $clinic_id, $gregorian_date ]
		);

		return is_array( $rows ) ? array_values( $rows ) : [];
	}

	/**
	 * Read a Jalali date the reader typed and return the stored Gregorian date.
	 *
	 * @throws RuntimeException when the text is not a real Jalali date.
	 */
	public function to_gregorian( string $jalali_date ): string {
		$latin = self::latin_digits( trim( $jalali_date ) );
		$parts = preg_split( '#[/\-.\s]+#', $latin );
		if ( ! is_array( $parts ) || count( $parts ) !== 3 ) {
			throw new RuntimeException( 'تاریخ را به شکل ۱۴۰۴/۰۱/۰۱ وارد کنید.' );
		}
		$jy = (int) $parts[0];
		$jm = (int) $parts[1];
		$jd = (int) $parts[2];
		if ( ! Jalali::isValidJalaliDate( $jy, $jm, $jd ) ) {
			throw new RuntimeException( 'این تاریخ شمسی معتبر نیست.' );
		}
		try {
			$gy = Jalali::toGregorian( $jy, $jm, $jd );
		} catch ( \DomainException $e ) {
			throw new RuntimeException( 'این تاریخ شمسی معتبر نیست.' );
		}

		return sprintf( '%04d-%02d-%02d', $gy[0], $gy[1], $gy[2] );
	}

	/**
	 * Persian and Arabic-Indic digits folded to Latin so the parser can read them.
	 *
	 * The reader types Jalali dates with a Persian keyboard, so ۱۴۰۴ arrives as
	 * those characters and not as 1404.
	 */
	public static function latin_digits( string $text ): string {
		$persian = [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ];
		$arabic  = [ '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' ];
		$latin   = [ '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' ];

		return str_replace( array_merge( $persian, $arabic ), array_merge( $latin, $latin ), $text );
	}

	/**
	 * @throws RuntimeException when the title is empty.
	 */
	private function clean_title( string $title ): string {
		$clean = trim( $title );
		if ( $clean === '' ) {
			throw new RuntimeException( 'عنوان تعطیلی را بنویسید.' );
		}

		return mb_substr( $clean, 0, self::TITLE_MAX );
	}

	private function clean_note( string $note ): string {
		return mb_substr( trim( $note ), 0, self::NOTE_MAX );
	}
}
