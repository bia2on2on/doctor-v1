<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\CpmsAdminMenu;
use ClinicCore\Admin\ReportsAdminPage;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

final class ReportsAdminPageTest extends WP_UnitTestCase {
    use RealTableMigrations;

    /** @return array{int,int,int} */
    private function report_fixture( bool $both ): array {
        $this->withRealTables( static fn (): array => App::migrations()->migrate() );
        App::resetScope();
        RolesAndCapabilities::register();
        $db = App::db();
        $clinic_a = (int) $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_clinics' ) . ' ORDER BY id LIMIT 1' );
        $org = (int) $db->fetchValue( 'SELECT organization_id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE id = %d', [ $clinic_a ] );
        $now = $db->nowUtcSql();
        $this->assertTrue( $db->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Reports Beta', 'slug' => 'reports-' . bin2hex( random_bytes( 5 ) ), 'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now ] ) );
        $clinic_b = $db->wpdb_last_insert_id();
        $user = self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_MANAGER ] );
        $this->assertGreaterThan( 0, cpms_test_seed_membership( $user, $clinic_a, RolesAndCapabilities::ROLE_MANAGER ) );
        if ( $both ) {
            $this->assertGreaterThan( 0, cpms_test_seed_membership( $user, $clinic_b, RolesAndCapabilities::ROLE_MANAGER ) );
        }
        wp_set_current_user( $user );
        return [ $clinic_a, $clinic_b, $user ];
    }

    private function page_html( array $query ): string {
        $_GET = $query;
        ob_start();
        try {
            ReportsAdminPage::render();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $_GET = [];
            App::resetScope();
        }
    }

    public function test_one_eligible_clinic_renders_without_selector(): void {
        [ $clinic_a ] = $this->report_fixture( false );
        $html = $this->page_html( [] );
        $this->assertStringContainsString( 'name="clinic_id" value="' . $clinic_a . '"', $html );
        $this->assertStringContainsString( 'cpms-report-type', $html );
    }

    public function test_two_clinics_require_selection_before_report(): void {
        [ $clinic_a, $clinic_b ] = $this->report_fixture( true );
        $html = $this->page_html( [ 'report_type' => 'walk_ins_recorded' ] );
        $this->assertStringContainsString( 'cpms_reports_clinic', $html );
        $this->assertStringContainsString( 'value="' . $clinic_a . '"', $html );
        $this->assertStringContainsString( 'value="' . $clinic_b . '"', $html );
        $this->assertStringNotContainsString( 'cpms-report-type', $html );
    }

    public function test_foreign_clinic_is_refused(): void {
        [ , $clinic_b ] = $this->report_fixture( false );
        $handler = static fn (): callable => static function (): void { throw new \RuntimeException( 'denied' ); };
        add_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
        try {
            $this->page_html( [ 'clinic_id' => (string) $clinic_b ] );
            $this->fail( 'Expected denial' );
        } catch ( \RuntimeException $exception ) {
            $this->assertSame( 'denied', $exception->getMessage() );
        } finally {
            remove_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
        }
    }

    public function test_selected_clinic_limits_report_rows(): void {
        [ $clinic_a, $clinic_b ] = $this->report_fixture( true );
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $location = (int) App::db()->fetchValue( 'SELECT id FROM ' . App::db()->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_primary = 1 LIMIT 1', [ $clinic_a ] );
        $this->assertGreaterThan( 0, $location );
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_clinicians', [ 'clinic_id' => $clinic_a, 'full_name' => 'Report doctor', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
        $doctor = (int) $wpdb->insert_id;
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_patients', [ 'clinic_id' => $clinic_a, 'mrn' => 'report-' . bin2hex( random_bytes( 4 ) ), 'first_name' => 'Test', 'last_name' => 'Patient', 'mobile' => '0919' . random_int( 1000000, 9999999 ), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ] ) );
        $patient = (int) $wpdb->insert_id;
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_visits', [ 'clinic_id' => $clinic_a, 'location_id' => $location, 'clinician_id' => $doctor, 'patient_id' => $patient, 'source' => 'walk_in', 'status' => 'waiting', 'visit_date' => '2026-03-14', 'check_in_at' => '2026-03-14 10:00:00.000', 'waiting_since' => '2026-03-14 10:00:00.000', 'called_at' => '2026-03-14 10:10:00.000', 'active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
        $query = [ 'report_type' => 'walk_ins_recorded', 'from' => '2026-03-14', 'to' => '2026-03-14' ];
        $html_a = $this->page_html( $query + [ 'clinic_id' => (string) $clinic_a ] );
        $html_b = $this->page_html( $query + [ 'clinic_id' => (string) $clinic_b ] );
        $this->assertStringContainsString( '>count</th><td>1</td>', $html_a );
        $this->assertStringContainsString( '>count</th><td>0</td>', $html_b );
    }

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
