<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Auth\PatientSessionScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * POST /clinic/v1/booking/prepare-clinic — the thin patient-proofed bridge to
 * PatientBindingPromoter::prepare_booking_clinic.
 *
 * Real database rows, real REST dispatch via rest_do_request with a live
 * logged-in session cookie. The fixture world mirrors the clinic preparation
 * suite: two clinics, one doctor holding membership in both, a patient proved
 * in clinic A, the slot in clinic B (listed). Clinic C is unlisted.
 */
final class PatientBookingPrepareClinicRouteTest extends WP_UnitTestCase {

    private const NS         = '/clinic/v1';
    private const ROUTE      = '/clinic/v1/booking/prepare-clinic';
    private const HOLD       = '/clinic/v1/booking/hold';
    private const R6_MESSAGE = 'آماده‌سازی مطب انتخاب‌شده انجام نشد. لطفاً دوباره با کد پیامکی وارد شوید.';
    private const NID_SHARED = '0100000002';
    private const BIRTH_DATE = '1990-05-14';

    private string $slotDate;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        wp_set_current_user( 0 );
        $this->slotDate = gmdate( 'Y-m-d', time() + 7 * 86400 );
    }

    protected function tearDown(): void {
        wp_set_current_user( 0 );
        App::resetScope();
        Settings::flushCache();
        parent::tearDown();
    }

    public function testCaseAPreparesBookingClinicAndStampsSession(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125551001';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $response = $this->dispatchPrepareWithSession(
            $session['userId'],
            $session['token'],
            [
                'clinician_id' => $world['clinicianId'],
                'slot_date'    => $this->slotDate,
                'slot_time'    => '10:00',
                'slot_id'      => $slot_id,
                'location_id'  => $world['locationB'],
            ]
        );

        self::assertSame( 200, $response->get_status() );
        self::assertSame( [ 'prepared' => true ], $response->get_data() );

        $rows = $this->patientsInClinic( $world['clinicB'] );
        self::assertCount( 1, $rows, 'one patient row exists in the booking Clinic' );
        $row = $rows[0];
        self::assertSame( 'Niloofar', (string) $row['first_name'] );
        self::assertSame( 'Kiani', (string) $row['last_name'] );
        self::assertSame( $mobile, (string) $row['mobile'] );
        self::assertSame( self::NID_SHARED, (string) $row['national_id'] );
        self::assertSame( self::BIRTH_DATE, (string) $row['birth_date'] );
        self::assertSame( 'active', (string) $row['status'] );

        $stored = \WP_Session_Tokens::get_instance( $session['userId'] )->get( $session['token'] );
        self::assertIsArray( $stored, 'the session token is readable after the prepare call' );
        self::assertSame(
            $world['clinicB'],
            (int) ( $stored[ PatientSessionScope::SESSION_CLINIC_KEY ] ?? 0 ),
            'the session clinic switched to the booking Clinic'
        );
    }

    public function testCaseBAnonymousCallerGetsTheSiblingAnswer(): void {
        $body = [
            'clinician_id' => 1,
            'slot_date'    => $this->slotDate,
            'slot_time'    => '10:00',
            'slot_id'      => 1,
            'location_id'  => 1,
        ];

        wp_set_current_user( 0 );
        $prepare = $this->dispatchAnonymousJson( self::ROUTE, $body );
        $hold    = $this->dispatchAnonymousJson( self::HOLD, $body );

        self::assertNotSame( 200, $prepare->get_status(), 'an anonymous caller is refused' );
        self::assertSame( $hold->get_status(), $prepare->get_status(), 'status matches the sibling route' );
        self::assertSame( $hold->get_data(), $prepare->get_data(), 'envelope matches the sibling route' );
    }

    public function testCaseCRoleWithoutPatientAccessGetsTheSiblingUniformDenial(): void {
        $secretary = $this->makeUser( 'prep_sec_' . uniqid(), RolesAndCapabilities::ROLE_SECRETARY );

        wp_set_current_user( $secretary );
        $nonce  = wp_create_nonce( 'wp_rest' );
        $prepare = $this->dispatchJsonOnce( self::ROUTE, $nonce, [
            'clinician_id' => 1,
            'slot_date'    => $this->slotDate,
            'slot_time'    => '10:00',
            'slot_id'      => 1,
            'location_id'  => 1,
        ] );
        $hold    = $this->dispatchJsonOnce( self::HOLD, $nonce, [
            'clinician_id' => 1,
            'slot_date'    => $this->slotDate,
            'slot_time'    => '10:00',
            'slot_id'      => 1,
            'location_id'  => 1,
        ] );

        self::assertSame( $hold->get_status(), $prepare->get_status(), 'status matches the sibling route' );
        self::assertSame( $hold->get_data(), $prepare->get_data(), 'envelope matches the sibling route' );
        self::assertSame( 403, $prepare->get_status() );
        self::assertSame( 'CLINIC_PERMISSION_DENIED', (string) ( $prepare->get_data()['code'] ?? '' ) );
        self::assertSame( 'دسترسی ندارید', (string) ( $prepare->get_data()['message'] ?? '' ) );
    }

    public function testCaseDMissingMobileProofForLiveAccountMobileYieldsR6(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $session = $this->seedSessionWithBindingButNoLiveMobileProof( $world['clinicA'] );

        $response = $this->dispatchPrepareWithSession(
            $session['userId'],
            $session['token'],
            [
                'clinician_id' => $world['clinicianId'],
                'slot_date'    => $this->slotDate,
                'slot_time'    => '10:00',
                'slot_id'      => $slot_id,
                'location_id'  => $world['locationB'],
            ]
        );

        $this->assertR6Failure( $response, [ 'Preparation Clinic' ] );
    }

    public function testCaseEUnlistedBookingClinicYieldsR6(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicC'], $world['locationC'], $world['clinicianId'] );
        $mobile  = '09125551004';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $response = $this->dispatchPrepareWithSession(
            $session['userId'],
            $session['token'],
            [
                'clinician_id' => $world['clinicianId'],
                'slot_date'    => $this->slotDate,
                'slot_time'    => '10:00',
                'slot_id'      => $slot_id,
                'location_id'  => $world['locationC'],
            ]
        );

        $this->assertR6Failure( $response, [ 'Preparation Clinic' ] );
    }

    public function testCaseFRateLimitConvertsToR6AfterTenCalls(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125551006';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $body = [
            'clinician_id' => $world['clinicianId'],
            'slot_date'    => $this->slotDate,
            'slot_time'    => '10:00',
            'slot_id'      => $slot_id,
            'location_id'  => $world['locationB'],
        ];

        $statuses = [];
        $last     = null;
        for ( $i = 0; $i < 11; $i++ ) {
            $last    = $this->dispatchPrepareWithSession( $session['userId'], $session['token'], $body );
            $statuses[] = $last->get_status();
        }

        self::assertSame( 200, $statuses[0], 'first call is allowed' );
        self::assertSame( 200, $statuses[9], 'tenth call is allowed' );
        self::assertSame( 403, $statuses[10], 'eleventh call is refused' );
        $this->assertR6Failure( $last, [ 'Preparation Clinic' ] );
    }

    public function testCaseGClinicIdInBodyIsIgnoredClinicComesFromSlot(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125551007';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $source_patients = $this->patientsInClinic( $world['clinicA'] );
        self::assertCount( 1, $source_patients, 'fixture: the source patient is the only row in clinic A' );

        $response = $this->dispatchPrepareWithSession(
            $session['userId'],
            $session['token'],
            [
                'clinician_id' => $world['clinicianId'],
                'slot_date'    => $this->slotDate,
                'slot_time'    => '10:00',
                'slot_id'      => $slot_id,
                'location_id'  => $world['locationB'],
                'clinic_id'    => $world['clinicA'],
            ]
        );

        self::assertSame( 200, $response->get_status() );
        self::assertSame( [ 'prepared' => true ], $response->get_data() );

        self::assertCount( 1, $this->patientsInClinic( $world['clinicB'] ), 'the booking Clinic gained exactly one row' );
        self::assertCount( 1, $this->patientsInClinic( $world['clinicA'] ), 'clinic A keeps only the source row' );
    }

    public function testCaseHFailureEnvelopesAreByteIdenticalAndClinicless(): void {
        // Same three refusals as cases D, E and F — the three bodies must match.
        $worldD   = $this->seedBookingWorld();
        $slotD    = $this->insertSlot( $worldD['clinicB'], $worldD['locationB'], $worldD['clinicianId'] );
        $sessionD = $this->seedSessionWithBindingButNoLiveMobileProof( $worldD['clinicA'] );
        $responseD = $this->dispatchPrepareWithSession(
            $sessionD['userId'],
            $sessionD['token'],
            [
                'clinician_id' => $worldD['clinicianId'],
                'slot_date'    => $this->slotDate,
                'slot_time'    => '10:00',
                'slot_id'      => $slotD,
                'location_id'  => $worldD['locationB'],
            ]
        );

        $worldE   = $this->seedBookingWorld();
        $slotE    = $this->insertSlot( $worldE['clinicC'], $worldE['locationC'], $worldE['clinicianId'] );
        $sessionE = $this->seedProvedSourceSession( $worldE['clinicA'], '09125551008', self::NID_SHARED );
        $responseE = $this->dispatchPrepareWithSession(
            $sessionE['userId'],
            $sessionE['token'],
            [
                'clinician_id' => $worldE['clinicianId'],
                'slot_date'    => $this->slotDate,
                'slot_time'    => '10:00',
                'slot_id'      => $slotE,
                'location_id'  => $worldE['locationC'],
            ]
        );

        $worldF   = $this->seedBookingWorld();
        $slotF    = $this->insertSlot( $worldF['clinicB'], $worldF['locationB'], $worldF['clinicianId'] );
        $sessionF = $this->seedProvedSourceSession( $worldF['clinicA'], '09125551009', self::NID_SHARED );
        $bodyF    = [
            'clinician_id' => $worldF['clinicianId'],
            'slot_date'    => $this->slotDate,
            'slot_time'    => '10:00',
            'slot_id'      => $slotF,
            'location_id'  => $worldF['locationB'],
        ];
        $responseF = null;
        for ( $i = 0; $i < 11; $i++ ) {
            $responseF = $this->dispatchPrepareWithSession( $sessionF['userId'], $sessionF['token'], $bodyF );
        }

        $failures = [ $responseD, $responseE, $responseF ];
        foreach ( $failures as $index => $failure ) {
            self::assertInstanceOf( WP_REST_Response::class, $failure );
            self::assertSame( 403, $failure->get_status(), 'failure ' . $index . ' status' );
            $data = $failure->get_data();
            self::assertIsArray( $data, 'failure ' . $index . ' data' );
            self::assertSame( 'CLINIC_PERMISSION_DENIED', (string) ( $data['code'] ?? '' ), 'failure ' . $index . ' code' );
            self::assertSame( self::R6_MESSAGE, (string) ( $data['message'] ?? '' ), 'failure ' . $index . ' message' );
        }
        self::assertSame( $responseD->get_data(), $responseE->get_data(), 'D and E bodies match' );
        self::assertSame( $responseD->get_data(), $responseF->get_data(), 'D and F bodies match' );

        $clinic_names = [
            $worldD['clinicB'],
            $worldE['clinicC'],
            $worldF['clinicB'],
        ];
        foreach ( $clinic_names as $clinic_name_id ) {
            $name = (string) App::db()->fetchValue(
                'SELECT name FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d',
                [ (int) $clinic_name_id ]
            );
            foreach ( $failures as $index => $failure ) {
                self::assertStringNotContainsString( $name, (string) wp_json_encode( $failure->get_data() ), 'failure ' . $index . ' leaks no clinic name' );
            }
        }
    }

    private function assertR6Failure( WP_REST_Response $response, array $forbidden_fragments ): void {
        self::assertSame( 403, $response->get_status() );
        $data = $response->get_data();
        self::assertIsArray( $data );
        self::assertSame( 'CLINIC_PERMISSION_DENIED', (string) ( $data['code'] ?? '' ) );
        self::assertSame( self::R6_MESSAGE, (string) ( $data['message'] ?? '' ) );
        $encoded = (string) wp_json_encode( $data );
        foreach ( $forbidden_fragments as $fragment ) {
            self::assertStringNotContainsString( $fragment, $encoded, 'the failure body names no clinic' );
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatchPrepareWithSession( int $userId, string $token, array $body ): WP_REST_Response {
        return $this->withSessionCookie(
            $userId,
            $token,
            function () use ( $userId, $body ): WP_REST_Response {
                wp_set_current_user( $userId );
                return $this->dispatchJsonOnce( self::ROUTE, wp_create_nonce( 'wp_rest' ), $body );
            }
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatchAnonymousJson( string $route, array $body ): WP_REST_Response {
        $previous = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null;
        unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
        wp_set_current_user( 0 );
        try {
            return $this->dispatchJsonOnce( $route, null, $body );
        } finally {
            if ( null !== $previous ) {
                $_COOKIE[ LOGGED_IN_COOKIE ] = $previous;
            }
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatchJsonOnce( string $route, ?string $nonce, array $body ): WP_REST_Response {
        $request = new WP_REST_Request( 'POST', $route );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( (string) wp_json_encode( $body ) );
        if ( null !== $nonce && '' !== $nonce ) {
            $request->set_header( 'X-WP-Nonce', $nonce );
        }

        $response = rest_do_request( $request );
        self::assertNotNull( $response, 'the REST server produced a response' );

        return $response instanceof WP_REST_Response ? $response : rest_ensure_response( $response );
    }

    private function withSessionCookie( int $userId, string $token, callable $callback ): mixed {
        $previousCookie = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null;
        $previousUserId = get_current_user_id();
        $exp            = time() + PatientSessionProofStore::SESSION_TTL_SECONDS;

        wp_set_current_user( $userId );
        $_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $userId, $exp, 'logged_in', $token );
        App::patient_session_scope()->set_in_process_session_token( $userId, $token );

        try {
            return $callback();
        } finally {
            App::patient_session_scope()->reset_in_process_state();
            if ( null === $previousCookie ) {
                unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
            } else {
                $_COOKIE[ LOGGED_IN_COOKIE ] = $previousCookie;
            }
            wp_set_current_user( $previousUserId );
        }
    }

    /**
     * @return array{userId: int, token: string, now: int, sourceId: int}
     */
    private function seedProvedSourceSession( int $clinic_id, string $mobile, string $national_id, string $first = 'Niloofar', string $last = 'Kiani' ): array {
        $user_id   = $this->makeUser( 'prep_pat_' . uniqid() );
        $this->makeActiveAccount( $user_id, $mobile );
        [ $token, $now ] = $this->startSession( $user_id, $mobile );
        $source_id = $this->insertSourcePatient( $clinic_id, 'MR-SRC-' . uniqid(), $first, $last, $mobile, $national_id, self::BIRTH_DATE );
        $this->provePatient( $user_id, $clinic_id, $source_id, $now, $token );

        return [ 'userId' => $user_id, 'token' => $token, 'now' => $now, 'sourceId' => $source_id ];
    }

    /**
     * Session that proves the binding edge (patient mobile) but carries no
     * proof for the live account mobile, so the promoter must refuse.
     *
     * @return array{userId: int, token: string, now: int, sourceId: int}
     */
    private function seedSessionWithBindingButNoLiveMobileProof( int $clinic_id ): array {
        $account_mobile = '09125551901';
        $patient_mobile = '09125551902';
        $user_id        = $this->makeUser( 'prep_mis_' . uniqid() );
        $this->makeActiveAccount( $user_id, $account_mobile );

        $store = new PatientSessionProofStore();
        $token = $store->issue_non_persistent_auth_cookie( $user_id );
        self::assertNotSame( '', $token, 'fixture: a live session token was issued' );
        $now = time();
        self::assertTrue( $store->record_mobile_proof( $user_id, $patient_mobile, $now, $token ), 'fixture: the patient-mobile proof was recorded' );

        $source_id = $this->insertSourcePatient( $clinic_id, 'MR-SRC-' . uniqid(), 'Niloofar', 'Kiani', $patient_mobile, self::NID_SHARED, self::BIRTH_DATE );
        $this->provePatient( $user_id, $clinic_id, $source_id, $now, $token );

        return [ 'userId' => $user_id, 'token' => $token, 'now' => $now, 'sourceId' => $source_id ];
    }

    private function provePatient( int $user_id, int $clinic_id, int $patient_id, int $now, string $token ): void {
        $logins  = new PatientLoginRepository( App::db() );
        $binding = $logins->upsert_active_binding( $user_id, $clinic_id, $patient_id, App::db()->nowUtcSql() );
        self::assertGreaterThan( 0, (int) $binding['id'], 'fixture: an active binding exists' );
        $store = new PatientSessionProofStore();
        self::assertTrue(
            $store->record_binding_proof( $user_id, $clinic_id, $patient_id, (int) $binding['id'], (string) $binding['verified_at'], $now, $token ),
            'fixture: the binding proof was recorded'
        );
    }

    private function insertSourcePatient( int $clinic_id, string $mrn, string $first, string $last, string $mobile, string $national_id, string $birth_date ): int {
        $now = App::db()->nowUtcSql();
        self::assertTrue(
            App::db()->insert(
                'cpms_patients',
                [
                    'clinic_id'   => $clinic_id,
                    'mrn'         => $mrn,
                    'first_name'  => $first,
                    'last_name'   => $last,
                    'mobile'      => $mobile,
                    'national_id' => $national_id,
                    'birth_date'  => $birth_date,
                    'status'      => 'active',
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            ),
            'fixture: the source patient row was inserted'
        );
        $id = (int) App::db()->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $id, 'fixture: the source patient id is readable' );

        return $id;
    }

    private function insertSlot( int $clinic_id, int $location_id, int $clinician_id ): int {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_schedule_slots
                 (clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count, is_open, created_at, updated_at)
             VALUES (%d, %d, %d, %s, %s, 20, 4, 0, 0, 1, %s, %s)', // phpcs:ignore
            $clinic_id,
            $location_id,
            $clinician_id,
            $this->slotDate,
            '10:00:00',
            $now,
            $now
        ) );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $id, 'fixture: the booking slot was inserted' );

        return $id;
    }

    private function insertClinician( int $clinic_id, int $wp_user_id, string $name ): int {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
             VALUES (%d, %s, %d, 1, %s, %s)', // phpcs:ignore
            $clinic_id,
            $name,
            $wp_user_id,
            $now,
            $now
        ) );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $id, 'fixture: the clinician row was inserted' );

        return $id;
    }

    private function createOrganization(): int {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex( random_bytes( 5 ) );
        $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_organizations (name, slug, status, created_at, updated_at)
             VALUES (%s, %s, %s, %s, %s)', // phpcs:ignore
            'Preparation Org ' . $unique,
            'prep-org-' . $unique,
            'active',
            $now,
            $now
        ) );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 1, $id, 'fixture: organization id is dynamic' );

        return $id;
    }

    private function createClinic( int $organization_id, string $tag ): int {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex( random_bytes( 4 ) );
        $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (organization_id, name, slug, timezone, created_at, updated_at)
             VALUES (%d, %s, %s, %s, %s, %s)', // phpcs:ignore
            $organization_id,
            'Preparation Clinic ' . $tag . ' ' . $unique,
            'prep-clinic-' . strtolower( $tag ) . '-' . $unique,
            'Asia/Tehran',
            $now,
            $now
        ) );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 1, $id, 'fixture: clinic id is dynamic' );

        return $id;
    }

    private function createLocation( int $clinic_id, string $name ): int {
        global $wpdb;
        $now    = App::db()->nowUtcSql();
        $unique = bin2hex( random_bytes( 4 ) );
        $wpdb->query( $wpdb->prepare(
            'INSERT INTO ' . $wpdb->prefix . 'cpms_locations (clinic_id, name, slug, timezone, is_primary, is_active, created_at, updated_at)
             VALUES (%d, %s, %s, %s, 1, 1, %s, %s)', // phpcs:ignore
            $clinic_id,
            $name . ' ' . $unique,
            'prep-loc-' . $unique,
            'Asia/Tehran',
            $now,
            $now
        ) );
        $id = (int) $wpdb->insert_id;
        self::assertGreaterThan( 0, $id, 'fixture: location id is readable' );

        return $id;
    }

    /**
     * @return array{org: int, clinicA: int, clinicB: int, clinicC: int, locationA: int, locationB: int, locationC: int, clinicianId: int, doctorUserId: int}
     */
    private function seedBookingWorld(): array {
        $organization_id = $this->createOrganization();
        $clinic_a        = $this->createClinic( $organization_id, 'Alpha' );
        $clinic_b        = $this->createClinic( $organization_id, 'Beta' );
        $clinic_c        = $this->createClinic( $organization_id, 'Gamma' );
        $location_a      = $this->createLocation( $clinic_a, 'Alpha Location' );
        $location_b      = $this->createLocation( $clinic_b, 'Beta Location' );
        $location_c      = $this->createLocation( $clinic_c, 'Gamma Location' );

        $doctor_user_id = $this->makeUser( 'prep_doc_' . uniqid(), RolesAndCapabilities::ROLE_DOCTOR );
        $clinician_id   = $this->insertClinician( $clinic_a, $doctor_user_id, 'Dr Preparation' );
        self::assertGreaterThan(
            0,
            cpms_test_seed_membership( $doctor_user_id, $clinic_b, RolesAndCapabilities::ROLE_DOCTOR ),
            'fixture: the clinician participates in the booking Clinic'
        );
        App::settingsFactory()->forClinic( $clinic_b )->set( 'public.listing_opt_in', true );

        return [
            'org'          => $organization_id,
            'clinicA'      => $clinic_a,
            'clinicB'      => $clinic_b,
            'clinicC'      => $clinic_c,
            'locationA'    => $location_a,
            'locationB'    => $location_b,
            'locationC'    => $location_c,
            'clinicianId'  => $clinician_id,
            'doctorUserId' => $doctor_user_id,
        ];
    }

    private function makeUser( string $login, string $role = RolesAndCapabilities::ROLE_PATIENT ): int {
        $user_id = (int) wp_create_user( $login, 'pass-12345', $login . '@test.local' );
        self::assertGreaterThan( 0, $user_id, 'fixture: the user was created' );
        $user = get_userdata( $user_id );
        self::assertNotFalse( $user, 'fixture: the user object is readable' );
        $user->set_role( $role );

        return $user_id;
    }

    private function makeActiveAccount( int $user_id, string $mobile ): void {
        $logins     = new PatientLoginRepository( App::db() );
        $account_id = $logins->insert_pending_account( $user_id, $mobile, 'Prep', 'Patient' );
        self::assertGreaterThan( 0, $account_id, 'fixture: the pending account was inserted' );
        $logins->activate_account_from_pending( $account_id, $user_id );
        $account = $logins->find_account_by_user_id( $user_id );
        self::assertNotNull( $account, 'fixture: the account exists' );
        self::assertSame( PatientLoginRepository::STATE_ACTIVE, (string) $account['state'], 'fixture: the account is active' );
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function startSession( int $user_id, string $mobile ): array {
        $store = new PatientSessionProofStore();
        $token = $store->issue_non_persistent_auth_cookie( $user_id );
        self::assertNotSame( '', $token, 'fixture: a live session token was issued' );
        $now = time();
        self::assertTrue( $store->record_mobile_proof( $user_id, $mobile, $now, $token ), 'fixture: the mobile proof was recorded' );

        return [ $token, $now ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function patientsInClinic( int $clinic_id ): array {
        $rows = App::db()->fetchAll(
            'SELECT id, mrn, first_name, last_name, mobile, national_id, birth_date, status FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d ORDER BY id ASC',
            [ $clinic_id ]
        );

        return is_array( $rows ) ? $rows : [];
    }
}
