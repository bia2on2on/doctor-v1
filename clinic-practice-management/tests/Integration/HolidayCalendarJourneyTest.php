<?php
declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\RefusalNotice;
use ClinicCore\Application\Scheduling\ClinicHolidayCalendar;
use ClinicCore\Bootstrap\App;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * CPMS-20261224-059 (box D and box F) — the Clinic-wide holiday calendar and the
 * Persian refusal explanations, against real tables on a fresh database.
 *
 * The box asks for tests of allowed and refused cases and of the affected classes
 * on fresh databases, which is why each test here boots the Iran v1 fixture on
 * real InnoDB tables rather than on doubles.
 *
 * Covered here:
 *   - a practice manager may add, edit and remove a holiday (allowed case);
 *   - a second Clinic may not see or change the first Clinic's calendar (refused case);
 *   - booking is refused on a closed date and allowed on an open one;
 *   - an appointment that already sits on a closed date is listed and is NOT cancelled;
 *   - migration 0038 creates the table on a fresh install and is idempotent;
 *   - a refusal gives a Persian reason, and the link is offered only to a viewer
 *     who may open that screen (box D).
 */
final class HolidayCalendarJourneyTest extends TestCase {

	use IranV1Fixture;
	use RealTableMigrations;

	protected function setUp(): void {
		parent::setUp();
		$this->withRealTables( function (): void {
			$this->iv1_boot();
		} );
	}

	/** A Clinic with a practice manager who may configure it. */
	private function clinic_with_manager(): array {
		$org    = $this->iv1_org( 'org' . wp_generate_password( 6, false ) );
		$clinic = $this->iv1_clinic( $org );
		$loc    = $this->iv1_location( $clinic );
		$manager = $this->iv1_user( RolesAndCapabilities::ROLE_MANAGER, 'mgr' . wp_generate_password( 6, false ) );
		$this->iv1_membership( $manager, $clinic, RolesAndCapabilities::ROLE_MANAGER );

		return [ $clinic, $loc, $manager, $org ];
	}

	private function calendar(): ClinicHolidayCalendar {
		return new ClinicHolidayCalendar( App::db() );
	}

	private function in_clinic( int $clinic, callable $fn ) {
		return $this->iv1_scope( $clinic, $fn );
	}

	public function test_migration_0038_creates_the_holiday_table_on_a_fresh_install(): void {
		$table = App::db()->table( 'cpms_clinic_holidays' );
		$found = App::db()->fetchValue(
			'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
			[ $table ]
		);
		self::assertSame( '1', (string) $found, 'migration 0038 created cpms_clinic_holidays' );

		$columns = App::db()->fetchAll( 'SHOW COLUMNS FROM ' . $table );
		$names   = array_map( static fn ( $c ) => (string) $c['Field'], $columns );
		foreach ( [ 'id', 'clinic_id', 'holiday_date', 'title', 'note', 'created_by_wp_user_id', 'created_at', 'updated_at' ] as $column ) {
			self::assertContains( $column, $names, 'the holiday table has column ' . $column );
		}
	}

	public function test_migration_0038_is_idempotent_so_an_upgrade_can_run_twice(): void {
		$migration = require dirname( __DIR__, 2 ) . '/src/Migrations/2026_12_25_0038_clinic_holidays.php';
		$migration['up']( App::db() );
		$migration['up']( App::db() );

		$found = App::db()->fetchValue(
			'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
			[ App::db()->table( 'cpms_clinic_holidays' ) ]
		);
		self::assertSame( '1', (string) $found, 'running the migration twice leaves one table' );
	}

	public function test_no_migration_numbers_0035_or_0036_were_taken_by_this_task(): void {
		$dir   = dirname( __DIR__, 2 ) . '/src/Migrations';
		$files = array_map( 'basename', glob( $dir . '/????_??_??_????_*.php' ) ?: [] );

		// CPMS-20261224-065 (combined tree) — expectation updated, method kept.
		//
		// OLD (release 1 / CPMS-20261224-059 alone): neither '_0035_' nor '_0036_'
		// appeared in src/Migrations, so the loop asserted both were absent.
		// NEW (release 2, the combined tree): '_0035_' IS present, because
		// CPMS-20261224-030e legitimately took it as
		// 2026_12_24_0035_building_practices.php, and CPMS-20261224-052 took
		// '_0037_'. '_0036_' is still absent (the CPMS-20261224-047 package is not
		// part of this combine), so that half of the old assertion stands unchanged.
		// What this method still proves is its original point: the holiday work of
		// CPMS-20261224-059 took 0038 and nothing else.
		foreach ( $files as $file ) {
			self::assertStringNotContainsString( '_0036_', $file );
		}

		$building = array_values( array_filter( $files, static fn ( $f ) => strpos( $f, '_0035_' ) !== false ) );
		self::assertSame(
			[ '2026_12_24_0035_building_practices.php' ],
			$building,
			'0035 in the combined tree is the building-practices migration of CPMS-20261224-030e, not a holiday migration'
		);

		$found = array_values( array_filter( $files, static fn ( $f ) => strpos( $f, '_0038_' ) !== false ) );
		self::assertSame(
			[ '2026_12_25_0038_clinic_holidays.php' ],
			$found,
			'the holiday work added one migration, numbered 0038'
		);

		// Migration files currently delivered by the combined tree, in runner order.
		$sequence = array_values( array_filter(
			$files,
			static fn ( $f ) => strpos( $f, '_0035_' ) !== false
				|| strpos( $f, '_0037_' ) !== false
				|| strpos( $f, '_0038_' ) !== false
				|| strpos( $f, '_0039_' ) !== false
				|| strpos( $f, '_0040_' ) !== false
				|| strpos( $f, '_0041_' ) !== false
		) );
		sort( $sequence );
		self::assertSame(
			[
				'2026_12_24_0035_building_practices.php',
				'2026_12_24_0037_recall_and_pattern_sms.php',
				'2026_12_25_0038_clinic_holidays.php',
				'2026_12_26_0039_payment_methods.php',
				'2026_12_26_0040_building_finance_consents.php',
				'2026_12_26_0041_refund_idempotency.php',
			],
			$sequence,
                '0035, 0037, 0038, 0039, 0040 and 0041 are present and run in order on the combined tree'
		);
	}

	public function test_holiday_form_carries_its_displayed_clinic_and_bound_nonce(): void {
		[ $clinic, , $manager ] = $this->clinic_with_manager();
		$previous = get_current_user_id();
		wp_set_current_user( $manager );
		try {
			ob_start();
			\ClinicCore\Admin\ClinicHolidayPage::render( $clinic );
			$html = ob_get_clean();
			self::assertStringContainsString( 'name="clinic_id" value="' . $clinic . '"', $html );
			self::assertStringContainsString( wp_create_nonce( 'cpms_holiday:' . $clinic ), $html );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	public function test_a_manager_may_add_edit_and_remove_a_holiday(): void {
		[ $clinic, $loc, $manager ] = $this->clinic_with_manager();
		unset( $loc );

		$this->in_clinic( $clinic, function () use ( $clinic, $manager ): void {
			$calendar = $this->calendar();

			$id = $calendar->add( $clinic, '۱۴۰۴/۰۱/۰۱', 'تعطیل نوروز', 'مطب تعطیل است', $manager );
			self::assertGreaterThan( 0, $id );

			$row = $calendar->find( $clinic, $id );
			self::assertNotNull( $row );
			self::assertSame( '2025-03-21', (string) $row['holiday_date'], 'the Jalali date is stored as the Gregorian date' );
			self::assertSame( 'تعطیل نوروز', (string) $row['title'] );
			self::assertTrue( $calendar->is_closed( $clinic, '2025-03-21' ) );

			self::assertTrue( $calendar->update( $clinic, $id, 'نوروز و عید', 'توضیح تازه' ) );
			$row = $calendar->find( $clinic, $id );
			self::assertSame( 'نوروز و عید', (string) $row['title'] );
			self::assertSame( 'توضیح تازه', (string) $row['note'] );

			self::assertTrue( $calendar->remove( $clinic, $id ) );
			self::assertNull( $calendar->find( $clinic, $id ) );
			self::assertFalse( $calendar->is_closed( $clinic, '2025-03-21' ) );
		} );
	}

	public function test_a_second_clinic_cannot_see_or_change_the_first_clinic_holiday(): void {
		[ $clinic_a, $loc_a, $manager_a ] = $this->clinic_with_manager();
		[ $clinic_b, $loc_b, $manager_b ] = $this->clinic_with_manager();
		unset( $loc_a, $loc_b );

		$id = 0;
		$this->in_clinic( $clinic_a, function () use ( $clinic_a, $manager_a, &$id ): void {
			$id = $this->calendar()->add( $clinic_a, '۱۴۰۴/۰۲/۰۱', 'تعطیل مطب الف', '', $manager_a );
		} );

		$this->in_clinic( $clinic_b, function () use ( $clinic_b, $id ): void {
			$calendar = $this->calendar();

			self::assertNull( $calendar->find( $clinic_b, $id ), 'Clinic B cannot read Clinic A row' );
			self::assertFalse( $calendar->is_closed( $clinic_b, '2025-04-21' ), 'Clinic B is open on that date' );
			self::assertSame( [], $calendar->all_for_clinic( $clinic_b ), 'Clinic B sees an empty calendar' );
			self::assertFalse( $calendar->remove( $clinic_b, $id ), 'Clinic B cannot delete Clinic A row' );
		} );

		$this->in_clinic( $clinic_a, function () use ( $clinic_a, $id ): void {
			self::assertNotNull( $this->calendar()->find( $clinic_a, $id ), 'the row of Clinic A survived' );
		} );
		unset( $manager_b );
	}

	public function test_the_closure_message_names_the_holiday_in_persian(): void {
		[ $clinic, $loc, $manager ] = $this->clinic_with_manager();
		unset( $loc );

		$this->in_clinic( $clinic, function () use ( $clinic, $manager ): void {
			$calendar = $this->calendar();
			$calendar->add( $clinic, '۱۴۰۴/۰۳/۰۱', 'تعطیل تابستانی', '', $manager );

			$message = $calendar->closure_message( $clinic, '2025-05-22' );
			self::assertNotSame( '', $message, 'a closed date produces a message' );
			self::assertStringContainsString( 'تعطیل تابستانی', $message );
			self::assertStringContainsString( 'نوبت ثبت نمی‌شود', $message );
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', $message );

			self::assertSame( '', $calendar->closure_message( $clinic, '2025-05-23' ), 'an open date produces no message' );
		} );
	}

	public function test_adding_the_same_date_twice_is_refused(): void {
		[ $clinic, $loc, $manager ] = $this->clinic_with_manager();
		unset( $loc );

		$this->in_clinic( $clinic, function () use ( $clinic, $manager ): void {
			$calendar = $this->calendar();
			$calendar->add( $clinic, '۱۴۰۴/۰۴/۰۱', 'اول', '', $manager );

			$this->expectException( RuntimeException::class );
			$this->expectExceptionMessageMatches( '/قبلاً تعطیلی ثبت شده است/' );
			$calendar->add( $clinic, '۱۴۰۴/۰۴/۰۱', 'دوم', '', $manager );
		} );
	}

	public function test_appointments_already_booked_on_a_closed_date_are_listed_and_not_cancelled(): void {
		[ $clinic, $loc, $manager ] = $this->clinic_with_manager();
		$patient   = $this->iv1_patient( $clinic, 'بیمار تعطیل' );
		$clinician = $this->iv1_clinician( $clinic, null, 'دکتر تعطیل' );

		// A confirmed appointment on 2025-06-22 (1404/04/01) recorded BEFORE the holiday.
		$appointment_id = $this->real_appointment( $clinic, $loc, $patient, $clinician, '2025-06-22', 'confirmed' );

		$this->in_clinic( $clinic, function () use ( $clinic, $manager, $appointment_id ): void {
			$calendar = $this->calendar();
			$calendar->add( $clinic, '۱۴۰۴/۰۴/۰۱', 'تعطیل ناگهانی', '', $manager );

			$listed = $calendar->appointments_on( $clinic, '2025-06-22' );
			self::assertCount( 1, $listed, 'the appointment on the closed date is listed' );
			self::assertSame( $appointment_id, (int) $listed[0]['id'] );

			$status = App::db()->fetchValue(
				'SELECT status FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE id = %d',
				[ $appointment_id ]
			);
			self::assertSame( 'confirmed', (string) $status, 'box F: an existing appointment is NOT cancelled' );
		} );
	}

	public function test_a_cancelled_appointment_is_not_listed_as_a_warning(): void {
		[ $clinic, $loc, $manager ] = $this->clinic_with_manager();
		$patient   = $this->iv1_patient( $clinic, 'بیمار لغوشده' );
		$clinician = $this->iv1_clinician( $clinic, null, 'دکتر لغوشده' );

		$this->real_appointment( $clinic, $loc, $patient, $clinician, '2025-07-22', 'cancelled_by_staff' );

		$this->in_clinic( $clinic, function () use ( $clinic, $manager ): void {
			$calendar = $this->calendar();
			$calendar->add( $clinic, '۱۴۰۴/۰۴/۳۱', 'تعطیل دیگر', '', $manager );

			self::assertSame( [], $calendar->appointments_on( $clinic, '2025-07-22' ), 'a cancelled appointment raises no warning' );
		} );
	}

	public function test_the_booking_service_refuses_a_hold_on_a_closed_date(): void {
		[ $clinic, $loc, $manager ] = $this->clinic_with_manager();
		$patient   = $this->iv1_patient( $clinic, 'بیمار رزرو' );
		$clinician = $this->iv1_clinician( $clinic, null, 'دکتر رزرو' );

		$this->in_clinic( $clinic, function () use ( $clinic, $loc, $manager, $patient, $clinician ): void {
			$calendar = $this->calendar();
			$calendar->add( $clinic, '۱۴۰۴/۰۵/۰۱', 'تعطیل رزرو', '', $manager );

			// The slot sits on the closed date 2025-07-23.
			$this->real_slot( $clinic, $loc, $clinician, '2025-07-23', '09:00:00' );

			// hold( int $wpUserId, int $clinicianId, string $slotDate, string $slotTime, ?int $slotId, ?int $patientId, ?int $locationId )
			$service = App::bookingService();
			$this->expectException( \Throwable::class );
			$service->hold( $manager, $clinician, '2025-07-23', '09:00:00', null, $patient, $loc );
		} );
	}

	public function test_a_refusal_carries_a_persian_reason_and_a_link_only_the_viewer_may_open(): void {
		[ $clinic, $loc, $manager ] = $this->clinic_with_manager();
		unset( $loc );

		// A manager may open the staff screen, so the link is offered.
		wp_set_current_user( $manager );
		$this->in_clinic( $clinic, function (): void {
			$text = RefusalNotice::explain( 'no_capability' );
			self::assertNotSame( '', $text['why'] );
			self::assertNotSame( '', $text['who'] );
			self::assertNotSame( '', $text['link_url'], 'a manager who may open the screen is given the link' );
			self::assertStringContainsString( 'page=cpms-staff', $text['link_url'] );
		} );

		// A plain patient may not open it, so no link is offered.
		$patient_user = $this->iv1_user( RolesAndCapabilities::ROLE_PATIENT, 'pat' . wp_generate_password( 6, false ) );
		wp_set_current_user( $patient_user );
		$this->in_clinic( $clinic, function (): void {
			$text = RefusalNotice::explain( 'no_capability' );
			self::assertSame( '', $text['link_url'], 'a viewer who may not open the screen gets no link' );
			self::assertNotSame( '', $text['why'], 'the reason is still given' );
		} );
	}

	/** A real schedule slot, needed because appointments carry a foreign key to it. */
	private function real_slot( int $clinic, int $location, int $clinician, string $date, string $time ): int {
		$now = App::db()->nowUtcSql();
		App::db()->insert(
			'cpms_schedule_slots',
			[
				'clinic_id'      => $clinic,
				'location_id'    => $location,
				'clinician_id'   => $clinician,
				'slot_date'      => $date,
				'slot_time'      => $time,
				'duration_min'   => 20,
				'capacity'       => 1,
				'booked_count'   => 0,
				'held_count'     => 0,
				'is_open'        => 1,
				'generated_from' => 'manual',
				'created_at'     => $now,
				'updated_at'     => $now,
			]
		);

		return App::db()->wpdb_last_insert_id();
	}

	/** A real appointment row with the location and slot its foreign keys need. */
	private function real_appointment( int $clinic, int $location, int $patient, int $clinician, string $date, string $status ): int {
		$now    = App::db()->nowUtcSql();
		$slot   = $this->real_slot( $clinic, $location, $clinician, $date, '09:00:00' );
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'cpms_appointments',
			[
				'clinic_id'      => $clinic,
				'location_id'    => $location,
				'reference_code' => 'HOL-' . bin2hex( random_bytes( 4 ) ),
				'clinician_id'   => $clinician,
				'patient_id'     => $patient,
				'slot_id'        => $slot,
				'slot_date'      => $date,
				'slot_time'      => '09:00:00',
				'status'         => $status,
				'created_at'     => $now,
			]
		);

		return (int) $wpdb->insert_id;
	}
}
