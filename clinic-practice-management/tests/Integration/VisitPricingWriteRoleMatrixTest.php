<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * Staff REST role matrix for the three VisitPricing POST write routes.
 *
 * Scope: adds role cells for the three VisitPricing POST routes; the charge
 * edit and charge delete routes and the GET routes remain uncovered.
 *
 * Cells dispatch through rest_do_request and read the stored rows behind them.
 * They are not wire-byte HTTP tests.
 *
 * The secretary and accountant rows of the 3 x 7 grid are not asserted here.
 * VisitPricingService::require_doctor() refuses an actor without a clinician
 * identity inside the handler, so those two actors answer with a service
 * envelope instead of the uniform 403 body this file asserts.
 */
final class VisitPricingWriteRoleMatrixTest extends WP_UnitTestCase
{
    use IranV1Fixture;

    private const ROUTE_DEFAULT_FEE   = '/clinic/v1/staff/portal/pricing/default-fee';
    private const ROUTE_CONSULT_FEE   = '/clinic/v1/staff/portal/pricing/visits/%d/consultation-fee';
    private const ROUTE_VISIT_CHARGES = '/clinic/v1/staff/portal/pricing/visits/%d/charges';

    private const EXPECTED_BODY = [
        'code'    => 'CLINIC_PERMISSION_DENIED',
        'message' => 'دسترسی ندارید',
        'data'    => [ 'status' => 403 ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->iv1_boot();
    }

    protected function tearDown(): void
    {
        $this->iv1_reset();
        parent::tearDown();
    }

    // ================= Fixture world =================

    /**
     * One Clinic holding a doctor (clinician identity + active membership), a
     * manager (active membership, no Invoice caps), a patient user without a
     * membership, a logged-in user without a membership, and a draft Visit
     * owned by the doctor clinician.
     *
     * @return array<string, int>
     */
    private function world(): array
    {
        $org       = $this->iv1_org('vrm');
        $clinic    = $this->iv1_clinic($org);
        $location  = $this->iv1_location($clinic);
        $doctor    = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'vrm_doc');
        $manager   = $this->iv1_user(RolesAndCapabilities::ROLE_MANAGER, 'vrm_mgr');
        $patient   = $this->iv1_user(RolesAndCapabilities::ROLE_PATIENT, 'vrm_pat');
        $no_member = $this->iv1_user('subscriber', 'vrm_nom');
        $this->iv1_membership($doctor, $clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $this->iv1_membership($manager, $clinic, RolesAndCapabilities::ROLE_MANAGER);
        $clinician = $this->iv1_clinician($clinic, $doctor, 'پزشک ماتریس');
        $patientId = $this->iv1_patient($clinic, 'بیمار ماتریس');
        $visit     = $this->iv1_visit($clinic, $location, $patientId, $clinician);

        return [
            'clinic'    => $clinic,
            'location'  => $location,
            'doctor'    => $doctor,
            'manager'   => $manager,
            'patient'   => $patient,
            'no_member' => $no_member,
            'clinician' => $clinician,
            'visit'     => $visit,
        ];
    }

    /**
     * Actor descriptor for the denied rows of one route.
     *
     * @param array<string, int> $world
     * @return array<string, mixed>
     */
    private function actor(string $name, array $world): array
    {
        $map = [
            'manager'   => ['id' => $world['manager'], 'role' => RolesAndCapabilities::ROLE_MANAGER, 'member' => true],
            'patient'   => ['id' => $world['patient'], 'role' => RolesAndCapabilities::ROLE_PATIENT, 'member' => false],
            'no_member' => ['id' => $world['no_member'], 'role' => 'subscriber', 'member' => false],
            'anonymous' => ['id' => 0, 'role' => '', 'member' => false],
        ];

        return $map[$name];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatch(string $method, string $route, int $userId, int $clinicId, array $body = []): WP_REST_Response
    {
        wp_set_current_user($userId);
        $request = new WP_REST_Request($method, $route);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $clinicId);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);

        return $response;
    }

    private function ctx(WP_REST_Response $res): string
    {
        $data = $res->get_data();
        $code = is_array($data) ? (string) ($data['code'] ?? '') : '';

        return sprintf('status=%d code=%s', $res->get_status(), $code);
    }

    // ================= Stored rows =================

    /**
     * @return array{fee: int, currency: string, updated_by: int}|null
     */
    private function defaultFeeRow(array $world): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_doctor_consultation_fees';
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT fee, currency, updated_by_wp_user_id FROM ' . $table
                . ' WHERE clinic_id = %d AND clinician_id = %d AND location_id = %d',
                $world['clinic'],
                $world['clinician'],
                0
            ),
            ARRAY_A
        );
        if (! is_array($row)) {
            return null;
        }

        return [
            'fee'        => (int) $row['fee'],
            'currency'   => (string) $row['currency'],
            'updated_by' => (int) $row['updated_by_wp_user_id'],
        ];
    }

    /**
     * @return array{fee: int, currency: string, updated_by: int}
     */
    private function seedDefaultFee(array $world, int $fee): array
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse(
            $wpdb->insert(
                $wpdb->prefix . 'cpms_doctor_consultation_fees',
                [
                    'clinic_id'             => $world['clinic'],
                    'clinician_id'          => $world['clinician'],
                    'location_id'           => 0,
                    'fee'                   => $fee,
                    'currency'              => 'IRR',
                    'updated_by_wp_user_id' => $world['doctor'],
                    'created_at'            => $now,
                    'updated_at'            => $now,
                ]
            ),
            'Fixture: the seeded clinic-wide fee row must insert'
        );

        return ['fee' => $fee, 'currency' => 'IRR', 'updated_by' => $world['doctor']];
    }

    /**
     * @return array{fee: int, set_by: int}|null
     */
    private function visitFeeRow(int $visitId): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_visit_consultation_fees';
        $row   = $wpdb->get_row(
            $wpdb->prepare('SELECT fee, set_by_wp_user_id FROM ' . $table . ' WHERE visit_id = %d', $visitId),
            ARRAY_A
        );
        if (! is_array($row)) {
            return null;
        }

        return ['fee' => (int) $row['fee'], 'set_by' => (int) $row['set_by_wp_user_id']];
    }

    private function seedVisitFee(array $world, int $fee): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse(
            $wpdb->insert(
                $wpdb->prefix . 'cpms_visit_consultation_fees',
                [
                    'visit_id'          => $world['visit'],
                    'clinic_id'         => $world['clinic'],
                    'clinician_id'      => $world['clinician'],
                    'fee'               => $fee,
                    'set_by_wp_user_id' => $world['doctor'],
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]
            ),
            'Fixture: the seeded visit fee row must insert'
        );
    }

    private function chargeCount(int $visitId): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_visit_charge_items';

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE visit_id = %d', $visitId));
    }

    /**
     * @return list<int>
     */
    private function chargeUnitAmounts(int $visitId): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_visit_charge_items';
        $rows  = $wpdb->get_results(
            $wpdb->prepare('SELECT unit_amount FROM ' . $table . ' WHERE visit_id = %d ORDER BY id ASC', $visitId),
            ARRAY_A
        );
        if (! is_array($rows)) {
            return [];
        }
        $amounts = [];
        foreach ($rows as $row) {
            $amounts[] = (int) ($row['unit_amount'] ?? 0);
        }

        return $amounts;
    }

    private function seedCharge(array $world): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        self::assertNotFalse(
            $wpdb->insert(
                $wpdb->prefix . 'cpms_visit_charge_items',
                [
                    'clinic_id'             => $world['clinic'],
                    'visit_id'              => $world['visit'],
                    'clinician_id'          => $world['clinician'],
                    'description'           => 'قلم پایه',
                    'unit_amount'           => 15000,
                    'quantity'              => 1,
                    'created_by_wp_user_id' => $world['doctor'],
                    'created_at'            => $now,
                    'updated_at'            => $now,
                ]
            ),
            'Fixture: the seeded charge row must insert'
        );
    }

    // ================= Fixture existence checks =================

    private function assertActorFixture(int $userId, string $role, bool $isMember, int $clinicId, string $label): void
    {
        if ($userId <= 0) {
            wp_set_current_user(0);
            self::assertSame(0, get_current_user_id(), $label . ': the anonymous actor must be logged out');

            return;
        }
        $user = get_userdata($userId);
        self::assertNotFalse($user, $label . ': the actor user must exist');
        self::assertContains($role, (array) $user->roles, $label . ': the actor must carry the stated role');
        $rows = $this->membershipRows($userId, $clinicId);
        if ($isMember) {
            self::assertCount(1, $rows, $label . ': the actor must hold one membership in the clinic');
            self::assertSame('active', (string) ($rows[0]['status'] ?? ''), $label . ': the membership must be active');
            self::assertSame($role, (string) ($rows[0]['role_key'] ?? ''), $label . ': the membership role_key must match the role');

            return;
        }
        self::assertCount(0, $rows, $label . ': the actor must hold no membership in the clinic');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function membershipRows(int $userId, int $clinicId): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_clinic_memberships';
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT role_key, status FROM ' . $table . ' WHERE wp_user_id = %d AND clinic_id = %d',
                $userId,
                $clinicId
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    private function assertClinicianFixture(array $world, string $label): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_clinicians';
        $row   = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, is_active FROM ' . $table . ' WHERE clinic_id = %d AND wp_user_id = %d',
                $world['clinic'],
                $world['doctor']
            ),
            ARRAY_A
        );
        self::assertIsArray($row, $label . ': the doctor clinician row must exist');
        self::assertSame(1, (int) ($row['is_active'] ?? 0), $label . ': the doctor clinician must be active');
    }

    private function assertVisitFixture(array $world, string $label): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'cpms_visits';
        $row   = $wpdb->get_row(
            $wpdb->prepare('SELECT id, clinic_id, clinician_id FROM ' . $table . ' WHERE id = %d', $world['visit']),
            ARRAY_A
        );
        self::assertIsArray($row, $label . ': the target visit must exist');
        self::assertSame($world['clinic'], (int) ($row['clinic_id'] ?? 0), $label . ': the visit must belong to the clinic');
        self::assertSame($world['clinician'], (int) ($row['clinician_id'] ?? 0), $label . ': the visit must belong to the doctor clinician');
    }

    // ================= Denied envelope =================

    private function assertDeniedUniform403(WP_REST_Response $res, string $label): void
    {
        $data = $res->get_data();
        $msg  = sprintf(
            '%s: status=%d code=%s message=%s data=%s',
            $label,
            $res->get_status(),
            (string) ($data['code'] ?? ''),
            (string) ($data['message'] ?? ''),
            (string) wp_json_encode($data['data'] ?? null)
        );
        self::assertSame(403, $res->get_status(), $msg);
        self::assertSame(wp_json_encode(self::EXPECTED_BODY), wp_json_encode($data), $msg);
    }

    // --- POST /clinic/v1/staff/portal/pricing/default-fee (5 cells) ---

    public function test_post_default_fee_doctor_allowed(): void
    {
        $world  = $this->world();
        $before = $this->seedDefaultFee($world, 100000);
        self::assertSame(100000, $before['fee'], 'Fixture: the seeded clinic-wide fee must be readable');
        $this->assertClinicianFixture($world, 'POST default-fee doctor');

        $res = $this->dispatch('POST', self::ROUTE_DEFAULT_FEE, $world['doctor'], $world['clinic'], [
            'amount'      => 350000,
            'location_id' => 0,
        ]);
        self::assertSame(200, $res->get_status(), sprintf('POST default-fee doctor: %s', $this->ctx($res)));
        $after = $this->defaultFeeRow($world);
        self::assertNotNull($after, sprintf('POST default-fee doctor must persist the fee row: %s', $this->ctx($res)));
        self::assertSame(350000, $after['fee'] ?? null, sprintf('POST default-fee doctor must store the submitted fee: %s', $this->ctx($res)));
        self::assertSame($world['doctor'], $after['updated_by'] ?? null, sprintf('POST default-fee doctor must be the recorded writer: %s', $this->ctx($res)));
    }

    public function test_post_default_fee_manager_denied(): void
    {
        $world = $this->world();
        $this->assertDefaultFeeDenied($this->actor('manager', $world), 'POST default-fee manager', $world);
    }

    public function test_post_default_fee_patient_denied(): void
    {
        $world = $this->world();
        $this->assertDefaultFeeDenied($this->actor('patient', $world), 'POST default-fee patient', $world);
    }

    public function test_post_default_fee_no_member_denied(): void
    {
        $world = $this->world();
        $this->assertDefaultFeeDenied($this->actor('no_member', $world), 'POST default-fee no_member', $world);
    }

    public function test_post_default_fee_anonymous_denied(): void
    {
        $world = $this->world();
        $this->assertDefaultFeeDenied($this->actor('anonymous', $world), 'POST default-fee anonymous', $world);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, int>   $world
     */
    private function assertDefaultFeeDenied(array $actor, string $label, array $world): void
    {
        $userId = (int) $actor['id'];
        $this->assertActorFixture($userId, (string) $actor['role'], (bool) $actor['member'], (int) $world['clinic'], $label);
        $this->assertClinicianFixture($world, $label);
        $before = $this->seedDefaultFee($world, 100000);
        $res    = $this->dispatch('POST', self::ROUTE_DEFAULT_FEE, $userId, (int) $world['clinic'], [
            'amount'      => 990000,
            'location_id' => 0,
        ]);
        $this->assertDeniedUniform403($res, $label);
        $after = $this->defaultFeeRow($world);
        self::assertSame($before, $after, sprintf('%s: the stored clinic-wide fee changed: %s', $label, $this->ctx($res)));
    }

    // --- POST /clinic/v1/staff/portal/pricing/visits/{id}/consultation-fee (5 cells) ---

    public function test_post_consultation_fee_doctor_allowed(): void
    {
        $world = $this->world();
        $this->assertVisitFixture($world, 'POST consultation-fee doctor');
        $this->assertClinicianFixture($world, 'POST consultation-fee doctor');

        $res = $this->dispatch('POST', sprintf(self::ROUTE_CONSULT_FEE, $world['visit']), $world['doctor'], $world['clinic'], [
            'amount' => 750000,
        ]);
        self::assertSame(200, $res->get_status(), sprintf('POST consultation-fee doctor: %s', $this->ctx($res)));
        $after = $this->visitFeeRow($world['visit']);
        self::assertNotNull($after, sprintf('POST consultation-fee doctor must persist the visit fee row: %s', $this->ctx($res)));
        self::assertSame(750000, $after['fee'] ?? null, sprintf('POST consultation-fee doctor must store the submitted fee: %s', $this->ctx($res)));
        self::assertSame($world['doctor'], $after['set_by'] ?? null, sprintf('POST consultation-fee doctor must be the recorded writer: %s', $this->ctx($res)));
    }

    public function test_post_consultation_fee_manager_denied(): void
    {
        $world = $this->world();
        $this->assertConsultationFeeDenied($this->actor('manager', $world), 'POST consultation-fee manager', $world);
    }

    public function test_post_consultation_fee_patient_denied(): void
    {
        $world = $this->world();
        $this->assertConsultationFeeDenied($this->actor('patient', $world), 'POST consultation-fee patient', $world);
    }

    public function test_post_consultation_fee_no_member_denied(): void
    {
        $world = $this->world();
        $this->assertConsultationFeeDenied($this->actor('no_member', $world), 'POST consultation-fee no_member', $world);
    }

    public function test_post_consultation_fee_anonymous_denied(): void
    {
        $world = $this->world();
        $this->assertConsultationFeeDenied($this->actor('anonymous', $world), 'POST consultation-fee anonymous', $world);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, int>   $world
     */
    private function assertConsultationFeeDenied(array $actor, string $label, array $world): void
    {
        $userId = (int) $actor['id'];
        $this->assertActorFixture($userId, (string) $actor['role'], (bool) $actor['member'], (int) $world['clinic'], $label);
        $this->assertVisitFixture($world, $label);
        $this->seedVisitFee($world, 220000);
        $before = $this->visitFeeRow($world['visit']);
        self::assertNotNull($before, $label . ': the seeded visit fee row must be readable');
        $res = $this->dispatch('POST', sprintf(self::ROUTE_CONSULT_FEE, $world['visit']), $userId, (int) $world['clinic'], [
            'amount' => 880000,
        ]);
        $this->assertDeniedUniform403($res, $label);
        $after = $this->visitFeeRow($world['visit']);
        self::assertSame($before, $after, sprintf('%s: the stored visit fee changed: %s', $label, $this->ctx($res)));
    }

    // --- POST /clinic/v1/staff/portal/pricing/visits/{id}/charges (5 cells) ---

    public function test_post_charges_doctor_allowed(): void
    {
        $world        = $this->world();
        $before_count = $this->chargeCount($world['visit']);
        self::assertSame(0, $before_count, 'Fixture: the visit must start without charge rows');
        $this->assertVisitFixture($world, 'POST charges doctor');
        $this->assertClinicianFixture($world, 'POST charges doctor');

        $res = $this->dispatch('POST', sprintf(self::ROUTE_VISIT_CHARGES, $world['visit']), $world['doctor'], $world['clinic'], [
            'description' => 'پانسمان',
            'amount'      => 20000,
            'quantity'    => 2,
        ]);
        self::assertSame(201, $res->get_status(), sprintf('POST charges doctor: %s', $this->ctx($res)));
        self::assertSame($before_count + 1, $this->chargeCount($world['visit']), sprintf('POST charges doctor must insert one charge row: %s', $this->ctx($res)));
        self::assertSame([20000], $this->chargeUnitAmounts($world['visit']), sprintf('POST charges doctor must store the submitted amount: %s', $this->ctx($res)));
    }

    public function test_post_charges_manager_denied(): void
    {
        $world = $this->world();
        $this->assertChargesDenied($this->actor('manager', $world), 'POST charges manager', $world);
    }

    public function test_post_charges_patient_denied(): void
    {
        $world = $this->world();
        $this->assertChargesDenied($this->actor('patient', $world), 'POST charges patient', $world);
    }

    public function test_post_charges_no_member_denied(): void
    {
        $world = $this->world();
        $this->assertChargesDenied($this->actor('no_member', $world), 'POST charges no_member', $world);
    }

    public function test_post_charges_anonymous_denied(): void
    {
        $world = $this->world();
        $this->assertChargesDenied($this->actor('anonymous', $world), 'POST charges anonymous', $world);
    }

    /**
     * @param array<string, mixed> $actor
     * @param array<string, int>   $world
     */
    private function assertChargesDenied(array $actor, string $label, array $world): void
    {
        $userId = (int) $actor['id'];
        $this->assertActorFixture($userId, (string) $actor['role'], (bool) $actor['member'], (int) $world['clinic'], $label);
        $this->assertVisitFixture($world, $label);
        $this->seedCharge($world);
        $before_count = $this->chargeCount($world['visit']);
        $before_rows  = $this->chargeUnitAmounts($world['visit']);
        self::assertSame(1, $before_count, $label . ': the seeded charge row must exist');
        $res = $this->dispatch('POST', sprintf(self::ROUTE_VISIT_CHARGES, $world['visit']), $userId, (int) $world['clinic'], [
            'description' => 'قلم ردشده',
            'amount'      => 77000,
            'quantity'    => 3,
        ]);
        $this->assertDeniedUniform403($res, $label);
        self::assertSame($before_count, $this->chargeCount($world['visit']), sprintf('%s: the charge row count changed: %s', $label, $this->ctx($res)));
        self::assertSame($before_rows, $this->chargeUnitAmounts($world['visit']), sprintf('%s: the charge rows changed: %s', $label, $this->ctx($res)));
    }
}
