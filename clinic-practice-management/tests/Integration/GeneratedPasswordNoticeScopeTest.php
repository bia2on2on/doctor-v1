<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicianAdminPage;
use ClinicCore\Admin\StaffManagementPage;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

/**
 * Pack 4 of the setup wizard (INSTALLER3-WIZ-4), point A4: the one-time password
 * notice that a manager reads after creating an account.
 *
 * The reader inferred that the notice is a site-wide transient, so another
 * manager who opens the page first would read the plain password. This class
 * measures that on both pages that use the notice and then pins the fix: the
 * message stays for the manager who created the account, and another manager
 * (same Clinic, same right) sees nothing.
 */
final class GeneratedPasswordNoticeScopeTest extends WP_UnitTestCase {

    private const CLINIC_NOTICE = 'cpms_clinic_notice';
    private const STAFF_NOTICE  = 'cpms_staff_notice';

    private int $clinic_id = 0;
    private int $creator_id = 0;
    private int $other_manager_id = 0;
    private int $location_id = 0;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();

        $this->clinic_id = (int) App::db()->fetchValue( 'SELECT id FROM ' . App::db()->table( 'cpms_clinics' ) . ' ORDER BY id ASC LIMIT 1' );
        self::assertGreaterThan( 0, $this->clinic_id, 'fixture: seeded Clinic' );

        $this->creator_id = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        cpms_test_seed_membership( $this->creator_id, $this->clinic_id, 'cpms_manager' );

        $this->other_manager_id = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        cpms_test_seed_membership( $this->other_manager_id, $this->clinic_id, 'cpms_manager' );

        $locations = App::location_repository()->listForClinic( $this->clinic_id );
        $this->location_id = (int) ( $locations[0]['id'] ?? 0 );
        self::assertGreaterThan( 0, $this->location_id, 'fixture: primary Location' );

        $_GET['clinic_id'] = (string) $this->clinic_id;
    }

    protected function tearDown(): void {
        delete_transient( self::CLINIC_NOTICE );
        delete_transient( self::CLINIC_NOTICE . '_for' );
        delete_transient( self::STAFF_NOTICE );
        delete_transient( self::STAFF_NOTICE . '_for' );
        $_POST    = [];
        $_REQUEST = $_GET = [];
        wp_set_current_user( 0 );
        Settings::flushCache();
        App::resetScope();
        parent::tearDown();
    }

    private function render( callable $fn ): string {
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

    /** Run the clinicians-page create path as the creator and return the stored notice. */
    private function createDoctorAccountThroughTheDoctorsPage(): string {
        $login = 'wiz4_notice_' . bin2hex( random_bytes( 3 ) );
        $email = $login . '@example.test';

        wp_set_current_user( $this->creator_id );
        try {
            App::replaceExplicitScope( App::scope() );
        } catch ( \Throwable ) {
            // scope already explicit for this actor
        }
        delete_transient( self::CLINIC_NOTICE );

        $_POST = [
            'clinic_id'       => (string) $this->clinic_id,
            'full_name'       => 'دکتر رمز آزمایش',
            'specialty'       => '',
            'room'            => '',
            'wp_user_id'      => '',
            'location_ids'    => [ (string) $this->location_id ],
            'create_account'  => '1',
            'account_username' => $login,
            'account_email'   => $email,
            'account_password' => '',
        ];
        $_REQUEST                 = $_POST;
        $_REQUEST['_wpnonce']     = wp_create_nonce( 'cpms_clinician_save' );

        $escape = static function ( string $url ): string {
            throw new P3S6RedirectExitSimulatedException( 'wp_redirect intercepted: ' . $url );
        };
        add_filter( 'wp_redirect', $escape, 1 );
        try {
            ClinicianAdminPage::saveClinician();
            self::fail( 'the handler ends in its normal redirect' );
        } catch ( P3S6RedirectExitSimulatedException ) {
            // expected: the redirect is the end of the handler
        } finally {
            remove_filter( 'wp_redirect', $escape, 1 );
        }

        $_POST    = [];
        $_REQUEST = [];

        $notice = get_transient( self::CLINIC_NOTICE );
        self::assertIsString( $notice, 'the create path stores a notice' );
        self::assertStringContainsString( 'رمز یک‌باره', (string) $notice, 'the notice carries the one-time password' );

        return (string) $notice;
    }

    private function renderDoctorsPageAs( int $user_id ): string {
        wp_set_current_user( $user_id );
        try {
            App::replaceExplicitScope( App::scope() );
        } catch ( \Throwable ) {
            // scope already explicit for this actor
        }

        return $this->render( static function (): void {
            ClinicianAdminPage::render();
        } );
    }

    private function renderStaffPageAs( int $user_id ): string {
        wp_set_current_user( $user_id );
        try {
            App::replaceExplicitScope( App::scope() );
        } catch ( \Throwable ) {
            // scope already explicit for this actor
        }

        return $this->render( static function (): void {
            StaffManagementPage::render();
        } );
    }

    // ------------------------------------------------------------------

    public function testTheDoctorAccountPasswordIsVisibleToTheCreatorAlone(): void {
        $notice = $this->createDoctorAccountThroughTheDoctorsPage();

        // Another manager with the same right opens the same page first.
        $other = $this->renderDoctorsPageAs( $this->other_manager_id );
        self::assertStringNotContainsString( 'رمز یک‌باره', $other, 'another manager does not read the one-time password' );
        self::assertStringNotContainsString( (string) $notice, $other, 'the whole notice stays private' );

        // The creator still reads it afterwards.
        $creator = $this->renderDoctorsPageAs( $this->creator_id );
        self::assertStringContainsString( esc_html( (string) $notice ), $creator, 'the creator reads the notice on the doctors page' );
    }

    public function testTheStaffAccountPasswordIsVisibleToTheCreatorAlone(): void {
        $message = 'کاربر ثبت شد. رمز یک‌باره: Abc123XyZ9 (این رمز فقط همین حالا نمایش داده می‌شود — آن را به کاربر بدهید.)';

        wp_set_current_user( $this->creator_id );
        set_transient( self::STAFF_NOTICE, $message, 60 );
        set_transient( self::STAFF_NOTICE . '_for', $this->creator_id, 60 );

        $other = $this->renderStaffPageAs( $this->other_manager_id );
        self::assertStringNotContainsString( 'Abc123XyZ9', $other, 'another manager does not read the one-time password' );

        $creator = $this->renderStaffPageAs( $this->creator_id );
        self::assertStringContainsString( 'Abc123XyZ9', $creator, 'the creator reads the notice on the staff page' );
    }

    /** An owner-less notice (a licence refusal and other legacy writes) stays visible as before. */
    public function testANoticeWithoutAnOwnerStaysVisible(): void {
        $message = 'مجوز سامانه اجازهٔ این تغییر را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.';

        set_transient( self::STAFF_NOTICE, $message, 60 );

        $html = $this->renderStaffPageAs( $this->other_manager_id );

        self::assertStringContainsString( esc_html( $message ), $html );
    }
}
