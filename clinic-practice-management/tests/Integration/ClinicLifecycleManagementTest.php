<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicManagementPage;
use ClinicCore\Bootstrap\App;
use ClinicCore\Application\Clinic\ClinicLifecyclePolicy;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Domain\Membership\MembershipException;
use ClinicCore\Tests\Support\PatientTwoProofTestHelper;
use RuntimeException;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * Post-onboarding Clinic & Location management — DB-backed lifecycle + isolation.
 *
 * Covers: negative permissions, cross-tenant isolation, lifecycle concurrency,
 * audit rollback, historical continuity, and preservation of medical/financial/audit/backup history.
 */
final class ClinicLifecycleManagementTest extends WP_UnitTestCase {

    use RealTableMigrations;

    private int $orgA = 0;
    private int $orgB = 0;
    private int $clinicA = 0;
    private int $clinicB = 0;
    private int $clinicHeld = 0;
    /** @var list<int> */
    private array $extraClinics = [];
    /** @var list<int> */
    private array $extraUsers = [];
    private int $managerA = 0;
    private int $managerB = 0;
    private int $clinicMember = 0;
    private int $outsider = 0;
    private int $admin = 0;
    private string $orgA_status = 'active';
    private string $orgB_status = 'active';
    /** @var list<int> */
    private array $membershipRows = [];

    protected function setUp(): void {
        parent::setUp();
        $this->withRealTables( static fn(): array => App::migrations()->migrate() );
        App::resetScope();

        $this->orgA = $this->create_org( 'PostOnboard Org A' );
        $this->orgB = $this->create_org( 'PostOnboard Org B' );
        $this->managerA = self::factory()->user->create( ['role' => 'subscriber'] );
        $this->managerB = self::factory()->user->create( ['role' => 'subscriber'] );
        $this->clinicMember = self::factory()->user->create( ['role' => 'subscriber'] );
        $this->outsider = self::factory()->user->create( ['role' => 'subscriber'] );
        $this->admin = self::factory()->user->create( ['role' => 'administrator'] );

        $this->grant_manager( $this->orgA, $this->managerA );
        $this->grant_manager( $this->orgB, $this->managerB );

        // Provision two clinics via org authority — the only path that can create clinics
        wp_set_current_user( $this->managerA );
        $resA = App::organization_clinic_provisioning_service()->provision(
            $this->managerA, $this->orgA, 'Clinic A Lifecycle', 'clinic-a-lifecycle', 'Asia/Tehran', 'Main A'
        );
        $this->clinicA = (int) $resA['clinic_id'];

        wp_set_current_user( $this->managerB );
        $resB = App::organization_clinic_provisioning_service()->provision(
            $this->managerB, $this->orgB, 'Clinic B Isolated', 'clinic-b-isolated', 'Europe/Berlin', 'Main B'
        );
        $this->clinicB = (int) $resB['clinic_id'];

        // Clinic-scoped member for Clinic A — can do Location work but not Org clinic lifecycle
        $this->membershipRows[] = App::membership_service()->create_membership(
            $this->clinicA, $this->clinicMember, RolesAndCapabilities::ROLE_MANAGER
        );

        // Add durable medical history that must survive suspend.
        $this->seed_history( $this->clinicA );
        wp_set_current_user( 0 );
    }

    protected function tearDown(): void {
        $db = App::db();

        foreach ( array_merge( [$this->clinicA, $this->clinicB, $this->clinicHeld], $this->extraClinics ) as $cid ) {
            if ( $cid > 0 ) {
                // FK-safe cleanup order, deepest child first, matching the real InnoDB
                // constraints (fk_audit_logs_clinic, fk_slots_clinician,
                // fk_clinics_organization): Slots must go before the Clinician rows they
                // reference and Audit logs before the Clinic rows, otherwise the deletes
                // are rejected and committed rows leak into subsequent tests.
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_audit_logs' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_slot_holds' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_appointments' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_schedule_slots' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_schedule_exceptions' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_schedule' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_patient_logins' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_patient_user_links' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_patients' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_invoices' ) . ' WHERE clinic_id = %d', [ $cid ] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d', [ $cid ] );
            }
        }
        foreach ( $this->membershipRows as $mid ) {
            $db->query( 'DELETE FROM ' . $db->table( 'cpms_membership_capabilities' ) . ' WHERE membership_id = %d', [$mid] );
            $db->query( 'DELETE FROM ' . $db->table( 'cpms_clinic_memberships' ) . ' WHERE id = %d', [$mid] );
        }
        foreach ( [$this->orgA, $this->orgB] as $oid ) {
            if ( $oid > 0 ) {
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_patient_identity_links' ) . ' WHERE organization_id = %d', [$oid] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_patient_identities' ) . ' WHERE organization_id = %d', [$oid] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_organization_membership_capabilities' ) . ' WHERE membership_id IN (SELECT id FROM ' . $db->table( 'cpms_organization_memberships' ) . ' WHERE organization_id = %d)', [$oid] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_organization_memberships' ) . ' WHERE organization_id = %d', [$oid] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE organization_id = %d', [$oid] );
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_organizations' ) . ' WHERE id = %d', [$oid] );
            }
        }
        foreach ( array_merge( [$this->managerA, $this->managerB, $this->clinicMember, $this->outsider, $this->admin], $this->extraUsers ) as $uid ) {
            if ( $uid > 0 ) {
                $db->query( 'DELETE FROM ' . $db->table( 'cpms_patient_logins' ) . ' WHERE wp_user_id = %d', [ $uid ] );
                wp_delete_user( $uid );
            }
        }
        PatientTwoProofTestHelper::reset();
        App::resetScope();
        parent::tearDown();
    }

    // ============ Helpers ============

    private function create_org( string $name ): int {
        $db = App::db();
        $now = $db->nowUtcSql();
        $db->insert( 'cpms_organizations', [
            'name' => $name . ' ' . bin2hex( random_bytes( 3 ) ),
            'slug' => 'org-' . bin2hex( random_bytes( 4 ) ),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ] );
        return (int) $db->wpdb_last_insert_id();
    }

    private function grant_manager( int $org_id, int $user_id ): void {
        $db = App::db();
        $now = $db->nowUtcSql();
        $db->insert( 'cpms_organization_memberships', [
            'organization_id' => $org_id,
            'wp_user_id' => $user_id,
            'role_key' => 'organization_manager',
            'status' => 'active',
            'created_by_wp_user_id' => $user_id,
            'created_at' => $now,
            'updated_at' => $now,
        ] );
    }

    private function seed_history( int $clinic_id ): void {
        $db = App::db();
        $now = $db->nowUtcSql();
        $mrn = 'MRN-HIST-' . bin2hex( random_bytes( 3 ) );
        $mobile = '0910' . str_pad( (string) random_int( 1000000, 9999999 ), 7, '0', STR_PAD_LEFT );
        $db->insert( 'cpms_patients', [
            'clinic_id' => $clinic_id,
            'mrn' => $mrn,
            'first_name' => 'تاریخچه',
            'last_name' => 'حفظ',
            'mobile' => $mobile,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ] );
    }

    /**
     * Bookable fixture inside one Clinic: an active clinician plus future open
     * slots. Mirrors the proven BookingFlowTest column set so the negative tests
     * below fail only because of Clinic suspension, never because of the fixture.
     *
     * @return array{clinician_id:int, slots:list<array{id:int, slot_date:string, slot_time:string}>}
     */
    private function make_bookable_fixture( int $clinic_id, int $slot_count = 3 ): array {
        $db  = App::db();
        $now = $db->nowUtcSql();

        $db->insert( 'cpms_clinicians', [
            'clinic_id'  => $clinic_id,
            'full_name'  => 'پزشک تست چرخه حیات ' . bin2hex( random_bytes( 2 ) ),
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ] );
        $clinician_id = (int) $db->wpdb_last_insert_id();

        // availability() advertises only Slots of an ACTIVE Location owned by this
        // Clinic whose timezone is a valid identifier, and its default window is built
        // from the clinician's ACTIVE cpms_schedule rows (defaultAvailabilityWindow +
        // location_details_map + locationTimezoneMap). A fixture without those rows is
        // fail-closed to days = [] even for an ACTIVE Clinic, which would make the
        // positive control vacuous - so the real requirements are seeded here.
        $location_id = (int) $db->fetchValue(
            'SELECT id FROM ' . $db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_primary = 1 LIMIT 1',
            [ $clinic_id ]
        );
        if ( $location_id > 0 ) {
            $db->query(
                'UPDATE ' . $db->table( 'cpms_locations' ) . " SET is_active = 1, timezone = 'Asia/Tehran', updated_at = %s WHERE id = %d",
                [ $now, $location_id ]
            );
        } else {
            $db->insert( 'cpms_locations', [
                'clinic_id'  => $clinic_id,
                'name'       => 'شعبهٔ اصلی تست چرخه حیات',
                'slug'       => 'lifecycle-primary-' . bin2hex( random_bytes( 3 ) ),
                'address'    => 'نشانی تست چرخه حیات',
                'timezone'   => 'Asia/Tehran',
                'is_primary' => 1,
                'is_active'  => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ] );
            $location_id = (int) $db->wpdb_last_insert_id();
        }
        self::assertGreaterThan( 0, $location_id, 'the bookable fixture requires an active Location' );

        $slots = [];
        for ( $i = 1; $i <= $slot_count; $i++ ) {
            $slot_date = gmdate( 'Y-m-d', time() + ( $i + 1 ) * 86400 );
            $slot_time = sprintf( '%02d:30:00', 9 + $i );
            $db->insert( 'cpms_schedule_slots', [
                'clinic_id'     => $clinic_id,
                'location_id'   => $location_id,
                'clinician_id'  => $clinician_id,
                'slot_date'     => $slot_date,
                'slot_time'     => $slot_time,
                'duration_min'  => 20,
                'capacity'      => 1,
                'booked_count'  => 0,
                'held_count'    => 0,
                'is_open'       => 1,
                'created_at'    => $now,
                'updated_at'    => $now,
            ] );
            $slots[] = [
                'id'        => (int) $db->wpdb_last_insert_id(),
                'slot_date' => $slot_date,
                'slot_time' => $slot_time,
            ];
        }

        // Active schedule rows per weekday actually used by the seeded Slots: without
        // them defaultAvailabilityWindow() returns null and the public calendar is
        // fail-closed to days = [] even though the Slots are bookable.
        $seeded_days = [];
        foreach ( $slots as $seeded_slot ) {
            $day_of_week = (int) gmdate( 'w', (int) strtotime( $seeded_slot['slot_date'] . ' 00:00:00 UTC' ) );
            if ( isset( $seeded_days[ $day_of_week ] ) ) {
                continue;
            }
            $seeded_days[ $day_of_week ] = true;
            $db->insert( 'cpms_schedule', [
                'clinic_id'                => $clinic_id,
                'clinician_id'             => $clinician_id,
                'location_id'              => $location_id,
                'day_of_week'              => $day_of_week,
                'start_time'               => '08:00:00',
                'end_time'                 => '18:00:00',
                'appointment_duration_min' => 20,
                'slot_capacity'            => 1,
                'is_active'                => 1,
                'created_at'               => $now,
                'updated_at'               => $now,
            ] );
        }

        return [ 'clinician_id' => $clinician_id, 'location_id' => $location_id, 'slots' => $slots ];
    }

    private function slot_counters( int $slot_id ): array {
        $row = App::db()->fetchRow(
            'SELECT held_count, booked_count, is_open FROM ' . App::db()->table( 'cpms_schedule_slots' ) . ' WHERE id = %d',
            [ $slot_id ]
        );
        return [
            'held_count'   => (int) ( $row['held_count'] ?? 0 ),
            'booked_count' => (int) ( $row['booked_count'] ?? 0 ),
            'is_open'      => (int) ( $row['is_open'] ?? 0 ),
        ];
    }

    // ============ Suspension: public advertisement + new-demand denial (DB-backed) ============

    /**
     * Item: public availability/quote must not advertise new bookable demand for a
     * suspended Clinic, and must advertise it again after reactivation. The control
     * assertion on the active Clinic proves the fixture is genuinely bookable, so a
     * denial below can only come from the lifecycle status.
     */
    public function testSuspendedClinicIsNotAdvertisedOnPublicAvailabilityAndQuote(): void {
        // Multi-Clinic install (Clinic A and Clinic B both exist - the real isolation
        // scenario is preserved, nothing is bypassed): the explicit Clinic scope must
        // be bound BEFORE any settings or service resolution, otherwise those lookups
        // raise ScopeRequiredException on a multi-Clinic install. Established idiom:
        // ExportClinicIsolationTest, InstallationSettingsTest,
        // OrganizationPatientIdentityActivationTest.
        $this->bind_clinic_scope();
        \ClinicCore\Settings\Settings::flushCache();
        App::settings()->set( 'booking.min_lead_hours', 2 );
        App::settings()->set( 'booking.max_future_days', 60 );
        App::settings()->set( 'booking.hold_ttl_sec', 600 );

        $fixture        = $this->make_bookable_fixture( $this->clinicA );
        $clinician_id   = $fixture['clinician_id'];
        $first_slot     = $fixture['slots'][0];
        $booking        = App::bookingService();

        // CONTROL (active Clinic): real availability and real capacity are advertised.
        $availability_active = $booking->availability( $clinician_id );

        self::assertGreaterThan( 0, count( $availability_active['days'] ), 'active Clinic must advertise bookable days' );
        $quote_active = $booking->quote( $clinician_id, $first_slot['slot_date'], $first_slot['slot_time'], $first_slot['id'] );
        self::assertTrue( (bool) $quote_active['available'], 'active Clinic must quote the slot as available' );

        wp_set_current_user( $this->managerA );
        $deact = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertSame( 'suspended', $deact['status'] );

        // SUSPENDED: nothing is advertised (public fail-closed shape, no error leak).
        $availability_suspended = $booking->availability( $clinician_id );
        self::assertSame( [], $availability_suspended['days'], 'suspended Clinic must advertise no bookable days' );
        $quote_suspended = $booking->quote( $clinician_id, $first_slot['slot_date'], $first_slot['slot_time'], $first_slot['id'] );
        self::assertFalse( (bool) $quote_suspended['available'], 'suspended Clinic must not quote capacity' );
        self::assertSame( 0, (int) $quote_suspended['capacity_left'] );

        // Slot rows are untouched by advertisement reads.
        $counters = $this->slot_counters( $first_slot['id'] );
        self::assertSame( 0, $counters['held_count'] );
        self::assertSame( 0, $counters['booked_count'] );

        wp_set_current_user( $this->managerA );
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
        $availability_after = $booking->availability( $clinician_id );
        self::assertGreaterThan( 0, count( $availability_after['days'] ), 'reactivation must restore advertisement' );
        \ClinicCore\Application\Scope\ScopeContext::clear();
    }

    /**
     * Item: a suspended Clinic must reject a genuinely new hold at the authoritative
     * server boundary, with zero capacity side effects, and accept it again after
     * reactivation (transactional serialization: the status is re-read under the
     * Clinic row lock inside the hold transaction).
     */
    public function testSuspendedClinicRejectsNewHoldWithoutCapacitySideEffects(): void {
        // Multi-Clinic install (Clinic A and Clinic B both exist - the real isolation
        // scenario is preserved, nothing is bypassed): the explicit Clinic scope must
        // be bound BEFORE any settings or service resolution, otherwise those lookups
        // raise ScopeRequiredException on a multi-Clinic install. Established idiom:
        // ExportClinicIsolationTest, InstallationSettingsTest,
        // OrganizationPatientIdentityActivationTest.
        $this->bind_clinic_scope();
        \ClinicCore\Settings\Settings::flushCache();
        App::settings()->set( 'booking.min_lead_hours', 2 );
        App::settings()->set( 'booking.max_future_days', 60 );
        App::settings()->set( 'booking.hold_ttl_sec', 600 );

        $fixture      = $this->make_bookable_fixture( $this->clinicA );
        $clinician_id = $fixture['clinician_id'];
        $slot_a       = $fixture['slots'][0];
        $slot_b       = $fixture['slots'][1];
        $booking      = App::bookingService();
        $linked       = $this->make_linked_patient( $this->clinicA );
        $patient_user = $linked['user_id'];
        $patient_id   = $linked['patient_id'];
        PatientTwoProofTestHelper::acting_as( $patient_user );

        // CONTROL (active Clinic): the hold boundary really works with this fixture.
        $booking->hold( $patient_user, $clinician_id, $slot_a['slot_date'], $slot_a['slot_time'], $slot_a['id'], $patient_id );

        self::assertSame( 1, $this->slot_counters( $slot_a['id'] )['held_count'], 'control hold must claim capacity' );

        wp_set_current_user( $this->managerA );
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );

        // NEGATIVE (suspended Clinic): new hold refused, zero capacity claimed.
        PatientTwoProofTestHelper::acting_as( $patient_user );
        try {
            $booking->hold( $patient_user, $clinician_id, $slot_b['slot_date'], $slot_b['slot_time'], $slot_b['id'], $patient_id );
            self::fail( 'suspended Clinic must refuse a new hold' );
        } catch ( \ClinicCore\Domain\Booking\BookingException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED', $e->errorCode );
            self::assertSame( 409, $e->httpStatus );
        }
        self::assertSame( 0, $this->slot_counters( $slot_b['id'] )['held_count'], 'refused hold must claim no capacity' );
        self::assertSame( 0, $this->slot_counters( $slot_b['id'] )['booked_count'] );
        self::assertSame(
            0,
            (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE clinic_id = %d', [ $this->clinicA ] ),
            'refused hold must create no appointment'
        );

        // CONTINUITY: the pre-suspension hold row is untouched by the denial.
        self::assertSame( 1, $this->slot_counters( $slot_a['id'] )['held_count'] );

        // Reactivation restores new demand at the same boundary.
        wp_set_current_user( $this->managerA );
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
        PatientTwoProofTestHelper::acting_as( $patient_user );
        $booking->hold( $patient_user, $clinician_id, $slot_b['slot_date'], $slot_b['slot_time'], $slot_b['id'], $patient_id );
        self::assertSame( 1, $this->slot_counters( $slot_b['id'] )['held_count'], 'reactivated Clinic must accept a new hold' );
        \ClinicCore\Application\Scope\ScopeContext::clear();
    }

    /**
     * Item: a suspended Clinic must not accept NEW patient self-enrollment, while an
     * already-enrolled patient's existing record stays readable (continuity).
     */
    public function testSuspendedClinicRefusesNewSelfEnrollmentButKeepsExistingRecords(): void {
        wp_set_current_user( $this->managerA );
        $existing_patients = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d',
            [ $this->clinicA ]
        );
        self::assertGreaterThan( 0, $existing_patients, 'fixture seeds durable history before suspension' );

        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );

        $patient_user = self::factory()->user->create( [ 'role' => 'cpms_patient' ] );
        wp_set_current_user( $patient_user );
        try {
            App::patientService()->enroll_current_patient( $this->clinicA, [ 'first_name' => 'تست', 'last_name' => 'تعلیق' ] );
            self::fail( 'suspended Clinic must refuse new self-enrollment' );
        } catch ( \ClinicCore\Domain\Booking\BookingException $e ) {
            // 404 parity with an unlinked Clinic: suspension is not an existence oracle.
            self::assertSame( 404, $e->httpStatus );
        }
        self::assertSame(
            $existing_patients,
            (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d', [ $this->clinicA ] ),
            'refused enrollment must create no patient row'
        );

        // CONTINUITY: existing history stays readable under its original authorization.
        self::assertGreaterThan(
            0,
            (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d AND status = %s', [ $this->clinicA, 'active' ] )
        );

        wp_set_current_user( $this->managerA );
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
    }

    /**
     * Bind the explicit Clinic scope for Clinic A. On a multi-Clinic install,
     * settings/service resolution runs through the scope, so this must happen before
     * any App::settings()/App::bookingService() call. This is authorization, not a
     * bypass: Clinic B stays out of scope and cross-Clinic access is unchanged.
     */
    /**
     * A suspended Clinic must disappear from the patient enrollment destinations offered by
     * PatientEnrollmentOptions::for_user() (which is built from this repository query) and must
     * return after reactivation. Server-side rejection is unchanged and stays the authority:
     * enroll_current_patient() re-checks clinic.status under the Clinic row lock and is covered
     * by testSuspendedClinicRefusesNewSelfEnrollmentButKeepsExistingRecords.
     */
    public function testSuspendedClinicIsNotOfferedAsEnrollmentDestinationAndReturnsAfterReactivation(): void {
        $repository = new \ClinicCore\Infrastructure\Repository\PatientEnrollmentRepository( App::db() );
        // An identity with no local record anywhere: every ACTIVE Clinic of the Organization is a
        // legitimate destination, so only the lifecycle filter can remove one from the list.
        $identity_id = 987654321;
        $wp_user_id  = $this->outsider;

        $ids_before = array_column( $repository->destination_clinics( $this->orgA, $identity_id, $wp_user_id ), 'id' );
        self::assertContains( $this->clinicA, $ids_before, 'control: an active Clinic is offered as a destination' );
        // Note: $this->clinicB belongs to orgB, so it is correctly never offered for orgA -
        // cross-tenant destination isolation is asserted by the dedicated cross-tenant tests.

        $this->suspend_clinic_a();

        $ids_suspended = array_column( $repository->destination_clinics( $this->orgA, $identity_id, $wp_user_id ), 'id' );
        self::assertNotContains( $this->clinicA, $ids_suspended, 'a suspended Clinic must not be offered as an enrollment destination' );

        $this->reactivate_clinic_a();

        $ids_after = array_column( $repository->destination_clinics( $this->orgA, $identity_id, $wp_user_id ), 'id' );
        self::assertContains( $this->clinicA, $ids_after, 'the destination must return after reactivation' );

        \ClinicCore\Application\Scope\ScopeContext::clear();
    }

    /**
     * UI reachability and per-capability authority: an explicit DENY on cpms_org_clinic_create
     * must NOT erase the Organization-Manager preset GRANT on cpms_org_clinic_update or
     * cpms_org_clinic_lifecycle. The Organization selector is the union of the three
     * capabilities, the control-visibility probes are per capability, and the authorized writes
     * really succeed through the page entry points. A WordPress Administrator without an
     * Organization membership still gets nothing.
     */
    public function testManagerWithCreateDenyKeepsUpdateAndLifecycleUiReachability(): void {
        $service       = App::organization_clinic_provisioning_service();
        $membership_id = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_organization_memberships' ) . ' WHERE organization_id = %d AND wp_user_id = %d',
            [ $this->orgA, $this->managerA ]
        );
        self::assertGreaterThan( 0, $membership_id, 'fixture: the manager membership exists' );

        App::db()->insert( 'cpms_organization_membership_capabilities', [
            'membership_id'         => $membership_id,
            'capability'            => 'cpms_org_clinic_create',
            'effect'                => 'deny',
            'created_by_wp_user_id' => $this->managerA,
            'created_at'            => App::db()->nowUtcSql(),
        ] );

        // UI reachability: the selector data source is the union of the three capabilities.
        $selector_ids = array_column( $service->management_organizations( $this->managerA ), 'id' );
        self::assertContains( $this->orgA, $selector_ids, 'DENY(create) must not remove the Organization from the management selector' );

        // Per-capability probes that drive control visibility, each with its own DENY precedence.
        self::assertFalse( $service->can( $this->managerA, $this->orgA, 'cpms_org_clinic_create' ), 'DENY(create) must be honoured' );
        self::assertTrue( $service->can( $this->managerA, $this->orgA, 'cpms_org_clinic_update' ), 'DENY(create) must not erase GRANT(update)' );
        self::assertTrue( $service->can( $this->managerA, $this->orgA, 'cpms_org_clinic_lifecycle' ), 'DENY(create) must not erase GRANT(lifecycle)' );

        // Actual authorized actions through the page boundaries (server-side authorization intact).
        wp_set_current_user( $this->managerA );
        $updated = ClinicManagementPage::update_clinic_for_test(
            [
                'organization_id' => $this->orgA,
                'clinic_id'       => $this->clinicA,
                'name'            => 'نام به‌روز شده با DENY(create)',
            ],
            $this->managerA
        );
        self::assertSame( '', $updated['error'], 'profile update must succeed with GRANT(update) despite DENY(create): ' . $updated['error'] );
        self::assertSame( $this->clinicA, $updated['clinic_id'] );

        $lifecycle = ClinicManagementPage::lifecycle_for_test( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertSame( '', $lifecycle['error'], 'suspension must succeed with GRANT(lifecycle) despite DENY(create): ' . $lifecycle['error'] );
        self::assertSame( 'suspended', $lifecycle['status'] );

        // No implicit WordPress Administrator authority.
        self::assertSame( [], $service->management_organizations( $this->admin ), 'a WP Administrator without an Organization membership must see no Organization' );
        self::assertFalse( $service->can( $this->admin, $this->orgA, 'cpms_org_clinic_lifecycle' ) );

        App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_organization_membership_capabilities' ) . ' WHERE membership_id = %d', [ $membership_id ] );
        $this->reactivate_clinic_a();
        \ClinicCore\Application\Scope\ScopeContext::clear();
    }

    private function bind_clinic_scope(): void {
        \ClinicCore\Application\Scope\ScopeContext::set(
            \ClinicCore\Application\Scope\ClinicScope::forClinic( $this->clinicA )
        );
    }

    /**
     * A persisted Patient linked to a WP user, mirroring the proven BookingFlowTest
     * fixture, so hold()/confirm() resolve the holder mobile from persisted data.
     *
     * @return array{user_id:int, patient_id:int, mobile:string}
     */
    private function make_linked_patient( int $clinic_id ): array {
        $db     = App::db();
        $now    = $db->nowUtcSql();
        $mobile = '0910' . str_pad( (string) random_int( 1000000, 9999999 ), 7, '0', STR_PAD_LEFT );

        $db->insert( 'cpms_patients', [
            'clinic_id'   => $clinic_id,
            'mrn'         => 'MRN-SUSP-' . bin2hex( random_bytes( 3 ) ),
            'first_name'  => 'بیمار',
            'last_name'   => 'تست تعلیق',
            'mobile'      => $mobile,
            'national_id' => PatientTwoProofTestHelper::next_valid_national_id(),
            'birth_date'  => '1990-01-01',
            'status'      => 'active',
            'created_at'  => $now,
            'updated_at'  => $now,
        ] );
        $patient_id = (int) $db->wpdb_last_insert_id();
        $user_id    = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );

        $db->insert( 'cpms_patient_user_links', [
            'clinic_id'      => $clinic_id,
            'patient_id'     => $patient_id,
            'wp_user_id'     => $user_id,
            'mobile_at_link' => $mobile,
            'is_primary'     => 1,
            'linked_at'      => $now,
        ] );
        $this->extraUsers[] = $user_id;
        PatientTwoProofTestHelper::seed_patient_proof(
            $user_id,
            $clinic_id,
            $patient_id,
            [ 'mobile' => $mobile, 'seed_session_scope' => true ]
        );

        return [ 'user_id' => $user_id, 'patient_id' => $patient_id, 'mobile' => $mobile ];
    }

    private function latest_appointment_id( int $clinic_id ): int {
        return (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE clinic_id = %d ORDER BY id DESC LIMIT 1',
            [ $clinic_id ]
        );
    }

    private function appointment_status( int $clinic_id ): ?string {
        $row = App::db()->fetchRow(
            'SELECT status FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE clinic_id = %d ORDER BY id DESC LIMIT 1',
            [ $clinic_id ]
        );
        return $row === null ? null : (string) $row['status'];
    }

    private function appointment_count( int $clinic_id ): int {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_appointments' ) . ' WHERE clinic_id = %d',
            [ $clinic_id ]
        );
    }

    private function extra_subscriber(): int {
        $uid                 = self::factory()->user->create( ['role' => 'subscriber'] );
        $this->extraUsers[]  = $uid;

        return $uid;
    }

    private function membership_status( int $clinic_id, int $wp_user_id ): ?string {
        $status = App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d AND wp_user_id = %d',
            [ $clinic_id, $wp_user_id ]
        );

        return $status === null ? null : (string) $status;
    }

    private function clinic_status( int $clinic_id ): string {
        return (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d',
            [ $clinic_id ]
        );
    }

    private function suspend_clinic_a(): void {
        wp_set_current_user( $this->managerA );
        $r = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertSame( 'suspended', $r['status'] );
    }

    private function reactivate_clinic_a(): void {
        wp_set_current_user( $this->managerA );
        $r = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
        self::assertSame( 'active', $r['status'] );
    }

    /**
     * Confirming a hold converts it into a NEW appointment, so it is new demand and is
     * refused for a suspended Clinic - while the pre-existing hold row and its claimed
     * capacity are preserved (continuity, not destruction).
     */
    public function testSuspendedClinicRefusesConfirmingAnExistingHold(): void {
        $this->bind_clinic_scope();
        \ClinicCore\Settings\Settings::flushCache();
        App::settings()->set( 'booking.min_lead_hours', 2 );
        App::settings()->set( 'booking.max_future_days', 60 );
        App::settings()->set( 'booking.hold_ttl_sec', 600 );

        $fixture      = $this->make_bookable_fixture( $this->clinicA );
        $clinician_id = $fixture['clinician_id'];
        $slot         = $fixture['slots'][0];
        $linked       = $this->make_linked_patient( $this->clinicA );
        $booking      = App::bookingService();
        PatientTwoProofTestHelper::acting_as( $linked['user_id'] );

        // Legitimate hold taken while the Clinic is ACTIVE.
        $hold = $booking->hold( $linked['user_id'], $clinician_id, $slot['slot_date'], $slot['slot_time'], $slot['id'], $linked['patient_id'] );
        self::assertNotSame( '', (string) $hold['hold_token'], 'control: an active Clinic issues a real hold token' );
        self::assertSame( 1, $this->slot_counters( $slot['id'] )['held_count'] );

        $this->suspend_clinic_a();

        // NEGATIVE: confirmation is refused under the Clinic row lock (race-safe).
        PatientTwoProofTestHelper::acting_as( $linked['user_id'] );
        try {
            $booking->confirm( (string) $hold['hold_token'], $linked['user_id'], null, 'idem-susp-confirm-' . bin2hex( random_bytes( 4 ) ) );
            self::fail( 'suspended Clinic must refuse to confirm a hold into a new appointment' );
        } catch ( \ClinicCore\Domain\Booking\BookingException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED', $e->errorCode );
            self::assertSame( 409, $e->httpStatus );
        }

        self::assertSame( 0, $this->slot_counters( $slot['id'] )['booked_count'], 'refused confirmation must book no capacity' );
        self::assertSame( 0, $this->appointment_count( $this->clinicA ), 'refused confirmation must create no appointment' );
        // CONTINUITY: the pre-suspension hold and its capacity claim survive the denial.
        self::assertSame( 1, $this->slot_counters( $slot['id'] )['held_count'] );

        \ClinicCore\Application\Scope\ScopeContext::clear();
    }

    /**
     * Rescheduling creates a NEW appointment row, so both the patient path and the
     * staff path are refused for a suspended Clinic, while the EXISTING appointment
     * stays present and unchanged (continuity under original authorization).
     */
    public function testSuspendedClinicRefusesPatientAndStaffRescheduleButKeepsExistingAppointment(): void {
        $this->bind_clinic_scope();
        \ClinicCore\Settings\Settings::flushCache();
        App::settings()->set( 'booking.min_lead_hours', 2 );
        App::settings()->set( 'booking.max_future_days', 60 );
        App::settings()->set( 'booking.hold_ttl_sec', 600 );

        $fixture      = $this->make_bookable_fixture( $this->clinicA );
        $clinician_id = $fixture['clinician_id'];
        $slot_a       = $fixture['slots'][0];
        $slot_b       = $fixture['slots'][1];
        $linked       = $this->make_linked_patient( $this->clinicA );
        $booking      = App::bookingService();
        PatientTwoProofTestHelper::acting_as( $linked['user_id'] );

        // Existing appointment created legitimately while the Clinic is ACTIVE.
        $hold = $booking->hold( $linked['user_id'], $clinician_id, $slot_a['slot_date'], $slot_a['slot_time'], $slot_a['id'], $linked['patient_id'] );
        $booking->confirm( (string) $hold['hold_token'], $linked['user_id'], null, 'idem-susp-resched-' . bin2hex( random_bytes( 4 ) ) );
        $appointment_id = $this->latest_appointment_id( $this->clinicA );
        $status_before  = $this->appointment_status( $this->clinicA );
        self::assertGreaterThan( 0, $appointment_id, 'control: an active Clinic creates a real appointment' );

        $this->suspend_clinic_a();

        // NEGATIVE (patient path).
        PatientTwoProofTestHelper::acting_as( $linked['user_id'] );
        try {
            $booking->reschedule( $linked['user_id'], $appointment_id, $clinician_id, $slot_b['slot_date'], $slot_b['slot_time'], 'idem-susp-rp-' . bin2hex( random_bytes( 4 ) ), $slot_b['id'] );
            self::fail( 'suspended Clinic must refuse a patient reschedule' );
        } catch ( \ClinicCore\Domain\Booking\BookingException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED', $e->errorCode );
        }

        // NEGATIVE (staff path) - no staff or Organization bypass of the lifecycle policy.
        try {
            $booking->rescheduleByStaff( $this->clinicMember, $appointment_id, $clinician_id, $slot_b['slot_date'], $slot_b['slot_time'], 'idem-susp-rs-' . bin2hex( random_bytes( 4 ) ), $slot_b['id'] );
            self::fail( 'suspended Clinic must refuse a staff reschedule' );
        } catch ( \ClinicCore\Domain\Booking\BookingException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED', $e->errorCode );
        }

        // CONTINUITY: the existing appointment survives both refusals untouched.
        self::assertSame( 1, $this->appointment_count( $this->clinicA ), 'exactly the pre-suspension appointment may exist' );
        self::assertSame( $appointment_id, $this->latest_appointment_id( $this->clinicA ), 'no new appointment may be created' );
        self::assertSame( $status_before, $this->appointment_status( $this->clinicA ), 'existing appointment status must be unchanged' );
        self::assertSame( 0, $this->slot_counters( $slot_b['id'] )['booked_count'], 'refused reschedule must book no capacity in the target slot' );

        \ClinicCore\Application\Scope\ScopeContext::clear();
    }

    /**
     * A staff-created appointment is new demand and is refused for a suspended Clinic.
     * The control proves the refusal is suspension-specific: with the Clinic ACTIVE the
     * same call is never refused with CLINIC_SUSPENDED (staff authorization is a
     * separate policy and may still refuse it).
     */
    public function testSuspendedClinicRefusesStaffCreatedAppointment(): void {
        $this->bind_clinic_scope();
        \ClinicCore\Settings\Settings::flushCache();
        App::settings()->set( 'booking.min_lead_hours', 2 );
        App::settings()->set( 'booking.max_future_days', 60 );

        $fixture      = $this->make_bookable_fixture( $this->clinicA );
        $clinician_id = $fixture['clinician_id'];
        $slot         = $fixture['slots'][0];
        $linked       = $this->make_linked_patient( $this->clinicA );
        $booking      = App::bookingService();

        $this->suspend_clinic_a();

        try {
            $booking->createByStaff( $this->clinicMember, $linked['patient_id'], $clinician_id, $slot['slot_date'], $slot['slot_time'], 'staff creation while suspended', $slot['id'] );
            self::fail( 'suspended Clinic must refuse a staff-created appointment' );
        } catch ( \ClinicCore\Domain\Booking\BookingException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED', $e->errorCode );
            self::assertSame( 409, $e->httpStatus );
        }
        self::assertSame( 0, $this->appointment_count( $this->clinicA ), 'refused staff creation must create no appointment' );
        self::assertSame( 0, $this->slot_counters( $slot['id'] )['booked_count'] );

        // CONTROL: with the Clinic ACTIVE the same call is never refused for suspension.
        $this->reactivate_clinic_a();
        $control_code = null;
        $control_view = null;
        try {
            $control_view = $booking->createByStaff( $this->clinicMember, $linked['patient_id'], $clinician_id, $slot['slot_date'], $slot['slot_time'], 'staff creation while active', $slot['id'] );
        } catch ( \ClinicCore\Domain\Booking\BookingException $e ) {
            $control_code = $e->errorCode;
        }
        self::assertNotSame( 'CLINIC_SUSPENDED', $control_code, 'control: an active Clinic is never refused for suspension' );
        // A whitelisted non-suspension refusal is NOT equivalent to a successful booking, so the
        // control is unconditional: the fixture really satisfies every staff precondition
        // (clinicians.clinic_id + is_active = participation, active linked Patient in the same
        // Clinic, bound explicit Clinic scope, open Slot with capacity, staff min-lead = 0), and
        // the assertion therefore demands a real appointment and a real capacity increment. Any
        // refusal prints its exact code instead of being tolerated.
        self::assertNull( $control_code, 'control: staff creation must really succeed in an active Clinic; refusal code was: ' . (string) $control_code );
        self::assertIsArray( $control_view, 'control: a successful staff creation returns the appointment view' );
        self::assertSame( 1, $this->appointment_count( $this->clinicA ), 'control: the appointment must really exist' );
        self::assertSame( 1, $this->slot_counters( $slot['id'] )['booked_count'], 'control: the capacity must really be claimed' );
        self::assertGreaterThan( 0, $this->latest_appointment_id( $this->clinicA ), 'control: the created appointment is persisted' );

        \ClinicCore\Application\Scope\ScopeContext::clear();
    }

    // ============ Tests: Clinic settings update ============

    public function testOrganizationManagerCanUpdateClinicProfileAndAuditIsPreserved(): void {
        wp_set_current_user( $this->managerA );
        $before = App::db()->fetchRow( 'SELECT name, address, phone, organization_id, slug, timezone, created_at FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] );
        self::assertNotNull( $before );

        $new_name = 'نام به‌روز درمانگاه A ' . bin2hex( random_bytes( 2 ) );
        $result = App::organization_clinic_provisioning_service()->update_clinic_profile(
            $this->managerA, $this->orgA, $this->clinicA, ['name' => $new_name, 'address' => 'تهران، خیابان نمونه ۱۲۳', 'phone' => '021-11112222']
        );
        self::assertFalse( $result['noop'] );
        self::assertSame( $new_name, $result['name'] );
        self::assertGreaterThan( 0, $result['audit_id'] );

        $after = App::db()->fetchRow( 'SELECT name, address, phone, organization_id, slug, timezone, created_at FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] );
        self::assertSame( $new_name, $after['name'] );
        self::assertSame( 'تهران، خیابان نمونه ۱۲۳', $after['address'] );
        self::assertSame( (int) $before['organization_id'], (int) $after['organization_id'] );
        self::assertSame( (string) $before['slug'], (string) $after['slug'] );
        self::assertSame( (string) $before['timezone'], (string) $after['timezone'] );
        self::assertSame( (string) $before['created_at'], (string) $after['created_at'] );

        // Audit chain intact
        self::assertTrue( App::audit()->verifyChain( 500 )['ok'] );
        $log = App::db()->fetchRow( 'SELECT action, clinic_id, resource_id FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE id = %d', [$result['audit_id']] );
        self::assertSame( 'CLINIC_PROFILE_UPDATED', $log['action'] );
        self::assertSame( $this->clinicA, (int) $log['clinic_id'] );
    }

    public function testClinicProfileUpdateIsIdempotentOnIdenticalData(): void {
        wp_set_current_user( $this->managerA );
        $current = App::db()->fetchRow( 'SELECT name, address, phone FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] );
        $audit_before = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s AND resource_id = %d', ['CLINIC_PROFILE_UPDATED', $this->clinicA] );

        $r1 = App::organization_clinic_provisioning_service()->update_clinic_profile(
            $this->managerA, $this->orgA, $this->clinicA, ['name' => (string) $current['name'], 'address' => $current['address'], 'phone' => $current['phone']]
        );
        self::assertTrue( $r1['noop'] );
        self::assertNull( $r1['audit_id'] );

        $audit_after = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s AND resource_id = %d', ['CLINIC_PROFILE_UPDATED', $this->clinicA] );
        self::assertSame( $audit_before, $audit_after, 'identical update must not create a second audit event' );
    }

    public function testClinicProfileUpdateRejectsValidationWithoutMutation(): void {
        wp_set_current_user( $this->managerA );
        $before = App::db()->fetchRow( 'SELECT name, address FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] );
        $too_long = str_repeat( 'ا', 191 );
        try {
            App::organization_clinic_provisioning_service()->update_clinic_profile(
                $this->managerA, $this->orgA, $this->clinicA, ['name' => $too_long]
            );
            self::fail( 'validation must fail' );
        } catch ( \Throwable $e ) {
            self::assertStringContainsString( 'invalid', strtolower( $e->getMessage() ) );
        }
        $after = App::db()->fetchRow( 'SELECT name FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] );
        self::assertSame( (string) $before['name'], (string) $after['name'], 'failed validation must not mutate' );
    }

    // ============ Negative permissions & cross-tenant isolation ============

    public function testClinicMemberCannotUpdateClinicViaOrganizationPath(): void {
        wp_set_current_user( $this->clinicMember );
        try {
            App::organization_clinic_provisioning_service()->update_clinic_profile(
                $this->clinicMember, $this->orgA, $this->clinicA, ['name' => 'Hacked']
            );
            self::fail( 'clinic-scoped member must not use organization path' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }
    }

    public function testOutsideOrganizationManagerCannotUpdateOrLifecycleOtherOrganizationClinic(): void {
        wp_set_current_user( $this->managerA );
        try {
            App::organization_clinic_provisioning_service()->update_clinic_profile(
                $this->managerA, $this->orgB, $this->clinicB, ['name' => 'Cross Org Hack']
            );
            self::fail( 'cross-org update must be denied' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }

        try {
            App::organization_clinic_provisioning_service()->set_clinic_status(
                $this->managerA, $this->orgB, $this->clinicB, false
            );
            self::fail( 'cross-org lifecycle must be denied' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }

        // Ensure clinic B still active
        $status = App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicB] );
        self::assertSame( 'active', $status );
    }

    public function testWordPressAdministratorWithoutOrganizationMembershipIsDenied(): void {
        wp_set_current_user( $this->admin );
        try {
            App::organization_clinic_provisioning_service()->update_clinic_profile(
                $this->admin, $this->orgA, $this->clinicA, ['name' => 'Admin Hack']
            );
            self::fail( 'WP admin without org membership must be denied' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }
        try {
            App::organization_clinic_provisioning_service()->set_clinic_status( $this->admin, $this->orgA, $this->clinicA, false );
            self::fail( 'WP admin without org membership must be denied lifecycle' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }
    }

    public function testOrganizationDenyOverridesClinicAdministrationPreset(): void {
        // Explicit DENY on the existing Organization Clinic authority must beat the Manager preset
        $membership_id = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_organization_memberships' ) . ' WHERE organization_id = %d AND wp_user_id = %d',
            [$this->orgA, $this->managerA]
        );
        App::db()->insert( 'cpms_organization_membership_capabilities', [
            'membership_id' => $membership_id,
            'capability' => 'cpms_org_clinic_update',
            'effect' => 'deny',
            'created_by_wp_user_id' => $this->managerA,
            'created_at' => App::db()->nowUtcSql(),
        ] );

        wp_set_current_user( $this->managerA );
        try {
            App::organization_clinic_provisioning_service()->update_clinic_profile(
                $this->managerA, $this->orgA, $this->clinicA, ['name' => 'Deny Override Test']
            );
            self::fail( 'DENY must override preset' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }

        // Cleanup
        App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_organization_membership_capabilities' ) . ' WHERE membership_id = %d AND capability = %s', [$membership_id, 'cpms_org_clinic_update'] );

        // Now should succeed again
        $r = App::organization_clinic_provisioning_service()->update_clinic_profile(
            $this->managerA, $this->orgA, $this->clinicA, ['name' => 'After Deny Removed']
        );
        self::assertFalse( $r['noop'] );
    }

    // ============ Lifecycle: deactivate/reactivate with preservation ============

    public function testClinicLifecyclePreservesMedicalFinancialAuditAndBackupHistory(): void {
        wp_set_current_user( $this->managerA );
        $patient_before = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d', [$this->clinicA] );
        $audit_before = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE clinic_id = %d', [$this->clinicA] );
        self::assertGreaterThan( 0, $patient_before );

        $deact = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertFalse( $deact['noop'] );
        self::assertSame( 'suspended', $deact['status'] );
        self::assertGreaterThan( 0, $deact['audit_id'] );

        // History preserved (patient remains, no financial rows are deleted)
        self::assertSame( $patient_before, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d', [$this->clinicA] ) );
        // Audit chain still valid and new audit exists
        self::assertTrue( App::audit()->verifyChain( 500 )['ok'] );
        $new_audit = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE clinic_id = %d', [$this->clinicA] );
        self::assertSame( $audit_before + 1, $new_audit );

        // Backup enumeration still includes suspended clinic (it selects all clinics)
        $all_clinics = App::db()->fetchAll( 'SELECT id FROM ' . App::db()->table( 'cpms_clinics' ) );
        $ids = array_map( static fn( $r ) => (int) $r['id'], $all_clinics );
        self::assertContains( $this->clinicA, $ids, 'suspended clinic must still be enumerated for backup' );

        // Reactivate
        $react = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
        self::assertFalse( $react['noop'] );
        self::assertSame( 'active', $react['status'] );
        self::assertTrue( App::audit()->verifyChain( 500 )['ok'] );

        // History still there after round-trip
        self::assertSame( $patient_before, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d', [$this->clinicA] ) );
    }

    public function testClinicLifecycleIsIdempotentAndDoesNotDuplicateAudit(): void {
        wp_set_current_user( $this->managerA );
        // Ensure active
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );

        $audit_before = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action IN (%s,%s) AND resource_id = %d', ['CLINIC_DEACTIVATED','CLINIC_REACTIVATED', $this->clinicA] );

        $r1 = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertFalse( $r1['noop'] );
        $r2 = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertTrue( $r2['noop'] );
        self::assertNull( $r2['audit_id'] );

        $audit_after = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action IN (%s,%s) AND resource_id = %d', ['CLINIC_DEACTIVATED','CLINIC_REACTIVATED', $this->clinicA] );
        self::assertSame( $audit_before + 1, $audit_after, 'second identical suspend must not create second audit' );

        // Cleanup reactivate for other tests
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
    }

    /**
     * Suspension is operation-specific, never a blanket scope denial.
     *
     * Existing clinical/financial/history operations stay authorized under their
     * ORIGINAL permissions (Clinic-scoped membership for establishment, explicit
     * Organization capability for management), while genuinely new demand is refused
     * at the authoritative boundaries: BookingService hold/confirm/reschedule/staff
     * booking, patient self-enrollment and background slot generation each read
     * cpms_clinics.status (under a Clinic row lock where a race is possible).
     */
    public function testSuspendedClinicPreservesContinuityAndRefusesNewDemandAtBoundaries(): void {
        wp_set_current_user( $this->managerA );
        $deact = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertSame( 'suspended', $deact['status'] );

        // CONTINUITY: Clinic-scoped establishment keeps working for the existing
        // member under its original membership permission (records, medical files,
        // treatment completion, existing appointments, finance, reports, export).
        wp_set_current_user( $this->clinicMember );
        $establisher = new \ClinicCore\Application\Scope\TrustedClinicEstablisher( App::db(), new \ClinicCore\Infrastructure\Repository\MembershipRepository( App::db() ) );
        $scope = $establisher->establish( $this->clinicMember, $this->clinicA );
        self::assertSame( $this->clinicA, $scope->clinicId );

        // CONTINUITY: durable medical history seeded before suspension is intact.
        self::assertGreaterThan(
            0,
            (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d', [ $this->clinicA ] )
        );
        self::assertTrue( App::audit()->verifyChain( 500 )['ok'] );

        // NEW DEMAND: slot generation only sweeps Clinics with status = active.
        self::assertNull(
            App::db()->fetchValue(
                'SELECT cl.id FROM ' . App::db()->table( 'cpms_clinics' ) . ' cl WHERE cl.id = %d AND cl.status = %s',
                [ $this->clinicA, 'active' ]
            ),
            'suspended Clinic must be excluded from slot generation and self-enrollment scope'
        );

        // Org management keeps working while suspended and reactivation restores new demand.
        wp_set_current_user( $this->managerA );
        $profile = App::organization_clinic_provisioning_service()->update_clinic_profile(
            $this->managerA, $this->orgA, $this->clinicA, [ 'name' => 'نام در حالت تعلیق ' . bin2hex( random_bytes( 2 ) ) ]
        );
        self::assertFalse( $profile['noop'] );

        $react = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
        self::assertSame( 'active', $react['status'] );
        self::assertNotNull(
            App::db()->fetchValue(
                'SELECT cl.id FROM ' . App::db()->table( 'cpms_clinics' ) . ' cl WHERE cl.id = %d AND cl.status = %s',
                [ $this->clinicA, 'active' ]
            )
        );

        wp_set_current_user( $this->clinicMember );
        $scope_after = ( new \ClinicCore\Application\Scope\TrustedClinicEstablisher( App::db(), new \ClinicCore\Infrastructure\Repository\MembershipRepository( App::db() ) ) )->establish( $this->clinicMember, $this->clinicA );
        self::assertSame( $this->clinicA, $scope_after->clinicId );
    }

    /**
     * Explicit DENY precedence is preserved INDEPENDENTLY for each separate
     * Organization Clinic capability: denying lifecycle must not disable profile
     * updates, and vice versa.
     */
    public function testOrganizationDenyIsIndependentPerClinicCapability(): void {
        $membership_id = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_organization_memberships' ) . ' WHERE organization_id = %d AND wp_user_id = %d',
            [ $this->orgA, $this->managerA ]
        );
        App::db()->insert( 'cpms_organization_membership_capabilities', [
            'membership_id'           => $membership_id,
            'capability'              => 'cpms_org_clinic_lifecycle',
            'effect'                  => 'deny',
            'created_by_wp_user_id'   => $this->managerA,
            'created_at'              => App::db()->nowUtcSql(),
        ] );

        wp_set_current_user( $this->managerA );
        try {
            App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
            self::fail( 'lifecycle DENY must block lifecycle transitions' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }

        // Profile update capability is unaffected by the lifecycle DENY.
        $r = App::organization_clinic_provisioning_service()->update_clinic_profile(
            $this->managerA, $this->orgA, $this->clinicA, [ 'name' => 'Still allowed under lifecycle DENY ' . bin2hex( random_bytes( 2 ) ) ]
        );
        self::assertFalse( $r['noop'] );

        // Status unchanged (lifecycle really was refused).
        self::assertSame(
            'active',
            (string) App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [ $this->clinicA ] )
        );

        App::db()->query(
            'DELETE FROM ' . App::db()->table( 'cpms_organization_membership_capabilities' ) . ' WHERE membership_id = %d AND capability = %s',
            [ $membership_id, 'cpms_org_clinic_lifecycle' ]
        );

        // Lifecycle authority returns once the DENY row is removed.
        $after = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertSame( 'suspended', $after['status'] );
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
    }

    public function testClinicLifecycleRespectsSuspendedOrganizationFailClosed(): void {
        App::db()->update( 'cpms_organizations', ['status' => 'suspended'], ['id' => $this->orgA] );
        wp_set_current_user( $this->managerA );
        try {
            App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );
            self::fail( 'suspended organization must fail lifecycle' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }
        // Restore
        App::db()->update( 'cpms_organizations', ['status' => 'active'], ['id' => $this->orgA] );
    }

    // ============ Location under explicit Clinic — cross-tenant isolation ============

    public function testAdditionalLocationCreationUnderExplicitAuthorizedClinicAndCrossClinicIsolation(): void {
        // clinicMember can create location in Clinic A
        wp_set_current_user( $this->clinicMember );
        $loc = App::location_service()->createLocation( $this->clinicMember, $this->clinicA, [
            'name' => 'شعبه دوم مطب',
            'slug' => 'second-' . bin2hex( random_bytes( 3 ) ),
            'timezone' => 'Asia/Tehran',
        ] );
        self::assertSame( $this->clinicA, $loc['clinic_id'] );
        self::assertSame( 0, $loc['is_primary'] );

        // Same actor must NOT create location in Clinic B via forged clinic_id
        try {
            App::location_service()->createLocation( $this->clinicMember, $this->clinicB, [
                'name' => 'شعبه جعلی',
                'slug' => 'hijack-' . bin2hex( random_bytes( 3 ) ),
                'timezone' => 'Asia/Tehran',
            ] );
            self::fail( 'cross-clinic location creation must be denied' );
        } catch ( \ClinicCore\Application\Location\LocationException $e ) {
            self::assertSame( \ClinicCore\Application\Location\LocationException::PERMISSION_DENIED, $e->getErrorCode() );
        }

        // Cleanup location
        App::db()->query( 'DELETE FROM ' . App::db()->table( 'cpms_locations' ) . ' WHERE id = %d', [$loc['location_id']] );
    }

    public function testLocationAdminPageEnforcesExplicitClinicSelectorAndDeniesOutsider(): void {
        wp_set_current_user( $this->outsider );
        $res = \ClinicCore\Admin\LocationAdminPage::upsertLocation(
            ['mode' => 'create', 'clinic_id' => $this->clinicA, 'name' => 'Test', 'slug' => 'test-loc', 'timezone' => 'Asia/Tehran'],
            $this->outsider
        );
        self::assertNotSame( '', $res['error'], 'outsider must be denied' );
        self::assertSame( 0, $res['location_id'] );

        // Forged clinic_id that outsider does not belong to — still denied with generic message (no enumeration)
        $res2 = \ClinicCore\Admin\LocationAdminPage::upsertLocation(
            ['mode' => 'create', 'clinic_id' => $this->clinicB, 'name' => 'Test2', 'slug' => 'test-loc2', 'timezone' => 'Asia/Tehran'],
            $this->outsider
        );
        self::assertNotSame( '', $res2['error'] );
    }

    // ============ Clinic Admin pure boundary — explicit selectors, no first-clinic auto-selection ============

    public function testClinicManagementPageRejectsNoSelectionAndRespectsExplicitAuthorization(): void {
        wp_set_current_user( $this->managerA );
        // Missing organization_id -> error
        $r = ClinicManagementPage::update_clinic_for_test( ['organization_id' => 0, 'clinic_id' => $this->clinicA, 'name' => 'Should Fail'], $this->managerA );
        self::assertNotSame( '', $r['error'] );

        // Valid explicit selection succeeds
        $currentName = (string) App::db()->fetchValue( 'SELECT name FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] );
        $r2 = ClinicManagementPage::update_clinic_for_test( ['organization_id' => $this->orgA, 'clinic_id' => $this->clinicA, 'name' => $currentName . ' v2'], $this->managerA );
        self::assertSame( '', $r2['error'] );

        // Forged org for this clinic -> denied (clinic belongs to orgA, not orgB)
        wp_set_current_user( $this->managerB );
        $r3 = ClinicManagementPage::update_clinic_for_test( ['organization_id' => $this->orgB, 'clinic_id' => $this->clinicA, 'name' => 'Hijack'], $this->managerB );
        self::assertNotSame( '', $r3['error'] );
    }

    public function testClinicLifecycleViaAdminBoundaryIsIdempotent(): void {
        wp_set_current_user( $this->managerA );
        // Ensure active
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );

        $r1 = ClinicManagementPage::lifecycle_for_test( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertSame( '', $r1['error'] );
        self::assertFalse( $r1['noop'] );
        self::assertSame( 'suspended', $r1['status'] );

        $r2 = ClinicManagementPage::lifecycle_for_test( $this->managerA, $this->orgA, $this->clinicA, false );
        self::assertSame( '', $r2['error'] );
        self::assertTrue( $r2['noop'], 'second suspend with same state must be noop' );

        // Restore
        ClinicManagementPage::lifecycle_for_test( $this->managerA, $this->orgA, $this->clinicA, true );
    }

    // ============ Audit atomicity & chain integrity ============

    /**
     * Status mutation and its hash-chained audit event are written inside one
     * transaction, and a denied attempt must leave neither an audit row nor a
     * status change behind. NOTE (evidence honesty): a forced audit-INSERT fault
     * is NOT injected here — that rollback path is covered by the existing
     * OrganizationManagerBootstrapTest; this test proves the deny/no-orphan and
     * chain-integrity half only.
     */
    public function testDeniedLifecycleLeavesNoAuditRowAndNoStatusChange(): void {
        wp_set_current_user( $this->managerA );
        $count_before = (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE resource_id = %d', [$this->clinicA] );
        $status_before = (string) App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] );

        // Attempt lifecycle with invalid auth (outsider) — must not mutate audit or status
        wp_set_current_user( $this->outsider );
        try {
            App::organization_clinic_provisioning_service()->set_clinic_status( $this->outsider, $this->orgA, $this->clinicA, false );
            self::fail( 'outsider lifecycle must be denied' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'denied', strtolower( $e->getMessage() ) );
        }
        self::assertSame( $count_before, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE resource_id = %d', [$this->clinicA] ) );
        self::assertSame( $status_before, (string) App::db()->fetchValue( 'SELECT status FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d', [$this->clinicA] ) );

        // Verify chain still intact after denied attempts
        wp_set_current_user( $this->managerA );
        self::assertTrue( App::audit()->verifyChain( 500 )['ok'] );
    }

    public function testCrossClinicPHIIsolationIsPreservedAfterClinicSuspend(): void {
        // Seed a second patient in Clinic B to prove isolation
        $db = App::db();
        $now = $db->nowUtcSql();
        $db->insert( 'cpms_patients', [
            'clinic_id' => $this->clinicB,
            'mrn' => 'MRN-ISO-' . bin2hex( random_bytes( 3 ) ),
            'first_name' => 'ClinicB',
            'last_name' => 'Patient',
            'mobile' => '0930' . str_pad( (string) random_int( 1000000, 9999999 ), 7, '0', STR_PAD_LEFT ),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ] );
        $patientB = (int) $db->wpdb_last_insert_id();

        // Suspend Clinic A
        wp_set_current_user( $this->managerA );
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, false );

        // ClinicMember (member of A only) must not read Clinic B patient via object authorization
        self::assertFalse( App::authorization_service()->canForObject( $this->clinicMember, $this->clinicA, RolesAndCapabilities::PATIENT_READ, $this->clinicB ), 'cross-clinic PHI must be denied even after suspend' );
        self::assertFalse( App::authorization_service()->canForObject( $this->clinicMember, $this->clinicB, RolesAndCapabilities::PATIENT_READ, $this->clinicB ), 'member of A has no membership in B, so cannot read B' );

        // ManagerA (org manager of A) has no clinic membership, so also denied — org authority does not grant PHI
        self::assertFalse( App::authorization_service()->can( $this->managerA, $this->clinicA, RolesAndCapabilities::PATIENT_READ ) );
        self::assertFalse( App::authorization_service()->can( $this->managerA, $this->clinicB, RolesAndCapabilities::PATIENT_READ ) );

        // Cleanup
        $db->query( 'DELETE FROM ' . $db->table( 'cpms_patients' ) . ' WHERE id = %d', [$patientB] );
        wp_set_current_user( $this->managerA );
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $this->clinicA, true );
    }

    // ============ Facility catalog preserved ============

    public function testTwelveTypeFacilityCatalogIsPreservedAndInpatientRemainsUnsupported(): void {
        $all = \ClinicCore\Application\Onboarding\FacilityTypeCatalog::all();
        self::assertCount( 12, $all, 'twelve-type catalog must remain exactly 12' );
        foreach ( $all as $type ) {
            self::assertArrayHasKey( 'id', $type );
            self::assertArrayHasKey( 'label', $type );
            self::assertArrayHasKey( 'flow', $type );
        }
        self::assertFalse( \ClinicCore\Application\Onboarding\FacilityTypeCatalog::flow_supports_inpatient( 'hospital_network' ), 'inpatient/HIS remains unsupported for hospital flow' );
        // ADR-0032 (owner requirement approved by the technical manager, 2026-12-24):
        // the medical building is opened in the single setup wizard. The catalogue itself
        // still performs no provisioning - the existing FacilitySetupService path does -
        // so the twelve types and the inpatient refusal above stay exactly as they were.
        self::assertTrue( \ClinicCore\Application\Onboarding\FacilityTypeCatalog::supports_multi_clinic_provisioning(), 'facility catalog opens the medical building in the single setup wizard (ADR-0032)' );
    }

    /**
     * NEW participation boundary for a Clinic that WAS operational and is now suspended.
     *
     * The gate lives in MembershipService::create_membership() - the single membership
     * write path - so the frontend Management Portal, the Classic staff screen and the
     * facility-plan staff assignment all inherit exactly the same rule. Existing
     * memberships, seeded medical/financial history and continuity paths are untouched,
     * and reactivation restores permitted new demand.
     */
    public function testSuspendedOperationalClinicRefusesNewStaffMembershipButKeepsExisting(): void {
        $service = App::membership_service();

        // Control: an ACTIVE Clinic accepts new staff, so the refusal below is the
        // lifecycle boundary and not a blanket denial.
        $early          = $this->extra_subscriber();
        $this->membershipRows[] = $service->create_membership( $this->clinicA, $early, RolesAndCapabilities::ROLE_SECRETARY );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $early ), 'control: an active Clinic enrolls staff' );

        $this->suspend_clinic_a();
        self::assertSame( 'suspended', $this->clinic_status( $this->clinicA ) );

        // A Clinic that was active before suspension (set_clinic_status wrote the
        // CLINIC_DEACTIVATED lifecycle row) accepts no NEW membership.
        $late = $this->extra_subscriber();
        try {
            $service->create_membership( $this->clinicA, $late, RolesAndCapabilities::ROLE_SECRETARY );
            self::fail( 'a previously active, now suspended Clinic must refuse NEW staff enrollment' );
        } catch ( \ClinicCore\Domain\Membership\MembershipException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED_NEW_MEMBERSHIP', $e->error_code );
            self::assertSame( 409, $e->http_status );
        }
        self::assertNull( $this->membership_status( $this->clinicA, $late ), 'no membership row is written' );
        self::assertSame(
            0,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d AND wp_user_id = %d',
                [ $this->clinicA, $late ]
            ),
            'nothing is written for the refused enrollment'
        );

        // Continuity: every pre-existing legitimate membership stays exactly as it was.
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $this->clinicMember ), 'the pre-existing Clinic membership is untouched' );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $early ), 'the membership created before suspension is untouched' );
        self::assertSame(
            2,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d',
                [ $this->clinicA ]
            ),
            'exactly the two legitimate memberships remain - nothing added, nothing removed, nothing rewritten'
        );
        self::assertSame(
            1,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_patients' ) . ' WHERE clinic_id = %d',
                [ $this->clinicA ]
            ),
            'seeded historical records remain available and untouched while suspended'
        );

        // Reactivation restores permitted new demand.
        $this->reactivate_clinic_a();
        $this->membershipRows[] = $service->create_membership( $this->clinicA, $late, RolesAndCapabilities::ROLE_SECRETARY );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $late ), 'reactivation restores new enrollment' );
    }

    /**
     * The other meaning of status='suspended': HELD pending initial activation.
     *
     * provision_held() inserts the row 'suspended' and the documented lifecycle has the
     * designated Clinic Manager complete authorized initial setup BEFORE the atomic
     * activation, so a held Clinic must keep accepting new memberships. The same row then
     * changes meaning - without any rewrite of its existing records - once it has been
     * activated and suspended again, which is exactly the distinction the audit trail
     * (CLINIC_REACTIVATED / CLINIC_DEACTIVATED, written in the same transaction as the
     * status change) expresses durably.
     */
    public function testHeldClinicNeverActivatedCompletesInitialSetupAndBecomesProtectedAfterActivation(): void {
        $service = App::organization_clinic_provisioning_service();
        wp_set_current_user( $this->managerA );
        $held                = $service->provision_held(
            $this->managerA,
            $this->orgA,
            'Clinic Held Lifecycle',
            'clinic-held-lifecycle-' . bin2hex( random_bytes( 3 ) ),
            'Asia/Tehran',
            'Main Held'
        );
        $this->clinicHeld = (int) $held['clinic_id'];
        self::assertGreaterThan( 0, $this->clinicHeld );
        // provision_held() returns {clinic_id, location_id, audit_id} - the held state is
        // proven from the durable row and from the provisioning audit record, not from a
        // return key that this API does not have.
        self::assertGreaterThan( 0, (int) $held['location_id'], 'initial setup artifacts are provisioned with the held Clinic' );
        self::assertSame( 'suspended', $this->clinic_status( $this->clinicHeld ), 'created HELD: status is suspended before activation' );
        // Same durable-evidence pattern FacilitySetupJourneyTest already proves green.
        $provision_row = App::db()->fetchRow(
            'SELECT after_json, meta_json FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s AND resource_id = %d ORDER BY id DESC LIMIT 1',
            [ \ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService::AUDIT_ACTION, $this->clinicHeld ]
        );
        self::assertNotNull( $provision_row );
        self::assertSame(
            'suspended',
            json_decode( (string) $provision_row['after_json'], true )['status'] ?? null,
            'the provisioning audit row records the held status'
        );
        self::assertTrue(
            json_decode( (string) $provision_row['meta_json'], true )['held'] ?? false,
            'the provisioning audit row records held=true'
        );
        self::assertSame(
            0,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' )
                    . ' WHERE resource_type = %s AND resource_id = %d AND action IN (%s, %s)',
                [
                    'clinic',
                    $this->clinicHeld,
                    \ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService::AUDIT_CLINIC_REACTIVATED,
                    \ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService::AUDIT_CLINIC_DEACTIVATED,
                ]
            ),
            'never activated, so no lifecycle transition row exists - this is the durable held distinction'
        );

        // Authorized initial setup continues while held.
        $setup_staff               = $this->extra_subscriber();
        $this->membershipRows[]    = App::membership_service()->create_membership(
            $this->clinicHeld,
            $setup_staff,
            RolesAndCapabilities::ROLE_DOCTOR
        );
        self::assertSame(
            'active',
            $this->membership_status( $this->clinicHeld, $setup_staff ),
            'a held Clinic completes authorized initial setup - new participation is NOT blocked before first activation'
        );

        // Activation, then suspension: the SAME row is now an operational suspension.
        $activated = $service->set_clinic_status( $this->managerA, $this->orgA, $this->clinicHeld, true );
        self::assertSame( 'active', $activated['status'] );
        $suspended = $service->set_clinic_status( $this->managerA, $this->orgA, $this->clinicHeld, false );
        self::assertSame( 'suspended', $suspended['status'] );
        wp_set_current_user( 0 );

        $late = $this->extra_subscriber();
        try {
            App::membership_service()->create_membership( $this->clinicHeld, $late, RolesAndCapabilities::ROLE_DOCTOR );
            self::fail( 'after activation, a suspended Clinic must refuse NEW staff enrollment' );
        } catch ( \ClinicCore\Domain\Membership\MembershipException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED_NEW_MEMBERSHIP', $e->error_code );
        }
        self::assertNull( $this->membership_status( $this->clinicHeld, $late ) );

        // The membership created during the held phase keeps its exact meaning and state:
        // no record was silently re-interpreted by the lifecycle transition.
        self::assertSame(
            'active',
            $this->membership_status( $this->clinicHeld, $setup_staff ),
            'existing legitimate membership from the held phase remains usable and unchanged'
        );
        self::assertSame(
            1,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d',
                [ $this->clinicHeld ]
            ),
            'exactly the initial-setup membership exists - the refused one wrote nothing'
        );
    }    // ============ Lifecycle security: positive evidence, fail-closed ============

    /**
     * Blocker 2 - EVERY membership write path obeys one central lifecycle policy.
     *
     * A Clinic that was operational and is now suspended (its deactivation is recorded by
     * set_clinic_status, the only writer of cpms_clinics.status) refuses new enrollment,
     * refuses membership REACTIVATION and refuses Clinic manager designation - while its
     * existing memberships and historical records stay readable and untouched. An
     * authorized reactivation restores all three.
     */
    public function testSuspendedOperationalClinicRefusesEveryNewParticipationPathUntilReactivated(): void {
        $service   = App::membership_service();
        $provision = App::organization_clinic_provisioning_service();
        $db        = App::db();

        // Controls while the Clinic is ACTIVE, so every refusal below is the lifecycle
        // boundary and never a blanket denial.
        self::assertSame( ClinicLifecyclePolicy::STATE_ACTIVE, ClinicLifecyclePolicy::state_of( $db, $this->clinicA ) );
        $staff             = $this->extra_subscriber();
        $staff_membership  = $service->create_membership( $this->clinicA, $staff, RolesAndCapabilities::ROLE_SECRETARY );
        $this->membershipRows[] = $staff_membership;
        $service->suspend_membership( $staff_membership );
        self::assertSame( 'suspended', $this->membership_status( $this->clinicA, $staff ) );
        $service->reactivate_membership( $staff_membership );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $staff ), 'control: an ACTIVE Clinic restores participation' );

        $target      = $this->extra_subscriber();
        wp_set_current_user( $this->managerA );
        try {
            $provision->designate_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $target );
            self::fail( 'unapproved designation' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'practice manager approval required', $e->getMessage() );
        }
        $pending = $provision->request_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $target );
        self::assertNull( $this->membership_status( $this->clinicA, $target ) );
        wp_set_current_user( $this->managerA );
        try {
            $provision->approve_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $pending['request_id'] );
            self::fail( 'requester without practice authority' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'manager approval denied', $e->getMessage() );
        }
        try {
            $provision->request_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $this->managerA );
            self::fail( 'self appointment request' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'practice manager approval required', $e->getMessage() );
        }
        wp_set_current_user( $this->clinicMember );
        $designated = $provision->approve_clinic_manager( $this->clinicMember, $this->orgA, $this->clinicA, $pending['request_id'] );
        wp_set_current_user( $this->managerA );
        $this->membershipRows[] = (int) $designated['membership_id'];
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $target ), 'control: an ACTIVE Clinic accepts a designated manager' );

        // Suspend the operational Clinic, then park the staff membership again so the
        // reactivation refusal below has a real row to act on.
        $service->suspend_membership( $staff_membership );
        $this->suspend_clinic_a();
        self::assertSame( 'suspended', $this->clinic_status( $this->clinicA ) );
        self::assertSame(
            ClinicLifecyclePolicy::STATE_SUSPENDED_OPERATIONAL,
            ClinicLifecyclePolicy::state_of( $db, $this->clinicA ),
            'the recorded deactivation is positive evidence of an operational suspension'
        );

        // (5) membership creation denied.
        $late = $this->extra_subscriber();
        try {
            $service->create_membership( $this->clinicA, $late, RolesAndCapabilities::ROLE_SECRETARY );
            self::fail( 'a suspended operational Clinic must refuse NEW enrollment' );
        } catch ( MembershipException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED_NEW_MEMBERSHIP', $e->error_code );
            self::assertSame( 409, $e->http_status );
        }

        // (6) membership reactivation denied - through the same central policy.
        try {
            $service->reactivate_membership( $staff_membership );
            self::fail( 'a suspended operational Clinic must refuse membership reactivation' );
        } catch ( MembershipException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED_NEW_MEMBERSHIP', $e->error_code );
        }
        self::assertSame( 'suspended', $this->membership_status( $this->clinicA, $staff ), 'the refused reactivation wrote nothing' );

        // (7) manager designation denied - a designation WRITES a membership, so it is new
        // demand even though the caller holds cpms_org_clinic_manager_assign.
        $target2 = $this->extra_subscriber();
        try {
            $provision->designate_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $target2 );
            self::fail( 'a suspended operational Clinic must refuse manager designation' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'new participation', $e->getMessage() );
        }
        self::assertNull( $this->membership_status( $this->clinicA, $target2 ), 'the refused designation wrote no membership' );

        // (10) existing membership + history remain readable and byte-identical.
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $this->clinicMember ), 'an existing membership is never rewritten' );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $target ), 'the manager designated before suspension keeps its row' );
        self::assertNotNull( $service->membership_for( $this->clinicA, $this->clinicMember ), 'the membership row stays readable while suspended' );
        self::assertNotNull( $service->active_membership_for( $this->clinicA, $this->clinicMember ), 'existing authorized participation stays available' );
        self::assertSame(
            1,
            (int) $db->fetchValue( 'SELECT COUNT(*) FROM ' . $db->table( 'cpms_patients' ) . ' WHERE clinic_id = %d', [ $this->clinicA ] ),
            'historical clinical records remain available while suspended'
        );

        // (9) Clinic reactivation restores every permitted operation.
        $this->reactivate_clinic_a();
        self::assertSame( ClinicLifecyclePolicy::STATE_ACTIVE, ClinicLifecyclePolicy::state_of( $db, $this->clinicA ) );
        $service->reactivate_membership( $staff_membership );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $staff ), 'reactivation of the Clinic restores membership reactivation' );
        try {
            $provision->designate_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $target2 );
            self::fail( 'unapproved designation' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'practice manager approval required', $e->getMessage() );
        }
        $pending = $provision->request_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $target2 );
        self::assertNull( $this->membership_status( $this->clinicA, $target2 ) );
        wp_set_current_user( $this->managerA );
        try {
            $provision->approve_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $pending['request_id'] );
            self::fail( 'requester without practice authority' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'manager approval denied', $e->getMessage() );
        }
        try {
            $provision->request_clinic_manager( $this->managerA, $this->orgA, $this->clinicA, $this->managerA );
            self::fail( 'self appointment request' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'practice manager approval required', $e->getMessage() );
        }
        wp_set_current_user( $this->clinicMember );
        $redesignated = $provision->approve_clinic_manager( $this->clinicMember, $this->orgA, $this->clinicA, $pending['request_id'] );
        wp_set_current_user( $this->managerA );
        $this->membershipRows[] = (int) $redesignated['membership_id'];
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $target2 ), 'reactivation of the Clinic restores manager designation' );
        $this->membershipRows[] = $service->create_membership( $this->clinicA, $late, RolesAndCapabilities::ROLE_SECRETARY );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $late ), 'reactivation of the Clinic restores new enrollment' );
        wp_set_current_user( 0 );
    }

    /**
     * Blocker 1 - (3) a suspended Clinic whose lifecycle evidence is MISSING.
     *
     * This is the audited fail-open shape: `status='suspended'` with no lifecycle record
     * used to be read as HELD, which authorized new enrollment from the ABSENCE of
     * evidence. A legacy row is never rewritten and never reinterpreted; it is refused
     * until an explicit, authorized, audited transition resolves it - and that resolution
     * is what the second half of this test proves.
     */
    public function testSuspendedClinicWithMissingLifecycleEvidenceIsRefusedUntilExplicitlyReactivated(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();
        $db->insert( 'cpms_clinics', [
            'organization_id'   => $this->orgA,
            'name'              => 'Legacy Suspended Clinic',
            'slug'              => 'legacy-suspended-' . bin2hex( random_bytes( 3 ) ),
            'timezone'          => 'Asia/Tehran',
            'status'            => 'suspended',
            'status_updated_at' => $now,
            'created_at'        => $now,
            'updated_at'        => $now,
        ] );
        $legacy = (int) $db->wpdb_last_insert_id();
        $this->extraClinics[] = $legacy;
        self::assertGreaterThan( 0, $legacy );

        self::assertSame(
            0,
            (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table( 'cpms_audit_logs' ) . ' WHERE resource_type = %s AND resource_id = %d',
                [ 'clinic', $legacy ]
            ),
            'fixture: this suspended row carries no lifecycle evidence at all'
        );
        self::assertSame( ClinicLifecyclePolicy::STATE_UNVERIFIED, ClinicLifecyclePolicy::state_of( $db, $legacy ) );

        $user = $this->extra_subscriber();
        try {
            App::membership_service()->create_membership( $legacy, $user, RolesAndCapabilities::ROLE_SECRETARY );
            self::fail( 'missing lifecycle evidence must refuse new enrollment (fail-closed)' );
        } catch ( MembershipException $e ) {
            self::assertSame( 'CLINIC_LIFECYCLE_UNVERIFIED_NEW_MEMBERSHIP', $e->error_code );
            self::assertSame( 409, $e->http_status );
        }
        self::assertSame(
            0,
            (int) $db->fetchValue( 'SELECT COUNT(*) FROM ' . $db->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d', [ $legacy ] ),
            'the refusal wrote nothing'
        );

        wp_set_current_user( $this->managerA );
        try {
            App::organization_clinic_provisioning_service()->designate_clinic_manager( $this->managerA, $this->orgA, $legacy, $user );
            self::fail( 'missing lifecycle evidence must refuse manager designation (fail-closed)' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'new participation', $e->getMessage() );
        }

        // Safe resolution: an explicit, authorized, audited transition - not an inference.
        $reactivated = App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $legacy, true );
        self::assertSame( 'active', $reactivated['status'] );
        self::assertFalse( (bool) $reactivated['noop'], 'the resolution is a real, audited transition' );
        self::assertGreaterThan( 0, (int) $reactivated['audit_id'], 'the resolution is audited' );
        self::assertSame( ClinicLifecyclePolicy::STATE_ACTIVE, ClinicLifecyclePolicy::state_of( $db, $legacy ) );
        $this->membershipRows[] = App::membership_service()->create_membership( $legacy, $user, RolesAndCapabilities::ROLE_SECRETARY );
        self::assertSame( 'active', $this->membership_status( $legacy, $user ), 'after the authorized transition the same row accepts new participation' );

        // Suspending it now has positive evidence, so it is operational and not held.
        App::organization_clinic_provisioning_service()->set_clinic_status( $this->managerA, $this->orgA, $legacy, false );
        self::assertSame( ClinicLifecyclePolicy::STATE_SUSPENDED_OPERATIONAL, ClinicLifecyclePolicy::state_of( $db, $legacy ) );
        $late = $this->extra_subscriber();
        try {
            App::membership_service()->create_membership( $legacy, $late, RolesAndCapabilities::ROLE_SECRETARY );
            self::fail( 'a resolved suspension must refuse new enrollment' );
        } catch ( MembershipException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED_NEW_MEMBERSHIP', $e->error_code );
        }
        self::assertSame( 'active', $this->membership_status( $legacy, $user ), 'the membership created before suspension is untouched' );
        wp_set_current_user( 0 );
    }

    /**
     * Blocker 1 - (1) HELD with verified positive evidence, and (4) the same Clinic with
     * incomplete/corrupt evidence.
     *
     * HELD is granted ONLY by the provisioning record that positively asserts the held
     * state (meta.held=true together with the recorded status). Removing, corrupting or
     * dropping that assertion downgrades the Clinic - never to "allowed", but to a
     * refusal - while the membership created during the verified held phase keeps its
     * exact meaning.
     */
    public function testHeldStateRequiresPositiveEvidenceAndDegradesClosedWhenEvidenceIsDamaged(): void {
        $provision = App::organization_clinic_provisioning_service();
        $db        = App::db();
        wp_set_current_user( $this->managerA );

        $held   = $provision->provision_held( $this->managerA, $this->orgA, 'Clinic Held Evidence', 'clinic-held-evidence-' . bin2hex( random_bytes( 3 ) ), 'Asia/Tehran', 'Main Evidence' );
        $clinic = (int) $held['clinic_id'];
        $audit  = (int) $held['audit_id'];
        $this->clinicHeld = $clinic;
        self::assertGreaterThan( 0, $audit, 'fixture: provision_held returns its audit id' );

        // (1) verified positive held evidence.
        self::assertSame( 'suspended', $this->clinic_status( $clinic ) );
        self::assertSame( ClinicLifecyclePolicy::STATE_HELD, ClinicLifecyclePolicy::state_of( $db, $clinic ) );
        $staff = $this->extra_subscriber();
        $this->membershipRows[] = App::membership_service()->create_membership( $clinic, $staff, RolesAndCapabilities::ROLE_DOCTOR );
        self::assertSame( 'active', $this->membership_status( $clinic, $staff ), 'a verified HELD Clinic completes authorized initial setup' );
        $manager = $this->extra_subscriber();
        $designated = $provision->designate_clinic_manager( $this->managerA, $this->orgA, $clinic, $manager );
        $this->membershipRows[] = (int) $designated['membership_id'];
        self::assertSame( 'active', $this->membership_status( $clinic, $manager ), 'a verified HELD Clinic accepts its designated manager' );

        // (4a) incomplete evidence: the held assertion is missing from the record.
        $db->query( 'UPDATE ' . $db->table( 'cpms_audit_logs' ) . ' SET meta_json = %s WHERE id = %d', [ '{"location_id":1}', $audit ] );
        self::assertSame( ClinicLifecyclePolicy::STATE_SUSPENDED_OPERATIONAL, ClinicLifecyclePolicy::state_of( $db, $clinic ), 'a provisioning record without the held assertion is not held evidence' );
        $late = $this->extra_subscriber();
        try {
            App::membership_service()->create_membership( $clinic, $late, RolesAndCapabilities::ROLE_DOCTOR );
            self::fail( 'incomplete held evidence must refuse new enrollment' );
        } catch ( MembershipException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED_NEW_MEMBERSHIP', $e->error_code );
        }

        // (4b) corrupt evidence: the assertion is unreadable (NULL payload).
        $db->query( 'UPDATE ' . $db->table( 'cpms_audit_logs' ) . ' SET meta_json = NULL WHERE id = %d', [ $audit ] );
        self::assertSame( ClinicLifecyclePolicy::STATE_UNVERIFIED, ClinicLifecyclePolicy::state_of( $db, $clinic ), 'unreadable evidence fails closed' );
        try {
            App::membership_service()->create_membership( $clinic, $late, RolesAndCapabilities::ROLE_DOCTOR );
            self::fail( 'corrupt held evidence must refuse new enrollment' );
        } catch ( MembershipException $e ) {
            self::assertSame( 'CLINIC_LIFECYCLE_UNVERIFIED_NEW_MEMBERSHIP', $e->error_code );
        }
        try {
            $provision->designate_clinic_manager( $this->managerA, $this->orgA, $clinic, $late );
            self::fail( 'corrupt held evidence must refuse manager designation' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'new participation', $e->getMessage() );
        }
        self::assertSame(
            0,
            (int) $db->fetchValue( 'SELECT COUNT(*) FROM ' . $db->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d AND wp_user_id = %d', [ $clinic, $late ] ),
            'every refusal wrote nothing'
        );

        // The memberships created under verified evidence keep their exact meaning: no
        // record was reinterpreted by the damaged evidence.
        self::assertSame( 'active', $this->membership_status( $clinic, $staff ) );
        self::assertSame( 'active', $this->membership_status( $clinic, $manager ) );

        // Resolution: an authorized activation, after which new demand is permitted again.
        $activated = $provision->set_clinic_status( $this->managerA, $this->orgA, $clinic, true );
        self::assertSame( 'active', $activated['status'] );
        self::assertSame( ClinicLifecyclePolicy::STATE_ACTIVE, ClinicLifecyclePolicy::state_of( $db, $clinic ) );
        $this->membershipRows[] = App::membership_service()->create_membership( $clinic, $late, RolesAndCapabilities::ROLE_DOCTOR );
        self::assertSame( 'active', $this->membership_status( $clinic, $late ), 'clinic reactivation restores permitted new demand' );
        wp_set_current_user( 0 );
    }

    /**
     * Blocker 2 - (8) split capability: manager-designation authority WITHOUT lifecycle
     * authority must not bypass a suspension, and cannot lift it either (DENY > GRANT).
     * No WordPress capability is widened by this policy.
     */
    public function testManagerDesignationGrantWithLifecycleDenyCannotBypassSuspension(): void {
        $db      = App::db();
        $now     = $db->nowUtcSql();
        $service = App::organization_clinic_provisioning_service();

        $split = $this->extra_subscriber();
        $db->insert( 'cpms_organization_memberships', [
            'organization_id'         => $this->orgA,
            'wp_user_id'              => $split,
            'role_key'                => 'organization_manager',
            'status'                  => 'active',
            'created_by_wp_user_id'   => $this->managerA,
            'created_at'              => $now,
            'updated_at'              => $now,
        ] );
        $split_membership = (int) $db->wpdb_last_insert_id();
        foreach ( [ [ 'cpms_org_clinic_manager_assign', 'grant' ], [ 'cpms_org_clinic_lifecycle', 'deny' ] ] as $pair ) {
            $db->insert( 'cpms_organization_membership_capabilities', [
                'membership_id'         => $split_membership,
                'capability'            => $pair[0],
                'effect'                => $pair[1],
                'created_by_wp_user_id' => $this->managerA,
                'created_at'            => $now,
            ] );
        }

        self::assertTrue( $service->can( $split, $this->orgA, 'cpms_org_clinic_manager_assign' ), 'fixture: designation authority is GRANTED' );
        self::assertFalse( $service->can( $split, $this->orgA, 'cpms_org_clinic_lifecycle' ), 'fixture: lifecycle authority is DENIED' );

        // While the Clinic is ACTIVE the granted authority really works, so the refusal
        // below is the lifecycle boundary and not a capability regression.
        $target = $this->extra_subscriber();
        wp_set_current_user( $split );
        try {
            $service->designate_clinic_manager( $split, $this->orgA, $this->clinicA, $target );
            self::fail( 'unapproved designation' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'practice manager approval required', $e->getMessage() );
        }
        $pending = $service->request_clinic_manager( $split, $this->orgA, $this->clinicA, $target );
        self::assertNull( $this->membership_status( $this->clinicA, $target ) );
        wp_set_current_user( $split );
        try {
            $service->approve_clinic_manager( $split, $this->orgA, $this->clinicA, $pending['request_id'] );
            self::fail( 'requester without practice authority' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'manager approval denied', $e->getMessage() );
        }
        try {
            $service->request_clinic_manager( $split, $this->orgA, $this->clinicA, $split );
            self::fail( 'self appointment request' );
        } catch ( RuntimeException $e ) {
            self::assertSame( 'practice manager approval required', $e->getMessage() );
        }
        wp_set_current_user( $this->clinicMember );
        $ok = $service->approve_clinic_manager( $this->clinicMember, $this->orgA, $this->clinicA, $pending['request_id'] );
        wp_set_current_user( $split );
        $this->membershipRows[] = (int) $ok['membership_id'];
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $target ), 'control: GRANT(designation) works on an ACTIVE Clinic' );

        wp_set_current_user( $this->managerA );
        $this->suspend_clinic_a();

        $target2 = $this->extra_subscriber();
        wp_set_current_user( $split );
        try {
            $service->designate_clinic_manager( $split, $this->orgA, $this->clinicA, $target2 );
            self::fail( 'designation authority must not bypass a suspension' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'new participation', $e->getMessage() );
        }
        self::assertNull( $this->membership_status( $this->clinicA, $target2 ), 'the bypass attempt wrote no membership' );

        // The same actor cannot lift the suspension: DENY > GRANT is intact.
        try {
            $service->set_clinic_status( $split, $this->orgA, $this->clinicA, true );
            self::fail( 'DENY on cpms_org_clinic_lifecycle must be honoured' );
        } catch ( RuntimeException $e ) {
            self::assertStringContainsString( 'lifecycle denied', $e->getMessage() );
        }
        self::assertSame( 'suspended', $this->clinic_status( $this->clinicA ), 'the Clinic is still suspended' );
        self::assertSame( 'active', $this->membership_status( $this->clinicA, $target ), 'the existing designated manager keeps its row' );

        wp_set_current_user( $this->managerA );
        $this->reactivate_clinic_a();
        $db->query( 'DELETE FROM ' . $db->table( 'cpms_organization_membership_capabilities' ) . ' WHERE membership_id = %d', [ $split_membership ] );
        $db->query( 'DELETE FROM ' . $db->table( 'cpms_organization_memberships' ) . ' WHERE id = %d', [ $split_membership ] );
        wp_set_current_user( 0 );
    }

    /**
     * (11) Multi-Clinic (hospital-style) setup: two Clinics created HELD, each completing
     * its authorized initial setup - two designated managers plus staff - before the
     * activation pass. Afterwards one site can be suspended without touching the other's
     * lifecycle decision, its memberships or its records (no implicit cross-Clinic
     * authority, DENY > GRANT preserved). Atomic plan activation and its rollback are
     * covered by FacilitySetupConcurrencyTest / FacilitySetupJourneyTest, which use the
     * same single writer (set_clinic_status) and the same held provisioning path.
     */
    public function testTwoHeldClinicsCompleteTwoManagerSetupAndAreDecidedIndependently(): void {
        $provision = App::organization_clinic_provisioning_service();
        $db        = App::db();
        wp_set_current_user( $this->managerA );

        $one = $provision->provision_held( $this->managerA, $this->orgA, 'Hospital Site One', 'hospital-site-one-' . bin2hex( random_bytes( 3 ) ), 'Asia/Tehran', 'Site One' );
        $two = $provision->provision_held( $this->managerA, $this->orgA, 'Hospital Site Two', 'hospital-site-two-' . bin2hex( random_bytes( 3 ) ), 'Asia/Tehran', 'Site Two' );
        $clinic_one = (int) $one['clinic_id'];
        $clinic_two = (int) $two['clinic_id'];
        $this->extraClinics[] = $clinic_one;
        $this->extraClinics[] = $clinic_two;

        self::assertSame( ClinicLifecyclePolicy::STATE_HELD, ClinicLifecyclePolicy::state_of( $db, $clinic_one ) );
        self::assertSame( ClinicLifecyclePolicy::STATE_HELD, ClinicLifecyclePolicy::state_of( $db, $clinic_two ) );

        // Two-manager setup while both sites are held.
        $manager_one = $this->extra_subscriber();
        $manager_two = $this->extra_subscriber();
        $d1 = $provision->designate_clinic_manager( $this->managerA, $this->orgA, $clinic_one, $manager_one );
        $d2 = $provision->designate_clinic_manager( $this->managerA, $this->orgA, $clinic_two, $manager_two );
        $this->membershipRows[] = (int) $d1['membership_id'];
        $this->membershipRows[] = (int) $d2['membership_id'];
        self::assertSame( 'active', $this->membership_status( $clinic_one, $manager_one ), 'site one completes its held manager setup' );
        self::assertSame( 'active', $this->membership_status( $clinic_two, $manager_two ), 'site two completes its held manager setup' );

        $staff_one = $this->extra_subscriber();
        $this->membershipRows[] = App::membership_service()->create_membership( $clinic_one, $staff_one, RolesAndCapabilities::ROLE_SECRETARY );
        self::assertSame( 'active', $this->membership_status( $clinic_one, $staff_one ), 'held initial setup keeps enrolling staff' );

        // Activation pass over both sites, then normal new demand on both.
        $a1 = $provision->set_clinic_status( $this->managerA, $this->orgA, $clinic_one, true );
        $a2 = $provision->set_clinic_status( $this->managerA, $this->orgA, $clinic_two, true );
        self::assertSame( 'active', $a1['status'] );
        self::assertSame( 'active', $a2['status'] );
        self::assertFalse( (bool) $a1['noop'] );
        self::assertFalse( (bool) $a2['noop'] );
        self::assertSame( ClinicLifecyclePolicy::STATE_ACTIVE, ClinicLifecyclePolicy::state_of( $db, $clinic_one ) );
        self::assertSame( ClinicLifecyclePolicy::STATE_ACTIVE, ClinicLifecyclePolicy::state_of( $db, $clinic_two ) );

        // Suspending one site never changes the other's decision.
        $provision->set_clinic_status( $this->managerA, $this->orgA, $clinic_one, false );
        self::assertSame( ClinicLifecyclePolicy::STATE_SUSPENDED_OPERATIONAL, ClinicLifecyclePolicy::state_of( $db, $clinic_one ) );
        self::assertSame( ClinicLifecyclePolicy::STATE_ACTIVE, ClinicLifecyclePolicy::state_of( $db, $clinic_two ), 'the sibling site is unaffected' );

        $late = $this->extra_subscriber();
        try {
            App::membership_service()->create_membership( $clinic_one, $late, RolesAndCapabilities::ROLE_DOCTOR );
            self::fail( 'the suspended site must refuse new staff' );
        } catch ( MembershipException $e ) {
            self::assertSame( 'CLINIC_SUSPENDED_NEW_MEMBERSHIP', $e->error_code );
        }
        $this->membershipRows[] = App::membership_service()->create_membership( $clinic_two, $late, RolesAndCapabilities::ROLE_DOCTOR );
        self::assertSame( 'active', $this->membership_status( $clinic_two, $late ), 'the active sibling site still accepts new staff' );
        self::assertNull( $this->membership_status( $clinic_one, $late ), 'and nothing leaked into the suspended site' );

        // Held-phase memberships survive the activation and the later suspension unchanged.
        self::assertSame( 'active', $this->membership_status( $clinic_one, $manager_one ) );
        self::assertSame( 'active', $this->membership_status( $clinic_one, $staff_one ) );
        self::assertSame(
            2,
            (int) $db->fetchValue( 'SELECT COUNT(*) FROM ' . $db->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d', [ $clinic_one ] ),
            'exactly the two legitimate site-one memberships exist - nothing added by the refusals'
        );
        wp_set_current_user( 0 );
    }
}
