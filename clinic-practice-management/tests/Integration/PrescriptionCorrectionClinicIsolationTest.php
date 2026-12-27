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
 * INSTALLER-FIX-SCOPE-2 item 6 — a prescription created through
 * correction_of_prescription_id may only reference a prescription of the
 * SAME clinic as the visit it is created on. Before the fix this test was
 * red: ClinicalService::createPrescription verified only that the target
 * prescription existed (any clinic), so a doctor of clinic A could link a
 * new prescription to a prescription of clinic B.
 */
final class PrescriptionCorrectionClinicIsolationTest extends WP_UnitTestCase
{
    private const NS = '/clinic/v1';
    private const CLINIC_A = 61811;
    private const CLINIC_B = 61812;

    private int $locA = 0;
    private int $locB = 0;
    private int $doctorA = 0;
    private int $doctorB = 0;
    private int $clinicianA = 0;
    private int $clinicianB = 0;
    private int $patientA = 0;
    private int $patientB = 0;
    private int $visitA = 0;
    private int $visitB = 0;
    private int $rxA = 0;
    private int $rxB = 0;
    private int $patientA2 = 0;
    private int $visitAOther = 0;
    private int $visitAPatient2 = 0;
    private int $rxAOtherVisit = 0;
    private int $rxAPatient2 = 0;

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

        \ClinicCore\Settings\Settings::flushCache();
        rest_do_request(new WP_REST_Request('GET', self::NS . '/health'));
        \ClinicCore\Settings\Settings::flushCache();

        $orgId = $this->defaultOrganization();
        $this->insertClinic(self::CLINIC_A, $orgId, 'fixscope-rx-a');
        $this->insertClinic(self::CLINIC_B, $orgId, 'fixscope-rx-b');
        $this->locA = $this->insertLocation(self::CLINIC_A, 'fixscope-rx-loc-a');
        $this->locB = $this->insertLocation(self::CLINIC_B, 'fixscope-rx-loc-b');

        $this->doctorA = $this->makeUser('fixscope_rx_doc_a', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorA, self::CLINIC_A, 'cpms_doctor');
        $this->clinicianA = $this->insertClinician(self::CLINIC_A, $this->doctorA, 'Dr FixScope A');

        $this->doctorB = $this->makeUser('fixscope_rx_doc_b', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorB, self::CLINIC_B, 'cpms_doctor');
        $this->clinicianB = $this->insertClinician(self::CLINIC_B, $this->doctorB, 'Dr FixScope B');

        $this->patientA = $this->insertPatient(self::CLINIC_A, 'RxOwnA', 'MR-FIXRX-A');
        $this->patientB = $this->insertPatient(self::CLINIC_B, 'RxVictimB', 'MR-FIXRX-B');

        $this->visitA = $this->insertVisit(self::CLINIC_A, $this->locA, $this->clinicianA, $this->patientA);
        $this->visitB = $this->insertVisit(self::CLINIC_B, $this->locB, $this->clinicianB, $this->patientB);

        $this->rxA = $this->insertPrescription(self::CLINIC_A, $this->visitA, $this->patientA, $this->clinicianA, 'RX-FIX2-A1');
        $this->rxB = $this->insertPrescription(self::CLINIC_B, $this->visitB, $this->patientB, $this->clinicianB, 'RX-FIX2-B1');
        $this->patientA2 = $this->insertPatient(self::CLINIC_A, 'RxOtherA', 'MR-FIXRX-A2');
        $this->visitAOther = $this->insertVisit(self::CLINIC_A, $this->locA, $this->clinicianA, $this->patientA);
        $this->visitAPatient2 = $this->insertVisit(self::CLINIC_A, $this->locA, $this->clinicianA, $this->patientA2);
        $this->rxAOtherVisit = $this->insertPrescription(self::CLINIC_A, $this->visitAOther, $this->patientA, $this->clinicianA, 'RX-FIX2-A2');
        $this->rxAPatient2 = $this->insertPrescription(self::CLINIC_A, $this->visitAPatient2, $this->patientA2, $this->clinicianA, 'RX-FIX2-A3');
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
        $leftoverPrescriptions = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE clinic_id IN (%d, %d)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            self::CLINIC_A,
            self::CLINIC_B
        ));
        self::assertSame(0, $leftoverPrescriptions, 'zero residue: reserve prescriptions must be gone after tearDown');
    }

    public function testCorrectionOfForeignClinicPrescriptionIsRefused(): void
    {
        wp_set_current_user($this->doctorA);
        $res = $this->dispatch('POST', self::NS . '/visits/' . $this->visitA . '/prescriptions', [
            'items' => [$this->validItem()],
            'correction_of_prescription_id' => $this->rxB,
        ], [self::CLINIC_A]);

        self::assertSame(
            404,
            $res->get_status(),
            'cross-clinic correction_of must answer 404 parity, got HTTP ' . $res->get_status() . ' code=' . $this->respCode($res)
        );
        self::assertSame('CLINIC_NOT_FOUND', $this->respCode($res));
        self::assertSame(0, $this->correctionLinkCount($this->rxB), 'no prescription row may link correction_of to the clinic B prescription');
    }

    public function testCorrectionOfOwnClinicPrescriptionStillWorksAndMissingTargetStays404(): void
    {
        wp_set_current_user($this->doctorA);

        $ok = $this->dispatch('POST', self::NS . '/visits/' . $this->visitA . '/prescriptions', [
            'items' => [$this->validItem()],
            'correction_of_prescription_id' => $this->rxA,
        ], [self::CLINIC_A]);
        self::assertSame(200, $ok->get_status(), 'own-clinic correction_of must succeed, got HTTP ' . $ok->get_status() . ' code=' . $this->respCode($ok));
        self::assertSame(1, $this->correctionLinkCount($this->rxA), 'own-clinic correction link must be stored');

        $missing = $this->dispatch('POST', self::NS . '/visits/' . $this->visitA . '/prescriptions', [
            'items' => [$this->validItem()],
            'correction_of_prescription_id' => 999999999,
        ], [self::CLINIC_A]);
        self::assertSame(404, $missing->get_status(), 'nonexistent correction target keeps the established 404');
        self::assertSame('CLINIC_NOT_FOUND', $this->respCode($missing));
    }

    public function testCorrectionOfForeignPatientPrescriptionInSameClinicIsRefused(): void
    {
        wp_set_current_user($this->doctorA);

        $res = $this->dispatch('POST', self::NS . '/visits/' . $this->visitA . '/prescriptions', [
            'items' => [$this->validItem()],
            'correction_of_prescription_id' => $this->rxAPatient2,
        ], [self::CLINIC_A]);
        self::assertSame(
            404,
            $res->get_status(),
            'same-clinic prescription of another patient must answer 404 parity, got HTTP ' . $res->get_status() . ' code=' . $this->respCode($res)
        );
        self::assertSame('CLINIC_NOT_FOUND', $this->respCode($res));
        self::assertSame(0, $this->correctionLinkCount($this->rxAPatient2), 'no prescription row may link correction_of to another patient prescription');

        // Control: own-patient correction of an earlier visit still works.
        $ok = $this->dispatch('POST', self::NS . '/visits/' . $this->visitA . '/prescriptions', [
            'items' => [$this->validItem()],
            'correction_of_prescription_id' => $this->rxAOtherVisit,
        ], [self::CLINIC_A]);
        self::assertSame(200, $ok->get_status(), 'own-patient correction of an earlier visit must succeed, got HTTP ' . $ok->get_status() . ' code=' . $this->respCode($ok));
        self::assertSame(1, $this->correctionLinkCount($this->rxAOtherVisit), 'own-patient earlier-visit correction link must be stored');
    }

    // ================= helpers =================

    /** @return array<string,string> */
    private function validItem(): array
    {
        return [
            'generic_name' => 'Amoxicillin',
            'brand_name' => 'Amoxil',
            'strength' => '500mg',
            'form' => 'capsule',
            'dose' => '1 capsule',
            'frequency' => 'every 12 hours',
            'route' => 'oral',
        ];
    }

    private function correctionLinkCount(int $targetRxId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE correction_of_prescription_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $targetRxId
        ));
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

    /** @param array<string,mixed> $params @param list<int> $headers */
    private function dispatch(string $method, string $route, array $params = [], array $headers = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, $route);
        foreach ($params as $k => $v) {
            $request->set_param($k, $v);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        if ($headers !== []) {
            $request->set_header('X-CPMS-Clinic-Id', (string) $headers[0]);
        }
        if (isset($headers[1])) {
            $request->set_header('X-CPMS-Location-Id', (string) $headers[1]);
        }

        return rest_do_request($request);
    }

    private function insertVisit(int $clinicId, int $locationId, int $clinicianId, int $patientId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tehran')))->format('Y-m-d');
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_visits
                 (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, waiting_since, called_at, active, created_at, updated_at)
             VALUES (%d, %d, %d, %d, "walk_in", "in_consultation", %s, %s, %s, %s, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicId,
            $locationId,
            $clinicianId,
            $patientId,
            $date,
            $date . ' 10:00:00.000',
            $date . ' 10:00:00.000',
            $date . ' 10:05:00.000',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: visit inserted');

        return $id;
    }

    private function insertPrescription(int $clinicId, int $visitId, int $patientId, int $clinicianId, string $number): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_prescriptions
                 (clinic_id, prescription_number, visit_id, patient_id, clinician_id, status, is_patient_visible, void_reason, correction_of_prescription_id, finalized_at, created_at, updated_at)
             VALUES (%d, %s, %d, %d, %d, %s, 1, NULL, NULL, NULL, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $clinicId,
            $number,
            $visitId,
            $patientId,
            $clinicianId,
            'draft',
            $now,
            $now
        ));
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'precondition: prescription inserted: ' . $wpdb->last_error);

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

    private function insertPatient(int $clinicId, string $name, string $mrn): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                 (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB	PreparedSQL.NotPrepared
            $clinicId,
            $mrn,
            $name,
            'FixRx',
            '0912000' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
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
        $vis = 'WHERE visit_id IN (SELECT id FROM ' . $p . 'cpms_visits WHERE clinic_id IN (%d, %d))';
        $steps = [
            'cpms_prescription_items' => $vis,
            'cpms_prescriptions' => $pure,
            'cpms_visits' => $pure,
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
