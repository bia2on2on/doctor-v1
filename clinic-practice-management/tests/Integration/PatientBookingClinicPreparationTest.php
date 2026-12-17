<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Application\Auth\PatientSessionProofStore;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

final class PatientBookingClinicPreparationTest extends WP_UnitTestCase {

    private const NID_SHARED  = '0100000002';
    private const NID_TWINS   = '0100000010';
    private const NID_SECOND  = '0100000029';
    private const BIRTH_DATE  = '1990-05-14';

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

    public function testRejectsInvalidCallerBeforeReadingBookingData(): void {
        $this->expectException( BookingException::class );
        App::patient_binding_promoter()->prepare_booking_clinic( 0, 1, '2031-03-10', '10:00', 1, 1 );
    }

    public function testRejectsInvalidSlotDateAndTime(): void {
        foreach ( [ [ '2031-13-40', '10:00' ], [ '2031-03-10', '25:70' ] ] as $selection ) {
            try {
                App::patient_binding_promoter()->prepare_booking_clinic(
                    1,
                    1,
                    $selection[0],
                    $selection[1],
                    1,
                    1,
                    time(),
                    'missing-session-token'
                );
                self::fail( 'Invalid slot data must be rejected.' );
            } catch ( BookingException $exception ) {
                self::assertSame( PatientAccess::PROOF_FAILED_CODE, $exception->errorCode );
                self::assertSame( 403, $exception->httpStatus );
            }
        }
    }

    public function testMethodAcceptsOnlySlotIdentityAndSessionContext(): void {
        $method = new \ReflectionMethod( App::patient_binding_promoter(), 'prepare_booking_clinic' );
        self::assertSame(
            [ 'wp_user_id', 'clinician_id', 'slot_date', 'slot_time', 'slot_id', 'location_id', 'now', 'session_token' ],
            array_map( static fn ( \ReflectionParameter $parameter ): string => $parameter->getName(), $method->getParameters() )
        );
    }

    public function testCopiesOnlyApprovedSourceFields(): void {
        $source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Application/Auth/PatientBindingPromoter.php' );
        self::assertStringContainsString( '\'first_name\'  => $source[\'first_name\']', $source );
        self::assertStringContainsString( '\'last_name\'   => $source[\'last_name\']', $source );
        self::assertStringContainsString( '\'mobile\'      => $mobile', $source );
        self::assertStringContainsString( '\'national_id\' => $source[\'national_id\']', $source );
        self::assertStringContainsString( '\'birth_date\'  => $source[\'birth_date\']', $source );
        self::assertStringNotContainsString( "'identity_id' => $source", $source );
        self::assertStringNotContainsString( "'mrn'         => $source", $source );
    }

    public function testSuccessfulPreparationCopiesApprovedFieldsIntoNewBookingClinicPatient(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550001';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $source_mrn = (string) App::db()->fetchValue(
            'SELECT mrn FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d LIMIT 1',
            [ $session['sourceId'] ]
        );

        $result = App::patient_binding_promoter()->prepare_booking_clinic(
            $session['userId'],
            $world['clinicianId'],
            $this->slotDate,
            '10:00',
            $slot_id,
            $world['locationB'],
            $session['now'],
            $session['token']
        );
        self::assertSame( [ 'prepared' => true ], $result );

        $rows = $this->patientsInClinic( $world['clinicB'] );
        self::assertCount( 1, $rows, 'exactly one patient row is created in the booking Clinic' );
        $row = $rows[0];
        self::assertSame( 'Niloofar', (string) $row['first_name'] );
        self::assertSame( 'Kiani', (string) $row['last_name'] );
        self::assertSame( $mobile, (string) $row['mobile'] );
        self::assertSame( self::NID_SHARED, (string) $row['national_id'] );
        self::assertSame( self::BIRTH_DATE, (string) $row['birth_date'] );
        self::assertSame( 'active', (string) $row['status'] );
        self::assertNotSame( '', (string) $row['mrn'] );
        self::assertNotSame( $source_mrn, (string) $row['mrn'], 'the booking Clinic patient keeps its own MRN' );

        $binding = ( new PatientLoginRepository( App::db() ) )->find_binding( $session['userId'], $world['clinicB'], (int) $row['id'], true );
        self::assertNotNull( $binding, 'an active two-factor binding row exists for the booking Clinic patient' );

        $audit = $this->latestPromotionAudit();
        self::assertNotNull( $audit, 'an audit row is recorded for the preparation' );
        self::assertSame( 'PATIENT_BINDING_PROMOTED', (string) $audit['action'] );
        self::assertSame( (int) $row['id'], (int) $audit['patient_id'] );
        self::assertStringContainsString( 'prepare_booking_clinic', (string) $audit['after_json'] );
        $meta = json_decode( (string) $audit['meta_json'], true );
        self::assertIsArray( $meta );
        self::assertSame( $world['clinicA'], (int) ( $meta['source_clinic_id'] ?? 0 ) );
        self::assertSame( $world['clinicB'], (int) ( $meta['clinic_id'] ?? 0 ) );
    }

    public function testSecondCallKeepsSingleBookingClinicPatientRow(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550002';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $call = fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
            $session['userId'],
            $world['clinicianId'],
            $this->slotDate,
            '10:00',
            $slot_id,
            $world['locationB'],
            $session['now'],
            $session['token']
        );

        self::assertSame( [ 'prepared' => true ], $call() );
        self::assertSame( [ 'prepared' => true ], $call() );

        $rows = $this->patientsInClinic( $world['clinicB'] );
        self::assertCount( 1, $rows, 'the repeated call must not create a second patient row in the booking Clinic' );
        self::assertSame( 1, $this->bindingCountInClinic( $world['clinicB'] ), 'the repeated call must not create a second binding row' );
    }

    public function testRefusalWhenNoSourcePatientIsProved(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550009';
        $user_id = $this->makeUser( 'prep_pat_' . uniqid() );
        $this->makeActiveAccount( $user_id, $mobile );
        [ $token, $now ] = $this->startSession( $user_id, $mobile );

        $this->expectPreparationRefusal(
            fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
                $user_id,
                $world['clinicianId'],
                $this->slotDate,
                '10:00',
                $slot_id,
                $world['locationB'],
                $now,
                $token
            )
        );
        $this->assertNoBookingClinicRows( $world['clinicB'] );
    }

    public function testRefusalWhenCandidateMobileDiffersFromLiveProvenMobile(): void {
        $world          = $this->seedBookingWorld();
        $slot_id        = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $account_mobile = '09125550021';
        $record_mobile  = '09125550022';
        $user_id        = $this->makeUser( 'prep_pat_' . uniqid() );
        $this->makeActiveAccount( $user_id, $account_mobile );
        $store = new PatientSessionProofStore();
        $token = $store->issue_non_persistent_auth_cookie( $user_id );
        self::assertNotSame( '', $token, 'fixture: a live session token was issued' );
        $now = time();
        self::assertTrue( $store->record_mobile_proof( $user_id, $account_mobile, $now, $token ), 'fixture: account mobile proof recorded' );
        self::assertTrue( $store->record_mobile_proof( $user_id, $record_mobile, $now, $token ), 'fixture: record mobile proof recorded' );
        $source_id = $this->insertSourcePatient( $world['clinicA'], 'MR-SRC-' . uniqid(), 'Niloofar', 'Kiani', $record_mobile, self::NID_SHARED, self::BIRTH_DATE );
        $this->provePatient( $user_id, $world['clinicA'], $source_id, $now, $token );

        $this->expectPreparationRefusal(
            fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
                $user_id,
                $world['clinicianId'],
                $this->slotDate,
                '10:00',
                $slot_id,
                $world['locationB'],
                $now,
                $token
            )
        );
        $this->assertNoBookingClinicRows( $world['clinicB'] );
    }

    public function testRefusalWhenCandidateIsNotActive(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550031';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        App::db()->execute(
            'UPDATE ' . App::db()->table( 'cpms_patients' ) . ' SET status = %s WHERE id = %d',
            [ 'archived', $session['sourceId'] ]
        );
        $status = (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE id = %d LIMIT 1',
            [ $session['sourceId'] ]
        );
        self::assertSame( 'archived', $status, 'fixture: the source record is not active anymore' );

        $this->expectPreparationRefusal(
            fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
                $session['userId'],
                $world['clinicianId'],
                $this->slotDate,
                '10:00',
                $slot_id,
                $world['locationB'],
                $session['now'],
                $session['token']
            )
        );
        $this->assertNoBookingClinicRows( $world['clinicB'] );
    }

    /**
     * @dataProvider invalidNationalIdProvider
     */
    public function testRefusalWhenCandidateNationalIdIsNotUsable( string $national_id ): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550051';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, $national_id );

        $this->expectPreparationRefusal(
            fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
                $session['userId'],
                $world['clinicianId'],
                $this->slotDate,
                '10:00',
                $slot_id,
                $world['locationB'],
                $session['now'],
                $session['token']
            )
        );
        $this->assertNoBookingClinicRows( $world['clinicB'] );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidNationalIdProvider(): array {
        return [
            'empty string'       => [ '' ],
            'wrong checksum'     => [ '0010000123' ],
            'repeated digit run' => [ '9999999999' ],
        ];
    }

    public function testIdenticalCandidatesInTwoOtherClinicsUseTheLowestIdSource(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550041';
        $user_id = $this->makeUser( 'prep_pat_' . uniqid() );
        $this->makeActiveAccount( $user_id, $mobile );
        [ $token, $now ] = $this->startSession( $user_id, $mobile );

        $source_a = $this->insertSourcePatient( $world['clinicA'], 'MR-SRC-A-' . uniqid(), 'Niloofar', 'Kiani', $mobile, self::NID_TWINS, self::BIRTH_DATE );
        $source_c = $this->insertSourcePatient( $world['clinicC'], 'MR-SRC-C-' . uniqid(), 'Niloofar', 'Kiani', $mobile, self::NID_TWINS, self::BIRTH_DATE );
        self::assertLessThan( $source_c, $source_a, 'fixture: the first candidate carries the lower id' );
        $this->provePatient( $user_id, $world['clinicA'], $source_a, $now, $token );
        $this->provePatient( $user_id, $world['clinicC'], $source_c, $now, $token );

        $result = App::patient_binding_promoter()->prepare_booking_clinic(
            $user_id,
            $world['clinicianId'],
            $this->slotDate,
            '10:00',
            $slot_id,
            $world['locationB'],
            $now,
            $token
        );
        self::assertSame( [ 'prepared' => true ], $result );

        $rows = $this->patientsInClinic( $world['clinicB'] );
        self::assertCount( 1, $rows );
        self::assertSame( 'Niloofar', (string) $rows[0]['first_name'] );
        self::assertSame( 'Kiani', (string) $rows[0]['last_name'] );
        self::assertSame( $mobile, (string) $rows[0]['mobile'] );
        self::assertSame( self::NID_TWINS, (string) $rows[0]['national_id'] );
        self::assertSame( self::BIRTH_DATE, (string) $rows[0]['birth_date'] );

        $audit = $this->latestPromotionAudit();
        self::assertNotNull( $audit, 'an audit row is recorded for the preparation' );
        $meta = json_decode( (string) $audit['meta_json'], true );
        self::assertIsArray( $meta );
        self::assertSame( $world['clinicA'], (int) ( $meta['source_clinic_id'] ?? 0 ), 'the lowest-id candidate is chosen as the source' );
    }

    public function testDifferingCandidateFieldRefusesPreparation(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550042';
        $user_id = $this->makeUser( 'prep_pat_' . uniqid() );
        $this->makeActiveAccount( $user_id, $mobile );
        [ $token, $now ] = $this->startSession( $user_id, $mobile );

        $source_a = $this->insertSourcePatient( $world['clinicA'], 'MR-SRC-A-' . uniqid(), 'Niloofar', 'Kiani', $mobile, self::NID_TWINS, self::BIRTH_DATE );
        $source_c = $this->insertSourcePatient( $world['clinicC'], 'MR-SRC-C-' . uniqid(), 'Niloofar', 'Karimi', $mobile, self::NID_TWINS, self::BIRTH_DATE );
        $this->provePatient( $user_id, $world['clinicA'], $source_a, $now, $token );
        $this->provePatient( $user_id, $world['clinicC'], $source_c, $now, $token );

        $this->expectPreparationRefusal(
            fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
                $user_id,
                $world['clinicianId'],
                $this->slotDate,
                '10:00',
                $slot_id,
                $world['locationB'],
                $now,
                $token
            )
        );
        $this->assertNoBookingClinicRows( $world['clinicB'] );
    }

    public function testSlotIdentityMismatchVariantsAreRefused(): void {
        $world              = $this->seedBookingWorld();
        $other_doctor       = $this->makeUser( 'prep_doc2_' . uniqid(), RolesAndCapabilities::ROLE_DOCTOR );
        $other_clinician    = $this->insertClinician( $world['clinicA'], $other_doctor, 'Dr Other' );
        $slot_id            = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $missing_slot_id    = (int) App::db()->fetchValue( 'SELECT COALESCE( MAX( id ), 0 ) + 1000 FROM ' . App::db()->table( 'cpms_schedule_slots' ) );
        $mobile             = '09125550061';
        $session            = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $cases = [
            'wrong clinician id'    => [ $other_clinician, $this->slotDate, '10:00', $slot_id, $world['locationB'] ],
            'wrong slot date'       => [ $world['clinicianId'], gmdate( 'Y-m-d', strtotime( $this->slotDate . ' +1 day' ) ), '10:00', $slot_id, $world['locationB'] ],
            'wrong slot time'       => [ $world['clinicianId'], $this->slotDate, '10:30', $slot_id, $world['locationB'] ],
            'location of another clinic' => [ $world['clinicianId'], $this->slotDate, '10:00', $slot_id, $world['locationA'] ],
            'slot id does not exist' => [ $world['clinicianId'], $this->slotDate, '10:00', $missing_slot_id, $world['locationB'] ],
        ];

        foreach ( $cases as $label => $args ) {
            [ $clinician, $date, $time, $slot, $location ] = $args;
            try {
                App::patient_binding_promoter()->prepare_booking_clinic(
                    $session['userId'],
                    $clinician,
                    $date,
                    $time,
                    $slot,
                    $location,
                    $session['now'],
                    $session['token']
                );
                self::fail( 'Scenario "' . $label . '" must be refused.' );
            } catch ( BookingException $exception ) {
                $this->assertBookingRefusal( $exception );
            }
        }

        $this->assertNoBookingClinicRows( $world['clinicB'] );
    }

    public function testNestedCallInsideTransactionalIsRefused(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550071';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $result = App::patient_binding_promoter()->prepare_booking_clinic(
            $session['userId'],
            $world['clinicianId'],
            $this->slotDate,
            '10:00',
            $slot_id,
            $world['locationB'],
            $session['now'],
            $session['token']
        );
        self::assertSame( [ 'prepared' => true ], $result );

        try {
            App::db()->transactional( fn () => $this->nestedPrepareCall( $session, $world, $slot_id ) );
            self::fail( 'A nested call inside a transaction must be refused.' );
        } catch ( BookingException $exception ) {
            $this->assertBookingRefusal( $exception );
        }

        $patients_before = count( $this->patientsInClinic( $world['clinicB'] ) );
        $bindings_before = $this->bindingCountInClinic( $world['clinicB'] );

        $fresh = $this->seedProvedSourceSession( $world['clinicA'], '09125550072', self::NID_SECOND );
        try {
            App::db()->transactional( fn () => $this->nestedPrepareCall( $fresh, $world, $slot_id ) );
            self::fail( 'A first call for a fresh patient inside a transaction must be refused.' );
        } catch ( BookingException $exception ) {
            $this->assertBookingRefusal( $exception );
        }

        self::assertCount( $patients_before, $this->patientsInClinic( $world['clinicB'] ), 'the refused first call must not add a patient row' );
        self::assertSame( $bindings_before, $this->bindingCountInClinic( $world['clinicB'] ), 'the refused first call must not add a binding row' );
    }

    public function testClosedBindingForExistingBookingClinicPatientIsRefused(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550081';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        $existing_id = $this->insertSourcePatient( $world['clinicB'], 'MR-B-' . uniqid(), 'Niloofar', 'Kiani', $mobile, self::NID_SHARED, self::BIRTH_DATE );
        $logins      = new PatientLoginRepository( App::db() );
        $binding     = $logins->upsert_active_binding( $session['userId'], $world['clinicB'], $existing_id, App::db()->nowUtcSql() );
        self::assertGreaterThan( 0, (int) $binding['id'], 'fixture: an active binding exists for the booking Clinic record' );
        App::db()->execute(
            'UPDATE ' . App::db()->table( 'cpms_patient_logins' ) . ' SET state = %s, live_key = NULL WHERE id = %d',
            [ PatientLoginRepository::STATE_CLOSED, (int) $binding['id'] ]
        );
        $closed = $logins->find_binding( $session['userId'], $world['clinicB'], $existing_id, false );
        self::assertNotNull( $closed, 'fixture: the closed binding row persists' );
        self::assertSame( PatientLoginRepository::STATE_CLOSED, (string) $closed['state'] );

        $this->expectPreparationRefusal(
            fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
                $session['userId'],
                $world['clinicianId'],
                $this->slotDate,
                '10:00',
                $slot_id,
                $world['locationB'],
                $session['now'],
                $session['token']
            )
        );
        self::assertCount( 1, $this->patientsInClinic( $world['clinicB'] ), 'the refusal must not create an additional patient row' );
        self::assertSame( 1, $this->bindingCountInClinic( $world['clinicB'] ), 'the refusal must not create an additional binding row' );
    }

    public function testSuspendedBookingClinicIsRefused(): void {
        $world   = $this->seedBookingWorld();
        $slot_id = $this->insertSlot( $world['clinicB'], $world['locationB'], $world['clinicianId'] );
        $mobile  = '09125550091';
        $session = $this->seedProvedSourceSession( $world['clinicA'], $mobile, self::NID_SHARED );

        App::db()->execute(
            'UPDATE ' . App::db()->table( 'cpms_clinics' ) . ' SET status = %s WHERE id = %d',
            [ 'suspended', $world['clinicB'] ]
        );
        $status = (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $world['clinicB'] ]
        );
        self::assertSame( 'suspended', $status, 'fixture: the booking Clinic is suspended' );

        $this->expectPreparationRefusal(
            fn (): array => App::patient_binding_promoter()->prepare_booking_clinic(
                $session['userId'],
                $world['clinicianId'],
                $this->slotDate,
                '10:00',
                $slot_id,
                $world['locationB'],
                $session['now'],
                $session['token']
            )
        );
        $this->assertNoBookingClinicRows( $world['clinicB'] );
    }

    /**
     * @param array{userId: int, token: string, now: int, sourceId: int} $session
     * @param array{org: int, clinicA: int, clinicB: int, clinicC: int, locationA: int, locationB: int, locationC: int, clinicianId: int, doctorUserId: int} $world
     */
    private function nestedPrepareCall( array $session, array $world, int $slot_id ): void {
        App::patient_binding_promoter()->prepare_booking_clinic(
            $session['userId'],
            $world['clinicianId'],
            $this->slotDate,
            '10:00',
            $slot_id,
            $world['locationB'],
            $session['now'],
            $session['token']
        );
    }

    /**
     * @param callable(): array $call
     */
    private function expectPreparationRefusal( callable $call ): void {
        try {
            $call();
            self::fail( 'The preparation must be refused.' );
        } catch ( BookingException $exception ) {
            $this->assertBookingRefusal( $exception );
        }
    }

    private function assertBookingRefusal( BookingException $exception ): void {
        self::assertSame( PatientAccess::PROOF_FAILED_CODE, $exception->errorCode );
        self::assertSame( 403, $exception->httpStatus );
    }

    private function assertNoBookingClinicRows( int $clinic_id ): void {
        self::assertSame( [], $this->patientsInClinic( $clinic_id ), 'a refusal must not insert a patient row in the booking Clinic' );
        self::assertSame( 0, $this->bindingCountInClinic( $clinic_id ), 'a refusal must not insert a binding row for the booking Clinic' );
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
     * @return array{userId: int, token: string, now: int, sourceId: int}
     */
    private function seedProvedSourceSession( int $clinic_id, string $mobile, string $national_id, string $first = 'Niloofar', string $last = 'Kiani' ): array {
        $user_id = $this->makeUser( 'prep_pat_' . uniqid() );
        $this->makeActiveAccount( $user_id, $mobile );
        [ $token, $now ] = $this->startSession( $user_id, $mobile );
        $source_id = $this->insertSourcePatient( $clinic_id, 'MR-SRC-' . uniqid(), $first, $last, $mobile, $national_id, self::BIRTH_DATE );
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

    private function bindingCountInClinic( int $clinic_id ): int {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patient_logins' ) . ' WHERE kind = %s AND clinic_id = %d',
            [ PatientLoginRepository::KIND_BINDING, $clinic_id ]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestPromotionAudit(): ?array {
        $rows = App::db()->fetchAll(
            'SELECT action, patient_id, meta_json, after_json FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s ORDER BY id DESC LIMIT 1',
            [ 'PATIENT_BINDING_PROMOTED' ]
        );

        return is_array( $rows ) && isset( $rows[0] ) ? $rows[0] : null;
    }
}
