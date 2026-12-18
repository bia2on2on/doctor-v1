<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * B3 / F1 — the staff visit list honours the (clinician, Location) pair.
 *
 * The rule under test: a staff actor sees, for clinician C, only Visits whose
 * Location is both inside his own Location grant AND a Location where C holds a
 * cpms_clinician_locations assignment row — the same pair rule
 * MembershipRepository::clinicians_at_location() and the staff write path
 * (staff_can_price_visit / assert_staff_clinician_at_location) already apply.
 * The doctor branch is untouched: a doctor still reads his own Visits only.
 *
 * Real rows: the shared fixture iv1_clinician() writes no assignment row, so
 * each assignment below is created here through the real MembershipService;
 * the shared fixture is not modified.
 */
final class VisitPricingStaffVisitScopeTest extends WP_UnitTestCase
{
    use IranV1Fixture;

    private int $org = 0;
    private int $clinic = 0;
    private int $locA = 0;
    private int $locB = 0;
    private int $secretary = 0;
    private int $accountant = 0;
    private int $doctorC = 0;
    private int $doctorD = 0;
    private int $clinicianC = 0;
    private int $clinicianD = 0;
    private int $visitCA = 0;
    private int $visitCB = 0;
    private int $visitDA = 0;
    private int $visitDB = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iv1_boot();

        $this->org    = $this->iv1_org('b3f1');
        $this->clinic = $this->iv1_clinic($this->org);
        $this->locA   = $this->iv1_location($this->clinic, 'محل الف');
        $this->locB   = $this->iv1_location($this->clinic, 'محل ب');

        $this->secretary  = $this->iv1_user(RolesAndCapabilities::ROLE_SECRETARY, 'b3_sec');
        $this->accountant = $this->iv1_user(RolesAndCapabilities::ROLE_ACCOUNTANT, 'b3_acc');
        $this->doctorC    = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'b3_doc_c');
        $this->doctorD    = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'b3_doc_d');

        // Clinic-scoped secretary; accountant limited to Location A and B only
        // (both permitted, so the F1 narrowing does not come from the grant side).
        $this->iv1_membership($this->secretary, $this->clinic, RolesAndCapabilities::ROLE_SECRETARY);
        $accountant_membership = $this->iv1_membership($this->accountant, $this->clinic, RolesAndCapabilities::ROLE_ACCOUNTANT);
        App::membership_service()->set_scope_mode($accountant_membership, 'location', [$this->locA, $this->locB]);
        $this->iv1_membership($this->doctorC, $this->clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $this->iv1_membership($this->doctorD, $this->clinic, RolesAndCapabilities::ROLE_DOCTOR);

        $this->clinicianC = $this->iv1_clinician($this->clinic, $this->doctorC, 'پزشک سی');
        $this->clinicianD = $this->iv1_clinician($this->clinic, $this->doctorD, 'پزشک دی');

        // C is assigned at A only. D is assigned at A and B, so Location B is
        // not globally excluded: only the (C, B) pair is missing.
        App::membership_service()->assign_clinician_locations($this->clinicianC, [$this->locA], $this->locA);
        App::membership_service()->assign_clinician_locations($this->clinicianD, [$this->locA, $this->locB], $this->locA);

        $patient = $this->iv1_patient($this->clinic, 'بیمار اسکوپ');

        $this->visitCA = $this->iv1_visit($this->clinic, $this->locA, $patient, $this->clinicianC);
        $this->visitCB = $this->iv1_visit($this->clinic, $this->locB, $patient, $this->clinicianC);
        $this->visitDA = $this->iv1_visit($this->clinic, $this->locA, $patient, $this->clinicianD);
        $this->visitDB = $this->iv1_visit($this->clinic, $this->locB, $patient, $this->clinicianD);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        $this->iv1_reset();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $answer
     * @return list<int>
     */
    private function visit_ids(array $answer): array
    {
        $ids = [];
        foreach ((array) $answer['visits'] as $row) {
            $ids[] = (int) $row['visit_id'];
        }
        sort($ids);

        return $ids;
    }

    /**
     * Cell 1 — clinic-scoped secretary: the grant side is clinic-wide, so only the
     * (clinician, Location) assignment can narrow the list.
     */
    public function testClinicScopedSecretarySeesNoVisitAtAnUnassignedPair(): void
    {
        wp_set_current_user($this->secretary);

        $forC = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->secretary, $this->clinicianC)
        );
        self::assertSame($this->clinicianC, (int) $forC['clinician_id']);
        self::assertSame(
            [$this->visitCA],
            $this->visit_ids($forC),
            'clinician C is listed at the assigned Location A only'
        );
        foreach ((array) $forC['visits'] as $row) {
            self::assertSame($this->locA, (int) $row['location_id'], 'no row comes from Location B');
        }

        // Control: clinician D IS assigned at B, so his B Visit is still listed.
        $forD = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->secretary, $this->clinicianD)
        );
        self::assertSame(
            [$this->visitDA, $this->visitDB],
            $this->visit_ids($forD),
            'Location B stays visible for a clinician assigned there'
        );

        // The unscoped list (the eligible clinicians) is the union of the pairs.
        $both = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->secretary)
        );
        self::assertNull($both['clinician_id']);
        self::assertSame(
            [$this->visitCA, $this->visitDA, $this->visitDB],
            $this->visit_ids($both),
            'the clinician-wide list drops exactly the (C, B) row'
        );
    }

    /**
     * Cell 2 — accountant granted only A and B: both Locations are inside the
     * grant, so the result must equal cell 1 and not widen to the grant.
     */
    public function testLocationScopedAccountantGrantedBothLocationsSeesTheSameResult(): void
    {
        wp_set_current_user($this->accountant);

        $forC = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->accountant, $this->clinicianC)
        );
        self::assertSame(
            [$this->visitCA],
            $this->visit_ids($forC),
            'the grant covers A and B, the pair rule still removes (C, B)'
        );

        $forD = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->accountant, $this->clinicianD)
        );
        self::assertSame([$this->visitDA, $this->visitDB], $this->visit_ids($forD));

        // Same answer as the clinic-scoped secretary, per clinician.
        wp_set_current_user($this->secretary);
        $secretary_forC = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->secretary, $this->clinicianC)
        );
        self::assertSame($this->visit_ids($secretary_forC), $this->visit_ids($forC));
    }

    /**
     * Cell 3 — the doctor path is unchanged: own Visits only, same keys, same
     * shape, and no staff-only keys leak in.
     */
    public function testDoctorStillSeesHisOwnVisitsWithTheUnchangedShape(): void
    {
        wp_set_current_user($this->doctorC);

        $answer = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->doctorC)
        );

        self::assertSame(['date', 'clinician_id', 'visits'], array_keys($answer));
        self::assertSame($this->clinicianC, (int) $answer['clinician_id']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $answer['date']);
        // Unchanged doctor behaviour: his own Visit at the unassigned Location B
        // is still returned (the F1 narrowing is staff-only).
        self::assertSame([$this->visitCA, $this->visitCB], $this->visit_ids($answer));

        foreach ((array) $answer['visits'] as $row) {
            self::assertSame(
                ['visit_id', 'patient_name', 'status', 'visit_date', 'location_id'],
                array_keys($row),
                'the doctor row shape is untouched'
            );
            self::assertArrayNotHasKey('clinician_id', $row);
            self::assertArrayNotHasKey('clinician_name', $row);
        }

        // A selected clinician_id from a request body does not widen a doctor
        // either: the target stays his own clinician row.
        $forced = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->doctorC, $this->clinicianD)
        );
        self::assertSame($this->clinicianC, (int) $forced['clinician_id']);
        self::assertSame([$this->visitCA, $this->visitCB], $this->visit_ids($forced));

        // Staff rows keep their two staff-only keys.
        wp_set_current_user($this->secretary);
        $staff = $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->visits($this->secretary, $this->clinicianD)
        );
        foreach ((array) $staff['visits'] as $row) {
            self::assertArrayHasKey('clinician_id', $row);
            self::assertArrayHasKey('clinician_name', $row);
            self::assertSame($this->clinicianD, (int) $row['clinician_id']);
        }
    }
}
