<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * B3 / F2 service half — the pricing context names the fee of the target.
 *
 * VisitPricingRepository::default_fee() reads `location_id IN (0, target)`
 * ordered by location_id DESC, so a positive target without its own row answers
 * with the clinic-wide number. Before B3 the context published that number
 * without saying which of the two it was, and the screen asked for
 * target 0. This suite pins the additive flag `default_fee_is_location_own`
 * and the unchanged key set; the PHP side proves the number, the node spec in
 * tests/js/pkg-money-format.spec.js proves the request and the label.
 */
final class PricingContextFeeTargetTest extends WP_UnitTestCase
{
    use IranV1Fixture;

    private int $org = 0;
    private int $clinic = 0;
    private int $locA = 0;
    private int $locB = 0;
    private int $doctor = 0;
    private int $clinician = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iv1_boot();

        $this->org    = $this->iv1_org('b3f2');
        $this->clinic = $this->iv1_clinic($this->org);
        $this->locA   = $this->iv1_location($this->clinic, 'محل الف');
        $this->locB   = $this->iv1_location($this->clinic, 'محل ب');
        $this->doctor = $this->iv1_user(RolesAndCapabilities::ROLE_DOCTOR, 'b3f2_doc');
        $this->iv1_membership($this->doctor, $this->clinic, RolesAndCapabilities::ROLE_DOCTOR);
        $this->clinician = $this->iv1_clinician($this->clinic, $this->doctor, 'پزشک تعرفه');
        App::membership_service()->assign_clinician_locations($this->clinician, [$this->locA, $this->locB], $this->locA);

        wp_set_current_user($this->doctor);
        // Clinic-wide 500000; Location A has its own 900000; Location B has none.
        $this->iv1_scope(
            $this->clinic,
            function (): void {
                App::visit_pricing_service()->set_default_fee($this->doctor, 0, 500000);
                App::visit_pricing_service()->set_default_fee($this->doctor, $this->locA, 900000);
            }
        );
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
    private function context(?int $location_id): array
    {
        return $this->iv1_scope(
            $this->clinic,
            fn (): array => App::visit_pricing_service()->context($this->doctor, $location_id)
        );
    }

    public function testTheContextNamesTheFeeOfTheRequestedTarget(): void
    {
        $clinic_wide = $this->context(0);
        self::assertSame(500000, (int) $clinic_wide['default_fee'], 'target 0 answers the clinic-wide fee');
        self::assertSame(0, (int) $clinic_wide['location_id']);
        self::assertFalse($clinic_wide['default_fee_is_location_own'], 'a clinic-wide target is not a Location row');

        $own = $this->context($this->locA);
        self::assertSame(900000, (int) $own['default_fee'], 'Location A answers its own fee');
        self::assertSame($this->locA, (int) $own['location_id']);
        self::assertTrue($own['default_fee_is_location_own'], 'Location A carries its own row');

        // The fallback case the label has to describe truthfully.
        $fallback = $this->context($this->locB);
        self::assertSame(500000, (int) $fallback['default_fee'], 'Location B answers the clinic-wide number');
        self::assertSame($this->locB, (int) $fallback['location_id'], 'the target itself is still reported');
        self::assertFalse($fallback['default_fee_is_location_own'], 'Location B has no own row');
    }

    public function testTheContextKeepsEveryExistingKey(): void
    {
        wp_set_current_user($this->doctor);
        $context = $this->context($this->locA);

        foreach (
            [
                'clinic_id',
                'clinician_id',
                'clinician_name',
                'location_id',
                'default_fee',
                'locations',
                'fee_policy',
                'currency',
                'currency_label',
                'can_edit',
                'max_amount',
                'max_quantity',
            ] as $key
        ) {
            self::assertArrayHasKey($key, $context, 'existing key kept: ' . $key);
        }
        self::assertSame('IRR', (string) $context['currency']);
        self::assertSame('ریال', (string) $context['currency_label']);
        self::assertIsBool($context['default_fee_is_location_own']);
        // The doctor branch still publishes no clinician picker.
        self::assertArrayNotHasKey('clinicians', $context);
    }
}
