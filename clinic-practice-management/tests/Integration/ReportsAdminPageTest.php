<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\ReportsAdminPage;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

final class ReportsAdminPageTest extends WP_UnitTestCase {
    public function test_menu_uses_report_capability(): void {
        $user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        wp_set_current_user( $user );
        $GLOBALS['submenu'] = [];
        ReportsAdminPage::menu();
        $this->assertEmpty( $GLOBALS['submenu'][ CpmsAdminMenu::parent_slug() ] ?? [] );
        $actor = get_userdata( $user );
        $actor->add_cap( RolesAndCapabilities::REPORT_READ );
        wp_set_current_user( 0 );
        wp_set_current_user( $user );
        ReportsAdminPage::menu();
        $rows = $GLOBALS['submenu'][ CpmsAdminMenu::parent_slug() ] ?? [];
        $this->assertContains( ReportsAdminPage::PAGE_SLUG, array_column( $rows, 2 ) );
    }

    public function test_render_refuses_user_without_capability(): void {
        $user = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        wp_set_current_user( $user );
        $handler = static function (): callable {
            return static function (): void {
                throw new \RuntimeException( 'denied' );
            };
        };
        add_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
        try {
            ReportsAdminPage::render();
            $this->fail( 'Expected denial' );
        } catch ( \RuntimeException $exception ) {
            $this->assertSame( 'denied', $exception->getMessage() );
        } finally {
            remove_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
        }
    }

    public function test_catalog_options_escape_and_hide_unavailable(): void {
        $catalog = [
            [ 'type' => 'allowed', 'label' => '<b>report</b>', 'available' => true ],
            [ 'type' => 'restricted', 'label' => 'restricted', 'available' => false ],
        ];
        ob_start();
        ReportsAdminPage::render_options( $catalog, '' );
        $html = (string) ob_get_clean();
        $this->assertStringContainsString( '&lt;b&gt;report&lt;/b&gt;', $html );
        $this->assertStringNotContainsString( '<b>', $html );
        $this->assertStringNotContainsString( 'restricted', $html );
    }
}
