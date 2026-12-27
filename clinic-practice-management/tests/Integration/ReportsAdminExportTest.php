<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ReportsAdminPage;
use ClinicCore\Application\Reports\ExportService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

final class ReportsAdminExportTest extends WP_UnitTestCase {
    use RealTableMigrations;

    /** @return array{int,int,int} */
    private function export_fixture(): array {
        $this->withRealTables( static fn (): array => App::migrations()->migrate() );
        App::resetScope();
        RolesAndCapabilities::register();
        $db = App::db();
        $clinic_a = (int) $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_clinics' ) . ' ORDER BY id LIMIT 1' );
        $org = (int) $db->fetchValue( 'SELECT organization_id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE id = %d', [ $clinic_a ] );
        $now = $db->nowUtcSql();
        $this->assertTrue( $db->insert( 'cpms_clinics', [ 'organization_id' => $org, 'name' => 'Foreign clinic', 'slug' => 'reports-export-' . bin2hex( random_bytes( 5 ) ), 'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now ] ) );
        $clinic_b = $db->wpdb_last_insert_id();
        $user = self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_ACCOUNTANT ] );
        $this->assertGreaterThan( 0, cpms_test_seed_membership( $user, $clinic_a, RolesAndCapabilities::ROLE_ACCOUNTANT ) );
        wp_set_current_user( $user );
        $_POST = [ 'clinic_id' => (string) $clinic_a, 'report_type' => 'avg_waiting', 'from' => '2026-03-14', 'to' => '2026-03-14' ];
        $_REQUEST['_wpnonce'] = wp_create_nonce( 'cpms_report_export' );
        return [ $clinic_a, $clinic_b, $user ];
    }

    public function test_export_handler_refuses_foreign_clinic(): void {
        [ , $clinic_b ] = $this->export_fixture();
        $_POST['clinic_id'] = (string) $clinic_b;
        try {
            $this->assert_denied();
        } finally {
            $_POST = [];
            unset( $_REQUEST['_wpnonce'] );
            App::resetScope();
        }
    }

    public function test_export_handler_enqueues_scoped_job(): void {
        [ $clinic_a, , $user ] = $this->export_fixture();
        $redirect = static function (): string { throw new \RuntimeException( 'redirect' ); };
        add_filter( 'wp_redirect', $redirect, PHP_INT_MAX );
        try {
            try {
                ReportsAdminPage::export();
                $this->fail( 'Expected redirect' );
            } catch ( \RuntimeException $exception ) {
                $this->assertSame( 'redirect', $exception->getMessage() );
            }
            $row = App::db()->fetchRow( 'SELECT payload_json FROM ' . App::db()->table( 'cpms_jobs' ) . ' WHERE type = %s ORDER BY id DESC LIMIT 1', [ 'report.export' ] );
            $this->assertIsArray( $row );
            $payload = json_decode( (string) $row['payload_json'], true );
            $this->assertSame( $clinic_a, $payload['clinic_id'] ?? null );
            $this->assertSame( $user, $payload['actor_id'] ?? null );
            $this->assertSame( 'avg_waiting', $payload['type'] ?? null );
        } finally {
            remove_filter( 'wp_redirect', $redirect, PHP_INT_MAX );
            $_POST = [];
            unset( $_REQUEST['_wpnonce'] );
            App::resetScope();
        }
    }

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

    /**
     * B — CSV گزارش: عددِ ساده با علامت (مثل مبلغ منفیِ `net` در گزارش درآمد)
     * نباید با `'` متنی شود، ولی هر سلولی که واقعاً با `= + - @`/Tab/CR شروع
     * می‌شود همان پیشوند محافظ را می‌گیرد. ستون‌های مبلغ `DECIMAL(12,2)` هستند،
     * پس اعشار هم عدد است.
     */
    public function test_csv_keeps_plain_signed_numbers_and_neutralises_formulas(): void {
        $actor = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        $result = [
            'label' => 'درآمد (روز/ماه)',
            'type' => 'revenue',
            'scope' => 'clinic',
            'from' => '2026-03-01',
            'to' => '2026-03-31',
            'from_jalali' => '۱۴۰۴/۱۲/۱۰',
            'to_jalali' => '۱۴۰۵/۰۱/۱۰',
            'rows' => [
                [ 'date' => '2026-03-14', 'net' => -1234, 'balance' => -1234.5, 'payments' => 2, 'reason' => '=1+1' ],
                [ 'date' => '2026-03-15', 'net' => 5, 'balance' => 5.25, 'payments' => 1, 'reason' => '@x' ],
                [ 'date' => '2026-03-16', 'net' => 0, 'balance' => 0, 'payments' => 0, 'reason' => '+cmd|x' ],
                [ 'date' => '2026-03-17', 'net' => 0, 'balance' => 0, 'payments' => 0, 'reason' => '-1+2' ],
                [ 'date' => '2026-03-18', 'net' => 0, 'balance' => 0, 'payments' => 0, 'reason' => '-1,2' ],
                [ 'date' => '2026-03-19', 'net' => 0, 'balance' => 0, 'payments' => 0, 'reason' => "\t=SUM(1)" ],
                [ 'date' => '2026-03-20', 'net' => 0, 'balance' => 0, 'payments' => 0, 'reason' => "\n=SUM(1)" ],
            ],
            'summary' => [ 'gross' => 2000, 'net' => -1234 ],
        ];
        $csv = ExportService::buildCsv( $result, $actor );

        $this->assertStringContainsString( '2026-03-14,-1234,-1234.5,2,', $csv, 'مبلغ منفیِ ساده نباید پیشوند تک‌کوتیشن بگیرد' );
        $this->assertStringNotContainsString( "'-1234", $csv, 'عدد منفی نباید متنی شود' );
        $this->assertStringContainsString( '2026-03-15,5,5.25,1,', $csv, 'عدد مثبتِ ساده هم متن نیست' );

        // همان قواعد قبلی برای هر چیزِ غیرعددی برقرار است.
        $this->assertStringContainsString( ",'=1+1", $csv );
        $this->assertStringContainsString( ",'@x", $csv );
        $this->assertStringContainsString( ",'+cmd|x", $csv );
        $this->assertStringContainsString( ",'-1+2", $csv );
        $this->assertStringContainsString( "\"'-1,2\"", $csv, 'کاما عدد نیست — سلولِ -1,2 متنی می‌ماند' );
        $this->assertStringContainsString( "'\t=SUM(1)", $csv, 'سلولِ شروع‌شده با Tab پیشوند می‌گیرد' );
        $this->assertStringContainsString( "\"'\n=SUM(1)\"", $csv );
    }

    public function test_csv_translates_new_and_historical_payment_methods(): void {
        $actor = self::factory()->user->create( [ 'role' => 'subscriber' ] );
        $result = [
            'label' => 'درآمد',
            'type' => 'revenue',
            'scope' => 'clinic',
            'rows' => [
                [ 'method' => 'cash' ],
                [ 'method' => 'card_to_card' ],
                [ 'method' => 'card_pos' ],
                [ 'method' => 'online' ],
                [ 'method' => 'other' ],
            ],
            'by_method' => [
                [ 'method' => 'card_to_card', 'payments' => 1, 'gross' => 100, 'refunded' => 0, 'net' => 100 ],
                [ 'method' => 'online', 'payments' => 1, 'gross' => 50, 'refunded' => 0, 'net' => 50 ],
                [ 'method' => 'other', 'payments' => 1, 'gross' => 25, 'refunded' => 0, 'net' => 25 ],
            ],
        ];
        $csv = ExportService::buildCsv( $result, $actor );

        foreach ( [ 'نقدی', 'کارت به کارت', 'کارتخوان', 'آنلاین', 'سایر' ] as $label ) {
            $this->assertStringContainsString( $label, $csv );
        }
        foreach ( [ 'cash', 'card_to_card', 'card_pos', 'online', 'other' ] as $raw ) {
            $this->assertStringNotContainsString( $raw, $csv, 'CSV method values are Persian display names: ' . $raw );
        }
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
