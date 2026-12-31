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

    /** @var array<string, mixed> */
    private array $backup = [];

    /**
     * منوهای wp-admin سراسری‌اند: `add_submenu_page` هم `$submenu` را می‌نویسد و
     * هم `$_wp_submenu_nopriv`/`$_registered_pages`/`$_parent_pages` را.
     * الگوی backup/restore همان AdminUnifiedMenuTest است تا ثبتِ منو به تستِ
     * بعدی سرریز نکند (`$menu` در این مسیر فقط خوانده می‌شود، پس بکاپ نمی‌گیرد).
     */
    protected function setUp(): void {
        parent::setUp();
        foreach ( array( 'submenu', '_wp_submenu_nopriv', '_registered_pages', '_parent_pages' ) as $key ) {
            $this->backup[ $key ] = $GLOBALS[ $key ] ?? null;
        }
    }

    protected function tearDown(): void {
        foreach ( $this->backup as $key => $value ) {
            if ( null === $value ) {
                unset( $GLOBALS[ $key ] );
                continue;
            }
            $GLOBALS[ $key ] = $value;
        }
        parent::tearDown();
    }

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
        // برچسب Summary حالا فارسی است (نه کلید خام `count`).
        $this->assertStringContainsString( '>تعداد</th><td>1</td>', $html_a );
        $this->assertStringContainsString( '>تعداد</th><td>0</td>', $html_b );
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

    /**
     * A — برچسب‌های فارسی: هیچ `<th>` (سرستون ردیف یا برچسب Summary) نباید
     * کلید خام انگلیسی باشد. همهٔ ۱۳ نوع گزارش با دادهٔ واقعی رندر می‌شوند تا
     * ستون‌های هر Builder هم پوشش داده شوند؛ فقط `walk_ins_recorded` ردیف
     * ندارد (rows = [] در ReportService — فقط Summary «تعداد»).
     */
    public function test_every_rendered_label_is_persian_not_a_raw_key(): void {
        [ $clinic_a ] = $this->report_fixture( false );
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        // گزارش‌های مالی/بالینی دو Cap مجوز دیگر هم می‌خواهند؛ نقش مدیر آن‌ها را
        // ندارد و تصمیمِ عضویتِ فعال FINAL است — پس همان‌جا grant می‌شود.
        $membership = App::membership_service()->membership_for( $clinic_a, (int) get_current_user_id() );
        $this->assertIsArray( $membership );
        foreach ( [ RolesAndCapabilities::FINANCE_READ, RolesAndCapabilities::MEDICAL_READ ] as $extra_cap ) {
            App::membership_service()->set_capability( (int) $membership['id'], $extra_cap, 'grant' );
        }
        $location = (int) $db->fetchValue( 'SELECT id FROM ' . $db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_primary = 1 LIMIT 1', [ $clinic_a ] );
        $this->assertGreaterThan( 0, $location );
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_clinicians', [ 'clinic_id' => $clinic_a, 'full_name' => 'Label doctor', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
        $doctor = (int) $wpdb->insert_id;
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_patients', [ 'clinic_id' => $clinic_a, 'mrn' => 'label-' . bin2hex( random_bytes( 4 ) ), 'first_name' => 'Sara', 'last_name' => 'Label', 'mobile' => '0919' . random_int( 1000000, 9999999 ), 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ] ) );
        $patient = (int) $wpdb->insert_id;

        // نوبت‌ها: confirmed (نوبت‌های امروز/هفته) + لغوشده + عدم حضور.
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_schedule_slots', [ 'clinic_id' => $clinic_a, 'location_id' => $location, 'clinician_id' => $doctor, 'slot_date' => '2026-03-14', 'slot_time' => '09:00:00', 'duration_min' => 20, 'capacity' => 1, 'booked_count' => 1, 'held_count' => 0, 'is_open' => 1, 'generated_from' => 'manual', 'created_at' => $now, 'updated_at' => $now ] ) );
        $slot = (int) $wpdb->insert_id;
        foreach ( [ 'confirmed', 'cancelled_by_patient', 'no_show' ] as $appointment_status ) {
            $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_appointments', [
                'clinic_id' => $clinic_a,
                'location_id' => $location,
                'reference_code' => 'LBL' . strtoupper( bin2hex( random_bytes( 4 ) ) ),
                'clinician_id' => $doctor,
                'patient_id' => $patient,
                'slot_id' => $slot,
                'slot_date' => '2026-03-14',
                'slot_time' => '09:00:00',
                'status' => $appointment_status,
                'is_walkin_express' => 0,
                'cancelled_at' => 'cancelled_by_patient' === $appointment_status ? '2026-03-13 10:00:00.000' : null,
                'cancel_reason' => 'cancelled_by_patient' === $appointment_status ? 'label-cancel' : null,
                'no_show_at' => 'no_show' === $appointment_status ? '2026-03-14 09:30:00.000' : null,
                'created_at' => $now,
                'updated_at' => $now,
            ] ) );
        }

        // ویزیت: یک Walk-in پایانیافته (انتظار/مدت/پرداخت) + یک نوبت‌دار در صف.
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_visits', [ 'clinic_id' => $clinic_a, 'location_id' => $location, 'clinician_id' => $doctor, 'patient_id' => $patient, 'source' => 'walk_in', 'status' => 'paid', 'visit_date' => '2026-03-14', 'check_in_at' => '2026-03-14 10:00:00.000', 'waiting_since' => '2026-03-14 10:00:00.000', 'called_at' => '2026-03-14 10:12:00.000', 'consultation_started_at' => '2026-03-14 10:15:00.000', 'consultation_completed_at' => '2026-03-14 10:40:00.000', 'checked_out_at' => '2026-03-14 10:45:00.000', 'active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );
        $visit = (int) $wpdb->insert_id;
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_visits', [ 'clinic_id' => $clinic_a, 'location_id' => $location, 'clinician_id' => $doctor, 'patient_id' => $patient, 'source' => 'scheduled', 'status' => 'waiting', 'visit_date' => '2026-03-15', 'check_in_at' => '2026-03-15 09:00:00.000', 'waiting_since' => '2026-03-15 09:00:00.000', 'active' => 1, 'created_at' => $now, 'updated_at' => $now ] ) );

        // مالی: فاکتور باز (مطالبات) + پرداخت نقدی و یک بازپرداخت کامل (درآمد).
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_invoices', [ 'clinic_id' => $clinic_a, 'invoice_number' => 'LBL-INV-' . bin2hex( random_bytes( 3 ) ), 'patient_id' => $patient, 'visit_id' => $visit, 'status' => 'open', 'subtotal' => 500, 'discount' => 0, 'tax' => 0, 'total' => 500, 'currency' => 'IRR', 'paid_amount' => 0, 'balance' => 500, 'issued_by_wp_user_id' => (int) get_current_user_id(), 'created_at' => '2026-03-10 10:00:00.000', 'updated_at' => $now ] ) );
        $open_invoice = (int) $wpdb->insert_id;
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_invoices', [ 'clinic_id' => $clinic_a, 'invoice_number' => 'LBL-INV-' . bin2hex( random_bytes( 3 ) ), 'patient_id' => $patient, 'visit_id' => $visit, 'status' => 'paid', 'subtotal' => 2000, 'discount' => 0, 'tax' => 0, 'total' => 2000, 'currency' => 'IRR', 'paid_amount' => 2000, 'balance' => 0, 'issued_by_wp_user_id' => (int) get_current_user_id(), 'created_at' => '2026-03-14 09:00:00.000', 'updated_at' => $now ] ) );
        $paid_invoice = (int) $wpdb->insert_id;
        foreach ( [ [ 'amount' => 2000, 'status' => 'captured', 'refunded' => 0 ], [ 'amount' => 1234, 'status' => 'refunded', 'refunded' => 1234 ] ] as $payment ) {
            $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_payments', [
                'clinic_id' => $clinic_a,
                'payment_number' => 'LBL-PAY-' . bin2hex( random_bytes( 3 ) ),
                'invoice_id' => $paid_invoice,
                'patient_id' => $patient,
                'amount' => $payment['amount'],
                'method' => 'cash',
                'idempotency_key' => bin2hex( random_bytes( 6 ) ),
                'status' => $payment['status'],
                'refunded_amount' => $payment['refunded'],
                'paid_at' => '2026-03-14 11:00:00.000',
                'received_by_wp_user_id' => (int) get_current_user_id(),
                'created_at' => $now,
            ] ) );
        }
        $this->assertGreaterThan( 0, $open_invoice );

        // پیگیری سررسید.
        $this->assertNotFalse( $wpdb->insert( $wpdb->prefix . 'cpms_follow_ups', [ 'clinic_id' => $clinic_a, 'visit_id' => $visit, 'patient_id' => $patient, 'clinician_id' => $doctor, 'is_needed' => 1, 'suggested_date' => '2026-03-14', 'status' => 'pending', 'created_at' => $now ] ) );

        $types = [ 'appointments_today', 'appointments_week', 'cancellations', 'no_shows', 'walk_ins', 'visits', 'avg_waiting', 'visit_duration', 'walk_ins_recorded', 'revenue', 'payment_methods', 'open_balances', 'follow_ups_due' ];
        $with_columns = [];
        $without_columns = [];
        foreach ( $types as $type ) {
            $html = $this->page_html( [ 'report_type' => $type, 'from' => '2026-03-01', 'to' => '2026-03-31', 'clinic_id' => (string) $clinic_a ] );
            if ( 'revenue' === $type ) {
                $this->assertStringContainsString( '<th scope="row">مبلغ ناخالص</th><td>3234</td>', $html );
                $this->assertStringContainsString( '<th scope="row">بازپرداخت</th><td>1234</td>', $html );
                $this->assertStringContainsString( '<th scope="row">مبلغ خالص</th><td>2000</td>', $html );
                $this->assertStringContainsString( '<th scope="row">تعداد پرداخت</th><td>2</td>', $html );
            }
            $this->assertGreaterThan( 0, preg_match_all( '/<th\b[^>]*>(.*?)<\/th>/s', $html, $matches ), $type . ': هیچ برچسب <th> رندر نشد' );
            foreach ( $matches[1] as $label ) {
                $text = html_entity_decode( $label, ENT_QUOTES, 'UTF-8' );
                $this->assertSame( 0, preg_match( '/[A-Za-z]/', $text ), $type . ' — برچسب خام انگلیسی: «' . $text . '»' );
            }
            if ( str_contains( $html, 'scope="col"' ) ) {
                $with_columns[] = $type;
            } else {
                $without_columns[] = $type;
            }
        }
        $this->assertSame( [ 'walk_ins_recorded' ], $without_columns, 'هر نوع گزارشِ فهرستی باید با این fixture ستون داشته باشد: ' . implode( ',', $with_columns ) );
    }

    /** @param array<string, mixed> $result */
    private function render_table_html( array $result ): string {
        $method = new \ReflectionMethod( ReportsAdminPage::class, 'render_table' );
        $method->setAccessible( true );
        ob_start();
        try {
            $method->invoke( null, $result );
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function test_machine_word_cell_values_are_persian_on_screen(): void {
        $expected = [
            'status' => [
                'pending' => 'در انتظار', 'confirmed' => 'تأییدشده', 'completed' => 'انجام‌شده', 'no_show' => 'عدم حضور',
                'cancelled_by_patient' => 'لغو توسط بیمار', 'cancelled_by_staff' => 'لغو توسط مطب', 'rescheduled' => 'جابه‌جاشده',
                'checked_in' => 'ثبت‌شده', 'waiting' => 'در صف', 'called' => 'فراخوانده‌شده', 'in_consultation' => 'در ویزیت',
                'consultation_completed' => 'پایان ویزیت', 'awaiting_payment' => 'در انتظار پرداخت', 'paid' => 'پرداخت‌شده',
                'checked_out' => 'خارج‌شده', 'cancelled' => 'لغوشده', 'skipped' => 'ردشده',
                'captured' => 'تأییدشده', 'voided' => 'باطل‌شده', 'refunded' => 'بازپرداخت‌شده',
                'open' => 'پرداخت‌نشده', 'partial' => 'پرداخت جزئی', 'booked' => 'نوبت ثبت شد', 'done' => 'انجام‌شده',
            ],
            'source' => [ 'scheduled' => 'نوبت‌دار', 'walk_in' => 'حضوری' ],
            'method' => [ 'cash' => 'نقدی', 'card_to_card' => 'کارت به کارت', 'card_pos' => 'کارتخوان', 'online' => 'آنلاین', 'other' => 'سایر' ],
        ];
        foreach ( $expected as $column => $values ) {
            $rows = [];
            foreach ( array_keys( $values ) as $raw ) {
                $rows[] = [ $column => $raw ];
            }
            $html = $this->render_table_html( [ 'rows' => $rows ] );
            foreach ( $values as $raw => $persian ) {
                $this->assertStringContainsString( '<td>' . $persian . '</td>', $html, $column . '=' . $raw );
                $this->assertStringNotContainsString( '<td>' . $raw . '</td>', $html, $column . '=' . $raw );
            }
        }
    }

    public function test_unknown_machine_word_cell_value_falls_back_to_raw_value(): void {
        $html = $this->render_table_html( [ 'rows' => [ [ 'status' => 'future_unknown_status', 'source' => 'future_unknown_source', 'method' => 'future_unknown_method' ] ] ] );
        foreach ( [ 'future_unknown_status', 'future_unknown_source', 'future_unknown_method' ] as $raw ) {
            $this->assertStringContainsString( '<td>' . $raw . '</td>', $html );
        }
        $this->assertStringNotContainsString( '<td></td>', $html );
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
