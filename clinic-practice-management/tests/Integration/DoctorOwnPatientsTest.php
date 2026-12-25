<?php
/**
 * A doctor sees only their own patients and the records of their own visits.
 *
 * Owner decision. It applies to a doctor, to a manager who practises, and to a
 * custom role with clinical rights. A patient is visible to a doctor when the
 * patient has an appointment or a visit with that doctor. Secretary, accountant,
 * plain manager and patient keep their earlier scope, and a Clinic with one
 * doctor behaves as before.
 */

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Patients\PatientCsvExportService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\SystemClinicResolver;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

final class DoctorOwnPatientsTest extends WP_UnitTestCase {

    private const NOW = '2026-03-14 10:00:00';
    private const DAY = '2026-03-14';
    private const TZ  = 'Asia/Tehran';

    /** @var array<string, mixed> */
    private array $fx = [];
    private $clock = null;

    protected function setUp(): void {
        parent::setUp();
        wp_set_current_user( 0 );
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        App::migrations()->migrate();
        $fixed = new \DateTimeImmutable( self::NOW, new \DateTimeZone( 'UTC' ) );
        VisitService::setTestNowUtc( $fixed );
        $this->clock = static fn (): \DateTimeImmutable => $fixed;
        add_filter( 'cpms_visit_now_utc', $this->clock );
    }

    protected function tearDown(): void {
        wp_set_current_user( 0 );
        ScopeContext::clear();
        App::resetScope();
        SystemClinicResolver::flush();
        Settings::flushCache();
        VisitService::setTestNowUtc( null );
        remove_filter( 'cpms_visit_now_utc', $this->clock );
        parent::tearDown();
    }

    // ================= doctors: who is limited =================

    /** @return array<string, array{0: string}> */
    public static function clinicalActors(): array {
        return [
            'doctor'         => [ 'doctor' ],
            'manager-doctor' => [ 'manager' ],
            'custom role'    => [ 'custom' ],
        ];
    }

    /** @dataProvider clinicalActors */
    public function testPatientListSearchAndDirectIdAreOwnOnly( string $kind ): void {
        $this->stage( $kind );
        $this->actAs( 'a' );

        foreach ( [ 'mine', 'booked', 'shared' ] as $p ) {
            self::assertSame( 200, $this->rest( 'GET', '/patients/' . $this->fx['p'][ $p ] )->get_status(), 'own patient ' . $p );
        }
        foreach ( [ 'theirs', 'unowned' ] as $p ) {
            self::assertSame( 404, $this->rest( 'GET', '/patients/' . $this->fx['p'][ $p ] )->get_status(), 'direct id of ' . $p );
        }

        $expected = [ $this->fx['p']['booked'], $this->fx['p']['mine'], $this->fx['p']['shared'] ];
        sort( $expected );
        $found = $this->data( $this->rest( 'POST', '/patients/search', [ 'q' => 'Zed' ] ) );
        self::assertSame( $expected, $this->ids( $found ), 'patient search' );

        $global = $this->data( $this->rest( 'POST', '/search', [ 'q' => 'Zed', 'type' => 'patient' ] ) );
        self::assertSame( $expected, $this->ids( $global['results']['patients'] ), 'global patient search' );
    }

    /** @dataProvider clinicalActors */
    public function testClinicalRecordOfAnotherDoctorIsRefused( string $kind ): void {
        $this->stage( $kind );
        $this->actAs( 'a' );
        $their = $this->fx['v']['theirs'];

        self::assertSame( 404, $this->rest( 'GET', '/visits/' . $their . '/record' )->get_status(), 'record' );
        self::assertSame( 404, $this->rest( 'GET', '/visits/' . $this->fx['v']['shared_b'] . '/record' )->get_status(), 'record of shared patient, other visit' );

        $own = $this->rest( 'GET', '/visits/' . $this->fx['v']['shared_a'] . '/record' );
        self::assertSame( 200, $own->get_status() );
        self::assertSame( [ $this->fx['v']['shared_a'] ], array_column( $this->data( $own )['past_visits'], 'id' ), 'past visits list' );

        $this->assertRefused( fn () => App::visitService()->getVisit( $this->fx['u']['a'], $their ), 'getVisit' );
        $this->assertRefused( fn () => App::visitService()->history( $this->fx['u']['a'], $their ), 'history' );
        $this->assertRefused( fn () => App::clinicalService()->prescriptionForPrint( $this->fx['u']['a'], $their ), 'print' );
    }

    /** @dataProvider clinicalActors */
    public function testClinicalWritesOnAnotherDoctorsVisitAreRefused( string $kind ): void {
        $this->stage( $kind );
        $this->actAs( 'a' );
        $svc   = App::clinicalService();
        $actor = $this->fx['u']['a'];

        foreach ( [ 'theirs', 'shared_b' ] as $key ) {
            $v = $this->fx['v'][ $key ];
            $this->assertRefused( fn () => $svc->addNote( $actor, $v, [ 'category' => 'history', 'content_text' => 'x' ] ), $key . ' note' );
            $this->assertRefused( fn () => $svc->addRecommendations( $actor, $v, [ 'items' => [ [ 'rec_type' => 'care', 'text' => 'x' ] ] ] ), $key . ' recommendation' );
            $this->assertRefused( fn () => $svc->addFollowUp( $actor, $v, [ 'is_needed' => true, 'interval_days' => 7, 'reason' => 'x' ] ), $key . ' follow-up' );
            $this->assertRefused( fn () => $svc->completeConsultation( $actor, $v ), $key . ' complete' );
        }
        $this->assertRefused( fn () => $svc->updateNote( $actor, $this->fx['note'], [ 'content_text' => 'changed', 'change_reason' => 'x' ] ), 'note update' );
        $this->assertRefused( fn () => App::visitService()->transition( $actor, $this->fx['v']['theirs'], 'complete', [] ), 'transition' );
        self::assertSame( 'in_consultation', $this->value( 'cpms_visits', 'status', $this->fx['v']['theirs'] ) );
        self::assertSame( 'kwx secret finding', $this->value( 'cpms_clinical_notes', 'content_text', $this->fx['note'] ) );
    }

    /** @dataProvider clinicalActors */
    public function testSearchDoesNotReturnAnotherDoctorsNotesOrPrescriptions( string $kind ): void {
        $this->stage( $kind );
        $this->actAs( 'a' );

        $hits = $this->data( $this->rest( 'POST', '/search', [ 'q' => 'kwx', 'type' => 'all' ] ) )['results'];
        self::assertSame( [], $hits['notes'], 'notes' );
        self::assertSame( [], $hits['prescriptions'], 'prescriptions' );
    }

    /** @dataProvider clinicalActors */
    public function testFilesOfAnotherDoctorsVisitAreRefused( string $kind ): void {
        $this->stage( $kind );
        $this->actAs( 'a' );
        $svc   = App::medicalFileService();
        $actor = $this->fx['u']['a'];

        $this->assertRefused( fn () => $svc->staffFiles( $actor, $this->fx['p']['theirs'] ), 'list of other patient' );
        $this->assertRefused( fn () => $svc->stream( $actor, $this->fx['f']['theirs'] ), 'download' );
        $this->assertRefused( fn () => $svc->stream( $actor, $this->fx['f']['shared_b'] ), 'download of shared patient, other visit' );
        $this->assertRefused( fn () => $svc->softDelete( $actor, $this->fx['f']['shared_b'] ), 'delete' );
        $this->assertRefused( fn () => $svc->upload( $actor, $this->tmpFile(), $this->fx['p']['theirs'] ), 'upload to other patient' );
        $this->assertRefused( fn () => $svc->upload( $actor, $this->tmpFile(), $this->fx['p']['shared'], $this->fx['v']['shared_b'] ), 'upload to other visit' );

        $listed = array_column( $svc->staffFiles( $actor, $this->fx['p']['shared'] ), 'id' );
        self::assertNotContains( $this->fx['f']['shared_b'], $listed );
        // Earlier behaviour, unchanged here: staffFiles() lists only doctor_private rows
        // to an actor who may see private files, and only patient_visible rows otherwise.
        if ( 'custom' === $kind ) {
            self::assertContains( $this->fx['f']['loose'], $listed, 'a file with no visit stays with the patient' );
        }
        self::assertNotEmpty( $svc->stream( $actor, $this->fx['f']['loose'] )['content'] );
    }

    /** @dataProvider clinicalActors */
    public function testQueueAndAppointmentsRefuseAnotherDoctorsId( string $kind ): void {
        $this->stage( $kind );
        $this->actAs( 'a' );
        $mine  = $this->fx['c']['a'];
        $other = $this->fx['c']['b'];

        $today = $this->rest( 'GET', '/doctor/today' );
        self::assertSame( 200, $today->get_status(), 'today' );
        self::assertSame( [ $mine ], array_values( array_unique( array_column( $this->data( $today )['queue'], 'clinician_id' ) ) ) );
        // /doctor/today takes no clinician argument: an extra one does not change the queue.
        $extra = $this->data( $this->rest( 'GET', '/doctor/today', [ 'clinician_id' => $other ] ) )['queue'];
        self::assertSame( [ $mine ], array_values( array_unique( array_column( $extra, 'clinician_id' ) ) ) );
        self::assertSame( 404, $this->rest( 'GET', '/queue', [ 'clinician_id' => $other ] )->get_status(), 'queue of other doctor' );

        self::assertSame( 404, $this->rest( 'GET', '/appointments', [ 'clinician_id' => $other, 'date' => self::DAY ] )->get_status(), 'appointments of other doctor' );
        self::assertSame( 200, $this->rest( 'GET', '/appointments', [ 'clinician_id' => $mine, 'date' => self::DAY ] )->get_status() );

        $booking = App::bookingService();
        $actor   = $this->fx['u']['a'];
        $this->assertRefused( fn () => $booking->createByStaff( $actor, $this->fx['p']['theirs'], $mine, self::DAY, '15:00', null ), 'book another patient' );
        $this->assertRefused( fn () => $booking->createByStaff( $actor, $this->fx['p']['mine'], $other, self::DAY, '15:00', null ), 'book another doctor' );
        $this->assertRefused( fn () => $booking->cancelByStaff( $actor, $this->fx['appt_b'], 'x' ), 'cancel' );
        $this->assertRefused( fn () => $booking->markNoShowByStaff( $actor, $this->fx['appt_b'], 'x' ), 'no-show' );
        $this->assertRefused( fn () => $booking->rescheduleByStaff( $actor, $this->fx['appt_b'], $mine, self::DAY, '16:00', 'own-patients-resched' ), 'reschedule' );
        self::assertSame( 'confirmed', $this->value( 'cpms_appointments', 'status', $this->fx['appt_b'] ) );
    }

    /** @dataProvider clinicalActors */
    public function testInvoicesOfAnotherDoctorsVisitAreRefused( string $kind ): void {
        $this->stage( $kind );
        $this->actAs( 'a' );
        $actor = $this->fx['u']['a'];
        $fin   = App::financeService();

        $this->assertRefused( fn () => $fin->findInvoiceForActor( $actor, $this->fx['invoice'] ), 'invoice' );
        $this->assertRefused( fn () => $fin->invoiceForVisit( $actor, $this->fx['v']['theirs'] ), 'invoice of visit' );
        $this->assertRefused( fn () => $fin->receipt( $actor, $this->fx['invoice'] ), 'receipt' );
        $summary = $fin->summary( $actor, self::DAY, self::DAY );
        self::assertSame( [], $summary['open_balances']['invoices'], 'open balances' );
        self::assertSame( 0, $summary['open_balances']['total'] );
        self::assertSame( [], $summary['payments'] );
        self::assertSame( 0, $summary['revenue']['total'] );
    }

    /** @dataProvider clinicalActors */
    public function testFinanceWritesAndPatientContactOfAnotherDoctorAreRefused( string $kind ): void {
        $this->stage( $kind );
        // Grant the finance write rights, so the refusal comes from the ownership check.
        $this->grant( $kind, 'invoice_create' );
        $this->grant( $kind, 'payment_create' );
        $this->actAs( 'a' );
        $actor = $this->fx['u']['a'];

        $pricing = App::visit_pricing_service();
        $this->assertRefused( fn () => $pricing->billing_for_visit( $actor, $this->fx['v']['theirs'] ), 'billing' );
        $this->assertNotFound( fn () => App::financeService()->issueInvoice( $actor, [ 'visit_id' => $this->fx['v']['shared_b'], 'items' => [ [ 'description' => 'x', 'unit_price' => 1 ] ] ] ), 'issue invoice' );
        $this->assertNotFound( fn () => App::financeService()->recordPayment( $actor, $this->fx['invoice'], [ 'amount' => 1, 'method' => 'cash' ], 'own-pay-1' ), 'payment' );
        self::assertSame( '0', (string) App::db()->fetchValue( 'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_payments' ) . ' WHERE invoice_id = %d', [ $this->fx['invoice'] ] ) );
        $this->assertRefused( fn () => App::visitService()->history( $actor, $this->fx['v']['theirs'] ), 'visit history' );
        $this->assertRefused( fn () => App::visitService()->getVisit( $actor, $this->fx['v']['theirs'] ), 'visit' );
    }

    /**
     * A custom clinical role without a clinician profile (an assistant) keeps the
     * earlier Clinic-wide access. The choice lives in DoctorPatientScope.
     */
    public function testAssistantWithoutClinicianProfileIsUnchanged(): void {
        $this->stage( 'custom' );
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . App::db()->table( 'cpms_clinicians' ) . ' SET wp_user_id = NULL WHERE id = %d', $this->fx['c']['a'] ) );
        $scope = App::doctor_patient_scope();

        self::assertNull( $scope->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
    }

    public function testLimitAppliesToDoctorsOnly(): void {
        $this->stage( 'doctor' );
        $scope = App::doctor_patient_scope();

        self::assertSame( $this->fx['c']['a'], $scope->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
        foreach ( [ 'secretary', 'plain' ] as $who ) {
            self::assertNull( $scope->clinician_limit( $this->fx['u'][ $who ], $this->fx['clinic'] ), $who );
        }
    }

    // ================= unchanged actors =================

    public function testSecretaryAndPlainManagerKeepClinicWideScope(): void {
        $this->stage( 'doctor' );
        foreach ( [ 'secretary', 'plain' ] as $who ) {
            $this->actAs( $who );
            foreach ( $this->fx['p'] as $name => $id ) {
                self::assertSame( 200, $this->rest( 'GET', '/patients/' . $id )->get_status(), $who . ' ' . $name );
            }
            self::assertCount( 5, $this->data( $this->rest( 'POST', '/patients/search', [ 'q' => 'Zed' ] ) ), $who );
        }
        $this->actAs( 'secretary' );
        $list = $this->data( $this->rest( 'GET', '/appointments', [ 'clinician_id' => $this->fx['c']['b'], 'date' => self::DAY ] ) );
        self::assertNotEmpty( $list );
        self::assertCount( 3, App::medicalFileService()->staffFiles( $this->fx['u']['secretary'], $this->fx['p']['shared'] ) );
        $queue = $this->data( $this->rest( 'GET', '/secretary/today' ) )['queue'];
        self::assertCount( 2, array_unique( array_column( $queue, 'clinician_id' ) ), 'secretary sees both queues' );
    }

    public function testClinicWithOneDoctorIsUnchanged(): void {
        $this->stage( 'doctor', false );
        $this->actAs( 'a' );

        foreach ( $this->fx['p'] as $name => $id ) {
            self::assertSame( 200, $this->rest( 'GET', '/patients/' . $id )->get_status(), $name );
        }
        self::assertCount( 4, $this->data( $this->rest( 'POST', '/patients/search', [ 'q' => 'Zed' ] ) ), 'includes the patient with no visit yet' );
    }

    public function testCsvExportOfManagerDoctorHoldsOwnPatientsOnly(): void {
        $this->stage( 'manager' );
        $this->actAs( 'a' );
        ob_start();
        $count = PatientCsvExportService::from_app()->stream();
        ob_end_clean();
        self::assertSame( 3, $count );

        $this->actAs( 'plain' );
        ob_start();
        $count = PatientCsvExportService::from_app()->stream();
        ob_end_clean();
        self::assertSame( 5, $count );
    }

    // ================= pricing writes (review N1) =================

    /** @return array<string, array{0: string}> */
    public static function pricingWriters(): array {
        return [
            'doctor with an inactive profile'   => [ 'inactive' ],
            'doctor with an unlinked profile'   => [ 'unlinked' ],
            'manager-doctor with invoice grant' => [ 'manager' ],
            'custom role without consult right' => [ 'custom' ],
        ];
    }

    /** @dataProvider pricingWriters */
    public function testPricingWritesOnAnotherDoctorsVisitAreRefused( string $case ): void {
        $kind = in_array( $case, [ 'manager', 'custom' ], true ) ? $case : 'doctor';
        $this->stage( $kind );
        $this->assignLocations();
        $visit  = $this->fx['v']['shared_b'];
        $charge = $this->insert( 'cpms_visit_charge_items', [ 'clinic_id' => $this->fx['clinic'], 'visit_id' => $visit, 'clinician_id' => $this->fx['c']['b'], 'description' => 'kept', 'unit_amount' => 10, 'quantity' => 1, 'total_amount' => 10, 'created_by_wp_user_id' => $this->fx['u']['b'], 'updated_by_wp_user_id' => $this->fx['u']['b'] ] );
        $this->grant( $kind, 'invoice_create' );
        if ( 'custom' === $case ) {
            $this->revoke( 'consult_complete' );
        }
        if ( 'inactive' === $case ) {
            $this->setProfile( 'a', [ 'is_active' => 0 ] );
        }
        if ( 'unlinked' === $case ) {
            $this->setProfile( 'a', [ 'wp_user_id' => null ] );
        }
        $before = $this->chargeState( $visit );
        $this->actAs( 'a' );
        $actor   = $this->fx['u']['a'];
        $pricing = App::visit_pricing_service();

        $this->assertNotFound( fn () => $pricing->set_visit_consultation_fee( $actor, $visit, 5 ), 'fee' );
        $this->assertNotFound( fn () => $pricing->add_charge( $actor, $visit, [ 'description' => 'x', 'amount' => 1 ] ), 'add' );
        $this->assertNotFound( fn () => $pricing->update_charge( $actor, $visit, $charge, [ 'amount' => 99 ] ), 'update' );
        $this->assertNotFound( fn () => $pricing->remove_charge( $actor, $visit, $charge ), 'remove' );
        self::assertSame( $before, $this->chargeState( $visit ) );
    }

    public function testPricingWriteOnOwnVisitStillWorksForManagerDoctor(): void {
        $this->stage( 'manager' );
        $this->assignLocations();
        $this->grant( 'manager', 'invoice_create' );
        $this->actAs( 'a' );

        App::visit_pricing_service()->add_charge( $this->fx['u']['a'], $this->fx['v']['mine'], [ 'description' => 'own', 'amount' => 3 ] );
        self::assertStringContainsString( 'own', $this->chargeState( $this->fx['v']['mine'] ) );
    }

    // ================= SMS log (review N2) =================

    public function testSmsLogOfManagerDoctorHoldsOwnPatientsOnly(): void {
        $this->stage( 'manager' );
        $mobiles = [];
        foreach ( [ 'mine', 'booked', 'theirs', 'unowned' ] as $name ) {
            $mobiles[ $name ] = $this->value( 'cpms_patients', 'mobile', $this->fx['p'][ $name ] );
        }
        foreach ( $mobiles + [ 'stranger' => '09120000001' ] as $name => $mobile ) {
            $this->sms( $mobile, 'sms-for-' . $name );
        }

        $this->actAs( 'a' );
        $log = $this->data( $this->rest( 'GET', '/sms/logs', [ 'per_page' => 50 ] ) );
        self::assertEqualsCanonicalizing( [ 'sms-for-mine', 'sms-for-booked' ], array_column( $log['items'], 'message' ) );
        self::assertSame( 2, $log['total'] );

        $this->actAs( 'plain' );
        self::assertSame( 5, $this->data( $this->rest( 'GET', '/sms/logs', [ 'per_page' => 50 ] ) )['total'] );
    }

    // ================= reports (review N3) =================

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function missingProfiles(): array {
        return [
            'inactive' => [ [ 'is_active' => 0 ] ],
            'unlinked' => [ [ 'wp_user_id' => null ] ],
        ];
    }

    /**
     * @dataProvider missingProfiles
     * @param array<string, mixed> $change
     */
    public function testReportsOfDoctorWithoutActiveProfileStayClosed( array $change ): void {
        $this->stage( 'doctor' );
        $this->setProfile( 'a', $change );
        $this->actAs( 'a' );

        self::assertSame( [ 'own', 0 ], App::reportService()->resolveScope( $this->fx['u']['a'] ) );
        foreach ( [ 'visits', 'appointments_today' ] as $type ) {
            $report = (string) wp_json_encode( App::reportService()->run( $this->fx['u']['a'], $type, self::DAY, self::DAY ) );
            self::assertStringNotContainsString( 'Theirs', $report, $type );
            self::assertStringNotContainsString( 'Shared', $report, $type );
        }
    }

    public function testReportsOfManagerDoctorAreOwnOnly(): void {
        $this->stage( 'manager' );
        $this->actAs( 'a' );
        $report = (string) wp_json_encode( App::reportService()->run( $this->fx['u']['a'], 'visits', self::DAY, self::DAY ) );

        self::assertStringContainsString( 'Mine', $report );
        self::assertStringNotContainsString( 'Theirs', $report );
    }

    // ================= profiles and Clinics (review N4, N5, N6) =================

    public function testDoctorWithInactiveProfileSeesNoPatient(): void {
        $this->stage( 'doctor' );
        $this->setProfile( 'a', [ 'is_active' => 0 ] );
        $this->actAs( 'a' );

        self::assertSame( 0, App::doctor_patient_scope()->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
        foreach ( $this->fx['p'] as $name => $id ) {
            self::assertSame( 404, $this->rest( 'GET', '/patients/' . $id )->get_status(), $name );
        }
    }

    public function testDeactivatedClinicalRoleIsNotAnAssistant(): void {
        $this->stage( 'custom' );
        $this->setProfile( 'a', [ 'is_active' => 0 ] );
        $this->actAs( 'a' );

        self::assertSame( 0, App::doctor_patient_scope()->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
        self::assertSame( 404, $this->rest( 'GET', '/patients/' . $this->fx['p']['theirs'] )->get_status() );
    }

    public function testManagerWhoIsADoctorElsewhereKeepsTheManagedClinic(): void {
        $this->stage( 'manager' );
        $org  = $this->insert( 'cpms_organizations', [ 'name' => 'Home', 'slug' => 'h' . bin2hex( random_bytes( 3 ) ), 'status' => 'active' ] );
        $home = $this->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Home Clinic', 'slug' => 'hc' . bin2hex( random_bytes( 3 ) ), 'timezone' => self::TZ ] );
        // The profile belongs to another Clinic and has no Location here.
        $this->setProfile( 'a', [ 'clinic_id' => $home ] );
        $this->actAs( 'a' );
        $scope = App::doctor_patient_scope();

        self::assertNull( $scope->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
        self::assertFalse( App::authorization_service()->is_practising_manager( $this->fx['u']['a'], $this->fx['clinic'] ) );
        self::assertSame( 200, $this->rest( 'GET', '/patients/' . $this->fx['p']['theirs'] )->get_status() );

        // With a Location of this Clinic the manager practises here.
        $this->assignLocations();
        App::resetScope();
        $this->actAs( 'a' );
        self::assertSame( $this->fx['c']['a'], $scope->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
        self::assertTrue( App::authorization_service()->is_practising_manager( $this->fx['u']['a'], $this->fx['clinic'] ) );
    }

    /** @return array<string, array{0: string}> */
    public static function patientRights(): array {
        return [
            'patient read' => [ 'patient_read' ],
            'visit read'   => [ 'visit_read' ],
            'file read'    => [ 'file_read' ],
            'file upload'  => [ 'file_upload' ],
        ];
    }

    /** @dataProvider patientRights */
    public function testCustomRoleWithAProfileAndOneRecordRightIsLimited( string $right ): void {
        $this->stage( 'custom' );
        global $wpdb;
        $wpdb->query( $wpdb->prepare( 'DELETE c FROM ' . App::db()->table( 'cpms_custom_role_capabilities' ) . ' c INNER JOIN ' . App::db()->table( 'cpms_custom_role_defs' ) . ' d ON d.id = c.role_def_id WHERE d.clinic_id = %d AND c.capability <> %s', $this->fx['clinic'], 'cpms_' . $right ) );
        $this->actAs( 'a' );

        self::assertSame( $this->fx['c']['a'], App::doctor_patient_scope()->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
    }

    public function testSecondClinicStaysClosedForDoctorAndAssistant(): void {
        $this->stage( 'custom' );
        $org     = $this->insert( 'cpms_organizations', [ 'name' => 'Two', 'slug' => 't' . bin2hex( random_bytes( 3 ) ), 'status' => 'active' ] );
        $other   = $this->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Other Clinic', 'slug' => 'oc' . bin2hex( random_bytes( 3 ) ), 'timezone' => self::TZ ] );
        $patient = $this->insert( 'cpms_patients', [ 'clinic_id' => $other, 'mrn' => 'X1', 'first_name' => 'Zed', 'last_name' => 'Elsewhere', 'mobile' => '09125550000', 'status' => 'active' ] );

        foreach ( [ 'doctor with a profile', 'assistant' ] as $who ) {
            if ( 'assistant' === $who ) {
                $this->setProfile( 'a', [ 'wp_user_id' => null ] );
            }
            $this->actAs( 'a' );
            self::assertSame( 404, $this->rest( 'GET', '/patients/' . $patient )->get_status(), $who );
            self::assertStringNotContainsString( 'Elsewhere', (string) wp_json_encode( $this->rest( 'POST', '/patients/search', [ 'q' => 'Zed' ] )->get_data() ), $who );
            $this->assertRefused( fn () => App::medicalFileService()->staffFiles( $this->fx['u']['a'], $patient ), $who . ' files' );
        }
    }

    public function testPastVisitsStayInTheClinicOfTheRecord(): void {
        $this->stage( 'doctor' );
        $org     = $this->insert( 'cpms_organizations', [ 'name' => 'Two', 'slug' => 't' . bin2hex( random_bytes( 3 ) ), 'status' => 'active' ] );
        $other   = $this->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Other Clinic', 'slug' => 'oc' . bin2hex( random_bytes( 3 ) ), 'timezone' => self::TZ ] );
        $foreign = $this->visit( $other, $this->fx['location'], $this->fx['c']['a'], $this->fx['p']['shared'], 'checked_out' );
        $this->actAs( 'a' );

        $past = array_column( $this->data( $this->rest( 'GET', '/visits/' . $this->fx['v']['shared_a'] . '/record' ) )['past_visits'], 'id' );
        self::assertNotContains( $foreign, $past );
    }

    // ================= owner decisions =================

    /** @return array<string, array{0: string}> */
    public static function cancelledStatuses(): array {
        return [
            'by patient' => [ 'cancelled_by_patient' ],
            'by staff'   => [ 'cancelled_by_staff' ],
        ];
    }

    /** @dataProvider cancelledStatuses */
    public function testCancelledAppointmentWithoutVisitDoesNotMakeAPatientOwn( string $status ): void {
        $this->stage( 'doctor' );
        global $wpdb;
        $appointment = $this->appointment( $this->fx['clinic'], $this->fx['location'], $this->fx['c']['a'], $this->fx['p']['unowned'], '13:00' );
        $wpdb->update( $wpdb->prefix . 'cpms_appointments', [ 'status' => $status ], [ 'id' => $appointment ] );
        $this->actAs( 'a' );

        self::assertSame( 404, $this->rest( 'GET', '/patients/' . $this->fx['p']['unowned'] )->get_status() );
        self::assertNotContains( $this->fx['p']['unowned'], $this->ids( $this->data( $this->rest( 'POST', '/patients/search', [ 'q' => 'Zed' ] ) ) ) );
    }

    public function testOneActiveDoctorSeesTheHistoryOfAFormerDoctor(): void {
        $this->stage( 'doctor' );
        $this->setProfile( 'b', [ 'is_active' => 0 ] );
        $this->actAs( 'a' );

        self::assertNull( App::doctor_patient_scope()->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
        self::assertSame( 200, $this->rest( 'GET', '/patients/' . $this->fx['p']['theirs'] )->get_status() );
        self::assertSame( 200, $this->rest( 'GET', '/visits/' . $this->fx['v']['theirs'] . '/record' )->get_status() );
        // The former doctor does not gain anything from being alone on the list.
        self::assertSame( 0, App::doctor_patient_scope()->clinician_limit( $this->fx['u']['b'], $this->fx['clinic'] ) );
    }

    public function testDoctorFromAnotherClinicWithALocationHereCountsAsActive(): void {
        $this->stage( 'doctor' );
        $org  = $this->insert( 'cpms_organizations', [ 'name' => 'Home', 'slug' => 'h' . bin2hex( random_bytes( 3 ) ), 'status' => 'active' ] );
        $home = $this->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Home Clinic', 'slug' => 'hc' . bin2hex( random_bytes( 3 ) ), 'timezone' => self::TZ ] );
        $this->setProfile( 'b', [ 'clinic_id' => $home ] );
        $this->assignLocations();

        self::assertSame( $this->fx['c']['a'], App::doctor_patient_scope()->clinician_limit( $this->fx['u']['a'], $this->fx['clinic'] ) );
    }

    // ================= small items (review N7, N8) =================

    public function testUnreadTotalLeavesOutThreadsAboutAnotherDoctorsPatient(): void {
        $this->stage( 'doctor' );
        $org    = (int) $this->value( 'cpms_clinics', 'organization_id', $this->fx['clinic'] );
        $thread = $this->insert( 'cpms_message_threads', [ 'clinic_id' => $this->fx['clinic'], 'organization_id' => $org, 'patient_id' => $this->fx['p']['theirs'], 'visit_id' => $this->fx['v']['theirs'], 'created_by_wp_user_id' => $this->fx['u']['secretary'] ] );
        foreach ( [ 'a' => 'doctor', 'secretary' => 'receptionist' ] as $who => $class ) {
            $this->insert( 'cpms_message_participants', [ 'thread_id' => $thread, 'wp_user_id' => $this->fx['u'][ $who ], 'staff_class' => $class ] );
        }
        $message = $this->insert( 'cpms_messages', [ 'clinic_id' => $this->fx['clinic'], 'thread_id' => $thread, 'sender_wp_user_id' => $this->fx['u']['secretary'], 'body' => 'hidden' ] );
        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'cpms_message_threads', [ 'last_message_id' => $message ], [ 'id' => $thread ] );
        $this->actAs( 'a' );

        $context = App::staff_messaging_service()->context( $this->fx['u']['a'] );
        self::assertSame( 0, $context['unread_total'] );
    }

    public function testDashboardCountOfTodayStaysInTheClinic(): void {
        $this->stage( 'manager' );
        global $wpdb;
        $wpdb->query( 'UPDATE ' . $wpdb->prefix . 'cpms_appointments SET slot_date = CURRENT_DATE' );
        $org   = $this->insert( 'cpms_organizations', [ 'name' => 'Two', 'slug' => 't' . bin2hex( random_bytes( 3 ) ), 'status' => 'active' ] );
        $other = $this->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Other Clinic', 'slug' => 'oc' . bin2hex( random_bytes( 3 ) ), 'timezone' => self::TZ ] );
        $foreign = $this->appointment( $other, $this->fx['location'], $this->fx['c']['b'], $this->fx['p']['theirs'], '15:00' );
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . $wpdb->prefix . 'cpms_appointments SET slot_date = CURRENT_DATE WHERE id = %d', $foreign ) );
        $count = new \ReflectionMethod( \ClinicCore\Admin\CpmsDashboard::class, 'today_appointments' );
        $count->setAccessible( true );

        $today = (string) $wpdb->get_var( 'SELECT CURRENT_DATE' );
        $mine  = (int) $this->fx['u']['a'];
        $plain = (int) $this->fx['u']['plain'];

        // Manager-doctor: own appointments of this Clinic (one booked for Dr A).
        $this->actAs( 'a' );
        self::assertSame( 1, $count->invoke( null, $mine, $this->fx['clinic'], $today ) );
        // Plain manager: the whole Clinic, without the other Clinic.
        $this->actAs( 'plain' );
        self::assertSame( 2, $count->invoke( null, $plain, $this->fx['clinic'], $today ) );
    }

    public function testManagerDoctorWithQueueGrantSeesOwnQueue(): void {
        $this->stage( 'manager' );
        $this->grant( 'manager', 'queue_read' );
        $this->actAs( 'a' );

        $queue = $this->data( $this->rest( 'GET', '/doctor/today' ) )['queue'];
        self::assertSame( [ $this->fx['c']['a'] ], array_values( array_unique( array_column( $queue, 'clinician_id' ) ) ) );
        self::assertSame( 404, $this->rest( 'GET', '/queue', [ 'clinician_id' => $this->fx['c']['b'] ] )->get_status() );
    }

    // ================= fixtures =================

    private function stage( string $kind, bool $second_doctor = true ): void {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $org = $this->insert( 'cpms_organizations', [ 'name' => 'Own', 'slug' => 'o' . bin2hex( random_bytes( 3 ) ), 'status' => 'active' ] );
        $clinic   = $this->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Own Clinic', 'slug' => 'c' . bin2hex( random_bytes( 3 ) ), 'timezone' => self::TZ ] );
        App::resetScope();
        $location = $this->insert( 'cpms_locations', [ 'clinic_id' => $clinic, 'name' => 'Main', 'slug' => 'l' . bin2hex( random_bytes( 3 ) ), 'timezone' => self::TZ, 'is_primary' => 1, 'is_active' => 1 ] );

        $role = [ 'doctor' => 'cpms_doctor', 'manager' => 'cpms_manager', 'custom' => 'own_assistant' ][ $kind ];
        if ( 'custom' === $kind ) {
            $def = $this->insert( 'cpms_custom_role_defs', [ 'clinic_id' => $clinic, 'role_key' => $role, 'status' => 'active', 'version' => 1 ] );
            foreach ( [ 'patient_read', 'patient_update', 'search', 'visit_read', 'queue_read', 'queue_call', 'consult_start', 'consult_complete', 'medical_read', 'note_create', 'note_update', 'rec_create', 'rx_read', 'rx_create', 'file_read', 'file_upload', 'appt_read', 'appt_create', 'appt_cancel', 'appt_reschedule', 'appt_no_show', 'invoice_read', 'finance_read' ] as $cap ) {
                $wpdb->insert( $wpdb->prefix . 'cpms_custom_role_capabilities', [ 'role_def_id' => $def, 'capability' => 'cpms_' . $cap, 'created_at' => $now ] );
                self::assertSame( '', $wpdb->last_error );
            }
        }

        $u = [ 'a' => $this->user( $role, $clinic ) ];
        $c = [ 'a' => $this->clinician( 'Dr A', $clinic, $u['a'] ) ];
        $u['secretary'] = $this->user( 'cpms_secretary', $clinic );
        $u['plain']     = $this->user( 'cpms_manager', $clinic );
        if ( $second_doctor ) {
            $u['b'] = $this->user( 'cpms_doctor', $clinic );
            $c['b'] = $this->clinician( 'Dr B', $clinic, $u['b'] );
        }

        $p = [];
        foreach ( $second_doctor ? [ 'mine', 'booked', 'shared', 'theirs', 'unowned' ] : [ 'mine', 'booked', 'shared', 'unowned' ] as $name ) {
            $p[ $name ] = $this->insert( 'cpms_patients', [ 'clinic_id' => $clinic, 'mrn' => 'M' . bin2hex( random_bytes( 4 ) ), 'first_name' => 'Zed', 'last_name' => ucfirst( $name ), 'mobile' => '0912' . random_int( 1000000, 9999999 ), 'status' => 'active' ] );
        }

        $v       = [];
        $v['mine']     = $this->visit( $clinic, $location, $c['a'], $p['mine'], 'waiting' );
        $v['shared_a'] = $this->visit( $clinic, $location, $c['a'], $p['shared'], 'checked_out' );
        $this->appointment( $clinic, $location, $c['a'], $p['booked'], '09:00' );
        $this->fx = [ 'clinic' => $clinic, 'location' => $location, 'u' => $u, 'c' => $c, 'p' => $p, 'v' => $v ];
        if ( ! $second_doctor ) {
            return;
        }

        $v['theirs']   = $this->visit( $clinic, $location, $c['b'], $p['theirs'], 'in_consultation' );
        $v['shared_b'] = $this->visit( $clinic, $location, $c['b'], $p['shared'], 'in_consultation' );
        $appt_b        = $this->appointment( $clinic, $location, $c['b'], $p['theirs'], '11:00' );

        // Records are written by their own doctor through the services.
        $this->fx['v'] = $v;
        $this->actAs( 'b' );
        $svc  = App::clinicalService();
        $note = $svc->addNote( $u['b'], $v['theirs'], [ 'category' => 'chief_complaint', 'content_text' => 'kwx secret finding' ] );
        $svc->addNote( $u['b'], $v['shared_b'], [ 'category' => 'history', 'content_text' => 'kwx shared finding' ] );
        $svc->createPrescription( $u['b'], $v['shared_b'], [ 'items' => [ [ 'generic_name' => 'kwxdrug', 'form' => 'tablet', 'dose' => '1', 'frequency' => '1', 'route' => 'oral' ] ] ] );
        $files = App::medicalFileService();
        $f     = [
            'theirs'   => (int) $files->upload( $u['b'], $this->tmpFile(), $p['theirs'], $v['theirs'] )['id'],
            'shared_b' => (int) $files->upload( $u['b'], $this->tmpFile(), $p['shared'], $v['shared_b'] )['id'],
            'loose'    => (int) $files->upload( $u['b'], $this->tmpFile(), $p['shared'] )['id'],
        ];
        // The file on doctor A's own visit is uploaded by doctor A.
        $this->actAs( 'a' );
        $files->upload( $u['a'], $this->tmpFile(), $p['shared'], $v['shared_a'] );
        $this->actAs( 'b' );
        $invoice = $this->insert( 'cpms_invoices', [ 'clinic_id' => $clinic, 'invoice_number' => 'I' . bin2hex( random_bytes( 3 ) ), 'patient_id' => $p['theirs'], 'visit_id' => $v['theirs'], 'status' => 'open', 'total' => 100, 'subtotal' => 100, 'balance' => 100, 'issued_by_wp_user_id' => $u['secretary'] ] );

        wp_set_current_user( 0 );
        ScopeContext::clear();
        App::resetScope();
        $this->fx += [ 'clinic' => $clinic, 'note' => (int) $note['id'], 'f' => $f, 'appt_b' => $appt_b, 'invoice' => $invoice ];
    }

    private function grant( string $kind, string $cap ): void {
        global $wpdb;
        if ( 'custom' === $kind ) {
            $def = (int) App::db()->fetchValue( 'SELECT id FROM ' . App::db()->table( 'cpms_custom_role_defs' ) . ' WHERE clinic_id = %d', [ $this->fx['clinic'] ] );
            $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . App::db()->table( 'cpms_custom_role_capabilities' ) . ' (role_def_id, capability, created_at) VALUES (%d, %s, %s)', $def, 'cpms_' . $cap, App::db()->nowUtcSql() ) );
        } else {
            $membership = (int) App::db()->fetchValue( 'SELECT id FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d AND wp_user_id = %d', [ $this->fx['clinic'], $this->fx['u']['a'] ] );
            $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . App::db()->table( 'cpms_membership_capabilities' ) . " (membership_id, capability, effect, created_at) VALUES (%d, %s, 'grant', %s)", $membership, 'cpms_' . $cap, App::db()->nowUtcSql() ) );
        }
        self::assertSame( '', $wpdb->last_error );
    }

    private function revoke( string $cap ): void {
        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'cpms_custom_role_capabilities', [ 'capability' => 'cpms_' . $cap ] );
        self::assertSame( '', $wpdb->last_error );
    }

    /** @param array<string, mixed> $change */
    private function setProfile( string $who, array $change ): void {
        global $wpdb;
        $wpdb->update( $wpdb->prefix . 'cpms_clinicians', $change, [ 'id' => $this->fx['c'][ $who ] ] );
        self::assertSame( '', $wpdb->last_error );
    }

    private function assignLocations(): void {
        foreach ( $this->fx['c'] as $clinician ) {
            $this->insert( 'cpms_clinician_locations', [ 'clinician_id' => $clinician, 'location_id' => $this->fx['location'] ] );
        }
    }

    private function sms( string $mobile, string $message ): void {
        $this->insert( 'cpms_sms_messages', [ 'clinic_id' => $this->fx['clinic'], 'event' => 'manual', 'recipient' => $mobile, 'message' => $message, 'status' => 'SENT' ] );
    }

    private function chargeState( int $visit ): string {
        return (string) wp_json_encode(
            [
                App::db()->fetchAll( 'SELECT description, unit_amount, quantity, removed_at FROM ' . App::db()->table( 'cpms_visit_charge_items' ) . ' WHERE visit_id = %d ORDER BY id', [ $visit ] ),
                App::db()->fetchAll( 'SELECT * FROM ' . App::db()->table( 'cpms_visit_consultation_fees' ) . ' WHERE visit_id = %d', [ $visit ] ),
            ]
        );
    }

    private function assertNotFound( callable $action, string $label ): void {
        ScopeContext::set( ClinicScope::forClinic( $this->fx['clinic'] ) );
        try {
            $action();
        } catch ( \Throwable $e ) {
            $status = property_exists( $e, 'httpStatus' ) ? (int) $e->httpStatus : 0;
            self::assertSame( 404, $status, $label . ': ' . get_class( $e ) . ' ' . $e->getMessage() );
            return;
        }
        self::fail( $label . ' was not refused' );
    }

    private function visit( int $clinic, int $location, int $clinician, int $patient, string $status ): int {
        return $this->insert( 'cpms_visits', [ 'clinic_id' => $clinic, 'location_id' => $location, 'clinician_id' => $clinician, 'patient_id' => $patient, 'source' => 'walk_in', 'status' => $status, 'visit_date' => self::DAY, 'check_in_at' => self::NOW, 'waiting_since' => self::NOW, 'active' => 'checked_out' === $status ? 0 : 1 ] );
    }

    private function appointment( int $clinic, int $location, int $clinician, int $patient, string $time ): int {
        $slot = $this->insert( 'cpms_schedule_slots', [ 'clinic_id' => $clinic, 'location_id' => $location, 'clinician_id' => $clinician, 'slot_date' => self::DAY, 'slot_time' => $time . ':00', 'duration_min' => 20, 'booked_count' => 1 ] );

        return $this->insert( 'cpms_appointments', [ 'clinic_id' => $clinic, 'location_id' => $location, 'clinician_id' => $clinician, 'patient_id' => $patient, 'slot_date' => self::DAY, 'slot_time' => $time . ':00', 'slot_id' => $slot, 'duration_min' => 20, 'status' => 'confirmed', 'source' => 'staff', 'reference_code' => 'R' . bin2hex( random_bytes( 4 ) ), 'created_by_wp_user_id' => 1 ] );
    }

    /** @param array<string, mixed> $row */
    private function insert( string $table, array $row ): int {
        global $wpdb;
        $now     = App::db()->nowUtcSql();
        $columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . $wpdb->prefix . $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        foreach ( [ 'created_at', 'updated_at' ] as $stamp ) {
            if ( in_array( $stamp, $columns, true ) ) {
                $row[ $stamp ] = $now;
            }
        }
        $wpdb->insert( $wpdb->prefix . $table, array_intersect_key( $row, array_flip( $columns ) ) );
        self::assertSame( '', $wpdb->last_error, $table );

        return (int) $wpdb->insert_id;
    }

    private function value( string $table, string $column, int $id ): string {
        return (string) App::db()->fetchValue( 'SELECT ' . $column . ' FROM ' . App::db()->table( $table ) . ' WHERE id = %d', [ $id ] );
    }

    private function user( string $membership_role, int $clinic ): int {
        $login = 'own_' . bin2hex( random_bytes( 4 ) );
        $id    = (int) wp_create_user( $login, 'pass-not-used-123', $login . '@test.local' );
        get_userdata( $id )->set_role( 'subscriber' );
        cpms_test_seed_membership( $id, $clinic, $membership_role );

        return $id;
    }

    private function clinician( string $name, int $clinic, int $user ): int {
        return $this->insert( 'cpms_clinicians', [ 'clinic_id' => $clinic, 'full_name' => $name, 'wp_user_id' => $user, 'is_active' => 1 ] );
    }

    /** @return array<string, mixed> */
    private function tmpFile(): array {
        $path = (string) tempnam( sys_get_temp_dir(), 'own' );
        file_put_contents( $path, "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n" );

        return [ 'name' => 'a.pdf', 'tmp_name' => $path, 'size' => (int) filesize( $path ), 'error' => UPLOAD_ERR_OK ];
    }

    private function actAs( string $who ): void {
        wp_set_current_user( $this->fx['u'][ $who ] );
        App::resetScope();
        ScopeContext::set( ClinicScope::forClinic( $this->fx['clinic'] ) );
    }

    /** @param array<string, mixed> $params */
    private function rest( string $method, string $route, array $params = [] ): WP_REST_Response {
        $r = new WP_REST_Request( $method, '/clinic/v1' . $route );
        foreach ( $params as $k => $val ) {
            $r->set_param( $k, $val );
        }
        $r->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        $r->set_header( 'X-CPMS-Clinic-Id', (string) $this->fx['clinic'] );
        $r->set_header( 'X-CPMS-Location-Id', (string) $this->fx['location'] );
        $response = rest_do_request( $r );
        ScopeContext::set( ClinicScope::forClinic( $this->fx['clinic'] ) );

        return $response;
    }

    private function data( WP_REST_Response $response ): array {
        $body = $response->get_data();
        self::assertSame( 200, $response->get_status(), (string) wp_json_encode( $body ) );

        return isset( $body['data'] ) && is_array( $body['data'] ) ? $body['data'] : (array) $body;
    }

    /** @return list<int> */
    private function ids( array $rows ): array {
        $ids = array_map( static fn ( array $r ): int => (int) $r['id'], array_values( $rows ) );
        sort( $ids );

        return $ids;
    }

    private function assertRefused( callable $action, string $label ): void {
        ScopeContext::set( ClinicScope::forClinic( $this->fx['clinic'] ) );
        try {
            $action();
        } catch ( \Throwable $e ) {
            $status = property_exists( $e, 'httpStatus' ) ? (int) $e->httpStatus : 0;
            self::assertContains( $status, [ 403, 404 ], $label . ': ' . get_class( $e ) . ' ' . $e->getMessage() );
            return;
        }
        self::fail( $label . ' was not refused' );
    }
}
