<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Domain\Sms\SmsTemplateException;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_UnitTestCase;

final class SmsEventConfigurationTest extends WP_UnitTestCase {
    use RealTableMigrations;
    use \ClinicCore\Tests\Support\SignedExpirationFixture;
    private RecordingSmsProvider $recorder;

    protected function setUp(): void {
        parent::setUp();
        $this->withRealTables( static fn () => App::migrations()->migrate() );
        App::resetScope();
        Settings::flushCache();
        $this->installSignedExpiration( time() + 86400 );
        $this->recorder = new RecordingSmsProvider();
        App::providers()->register( $this->recorder );
        App::settings()->set( 'sms.provider', RecordingSmsProvider::ID );
        App::settings()->set( 'sms.templates', [] );
    }

    protected function tearDown(): void {
        App::settings()->set( 'sms.provider', 'log' );
        App::settings()->set( 'sms.templates', [] );
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        remove_all_filters( 'cpms_license_public_key' );
        App::resetScope();
        Settings::flushCache();
        parent::tearDown();
    }

    private function event_fixture(): array {
        self::assertNotNull( App::db()->fetchRow( 'SELECT id FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [ 1 ] ) );
        return [ 'otp_code' => '482915', 'patient_name' => 'Synthetic', 'doctor_name' => 'Doctor', 'appointment_date' => '1405/09/10', 'appointment_time' => '12:30', 'clinic_name' => 'Clinic' ];
    }

    private function send_configured_event( string $event ): array {
        return App::smsService()->sendEvent( 1, $event, '09123450001', $this->event_fixture(), inline: true );
    }

    private function invalid_event_setting( string $event, ?bool $enabled, string $text, string $code ): void {
        $this->event_fixture();
        try {
            App::smsService()->saveTemplate( $event, '', 0, $enabled, $text );
            self::fail( 'setting accepted' );
        } catch ( SmsTemplateException $error ) {
            self::assertSame( $code, $error->apiCode(), 'code=' . $error->apiCode() );
        }
        self::assertTrue( App::smsService()->saveTemplate( $event, '', 0, true, '' )['ok'] );
        self::assertSame( 'SENT', $this->send_configured_event( $event )['status'] );
    }

    public function testServiceOtpDefaultEnabled(): void {
        self::assertSame( 'SENT', $this->send_configured_event( 'otp' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentConfirmedDefaultEnabled(): void {
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_confirmed' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentConfirmedDisabledAndEnabled(): void {
        $this->event_fixture();
        App::smsService()->saveTemplate( 'appointment_confirmed', '', 0, false );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'appointment_confirmed' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        App::smsService()->saveTemplate( 'appointment_confirmed', '', 0, true );
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_confirmed' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentCancelledDefaultEnabled(): void {
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_cancelled' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentCancelledDisabledAndEnabled(): void {
        $this->event_fixture();
        App::smsService()->saveTemplate( 'appointment_cancelled', '', 0, false );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'appointment_cancelled' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        App::smsService()->saveTemplate( 'appointment_cancelled', '', 0, true );
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_cancelled' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentRescheduledDefaultEnabled(): void {
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_rescheduled' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentRescheduledDisabledAndEnabled(): void {
        $this->event_fixture();
        App::smsService()->saveTemplate( 'appointment_rescheduled', '', 0, false );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'appointment_rescheduled' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        App::smsService()->saveTemplate( 'appointment_rescheduled', '', 0, true );
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_rescheduled' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentReminderDefaultEnabled(): void {
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_reminder' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceAppointmentReminderDisabledAndEnabled(): void {
        $this->event_fixture();
        App::smsService()->saveTemplate( 'appointment_reminder', '', 0, false );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'appointment_reminder' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        App::smsService()->saveTemplate( 'appointment_reminder', '', 0, true );
        self::assertSame( 'SENT', $this->send_configured_event( 'appointment_reminder' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceFollowUpReminderDefaultEnabled(): void {
        self::assertSame( 'SENT', $this->send_configured_event( 'follow_up_reminder' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceFollowUpReminderDisabledAndEnabled(): void {
        $this->event_fixture();
        App::smsService()->saveTemplate( 'follow_up_reminder', '', 0, false );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'follow_up_reminder' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        App::smsService()->saveTemplate( 'follow_up_reminder', '', 0, true );
        self::assertSame( 'SENT', $this->send_configured_event( 'follow_up_reminder' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServicePatientBindingVerifiedDefaultEnabled(): void {
        self::assertSame( 'SENT', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServicePatientBindingVerifiedDisabledAndEnabled(): void {
        $this->event_fixture();
        App::smsService()->saveTemplate( 'patient_binding_verified', '', 0, false );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        App::smsService()->saveTemplate( 'patient_binding_verified', '', 0, true );
        self::assertSame( 'SENT', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceOtpDisableRefused(): void {
        $this->invalid_event_setting( 'otp', false, '', 'CLINIC_SMS_OTP_REQUIRED' );
    }

    public function testServiceOtpMissingCodePlaceholderRefused(): void {
        $this->invalid_event_setting( 'otp', true, 'ورود', 'CLINIC_SMS_MISSING_VARIABLE' );
    }

    public function testServiceUnknownPlaceholderRefused(): void {
        $this->invalid_event_setting( 'otp', true, '{{otp_code}} {{private}}', 'CLINIC_SMS_UNKNOWN_VARIABLE' );
    }

    public function testServiceMissingAppointmentPlaceholderRefused(): void {
        $this->invalid_event_setting( 'appointment_confirmed', true, '{{patient_name}}', 'CLINIC_SMS_MISSING_VARIABLE' );
    }

    public function testServiceNestedPlaceholderRefused(): void {
        $this->invalid_event_setting( 'otp', true, '{{{otp_code}}}', 'CLINIC_SMS_TEMPLATE_INVALID' );
    }

    public function testServiceOtpLocalOverrideDelivered(): void {
        App::smsService()->saveTemplate( 'otp', '', 0, true, 'رمز جدید {{otp_code}}' );
        self::assertSame( 'SENT', $this->send_configured_event( 'otp' )['status'] );
        self::assertSame( 'رمز جدید 482915', $this->recorder->textSends[0]['message'] );
        $row = App::db()->fetchRow( 'SELECT message, vars_json FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' ORDER BY id DESC LIMIT 1' );
        self::assertStringNotContainsString( '482915', (string) wp_json_encode( $row ) );
    }

    public function testServiceProviderPatternPrecedesLocalText(): void {
        App::smsService()->saveTemplate( 'otp', 'pattern-one', 0, true, 'رمز جدید {{otp_code}}' );
        self::assertSame( 'SENT', $this->send_configured_event( 'otp' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        self::assertCount( 1, $this->recorder->templateSends );
        self::assertSame( 'pattern-one', $this->recorder->templateSends[0]['template_id'] );
        self::assertSame( '482915', $this->recorder->templateSends[0]['variables']['otp_code'] );
    }

    public function testServiceDisabledPrecedesProviderPatternAndLocalText(): void {
        $this->event_fixture();
        $text = '{{clinic_name}} متن محلی';
        App::smsService()->saveTemplate( 'patient_binding_verified', 'pattern-one', 0, false, $text );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        self::assertCount( 0, $this->recorder->textSends );
        self::assertCount( 0, $this->recorder->templateSends );
        App::smsService()->saveTemplate( 'patient_binding_verified', 'pattern-one', 0, true, $text );
        self::assertSame( 'SENT', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        self::assertCount( 1, $this->recorder->templateSends );
    }

    public function testServiceLocalOverrideRedactsNidDigits(): void {
        App::smsService()->saveTemplate( 'patient_binding_verified', '', 0, true, 'مرکز {{clinic_name}} 0012345678' );
        self::assertSame( 'SENT', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        self::assertStringNotContainsString( '0012345678', $this->recorder->textSends[0]['message'] );
        self::assertStringContainsString( 'مرکز Clinic', $this->recorder->textSends[0]['message'] );
    }

    public function testServiceCraftedStoredOtpDisabledStillDelivers(): void {
        $this->event_fixture();
        App::settings()->set( 'sms.templates', [ 'otp' => [ 'enabled' => false ], 'OTP' => [ 'enabled' => false ] ] );
        self::assertSame( 'SENT', $this->send_configured_event( 'otp' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceOvernightWindowMinuteBoundaries(): void {
        App::smsService()->save_sending_window( '21:30', '08:15', 0 );
        $service = App::notificationService();
        foreach ( [ '21:29:59' => false, '21:30:00' => true, '08:14:59' => true, '08:15:00' => false ] as $clock => $open ) {
            self::assertSame( $open, $service->smsQuietHoursOpen( 'UTC', new \DateTimeImmutable( '2026-11-10 ' . $clock, new \DateTimeZone( 'UTC' ) ) ), $clock );
        }
    }

    public function testServiceReminderContextDeduplicated(): void {
        $vars = $this->event_fixture();
        $first = App::smsService()->sendEvent( 1, 'appointment_reminder', '09123450001', $vars, 'appointment', 91827, true );
        $second = App::smsService()->sendEvent( 1, 'appointment_reminder', '09123450001', $vars, 'appointment', 91827, true );
        self::assertSame( 'SENT', $first['status'] );
        self::assertSame( $first['message_id'], $second['message_id'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceOmittedEnabledMeansEnabled(): void {
        $this->event_fixture();
        App::smsService()->saveTemplate( 'patient_binding_verified', '', 0, false );
        self::assertSame( 'SUPPRESSED', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        App::smsService()->saveTemplate( 'patient_binding_verified', '', 0 );
        self::assertSame( 'SENT', $this->send_configured_event( 'patient_binding_verified' )['status'] );
        self::assertCount( 1, $this->recorder->textSends );
    }

    public function testServiceBadWindowRejected(): void {
        $this->event_fixture();
        try {
            App::smsService()->save_sending_window( '25:00', '08:00', 0 );
            self::fail( 'window accepted' );
        } catch ( SmsTemplateException $error ) {
            self::assertSame( 'CLINIC_SMS_WINDOW_INVALID', $error->apiCode() );
        }
        self::assertTrue( App::smsService()->save_sending_window( '08:00', '21:00', 0 )['ok'] );
    }

    public function testServiceEqualWindowRejected(): void {
        $this->event_fixture();
        try {
            App::smsService()->save_sending_window( '08:00', '08:00', 0 );
            self::fail( 'window accepted' );
        } catch ( SmsTemplateException $error ) {
            self::assertSame( 'CLINIC_SMS_WINDOW_INVALID', $error->apiCode() );
        }
        self::assertTrue( App::smsService()->save_sending_window( '08:00', '21:00', 0 )['ok'] );
    }
}
