<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * C6-E3 — گزارش‌ها داخل دقیقاً یک Clinic معتبر اجرا می‌شوند.
 *
 * یک Clinician Professional Profile برای WP User (u_clinician_user).
 * کار در چند کلینیک از Membership است، نه ردیف پزشک تکراری.
 */
final class ReportsClinicIsolationTest extends WP_UnitTestCase
{
    private const NS = '/clinic/v1';

    private int $clinicA = 1;

    private int $clinicB = 2;

    private int $locA;

    private int $locB;

    private int $doctorUserId;

    private int $accountantUserId;

    private int $clinicianId;

    private int $patientAId;

    private int $patientBId;

    private string $today;

    private int $requestClinicId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();

        $this->today = gmdate('Y-m-d');
        $this->locA = $this->primaryLocation($this->clinicA);
        $this->insertClinic($this->clinicB, 'reports-iso-b');
        $this->locB = $this->insertLocation($this->clinicB, 'reports-iso-b-loc');

        $this->doctorUserId = $this->makeUser('rp_iso_doc', 'cpms_doctor');
        $this->accountantUserId = $this->makeUser('rp_iso_acc', 'subscriber');
        $acc = get_userdata($this->accountantUserId);
        $acc?->add_cap('cpms_report_read');
        $acc?->add_cap('cpms_patient_read');
        $acc?->add_cap('cpms_finance_read');
        $acc?->add_cap('cpms_medical_read');

        $membership = App::membership_service();
        $membership->create_membership($this->clinicA, $this->doctorUserId, 'cpms_doctor');
        $membership->create_membership($this->clinicB, $this->doctorUserId, 'cpms_doctor');
        // Scope-correct fixture: capabilities the accountant preset lacks are
        // granted on each MEMBERSHIP (never on the WordPress user, which would be
        // a cross-Clinic bypass under the hardened contract).
        $memA = $membership->create_membership($this->clinicA, $this->accountantUserId, 'cpms_accountant');
        $memB = $membership->create_membership($this->clinicB, $this->accountantUserId, 'cpms_accountant');
        foreach ([$memA, $memB] as $memId) {
            foreach ([
                \ClinicCore\Auth\RolesAndCapabilities::PATIENT_READ,
                \ClinicCore\Auth\RolesAndCapabilities::MEDICAL_READ,
            ] as $cap) {
                $membership->set_capability((int) $memId, $cap, 'grant');
            }
        }

        // یک پروفایل پزشک — home clinic ستون است نه مرز مجوز.
        $this->clinicianId = $this->insertClinician($this->clinicA, $this->doctorUserId, 'Dr Dual');
        $this->patientAId = $this->insertPatient($this->clinicA, 'IsoA');
        $this->patientBId = $this->insertPatient($this->clinicB, 'IsoB');

        $visitA = $this->insertVisit($this->clinicA, $this->locA, $this->clinicianId, $this->patientAId);
        $visitB = $this->insertVisit($this->clinicB, $this->locB, $this->clinicianId, $this->patientBId);
        $this->insertPayment($this->clinicA, $this->patientAId, $visitA, 111000);
        $this->insertPayment($this->clinicB, $this->patientBId, $visitB, 222000);
    }

    protected function tearDown(): void
    {
        App::resetScope();
        parent::tearDown();
    }

    public function testAccountantSeesOnlyActiveClinicNotUnionOfMemberships(): void
    {
        $this->activateClinic($this->clinicA);
        wp_set_current_user($this->accountantUserId);

        $resA = $this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]);
        $this->assertSame(200, $resA->get_status());
        $visitsA = $this->payload($resA);
        $this->assertSame('clinic', $visitsA['scope']);
        $this->assertSame(1, $visitsA['summary']['count']);
        $this->assertStringContainsString('IsoA', (string) $visitsA['rows'][0]['patient_name']);
        $this->assertStringNotContainsString('IsoB', (string) json_encode($visitsA));

        $revA = $this->payload($this->dispatch('GET', self::NS . '/reports/revenue', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $this->assertSame(111000, $revA['summary']['net']);

        $this->activateClinic($this->clinicB);
        $visitsB = $this->payload($this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $this->assertSame('clinic', $visitsB['scope']);
        $this->assertSame(1, $visitsB['summary']['count']);
        $this->assertStringContainsString('IsoB', (string) $visitsB['rows'][0]['patient_name']);
        $this->assertStringNotContainsString('IsoA', (string) json_encode($visitsB));

        $revB = $this->payload($this->dispatch('GET', self::NS . '/reports/revenue', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $this->assertSame(222000, $revB['summary']['net']);
    }

    public function testOwnDoctorUsesSameProfileInsideEachTrustedClinic(): void
    {
        $this->activateClinic($this->clinicA);
        wp_set_current_user($this->doctorUserId);

        $visitsA = $this->payload($this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $this->assertSame('own', $visitsA['scope']);
        $this->assertSame(1, $visitsA['summary']['count']);
        $this->assertStringContainsString('IsoA', (string) $visitsA['rows'][0]['patient_name']);
        $this->assertStringNotContainsString('IsoB', (string) json_encode($visitsA));

        $this->activateClinic($this->clinicB);
        $visitsB = $this->payload($this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $this->assertSame('own', $visitsB['scope']);
        $this->assertSame(1, $visitsB['summary']['count']);
        $this->assertStringContainsString('IsoB', (string) $visitsB['rows'][0]['patient_name']);
        $this->assertStringNotContainsString('IsoA', (string) json_encode($visitsB));
    }


    // FIX-FINAL-4 item 5 — patient/clinician joins must also match the
    // row's clinic_id: a stored-cross row (clinic A row bound to clinic B
    // patient/clinician) must surface NO foreign identifiers, while a
    // legitimate shared clinician (home B, active membership in A) still
    // shows their name.
    public function testStoredCrossIdentifiersBlankedAndSharedClinicianNameShows(): void
    {
        $foreignUser = $this->makeUser('rp_iso_foreign', 'cpms_doctor');
        $foreignClinician = $this->insertClinician($this->clinicB, $foreignUser, 'Dr Foreign B');
        // Shared: clinician home clinic B (one profile per WP user, so a
        // dedicated user), holding an active membership in clinic A too.
        $sharedUser = $this->makeUser('rp_iso_shared', 'cpms_doctor');
        $sharedMembership = App::membership_service();
        $sharedMembership->create_membership($this->clinicB, $sharedUser, 'cpms_doctor');
        $sharedMembership->create_membership($this->clinicA, $sharedUser, 'cpms_doctor');
        $sharedClinician = $this->insertClinician($this->clinicB, $sharedUser, 'Dr Shared HomeB');

        $crossVisitId = $this->insertVisit($this->clinicA, $this->locA, $foreignClinician, $this->patientBId);
        $sharedVisitId = $this->insertVisit($this->clinicA, $this->locA, $sharedClinician, $this->patientAId);
        $crossApptId = $this->insertAppointment($this->clinicA, $foreignClinician, $this->patientBId);
        $sharedApptId = $this->insertAppointment($this->clinicA, $sharedClinician, $this->patientAId);

        global $wpdb;
        $mrnB = (string) $wpdb->get_var($wpdb->prepare(
            'SELECT mrn FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $this->patientBId
        ));
        self::assertNotSame('', $mrnB, 'precondition: clinic B patient MRN known');

        $this->activateClinic($this->clinicA);
        wp_set_current_user($this->accountantUserId);

        $visits = $this->payload($this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $visitById = [];
        foreach ((array) ($visits['rows'] ?? []) as $row) {
            $visitById[(int) $row['id']] = $row;
        }
        self::assertArrayHasKey($crossVisitId, $visitById, 'precondition: stored-cross visit row is listed');
        self::assertSame('', trim((string) $visitById[$crossVisitId]['patient_name']), 'stored-cross patient name must be blanked');
        self::assertSame('', (string) $visitById[$crossVisitId]['mrn'], 'stored-cross patient MRN must be blanked');
        self::assertSame('', (string) $visitById[$crossVisitId]['clinician_name'], 'foreign clinician name must be blanked');
        self::assertArrayHasKey($sharedVisitId, $visitById, 'precondition: shared-clinician visit row is listed');
        self::assertSame('Dr Shared HomeB', (string) $visitById[$sharedVisitId]['clinician_name'], 'shared clinician (home B, active membership in A) name must still show');
        self::assertStringContainsString('IsoA', (string) $visitById[$sharedVisitId]['patient_name']);

        $appts = $this->payload($this->dispatch('GET', self::NS . '/reports/appointments_today'));
        $apptById = [];
        foreach ((array) ($appts['rows'] ?? []) as $row) {
            $apptById[(int) $row['id']] = $row;
        }
        self::assertArrayHasKey($crossApptId, $apptById, 'precondition: stored-cross appointment row is listed');
        self::assertSame('', trim((string) $apptById[$crossApptId]['patient_name']), 'stored-cross appointment patient name must be blanked (CSV export source)');
        self::assertSame('', (string) $apptById[$crossApptId]['mrn'], 'stored-cross appointment MRN must be blanked');
        self::assertSame('', (string) $apptById[$crossApptId]['clinician_name'], 'foreign appointment clinician name must be blanked');
        self::assertArrayHasKey($sharedApptId, $apptById, 'precondition: shared-clinician appointment row is listed');
        self::assertSame('Dr Shared HomeB', (string) $apptById[$sharedApptId]['clinician_name'], 'shared clinician name must show on appointments too');

        $encoded = (string) json_encode($visits) . (string) json_encode($appts);
        self::assertStringNotContainsString('IsoB', $encoded, 'no clinic B patient identifier may leak');
        self::assertStringNotContainsString('Dr Foreign B', $encoded, 'no foreign clinician name may leak');
        self::assertStringNotContainsString($mrnB, $encoded, 'clinic B MRN must not leak');
    }

    // SK2-B (AUDIT-V1-FOLLOWUP) — a stored inconsistent row (invoice of
    // clinic B linked to a clinic-B visit, payment of clinic A against it)
    // must not leak into clinic A's revenue or payment-methods reports.
    public function testSk2bStoredCrossClinicInvoicePaymentExcludedFromReports(): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $seq = random_int(1000, 999999);
        $visitB = $this->insertVisit($this->clinicB, $this->locB, $this->clinicianId, $this->patientBId);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_invoices
                     (clinic_id, invoice_number, patient_id, visit_id, status, subtotal, total, paid_amount, balance, issued_by_wp_user_id, created_at, updated_at)
                 VALUES (%d, %s, %d, %d, "paid", %d, %d, %d, 0, %d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicB,
                'INV-SK2B-' . $seq,
                $this->patientBId,
                $visitB,
                777000,
                777000,
                777000,
                $this->accountantUserId,
                $now,
                $now
            )
        );
        $invoiceId = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $invoiceId, 'precondition: foreign invoice seeded');
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_payments
                     (clinic_id, payment_number, invoice_id, patient_id, amount, method, idempotency_key, status, paid_at, received_by_wp_user_id, created_at)
                 VALUES (%d, %s, %d, %d, %d, "cash", %s, "captured", %s, %d, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicA,
                'PAY-SK2B-' . $seq,
                $invoiceId,
                $this->patientAId,
                777000,
                'idem-sk2b-' . $seq,
                $this->today . ' 12:00:00.000',
                $this->accountantUserId,
                $now
            )
        );
        self::assertGreaterThan(0, (int) $wpdb->insert_id, 'precondition: cross-clinic payment seeded');

        $this->activateClinic($this->clinicA);
        wp_set_current_user($this->accountantUserId);
        $resRevA = $this->dispatch('GET', self::NS . '/reports/revenue', [
            'from' => $this->today,
            'to' => $this->today,
        ]);
        self::assertSame(200, $resRevA->get_status(), 'revenue report for clinic A must succeed: ' . (string) json_encode($resRevA->get_data()));
        $revA = $this->payload($resRevA);
        self::assertSame(111000, $revA['summary']['net'], 'cross-clinic payment must not inflate clinic A revenue');
        self::assertSame(1, $revA['summary']['payment_count'], 'cross-clinic payment must not be counted for clinic A');

        $methodsA = $this->payload($this->dispatch('GET', self::NS . '/reports/payment_methods', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        self::assertSame(111000, $methodsA['summary']['gross'], 'cross-clinic payment must not appear in clinic A payment methods');
        self::assertSame(1, $methodsA['summary']['payments'], 'cross-clinic payment method row must not be counted for clinic A');

        // Row 3: payment A + invoice A + visit B. Money stays in clinic A
        // totals; visit/clinician data of clinic B must not be used.
        $seq3 = random_int(1000, 999999);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_invoices
                     (clinic_id, invoice_number, patient_id, visit_id, status, subtotal, total, paid_amount, balance, issued_by_wp_user_id, created_at, updated_at)
                 VALUES (%d, %s, %d, %d, "paid", %d, %d, %d, 0, %d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicA,
                'INV-SK2B3-' . $seq3,
                $this->patientAId,
                $visitB,
                555000,
                555000,
                555000,
                $this->accountantUserId,
                $now,
                $now
            )
        );
        $invoiceId3 = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $invoiceId3, 'precondition: clinic A invoice on clinic B visit seeded');
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_payments
                     (clinic_id, payment_number, invoice_id, patient_id, amount, method, idempotency_key, status, paid_at, received_by_wp_user_id, created_at)
                 VALUES (%d, %s, %d, %d, %d, "cash", %s, "captured", %s, %d, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $this->clinicA,
                'PAY-SK2B3-' . $seq3,
                $invoiceId3,
                $this->patientAId,
                555000,
                'idem-sk2b3-' . $seq3,
                $this->today . ' 12:00:00.000',
                $this->accountantUserId,
                $now
            )
        );
        self::assertGreaterThan(0, (int) $wpdb->insert_id, 'precondition: row-3 payment seeded');

        $revA3 = $this->payload($this->dispatch('GET', self::NS . '/reports/revenue', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        self::assertSame(666000, $revA3['summary']['net'], 'row 3 money stays in clinic A totals');
        self::assertSame(2, $revA3['summary']['payment_count'], 'row 3 counted once in clinic A, row 2 excluded');

        $methodsA3 = $this->payload($this->dispatch('GET', self::NS . '/reports/payment_methods', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        self::assertSame(666000, $methodsA3['summary']['gross'], 'row 3 money stays in clinic A payment methods');

        // Clinician-scoped (own) revenue in clinic A: row 3 must not be
        // attributed through the clinic B visit link.
        wp_set_current_user($this->doctorUserId);
        $revOwnA = $this->payload($this->dispatch('GET', self::NS . '/reports/revenue', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        self::assertSame('own', $revOwnA['scope'] ?? '', 'doctor revenue uses own scope');
        self::assertSame(111000, $revOwnA['summary']['net'], 'clinician scope must not use the clinic B visit link');
        self::assertSame(1, $revOwnA['summary']['payment_count'], 'only the consistent row counts in clinician scope');
        wp_set_current_user($this->accountantUserId);

        $this->activateClinic($this->clinicB);
        $revB = $this->payload($this->dispatch('GET', self::NS . '/reports/revenue', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        self::assertSame(222000, $revB['summary']['net'], 'clinic B own revenue is unchanged');
    }

    public function testInvoiceJoinsRequireTheSameClinic(): void
    {
        global $wpdb;
        $this->activateClinic($this->clinicA);
        wp_set_current_user($this->accountantUserId);
        $invoices = $wpdb->prefix . 'cpms_invoices';
        $local = $wpdb->get_row($wpdb->prepare("SELECT id, visit_id FROM {$invoices} WHERE clinic_id = %d", $this->clinicA));
        $other = $wpdb->get_row($wpdb->prepare("SELECT id, visit_id FROM {$invoices} WHERE clinic_id = %d", $this->clinicB));
        $repo = new \ClinicCore\Infrastructure\Repository\PaymentRepository(App::db());
        $payments = fn () => $repo->forRange($this->clinicA, $this->today, $this->today);
        self::assertCount(1, $payments());
        self::assertSame(1, $wpdb->update($invoices, ['status' => 'partial', 'balance' => 100], ['id' => $local->id]));
        $report = fn () => App::reportService()->run($this->accountantUserId, 'open_balances', $this->today, $this->today);
        self::assertSame('Dr Dual', $report()['rows'][0]['clinician_name']);
        self::assertSame(1, $wpdb->update($invoices, ['visit_id' => $other->visit_id], ['id' => $local->id]));
        self::assertSame(1, $wpdb->update($wpdb->prefix . 'cpms_payments', ['invoice_id' => $other->id], ['invoice_id' => $local->id]));
        $rows = $report()['rows'];
        self::assertCount(1, $rows);
        self::assertSame(['', []], [$rows[0]['clinician_name'], $payments()]);
    }

    public function testMissingScopeFailsClosedWhenMultipleClinicsExist(): void
    {
        App::resetScope();
        $this->requestClinicId = 0;
        wp_set_current_user($this->accountantUserId);

        $res = $this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]);
        $this->assertSame(400, $res->get_status());
        $this->assertSame('CLINIC_SCOPE_REQUIRED', $this->errorCode($res));
    }

    public function testServiceThrowsWhenScopeAmbiguous(): void
    {
        App::resetScope();
        $this->expectException(ScopeRequiredException::class);
        App::reportService()->run($this->accountantUserId, 'avg_waiting', $this->today, $this->today);
    }

    public function testSequentialContextSwitchDoesNotLeak(): void
    {
        wp_set_current_user($this->accountantUserId);
        $this->activateClinic($this->clinicA);
        $first = $this->payload($this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $this->activateClinic($this->clinicB);
        $second = $this->payload($this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]));
        $this->activateClinic($this->clinicA);
        $third = $this->payload($this->dispatch('GET', self::NS . '/reports/visits', [
            'from' => $this->today,
            'to' => $this->today,
        ]));

        $this->assertStringContainsString('IsoA', (string) json_encode($first));
        $this->assertStringContainsString('IsoB', (string) json_encode($second));
        $this->assertStringContainsString('IsoA', (string) json_encode($third));
        $this->assertStringNotContainsString('IsoB', (string) json_encode($third));
    }

    // ================= Fixture =================

    private function activateClinic(int $clinicId): void
    {
        App::resetScope();
        $this->requestClinicId = $clinicId;
        ScopeContext::set(ClinicScope::forClinic($clinicId));
    }

    private function insertClinic(int $id, string $slug): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $orgId = (int) $wpdb->get_var('SELECT organization_id FROM ' . $wpdb->prefix . 'cpms_clinics WHERE id = 1'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $ok = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (id, organization_id, name, slug, timezone, created_at, updated_at)
                 VALUES (%d, %d, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $id,
                $orgId,
                'Clinic ' . $slug,
                $slug,
                'Asia/Tehran',
                $now,
                $now
            )
        );
        self::assertNotFalse($ok);
    }

    private function primaryLocation(int $clinicId): int
    {
        global $wpdb;
        $id = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM ' . $wpdb->prefix . 'cpms_locations WHERE clinic_id = %d AND is_primary = 1 LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId
            )
        );
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function insertLocation(int $clinicId, string $slug): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
                 VALUES (%d, %s, %s, %s, 1, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                $slug,
                $slug,
                'Asia/Tehran',
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    private function insertClinician(int $homeClinicId, int $wpUserId, string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
                 VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $homeClinicId,
                $name,
                $wpUserId,
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    private function insertPatient(int $clinicId, string $lastName): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $seq = random_int(1000, 999999);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
                 VALUES (%d, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'MR-ISO-' . $seq . '-' . $clinicId,
                'Patient',
                $lastName,
                '0917' . sprintf('%07d', $seq),
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    private function insertVisit(int $clinicId, int $locationId, int $clinicianId, int $patientId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_visits
                     (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, waiting_since, called_at, active, created_at, updated_at)
                 VALUES (%d, %d, %d, %d, "walk_in", "waiting", %s, %s, %s, %s, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                $locationId,
                $clinicianId,
                $patientId,
                $this->today,
                $this->today . ' 10:00:00.000',
                $this->today . ' 10:00:00.000',
                $this->today . ' 10:05:00.000',
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }


    private function insertAppointment(int $clinicId, int $clinicianId, int $patientId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_appointments
                     (clinic_id, reference_code, clinician_id, patient_id, slot_id, slot_date, slot_time, status, created_at, updated_at)
                 VALUES (%d, %s, %d, %d, 0, %s, %s, "confirmed", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'ISO-' . bin2hex(random_bytes(6)),
                $clinicianId,
                $patientId,
                $this->today,
                '10:00:00',
                $now,
                $now
            )
        );
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        return (int) $wpdb->insert_id;
    }

    private function insertPayment(int $clinicId, int $patientId, int $visitId, int $amount): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $seq = random_int(1000, 999999);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_invoices
                     (clinic_id, invoice_number, patient_id, visit_id, status, subtotal, total, paid_amount, balance, issued_by_wp_user_id, created_at, updated_at)
                 VALUES (%d, %s, %d, %d, "paid", %d, %d, %d, 0, %d, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'INV-ISO-' . $seq,
                $patientId,
                $visitId,
                $amount,
                $amount,
                $amount,
                $this->accountantUserId,
                $now,
                $now
            )
        );
        $invoiceId = (int) $wpdb->insert_id;
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_payments
                     (clinic_id, payment_number, invoice_id, patient_id, amount, method, idempotency_key, status, paid_at, received_by_wp_user_id, created_at)
                 VALUES (%d, %s, %d, %d, %d, "cash", %s, "captured", %s, %d, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $clinicId,
                'PAY-ISO-' . $seq,
                $invoiceId,
                $patientId,
                $amount,
                'idem-iso-' . $seq,
                $this->today . ' 12:00:00.000',
                $this->accountantUserId,
                $now
            )
        );
    }

    private function makeUser(string $login, string $role): int
    {
        $userId = (int) wp_create_user($login . bin2hex(random_bytes(3)), 'pass-12345', $login . '@test.local');
        $user = get_userdata($userId);
        if ($user !== false) {
            $user->set_role($role);
        }

        return $userId;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatch(string $method, string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, $route);
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        if ($this->requestClinicId > 0) {
            $request->set_header('X-CPMS-Clinic-Id', (string) $this->requestClinicId);
        }

        return rest_do_request($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WP_REST_Response $res): array
    {
        $body = $res->get_data();
        if (is_array($body) && array_key_exists('data', $body)) {
            return is_array($body['data']) ? $body['data'] : [];
        }

        return is_array($body) ? $body : [];
    }

    private function errorCode(WP_REST_Response $res): string
    {
        $body = $res->get_data();
        if ($body instanceof \WP_Error) {
            return (string) $body->get_error_code();
        }

        return (string) (is_array($body) ? ($body['code'] ?? '') : '');
    }
}
