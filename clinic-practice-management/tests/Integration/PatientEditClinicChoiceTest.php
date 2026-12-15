<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PatientAdminPage;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * صفحهٔ ویرایش بیمار در نصب «دومطب».
 *
 *  - ویرایش در مطبِ خودی با selector صریح (یا بدون selector و یک عضویت) کار می‌کند.
 *  - selector نام‌برِ مطبِ غریبه یا مقدارِ malformed یعنی ردِ کاملِ درخواست؛ رکورد دست‌نخورده.
 *  - بیماریِ مطب دوم که منشیِ مطب اول باز کند: هیچ داده‌ای نمی‌بیند و چیزی ثبت نمی‌شود.
 *  - دو عضویت فعال بدون selector: فقط chooserِ ساده نمایش داده می‌شود؛ هیچ فرمی چاپ نمی‌شود.
 */
final class PatientEditClinicChoiceTest extends WP_UnitTestCase
{
    private const FOREIGN_CLINIC_ID = 61002;

    private int $secretaryId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::resetScope();
        RolesAndCapabilities::register();

        $role = get_role( RolesAndCapabilities::ROLE_SECRETARY );
        if ( $role !== null ) {
            $role->add_cap( RolesAndCapabilities::PATIENT_UPDATE );
        }

        $this->secretaryId = $this->makeUser( RolesAndCapabilities::ROLE_SECRETARY );
        cpms_test_seed_membership( $this->secretaryId, 1, RolesAndCapabilities::ROLE_SECRETARY );

        $this->insertForeignClinic();
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        wp_set_current_user( 0 );
        ScopeContext::clear();
        App::resetScope();
        \ClinicCore\Settings\Settings::flushCache();

        global $wpdb;
        $wpdb->delete( $wpdb->prefix . 'cpms_patients', [ 'clinic_id' => self::FOREIGN_CLINIC_ID ], [ '%d' ] );
        $wpdb->delete( $wpdb->prefix . 'cpms_clinics', [ 'id' => self::FOREIGN_CLINIC_ID ], [ '%d' ] );

        parent::tearDown();
    }

    public function testOwnClinicEditWorksAndChangesTheRow(): void
    {
        $patientId = $this->seedPatientIn( 'کاوه', 'اول', '09120000111', 1 );
        // دو عضویت فعال: مطب ۱ و مطب دوم؛ selector صریح مطب ۱.
        cpms_test_seed_membership( $this->secretaryId, self::FOREIGN_CLINIC_ID, RolesAndCapabilities::ROLE_SECRETARY );
        wp_set_current_user( $this->secretaryId );

        $_GET = [ 'patient_id' => $patientId, 'clinic_id' => '1' ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        PatientAdminPage::render();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString( 'id="cpms_pe_first_name"', $html );
        $this->assertStringContainsString( 'name="clinic_id" value="1"', $html );

        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $patientId,
            'clinic_id' => '1',
            'first_name' => 'کاوه',
            'last_name' => 'دو',
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'], 'the update request passes with the own-clinic selector' );
        $this->assertStringContainsString( 'patient_id=' . $patientId, $result['redirect'] );
        $this->assertStringContainsString( 'clinic_id=1', $result['redirect'] );

        $row = $this->readPatientRow( $patientId );
        $this->assertSame( 'دو', $row['last_name'] );
    }

    public function testAbsentSelectorWithSingleMembershipBindsAutomatically(): void
    {
        $patientId = $this->seedPatientIn( 'سایه', 'اول', '09120000222', 1 );
        wp_set_current_user( $this->secretaryId );

        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $patientId,
            'first_name' => 'سایه',
            'last_name' => 'دوم',
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertFalse( $result['died'], 'one membership binds without a selector' );
        $row = $this->readPatientRow( $patientId );
        $this->assertSame( 'دوم', $row['last_name'] );
    }

    public function testForeignAndMalformedClinicIdsAreRefusedAndWriteNothing(): void
    {
        $patientId = $this->seedPatientIn( 'رضا', 'اول', '09120000333', 1 );
        wp_set_current_user( $this->secretaryId );

        foreach ( [ '61002', 'abc', '-3', '1;DROP' ] as $bad ) {
            $_POST = [
                '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
                'patient_id' => $patientId,
                'clinic_id' => $bad,
                'first_name' => 'هک',
            ];
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

            $this->assertTrue( $result['died'], 'the request dies for clinic_id=' . $bad );
            $this->assertSame( 403, $result['code'] );
            $this->assertSame( 'رضا', $this->readPatientRow( $patientId )['first_name'], 'the record stays as it was' );
        }
    }

    public function testClinicBPatientOpenedByClinicASecretaryShowsNoDataAndChangesNothing(): void
    {
        $foreignId = $this->seedPatientIn( 'QazebFix', 'Foreign', '09120000888', self::FOREIGN_CLINIC_ID );
        wp_set_current_user( $this->secretaryId );

        $_GET = [ 'patient_id' => $foreignId, 'clinic_id' => '1' ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $out = $this->renderCapturing( static fn () => PatientAdminPage::render() );

        $this->assertTrue( $out['died'], 'the foreign record reads as not found' );
        $this->assertSame( 404, $out['code'] );
        $this->assertStringNotContainsString( 'QazebFix', $out['html'] );
        $this->assertStringNotContainsString( '09120000888', $out['html'] );

        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $foreignId,
            'clinic_id' => '1',
            'first_name' => 'هک',
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertTrue( $result['died'] );
        $this->assertSame( 404, $result['code'] );
        $this->assertSame( 'QazebFix', $this->readPatientRow( $foreignId )['first_name'] );
    }

    public function testTwoMembershipsWithoutSelectorShowChooserAndChangeNothing(): void
    {
        $patientId = $this->seedPatientIn( 'کاوه', 'اول', '09120000111', 1 );
        cpms_test_seed_membership( $this->secretaryId, self::FOREIGN_CLINIC_ID, RolesAndCapabilities::ROLE_SECRETARY );
        wp_set_current_user( $this->secretaryId );

        $_GET = [ 'patient_id' => $patientId ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        PatientAdminPage::render();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString( 'data-cpms-clinic-scope="required"', $html, 'the chooser marker is shown' );
        $this->assertStringContainsString( 'clinic_id=1', $html );
        $this->assertStringContainsString( 'clinic_id=' . self::FOREIGN_CLINIC_ID, $html );
        $this->assertStringNotContainsString( 'id="cpms_pe_first_name"', $html );
        $this->assertStringNotContainsString( 'کاوه', $html );

        $_POST = [
            '_wpnonce' => wp_create_nonce( 'cpms_patient_update' ),
            'patient_id' => $patientId,
            'first_name' => 'هک',
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $result = $this->runHandler( static fn () => PatientAdminPage::handle_update() );

        $this->assertTrue( $result['died'], 'an absent selector with several memberships is refused' );
        $this->assertSame( 403, $result['code'] );
        $this->assertSame( 'کاوه', $this->readPatientRow( $patientId )['first_name'] );
    }

    private function insertForeignClinic(): void
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinics (id, organization_id, name, slug, timezone, created_at, updated_at)
                 VALUES (%d, 1, %s, %s, %s, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                self::FOREIGN_CLINIC_ID,
                'مطب آزمایشی دوم',
                'edit-choice-' . bin2hex( random_bytes( 2 ) ),
                'Asia/Tehran',
                $now,
                $now
            )
        );
    }

    private function seedPatientIn( string $first, string $last, string $mobile, int $clinicId ): int
    {
        App::replaceExplicitScope( ClinicScope::forClinic( $clinicId ) );
        try {
            $created = App::patientService()->create(
                [ 'first_name' => $first, 'last_name' => $last, 'mobile' => $mobile ],
                $this->secretaryId
            );
        } finally {
            App::resetScope();
        }

        return (int) $created['id'];
    }

    private function readPatientRow( int $id ): array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare( 'SELECT first_name, last_name, mobile FROM ' . $wpdb->prefix . 'cpms_patients WHERE id = %d', $id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
        );

        return is_array( $row ) ? $row : [];
    }

    private function makeUser( string $role ): int
    {
        $login = 'pe_choice_' . bin2hex( random_bytes( 3 ) );
        $user_id = (int) wp_create_user( $login, 'InitialStaffPass123', $login . '@test.local' );
        $user    = get_userdata( $user_id );
        if ( $user !== false ) {
            $user->set_role( $role );
        }
        $this->assertGreaterThan( 0, $user_id );

        return $user_id;
    }

    /**
     * @return array{died: bool, code: int, message: string, redirect: string}
     */
    private function runHandler( callable $handler ): array
    {
        $captured = [ 'died' => false, 'code' => 0, 'message' => '', 'redirect' => '' ];

        $die = static function ( $message, $title = '', $args = [] ) use ( &$captured ): void {
            $captured['died']    = true;
            $captured['code']    = is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0;
            $captured['message'] = is_scalar( $message ) ? (string) $message : '';
            throw new \RuntimeException( 'EDIT_DIE' );
        };
        $jump = static function ( $location ) use ( &$captured ): void {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException( 'EDIT_REDIRECT' );
        };
        $die_filter = static fn () => $die;

        add_filter( 'wp_die_handler', $die_filter );
        add_filter( 'wp_redirect', $jump );

        $_REQUEST = array_merge( $_REQUEST, $_POST );

        try {
            $handler();
        } catch ( \RuntimeException $exception ) {
            if ( ! in_array( $exception->getMessage(), [ 'EDIT_DIE', 'EDIT_REDIRECT' ], true ) ) {
                throw $exception;
            }
        } finally {
            remove_filter( 'wp_die_handler', $die_filter );
            remove_filter( 'wp_redirect', $jump );
            $_REQUEST = [];
        }

        return $captured;
    }

    /**
     * @return array{died: bool, code: int, message: string, html: string}
     */
    private function renderCapturing( callable $render ): array
    {
        $captured = [ 'died' => false, 'code' => 0, 'message' => '', 'html' => '' ];

        $die_filter = static function () use ( &$captured ) {
            return static function ( $message, $title = '', $args = [] ) use ( &$captured ): void {
                $captured['died']    = true;
                $captured['code']    = is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0;
                $captured['message'] = is_scalar( $message ) ? (string) $message : '';
                throw new \RuntimeException( 'EDIT_DIE' );
            };
        };

        add_filter( 'wp_die_handler', $die_filter );
        ob_start();
        try {
            $render();
        } catch ( \RuntimeException $exception ) {
            if ( 'EDIT_DIE' !== $exception->getMessage() ) {
                ob_end_clean();
                remove_filter( 'wp_die_handler', $die_filter );
                throw $exception;
            }
        } finally {
            $captured['html'] = (string) ob_get_clean();
            remove_filter( 'wp_die_handler', $die_filter );
        }

        return $captured;
    }
}
