<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use WP_REST_Request;
use WP_REST_Response;
use WP_Session_Tokens;
use WP_UnitTestCase;

/** REST response-object coverage; not final HTTP serving, JSONP, or races. */
final class PatientTwoProofRouteTest extends WP_UnitTestCase {
    private int $userId;
    private int $patientId;
    private string $mobile;
    private string $nid;
    private string $wrongNid;
    private string $token;
    private int $clinicId = 1;
    private static int $seq = 0;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        PatientTwoProofTestHelper::reset();
        App::resetScope();
        \ClinicCore\Settings\Settings::flushCache();
        App::settingsFactory()->forClinic( $this->clinicId )->set( 'public.listing_opt_in', true );
        \ClinicCore\Settings\Settings::flushCache();
        ++self::$seq;
        $this->mobile   = sprintf( '0912997%04d', self::$seq );
        $this->nid      = PatientTwoProofTestHelper::next_valid_national_id();
        $this->wrongNid = PatientTwoProofTestHelper::next_valid_national_id();
        $login         = 'two_proof_route_' . wp_generate_uuid4();
        $this->userId  = (int) wp_create_user( $login, wp_generate_password(), $login . '@example.invalid' );
        self::assertGreaterThan( 0, $this->userId );
        $user = get_userdata( $this->userId );
        self::assertNotFalse( $user );
        $user->set_role( RolesAndCapabilities::ROLE_PATIENT );
        $db = App::db();
        ( new PatientLoginRepository( $db ) )->insert_pending_account( $this->userId, $this->mobile );
        self::assertTrue(
            $db->insert(
                'cpms_patients',
                [
                    'clinic_id' => $this->clinicId,
                    'mrn' => 'TPR-' . substr( wp_generate_uuid4(), 0, 24 ),
                    'first_name' => 'Synthetic',
                    'last_name' => 'RouteFixture',
                    'mobile' => $this->mobile,
                    'national_id' => $this->nid,
                    'status' => 'active',
                    'created_at' => $db->nowUtcSql(),
                    'updated_at' => $db->nowUtcSql(),
                ]
            )
        );
        $this->patientId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $this->patientId );
        $this->token = ( new PatientSessionProofStore() )->issue_non_persistent_auth_cookie( $this->userId );
        self::assertNotSame( '', $this->token );
        PatientTwoProofTestHelper::reset();
    }

    protected function tearDown(): void {
        PatientTwoProofTestHelper::reset();
        App::resetScope();
        \ClinicCore\Settings\Settings::flushCache();
        parent::tearDown();
    }

    /**
     * T1/T3/T4, denial (a). Mutation: accepting an unproved durable binding in
     * PatientAccess::level_for_verified_patient breaks the two 403 assertions.
     */
    public function testPatientMeRouteNeedsBothSessionProofs(): void {
        $this->assertFixtures();
        $this->assertAnonymousMobileRefused( '/patient/me', 'GET' );
        $this->stampMobile();
        $initial = $this->dispatch( 'POST', '/patient/link-record', $this->payload(), true );
        self::assertSame( 200, $initial->get_status() );
        self::assertIsArray( ( new PatientLoginRepository( App::db() ) )->find_binding( $this->userId, $this->clinicId, $this->patientId, true ) );

        // A second live session on an active, durably bound account has no proofs.
        $this->token = ( new PatientSessionProofStore() )->issue_non_persistent_auth_cookie( $this->userId );
        self::assertNotSame( '', $this->token );
        $this->assertFixtures();
        self::assertSame( 'active', ( new PatientLoginRepository( App::db() ) )->find_account_by_user_id( $this->userId )['state'] );
        $this->assertRefusedWithoutSessionIssue( 'GET', '/patient/me', [] );
        $this->stampMobile();
        $this->assertFixtures();
        $this->assertRefusedWithoutSessionIssue( 'GET', '/patient/me', [] );

        // Same session and same GET shape after matching NID via the real route.
        self::assertSame( 200, $this->dispatch( 'POST', '/patient/link-record', $this->payload(), true )->get_status() );
        $allowed = $this->dispatch( 'GET', '/patient/me', [], true );
        self::assertSame( 200, $allowed->get_status() );
        self::assertSame( $this->patientId, (int) $allowed->get_data()['data']['id'] );
        self::assertSame( 'Synthetic', $allowed->get_data()['data']['first_name'] );
    }

    /**
     * Denial (a). Mutation: removing the mobile-entry requirement from
     * PatientSessionProofStore::has_valid_binding_proof permits the final GET.
     */
    public function testPatientMeRouteRefusesBindingProofWithoutMobileProof(): void {
        $this->assertFixtures();
        $this->stampMobile();
        self::assertSame( 200, $this->dispatch( 'POST', '/patient/link-record', $this->payload(), true )->get_status() );
        $control = $this->dispatch( 'GET', '/patient/me', [], true );
        self::assertSame( 200, $control->get_status() );
        self::assertSame( $this->patientId, (int) $control->get_data()['data']['id'] );

        $manager = WP_Session_Tokens::get_instance( $this->userId );
        $session = $manager->get( $this->token );
        self::assertIsArray( $session );
        self::assertNotEmpty( $session[ PatientSessionProofStore::KEY_MOBILE_PROOFS ][ $this->mobile ] );
        self::assertNotEmpty( $session[ PatientSessionProofStore::KEY_BINDING_PROOFS ] );
        $bindings = $session[ PatientSessionProofStore::KEY_BINDING_PROOFS ];

        // Keep the actor, token, binding proof and durable rows; remove one mobile entry.
        unset( $session[ PatientSessionProofStore::KEY_MOBILE_PROOFS ][ $this->mobile ] );
        $manager->update( $this->token, $session );
        $after = $manager->get( $this->token );
        self::assertIsArray( $after );
        self::assertArrayNotHasKey( $this->mobile, $after[ PatientSessionProofStore::KEY_MOBILE_PROOFS ] );
        self::assertSame( $bindings, $after[ PatientSessionProofStore::KEY_BINDING_PROOFS ] );
        self::assertSame( $session, $after, 'the stored session differs only by the removed mobile entry' );
        $this->assertFixtures();
        $this->assertRefusedWithoutSessionIssue( 'GET', '/patient/me', [] );
        self::assertSame( $bindings, $manager->get( $this->token )[ PatientSessionProofStore::KEY_BINDING_PROOFS ] );
    }

    /**
     * T2/T3/T4, denial (a). Mutation: bypassing registration's NID input/comparison
     * protection or its registration-mobile-proof gates breaks the refusal matrix.
     */
    public function testRegisterRouteRefusalsPreservePendingAccountAndRecord(): void {
        $this->exerciseCompletionRoute( '/patient/register' );
    }

    /**
     * T2/T3/T4, denial (a). Mutation: bypassing promoter NID input/comparison
     * protection or its mobile-proof requirement breaks the refusal matrix.
     */
    public function testLinkRecordRouteRefusalsPreservePendingAccountAndRecord(): void {
        $this->exerciseCompletionRoute( '/patient/link-record' );
    }

    private function exerciseCompletionRoute( string $route ): void {
        $this->assertFixtures();
        $this->assertAnonymousMobileRefused( $route, 'POST' );
        // Correct NID but an unverified session: no proof-store entry was written.
        $this->assertFixtures();
        $this->assertRefusedWithoutSessionIssue( 'POST', $route, $this->payload() );
        $this->stampMobile();
        $wrong = $this->payload();
        $wrong['national_id'] = $this->wrongNid;
        $this->assertFixtures();
        $this->assertRefusedWithoutSessionIssue( 'POST', $route, $wrong );
        $missing = $this->payload();
        unset( $missing['national_id'] );
        $this->assertFixtures();
        $this->assertRefusedWithoutSessionIssue( 'POST', $route, $missing );
        $ok = $this->dispatch( 'POST', $route, $this->payload(), true );
        self::assertSame( 200, $ok->get_status(), 'positive control: same shape with both proofs' );
        $repo = new PatientLoginRepository( App::db() );
        self::assertSame( 'active', $repo->find_account_by_user_id( $this->userId )['state'] );
        self::assertIsArray( $repo->find_binding( $this->userId, $this->clinicId, $this->patientId, true ) );
        self::assertGreaterThan( 0, (int) App::db()->fetchValue( 'SELECT identity_id FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d', [ $this->patientId ] ) );
        $me = $this->dispatch( 'GET', '/patient/me', [], true );
        self::assertSame( 200, $me->get_status() );
        self::assertSame( $this->patientId, (int) $me->get_data()['data']['id'] );
    }

    /** Production store API, as used after OTP verification; not an SMS delivery test. */
    private function stampMobile(): void {
        $store = new PatientSessionProofStore();
        self::assertTrue( $store->record_mobile_proof( $this->userId, $this->mobile, null, $this->token ) );
        self::assertTrue( $store->record_registration_mobile_proof( $this->userId, $this->clinicId, $this->mobile, null, $this->token ) );
    }

    private function assertFixtures(): void {
        $db = App::db();
        $row = $db->fetchRow( 'SELECT id, mobile, national_id, status FROM ' . $db->table( 'cpms_patients' ) . ' WHERE id = %d', [ $this->patientId ] );
        self::assertIsArray( $row );
        self::assertSame( $this->mobile, $row['mobile'] );
        self::assertSame( $this->nid, $row['national_id'] );
        self::assertSame( 'active', $row['status'] );
        $account = ( new PatientLoginRepository( $db ) )->find_account_by_user_id( $this->userId );
        self::assertIsArray( $account );
        self::assertSame( $this->mobile, $account['mobile'] );
    }

    /** Snapshot rows, not just counts: catches inserts and state/identity changes. */
    private function durableState(): array {
        $db = App::db();
        return [
            'logins' => $db->fetchAll( 'SELECT * FROM ' . $db->table( 'cpms_patient_logins' ) . ' ORDER BY id' ),
            'patients' => $db->fetchAll( 'SELECT * FROM ' . $db->table( 'cpms_patients' ) . ' ORDER BY id' ),
            'links' => $db->fetchAll( 'SELECT * FROM ' . $db->table( 'cpms_patient_user_links' ) . ' ORDER BY id' ),
        ];
    }

    private function assertRefusedWithoutSessionIssue( string $method, string $route, array $body, bool $authenticated = true ): void {
        $before = $this->durableState();
        $sessions = WP_Session_Tokens::get_instance( $this->userId )->get_all();
        $issued = [];
        $capture = static function ( string $cookie, int $expire, int $expiration, int $uid ) use ( &$issued ): void {
            $issued[] = $uid;
        };
        add_action( 'set_logged_in_cookie', $capture, 10, 4 );
        try {
            $response = $this->dispatch( $method, $route, $body, $authenticated );
        } finally {
            remove_action( 'set_logged_in_cookie', $capture, 10 );
        }
        self::assertSame( 403, $response->get_status(), 'denial class (a): HTTP 403 and CLINIC_PATIENT_PROOF_FAILED' );
        self::assertSame( 'CLINIC_PATIENT_PROOF_FAILED', $response->get_data()['code'] );
        self::assertSame( $before, $this->durableState(), 'account/binding rows and record activation unchanged' );
        self::assertSame( $sessions, WP_Session_Tokens::get_instance( $this->userId )->get_all() );
        self::assertSame( [], $issued, 'refused request issues no logged-in cookie' );
    }

    private function assertAnonymousMobileRefused( string $route, string $method ): void {
        // Denial (a): anonymous known-mobile request returns 403 CLINIC_PATIENT_PROOF_FAILED.
        // Durable rows and session records are unchanged; no logged-in cookie is issued.
        // Authentication or proof checks may cause refusal; this case does not isolate either.
        $this->assertFixtures();
        $this->assertRefusedWithoutSessionIssue( $method, $route, [ 'mobile' => $this->mobile, 'clinic_id' => $this->clinicId ], false );
    }

    private function payload(): array {
        return [
            'clinic_id' => $this->clinicId,
            'mobile' => $this->mobile,
            'national_id' => $this->nid,
            'given_name' => 'Synthetic',
            'family_name' => 'RouteFixture',
            'birth_date' => '1991-03-15',
        ];
    }

    private function dispatch( string $method, string $route, array $body, bool $authenticated ): WP_REST_Response {
        PatientTwoProofTestHelper::reset();
        if ( $authenticated ) {
            wp_set_current_user( $this->userId );
            $_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->userId, time() + PatientSessionProofStore::SESSION_TTL_SECONDS, 'logged_in', $this->token );
            App::patient_session_scope()->set_in_process_session_token( $this->userId, $this->token );
        }
        $request = new WP_REST_Request( $method, '/clinic/v1' . $route );
        if ( 'GET' === $method ) {
            $request->set_query_params( $body );
        } else {
            $request->set_header( 'Content-Type', 'application/json' );
            $request->set_body( (string) wp_json_encode( $body ) );
        }
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        $response = rest_do_request( $request );
        // T3: body includes the error message; headers and request URL parts too.
        foreach ( [ $this->nid, $this->wrongNid ] as $nid ) {
            foreach ( [ $response->get_data(), $response->get_headers(), $request->get_route(), $request->get_query_params() ] as $surface ) {
                self::assertStringNotContainsString( $nid, (string) wp_json_encode( $surface ) );
            }
        }
        return $response;
    }
}
