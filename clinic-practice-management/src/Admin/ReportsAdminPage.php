<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Application\Scope\ScopeContext;

/** Report screen backed by the report service. */
final class ReportsAdminPage {
    public const PAGE_SLUG = 'cpms-reports';

    public static function register(): void {
        add_action( 'admin_menu', [ self::class, 'menu' ] );
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
    }

    public static function enqueue(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page identification only.
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( self::PAGE_SLUG !== $page || ! defined( 'CPMS_PLUGIN_URL' ) ) {
            return;
        }
        $base = rtrim( (string) CPMS_PLUGIN_URL, '/' );
        wp_enqueue_style( 'cpms-reports', $base . '/assets/css/cpms-reports.css', [], null );
        wp_enqueue_script( 'cpms-reports', $base . '/assets/js/cpms-reports.js', [], null, true );
    }

    public static function menu(): void {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'گزارش‌ها',
            'گزارش‌ها',
            RolesAndCapabilities::REPORT_READ,
            self::PAGE_SLUG,
            [ self::class, 'render' ]
        );
    }

    /** @param list<array<string, mixed>> $catalog Report catalog. */
    public static function render_options( array $catalog, string $selected ): void {
        foreach ( $catalog as $report ) {
            if ( empty( $report['available'] ) ) {
                continue;
            }
            $type = (string) $report['type'];
            echo '<option value="' . esc_attr( $type ) . '"' . selected( $selected, $type, false ) . '>' . esc_html( (string) $report['label'] ) . '</option>';
        }
    }

    public static function render(): void {
        if ( ! current_user_can( RolesAndCapabilities::REPORT_READ ) ) {
            wp_die( 'دسترسی ندارید', 403 );
            return;
        }

        $previous = ScopeContext::tryGet();
        try {
            $scope = App::scope();
            // ReportsController::requireScopedClinicPermission uses the same authority.
            App::authorization_service()->authorize( (int) get_current_user_id(), (int) $scope->clinicId, RolesAndCapabilities::REPORT_READ ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- domain property
            App::replaceExplicitScope( $scope );
            $service = App::reportService();
            $catalog = $service->catalog( (int) get_current_user_id() );
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report form.
            $type = isset( $_GET['report_type'] ) && is_string( $_GET['report_type'] ) ? sanitize_text_field( wp_unslash( $_GET['report_type'] ) ) : '';
            $from = isset( $_GET['from'] ) && is_string( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
            $to = isset( $_GET['to'] ) && is_string( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
            $result = null;
            $error = '';
            if ( '' !== $type ) {
                try {
                    $result = $service->run( (int) get_current_user_id(), $type, '' !== $from ? $from : null, '' !== $to ? $to : null );
                } catch ( \Throwable $exception ) {
                    $error = 'گزارش قابل نمایش نیست. نوع گزارش و بازه را بررسی کنید.';
                }
            }
            ?>
            <div class="wrap cpms-reports" dir="rtl">
                <h1>گزارش‌ها</h1>
                <form method="get">
                    <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
                    <p><label for="cpms-report-type">گزارش</label><br>
                        <select id="cpms-report-type" name="report_type" required>
                            <option value="">انتخاب گزارش</option>
                            <?php self::render_options( $catalog, $type ); ?>
                        </select></p>
                    <p><label for="cpms-report-from">از تاریخ</label><br><input id="cpms-report-from" name="from" type="date" value="<?php echo esc_attr( $from ); ?>"></p>
                    <p><label for="cpms-report-to">تا تاریخ</label><br><input id="cpms-report-to" name="to" type="date" value="<?php echo esc_attr( $to ); ?>"></p>
                    <button class="button button-primary" type="submit">نمایش</button>
                </form>
                <?php if ( '' !== $error ) : ?><p role="alert"><?php echo esc_html( $error ); ?></p><?php endif; ?>
                <?php if ( is_array( $result ) ) : ?>
                    <h2><?php echo esc_html( (string) $result['label'] ); ?></h2>
                    <p><?php echo esc_html( (string) $result['from_jalali'] . ' — ' . (string) $result['to_jalali'] ); ?></p>
                    <?php if ( $service->supports_print_export( $type ) ) : ?>
                        <button class="button cpms-reports-print" type="button">چاپ</button>
                    <?php endif; ?>
                    <?php self::render_table( $result ); ?>
                <?php endif; ?>
            </div>
            <?php
        } catch ( \Throwable $exception ) {
            wp_die( 'دسترسی ندارید', 403 );
        } finally {
            App::replaceExplicitScope( $previous );
        }
    }

    /** @param array<string, mixed> $result Report result. */
    private static function render_table( array $result ): void {
        $rows = is_array( $result['rows'] ?? null ) ? $result['rows'] : [];
        $summary = is_array( $result['summary'] ?? null ) ? $result['summary'] : [];
        if ( [] !== $summary ) {
            echo '<table class="widefat"><tbody>';
            foreach ( $summary as $key => $value ) {
                if ( is_scalar( $value ) || null === $value ) {
                    echo '<tr><th scope="row">' . esc_html( (string) $key ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
                }
            }
            echo '</tbody></table>';
        }
        if ( [] === $rows || ! is_array( reset( $rows ) ) ) {
            return;
        }
        $columns = array_keys( reset( $rows ) );
        echo '<div style="overflow-x:auto"><table class="widefat striped"><thead><tr>';
        foreach ( $columns as $column ) {
            echo '<th scope="col">' . esc_html( (string) $column ) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            echo '<tr>';
            foreach ( $columns as $column ) {
                $value = $row[ $column ] ?? '';
                echo '<td>' . esc_html( is_scalar( $value ) ? (string) $value : '' ) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}
