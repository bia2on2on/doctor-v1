<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use WP_REST_Response;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * UNIFORM403-1 (REST side) — a disallowed ROLE answers one 403 envelope on the
 * routes that opt in, while tenant isolation keeps answering 404.
 *
 * Cells: item 1 (doctor-only pricing write), item 2 (booking hold/confirm/
 * resume), item 4 (foreign and absent objects stay 404), item 5 (pure patient
 * actor on the finance portal), item 6 (report capability denial).
 *
 * Each cell names the guard it reached and the edit it would fail without.
 */
final class Uniform403RestTest extends WP_UnitTestCase {
    use IranV1Fixture;

    private const NS          = '/clinic/v1';
    private const BILLING     = self::NS . '/staff/portal/finance/visits/%d/billing';
    private const DEFAULT_FEE = self::NS . '/staff/portal/pricing/default-fee';
    private const FOLLOW_UPS  = self::NS . '/reports/follow_ups_due';
    private const HOLD        = self::NS . '/booking/hold';
    private const CONFIRM     = self::NS . '/booking/confirm';
    private const RESUME      = self::NS . '/booking/resume';
    private const PREPARE     = self::NS . '/booking/prepare-clinic';
    private const UNIFORM_MSG = 'دسترسی ندارید';

    private int $org = 0;
    private int $clinic = 0;
    private int $location = 0;
    private int $otherClinic = 0;
    private int $otherLocation = 0;
    private int $doctor = 0;
    private int $secretary = 0;
    private int $manager = 0;
    private int $patientUser = 0;
    private int $clinician = 0;
    private int $visit = 0;
    private int $foreignVisit = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iv1_boot();

        $this->org          = $this->iv1_org( 'u403' );
        $this->clinic       = $this->iv1_clinic( $this->org );
        $this->location     = $this->iv1_location( $this->clinic );
        $this->otherClinic  = $this->iv1_clinic( $this->org );
        $this->otherLocation = $this->iv1_location( $this->otherClinic, 'محل دیگر' );

        $this->doctor    = $this->iv1_user( RolesAndCapabilities::ROLE_DOCTOR, 'u403_doc' );
        $this->secretary = $this->iv1_user( RolesAndCapabilities::ROLE_SECRETARY, 'u403_sec' );
        $this->manager   = $this->iv1_user( RolesAndCapabilities::ROLE_MANAGER, 'u403_mgr' );
        $this->patientUser = $this->iv1_user( RolesAndCapabilities::ROLE_PATIENT, 'u403_pat' );
        $this->iv1_membership( $this->doctor, $this->clinic, RolesAndCapabilities::ROLE_DOCTOR );
        $this->iv1_membership( $this->secretary, $this->clinic, RolesAndCapabilities::ROLE_SECRETARY );
        $this->iv1_membership( $this->manager, $this->clinic, RolesAndCapabilities::ROLE_MANAGER );

        $this->clinician   = $this->iv1_clinician( $this->clinic, $this->doctor, 'پزشک تعرفه' );
        $patientA          = $this->iv1_patient( $this->clinic, 'بیمار الف' );
        $this->visit       = $this->iv1_visit( $this->clinic, $this->location, $patientA, $this->clinician );

        $foreignDoctor     = $this->iv1_user( RolesAndCapabilities::ROLE_DOCTOR, 'u403_doc_b' );
        $this->iv1_membership( $foreignDoctor, $this->otherClinic, RolesAndCapabilities::ROLE_DOCTOR );
        $foreignClinician  = $this->iv1_clinician( $this->otherClinic, $foreignDoctor, 'پزشک دیگر' );
        $foreignPatient    = $this->iv1_patient( $this->otherClinic, 'بیمار ب' );
        $this->foreignVisit = $this->iv1_visit( $this->otherClinic, $this->otherLocation, $foreignPatient, $foreignClinician );
    }

    protected function tearDown(): void
    {
        wp_set_current_user( 0 );
        $this->iv1_reset();
        parent::tearDown();
    }

    /** The single Clinic-scoped denial envelope: status 403, code, message. */
    private function assertUniformDenial( WP_REST_Response $response, string $cell ): void
    {
        $body = is_array( $response->get_data() ) ? $response->get_data() : array();
        self::assertSame( 403, $response->get_status(), $cell . ' — status ' . (string) ( $body['code'] ?? '' ) );
        self::assertSame( 'CLINIC_PERMISSION_DENIED', (string) ( $body['code'] ?? '' ), $cell . ' — code' );
        self::assertSame( self::UNIFORM_MSG, (string) ( $body['message'] ?? '' ), $cell . ' — message' );
    }

    public function testItem1DoctorOnlyPricingWriteDeniesForbiddenRoleUniformly(): void
    {
        wp_set_current_user( $this->secretary );
        $denied = $this->iv1_dispatch(
            'POST',
            self::DEFAULT_FEE,
            array(),
            $this->iv1_headers( $this->clinic ),
            array( 'amount' => 125000, 'location_id' => $this->location )
        );

        // Reached guard: the secretary holds the Invoice caps, so this cell
        // reaches VisitPricingService. This world has no (clinician, Location)
        // assignment, so the service answers CLINIC_PERMISSION_DENIED with
        // reason 'doctor_required' and VisitPricingController re-marks it.
        // Fails without: the 'reason' tag on the service denial plus the
        // re-marking branch in VisitPricingController::run.
        $this->assertUniformDenial( $denied, 'item 1 forbidden' );

        wp_set_current_user( $this->doctor );
        $allowed = $this->iv1_dispatch(
            'POST',
            self::DEFAULT_FEE,
            array(),
            $this->iv1_headers( $this->clinic ),
            array( 'amount' => 130000, 'location_id' => $this->location )
        );

        // Reached guard: the doctor is his own clinician, so the call passes.
        // Fails without: nothing — the positive control that the role marking
        // leaves the legitimate doctor write open.
        self::assertSame( 200, $allowed->get_status(), 'item 1 allowed — ' . $this->iv1_code( $allowed ) );
    }

    public function testItem2BookingWritesDenyStaffActorUniformlyAndKeepPatientProofDenial(): void
    {
        wp_set_current_user( $this->secretary );
        $slot = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Tehran' ) ) )->modify( '+3 days' )->format( 'Y-m-d' );
        $headers = $this->iv1_headers( $this->clinic );
        $writeRoutes = array(
            array( 'POST', self::HOLD, array( 'clinician_id' => $this->clinician, 'slot_date' => $slot, 'slot_time' => '10:00:00' ) ),
            array( 'POST', self::PREPARE, array( 'clinician_id' => $this->clinician, 'slot_date' => $slot, 'slot_time' => '10:00:00' ) ),
            array( 'POST', self::CONFIRM, array( 'hold_token' => 'absent-token' ) ),
            array( 'GET', self::RESUME, array( 'hold_token' => 'absent-token' ) ),
        );

        foreach ( $writeRoutes as [$method, $route, $params] ) {
            $denied = $this->iv1_dispatch( $method, $route, $params, $headers );

            // Reached guard: RestBase::require_patient_access saw reason
            // 'patient_role_required' on a route that opted in.
            // Fails without: the 'uniform_role_denial' option in
            // BookingController and the marking branch in RestBase.
            $this->assertUniformDenial( $denied, 'item 2 forbidden ' . $route );
        }

        wp_set_current_user( $this->patientUser );
        $proof = $this->iv1_dispatch(
            'POST',
            self::HOLD,
            array( 'clinician_id' => $this->clinician, 'slot_date' => $slot, 'slot_time' => '10:00:00' ),
            $this->iv1_headers( $this->clinic )
        );

        // Reached guard: the patient-role gate admits a patient actor and the
        // request stops at the proof gate, so the role marking stays narrow.
        // Fails without: the reason check on 'patient_role_required' in RestBase.
        $proofBody = is_array( $proof->get_data() ) ? $proof->get_data() : array();
        self::assertSame( 403, $proof->get_status(), 'item 2 allowed actor class — status' );
        self::assertSame( PatientAccess::PROOF_FAILED_CODE, (string) ( $proofBody['code'] ?? '' ), 'item 2 allowed actor class — code' );
        self::assertNotSame( self::UNIFORM_MSG, (string) ( $proofBody['message'] ?? '' ), 'item 2 allowed actor class — message' );

        $prepareProof = $this->iv1_dispatch(
            'POST',
            self::PREPARE,
            array( 'clinician_id' => $this->clinician, 'slot_date' => $slot, 'slot_time' => '10:00:00' ),
            $this->iv1_headers( $this->clinic )
        );

        // Same proof gate for the prepare route: the patient-role marking stays
        // out of this envelope. Fails without: the proof gate firing on POST /booking/prepare-clinic.
        $prepareProofBody = is_array( $prepareProof->get_data() ) ? $prepareProof->get_data() : array();
        self::assertSame( 403, $prepareProof->get_status(), 'item 2 prepare allowed actor class — status' );
        self::assertSame( PatientAccess::PROOF_FAILED_CODE, (string) ( $prepareProofBody['code'] ?? '' ), 'item 2 prepare allowed actor class — code' );
        self::assertNotSame( self::UNIFORM_MSG, (string) ( $prepareProofBody['message'] ?? '' ), 'item 2 prepare allowed actor class — message' );
    }

    public function testItem4ForeignAndAbsentObjectsStayNotFound(): void
    {
        wp_set_current_user( $this->secretary );

        $foreign = $this->iv1_dispatch( 'GET', sprintf( self::BILLING, $this->foreignVisit ), array(), $this->iv1_headers( $this->clinic, $this->location ) );

        // Reached guard: FinancePortalController::billing_visit_in_current_location
        // (src/Rest/FinancePortalController.php:1032-1039) compares the persisted
        // row with the trusted Clinic and with the current Location; the route
        // registered at :235-242 answers that 404 before billing_for_visit() is
        // called at :972, so the pricing service is not involved for that id.
        // Fails without: nothing in this PR — item 4 keeps the tenant guard as it
        // is, and this cell pins the answer it gives.
        self::assertSame( 404, $foreign->get_status(), 'item 4 foreign object — status' );
        self::assertSame( 'CLINIC_NOT_FOUND', $this->iv1_code( $foreign ), 'item 4 foreign object — code' );

        $absent = $this->iv1_dispatch( 'GET', sprintf( self::BILLING, 987654321 ), array(), $this->iv1_headers( $this->clinic, $this->location ) );

        // Full parity with the absent id: status, code, message and data match.
        // VisitPricingService::require_visit (:703-710) is not reachable from
        // REST for a foreign or absent id: billing_for_visit does not call it,
        // and its write-path callers reach locked_visit_for_write (:721-725)
        // first, so a cell for that guard would need a product change and is
        // not added here.
        self::assertSame( $foreign->get_status(), $absent->get_status(), 'item 4 foreign and absent — same status' );
        self::assertSame( $foreign->get_data(), $absent->get_data(), 'item 4 foreign and absent — same envelope' );
        $absentBody = is_array( $absent->get_data() ) ? $absent->get_data() : array();
        self::assertSame( 'ویزیت یافت نشد', (string) ( $absentBody['message'] ?? '' ), 'item 4 absent — the not-found message' );
        self::assertNotSame( self::UNIFORM_MSG, (string) ( $absentBody['message'] ?? '' ), 'item 4 absent — not the uniform role body' );
    }

    public function testItem5PurePatientActorOnFinancePortalIsForbiddenUniformly(): void
    {
        wp_set_current_user( $this->patientUser );
        $denied = $this->iv1_dispatch( 'GET', sprintf( self::BILLING, $this->visit ), array(), $this->iv1_headers( $this->clinic, $this->location ) );

        // Reached guard: FinancePortalController::permission saw a pure patient
        // actor ahead of Clinic scope establishment.
        // Fails without: the is_pure_patient_actor branch in
        // FinancePortalController::permission.
        $this->assertUniformDenial( $denied, 'item 5 forbidden' );

        wp_set_current_user( $this->doctor );
        $allowed = $this->iv1_dispatch( 'GET', sprintf( self::BILLING, $this->visit ), array(), $this->iv1_headers( $this->clinic, $this->location ) );

        // Reached guard: a clinical staff actor passes the actor-class gate and
        // reads the billing view.
        // Fails without: nothing — the positive control for the same branch.
        self::assertSame( 200, $allowed->get_status(), 'item 5 allowed — ' . $this->iv1_code( $allowed ) );
    }

    public function testItem6ReportCapabilityDenialIsForbiddenUniformly(): void
    {
        $today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Tehran' ) ) )->format( 'Y-m-d' );
        wp_set_current_user( $this->manager );
        $denied = $this->iv1_dispatch( 'GET', self::FOLLOW_UPS, array( 'from' => $today, 'to' => $today ), $this->iv1_headers( $this->clinic, $this->location ) );

        // Reached guard: ReportService::run computes the missing report
        // capability and throws ReportException CLINIC_PERMISSION_DENIED 403.
        // Fails without: the ReportException branch in ReportsController::staff.
        $this->assertUniformDenial( $denied, 'item 6 forbidden' );

        wp_set_current_user( $this->doctor );
        $allowed = $this->iv1_dispatch( 'GET', self::FOLLOW_UPS, array( 'from' => $today, 'to' => $today ), $this->iv1_headers( $this->clinic, $this->location ) );

        // Reached guard: the doctor holds cpms_report_read and cpms_medical_read.
        // Fails without: nothing — the positive control for the same branch.
        self::assertSame( 200, $allowed->get_status(), 'item 6 allowed — ' . $this->iv1_code( $allowed ) );
    }
}
