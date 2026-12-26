<?php
declare( strict_types=1 );

namespace ClinicCore\Tests\Unit\Admin;

use ClinicCore\Application\Sms\SmsSetupGuide;
use PHPUnit\Framework\TestCase;

/**
 * CPMS-20261224-059 (box A) — the SMS setup guide.
 *
 * These are pure data assertions: the guide must cover the four events the box
 * names, each provider the box lists, and each provider entry must carry an
 * https documentation URL, because the box says the steps come from official
 * documentation and that no API may be invented.
 */
final class SmsSetupGuideTest extends TestCase {

	public function test_the_four_pattern_events_the_box_names_are_covered(): void {
		$events = SmsSetupGuide::pattern_events();

		self::assertSame(
			[ 'otp', 'appointment_confirmed', 'appointment_reminder', 'recall' ],
			array_keys( $events ),
			'the box names recall, login code, booking confirmation and appointment reminder'
		);
		foreach ( $events as $id => $info ) {
			self::assertNotSame( '', trim( (string) $info['label'] ), $id . ' has a Persian label' );
			self::assertNotSame( '', trim( (string) $info['what'] ), $id . ' says what it sends' );
			self::assertNotSame( '', trim( (string) $info['why'] ), $id . ' says why it is needed' );
			self::assertNotSame( '', trim( (string) $info['ready_when'] ), $id . ' says when it is ready' );
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', (string) $info['label'], $id . ' label is Persian' );
		}
	}

	public function test_status_reports_ready_only_when_a_code_is_present(): void {
		$templates = [
			'otp'                  => [ 'template_id' => '12345' ],
			'appointment_confirmed' => [ 'template_id' => '' ],
			'appointment_reminder' => [ 'template_id' => '   ' ],
		];

		$status = SmsSetupGuide::status( $templates );
		$byId   = [];
		foreach ( $status as $row ) {
			$byId[ $row['event'] ] = $row;
		}

		self::assertTrue( $byId['otp']['ready'] );
		self::assertSame( '12345', $byId['otp']['code'] );
		self::assertFalse( $byId['appointment_confirmed']['ready'], 'an empty code counts as missing' );
		self::assertFalse( $byId['appointment_reminder']['ready'], 'a blank code counts as missing' );
		self::assertFalse( $byId['recall']['ready'], 'an absent event counts as missing' );
		self::assertCount( 4, $status );
	}

	public function test_all_ready_is_true_only_when_the_four_codes_are_present(): void {
		$full = [
			'otp'                  => [ 'template_id' => '1' ],
			'appointment_confirmed' => [ 'template_id' => '2' ],
			'appointment_reminder' => [ 'template_id' => '3' ],
			'recall'               => [ 'template_id' => '4' ],
		];

		self::assertTrue( SmsSetupGuide::all_ready( $full ) );
		self::assertSame( 4, SmsSetupGuide::ready_count( $full ) );

		unset( $full['recall'] );
		self::assertFalse( SmsSetupGuide::all_ready( $full ) );
		self::assertSame( 3, SmsSetupGuide::ready_count( $full ) );

		self::assertFalse( SmsSetupGuide::all_ready( [] ) );
		self::assertSame( 0, SmsSetupGuide::ready_count( [] ) );
	}

	public function test_the_providers_the_box_lists_are_covered_each_with_an_https_documentation_url(): void {
		$steps = SmsSetupGuide::provider_steps();

		foreach ( [ 'ippanel', 'kavenegar', 'melipayamak', 'smsir', 'farazsms', 'ghasedak', 'custom_connection' ] as $id ) {
			self::assertArrayHasKey( $id, $steps, $id . ' is one of the providers the box lists' );
			self::assertNotSame( '', trim( (string) $steps[ $id ]['key_where'] ), $id . ' says where the key comes from' );
			self::assertNotSame( '', trim( (string) $steps[ $id ]['pattern_where'] ), $id . ' says where the pattern code comes from' );
			self::assertNotSame( '', trim( (string) $steps[ $id ]['menu_note'] ), $id . ' is honest about menu names' );
		}

		foreach ( [ 'ippanel', 'kavenegar', 'melipayamak', 'smsir', 'farazsms', 'ghasedak' ] as $id ) {
			self::assertStringStartsWith(
				'https://',
				(string) $steps[ $id ]['docs' ],
				$id . ' quotes an https official documentation URL'
			);
		}
	}

	public function test_farazsms_is_not_described_as_ippanel(): void {
		$steps = SmsSetupGuide::provider_steps();

		self::assertStringContainsString( 'api.iranpayamak.com', (string) $steps['farazsms']['key_where'] );
		self::assertStringContainsString( 'docs.farazsms.com', (string) $steps['farazsms']['docs'] );
		self::assertStringNotContainsString( 'ippanel', strtolower( (string) $steps['farazsms']['docs'] ) );
		self::assertStringContainsString( 'edge.ippanel.com', 'https://edge.ippanel.com/v1' );
		self::assertStringContainsString( 'ippanelcom.github.io', (string) $steps['ippanel']['docs'] );
	}

	public function test_the_plain_statement_says_codes_are_needed_before_sending(): void {
		$statement = SmsSetupGuide::plain_statement();

		self::assertMatchesRegularExpression( '/[؀-ۿ]/', $statement );
		self::assertStringContainsString( 'کد ورود بیمار', $statement );
		self::assertStringContainsString( 'یادآور', $statement );
		self::assertStringContainsString( 'نمی‌شود', $statement );
	}

	public function test_the_guide_carries_steps_and_errors_in_persian(): void {
		$steps = SmsSetupGuide::general_steps();
		self::assertGreaterThanOrEqual( 5, count( $steps ) );
		foreach ( $steps as $step ) {
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', $step );
		}

		$errors = SmsSetupGuide::common_errors();
		self::assertGreaterThanOrEqual( 6, count( $errors ) );
		foreach ( $errors as $row ) {
			self::assertNotSame( '', trim( $row['symptom'] ) );
			self::assertNotSame( '', trim( $row['meaning'] ) );
			self::assertNotSame( '', trim( $row['fix'] ) );
			self::assertMatchesRegularExpression( '/[؀-ۿ]/', $row['fix'] );
		}
	}
}
