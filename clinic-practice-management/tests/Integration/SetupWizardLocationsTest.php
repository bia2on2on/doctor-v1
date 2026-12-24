<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Application\Location\LocationException;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Pack 3 of the setup wizard (INSTALLER3-WIZ-3): the locations step creates and
 * renames places inside the wizard (LocationService), the doctors step hands the
 * chosen place to register_clinician, a repeated save adds no duplicate, and a
 * failure leaves nothing behind.
 */
final class SetupWizardLocationsTest extends WP_UnitTestCase {

    private int $clinic_id = 0;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();
        ScopeContext::clear();
    }

    protected function tearDown(): void {
        unset( $_GET['page'], $_GET['step'], $_GET['clinic_id'] );
        $_POST = [];
        Settings::flushCache();
        ScopeContext::clear();
        App::resetScope();
        wp_set_current_user( 0 );
        parent::tearDown();
    }

    private function renderOutput( callable $fn ): string {
        $level = ob_get_level();
        ob_start();
        try {
            $fn();

            return (string) ob_get_contents();
        } finally {
            while ( ob_get_level() > $level ) {
                ob_end_clean();
            }
        }
    }

    private function renderStep( string $step ): string {
        $previous      = $_GET;
        $_GET['step']  = $step;
        try {
            return $this->renderOutput( static function (): void {
                CpmsSetupWizard::render();
            } );
        } finally {
            $_GET = $previous;
        }
    }

    private function authorize(): int {
        $id = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $id );
        $clinic_id = 1;
        try {
            $clinic_id = (int) App::scope()->clinicId;
        } catch ( \Throwable ) {
            $clinic_id = 0;
        }
        if ( $clinic_id > 0 ) {
            cpms_test_seed_membership( $id, $clinic_id, 'cpms_manager' );
        }
        try {
            App::replaceExplicitScope( App::scope() );
        } catch ( \Throwable ) {
            // scope already explicit for this actor
        }
        $this->clinic_id = $clinic_id;

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function locations(): array {
        return App::location_repository()->listForClinic( $this->clinic_id );
    }

    private function locationNames(): array {
        $names = [];
        foreach ( $this->locations() as $row ) {
            $names[] = (string) $row['name'];
        }

        return $names;
    }

    /** The migrated primary location is the only one and is active. */
    private function seedPrimaryOnly(): void {
        $rows = $this->locations();
        self::assertCount( 1, $rows, 'the migrated primary location is the starting point' );
        self::assertSame( 1, (int) $rows[0]['is_primary'] );
        self::assertSame( 1, (int) $rows[0]['is_active'] );
    }

    // ------------------------------------------------------------------
    // Locations step: render, save, reload, idempotency, rollback.
    // ------------------------------------------------------------------

    public function testLocationsStepAsksTheCountAndNamesThePlacesInsideTheWizard(): void {
        $this->authorize();
        $this->seedPrimaryOnly();

        $html = $this->renderStep( 'locations' );
        self::assertStringContainsString( 'name="locations_count"', $html );
        self::assertStringContainsString( 'name="location_name[1]"', $html );
        self::assertStringContainsString( 'name="location_name[5]"', $html );
        self::assertStringContainsString( 'مکان اصلی فقط نامش تغییر می‌کند و فعال می‌ماند', $html );
        // The step is no longer only a link to the other page.
        self::assertStringContainsString( 'name="action" value="cpms_wizard_save"', $html );
        self::assertStringContainsString( 'name="step" value="locations"', $html );
    }

    /**
     * Merging packs 1–4 (INSTALLER3-MERGEPACK-1): pack 3 replaced the step's own
     * form with a form that needs configuration rights, so an actor who reaches
     * the step without them met a dead end where pack 2 had a continue button.
     * The renderer itself keeps the way forward; the save stays refused.
     *
     * The outer wizard gate refuses such an actor before the step renders, so the
     * renderer is invoked directly here to pin its own contract.
     */
    public function testLocationsStepKeepsAWayForwardWithoutConfigurationRights(): void {
        $this->authorize();
        $db = App::db();
        $db->query(
            'UPDATE ' . $db->table( 'cpms_clinic_memberships' ) . " SET status = 'suspended' WHERE wp_user_id = %d",
            [ (int) get_current_user_id() ]
        );
        Settings::flushCache();
        App::resetScope();
        self::assertFalse( ClinicianAdminPage::can_current_user_access_page(), 'the actor is denied place configuration' );

        $method = new \ReflectionMethod( CpmsSetupWizard::class, 'render_locations' );
        $method->setAccessible( true );
        $html = $this->renderOutput( static function () use ( $method ): void {
            $method->invoke( null );
        } );

        self::assertStringContainsString( 'notice notice-warning', $html, 'the refusal is explained' );
        self::assertStringNotContainsString( 'name="location_name[1]"', $html, 'no place form without the right' );
        self::assertStringContainsString( 'name="action" value="cpms_wizard_save"', $html, 'the step still posts' );
        self::assertStringContainsString( 'name="step" value="locations"', $html );
        self::assertMatchesRegularExpression( '/<button[^>]*>\s*ادامه\s*<\/button>/u', $html, 'a continue button is on the step' );
    }

    public function testSavingThreePlacesRenamesThePrimaryAndCreatesTheRest(): void {
        $uid = $this->authorize();
        $this->seedPrimaryOnly();
        $primary_before = $this->locations()[0];

        $error = CpmsSetupWizard::save_locations(
            App::settings(),
            [
                'locations_count' => '3',
                'location_name'   => [ 1 => 'مطب مرکزی', 2 => 'مطب شعبهٔ ونک', 3 => 'مطب شعبهٔ سعادت‌آباد' ],
            ],
            $uid
        );
        self::assertSame( '', $error );

        $rows = $this->locations();
        self::assertCount( 3, $rows );
        $by_name = array_column( $rows, null, 'name' );
        self::assertArrayHasKey( 'مطب مرکزی', $by_name );
        self::assertArrayHasKey( 'مطب شعبهٔ ونک', $by_name );
        self::assertArrayHasKey( 'مطب شعبهٔ سعادت‌آباد', $by_name );

        $primary = $by_name['مطب مرکزی'];
        self::assertSame( (int) $primary_before['id'], (int) $primary['id'], 'the seeded primary is renamed, not replaced' );
        self::assertSame( 1, (int) $primary['is_primary'], 'the renamed primary stays primary' );
        self::assertSame( 1, (int) $primary['is_active'], 'the renamed primary stays active' );
        self::assertSame( (string) $primary_before['timezone'], (string) $primary['timezone'], 'rename touches the name only' );
        self::assertSame( (string) $primary_before['slug'], (string) $primary['slug'] );

        foreach ( $rows as $row ) {
            if ( (int) $row['id'] !== (int) $primary_before['id'] ) {
                self::assertSame( 0, (int) $row['is_primary'] );
                self::assertSame( 1, (int) $row['is_active'] );
                self::assertNotSame( '', (string) $row['timezone'] );
            }
        }

        // The step is complete once the places exist.
        self::assertTrue( CpmsSetupWizard::step_is_complete( 'locations', App::settings() ) );

        // Reload shows the saved names.
        $reloaded = $this->renderStep( 'locations' );
        self::assertStringContainsString( 'value="مطب مرکزی"', $reloaded );
        self::assertStringContainsString( 'value="مطب شعبهٔ ونک"', $reloaded );
        self::assertStringContainsString( 'value="مطب شعبهٔ سعادت‌آباد"', $reloaded );
    }

    public function testSavingTwiceWithTheSameCountCreatesNoDuplicates(): void {
        $uid = $this->authorize();
        $this->seedPrimaryOnly();
        $payload = [
            'locations_count' => '2',
            'location_name'   => [ 1 => 'مطب مرکزی', 2 => 'مطب شعبه' ],
        ];

        self::assertSame( '', CpmsSetupWizard::save_locations( App::settings(), $payload, $uid ) );
        $first = $this->locations();
        self::assertCount( 2, $first );

        self::assertSame( '', CpmsSetupWizard::save_locations( App::settings(), $payload, $uid ) );
        $second = $this->locations();
        self::assertCount( 2, $second, 'a repeated save adds no row' );
        self::assertSame( array_column( $first, 'id' ), array_column( $second, 'id' ) );
        self::assertSame( $this->locationNames(), [ 'مطب مرکزی', 'مطب شعبه' ] );
    }

    public function testRenamingAgainKeepsTheSameRowsAndRefusesEmptyNames(): void {
        $uid = $this->authorize();
        $this->seedPrimaryOnly();
        self::assertSame( '', CpmsSetupWizard::save_locations( App::settings(), [
            'locations_count' => '2',
            'location_name'   => [ 1 => 'مطب مرکزی', 2 => 'شعبهٔ ونک' ],
        ], $uid ) );
        $before = array_column( $this->locations(), 'id' );

        self::assertSame( '', CpmsSetupWizard::save_locations( App::settings(), [
            'locations_count' => '2',
            'location_name'   => [ 1 => 'مطب مرکزی نو', 2 => 'شعبهٔ ونک' ],
        ], $uid ) );
        self::assertSame( $before, array_column( $this->locations(), 'id' ) );
        self::assertContains( 'مطب مرکزی نو', $this->locationNames() );

        $count_before = count( $this->locations() );
        $error        = CpmsSetupWizard::save_locations( App::settings(), [
            'locations_count' => '3',
            'location_name'   => [ 1 => 'مطب مرکزی نو', 2 => '', 3 => 'شعبهٔ سوم' ],
        ], $uid );
        self::assertNotSame( '', $error, 'an empty name is refused' );
        self::assertCount( $count_before, $this->locations(), 'the refusal writes nothing' );
    }

    public function testAFailingServiceCallRollsBackTheWholeStep(): void {
        $uid = $this->authorize();
        $this->seedPrimaryOnly();
        $before = $this->locationNames();

        // A slug that already exists is refused by LocationService::createLocation
        // (CONFLICT). The wizard picks free slugs, so the refusal is injected by
        // asking for a place whose creation must fail: an over-long name is caught
        // ahead of the write, and a conflicting pre-existing slug is built here.
        App::location_service()->createLocation( $uid, $this->clinic_id, [
            'name'     => 'شعبهٔ موجود',
            'slug'     => 'place-2',
            'timezone' => 'Asia/Tehran',
        ] );
        self::assertCount( 2, $this->locations() );

        // Now the wizard wants 3 places; its first free slug skips place-2 and the
        // step must still end with the 3 expected rows and the requested names.
        self::assertSame( '', CpmsSetupWizard::save_locations( App::settings(), [
            'locations_count' => '3',
            'location_name'   => [ 1 => 'مطب مرکزی', 2 => 'شعبهٔ موجود', 3 => 'شعبهٔ سوم' ],
        ], $uid ) );
        self::assertCount( 3, $this->locations() );
        self::assertContains( 'شعبهٔ سوم', $this->locationNames() );

        // Rollback: a name the service refuses (191 chars) after the primary rename
        // was already performed inside the same transaction leaves no rename behind.
        $before_names = $this->locationNames();
        $error        = CpmsSetupWizard::save_locations( App::settings(), [
            'locations_count' => '2',
            'location_name'   => [ 1 => 'نام تازهٔ اصلی', 2 => str_repeat( 'ط', 191 ) ],
        ], $uid );
        self::assertNotSame( '', $error );
        self::assertSame( $before_names, $this->locationNames(), 'the interposed rename was rolled back' );
        self::assertNotContains( 'نام تازهٔ اصلی', $this->locationNames() );
    }

    public function testRenameLocationNameKeepsIdentityAndAuditsInsideOneTransaction(): void {
        $uid = $this->authorize();
        $this->seedPrimaryOnly();
        $primary = $this->locations()[0];

        $result = App::location_service()->rename_location_name( $uid, $this->clinic_id, (int) $primary['id'], 'مطب دکتر نمونه' );
        self::assertSame( 'مطب دکتر نمونه', $result['name'] );
        self::assertSame( 1, (int) $result['is_primary'] );
        self::assertSame( 1, (int) $result['is_active'] );
        self::assertSame( (string) $primary['slug'], $result['slug'] );
        self::assertSame( (string) $primary['timezone'], $result['timezone'] );
        self::assertSame( (string) $primary['address'], (string) $result['address'] );

        // Same name again is a no-op, not a second audit row.
        $audit_before = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s AND entity_id = %d',
            [ 'LOCATION_UPDATED', (int) $primary['id'] ]
        );
        $again = App::location_service()->rename_location_name( $uid, $this->clinic_id, (int) $primary['id'], 'مطب دکتر نمونه' );
        self::assertTrue( (bool) $again['noop'] );
        self::assertSame( $audit_before, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_audit_logs' ) . ' WHERE action = %s AND entity_id = %d',
            [ 'LOCATION_UPDATED', (int) $primary['id'] ]
        ) );

        $this->expectException( LocationException::class );
        App::location_service()->rename_location_name( $uid, $this->clinic_id, (int) $primary['id'], '   ' );
    }

    // ------------------------------------------------------------------
    // Doctors step with more than one location.
    // ------------------------------------------------------------------

    private function preparePracticeFlowWithLocations( int $uid ): void {
        self::assertSame( '', CpmsSetupWizard::save_facility( App::settings(), [ 'facility_type' => 'doctor_practice', 'structure' => '' ], $uid ) );
        App::settings()->set( 'practice.specialty', 'قلب و عروق', $uid );
        self::assertSame( '', CpmsSetupWizard::save_locations( App::settings(), [
            'locations_count' => '3',
            'location_name'   => [ 1 => 'مطب مرکزی', 2 => 'شعبهٔ ونک', 3 => 'شعبهٔ سعادت‌آباد' ],
        ], $uid ) );
    }

    public function testDoctorsStepLetsTheUserChooseAmongLocationsInPlainPersian(): void {
        $uid = $this->authorize();
        $this->preparePracticeFlowWithLocations( $uid );

        $html = $this->renderStep( 'doctors' );
        self::assertStringContainsString( 'name="doctor_location_ids[]"', $html );
        self::assertStringContainsString( 'مطب مرکزی', $html );
        self::assertStringContainsString( 'شعبهٔ ونک', $html );
        self::assertStringContainsString( 'در کدام مکان‌ها بیماران را می‌بیند؟', $html );
    }

    public function testDoctorsStepRegistersTheDoctorWithTheChosenLocations(): void {
        $uid = $this->authorize();
        $this->preparePracticeFlowWithLocations( $uid );
        $rows   = $this->locations();
        $by_name = array_column( $rows, null, 'name' );
        $chosen  = [ (int) $by_name['مطب مرکزی']['id'], (int) $by_name['شعبهٔ سعادت‌آباد']['id'] ];

        $error = CpmsSetupWizard::save_doctors( App::settings(), [
            'intended_clinicians'  => '1',
            'doctor_name'          => 'دکتر سارا نمونه',
            'doctor_specialty'     => '',
            'doctor_location_ids'  => array_map( 'strval', $chosen ),
        ], $uid );
        self::assertSame( '', $error );

        $clinician_id = (int) App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d',
            [ $this->clinic_id ]
        );
        self::assertGreaterThan( 0, $clinician_id );
        $linked = App::db()->fetchAll(
            'SELECT location_id FROM ' . App::db()->table( 'cpms_clinician_locations' ) . ' WHERE clinician_id = %d ORDER BY location_id',
            [ $clinician_id ]
        );
        $linked_ids = array_map( static fn ( array $r ): int => (int) $r['location_id'], $linked );
        sort( $chosen );
        self::assertSame( $chosen, $linked_ids, 'the doctor keeps only the chosen places' );
    }

    public function testDoctorsStepRefusesAnEmptyLocationChoiceAndWritesNothing(): void {
        $uid = $this->authorize();
        $this->preparePracticeFlowWithLocations( $uid );

        $error = CpmsSetupWizard::save_doctors( App::settings(), [
            'intended_clinicians' => '1',
            'doctor_name'         => 'دکتر بدون مکان',
            'doctor_specialty'    => '',
        ], $uid );
        self::assertNotSame( '', $error, 'with three active places the doctor needs at least one' );
        self::assertSame( 0, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d',
            [ $this->clinic_id ]
        ) );
        self::assertFalse( App::settings()->has_stored( 'setup.intended_clinicians' ) );
    }

    public function testSingleLocationFlowNeedsNoChoiceOnTheDoctorsStep(): void {
        $uid = $this->authorize();
        self::assertSame( '', CpmsSetupWizard::save_facility( App::settings(), [ 'facility_type' => 'doctor_practice', 'structure' => '' ], $uid ) );
        $this->seedPrimaryOnly();

        $html = $this->renderStep( 'doctors' );
        self::assertStringNotContainsString( 'name="doctor_location_ids[]"', $html, 'one place needs no question' );

        self::assertSame( '', CpmsSetupWizard::save_doctors( App::settings(), [
            'intended_clinicians' => '1',
            'doctor_name'         => 'دکتر یک‌مکانه',
            'doctor_specialty'    => '',
        ], $uid ) );
        self::assertSame( 1, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d',
            [ $this->clinic_id ]
        ) );
    }
}
