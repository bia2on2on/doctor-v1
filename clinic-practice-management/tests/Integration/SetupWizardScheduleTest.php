<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Pack 4 of the setup wizard (INSTALLER3-WIZ-4), part B: the weekly schedule is
 * entered inside the wizard, per doctor and Location, with the visit duration
 * and the slot capacity. A week is saved in one transaction, so a refused shift
 * leaves no half week, and the saved shifts come back on reload.
 */
final class SetupWizardScheduleTest extends WP_UnitTestCase {

    private int $clinic_id = 0;
    private int $manager_id = 0;
    private int $location_id = 0;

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
        $previous     = $_GET;
        $_GET['step'] = $step;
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
        $clinic_id = 0;
        try {
            $clinic_id = (int) App::scope()->clinicId;
        } catch ( \Throwable ) {
            $clinic_id = 0;
        }
        if ( $clinic_id > 0 ) {
            cpms_test_seed_membership( $id, $clinic_id, RolesAndCapabilities::ROLE_MANAGER );
        }
        try {
            App::replaceExplicitScope( App::scope() );
        } catch ( \Throwable ) {
            // scope already explicit for this actor
        }
        $this->clinic_id = $clinic_id;
        $this->manager_id = $id;
        $locations = App::location_repository()->listForClinic( $clinic_id );
        $this->location_id = (int) ( $locations[0]['id'] ?? 0 );

        return $id;
    }

    private function seedDoctor( string $name = 'دکتر سارا نمونه' ): int {
        return App::clinicianRepository()->create(
            $this->clinic_id,
            [
                'full_name'  => $name,
                'specialty'  => 'قلب و عروق',
                'wp_user_id' => null,
                'is_active'  => 1,
            ]
        );
    }

    private function shiftCount(): int {
        global $wpdb;

        return (int) $wpdb->get_var(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_schedule' ) . ' WHERE clinic_id = ' . (int) $this->clinic_id
        );
    }

    /** @return list<array<string, mixed>> */
    private function shiftRows(): array {
        global $wpdb;
        $rows = $wpdb->get_results(
            'SELECT * FROM ' . App::db()->table( 'cpms_schedule' ) . ' WHERE clinic_id = ' . (int) $this->clinic_id . ' ORDER BY id',
            ARRAY_A
        );

        return is_array( $rows ) ? $rows : [];
    }

    private function shift( array $overrides = [] ): array {
        return array_merge(
            [
                'clinician_id'             => 0,
                'location_id'              => $this->location_id,
                'day_of_week'              => 0,
                'start_time'               => '08:00',
                'end_time'                 => '12:00',
                'appointment_duration_min' => 20,
                'slot_capacity'            => 1,
            ],
            $overrides
        );
    }

    // ------------------------------------------------------------------
    // Render
    // ------------------------------------------------------------------

    public function testTheSchedulesStepAsksDoctorPlaceDayDurationAndCapacity(): void {
        $this->authorize();
        $doctor = $this->seedDoctor();

        $html = $this->renderStep( 'schedules' );

        foreach ( [ 'شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه' ] as $day ) {
            self::assertStringContainsString( $day, $html, 'the day list is the plain Persian week' );
        }
        self::assertStringContainsString( 'name="shifts[0][clinician_id]"', $html );
        self::assertStringContainsString( 'name="shifts[0][location_id]"', $html );
        self::assertStringContainsString( 'name="shifts[0][day_of_week]"', $html );
        self::assertStringContainsString( 'name="shifts[0][start_time]"', $html );
        self::assertStringContainsString( 'name="shifts[0][appointment_duration_min]"', $html );
        self::assertStringContainsString( 'name="shifts[0][slot_capacity]"', $html );
        self::assertStringContainsString( 'value="20"', $html, 'the duration default is 20 minutes' );
        self::assertStringContainsString( 'value="1"', $html, 'the capacity default is one patient' );
        self::assertStringContainsString( 'دکتر سارا نمونه', $html, 'the registered doctor is offered' );
    }

    // ------------------------------------------------------------------
    // Save
    // ------------------------------------------------------------------

    public function testAWholeWeekIsSavedWithDurationAndCapacity(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [
                'shifts' => [
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 0, 'start_time' => '08:00', 'end_time' => '12:00' ] ),
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 2, 'start_time' => '16:00', 'end_time' => '20:00', 'appointment_duration_min' => 15, 'slot_capacity' => 3 ] ),
                ],
            ],
            $manager
        );
        self::assertSame( '', $error, 'the week is accepted' );

        $rows = $this->shiftRows();
        self::assertCount( 2, $rows );
        self::assertSame( 0, (int) $rows[0]['day_of_week'] );
        self::assertSame( '08:00:00', substr( (string) $rows[0]['start_time'], 0, 8 ) );
        self::assertSame( 20, (int) $rows[0]['appointment_duration_min'] );
        self::assertSame( 1, (int) $rows[0]['slot_capacity'] );
        self::assertSame( 2, (int) $rows[1]['day_of_week'] );
        self::assertSame( 15, (int) $rows[1]['appointment_duration_min'] );
        self::assertSame( 3, (int) $rows[1]['slot_capacity'] );
        self::assertSame( $this->location_id, (int) $rows[0]['location_id'] );
    }

    public function testTwoShiftsOnOneDayAreBothSaved(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [
                'shifts' => [
                    $this->shift( [ 'clinician_id' => $doctor, 'start_time' => '08:00', 'end_time' => '10:00' ] ),
                    $this->shift( [ 'clinician_id' => $doctor, 'start_time' => '11:00', 'end_time' => '13:00' ] ),
                ],
            ],
            $manager
        );

        self::assertSame( '', $error );
        self::assertCount( 2, $this->shiftRows(), 'several shifts per day are kept' );
    }

    public function testTheDefaultsApplyWhenDurationAndCapacityAreOmitted(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $shift = $this->shift( [ 'clinician_id' => $doctor ] );
        unset( $shift['appointment_duration_min'], $shift['slot_capacity'] );

        $error = CpmsSetupWizard::save_schedules( App::settings(), [ 'shifts' => [ $shift ] ], $manager );

        self::assertSame( '', $error );
        $rows = $this->shiftRows();
        self::assertCount( 1, $rows );
        self::assertSame( 20, (int) $rows[0]['appointment_duration_min'] );
        self::assertSame( 1, (int) $rows[0]['slot_capacity'] );
    }

    public function testTheSavedShiftsComeBackOnReload(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        self::assertSame(
            '',
            CpmsSetupWizard::save_schedules(
                App::settings(),
                [ 'shifts' => [ $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 4, 'start_time' => '09:30', 'end_time' => '13:30' ] ) ] ],
                $manager
            )
        );

        $html = $this->renderStep( 'schedules' );

        self::assertStringContainsString( '09:30', $html, 'the saved start time is shown again' );
        self::assertStringContainsString( '13:30', $html );
        self::assertStringContainsString( 'چهارشنبه', $html );
    }

    // ------------------------------------------------------------------
    // Refusals
    // ------------------------------------------------------------------

    public function testADurationOutsideTheAllowedRangeIsRefusedAndSavesNothing(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [
                'shifts' => [
                    $this->shift( [ 'clinician_id' => $doctor, 'start_time' => '08:00', 'end_time' => '10:00' ] ),
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 1, 'start_time' => '08:00', 'end_time' => '10:00', 'appointment_duration_min' => 300 ] ),
                ],
            ],
            $manager
        );

        self::assertNotSame( '', $error, 'a duration outside 5..240 is refused' );
        self::assertSame( 0, $this->shiftCount(), 'the refused week leaves no half week' );
    }

    public function testACapacityOutsideTheAllowedRangeIsRefusedAndSavesNothing(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [
                'shifts' => [
                    $this->shift( [ 'clinician_id' => $doctor ] ),
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 1, 'slot_capacity' => 0 ] ),
                ],
            ],
            $manager
        );

        self::assertNotSame( '', $error );
        self::assertSame( 0, $this->shiftCount() );
    }

    public function testAnOverlappingShiftIsRefusedAndTheRestOfTheWeekIsRolledBack(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [
                'shifts' => [
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 0, 'start_time' => '08:00', 'end_time' => '12:00' ] ),
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 3, 'start_time' => '08:00', 'end_time' => '12:00' ] ),
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 0, 'start_time' => '10:00', 'end_time' => '14:00' ] ),
                ],
            ],
            $manager
        );

        self::assertNotSame( '', $error, 'an overlap is refused' );
        self::assertSame( 0, $this->shiftCount(), 'the shifts before the refused one are rolled back too' );
    }

    public function testABadDayOrAnEndBeforeStartIsRefused(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $bad_day = CpmsSetupWizard::save_schedules(
            App::settings(),
            [ 'shifts' => [ $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 9 ] ) ] ],
            $manager
        );
        self::assertNotSame( '', $bad_day );

        $bad_time = CpmsSetupWizard::save_schedules(
            App::settings(),
            [ 'shifts' => [ $this->shift( [ 'clinician_id' => $doctor, 'start_time' => '12:00', 'end_time' => '09:00' ] ) ] ],
            $manager
        );
        self::assertNotSame( '', $bad_time );
        self::assertSame( 0, $this->shiftCount() );
    }

    public function testAClinicianOfAnotherClinicIsRefused(): void {
        $manager  = $this->authorize();
        $other    = (int) App::db()->fetchValue( 'SELECT MIN(id) FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id <> %d', [ $this->clinic_id ] );

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [ 'shifts' => [ $this->shift( [ 'clinician_id' => $other > 0 ? $other : 999999 ] ) ] ],
            $manager
        );

        self::assertNotSame( '', $error );
        self::assertSame( 0, $this->shiftCount() );
    }

    public function testNoConfigurationRightIsRefused(): void {
        $this->authorize();
        $doctor    = $this->seedDoctor();
        $secretary = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        cpms_test_seed_membership( $secretary, $this->clinic_id, RolesAndCapabilities::ROLE_SECRETARY );

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [ 'shifts' => [ $this->shift( [ 'clinician_id' => $doctor ] ) ] ],
            $secretary
        );

        self::assertNotSame( '', $error );
        self::assertSame( 0, $this->shiftCount() );
    }

    /**
     * The real form sends six rows, each with a doctor, a place and a day
     * already chosen by its <select> elements. Only the rows a manager typed a
     * time into are shifts; this is the browser shape of the submit.
     */
    public function testUntouchedFormRowsWithSelectsAndNoTimesAreSkipped(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $rows = [];
        for ( $i = 0; $i < 6; $i++ ) {
            $rows[ $i ] = [
                'clinician_id'             => $doctor,
                'location_id'              => $this->location_id,
                'day_of_week'              => 0,
                'start_time'               => '',
                'end_time'                 => '',
                'appointment_duration_min' => 20,
                'slot_capacity'            => 1,
            ];
        }
        $rows[0]['start_time'] = '09:00';
        $rows[0]['end_time']   = '12:00';

        $error = CpmsSetupWizard::save_schedules( App::settings(), [ 'shifts' => $rows ], $manager );

        self::assertSame( '', $error, 'the five untouched rows are not shifts' );
        self::assertSame( 1, $this->shiftCount() );
    }

    public function testARowWithOnlyOneOfTheTwoTimesIsRefused(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctor();

        $error = CpmsSetupWizard::save_schedules(
            App::settings(),
            [
                'shifts' => [
                    $this->shift( [ 'clinician_id' => $doctor, 'start_time' => '09:00', 'end_time' => '10:00' ] ),
                    $this->shift( [ 'clinician_id' => $doctor, 'day_of_week' => 1, 'start_time' => '11:00', 'end_time' => '' ] ),
                ],
            ],
            $manager
        );

        self::assertNotSame( '', $error );
        self::assertStringContainsString( 'شیفت ۲', $error );
        self::assertSame( 0, $this->shiftCount(), 'nothing is saved when one row is half filled' );
    }

    public function testAnEmptySubmitIsRefused(): void {
        $manager = $this->authorize();

        $error = CpmsSetupWizard::save_schedules( App::settings(), [ 'shifts' => [] ], $manager );

        self::assertNotSame( '', $error, 'the step asks for at least one shift' );
        self::assertSame( 0, $this->shiftCount() );
    }
}
