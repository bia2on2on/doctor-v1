<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Recall\RecallService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Recall\RecallStatus;
use ClinicCore\Infrastructure\Sms\CustomEndpointGuard;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * The return reminder, end to end against a real database
 * (CPMS-20261224-052, box CHECKS: "new tests for allowed and refused access,
 * date math (month ends, Esfand), no duplicate send, auto-cancel").
 *
 * The Jalali date arithmetic itself is covered by the pure unit test
 * `ClinicCore\Tests\Unit\Recall\JalaliDateTest`; this class covers what only a
 * database can show: who is allowed in, what a second send does, and what a
 * booking does to a pending reminder.
 *
 * NOTE ON DELIVERY: the SMS side is NOT delivered to a handset anywhere in this
 * file. No real SMS account is contacted (box LIMITS: "Do not contact a real
 * SMS account").
 */
final class RecallJourneyTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use Fixtures\IranV1Fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables( function () {
            $this->iv1_boot();
        } );
    }

    protected function tearDown(): void
    {
        CustomEndpointGuard::set_resolver( null );
        parent::tearDown();
    }

    // ================================================================
    // B2 — allowed and refused access
    // ================================================================

    public function test_a_doctor_may_record_a_return_for_their_own_patient_only(): void
    {
        $org    = $this->iv1_org();
        $clinic = $this->iv1_clinic( $org );
        $loc    = $this->iv1_location( $clinic );

        // Two doctors, so the existing own-patient rule narrows each of them.
        $doctorAUser = $this->iv1_user( 'subscriber', 'doca' );
        $doctorBUser = $this->iv1_user( 'subscriber', 'docb' );
        $clinA       = $this->iv1_clinician( $clinic, $doctorAUser, 'دکتر الف' );
        $clinB       = $this->iv1_clinician( $clinic, $doctorBUser, 'دکتر ب' );
        $this->iv1_membership( $doctorAUser, $clinic, 'cpms_doctor' );
        $this->iv1_membership( $doctorBUser, $clinic, 'cpms_doctor' );

        $patientOfA = $this->iv1_patient( $clinic, 'بیمار الف' );
        $patientOfB = $this->iv1_patient( $clinic, 'بیمار ب' );
        $this->iv1_visit( $clinic, $loc, $patientOfA, $clinA );
        $this->iv1_visit( $clinic, $loc, $patientOfB, $clinB );

        $access = App::recall_access();

        // ALLOWED: doctor A, own patient, own clinician profile.
        self::assertTrue(
            $access->may_write( $doctorAUser, $clinic, $patientOfA, $clinA ),
            'a doctor records a return for their own patient'
        );

        // REFUSED: doctor A reaching doctor B's patient.
        self::assertFalse(
            $access->may_write( $doctorAUser, $clinic, $patientOfB, $clinB ),
            'a doctor must not record a return for another doctor\'s patient'
        );

        // REFUSED: doctor A recording against doctor B's clinician profile.
        self::assertFalse(
            $access->may_write( $doctorAUser, $clinic, $patientOfA, $clinB ),
            'a doctor must not record a return in another doctor\'s name'
        );
    }

    public function test_a_secretary_may_record_a_return_for_their_own_practice_only(): void
    {
        $org      = $this->iv1_org();
        $clinicA  = $this->iv1_clinic( $org );
        $clinicB  = $this->iv1_clinic( $org );
        $locA = $this->iv1_location( $clinicA );
        $this->iv1_location( $clinicB );

        $doctorUser = $this->iv1_user( 'subscriber', 'doc' );
        $clin       = $this->iv1_clinician( $clinicA, $doctorUser, 'دکتر' );
        $this->iv1_membership( $doctorUser, $clinicA, 'cpms_doctor' );

        $patientA = $this->iv1_patient( $clinicA, 'بیمار الف' );
        $this->iv1_visit( $clinicA, $locA, $patientA, $clin );

        $secretary = $this->iv1_user( 'subscriber', 'sec' );
        $this->iv1_membership( $secretary, $clinicA, 'cpms_secretary' );

        $outsider = $this->iv1_user( 'subscriber', 'out' );
        $this->iv1_membership( $outsider, $clinicB, 'cpms_secretary' );

        $access = App::recall_access();

        // ALLOWED: secretary of clinic A, patient of clinic A.
        self::assertTrue(
            $access->may_write( $secretary, $clinicA, $patientA, $clin ),
            'a secretary of the same practice may record the return (box B2)'
        );
        self::assertTrue( $access->may_list( $secretary, $clinicA ) );
        // A secretary is not clinician-limited: they see the whole practice.
        self::assertNull( $access->list_clinician_limit( $secretary, $clinicA ) );

        // REFUSED: secretary of clinic B has no standing in clinic A.
        self::assertFalse( $access->may_write( $outsider, $clinicA, $patientA, $clin ) );
        self::assertFalse( $access->may_list( $outsider, $clinicA ) );
        self::assertFalse( $access->may_read_patient( $outsider, $clinicA, $patientA ) );
    }

    public function test_a_user_with_no_practice_membership_is_refused(): void
    {
        $org    = $this->iv1_org();
        $clinic = $this->iv1_clinic( $org );
        $loc    = $this->iv1_location( $clinic );
        $doctorUser = $this->iv1_user( 'subscriber', 'doc' );
        $clin       = $this->iv1_clinician( $clinic, $doctorUser, 'دکتر' );
        $this->iv1_membership( $doctorUser, $clinic, 'cpms_doctor' );
        $patient = $this->iv1_patient( $clinic, 'بیمار' );
        $this->iv1_visit( $clinic, $loc, $patient, $clin );

        // A site administrator with NO membership in this Clinic.
        $stranger = $this->iv1_user( 'administrator', 'stranger' );

        $access = App::recall_access();
        self::assertFalse( $access->may_write( $stranger, $clinic, $patient, $clin ) );
        self::assertFalse( $access->may_list( $stranger, $clinic ) );
        self::assertFalse( $access->may_read_patient( $stranger, $clinic, $patient ) );
        self::assertSame( 0, $access->list_clinician_limit( $stranger, $clinic ), 'limited and owns nothing' );
    }

    public function test_a_patient_role_gets_no_access_to_the_recall_screens(): void
    {
        $org    = $this->iv1_org();
        $clinic = $this->iv1_clinic( $org );
        $loc    = $this->iv1_location( $clinic );
        $doctorUser = $this->iv1_user( 'subscriber', 'doc' );
        $clin       = $this->iv1_clinician( $clinic, $doctorUser, 'دکتر' );
        $this->iv1_membership( $doctorUser, $clinic, 'cpms_doctor' );
        $patient = $this->iv1_patient( $clinic, 'بیمار' );
        $this->iv1_visit( $clinic, $loc, $patient, $clin );

        $patientUser = $this->iv1_user( 'subscriber', 'pat' );
        $this->iv1_membership( $patientUser, $clinic, 'cpms_patient' );

        $access = App::recall_access();
        self::assertFalse( $access->may_list( $patientUser, $clinic ) );
        self::assertFalse( $access->may_read_patient( $patientUser, $clinic, $patient ) );
    }

    // ================================================================
    // B4 — create, change, cancel, history
    // ================================================================

    public function test_read_only_panel_keeps_history_and_guidance(): void {
        [ $clinic, $patient, $clin, $doctor ] = $this->fixture();
        wp_set_current_user( $doctor );
        App::recall_service()->create( [
            'clinic_id' => $clinic, 'patient_id' => $patient, 'clinician_id' => $clin,
            'preset' => RecallPresetKeys::MONTH_1, 'reason' => 'پیگیری فشار خون',
            'actor_user_id' => $doctor, 'actor_role' => 'cpms_doctor', 'today_jalali' => '1404/07/01',
        ] );
        $other = $this->iv1_clinician( $clinic, $this->iv1_user( 'subscriber', 'other' ), 'پزشک دیگر' );
        self::assertTrue( App::recall_access()->may_read_patient( $doctor, $clinic, $patient ) );
        self::assertFalse( App::recall_access()->may_write( $doctor, $clinic, $patient, $other ) );
        ob_start();
        \ClinicCore\Admin\RecallPanel::render_patient_panel( $doctor, $clinic, $patient, $other );
        $html = (string) ob_get_clean();
        self::assertStringContainsString( 'از مدیر مطب بخواهید', $html );
        self::assertStringContainsString( 'notice notice-warning inline', $html );
        self::assertStringContainsString( 'تاریخچهٔ برگشت‌ها', $html );
        self::assertStringContainsString( 'پیگیری فشار خون', $html );
        self::assertStringNotContainsString( 'cpms_recall_save', $html );
        self::assertStringNotContainsString( 'cpms_recall_cancel', $html );
    }

    public function test_create_change_and_cancel_keep_one_row_and_a_readable_history(): void
    {
        [ $clinic, $patient, $clin, $doctorUser ] = $this->fixture();

        $service = new RecallService( App::db() );

        $row = $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clin,
            'preset'        => RecallPresetKeys::MONTH_1,
            'reason'        => 'کنترل فشار خون',
            'actor_user_id' => $doctorUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );

        self::assertSame( '1404/08/01', (string) $row['due_jalali'] );
        self::assertSame( RecallStatus::WAITING, (string) $row['status'] );
        self::assertSame( 'کنترل فشار خون', (string) $row['reason_private'] );

        // B1 — the private reason is kept out of the SMS variables.
        $vars = $service->sms_variables( $row, 'سارا', 'دکتر الف', 'مطب' );
        self::assertArrayNotHasKey( 'reason_private', $vars );
        self::assertNotContains( 'کنترل فشار خون', $vars, 'the private reason must not reach the message' );

        // Change it to three months.
        $changed = $service->change( $clinic, (int) $row['id'], [ 'preset' => RecallPresetKeys::MONTH_3 ], '1404/07/01' );
        self::assertSame( '1404/10/01', (string) $changed['due_jalali'] );
        self::assertSame( RecallStatus::WAITING, (string) $changed['status'] );

        // Cancel it.
        $cancelled = $service->cancel( $clinic, (int) $row['id'] );
        self::assertSame( RecallStatus::CANCELLED, (string) $cancelled['status'] );
        self::assertSame( RecallStatus::CANCEL_REASON_MANUAL, (string) $cancelled['cancelled_reason'] );

        // The history still shows the whole trail.
        $history = $service->history( $clinic, $patient );
        self::assertCount( 1, $history );
        self::assertSame( RecallStatus::CANCELLED, (string) $history[0]['status'] );
    }

    public function test_a_custom_jalali_date_is_accepted_and_a_past_date_is_refused(): void
    {
        [ $clinic, $patient, $clin, $doctorUser ] = $this->fixture();

        $service = new RecallService( App::db() );

        $row = $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clin,
            'preset'        => RecallPresetKeys::CUSTOM,
            'custom_jalali' => '۱۴۰۴/۱۲/۰۵',
            'actor_user_id' => $doctorUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );
        self::assertSame( '1404/12/05', (string) $row['due_jalali'] );

        $this->expectException( \DomainException::class );
        $this->expectExceptionMessage( 'پیش از امروز' );
        $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clin,
            'preset'        => RecallPresetKeys::CUSTOM,
            'custom_jalali' => '1404/06/01',
            'actor_user_id' => $doctorUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );
    }

    // ================================================================
    // B4 — no duplicate send
    // ================================================================

    public function test_a_second_send_of_the_same_row_is_refused(): void
    {
        [ $clinic, $patient, $clin, $doctorUser ] = $this->fixture();

        $service = new RecallService( App::db() );
        $row     = $this->make_due( $service, $clinic, $patient, $clin, $doctorUser );

        $due = $service->due_for_dispatch( $clinic, new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
        self::assertCount( 1, $due, 'the reminder is due' );

        // First worker marks it sent, pointing at a REAL archived message.
        $firstMessage = $this->real_sms_message( $clinic );
        self::assertTrue( $service->mark_sent( $clinic, (int) $row['id'], $firstMessage ), 'the first send claims the row' );

        // Second worker, same row: refused, and nothing changes.
        self::assertFalse( $service->mark_sent( $clinic, (int) $row['id'], $this->real_sms_message( $clinic ) ), 'box B4: no duplicate send' );

        $after = $service->find( $clinic, (int) $row['id'] );
        self::assertSame( RecallStatus::SENT, (string) $after['status'] );
        self::assertSame( $firstMessage, (int) $after['sms_message_id'], 'the first message id stands' );

        // And it no longer comes back as due.
        self::assertSame( [], $service->due_for_dispatch( $clinic, new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) );
    }

    public function test_an_already_sent_row_is_not_dispatched_again(): void
    {
        [ $clinic, $patient, $clin, $doctorUser ] = $this->fixture();

        $service = new RecallService( App::db() );
        $row     = $this->make_due( $service, $clinic, $patient, $clin, $doctorUser );
        $service->mark_sent( $clinic, (int) $row['id'], $this->real_sms_message( $clinic ) );

        $handler = App::recall_reminder_handler();
        self::assertFalse(
            $handler->dispatch_one( $clinic, (int) $row['id'] ),
            'a sent row is never dispatched a second time'
        );
    }

    // ================================================================
    // B4 — a booking by that patient with the same doctor cancels it
    // ================================================================

    public function test_a_booking_with_the_same_doctor_cancels_the_pending_reminder(): void
    {
        [ $clinic, $patient, $clin, $doctorUser ] = $this->fixture();

        $service = new RecallService( App::db() );
        $row     = $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clin,
            'preset'        => RecallPresetKeys::MONTH_1,
            'actor_user_id' => $doctorUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );

        $appointment = $this->real_appointment( $clinic, $patient, $clin );
        $cancelled   = $service->cancel_for_booking( $clinic, $patient, $clin, $appointment );

        self::assertSame( 1, $cancelled, 'box B4: the booking cancels the pending reminder' );
        $after = $service->find( $clinic, (int) $row['id'] );
        self::assertSame( RecallStatus::CANCELLED, (string) $after['status'] );
        self::assertSame( RecallStatus::CANCEL_REASON_BOOKED, (string) $after['cancelled_reason'] );
        self::assertSame( $appointment, (int) $after['cancel_appointment_id'] );
    }

    public function test_a_booking_with_a_different_doctor_leaves_the_reminder_alone(): void
    {
        $org    = $this->iv1_org();
        $clinic = $this->iv1_clinic( $org );
        $loc    = $this->iv1_location( $clinic );

        $docAUser = $this->iv1_user( 'subscriber', 'doca' );
        $docBUser = $this->iv1_user( 'subscriber', 'docb' );
        $clinA    = $this->iv1_clinician( $clinic, $docAUser, 'دکتر الف' );
        $clinB    = $this->iv1_clinician( $clinic, $docBUser, 'دکتر ب' );
        $this->iv1_membership( $docAUser, $clinic, 'cpms_doctor' );
        $this->iv1_membership( $docBUser, $clinic, 'cpms_doctor' );

        $patient = $this->iv1_patient( $clinic, 'بیمار' );
        $this->iv1_visit( $clinic, $loc, $patient, $clinA );

        $service = new RecallService( App::db() );
        $row     = $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clinA,
            'preset'        => RecallPresetKeys::MONTH_1,
            'actor_user_id' => $docAUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );

        $appointment = $this->real_appointment( $clinic, $patient, $clinB );
        $cancelled   = $service->cancel_for_booking( $clinic, $patient, $clinB, $appointment );

        self::assertSame( 0, $cancelled, 'a booking with another doctor must not cancel it' );
        self::assertSame( RecallStatus::WAITING, (string) $service->find( $clinic, (int) $row['id'] )['status'] );
    }

    public function test_a_cancelled_reminder_is_not_cancelled_twice(): void
    {
        [ $clinic, $patient, $clin, $doctorUser ] = $this->fixture();

        $service = new RecallService( App::db() );
        $row     = $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clin,
            'preset'        => RecallPresetKeys::MONTH_1,
            'actor_user_id' => $doctorUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );

        $first  = $this->real_appointment( $clinic, $patient, $clin );
        $second = $this->real_appointment( $clinic, $patient, $clin );

        self::assertSame( 1, $service->cancel_for_booking( $clinic, $patient, $clin, $first ) );
        self::assertSame( 0, $service->cancel_for_booking( $clinic, $patient, $clin, $second ), 'nothing left to cancel' );
    }

    // ================================================================
    // B3 — the upcoming list
    // ================================================================

    public function test_the_upcoming_list_offers_today_week_month_and_overdue(): void
    {
        [ $clinic, $patient, $clin, $doctorUser ] = $this->fixture();

        $service = new RecallService( App::db() );
        $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clin,
            'preset'        => RecallPresetKeys::WEEK_1,
            'actor_user_id' => $doctorUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );

        $today = '1404/07/08';

        self::assertCount( 1, $service->upcoming( $clinic, 'today', null, $today ) );
        self::assertCount( 1, $service->upcoming( $clinic, 'week', null, $today ) );
        self::assertCount( 1, $service->upcoming( $clinic, 'month', null, $today ) );
        self::assertCount( 0, $service->upcoming( $clinic, 'overdue', null, $today ) );

        // Once the day has passed, the same row shows as overdue.
        self::assertCount( 1, $service->upcoming( $clinic, 'overdue', null, '1404/07/20' ) );
    }

    public function test_a_clinician_limited_list_shows_only_that_doctor(): void
    {
        $org    = $this->iv1_org();
        $clinic = $this->iv1_clinic( $org );
        $loc    = $this->iv1_location( $clinic );

        $docAUser = $this->iv1_user( 'subscriber', 'doca' );
        $docBUser = $this->iv1_user( 'subscriber', 'docb' );
        $clinA    = $this->iv1_clinician( $clinic, $docAUser, 'دکتر الف' );
        $clinB    = $this->iv1_clinician( $clinic, $docBUser, 'دکتر ب' );
        $this->iv1_membership( $docAUser, $clinic, 'cpms_doctor' );
        $this->iv1_membership( $docBUser, $clinic, 'cpms_doctor' );

        $pA = $this->iv1_patient( $clinic, 'بیمار الف' );
        $pB = $this->iv1_patient( $clinic, 'بیمار ب' );
        $this->iv1_visit( $clinic, $loc, $pA, $clinA );
        $this->iv1_visit( $clinic, $loc, $pB, $clinB );

        $service = new RecallService( App::db() );
        foreach ( [ [ $pA, $clinA, $docAUser ], [ $pB, $clinB, $docBUser ] ] as [ $p, $c, $u ] ) {
            $service->create( [
                'clinic_id'     => $clinic,
                'patient_id'    => $p,
                'clinician_id'  => $c,
                'preset'        => RecallPresetKeys::WEEK_1,
                'actor_user_id' => $u,
                'actor_role'    => 'cpms_doctor',
                'today_jalali'  => '1404/07/01',
            ] );
        }

        $today = '1404/07/05';
        self::assertCount( 2, $service->upcoming( $clinic, 'week', null, $today ), 'the practice sees both' );
        self::assertCount( 1, $service->upcoming( $clinic, 'week', $clinA, $today ), 'doctor A sees one' );
        self::assertCount( 1, $service->upcoming( $clinic, 'week', $clinB, $today ), 'doctor B sees one' );
        self::assertSame( [], $service->upcoming( $clinic, 'week', 0, $today ), 'limited and owns nothing' );
    }

    // ================================================================
    // B4 — the default schedule, and the Tehran conversion
    // ================================================================

    public function test_the_default_schedule_is_one_day_before_at_ten_tehran_time(): void
    {
        $service = new RecallService( App::db() );

        self::assertSame( RecallService::DEFAULT_OFFSET_DAYS, 1 );
        self::assertSame( RecallService::DEFAULT_REMIND_TIME, '10:00' );
        self::assertSame( 'Asia/Tehran', RecallService::TIMEZONE );

        // Due 2025-03-21 (1 Farvardin 1405). One day before at 10:00 Tehran
        // (UTC+03:30, no DST since 2022) is 2025-03-20 06:30 UTC.
        $utc = $service->remind_at_utc(
            new \DateTimeImmutable( '2025-03-21 00:00:00', new \DateTimeZone( 'UTC' ) ),
            1,
            '10:00'
        );
        self::assertSame( '2025-03-20 06:30:00', $utc->format( 'Y-m-d H:i:s' ) );
    }

    public function test_the_reminder_time_accepts_persian_digits_and_refuses_nonsense(): void
    {
        self::assertSame( '10:00', RecallService::normalise_time( '۱۰:۰۰' ) );
        self::assertSame( '08:05', RecallService::normalise_time( '8:05' ) );
        self::assertNull( RecallService::normalise_time( '25:00' ) );
        self::assertNull( RecallService::normalise_time( 'صبح' ) );
    }

    // ================================================================
    // B8 — migration 0037, fresh install and upgrade
    // ================================================================

    public function test_migration_0037_creates_the_recall_table_on_a_fresh_install(): void
    {
        $db    = App::db();
        $table = $db->table( 'cpms_recalls' );

        $found = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
            [ $table ]
        );
        self::assertSame( 1, $found, 'the fresh install has cpms_recalls' );

        foreach ( [ 'due_jalali', 'reason_private', 'status', 'remind_at_utc', 'dedupe_key', 'cancelled_reason' ] as $column ) {
            $exists = $db->fetchRow( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', [ $column ] );
            self::assertIsArray( $exists, 'column ' . $column . ' is present' );
        }
    }

    public function test_migration_0037_is_idempotent_so_an_upgrade_can_run_twice(): void
    {
        $db  = App::db();
        $all = glob( __DIR__ . '/../../src/Migrations/*0037*.php' );
        self::assertNotFalse( $all );
        self::assertCount( 1, $all, 'exactly one 0037 migration file' );

        $migration = require $all[0];
        self::assertSame( '2026_12_24_0037', $migration['version'] );

        // Run it again against a schema that already has the table. It must not throw.
        $migration['up']( $db );
        $migration['up']( $db );

        $found = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
            [ $db->table( 'cpms_recalls' ) ]
        );
        self::assertSame( 1, $found );
    }

    public function test_no_migration_numbers_0035_or_0036_were_taken_by_this_task(): void
    {
        $thirtyFive = glob( __DIR__ . '/../../src/Migrations/*0035*.php' );
        $thirtySix  = glob( __DIR__ . '/../../src/Migrations/*0036*.php' );

        // CPMS-20261224-065 (combined tree) — expectation updated, method kept.
        //
        // OLD (CPMS-20261224-052 alone): 0035 matched no file, so this
        // asserted an empty list for 0035 and for 0036 ("box B8: 0035 belongs to
        // another task").
        // NEW (release 2, the combined tree): 0035 DOES exist, and it is exactly
        // the "another task" the old message named — CPMS-20261224-030e added
        // 2026_12_24_0035_building_practices.php. 0036 is still absent, because the
        // CPMS-20261224-047 package is not part of this combine, so that half of
        // the old assertion is unchanged. The point of this method is preserved:
        // the recall work took 0037 and neither 0035 nor 0036.
        $names = static fn ( $paths ): array => array_map( 'basename', $paths === false ? [] : $paths );

        self::assertSame(
            [ '2026_12_24_0035_building_practices.php' ],
            $names( $thirtyFive ),
            '0035 in the combined tree is the building-practices migration of CPMS-20261224-030e'
        );
        self::assertSame( [], $names( $thirtySix ), 'box B8: 0036 belongs to another task' );

        $thirtySeven = glob( __DIR__ . '/../../src/Migrations/*0037*.php' );
        self::assertSame(
            [ '2026_12_24_0037_recall_and_pattern_sms.php' ],
            $names( $thirtySeven ),
            'the recall work added one migration, numbered 0037'
        );
    }

    // ================================================================

	public function test_scheduler_picks_up_new_clinics_without_duplicate_active_jobs(): void {
		[ $first ] = $this->fixture( 'first' );
		App::scheduleRecurringJobs();
		[ $later ] = $this->fixture( 'later' );
		App::scheduleRecurringJobs();
		App::scheduleRecurringJobs();
		foreach ( [ $first, $later ] as $clinic ) {
			$count = App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_jobs' ) . ' WHERE type = %s AND status = %s AND JSON_EXTRACT(payload_json, %s) = %d', [ 'recall.reminder', 'queued', '$.clinic_id', $clinic ] );
			self::assertSame( 1, (int) $count );
		}
	}

	public function test_dispatch_selects_one_clinic_and_second_run_has_no_message(): void {
		$service = App::recall_service();
		$rows    = [];
		foreach ( range( 1, 3 ) as $index ) {
			[ $clinic, $patient, $clin, $doctor ] = $this->fixture( 'doc' . $index );
			App::db()->query( "UPDATE " . App::db()->table( 'cpms_patients' ) . " SET mobile = %s WHERE id = %d AND clinic_id = %d", [ '0900000000' . $index, $patient, $clinic ] );
			$settings = App::settingsFactory()->forClinic( $clinic );
			$settings->set( 'sms.provider', 'log' );
			$settings->set( 'sms.templates', [ \ClinicCore\Domain\Sms\SmsEvents::RECALL => [ 'enabled' => true, 'template_id' => 'demo-pattern' ] ] );
			$rows[] = [ $clinic, $this->make_due( $service, $clinic, $patient, $clin, $doctor ) ];
		}
		$handler = App::recall_reminder_handler();
		$sent = $handler( [ 'clinic_id' => $rows[1][0] ] );
		self::assertSame( 1, $sent, (string) $service->find( $rows[1][0], (int) $rows[1][1]['id'] )['last_error'] );
		self::assertSame( 0, $handler( [ 'clinic_id' => $rows[1][0] ] ) );
		foreach ( $rows as $index => [ $clinic, $row ] ) {
			$actual = $service->find( $clinic, (int) $row['id'] );
			self::assertSame( 1 === $index ? RecallStatus::SENT : RecallStatus::WAITING, $actual['status'] );
			self::assertSame( 1 === $index, (int) $actual['sms_message_id'] > 0 );
		}
		foreach ( [ [], [ 'clinic_id' => 0 ], [ 'clinic_id' => '1x' ], [ 'clinic_id' => PHP_INT_MAX ] ] as $bad ) {
			try {
				$handler( $bad );
				self::fail( 'Invalid recall owner accepted' );
			} catch ( \InvalidArgumentException $err ) {
				self::assertSame( 'Invalid recall clinic.', $err->getMessage() );
			}
		}
	}

    /** @return array{0:int,1:int,2:int,3:int} clinic, patient, clinician, doctor user */
    private function fixture( string $tag = 'doc' ): array
    {
        $org    = $this->iv1_org();
        $clinic = $this->iv1_clinic( $org );
        $loc    = $this->iv1_location( $clinic );

        $doctorUser = $this->iv1_user( 'subscriber', $tag );
        $clin       = $this->iv1_clinician( $clinic, $doctorUser, 'دکتر' );
        $this->iv1_membership( $doctorUser, $clinic, 'cpms_doctor' );

        $patient = $this->iv1_patient( $clinic, 'بیمار' );
        $this->iv1_visit( $clinic, $loc, $patient, $clin );

        return [ $clinic, $patient, $clin, $doctorUser ];
    }

    /**
     * A real `cpms_sms_messages` row to point a sent recall at.
     *
     * `cpms_recalls.sms_message_id` carries a FOREIGN KEY to the SMS archive, so
     * a made-up id is refused by the database. That is the schema protecting
     * itself, and the fixture works with it rather than around it.
     */
    private function real_sms_message( int $clinic ): int
    {
        $db  = App::db();
        $now = $db->nowUtcSql();
        $db->query(
            'INSERT INTO ' . $db->table( 'cpms_sms_messages' )
            . ' (clinic_id, event, recipient, message, status, created_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [ $clinic, 'recall', '09120000000', 'متن آزمایشی', 'SENT', $now ]
        );

        return $db->wpdb_last_insert_id();
    }

    /**
     * A real `cpms_appointments` row to point the auto-cancel at.
     *
     * `cpms_recalls.cancel_appointment_id` carries a FOREIGN KEY, so the id has
     * to exist. The fixture therefore books a real appointment rather than
     * inventing an id — which is also closer to what the product does.
     */
    private function real_appointment( int $clinic, int $patient, int $clin ): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();

        // The appointment needs a real Location and a real slot: both columns
        // carry foreign keys. The location is taken from the Clinic, and a
        // one-off slot is generated for this appointment.
        $locationId = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_locations' ) . ' WHERE clinic_id = %d ORDER BY id ASC LIMIT 1',
            [ $clinic ]
        );
        self::assertGreaterThan( 0, $locationId, 'the fixture Clinic has a Location' );

        $slotTime = sprintf( '%02d:%02d:00', random_int( 8, 20 ), random_int( 0, 59 ) );
        self::assertNotFalse( $wpdb->insert(
            $wpdb->prefix . 'cpms_schedule_slots',
            [
                'clinic_id'     => $clinic,
                'location_id'   => $locationId,
                'clinician_id'  => $clin,
                'slot_date'     => '2025-04-01',
                'slot_time'     => $slotTime,
                'duration_min'  => 20,
                'capacity'      => 1,
                'booked_count'  => 1,
                'held_count'    => 0,
                'is_open'       => 1,
                'generated_from'=> 'manual',
                'created_at'    => $now,
                'updated_at'    => $now,
            ]
        ));
        $slotId = (int) $wpdb->insert_id;

        self::assertNotFalse( $wpdb->insert(
            $wpdb->prefix . 'cpms_appointments',
            [
                'clinic_id'      => $clinic,
                'location_id'    => $locationId,
                'reference_code' => 'RC-' . bin2hex( random_bytes( 4 ) ),
                'clinician_id'   => $clin,
                'patient_id'     => $patient,
                'slot_id'        => $slotId,
                'slot_date'      => '2025-04-01',
                'slot_time'      => $slotTime,
                'status'         => 'confirmed',
                'booked_at'      => $now,
                'confirmed_at'   => $now,
                'created_at'     => $now,
            ]
        ));

        return (int) $wpdb->insert_id;
    }

    /**
     * A recall whose remind instant has already arrived, so `due_for_dispatch()`
     * picks it up without waiting on the clock.
     *
     * @return array<string, mixed>
     */
    private function make_due( RecallService $service, int $clinic, int $patient, int $clin, int $doctorUser ): array
    {
        $row = $service->create( [
            'clinic_id'     => $clinic,
            'patient_id'    => $patient,
            'clinician_id'  => $clin,
            'preset'        => RecallPresetKeys::MONTH_1,
            'actor_user_id' => $doctorUser,
            'actor_role'    => 'cpms_doctor',
            'today_jalali'  => '1404/07/01',
        ] );

        App::db()->query(
            'UPDATE ' . App::db()->table( 'cpms_recalls' ) . ' SET remind_at_utc = %s WHERE id = %d',
            [ '2020-01-01 00:00:00', (int) $row['id'] ]
        );

        return $service->find( $clinic, (int) $row['id'] );
    }
}

/** Short handles for the preset keys, so the test reads as prose. */
final class RecallPresetKeys
{
    public const WEEK_1  = \ClinicCore\Domain\Recall\RecallPreset::WEEK_1;
    public const MONTH_1 = \ClinicCore\Domain\Recall\RecallPreset::MONTH_1;
    public const MONTH_3 = \ClinicCore\Domain\Recall\RecallPreset::MONTH_3;
    public const CUSTOM  = \ClinicCore\Domain\Recall\RecallPreset::CUSTOM;
}
