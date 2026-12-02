<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Booking\BookingService;
use ClinicCore\Application\Notifications\NotificationService;
use ClinicCore\Application\Notifications\SmsService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Licensing\LicenseStagePolicy;
use ClinicCore\Domain\Licensing\SignedLicenseGate;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Domain\Sms\SmsMessageStatus;
use ClinicCore\Infrastructure\Sms\SmsProviderInterface;
use ClinicCore\Infrastructure\Repository\AppointmentRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\NotificationRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Repository\ReturningPatientRepository;
use ClinicCore\Infrastructure\Repository\SlotRepository;
use ClinicCore\Infrastructure\Security\Idempotency;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Integration\Fixtures\RecordingSmsProvider as RtRecordingSmsProvider;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use ClinicCore\Tests\Support\RecordingSmsProvider;
use ClinicCore\Tests\Support\SignedExpirationFixture;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/RecordingSmsProvider.php';

/**
 * STAFF-APPT-SMS-1 — Staff-created appointments reuse the existing
 * confirmation SMS + internal patient notification pipeline (`appointment_confirmed`).
 *
 * Actor table for each test cell:
 * - T1  (`testRouteStaffCreateAndReceptionCreateEnabledSendsConfirmationSms`):
 *       factory `cpms_secretary` user + active `cpms_secretary` membership on Clinic 1,
 *       `X-CPMS-Clinic-Id` (+ `X-CPMS-Location-Id` for reception route), `X-WP-Nonce`.
 * - T2  (`testRouteStaffCreateDisabledConfirmationSendsZeroSmsAndCreatesAppointment`):
 *       factory `cpms_secretary` user + active `cpms_secretary` membership on Clinic 1,
 *       `X-CPMS-Clinic-Id`, `X-WP-Nonce`.
 * - T3  (`testStaffCreateMatchesSelfBookingAcrossClosedAndOpenSendingWindow`):
 *       staff = factory `cpms_secretary` + Clinic 1 membership; patient control =
 *       factory `cpms_patient` + `PatientTwoProofTestHelper::seed_patient_proof` (Clinic 1).
 * - T4  (`testStaffCreateWithMissingMobileCreatesAppointmentWithoutSmsOrError`):
 *       factory `cpms_secretary` + Clinic 1 membership, explicit `ClinicScope::forClinic(1)`.
 * - T5  (`testStaffCreateSucceedsOnProviderFailureOrSettingsUnavailable`):
 *       factory `cpms_secretary` + Clinic 1 membership, explicit `ClinicScope::forClinic(1)`.
 * - T6  (`testLicenseStagesOneSendsAndTwoThreeRefuseWithoutSms`):
 *       factory `cpms_secretary` + Clinic 1 membership, explicit `ClinicScope::forClinic(1)`
 *       with injected `SignedLicenseGate` clocks at `T0-1s`, `T0`, and `$t1` (`LicenseStagePolicy::t1($t0)`).
 * - T7  (`testMultiClinicIsolationUsesTargetClinicTemplateAndCredentials`):
 *       two dynamic Clinics (`clinicA`, `clinicB`), separate `cpms_secretary` memberships
 *       per clinic, distinct `sms.sender`, `sms.auth`, `sms.templates`, and stored `notif.quiet_hours_*`.
 * - T8  (`testRoutePrivacyExcludesNidAndMedicalSentinelsFromSmsLogsAuditNotificationsAndResponse`):
 *       factory `cpms_secretary` + Clinic 1 membership, `X-CPMS-Clinic-Id`, `X-WP-Nonce`.
 * - T9  (`testRoutePatientSelfBookingConfirmationSmsControlRemainsUnchanged`):
 *       factory `cpms_patient` + `PatientTwoProofTestHelper::seed_patient_proof` (Clinic 1),
 *       `X-WP-Nonce`, `Idempotency-Key` on confirm.
 * - T10 (`testSameDayRepeatAndRetryDedupeDoesNotSendSecondSms`):
 *       factory `cpms_secretary` + Clinic 1 membership, explicit `ClinicScope::forClinic(1)`.
 */
final class StaffAppointmentConfirmationSmsTest extends WP_UnitTestCase
{
    use RealTableMigrations;
    use SignedExpirationFixture;

    private RecordingSmsProvider $recorder;
    private RtRecordingSmsProvider $rtRecorder;
    private ?SmsProviderInterface $priorRecorder = null;
    private ?SmsProviderInterface $priorRtRecorder = null;

    private int $clinicId = 0;
    private int $locationId = 0;
    private int $clinicianId = 0;
    private int $doctorUserId = 0;
    private int $secretaryUserId = 0;

    /** @var list<int> */
    private array $touchedClinics = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withRealTables(static fn () => App::migrations()->migrate());
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        SystemClinicResolver::flush();

        $this->installSignedExpiration(time() + 86400);

        $registry = App::providers();
        $this->priorRecorder = $registry->get(RecordingSmsProvider::ID);
        $this->priorRtRecorder = $registry->get(RtRecordingSmsProvider::ID);
        $this->recorder = new RecordingSmsProvider();
        $this->rtRecorder = new RtRecordingSmsProvider();
        $registry->register($this->recorder);
        $registry->register($this->rtRecorder);

        $this->clinicId = $this->migratedDefaultClinicId();
        $this->touchedClinics = [$this->clinicId];
        $this->locationId = $this->primaryLocationId($this->clinicId);

        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $settings->set('booking.min_lead_hours', 2);
        $settings->set('booking.max_future_days', 60);
        $settings->set('sms.provider', RecordingSmsProvider::ID);
        $settings->set('sms.templates', []);
        $settings->set('sms.sender', 'CPMS-DEF');
        $settings->set('notif.quiet_hours_start', '08:00');
        $settings->set('notif.quiet_hours_end', '21:00');

        $this->secretaryUserId = $this->makeUser('sas_sec', RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($this->secretaryUserId, $this->clinicId, RolesAndCapabilities::ROLE_SECRETARY);

        $this->doctorUserId = $this->makeUser('sas_doc', RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($this->doctorUserId, $this->clinicId, RolesAndCapabilities::ROLE_DOCTOR);

        $this->clinicianId = $this->insertClinician($this->clinicId, $this->doctorUserId, 'دکتر بهرام راد');
        $this->linkClinicianLocation($this->clinicianId, $this->locationId);

        $GLOBALS['wp_rest_server'] = null;
    }

    protected function tearDown(): void
    {
        PatientTwoProofTestHelper::reset();
        $registry = App::providers();
        if ($this->priorRecorder !== null) {
            $registry->register($this->priorRecorder);
        }
        if ($this->priorRtRecorder !== null) {
            $registry->register($this->priorRtRecorder);
        }
        foreach ($this->touchedClinics as $cid) {
            $s = App::settingsFactory()->forClinic($cid);
            $s->set('sms.provider', 'log');
            $s->set('sms.templates', []);
            $s->set('sms.auth', []);
            $s->set('sms.sender', '');
            $s->set('notif.quiet_hours_start', '08:00');
            $s->set('notif.quiet_hours_end', '21:00');
        }
        Settings::flushCache();
        remove_all_filters('cpms_license_public_key');
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        wp_set_current_user(0);
        $GLOBALS['wp_rest_server'] = null;
        parent::tearDown();
    }

    // ================= T1 — Staff create & reception create enabled =================

    public function testRouteStaffCreateAndReceptionCreateEnabledSendsConfirmationSms(): void
    {
        $patientA = $this->insertPatient($this->clinicId, 't1a', '09121110001', 'زهرا', 'کریمی');
        $slotA = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '10:00:00');

        wp_set_current_user($this->secretaryUserId);
        $resStaff = $this->dispatch(
            'POST',
            '/clinic/v1/appointments',
            [
                'patient_id' => $patientA['id'],
                'clinician_id' => $this->clinicianId,
                'slot_date' => $slotA['date'],
                'slot_time' => '10:00',
                'reason' => 'تشخیص بالینی محرمانه',
                'slot_id' => $slotA['id'],
            ],
            ['X-CPMS-Clinic-Id' => (string) $this->clinicId]
        );
        self::assertSame(200, $resStaff->get_status(), 'T1 staff route status=' . $resStaff->get_status() . ' code=' . $this->errCode($resStaff));
        $apptAId = (int) ($this->payload($resStaff)['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptAId, 'T1 staff route returned appointment_id=' . $apptAId);

        $smsRowA = $this->smsRowForAppointment($apptAId);
        self::assertNotNull($smsRowA, 'T1 staff route queued appointment_confirmed SMS row');
        self::assertSame(SmsEvents::APPT_CONFIRMED, (string) $smsRowA['event'], 'T1 event=' . $smsRowA['event']);
        self::assertSame($this->clinicId, (int) $smsRowA['clinic_id'], 'T1 clinic_id=' . $smsRowA['clinic_id']);
        self::assertSame($patientA['mobile'], (string) $smsRowA['recipient'], 'T1 recipient=' . $smsRowA['recipient']);
        self::assertSame(SmsMessageStatus::QUEUED, (string) $smsRowA['status'], 'T1 status=' . $smsRowA['status']);

        $notifA = $this->notificationRowForAppointment($apptAId, $patientA['id']);
        self::assertNotNull($notifA, 'T1 staff route queued internal appt_confirmed notice');
        self::assertSame('appt_confirmed', (string) $notifA['template'], 'T1 notice template=' . $notifA['template']);

        App::smsService()->dispatchMessage((int) $smsRowA['id']);
        self::assertCount(1, $this->recorder->textSends, 'T1 delivered count=' . count($this->recorder->textSends));
        $deliveredA = $this->recorder->textSends[0]['message'];
        self::assertStringContainsString('زهرا کریمی', $deliveredA, 'T1 delivered message includes patient name');
        self::assertStringContainsString('دکتر بهرام راد', $deliveredA, 'T1 delivered message includes doctor name');
        self::assertStringContainsString('تأیید شد', $deliveredA, 'T1 delivered message includes confirmation wording');
        self::assertStringNotContainsString('تشخیص بالینی محرمانه', $deliveredA, 'T1 delivered message excludes appointment reason');

        // Reception portal route delegates to BookingService::createByStaff(); delivered text is asserted on the staff route above, while SMS row plus non-null internal notice are asserted for the reception route below.
        $patientB = $this->insertPatient($this->clinicId, 't1b', '09121110002', 'رضا', 'مرادی');
        $slotB = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 3, '11:00:00');
        $resReception = $this->dispatch(
            'POST',
            '/clinic/v1/staff/portal/reception/appointments',
            [
                'patient_id' => $patientB['id'],
                'clinician_id' => $this->clinicianId,
                'slot_id' => $slotB['id'],
                'reason' => 'نوبت پذیرش',
            ],
            [
                'X-CPMS-Clinic-Id' => (string) $this->clinicId,
                'X-CPMS-Location-Id' => (string) $this->locationId,
            ]
        );
        self::assertSame(200, $resReception->get_status(), 'T1 reception route status=' . $resReception->get_status() . ' code=' . $this->errCode($resReception));
        $apptBId = (int) ($this->payload($resReception)['appointment']['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptBId, 'T1 reception route returned appointment_id=' . $apptBId);

        $smsRowB = $this->smsRowForAppointment($apptBId);
        self::assertNotNull($smsRowB, 'T1 reception route queued appointment_confirmed SMS row');
        self::assertSame(SmsEvents::APPT_CONFIRMED, (string) $smsRowB['event']);

        $notifB = $this->notificationRowForAppointment($apptBId, $patientB['id']);
        self::assertNotNull($notifB, 'T1 reception route queued internal appt_confirmed notice');
        self::assertSame('appt_confirmed', (string) $notifB['template'], 'T1 reception notice template=' . $notifB['template']);

        App::smsService()->dispatchMessage((int) $smsRowB['id']);
        self::assertCount(2, $this->recorder->textSends, 'T1 total delivered count=' . count($this->recorder->textSends));
        self::assertStringContainsString('رضا مرادی', $this->recorder->textSends[1]['message']);
    }

    // ================= T2 — Disabled event =================

    public function testRouteStaffCreateDisabledConfirmationSendsZeroSmsAndCreatesAppointment(): void
    {
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        App::smsService()->saveTemplate(SmsEvents::APPT_CONFIRMED, '', 0, false);

        $patient = $this->insertPatient($this->clinicId, 't2a', '09122220001');
        $slot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '09:00:00');

        wp_set_current_user($this->secretaryUserId);
        $resDisabled = $this->dispatch(
            'POST',
            '/clinic/v1/appointments',
            [
                'patient_id' => $patient['id'],
                'clinician_id' => $this->clinicianId,
                'slot_date' => $slot['date'],
                'slot_time' => '09:00',
                'slot_id' => $slot['id'],
            ],
            ['X-CPMS-Clinic-Id' => (string) $this->clinicId]
        );
        self::assertSame(200, $resDisabled->get_status(), 'T2 disabled status=' . $resDisabled->get_status() . ' code=' . $this->errCode($resDisabled));
        $apptId = (int) ($this->payload($resDisabled)['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptId, 'T2 appointment created despite disabled SMS');
        self::assertSame(0, $this->smsCountForAppointment($apptId), 'T2 disabled event wrote 0 SMS rows');
        self::assertCount(0, $this->recorder->textSends, 'T2 disabled event triggered 0 provider sends');

        // Positive control: re-enable appointment_confirmed and book another slot.
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        App::smsService()->saveTemplate(SmsEvents::APPT_CONFIRMED, '', 0, true);
        $slotControl = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 3, '09:00:00');
        $resControl = $this->dispatch(
            'POST',
            '/clinic/v1/appointments',
            [
                'patient_id' => $patient['id'],
                'clinician_id' => $this->clinicianId,
                'slot_date' => $slotControl['date'],
                'slot_time' => '09:00',
                'slot_id' => $slotControl['id'],
            ],
            ['X-CPMS-Clinic-Id' => (string) $this->clinicId]
        );
        self::assertSame(200, $resControl->get_status(), 'T2 positive control status=' . $resControl->get_status() . ' code=' . $this->errCode($resControl));
        $controlId = (int) ($this->payload($resControl)['appointment_id'] ?? 0);
        self::assertSame(1, $this->smsCountForAppointment($controlId), 'T2 control wrote 1 SMS row');
    }

    // ================= T3 — Sending window closed vs open parity =================

    public function testStaffCreateMatchesSelfBookingAcrossClosedAndOpenSendingWindow(): void
    {
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $notifications = App::notificationService();

        // Construct a 1-hour future window from the live UTC hour so the current UTC minute falls outside the window (precondition asserted below).
        $nowHour = (int) gmdate('G');
        $closedStart = sprintf('%02d:00', ($nowHour + 2) % 24);
        $closedEnd = sprintf('%02d:00', ($nowHour + 3) % 24);
        $settings->set('notif.quiet_hours_start', $closedStart);
        $settings->set('notif.quiet_hours_end', $closedEnd);
        self::assertFalse($notifications->smsQuietHoursOpen('UTC'), 'T3 precondition: reminder window is closed');

        $patientClosed = $this->insertPatient($this->clinicId, 't3c', '09123330001', 'مینا', 'اکبری', PatientTwoProofTestHelper::next_valid_national_id(), '1991-05-05');
        $patientClosedUserId = $this->makeUser('t3_pat_c', RolesAndCapabilities::ROLE_PATIENT);
        PatientTwoProofTestHelper::seed_patient_proof($patientClosedUserId, $this->clinicId, $patientClosed['id'], [
            'mobile' => $patientClosed['mobile'],
            'seed_session_scope' => true,
            'full_identity' => true,
        ]);

        // Closed window: self-booking vs staff-create.
        $selfClosedSlot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '10:00:00');
        $holdClosed = App::bookingService()->hold($patientClosedUserId, $this->clinicianId, $selfClosedSlot['date'], '10:00', $selfClosedSlot['id'], $patientClosed['id'], $this->locationId);
        $selfClosed = App::bookingService()->confirm($holdClosed['hold_token'], $patientClosedUserId, null, wp_generate_uuid4());

        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        wp_set_current_user($this->secretaryUserId);
        $staffClosedSlot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 3, '10:00:00');
        $staffClosed = App::bookingService()->createByStaff($this->secretaryUserId, $patientClosed['id'], $this->clinicianId, $staffClosedSlot['date'], '10:00', null, $staffClosedSlot['id']);

        self::assertSame(
            $this->smsCountForAppointment((int) $selfClosed['appointment_id']),
            $this->smsCountForAppointment((int) $staffClosed['appointment_id']),
            'T3 closed window: staff-create SMS count must match self-booking'
        );
        self::assertSame(1, $this->smsCountForAppointment((int) $staffClosed['appointment_id']), 'T3 closed window: appointment_confirmed ignores reminder quiet hours');

        // Open window: self-booking vs staff-create (separate patient to stay below 2-pending-per-account cap).
        $openStart = sprintf('%02d:00', $nowHour);
        $openEnd = sprintf('%02d:00', ($nowHour + 2) % 24);
        $settings->set('notif.quiet_hours_start', $openStart);
        $settings->set('notif.quiet_hours_end', $openEnd);
        self::assertTrue($notifications->smsQuietHoursOpen('UTC'), 'T3 precondition: reminder window is open');

        $patientOpen = $this->insertPatient($this->clinicId, 't3o', '09123330002', 'نسیم', 'بهرامی', PatientTwoProofTestHelper::next_valid_national_id(), '1992-06-06');
        $patientOpenUserId = $this->makeUser('t3_pat_o', RolesAndCapabilities::ROLE_PATIENT);
        PatientTwoProofTestHelper::seed_patient_proof($patientOpenUserId, $this->clinicId, $patientOpen['id'], [
            'mobile' => $patientOpen['mobile'],
            'seed_session_scope' => true,
            'full_identity' => true,
        ]);

        $selfOpenSlot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 4, '10:00:00');
        $holdOpen = App::bookingService()->hold($patientOpenUserId, $this->clinicianId, $selfOpenSlot['date'], '10:00', $selfOpenSlot['id'], $patientOpen['id'], $this->locationId);
        $selfOpen = App::bookingService()->confirm($holdOpen['hold_token'], $patientOpenUserId, null, wp_generate_uuid4());

        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        wp_set_current_user($this->secretaryUserId);
        $staffOpenSlot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 5, '10:00:00');
        $staffOpen = App::bookingService()->createByStaff($this->secretaryUserId, $patientOpen['id'], $this->clinicianId, $staffOpenSlot['date'], '10:00', null, $staffOpenSlot['id']);

        self::assertSame(
            $this->smsCountForAppointment((int) $selfOpen['appointment_id']),
            $this->smsCountForAppointment((int) $staffOpen['appointment_id']),
            'T3 open window: staff-create SMS count must match self-booking'
        );
        self::assertSame(1, $this->smsCountForAppointment((int) $staffOpen['appointment_id']));
    }

    // ================= T4 — Missing mobile =================

    public function testStaffCreateWithMissingMobileCreatesAppointmentWithoutSmsOrError(): void
    {
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        $noMobilePatient = $this->insertPatient($this->clinicId, 't4_empty', '');
        $slot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '12:00:00');

        $created = App::bookingService()->createByStaff(
            $this->secretaryUserId,
            $noMobilePatient['id'],
            $this->clinicianId,
            $slot['date'],
            '12:00',
            null,
            $slot['id']
        );
        $apptId = (int) ($created['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptId, 'T4 appointment created without mobile');
        self::assertSame('confirmed', (string) ($created['status'] ?? ''), 'T4 status=' . (string) ($created['status'] ?? ''));
        self::assertSame(0, $this->smsCountForAppointment($apptId), 'T4 missing mobile wrote 0 SMS rows');
        self::assertCount(0, $this->recorder->textSends, 'T4 missing mobile triggered 0 provider sends');

        // Positive control: patient with valid mobile in the same clinic gets 1 SMS.
        $mobilePatient = $this->insertPatient($this->clinicId, 't4_ok', '09124440001');
        $slotControl = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 3, '12:00:00');
        $control = App::bookingService()->createByStaff(
            $this->secretaryUserId,
            $mobilePatient['id'],
            $this->clinicianId,
            $slotControl['date'],
            '12:00',
            null,
            $slotControl['id']
        );
        self::assertSame(1, $this->smsCountForAppointment((int) $control['appointment_id']), 'T4 control patient with mobile wrote 1 SMS row');
    }

    // ================= T5 — Provider failure & settings unavailable =================

    public function testStaffCreateSucceedsOnProviderFailureOrSettingsUnavailable(): void
    {
        global $wpdb;
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));

        // 5A: CLINIC_SMS_SETTINGS_UNAVAILABLE keeps appointment committed and queues internal notice.
        $patientA = $this->insertPatient($this->clinicId, 't5a', '09125550001');
        $slotA = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '13:00:00');
        $opStart = (int) App::db()->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table('cpms_operational_logs'));

        $fired = false;
        $fault = static function ($query) use (&$fired) {
            if (str_contains((string) $query, 'SELECT `key`, value_json FROM ') && str_contains((string) $query, 'cpms_settings')) {
                $fired = true;
                return str_replace('cpms_settings', 'cpms_staff_sms_missing_settings', (string) $query);
            }
            return $query;
        };
        $prevSuppress = $wpdb->suppress_errors(true);
        Settings::flushCache();
        add_filter('query', $fault, 5);
        try {
            $createdA = App::bookingService()->createByStaff(
                $this->secretaryUserId,
                $patientA['id'],
                $this->clinicianId,
                $slotA['date'],
                '13:00',
                null,
                $slotA['id']
            );
        } finally {
            remove_filter('query', $fault, 5);
            $wpdb->suppress_errors($prevSuppress);
            Settings::flushCache();
        }
        self::assertTrue($fired, 'T5a settings read fault fired');
        $apptAId = (int) ($createdA['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptAId, 'T5a appointment committed despite CLINIC_SMS_SETTINGS_UNAVAILABLE');
        self::assertSame(0, $this->smsCountForAppointment($apptAId), 'T5a wrote 0 SMS rows');
        self::assertNotNull($this->notificationRowForAppointment($apptAId, $patientA['id']), 'T5a still queued internal notification');
        self::assertNotNull(
            App::db()->fetchRow(
                'SELECT id FROM ' . App::db()->table('cpms_operational_logs') . ' WHERE id > %d AND message = %s',
                [$opStart, 'booking.sms_settings_unavailable']
            ),
            'T5a recorded booking.sms_settings_unavailable warning'
        );

        // 5B: Synchronous SMS exception during sendEvent (oversized local_text) still commits appointment.
        $patientB = $this->insertPatient($this->clinicId, 't5b', '09125550002');
        $slotB = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 3, '13:00:00');
        $settings = App::settingsFactory()->forClinic($this->clinicId);
        $settings->set('sms.templates', [
            SmsEvents::APPT_CONFIRMED => [
                'enabled' => true,
                'template_id' => '',
                'local_text' => str_repeat('ب', 1005),
            ],
        ]);
        $createdB = App::bookingService()->createByStaff(
            $this->secretaryUserId,
            $patientB['id'],
            $this->clinicianId,
            $slotB['date'],
            '13:00',
            null,
            $slotB['id']
        );
        $apptBId = (int) ($createdB['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptBId, 'T5b appointment committed despite synchronous SmsTemplateException');
        self::assertSame(0, $this->smsCountForAppointment($apptBId), 'T5b wrote 0 SMS rows');

        // 5C: Provider throws during dispatchMessage; appointment remains committed and SMS marks RETRYING.
        $settings->set('sms.templates', []);
        $patientC = $this->insertPatient($this->clinicId, 't5c', '09125550003');
        $slotC = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 4, '13:00:00');
        $createdC = App::bookingService()->createByStaff(
            $this->secretaryUserId,
            $patientC['id'],
            $this->clinicianId,
            $slotC['date'],
            '13:00',
            null,
            $slotC['id']
        );
        $apptCId = (int) ($createdC['appointment_id'] ?? 0);
        $smsRowC = $this->smsRowForAppointment($apptCId);
        self::assertNotNull($smsRowC, 'T5c queued SMS row');

        $this->recorder->failNextRetryable = true;
        App::smsService()->dispatchMessage((int) $smsRowC['id']);
        $afterFail = $this->smsRowForAppointment($apptCId);
        self::assertSame(SmsMessageStatus::RETRYING, (string) $afterFail['status'], 'T5c SMS status=' . (string) $afterFail['status']);
        $apptRowC = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_appointments') . ' WHERE id = %d', [$apptCId]);
        self::assertSame('confirmed', (string) ($apptRowC['status'] ?? ''), 'T5c appointment stays confirmed');

        // Positive control: next dispatch succeeds without error.
        App::smsService()->dispatchMessage((int) $smsRowC['id']);
        $afterRetry = $this->smsRowForAppointment($apptCId);
        self::assertSame(SmsMessageStatus::SENT, (string) $afterRetry['status'], 'T5c retry status=' . (string) $afterRetry['status']);
    }

    // ================= T6 — License stages 1, 2, 3 =================

    public function testLicenseStagesOneSendsAndTwoThreeRefuseWithoutSms(): void
    {
        $t0 = strtotime('2026-01-31 12:34:56 UTC');
        $t1 = LicenseStagePolicy::t1($t0);
        $this->installSignedExpiration($t0);

        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        $patient = $this->insertPatient($this->clinicId, 't6', '09126660001');

        // Stage 1 (T0 - 1s): createByStaff() itself queues 1 appointment_confirmed SMS row before manual dispatchMessage().
        $slot1 = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '14:00:00');
        $preStage1ApptConfirmed = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_sms_messages') . ' WHERE clinic_id = %d AND event = %s AND context_type = %s',
            [$this->clinicId, SmsEvents::APPT_CONFIRMED, 'appointment']
        );
        self::assertSame(0, $preStage1ApptConfirmed, 'T6 precondition: 0 appointment_confirmed SMS rows before createByStaff; actual=' . $preStage1ApptConfirmed);
        [$booking1, $sms1] = $this->bookingAndSmsAt($t0 - 1);
        $created = $booking1->createByStaff(
            $this->secretaryUserId,
            $patient['id'],
            $this->clinicianId,
            $slot1['date'],
            '14:00',
            null,
            $slot1['id']
        );
        $appt1Id = (int) ($created['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $appt1Id, 'T6 Stage 1 created appointment');
        $preDispatchCount = $this->smsCountForAppointment($appt1Id);
        self::assertSame(1, $preDispatchCount, 'T6 Stage 1 createByStaff queued 1 SMS row before dispatch; count=' . $preDispatchCount);
        $smsRow1 = $this->smsRowForAppointment($appt1Id);
        self::assertNotNull($smsRow1, 'T6 Stage 1 queued confirmation SMS');
        self::assertSame(SmsEvents::APPT_CONFIRMED, (string) $smsRow1['event'], 'T6 Stage 1 pre-dispatch event=' . $smsRow1['event']);
        self::assertSame(SmsMessageStatus::QUEUED, (string) $smsRow1['status'], 'T6 Stage 1 pre-dispatch status=' . $smsRow1['status']);
        $sms1->dispatchMessage((int) $smsRow1['id']);
        self::assertCount(1, $this->recorder->textSends, 'T6 Stage 1 delivered 1 SMS');

        // Stage 2 (T0): service-level BookingException with code CLINIC_LICENSE_BLOCKED and httpStatus property 503 (direct service call, not a REST dispatch) and 0 new SMS rows.
        $slot2 = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 3, '14:00:00');
        $apptsBefore2 = $this->totalAppointments();
        $smsBefore2 = $this->totalSmsRows();
        [$booking2] = $this->bookingAndSmsAt($t0);
        $denied2 = null;
        try {
            $booking2->createByStaff(
                $this->secretaryUserId,
                $patient['id'],
                $this->clinicianId,
                $slot2['date'],
                '14:00',
                null,
                $slot2['id']
            );
        } catch (BookingException $e) {
            $denied2 = $e;
        }
        self::assertNotNull($denied2, 'T6 Stage 2 BookingException thrown');
        self::assertSame('CLINIC_LICENSE_BLOCKED', $denied2->errorCode, 'T6 Stage 2 BookingException code=' . $denied2->errorCode);
        self::assertSame(503, $denied2->httpStatus, 'T6 Stage 2 BookingException httpStatus=' . $denied2->httpStatus);
        self::assertSame($apptsBefore2, $this->totalAppointments(), 'T6 Stage 2 wrote 0 appointment rows');
        self::assertSame($smsBefore2, $this->totalSmsRows(), 'T6 Stage 2 wrote 0 SMS rows');

        // Stage 3 ($t1 = LicenseStagePolicy::t1($t0)): service-level BookingException with code CLINIC_LICENSE_BLOCKED and httpStatus property 503 (direct service call, not a REST dispatch) and 0 new SMS rows.
        $slot3 = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 4, '14:00:00');
        [$booking3] = $this->bookingAndSmsAt($t1);
        $denied3 = null;
        try {
            $booking3->createByStaff(
                $this->secretaryUserId,
                $patient['id'],
                $this->clinicianId,
                $slot3['date'],
                '14:00',
                null,
                $slot3['id']
            );
        } catch (BookingException $e) {
            $denied3 = $e;
        }
        self::assertNotNull($denied3, 'T6 Stage 3 BookingException thrown');
        self::assertSame('CLINIC_LICENSE_BLOCKED', $denied3->errorCode, 'T6 Stage 3 BookingException code=' . $denied3->errorCode);
        self::assertSame(503, $denied3->httpStatus, 'T6 Stage 3 BookingException httpStatus=' . $denied3->httpStatus);
        self::assertSame($apptsBefore2, $this->totalAppointments(), 'T6 Stage 3 wrote 0 appointment rows');
        self::assertSame($smsBefore2, $this->totalSmsRows(), 'T6 Stage 3 wrote 0 SMS rows');
    }

    // ================= T7 — Two-clinic isolation =================

    public function testMultiClinicIsolationUsesTargetClinicTemplateAndCredentials(): void
    {
        $clinicA = $this->insertClinic('Clinic A Isolation', 'Europe/Berlin');
        $clinicB = $this->insertClinic('Clinic B Isolation', 'Asia/Tokyo');
        $this->touchedClinics[] = $clinicA;
        $this->touchedClinics[] = $clinicB;

        $locA = $this->insertLocation($clinicA, 'Loc A', 'Europe/Berlin');
        $locB = $this->insertLocation($clinicB, 'Loc B', 'Asia/Tokyo');

        $secA = $this->makeUser('t7_seca', RolesAndCapabilities::ROLE_SECRETARY);
        $secB = $this->makeUser('t7_secb', RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($secA, $clinicA, RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($secB, $clinicB, RolesAndCapabilities::ROLE_SECRETARY);

        $docAUser = $this->makeUser('t7_doca', RolesAndCapabilities::ROLE_DOCTOR);
        $docBUser = $this->makeUser('t7_docb', RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($docAUser, $clinicA, RolesAndCapabilities::ROLE_DOCTOR);
        cpms_test_seed_membership($docBUser, $clinicB, RolesAndCapabilities::ROLE_DOCTOR);
        $docA = $this->insertClinician($clinicA, $docAUser, 'دکتر الف');
        $docB = $this->insertClinician($clinicB, $docBUser, 'دکتر ب');
        $this->linkClinicianLocation($docA, $locA);
        $this->linkClinicianLocation($docB, $locB);

        $patA = $this->insertPatient($clinicA, 't7a', '09127770001', 'بیمار الف', 'اول');
        $patB = $this->insertPatient($clinicB, 't7b', '09127770002', 'بیمار ب', 'دوم');

        $settingsA = App::settingsFactory()->forClinic($clinicA);
        $settingsB = App::settingsFactory()->forClinic($clinicB);
        $settingsA->set('notif.quiet_hours_start', '01:00');
        $settingsA->set('notif.quiet_hours_end', '02:00');
        $settingsB->set('notif.quiet_hours_start', '00:00');
        $settingsB->set('notif.quiet_hours_end', '23:59');
        foreach ([[$settingsA, 'SYNTHETIC-KEY-A', 'SENDER-A', false], [$settingsB, 'SYNTHETIC-KEY-B', 'SENDER-B', true]] as [$s, $cred, $sender, $enabled]) {
            $s->set('booking.min_lead_hours', 2);
            $s->set('booking.max_future_days', 60);
            $s->set('sms.provider', RtRecordingSmsProvider::ID);
            $s->set('sms.sender', $sender);
            $s->set('sms.auth', ['method' => 'api_key', 'fields' => ['api_key' => ['sealed' => App::vault()->encrypt($cred), 'last4' => substr($cred, -4)]]]);
            $s->set('sms.templates', [
                SmsEvents::APPT_CONFIRMED => [
                    'enabled' => $enabled,
                    'template_id' => '',
                    'local_text' => ($sender === 'SENDER-A' ? 'قالب-الف ' : 'قالب-ب ') . '{{patient_name}} {{appointment_date}} {{appointment_time}}',
                ],
            ]);
        }

        // Clinic A disabled, Clinic B enabled: A sends 0, B sends 1 with B's credentials and template.
        $slotA1 = $this->insertSlot($clinicA, $locA, $docA, 2, '10:00:00');
        App::replaceExplicitScope(ClinicScope::forClinic($clinicA));
        $apptA1 = App::bookingService()->createByStaff($secA, $patA['id'], $docA, $slotA1['date'], '10:00', null, $slotA1['id']);
        self::assertSame(0, $this->smsCountForAppointment((int) $apptA1['appointment_id']), 'T7 disabled Clinic A wrote 0 SMS rows');

        $slotB1 = $this->insertSlot($clinicB, $locB, $docB, 2, '11:00:00');
        App::replaceExplicitScope(ClinicScope::forClinic($clinicB));
        $apptB1 = App::bookingService()->createByStaff($secB, $patB['id'], $docB, $slotB1['date'], '11:00', null, $slotB1['id']);
        $smsB1 = $this->smsRowForAppointment((int) $apptB1['appointment_id']);
        self::assertNotNull($smsB1, 'T7 enabled Clinic B queued 1 SMS row');
        self::assertSame($clinicB, (int) $smsB1['clinic_id'], 'T7 SMS row clinic_id=' . $smsB1['clinic_id']);
        App::smsService()->dispatchMessage((int) $smsB1['id']);

        self::assertCount(1, $this->rtRecorder->invocations(), 'T7 invocations=' . count($this->rtRecorder->invocations()));
        $invB = $this->rtRecorder->lastInvocation();
        self::assertSame('SYNTHETIC-KEY-B', (string) ($invB['creds']['api_key'] ?? ''), 'T7 Clinic B used its own API key');
        self::assertSame('SENDER-B', (string) ($invB['opts']['sender'] ?? ''), 'T7 Clinic B used its own sender');
        self::assertStringContainsString('قالب-ب', (string) $invB['message'], 'T7 Clinic B used its own template');

        // Enable Clinic A too and verify A's send uses A's key/sender/template while B's settings remain intact.
        $settingsA->set('sms.templates', [
            SmsEvents::APPT_CONFIRMED => [
                'enabled' => true,
                'template_id' => '',
                'local_text' => 'قالب-الف {{patient_name}} {{appointment_date}} {{appointment_time}}',
            ],
        ]);
        $slotA2 = $this->insertSlot($clinicA, $locA, $docA, 3, '10:00:00');
        App::replaceExplicitScope(ClinicScope::forClinic($clinicA));
        $apptA2 = App::bookingService()->createByStaff($secA, $patA['id'], $docA, $slotA2['date'], '10:00', null, $slotA2['id']);
        $smsA2 = $this->smsRowForAppointment((int) $apptA2['appointment_id']);
        self::assertNotNull($smsA2, 'T7 Clinic A queued 1 SMS row after enabling');
        self::assertSame($clinicA, (int) $smsA2['clinic_id'], 'T7 SMS row clinic_id=' . $smsA2['clinic_id']);
        App::smsService()->dispatchMessage((int) $smsA2['id']);

        self::assertCount(2, $this->rtRecorder->invocations(), 'T7 total invocations=' . count($this->rtRecorder->invocations()));
        $invA = $this->rtRecorder->lastInvocation();
        self::assertSame('SYNTHETIC-KEY-A', (string) ($invA['creds']['api_key'] ?? ''), 'T7 Clinic A used its own API key');
        self::assertSame('SENDER-A', (string) ($invA['opts']['sender'] ?? ''), 'T7 Clinic A used its own sender');
        self::assertStringContainsString('قالب-الف', (string) $invA['message'], 'T7 Clinic A used its own template');
        self::assertStringNotContainsString('قالب-ب', (string) $invA['message'], 'T7 Clinic A did not bleed Clinic B template');
        // Stored-value check only (appointment_confirmed skips quiet-hours window enforcement).
        self::assertSame('01:00', (string) $settingsA->get('notif.quiet_hours_start'), 'T7 stored-value check: Clinic A notif.quiet_hours_start isolated from B');
        self::assertSame('00:00', (string) $settingsB->get('notif.quiet_hours_start'), 'T7 stored-value check: Clinic B notif.quiet_hours_start isolated from A');
    }

    // ================= T8 — Privacy sinks =================

    public function testRoutePrivacyExcludesNidAndMedicalSentinelsFromSmsLogsAuditNotificationsAndResponse(): void
    {
        $nid = PatientTwoProofTestHelper::next_valid_national_id();
        $medPatientSentinel = 'SENTINEL-HIST-DIABETES-884422';
        $medReasonSentinel = 'SENTINEL-REASON-BIOPSY-773311';
        $patient = $this->insertPatient(
            $this->clinicId,
            't8',
            '09128880001',
            'سارا',
            'حسینی',
            $nid,
            '1988-03-14',
            $medPatientSentinel
        );
        $slot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '15:00:00');

        $auditStart = (int) App::db()->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table('cpms_audit_logs'));
        $opStart = (int) App::db()->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . App::db()->table('cpms_operational_logs'));

        $logPath = tempnam(sys_get_temp_dir(), 'staff-appt-sms-privacy-');
        self::assertNotFalse($logPath);
        $prevErrorLog = ini_set('error_log', $logPath);

        try {
            wp_set_current_user($this->secretaryUserId);
            $res = $this->dispatch(
                'POST',
                '/clinic/v1/appointments',
                [
                    'patient_id' => $patient['id'],
                    'clinician_id' => $this->clinicianId,
                    'slot_date' => $slot['date'],
                    'slot_time' => '15:00',
                    'reason' => $medReasonSentinel,
                    'slot_id' => $slot['id'],
                ],
                ['X-CPMS-Clinic-Id' => (string) $this->clinicId]
            );
            self::assertSame(200, $res->get_status(), 'T8 route status=' . $res->get_status() . ' code=' . $this->errCode($res));
            $apptId = (int) ($this->payload($res)['appointment_id'] ?? 0);
            self::assertGreaterThan(0, $apptId);

            $smsRow = $this->smsRowForAppointment($apptId);
            self::assertNotNull($smsRow, 'T8 queued SMS row');
            App::smsService()->dispatchMessage((int) $smsRow['id']);
            self::assertCount(1, $this->recorder->textSends, 'T8 delivered count=' . count($this->recorder->textSends));

            $smsAfter = $this->smsRowForAppointment($apptId);
            $notifRow = $this->notificationRowForAppointment($apptId, $patient['id']);
            self::assertNotNull($notifRow, 'T8 internal notification row exists for appointment=' . $apptId);
            $auditRows = App::db()->fetchAll('SELECT * FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE id > %d', [$auditStart]);
            $opRows = App::db()->fetchAll('SELECT * FROM ' . App::db()->table('cpms_operational_logs') . ' WHERE id > %d', [$opStart]);

            $smsJson = (string) wp_json_encode($smsAfter);
            $deliveredMsg = (string) $this->recorder->textSends[0]['message'];
            $notifJson = (string) wp_json_encode($notifRow);
            $opJson = (string) wp_json_encode($opRows);
            $auditJson = (string) wp_json_encode($auditRows);
            $respJson = (string) wp_json_encode($res->get_data());
            $errorLogText = (string) file_get_contents($logPath);

            // Real NID and patient medical history must stay out of listed sinks.
            foreach ([$nid, $medPatientSentinel] as $secret) {
                self::assertStringNotContainsString($secret, $smsJson, 'T8 SMS row must exclude ' . $secret);
                self::assertStringNotContainsString($secret, $deliveredMsg, 'T8 delivered SMS must exclude ' . $secret);
                self::assertStringNotContainsString($secret, $notifJson, 'T8 internal notification must exclude ' . $secret);
                self::assertStringNotContainsString($secret, $opJson, 'T8 operational logs must exclude ' . $secret);
                self::assertStringNotContainsString($secret, $auditJson, 'T8 audit logs must exclude ' . $secret);
                self::assertStringNotContainsString($secret, $respJson, 'T8 response must exclude ' . $secret);
                self::assertStringNotContainsString($secret, $errorLogText, 'T8 error_log must exclude ' . $secret);
            }

            // Appointment reason sentinel must stay out of SMS, delivered SMS, internal notification, and operational logs.
            self::assertStringNotContainsString($medReasonSentinel, $smsJson, 'T8 SMS row must exclude appointment reason');
            self::assertStringNotContainsString($medReasonSentinel, $deliveredMsg, 'T8 delivered SMS must exclude appointment reason');
            self::assertStringNotContainsString($medReasonSentinel, $notifJson, 'T8 internal notification must exclude appointment reason');
            self::assertStringNotContainsString($medReasonSentinel, $opJson, 'T8 operational logs must exclude appointment reason');
        } finally {
            ini_set('error_log', $prevErrorLog === false ? '' : $prevErrorLog);
            @unlink($logPath);
        }
    }

    // ================= T9 — Patient self-booking control =================

    public function testRoutePatientSelfBookingConfirmationSmsControlRemainsUnchanged(): void
    {
        $patient = $this->insertPatient(
            $this->clinicId,
            't9',
            '09129990001',
            'نرگس',
            'صادقی',
            PatientTwoProofTestHelper::next_valid_national_id(),
            '1993-08-20'
        );
        $patientUserId = $this->makeUser('t9_pat', RolesAndCapabilities::ROLE_PATIENT);
        PatientTwoProofTestHelper::seed_patient_proof($patientUserId, $this->clinicId, $patient['id'], [
            'mobile' => $patient['mobile'],
            'seed_session_scope' => true,
            'full_identity' => true,
        ]);

        $slot = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '16:00:00');
        wp_set_current_user($patientUserId);
        $holdRes = $this->dispatch(
            'POST',
            '/clinic/v1/booking/hold',
            [
                'clinician_id' => $this->clinicianId,
                'slot_date' => $slot['date'],
                'slot_time' => '16:00',
                'slot_id' => $slot['id'],
                'patient_id' => $patient['id'],
                'location_id' => $this->locationId,
            ]
        );
        self::assertSame(200, $holdRes->get_status(), 'T9 hold status=' . $holdRes->get_status() . ' code=' . $this->errCode($holdRes));
        $holdToken = (string) ($this->payload($holdRes)['hold_token'] ?? '');
        self::assertNotSame('', $holdToken, 'T9 hold_token present');

        $confirmRes = $this->dispatch(
            'POST',
            '/clinic/v1/booking/confirm',
            ['hold_token' => $holdToken],
            ['Idempotency-Key' => wp_generate_uuid4()]
        );
        self::assertSame(200, $confirmRes->get_status(), 'T9 confirm status=' . $confirmRes->get_status() . ' code=' . $this->errCode($confirmRes));
        $apptId = (int) ($this->payload($confirmRes)['appointment_id'] ?? 0);
        self::assertGreaterThan(0, $apptId);

        $smsRow = $this->smsRowForAppointment($apptId);
        self::assertNotNull($smsRow, 'T9 self-booking queued appointment_confirmed SMS');
        self::assertSame(SmsEvents::APPT_CONFIRMED, (string) $smsRow['event']);
        self::assertNotNull($this->notificationRowForAppointment($apptId, $patient['id']), 'T9 self-booking queued internal notice');

        App::smsService()->dispatchMessage((int) $smsRow['id']);
        self::assertCount(1, $this->recorder->textSends, 'T9 self-booking delivered 1 SMS');
        self::assertStringContainsString('نرگس صادقی', $this->recorder->textSends[0]['message']);
    }

    // ================= T10 — Same-day repeat/retry dedupe =================

    public function testSameDayRepeatAndRetryDedupeDoesNotSendSecondSms(): void
    {
        App::replaceExplicitScope(ClinicScope::forClinic($this->clinicId));
        $patient = $this->insertPatient($this->clinicId, 't10', '09120001010', 'امیر', 'کاظمی');
        $slot1 = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 2, '17:00:00', 2);

        $created = App::bookingService()->createByStaff(
            $this->secretaryUserId,
            $patient['id'],
            $this->clinicianId,
            $slot1['date'],
            '17:00',
            null,
            $slot1['id']
        );
        $appt1Id = (int) ($created['appointment_id'] ?? 0);
        $smsRow1 = $this->smsRowForAppointment($appt1Id);
        self::assertNotNull($smsRow1, 'T10 initial staff create queued 1 SMS');

        // Same-slot repeat createByStaff is rejected (409 CLINIC_DUPLICATE_APPOINTMENT) and sends 0 extra SMS.
        $dupRejected = null;
        try {
            App::bookingService()->createByStaff(
                $this->secretaryUserId,
                $patient['id'],
                $this->clinicianId,
                $slot1['date'],
                '17:00',
                null,
                $slot1['id']
            );
        } catch (BookingException $e) {
            $dupRejected = $e;
        }
        self::assertNotNull($dupRejected, 'T10 repeat same-slot createByStaff rejected');
        self::assertSame('CLINIC_DUPLICATE_APPOINTMENT', $dupRejected->errorCode, 'T10 dup code=' . $dupRejected->errorCode);
        self::assertSame(409, $dupRejected->httpStatus, 'T10 dup status=' . $dupRejected->httpStatus);
        self::assertSame(1, $this->smsCountForAppointment($appt1Id), 'T10 still 1 SMS row after duplicate booking refusal');

        // Same-day retry of sendEvent for the same appointment while QUEUED returns existing row without inserting a second row.
        $vars = [
            'patient_name' => 'امیر کاظمی',
            'doctor_name' => 'دکتر بهرام راد',
            'appointment_date' => '1405/09/10',
            'appointment_time' => '17:00',
            'clinic_name' => 'مطب',
        ];
        $retryWhileQueued = App::smsService()->sendEvent(
            $this->clinicId,
            SmsEvents::APPT_CONFIRMED,
            $patient['mobile'],
            $vars,
            'appointment',
            $appt1Id
        );
        self::assertSame((int) $smsRow1['id'], (int) $retryWhileQueued['message_id'], 'T10 queued dedupe returned existing message_id');
        self::assertSame(1, $this->smsCountForAppointment($appt1Id), 'T10 queued dedupe kept 1 SMS row');

        // Dispatch, then retry again on the same UTC day while SENT: still 1 row and 1 provider send.
        App::smsService()->dispatchMessage((int) $smsRow1['id']);
        $retryAfterSent = App::smsService()->sendEvent(
            $this->clinicId,
            SmsEvents::APPT_CONFIRMED,
            $patient['mobile'],
            $vars,
            'appointment',
            $appt1Id
        );
        self::assertSame((int) $smsRow1['id'], (int) $retryAfterSent['message_id'], 'T10 sent dedupe returned existing message_id');
        self::assertSame(SmsMessageStatus::SENT, (string) $retryAfterSent['status'], 'T10 sent dedupe status=' . (string) $retryAfterSent['status']);
        self::assertSame(1, $this->smsCountForAppointment($appt1Id), 'T10 sent dedupe kept 1 SMS row');
        self::assertCount(1, $this->recorder->textSends, 'T10 sent dedupe kept 1 provider send');

        // A second distinct appointment for the same patient gets its own per-appointment SMS row.
        $slot2 = $this->insertSlot($this->clinicId, $this->locationId, $this->clinicianId, 3, '17:00:00');
        $created2 = App::bookingService()->createByStaff(
            $this->secretaryUserId,
            $patient['id'],
            $this->clinicianId,
            $slot2['date'],
            '17:00',
            null,
            $slot2['id']
        );
        self::assertSame(1, $this->smsCountForAppointment((int) $created2['appointment_id']), 'T10 distinct appointment gets its own SMS row');
    }

    // ================= Helpers =================

    private function migratedDefaultClinicId(): int
    {
        $id = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_clinics') . ' WHERE slug = %s LIMIT 1',
            ['default']
        );
        self::assertGreaterThan(0, $id, 'default clinic must exist');
        return $id;
    }

    private function primaryLocationId(int $clinicId): int
    {
        $id = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_locations') . ' WHERE clinic_id = %d AND is_primary = 1 LIMIT 1',
            [$clinicId]
        );
        self::assertGreaterThan(0, $id, 'primary location must exist for clinic ' . $clinicId);
        return $id;
    }

    private function insertClinic(string $name, string $timezone): int
    {
        global $wpdb;
        $orgId = (int) App::db()->fetchValue(
            'SELECT organization_id FROM ' . App::db()->table('cpms_clinics') . ' WHERE id = %d LIMIT 1',
            [$this->clinicId]
        );
        $now = App::db()->nowUtcSql();
        $ok = $wpdb->insert($wpdb->prefix . 'cpms_clinics', [
            'organization_id' => $orgId,
            'name' => $name,
            'slug' => 'sas-' . substr(wp_generate_uuid4(), 0, 12),
            'timezone' => $timezone,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($ok, 'clinic insert: ' . $wpdb->last_error);
        return (int) $wpdb->insert_id;
    }

    private function insertLocation(int $clinicId, string $name, string $timezone): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $ok = $wpdb->insert($wpdb->prefix . 'cpms_locations', [
            'clinic_id' => $clinicId,
            'name' => $name,
            'slug' => 'sas-loc-' . substr(wp_generate_uuid4(), 0, 12),
            'timezone' => $timezone,
            'is_primary' => 1,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($ok, 'location insert: ' . $wpdb->last_error);
        return (int) $wpdb->insert_id;
    }

    private function makeUser(string $prefix, string $role): int
    {
        $login = $prefix . '_' . substr(wp_generate_uuid4(), 0, 8);
        $id = (int) wp_create_user($login, 'pass-12345', $login . '@test.local');
        self::assertGreaterThan(0, $id);
        $user = get_userdata($id);
        self::assertNotFalse($user);
        $user->set_role($role);
        return $id;
    }

    private function insertClinician(int $clinicId, int $wpUserId, string $fullName): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $ok = $wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
            'clinic_id' => $clinicId,
            'full_name' => $fullName,
            'wp_user_id' => $wpUserId,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($ok, 'clinician insert: ' . $wpdb->last_error);
        return (int) $wpdb->insert_id;
    }

    private function linkClinicianLocation(int $clinicianId, int $locationId): void
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'cpms_clinician_locations', [
            'clinician_id' => $clinicianId,
            'location_id' => $locationId,
            'is_primary' => 1,
            'created_at' => App::db()->nowUtcSql(),
        ]);
        self::assertNotFalse($ok, 'clinician_location insert: ' . $wpdb->last_error);
    }

    /**
     * @return array{id: int, mobile: string}
     */
    private function insertPatient(
        int $clinicId,
        string $tag,
        string $mobile,
        string $firstName = 'Patient',
        string $lastName = 'Test',
        ?string $nationalId = null,
        ?string $birthDate = null,
        ?string $medicalHistory = null
    ): array {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $mrn = 'SAS-' . strtoupper(substr($tag, 0, 6)) . '-' . substr(str_replace('-', '', wp_generate_uuid4()), 0, 12);
        $ok = $wpdb->insert($wpdb->prefix . 'cpms_patients', [
            'clinic_id' => $clinicId,
            'mrn' => $mrn,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'mobile' => $mobile,
            'national_id' => $nationalId,
            'birth_date' => $birthDate,
            'medical_history' => $medicalHistory,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($ok, 'patient insert: ' . $wpdb->last_error);
        return ['id' => (int) $wpdb->insert_id, 'mobile' => $mobile];
    }

    /**
     * @return array{id: int, date: string, time: string}
     */
    private function insertSlot(int $clinicId, int $locationId, int $clinicianId, int $dayOffset, string $time, int $capacity = 1): array
    {
        global $wpdb;
        $date = gmdate('Y-m-d', time() + $dayOffset * 86400);
        $now = App::db()->nowUtcSql();
        $ok = $wpdb->insert($wpdb->prefix . 'cpms_schedule_slots', [
            'clinic_id' => $clinicId,
            'location_id' => $locationId,
            'clinician_id' => $clinicianId,
            'slot_date' => $date,
            'slot_time' => $time,
            'duration_min' => 20,
            'capacity' => $capacity,
            'booked_count' => 0,
            'held_count' => 0,
            'is_open' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($ok, 'slot insert: ' . $wpdb->last_error);
        return ['id' => (int) $wpdb->insert_id, 'date' => $date, 'time' => $time];
    }

    /**
     * @return array{0: BookingService, 1: SmsService}
     */
    private function bookingAndSmsAt(int $now): array
    {
        $db = App::db();
        $gate = new SignedLicenseGate(App::licenseService(), new ReturningPatientRepository($db), static fn (): int => $now);
        $sms = new SmsService(
            $db,
            App::settingsFactory(),
            App::providers(),
            App::vault(),
            App::audit(),
            App::op(),
            App::jobs(),
            static fn (): int => ScopeContext::get()->clinicId(),
            $gate
        );
        $notifications = new NotificationService(
            $db,
            new NotificationRepository($db),
            new MembershipRepository($db),
            App::settingsFactory(),
            static fn (): int => ScopeContext::get()->clinicId(),
            App::op()
        );
        $booking = new BookingService(
            $db,
            new SlotRepository($db),
            new AppointmentRepository($db),
            new PatientRepository($db),
            App::settingsFactory(),
            $gate,
            App::audit(),
            App::op(),
            new Idempotency($db),
            $sms,
            $notifications
        );
        return [$booking, $sms];
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $route, array $params = [], array $headers = []): WP_REST_Response
    {
        ScopeContext::clear();
        App::resetScope();
        $r = new WP_REST_Request($method, $route);
        foreach ($params as $k => $v) {
            $r->set_param($k, $v);
        }
        $r->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        foreach ($headers as $k => $v) {
            $r->set_header($k, $v);
        }
        return rest_do_request($r);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WP_REST_Response $res): array
    {
        $b = $res->get_data();
        if (is_array($b) && isset($b['data']) && is_array($b['data'])) {
            return $b['data'];
        }
        return is_array($b) ? $b : [];
    }

    private function errCode(WP_REST_Response $res): string
    {
        $b = $res->get_data();
        if ($b instanceof WP_Error) {
            return (string) $b->get_error_code();
        }
        return (string) (is_array($b) ? ($b['code'] ?? '') : '');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function smsRowForAppointment(int $appointmentId): ?array
    {
        return App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_sms_messages') . ' WHERE context_type = %s AND context_id = %d ORDER BY id DESC LIMIT 1',
            ['appointment', $appointmentId]
        );
    }

    private function smsCountForAppointment(int $appointmentId): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_sms_messages') . ' WHERE context_type = %s AND context_id = %d',
            ['appointment', $appointmentId]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function notificationRowForAppointment(int $appointmentId, int $patientId): ?array
    {
        return App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_notifications') . ' WHERE dedupe_key = %s LIMIT 1',
            ['apt:' . $appointmentId . ':appointment_confirmed:p' . $patientId]
        );
    }

    private function totalAppointments(): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_appointments'));
    }

    private function totalSmsRows(): int
    {
        return (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_sms_messages'));
    }
}
