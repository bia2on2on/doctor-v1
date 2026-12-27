<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * INSTALLER-FIX-SCOPE-2 item 1 — permanent cross-clinic isolation regression
 * for return reminders (recalls). Converted from the SCOPE-1 runtime probe:
 * secretary/manager of clinic A must not create a recall with a patient or
 * clinician of clinic B, must not change/cancel such a stored row, and stored
 * cross-clinic rows must stay invisible on list/history reads. Legitimate
 * own-clinic and shared-clinician (participation) use keeps working.
 *
 * Red without the fix (measured in SCOPE-1 and re-measured at introduction:
 * cross creates returned HTTP 200 with rows), green with it.
 */
final class RecallCrossClinicIsolationTest extends WP_UnitTestCase
{
    private const NS = '/clinic/v1';
    private const CLINIC_A = 61801;
    private const CLINIC_B = 61802;

    private const PATIENT_B_FIRST = 'ScopeVictimB';
    private const PATIENT_B_MOBILE = '09120007777';
    private const PATIENT_A_FIRST = 'ScopeOwnA';
    private const PATIENT_A_MOBILE = '09120006666';
    private const CLINICIAN_B_NAME = 'Dr Scope Victim B';
    private const CLINICIAN_A_NAME = 'Dr Scope Own A';
    private const CLINICIAN_SHARED_NAME = 'Dr Scope Shared B';

    private int $locA = 0;
    private int $locB = 0;
    private int $secretaryA = 0;
    private int $managerA = 0;
    private int $doctorA = 0;
    private int $doctorB = 0;
    private int $doctorShared = 0;
    private int $clinicianA = 0;
    private int $clinicianB = 0;
    private int $clinicianShared = 0;
    private int $patientA = 0;
    private int $patientB = 0;

    protected function setUp(): void
    {
        parent::setUp();

        global $wpdb;
        $this->purgeReserveRows();
        $leftover = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id IN (%d, %d)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            self::CLINIC_B
        ));
        self::assertSame(0, $leftover, 'isolation witness: reserve clinic rows leaked from a previous test');

        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();

        // Warm lazy REST registry in neutral scope BEFORE fixture clinics exist.
        \ClinicCore\Settings\Settings::flushCache();
        rest_do_request(new WP_REST_Request('GET', self::NS . '/health'));
        \ClinicCore\Settings\Settings::flushCache();

        $orgId = $this->defaultOrganization();
        $this->insertClinic(self::CLINIC_A, $orgId, 'fixscope-recall-a');
        $this->insertClinic(self::CLINIC_B, $orgId, 'fixscope-recall-b');
        $this->locA = $this->insertLocation(self::CLINIC_A, 'fixscope-recall-loc-a');
        $this->locB = $this->insertLocation(self::CLINIC_B, 'fixscope-recall-loc-b');

        App::replaceExplicitScope(ClinicScope::forClinic(self::CLINIC_A));
        App::settings()->set('queue.auto_enqueue', true);

        $this->secretaryA = $this->makeUser('fixscope_sec_a', 'cpms_secretary');
        cpms_test_seed_membership($this->secretaryA, self::CLINIC_A, 'cpms_secretary');

        $this->managerA = $this->makeUser('fixscope_mgr_a', 'cpms_manager');
        cpms_test_seed_membership($this->managerA, self::CLINIC_A, 'cpms_manager');

        $this->doctorA = $this->makeUser('fixscope_doc_a', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorA, self::CLINIC_A, 'cpms_doctor');
        $this->clinicianA = $this->insertClinician(self::CLINIC_A, $this->doctorA, self::CLINICIAN_A_NAME);

        $this->doctorB = $this->makeUser('fixscope_doc_b', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorB, self::CLINIC_B, 'cpms_doctor');
        $this->clinicianB = $this->insertClinician(self::CLINIC_B, $this->doctorB, self::CLINICIAN_B_NAME);

        // Shared clinician: home clinic B, active doctor membership also in A.
        $this->doctorShared = $this->makeUser('fixscope_doc_shared', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorShared, self::CLINIC_B, 'cpms_doctor');
        cpms_test_seed_membership($this->doctorShared, self::CLINIC_A, 'cpms_doctor');
        $this->clinicianShared = $this->insertClinician(self::CLINIC_B, $this->doctorShared, self::CLINICIAN_SHARED_NAME);

        $this->patientA = $this->insertPatient(self::CLINIC_A, self::PATIENT_A_FIRST, 'OwnA', self::PATIENT_A_MOBILE, 'MR-FIXSCOPE-A');
        $this->patientB = $this->insertPatient(self::CLINIC_B, self::PATIENT_B_FIRST, 'CanaryB', self::PATIENT_B_MOBILE, 'MR-FIXSCOPE-B');
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        ScopeContext::clear();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();
        \ClinicCore\Application\Scope\SystemClinicResolver::flush();
        parent::tearDown();
        // FIX-FINAL-4 item 4 — purge AFTER the framework rollback (see
        // JobQueueStaleRetryBudgetTest) and assert zero residue.
        $this->purgeReserveRows();
        global $wpdb;
        $leftoverClinics = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id IN (%d, %d)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            self::CLINIC_B
        ));
        self::assertSame(0, $leftoverClinics, 'zero residue: reserve clinics must be gone after tearDown');
        $leftoverRecalls = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_recalls WHERE clinic_id IN (%d, %d)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            self::CLINIC_B
        ));
        self::assertSame(0, $leftoverRecalls, 'zero residue: reserve recalls must be gone after tearDown');
    }

    public function testSecretaryAndManagerCannotCreateCrossClinicRecall(): void
    {
        // Control: own-clinic create still works for the secretary of A.
        wp_set_current_user($this->secretaryA);
        $own = $this->dispatch('POST', self::NS . '/recalls', [
            'patient_id' => $this->patientA,
            'clinician_id' => $this->clinicianA,
            'preset' => 'm1',
        ], [self::CLINIC_A]);
        self::assertSame(200, $own->get_status(), 'control: own-clinic recall create must succeed');
        self::assertSame(1, $this->recallCountWhere('patient_id = %d AND clinic_id = %d', [$this->patientA, self::CLINIC_A]));

        $attacks = [
            ['secretaryA', $this->secretaryA, $this->patientB, $this->clinicianB, 'm1', 'both foreign ids'],
            ['secretaryA', $this->secretaryA, $this->patientB, $this->clinicianA, 'm3', 'foreign patient only'],
            ['secretaryA', $this->secretaryA, $this->patientA, $this->clinicianB, 'm6', 'foreign clinician only'],
            ['managerA', $this->managerA, $this->patientB, $this->clinicianB, 'w2', 'manager, both foreign ids'],
        ];
        foreach ($attacks as [$label, $uid, $patientId, $clinicianId, $preset, $case]) {
            wp_set_current_user($uid);
            $res = $this->dispatch('POST', self::NS . '/recalls', [
                'patient_id' => $patientId,
                'clinician_id' => $clinicianId,
                'preset' => $preset,
            ], [self::CLINIC_A]);
            self::assertSame(
                403,
                $res->get_status(),
                $label . ' cross-clinic create (' . $case . ') must be refused, got HTTP ' . $res->get_status() . ' code=' . $this->respCode($res)
            );
        }

        self::assertSame(0, $this->recallCountWhere('patient_id = %d', [$this->patientB]), 'no recall row may reference the clinic B patient');
        self::assertSame(
            0,
            $this->recallCountWhere('clinic_id = %d AND clinician_id = %d', [self::CLINIC_A, $this->clinicianB]),
            'no recall row under clinic A may reference the clinic B clinician'
        );
    }

    public function testStoredCrossClinicRowsStayInvisibleOnListAndHistory(): void
    {
        $crossId = $this->seedRecallRow(self::CLINIC_A, $this->patientB, $this->clinicianB);
        $mixedId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianB);

        wp_set_current_user($this->secretaryA);
        $own = $this->dispatch('POST', self::NS . '/recalls', [
            'patient_id' => $this->patientA,
            'clinician_id' => $this->clinicianA,
            'preset' => 'm1',
        ], [self::CLINIC_A]);
        self::assertSame(200, $own->get_status(), 'control own create');

        $list = $this->dispatch('GET', self::NS . '/recalls', ['window' => 'all'], [self::CLINIC_A]);
        self::assertSame(200, $list->get_status());
        $body = $this->bodyJson($list);
        self::assertStringContainsString(self::PATIENT_A_FIRST, $body, 'own patient stays listed');
        self::assertStringNotContainsString(self::PATIENT_B_FIRST, $body, 'clinic B patient name must not leak into clinic A list');
        self::assertStringNotContainsString(self::PATIENT_B_MOBILE, $body, 'clinic B patient mobile must not leak into clinic A list');
        self::assertStringNotContainsString(self::CLINICIAN_B_NAME, $body, 'clinic B clinician name must not leak into clinic A list');
        self::assertStringNotContainsString('"' . $crossId . '"', $body, 'stored cross row id must not appear in clinic A list');
        self::assertStringNotContainsString('"' . $mixedId . '"', $body, 'mixed foreign-clinician row must not appear in clinic A list');

        foreach ([['secretaryA', $this->secretaryA], ['managerA', $this->managerA]] as [$label, $uid]) {
            wp_set_current_user($uid);
            $hist = $this->dispatch('GET', self::NS . '/recalls/history/' . $this->patientB, [], [self::CLINIC_A]);
            self::assertSame(403, $hist->get_status(), $label . ' must not read recall history of a clinic B patient');
        }

        wp_set_current_user($this->secretaryA);
        $ownHist = $this->dispatch('GET', self::NS . '/recalls/history/' . $this->patientA, [], [self::CLINIC_A]);
        self::assertSame(200, $ownHist->get_status());
        $ownBody = $this->bodyJson($ownHist);
        self::assertStringNotContainsString('"' . $mixedId . '"', $ownBody, 'history must exclude the foreign-clinician row');
    }

    public function testChangeAndCancelOnStoredCrossRowAreRefused(): void
    {
        $crossId = $this->seedRecallRow(self::CLINIC_A, $this->patientB, $this->clinicianB, 'w1');

        wp_set_current_user($this->secretaryA);
        $patch = $this->dispatch('PATCH', self::NS . '/recalls/' . $crossId, ['preset' => 'm3'], [self::CLINIC_A]);
        self::assertSame(403, $patch->get_status(), 'change of a stored cross-clinic recall must be refused');

        $delete = $this->dispatch('DELETE', self::NS . '/recalls/' . $crossId, [], [self::CLINIC_A]);
        self::assertSame(403, $delete->get_status(), 'cancel of a stored cross-clinic recall must be refused for clinic A actors');

        $row = $this->recallRow($crossId);
        self::assertSame('w1', (string) $row['preset_key'], 'stored row preset must be unchanged');
        self::assertSame('waiting', (string) $row['status'], 'stored row status must be unchanged');
    }

    public function testSharedClinicianParticipationStillWorks(): void
    {
        wp_set_current_user($this->secretaryA);
        $res = $this->dispatch('POST', self::NS . '/recalls', [
            'patient_id' => $this->patientA,
            'clinician_id' => $this->clinicianShared,
            'preset' => 'w1',
        ], [self::CLINIC_A]);
        self::assertSame(200, $res->get_status(), 'shared clinician (home B, active membership in A) must stay usable in clinic A');
        self::assertSame(
            1,
            $this->recallCountWhere('clinic_id = %d AND patient_id = %d AND clinician_id = %d', [self::CLINIC_A, $this->patientA, $this->clinicianShared])
        );
    }

    public function testSmsJobNeverSendsStoredCrossRow(): void
    {
        self::assertTrue(method_exists(App::class, 'recall_reminder_handler'), 'precondition: recall handler exists on this head');
        $crossId = $this->seedRecallRow(self::CLINIC_A, $this->patientB, $this->clinicianB, 'm1', true);

        $settings = App::settingsFactory()->forClinic(self::CLINIC_A);
        $settings->set('sms.provider', 'log');
        $settings->set('sms.templates', [\ClinicCore\Domain\Sms\SmsEvents::RECALL => ['enabled' => true, 'template_id' => 'demo-pattern']]);

        $sent = App::recall_reminder_handler()(['clinic_id' => self::CLINIC_A]);
        self::assertSame(0, $sent, 'job must not send the stored cross-clinic row');
        $row = $this->recallRow($crossId);
        self::assertSame('waiting', (string) $row['status'], 'cross row is excluded at dispatch selection and stays waiting untouched');
        self::assertNull($row['sms_message_id']);

        global $wpdb;
        $smsCount = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_sms_messages WHERE clinic_id = %d AND recipient = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            self::PATIENT_B_MOBILE
        ));
        self::assertSame(0, $smsCount, 'no SMS row may be created to the clinic B mobile');
    }

    public function testSharedClinicianReminderCarriesDoctorNameInClinicA(): void
    {
        $recallId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianShared, 'm1', true);

        $settings = App::settingsFactory()->forClinic(self::CLINIC_A);
        $settings->set('sms.provider', 'log');
        $settings->set('sms.templates', [\ClinicCore\Domain\Sms\SmsEvents::RECALL => ['enabled' => true, 'template_id' => 'demo-pattern']]);

        $sent = App::recall_reminder_handler()(['clinic_id' => self::CLINIC_A]);
        self::assertSame(1, $sent, 'reminder for the shared clinician must be dispatched in clinic A');

        global $wpdb;
        $varsJson = (string) $wpdb->get_var($wpdb->prepare(
            'SELECT vars_json FROM ' . $wpdb->prefix . 'cpms_sms_messages WHERE clinic_id = %d AND event = %s AND context_type = %s AND context_id = %d ORDER BY id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            \ClinicCore\Domain\Sms\SmsEvents::RECALL,
            'recall',
            $recallId
        ));
        self::assertNotSame('', $varsJson, 'precondition: SMS row with variables was stored');
        $vars = json_decode($varsJson, true);
        self::assertIsArray($vars, 'precondition: stored SMS variables decode');
        self::assertSame(
            self::CLINICIAN_SHARED_NAME,
            (string) ($vars['doctor_name'] ?? ''),
            'shared clinician (home B, active membership in A) name must reach the clinic A reminder'
        );
    }

    public function testForeignClinicianReminderIsNotSentInClinicA(): void
    {
        $recallId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianB, 'm1', true);

        $settings = App::settingsFactory()->forClinic(self::CLINIC_A);
        $settings->set('sms.provider', 'log');
        $settings->set('sms.templates', [\ClinicCore\Domain\Sms\SmsEvents::RECALL => ['enabled' => true, 'template_id' => 'demo-pattern']]);

        $sent = App::recall_reminder_handler()(['clinic_id' => self::CLINIC_A]);
        self::assertSame(0, $sent, 'reminder bound to a clinician outside clinic A must not be sent');
        $row = $this->recallRow($recallId);
        self::assertNull($row['sms_message_id'], 'no SMS may be attached to the foreign-clinician row');
        global $wpdb;
        $smsCount = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_sms_messages WHERE clinic_id = %d AND recipient = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            self::PATIENT_A_MOBILE
        ));
        self::assertSame(0, $smsCount, 'no SMS row may be created for the foreign-clinician reminder');
    }

    public function testServiceCancelRefusesStoredCrossBindingRow(): void
    {
        $crossId = $this->seedRecallRow(self::CLINIC_A, $this->patientB, $this->clinicianB);
        $service = App::recall_service();

        $thrown = null;
        try {
            $service->cancel(self::CLINIC_A, $crossId);
        } catch (\DomainException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'RecallService::cancel() must refuse a stored cross-binding row below the REST gate');
        $row = $this->recallRow($crossId);
        self::assertSame('waiting', (string) $row['status'], 'refused cancel must leave the stored row unchanged');

        // Control: own-clinic cancel still works and stays idempotent.
        $ownId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianA);
        $cancelled = $service->cancel(self::CLINIC_A, $ownId);
        self::assertSame('cancelled', (string) $cancelled['status'], 'own-clinic cancel must succeed');
        $again = $service->cancel(self::CLINIC_A, $ownId);
        self::assertSame('cancelled', (string) $again['status'], 'already-cancelled own row stays an idempotent no-op');
    }

    public function testServiceCancelForBookingSkipsStoredCrossBindingRow(): void
    {
        $crossId = $this->seedRecallRow(self::CLINIC_A, $this->patientB, $this->clinicianB);
        $skipped = App::recall_service()->cancel_for_booking(self::CLINIC_A, $this->patientB, $this->clinicianB);
        self::assertSame(0, $skipped, 'cancel_for_booking must skip a stored cross-binding row');
        $row = $this->recallRow($crossId);
        self::assertSame('waiting', (string) $row['status'], 'skipped cross row must stay waiting');

        // Control: own-clinic booking cancellation still cancels the waiting row.
        $ownId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianA);
        $cancelledCount = App::recall_service()->cancel_for_booking(self::CLINIC_A, $this->patientA, $this->clinicianA);
        self::assertSame(1, $cancelledCount, 'own-clinic booking must cancel its waiting reminder');
        $ownRow = $this->recallRow($ownId);
        self::assertSame('cancelled', (string) $ownRow['status']);
    }

    public function testServiceDueForDispatchExcludesStoredCrossBindingRows(): void
    {
        $crossId = $this->seedRecallRow(self::CLINIC_A, $this->patientB, $this->clinicianB, 'm1', true);
        $ownId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianA, 'm1', true);
        $sharedId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianShared, 'm1', true);

        $dueIds = [];
        foreach (App::recall_service()->due_for_dispatch(self::CLINIC_A) as $dueRow) {
            $dueIds[] = (int) $dueRow['id'];
        }
        self::assertContains($ownId, $dueIds, 'own-clinic due row must be dispatchable');
        self::assertContains($sharedId, $dueIds, 'shared-clinician due row must stay dispatchable');
        self::assertNotContains($crossId, $dueIds, 'stored cross-binding row must not be due for dispatch');
    }


    // FIX-FINAL-4 item 1 — an inactive clinician must never receive a
    // reminder, neither at dispatch selection nor when the row reaches
    // the handler after deactivation (the race).
    public function testInactiveClinicianIsExcludedFromDueForDispatch(): void
    {
        $recallId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianA, 'm1', true);
        $this->deactivateClinician($this->clinicianA);

        $dueIds = [];
        foreach (App::recall_service()->due_for_dispatch(self::CLINIC_A) as $dueRow) {
            $dueIds[] = (int) $dueRow['id'];
        }
        self::assertNotContains($recallId, $dueIds, 'due_for_dispatch must require an active clinician');

        $this->enableRecallSms();
        $sent = App::recall_reminder_handler()(['clinic_id' => self::CLINIC_A]);
        self::assertSame(0, $sent, 'job must not send a reminder for an inactive clinician');
        $row = $this->recallRow($recallId);
        self::assertSame('waiting', (string) $row['status'], 'inactive-clinician row is excluded at selection and stays waiting');
        self::assertNull($row['sms_message_id']);
        self::assertSame(0, $this->smsCountTo(self::PATIENT_A_MOBILE), 'no SMS row may be created for the inactive clinician');
    }

    public function testDispatchOneFailsClosedWhenClinicianDeactivatedAfterSelection(): void
    {
        $recallId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianA, 'm1', true);
        $this->deactivateClinician($this->clinicianA);
        $this->enableRecallSms();

        $sent = App::recall_reminder_handler()->dispatch_one(self::CLINIC_A, $recallId);
        self::assertFalse($sent, 'handler must fail closed when the clinician lookup finds no active clinician (race)');
        $row = $this->recallRow($recallId);
        self::assertSame('failed', (string) $row['status'], 'fail-closed row is marked failed, not sent');
        self::assertNull($row['sms_message_id']);
        self::assertSame(0, $this->smsCountTo(self::PATIENT_A_MOBILE), 'no SMS with an empty doctor name may be sent');
    }

    // FIX-FINAL-4 item 2 — handler-level refusal: a cross row that somehow
    // reaches dispatch_one (bypassing due_for_dispatch selection) must be
    // refused by the handler itself.
    public function testDispatchOneRefusesRowBoundToForeignClinician(): void
    {
        $recallId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianB, 'm1', true);
        $this->enableRecallSms();

        $sent = App::recall_reminder_handler()->dispatch_one(self::CLINIC_A, $recallId);
        self::assertFalse($sent, 'handler must refuse a row bound to a clinician outside clinic A');
        $row = $this->recallRow($recallId);
        self::assertSame('failed', (string) $row['status'], 'refused cross row is marked failed by the handler');
        self::assertNull($row['sms_message_id']);
        self::assertSame(0, $this->smsCountTo(self::PATIENT_A_MOBILE), 'no SMS may be created for the foreign-clinician row');
    }

    // FIX-FINAL-4 item 2 — one dispatch run with a valid row and a cross
    // row together: the valid row is sent, the cross row is not.
    public function testMixedDispatchSendsValidRowAndSkipsCrossRow(): void
    {
        $validId = $this->seedRecallRow(self::CLINIC_A, $this->patientA, $this->clinicianA, 'm1', true);
        $crossId = $this->seedRecallRow(self::CLINIC_A, $this->patientB, $this->clinicianB, 'm1', true);
        $this->enableRecallSms();

        $sent = App::recall_reminder_handler()(['clinic_id' => self::CLINIC_A]);
        self::assertSame(1, $sent, 'exactly the valid row must be sent in the mixed dispatch');

        $validRow = $this->recallRow($validId);
        self::assertSame('sent', (string) $validRow['status'], 'valid row must be marked sent');
        self::assertNotNull($validRow['sms_message_id'], 'valid row must carry its SMS message id');

        global $wpdb;
        $varsJson = (string) $wpdb->get_var($wpdb->prepare(
            'SELECT vars_json FROM ' . $wpdb->prefix . 'cpms_sms_messages WHERE clinic_id = %d AND event = %s AND context_type = %s AND context_id = %d ORDER BY id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            \ClinicCore\Domain\Sms\SmsEvents::RECALL,
            'recall',
            $validId
        ));
        $vars = json_decode($varsJson, true);
        self::assertIsArray($vars, 'precondition: stored SMS variables decode');
        self::assertSame(self::CLINICIAN_A_NAME, (string) ($vars['doctor_name'] ?? ''), 'valid reminder carries the own clinician name');

        $crossRow = $this->recallRow($crossId);
        self::assertSame('waiting', (string) $crossRow['status'], 'cross row must stay waiting and unsent');
        self::assertNull($crossRow['sms_message_id']);
        self::assertSame(1, $this->smsCountTo(self::PATIENT_A_MOBILE), 'exactly one SMS to the clinic A mobile');
        self::assertSame(0, $this->smsCountTo(self::PATIENT_B_MOBILE), 'no SMS to the clinic B mobile');
    }

    private function enableRecallSms(): void
    {
        $settings = App::settingsFactory()->forClinic(self::CLINIC_A);
        $settings->set('sms.provider', 'log');
        $settings->set('sms.templates', [\ClinicCore\Domain\Sms\SmsEvents::RECALL => ['enabled' => true, 'template_id' => 'demo-pattern']]);
    }

    private function deactivateClinician(int $clinicianId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_clinicians SET is_active = 0 WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicianId
        ));
    }

    private function smsCountTo(string $mobile): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_sms_messages WHERE clinic_id = %d AND recipient = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            $mobile
        ));
    }

    // ================= helpers =================

    /** @param array<int,mixed> $params */
    private function dispatch(string $method, string $route, array $params = [], array $clinicLocationHeaders = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, $route);
        foreach ($params as $k => $v) {
            $request->set_param($k, $v);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        if ($clinicLocationHeaders !== []) {
            $request->set_header('X-CPMS-Clinic-Id', (string) $clinicLocationHeaders[0]);
        }
        if (isset($clinicLocationHeaders[1])) {
            $request->set_header('X-CPMS-Location-Id', (string) $clinicLocationHeaders[1]);
        }

        return rest_do_request($request);
    }

    private function respCode(WP_REST_Response $res): string
    {
        $data = $res->get_data();
        if (!is_array($data)) {
            return '';
        }
        if (isset($data['code'])) {
            return (string) $data['code'];
        }

        return (string) ($data['data']['code'] ?? '');
    }

    private function bodyJson(WP_REST_Response $res): string
    {
        $json = wp_json_encode($res->get_data());

        return is_string($json) ? $json : '';
    }

    /** @param list<mixed> $params */
    private function recallCountWhere(string $where, array $params): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_recalls WHERE ' . $where, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            ...$params
        ));
    }

    private function recallRow(int $id): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . $wpdb->prefix . 'cpms_recalls WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $id
        ), ARRAY_A);
        self::assertIsArray($row, 'precondition: seeded recall row exists');

        return $row;
    }

    private function seedRecallRow(int $clinicId, int $patientId, int $clinicianId, string $preset = 'm1', bool $dueNow = false): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $due = $dueNow ? '2020-01-01' : '2099-01-01';
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_recalls
                 (clinic_id, patient_id, clinician_id, due_date, due_jalali, preset_key, reason_private, status,
                  remind_offset_days, remind_time, remind_at_utc, attempts, dedupe_key, created_by_wp_user_id, created_by_role, created_at, updated_at)
             VALUES (%d, %d, %d, %s, %s, %s, NULL, %s, 1, %s, %s, 0, %s, %d, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicId,
            $patientId,
            $clinicianId,
            $due,
            '1404/08/01',
            $preset,
            'waiting',
            '10:00',
            $dueNow ? '2020-01-01 00:00:00' : '2098-12-31 00:00:00',
            hash('sha256', 'fixscope-recall-' . bin2hex(random_bytes(8))),
            $this->secretaryA,
            'cpms_secretary',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: seeded recall row');

        return $id;
    }

    private function defaultOrganization(): int
    {
        global $wpdb;
        $orgId = (int) $wpdb->get_var('SELECT organization_id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id = 1'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        self::assertGreaterThan(0, $orgId, 'precondition: default organization from seeded clinic 1');

        return $orgId;
    }

    private function insertClinic(int $id, int $orgId, string $slug): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $ok = $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (id, organization_id, name, slug, timezone, created_at, updated_at)
             VALUES (%d, %d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $id,
            $orgId,
            'Clinic ' . $slug,
            $slug,
            'Asia/Tehran',
            $now,
            $now
        ));
        self::assertNotFalse($ok, 'precondition insert clinic ' . $slug . ' ' . $wpdb->last_error);
    }

    private function insertLocation(int $clinicId, string $slug): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (%d, %s, %s, %s, 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicId,
            'Loc ' . $slug,
            $slug,
            'Asia/Tehran',
            $now,
            $now
        ));

        return (int) $wpdb->insert_id;
    }

    private function makeUser(string $login, string $role): int
    {
        $userId = (int) wp_create_user($login . bin2hex(random_bytes(3)), 'pass-12345', $login . bin2hex(random_bytes(2)) . '@test.local');
        self::assertGreaterThan(0, $userId);
        $user = get_userdata($userId);
        self::assertNotFalse($user);
        $user->set_role($role);

        return $userId;
    }

    private function insertClinician(int $clinicId, int $wpUserId, string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                 (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
             VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicId,
            $name,
            $wpUserId,
            $now,
            $now
        ));

        return (int) $wpdb->insert_id;
    }

    private function insertPatient(int $clinicId, string $first, string $last, string $mobile, string $mrn): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                 (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicId,
            $mrn,
            $first,
            $last,
            $mobile,
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function purgeReserveRows(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;
        // FIX-REVIEW-3 item 4 — delete only rows under this class's own
        // clinics, never every id >= 61000: foreign reserve rows are
        // their owners' cleanup duty.
        $pure = 'WHERE clinic_id IN (%d, %d)';
        $mem = 'WHERE membership_id IN (SELECT id FROM ' . $p . 'cpms_clinic_memberships WHERE clinic_id IN (%d, %d))';
        $steps = [
            'cpms_recalls' => $pure,
            'cpms_sms_messages' => $pure,
            'cpms_patients' => $pure,
            'cpms_clinicians' => $pure,
            'cpms_locations' => $pure,
            'cpms_membership_capabilities' => $mem,
            'cpms_membership_locations' => $mem,
            'cpms_clinic_memberships' => $pure,
            'cpms_settings' => $pure,
            'cpms_clinics' => 'WHERE id IN (%d, %d)',
        ];
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        foreach ($steps as $table => $clause) {
            $exists = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $p . $table
            ));
            if ($exists > 0) {
                $wpdb->query($wpdb->prepare(
                    'DELETE FROM ' . $p . $table . ' ' . $clause, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    self::CLINIC_A,
                    self::CLINIC_B
                ));
            }
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }
}
