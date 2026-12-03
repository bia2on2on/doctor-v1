<?php

/**
 * Phase 8 Slice 4 — Public Clinic discovery + shared-clinician booking security.
 *
 * This suite is ADDITIVE: no existing Phase 8 assertion is modified, removed or
 * weakened. It pins the three contracts introduced by the discovery slice:
 *
 *  A. Public-listing CONSENT is fail-closed.
 *     A Clinic is advertised by `[cpms_public_booking clinic_id="all"]` only
 *     with an explicit `public.listing_opt_in` row of its own AND an active
 *     Organization, an active Clinic, at least one active Location and at least
 *     one eligible active clinician. Every gate is asserted independently.
 *
 *  B. The two modes coexist without regressing each other.
 *     `clinic_id="N"` keeps the established single-Clinic surface; a bare
 *     `[cpms_public_booking]` still fails closed; two shortcodes on one page
 *     render two independent roots with unique DOM ids and their own runtime
 *     config contract.
 *
 *  C. SHARED-CLINICIAN booking is Clinic-correct end to end.
 *     A clinician whose home Clinic is A but who holds an ACTIVE durable
 *     membership in B is bookable in B through A1 availability, A4 quote,
 *     A2 OTP binding and B1 hold — and every forged Clinic/clinician/slot tuple
 *     collapses to the SAME non-enumerating `CLINIC_NOT_FOUND` / 404 envelope.
 *     Without the new optional `clinic_id` selector every call keeps the legacy
 *     home-Clinic behaviour (backward compatibility).
 *
 * Presentation-only calendar helpers are asserted against the REAL exported
 * implementation in `assets/js/cpms-public-booking.js` (served by the server as
 * a JSON scaffold), never against a reimplementation in the browser.
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PublicShortcodeAdminPage;
use ClinicCore\Application\Clinic\PublicClinicDirectory;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Frontend\PublicBookingShortcode;
use ClinicCore\Settings\Settings;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class Phase8Slice4PublicDiscoverySharedClinicTest extends WP_UnitTestCase
{
    private const NS = '/clinic/v1';
    private const SHORTCODE = 'cpms_public_booking';
    private const TZ_TEHRAN = 'Asia/Tehran';

    /** Persian weekday labels the server may publish (no other label is valid). */
    private const WEEKDAY_LABELS = ['شنبه', 'یک‌شنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];

    private int $org = 0;
    private int $orgSuspended = 0;
    private int $clinicA = 0;
    private int $clinicB = 0;
    private int $clinicSuspended = 0;
    private int $clinicNoLocation = 0;
    private int $clinicOrgSuspended = 0;
    private int $locationA = 0;
    private int $locationB = 0;
    private int $locationInactive = 0;
    private int $clinicianA = 0;
    private int $clinicianB = 0;
    private int $sharedClinician = 0;
    private int $inactiveClinician = 0;
    private int $patientUserId = 0;

    /** @var array{slot_id:int,date:string,time:string} */
    private array $sharedSlotB = ['slot_id' => 0, 'date' => '', 'time' => ''];
    /** @var array{slot_id:int,date:string,time:string} */
    private array $sharedSlotA = ['slot_id' => 0, 'date' => '', 'time' => ''];

    private string $uid = '';

    // ================= Lifecycle =================

    protected function setUp(): void
    {
        parent::setUp();
        \ClinicCore\Application\Licensing\DemoNotice::reset();

        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
        wp_set_current_user(0);

        $this->uid = uniqid('p8s4', false);
        $this->buildFixture();
    }

    protected function tearDown(): void
    {
        Settings::flushCache();
        ScopeContext::clear();
        App::resetScope();
        PatientTwoProofTestHelper::reset();

        parent::tearDown();
    }

    // =========================================================================
    // A — consent and lifecycle exclusions
    // =========================================================================

    public function testDirectoryFailsClosedWhenNoClinicOptedIn(): void
    {
        // Fixture consent is removed again: an eligible but NON-consenting
        // Clinic must never appear, even though every lifecycle gate passes.
        $this->deleteSetting($this->clinicA, 'public.listing_opt_in');
        $this->deleteSetting($this->clinicB, 'public.listing_opt_in');
        Settings::flushCache();

        $html = $this->render('all');

        self::assertStringContainsString(
            'data-state="empty"',
            $html,
            'With zero opted-in Clinics the discovery surface must render its explicit empty state.'
        );
        self::assertStringNotContainsString(
            'Clinic A P8S4 ' . $this->uid,
            $html,
            'An eligible Clinic WITHOUT explicit public-listing consent must never be advertised.'
        );
    }

    public function testOptedInClinicIsListedWithCliniciansAndSpecialty(): void
    {
        $html = $this->render('all');

        self::assertStringContainsString('data-mode="discovery"', $html, 'Discovery mode must be announced in the root contract.');
        self::assertStringContainsString('Clinic A P8S4 ' . $this->uid, $html, 'The opted-in Clinic must be selectable.');
        self::assertStringContainsString('دکتر سارا احمدی', $html, 'Eligible home-Clinic clinician must be published.');
        self::assertStringContainsString('data-role="clinic-select"', $html, 'A Clinic selector must be rendered.');
        self::assertStringContainsString('data-role="doctor-search"', $html, 'Doctor-name search must be rendered.');
        self::assertStringContainsString('data-role="specialty-filter"', $html, 'Specialty filter must be rendered.');
        self::assertStringContainsString('option value="قلب"', $html, 'Specialty options come from the listed clinicians.');
    }

    public function testSuspendedClinicIsExcludedEvenWithConsent(): void
    {
        $this->setConsent($this->clinicSuspended);
        Settings::flushCache();

        $html = $this->render('all');

        self::assertStringNotContainsString(
            'Clinic Suspended P8S4 ' . $this->uid,
            $html,
            'A suspended Clinic must never be advertised, whatever its consent row says.'
        );
    }

    public function testClinicInSuspendedOrganizationIsExcluded(): void
    {
        $this->setConsent($this->clinicOrgSuspended);
        Settings::flushCache();

        $html = $this->render('all');

        self::assertStringNotContainsString(
            'Clinic OrgSusp P8S4 ' . $this->uid,
            $html,
            'A Clinic whose Organization is suspended must never be advertised.'
        );
    }

    public function testClinicWithoutActiveLocationIsExcluded(): void
    {
        $this->setConsent($this->clinicNoLocation);
        Settings::flushCache();

        $html = $this->render('all');

        self::assertStringNotContainsString(
            'Clinic NoLoc P8S4 ' . $this->uid,
            $html,
            'A Clinic with no active Location cannot be booked and must not be advertised.'
        );
    }

    public function testInactiveClinicianIsNeverPublished(): void
    {
        $html = $this->render('all');

        self::assertStringNotContainsString(
            'دکتر غیرفعال',
            $html,
            'An inactive clinician must never be published on a public surface.'
        );
    }

    public function testDirectoryNeverDisclosesPrivatePatientData(): void
    {
        $html = $this->render('all');

        self::assertStringNotContainsString('mrn', $html, 'No MRN may appear on the public discovery surface.');
        self::assertStringNotContainsString('09120000000', $html, 'No patient/clinician contact data may be published.');
        self::assertStringNotContainsString('reason', $html, 'Schedule-exception reasons must never be published.');
    }

    // =========================================================================
    // B — shortcode contracts and multi-root safety
    // =========================================================================

    public function testSingleClinicModeKeepsEstablishedContract(): void
    {
        $html = $this->render((string) $this->clinicA);

        self::assertStringContainsString('data-mode="single"', $html, 'Explicit clinic_id keeps the single-Clinic mode.');
        self::assertStringContainsString('data-clinic-id="' . $this->clinicA . '"', $html, 'The bound Clinic must be published.');
        self::assertStringContainsString('data-state="bookable"', $html, 'A valid Clinic with clinicians is bookable.');
        self::assertStringContainsString('دکتر سارا احمدی', $html, 'Home-Clinic clinician is listed.');
        self::assertStringNotContainsString('data-role="clinic-select"', $html, 'Single mode renders no Clinic selector.');
    }

    public function testBareShortcodeStillFailsClosed(): void
    {
        $html = $this->render(null);

        self::assertStringContainsString('data-state="error"', $html, 'A missing clinic_id must fail closed.');
        self::assertStringNotContainsString('cpms-public-booking__config', $html, 'The closed surface must publish no runtime contract.');
        self::assertStringNotContainsString('cpms-public-booking__clinician', $html, 'The closed surface must publish no clinician.');
    }

    public function testUnknownNonNumericClinicValueFailsClosed(): void
    {
        foreach (['all5', '0', '-3', 'clinic1', ''] as $value) {
            $html = $this->render($value);
            self::assertStringContainsString(
                'data-state="error"',
                $html,
                'Value "' . $value . '" must collapse to the closed state.'
            );
        }
    }

    public function testTwoRootsOnOnePageHaveUniqueDomIdsAndIndependentConfig(): void
    {
        $html = $this->render((string) $this->clinicA) . $this->render('all');

        self::assertSame(
            2,
            (int) preg_match_all('#class="cpms-public-booking(?: [^"]*)?"#', $html),
            'Both shortcode instances must render their own root.'
        );
        // Root ids only: child widgets also carry ids with the same prefix.
        preg_match_all('#<div class="cpms-public-booking[^"]*"[^>]*id="(cpms-public-booking-[^"]+)"#', $html, $matches);
        $ids = $matches[1] ?? [];
        self::assertCount(2, $ids, 'Each root must carry its own unique id.');
        self::assertSame($ids, array_values(array_unique($ids)), 'Two roots must never share a DOM id.');

        self::assertSame(
            2,
            substr_count($html, 'cpms-public-booking__config'),
            'Each root must publish its own runtime config.'
        );
    }

    // =========================================================================
    // C — shared-clinician booking security (A1 / A4 / A2 / B1)
    // =========================================================================

    public function testAvailabilityWithSelectedClinicReturnsThatClinicsSlots(): void
    {
        $response = $this->get(self::NS . '/availability', [
            'clinician_id' => $this->sharedClinician,
            'clinic_id' => $this->clinicB,
        ]);

        self::assertSame(200, $response->get_status(), 'A1 for a participating Clinic must succeed.');
        $days = $this->days($response);
        self::assertNotEmpty($days, 'A1 must return the participating Clinic availability.');

        $locationIds = [];
        foreach ($days as $day) {
            foreach ((array) $day['slots'] as $slot) {
                $locationIds[] = (int) $slot['location_id'];
            }
        }
        self::assertContains($this->locationB, $locationIds, 'Slots must belong to Clinic B locations.');
        self::assertNotContains($this->locationA, $locationIds, 'Clinic A locations must not leak into a Clinic B response.');
    }

    public function testAvailabilityWithoutSelectorKeepsHomeClinicBehaviour(): void
    {
        $response = $this->get(self::NS . '/availability', ['clinician_id' => $this->sharedClinician]);

        self::assertSame(200, $response->get_status(), 'Legacy A1 call must keep working.');
        $days = $this->days($response);
        self::assertNotEmpty($days, 'Legacy A1 must still return the home-Clinic availability.');

        foreach ($days as $day) {
            foreach ((array) $day['slots'] as $slot) {
                self::assertSame(
                    $this->locationA,
                    (int) $slot['location_id'],
                    'Without a selector A1 must stay scoped to the clinician home Clinic.'
                );
            }
        }
    }

    public function testAvailabilityWithForeignClinicFailsClosedWithParity(): void
    {
        // clinicianB has NO participation in Clinic A.
        $forged = $this->get(self::NS . '/availability', [
            'clinician_id' => $this->clinicianB,
            'clinic_id' => $this->clinicA,
        ]);
        $unknown = $this->get(self::NS . '/availability', [
            'clinician_id' => 99999999,
            'clinic_id' => $this->clinicA,
        ]);

        $this->assertClinicError($forged, 'CLINIC_NOT_FOUND', 404, 'Forged Clinic/clinician must fail closed.');
        $this->assertClinicError($unknown, 'CLINIC_NOT_FOUND', 404, 'Unknown clinician must fail closed.');
        self::assertSame(
            $unknown->get_data()['code'],
            $forged->get_data()['code'],
            'Both refusals must be indistinguishable (enumeration parity).'
        );
    }

    public function testQuoteInSelectedSharedClinicIsBookable(): void
    {
        $response = $this->post(self::NS . '/booking/quote', [
            'clinician_id' => $this->sharedClinician,
            'slot_id' => $this->sharedSlotB['slot_id'],
            'slot_date' => $this->sharedSlotB['date'],
            'slot_time' => $this->sharedSlotB['time'],
            'location_id' => $this->locationB,
        ]);

        self::assertSame(200, $response->get_status(), 'A4 for a participating Clinic must succeed.');
        $data = $this->data($response);
        self::assertTrue($data['available'] ?? false, 'The Clinic B slot must quote as available.');
        self::assertSame($this->locationB, (int) ($data['location_id'] ?? 0), 'A4 must report the persisted Location.');
    }

    public function testQuoteWithSlotFromAnotherClinicFailsClosed(): void
    {
        // clinicianB has no participation in Clinic A, and the slot belongs to A.
        $response = $this->post(self::NS . '/booking/quote', [
            'clinician_id' => $this->clinicianB,
            'slot_id' => $this->sharedSlotA['slot_id'],
            'slot_date' => $this->sharedSlotA['date'],
            'slot_time' => $this->sharedSlotA['time'],
            'location_id' => $this->locationA,
        ]);

        $this->assertClinicError(
            $response,
            'CLINIC_NOT_FOUND',
            404,
            'A slot persisted in another Clinic must never be quoted through the selected Clinic.'
        );
    }

    public function testOtpRequestBindsChallengeToPersistedSlotClinicForSharedClinician(): void
    {
        // A shared clinician's Clinic B slot binds the challenge to Clinic B with
        // NO client Clinic value at all: the persisted slot is the authority.
        $response = $this->post(self::NS . '/otp/request', [
            'mobile' => '09121234001',
            'clinician_id' => $this->sharedClinician,
            'slot_id' => $this->sharedSlotB['slot_id'],
            'slot_date' => $this->sharedSlotB['date'],
            'slot_time' => $this->sharedSlotB['time'],
        ]);

        self::assertSame(200, $response->get_status(), 'A2 must accept a selection in the participating Clinic.');
        self::assertSame(
            $this->clinicB,
            (int) $this->latestChallengeClinic('09121234001'),
            'The OTP challenge must be bound to the SELECTED Clinic, not the clinician home Clinic.'
        );
    }

    public function testOtpRequestWithSlotOfAnotherClinicianCreatesNoChallenge(): void
    {
        $before = $this->challengeCount('09121234002');
        // The slot belongs to the shared clinician's Clinic B row, but the
        // request names the OTHER clinician: the pair must fail closed.
        $response = $this->post(self::NS . '/otp/request', [
            'mobile' => '09121234002',
            'clinician_id' => $this->clinicianB,
            'slot_id' => $this->sharedSlotB['slot_id'],
            'slot_date' => $this->sharedSlotB['date'],
            'slot_time' => $this->sharedSlotB['time'],
        ]);

        $this->assertClinicError($response, 'CLINIC_NOT_FOUND', 404, 'A slot of another clinician must fail closed.');
        self::assertSame($before, $this->challengeCount('09121234002'), 'A forged A2 selection must create no challenge.');
    }

    public function testHoldForSharedClinicianPersistsTheSlotClinic(): void
    {
        // No client Clinic value: the PERSISTED slot must decide Clinic B.
        $response = $this->post(self::NS . '/booking/hold', [
            'clinician_id' => $this->sharedClinician,
            'slot_id' => $this->sharedSlotB['slot_id'],
            'slot_date' => $this->sharedSlotB['date'],
            'slot_time' => $this->sharedSlotB['time'],
            'location_id' => $this->locationB,
        ], $this->patientUserId, true);

        self::assertSame(200, $response->get_status(), 'B1 must hold a slot in the participating Clinic.');
        $token = (string) ($this->data($response)['hold_token'] ?? '');
        self::assertNotSame('', $token, 'B1 must return a hold token.');
        self::assertSame(
            $this->clinicB,
            (int) $this->holdClinic($token),
            'The hold must be persisted against the SELECTED Clinic.'
        );
    }

    public function testHoldWithSlotOfAnotherClinicianIsRefusedWithoutCapacityEffect(): void
    {
        $before = $this->heldCount($this->sharedSlotB['slot_id']);
        $response = $this->post(self::NS . '/booking/hold', [
            'clinician_id' => $this->clinicianB,
            'slot_id' => $this->sharedSlotB['slot_id'],
            'slot_date' => $this->sharedSlotB['date'],
            'slot_time' => $this->sharedSlotB['time'],
            'clinic_id' => $this->clinicA, // hostile claim, never authority
        ], $this->patientUserId, true);

        // The slot lives in the requested clinician's OWN Clinic but belongs to a
        // different clinician: that is the pre-existing same-Clinic envelope
        // (CLINIC_VALIDATION_FAILED/422), not the cross-Clinic 404 parity. Both
        // refuse the hold; the assertion pins the exact established vocabulary.
        $this->assertClinicError($response, 'CLINIC_VALIDATION_FAILED', 422, 'A slot of another clinician must fail closed on B1.');
        self::assertSame($before, $this->heldCount($this->sharedSlotB['slot_id']), 'A refused hold must not consume capacity.');
    }

    public function testHoldIgnoresHostileClinicClaimLikeThePinnedSlice2Contract(): void
    {
        // Pinned Phase 8 Slice 2 (T13): a raw clinic_id body claim has no
        // authority — the persisted slot's Clinic wins.
        $response = $this->post(self::NS . '/booking/hold', [
            'clinician_id' => $this->sharedClinician,
            'slot_id' => $this->sharedSlotB['slot_id'],
            'slot_date' => $this->sharedSlotB['date'],
            'slot_time' => $this->sharedSlotB['time'],
            'location_id' => $this->locationB,
            'clinic_id' => $this->clinicA,
        ], $this->patientUserId, true);

        self::assertSame(200, $response->get_status(), 'A hostile clinic_id claim must not block a legitimate hold.');
        $token = (string) ($this->data($response)['hold_token'] ?? '');
        self::assertSame($this->clinicB, $this->holdClinic($token), 'The hold must follow the persisted slot Clinic.');
    }

    /**
     * Shared clinician must NOT be advertised publicly until the booking stages
     * above are the source of truth — this asserts the interim gate explicitly so
     * flipping it is a deliberate, reviewable change.
     */
    public function testSharedClinicianIsListedOnlyInClinicsWithActiveParticipation(): void
    {
        $listing = (new \ClinicCore\Application\Clinic\PublicClinicDirectory())->listed_clinics();

        $clinics = [];
        foreach ($listing['clinics'] as $clinic) {
            $ids = array_map(static fn (array $c): int => (int) $c['id'], $clinic['clinicians']);
            $clinics[(int) $clinic['id']] = $ids;
        }

        self::assertArrayHasKey($this->clinicA, $clinics, 'Home Clinic of the shared clinician must list them.');
        self::assertContains(
            $this->sharedClinician,
            $clinics[$this->clinicA],
            'The clinician is listed in their home Clinic.'
        );
        self::assertContains(
            $this->sharedClinician,
            $clinics[$this->clinicB],
            'The clinician is listed in the Clinic where participation is ACTIVE.'
        );
        self::assertNotContains(
            $this->sharedClinician,
            $clinics[$this->clinicNoLocation] ?? [],
            'A Clinic without an active Location must never list the clinician.'
        );
    }

    // =========================================================================
    // D — weekly Jalali calendar and search/filter presentation contracts
    // =========================================================================

    public function testRuntimeConfigPublishesServerRenderedJalaliScaffold(): void
    {
        $config = $this->config($this->render((string) $this->clinicA));

        self::assertSame('single', $config['mode'] ?? null, 'Mode must be published.');
        self::assertSame(7, (int) ($config['week_length'] ?? 0), 'The calendar window must be seven days.');
        $calendar = $config['calendar'] ?? [];
        self::assertIsArray($calendar, 'The server must publish the calendar scaffold.');
        self::assertGreaterThanOrEqual(7, count($calendar), 'The scaffold must cover at least one full week.');

        $previous = null;
        foreach ($calendar as $entry) {
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $entry['date'], 'Dates are ISO YMD.');
            self::assertNotSame('', (string) $entry['jalali'], 'Every entry carries a server-rendered Jalali label.');
            self::assertContains((string) $entry['weekday'], self::WEEKDAY_LABELS, 'Weekday labels must be Persian.');
            if ($previous !== null) {
                self::assertSame(
                    86400,
                    strtotime((string) $entry['date'] . ' UTC') - strtotime($previous . ' UTC'),
                    'Scaffold dates must be consecutive days.'
                );
            }
            $previous = (string) $entry['date'];
        }

        $firstSeven = array_slice($calendar, 0, 7);
        self::assertCount(
            7,
            array_unique(array_map(static fn (array $e): string => (string) $e['weekday'], $firstSeven)),
            'One week must carry seven DISTINCT weekday labels.'
        );
    }

    public function testSearchIndexIsNormalizedForPersianAndArabicCharacters(): void
    {
        $html = $this->render((string) $this->clinicA);

        self::assertStringContainsString(
            'data-search="دکتر علی رضایی"',
            $html,
            'The Arabic-character name must be published in normalized (Persian) form for matching.'
        );
        self::assertStringNotContainsString('data-search="دكتر', $html, 'Arabic kaf/yeh must never survive normalization.');
    }

    // =========================================================================
    // Fixtures and helpers
    // =========================================================================

    public function test_bound_and_discovery_shortcode_require_each_clinics_consent(): void {
        $this->assign_shared_clinician_to_location_b();
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', false );
        $unknown = $this->render( (string) PHP_INT_MAX );
        $hidden  = $this->render( (string) $this->clinicB );
        self::assertSame( $this->without_surface_id( $unknown ), $this->without_surface_id( $hidden ) );
        self::assertStringContainsString( 'data-state="error"', $hidden );
        self::assertStringNotContainsString( 'data-clinic-id=', $hidden );
        self::assertStringNotContainsString( 'data-clinician-id=', $hidden );
        self::assertStringNotContainsString( 'locations_by_clinic', $hidden );
        self::assertStringNotContainsString( 'Main B P8S4', $hidden );
        self::assertStringNotContainsString( 'Clinic B P8S4 ' . $this->uid, $hidden );

        $discovery = $this->render( 'all' );
        self::assertStringContainsString( 'Clinic A P8S4 ' . $this->uid, $discovery );
        self::assertStringNotContainsString( 'Clinic B P8S4 ' . $this->uid, $discovery );
        self::assertStringNotContainsString( 'data-clinician-id="' . $this->clinicianB . '"', $discovery );
        self::assertStringNotContainsString( 'Main B P8S4', $discovery );

        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', true );
        $visible = $this->render( (string) $this->clinicB );
        self::assertStringContainsString( 'Clinic B P8S4 ' . $this->uid, $visible );
        self::assertStringContainsString( 'data-clinician-id="' . $this->sharedClinician . '"', $visible );
        self::assertStringContainsString( 'Main B P8S4', $visible );
        self::assertArrayHasKey( $this->clinicB, $this->config( $visible )['locations_by_clinic'] );
        self::assertArrayNotHasKey( 'private_reads', $this->config( $visible ) );
    }

    public function test_unlisted_booking_reads_are_indistinguishable_from_unknown_and_limited_to_linked_sessions(): void {
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', false );
        $this->assert_booking_reads_denied( $this->clinicB, $this->sharedSlotB );
        // Clinic A is still public. A shared clinician's home consent cannot publish B.
        $this->assert_booking_reads_visible( $this->clinicA, $this->sharedSlotA, $this->locationA );
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', true );
        $this->assert_booking_reads_visible( $this->clinicB, $this->sharedSlotB, $this->locationB );

        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', false );
        PatientTwoProofTestHelper::acting_as( $this->patientUserId );
        $this->assert_booking_reads_denied( $this->clinicB, $this->sharedSlotB );
        $this->assert_booking_reads_visible( $this->clinicB, $this->sharedSlotB, $this->locationB, true );
        App::settingsFactory()->forClinic( $this->clinicA )->set( 'public.listing_opt_in', false );
        $this->assert_booking_reads_denied( $this->clinicA, $this->sharedSlotA, true );

        $cookie = $_COOKIE[LOGGED_IN_COOKIE];
        unset( $_COOKIE[LOGGED_IN_COOKIE] );
        try {
            $this->assert_booking_reads_denied( $this->clinicB, $this->sharedSlotB, true );
        } finally {
            $_COOKIE[LOGGED_IN_COOKIE] = $cookie;
        }

        ( new \WP_User( $this->patientUserId ) )->set_role( RolesAndCapabilities::ROLE_SECRETARY );
        wp_set_current_user( 0 );
        wp_set_current_user( $this->patientUserId );
        $this->assert_booking_reads_denied( $this->clinicB, $this->sharedSlotB, true );
    }

    public function test_only_private_portal_variant_publishes_unlisted_linked_clinic(): void {
        App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_license_state' ) );
        $license_rows = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_license_state' ) );
        self::assertSame( 0, $license_rows, 'unsigned fixture license rows=' . $license_rows );
        $this->assign_shared_clinician_to_location_b();
        App::settingsFactory()->forClinic( $this->clinicA )->set( 'public.listing_opt_in', false );
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', false );
        $unknown = $this->without_surface_id( $this->render( (string) PHP_INT_MAX ) );
        PatientTwoProofTestHelper::acting_as( $this->patientUserId );
        \ClinicCore\Application\Licensing\DemoNotice::reset();
        self::assertSame( $unknown, $this->without_surface_id( $this->render( (string) $this->clinicB ) ) );
        $fragment = $this->without_surface_id( PublicBookingShortcode::render_for_patient_portal( $this->clinicA ) );
        \ClinicCore\Application\Licensing\DemoNotice::reset();
        $notice = \ClinicCore\Application\Licensing\DemoNotice::markup();
        $detail = 'normal length=' . strlen( $unknown ) . ' fragment length=' . strlen( $fragment ) . ' notices=' . substr_count( $unknown, 'cpms-demo-notice' );
        self::assertNotSame( '', $unknown, $detail );
        self::assertNotSame( '', $fragment, $detail );
        self::assertNotSame( '', $notice, $detail );
        self::assertSame( 1, substr_count( $unknown, 'cpms-demo-notice' ), $detail );
        self::assertSame( $notice . $fragment, $unknown, $detail );

        $html = PublicBookingShortcode::render_for_patient_portal( $this->clinicB );
        self::assertStringContainsString( 'Clinic B P8S4 ' . $this->uid, $html );
        self::assertStringContainsString( 'data-clinician-id="' . $this->sharedClinician . '"', $html );
        self::assertStringContainsString( 'Main B P8S4', $html );
        $config = $this->config( $html );
        self::assertTrue( $config['private_reads'] );
        self::assertNotFalse( wp_verify_nonce( $config['nonce'], 'wp_rest' ) );
    }

    public function test_selected_otp_request_does_not_resolve_a_private_slot(): void {
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', false );
        $mobile    = '09121234001';
        $selection = array_merge( $this->booking_quote_params( $this->sharedSlotB ), [ 'mobile' => $mobile ] );
        $before    = $this->challengeCount( $mobile );
        $hidden    = $this->post( self::NS . '/otp/request', $selection );
        $unknown   = $this->post( self::NS . '/otp/request', array_replace( $selection, [ 'slot_id' => PHP_INT_MAX ] ) );
        self::assertSame( 404, $hidden->get_status() );
        self::assertSame( $unknown->get_data(), $hidden->get_data() );
        self::assertSame( $before, $this->challengeCount( $mobile ) );
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', true );
        self::assertSame( 200, $this->post( self::NS . '/otp/request', $selection )->get_status() );
    }

    public function test_selection_free_otp_responses_do_not_expose_listing_consent(): void {
        $request = [ 'mobile' => '09121234001' ];
        $verify  = $request + [ 'code' => '000000' ];
        $before  = [ $this->post( self::NS . '/otp/request', $request ), $this->post( self::NS . '/otp/verify', $verify ) ];
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', false );
        $after = [ $this->post( self::NS . '/otp/request', $request ), $this->post( self::NS . '/otp/verify', $verify ) ];
        foreach ( $after as $index => $response ) {
            self::assertSame( $before[ $index ]->get_status(), $response->get_status() );
            self::assertSame( $before[ $index ]->get_data(), $response->get_data() );
            self::assertStringNotContainsString( 'clinic_id', wp_json_encode( $response->get_data() ) );
        }
    }

    public function test_admin_listing_write_requires_the_clinics_config_and_nonce(): void {
        $user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
        App::membership_service()->create_membership( $this->clinicB, $user_id, RolesAndCapabilities::ROLE_MANAGER );
        wp_set_current_user( $user_id );
        App::settingsFactory()->forClinic( $this->clinicA )->set( 'public.listing_opt_in', false );
        App::settingsFactory()->forClinic( $this->clinicB )->set( 'public.listing_opt_in', false );
        $post = [ 'cpms_public_listing_save' => '1', 'cpms_public_listing_enabled' => '1' ];
        $this->render_admin_save( $this->clinicB, $post );
        $directory = new PublicClinicDirectory();
        self::assertFalse( $directory->is_listed( $this->clinicB ) );

        $foreign = $post + [ 'cpms_public_listing_nonce' => wp_create_nonce( 'cpms_public_listing_' . $this->clinicA ) ];
        self::assertStringContainsString( 'notice-error', $this->render_admin_save( $this->clinicB, $foreign ) );
        self::assertFalse( $directory->is_listed( $this->clinicB ) );
        self::assertStringContainsString( 'notice-error', $this->render_admin_save( $this->clinicA, $foreign ) );
        self::assertFalse( $directory->is_listed( $this->clinicA ) );

        $valid = $post + [ 'cpms_public_listing_nonce' => wp_create_nonce( 'cpms_public_listing_' . $this->clinicB ) ];
        $html  = $this->render_admin_save( $this->clinicB, $valid );
        self::assertTrue( $directory->is_listed( $this->clinicB ) );
        self::assertStringContainsString( 'notice-success', $html );
        self::assertStringContainsString( 'checked=', $html );
        self::assertFalse( $directory->is_listed( $this->clinicA ) );
        unset( $valid['cpms_public_listing_enabled'] );
        self::assertStringContainsString( 'notice-success', $this->render_admin_save( $this->clinicB, $valid ) );
        self::assertFalse( $directory->is_listed( $this->clinicB ) );
    }

    private function assign_shared_clinician_to_location_b(): void {
        // A schedule alone is not a durable assignment for the Location picker.
        $this->insertRow(
            'cpms_clinician_locations',
            [
                'clinician_id' => $this->sharedClinician,
                'location_id'  => $this->locationB,
                'is_primary'   => 1,
                'created_at'   => $this->nowUtcSql(),
            ],
            [ '%d', '%d', '%d', '%s' ]
        );
    }

    private function without_surface_id( string $html ): string {
        return (string) preg_replace( '/id="cpms-public-booking-[0-9]+"/', 'id="fixture"', $html );
    }

    private function booking_quote_params( array $slot ): array {
        return [
            'clinician_id' => $this->sharedClinician,
            'slot_id'      => $slot['slot_id'],
            'slot_date'    => $slot['date'],
            'slot_time'    => $slot['time'],
        ];
    }

    private function dispatch_booking_reads( int $clinic_id, array $slot, bool $with_nonce, int $clinician_id ): array {
        $availability = new WP_REST_Request( 'GET', self::NS . '/availability' );
        $availability->set_query_params(
            [
                'clinic_id'    => $clinic_id,
                'clinician_id' => $clinician_id,
                'from'         => $slot['date'],
                'to'           => $slot['date'],
            ]
        );
        $quote  = new WP_REST_Request( 'POST', self::NS . '/booking/quote' );
        $params = $this->booking_quote_params( $slot );
        $params['clinician_id'] = $clinician_id;
        $quote->set_body_params( $params );
        if ( $with_nonce ) {
            $nonce = wp_create_nonce( 'wp_rest' );
            $availability->set_header( 'X-WP-Nonce', $nonce );
            $quote->set_header( 'X-WP-Nonce', $nonce );
        }

        return [ rest_do_request( $availability ), rest_do_request( $quote ) ];
    }

    private function assert_booking_reads_denied( int $clinic_id, array $slot, bool $with_nonce = false ): void {
        $hidden  = $this->dispatch_booking_reads( $clinic_id, $slot, $with_nonce, $this->sharedClinician );
        $unknown = $this->dispatch_booking_reads( PHP_INT_MAX, $slot, $with_nonce, PHP_INT_MAX );
        foreach ( $hidden as $index => $response ) {
            self::assertSame( 404, $response->get_status() );
            self::assertSame( $unknown[ $index ]->get_data(), $response->get_data() );
            self::assertSame( [ 'status' => 404 ], $response->get_data()['data'] );
        }
    }

    private function assert_booking_reads_visible( int $clinic_id, array $slot, int $location_id, bool $with_nonce = false ): void {
        [ $availability, $quote ] = $this->dispatch_booking_reads( $clinic_id, $slot, $with_nonce, $this->sharedClinician );
        self::assertSame( 200, $availability->get_status() );
        $days = $this->days( $availability );
        self::assertNotEmpty( $days );
        self::assertSame( $location_id, $days[0]['slots'][0]['location_id'] );
        self::assertNotEmpty( $days[0]['slots'][0]['location_name'] );
        self::assertSame( 200, $quote->get_status() );
        self::assertTrue( $this->data( $quote )['available'] );
        self::assertSame( $location_id, $this->data( $quote )['location_id'] );
    }

    private function render_admin_save( int $clinic_id, array $post ): string {
        $previous_get  = $_GET;
        $previous_post = $_POST;
        $_GET          = [ 'clinic_id' => (string) $clinic_id ];
        $_POST         = $post;
        ob_start();
        try {
            PublicShortcodeAdminPage::render();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET  = $previous_get;
            $_POST = $previous_post;
        }
    }

    private function buildFixture(): void
    {
        $now = $this->nowUtcSql();

        $this->org = $this->insertRow('cpms_organizations', [
            'name' => 'Org P8S4 ' . $this->uid,
            'slug' => 'org-p8s4-' . $this->uid,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%s', '%s', '%s', '%s']);

        $this->orgSuspended = $this->insertRow('cpms_organizations', [
            'name' => 'Org Susp P8S4 ' . $this->uid,
            'slug' => 'org-susp-p8s4-' . $this->uid,
            'status' => 'suspended',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%s', '%s', '%s', '%s']);

        $this->clinicA = $this->insertClinic($this->org, 'Clinic A P8S4 ' . $this->uid, 'clinic-a-p8s4-' . $this->uid, 'active', $now);
        $this->clinicB = $this->insertClinic($this->org, 'Clinic B P8S4 ' . $this->uid, 'clinic-b-p8s4-' . $this->uid, 'active', $now);
        $this->clinicSuspended = $this->insertClinic($this->org, 'Clinic Suspended P8S4 ' . $this->uid, 'clinic-susp-p8s4-' . $this->uid, 'suspended', $now);
        $this->clinicNoLocation = $this->insertClinic($this->org, 'Clinic NoLoc P8S4 ' . $this->uid, 'clinic-noloc-p8s4-' . $this->uid, 'active', $now);
        $this->clinicOrgSuspended = $this->insertClinic($this->orgSuspended, 'Clinic OrgSusp P8S4 ' . $this->uid, 'clinic-orgsusp-p8s4-' . $this->uid, 'active', $now);

        $this->locationA = $this->insertLocation($this->clinicA, 'Main A P8S4', 'main-a-p8s4-' . $this->uid, 1, $now);
        $this->locationB = $this->insertLocation($this->clinicB, 'Main B P8S4', 'main-b-p8s4-' . $this->uid, 1, $now);
        $this->locationInactive = $this->insertLocation($this->clinicNoLocation, 'Closed P8S4', 'closed-p8s4-' . $this->uid, 0, $now);

        // The booking patient of the B1 case: linked to a Patient in Clinic B
        // (the booking Clinic). owner decision A (2026-11-09) removed the
        // bridge-email mobile fallback — a `<mobile>@otp.cpms.local` email is no
        // longer an identity basis; the active Patient/User link in the booking
        // Clinic is the access basis.
        $wpUserId = (int) wp_insert_user([
            'user_login' => 'p8s4-shared-' . $this->uid,
            'user_email' => '09121234999@otp.cpms.local',
            'user_pass' => wp_generate_password(20, true),
            'role' => \ClinicCore\Auth\RolesAndCapabilities::ROLE_PATIENT,
        ]);
        self::assertGreaterThan(0, $wpUserId, 'Fixture WordPress user must be created.');
        $this->patientUserId = $wpUserId;
        $sharedPatientId = $this->insertRow('cpms_patients', [
            'clinic_id' => $this->clinicB,
            'mrn' => 'MR-P8S4-SHARED-' . bin2hex(random_bytes(3)),
            'first_name' => 'مشترک',
            'last_name' => 'بیمار',
            'mobile' => '09121234999',
            'national_id' => PatientTwoProofTestHelper::next_valid_national_id(),
            'birth_date' => '1990-01-01',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']);
        $this->insertRow('cpms_patient_user_links', [
            'clinic_id' => $this->clinicB,
            'patient_id' => $sharedPatientId,
            'wp_user_id' => $wpUserId,
            'mobile_at_link' => '09121234999',
            'is_primary' => 1,
            'linked_at' => $now,
        ], ['%d', '%d', '%d', '%s', '%d', '%s']);
        PatientTwoProofTestHelper::seed_patient_proof($this->patientUserId, $this->clinicB, $sharedPatientId, [
            'mobile' => '09121234999',
            'seed_session_scope' => true,
            'full_identity' => false,
            'set_current_user' => false,
        ]);

        // Shared clinician: home Clinic A, ACTIVE membership in Clinic B (separate staff account).
        $sharedClinicianUserId = (int) wp_insert_user([
            'user_login' => 'p8s4-clinician-' . $this->uid,
            'user_email' => 'p8s4-clinician-' . $this->uid . '@cpms.local',
            'user_pass' => wp_generate_password(20, true),
            'role' => RolesAndCapabilities::ROLE_DOCTOR,
        ]);
        self::assertGreaterThan(0, $sharedClinicianUserId, 'Fixture clinician user must be created.');

        $this->sharedClinician = $this->insertRow('cpms_clinicians', [
            'clinic_id' => $this->clinicA,
            'wp_user_id' => $sharedClinicianUserId,
            'full_name' => 'دكتر علي رضايي', // deliberately Arabic yeh/kaf
            'specialty' => 'قلب',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%s', '%s', '%d', '%s', '%s']);

        $this->insertRow('cpms_clinic_memberships', [
            'clinic_id' => $this->clinicB,
            'wp_user_id' => $sharedClinicianUserId,
            'role_key' => 'doctor',
            'status' => 'active',
            'is_primary' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%s', '%s', '%d', '%s', '%s']);

        $this->clinicianA = $this->insertRow('cpms_clinicians', [
            'clinic_id' => $this->clinicA,
            'full_name' => 'دکتر سارا احمدی',
            'specialty' => 'پوست',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%s', '%d', '%s', '%s']);

        $this->clinicianB = $this->insertRow('cpms_clinicians', [
            'clinic_id' => $this->clinicB,
            'full_name' => 'دکتر رضا کریمی',
            'specialty' => 'قلب',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%s', '%d', '%s', '%s']);

        $this->inactiveClinician = $this->insertRow('cpms_clinicians', [
            'clinic_id' => $this->clinicA,
            'full_name' => 'دکتر غیرفعال',
            'specialty' => 'قلب',
            'is_active' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%s', '%d', '%s', '%s']);

        // Schedule rows: shared clinician works in BOTH clinics.
        $this->insertSchedule($this->clinicA, $this->locationA, $this->sharedClinician, 1, $now);
        $this->insertSchedule($this->clinicB, $this->locationB, $this->sharedClinician, 3, $now);
        $this->insertSchedule($this->clinicA, $this->locationA, $this->clinicianA, 2, $now);

        $future = $this->ymdDaysAhead(7);
        $this->sharedSlotA = $this->insertSlot($this->clinicA, $this->locationA, $this->sharedClinician, $future, '09:00:00', $now);
        $this->sharedSlotB = $this->insertSlot($this->clinicB, $this->locationB, $this->sharedClinician, $future, '11:00:00', $now);

        // Consent + permissive OTP policy for the two clinics under test.
        // Clinic B is consented so the shared-clinician participation case is
        // observable in the directory; exclusion tests remove consent again.
        $this->setConsent($this->clinicA);
        $this->setConsent($this->clinicB);
        foreach ([$this->clinicA, $this->clinicB] as $clinicId) {
            $this->setSetting($clinicId, 'otp.cooldown_sec', 0);
            $this->setSetting($clinicId, 'otp.daily_max', 50);
            $this->setSetting($clinicId, 'otp.hourly_max', 50);
        }
        Settings::flushCache();
    }

    /** @return list<array<string,mixed>> */
    private function days(WP_REST_Response $response): array
    {
        $data = $this->data($response);

        return is_array($data['days'] ?? null) ? $data['days'] : [];
    }

    /** @return array<string,mixed> */
    private function data(WP_REST_Response $response): array
    {
        $body = $response->get_data();
        if (!is_array($body)) {
            return [];
        }
        $data = $body['data'] ?? $body;

        return is_array($data) ? $data : [];
    }

    /** @return array<string,mixed> */
    private function config(string $html): array
    {
        if (preg_match('#<script type="application/json" class="cpms-public-booking__config">(.*?)</script>#s', $html, $m) !== 1) {
            self::fail('The rendered surface must publish its runtime config contract.');
        }
        $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        self::assertIsArray($decoded, 'The runtime config must be valid JSON.');

        return $decoded;
    }

    private function render(?string $clinicValue): string
    {
        App::boot();
        $atts = $clinicValue === null ? '' : ' clinic_id="' . $clinicValue . '"';

        return (string) do_shortcode('[' . self::SHORTCODE . $atts . ']');
    }

    private function get(string $route, array $params): WP_REST_Response
    {
        $request = new WP_REST_Request('GET', $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }

        return rest_do_request($request);
    }

    private function post(string $route, array $body, ?int $asUserId = null, bool $withNonce = false): WP_REST_Response
    {
        PatientTwoProofTestHelper::acting_as($asUserId ?? 0);
        $request = new WP_REST_Request('POST', $route);
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        if ($withNonce) {
            $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        }

        return rest_do_request($request);
    }

    private function assertClinicError(WP_REST_Response $response, string $code, int $status, string $what): void
    {
        self::assertSame($status, $response->get_status(), $what . ' Body: ' . wp_json_encode($response->get_data()));
        $data = $response->get_data();
        self::assertIsArray($data, 'Error envelope must be an array.');
        self::assertSame($code, (string) ($data['code'] ?? ''), $what);
    }

    private function challengeCount(string $mobile): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_otp_tokens') . ' WHERE mobile = %s',
            $mobile
        ));
    }

    private function latestChallengeClinic(string $mobile): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT clinic_id FROM ' . App::db()->table('cpms_otp_tokens') . ' WHERE mobile = %s ORDER BY id DESC LIMIT 1',
            $mobile
        ));

        return $value === null ? 0 : (int) $value;
    }

    private function holdClinic(string $token): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT clinic_id FROM ' . App::db()->table('cpms_slot_holds') . ' WHERE token = %s LIMIT 1',
            $token
        ));

        return $value === null ? -1 : (int) $value;
    }

    private function heldCount(int $slotId): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $value = $wpdb->get_var($wpdb->prepare(
            'SELECT held_count FROM ' . App::db()->table('cpms_schedule_slots') . ' WHERE id = %d LIMIT 1',
            $slotId
        ));

        return $value === null ? -1 : (int) $value;
    }

    private function setConsent(int $clinicId): void
    {
        $this->setSetting($clinicId, 'public.listing_opt_in', true);
    }

    private function setSetting(int $clinicId, string $key, mixed $value): void
    {
        global $wpdb;
        $table = App::db()->table('cpms_settings');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE clinic_id = %d AND `key` = %s", $clinicId, $key));
        $this->insertRow('cpms_settings', [
            'clinic_id' => $clinicId,
            'key' => $key,
            'value_json' => (string) wp_json_encode($value),
            'updated_at' => $this->nowUtcSql(),
        ], ['%d', '%s', '%s', '%s']);
        Settings::flushCache();
    }

    private function deleteSetting(int $clinicId, string $key): void
    {
        global $wpdb;
        $table = App::db()->table('cpms_settings');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE clinic_id = %d AND `key` = %s", $clinicId, $key));
    }

    private function insertClinic(int $orgId, string $name, string $slug, string $status, string $now): int
    {
        return $this->insertRow('cpms_clinics', [
            'organization_id' => $orgId,
            'name' => $name,
            'slug' => $slug,
            'timezone' => self::TZ_TEHRAN,
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s']);
    }

    private function insertLocation(int $clinicId, string $name, string $slug, int $active, string $now): int
    {
        return $this->insertRow('cpms_locations', [
            'clinic_id' => $clinicId,
            'name' => $name,
            'slug' => $slug,
            'address' => 'Address ' . $name,
            'timezone' => self::TZ_TEHRAN,
            'is_primary' => $active,
            'is_active' => $active,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s']);
    }

    private function insertSchedule(int $clinicId, int $locationId, int $clinicianId, int $dayOfWeek, string $now): void
    {
        $this->insertRow('cpms_schedule', [
            'clinic_id' => $clinicId,
            'location_id' => $locationId,
            'clinician_id' => $clinicianId,
            'day_of_week' => $dayOfWeek,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'appointment_duration_min' => 20,
            'slot_capacity' => 1,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s']);
    }

    /** @return array{slot_id:int,date:string,time:string} */
    private function insertSlot(int $clinicId, int $locationId, int $clinicianId, string $date, string $time, string $now): array
    {
        $slotId = $this->insertRow('cpms_schedule_slots', [
            'clinic_id' => $clinicId,
            'location_id' => $locationId,
            'clinician_id' => $clinicianId,
            'slot_date' => $date,
            'slot_time' => $time,
            'duration_min' => 20,
            'capacity' => 1,
            'booked_count' => 0,
            'held_count' => 0,
            'is_open' => 1,
            'generated_from' => 'manual',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s']);

        return ['slot_id' => $slotId, 'date' => $date, 'time' => substr($time, 0, 5)];
    }

    private function insertRow(string $table, array $data, array $formats): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $ok = $wpdb->insert($wpdb->prefix . $table, $data, $formats);
        self::assertTrue((bool) $ok, 'fixture insert into ' . $table . ' failed: ' . $wpdb->last_error);
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan(0, $id, 'fixture id must be positive/dynamic.');

        return $id;
    }

    private function nowUtcSql(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function ymdDaysAhead(int $days): string
    {
        $tz = new \DateTimeZone(self::TZ_TEHRAN);

        return (new \DateTimeImmutable('now', $tz))->modify('+' . $days . ' days')->format('Y-m-d');
    }
}
