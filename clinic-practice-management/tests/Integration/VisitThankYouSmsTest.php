<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Notifications\NotificationService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStagePolicy;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Domain\Visits\VisitException;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * EOT-SMS-1 — one end-of-treatment thank-you SMS when the secretary closes a
 * Visit (`checked_out`), and no message on the earlier transitions this class
 * drives. Outside these cells, the authorised staff template-test route can
 * still send this event without a Visit (`SmsController.php:83-95`, `:365-395`,
 * `SmsService::testTemplate()` at `SmsService.php:1042-1051`), so what these cells
 * claim is the absence of an automatic send, not a statement about a send that a
 * staff member starts through that route.
 *
 * ACTOR table (each cell names the actor it stands for):
 *  - secretary (membership `cpms_secretary` in the Clinic under test) performs
 *    the check-outs; cells that also need earlier states use the doctor
 *    (membership `cpms_doctor`) for `complete`, `skip` and `reopen`.
 *  - the REST cell acts as a manager with `cpms_sms_config`, the role the
 *    existing template route already requires (no permission change).
 *  - the isolation cell reuses the same secretary with a second membership, so
 *    the only variable is which Clinic's switch is read.
 *
 * Time is pinned with the existing VisitService seam where the sending window
 * must be deterministic, and left at the wall clock where the deferred job row
 * is compared against its own `created_at`. License cells install real signed
 * terms, so the stage comes from the production policy.
 */
final class VisitThankYouSmsTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use \ClinicCore\Tests\Support\SignedExpirationFixture;

    private const NS           = '/clinic/v1';
    private const PINNED_UTC   = '2026-03-10 10:00:00';
    private const MOBILE_ONE   = '09127000101';
    private const NID_DIGITS   = '0013542419';
    private const MEDICAL_TEXT = 'DIAG-SENTINEL-سرطان';

    /** @var int Monotonic slot minute — see appointmentRow(). */
    private static int $slotSeq = 0;

    private RecordingSmsProvider $recorder;
    private int $clinicId = 0;
    private int $clinicTwo = 0;
    private int $clinicianId = 0;
    private int $secretaryUserId = 0;
    private int $doctorUserId = 0;
    private int $patientId = 0;
    private ?ClinicScope $previousScope = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables( static fn () => App::migrations()->migrate() );
        App::resetScope();
        Settings::flushCache();
        $this->purgeEarlierSmsJobs();

        $this->clinicId = $this->migratedDefaultClinicId();
        $this->previousScope = ScopeContext::tryGet();
        App::replaceExplicitScope( ClinicScope::forClinic( $this->clinicId ) );

        VisitService::setTestNowUtc( new \DateTimeImmutable( self::PINNED_UTC, new \DateTimeZone( 'UTC' ) ) );

        // The appointmentRow() fixture keeps its pinned 2026-03-10 operational
        // day; this bounded booking decision instant places that day in the
        // past for the manual no-show start boundary.
        App::bookingService()->set_decision_clock_for_tests(
            static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-03-11 00:00:00', new \DateTimeZone( 'UTC' ) )
        );

        // Stage 1 unless a cell installs a different real term.
        $this->installSignedExpiration( time() + 86400 );

        // The dispatch-time window check reads this seam: pin it to the same
        // instant as the record-time seam (13:30 Asia/Tehran, inside the window).
        App::smsService()::setTestNowUtc( new \DateTimeImmutable( self::PINNED_UTC, new \DateTimeZone( 'UTC' ) ) );

        $this->recorder = new RecordingSmsProvider();
        App::providers()->register( $this->recorder );
        App::settings()->set( 'sms.provider', RecordingSmsProvider::ID );
        App::settings()->set( 'sms.templates', [] );
        App::settings()->set( 'sms.auth', [] );
        // 13:30 Asia/Tehran at the pinned instant — inside the default window.
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        App::settings()->set( 'queue.auto_enqueue', true );
        App::settings()->set( 'clinical.require_chief_complaint', true );

        $this->secretaryUserId = $this->makeUser( 'eot_secretary', 'cpms_secretary' );
        self::assertGreaterThan( 0, cpms_test_seed_membership( $this->secretaryUserId, $this->clinicId, 'cpms_secretary' ), 'fixture: secretary membership' );
        $this->doctorUserId = $this->makeUser( 'eot_doctor', 'cpms_doctor' );
        self::assertGreaterThan( 0, cpms_test_seed_membership( $this->doctorUserId, $this->clinicId, 'cpms_doctor' ), 'fixture: doctor membership' );

        $this->clinicianId = $this->makeClinician( $this->clinicId, $this->doctorUserId );
        $this->patientId   = $this->makePatient( $this->clinicId, self::MOBILE_ONE, 'Eot', 'Patient' );

        // The second Clinic keeps the migrated default status ('active'), so
        // ClinicLifecyclePolicy accepts a new membership on it.
        $this->clinicTwo = $this->makeClinic();
        self::assertGreaterThan( 0, cpms_test_seed_membership( $this->secretaryUserId, $this->clinicTwo, 'cpms_secretary' ), 'fixture: second-Clinic membership' );

        $GLOBALS['wp_rest_server'] = null;
    }

    protected function tearDown(): void
    {
        App::bookingService()->set_decision_clock_for_tests( null );
        VisitService::setTestNowUtc( null );
        App::smsService()::setTestNowUtc( null );
        remove_all_filters( 'cpms_license_public_key' );
        App::replaceExplicitScope( $this->previousScope );
        $this->previousScope = null;
        Settings::flushCache();
        App::resetScope();
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    // ---------------------------------------------------------------- T1 ---

    /**
     * T1 — default OFF: check-out writes no SMS row, no job, no provider call.
     *
     * Protection named: the explicit per-event default of OFF (the shared
     * `sms.templates` switch defaults to enabled for the other events).
     * Removal note: with the shared default the row count below would be 1.
     */
    public function testDefaultOffCheckOutWritesNoMessageAndNoJob(): void
    {
        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'fixture: no SMS row exists before the check-out' );

        $result = App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' );
        self::assertSame( 'checked_out', (string) $result['status'], 'status=' . (string) $result['status'] );

        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'default OFF must not write a SMS row' );
        self::assertSame( 0, $this->countJobs(), 'default OFF must not enqueue a send job' );
        self::assertCount( 0, $this->recorder->textSends, 'default OFF must not reach the provider' );
        self::assertFalse(
            App::smsService()->templates()['events'][ SmsEvents::VISIT_THANK_YOU ]['enabled'],
            'the configuration surface reports the event as OFF with no stored switch'
        );
    }

    // ---------------------------------------------------------------- T2 ---

    /**
     * T2 — enabled: exactly one row, the default text, the right patient and
     * Clinic, and no medical or financial content.
     */
    public function testEnabledCheckOutCreatesOneMessageWithDefaultText(): void
    {
        $this->enableEvent();

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        $result = App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' );
        self::assertSame( 'checked_out', (string) $result['status'], 'status=' . (string) $result['status'] );

        $rows = $this->messageRows();
        self::assertCount( 1, $rows, 'exactly one SMS row; rows=' . count( $rows ) );
        $row = $rows[0];
        self::assertSame( SmsEvents::VISIT_THANK_YOU, (string) $row['event'], 'event=' . (string) $row['event'] );
        self::assertSame( self::MOBILE_ONE, (string) $row['recipient'], 'recipient=' . (string) $row['recipient'] );
        self::assertSame( $this->clinicId, (int) $row['clinic_id'], 'clinic_id=' . (string) $row['clinic_id'] );
        self::assertSame( (string) $visit, (string) $row['context_id'], 'context_id=' . (string) $row['context_id'] );
        self::assertSame( 'visit', (string) $row['context_type'], 'context_type=' . (string) $row['context_type'] );
        self::assertSame( 'QUEUED', (string) $row['status'], 'the row is queued; status=' . (string) $row['status'] );

        $expected = 'Eot Patient عزیز، از اعتماد شما به کلینیک پیش‌فرض سپاسگزاریم. برایتان سلامتی و بهبودی کامل آرزومندیم.';
        self::assertSame( $expected, (string) $row['message'], 'stored text=' . (string) $row['message'] );
        foreach ( [ 'DIAG-SENTINEL', 'تشخیص', 'نسخه', 'فاکتور', '0013542419' ] as $forbidden ) {
            self::assertStringNotContainsString( $forbidden, (string) $row['message'], 'no medical/financial/identity content in the default text' );
        }

        App::smsService()->dispatchMessage( (int) $row['id'] );
        self::assertCount( 1, $this->recorder->textSends, 'one provider call; calls=' . count( $this->recorder->textSends ) );
        self::assertSame( $expected, $this->recorder->textSends[0]['message'], 'provider text=' . $this->recorder->textSends[0]['message'] );
        self::assertSame( self::MOBILE_ONE, $this->recorder->textSends[0]['mobile'], 'provider mobile=' . $this->recorder->textSends[0]['mobile'] );
    }

    // ---------------------------------------------------------------- T3 ---

    /**
     * T3 — the staff-edited template is used, and disabling the event again
     * stops the sending through the existing template-save method.
     */
    public function testStaffEditedTemplateIsUsedAndDisablingStopsSending(): void
    {
        $this->enableEvent( 'پیام ویرایش‌شده برای {{patient_name}} در {{clinic_name}}' );

        $first = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        App::visitService()->checkout( $this->secretaryUserId, $first, 'معافیت' );
        $rows = $this->messageRows();
        self::assertCount( 1, $rows, 'the edited-template cell wrote one row; rows=' . count( $rows ) );
        self::assertSame(
            'پیام ویرایش‌شده برای Eot Patient در کلینیک پیش‌فرض',
            (string) $rows[0]['message'],
            'stored text=' . (string) $rows[0]['message']
        );

        self::assertTrue( App::smsService()->saveTemplate( SmsEvents::VISIT_THANK_YOU, '', $this->secretaryUserId, false )['ok'] );
        self::assertFalse(
            App::smsService()->templates()['events'][ SmsEvents::VISIT_THANK_YOU ]['enabled'],
            'the switch reads OFF after saving false'
        );

        $second = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        $result = App::visitService()->checkout( $this->secretaryUserId, $second, 'معافیت' );
        self::assertSame( 'checked_out', (string) $result['status'], 'check-out still succeeds; status=' . (string) $result['status'] );
        self::assertCount( 1, $this->messageRows(), 'a disabled event writes no second row' );
        self::assertCount( 0, $this->recorder->textSends, 'a disabled event reaches no provider' );
    }

    // ---------------------------------------------------------------- T4 ---

    /**
     * T4 — no SMS on complete / invoice_ready / paid / reopen, and none for
     * cancelled, skipped or no-show.
     */
    public function testNoMessageOnEarlierTransitionsCancelledSkippedOrNoShow(): void
    {
        $this->enableEvent();

        $visit = App::visitService()->walkIn( $this->secretaryUserId, $this->patientId, $this->clinicianId );
        $visitId = (int) $visit['id'];
        App::visitService()->transition( $this->doctorUserId, $visitId, 'call' );
        App::visitService()->transition( $this->doctorUserId, $visitId, 'start' );
        App::clinicalService()->addNote( $this->doctorUserId, $visitId, [
            'category'     => 'chief_complaint',
            'visibility'   => 'patient_visible',
            'content_text' => self::MEDICAL_TEXT,
        ] );

        $completed = App::clinicalService()->completeConsultation( $this->doctorUserId, $visitId );
        self::assertSame( 'consultation_completed', (string) $completed['status'], 'complete status=' . (string) $completed['status'] );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'complete must not send' );

        // Reopen is only reachable from consultation_completed (V15), so it runs
        // before the billing transitions below.
        $reopened = App::clinicalService()->reopenConsultation( $this->doctorUserId, $visitId, 'اصلاح یادداشت' );
        self::assertSame( 'in_consultation', (string) $reopened['status'], 'reopen status=' . (string) $reopened['status'] );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'reopen must not send' );

        App::clinicalService()->completeConsultation( $this->doctorUserId, $visitId );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'the second complete must not send' );
        App::visitService()->transition( $this->secretaryUserId, $visitId, 'invoice_ready' );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'invoice_ready must not send' );
        $persisted = App::db()->fetchRow( 'SELECT * FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d', [ $visitId ] );
        self::assertNotNull( $persisted, 'fixture: the visit row is readable' );
        App::visitService()->applyTransition( $this->secretaryUserId, $persisted, 'settled', [], 'system' );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'paid must not send' );

        // The paid Visit above is still active, so the cancel and skip cells use
        // fresh patients (the single-active-Visit guard is not what is measured).
        $cancelPatient = $this->makePatient( $this->clinicId, '09127000404', 'Cancel', 'Patient' );
        $toCancel = App::visitService()->walkIn( $this->secretaryUserId, $cancelPatient, $this->clinicianId );
        App::visitService()->transition( $this->secretaryUserId, (int) $toCancel['id'], 'cancel', [ 'reason' => 'انصراف' ] );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'cancelled must not send' );

        $skipPatient = $this->makePatient( $this->clinicId, '09127000505', 'Skip', 'Patient' );
        $toSkip = App::visitService()->walkIn( $this->secretaryUserId, $skipPatient, $this->clinicianId );
        App::visitService()->transition( $this->doctorUserId, (int) $toSkip['id'], 'skip', [ 'reason' => 'رفتن بیمار' ] );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'skipped must not send' );

        // No-show is an appointment state that does not reach `checked_out`; the
        // assertion still pins the SMS table for that path.
        $noShowAppt = $this->appointmentRow( $this->clinicId, $this->patientId, $this->clinicianId );
        App::bookingService()->markNoShowByStaff( $this->secretaryUserId, $noShowAppt, 'عدم حضور' );
        self::assertSame( 'no_show', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE id = %d',
            [ $noShowAppt ]
        ), 'no-show status persisted' );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'no-show must not send' );
        self::assertCount( 0, $this->recorder->textSends, 'no earlier transition reached the provider' );
    }

    // ---------------------------------------------------------------- T5 ---

    /**
     * T5 — once per visit: both check-out paths, a refused repeat, and the
     * documented FAILED-generation rule.
     */
    public function testOneMessagePerVisitAcrossBothCheckOutPathsAndRepeats(): void
    {
        $this->enableEvent();

        $waived = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $waived, 'معافیت' )['status'] );
        self::assertCount( 1, $this->messageRows(), 'the waive path wrote one row; rows=' . count( $this->messageRows() ) );

        $repeat = null;
        try {
            App::visitService()->checkout( $this->secretaryUserId, $waived, 'معافیت دوباره' );
        } catch ( VisitException $error ) {
            $repeat = $error;
        }
        self::assertNotNull( $repeat, 'a second check-out of an already closed visit is refused' );
        self::assertSame( 'CLINIC_INVALID_TRANSITION', $repeat->errorCode, 'code=' . $repeat->errorCode );
        self::assertCount( 1, $this->messageRows(), 'the refused repeat wrote no second row' );

        $paid = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'paid' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $paid, null )['status'] );
        self::assertCount( 2, $this->messageRows(), 'the check_out path wrote its own single row; rows=' . count( $this->messageRows() ) );

        // A QUEUED (in-flight) generation for the same visit is returned instead of
        // a second row. Reuse of SENT/DELIVERED rows is code reading only: the
        // scan below covers those statuses in SmsService.php:186-192, no cell here
        // leaves a row SENT/DELIVERED and retries.
        $waivedRow = $this->messageRowForVisit( $waived );
        $again = App::smsService()->sendEvent(
            $this->clinicId,
            SmsEvents::VISIT_THANK_YOU,
            self::MOBILE_ONE,
            [ 'patient_name' => 'Eot Patient', 'clinic_name' => 'کلینیک پیش‌فرض' ],
            'visit',
            $waived
        );
        self::assertSame( (int) $waivedRow['id'], (int) $again['message_id'], 'the queued generation is reused; id=' . (string) $again['message_id'] );
        self::assertCount( 2, $this->messageRows(), 'no extra row for an in-flight generation' );

        // FAILED is the only state that may produce a new generation.
        App::db()->update( 'cpms_sms_messages', [ 'status' => 'FAILED' ], [ 'id' => (int) $waivedRow['id'] ] );
        $regenerated = App::smsService()->sendEvent(
            $this->clinicId,
            SmsEvents::VISIT_THANK_YOU,
            self::MOBILE_ONE,
            [ 'patient_name' => 'Eot Patient', 'clinic_name' => 'کلینیک پیش‌فرض' ],
            'visit',
            $waived
        );
        self::assertNotSame( (int) $waivedRow['id'], (int) $regenerated['message_id'], 'a FAILED generation is replaced, not reused' );
        self::assertSame( 'QUEUED', (string) $regenerated['status'], 'status=' . (string) $regenerated['status'] );

        $keys = App::db()->fetchAll(
            'SELECT dedupe_key FROM ' . App::db()->table( 'cpms_sms_messages' ) .
            ' WHERE event = %s AND context_type = %s AND context_id = %d ORDER BY id ASC',
            [ SmsEvents::VISIT_THANK_YOU, 'visit', $waived ]
        );
        self::assertCount( 2, $keys, 'two key generations for this visit; keys=' . count( $keys ) );
        $base_key  = (string) $keys[0]['dedupe_key'];
        $later_key = (string) $keys[1]['dedupe_key'];
        // dedupe_key is CHAR(64): both generations fit it exactly, so the later
        // one is a derived key rather than the base key with a suffix appended.
        // The date-free formula itself is proven by equality in a dedicated cell.
        self::assertSame( 64, strlen( $base_key ), 'the base key is a bare sha256 with no date part' );
        self::assertSame( 64, strlen( $later_key ), 'the later generation still fits CHAR(64)' );
        self::assertNotSame( $base_key, $later_key, 'the later generation is a distinct key' );
        self::assertSame( 0, preg_match( '/[^0-9a-f]/', $later_key ), 'the later generation is hex only' );
        // RECORD-ONLY: the regenerated row is not dispatched in this cell, so a
        // repeated FAILED generation can queue another row each time and the
        // provider may deliver more than one of them.
        self::assertCount( 0, $this->recorder->textSends, 'nothing was dispatched to the provider in this cell' );
    }

    // ---------------------------------------------------------------- T6 ---

    /**
     * T6 — the record-time side of the licence rule: stage 1 queues a row for both
     * Visit shapes (an appointment Visit and a walk-in), stage 2 and stage 3 write
     * no row for either shape, and the check-out still closes the Visit in each of
     * the three stages. The dispatch side has its own cells, which call the provider.
     * Not covered in this class: an unsigned or activation-window licence state,
     * and an injected queue-enqueue failure.
     */
    public function testStageOneQueuesForBothVisitShapesAndStageTwoOrThreeWriteNoRow(): void
    {
        $this->enableEvent();

        // Stage 1 — positive control for an appointment Visit and a walk-in.
        $apptId = $this->appointmentRow( $this->clinicId, $this->patientId, $this->clinicianId );
        $scheduled = $this->visitRow( $this->clinicId, $this->patientId, 'scheduled', $apptId, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $scheduled, 'معافیت' )['status'], 'stage 1: the appointment Visit closes' );
        $walkIn = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $walkIn, 'معافیت' )['status'], 'stage 1: the walk-in Visit closes' );
        self::assertCount( 2, $this->messageRows(), 'stage 1 sends for both shapes; rows=' . count( $this->messageRows() ) );

        // Stage 2 — a real signed term whose T0 already passed.
        $t0StageTwo = time() - 5 * 86400;
        $this->installSignedExpiration( $t0StageTwo );
        self::assertSame(
            LicenseStagePolicy::STAGE_CONTINUITY,
            LicenseStagePolicy::stage( $t0StageTwo, time() ),
            'fixture: the installed term resolves to stage 2'
        );
        $stage2Appt = $this->appointmentRow( $this->clinicId, $this->patientId, $this->clinicianId );
        $stage2Scheduled = $this->visitRow( $this->clinicId, $this->patientId, 'scheduled', $stage2Appt, 'awaiting_payment' );
        $stage2ScheduledResult = App::visitService()->checkout( $this->secretaryUserId, $stage2Scheduled, 'معافیت' );
        self::assertSame( 'checked_out', (string) $stage2ScheduledResult['status'], 'stage 2: the appointment Visit still closes; status=' . (string) $stage2ScheduledResult['status'] );
        $stage2WalkIn = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        $stage2WalkInResult = App::visitService()->checkout( $this->secretaryUserId, $stage2WalkIn, 'معافیت' );
        self::assertSame( 'checked_out', (string) $stage2WalkInResult['status'], 'stage 2: the walk-in Visit still closes; status=' . (string) $stage2WalkInResult['status'] );
        self::assertCount( 2, $this->messageRows(), 'stage 2 suppressed both shapes; rows=' . count( $this->messageRows() ) );

        // Stage 3 — T0 far enough back that T0 + one month already passed.
        $t0StageThree = time() - 90 * 86400;
        $this->installSignedExpiration( $t0StageThree );
        self::assertSame(
            LicenseStagePolicy::STAGE_READ_ONLY,
            LicenseStagePolicy::stage( $t0StageThree, time() ),
            'fixture: the installed term resolves to stage 3'
        );
        $stage3Appt = $this->appointmentRow( $this->clinicId, $this->patientId, $this->clinicianId );
        $stage3Scheduled = $this->visitRow( $this->clinicId, $this->patientId, 'scheduled', $stage3Appt, 'awaiting_payment' );
        $stage3ScheduledResult = App::visitService()->checkout( $this->secretaryUserId, $stage3Scheduled, 'معافیت' );
        self::assertSame( 'checked_out', (string) $stage3ScheduledResult['status'], 'stage 3: the appointment Visit still closes; status=' . (string) $stage3ScheduledResult['status'] );
        $stage3WalkIn = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        $stage3WalkInResult = App::visitService()->checkout( $this->secretaryUserId, $stage3WalkIn, 'معافیت' );
        self::assertSame( 'checked_out', (string) $stage3WalkInResult['status'], 'stage 3: the walk-in Visit still closes; status=' . (string) $stage3WalkInResult['status'] );
        self::assertCount( 2, $this->messageRows(), 'stage 3 suppressed both shapes; rows=' . count( $this->messageRows() ) );
        self::assertCount( 0, $this->recorder->textSends, 'the suppressed cells reached no provider' );
    }

    // ---------------------------------------------------------------- T7 ---

    /**
     * T7 — the sending window: a closed window queues the row with its job moved
     * to the next opening of the window, an open window queues the row with its
     * job due at once. Nothing is dispatched in either cell.
     *
     * The clock seam is pinned, so the "next opening" is an explicit instant
     * computed here in the Clinic zone (not by the production helper).
     */
    public function testDeferredWindowSetsRunAfterAndOpenWindowQueuesJobDueImmediately(): void
    {
        $this->enableEvent();

        // 13:30 Asia/Tehran at the pinned instant is outside 08:00–09:00.
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '09:00' );
        Settings::flushCache();

        $closed = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $closed, 'معافیت' )['status'] );

        $rows = $this->messageRows();
        self::assertCount( 1, $rows, 'the closed-window cell still queues the row; rows=' . count( $rows ) );
        self::assertSame( 'QUEUED', (string) $rows[0]['status'], 'the row stays queued; status=' . (string) $rows[0]['status'] );
        $deferred = $this->lastSmsJob();
        self::assertNotNull( $deferred, 'the closed-window cell enqueues a send job' );
        $expected_opening = ( new \DateTimeImmutable( '2026-03-11 08:00:00', new \DateTimeZone( 'Asia/Tehran' ) ) )
            ->setTimezone( new \DateTimeZone( 'UTC' ) )
            ->format( 'Y-m-d H:i:s.000' );
        self::assertSame( $expected_opening, (string) $deferred['run_after'], 'run_after=' . (string) $deferred['run_after'] );
        self::assertCount( 0, $this->recorder->textSends, 'nothing is dispatched while the window is closed' );

        // 13:30 Asia/Tehran is inside 08:00–21:00.
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        Settings::flushCache();

        $open = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $open, 'معافیت' )['status'] );
        self::assertCount( 2, $this->messageRows(), 'the open-window cell queued its own row; rows=' . count( $this->messageRows() ) );
        $immediate = $this->lastSmsJob();
        self::assertNotNull( $immediate, 'the open-window cell enqueues a send job' );
        self::assertLessThanOrEqual(
            120,
            abs( (int) strtotime( (string) $immediate['run_after'] ) - (int) strtotime( (string) $immediate['created_at'] ) ),
            'an open window keeps the job due at once; run_after=' . (string) $immediate['run_after'] . ' created_at=' . (string) $immediate['created_at']
        );
    }

    // ---------------------------------------------------------------- T8 ---

    /**
     * T8 — an unverifiable settings read and a provider failure both leave the
     * check-out and the Visit untouched.
     */
    public function testSettingsUnavailableAndProviderFailureLeaveCheckOutIntact(): void
    {
        $this->enableEvent();
        global $wpdb;

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        Settings::flushCache();
        $fired = false;
        $fault = static function ( $query ) use ( &$fired ) {
            if ( str_contains( (string) $query, 'SELECT `key`, value_json FROM ' ) && str_contains( (string) $query, 'cpms_settings' ) ) {
                $fired = true;
                return str_replace( 'cpms_settings', 'cpms_sms_config_missing_settings', (string) $query );
            }
            return $query;
        };
        $previous = $wpdb->suppress_errors( true );
        add_filter( 'query', $fault, 5 );
        try {
            $result = App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous );
            Settings::flushCache();
        }

        self::assertTrue( $fired, 'fixture: the settings read really failed' );
        self::assertSame( 'checked_out', (string) $result['status'], 'the check-out succeeded; status=' . (string) $result['status'] );
        self::assertSame( 'checked_out', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d',
            [ $visit ]
        ), 'the Visit stays checked_out' );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'no row is written on an unverifiable settings read' );
        // Positive control for the failure entry that the no-mobile cell asserts
        // is absent: an unverifiable settings read does write one for its Visit.
        self::assertSame( 1, $this->failureEntriesForVisit( $visit ), 'a real failure is recorded for its Visit' );

        $this->recorder->failNextRetryable = true;
        $healthy = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $healthy, 'معافیت' )['status'] );
        $rows = $this->messageRows();
        self::assertCount( 1, $rows, 'the queued row exists before dispatch; rows=' . count( $rows ) );
        App::smsService()->dispatchMessage( (int) $rows[0]['id'] );
        $status = (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ (int) $rows[0]['id'] ]
        );
        self::assertNotSame( 'SENT', $status, 'the provider failure is recorded on the message; status=' . $status );
        self::assertSame( 'checked_out', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d',
            [ $healthy ]
        ), 'the Visit is unaffected by the provider failure' );
    }

    // ---------------------------------------------------------------- T9 ---

    /**
     * T9 — a patient without a usable mobile number: no SMS row, no job, no
     * provider call, and no failure entry.
     *
     * The failure-entry assertion is what separates this cell from the service's
     * own mobile validation: a row that reached the SMS service would be rejected
     * there and logged as `visit.thank_you_sms_failed`. The positive control for
     * that log entry lives in the injected-settings-failure cell of this class.
     */
    public function testPatientWithoutMobileGetsNoMessageAndNoError(): void
    {
        $this->enableEvent();
        $noMobile = $this->makePatient( $this->clinicId, '', 'NoMobile', 'Patient' );
        // Fixture existence: the enabling switch really reads ON, so the empty
        // mobile number is the only reason for silence.
        self::assertTrue( App::smsService()->templates()['events'][ SmsEvents::VISIT_THANK_YOU ]['enabled'], 'fixture: the event is ON' );

        $visit = $this->visitRow( $this->clinicId, $noMobile, 'walk_in', null, 'awaiting_payment' );
        $result = App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' );
        self::assertSame( 'checked_out', (string) $result['status'], 'check-out succeeds; status=' . (string) $result['status'] );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'no row without a mobile number' );
        self::assertSame( 0, $this->countJobs(), 'no send job without a mobile number' );
        self::assertCount( 0, $this->recorder->textSends, 'no provider call without a mobile number' );
        self::assertSame( 0, $this->failureEntriesForVisit( $visit ), 'no failure entry for a missing mobile number; visit_id=' . (string) $visit );
        self::assertSame( 'checked_out', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d',
            [ $visit ]
        ), 'the Visit stays checked_out' );
    }

    // --------------------------------------------------------------- T10 ---

    /**
     * T10 — clinic isolation: one Clinic's switch, template and window does not
     * change the other Clinic's behaviour.
     *
     * The cell drives check-out under an explicit scope of the Visit's own Clinic
     * (`ClinicScope::forClinic()` for each side before the call), so it asserts the
     * per-Clinic configuration and the row's own `clinic_id`. Code reading, not
     * asserted by a test: the binding half — that the publish path reads
     * `clinic_id` from the durable Visit row (`VisitService.php:539`) and binds
     * that Clinic for the one call (`SmsService::sendEventForClinic()`,
     * `SmsService.php:250`, `bindClinicScope()` at `:304`) — because no cell holds
     * an ambient request scope that differs from the Visit Clinic.
     */
    public function testClinicTwoSwitchDoesNotAffectClinicOneAndViceVersa(): void
    {
        $this->enableEvent();

        $clinicTwoPatient   = $this->makePatient( $this->clinicTwo, '09127000202', 'Second', 'Clinic' );
        $clinicTwoClinician = $this->makeClinician( $this->clinicTwo, 0 );
        $clinicTwoVisit     = $this->visitRow( $this->clinicTwo, $clinicTwoPatient, 'walk_in', null, 'awaiting_payment', $clinicTwoClinician );
        App::replaceExplicitScope( ClinicScope::forClinic( $this->clinicTwo ) );
        $secondResult = App::visitService()->checkout( $this->secretaryUserId, $clinicTwoVisit, 'معافیت' );
        self::assertSame( 'checked_out', (string) $secondResult['status'], 'clinic 2 check-out succeeds; status=' . (string) $secondResult['status'] );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'clinic 1\'s enable switch does not reach clinic 2' );

        // Positive control: same actor and fixtures in clinic 1.
        App::replaceExplicitScope( ClinicScope::forClinic( $this->clinicId ) );
        $clinicOneVisit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $clinicOneVisit, 'معافیت' )['status'] );
        $rows = $this->messageRows();
        self::assertCount( 1, $rows, 'clinic 1 sends exactly one row; rows=' . count( $rows ) );
        self::assertSame( $this->clinicId, (int) $rows[0]['clinic_id'], 'the row belongs to clinic 1; clinic_id=' . (string) $rows[0]['clinic_id'] );

        // A clinic-2 template and window write must not change clinic 1.
        App::replaceExplicitScope( ClinicScope::forClinic( $this->clinicTwo ) );
        self::assertTrue( App::smsService()->saveTemplate( SmsEvents::VISIT_THANK_YOU, '', $this->secretaryUserId, true, 'متن کلینیک دوم {{patient_name}} در {{clinic_name}}' )['ok'] );
        self::assertTrue( App::smsService()->save_sending_window( '10:00', '11:00', $this->secretaryUserId )['ok'] );
        App::replaceExplicitScope( ClinicScope::forClinic( $this->clinicId ) );
        self::assertNotSame(
            'متن کلینیک دوم {{patient_name}} در {{clinic_name}}',
            (string) ( App::settings()->get( 'sms.templates', [] )[ SmsEvents::VISIT_THANK_YOU ]['local_text'] ?? '' ),
            'the clinic 2 text did not leak into clinic 1'
        );
        self::assertSame( '08:00', (string) App::settings()->get( 'notif.quiet_hours_start' ), 'the clinic 2 window did not leak into clinic 1' );
    }

    // --------------------------------------------------------------- T11 ---

    /**
     * T11 — privacy: no NID and no medical text in the message, vars, audit,
     * operational log, notification or provider sinks.
     *
     * The sentinel values are really written into the data first (patient name
     * carries the NID, the Visit carries a diagnosis note), so each negative
     * assertion is fed.
     */
    public function testNoNationalIdOrMedicalTextInMessageAuditLogOrNotificationSinks(): void
    {
        $this->enableEvent();
        $nid = self::NID_DIGITS;
        $patient = $this->makePatient( $this->clinicId, '09127000303', 'Sara ' . $nid, 'Note', $nid );
        $visit = App::visitService()->walkIn( $this->secretaryUserId, $patient, $this->clinicianId );
        $visitId = (int) $visit['id'];
        App::visitService()->transition( $this->doctorUserId, $visitId, 'call' );
        App::visitService()->transition( $this->doctorUserId, $visitId, 'start' );
        // The chief complaint is mandatory before `complete`; it carries the same
        // sentinel so the medical text really exists in the clinical table.
        App::clinicalService()->addNote( $this->doctorUserId, $visitId, [
            'category'     => 'chief_complaint',
            'visibility'   => 'patient_visible',
            'content_text' => self::MEDICAL_TEXT,
        ] );
        App::clinicalService()->addNote( $this->doctorUserId, $visitId, [
            'category'     => 'diagnosis',
            'visibility'   => 'patient_visible',
            'content_text' => self::MEDICAL_TEXT,
        ] );
        App::clinicalService()->completeConsultation( $this->doctorUserId, $visitId );

        self::assertSame( $nid, (string) App::db()->fetchValue(
            'SELECT national_id FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d',
            [ $patient ]
        ), 'fixture: the NID is really stored for this patient' );
        self::assertSame( 2, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinical_notes' ) . ' WHERE visit_id = %d AND content_text = %s',
            [ $visitId, self::MEDICAL_TEXT ]
        ), 'fixture: both medical sentinel notes are really stored' );

        App::visitService()->transition( $this->secretaryUserId, $visitId, 'invoice_ready' );
        $closed = App::visitService()->checkout( $this->secretaryUserId, $visitId, 'معافیت' );
        self::assertSame( 'checked_out', (string) $closed['status'], 'check-out status=' . (string) $closed['status'] );
        $rows = $this->messageRows();
        self::assertCount( 1, $rows, 'one row for the privacy cell; rows=' . count( $rows ) );
        self::assertStringContainsString( '[nid-redacted]', (string) $rows[0]['message'], 'the stored text carries the redaction marker' );

        $sinks = [
            'sms.message'   => (string) $rows[0]['message'],
            'sms.vars_json' => (string) $rows[0]['vars_json'],
            'audit'         => (string) wp_json_encode( App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_audit_logs' ) ) ),
            'operational'   => (string) wp_json_encode( App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_operational_logs' ) ) ),
            'notifications' => (string) wp_json_encode( App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_notifications' ) ) ),
        ];
        foreach ( $sinks as $sink => $payload ) {
            self::assertStringNotContainsString( $nid, $payload, 'NID leaked into ' . $sink );
            self::assertStringNotContainsString( self::MEDICAL_TEXT, $payload, 'medical text leaked into ' . $sink );
        }

        App::smsService()->dispatchMessage( (int) $rows[0]['id'] );
        self::assertCount( 1, $this->recorder->textSends, 'one provider call; calls=' . count( $this->recorder->textSends ) );
        self::assertStringNotContainsString( $nid, $this->recorder->textSends[0]['message'], 'NID leaked to the provider text' );
        self::assertStringNotContainsString( self::MEDICAL_TEXT, $this->recorder->textSends[0]['message'], 'medical text leaked to the provider text' );
    }

    // --------------------------------------------------------------- T12 ---

    /**
     * T12 — the configuration route lists the event, reports it OFF by default,
     * accepts the default text and still rejects a text without the required
     * variables.
     */
    public function testTemplateRouteListsEventOffByDefaultAndAcceptsDefaultText(): void
    {
        $manager = self::factory()->user->create( [ 'role' => 'administrator' ] );
        get_userdata( $manager )->add_cap( 'cpms_sms_config' );
        self::assertGreaterThan( 0, cpms_test_seed_membership( $manager, $this->clinicId, 'cpms_manager' ), 'fixture: manager membership' );
        wp_set_current_user( $manager );

        $listing = $this->smsRoute( 'GET', '/sms/templates', [] );
        self::assertSame( 200, $listing->get_status(), 'status=' . $listing->get_status() );
        $events = (array) ( $listing->get_data()['data']['events'] ?? [] );
        self::assertArrayHasKey( SmsEvents::VISIT_THANK_YOU, $events, 'the event is listed among: ' . implode( ',', array_keys( $events ) ) );
        self::assertFalse( (bool) $events[ SmsEvents::VISIT_THANK_YOU ]['enabled'], 'listed as OFF by default' );
        $defaultText = (string) $events[ SmsEvents::VISIT_THANK_YOU ]['default_text'];
        self::assertSame(
            '{{patient_name}} عزیز، از اعتماد شما به {{clinic_name}} سپاسگزاریم. برایتان سلامتی و بهبودی کامل آرزومندیم.',
            $defaultText,
            'default_text=' . $defaultText
        );

        $saved = $this->smsRoute( 'POST', '/sms/templates', [
            'event'       => SmsEvents::VISIT_THANK_YOU,
            'template_id' => '',
            'enabled'     => true,
            'local_text'  => $defaultText,
        ] );
        self::assertSame( 200, $saved->get_status(), 'the default text is accepted; status=' . $saved->get_status() . ' code=' . (string) ( $saved->get_data()['code'] ?? '' ) );

        $after = $this->smsRoute( 'GET', '/sms/templates', [] );
        self::assertTrue( (bool) $after->get_data()['data']['events'][ SmsEvents::VISIT_THANK_YOU ]['enabled'], 'the enabled switch round-trips' );
        self::assertSame( $defaultText, (string) $after->get_data()['data']['events'][ SmsEvents::VISIT_THANK_YOU ]['local_text'], 'the accepted text is stored' );

        $missing = $this->smsRoute( 'POST', '/sms/templates', [
            'event'       => SmsEvents::VISIT_THANK_YOU,
            'template_id' => '',
            'enabled'     => true,
            'local_text'  => 'متن بدون متغیر ضروری',
        ] );
        self::assertSame( 400, $missing->get_status(), 'a text without the required variables is rejected; status=' . $missing->get_status() );
        self::assertSame( 'CLINIC_SMS_MISSING_VARIABLE', (string) ( $missing->get_data()['code'] ?? '' ), 'code=' . (string) ( $missing->get_data()['code'] ?? '' ) );

        $unchanged = $this->smsRoute( 'GET', '/sms/templates', [] );
        self::assertSame( $defaultText, (string) $unchanged->get_data()['data']['events'][ SmsEvents::VISIT_THANK_YOU ]['local_text'], 'the rejected write did not overwrite the stored template' );
    }

    // --------------------------------------------------------------- T13 ---

    /**
     * T13 — the key formula itself: the thank-you key is the date-free hash of
     * Clinic, event, context type and context id, and an appointment event's key
     * is the same hash with the UTC date appended.
     *
     * Both sides are computed here from the production formula, so a date that
     * crept into the visit key (or a date that went missing from the other
     * events' keys) changes one of the two equalities.
     */
    public function testVisitKeyEqualsDateFreeFormulaWhileAppointmentKeyCarriesTheDate(): void
    {
        $this->enableEvent();
        App::smsService()->saveTemplate( SmsEvents::APPT_CONFIRMED, '', $this->secretaryUserId, true );

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' );
        $visitRow = $this->messageRowForVisit( $visit );
        $expected_visit_key = hash( 'sha256', $this->clinicId . '|' . SmsEvents::VISIT_THANK_YOU . '|visit|' . $visit );
        self::assertSame(
            $expected_visit_key,
            (string) $visitRow['dedupe_key'],
            'the visit key is the date-free formula; stored=' . (string) $visitRow['dedupe_key'] . ' expected=' . $expected_visit_key
        );

        $appointment = $this->appointmentRow( $this->clinicId, $this->patientId, $this->clinicianId );
        $date_before_appointment_send = gmdate( 'Y-m-d' );
        $appointment_send = App::smsService()->sendEvent(
            $this->clinicId,
            SmsEvents::APPT_CONFIRMED,
            self::MOBILE_ONE,
            [
                'patient_name'     => 'Eot Patient',
                'doctor_name'      => 'Dr EOT',
                'appointment_date' => '1405/09/10',
                'appointment_time' => '12:30',
                'clinic_name'      => 'کلینیک پیش‌فرض',
            ],
            'appointment',
            $appointment
        );
        $date_after_appointment_send = gmdate( 'Y-m-d' );
        self::assertGreaterThan( 0, (int) $appointment_send['message_id'], 'fixture: the appointment message exists; id=' . (string) $appointment_send['message_id'] );
        $appointment_row = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ (int) $appointment_send['message_id'] ]
        );
        self::assertNotNull( $appointment_row, 'fixture: the appointment row is readable' );
        $stored_appointment_key = (string) $appointment_row['dedupe_key'];
        if ( $date_before_appointment_send === $date_after_appointment_send ) {
            // The same UTC date was read on both sides of the send, so the key
            // carries that date and nothing else is a candidate.
            $expected_appointment_key = hash( 'sha256', $this->clinicId . '|' . SmsEvents::APPT_CONFIRMED . '|appointment|' . $appointment . '|' . $date_before_appointment_send );
            self::assertSame(
                $expected_appointment_key,
                $stored_appointment_key,
                'the appointment key carries the UTC date of the send; stored=' . $stored_appointment_key . ' expected=' . $expected_appointment_key . ' date=' . $date_before_appointment_send
            );
        } else {
            // UTC midnight was crossed between the two reads, so either observed
            // date is the one the key was built from.
            $candidates                = [];
            foreach ( [ $date_before_appointment_send, $date_after_appointment_send ] as $candidate_date ) {
                $candidates[ hash( 'sha256', $this->clinicId . '|' . SmsEvents::APPT_CONFIRMED . '|appointment|' . $appointment . '|' . $candidate_date ) ] = $candidate_date;
            }
            self::assertArrayHasKey( $stored_appointment_key, $candidates, 'the appointment key is the date-bearing formula for an observed date; stored=' . $stored_appointment_key . ' candidates=' . implode( ',', $candidates ) );
        }
        $without_date_key = hash( 'sha256', $this->clinicId . '|' . SmsEvents::APPT_CONFIRMED . '|appointment|' . $appointment );
        self::assertNotSame( $without_date_key, $stored_appointment_key, 'the appointment key is not the date-free formula; stored=' . $stored_appointment_key );
        self::assertNotSame( $expected_visit_key, $stored_appointment_key, 'the two keys are different shapes' );
    }

    // --------------------------------------------------------------- T14 ---

    /**
     * T14 — dispatch time, window closed: the send job runs after the window
     * closed, so the provider is not called, the row is put back to QUEUED and the
     * job is re-armed for the opening computed here from explicit times.
     *
     * The row is moved to RETRYING before the dispatch on purpose. The deferral
     * branch rewrites the status to QUEUED (`SmsService.php:566`), so a row that
     * already read QUEUED would satisfy the status assertion from its own fixture
     * and the cell would not depend on that line. RETRYING is a legal in-flight
     * status that is not terminal, so the dispatch proceeds past the terminal
     * guard at `SmsService.php:548-550`, and the assertion below fails if :566 is
     * removed.
     */
    public function testDispatchWhileWindowClosedKeepsRowQueuedAndRearmsJobForNextOpening(): void
    {
        $this->enableEvent();
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        Settings::flushCache();

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' )['status'] );
        $row = $this->messageRowForVisit( $visit );
        self::assertSame( 'QUEUED', (string) $row['status'], 'fixture: the record-time window was open; status=' . (string) $row['status'] );
        self::assertCount( 0, $this->recorder->textSends, 'fixture: nothing was dispatched at record time' );
        App::db()->update( 'cpms_sms_messages', [ 'status' => 'RETRYING' ], [ 'id' => (int) $row['id'] ] );
        self::assertSame( 'RETRYING', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ (int) $row['id'] ]
        ), 'fixture: the row is in flight, not QUEUED, before the dispatch' );
        $jobs_before = $this->countJobs();

        // 21:30 Asia/Tehran — after the window closed on the same day.
        self::pinDispatchNow( '2026-03-10 18:00:00' );
        try {
            $dispatched = $this->dispatchThroughTheHandler( (int) $row['id'] );
        } finally {
            self::pinDispatchNow( self::PINNED_UTC );
        }

        self::assertCount( 0, $this->recorder->textSends, 'no provider call while the window is closed; calls=' . count( $this->recorder->textSends ) );
        $after = App::db()->fetchRow( 'SELECT * FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d', [ (int) $row['id'] ] );
        self::assertNotNull( $after, 'fixture: the row is still readable' );
        self::assertSame( 'QUEUED', (string) $after['status'], 'the deferral puts the row back to queued; status=' . (string) $after['status'] );
        self::assertSame( $jobs_before + 1, $this->countJobs(), 'the deferral re-arms exactly one job' );
        $rearmed = $this->lastSmsJob();
        self::assertNotNull( $rearmed, 'fixture: the re-armed job is readable' );
        self::assertSame( (int) $row['id'], (int) ( json_decode( (string) $rearmed['payload_json'], true )['message_id'] ?? 0 ), 'the re-armed job carries this message' );
        $expected_opening = ( new \DateTimeImmutable( '2026-03-11 08:00:00', new \DateTimeZone( 'Asia/Tehran' ) ) )
            ->setTimezone( new \DateTimeZone( 'UTC' ) )
            ->format( 'Y-m-d H:i:s.000' );
        self::assertSame( $expected_opening, (string) $rearmed['run_after'], 'run_after=' . (string) $rearmed['run_after'] . ' expected=' . $expected_opening );
    }

    // --------------------------------------------------------------- T15 ---

    /**
     * T15 — dispatch time, window open: the send job runs inside the window, so
     * the provider is called once with the stored text and the row reaches SENT.
     */
    public function testDispatchInsideWindowCallsProviderOnceAndMarksRowSent(): void
    {
        $this->enableEvent();
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        Settings::flushCache();

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' )['status'] );
        $row = $this->messageRowForVisit( $visit );
        self::assertSame( 'QUEUED', (string) $row['status'], 'fixture: the row is queued; status=' . (string) $row['status'] );

        // 13:30 Asia/Tehran — inside the window on the same day.
        self::pinDispatchNow( '2026-03-10 10:00:00' );
        try {
            $this->dispatchThroughTheHandler( (int) $row['id'] );
        } finally {
            self::pinDispatchNow( self::PINNED_UTC );
        }

        self::assertCount( 1, $this->recorder->textSends, 'one provider call; calls=' . count( $this->recorder->textSends ) );
        $sent = $this->recorder->textSends[0];
        self::assertSame( self::MOBILE_ONE, $sent['mobile'], 'provider mobile=' . $sent['mobile'] );
        self::assertStringContainsString( 'Eot Patient', $sent['message'], 'the patient placeholder is rendered; text=' . $sent['message'] );
        self::assertStringContainsString( 'کلینیک پیش‌فرض', $sent['message'], 'the clinic placeholder is rendered; text=' . $sent['message'] );
        foreach ( [ 'DIAG-SENTINEL', self::NID_DIGITS ] as $forbidden ) {
            self::assertStringNotContainsString( $forbidden, $sent['message'], 'no medical or identity content in the dispatched text' );
        }
        $after = App::db()->fetchRow( 'SELECT * FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d', [ (int) $row['id'] ] );
        self::assertNotNull( $after, 'fixture: the row is still readable' );
        self::assertSame( 'SENT', (string) $after['status'], 'the row is SENT; status=' . (string) $after['status'] );
    }

    // --------------------------------------------------------------- T16 ---

    /**
     * T16 — a regenerated row after FAILED: dispatched while the window is closed,
     * it waits like a first generation and reaches no provider.
     */
    public function testRegeneratedRowAfterFailedIsNotSentWhileWindowClosed(): void
    {
        $this->enableEvent();
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        Settings::flushCache();

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' )['status'] );
        $first = $this->messageRowForVisit( $visit );
        App::db()->update( 'cpms_sms_messages', [ 'status' => 'FAILED' ], [ 'id' => (int) $first['id'] ] );
        self::assertSame( 'FAILED', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ (int) $first['id'] ]
        ), 'fixture: the first generation is FAILED' );

        $regenerated = App::smsService()->sendEvent(
            $this->clinicId,
            SmsEvents::VISIT_THANK_YOU,
            self::MOBILE_ONE,
            [ 'patient_name' => 'Eot Patient', 'clinic_name' => 'کلینیک پیش‌فرض' ],
            'visit',
            $visit
        );
        self::assertNotSame( (int) $first['id'], (int) $regenerated['message_id'], 'fixture: a new generation exists; id=' . (string) $regenerated['message_id'] );

        self::pinDispatchNow( '2026-03-10 18:00:00' );
        try {
            $this->dispatchThroughTheHandler( (int) $regenerated['message_id'] );
        } finally {
            self::pinDispatchNow( self::PINNED_UTC );
        }

        self::assertCount( 0, $this->recorder->textSends, 'no provider call for a regenerated row while closed; calls=' . count( $this->recorder->textSends ) );
        self::assertSame( 'QUEUED', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ (int) $regenerated['message_id'] ]
        ), 'the regenerated row stays queued' );
    }

    // --------------------------------------------------------------- T17 ---

    /**
     * T17 — both Visit shapes at dispatch time in stage 1: each reaches the
     * provider once, with the patient and clinic placeholders rendered and no
     * medical or identity content. The shapes are the ones the record-time licence
     * cell uses.
     *
     * The patient really carries an NID and the Visit really carries a diagnosis
     * note with the medical sentinel, so the two negative assertions are about
     * text that exists in the database. A body that copied either would fail the
     * assertion that names the stored sentinel.
     */
    public function testStageOneDispatchReachesProviderForBothVisitShapes(): void
    {
        $this->enableEvent();
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        Settings::flushCache();

        $dispatch_nid = '0099123456';
        $patient = $this->makePatient( $this->clinicId, '09127000404', 'Eot', 'Dispatch', $dispatch_nid );
        $appointment = $this->appointmentRow( $this->clinicId, $patient, $this->clinicianId );
        $scheduled = $this->visitRow( $this->clinicId, $patient, 'scheduled', $appointment, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $scheduled, 'معافیت' )['status'], 'stage 1: the appointment Visit closes' );
        $walkIn = $this->visitRow( $this->clinicId, $patient, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $walkIn, 'معافیت' )['status'], 'stage 1: the walk-in Visit closes' );

        // Fixture existence for the two sentinels the assertions below deny.
        self::assertSame( $dispatch_nid, (string) App::db()->fetchValue(
            'SELECT national_id FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d',
            [ $patient ]
        ), 'fixture: the NID is really stored for this patient; nid=' . (string) App::db()->fetchValue(
            'SELECT national_id FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d',
            [ $patient ]
        ) );
        // The medical sentinel is stored as a real clinical note of the walk-in
        // Visit (cpms_visits has no free-text column; the clinical table does).
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinical_notes
                 (clinic_id, visit_id, patient_id, clinician_id, category, visibility, content_text, version, is_archived, created_by_wp_user_id, created_at, updated_at)
             VALUES (%d, %d, %d, %d, %s, %s, %s, 1, 0, %d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->clinicId,
            $walkIn,
            $patient,
            $this->clinicianId,
            'diagnosis',
            'patient_visible',
            self::MEDICAL_TEXT,
            $this->doctorUserId,
            $now,
            $now
        ) );
        self::assertSame( 1, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinical_notes' ) . ' WHERE visit_id = %d AND content_text = %s',
            [ $walkIn, self::MEDICAL_TEXT ]
        ), 'fixture: the medical sentinel is really stored for the walk-in Visit; visit_id=' . (string) $walkIn );

        $scheduledRow = $this->messageRowForVisit( $scheduled );
        $walkInRow    = $this->messageRowForVisit( $walkIn );
        self::assertNotSame( (int) $scheduledRow['id'], (int) $walkInRow['id'], 'each shape owns its own row' );
        self::assertCount( 0, $this->recorder->textSends, 'fixture: nothing was dispatched at record time' );

        self::pinDispatchNow( '2026-03-10 10:00:00' );
        try {
            $this->dispatchThroughTheHandler( (int) $scheduledRow['id'] );
            $this->dispatchThroughTheHandler( (int) $walkInRow['id'] );
        } finally {
            self::pinDispatchNow( self::PINNED_UTC );
        }

        self::assertCount( 2, $this->recorder->textSends, 'one provider call per Visit shape; calls=' . count( $this->recorder->textSends ) );
        foreach ( $this->recorder->textSends as $sent ) {
            self::assertSame( '09127000404', $sent['mobile'], 'provider mobile=' . $sent['mobile'] );
            self::assertStringContainsString( 'Eot Dispatch', $sent['message'], 'the patient placeholder result is in the dispatched text; text=' . $sent['message'] );
            self::assertStringContainsString( 'کلینیک پیش‌فرض', $sent['message'], 'the clinic placeholder is rendered; text=' . $sent['message'] );
            foreach ( [ 'DIAG-SENTINEL', $dispatch_nid ] as $forbidden ) {
                self::assertStringNotContainsString( $forbidden, $sent['message'], 'no medical or identity content in the dispatched text; forbidden=' . $forbidden );
            }
        }
        self::assertSame( 'SENT', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ (int) $scheduledRow['id'] ]
        ), 'the appointment Visit row is SENT' );
        self::assertSame( 'SENT', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ (int) $walkInRow['id'] ]
        ), 'the walk-in Visit row is SENT' );
    }

    // --------------------------------------------------------------- T22 ---

    /**
     * T22 — a repeated other event whose first generation FAILED: while the UTC
     * date is unchanged the second attempt stores no second row, and the job it
     * enqueues carries `message_id 0`.
     *
     * The day-scoped key is 64 hex characters and the column is `CHAR(64)`
     * (`2026_09_05_0003_sms_messages.php:36`) under a unique key (`:42`), so a
     * value longer than the column does not become a second row. With main's
     * suffix (`SmsService.php:441`, the line is identical to main) and without
     * it, the second insert ends in the same one-row outcome, because the
     * suffixed value does not fit the column and the bare base key duplicates the
     * first row. Whether the suffix is appended is therefore code reading, not
     * asserted by a test; what this cell asserts is the outcome and the job the
     * second attempt leaves behind. A replacement of the suffix with a fitting
     * derived hash would store a second row and fail the count below.
     *
     * The keys carry the UTC date, so the row count depends on the date each
     * attempt reads. The cell compares the date carried by the failed generation's
     * key with the dates read around the second attempt: while they agree the
     * second insert meets the same key and the one-row count below is asserted;
     * across a crossed UTC midnight the second insert meets that key or the other
     * observed date, and the other branch asserts one or two rows and, when the
     * row exists, that its key is one of those two dates.
     *
     * Mechanism, from code reading of WordPress 7.1.3 `wpdb`, not asserted by a
     * test: `_insert_replace_helper()` runs `process_fields()` before it builds
     * the INSERT (`class-wpdb.php:2593`); for an ASCII value in a `char` column
     * `strip_invalid_text()` truncates to the column length (`:3658`, `:3666`),
     * the converted value differs from the input (`:2830`), and
     * `process_fields()` records the error (`:2842`) and returns false (`:2855`),
     * so `wpdb::insert()` returns false before an INSERT is sent. The database
     * SQL mode is not the mechanism; it is printed in the message as context.
     */
    public function testRepeatedOtherEventAfterFailedGenerationStoresNoSecondRow(): void
    {
        $this->enableEvent();
        App::smsService()->saveTemplate( SmsEvents::APPT_CONFIRMED, '', $this->secretaryUserId, true );
        $appointment = $this->appointmentRow( $this->clinicId, $this->patientId, $this->clinicianId );
        $vars        = [
            'patient_name'     => 'Eot Patient',
            'doctor_name'      => 'Dr EOT',
            'appointment_date' => '1405/09/10',
            'appointment_time' => '12:30',
            'clinic_name'      => 'کلینیک پیش‌فرض',
        ];
        $date_before = gmdate( 'Y-m-d' );
        $first       = App::smsService()->sendEvent( $this->clinicId, SmsEvents::APPT_CONFIRMED, self::MOBILE_ONE, $vars, 'appointment', $appointment );
        $date_after  = gmdate( 'Y-m-d' );
        $first_id    = (int) $first['message_id'];
        self::assertGreaterThan( 0, $first_id, 'fixture: the first generation exists; id=' . (string) $first_id );

        $base_candidates = [];
        foreach ( [ $date_before, $date_after ] as $candidate_date ) {
            $base_candidates[ hash( 'sha256', $this->clinicId . '|' . SmsEvents::APPT_CONFIRMED . '|appointment|' . $appointment . '|' . $candidate_date ) ] = $candidate_date;
        }
        $stored_first_key = (string) App::db()->fetchValue(
            'SELECT dedupe_key FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ $first_id ]
        );
        self::assertArrayHasKey( $stored_first_key, $base_candidates, 'fixture: the first generation carries the day-scoped formula for an observed date; stored=' . $stored_first_key . ' candidates=' . implode( ',', $base_candidates ) );
        self::assertSame( 64, strlen( $stored_first_key ), 'fixture: the base key fills the whole CHAR(64) column; length=' . strlen( $stored_first_key ) );
        // The UTC date the failed generation's key carries. The second attempt
        // recomputes that same key only while the UTC clock stays on this date.
        $first_key_date = (string) $base_candidates[ $stored_first_key ];
        // Main's suffix derived here from the two observed values (the stored key
        // and the row id); the suffixed value is not stored anywhere, so this is
        // the length of main's formula computed in the test, not an observation.
        $suffix_key = $stored_first_key . '-' . $first_id;
        self::assertGreaterThan( 64, strlen( $suffix_key ), 'main\'s suffixed key is longer than the column; length=' . strlen( $suffix_key ) . ' key=' . $suffix_key );

        App::db()->update( 'cpms_sms_messages', [ 'status' => 'FAILED' ], [ 'id' => $first_id ] );
        self::assertSame( 'FAILED', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d',
            [ $first_id ]
        ), 'fixture: the first generation is FAILED' );

        $jobs_before_second = $this->countJobs();
        $date_before_second = gmdate( 'Y-m-d' );
        $second             = App::smsService()->sendEvent( $this->clinicId, SmsEvents::APPT_CONFIRMED, self::MOBILE_ONE, $vars, 'appointment', $appointment );
        $date_after_second  = gmdate( 'Y-m-d' );
        $sql_mode           = (string) App::db()->fetchValue( 'SELECT @@sql_mode' );
        $rows               = App::db()->fetchAll(
            'SELECT id, status, dedupe_key FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE event = %s AND context_type = %s AND context_id = %d ORDER BY id ASC',
            [ SmsEvents::APPT_CONFIRMED, 'appointment', $appointment ]
        );
        // The second attempt recomputes the day-scoped key from the UTC date of
        // that call. While that date equals the one the failed generation was keyed
        // under, the second insert lands on the same key; a crossed UTC midnight
        // can key it under the other observed date instead.
        $second_dates = [ $date_before_second, $date_after_second ];
        if ( $first_key_date === $date_before_second && $date_before_second === $date_after_second ) {
            self::assertCount( 1, (array) $rows, 'no second generation is stored for a repeated other event; rows=' . wp_json_encode( $rows ) . ' sql_mode (context only)=' . $sql_mode . ' second message_id=' . (string) ( $second['message_id'] ?? '' ) );
            $expected_job_message_id = 0;
        } else {
            self::assertContains( count( (array) $rows ), [ 1, 2 ], 'one UTC date was read before the second attempt and one after it, so the second insert either lands on the failed generation key or on the other observed date; rows=' . wp_json_encode( $rows ) . ' dates=' . $first_key_date . '/' . $date_before_second . '/' . $date_after_second );
            $second_keys = [];
            foreach ( $second_dates as $second_date ) {
                $second_keys[ hash( 'sha256', $this->clinicId . '|' . SmsEvents::APPT_CONFIRMED . '|appointment|' . $appointment . '|' . $second_date ) ] = $second_date;
            }
            if ( 2 === count( (array) $rows ) ) {
                self::assertArrayHasKey( (string) ( $rows[1]['dedupe_key'] ?? '' ), $second_keys, 'the second generation carries one of the dates observed around its send; stored=' . (string) ( $rows[1]['dedupe_key'] ?? '' ) . ' candidates=' . implode( ',', $second_keys ) );
            }
            $expected_job_message_id = 2 === count( (array) $rows ) ? (int) ( $rows[1]['id'] ?? 0 ) : 0;
        }
        $surviving = (array) $rows[0];
        self::assertSame( $first_id, (int) ( $surviving['id'] ?? 0 ), 'the surviving row is the failed generation; rows=' . wp_json_encode( $rows ) );
        self::assertSame( 'FAILED', (string) ( $surviving['status'] ?? '' ), 'the surviving row keeps its status; rows=' . wp_json_encode( $rows ) );
        // The second attempt did reach the queue: JobQueue::enqueue() discards the
        // result of the row insert (SmsService.php:449-476 reads no return value),
        // so the job it writes carries the id of the row that insert stored, and 0
        // when it stored none.
        self::assertSame( $jobs_before_second + 1, $this->countJobs(), 'the second attempt still enqueues one send job; jobs=' . $this->countJobs() . ' before=' . $jobs_before_second );
        $second_job = $this->lastSmsJob();
        self::assertNotNull( $second_job, 'fixture: the second attempt left a job row' );
        self::assertSame( $expected_job_message_id, (int) ( json_decode( (string) $second_job['payload_json'], true )['message_id'] ?? -1 ), 'the job names the row the second insert stored, or 0 when it stored none; payload=' . (string) $second_job['payload_json'] . ' second message_id=' . (string) ( $second['message_id'] ?? '' ) );
    }

    // --------------------------------------------------------------- T23 ---

    /**
     * T23 — the window helper's zone contract: a null zone reads the Clinic row's
     * own zone, an explicit empty string is used as given and falls back to UTC
     * when the parser rejects it, and an explicit zone is honoured.
     *
     * Expected values are literal strings computed here from an instant that is in
     * the window in one zone and outside it in the other, so a helper that ignored
     * the argument would fail the comparison.
     */
    public function testWindowHelperZoneContract(): void
    {
        $instant = new \DateTimeImmutable( '2026-03-10 22:30:00', new \DateTimeZone( 'UTC' ) );
        $settings = App::settings();
        // Fixture existence: the clinic really carries a zone of its own, and it is
        // not UTC, so the null case is distinguishable from the explicit-empty case.
        self::assertSame( 'Asia/Tehran', $settings->clinicTimezone(), 'fixture: the Clinic zone is Asia/Tehran; zone=' . $settings->clinicTimezone() );

        $from_clinic = NotificationService::sms_window_at( $settings, null, $instant );
        self::assertSame( false, $from_clinic['open'], 'null reads the Clinic zone (Asia/Tehran 02:00, closed); open=' . var_export( $from_clinic['open'], true ) );
        self::assertSame(
            '2026-03-11 04:30:00',
            $from_clinic['opening']->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
            'the next opening in the Clinic zone is 08:00 Asia/Tehran (04:30 UTC) the following local day; opening=' . $from_clinic['opening']->format( 'Y-m-d H:i:s' )
        );

        $explicit_zone = NotificationService::sms_window_at( $settings, 'Asia/Tehran', $instant );
        self::assertSame( $from_clinic['open'], $explicit_zone['open'], 'the explicit Clinic zone matches the null default; open=' . var_export( $explicit_zone['open'], true ) );

        $empty_zone = NotificationService::sms_window_at( $settings, '', $instant );
        self::assertSame( false, $empty_zone['open'], 'an explicit empty zone falls back to UTC, where 22:30 is closed; open=' . var_export( $empty_zone['open'], true ) );
        self::assertSame(
            '2026-03-11 08:00:00',
            $empty_zone['opening']->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
            'the UTC fallback opens at 08:00 UTC, unlike the Clinic zone; opening=' . $empty_zone['opening']->format( 'Y-m-d H:i:s' )
        );

        $utc_zone = NotificationService::sms_window_at( $settings, 'UTC', $instant );
        self::assertSame( $empty_zone['open'], $utc_zone['open'], 'the explicit-empty result matches an explicit UTC zone; open=' . var_export( $utc_zone['open'], true ) );
        self::assertSame(
            $utc_zone['opening']->format( 'Y-m-d H:i:s' ),
            $empty_zone['opening']->format( 'Y-m-d H:i:s' ),
            'the explicit-empty opening matches the UTC opening; empty=' . $empty_zone['opening']->format( 'Y-m-d H:i:s' ) . ' utc=' . $utc_zone['opening']->format( 'Y-m-d H:i:s' )
        );
    }

    // --------------------------------------------------------------- T21 ---

    /**
     * T21 — the licence refusal at dispatch time comes before the window branch:
     * with the term in stage 2 (view-only for this event, no care linkage for a
     * `visit` context), a row dispatched while the window is closed is refused by
     * the licence gate, not deferred.
     *
     * Distinguishing outcome: a deferral would re-arm the job (`SmsService.php:567`)
     * and leave the row QUEUED; the licence branch at `SmsService.php:553-556`
     * writes FAILED with `CLINIC_LICENSE_BLOCKED` and returns before the window
     * branch is reached. If the two branches were swapped, the row would stay
     * QUEUED with a fresh job and this cell would fail on the status and on the
     * job count.
     */
    public function testLicenseRefusalAtDispatchPrecedesTheWindowBranch(): void
    {
        $this->enableEvent();
        App::settings()->set( 'notif.quiet_hours_start', '08:00' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        Settings::flushCache();

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' )['status'] );
        $row = $this->messageRowForVisit( $visit );
        self::assertSame( 'QUEUED', (string) $row['status'], 'fixture: the row is queued; status=' . (string) $row['status'] );
        self::assertCount( 0, $this->recorder->textSends, 'fixture: nothing was dispatched at record time' );
        $jobs_before = $this->countJobs();

        // Stage 2: T0 passed, inside the continuity window.
        $t0 = time() - 5 * 86400;
        $this->installSignedExpiration( $t0 );
        self::assertSame(
            LicenseStagePolicy::STAGE_CONTINUITY,
            LicenseStagePolicy::stage( $t0, time() ),
            'fixture: the installed term resolves to stage 2'
        );

        // 21:30 Asia/Tehran — the window is closed at this dispatch instant.
        self::pinDispatchNow( '2026-03-10 18:00:00' );
        // Fixture existence: the window really reads closed at that instant, so the
        // two branches are both evaluated and the order is the only variable.
        $window = NotificationService::sms_window_at(
            App::settings(),
            'Asia/Tehran',
            new \DateTimeImmutable( '2026-03-10 18:00:00', new \DateTimeZone( 'UTC' ) )
        );
        self::assertFalse( $window['open'], 'fixture: the window is closed at the dispatch instant' );
        try {
            $this->dispatchThroughTheHandler( (int) $row['id'] );
        } finally {
            self::pinDispatchNow( self::PINNED_UTC );
        }

        self::assertCount( 0, $this->recorder->textSends, 'no provider call; calls=' . count( $this->recorder->textSends ) );
        $after = App::db()->fetchRow( 'SELECT * FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE id = %d', [ (int) $row['id'] ] );
        self::assertNotNull( $after, 'fixture: the row is still readable' );
        self::assertSame( 'FAILED', (string) $after['status'], 'the licence refusal wins over the window branch; status=' . (string) $after['status'] );
        self::assertSame( 'CLINIC_LICENSE_BLOCKED', (string) $after['failure_code'], 'failure_code=' . (string) $after['failure_code'] );
        self::assertSame( $jobs_before, $this->countJobs(), 'no deferral job is inserted for a licence refusal; jobs=' . $this->countJobs() . ' before=' . $jobs_before );
    }

    // --------------------------------------------------------------- T18 ---

    /**
     * T18 — no notification service means no window and therefore no message: the
     * check-out still closes the Visit, and no row and no job are written.
     *
     * The failure-entry assertion is what makes this cell discriminating. Without
     * the null guard in `VisitService.php:549-551`, the notification service is
     * used where it is null and the `Throwable` arm at `:616-617` turns the
     * resulting error into a `visit.thank_you_sms_failed` entry, while the row,
     * job and provider assertions still pass. The entry is absent here, so the
     * guard — not the catch — is what ends the path. The positive control for the
     * entry is the injected-settings-failure cell.
     */
    public function testServiceBuiltWithoutNotificationFactoryWritesNothing(): void
    {
        $this->enableEvent();
        // Fixture existence: the switch reads ON, so the missing service is the
        // only reason for silence.
        self::assertTrue( App::smsService()->templates()['events'][ SmsEvents::VISIT_THANK_YOU ]['enabled'], 'fixture: the event is ON' );
        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );

        // The eighth constructor argument stays at its default (null), which is the
        // documented "no notification service" wiring.
        $bare = new VisitService(
            App::db(),
            new \ClinicCore\Infrastructure\Repository\VisitRepository( App::db() ),
            new \ClinicCore\Infrastructure\Repository\AppointmentRepository( App::db() ),
            App::settingsFactory(),
            App::audit(),
            App::licenseGate(),
            App::op()
        );

        $result = $bare->checkout( $this->secretaryUserId, $visit, 'معافیت' );
        self::assertSame( 'checked_out', (string) $result['status'], 'check-out succeeds; status=' . (string) $result['status'] );
        self::assertSame( 'checked_out', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d',
            [ $visit ]
        ), 'the Visit is checked_out' );
        self::assertSame( 0, $this->countRows( 'cpms_sms_messages' ), 'no message row without a notification service; rows=' . $this->countRows( 'cpms_sms_messages' ) );
        self::assertSame( 0, $this->countJobs(), 'no send job without a notification service; jobs=' . $this->countJobs() );
        self::assertCount( 0, $this->recorder->textSends, 'no provider call without a notification service; calls=' . count( $this->recorder->textSends ) );
        self::assertSame( 0, $this->failureEntriesForVisit( $visit ), 'the null-service path writes no failure entry; visit_id=' . (string) $visit );
    }

    // --------------------------------------------------------------- T19 ---

    /**
     * T19 — an unparsable window setting reads as open: the message is queued with
     * a job due at once, and the check-out closes the Visit.
     */
    public function testUnparsableWindowQueuesMessageDueImmediately(): void
    {
        $this->enableEvent();
        App::settings()->set( 'notif.quiet_hours_start', 'not-a-time' );
        App::settings()->set( 'notif.quiet_hours_end', '21:00' );
        Settings::flushCache();

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertSame( 'checked_out', (string) App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' )['status'] );
        $row = $this->messageRowForVisit( $visit );
        self::assertSame( 'QUEUED', (string) $row['status'], 'the row is queued; status=' . (string) $row['status'] );
        $job = $this->lastSmsJob();
        self::assertNotNull( $job, 'fixture: a send job exists' );
        self::assertLessThanOrEqual(
            120,
            abs( (int) strtotime( (string) $job['run_after'] ) - (int) strtotime( (string) $job['created_at'] ) ),
            'an unparsable window leaves the job due at once; run_after=' . (string) $job['run_after'] . ' created_at=' . (string) $job['created_at']
        );
        self::assertCount( 0, $this->recorder->textSends, 'queueing is not sending' );
    }

    // --------------------------------------------------------------- T20 ---

    /**
     * T20 — a queue-insert failure: the check-out still closes and commits the
     * Visit, no send job exists, and no provider was called.
     *
     * The message row is asserted as OBSERVED: it exists and stays QUEUED with no
     * job behind it. `JobQueue::enqueue()` (`JobQueue.php:55-67`) discards the
     * result of its own insert and the connection is not strict (`CpmsDb.php:26`,
     * `:84-91`), so this failed job insert leaves no job row and no exception.
     *
     * Code reading, not asserted by a test: a failed MESSAGE-row insert has a
     * different shape. `SmsService::sendEvent()` reads nothing from the result of
     * its own row insert (`SmsService.php:449-464`), takes
     * `wpdb_last_insert_id()` (`:465`) and still calls `enqueue()` (`:476`), so
     * the job that follows carries `message_id 0`, and `SmsSendJobHandler` returns
     * before dispatching such a job. The same two lines are reached by the
     * repeated other event of T22, where that job is asserted.
     */
    public function testQueueInsertFailureLeavesCheckOutCommitted(): void
    {
        $this->enableEvent();
        global $wpdb;

        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        $fired = false;
        $fault = static function ( $query ) use ( &$fired ) {
            if ( str_contains( (string) $query, 'INSERT INTO ' ) && str_contains( (string) $query, 'cpms_jobs' ) ) {
                $fired = true;
                return str_replace( 'cpms_jobs', 'cpms_jobs_missing_table', (string) $query );
            }
            return $query;
        };
        $previous = $wpdb->suppress_errors( true );
        add_filter( 'query', $fault, 5 );
        try {
            $result = App::visitService()->checkout( $this->secretaryUserId, $visit, 'معافیت' );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous );
        }

        self::assertTrue( $fired, 'fixture: the job insert really failed' );
        self::assertSame( 'checked_out', (string) $result['status'], 'the check-out succeeded; status=' . (string) $result['status'] );
        self::assertSame( 'checked_out', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_visits' ) . ' WHERE id = %d',
            [ $visit ]
        ), 'the Visit is committed as checked_out' );
        self::assertSame( 0, $this->countJobs(), 'no job row exists after the failed insert; jobs=' . $this->countJobs() );
        self::assertCount( 0, $this->recorder->textSends, 'no provider call; calls=' . count( $this->recorder->textSends ) );
        $row = $this->messageRowForVisit( $visit );
        self::assertSame( 'QUEUED', (string) $row['status'], 'the row stays QUEUED without a job; status=' . (string) $row['status'] );
    }

    // ============================ Helpers ============================

    private function smsRoute( string $method, string $path, array $body ): WP_REST_Response
    {
        App::resetScope();
        $request = new WP_REST_Request( $method, self::NS . $path );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_header( 'X-CPMS-Clinic-Id', (string) $this->clinicId );
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        $request->set_body( (string) wp_json_encode( $body ) );

        return rest_do_request( $request );
    }

    /**
     * Pin the instant the dispatch-time window check reads (null would read the
     * wall clock, so the class default is the pinned constant instead).
     */
    private static function pinDispatchNow( ?string $utc ): void
    {
        App::smsService()::setTestNowUtc(
            null === $utc ? null : new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) )
        );
    }

    /**
     * Run one queued message through the real worker entry point.
     */
    private function dispatchThroughTheHandler( int $messageId ): void
    {
        ( new \ClinicCore\Application\Jobs\SmsSendJobHandler( App::smsService() ) )( [ 'message_id' => $messageId ] );
    }

    private function enableEvent( string $text = '' ): void
    {
        self::assertTrue(
            App::smsService()->saveTemplate( SmsEvents::VISIT_THANK_YOU, '', $this->secretaryUserId, true, $text )['ok'],
            'fixture: the event is enabled explicitly'
        );
        self::assertTrue(
            App::smsService()->templates()['events'][ SmsEvents::VISIT_THANK_YOU ]['enabled'],
            'fixture: the switch reads ON'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messageRows(): array
    {
        $rows = App::db()->fetchAll(
            'SELECT * FROM ' . App::db()->table( 'cpms_sms_messages' ) . ' WHERE event = %s ORDER BY id ASC',
            [ SmsEvents::VISIT_THANK_YOU ]
        );

        return is_array( $rows ) ? $rows : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function messageRowForVisit( int $visitId ): array
    {
        $row = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table( 'cpms_sms_messages' ) .
            ' WHERE event = %s AND context_type = %s AND context_id = %d ORDER BY id ASC LIMIT 1',
            [ SmsEvents::VISIT_THANK_YOU, 'visit', $visitId ]
        );
        self::assertNotNull( $row, 'fixture: the visit has a SMS row' );

        return (array) $row;
    }

    private function countRows( string $table ): int
    {
        return (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( $table ) );
    }

    private function countJobs(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_jobs' ) . ' WHERE type = %s',
            [ 'sms.send' ]
        );
    }

    /**
     * `cpms_jobs` is installation-wide (no Clinic column), the migrations commit
     * implicitly, and the queue suite leaves its rows behind between classes, so
     * a `sms.send` count is only meaningful relative to this class's own start.
     * The sibling suites that assert absolute counts purge the same rows first.
     */
    private function purgeEarlierSmsJobs(): void
    {
        App::db()->query(
            'DELETE FROM ' . App::db()->table( 'cpms_jobs' ) . ' WHERE type = %s',
            [ 'sms.send' ]
        );
    }

    /**
     * Count the operational entries this PR's failure path writes for one Visit.
     *
     * The message column is redacted for digit runs before it is stored, so the
     * entry is matched on its prefix and on the Visit id inside context_json.
     */
    private function failureEntriesForVisit( int $visitId ): int
    {
        $rows = App::db()->fetchAll(
            'SELECT context_json FROM ' . App::db()->table( 'cpms_operational_logs' ) .
            ' WHERE message LIKE %s ORDER BY id ASC',
            [ 'visit.thank_you_sms_failed%' ]
        );
        $count = 0;
        foreach ( (array) $rows as $row ) {
            $context = json_decode( (string) ( $row['context_json'] ?? '' ), true );
            if ( is_array( $context ) && (int) ( $context['visit_id'] ?? 0 ) === $visitId ) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastSmsJob(): ?array
    {
        $row = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table( 'cpms_jobs' ) . ' WHERE type = %s ORDER BY id DESC LIMIT 1',
            [ 'sms.send' ]
        );

        return is_array( $row ) ? $row : null;
    }

    /**
     * A Visit for a cell whose assertion is that the SMS stage did not reach it:
     * the stage can only be observed through the visit_id of a failure entry, so
     * the row has to exist before that entry can be searched for.
     */
    private function visitThatMustStayUnreached( string $label ): int
    {
        $visit = $this->visitRow( $this->clinicId, $this->patientId, 'walk_in', null, 'awaiting_payment' );
        self::assertGreaterThan( 0, $visit, 'fixture: ' . $label . ' Visit exists; id=' . (string) $visit );

        return $visit;
    }

    private function migratedDefaultClinicId(): int
    {
        global $wpdb;
        $id = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE slug = %s LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'default'
            )
        );
        $this->assertGreaterThan( 0, $id, 'fixture: the migrated default Clinic exists' );

        return $id;
    }

    private function makeUser( string $login, string $role ): int
    {
        return (int) self::factory()->user->create( [
            'role'       => $role,
            'user_login' => $login . bin2hex( random_bytes( 3 ) ),
        ] );
    }

    private function makeClinic(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                // organization_id is NOT NULL since migration 0010: reuse the
                // migrated default Organization instead of inventing one.
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at)
                 VALUES ((SELECT id FROM ' . $wpdb->prefix . 'cpms_organizations ORDER BY id LIMIT 1), %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'EOT Second Clinic',
                'eot-' . bin2hex( random_bytes( 4 ) ),
                'Asia/Tehran',
                $now,
                $now
            )
        );
        $clinicId = (int) $wpdb->insert_id;
        // AD-15: a Clinic has a primary Location, and a Visit row needs one.
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'EOT Location',
                'eot-loc-' . bin2hex( random_bytes( 4 ) ),
                'Asia/Tehran',
                $now,
                $now
            )
        );

        return $clinicId;
    }

    private function makeClinician( int $clinicId, int $wpUserId ): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'Dr EOT',
                $wpUserId,
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    private function makePatient( int $clinicId, string $mobile, string $firstName, string $lastName, ?string $nationalId = null ): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        // NULL (not '') for a missing NID: the (clinic_id, national_id) unique key
        // would otherwise collide across the synthetic patients of one Clinic.
        $nidSql = null === $nationalId ? 'NULL' : "'" . esc_sql( $nationalId ) . "'";
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients (clinic_id, mrn, first_name, last_name, mobile, national_id, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, ' . $nidSql . ', "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'EOT-' . bin2hex( random_bytes( 8 ) ),
                $firstName,
                $lastName,
                $mobile,
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    private function appointmentRow( int $clinicId, int $patientId, int $clinicianId ): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $slotDate = ( new \DateTimeImmutable( self::PINNED_UTC, new \DateTimeZone( 'UTC' ) ) )
            ->setTimezone( new \DateTimeZone( 'Asia/Tehran' ) )
            ->format( 'Y-m-d' );
        // u_slot is UNIQUE (clinician_id, slot_date, slot_time): each fixture
        // appointment in one cell needs its own minute of the day.
        $slotTime = sprintf( '%02d:%02d:00', 8 + intdiv( self::$slotSeq, 60 ) % 12, self::$slotSeq++ % 60 );
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                     (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, created_at, updated_at)
                 VALUES (%d, (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1), %d, %s, %s, 20, 1, 1, 0, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                $clinicId,
                $clinicianId,
                $slotDate,
                $slotTime,
                $now,
                $now
            )
        );
        $slotId = (int) $wpdb->insert_id;
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_appointments
                     (clinic_id, location_id, reference_code, patient_id, clinician_id, slot_id, slot_date, slot_time,
                      duration_min, slot_end_time, status, is_walkin_express, confirmed_at, created_at, updated_at)
                 VALUES (%d, (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1), %s, %d, %d, %d, %s, %s, 20, SEC_TO_TIME(TIME_TO_SEC(%s) + 1200), "confirmed", 0, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                $clinicId,
                'EOT-' . bin2hex( random_bytes( 6 ) ),
                $patientId,
                $clinicianId,
                $slotId,
                $slotDate,
                $slotTime,
                $slotTime,
                $now,
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * Direct Visit row in the state the check-out cells need, so a cell does not
     * depend on the arrival rules.
     */
    private function visitRow(
        int $clinicId,
        int $patientId,
        string $source,
        ?int $appointmentId,
        string $status,
        ?int $clinicianId = null
    ): int {
        global $wpdb;
        $clinicianId = $clinicianId ?? $this->clinicianId;
        // The Visit is opened long before the license T1 the stage cells use, so
        // the already-opened-Visit finish lane is the only variable.
        $opened_at = gmdate( 'Y-m-d H:i:s', time() - 400 * 86400 );
        $stamp     = $opened_at . '.000';
        // NULL (not '') when there is no appointment: the column is an FK.
        $apptSql = null === $appointmentId ? 'NULL' : (string) (int) $appointmentId;
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_visits
                     (clinic_id, location_id, clinician_id, patient_id, appointment_id, source, status, visit_date, check_in_at, active, created_at, updated_at)
                 VALUES (%d, (SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1), %d, %d, ' . $apptSql . ', %s, %s, %s, %s, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                $clinicId,
                $clinicianId,
                $patientId,
                $source,
                $status,
                substr( $opened_at, 0, 10 ),
                $stamp,
                $stamp,
                $stamp
            )
        );

        return (int) $wpdb->insert_id;
    }
}
