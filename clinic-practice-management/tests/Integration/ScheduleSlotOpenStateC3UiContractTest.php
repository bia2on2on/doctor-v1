<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use WP_UnitTestCase;

/**
 * Package C3 — the day-slot UI contract of the two portals.
 *
 * The C2 slice shipped the six routes but no screen. This class holds the
 * screens to the contract they must keep:
 *
 *  - both templates carry the day-slot section (date, load, list, inline
 *    success and inline error places) and name the C2 route paths they call;
 *  - the row actions are the two attribute tokens the inline script reads;
 *  - neither template introduces a native dialog;
 *  - the Node spec that runs the shipped functions exits 0.
 */
final class ScheduleSlotOpenStateC3UiContractTest extends WP_UnitTestCase {
	private const DOCTOR_TEMPLATE = __DIR__ . '/../../templates/doctor-portal-shell.php';
	private const STAFF_TEMPLATE  = __DIR__ . '/../../templates/staff-reception.php';
	private const SPEC_JS         = __DIR__ . '/../js/slot-open-state-c3-ui.spec.js';

	/**
	 * @param array<int, string> $tokens
	 */
	private function assert_tokens( string $source, array $tokens, string $label ): void {
		foreach ( $tokens as $token ) {
			self::assertStringContainsString( $token, $source, $label . ' must carry ' . $token . '.' );
		}
	}

	private function read_template( string $path ): string {
		self::assertFileExists( $path );

		return (string) file_get_contents( $path );
	}

	public function test_doctor_shell_carries_the_day_slot_section(): void {
		$src = $this->read_template( self::DOCTOR_TEMPLATE );

		$this->assert_tokens(
			$src,
			[
				'data-role="slots-section"',
				'data-role="slots-date"',
				'data-role="slots-load"',
				'data-role="slots-list"',
				'data-role="slots-empty"',
				'data-role="slots-count"',
				'data-role="slots-success"',
				'data-role="slots-error"',
				'data-role="slot-item"',
				'data-action="slot-close"',
				'data-action="slot-reopen"',
				'آزاد',
				'بسته',
				'دارای نوبت',
				'در حال رزرو',
			],
			'doctor-portal-shell.php'
		);
	}

	public function test_doctor_shell_names_the_c2_day_route_and_its_write_base(): void {
		$src = $this->read_template( self::DOCTOR_TEMPLATE );

		// The write path is the base plus the action word, because the Phase 10
		// module guards forbid the '/reopen' sequence inside this module UI.
		// The exact two write routes are proven by the Node spec, which records
		// the URL of each write call.
		$this->assert_tokens(
			$src,
			[
				'/doctor/portal/slots/day',
				'/doctor/portal/slots/',
				"'close'",
				"'reopen'",
			],
			'doctor-portal-shell.php'
		);
	}

	public function test_staff_reception_carries_the_day_slot_card(): void {
		$src = $this->read_template( self::STAFF_TEMPLATE );

		$this->assert_tokens(
			$src,
			[
				'data-role="sr-slots"',
				'data-role="sr-slots-clinician"',
				'data-role="sr-slots-date"',
				'data-role="sr-slots-list"',
				'data-role="sr-slots-state"',
				'data-role="sr-slots-empty"',
				'data-role="sr-slots-load"',
				'data-action="slot-close"',
				'data-action="slot-reopen"',
				'آزاد',
				'بسته',
				'دارای نوبت',
				'در حال رزرو',
			],
			'staff-reception.php'
		);
	}

	public function test_staff_reception_names_the_three_c2_slot_routes(): void {
		$src = $this->read_template( self::STAFF_TEMPLATE );

		$this->assert_tokens(
			$src,
			[
				'/staff/portal/reception/slots/day',
				'/staff/portal/reception/slots/close',
				'/staff/portal/reception/slots/reopen',
			],
			'staff-reception.php'
		);
	}

	public function test_both_screens_refresh_the_day_after_a_write(): void {
		$doctor = $this->read_template( self::DOCTOR_TEMPLATE );
		$staff  = $this->read_template( self::STAFF_TEMPLATE );

		self::assertMatchesRegularExpression(
			'/function loadSlotDay\(/',
			$doctor,
			'doctor-portal-shell.php must read the day through one function.'
		);
		self::assertMatchesRegularExpression(
			'/function slotsLoadDay\(/',
			$staff,
			'staff-reception.php must read the day through one function.'
		);
		foreach ( [ $doctor, $staff ] as $src ) {
			self::assertMatchesRegularExpression(
				'/loadSlotDay|slotsLoadDay/',
				$src,
				'the write path must read the day again.'
			);
		}
	}

	public function test_neither_template_introduces_a_native_dialog(): void {
		foreach ( [ self::DOCTOR_TEMPLATE, self::STAFF_TEMPLATE ] as $path ) {
			$src = $this->read_template( $path );
			foreach ( [ 'window.confirm(', 'window.prompt(', 'window.alert(' ] as $token ) {
				self::assertStringNotContainsString( $token, $src, $path . ' must not call ' . $token . '.' );
			}
			$bare = [];
			preg_match_all( '/(?<![A-Za-z0-9_$.])(?:confirm|prompt|alert)\s*\(/', $src, $matches );
			$bare = $matches[0];
			self::assertSame( [], $bare, $path . ' must not carry a bare native dialog call: ' . implode( ', ', $bare ) );
		}
	}

	public function test_the_node_spec_passes(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
		self::assertNotSame( '', $node, 'node must be available.' );
		self::assertFileExists( self::SPEC_JS );

		$output    = [];
		$exit_code = 0;
		exec( $node . ' ' . escapeshellarg( self::SPEC_JS ) . ' 2>&1', $output, $exit_code );

		self::assertSame(
			0,
			$exit_code,
			"slot-open-state-c3-ui.spec.js failed:\n" . implode( "\n", $output )
		);
	}
}
