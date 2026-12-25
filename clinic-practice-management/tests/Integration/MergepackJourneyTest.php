<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsDashboard;
use ClinicCore\Admin\CpmsSetupWizard;
use ClinicCore\Admin\DoctorDashboardPage;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use ClinicCore\Frontend\StaffPortalShell;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Merging packs 1–4 (INSTALLER3-MERGEPACK-1): the four packages are tested as
 * one story on one Clinic — a doctor claims the practice, links their own
 * clinician row to the same account, enters the week, opens the doctor panel
 * with that one account, and still sees the manager dashboard.
 *
 * Pack 2 = first-practice claim, pack 4 = «این پزشک خودم هستم» and the week,
 * pack 11 = a manager who practises, pack 14 = the manager dashboard.
 */
final class MergepackJourneyTest extends WP_UnitTestCase {

    protected function setUp(): void {
        parent::setUp();
        wp_set_current_user( 0 );
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        App::migrations()->migrate();
    }

    protected function tearDown(): void {
        $_GET  = array();
        $_POST = array();
        ScopeContext::clear();
        App::resetScope();
        Settings::flushCache();
        wp_set_current_user( 0 );
        parent::tearDown();
    }

    private function weekShift( int $clinician_id, int $location_id, int $day, string $start, string $end ): array {
        return array(
            'clinician_id'             => $clinician_id,
            'location_id'              => $location_id,
            'day_of_week'              => $day,
            'start_time'               => $start,
            'end_time'                 => $end,
            'appointment_duration_min' => 20,
            'slot_capacity'            => 1,
        );
    }

    public function testOneAccountRunsThePracticeAsDoctorAndKeepsTheManagerDashboard(): void {
        $doctor = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $doctor );

        // 1. Pack 2: the first practice is claimed by this one account.
        $claim = App::first_practice_setup_service()->claim( $doctor, 1, 'مطب یک‌نفره', '021-55550000', 'تهران' );
        self::assertSame( 1, (int) $claim['clinic_id'], 'the practice is claimed' );
        App::resetScope();
        $settings  = App::settings();
        $clinic_id = (int) $settings->clinicId();

        // 2. Pack 2 shape: a clinician row exists with no login yet.
        $clinician_id = App::clinicianRepository()->create( $clinic_id, array( 'full_name' => 'دکتر مدیر مطب' ) );
        self::assertGreaterThan( 0, $clinician_id );
        $member_rows_before = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d',
            array( $clinic_id )
        );

        // 3. Pack 4: «این پزشک خودم هستم» links that row to this account.
        $error = CpmsSetupWizard::save_doctor_account(
            $settings,
            array(
                'clinician_id'        => $clinician_id,
                'wizard_doctor_action' => 'self',
            ),
            $doctor
        );
        self::assertSame( '', $error, 'the self link is accepted' );
        $row = App::clinicianRepository()->find( $clinician_id );
        self::assertSame( $doctor, (int) $row['wp_user_id'], 'the same clinician row now carries the account' );
        self::assertSame(
            1,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinicians' ) . ' WHERE clinic_id = %d',
                array( $clinic_id )
            ),
            'no duplicate clinician row'
        );
        self::assertSame( array( 'administrator' ), array_values( get_userdata( $doctor )->roles ), 'the account keeps its WordPress role' );
        self::assertSame(
            $member_rows_before,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d',
                array( $clinic_id )
            ),
            'no membership is written by the link'
        );

        // 4. Pack 4: the week is entered for that doctor and place.
        $locations = App::location_repository()->listForClinic( $clinic_id );
        self::assertNotEmpty( $locations );
        $location_id = (int) $locations[0]['id'];
        $error       = CpmsSetupWizard::save_schedules(
            $settings,
            array(
                'shifts' => array(
                    $this->weekShift( $clinician_id, $location_id, 0, '09:00', '12:00' ),
                    $this->weekShift( $clinician_id, $location_id, 2, '16:00', '20:00' ),
                ),
            ),
            $doctor
        );
        self::assertSame( '', $error, 'the week is accepted' );
        self::assertSame(
            2,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_schedule' ) . ' WHERE clinician_id = %d',
                array( $clinician_id )
            ),
            'both shifts are stored for the linked doctor'
        );

        // 5. Pack 11: the one account is a practising manager in this Clinic.
        ScopeContext::set( ClinicScope::forClinic( $clinic_id ) );
        self::assertTrue( App::authorization_service()->is_practising_manager( $doctor, $clinic_id ), 'manager + linked clinician profile' );
        foreach ( StaffPortalShell::DOCTOR_MODULE_CAPS as $cap ) {
            self::assertTrue(
                App::authorization_service()->can( $doctor, $clinic_id, $cap ),
                'the doctor module needs ' . $cap
            );
        }

        // 6. Pack 11: the doctor panel opens with that same account.
        wp_set_current_user( $doctor );
        ob_start();
        try {
            DoctorDashboardPage::render();
        } finally {
            $panel = (string) ob_get_clean();
        }
        self::assertStringContainsString( 'cpms-doctor', $panel, 'the doctor panel renders for the manager-clinician' );

        // 7. Pack 14: the same account still sees the manager dashboard.
        $_GET['clinic_id'] = (string) $clinic_id;
        ob_start();
        try {
            CpmsDashboard::render();
        } finally {
            $dashboard = (string) ob_get_clean();
        }
        self::assertStringContainsString( 'cd-board', $dashboard, 'the manager board is still this account’s landing view' );
        self::assertStringContainsString( 'پیشخوان مطب', $dashboard );
        self::assertStringContainsString( 'ورود به پنل پزشک', $dashboard, 'the board offers the doctor panel the same account can open' );
        self::assertSame( 'cpms_manager', (string) App::membership_service()->active_membership_for( $clinic_id, $doctor )['role_key'], 'the membership stays a manager membership' );
    }

    public function testAPlainManagerWithoutALinkedProfileStillMissesTheDoctorPanel(): void {
        $plain = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $plain );
        App::first_practice_setup_service()->claim( $plain, 1, 'مطب دو', null, null );
        App::resetScope();
        $clinic_id = (int) App::scope()->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ScopeContext public property

        App::clinicianRepository()->create( $clinic_id, array( 'full_name' => 'دکتر دیگر' ) );

        self::assertFalse( App::authorization_service()->is_practising_manager( $plain, $clinic_id ), 'no linked profile, no doctor preset' );
        ScopeContext::set( ClinicScope::forClinic( $clinic_id ) );
        wp_set_current_user( $plain );
        $this->expectException( \WPDieException::class );
        DoctorDashboardPage::render();
    }
}
