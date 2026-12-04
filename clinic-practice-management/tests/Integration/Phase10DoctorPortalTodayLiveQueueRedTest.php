<?php
/**
 * Phase 10 Slice 1 — Independent Doctor Portal Today + Live Queue — GREEN
 *
 * Owner decision FINAL (2026-09-23):
 * After trusted Clinic scope established, operational Location must be explicitly and securely resolved.
 * - 0 eligible Locations => empty Today/Queue projection (no tenant data)
 * - 1 or more eligible => explicit Location selection REQUIRED — no sole/first/primary fallback
 * - inactive Locations are eligible only for this doctor's pending/confirmed appointments or active Visits;
 *   foreign, unassigned, or inactive without continuity fails closed (CLINIC_SCOPE_UNAVAILABLE 403)
 * - raw location_id selector only, NEVER authority
 * Authority = authenticated WP user + active Clinic membership + explicitly
 * trusted Clinic + eligible Location assignment + explicit operational Location
 * Selected Location = source of truth for today meaning, timezone, Today summary, Live Queue filtering
 *
 * Reuses: RestClinicContext (X-CPMS-Clinic-Id / X-CPMS-Location-Id), TrustedClinicEstablisher, ScopeContext/ClinicScope, membership_locations, MembershipRepository
 * Error-contract: omitted Location => CLINIC_SCOPE_REQUIRED 400 with field
 * location_id/reason location_required; foreign/unassigned/inactive without
 * continuity => UNAVAILABLE 403; invalid selectors => VALIDATION_FAILED 422.
 * No new canonical LOCATION_SCOPE_REQUIRED.
 *
 * Operational day: persisted eligible Location IANA timezone + current instant (via VisitService::nowUtc seam + filter cpms_visit_now_utc) => Y-m-d, no Clinic/WP/PHP/browser/Tehran/first fallback, no frozen gmdate
 *
 * This file was RED documenting missing portal + cross-Location leakage + gmdate defect; now GREEN after implementation.
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class Phase10DoctorPortalTodayLiveQueueRedTest extends WP_UnitTestCase
{
    private const REST_NS = 'clinic/v1';
    private const LEGACY_PAGE = 'cpms-doctor';
    private const SHELL_TOKEN = 'cpms-doctor-portal-shell';
    private const FORBIDDEN_KEYS = ['clinic_id','patient_id','user_id','wp_user_id','role','roles','clinician_id','location_id','organization_id','org_id'];

    private const FIXED_UTC = '2026-03-14 10:00:00';
    private const FIXED_UTC_DATE = '2026-03-14';
    private const FIXED_K_DATE = '2026-03-15';
    private const FIXED_M_DATE = '2026-03-13';
    private const TZ_K = 'Pacific/Kiritimati';
    private const TZ_M = 'Pacific/Midway';
    private const TZ_TEHRAN = 'Asia/Tehran';

    private $filterCb = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        App::migrations()->migrate();

        // Deterministic clock seam for operational day
        $fixed = new \DateTimeImmutable(self::FIXED_UTC, new \DateTimeZone('UTC'));
        VisitService::setTestNowUtc($fixed);
        $this->filterCb = static function () use ($fixed): \DateTimeImmutable {
            return $fixed;
        };
        add_filter('cpms_visit_now_utc', $this->filterCb);
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        $_GET = []; $_POST = []; $_REQUEST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        VisitService::setTestNowUtc(null);
        if ($this->filterCb !== null) {
            remove_filter('cpms_visit_now_utc', $this->filterCb);
            $this->filterCb = null;
        }
        parent::tearDown();
    }

    // A — independent standalone shell — GREEN after implementation
    public function testA_IndependentDoctorPortalShellExists(): void
    {
        $fx = $this->makeDoctor('A');
        $this->assertTodayPath($fx['doctor'], 1);

        $url = $this->tryResolveDoctorPortalUrl();
        self::assertNotNull($url, 'Phase 10 A: independent Doctor Portal frontend entry must exist (WP Page + template_include 99 + plugin-owned full-doc shell). Head='.$this->headSha());
        $html = $this->renderPortal($fx['doctor'], $url);
        $this->assertDoctorShell($html);
    }

    public function testDoctorPortalRequiresExplicitClinicAndLocationEvenWhenSole(): void
    {
        $fx = $this->makeDoctor('EXPLICIT');
        wp_set_current_user($fx['doctor']);

        // Bootstrap remains unscoped and lists only a clinician's authorized Clinic choices.
        $context = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/portal/context');
        self::assertSame(200, $context->get_status());
        $contextData = $this->payload($context);
        self::assertNull($contextData['current_clinic'] ?? null, 'Bootstrap must not infer a sole Clinic');
        self::assertNull($contextData['current_location'] ?? null, 'Bootstrap must not infer a sole Location');
        self::assertContains($fx['clinic'], array_map('intval', array_column($contextData['clinics'] ?? [], 'id')));

        // A Location selector cannot establish a Clinic; operational routes require both explicit selectors.
        $noClinic = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/today');
        self::assertSame(400, $noClinic->get_status());
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($noClinic));
        App::replaceExplicitScope(null);
        try {
            App::visitService()->todayForDoctorPortal($fx['doctor']);
            self::fail('Doctor Portal service must not consult a system-single Clinic fallback');
        } catch (\ClinicCore\Domain\Visits\VisitException $ex) {
            self::assertSame('CLINIC_SCOPE_REQUIRED', $ex->errorCode);
            self::assertSame('clinic_id', $ex->data['field'] ?? '');
        }
        $clinicOnly = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/today', [], [

            'X-CPMS-Clinic-Id' => (string) $fx['clinic'],
        ]);
        self::assertSame(400, $clinicOnly->get_status(), 'Sole eligible Location is not inferred');
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($clinicOnly));

        $scopedToday = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/today', [], [
            'X-CPMS-Clinic-Id'   => (string) $fx['clinic'],
            'X-CPMS-Location-Id' => (string) $fx['location'],
        ]);
        self::assertSame(200, $scopedToday->get_status());
        self::assertSame($fx['location'], (int) ($this->payload($scopedToday)['location_id'] ?? 0));

        $noClinicLocations = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/portal/locations');
        self::assertSame(400, $noClinicLocations->get_status());
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($noClinicLocations));
        $locations = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/portal/locations', [
            'clinic_id' => $fx['clinic'],
        ]);
        self::assertSame(200, $locations->get_status());
        $locationIds = array_map(
            'intval',
            array_column($this->payload($locations)['locations'] ?? [], 'id')
        );
        self::assertSame([$fx['location']], $locationIds);

        $conflictingLocation = $this->dispatch(
            'GET',
            '/' . self::REST_NS . '/doctor/portal/visits/999999/record',
            [ 'location_id' => $fx['location'] + 1000000 ],
            [
                'X-CPMS-Clinic-Id'   => (string) $fx['clinic'],
                'X-CPMS-Location-Id' => (string) $fx['location'],
            ]
        );
        self::assertSame(422, $conflictingLocation->get_status(), 'Header/query Location disagreement fails closed after endpoint authorization');
        self::assertSame('CLINIC_VALIDATION_FAILED', $this->errCode($conflictingLocation));

        // WP Administrator alone does not become a clinical actor.
        $admin = $this->makeUser('portal_admin', 'administrator');
        wp_set_current_user($admin);
        $adminContext = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/portal/context');
        self::assertSame(403, $adminContext->get_status());
        $adminToday = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/today', [], [
            'X-CPMS-Clinic-Id'   => (string) $fx['clinic'],
            'X-CPMS-Location-Id' => (string) $fx['location'],
        ]);
        self::assertSame(403, $adminToday->get_status());

        // Explicit membership DENY remains stronger than the Doctor role preset.
        $denied = $this->makeDoctor('DENY');
        $membershipId = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_clinic_memberships')
                . ' WHERE wp_user_id = %d AND clinic_id = %d AND status = %s LIMIT 1',
            [ $denied['doctor'], $denied['clinic'], 'active' ]
        );
        self::assertGreaterThan(0, $membershipId);
        App::membership_service()->set_capability($membershipId, RolesAndCapabilities::QUEUE_READ, 'deny');
        wp_set_current_user($denied['doctor']);
        $deniedContext = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/portal/context');
        self::assertSame(200, $deniedContext->get_status());
        $deniedClinicIds = array_map(
            'intval',
            array_column($this->payload($deniedContext)['clinics'] ?? [], 'id')
        );
        self::assertNotContains($denied['clinic'], $deniedClinicIds);
        $deniedToday = $this->dispatch('GET', '/' . self::REST_NS . '/doctor/today', [], [
            'X-CPMS-Clinic-Id'   => (string) $denied['clinic'],
            'X-CPMS-Location-Id' => (string) $denied['location'],
        ]);
        self::assertSame(
            403,
            $deniedToday->get_status(),
            'Explicit Clinic DENY wins over role preset on the operational path'
        );

        // Endpoint capability DENY must precede Location membership/eligibility
        // validation; a denied doctor must not distinguish a bad Location selector.
        App::membership_service()->set_capability($membershipId, RolesAndCapabilities::MEDICAL_READ, 'deny');
        $deniedWorkspace = $this->dispatch(
            'GET',
            '/' . self::REST_NS . '/doctor/portal/visits/999999/record',
            [],
            [
                'X-CPMS-Clinic-Id'   => (string) $denied['clinic'],
                'X-CPMS-Location-Id' => (string) ($denied['location'] + 1000000),
            ]
        );
        self::assertSame(403, $deniedWorkspace->get_status());
        self::assertSame('CLINIC_PERMISSION_DENIED', $this->errCode($deniedWorkspace), 'Endpoint capability denial must win before invalid Location validation');
    }

    public function testDoctorPortalContinuesOnlyExistingWorkAtInactiveLocations(): void
    {
        $fx = $this->makeDoctor('CONTINUITY');
        $inactiveLocation = $this->insertLocation(
            $fx['clinic'],
            'Continuity Location',
            'continuity-' . bin2hex(random_bytes(3)),
            self::TZ_TEHRAN,
            0
        );
        $patient = $this->insertPatient(
            'MR-CONTINUITY-' . bin2hex(random_bytes(2)),
            '0912' . sprintf('%07d', random_int(1000000, 9999999)),
            $fx['clinic']
        );
        $slot = $this->insertSlot( $fx['clinic'], $inactiveLocation, $fx['clinician'], self::FIXED_UTC_DATE, '10:30:00' );
        $appointment = $this->insertAppointment(
            $fx['clinic'],
            $inactiveLocation,
            'CONT-' . bin2hex(random_bytes(3)),
            $patient,
            $fx['clinician'],
            $slot,
            self::FIXED_UTC_DATE,
            '10:30:00',
            0
        );
        $visit = $this->insertVisitWithAppointment(
            $patient,
            $fx['clinician'],
            $fx['clinic'],
            $inactiveLocation,
            $appointment,
            'waiting',
            self::FIXED_UTC_DATE,
            '10:30:00'
        );
        $this->linkAppointmentVisit( $appointment, $visit );

        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'cpms_locations', [ 'is_active' => 0 ], [ 'id' => $inactiveLocation ] );
        self::assertSame(
            0,
            (int) App::db()->fetchValue( 'SELECT is_active FROM ' . App::db()->table( 'cpms_locations' ) . ' WHERE id = %d', [ $inactiveLocation ] ),
            'Continuity fixture Location is durably inactive'
        );

        wp_set_current_user( $fx['doctor'] );
        $locationChoices = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/portal/locations', [ 'clinic_id' => $fx['clinic'] ] );
        self::assertSame( 200, $locationChoices->get_status() );
        $locationRows = $this->payload( $locationChoices )['locations'] ?? [];
        $continuityChoice = null;
        foreach ( $locationRows as $row ) {
            if ( (int) ( $row['id'] ?? 0 ) === $inactiveLocation ) {
                $continuityChoice = $row;
                break;
            }
        }
        self::assertIsArray( $continuityChoice, 'An inactive Location with this doctor’s actionable appointment remains explicitly selectable' );
        self::assertFalse( $continuityChoice['is_active'], 'The Portal identifies the Location as inactive' );

        $headers = [
            'X-CPMS-Clinic-Id'   => (string) $fx['clinic'],
            'X-CPMS-Location-Id' => (string) $inactiveLocation,
        ];
        $context = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/portal/context', [], $headers );
        self::assertSame( 200, $context->get_status(), 'Explicit continuity context remains available' );
        self::assertFalse( $this->payload( $context )['current_location']['is_active'] ?? true );

        $today = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/today', [], $headers );
        self::assertSame( 200, $today->get_status(), 'Existing appointment and Visit remain visible in Doctor Portal Today' );
        $todayData = $this->payload( $today );
        self::assertSame( $inactiveLocation, (int) ( $todayData['location_id'] ?? 0 ) );
        self::assertSame( [ $appointment ], $this->appointmentIds( $todayData ) );
        self::assertContains( $visit, array_map( 'intval', array_column( $todayData['queue'] ?? [], 'id' ) ) );

        // The modern Portal queue aliases are served by QueueController, which
        // needs RestClinicContext's post-permission scope binder too.
        $portalToday = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/portal/today', [], $headers );
        self::assertSame( 200, $portalToday->get_status(), 'Modern Today alias receives explicit Clinic/Location scope' );
        self::assertSame( $inactiveLocation, (int) ( $this->payload( $portalToday )['location_id'] ?? 0 ) );
        $portalEvents = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/portal/rt/queue', [ 'since' => 0 ], $headers );
        self::assertSame( 200, $portalEvents->get_status(), 'Modern live-queue alias receives the same explicit scope' );

        $record = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/portal/visits/' . $visit . '/record', [], $headers );
        self::assertSame( 200, $record->get_status(), 'The exact active Visit remains available to its doctor at the inactive Location' );
        $called = $this->dispatch( 'POST', '/' . self::REST_NS . '/doctor/portal/visits/' . $visit . '/call', [], $headers );
        self::assertSame( 200, $called->get_status(), 'Existing queue treatment workflow continues after Location deactivation' );
        self::assertSame( 'called', $this->payload( $called )['status'] ?? null );
        $started = $this->dispatch( 'POST', '/' . self::REST_NS . '/doctor/portal/visits/' . $visit . '/start', [], $headers );
        self::assertSame( 200, $started->get_status(), 'An active Visit can proceed into consultation at its historical Location' );
        self::assertSame( 'in_consultation', $this->payload( $started )['status'] ?? null );

        // A pending/confirmed appointment is enough to list the Location and
        // its daily appointment, but not enough to reopen an unrelated Visit.
        $appointmentOnlyLocation = $this->insertLocation(
            $fx['clinic'],
            'Appointment-only Location',
            'appointment-only-' . bin2hex( random_bytes( 3 ) ),
            self::TZ_TEHRAN,
            0
        );
        $appointmentOnlyPatient = $this->insertPatient(
            'MR-APPT-ONLY-' . bin2hex( random_bytes( 2 ) ),
            '0912' . sprintf( '%07d', random_int( 1000000, 9999999 ) ),
            $fx['clinic']
        );
        $appointmentOnlySlot = $this->insertSlot(
            $fx['clinic'],
            $appointmentOnlyLocation,
            $fx['clinician'],
            self::FIXED_UTC_DATE,
            '13:30:00'
        );
        $appointmentOnlyAppointment = $this->insertAppointment(
            $fx['clinic'],
            $appointmentOnlyLocation,
            'APPT-ONLY-' . bin2hex( random_bytes( 3 ) ),
            $appointmentOnlyPatient,
            $fx['clinician'],
            $appointmentOnlySlot,
            self::FIXED_UTC_DATE,
            '13:30:00',
            0
        );
        $wpdb->update( $wpdb->prefix . 'cpms_locations', [ 'is_active' => 0 ], [ 'id' => $appointmentOnlyLocation ] );
        self::assertSame(
            0,
            (int) App::db()->fetchValue(
                'SELECT is_active FROM ' . App::db()->table( 'cpms_locations' ) . ' WHERE id = %d',
                [ $appointmentOnlyLocation ]
            ),
            'Appointment-only continuity fixture Location is durably inactive'
        );
        $appointmentOnlyHeaders = [
            'X-CPMS-Clinic-Id'   => (string) $fx['clinic'],
            'X-CPMS-Location-Id' => (string) $appointmentOnlyLocation,
        ];
        $appointmentOnlyToday = $this->dispatch(
            'GET',
            '/' . self::REST_NS . '/doctor/today',
            [],
            $appointmentOnlyHeaders
        );
        self::assertSame( 200, $appointmentOnlyToday->get_status(), 'A confirmed appointment alone keeps its inactive Location selectable for Today' );
        self::assertSame(
            [ $appointmentOnlyAppointment ],
            $this->appointmentIds( $this->payload( $appointmentOnlyToday ) ),
            'Appointment-only continuity exposes only the appointment scoped to that Location'
        );
        self::assertSame( [], $this->payload( $appointmentOnlyToday )['queue'] ?? [], 'An appointment alone creates no live Visit queue row' );
        $unrelatedVisit = $this->dispatch(
            'GET',
            '/' . self::REST_NS . '/doctor/portal/visits/' . $visit . '/record',
            [],
            $appointmentOnlyHeaders
        );
        self::assertSame( 403, $unrelatedVisit->get_status(), 'A different active Visit cannot be reopened via appointment-only Location continuity' );
        self::assertSame( 'CLINIC_SCOPE_UNAVAILABLE', $this->errCode( $unrelatedVisit ) );

        $sharedQueue = $this->dispatch( 'GET', '/' . self::REST_NS . '/queue', [], $headers );
        self::assertSame( 403, $sharedQueue->get_status(), 'Generic staff queue scope remains active-Location-only' );
        self::assertSame( 'CLINIC_SCOPE_UNAVAILABLE', $this->errCode( $sharedQueue ) );

        // An inactive Location with only a completed appointment is not an active continuity grant.
        $closedLocation = $this->insertLocation(
            $fx['clinic'],
            'Closed Location',
            'closed-' . bin2hex(random_bytes(3)),
            self::TZ_TEHRAN,
            0
        );
        $closedPatient = $this->insertPatient(
            'MR-CLOSED-' . bin2hex(random_bytes(2)),
            '0912' . sprintf('%07d', random_int(1000000, 9999999)),
            $fx['clinic']
        );
        $closedSlot = $this->insertSlot( $fx['clinic'], $closedLocation, $fx['clinician'], self::FIXED_UTC_DATE, '11:30:00' );
        $closedAppointment = $this->insertAppointment(
            $fx['clinic'],
            $closedLocation,
            'CLOSED-' . bin2hex(random_bytes(3)),
            $closedPatient,
            $fx['clinician'],
            $closedSlot,
            self::FIXED_UTC_DATE,
            '11:30:00',
            0
        );
        $wpdb->update( $wpdb->prefix . 'cpms_appointments', [ 'status' => 'completed' ], [ 'id' => $closedAppointment ] );
        $wpdb->update( $wpdb->prefix . 'cpms_locations', [ 'is_active' => 0 ], [ 'id' => $closedLocation ] );

        $otherDoctor = $this->makeUser( 'continuity_other', RolesAndCapabilities::ROLE_DOCTOR );
        $otherClinician = $this->insertClinician( 'Dr Continuity Other', $fx['clinic'], 1, $otherDoctor );
        cpms_test_seed_membership( $otherDoctor, $fx['clinic'], 'cpms_doctor' );
        $otherLocation = $this->insertLocation(
            $fx['clinic'],
            'Other Doctor Location',
            'other-doc-' . bin2hex(random_bytes(3)),
            self::TZ_TEHRAN,
            0
        );
        $otherPatient = $this->insertPatient(
            'MR-OTHER-' . bin2hex(random_bytes(2)),
            '0912' . sprintf('%07d', random_int(1000000, 9999999)),
            $fx['clinic']
        );
        $otherSlot = $this->insertSlot( $fx['clinic'], $otherLocation, $otherClinician, self::FIXED_UTC_DATE, '12:30:00' );
        $this->insertAppointment(
            $fx['clinic'],
            $otherLocation,
            'OTHER-' . bin2hex(random_bytes(3)),
            $otherPatient,
            $otherClinician,
            $otherSlot,
            self::FIXED_UTC_DATE,
            '12:30:00',
            0
        );
        $wpdb->update( $wpdb->prefix . 'cpms_locations', [ 'is_active' => 0 ], [ 'id' => $otherLocation ] );

        $locationChoices = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/portal/locations', [ 'clinic_id' => $fx['clinic'] ] );
        self::assertSame( 200, $locationChoices->get_status() );
        $eligibleIds = array_map( 'intval', array_column( $this->payload( $locationChoices )['locations'] ?? [], 'id' ) );
        self::assertNotContains( $closedLocation, $eligibleIds, 'Completed appointment alone does not keep a deactivated Location in the operational choices' );
        self::assertNotContains( $otherLocation, $eligibleIds, 'Another doctor’s appointment cannot create continuity for this doctor' );
        foreach ( [ $closedLocation, $otherLocation ] as $deniedLocation ) {
            $denied = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/today', [], [
                'X-CPMS-Clinic-Id'   => (string) $fx['clinic'],
                'X-CPMS-Location-Id' => (string) $deniedLocation,
            ] );
            self::assertSame( 403, $denied->get_status(), 'No active appointment/Visit for this doctor means inactive Location selection is denied' );
        }

        // A location-scoped membership still excludes an assigned-to-nobody
        // inactive Location even when its clinician has an active Visit there.
        $scopedDoctor = $this->makeUser( 'continuity_scoped', RolesAndCapabilities::ROLE_DOCTOR );
        $scopedClinician = $this->insertClinician( 'Dr Continuity Scoped', $fx['clinic'], 1, $scopedDoctor );
        $membershipId = cpms_test_seed_membership( $scopedDoctor, $fx['clinic'], 'cpms_doctor' );
        App::membership_service()->set_scope_mode( $membershipId, 'location', [ $fx['location'] ] );
        $unassignedLocation = $this->insertLocation(
            $fx['clinic'],
            'Unassigned Continuity Location',
            'unassigned-continuity-' . bin2hex(random_bytes(3)),
            self::TZ_TEHRAN,
            0
        );
        $scopedPatient = $this->insertPatient(
            'MR-SCOPED-' . bin2hex(random_bytes(2)),
            '0912' . sprintf('%07d', random_int(1000000, 9999999)),
            $fx['clinic']
        );
        $this->insertVisit( $scopedPatient, $scopedClinician, $fx['clinic'], $unassignedLocation, 'in_consultation', self::FIXED_UTC_DATE, '13:30:00' );
        $wpdb->update( $wpdb->prefix . 'cpms_locations', [ 'is_active' => 0 ], [ 'id' => $unassignedLocation ] );
        wp_set_current_user( $scopedDoctor );
        $scopedChoices = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/portal/locations', [ 'clinic_id' => $fx['clinic'] ] );
        self::assertSame( 200, $scopedChoices->get_status() );
        $scopedIds = array_map( 'intval', array_column( $this->payload( $scopedChoices )['locations'] ?? [], 'id' ) );
        self::assertContains( $fx['location'], $scopedIds, 'Location assignment remains visible' );
        self::assertNotContains( $unassignedLocation, $scopedIds, 'Active Visit does not override the membership Location assignment' );
        $unassignedToday = $this->dispatch( 'GET', '/' . self::REST_NS . '/doctor/today', [], [
            'X-CPMS-Clinic-Id'   => (string) $fx['clinic'],
            'X-CPMS-Location-Id' => (string) $unassignedLocation,
        ] );
        self::assertSame( 403, $unassignedToday->get_status(), 'An inactive unassigned Location cannot be selected for Portal Today' );
    }

    // B — doctor identity fail-closed — backend guard PASS
    public function testB_DoctorIdentityFailClosed(): void
    {
        $fx = $this->makeDoctor('B');
        $this->assertTodayPath($fx['doctor'], 1);
        self::assertNotSame($fx['doctor'], $fx['clinician'], 'B: WP user ID != clinician ID');

        $orphan = $this->makeUser('b_orphan', RolesAndCapabilities::ROLE_DOCTOR);
        wp_set_current_user($orphan);
        App::replaceExplicitScope(ClinicScope::forClinic(1));
        try { $today = App::visitService()->today($orphan); } finally { App::replaceExplicitScope(null); }
        self::assertSame([], $today['queue'], 'B positive: unlinked doctor empty not clinic-wide');
        self::assertSame(0, $today['stats']['total']);

        $inactiveUser = $this->makeUser('b_inactive', RolesAndCapabilities::ROLE_DOCTOR);
        $this->insertClinician('Dr B Inactive', 1, 0, $inactiveUser);
        wp_set_current_user($inactiveUser);
        App::replaceExplicitScope(ClinicScope::forClinic(1));
        try { $todayInactive = App::visitService()->today($inactiveUser); } finally { App::replaceExplicitScope(null); }
        self::assertSame([], $todayInactive['queue'], 'B positive: inactive clinician empty');

        $sec = $this->makeUser('b_sec', RolesAndCapabilities::ROLE_SECRETARY);
        cpms_test_seed_membership($sec, 1, 'cpms_secretary');
        self::assertTrue(user_can($sec, RolesAndCapabilities::QUEUE_READ), 'B positive: secretary has QUEUE_READ');
        self::assertFalse(user_can($sec, RolesAndCapabilities::ROLE_DOCTOR) && $this->hasActiveClinician($sec), 'B positive: secretary not doctor identity');
    }

    // C — multi-Clinic trusted scope 0/1/N — backend guard PASS
    public function testC_MultiClinicTrustedScope(): void
    {
        $fx = $this->makeMultiClinic('C');
        $this->assertTodayPath($fx['doctor'], $fx['clinic_a']);

        $noMem = $this->makeUser('c_nomem', RolesAndCapabilities::ROLE_DOCTOR);
        wp_set_current_user($noMem);
        $r0 = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$fx['clinic_a']]);
        self::assertSame(403, $r0->get_status(), 'C: 0 membership => UNAVAILABLE 403');
        self::assertSame('CLINIC_PERMISSION_DENIED', $this->errCode($r0));

        wp_set_current_user($fx['doctor']);
        $rN = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], []);
        self::assertSame(400, $rN->get_status(), 'C: N>1 without explicit => REQUIRED 400');
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($rN));

        $rA = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$fx['clinic_a']]);
        self::assertSame(200, $rA->get_status(), 'C: valid Clinic A => 200');
        $rB = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$fx['clinic_b']]);
        self::assertSame(200, $rB->get_status(), 'C: valid Clinic B => 200');

        $foreign = $this->insertClinic('C foreign', 'c-foreign-'.bin2hex(random_bytes(2)));
        $rF = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$foreign]);
        self::assertSame(403, $rF->get_status(), 'C: foreign => UNAVAILABLE 403');
        self::assertSame('CLINIC_PERMISSION_DENIED', $this->errCode($rF));
    }

    // D — professional scope own doctor+trusted Clinic — backend guard PASS (uses fixed date)
    public function testD_DoctorProfessionalScoping(): void
    {
        $fx = $this->makeDoctor('D');
        $this->assertTodayPath($fx['doctor'], 1);

        $doctorB = $this->makeUser('d_doc_b', RolesAndCapabilities::ROLE_DOCTOR);
        $clinicianB = $this->insertClinician('Dr D B', 1, 1, $doctorB);
        cpms_test_seed_membership($doctorB, 1, 'cpms_doctor');
        $pB = $this->insertPatient('MR-D-B', '09120000002', 1);
        $this->insertVisit($pB, $clinicianB, 1, $fx['location'], 'waiting', self::FIXED_UTC_DATE, '10:00:00');

        wp_set_current_user($fx['doctor']);
        App::replaceExplicitScope(ClinicScope::forClinic(1));
        try { $todayA = App::visitService()->today($fx['doctor']); } finally { App::replaceExplicitScope(null); }
        self::assertCount(1, $todayA['queue'], 'D: doctor A sees own only');
        self::assertSame($fx['clinician'], (int)$todayA['queue'][0]['clinician_id']);

        $rW = $this->dispatch('GET', '/'.self::REST_NS.'/queue', ['clinician_id'=>$clinicianB], ['X-CPMS-Clinic-Id'=>'1']);
        self::assertSame(200, $rW->get_status(), 'D: widen attempt still 200 but scoped');
        $payload = $this->payload($rW);
        $queue = $payload['queue'] ?? [];
        if ($queue !== []) {
            foreach ($queue as $row) {
                self::assertSame($fx['clinician'], (int)($row['clinician_id'] ?? 0), 'D: clinician_id param must NOT widen for doctor');
            }
        }

        $multi = $this->makeMultiClinic('D2');
        $sharedUser = $this->makeUser('d_shared', RolesAndCapabilities::ROLE_DOCTOR);
        $sharedClin = $this->insertClinician('Dr D Shared', $multi['clinic_a'], 1, $sharedUser);
        cpms_test_seed_membership($sharedUser, $multi['clinic_a'], 'cpms_doctor');
        cpms_test_seed_membership($sharedUser, $multi['clinic_b'], 'cpms_doctor');
        self::assertTrue((new MembershipRepository(App::db()))->clinician_participates_in($sharedClin, $multi['clinic_b']), 'D: participation via membership not home clinic_id');
    }

    // E — Today stats FR-18.2 — GREEN with Location-local day (fixed clock)
    public function testE_TodayStatsScope(): void
    {
        $fx = $this->makeDoctor('E');
        $this->assertTodayPath($fx['doctor'], 1);

        $p2 = $this->insertPatient('MR-E-2', '09120000003', 1);
        $this->insertVisit($p2, $fx['clinician'], 1, $fx['location'], 'waiting', self::FIXED_UTC_DATE, '11:00:00');

        wp_set_current_user($fx['doctor']);
        App::replaceExplicitScope(ClinicScope::forClinic(1));
        try { $today = App::visitService()->today($fx['doctor']); } finally { App::replaceExplicitScope(null); }

        self::assertArrayHasKey('date', $today);
        self::assertArrayHasKey('stats', $today);
        self::assertArrayHasKey('queue', $today);
        self::assertArrayHasKey('last_event_id', $today);
        foreach (['checked_in','waiting','called','in_consultation','total','appointments_today','walk_in_today'] as $f) {
            self::assertArrayHasKey($f, $today['stats'], 'E: FR-18.2 field '.$f);
        }
        // Operational day = Location timezone (Asia/Tehran) + fixed instant => 2026-03-14, not frozen gmdate real today
        self::assertSame(self::FIXED_UTC_DATE, $today['date'], 'E: operational day = Location timezone at fixed instant, not gmdate');
        self::assertGreaterThanOrEqual(2, $today['stats']['total'], 'E: total >=2 scoped to own doctor+trusted Clinic+Location');
    }

    // F — Location operational day + trusted Location selection — GREEN
    public function testF_LocationOperationalDayAndTrustedLocationSelection(): void
    {
        $utcInstant = new \DateTimeImmutable(self::FIXED_UTC, new \DateTimeZone('UTC'));
        $utcDate = $utcInstant->format('Y-m-d');
        $kDate = $utcInstant->setTimezone(new \DateTimeZone(self::TZ_K))->format('Y-m-d');
        $mDate = $utcInstant->setTimezone(new \DateTimeZone(self::TZ_M))->format('Y-m-d');
        $tehranDate = $utcInstant->setTimezone(new \DateTimeZone(self::TZ_TEHRAN))->format('Y-m-d');

        self::assertSame(self::FIXED_UTC_DATE, $utcDate);
        self::assertSame(self::FIXED_K_DATE, $kDate, 'F: Kiritimati next day');
        self::assertSame(self::FIXED_M_DATE, $mDate, 'F: Midway previous day');
        self::assertNotSame($utcDate, $kDate, 'F: UTC vs Kiritimati differ');
        self::assertNotSame($kDate, $tehranDate, 'F: Kiritimati != Tehran proves no hardcoded Tehran');

        $org = $this->insertOrg('F Org '.bin2hex(random_bytes(2)));
        $clinic = $this->insertClinicInOrg('F Clinic', 'f-clinic-'.bin2hex(random_bytes(2)), $org, self::TZ_K);
        $locK = $this->insertLocation($clinic, 'K Loc', 'f-loc-k-'.bin2hex(random_bytes(2)), self::TZ_K, 1);
        $locM = $this->insertLocation($clinic, 'M Loc', 'f-loc-m-'.bin2hex(random_bytes(2)), self::TZ_M, 0);

        $tzPersisted = App::db()->fetchValue('SELECT timezone FROM '.App::db()->table('cpms_locations').' WHERE id = %d', [$locK]);
        self::assertSame(self::TZ_K, $tzPersisted, 'F: Location timezone persisted');

        $doctor = $this->makeUser('f_doc', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician = $this->insertClinician('Dr F', $clinic, 1, $doctor);
        $membershipId = cpms_test_seed_membership($doctor, $clinic, 'cpms_doctor');
        $membershipRepo = new MembershipRepository(App::db());
        $activeLocs = App::db()->fetchAll('SELECT id FROM '.App::db()->table('cpms_locations').' WHERE clinic_id = %d AND is_active = 1', [$clinic]);
        self::assertCount(2, $activeLocs, 'F: clinic has 2 active Locations');

        $pK = $this->insertPatient('MR-F-K', '09120000101', $clinic);
        $pM = $this->insertPatient('MR-F-M', '09120000102', $clinic);
        $pUtc = $this->insertPatient('MR-F-UTC', '09120000103', $clinic);

        $this->insertVisit($pK, $clinician, $clinic, $locK, 'waiting', $kDate, '10:00:00');
        $this->insertVisit($pM, $clinician, $clinic, $locM, 'waiting', $mDate, '11:00:00');
        $this->insertVisit($pUtc, $clinician, $clinic, $locK, 'waiting', $utcDate, '09:00:00');

        $pTodayK = $this->insertPatient('MR-F-TK', '09120000104', $clinic);
        $pTodayM = $this->insertPatient('MR-F-TM', '09120000105', $clinic);
        $this->insertVisit($pTodayK, $clinician, $clinic, $locK, 'waiting', $kDate, '10:00:00');
        $this->insertVisit($pTodayM, $clinician, $clinic, $locM, 'waiting', $mDate, '10:30:00');

        $establisher = new TrustedClinicEstablisher(App::db(), $membershipRepo);

        // 0 eligible Locations scenario
        $org0 = $this->insertOrg('F Org0 '.bin2hex(random_bytes(2)));
        $clinic0 = $this->insertClinicInOrg('F Clinic0', 'f-clinic0-'.bin2hex(random_bytes(2)), $org0, 'Asia/Tehran');
        $doctor0 = $this->makeUser('f_doc0', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician0 = $this->insertClinician('Dr F0', $clinic0, 1, $doctor0);
        cpms_test_seed_membership($doctor0, $clinic0, 'cpms_doctor');
        $locs0 = App::db()->fetchAll('SELECT id FROM '.App::db()->table('cpms_locations').' WHERE clinic_id = %d AND is_active = 1', [$clinic0]);
        self::assertCount(0, $locs0, 'F: 0 eligible Locations scenario');
        wp_set_current_user($doctor0);
        App::replaceExplicitScope(ClinicScope::forClinic($clinic0));
        try { $today0 = App::visitService()->today($doctor0); } finally { App::replaceExplicitScope(null); }
        self::assertSame([], $today0['queue'], 'F: 0 eligible => no queue data (fail-closed)');

        // One eligible Location still requires explicit selection at the Doctor Portal boundary.
        $org1 = $this->insertOrg('F Org1 '.bin2hex(random_bytes(2)));
        $clinic1 = $this->insertClinicInOrg('F Clinic1', 'f-clinic1-'.bin2hex(random_bytes(2)), $org1, self::TZ_K);
        $loc1 = $this->insertLocation($clinic1, 'Single Loc', 'f-loc-single-'.bin2hex(random_bytes(2)), self::TZ_K, 1);
        $doctor1 = $this->makeUser('f_doc1', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician1 = $this->insertClinician('Dr F1', $clinic1, 1, $doctor1);
        cpms_test_seed_membership($doctor1, $clinic1, 'cpms_doctor');
        $scope1 = $establisher->establish($doctor1, $clinic1, null);
        self::assertSame($clinic1, $scope1->clinicId, 'F: shared establisher 1 eligible without explicit Location => Clinic scope established (no auto-bind in shared)');
        self::assertNull($scope1->locationId, 'F: shared establisher never infers single Location');

        // Portal rejects an omitted Location for one eligible Location, then
        // succeeds once the trusted scope carries the explicit selection.
        wp_set_current_user($doctor1);
        \ClinicCore\Bootstrap\App::replaceExplicitScope(\ClinicCore\Application\Scope\ClinicScope::forClinic($clinic1));
        try {
            try {
                \ClinicCore\Bootstrap\App::visitService()->todayForDoctorPortal($doctor1);
                self::fail('F: portal one-location scope without explicit Location must require selection');
            } catch (\ClinicCore\Domain\Visits\VisitException $ex) {
                self::assertSame('CLINIC_SCOPE_REQUIRED', $ex->errorCode);
                self::assertSame('location_id', $ex->data['field'] ?? '');
            }
        } finally {
            \ClinicCore\Bootstrap\App::replaceExplicitScope(null);
        }
        \ClinicCore\Bootstrap\App::replaceExplicitScope(
            \ClinicCore\Application\Scope\ClinicScope::forClinic($clinic1, $loc1)
        );
        try {
            $today1 = \ClinicCore\Bootstrap\App::visitService()->todayForDoctorPortal($doctor1);
        } finally {
            \ClinicCore\Bootstrap\App::replaceExplicitScope(null);
        }
        self::assertSame($loc1, $today1['location_id'], 'F: explicit one-location selection succeeds');

        // N>1 without explicit Location — shared establisher must NOT force REQUIRED (Blocker 1 regression)
        wp_set_current_user($doctor);
        try {
            $scopeMulti = $establisher->establish($doctor, $clinic, null);
            self::assertSame($clinic, $scopeMulti->clinicId, 'F: shared establisher N>1 without explicit Location => still establishes Clinic (no REQUIRED)');
            self::assertNull($scopeMulti->locationId, 'F: shared establisher N>1 without Location => no Location bound (legacy)');
        } catch (ScopeRequiredException $ex) {
            self::fail('F: shared TrustedClinicEstablisher N>1 without explicit Location must NOT throw — portal boundary does (Blocker 1). Got '.$ex->errorCode);
        }

        // Doctor Portal N>1 without explicit Location — must REQUIRE explicit (portal boundary)
        wp_set_current_user($doctor);
        \ClinicCore\Bootstrap\App::replaceExplicitScope(\ClinicCore\Application\Scope\ClinicScope::forClinic($clinic));
        try {
            \ClinicCore\Bootstrap\App::visitService()->todayForDoctorPortal($doctor);
            self::fail('F: portal N>1 without explicit Location must throw CLINIC_SCOPE_REQUIRED with field location_id');
        } catch (\ClinicCore\Domain\Visits\VisitException $ex) {
            self::assertSame('CLINIC_SCOPE_REQUIRED', $ex->errorCode, 'F: portal N>1 => CLINIC_SCOPE_REQUIRED');
            self::assertSame(400, $ex->httpStatus);
            $ctx = $ex->data;
            self::assertSame('location_id', $ctx['field'] ?? '', 'F: field location_id');
            self::assertSame('location_required', $ctx['reason'] ?? '', 'F: reason location_required');
            self::assertArrayNotHasKey('eligible_location_ids', $ctx, 'F: must NOT return eligible IDs');
        } finally {
            \ClinicCore\Bootstrap\App::replaceExplicitScope(null);
        }

        // REST: shared /queue N>1 without explicit Location => 200 legacy (Blocker 1)
        $rNoLoc = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$clinic]);
        self::assertSame(200, $rNoLoc->get_status(), 'F: REST shared /queue N>1 without explicit Location => 200 legacy (Blocker 1 regression)');

        // REST: Doctor Portal /doctor/today N>1 without explicit Location => 400 CLINIC_SCOPE_REQUIRED field location_id reason location_required (Blocker 2)
        $rNoLocPortal = $this->dispatch('GET', '/'.self::REST_NS.'/doctor/today', [], ['X-CPMS-Clinic-Id' => (string)$clinic]);
        self::assertSame(400, $rNoLocPortal->get_status(), 'F: REST portal /doctor/today N>1 without explicit Location => 400');
        self::assertSame('CLINIC_SCOPE_REQUIRED', $this->errCode($rNoLocPortal));
        $payloadNoLocPortal = $rNoLocPortal->get_data();
        // Blocker 2: assert bounded fields UNCONDITIONALLY
        $data = $payloadNoLocPortal['data'] ?? $payloadNoLocPortal;
        if (is_array($data)) {
            $field = $data['field'] ?? '';
            $reason = $data['reason'] ?? '';
            self::assertSame('location_id', $field, 'F: portal REST field must be location_id unconditionally');
            self::assertSame('location_required', $reason, 'F: portal REST reason must be location_required unconditionally');
            self::assertArrayNotHasKey('eligible_location_ids', $data, 'F: must NOT return eligible IDs');
            self::assertArrayNotHasKey('eligible_location_ids', $payloadNoLocPortal, 'F: must NOT return eligible IDs top-level');
        } else {
            self::fail('F: portal REST payload must be array with field/reason');
        }

        // Explicit Location selection via existing selector X-CPMS-Location-Id
        $resK = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$clinic, 'X-CPMS-Location-Id' => (string)$locK]);
        self::assertSame(200, $resK->get_status(), 'F: explicit Location K via X-CPMS-Location-Id => 200');
        $scopeK = $establisher->establish($doctor, $clinic, $locK);
        self::assertSame($locK, $scopeK->locationId, 'F: explicit Location K => trusted operational Location in scope');

        $resM = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$clinic, 'X-CPMS-Location-Id' => (string)$locM]);
        self::assertSame(200, $resM->get_status(), 'F: explicit Location M => 200');
        $scopeM = $establisher->establish($doctor, $clinic, $locM);
        self::assertSame($locM, $scopeM->locationId, 'F: explicit Location M => trusted operational Location');

        // Foreign/unassigned and inactive-without-continuity denied — existing error contract CLINIC_SCOPE_UNAVAILABLE 403
        $foreignClinic = $this->insertClinic('F foreign', 'f-foreign-'.bin2hex(random_bytes(2)));
        $foreignLoc = $this->insertLocation($foreignClinic, 'Foreign Loc', 'f-foreign-loc-'.bin2hex(random_bytes(2)), 'Asia/Tehran', 1);
        $resForeign = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$clinic, 'X-CPMS-Location-Id' => (string)$foreignLoc]);
        self::assertSame(403, $resForeign->get_status(), 'F: foreign Location selector => 403 UNAVAILABLE');
        self::assertSame('CLINIC_SCOPE_UNAVAILABLE', $this->errCode($resForeign));

        $inactiveLoc = $this->insertLocation($clinic, 'Inactive Loc', 'f-inactive-'.bin2hex(random_bytes(2)), 'Asia/Tehran', 0);
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE '.$wpdb->prefix.'cpms_locations SET is_active = 0 WHERE id = %d', $inactiveLoc));
        $resInactive = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$clinic, 'X-CPMS-Location-Id' => (string)$inactiveLoc]);
        self::assertSame(403, $resInactive->get_status(), 'F: inactive Location => 403 UNAVAILABLE');
        self::assertSame('CLINIC_SCOPE_UNAVAILABLE', $this->errCode($resInactive));

        // Location assignment: doctor may only select Locations for which live membership/location-assignment grants access
        $orgAssign = $this->insertOrg('F OrgAssign '.bin2hex(random_bytes(2)));
        $clinicAssign = $this->insertClinicInOrg('F ClinicAssign', 'f-clinic-assign-'.bin2hex(random_bytes(2)), $orgAssign, self::TZ_K);
        $locAssignK = $this->insertLocation($clinicAssign, 'Assign K', 'f-assign-k-'.bin2hex(random_bytes(2)), self::TZ_K, 1);
        $locAssignM = $this->insertLocation($clinicAssign, 'Assign M', 'f-assign-m-'.bin2hex(random_bytes(2)), self::TZ_M, 0);
        $doctorAssign = $this->makeUser('f_doc_assign', RolesAndCapabilities::ROLE_DOCTOR);
        $clinicianAssign = $this->insertClinician('Dr Assign', $clinicAssign, 1, $doctorAssign);
        $memAssign = cpms_test_seed_membership($doctorAssign, $clinicAssign, 'cpms_doctor');
        App::membership_service()->set_scope_mode($memAssign, 'location', [$locAssignK]);
        $assignedIds = $membershipRepo->location_ids_for($memAssign);
        self::assertSame([$locAssignK], $assignedIds, 'F: membership location-scoped assigned only K');

        wp_set_current_user($doctorAssign);
        $resAssignedK = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$clinicAssign, 'X-CPMS-Location-Id' => (string)$locAssignK]);
        self::assertSame(200, $resAssignedK->get_status(), 'F: assigned active Location accepted => 200');

        wp_set_current_user($doctorAssign);
        $resUnassignedM = $this->dispatch('GET', '/'.self::REST_NS.'/queue', [], ['X-CPMS-Clinic-Id' => (string)$clinicAssign, 'X-CPMS-Location-Id' => (string)$locAssignM]);
        self::assertSame(403, $resUnassignedM->get_status(), 'F: unassigned Location => 403 UNAVAILABLE (assignment enforced)');

        // Deterministic operational-day GREEN: selected Location local date must be operational date, not UTC/WP/PHP/Tehran
        wp_set_current_user($doctor);
        App::replaceExplicitScope(ClinicScope::forClinic($clinic, $locK));
        try {
            $todayWithK = App::visitService()->today($doctor);
        } finally {
            App::replaceExplicitScope(null);
        }
        self::assertSame($kDate, $todayWithK['date'], 'F GREEN: today date = selected Location K local date at fixed instant, not gmdate');

        App::replaceExplicitScope(ClinicScope::forClinic($clinic, $locM));
        try {
            $todayWithM = App::visitService()->today($doctor);
        } finally {
            App::replaceExplicitScope(null);
        }
        self::assertSame($mDate, $todayWithM['date'], 'F GREEN: today date = selected Location M local date at fixed instant');

        // Queue filtering GREEN: only selected Location, no cross-Location leakage
        App::replaceExplicitScope(ClinicScope::forClinic($clinic, $locK));
        try {
            $queueWithK = App::visitService()->today($doctor)['queue'];
        } finally {
            App::replaceExplicitScope(null);
        }
        $locIdsInQueueK = [];
        foreach ($queueWithK as $row) {
            $locId = (int)App::db()->fetchValue('SELECT location_id FROM '.App::db()->table('cpms_visits').' WHERE id = %d', [(int)$row['id']]);
            $locIdsInQueueK[] = $locId;
        }
        self::assertNotEmpty($locIdsInQueueK, 'F: queue with K has data');
        foreach ($locIdsInQueueK as $lid) {
            self::assertSame($locK, $lid, 'F GREEN: queue filtered to selected Location K only, no M');
        }
        self::assertNotContains($locM, $locIdsInQueueK, 'F GREEN: queue with K must not contain M');

        App::replaceExplicitScope(ClinicScope::forClinic($clinic, $locM));
        try {
            $queueWithM = App::visitService()->today($doctor)['queue'];
        } finally {
            App::replaceExplicitScope(null);
        }
        $locIdsInQueueM = [];
        foreach ($queueWithM as $row) {
            $locId = (int)App::db()->fetchValue('SELECT location_id FROM '.App::db()->table('cpms_visits').' WHERE id = %d', [(int)$row['id']]);
            $locIdsInQueueM[] = $locId;
        }
        self::assertNotEmpty($locIdsInQueueM, 'F: queue with M has data');
        foreach ($locIdsInQueueM as $lid) {
            self::assertSame($locM, $lid, 'F GREEN: queue filtered to selected Location M only');
        }

        // Final GREEN assertion — no cross-Location leakage
        self::assertTrue(
            !in_array($locM, $locIdsInQueueK, true) && !in_array($locK, $locIdsInQueueM, true),
            'Phase 10 F GREEN: After trusted Clinic scope, operational Location resolved explicitly, timezone-aware operational day, queue filtered by trusted Location. Head='.$this->headSha()
        );
    }

    // G — Live Queue scope/order/privacy — backend guard PASS (uses fixed date)
    public function testG_LiveQueueScopeOrderPrivacy(): void
    {
        $fx = $this->makeDoctor('G');
        $this->assertTodayPath($fx['doctor'], 1);

        $doctorB = $this->makeUser('g_doc_b', RolesAndCapabilities::ROLE_DOCTOR);
        $clinicianB = $this->insertClinician('Dr G B', 1, 1, $doctorB);
        cpms_test_seed_membership($doctorB, 1, 'cpms_doctor');
        $pB = $this->insertPatient('MR-G-B', '09120000005', 1);
        $this->insertVisit($pB, $clinicianB, 1, $fx['location'], 'waiting', self::FIXED_UTC_DATE, '09:00:00');

        $pExp = $this->insertPatient('MR-G-EXP', '09120000006', 1);
        $slotId = $this->insertSlot(1, $fx['location'], $fx['clinician'], self::FIXED_UTC_DATE, '08:00:00');
        self::assertGreaterThan(0, $slotId);
        $apptExp = $this->insertAppointment(1, $fx['location'], 'EXP-'.bin2hex(random_bytes(2)), $pExp, $fx['clinician'], $slotId, self::FIXED_UTC_DATE, '08:00:00', 1);
        self::assertGreaterThan(0, $apptExp);
        $vExp = $this->insertVisitWithAppointment($pExp, $fx['clinician'], 1, $fx['location'], $apptExp, 'waiting', self::FIXED_UTC_DATE, '08:00:00');
        self::assertGreaterThan(0, $vExp);

        $pNorm = $this->insertPatient('MR-G-NORM', '09120000007', 1);
        $this->insertVisit($pNorm, $fx['clinician'], 1, $fx['location'], 'waiting', self::FIXED_UTC_DATE, '09:30:00');

        wp_set_current_user($fx['doctor']);
        App::replaceExplicitScope(ClinicScope::forClinic(1));
        try { $queue = App::visitService()->today($fx['doctor'])['queue']; } finally { App::replaceExplicitScope(null); }

        self::assertGreaterThanOrEqual(3, count($queue), 'G: queue >=3 got '.count($queue));
        $expIdx = null;
        foreach ($queue as $i=>$row) { if (!empty($row['express'])) { $expIdx=$i; break; } }
        self::assertNotNull($expIdx, 'G: express found');
        self::assertSame(0, $expIdx, 'G: express first (FIFO ordering)');
        foreach ($queue as $row) {
            self::assertContains($row['status'], ['waiting','called','in_consultation'], 'G: status from live set');
            self::assertSame($fx['clinician'], (int)$row['clinician_id'], 'G: own doctor only');
        }
        self::assertArrayHasKey('patient_name', $queue[0]);
        self::assertArrayNotHasKey('mobile', $queue[0], 'G: bounded fields no mobile');
    }

    // H — UI/client authority + Clinic+Location selectors — GREEN
    public function testH_UiClientAuthorityNoWpAdminChrome(): void
    {
        $fx = $this->makeDoctor('H');
        $this->assertTodayPath($fx['doctor'], 1);

        $url = $this->tryResolveDoctorPortalUrl();
        self::assertNotNull($url, 'Phase 10 H: Doctor Portal UI must be independent no wp-admin/theme chrome, RTL, responsive, refresh existing pattern. Head='.$this->headSha());
        $html = $this->renderPortal($fx['doctor'], $url);

        self::assertStringNotContainsString('id="wpadminbar"', $html);
        self::assertStringNotContainsString('id="adminmenu"', $html);
        self::assertStringNotContainsString('id="wpfooter"', $html);
        $body = ltrim($html);
        self::assertTrue(str_starts_with($body, '<!DOCTYPE html>') || str_starts_with(strtolower($body), '<!doctype html>'));
        self::assertStringContainsString('</html>', $html);
        self::assertTrue((bool)preg_match('/\bdir=["\']rtl["\']/i', $html), 'H: RTL');
        self::assertStringContainsString('viewport', $html, 'H: viewport');

        $cfgs = $this->configPayloads($html);
        self::assertCount(1, $cfgs, 'H: exactly one config script');
        $cfg = json_decode(trim($cfgs[0]), true);
        self::assertIsArray($cfg);
        $this->assertNoAuthority($cfg);
        self::assertArrayHasKey('rest_root', $cfg);
        self::assertArrayHasKey('nonce', $cfg);
        self::assertNotFalse(wp_verify_nonce((string)$cfg['nonce'], 'wp_rest'));
        self::assertTrue(str_contains($html, '/queue') || str_contains($html, 'queue') || str_contains($html, 'last_event_id') || str_contains($html, 'poll'), 'H: refresh uses existing queue endpoint');
    }

    /**
     * Post-expansion GREEN, not historical RED.
     * Owner approved Today's Appointments after 97d626c. This proves the existing
     * /doctor/today payload, not a new route.
     */
    public function testI_TodayAppointmentsScopedToTrustedOperationalDay(): void
    {
        $org = $this->insertOrg('I Org '.bin2hex(random_bytes(2)));
        $clinic = $this->insertClinicInOrg('I Clinic', 'i-clinic-'.bin2hex(random_bytes(2)), $org, self::TZ_TEHRAN);
        $locA = $this->insertLocation($clinic, 'I Loc A', 'i-a-'.bin2hex(random_bytes(2)), self::TZ_TEHRAN, 1);
        $locB = $this->insertLocation($clinic, 'I Loc B', 'i-b-'.bin2hex(random_bytes(2)), self::TZ_TEHRAN, 0);
        $doctor = $this->makeUser('i_doc', RolesAndCapabilities::ROLE_DOCTOR);
        $otherDoctor = $this->makeUser('i_other', RolesAndCapabilities::ROLE_DOCTOR);
        $clinician = $this->insertClinician('Dr I', $clinic, 1, $doctor);
        $otherClinician = $this->insertClinician('Dr I Other', $clinic, 1, $otherDoctor);
        cpms_test_seed_membership($doctor, $clinic, 'cpms_doctor');
        cpms_test_seed_membership($otherDoctor, $clinic, 'cpms_doctor');

        $own = $this->insertPatient('MR-I-OWN', '09121110001', $clinic);
        $arrived = $this->insertPatient('MR-I-ARR', '09121110002', $clinic);
        $otherDocPatient = $this->insertPatient('MR-I-OD', '09121110003', $clinic);
        $otherLocPatient = $this->insertPatient('MR-I-OL', '09121110004', $clinic);
        $this->renamePatient($own, 'Mina', 'OwnDay', '9081726354');
        $this->renamePatient($arrived, 'Nima', 'Arrived', '9081726355');
        $nationalId = '9081726354';
        $mobile = (string) App::db()->fetchValue('SELECT mobile FROM '.App::db()->table('cpms_patients').' WHERE id = %d', [$own]);

        $booked = $this->insertAppointment($clinic, $locA, 'I-BOOK-'.bin2hex(random_bytes(2)), $own, $clinician, $this->insertSlot($clinic, $locA, $clinician, self::FIXED_UTC_DATE, '09:15:00'), self::FIXED_UTC_DATE, '09:15:00', 0);
        $arrivedAppt = $this->insertAppointment($clinic, $locA, 'I-ARR-'.bin2hex(random_bytes(2)), $arrived, $clinician, $this->insertSlot($clinic, $locA, $clinician, self::FIXED_UTC_DATE, '09:45:00'), self::FIXED_UTC_DATE, '09:45:00', 0);
        $arrivedVisit = $this->insertVisitWithAppointment($arrived, $clinician, $clinic, $locA, $arrivedAppt, 'checked_in', self::FIXED_UTC_DATE, '09:45:00');
        $this->linkAppointmentVisit($arrivedAppt, $arrivedVisit);
        $otherDoctorAppt = $this->insertAppointment($clinic, $locA, 'I-OD-'.bin2hex(random_bytes(2)), $otherDocPatient, $otherClinician, $this->insertSlot($clinic, $locA, $otherClinician, self::FIXED_UTC_DATE, '10:15:00'), self::FIXED_UTC_DATE, '10:15:00', 0);
        $otherLocAppt = $this->insertAppointment($clinic, $locB, 'I-OL-'.bin2hex(random_bytes(2)), $otherLocPatient, $clinician, $this->insertSlot($clinic, $locB, $clinician, self::FIXED_UTC_DATE, '11:15:00'), self::FIXED_UTC_DATE, '11:15:00', 0);

        $clinicOther = $this->insertClinicInOrg('I Other Clinic', 'i-other-'.bin2hex(random_bytes(2)), $org, self::TZ_TEHRAN);
        $locOther = $this->insertLocation($clinicOther, 'I Other Loc', 'i-oloc-'.bin2hex(random_bytes(2)), self::TZ_TEHRAN, 1);
        $foreignPatient = $this->insertPatient('MR-I-OC', '09121110005', $clinicOther);
        $otherClinicAppt = $this->insertAppointment($clinicOther, $locOther, 'I-OC-'.bin2hex(random_bytes(2)), $foreignPatient, $clinician, $this->insertSlot($clinicOther, $locOther, $clinician, self::FIXED_UTC_DATE, '12:15:00'), self::FIXED_UTC_DATE, '12:15:00', 0);
        self::assertGreaterThan(0, $otherClinicAppt);

        wp_set_current_user($doctor);
        App::replaceExplicitScope(ClinicScope::forClinic($clinic));
        try {
            App::visitService()->todayForDoctorPortal($doctor);
            self::fail('I: N>1 without explicit Location must not return appointments');
        } catch (\ClinicCore\Domain\Visits\VisitException $ex) {
            self::assertSame('CLINIC_SCOPE_REQUIRED', $ex->errorCode);
            self::assertSame('location_id', $ex->data['field'] ?? '');
            self::assertSame('location_required', $ex->data['reason'] ?? '');
        } finally {
            App::replaceExplicitScope(null);
        }

        $rHidden = $this->dispatch('GET', '/'.self::REST_NS.'/doctor/today', [], ['X-CPMS-Clinic-Id' => (string) $clinic]);
        self::assertSame(
            400,
            $rHidden->get_status(),
            'I: /doctor/today requires explicit Location when multiple are eligible'
        );
        $hiddenBody = wp_json_encode($rHidden->get_data());
        self::assertIsString($hiddenBody);
        self::assertStringNotContainsString('Mina OwnDay', $hiddenBody);
        self::assertStringNotContainsString($nationalId, $hiddenBody);
        self::assertStringNotContainsString($mobile, $hiddenBody);

        App::replaceExplicitScope(ClinicScope::forClinic($clinic, $locA));
        try {
            $todayA = App::visitService()->todayForDoctorPortal($doctor);
        } finally {
            App::replaceExplicitScope(null);
        }
        self::assertSame(self::FIXED_UTC_DATE, $todayA['date']);
        self::assertSame($locA, $todayA['location_id']);
        $idsA = $this->appointmentIds($todayA);
        self::assertEqualsCanonicalizing([$booked, $arrivedAppt], $idsA, 'I: own clinic, location, doctor, and operational day only');
        self::assertNotContains($otherDoctorAppt, $idsA, 'I: other doctor hidden');
        self::assertNotContains($otherLocAppt, $idsA, 'I: other location hidden');
        self::assertNotContains($otherClinicAppt, $idsA, 'I: other clinic hidden');
        $byId = [];
        foreach ($todayA['appointments'] as $row) {
            self::assertSame(['id', 'time', 'patient_name', 'status', 'visit_status', 'express'], array_keys($row));
            $byId[(int) $row['id']] = $row;
        }
        self::assertSame('Mina OwnDay', $byId[$booked]['patient_name']);
        self::assertSame('09:15', $byId[$booked]['time']);
        self::assertSame('confirmed', $byId[$booked]['status']);
        self::assertNull($byId[$booked]['visit_status']);
        self::assertSame('checked_in', $byId[$arrivedAppt]['visit_status'], 'I: existing visit status is exposed, not invented');
        $encoded = (string) wp_json_encode($todayA['appointments']);
        self::assertStringNotContainsString($nationalId, $encoded);
        self::assertStringNotContainsString($mobile, $encoded);
        self::assertStringNotContainsString('patient_id', $encoded);
        self::assertStringNotContainsString('national_id', $encoded);
        self::assertStringNotContainsString('clinic_id', $encoded);
        self::assertStringNotContainsString('location_id', $encoded);

        $rA = $this->dispatch('GET', '/'.self::REST_NS.'/doctor/today', [], [
            'X-CPMS-Clinic-Id' => (string) $clinic,
            'X-CPMS-Location-Id' => (string) $locA,
        ]);
        self::assertSame(200, $rA->get_status(), 'I: existing doctor today route carries the list');
        self::assertEqualsCanonicalizing([$booked, $arrivedAppt], $this->appointmentIds($this->payload($rA)));

        App::replaceExplicitScope(ClinicScope::forClinic($clinic, $locB));
        try {
            $todayB = App::visitService()->todayForDoctorPortal($doctor);
        } finally {
            App::replaceExplicitScope(null);
        }
        self::assertSame([$otherLocAppt], $this->appointmentIds($todayB), 'I: explicit Location B shows only B');

        $rForeign = $this->dispatch('GET', '/'.self::REST_NS.'/doctor/today', [], [
            'X-CPMS-Clinic-Id' => (string) $clinic,
            'X-CPMS-Location-Id' => (string) $locOther,
        ]);
        self::assertSame(403, $rForeign->get_status());
        self::assertStringNotContainsString('Mina OwnDay', (string) wp_json_encode($rForeign->get_data()));

        $clinicK = $this->insertClinicInOrg('I Kiritimati', 'i-k-'.bin2hex(random_bytes(2)), $org, self::TZ_K);
        $locK = $this->insertLocation($clinicK, 'I K Loc', 'i-k-'.bin2hex(random_bytes(2)), self::TZ_K, 1);
        $doctorK = $this->makeUser('i_k', RolesAndCapabilities::ROLE_DOCTOR);
        $clinicianK = $this->insertClinician('Dr IK', $clinicK, 1, $doctorK);
        cpms_test_seed_membership($doctorK, $clinicK, 'cpms_doctor');
        $patientK = $this->insertPatient('MR-I-K', '09121110006', $clinicK);
        $localAppt = $this->insertAppointment($clinicK, $locK, 'I-K-'.bin2hex(random_bytes(2)), $patientK, $clinicianK, $this->insertSlot($clinicK, $locK, $clinicianK, self::FIXED_K_DATE, '08:05:00'), self::FIXED_K_DATE, '08:05:00', 0);
        $utcAppt = $this->insertAppointment($clinicK, $locK, 'I-UTC-'.bin2hex(random_bytes(2)), $patientK, $clinicianK, $this->insertSlot($clinicK, $locK, $clinicianK, self::FIXED_UTC_DATE, '08:25:00'), self::FIXED_UTC_DATE, '08:25:00', 0);
        wp_set_current_user($doctorK);
        App::replaceExplicitScope(ClinicScope::forClinic($clinicK, $locK));
        try {
            $todayK = App::visitService()->todayForDoctorPortal($doctorK);
        } finally {
            App::replaceExplicitScope(null);
        }
        self::assertSame(self::FIXED_K_DATE, $todayK['date'], 'I: operational day is Location-local, not the UTC date');
        self::assertSame([$localAppt], $this->appointmentIds($todayK));
        self::assertNotContains($utcAppt, $this->appointmentIds($todayK), 'I: UTC calendar date must not leak across the location boundary');

        $url = $this->tryResolveDoctorPortalUrl();
        self::assertNotNull($url);
        $html = $this->renderPortal($doctor, $url);
        self::assertStringContainsString('data-role="appointments-section"', $html);
        self::assertStringContainsString('نوبت‌های امروز', $html);
        self::assertStringContainsString('پذیرش‌شده', $html);
        self::assertStringNotContainsString('/appointments/', $html);
    }

    // helpers
    private function tryResolveDoctorPortalUrl(): ?string
    {
        $classes = ['ClinicCore\\Frontend\\DoctorPortalShell','ClinicCore\\Admin\\DoctorPortalPage','ClinicCore\\Frontend\\DoctorPortalPage'];
        $methods = ['portal_url','frontendPortalUrl','frontendUrl','portalFrontendUrl','doctorPortalFrontendUrl','pageUrl'];
        foreach ($classes as $c) {
            if (!class_exists($c)) continue;
            foreach ($methods as $m) {
                if (!is_callable([$c,$m])) continue;
                try {
                    $u = (string)$c::{$m}();
                    if ($u !== '' && !str_contains($u, '/wp-admin/') && !str_contains($u, 'page='.self::LEGACY_PAGE) && str_contains($u, 'http')) return $u;
                } catch (\Throwable $e) {}
            }
        }
        foreach (['cpms_doctor_portal_frontend_url','cpms_doctor_frontend_url','cpms_doctor_portal_url'] as $filter) {
            $f = apply_filters($filter, '');
            if (is_string($f) && $f !== '' && !str_contains($f, '/wp-admin/')) return $f;
        }
        foreach (['cpms_doctor_portal_page_id','cpms_doctor_portal_page','cpms_doctor_page_id'] as $opt) {
            $id = (int)get_option($opt, 0);
            if ($id <= 0) continue;
            $u = get_permalink($id);
            if (is_string($u) && $u !== '' && !str_contains($u, '/wp-admin/')) return $u;
        }
        foreach (['cpms-doctor-portal','cpms-doctor','doctor-portal'] as $slug) {
            $p = get_page_by_path($slug);
            if ($p instanceof \WP_Post && $p->post_status === 'publish') {
                $u = get_permalink($p->ID);
                if (is_string($u) && $u !== '' && !str_contains($u, '/wp-admin/')) return $u;
            }
        }
        return null;
    }

    private function renderPortal(int $userId, string $url): string
    {
        wp_set_current_user($userId);
        $path = (string)(wp_parse_url($url, \PHP_URL_PATH) ?? '/');
        $query = (string)(wp_parse_url($url, \PHP_URL_QUERY) ?? '');
        $req = $path . ($query !== '' ? '?'.$query : '');
        if ($req === '') $req = '/';
        $this->go_to($req);
        $baseline = get_stylesheet_directory().'/page.php';
        if (!is_readable($baseline)) $baseline = get_stylesheet_directory().'/index.php';
        if (!is_readable($baseline)) $baseline = '/active-theme/page.php';
        $tpl = (string)apply_filters('template_include', $baseline);
        self::assertNotSame($baseline, $tpl, 'Doctor Portal S1: template_include must intercept with plugin-owned template. Got baseline passthrough: '.$tpl.' Head='.$this->headSha());
        self::assertFileExists($tpl);
        self::assertStringNotContainsString('/themes/', str_replace('\\','/', $tpl));
        ob_start();
        include $tpl;
        return (string)ob_get_clean();
    }

    private function assertDoctorShell(string $html): void
    {
        $body = ltrim($html);
        self::assertTrue(str_starts_with($body, '<!DOCTYPE html>') || str_starts_with(strtolower($body), '<!doctype html>'));
        self::assertStringContainsString('</html>', $html);
        self::assertTrue(str_contains(strtolower($html), self::SHELL_TOKEN) || str_contains($html, 'data-cpms-doctor-portal') || str_contains($html, 'data-cpms-portal="doctor"'));
        self::assertStringNotContainsString('id="wpadminbar"', $html);
        self::assertStringNotContainsString('id="adminmenu"', $html);
        self::assertStringNotContainsString('id="wpfooter"', $html);
        self::assertStringContainsString(
            'state.selectedClinicId = data.selected_clinic_id ? Number(data.selected_clinic_id) : null;',
            $html,
            'Clinic selection is never inferred from membership cardinality'
        );
        self::assertStringContainsString(
            'state.selectedLocationId = data.selected_location_id ? Number(data.selected_location_id) : null;',
            $html,
            'Location selection is never inferred from membership cardinality'
        );
        self::assertStringNotContainsString('state.clinics.length===1', $html);
        self::assertStringNotContainsString('state.locations.length===1', $html);
        self::assertTrue((bool)preg_match('/\bdir=["\']rtl["\']/i', $html));
        $cfgs = $this->configPayloads($html);
        self::assertCount(1, $cfgs);
        $cfg = json_decode(trim($cfgs[0]), true);
        self::assertIsArray($cfg);
        $this->assertNoAuthority($cfg);
    }

    private function configPayloads(string $html): array
    {
        $payloads = [];
        if (preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/su', $html, $m, \PREG_SET_ORDER) < 1) return $payloads;
        foreach ($m as $s) {
            $attrs = ' '.$s[1];
            if (preg_match('/\stype="([^"]*)"/i', $attrs, $t) !== 1 || strtolower(trim($t[1])) !== 'application/json') continue;
            if (preg_match('/\sclass="([^"]*)"/i', $attrs, $c) !== 1) continue;
            $classes = preg_split('/\s+/', trim($c[1]));
            if ($classes === false) continue;
            $has = false; foreach ($classes as $cl) { if (str_contains($cl, 'cpms-') && str_contains($cl, '__config')) { $has=true; break; } }
            if (!$has) continue;
            $payloads[] = (string)$s[2];
        }
        return $payloads;
    }

    private function assertNoAuthority(array $cfg): void
    {
        $stack = [$cfg];
        while ($stack !== []) {
            $node = (array)array_pop($stack);
            foreach ($node as $k=>$v) {
                self::assertNotContains(strtolower((string)$k), self::FORBIDDEN_KEYS, 'must not expose authority key '.(string)$k);
                if (is_array($v)) $stack[] = $v;
            }
        }
    }

    private function makeDoctor(string $tag): array
    {
        $clinic = 1;
        $loc = (int)App::db()->fetchValue('SELECT id FROM '.App::db()->table('cpms_locations').' WHERE clinic_id = %d AND is_primary = 1 ORDER BY id ASC LIMIT 1', [$clinic]);
        self::assertGreaterThan(0, $loc);
        $doctor = $this->makeUser('doc_'.strtolower($tag).'_'.bin2hex(random_bytes(2)), RolesAndCapabilities::ROLE_DOCTOR);
        $clinician = $this->insertClinician('Dr '.$tag.' '.bin2hex(random_bytes(2)), $clinic, 1, $doctor);
        cpms_test_seed_membership($doctor, $clinic, 'cpms_doctor');
        $patient = $this->insertPatient('MR-'.$tag.'-'.bin2hex(random_bytes(2)), '0912'.sprintf('%07d', random_int(1000000,9999999)), $clinic);
        $row = App::db()->fetchRow('SELECT first_name, last_name FROM '.App::db()->table('cpms_patients').' WHERE id = %d', [$patient]);
        $this->insertVisit($patient, $clinician, $clinic, $loc, 'waiting', self::FIXED_UTC_DATE, '10:00:00');
        return ['clinic'=>1,'location'=>$loc,'clinician'=>$clinician,'doctor'=>$doctor,'patient'=>$patient,'patient_first'=>(string)($row['first_name']??'Test')];
    }

    private function makeMultiClinic(string $tag): array
    {
        $clinicA = 1;
        $clinicB = $this->insertClinic('Multi '.$tag.' B', 'multi-'.strtolower($tag).'-b-'.bin2hex(random_bytes(2)));
        $locA = (int)App::db()->fetchValue('SELECT id FROM '.App::db()->table('cpms_locations').' WHERE clinic_id = %d AND is_primary = 1 LIMIT 1', [$clinicA]);
        $locB = $this->insertLocation($clinicB, 'Multi B Loc', 'multi-b-'.bin2hex(random_bytes(2)), 'Asia/Tehran', 1);
        $doctor = $this->makeUser('multi_'.strtolower($tag).'_'.bin2hex(random_bytes(2)), RolesAndCapabilities::ROLE_DOCTOR);
        $clinician = $this->insertClinician('Dr Multi A '.$tag, $clinicA, 1, $doctor);
        cpms_test_seed_membership($doctor, $clinicA, 'cpms_doctor');
        cpms_test_seed_membership($doctor, $clinicB, 'cpms_doctor');
        $pA = $this->insertPatient('MR-MULTI-A-'.$tag, '0912'.sprintf('%07d', random_int(1000000,9999999)), $clinicA);
        $pB = $this->insertPatient('MR-MULTI-B-'.$tag, '0912'.sprintf('%07d', random_int(1000000,9999999)), $clinicB);
        $this->insertVisit($pA, $clinician, $clinicA, $locA, 'waiting', self::FIXED_UTC_DATE, '10:00:00');
        $this->insertVisit($pB, $clinician, $clinicB, $locB, 'waiting', self::FIXED_UTC_DATE, '11:00:00');
        return ['clinic_a'=>$clinicA,'clinic_b'=>$clinicB,'doctor'=>$doctor, 'clinician'=>$clinician, 'loc_a'=>$locA, 'loc_b'=>$locB];
    }

    private function assertTodayPath(int $userId, ?int $clinicId = null): void
    {
        wp_set_current_user($userId);
        $scope = null;
        if ($clinicId !== null) {
            $scope = ClinicScope::forClinic($clinicId);
            App::replaceExplicitScope($scope);
        } elseif ($this->countClinics() > 1) {
            $active = (new MembershipRepository(App::db()))->active_clinic_ids_for_user($userId);
            $chosen = $active[0] ?? 1;
            $scope = ClinicScope::forClinic((int)$chosen);
            App::replaceExplicitScope($scope);
        }
        try {
            $today = App::visitService()->today($userId);
        } finally {
            if ($scope !== null) App::replaceExplicitScope(null);
        }
        self::assertArrayHasKey('queue', $today, 'positive: today() path reached');
        self::assertArrayHasKey('stats', $today);
        self::assertArrayHasKey('date', $today);
        self::assertArrayHasKey('jalali', $today, 'positive: today() carries the Persian/Jalali presentation of the same operational day');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($today['date'] ?? '')) === 1) {
            self::assertSame(
                \ClinicCore\Domain\Time\Jalali::format_display_ymd((string) $today['date']),
                (string) $today['jalali'],
                'the jalali field is the Jalali rendering of the SAME Location-local operational day (presentation only)'
            );
        }
    }

    private function countClinics(): int { return (int)App::db()->fetchValue('SELECT COUNT(*) FROM '.App::db()->table('cpms_clinics'), []); }
    private function hasActiveClinician(int $userId): bool { return null !== App::db()->fetchValue('SELECT id FROM '.App::db()->table('cpms_clinicians').' WHERE wp_user_id = %d AND is_active = 1 LIMIT 1', [$userId]); }
    private function headSha(): string { return (string)(getenv('GITHUB_SHA') ?: substr((string)exec('git rev-parse HEAD'),0,7)); }

    private function makeUser(string $login, string $role): int
    {
        $u = $login.'_'.bin2hex(random_bytes(3));
        $id = (int)wp_create_user($u, 'pass-not-used-123', $u.'@test.local');
        self::assertGreaterThan(0, $id);
        $user = get_userdata($id);
        self::assertNotFalse($user);
        $user->set_role($role);
        return $id;
    }

    private function insertOrg(string $name): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_organizations (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)', $name, 'org-'.bin2hex(random_bytes(3)), 'active', $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function insertClinic(string $name, string $slug): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $org = (int)$wpdb->get_var('SELECT organization_id FROM '.$wpdb->prefix.'cpms_clinics WHERE id = 1');
        if ($org <= 0) $org = $this->insertOrg('Org for '.$name);
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', $org, $name, $slug, 'Asia/Tehran', $now, $now));
        $id = (int)$wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        App::resetScope();
        return $id;
    }

    private function insertClinicInOrg(string $name, string $slug, int $orgId, string $tz): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', $orgId, $name, $slug, $tz, $now, $now));
        $id = (int)$wpdb->insert_id;
        self::assertGreaterThan(0, $id);
        App::resetScope();
        return $id;
    }

    private function insertLocation(int $clinicId, string $name, string $slug, string $tz, int $primary): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at) VALUES (%d, %s, %s, %s, %d, 1, %s, %s)', $clinicId, $name, $slug, $tz, $primary, $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function insertClinician(string $name, int $clinicId, int $active, int $wpUserId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, %d, %d, %s, %s)', $clinicId, $name, $wpUserId, $active, $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function insertPatient(string $mrn, string $mobile, int $clinicId): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_patients (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)', $clinicId, $mrn, 'Test', 'Patient '.substr($mrn,-4), $mobile, 'active', $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function insertVisit(int $patientId, int $clinicianId, int $clinicId, int $locId, string $status, string $date, string $time): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_visits (clinic_id, location_id, clinician_id, patient_id, source, status, visit_date, check_in_at, waiting_since, active, created_at, updated_at) VALUES (%d, %d, %d, %d, %s, %s, %s, %s, %s, 1, %s, %s)', $clinicId, $locId, $clinicianId, $patientId, 'walk_in', $status, $date, $date.' '.$time, $date.' '.$time, $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function insertVisitWithAppointment(int $patientId, int $clinicianId, int $clinicId, int $locId, int $apptId, string $status, string $date, string $time): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_visits (clinic_id, location_id, clinician_id, patient_id, appointment_id, source, status, visit_date, check_in_at, waiting_since, active, created_at, updated_at) VALUES (%d, %d, %d, %d, %d, %s, %s, %s, %s, %s, 1, %s, %s)', $clinicId, $locId, $clinicianId, $patientId, $apptId, 'scheduled', $status, $date, $date.' '.$time, $date.' '.$time, $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function insertSlot(int $clinicId, int $locId, int $clinicianId, string $date, string $time): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_schedule_slots (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, generated_from, created_at, updated_at) VALUES (%d, %d, %d, %s, %s, %d, %d, %d, %d, %d, %s, %s, %s)', $clinicId, $locId, $clinicianId, $date, $time, 20, 1, 1, 0, 1, 'manual', $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function renamePatient(int $patientId, string $first, string $last, string $nationalId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE '.$wpdb->prefix.'cpms_patients SET first_name = %s, last_name = %s, national_id = %s WHERE id = %d', $first, $last, $nationalId, $patientId));
    }

    private function linkAppointmentVisit(int $apptId, int $visitId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare('UPDATE '.$wpdb->prefix.'cpms_appointments SET active_visit_id = %d WHERE id = %d', $visitId, $apptId));
    }

    private function appointmentIds(array $today): array
    {
        self::assertArrayHasKey('appointments', $today);
        return array_map(static fn (array $row): int => (int) $row['id'], $today['appointments']);
    }

    private function insertAppointment(int $clinicId, int $locId, string $ref, int $patientId, int $clinicianId, int $slotId, string $date, string $time, int $express): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query($wpdb->prepare('INSERT INTO '.$wpdb->prefix.'cpms_appointments (clinic_id, location_id, reference_code, patient_id, clinician_id, slot_id, wp_user_id, slot_date, slot_time, duration_min, slot_end_time, status, is_walkin_express, confirmed_at, created_at, updated_at) VALUES (%d, %d, %s, %d, %d, %d, %d, %s, %s, %d, %s, %s, %d, %s, %s, %s)', $clinicId, $locId, $ref, $patientId, $clinicianId, $slotId, 0, $date, $time, 20, '08:20:00', 'confirmed', $express, $now, $now, $now));
        return (int)$wpdb->insert_id;
    }

    private function dispatch(string $method, string $route, array $params = [], array $headers = []): WP_REST_Response
    {
        $r = new WP_REST_Request($method, $route);
        foreach ($params as $k=>$v) $r->set_param($k,$v);
        $r->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        foreach ($headers as $k=>$v) $r->set_header($k,$v);
        return rest_do_request($r);
    }

    private function payload(WP_REST_Response $res): array
    {
        $b = $res->get_data();
        if (is_array($b) && isset($b['data']) && is_array($b['data'])) return $b['data'];
        return is_array($b) ? $b : [];
    }

    private function errCode(WP_REST_Response $res): string
    {
        $b = $res->get_data();
        if ($b instanceof \WP_Error) return (string)$b->get_error_code();
        return (string)(is_array($b) ? ($b['code'] ?? '') : '');
    }
}
