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
 * Scope: role cells for the three VisitPricing POST routes, the charge edit
 * and charge delete routes, the pricing GET routes, and the two finance
 * billing / auto-issuance routes the pricing dialog consumes.
 *
 * Cells dispatch through rest_do_request and read the stored rows behind them.
 * They are not wire-byte HTTP tests.
 *
 * The secretary and accountant rows of the 3 x 7 grid are not asserted here:
 * B1 authorizes a staff writer per (clinician, Location) assignment, and this
 * world holds no assignment, so those cells carry no positive expectation.
 * Their allowed and denied cells live in VisitPricingStaffFeeTest.
 *
 * The patient rows of the two finance routes are also left out: those routes
 * read the trusted scope (:1578-1581) before the capability loop (:1583-1587)
 * and, for an actor that is not staff, answer CLINIC_SCOPE_REQUIRED instead of
 * this envelope (src/Rest/FinancePortalController.php:1578-1587).
 */
final class VisitPricingWriteRoleMatrixTest extends WP_UnitTestCase
{
    use IranV1Fixture;

    private const ROUTE_DEFAULT_FEE   = '/clinic/v1/staff/portal/pricing/default-fee';
    private const ROUTE_CONSULT_FEE   = '/clinic/v1/staff/portal/pricing/visits/%d/consultation-fee';
    private const ROUTE_VISIT_CHARGES = '/clinic/v1/staff/portal/pricing/visits/%d/charges';
    private const ROUTE_PRICING_CONTEXT = '/clinic/v1/staff/portal/pricing/context';
    private const ROUTE_PRICING_VISITS  = '/clinic/v1/staff/portal/pricing/visits';
    private const ROUTE_PRICING_BILLING = '/clinic/v1/staff/portal/pricing/visits/%d/billing';
    private const ROUTE_PRICING_CHARGE  = '/clinic/v1/staff/portal/pricing/visits/%d/charges/%d';
    private const ROUTE_FINANCE_BILLING = '/clinic/v1/staff/portal/finance/visits/%d/billing';
    private const ROUTE_FINANCE_AUTO    = '/clinic/v1/staff/portal/finance/visits/%d/invoice/auto';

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

    // ================= Pricing read/write role cells =================

    /**
     * One Clinic with an active membership per staff role, a patient user
     * without a membership, and one draft Visit owned by the doctor clinician.
     *
     * @return array<string, int>
     */
    private function roleWorld(): array
    {
        $org        = $this->iv1_org('vrr');
        $clinic     = $this->iv1_clinic($org);
        $location   = $this->iv1_location($clinic);
        $doctor     = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'vrr_doc');
        $secretary  = $this->iv1_user(RolesAndCapabilities::ROLE_SECRETARY, 'vrr_sec');
        $accountant = $this->iv1_user(RolesAndCapabilities::ROLE_ACCOUNTANT, 'vrr_acc');
        $manager    = $this->iv1_user(RolesAndCapabilities::ROLE_MANAGER, 'vrr_mgr');
        $patient    = $this->iv1_user(RolesAndCapabilities::ROLE_PATIENT, 'vrr_pat');
        $this->iv1_membership($doctor, $clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $this->iv1_membership($secretary, $clinic, RolesAndCapabilities::ROLE_SECRETARY);
        $this->iv1_membership($accountant, $clinic, RolesAndCapabilities::ROLE_ACCOUNTANT);
        $this->iv1_membership($manager, $clinic, RolesAndCapabilities::ROLE_MANAGER);
        $clinician  = $this->iv1_clinician($clinic, $doctor, 'پزشک نقش‌ها');
        $patient_id = $this->iv1_patient($clinic, 'بیمار نقش‌ها');
        $visit      = $this->iv1_visit($clinic, $location, $patient_id, $clinician);

        return [
            'clinic'     => $clinic,
            'location'   => $location,
            'doctor'     => $doctor,
            'secretary'  => $secretary,
            'accountant' => $accountant,
            'manager'    => $manager,
            'patient'    => $patient,
            'clinician'  => $clinician,
            'visit'      => $visit,
        ];
    }

    /**
     * A separate Org/Clinic world whose Visit must stay unreadable from the
     * first Clinic.
     *
     * @return array<string, int>
     */
    private function foreignWorld(): array
    {
        $org      = $this->iv1_org('vrr-b');
        $clinic   = $this->iv1_clinic($org);
        $location = $this->iv1_location($clinic, 'محل دیگر');
        $doctor   = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'vrrb_doc');
        $this->iv1_membership($doctor, $clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $clinician  = $this->iv1_clinician($clinic, $doctor, 'پزشک دیگر');
        $patient_id = $this->iv1_patient($clinic, 'بیمار دیگر');
        $visit      = $this->iv1_visit($clinic, $location, $patient_id, $clinician);

        return [
            'clinic'    => $clinic,
            'location'  => $location,
            'doctor'    => $doctor,
            'clinician' => $clinician,
            'visit'     => $visit,
        ];
    }

    /**
     * @param array<string, int> $world
     */
    private function assertDoctorFixture(array $world, string $label): void
    {
        $this->assertActorFixture(
            $world['doctor'],
            RolesAndCapabilities::ROLE_DOCTOR,
            true,
            $world['clinic'],
            $label
        );
        $this->assertClinicianFixture($world, $label);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(WP_REST_Response $res): array
    {
        $data  = $res->get_data();
        $inner = is_array($data) ? ($data['data'] ?? null) : null;

        return is_array($inner) ? $inner : [];
    }

    /**
     * Finance routes resolve the operational Location from the request header.
     *
     * @param array<string, int> $world
     * @return WP_REST_Response
     */
    private function dispatchFinance(string $method, string $route, int $userId, array $world, array $body = []): WP_REST_Response
    {
        wp_set_current_user($userId);
        $request = new WP_REST_Request($method, $route);
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        $request->set_header('X-CPMS-Clinic-Id', (string) $world['clinic']);
        $request->set_header('X-CPMS-Location-Id', (string) $world['location']);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }
        $response = rest_do_request($request);
        self::assertInstanceOf(WP_REST_Response::class, $response);

        return $response;
    }

    private function seedDraftCharge(array $world, int $amount): int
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
                    'description'           => 'قلم نقش‌ها',
                    'unit_amount'           => $amount,
                    'quantity'              => 1,
                    'created_by_wp_user_id' => $world['doctor'],
                    'created_at'            => $now,
                    'updated_at'            => $now,
                ]
            ),
            'Fixture: the seeded draft charge must insert'
        );

        return (int) $wpdb->insert_id;
    }

    private function seedSnapshotFee(array $world, int $fee): void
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
                    'set_by_wp_user_id' => 0,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]
            ),
            'Fixture: the seeded check-in snapshot must insert'
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function chargeRowById(int $chargeId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, visit_id, description, unit_amount, quantity, removed_at,'
                . ' invoiced_invoice_id FROM ' . $wpdb->prefix . 'cpms_visit_charge_items'
                . ' WHERE id = %d',
                $chargeId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function visitRowById(int $visitId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, clinic_id, clinician_id, location_id, status, active, visit_date,'
                . ' updated_at FROM ' . $wpdb->prefix . 'cpms_visits WHERE id = %d',
                $visitId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function invoiceRowForVisit(int $visitId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, visit_id, status, total FROM ' . $wpdb->prefix . 'cpms_invoices'
                . ' WHERE visit_id = %d AND status <> %s',
                $visitId,
                'voided'
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @return array{visit: array<string, mixed>|null, charge: array<string, mixed>|null}
     */
    private function rowSnapshot(int $visitId, int $chargeId): array
    {
        return [
            'visit'  => $this->visitRowById($visitId),
            'charge' => $this->chargeRowById($chargeId),
        ];
    }

    /**
     * @param array{visit: array<string, mixed>|null, charge: array<string, mixed>|null} $before
     */
    private function assertRowsUnchanged(array $before, int $visitId, int $chargeId, string $label, WP_REST_Response $res): void
    {
        self::assertSame(
            $before['visit'],
            $this->visitRowById($visitId),
            sprintf('%s: the seeded Visit row changed: %s', $label, $this->ctx($res))
        );
        self::assertSame(
            $before['charge'],
            $this->chargeRowById($chargeId),
            sprintf('%s: the seeded charge row changed: %s', $label, $this->ctx($res))
        );
    }

    // --- GET /clinic/v1/staff/portal/pricing/context (3 cells) ---

    /**
     * Reached guard: allowed path — cpms_invoice_read passes (VisitPricingController.php:28 via
     * RestBase.php:247-250) and VisitPricingService::own_clinician() resolves the clinician row.
     * Fails without: the cpms_invoice_read element of READ_CAPS (:28) or the active clinician row;
     * either removal turns this 200 into a denial.
     */
    public function test_get_pricing_context_doctor_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertDoctorFixture($world, 'GET pricing context doctor');
        $this->seedDefaultFee($world, 210000);

        $res = $this->dispatch('GET', self::ROUTE_PRICING_CONTEXT, $world['doctor'], $world['clinic']);
        self::assertSame(200, $res->get_status(), sprintf('GET pricing context doctor: %s', $this->ctx($res)));
        $body = $this->payload($res);
        self::assertSame($world['clinic'], $body['clinic_id'] ?? null, sprintf('GET pricing context doctor: %s', $this->ctx($res)));
        self::assertSame($world['clinician'], $body['clinician_id'] ?? null, sprintf('GET pricing context doctor: %s', $this->ctx($res)));
        self::assertSame(210000, $body['default_fee'] ?? null, sprintf('GET pricing context doctor: %s', $this->ctx($res)));
        self::assertSame('IRR', $body['currency'] ?? null, sprintf('GET pricing context doctor: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: the PRICE_READ_CAPS permission_callback on this route — the manager preset holds
     * cpms_invoice_read but no cpms_invoice_create (CPMS-20261224-151), so the uniform role deny answers.
     * Fails without: the INVOICE_CREATE element of PRICE_READ_CAPS; removal alone reopens the
     * pricing context read for a read-only manager.
     */
    public function test_get_pricing_context_manager_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['manager'], RolesAndCapabilities::ROLE_MANAGER, true, $world['clinic'], 'GET pricing context manager');
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('GET', self::ROUTE_PRICING_CONTEXT, $world['manager'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'GET pricing context manager');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'GET pricing context manager', $res);
    }

    /**
     * Reached guard: the missing trusted scope, not the invoice capability — RestClinicContext.php:335-337
     * skips binding for a non-staff actor, so RestBase.php:239-242 answers the uniform 403 before :247-250.
     * Fails without: the scope-missing catch at RestBase.php:239-242. Removing a capability alone is hidden
     * by that earlier guard: this cell reads «non-staff patient is refused here», not «the capability denies the patient».
     */
    public function test_get_pricing_context_patient_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['patient'], RolesAndCapabilities::ROLE_PATIENT, false, $world['clinic'], 'GET pricing context patient');
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('GET', self::ROUTE_PRICING_CONTEXT, $world['patient'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'GET pricing context patient');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'GET pricing context patient', $res);
    }

    // --- GET /clinic/v1/staff/portal/pricing/visits (3 cells) ---

    /**
     * Reached guard: allowed path — cpms_invoice_read passes and VisitPricingRepository::visits_for_doctor()
     * filters by clinician and operational date (:194-217).
     * Fails without: the clinician or date filter at :194-217. Role-positive control only: no Visit of another
     * clinician is seeded, so this cell does not prove list isolation.
     */
    public function test_get_pricing_visits_doctor_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertDoctorFixture($world, 'GET pricing visits doctor');

        $res = $this->dispatch('GET', self::ROUTE_PRICING_VISITS, $world['doctor'], $world['clinic']);
        self::assertSame(200, $res->get_status(), sprintf('GET pricing visits doctor: %s', $this->ctx($res)));
        $body  = $this->payload($res);
        $visit = $this->visitRowById($world['visit']);
        self::assertIsArray($visit, 'Fixture: the seeded Visit must be readable');
        self::assertSame($world['clinician'], $body['clinician_id'] ?? null, sprintf('GET pricing visits doctor: %s', $this->ctx($res)));
        self::assertSame((string) $visit['visit_date'], $body['date'] ?? null, sprintf('GET pricing visits doctor: %s', $this->ctx($res)));
        $ids = array_map(static fn (array $row): int => (int) ($row['visit_id'] ?? 0), (array) ($body['visits'] ?? []));
        self::assertContains($world['visit'], $ids, sprintf('GET pricing visits doctor: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: the PRICE_READ_CAPS permission_callback on this route — the manager preset holds
     * cpms_invoice_read but no cpms_invoice_create (CPMS-20261224-151), so the uniform role deny answers.
     * Fails without: the INVOICE_CREATE element of PRICE_READ_CAPS; removal alone reopens the
     * pricing visits read for a read-only manager.
     */
    public function test_get_pricing_visits_manager_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['manager'], RolesAndCapabilities::ROLE_MANAGER, true, $world['clinic'], 'GET pricing visits manager');
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('GET', self::ROUTE_PRICING_VISITS, $world['manager'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'GET pricing visits manager');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'GET pricing visits manager', $res);
    }

    /**
     * Reached guard: the missing trusted scope at RestBase.php:239-242 (binding skipped at
     * RestClinicContext.php:335-337), reached before the capability list is read.
     * Fails without: the scope-missing catch; the capability deny that follows answers a service envelope,
     * so removing a capability alone is hidden by the earlier scope guard.
     */
    public function test_get_pricing_visits_patient_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['patient'], RolesAndCapabilities::ROLE_PATIENT, false, $world['clinic'], 'GET pricing visits patient');
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('GET', self::ROUTE_PRICING_VISITS, $world['patient'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'GET pricing visits patient');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'GET pricing visits patient', $res);
    }

    // --- GET .../pricing/visits/{id}/billing (5 cells) ---

    /**
     * Reached guard: allowed path — cpms_invoice_read passes (VisitPricingController.php:85) and
     * VisitPricingService::billing_for_visit() projects the seeded snapshot (:167-189, :813-818); this read has no clinician gate.
     * Fails without: the snapshot projection at :813-818 or the cpms_invoice_read element at :85.
     */
    public function test_get_pricing_billing_doctor_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertDoctorFixture($world, 'GET pricing billing doctor');
        $this->seedSnapshotFee($world, 300000);

        $res = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, $world['visit']), $world['doctor'], $world['clinic']);
        self::assertSame(200, $res->get_status(), sprintf('GET pricing billing doctor: %s', $this->ctx($res)));
        $body = $this->payload($res);
        self::assertSame($world['visit'], $body['visit_id'] ?? null, sprintf('GET pricing billing doctor: %s', $this->ctx($res)));
        self::assertSame(300000, $body['snapshot_fee'] ?? null, sprintf('GET pricing billing doctor: %s', $this->ctx($res)));
        self::assertSame(300000, $body['effective_fee'] ?? null, sprintf('GET pricing billing doctor: %s', $this->ctx($res)));
        self::assertSame('checkin_snapshot', $body['fee_source'] ?? null, sprintf('GET pricing billing doctor: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: allowed path — the secretary preset holds cpms_invoice_read (RolesAndCapabilities.php:128)
     * and VisitPricingService::context_for() accepts the active membership (:663-673).
     * Fails without: cpms_invoice_read in SECRETARY_CAPS or the active membership; either removal turns this 200 into a denial.
     */
    public function test_get_pricing_billing_secretary_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['secretary'], RolesAndCapabilities::ROLE_SECRETARY, true, $world['clinic'], 'GET pricing billing secretary');
        $this->seedSnapshotFee($world, 300000);

        $res = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, $world['visit']), $world['secretary'], $world['clinic']);
        self::assertSame(200, $res->get_status(), sprintf('GET pricing billing secretary: %s', $this->ctx($res)));
        $body = $this->payload($res);
        self::assertSame($world['visit'], $body['visit_id'] ?? null, sprintf('GET pricing billing secretary: %s', $this->ctx($res)));
        self::assertSame(300000, $body['effective_fee'] ?? null, sprintf('GET pricing billing secretary: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: allowed path — the accountant preset holds cpms_invoice_read (RolesAndCapabilities.php:161)
     * and VisitPricingService::context_for() accepts the active membership (:663-673).
     * Fails without: cpms_invoice_read in ACCOUNTANT_CAPS or the active membership; the read path has no
     * clinician gate, so those two guard this 200.
     */
    public function test_get_pricing_billing_accountant_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['accountant'], RolesAndCapabilities::ROLE_ACCOUNTANT, true, $world['clinic'], 'GET pricing billing accountant');
        $this->seedSnapshotFee($world, 300000);

        $res = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, $world['visit']), $world['accountant'], $world['clinic']);
        self::assertSame(200, $res->get_status(), sprintf('GET pricing billing accountant: %s', $this->ctx($res)));
        $body = $this->payload($res);
        self::assertSame($world['visit'], $body['visit_id'] ?? null, sprintf('GET pricing billing accountant: %s', $this->ctx($res)));
        self::assertSame(300000, $body['snapshot_fee'] ?? null, sprintf('GET pricing billing accountant: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: the PRICE_READ_CAPS permission_callback on this route — the manager preset holds
     * cpms_invoice_read but no cpms_invoice_create (CPMS-20261224-151), so the uniform role deny answers.
     * Fails without: the INVOICE_CREATE element of PRICE_READ_CAPS; removal alone reopens the
     * itemized billing read for a read-only manager, and the service answers a 200 projection.
     */
    public function test_get_pricing_billing_manager_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['manager'], RolesAndCapabilities::ROLE_MANAGER, true, $world['clinic'], 'GET pricing billing manager');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, $world['visit']), $world['manager'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'GET pricing billing manager');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'GET pricing billing manager', $res);
    }

    /**
     * Reached guard: the missing trusted scope at RestBase.php:239-242 (RestClinicContext.php:335-337 skips
     * binding for a non-staff actor), reached before the capability check at :247-250.
     * Fails without: the scope-missing catch; the capability deny that follows answers a service envelope, so
     * removing a capability alone is hidden by the earlier scope guard.
     */
    public function test_get_pricing_billing_patient_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['patient'], RolesAndCapabilities::ROLE_PATIENT, false, $world['clinic'], 'GET pricing billing patient');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, $world['visit']), $world['patient'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'GET pricing billing patient');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'GET pricing billing patient', $res);
    }

    // --- PUT .../pricing/visits/{id}/charges/{charge} (3 cells) ---

    /**
     * Reached guard: allowed path — WRITE_CAPS passes (VisitPricingController.php:29) and
     * VisitPricingService::update_charge() writes the row after own_clinician() and the ownership/draft checks.
     * Fails without: the unit_amount persistence at :348-357 or the cpms_invoice_create element of WRITE_CAPS.
     */
    public function test_put_pricing_charge_doctor_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertDoctorFixture($world, 'PUT pricing charge doctor');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);

        $res = $this->dispatch('PUT', sprintf(self::ROUTE_PRICING_CHARGE, $world['visit'], $charge_id), $world['doctor'], $world['clinic'], [
            'amount' => 12000,
        ]);
        self::assertSame(200, $res->get_status(), sprintf('PUT pricing charge doctor: %s', $this->ctx($res)));
        $body   = $this->payload($res);
        $charge = $this->chargeRowById($charge_id);
        self::assertIsArray($charge, sprintf('PUT pricing charge doctor: %s', $this->ctx($res)));
        self::assertSame(12000, (int) $charge['unit_amount'], sprintf('PUT pricing charge doctor: %s', $this->ctx($res)));
        self::assertSame($charge_id, (int) ($body['charges'][0]['id'] ?? 0), sprintf('PUT pricing charge doctor: %s', $this->ctx($res)));
        self::assertSame(12000, (int) ($body['charges'][0]['unit_amount'] ?? 0), sprintf('PUT pricing charge doctor: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: the cpms_invoice_read deny at RestBase.php:247-250, reached before cpms_invoice_create
     * because WRITE_CAPS lists read first (VisitPricingController.php:29).
     * Fails without: the read element of WRITE_CAPS. Granting only cpms_invoice_create still stops at the read
     * check, so this is a combined boundary and a one-capability mutation alone is hidden by the other element.
     */
    public function test_put_pricing_charge_manager_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['manager'], RolesAndCapabilities::ROLE_MANAGER, true, $world['clinic'], 'PUT pricing charge manager');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('PUT', sprintf(self::ROUTE_PRICING_CHARGE, $world['visit'], $charge_id), $world['manager'], $world['clinic'], [
            'amount' => 12000,
        ]);
        $this->assertDeniedUniform403($res, 'PUT pricing charge manager');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'PUT pricing charge manager', $res);
    }

    /**
     * Reached guard: the missing trusted scope at RestBase.php:239-242 (RestClinicContext.php:335-337), reached
     * before the write permission list is evaluated.
     * Fails without: the scope-missing catch; the read and create checks behind it would answer a service
     * envelope, so removing a capability alone is hidden by the earlier scope guard.
     */
    public function test_put_pricing_charge_patient_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['patient'], RolesAndCapabilities::ROLE_PATIENT, false, $world['clinic'], 'PUT pricing charge patient');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('PUT', sprintf(self::ROUTE_PRICING_CHARGE, $world['visit'], $charge_id), $world['patient'], $world['clinic'], [
            'amount' => 12000,
        ]);
        $this->assertDeniedUniform403($res, 'PUT pricing charge patient');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'PUT pricing charge patient', $res);
    }

    // --- DELETE .../pricing/visits/{id}/charges/{charge} (3 cells) ---

    /**
     * Reached guard: allowed path — WRITE_CAPS passes (:29) and VisitPricingService::remove_charge() stamps
     * removed_at after the same ownership/draft checks (:391-403).
     * Fails without: the soft-delete stamp at :400-407 or the cpms_invoice_create element of WRITE_CAPS.
     */
    public function test_delete_pricing_charge_doctor_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertDoctorFixture($world, 'DELETE pricing charge doctor');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);

        $res = $this->dispatch('DELETE', sprintf(self::ROUTE_PRICING_CHARGE, $world['visit'], $charge_id), $world['doctor'], $world['clinic']);
        self::assertSame(200, $res->get_status(), sprintf('DELETE pricing charge doctor: %s', $this->ctx($res)));
        $body   = $this->payload($res);
        $charge = $this->chargeRowById($charge_id);
        self::assertIsArray($charge, sprintf('DELETE pricing charge doctor: %s', $this->ctx($res)));
        self::assertNotNull($charge['removed_at'], sprintf('DELETE pricing charge doctor: %s', $this->ctx($res)));
        self::assertSame(9000, (int) $charge['unit_amount'], sprintf('DELETE pricing charge doctor: %s', $this->ctx($res)));
        self::assertSame([], (array) ($body['charges'] ?? null), sprintf('DELETE pricing charge doctor: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: the cpms_invoice_read deny at RestBase.php:247-250, reached before cpms_invoice_create
     * (WRITE_CAPS order, VisitPricingController.php:29).
     * Fails without: the read element of WRITE_CAPS; granting only create still stops at the read check, so the
     * two elements together are the boundary this cell pins.
     */
    public function test_delete_pricing_charge_manager_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['manager'], RolesAndCapabilities::ROLE_MANAGER, true, $world['clinic'], 'DELETE pricing charge manager');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('DELETE', sprintf(self::ROUTE_PRICING_CHARGE, $world['visit'], $charge_id), $world['manager'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'DELETE pricing charge manager');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'DELETE pricing charge manager', $res);
    }

    /**
     * Reached guard: the missing trusted scope at RestBase.php:239-242 (RestClinicContext.php:335-337), reached
     * before the write permission list is evaluated.
     * Fails without: the scope-missing catch; the read and create checks behind it answer a service envelope, so
     * removing a capability alone is hidden by the earlier scope guard.
     */
    public function test_delete_pricing_charge_patient_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['patient'], RolesAndCapabilities::ROLE_PATIENT, false, $world['clinic'], 'DELETE pricing charge patient');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatch('DELETE', sprintf(self::ROUTE_PRICING_CHARGE, $world['visit'], $charge_id), $world['patient'], $world['clinic']);
        $this->assertDeniedUniform403($res, 'DELETE pricing charge patient');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'DELETE pricing charge patient', $res);
    }

    // --- Cross-Clinic Visit selector on the pricing billing read (1 cell) ---

    /**
     * Reached guard: allowed path for the own-Visit control; the foreign and absent ids both reach the clinic
     * comparison at VisitPricingService.php:172-175 and answer 404 at :174.
     * Fails without: the clinic mismatch branch at :173-174. The absent-id parity half still holds then, so the
     * foreign half is the assertion that fails.
     */
    public function test_get_pricing_billing_foreign_clinic_visit_parity(): void
    {
        $world   = $this->roleWorld();
        $foreign = $this->foreignWorld();
        $this->assertDoctorFixture($world, 'GET pricing billing foreign clinic');
        $this->seedSnapshotFee($world, 300000);
        self::assertNotSame($world['clinic'], $foreign['clinic'], 'Fixture: the foreign Visit must sit in another Clinic');

        $absent      = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, 987654321), $world['doctor'], $world['clinic']);
        $other       = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, $foreign['visit']), $world['doctor'], $world['clinic']);
        $absent_data = is_array($absent->get_data()) ? $absent->get_data() : [];
        $other_data  = is_array($other->get_data()) ? $other->get_data() : [];
        self::assertSame(404, $absent->get_status(), sprintf('GET pricing billing absent id: %s', $this->ctx($absent)));
        self::assertSame(404, $other->get_status(), sprintf('GET pricing billing foreign Visit: %s', $this->ctx($other)));
        self::assertSame('CLINIC_NOT_FOUND', (string) ($absent_data['code'] ?? ''), sprintf('GET pricing billing absent id: %s', $this->ctx($absent)));
        self::assertSame('CLINIC_NOT_FOUND', (string) ($other_data['code'] ?? ''), sprintf('GET pricing billing foreign Visit: %s', $this->ctx($other)));
        self::assertSame(wp_json_encode($absent_data), wp_json_encode($other_data), 'the foreign Visit answer must match the absent id answer byte for byte');
        self::assertArrayNotHasKey('effective_fee', $this->payload($other), 'a refused billing read must carry no billing data');

        $own = $this->dispatch('GET', sprintf(self::ROUTE_PRICING_BILLING, $world['visit']), $world['doctor'], $world['clinic']);
        self::assertSame(200, $own->get_status(), sprintf('control: own Visit billing must stay readable: %s', $this->ctx($own)));
        self::assertSame($world['visit'], $this->payload($own)['visit_id'] ?? null, sprintf('control: own Visit billing: %s', $this->ctx($own)));
    }

    // --- GET /clinic/v1/staff/portal/finance/visits/{id}/billing (3 cells) ---

    /**
     * Reached guard: allowed path — READ_CAPS [cpms_finance_read, cpms_invoice_read] pass at
     * FinancePortalController.php:1583-1587, then billing_visit_in_current_location() (:1015-1042) and billing_for_visit() (:965-979).
     * Fails without: either read capability in DOCTOR_CAPS (RolesAndCapabilities.php:149-151); the loop denies at
     * the first missing one, so one capability alone is hidden.
     */
    public function test_get_finance_billing_doctor_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertDoctorFixture($world, 'GET finance billing doctor');
        $this->seedSnapshotFee($world, 300000);

        $res = $this->dispatchFinance('GET', sprintf(self::ROUTE_FINANCE_BILLING, $world['visit']), $world['doctor'], $world);
        self::assertSame(200, $res->get_status(), sprintf('GET finance billing doctor: %s', $this->ctx($res)));
        $body = $this->payload($res);
        self::assertSame($world['visit'], $body['visit_id'] ?? null, sprintf('GET finance billing doctor: %s', $this->ctx($res)));
        self::assertSame($world['location'], $body['location_id'] ?? null, sprintf('GET finance billing doctor: %s', $this->ctx($res)));
        self::assertSame(300000, $body['snapshot_fee'] ?? null, sprintf('GET finance billing doctor: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: allowed path — the accountant preset holds both read capabilities
     * (RolesAndCapabilities.php:161-163) and the loop at FinancePortalController.php:1583-1587 passes.
     * Fails without: cpms_finance_read or cpms_invoice_read in ACCOUNTANT_CAPS; the loop stops at the missing one.
     */
    public function test_get_finance_billing_accountant_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['accountant'], RolesAndCapabilities::ROLE_ACCOUNTANT, true, $world['clinic'], 'GET finance billing accountant');
        $this->seedSnapshotFee($world, 300000);

        $res = $this->dispatchFinance('GET', sprintf(self::ROUTE_FINANCE_BILLING, $world['visit']), $world['accountant'], $world);
        self::assertSame(200, $res->get_status(), sprintf('GET finance billing accountant: %s', $this->ctx($res)));
        $body = $this->payload($res);
        self::assertSame($world['visit'], $body['visit_id'] ?? null, sprintf('GET finance billing accountant: %s', $this->ctx($res)));
        self::assertSame(300000, $body['effective_fee'] ?? null, sprintf('GET finance billing accountant: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: the BILLING_CAPS loop in FinancePortalController::permission() denies at
     * cpms_invoice_create; the manager preset holds cpms_finance_read and cpms_invoice_read but no
     * cpms_invoice_create (CPMS-20261224-151).
     * Fails without: the INVOICE_CREATE element of BILLING_CAPS; removal alone reopens the
     * itemized billing read for a read-only manager, and the service answers a 200 projection.
     */
    public function test_get_finance_billing_manager_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['manager'], RolesAndCapabilities::ROLE_MANAGER, true, $world['clinic'], 'GET finance billing manager');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 9000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatchFinance('GET', sprintf(self::ROUTE_FINANCE_BILLING, $world['visit']), $world['manager'], $world);
        $this->assertDeniedUniform403($res, 'GET finance billing manager');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'GET finance billing manager', $res);
    }

    // --- POST .../finance/visits/{id}/invoice/auto (3 cells) ---

    /**
     * Reached guard: allowed path — cpms_invoice_create passes in the controller (FinancePortalController.php:76,
     * :1583-1587) and the service repeats it in FinanceService::issue_invoice_from_pricing() (:481-484).
     * Fails without: the pricing item build at VisitPricingService.php:438-498 or the cpms_invoice_create element
     * in the controller; the service re-check is the second guard for the same request.
     */
    public function test_post_finance_auto_invoice_doctor_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertDoctorFixture($world, 'POST finance auto doctor');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 50000);
        self::assertNull($this->invoiceRowForVisit($world['visit']), 'Fixture: the Visit must start without an invoice');

        $res = $this->dispatchFinance('POST', sprintf(self::ROUTE_FINANCE_AUTO, $world['visit']), $world['doctor'], $world);
        self::assertSame(201, $res->get_status(), sprintf('POST finance auto doctor: %s', $this->ctx($res)));
        $body    = $this->payload($res);
        $invoice = $this->invoiceRowForVisit($world['visit']);
        self::assertIsArray($invoice, sprintf('POST finance auto doctor: %s', $this->ctx($res)));
        self::assertSame((int) $invoice['id'], (int) ($body['id'] ?? 0), sprintf('POST finance auto doctor: %s', $this->ctx($res)));
        self::assertSame(350000.0, (float) ($body['total'] ?? -1), sprintf('POST finance auto doctor: %s', $this->ctx($res)));
        self::assertSame('open', (string) $invoice['status'], sprintf('POST finance auto doctor: %s', $this->ctx($res)));
        $charge = $this->chargeRowById($charge_id);
        self::assertIsArray($charge, sprintf('POST finance auto doctor: %s', $this->ctx($res)));
        self::assertSame((int) $invoice['id'], (int) $charge['invoiced_invoice_id'], sprintf('POST finance auto doctor: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: allowed path — the accountant preset holds cpms_invoice_create (RolesAndCapabilities.php:161)
     * and the service re-check at FinanceService.php:482-484 passes with the same membership.
     * Fails without: cpms_invoice_create in ACCOUNTANT_CAPS; the service re-check is the second guard, so a
     * controller-only change is hidden.
     */
    public function test_post_finance_auto_invoice_accountant_allowed(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['accountant'], RolesAndCapabilities::ROLE_ACCOUNTANT, true, $world['clinic'], 'POST finance auto accountant');
        $this->seedSnapshotFee($world, 300000);
        $this->seedDraftCharge($world, 50000);

        $res = $this->dispatchFinance('POST', sprintf(self::ROUTE_FINANCE_AUTO, $world['visit']), $world['accountant'], $world);
        self::assertSame(201, $res->get_status(), sprintf('POST finance auto accountant: %s', $this->ctx($res)));
        $body    = $this->payload($res);
        $invoice = $this->invoiceRowForVisit($world['visit']);
        self::assertIsArray($invoice, sprintf('POST finance auto accountant: %s', $this->ctx($res)));
        self::assertSame((int) $invoice['id'], (int) ($body['id'] ?? 0), sprintf('POST finance auto accountant: %s', $this->ctx($res)));
        self::assertSame(350000.0, (float) ($invoice['total'] ?? -1), sprintf('POST finance auto accountant: %s', $this->ctx($res)));
    }

    /**
     * Reached guard: the cpms_invoice_create deny at FinancePortalController.php:1583-1587; the service repeats
     * the same capability at FinanceService.php:482-484, so this is a combined boundary.
     * Fails without: the write list at FinancePortalController.php:76 or the manager preset gap; a controller-only
     * removal is hidden by the service re-check.
     */
    public function test_post_finance_auto_invoice_manager_denied(): void
    {
        $world = $this->roleWorld();
        $this->assertActorFixture($world['manager'], RolesAndCapabilities::ROLE_MANAGER, true, $world['clinic'], 'POST finance auto manager');
        $this->seedSnapshotFee($world, 300000);
        $charge_id = $this->seedDraftCharge($world, 50000);
        $before    = $this->rowSnapshot($world['visit'], $charge_id);

        $res = $this->dispatchFinance('POST', sprintf(self::ROUTE_FINANCE_AUTO, $world['visit']), $world['manager'], $world);
        $this->assertDeniedUniform403($res, 'POST finance auto manager');
        $this->assertRowsUnchanged($before, $world['visit'], $charge_id, 'POST finance auto manager', $res);
        self::assertNull($this->invoiceRowForVisit($world['visit']), sprintf('POST finance auto manager: an invoice appeared: %s', $this->ctx($res)));
    }
}
