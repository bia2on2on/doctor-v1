<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Finance\FinanceException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_REST_Response;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * B1 — doctor AND staff pricing permissions.
 *
 * The rule under test: a doctor stays bound to his own clinician row, while a
 * staff actor holding the Invoice read and write caps may price the clinicians
 * that are eligible for him at a Location he may use. Eligibility is the shared
 * (clinician, Location) assignment rule the reception surface already reads.
 *
 * Cells reach the real service and the real routes; stored rows and the single
 * denial envelope are asserted, not the wire bytes.
 */
final class VisitPricingStaffFeeTest extends WP_UnitTestCase
{
    use IranV1Fixture;

    private const NS             = '/clinic/v1';
    private const DEFAULT_FEE    = self::NS . '/staff/portal/pricing/default-fee';
    private const CONTEXT        = self::NS . '/staff/portal/pricing/context';
    private const VISITS         = self::NS . '/staff/portal/pricing/visits';
    private const CHARGE_ROUTE   = self::NS . '/staff/portal/pricing/visits/%d/charges';
    private const CHARGE_ITEM    = self::NS . '/staff/portal/pricing/visits/%d/charges/%d';
    private const CONSULT_ROUTE  = self::NS . '/staff/portal/pricing/visits/%d/consultation-fee';
    private const UNIFORM_BODY   = [
        'code'    => 'CLINIC_PERMISSION_DENIED',
        'message' => 'دسترسی ندارید',
        'data'    => [ 'status' => 403 ],
    ];

    private int $org = 0;
    private int $clinic = 0;
    private int $locA = 0;
    private int $locB = 0;
    private int $doctor = 0;
    private int $doctorB = 0;
    private int $secretary = 0;
    private int $secretaryMembership = 0;
    private int $clinicianA = 0;
    private int $clinicianFree = 0;
    private int $visitA = 0;
    private int $visitB = 0;
    private int $visitFree = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iv1_boot();

        $this->org    = $this->iv1_org('b1staff');
        $this->clinic = $this->iv1_clinic($this->org);
        $this->locA   = $this->iv1_location($this->clinic, 'محل الف');
        $this->locB   = $this->iv1_location($this->clinic, 'محل ب');

        $this->doctor = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'b1_doc');
        $this->doctorB = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'b1_doc_b');
        $this->secretary = $this->iv1_user(RolesAndCapabilities::ROLE_SECRETARY, 'b1_sec');
        $this->iv1_membership($this->doctor, $this->clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $this->iv1_membership($this->doctorB, $this->clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $this->secretaryMembership = $this->iv1_membership($this->secretary, $this->clinic, RolesAndCapabilities::ROLE_SECRETARY);

        $this->clinicianA    = $this->iv1_clinician($this->clinic, $this->doctor, 'پزشک الف');
        $this->clinicianFree = $this->iv1_clinician($this->clinic, $this->doctorB, 'پزشک بدون محل');

        // The shared eligibility rule reads cpms_clinician_locations, so the
        // world assigns doctor A at Location A only. Doctor B is left without an
        // assignment on purpose: that is the denied side of the cells below.
        App::membership_service()->assign_clinician_locations($this->clinicianA, [$this->locA], $this->locA);

        $patientA = $this->iv1_patient($this->clinic, 'بیمار الف');
        $patientB = $this->iv1_patient($this->clinic, 'بیمار ب');
        $this->visitA    = $this->iv1_visit($this->clinic, $this->locA, $patientA, $this->clinicianA);
        $this->visitB    = $this->iv1_visit($this->clinic, $this->locB, $patientB, $this->clinicianA);
        $this->visitFree = $this->iv1_visit($this->clinic, $this->locA, $patientA, $this->clinicianFree);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        $this->iv1_reset();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function call(callable $fn): array
    {
        return $this->iv1_scope($this->clinic, $fn);
    }

    private function assertPricingDenied(callable $fn, string $cell): void
    {
        try {
            $fn();
            self::fail($cell . ' — expected a pricing denial');
        } catch (FinanceException $exception) {
            self::assertSame('CLINIC_PERMISSION_DENIED', $exception->errorCode, $cell . ' — code');
            self::assertSame(403, $exception->httpStatus, $cell . ' — status');
            self::assertSame('doctor_required', (string) ( $exception->data['reason'] ?? '' ), $cell . ' — reason');
        }
    }

    private function assertScopeDenied(callable $fn, string $cell): void
    {
        try {
            $fn();
            self::fail($cell . ' — expected a scope denial');
        } catch (FinanceException $exception) {
            self::assertSame('CLINIC_PERMISSION_DENIED', $exception->errorCode, $cell . ' — code');
            self::assertSame(403, $exception->httpStatus, $cell . ' — status');
        }
    }

    private function assertUniformDenial(WP_REST_Response $response, string $cell): void
    {
        self::assertSame(403, $response->get_status(), $cell . ' — status');
        self::assertSame(
            (string) wp_json_encode(self::UNIFORM_BODY),
            (string) wp_json_encode($response->get_data()),
            $cell . ' — body'
        );
    }

    // ============ a) staff WITH an assignment may price that clinician ============

    public function testStaffWithAssignmentSetsTheDefaultFee(): void
    {
        wp_set_current_user($this->secretary);

        $set = $this->call(fn (): array => App::visit_pricing_service()->set_default_fee($this->secretary, $this->locA, 400000, $this->clinicianA));
        self::assertSame($this->clinicianA, (int) $set['clinician_id']);
        self::assertSame($this->locA, (int) $set['location_id']);
        self::assertSame(400000, (int) $set['default_fee']);
        self::assertNull($set['previous_fee']);

        $context = $this->call(fn (): array => App::visit_pricing_service()->context($this->secretary, $this->locA, $this->clinicianA));
        self::assertSame($this->clinicianA, (int) $context['clinician_id']);
        self::assertSame(400000, (int) $context['default_fee']);
        self::assertTrue($context['can_edit'] === false || $context['can_edit'] === true);

        $changed = $this->call(fn (): array => App::visit_pricing_service()->set_default_fee($this->secretary, $this->locA, 420000, $this->clinicianA));
        self::assertSame(420000, (int) $changed['default_fee']);
        self::assertSame(400000, (int) $changed['previous_fee']);
    }

    public function testStaffDefaultFeeThroughTheRouteAnswersTwoHundred(): void
    {
        wp_set_current_user($this->secretary);
        $response = $this->iv1_dispatch(
            'POST',
            self::DEFAULT_FEE,
            [],
            $this->iv1_headers($this->clinic),
            [ 'amount' => 320000, 'location_id' => $this->locA, 'clinician_id' => $this->clinicianA ]
        );

        self::assertSame(200, $response->get_status(), 'staff default fee — ' . $this->iv1_code($response));
        $data = $this->iv1_data($response);
        self::assertSame($this->clinicianA, (int) $data['clinician_id']);
        self::assertSame(320000, (int) $data['default_fee']);
    }

    // ============ b) staff WITHOUT an assignment stays denied ============

    public function testStaffCannotPriceAClinicianThatIsNotAssigned(): void
    {
        wp_set_current_user($this->secretary);
        $service = App::visit_pricing_service();

        $this->assertPricingDenied(
            fn () => $this->call(fn (): array => $service->set_default_fee($this->secretary, $this->locA, 500000, $this->clinicianFree)),
            'default fee for an unassigned clinician'
        );
        $this->assertPricingDenied(
            fn () => $this->call(fn (): array => $service->context($this->secretary, $this->locA, $this->clinicianFree)),
            'context of an unassigned clinician'
        );

        $response = $this->iv1_dispatch(
            'POST',
            self::DEFAULT_FEE,
            [],
            $this->iv1_headers($this->clinic),
            [ 'amount' => 500000, 'location_id' => $this->locA, 'clinician_id' => $this->clinicianFree ]
        );
        $this->assertUniformDenial($response, 'unassigned clinician route cell');
    }

    public function testStaffWhoseLocationSetHoldsNoAssignmentStaysDenied(): void
    {
        // The secretary may use Location B only, where nothing is assigned.
        $this->iv1_restrict_to_location($this->secretaryMembership, $this->locB);
        wp_set_current_user($this->secretary);
        $service = App::visit_pricing_service();

        $this->assertPricingDenied(
            fn () => $this->call(fn (): array => $service->set_default_fee($this->secretary, $this->locB, 300000, $this->clinicianA)),
            'default fee with an empty eligible set'
        );

        $response = $this->iv1_dispatch(
            'POST',
            self::DEFAULT_FEE,
            [],
            $this->iv1_headers($this->clinic, $this->locB),
            [ 'amount' => 300000, 'location_id' => $this->locB ]
        );
        $this->assertUniformDenial($response, 'empty eligible set route cell');
    }

    // ============ c) the location grant still narrows a staff write ============

    public function testStaffLocationGrantNarrowsThePricingTarget(): void
    {
        $this->iv1_restrict_to_location($this->secretaryMembership, $this->locA);
        wp_set_current_user($this->secretary);
        $service = App::visit_pricing_service();

        $inside = $this->call(fn (): array => $service->set_default_fee($this->secretary, $this->locA, 210000, $this->clinicianA));
        self::assertSame(210000, (int) $inside['default_fee']);

        $this->assertScopeDenied(
            fn () => $this->call(fn (): array => $service->set_default_fee($this->secretary, $this->locB, 220000, $this->clinicianA)),
            'default fee outside the location grant'
        );

        // A clinic-wide default stays with a clinic-scoped membership.
        $this->assertScopeDenied(
            fn () => $this->call(fn (): array => $service->set_default_fee($this->secretary, 0, 230000, $this->clinicianA)),
            'clinic-wide default fee from a location-scoped staff actor'
        );
    }

    // ============ d) per-visit writes for a staff actor ============

    public function testStaffWritesVisitPricingOnAnAssignedVisit(): void
    {
        wp_set_current_user($this->secretary);
        $service = App::visit_pricing_service();

        $override = $this->call(fn (): array => $service->set_visit_consultation_fee($this->secretary, $this->visitA, 150000));
        self::assertSame(150000, (int) $override['override_fee']);
        self::assertTrue($override['can_edit_pricing']);

        $withCharge = $this->call(fn (): array => $service->add_charge($this->secretary, $this->visitA, ['description' => 'پانسمان', 'amount' => 25000, 'quantity' => 2]));
        self::assertSame(1, count($withCharge['charges']));
        $chargeId = (int) $withCharge['charge_id'];

        $updated = $this->call(fn (): array => $service->update_charge($this->secretary, $this->visitA, $chargeId, ['amount' => 30000]));
        self::assertSame(60000, (int) $updated['charges_total']);

        $removed = $this->call(fn (): array => $service->remove_charge($this->secretary, $this->visitA, $chargeId));
        self::assertSame(0, count($removed['charges']));
    }

    public function testStaffRouteWritesOnAnAssignedVisit(): void
    {
        wp_set_current_user($this->secretary);
        $headers = $this->iv1_headers($this->clinic);

        $charge = $this->iv1_dispatch('POST', sprintf(self::CHARGE_ROUTE, $this->visitA), [], $headers, ['description' => 'تزریق', 'amount' => 15000]);
        self::assertSame(201, $charge->get_status(), 'staff charge create — ' . $this->iv1_code($charge));
        $chargeId = (int) ($this->iv1_data($charge)['charge_id'] ?? 0);
        self::assertGreaterThan(0, $chargeId);

        $item = $this->iv1_dispatch('POST', sprintf(self::CHARGE_ITEM, $this->visitA, $chargeId), [], $headers, ['amount' => 18000]);
        self::assertSame(200, $item->get_status(), 'staff charge update — ' . $this->iv1_code($item));

        $consult = $this->iv1_dispatch('POST', sprintf(self::CONSULT_ROUTE, $this->visitA), [], $headers, ['amount' => 140000]);
        self::assertSame(200, $consult->get_status(), 'staff consultation fee — ' . $this->iv1_code($consult));
        self::assertSame(140000, (int) ($this->iv1_data($consult)['override_fee'] ?? 0));

        $deleted = $this->iv1_dispatch('DELETE', sprintf(self::CHARGE_ITEM, $this->visitA, $chargeId), [], $headers, null);
        self::assertSame(200, $deleted->get_status(), 'staff charge delete — ' . $this->iv1_code($deleted));
    }

    public function testStaffVisitWritesAreDeniedOutsideTheAssignment(): void
    {
        wp_set_current_user($this->secretary);
        $service = App::visit_pricing_service();

        $this->assertPricingDenied(
            fn () => $this->call(fn (): array => $service->set_visit_consultation_fee($this->secretary, $this->visitB, 100000)),
            'visit at a Location without an assignment'
        );
        $this->assertPricingDenied(
            fn () => $this->call(fn (): array => $service->add_charge($this->secretary, $this->visitFree, ['description' => 'غیرمجاز', 'amount' => 1000])),
            'visit of an unassigned clinician'
        );

        $headers = $this->iv1_headers($this->clinic);
        $this->assertUniformDenial(
            $this->iv1_dispatch('POST', sprintf(self::CONSULT_ROUTE, $this->visitB), [], $headers, ['amount' => 100000]),
            'visit at a Location without an assignment route cell'
        );
        $this->assertUniformDenial(
            $this->iv1_dispatch('POST', sprintf(self::CHARGE_ROUTE, $this->visitFree), [], $headers, ['description' => 'غیرمجاز', 'amount' => 1000]),
            'unassigned clinician route cell'
        );
    }

    // ============ e) the doctor contract is unchanged ============

    public function testDoctorStaysBoundToHisOwnClinician(): void
    {
        wp_set_current_user($this->doctor);
        $service = App::visit_pricing_service();

        $context = $this->call(fn (): array => $service->context($this->doctor, $this->locA, $this->clinicianFree));
        self::assertSame($this->clinicianA, (int) $context['clinician_id']);
        self::assertArrayNotHasKey('clinicians', $context);

        $set = $this->call(fn (): array => $service->set_default_fee($this->doctor, $this->locA, 260000, $this->clinicianFree));
        self::assertSame($this->clinicianA, (int) $set['clinician_id']);

        try {
            $this->call(fn (): array => $service->set_visit_consultation_fee($this->doctor, $this->visitFree, 90000));
            self::fail('doctor pricing the visit of another clinician — expected a denial');
        } catch (FinanceException $exception) {
            self::assertSame('CLINIC_PERMISSION_DENIED', $exception->errorCode);
            self::assertSame(403, $exception->httpStatus);
            self::assertSame('این ویزیت به پزشک جاری تعلق ندارد', $exception->getMessage());
        }
    }

    public function testDoctorContextAndVisitsKeepTheirShape(): void
    {
        wp_set_current_user($this->doctor);
        $service = App::visit_pricing_service();

        $visits = $this->call(fn (): array => $service->visits($this->doctor));
        self::assertSame($this->clinicianA, (int) $visits['clinician_id']);
        $ids = array_map(static fn (array $row): int => (int) $row['visit_id'], $visits['visits']);
        self::assertContains($this->visitB, $ids);
        foreach ($visits['visits'] as $row) {
            self::assertArrayNotHasKey('clinician_id', $row);
        }

        $response = $this->iv1_dispatch('GET', self::CONTEXT, [], $this->iv1_headers($this->clinic), null);
        self::assertSame(200, $response->get_status(), 'doctor context — ' . $this->iv1_code($response));
        self::assertArrayNotHasKey('clinicians', $this->iv1_data($response));
    }

    // ============ f) the staff read surface names its clinician ============

    public function testStaffContextPublishesTheEligibleClinicians(): void
    {
        App::membership_service()->assign_clinician_locations($this->clinicianFree, [$this->locA], $this->locA);
        wp_set_current_user($this->secretary);

        $context = $this->call(fn (): array => App::visit_pricing_service()->context($this->secretary, $this->locA));
        self::assertNull($context['clinician_id']);
        self::assertCount(2, $context['clinicians']);
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $context['clinicians']);
        sort($ids);
        $expected = [$this->clinicianA, $this->clinicianFree];
        sort($expected);
        self::assertSame($expected, $ids);

        $visits = $this->call(fn (): array => App::visit_pricing_service()->visits($this->secretary, $this->clinicianA));
        self::assertSame($this->clinicianA, (int) $visits['clinician_id']);
        foreach ($visits['visits'] as $row) {
            self::assertSame($this->clinicianA, (int) $row['clinician_id']);
        }

        $unscoped = $this->call(fn (): array => App::visit_pricing_service()->visits($this->secretary));
        self::assertNull($unscoped['clinician_id']);
        self::assertCount(count($visits['visits']) + 1, $unscoped['visits']);
    }

    public function testStaffVisitsRouteAcceptsTheClinicianSelector(): void
    {
        wp_set_current_user($this->secretary);
        $response = $this->iv1_dispatch('GET', self::VISITS, ['clinician_id' => $this->clinicianA], $this->iv1_headers($this->clinic), null);

        self::assertSame(200, $response->get_status(), 'staff visits — ' . $this->iv1_code($response));
        $data = $this->iv1_data($response);
        self::assertSame($this->clinicianA, (int) $data['clinician_id']);
        foreach ($data['visits'] as $row) {
            self::assertSame($this->clinicianA, (int) $row['clinician_id']);
        }
    }
}
