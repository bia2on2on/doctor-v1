<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use ClinicCore\Tests\Integration\Fixtures\RecordingSmsProvider;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/RecordingSmsProvider.php';

final class SmsDeliveredPrivacyTest extends WP_UnitTestCase {
    use RealTableMigrations;
    use \ClinicCore\Tests\Support\SignedExpirationFixture;

    /** @dataProvider privacyEvents */
    public function testServiceDeliveredTemplatePrivacy( string $event, string $expected ): void {
        $this->withRealTables( static fn () => App::migrations()->migrate() );
        $this->installSignedExpiration( time() + 86400 );
        $recorder = new RecordingSmsProvider();
        App::providers()->register( $recorder );
        $nid = PatientTwoProofTestHelper::next_valid_national_id();
        self::assertTrue( App::db()->insert( 'cpms_patients', [ 'clinic_id' => 1, 'mrn' => 'DEL-' . substr( wp_generate_uuid4(), 0, 24 ), 'first_name' => 'Synthetic', 'last_name' => 'Delivery', 'national_id' => $nid, 'mobile' => '09123450001', 'status' => 'active', 'created_at' => App::db()->nowUtcSql(), 'updated_at' => App::db()->nowUtcSql() ] ) );
        $patient = App::db()->wpdb_last_insert_id();
        self::assertSame( $nid, App::db()->fetchValue( 'SELECT national_id FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $patient ] ) );
        $secret = 'SYNTHETIC-DELIVERY-CREDENTIAL';
        $user = self::factory()->user->create();
        $token = \WP_Session_Tokens::get_instance( $user )->create( time() + 3600 );
        self::assertNotEmpty( \WP_Session_Tokens::get_instance( $user )->get( $token ) );
        $settings = App::settingsFactory()->forClinic( 1 );
        $settings->set( 'sms.provider', RecordingSmsProvider::ID );
        $settings->set( 'sms.templates', [] );
        $settings->set( 'sms.auth', [ 'method' => 'api_key', 'fields' => [ 'api_key' => [ 'sealed' => App::vault()->encrypt( $secret ), 'last4' => 'TIAL' ] ] ] );
        Settings::flushCache();
        $vars = [ 'otp_code' => '482915', 'patient_name' => 'Synthetic ' . $nid, 'doctor_name' => 'Doctor', 'appointment_date' => '1405/09/10', 'appointment_time' => '12:30', 'clinic_name' => 'SyntheticClinic ' . $nid ];
        try {
            $result = App::smsService()->sendEvent( 1, $event, '09123450001', $vars, inline: true, overrideText: 'پیام آزمایشی سیستم مطب' );
            self::assertSame( 'SENT', $result['status'] );
            self::assertCount( 1, $recorder->invocations() );
            $sent = $recorder->lastInvocation();
            self::assertSame( $secret, $sent['creds']['api_key'] );
            self::assertSame( '09123450001', $sent['mobile'] );
            self::assertNotSame( '', $sent['message'] );
            self::assertStringContainsString( $expected, $sent['message'] );
            foreach ( [ $nid, $secret, $token ] as $forbidden ) {
                self::assertStringNotContainsString( $forbidden, $sent['message'] );
            }
        } finally {
            $settings->set( 'sms.provider', 'log' );
            $settings->set( 'sms.auth', [] );
            Settings::flushCache();
            remove_all_filters( 'cpms_license_public_key' );
        }
    }

    public static function privacyEvents(): array {
        return [
            'otp' => [ SmsEvents::OTP, '482915' ],
            'confirmed' => [ SmsEvents::APPT_CONFIRMED, 'تأیید شد' ],
            'reminder' => [ SmsEvents::APPT_REMINDER, 'یادآوری نوبت' ],
            'cancelled' => [ SmsEvents::APPT_CANCELLED, 'لغو شد' ],
            'rescheduled' => [ SmsEvents::APPT_RESCHEDULED, 'جابه‌جا شد' ],
            'follow_up' => [ SmsEvents::FOLLOW_UP, 'یادآوری پیگیری' ],
            'test_send' => [ \ClinicCore\Application\Notifications\SmsService::EVENT_TEST, 'پیام آزمایشی سیستم مطب' ],
            'binding' => [ SmsEvents::PATIENT_BINDING_VERIFIED, 'تأیید و متصل شد' ],
        ];
    }
}
