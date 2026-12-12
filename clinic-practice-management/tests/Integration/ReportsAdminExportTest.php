<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ReportsAdminPage;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

final class ReportsAdminExportTest extends WP_UnitTestCase {
    public function test_control_requires_export_capability_and_type_support(): void {
        $user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        wp_set_current_user( $user );
        ob_start();
        ReportsAdminPage::render_export_control( true, 'visits', '', '' );
        $this->assertSame( '', ob_get_clean() );
        $actor = get_userdata( $user );
        $actor->add_cap( RolesAndCapabilities::EXPORT );
        wp_set_current_user( 0 );
        wp_set_current_user( $user );
        ob_start();
        ReportsAdminPage::render_export_control( true, 'visits', '', '' );
        $this->assertStringContainsString( 'cpms_report_export', (string) ob_get_clean() );
        ob_start();
        ReportsAdminPage::render_export_control( false, 'walk_ins_recorded', '', '' );
        $this->assertSame( '', ob_get_clean() );
    }

    public function test_export_refuses_missing_capability(): void {
        $user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        wp_set_current_user( $user );
        $this->assert_denied();
    }

    public function test_export_refuses_missing_nonce(): void {
        $user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        $actor = get_userdata( $user );
        $actor->add_cap( RolesAndCapabilities::REPORT_READ );
        $actor->add_cap( RolesAndCapabilities::EXPORT );
        wp_set_current_user( $user );
        unset( $_REQUEST['_wpnonce'] );
        $this->assert_denied();
    }

    private function assert_denied(): void {
        $handler = static function (): callable {
            return static function (): void {
                throw new \RuntimeException( 'denied' );
            };
        };
        add_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
        try {
            ReportsAdminPage::export();
            $this->fail( 'Expected denial' );
        } catch ( \RuntimeException $exception ) {
            $this->assertSame( 'denied', $exception->getMessage() );
        } finally {
            remove_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
        }
    }
}
