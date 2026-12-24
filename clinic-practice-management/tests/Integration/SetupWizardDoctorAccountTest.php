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
 * Pack 4 of the setup wizard (INSTALLER3-WIZ-4), part A: the login account of a
 * doctor who is already registered without one.
 *
 * Two server-side paths are covered: «این پزشک خودم هستم» takes the acting
 * user id on the server and only links the existing clinician row, and «ساخت
 * حساب ورود» creates a cpms_doctor account through the same account path the
 * doctors page uses and links that same row. Neither path adds a clinician row,
 * a second submit changes nothing, a refusal writes nothing, and the generated
 * password is shown to the creator alone.
 */
final class SetupWizardDoctorAccountTest extends WP_UnitTestCase {

    private int $clinic_id = 0;
    private int $manager_id = 0;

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

    private function renderStep( string $step, int $user_id = 0 ): string {
        if ( $user_id > 0 ) {
            wp_set_current_user( $user_id );
            try {
                App::replaceExplicitScope( App::scope() );
            } catch ( \Throwable ) {
                // scope already explicit for this actor
            }
        }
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

    private function authorize( string $role = RolesAndCapabilities::ROLE_MANAGER ): int {
        $id = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $id );
        $clinic_id = 0;
        try {
            $clinic_id = (int) App::scope()->clinicId;
        } catch ( \Throwable ) {
            $clinic_id = 0;
        }
        if ( $clinic_id > 0 ) {
            cpms_test_seed_membership( $id, $clinic_id, $role );
        }
        try {
            App::replaceExplicitScope( App::scope() );
        } catch ( \Throwable ) {
            // scope already explicit for this actor
        }
        $this->clinic_id = $clinic_id;
        $this->manager_id = $id;

        return $id;
    }

    /** A registered doctor without a login, exactly as pack 2 leaves the row. */
    private function seedDoctorWithoutLogin( string $name = 'دکتر سارا نمونه' ): int {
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

    private function clinicianRow( int $id ): array {
        $row = App::clinicianRepository()->findForClinic( $id, $this->clinic_id );
        self::assertIsArray( $row, 'the clinician row must stay readable' );

        return $row;
    }

    private function clinicianCount(): int {
        return count( App::clinicianRepository()->listAll( $this->clinic_id, true ) );
    }

    private function membershipRole( int $user_id ): string {
        $membership = App::membership_service()->membership_for( $this->clinic_id, $user_id );
        self::assertIsArray( $membership );

        return (string) ( $membership['role_key'] ?? '' );
    }

    private function userByLogin( string $login ): ?\WP_User {
        $user = get_user_by( 'login', $login );

        return $user instanceof \WP_User ? $user : null;
    }

    // ------------------------------------------------------------------
    // «این پزشک خودم هستم»
    // ------------------------------------------------------------------

    public function testSelfLinkTakesTheActingUserOnTheServerAndOnlyLinksTheRow(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $before  = $this->clinicianCount();
        $role    = (string) get_userdata( $manager )->roles[0];
        $mrole   = $this->membershipRole( $manager );

        $error = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'self',
                'clinician_id'         => $doctor,
                // A forged user id must not win over the authenticated actor.
                'user_id'              => 999999,
            ],
            $manager
        );
        self::assertSame( '', $error, 'the self link succeeds' );

        $row = $this->clinicianRow( $doctor );
        self::assertSame( $manager, (int) $row['wp_user_id'], 'the linked user is the acting manager' );
        self::assertSame( $before, $this->clinicianCount(), 'no second clinician row is created' );
        self::assertSame( $role, (string) get_userdata( $manager )->roles[0], 'the WordPress role is untouched' );
        self::assertSame( $mrole, $this->membershipRole( $manager ), 'the membership role is untouched' );
    }

    public function testSecondSelfSubmitChangesNothing(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();

        $post = [
            'wizard_doctor_action' => 'self',
            'clinician_id'         => $doctor,
        ];
        self::assertSame( '', CpmsSetupWizard::save_doctor_account( App::settings(), $post, $manager ) );
        $first = $this->clinicianRow( $doctor );

        self::assertSame( '', CpmsSetupWizard::save_doctor_account( App::settings(), $post, $manager ), 'the repeat is accepted as a no-op' );
        $second = $this->clinicianRow( $doctor );

        self::assertSame( (int) $first['wp_user_id'], (int) $second['wp_user_id'] );
        self::assertSame( (string) $first['updated_at'], (string) $second['updated_at'], 'a repeat writes no row change' );
        self::assertSame( 1, $this->clinicianCount() );
    }

    public function testSelfLinkRefusesARowThatBelongsToSomeoneElse(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $other   = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        cpms_test_seed_membership( $other, $this->clinic_id, RolesAndCapabilities::ROLE_DOCTOR );
        App::clinicianRepository()->updateForClinic( $doctor, $this->clinic_id, [ 'wp_user_id' => $other ], true );

        $error = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'self',
                'clinician_id'         => $doctor,
            ],
            $manager
        );

        self::assertNotSame( '', $error, 'another account already owns this doctor row' );
        self::assertSame( $other, (int) $this->clinicianRow( $doctor )['wp_user_id'], 'the existing link is kept' );
    }

    // ------------------------------------------------------------------
    // «ساخت حساب ورود»
    // ------------------------------------------------------------------

    public function testAccountCreateLinksTheSameRowAndShowsThePasswordToTheCreator(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $before  = $this->clinicianCount();
        $login   = 'wiz4_doc_' . bin2hex( random_bytes( 3 ) );
        $email   = $login . '@example.test';

        $error = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action'   => 'account',
                'clinician_id'           => $doctor,
                'account_username'       => $login,
                'account_display_name'   => 'دکتر سارا نمونه',
                'account_email'          => $email,
            ],
            $manager
        );
        self::assertSame( '', $error, 'the account is created' );

        $user = $this->userByLogin( $login );
        self::assertInstanceOf( \WP_User::class, $user );
        self::assertSame( RolesAndCapabilities::ROLE_DOCTOR, $this->membershipRole( (int) $user->ID ), 'the membership role is cpms_doctor' );

        $row = $this->clinicianRow( $doctor );
        self::assertSame( (int) $user->ID, (int) $row['wp_user_id'], 'the account is linked to that clinician row' );
        self::assertSame( $before, $this->clinicianCount(), 'no second clinician row is created' );

        $html = $this->renderStep( 'doctors', $manager );
        self::assertStringContainsString( 'رمز یک‌بارهٔ حساب', $html, 'the creator sees the one-time password notice' );

        $other_manager = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        cpms_test_seed_membership( $other_manager, $this->clinic_id, RolesAndCapabilities::ROLE_MANAGER );
        $other_html = $this->renderStep( 'doctors', $other_manager );
        self::assertStringNotContainsString( 'رمز یک‌بارهٔ حساب', $other_html, 'another manager does not see the password notice' );
    }

    public function testSecondAccountSubmitCreatesNoSecondAccount(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $login   = 'wiz4_doc2_' . bin2hex( random_bytes( 3 ) );

        $post = [
            'wizard_doctor_action' => 'account',
            'clinician_id'         => $doctor,
            'account_username'     => $login,
            'account_display_name' => 'دکتر سارا نمونه',
            'account_email'        => $login . '@example.test',
        ];
        self::assertSame( '', CpmsSetupWizard::save_doctor_account( App::settings(), $post, $manager ) );
        $link = (int) $this->clinicianRow( $doctor )['wp_user_id'];
        self::assertGreaterThan( 0, $link );

        $post['account_username'] = $login . '_b';
        $post['account_email']    = $login . '_b@example.test';
        $error                    = CpmsSetupWizard::save_doctor_account( App::settings(), $post, $manager );

        self::assertNotSame( '', $error, 'a second account request for a linked doctor is refused' );
        self::assertSame( $link, (int) $this->clinicianRow( $doctor )['wp_user_id'], 'the first link stays' );
        self::assertNull( $this->userByLogin( $post['account_username'] ), 'no second account is created' );
        self::assertSame( 1, $this->clinicianCount() );
    }

    public function testTakenUsernameIsRefusedBeforeAnyWrite(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $login   = 'wiz4_taken_' . bin2hex( random_bytes( 3 ) );
        self::factory()->user->create( [ 'user_login' => $login, 'user_email' => $login . '@example.test' ] );

        $error = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'account',
                'clinician_id'         => $doctor,
                'account_username'     => $login,
                'account_display_name' => 'دکتر سارا نمونه',
                'account_email'        => 'other-' . $login . '@example.test',
            ],
            $manager
        );

        self::assertNotSame( '', $error, 'a taken username is refused' );
        self::assertSame( 0, (int) $this->clinicianRow( $doctor )['wp_user_id'], 'nothing is linked' );
    }

    public function testTakenEmailIsRefusedBeforeAnyWrite(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $login   = 'wiz4_mail_' . bin2hex( random_bytes( 3 ) );
        $email   = $login . '@example.test';
        self::factory()->user->create( [ 'user_login' => $login . '_owner', 'user_email' => $email ] );

        $error = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'account',
                'clinician_id'         => $doctor,
                'account_username'     => $login,
                'account_display_name' => 'دکتر سارا نمونه',
                'account_email'        => $email,
            ],
            $manager
        );

        self::assertNotSame( '', $error, 'a taken email is refused' );
        self::assertNull( $this->userByLogin( $login ), 'no account is created' );
        self::assertSame( 0, (int) $this->clinicianRow( $doctor )['wp_user_id'] );
    }

    public function testInvalidEmailIsRefusedAndABlankDisplayNameFallsBackToTheDoctorName(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $login   = 'wiz4_bad_' . bin2hex( random_bytes( 3 ) );

        $bad_email = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'account',
                'clinician_id'         => $doctor,
                'account_username'     => $login,
                'account_display_name' => 'دکتر سارا نمونه',
                'account_email'        => 'not-an-email',
            ],
            $manager
        );
        self::assertNotSame( '', $bad_email );
        self::assertNull( $this->userByLogin( $login ), 'an invalid email creates no account' );
        self::assertSame( 0, (int) $this->clinicianRow( $doctor )['wp_user_id'], 'an invalid email links nothing' );

        $no_name = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'account',
                'clinician_id'         => $doctor,
                'account_username'     => $login,
                'account_display_name' => '   ',
                'account_email'        => $login . '@example.test',
            ],
            $manager
        );
        self::assertSame( '', $no_name, 'a blank display name falls back to the registered doctor name' );

        $user = $this->userByLogin( $login );
        self::assertInstanceOf( \WP_User::class, $user );
        self::assertSame( 'دکتر سارا نمونه', (string) $user->display_name, 'the doctor name is used as the display name' );
        self::assertSame( (int) $user->ID, (int) $this->clinicianRow( $doctor )['wp_user_id'] );
    }

    public function testNoConfigurationRightIsRefusedForBothActions(): void {
        $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $secretary = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        cpms_test_seed_membership( $secretary, $this->clinic_id, RolesAndCapabilities::ROLE_SECRETARY );

        $self = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'self',
                'clinician_id'         => $doctor,
            ],
            $secretary
        );
        self::assertNotSame( '', $self, 'a membership without cpms_config is refused' );

        $account = CpmsSetupWizard::save_doctor_account(
            App::settings(),
            [
                'wizard_doctor_action' => 'account',
                'clinician_id'         => $doctor,
                'account_username'     => 'wiz4_sec_' . bin2hex( random_bytes( 3 ) ),
                'account_display_name' => 'دکتر سارا نمونه',
                'account_email'        => 'wiz4-sec-' . bin2hex( random_bytes( 3 ) ) . '@example.test',
            ],
            $secretary
        );
        self::assertNotSame( '', $account );

        self::assertSame( 0, (int) $this->clinicianRow( $doctor )['wp_user_id'], 'nothing is linked' );
    }

    public function testTheDoctorsStepOffersBothActionsOnAnUnlinkedRow(): void {
        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();

        $html = $this->renderStep( 'doctors', $manager );

        self::assertStringContainsString( 'این پزشک خودم هستم', $html );
        self::assertStringContainsString( 'ساخت حساب ورود', $html );
        self::assertStringContainsString( 'name="clinician_id" value="' . $doctor . '"', $html );
    }

    public function testAnAuditFailureLeavesNoAccountAndNoLink(): void {
        global $wpdb;

        $manager = $this->authorize();
        $doctor  = $this->seedDoctorWithoutLogin();
        $login   = 'wiz4_rb_' . bin2hex( random_bytes( 3 ) );
        $users   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->users );

        $suppression = (bool) $wpdb->suppress_errors( true );
        $fault       = static function ( $query ) {
            $sql = (string) $query;
            if ( preg_match( '/\A\s*INSERT\s+INTO\s+(\S+)/i', $sql, $m ) === 1
                && str_contains( $m[1], 'cpms_audit_logs' ) ) {
                return 'INSERT INTO ' . $m[1] . ' (`cpms_fault_injection_no_such_column`) VALUES (1)';
            }

            return $query;
        };
        add_filter( 'query', $fault, 5 );

        try {
            $error = CpmsSetupWizard::save_doctor_account(
                App::settings(),
                [
                    'wizard_doctor_action' => 'account',
                    'clinician_id'         => $doctor,
                    'account_username'     => $login,
                    'account_display_name' => 'دکتر سارا نمونه',
                    'account_email'        => $login . '@example.test',
                ],
                $manager
            );
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $suppression );
        }

        self::assertNotSame( '', $error, 'the failed audit is reported as a refusal' );
        self::assertNull( $this->userByLogin( $login ), 'the provisioned WordPress account is rolled back' );
        self::assertSame( $users, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->users ), 'no account survives the rollback' );
        self::assertSame( 0, (int) $this->clinicianRow( $doctor )['wp_user_id'], 'no link survives the rollback' );
    }
}
