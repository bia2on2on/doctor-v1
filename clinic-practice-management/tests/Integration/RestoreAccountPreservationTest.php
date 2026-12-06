<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\OtpService;
use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Application\Backup\RestoreIdentityCleanup;
use ClinicCore\Application\Backup\RestoreTableLoader;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Backup\RestoreDumpReader;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Otp\OtpPolicy;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use ClinicCore\Tests\Support\SignedExpirationFixture;
use WP_Session_Tokens;
use WP_UnitTestCase;

/**
 * Integration tests for restore preservation of `kind='account'` rows while
 * closing only `kind='binding'` rows and destroying sessions (`T-A1`-`T-A3`).
 */
final class RestoreAccountPreservationTest extends WP_UnitTestCase {
    use SignedExpirationFixture;

    private static int $seq = 0;

    private string $dumpFile = '';
    private int $orgId       = 0;
    private int $clinicId    = 0;
    private int $locationId  = 0;
    private int $clinicianId = 0;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        PatientTwoProofTestHelper::reset();
        App::resetScope();

        $db  = App::db();
        $now = $db->nowUtcSql();

        $this->orgId = (int) $db->fetchValue(
            'SELECT id FROM ' . $db->table( 'cpms_organizations' ) . ' ORDER BY id ASC LIMIT 1'
        );
        if ( $this->orgId <= 0 ) {
            self::assertTrue(
                $db->insert(
                    'cpms_organizations',
                    [
                        'name'       => 'RAP Org ' . $this->nextUniqueToken(),
                        'slug'       => 'rap-org-' . $this->nextUniqueToken(),
                        'status'     => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                )
            );
            $this->orgId = $db->wpdb_last_insert_id();
        }
        self::assertGreaterThan( 0, $this->orgId );

        $clinicSlug = 'rap-clinic-' . $this->nextUniqueToken();
        self::assertTrue(
            $db->insert(
                'cpms_clinics',
                [
                    'organization_id' => $this->orgId,
                    'name'            => 'RAP Clinic ' . $clinicSlug,
                    'slug'            => $clinicSlug,
                    'timezone'        => 'UTC',
                    'status'          => 'active',
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]
            )
        );
        $this->clinicId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $this->clinicId );

        self::assertTrue(
            $db->insert(
                'cpms_locations',
                [
                    'clinic_id'  => $this->clinicId,
                    'name'       => 'RAP Loc ' . $this->nextUniqueToken(),
                    'slug'       => 'rap-loc-' . $this->nextUniqueToken(),
                    'timezone'   => 'UTC',
                    'is_primary' => 1,
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );
        $this->locationId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $this->locationId );

        $docUserId = $this->makeUser( 'rap_doc_' . $this->nextUniqueToken(), RolesAndCapabilities::ROLE_DOCTOR );
        cpms_test_seed_membership( $docUserId, $this->clinicId, RolesAndCapabilities::ROLE_DOCTOR );
        self::assertTrue(
            $db->insert(
                'cpms_clinicians',
                [
                    'clinic_id'  => $this->clinicId,
                    'wp_user_id' => $docUserId,
                    'full_name'  => 'Dr RAP ' . $this->nextUniqueToken(),
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );
        $this->clinicianId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $this->clinicianId );

        $this->installSignedExpiration( time() + 30 * 86400 );
        wp_set_current_user( 0 );
    }

    protected function tearDown(): void {
        if ( '' !== $this->dumpFile ) {
            foreach ( (array) glob( $this->dumpFile . '*' ) as $path ) {
                if ( is_file( (string) $path ) ) {
                    unlink( (string) $path );
                }
            }
        }
        PatientTwoProofTestHelper::reset();
        remove_all_filters( 'cpms_license_public_key' );
        wp_set_current_user( 0 );
        App::resetScope();
        parent::tearDown();
    }

    /**
     * T-A1: RestoreIdentityCleanup::revoke() closes active bindings, preserves
     * active and reception-closed account rows, destroys sessions, and leaves
     * patient and clinical rows intact.
     */
    public function testRevokePreservesActiveAndReceptionClosedAccountsAndClinicalData(): void {
        $db         = App::db();
        $logins     = new PatientLoginRepository( $db );
        $loginsTbl  = $db->table( 'cpms_patient_logins' );
        $patientTbl = $db->table( 'cpms_patients' );
        $visitTbl   = $db->table( 'cpms_visits' );
        $now        = $db->nowUtcSql();

        $activeMob  = $this->nextUniqueMobile();
        $activeNid  = $this->nextUniqueValidNationalId();
        $activeUser = $this->makeUser( 'rap_a1_act_' . $this->nextUniqueToken(), RolesAndCapabilities::ROLE_PATIENT );
        $activeHash = (string) get_userdata( $activeUser )->user_pass;
        $preToken   = ( new PatientSessionProofStore() )->issue_non_persistent_auth_cookie( $activeUser );
        self::assertNotSame( '', $preToken );
        self::assertTrue( WP_Session_Tokens::get_instance( $activeUser )->verify( $preToken ) );

        $patientId = $this->insertPatient( $this->clinicId, 'MR-RAP-A1-' . $this->nextUniqueToken(), 'Sara', 'Ahmadi', $activeMob, $activeNid );
        self::assertTrue(
            $db->insert(
                'cpms_visits',
                [
                    'clinic_id'     => $this->clinicId,
                    'location_id'   => $this->locationId,
                    'clinician_id'  => $this->clinicianId,
                    'patient_id'    => $patientId,
                    'source'        => 'walk_in',
                    'status'        => 'consultation_completed',
                    'visit_date'    => '2026-11-20',
                    'check_in_at'   => $now,
                    'waiting_since' => $now,
                    'called_at'     => $now,
                    'active'        => 1,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]
            )
        );
        $visitId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $visitId );

        $activeAcctId = $logins->insert_pending_account( $activeUser, $activeMob, 'Sara', 'Ahmadi' );
        self::assertGreaterThan( 0, $activeAcctId );
        $logins->activate_account_from_pending( $activeAcctId, $activeUser );
        $binding   = $logins->upsert_active_binding( $activeUser, $this->clinicId, $patientId, $now );
        $bindingId = (int) $binding['id'];
        self::assertGreaterThan( 0, $bindingId );

        $closedMob    = $this->nextUniqueMobile();
        $closedUser   = $this->makeUser( 'rap_a1_cls_' . $this->nextUniqueToken(), RolesAndCapabilities::ROLE_PATIENT );
        $closedAcctId = $logins->insert_pending_account( $closedUser, $closedMob, 'Closed', 'Patient' );
        self::assertGreaterThan( 0, $closedAcctId );
        self::assertTrue( $logins->close_account( $closedUser ) );

        $activeAcctBefore = $db->fetchRow(
            'SELECT id, kind, wp_user_id, mobile, state, live_key, account_key FROM %i WHERE id = %d',
            [ $loginsTbl, $activeAcctId ]
        );
        $bindingBefore    = $db->fetchRow(
            'SELECT id, kind, wp_user_id, state, clinic_id, patient_id, live_key, account_key FROM %i WHERE id = %d',
            [ $loginsTbl, $bindingId ]
        );
        $closedAcctBefore = $db->fetchRow(
            'SELECT id, kind, wp_user_id, mobile, state, live_key, account_key FROM %i WHERE id = %d',
            [ $loginsTbl, $closedAcctId ]
        );
        $patientBefore    = $db->fetchRow(
            'SELECT id, clinic_id, mrn, first_name, last_name, mobile, national_id, status FROM %i WHERE id = %d',
            [ $patientTbl, $patientId ]
        );
        $visitBefore      = $db->fetchRow(
            'SELECT id, clinic_id, location_id, clinician_id, patient_id, status, visit_date FROM %i WHERE id = %d',
            [ $visitTbl, $visitId ]
        );

        self::assertIsArray( $activeAcctBefore );
        self::assertSame( 'active', $activeAcctBefore['state'] );
        self::assertSame( (string) $activeUser, $activeAcctBefore['account_key'] );
        self::assertNull( $activeAcctBefore['live_key'] );

        self::assertIsArray( $bindingBefore );
        self::assertSame( 'active', $bindingBefore['state'] );
        self::assertSame( $this->clinicId . ':' . $patientId, $bindingBefore['live_key'] );

        self::assertIsArray( $closedAcctBefore );
        self::assertSame( 'closed', $closedAcctBefore['state'] );
        self::assertSame( (string) $closedUser, $closedAcctBefore['account_key'] );

        self::assertIsArray( $patientBefore );
        self::assertIsArray( $visitBefore );

        ( new RestoreIdentityCleanup( $db ) )->revoke();

        // Positive witness: binding closed + live_key cleared; sessions destroyed.
        $bindingAfter = $db->fetchRow(
            'SELECT id, kind, wp_user_id, state, clinic_id, patient_id, live_key, account_key FROM %i WHERE id = %d',
            [ $loginsTbl, $bindingId ]
        );
        self::assertSame(
            [
                'id'          => (string) $bindingId,
                'kind'        => 'binding',
                'wp_user_id'  => (string) $activeUser,
                'state'       => 'closed',
                'clinic_id'   => (string) $this->clinicId,
                'patient_id'  => (string) $patientId,
                'live_key'    => null,
                'account_key' => null,
            ],
            $bindingAfter
        );
        self::assertFalse( WP_Session_Tokens::get_instance( $activeUser )->verify( $preToken ) );
        self::assertSame( $activeHash, $db->fetchValue( 'SELECT user_pass FROM %i WHERE ID = %d', [ $db->wpdb()->users, $activeUser ] ) );

        // Active account preserved; reception-closed control remains closed; patient & visit preserved.
        $activeAcctAfter = $db->fetchRow(
            'SELECT id, kind, wp_user_id, mobile, state, live_key, account_key FROM %i WHERE id = %d',
            [ $loginsTbl, $activeAcctId ]
        );
        $closedAcctAfter = $db->fetchRow(
            'SELECT id, kind, wp_user_id, mobile, state, live_key, account_key FROM %i WHERE id = %d',
            [ $loginsTbl, $closedAcctId ]
        );
        $patientAfter    = $db->fetchRow(
            'SELECT id, clinic_id, mrn, first_name, last_name, mobile, national_id, status FROM %i WHERE id = %d',
            [ $patientTbl, $patientId ]
        );
        $visitAfter      = $db->fetchRow(
            'SELECT id, clinic_id, location_id, clinician_id, patient_id, status, visit_date FROM %i WHERE id = %d',
            [ $visitTbl, $visitId ]
        );

        self::assertSame( $activeAcctBefore, $activeAcctAfter );
        self::assertSame( $closedAcctBefore, $closedAcctAfter );
        self::assertSame( $patientBefore, $patientAfter );
        self::assertSame( $visitBefore, $visitAfter );
    }

    /**
     * T-A2: RestoreTableLoader::load() closes only restored binding rows while
     * preserving active and reception-closed account rows, patients, and visits.
     */
    public function testRestoreLoadPreservesActiveAndReceptionClosedAccountsAndClinicalData(): void {
        $db             = App::db();
        $ledger         = $db->table( 'schema_migrations' );
        $version        = (string) $db->fetchValue( 'SELECT MAX(version) FROM %i', [ $ledger ] );
        $this->dumpFile = sys_get_temp_dir() . '/cpms-rap-load-' . bin2hex( random_bytes( 6 ) ) . '.sql';

        $activeUser = $this->makeUser( 'rap_a2_act_' . $this->nextUniqueToken(), RolesAndCapabilities::ROLE_PATIENT );
        $closedUser = $this->makeUser( 'rap_a2_cls_' . $this->nextUniqueToken(), RolesAndCapabilities::ROLE_PATIENT );
        $activeMob  = $this->nextUniqueMobile();
        $closedMob  = $this->nextUniqueMobile();
        $activeNid  = $this->nextUniqueValidNationalId();

        $this->emptyTarget();

        self::assertTrue( $db->insert( 'cpms_organizations', [ 'id' => 11, 'name' => 'RAP Org', 'slug' => 'rap-org-a2', 'status' => 'active', 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue( $db->insert( 'cpms_clinics', [ 'id' => 12, 'organization_id' => 11, 'name' => 'RAP Clinic', 'slug' => 'rap-clinic-a2', 'timezone' => 'UTC', 'status' => 'active', 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue( $db->insert( 'cpms_locations', [ 'id' => 13, 'clinic_id' => 12, 'name' => 'RAP Loc', 'slug' => 'rap-loc-a2', 'timezone' => 'UTC', 'is_primary' => 1, 'is_active' => 1, 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue( $db->insert( 'cpms_clinicians', [ 'id' => 14, 'clinic_id' => 12, 'full_name' => 'Dr Restore', 'is_active' => 1, 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue(
            $db->insert(
                'cpms_patients',
                [
                    'id'          => 15,
                    'clinic_id'   => 12,
                    'mrn'         => 'MR-RAP-A2',
                    'first_name'  => 'Mina',
                    'last_name'   => 'Karimi',
                    'mobile'      => $activeMob,
                    'national_id' => $activeNid,
                    'status'      => 'active',
                    'created_at'  => '2026-11-20 00:00:00.000',
                    'updated_at'  => '2026-11-20 00:00:00.000',
                ]
            )
        );
        self::assertTrue(
            $db->insert(
                'cpms_visits',
                [
                    'id'           => 16,
                    'clinic_id'    => 12,
                    'location_id'  => 13,
                    'clinician_id' => 14,
                    'patient_id'   => 15,
                    'source'       => 'walk_in',
                    'status'       => 'consultation_completed',
                    'visit_date'   => '2026-11-20',
                    'check_in_at'  => '2026-11-20 09:00:00.000',
                    'active'       => 1,
                    'created_at'   => '2026-11-20 09:00:00.000',
                    'updated_at'   => '2026-11-20 09:00:00.000',
                ]
            )
        );
        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'id'                  => 21,
                    'kind'                => 'binding',
                    'wp_user_id'          => $activeUser,
                    'state'               => 'active',
                    'clinic_id'           => 12,
                    'patient_id'          => 15,
                    'verified_at'         => '2026-11-20 08:00:00.000',
                    'verification_method' => 'two_factor',
                    'live_key'            => '12:15',
                    'created_at'          => '2026-11-20 08:00:00.000',
                    'updated_at'          => '2026-11-20 08:00:00.000',
                ]
            )
        );
        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'id'          => 22,
                    'kind'        => 'account',
                    'wp_user_id'  => $activeUser,
                    'mobile'      => $activeMob,
                    'state'       => 'active',
                    'account_key' => $activeUser,
                    'created_at'  => '2026-11-20 08:00:00.000',
                    'updated_at'  => '2026-11-20 08:00:00.000',
                ]
            )
        );
        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'id'          => 23,
                    'kind'        => 'account',
                    'wp_user_id'  => $closedUser,
                    'mobile'      => $closedMob,
                    'state'       => 'closed',
                    'account_key' => $closedUser,
                    'created_at'  => '2026-11-20 08:00:00.000',
                    'updated_at'  => '2026-11-20 08:00:00.000',
                ]
            )
        );

        $loginsTbl  = $db->table( 'cpms_patient_logins' );
        $patientTbl = $db->table( 'cpms_patients' );
        $visitTbl   = $db->table( 'cpms_visits' );

        $patientBefore = $db->fetchRow( 'SELECT id, clinic_id, mrn, first_name, last_name, mobile, national_id, status FROM %i WHERE id = %d', [ $patientTbl, 15 ] );
        $visitBefore   = $db->fetchRow( 'SELECT id, clinic_id, location_id, clinician_id, patient_id, status, visit_date FROM %i WHERE id = %d', [ $visitTbl, 16 ] );
        $acctsBefore   = $db->fetchAll( 'SELECT id, kind, wp_user_id, mobile, state, live_key, account_key FROM %i WHERE id IN (22, 23) ORDER BY id', [ $loginsTbl ] );

        self::assertIsArray( $patientBefore );
        self::assertIsArray( $visitBefore );
        self::assertCount( 2, $acctsBefore );

        ( new BackupSqlDumper( $db ) )->dumpToFile( $this->dumpFile );
        $this->emptyTarget();
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i', [ $loginsTbl ] ) );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i', [ $patientTbl ] ) );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i', [ $visitTbl ] ) );

        $loader = new RestoreTableLoader( $db );
        $plan   = $loader->preflight( new RestoreDumpReader( $this->dumpFile ), $version );
        $result = $loader->load( $plan, new RestoreDumpReader( $this->dumpFile ) );

        self::assertSame( 1, $result['bindings_closed'], 'only the single binding row is closed by load()' );
        self::assertSame(
            [
                [
                    'id'          => '21',
                    'kind'        => 'binding',
                    'wp_user_id'  => (string) $activeUser,
                    'state'       => 'closed',
                    'live_key'    => null,
                    'account_key' => null,
                ],
            ],
            $db->fetchAll( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i WHERE id = %d', [ $loginsTbl, 21 ] )
        );
        self::assertSame(
            $acctsBefore,
            $db->fetchAll( 'SELECT id, kind, wp_user_id, mobile, state, live_key, account_key FROM %i WHERE id IN (22, 23) ORDER BY id', [ $loginsTbl ] )
        );
        self::assertSame( $patientBefore, $db->fetchRow( 'SELECT id, clinic_id, mrn, first_name, last_name, mobile, national_id, status FROM %i WHERE id = %d', [ $patientTbl, 15 ] ) );
        self::assertSame( $visitBefore, $db->fetchRow( 'SELECT id, clinic_id, location_id, clinician_id, patient_id, status, visit_date FROM %i WHERE id = %d', [ $visitTbl, 16 ] ) );
    }

    /**
     * T-A3: After revoke() keeps the account active and closes the binding,
     * pre-restore sessions are destroyed, unproved/OTP-only/wrong-NID attempts
     * stay denied, and fresh OTP + matching NID via PatientBindingPromoter
     * restores LEVEL_FULL access.
     */
    public function testPostRevokeAccessRequiresFreshTwoFactorProofViaPromoter(): void {
        $db         = App::db();
        $logins     = new PatientLoginRepository( $db );
        $proofStore = new PatientSessionProofStore();
        $access     = App::patient_access();
        $nowSql     = $db->nowUtcSql();

        $mob       = $this->nextUniqueMobile();
        $nid       = $this->nextUniqueValidNationalId();
        $wrongNid  = $this->nextUniqueValidNationalId();
        self::assertNotSame( $nid, $wrongNid );
        $userId    = $this->makeUser( 'rap_a3_' . $this->nextUniqueToken(), RolesAndCapabilities::ROLE_PATIENT );
        $patientId = $this->insertPatient( $this->clinicId, 'MR-RAP-A3-' . $this->nextUniqueToken(), 'Reza', 'Moradi', $mob, $nid );
        $linkId    = $this->insertLegacyUserLink( $this->clinicId, $patientId, $userId, $mob );
        $this->insertIdentityEdges( $this->orgId, $patientId, $userId, $mob );

        $acctId = $logins->insert_pending_account( $userId, $mob, 'Reza', 'Moradi' );
        self::assertGreaterThan( 0, $acctId );
        $logins->activate_account_from_pending( $acctId, $userId );
        $binding   = $logins->upsert_active_binding( $userId, $this->clinicId, $patientId, $nowSql );
        $bindingId = (int) $binding['id'];
        self::assertGreaterThan( 0, $bindingId );

        $preToken = $proofStore->issue_non_persistent_auth_cookie( $userId );
        self::assertNotSame( '', $preToken );
        self::assertTrue( $proofStore->record_mobile_proof( $userId, $mob, time(), $preToken ) );
        self::assertTrue(
            $proofStore->record_binding_proof(
                $userId,
                $this->clinicId,
                $patientId,
                $bindingId,
                (string) $binding['verified_at'],
                time(),
                $preToken
            )
        );
        self::assertSame( PatientAccess::LEVEL_FULL, $access->level( $userId, $patientId, $this->clinicId, time(), $preToken ) );

        ( new RestoreIdentityCleanup( $db ) )->revoke();

        // Pre-restore session is destroyed; binding is closed; account stays active.
        self::assertFalse( WP_Session_Tokens::get_instance( $userId )->verify( $preToken ) );
        $acctRow = $logins->find_account_by_user_id( $userId );
        self::assertIsArray( $acctRow );
        self::assertSame( PatientLoginRepository::STATE_ACTIVE, $acctRow['state'] );
        $closedBinding = $logins->find_binding( $userId, $this->clinicId, $patientId, false );
        self::assertIsArray( $closedBinding );
        self::assertSame( PatientLoginRepository::STATE_CLOSED, $closedBinding['state'] );
        self::assertNull( $closedBinding['live_key'] );

        // (i) Plain post-restore session without proof -> LEVEL_NONE and 403 gate refusal.
        $plainToken = $proofStore->issue_non_persistent_auth_cookie( $userId );
        self::assertNotSame( '', $plainToken );
        self::assertSame( PatientAccess::LEVEL_NONE, $access->level( $userId, $patientId, $this->clinicId, time(), $plainToken ) );
        self::assertSame( [], $access->proved_patient_ids( $userId, $this->clinicId, time(), $plainToken ) );
        $this->withSessionCookie(
            $userId,
            $plainToken,
            function () use ( $access, $userId, $patientId, $linkId ): void {
                $decision = $access->authorize_request( $userId, $this->clinicId, $patientId, $linkId, PatientAccess::MODE_CLINICAL );
                self::assertFalse( $decision['allowed'] );
                self::assertSame( 403, $decision['http_status'] );
                self::assertSame( PatientAccess::PROOF_FAILED_CODE, $decision['code'] );
            }
        );

        // OTP-login session (mobile proof only) -> still LEVEL_NONE and 403 gate refusal.
        $this->seedOtp( $this->clinicId, $mob, '415263', OtpService::PURPOSE_LOGIN );
        $otpLoginToken = '';
        $capture       = static function ( string $cookie, int $expire, int $expiration, int $uid, string $scheme, string $tok ) use ( $userId, &$otpLoginToken ): void {
            if ( $uid === $userId ) {
                $otpLoginToken = $tok;
            }
        };
        add_action( 'set_logged_in_cookie', $capture, 10, 6 );
        try {
            $loginResult = App::otpService()->verify( $mob, '415263', OtpService::PURPOSE_LOGIN, '198.51.100.21' );
        } finally {
            remove_action( 'set_logged_in_cookie', $capture, 10 );
            App::patient_session_scope()->reset_in_process_state();
        }
        self::assertTrue( (bool) ( $loginResult['session_issued'] ?? false ) );
        self::assertNotSame( '', $otpLoginToken );
        self::assertTrue( $proofStore->has_valid_mobile_proof( $userId, $mob, time(), $otpLoginToken ) );
        self::assertSame( PatientAccess::LEVEL_NONE, $access->level( $userId, $patientId, $this->clinicId, time(), $otpLoginToken ) );
        self::assertSame( [], $access->proved_patient_ids( $userId, $this->clinicId, time(), $otpLoginToken ) );
        $this->withSessionCookie(
            $userId,
            $otpLoginToken,
            function () use ( $access, $userId, $patientId, $linkId ): void {
                $decision = $access->authorize_request( $userId, $this->clinicId, $patientId, $linkId, PatientAccess::MODE_CLINICAL );
                self::assertFalse( $decision['allowed'] );
                self::assertSame( 403, $decision['http_status'] );
                self::assertSame( PatientAccess::PROOF_FAILED_CODE, $decision['code'] );
            }
        );

        // (iii) Wrong NID with fresh verify_mobile OTP -> refused (403) and binding remains closed.
        $this->seedOtp( $this->clinicId, $mob, '516273', OtpService::PURPOSE_VERIFY_MOBILE );
        $wrongNidCode   = '';
        $wrongNidStatus = 0;
        try {
            App::patient_binding_promoter()->promote(
                $userId,
                $this->clinicId,
                $mob,
                $wrongNid,
                '516273',
                '198.51.100.21',
                time(),
                $otpLoginToken
            );
            self::fail( 'Wrong NID promotion must fail closed.' );
        } catch ( BookingException $e ) {
            $wrongNidCode   = $e->errorCode;
            $wrongNidStatus = $e->httpStatus;
        }
        self::assertSame( PatientAccess::PROOF_FAILED_CODE, $wrongNidCode );
        self::assertSame( 403, $wrongNidStatus );
        self::assertNull( $logins->find_binding( $userId, $this->clinicId, $patientId, true ) );
        self::assertSame( PatientAccess::LEVEL_NONE, $access->level( $userId, $patientId, $this->clinicId, time(), $otpLoginToken ) );

        // (ii) Positive control: fresh verify_mobile OTP + matching NID via promoter -> LEVEL_FULL regained.
        $this->seedOtp( $this->clinicId, $mob, '617283', OtpService::PURPOSE_VERIFY_MOBILE );
        $promoted = App::patient_binding_promoter()->promote(
            $userId,
            $this->clinicId,
            $mob,
            $nid,
            '617283',
            '198.51.100.21',
            time(),
            $otpLoginToken
        );
        self::assertSame( $patientId, $promoted['patient_id'] );
        self::assertSame( $this->clinicId, $promoted['clinic_id'] );
        self::assertSame( $bindingId, $promoted['binding_id'] );

        $reactivated = $logins->find_binding( $userId, $this->clinicId, $patientId, true );
        self::assertIsArray( $reactivated );
        self::assertSame( PatientLoginRepository::STATE_ACTIVE, $reactivated['state'] );
        self::assertSame( $this->clinicId . ':' . $patientId, $reactivated['live_key'] );

        self::assertSame( PatientAccess::LEVEL_FULL, $access->level( $userId, $patientId, $this->clinicId, time(), $otpLoginToken ) );
        self::assertSame( [ $patientId ], $access->proved_patient_ids( $userId, $this->clinicId, time(), $otpLoginToken ) );
        $this->withSessionCookie(
            $userId,
            $otpLoginToken,
            function () use ( $access, $userId, $patientId, $linkId ): void {
                $decision = $access->authorize_request( $userId, $this->clinicId, $patientId, $linkId, PatientAccess::MODE_CLINICAL );
                self::assertTrue( $decision['allowed'] );
                self::assertSame( 200, $decision['http_status'] );
            }
        );
    }

    private function nextUniqueToken(): string {
        ++self::$seq;

        return self::$seq . '_' . bin2hex( random_bytes( 4 ) );
    }

    private function nextUniqueMobile(): string {
        ++self::$seq;

        return '0912' . sprintf( '%07d', 9400000 + self::$seq );
    }

    private function nextUniqueValidNationalId(): string {
        ++self::$seq;
        $base = '049' . sprintf( '%06d', 800000 + self::$seq );
        $sum  = 0;
        for ( $i = 0; $i < 9; ++$i ) {
            $sum += (int) $base[ $i ] * ( 10 - $i );
        }
        $rem   = $sum % 11;
        $check = $rem < 2 ? $rem : 11 - $rem;

        return $base . (string) $check;
    }

    private function makeUser( string $login, string $role ): int {
        $userId = (int) wp_create_user( $login, 'pass-rap-' . $this->nextUniqueToken(), $login . '@rap.test.local' );
        self::assertGreaterThan( 0, $userId );
        $user = get_userdata( $userId );
        self::assertNotFalse( $user );
        $user->set_role( $role );

        return $userId;
    }

    private function insertPatient(
        int $clinicId,
        string $mrn,
        string $firstName,
        string $lastName,
        string $mobile,
        string $nationalId
    ): int {
        $db  = App::db();
        $now = $db->nowUtcSql();
        self::assertTrue(
            $db->insert(
                'cpms_patients',
                [
                    'clinic_id'   => $clinicId,
                    'mrn'         => $mrn,
                    'first_name'  => $firstName,
                    'last_name'   => $lastName,
                    'mobile'      => $mobile,
                    'national_id' => $nationalId,
                    'status'      => 'active',
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            )
        );
        $patientId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $patientId );

        return $patientId;
    }

    private function insertLegacyUserLink( int $clinicId, int $patientId, int $userId, string $mobile ): int {
        $db  = App::db();
        $now = $db->nowUtcSql();
        self::assertTrue(
            $db->insert(
                'cpms_patient_user_links',
                [
                    'clinic_id'      => $clinicId,
                    'patient_id'     => $patientId,
                    'wp_user_id'     => $userId,
                    'mobile_at_link' => $mobile,
                    'is_primary'     => 1,
                    'linked_at'      => $now,
                ]
            )
        );
        $linkId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $linkId );

        return $linkId;
    }

    private function insertIdentityEdges( int $orgId, int $patientId, int $userId, string $mobile ): int {
        $db  = App::db();
        $now = $db->nowUtcSql();
        self::assertTrue(
            $db->insert(
                'cpms_patient_identities',
                [
                    'organization_id'   => $orgId,
                    'internal_ref'      => 'RAP-ID-' . $this->nextUniqueToken(),
                    'normalized_mobile' => $mobile,
                    'created_at'        => $now,
                    'updated_at'        => $now,
                ]
            )
        );
        $identityId = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $identityId );

        self::assertSame(
            1,
            $db->execute(
                'UPDATE ' . $db->table( 'cpms_patients' ) . ' SET identity_id = %d WHERE id = %d',
                [ $identityId, $patientId ]
            )
        );

        self::assertTrue(
            $db->insert(
                'cpms_patient_identity_links',
                [
                    'organization_id' => $orgId,
                    'identity_id'     => $identityId,
                    'wp_user_id'      => $userId,
                    'mobile_at_link'  => $mobile,
                    'is_primary'      => 1,
                    'linked_at'       => $now,
                ]
            )
        );

        return $identityId;
    }

    private function seedOtp( int $clinicId, string $mobile, string $code, string $purpose ): void {
        $pepper = defined( 'CPMS_PEPPER' ) && '' !== (string) CPMS_PEPPER
            ? (string) CPMS_PEPPER
            : (string) get_option( 'cpms_otp_pepper', '' );
        if ( '' === $pepper ) {
            $pepper = bin2hex( random_bytes( 32 ) );
            update_option( 'cpms_otp_pepper', $pepper, 'no' );
        }

        self::assertTrue(
            App::db()->insert(
                'cpms_otp_tokens',
                [
                    'clinic_id'  => $clinicId,
                    'mobile'     => $mobile,
                    'purpose'    => $purpose,
                    'code_hash'  => OtpPolicy::hashCode( $code, $pepper ),
                    'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 180 ) . '.000',
                    'attempts'   => 0,
                    'created_at' => App::db()->nowUtcSql(),
                ]
            )
        );
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withSessionCookie( int $userId, string $sessionToken, callable $callback ): mixed {
        $prevCookie = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null;
        $prevUserId = get_current_user_id();
        $exp        = time() + PatientSessionProofStore::SESSION_TTL_SECONDS;

        wp_set_current_user( $userId );
        $_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $userId, $exp, 'logged_in', $sessionToken );
        App::patient_session_scope()->set_in_process_session_token( $userId, $sessionToken );

        try {
            return $callback();
        } finally {
            App::patient_session_scope()->reset_in_process_state();
            if ( null === $prevCookie ) {
                unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
            } else {
                $_COOKIE[ LOGGED_IN_COOKIE ] = $prevCookie;
            }
            wp_set_current_user( $prevUserId );
        }
    }

    private function emptyTarget(): void {
        $db   = App::db();
        $skip = array_map( static fn ( string $short ): string => $db->table( $short ), RestoreTableLoader::SKIP_TABLES );
        $pref = $db->table( '' );
        $rows = $db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $db->esc_like( $pref ) . '%' ]
        );
        $tables = [];
        foreach ( $rows as $row ) {
            $tables[] = (string) $row['table_name'];
        }
        sort( $tables );

        self::assertTrue( $db->query( 'SET FOREIGN_KEY_CHECKS = 0' ) );
        foreach ( $tables as $table ) {
            if ( in_array( $table, $skip, true ) ) {
                continue;
            }
            self::assertTrue( $db->query( 'DELETE FROM %i', [ $table ] ) );
        }
        self::assertTrue( $db->query( 'SET FOREIGN_KEY_CHECKS = 1' ) );
    }

    /**
     * T-A4 (RESTORE-STEP2, cell account_key_recompute): with a RestoreUserIdMap the
     * loader remaps `wp_user_id` through the map, then the validator recomputes the
     * account row's `account_key` from that mapped id (`live_key` stays NULL) and
     * closes the binding row — preserving the account row itself.
     * Reached guard: K::validate_and_recompute() called from the map branch of load().
     * Fails without: the account row would keep its NULL key and the binding its live key.
     */
    public function testRestoreLoadWithUserIdMapRecomputesAccountKeyFromMappedUser(): void {
        $db        = App::db();
        $loginsTbl = $db->table( 'cpms_patient_logins' );
        $patient   = $this->seedMapModeLoginFixture( false );
        $map       = $this->buildUserIdMap( $patient['user'] );

        $loader = new RestoreTableLoader( $db );
        $plan   = $loader->preflight( new RestoreDumpReader( $this->dumpFile ), $patient['version'], $map );
        $result = $loader->load( $plan, new RestoreDumpReader( $this->dumpFile ), $map );

        self::assertSame( 1, $result['bindings_closed'], 'the single binding row is closed' );
        self::assertSame(
            [
                'id'          => '21',
                'kind'        => 'binding',
                'wp_user_id'  => (string) $patient['user'],
                'state'       => 'closed',
                'live_key'    => null,
                'account_key' => null,
            ],
            $db->fetchRow( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i WHERE id = %d', [ $loginsTbl, 21 ] ),
            'the binding row is closed with no keys'
        );
        self::assertSame(
            [
                'id'          => '22',
                'kind'        => 'account',
                'wp_user_id'  => (string) $patient['user'],
                'state'       => 'active',
                'live_key'    => null,
                'account_key' => (string) $patient['user'],
            ],
            $db->fetchRow( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i WHERE id = %d', [ $loginsTbl, 22 ] ),
            'the account key is recomputed from the mapped user id and the row stays active'
        );
        self::assertSame( 'MR-RAP-A4', $db->fetchValue( 'SELECT mrn FROM %i WHERE id = %d', [ $db->table( 'cpms_patients' ), 15 ] ), 'the patient row is loaded' );
    }

    /**
     * T-A5 (RESTORE-STEP2, cell account_key_recompute refusal): an account row whose
     * `account_key` differs from its (mapped) `wp_user_id` is refused with
     * RESTORE_ACCOUNT_KEY_MISMATCH and the whole load rolls back.
     * Reached guard: the mismatch branch of K::validate_and_recompute() inside the single transaction.
     * Fails without: the inconsistent account row would be written as-is.
     */
    public function testRestoreLoadWithUserIdMapRefusesMismatchedAccountKeyWithZeroRows(): void {
        $db        = App::db();
        $loginsTbl = $db->table( 'cpms_patient_logins' );
        $patient   = $this->seedMapModeLoginFixture( true );
        $map       = $this->buildUserIdMap( $patient['user'] );

        $loader = new RestoreTableLoader( $db );
        $plan   = $loader->preflight( new RestoreDumpReader( $this->dumpFile ), $patient['version'], $map );
        $code   = '';
        try {
            $loader->load( $plan, new RestoreDumpReader( $this->dumpFile ), $map );
        } catch ( \ClinicCore\Infrastructure\Backup\BackupException $error ) {
            $code = $error->getErrorCode();
        }

        self::assertSame( 'RESTORE_ACCOUNT_KEY_MISMATCH', $code, 'a mismatched account key refuses the load' );
        self::assertNull( $db->fetchValue( 'SELECT id FROM %i WHERE id = %d', [ $loginsTbl, 22 ] ), 'the account row is rolled back' );
        self::assertNull( $db->fetchValue( 'SELECT id FROM %i WHERE id = %d', [ $loginsTbl, 21 ] ), 'the binding row is rolled back' );
        self::assertNull( $db->fetchValue( 'SELECT id FROM %i WHERE id = %d', [ $db->table( 'cpms_patients' ), 15 ] ), 'the patient row is rolled back' );
        self::assertNull( $db->fetchValue( 'SELECT id FROM %i WHERE id = %d', [ $db->table( 'cpms_organizations' ), 11 ] ), 'the organization row is rolled back' );
    }

    /**
     * Seeds org 11 / clinic 12 / patient 15 / binding 21 / account 22, dumps them with
     * BackupSqlDumper and empties the target. The account row carries a NULL key (to be
     * recomputed) or, with $mismatchedKey, a key that differs from its wp_user_id.
     * Returns the dump inputs of the map-mode load.
     *
     * @return array{user: int, version: string}
     */
    private function seedMapModeLoginFixture( bool $mismatchedKey ): array {
        $db             = App::db();
        $ledger         = $db->table( 'schema_migrations' );
        $version        = (string) $db->fetchValue( 'SELECT MAX(version) FROM %i', [ $ledger ] );
        $this->dumpFile = sys_get_temp_dir() . '/cpms-rap-map-' . bin2hex( random_bytes( 6 ) ) . '.sql';
        $user           = $this->makeUser( 'rap_a4_' . $this->nextUniqueToken(), RolesAndCapabilities::ROLE_PATIENT );
        $accountKey     = $mismatchedKey ? $user + 100000 : null;
        $mobile         = $this->nextUniqueMobile();
        $nid            = $this->nextUniqueValidNationalId();

        $this->emptyTarget();

        self::assertTrue( $db->insert( 'cpms_organizations', [ 'id' => 11, 'name' => 'RAP Org', 'slug' => 'rap-org-a4', 'status' => 'active', 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue( $db->insert( 'cpms_clinics', [ 'id' => 12, 'organization_id' => 11, 'name' => 'RAP Clinic', 'slug' => 'rap-clinic-a4', 'timezone' => 'UTC', 'status' => 'active', 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue( $db->insert( 'cpms_patients', [ 'id' => 15, 'clinic_id' => 12, 'mrn' => 'MR-RAP-A4', 'first_name' => 'Mina', 'last_name' => 'Karimi', 'mobile' => $mobile, 'national_id' => $nid, 'status' => 'active', 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue( $db->insert( 'cpms_patient_logins', [ 'id' => 21, 'kind' => 'binding', 'wp_user_id' => $user, 'state' => 'active', 'clinic_id' => 12, 'patient_id' => 15, 'live_key' => '12:15', 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );
        self::assertTrue( $db->insert( 'cpms_patient_logins', [ 'id' => 22, 'kind' => 'account', 'wp_user_id' => $user, 'mobile' => $mobile, 'state' => 'active', 'account_key' => $accountKey, 'created_at' => '2026-11-20 00:00:00.000', 'updated_at' => '2026-11-20 00:00:00.000' ] ) );

        ( new BackupSqlDumper( $db ) )->dumpToFile( $this->dumpFile );
        $this->emptyTarget();
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i', [ $db->table( 'cpms_patient_logins' ) ] ) );

        return [ 'user' => $user, 'version' => $version ];
    }

    /** Builds the map for one already-existing non-administrator target user (old id => old id). */
    private function buildUserIdMap( int $userId ): \ClinicCore\Application\Backup\RestoreUserIdMap {
        $user = get_userdata( $userId );
        self::assertNotFalse( $user );

        return ( new \ClinicCore\Application\Backup\RestoreUserIdMap( App::db() ) )->build(
            [
                'users' => [
                    [
                        'ID'         => $userId,
                        'user_login' => (string) $user->user_login,
                        'user_email' => (string) $user->user_email,
                        'roles'      => array_values( array_map( 'strval', (array) $user->roles ) ),
                    ],
                ],
            ],
            1
        );
    }
}
