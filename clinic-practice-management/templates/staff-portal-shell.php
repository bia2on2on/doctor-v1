<?php

/**
 * Production standalone SHARED STAFF PORTAL shell template (Phase 10).
 *
 * Canonical operational container for authorized non-patient operational users.
 * Owns the full HTML document. Deliberately does NOT call:
 *   get_header() / get_footer() / wp_head() / wp_footer() / wp_body_open()
 * so the active Theme never controls header/footer/layout/navigation/shell.
 *
 * Rendering model (owner contract): HYBRID, not a full SPA.
 *   - shell, navigation and main page structure: SERVER-RENDERED here;
 *   - daily operational interactions: REST/AJAX, provided by the mounted module.
 *
 * Only the delivered doctor module exists in this slice. It is mounted by
 * including the Doctor Portal template in embed mode ($cpms_staff_embed): no
 * markup, data-role contract, runtime config or REST interaction of the doctor
 * module is rewritten, and the doctor assets are reused (not duplicated).
 *
 * Visitors without an eligible module receive a staff-level notice only: no
 * doctor markup, no module assets and no REST nonce payload.
 *
 * The legacy Doctor Portal URL sends eligible doctors here with ONE
 * server-side compatibility redirect (DoctorPortalShell), so there is one
 * shared operational container and one visual shell; no redirect loop.
 *
 * @package ClinicCore
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

use ClinicCore\Frontend\PortalLogin;
use ClinicCore\Frontend\StaffPortalShell;

if ( ! function_exists( 'wp_get_current_user' ) ) {
    return;
}

StaffPortalShell::register_handles();
StaffPortalShell::enqueue_for_portal();

$cpms_user          = wp_get_current_user();
$cpms_logged_in     = $cpms_user instanceof WP_User && (int) $cpms_user->ID > 0;
$cpms_modules       = StaffPortalShell::eligible_modules( $cpms_logged_in ? (int) $cpms_user->ID : 0 );
$cpms_module_id     = $cpms_logged_in ? StaffPortalShell::select_module( (int) $cpms_user->ID ) : null;
$cpms_doctor_mod    = StaffPortalShell::MODULE_DOCTOR === $cpms_module_id;
$cpms_reception_mod = StaffPortalShell::MODULE_RECEPTION === $cpms_module_id;
$cpms_finance_mod   = StaffPortalShell::MODULE_FINANCE === $cpms_module_id;
$cpms_reports_mod   = StaffPortalShell::MODULE_REPORTS === $cpms_module_id;
$cpms_messages_mod  = StaffPortalShell::STAFF_MESSAGING_AVAILABLE
	&& StaffPortalShell::MODULE_MESSAGES === $cpms_module_id;
$cpms_pricing_mod   = StaffPortalShell::MODULE_PRICING === $cpms_module_id;

$cpms_login_name = $cpms_logged_in ? (string) $cpms_user->display_name : '';
if ( '' === $cpms_login_name && $cpms_logged_in ) {
    $cpms_login_name = (string) $cpms_user->user_login;
}

$cpms_portal_url = StaffPortalShell::portal_url();
$cpms_logout_url = $cpms_logged_in ? wp_logout_url( $cpms_portal_url ) : '';

$cpms_charset = (string) get_bloginfo( 'charset' );
if ( '' === $cpms_charset ) {
    $cpms_charset = 'UTF-8';
}
$cpms_site_name = (string) get_bloginfo( 'name' );

$cpms_jalali_mod     = StaffPortalShell::date_input_module( $cpms_module_id );
$cpms_style_handles  = array();
$cpms_script_handles = array();
if ( $cpms_doctor_mod ) {
    $cpms_style_handles[]  = StaffPortalShell::DOCTOR_CSS_HANDLE;
    $cpms_script_handles[] = StaffPortalShell::DOCTOR_JS_HANDLE;
}
if ( $cpms_jalali_mod ) {
    $cpms_style_handles[]  = StaffPortalShell::JALALI_HANDLE;
    $cpms_script_handles[] = StaffPortalShell::JALALI_HANDLE;
}

$cpms_styles_html  = '';
$cpms_scripts_html = '';
if ( array() !== $cpms_style_handles ) {
    ob_start();
    wp_print_styles( $cpms_style_handles );
    $cpms_styles_html = (string) ob_get_clean();
}
if ( array() !== $cpms_script_handles ) {
    ob_start();
    wp_print_scripts( $cpms_script_handles );
    $cpms_scripts_html = (string) ob_get_clean();
}

$cpms_header_title = 'پورتال کارکنان';
if ( $cpms_doctor_mod ) {
    $cpms_header_title = 'امروز پزشک — صف زنده';
} elseif ( $cpms_reception_mod ) {
    $cpms_header_title = 'پذیرش — نوبت‌های امروز';
} elseif ( $cpms_finance_mod ) {
    $cpms_header_title = 'مالی — در انتظار پرداخت';
} elseif ( $cpms_reports_mod ) {
    $cpms_header_title = 'گزارش — میانگین زمان انتظار';
} elseif ( $cpms_messages_mod ) {
    $cpms_header_title = 'پیام‌های داخلی مطب';
} elseif ( $cpms_pricing_mod ) {
    $cpms_header_title = 'تعرفه و خدمات ویزیت';
}

// The doctor stylesheet is scoped to these existing classes; carrying them when
// the doctor module is mounted reuses the delivered design without copying CSS.
$cpms_wrap_class = $cpms_doctor_mod ? 'cpms-staff-portal-shell cpms-doctor-portal-shell' : 'cpms-staff-portal-shell';
$cpms_body_class = $cpms_doctor_mod
    ? 'cpms-staff-portal-shell-body cpms-doctor-portal-shell-body cpms-jalali-scope'
    : 'cpms-staff-portal-shell-body cpms-jalali-scope';
$cpms_shell_user = 'anonymous';
if ( $cpms_doctor_mod ) {
    $cpms_shell_user = 'doctor';
} elseif ( $cpms_reception_mod ) {
    $cpms_shell_user = 'secretary';
} elseif ( $cpms_finance_mod ) {
    $cpms_shell_user = 'finance';
} elseif ( $cpms_reports_mod ) {
    $cpms_shell_user = 'reports';
} elseif ( $cpms_messages_mod ) {
    $cpms_shell_user = 'messaging';
} elseif ( $cpms_pricing_mod ) {
    $cpms_shell_user = 'pricing';
} elseif ( $cpms_logged_in ) {
    $cpms_shell_user = 'non-doctor';
}
$cpms_title_full = '' !== $cpms_site_name ? $cpms_header_title . ' — ' . $cpms_site_name : $cpms_header_title;

?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-cpms-staff-portal-shell="v1" data-cpms-portal="staff"<?php echo $cpms_doctor_mod ? ' data-cpms-doctor-portal-shell="v1"' : ''; ?>>
<head>
<meta charset="<?php echo esc_attr( $cpms_charset ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $cpms_title_full ); ?></title>
<?php
// Shared Persian UI text + in-page confirm/prompt dialog: print both handles in
// the HEAD, before any mounted module's inline script can call CpmsDialog.
StaffPortalShell::register_ui_handles();
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- local registered handles.
wp_print_scripts( [ StaffPortalShell::UI_TEXT_HANDLE, StaffPortalShell::DIALOG_HANDLE ] );
?>
<style>
:root { --cpms-primary: #0f5c56; --cpms-bg: #f3f6f8; --cpms-text: #1b2830; --cpms-muted: #5c6b76; --cpms-border: #e1e8ee; }
* { box-sizing: border-box; }
[hidden] { display: none !important; }
body.cpms-staff-portal-shell-body { margin: 0; font-family: Tahoma, Vazirmatn, sans-serif; background: var(--cpms-bg); color: var(--cpms-text); line-height: 1.45; direction: rtl; }
.cpms-doc-selectors:not(:has(.cpms-doc-selector:not([hidden]))) { display: none; }
.cpms-staff-portal-shell { max-width: 1320px; margin: 0 auto; padding: 10px; }
.cpms-staff-portal-shell__nav { margin: 0 0 12px; }
.cpms-staff-portal-shell__nav-list { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; padding: 0; list-style: none; }
.cpms-staff-portal-shell__nav-link { display: inline-flex; align-items: center; min-height: 40px; padding: 6px 12px; border: 1px solid var(--cpms-border); border-radius: 8px; background: #fff; color: var(--cpms-text); text-decoration: none; font-size: 0.9rem; }
.cpms-staff-portal-shell__nav-link[aria-current="page"] { background: var(--cpms-primary); border-color: var(--cpms-primary); color: #fff; }
.cpms-staff-portal-shell__notice { background: #fff; border: 1px solid var(--cpms-border); border-radius: 8px; padding: 16px; }
.cpms-staff-portal-shell .cpms-portal-login { background: #fff; border: 1px solid var(--cpms-border); border-radius: 8px; padding: clamp(16px, 4vw, 28px); }
.cpms-portal-login__form { display: grid; gap: 12px; max-width: 34rem; margin-block: 16px; }
.cpms-portal-login__field { display: grid; gap: 6px; margin: 0; }
.cpms-portal-login__field label, .cpms-portal-login__remember { font-weight: 600; }
.cpms-portal-login__field input { width: 100%; min-height: 44px; padding: 10px 12px; border: 1px solid var(--cpms-border); border-radius: 6px; background: #fff; color: var(--cpms-text); font: inherit; }
.cpms-portal-login__field input:focus-visible { outline: 3px solid var(--cpms-primary); outline-offset: 2px; }
.cpms-portal-login__actions { margin: 0; }
.cpms-portal-login__remember { margin: 0; }
.cpms-portal-login__remember input { min-width: 18px; min-height: 18px; vertical-align: middle; }
.cpms-portal-login__error { color: #a61b1b; border-inline-start: 3px solid #a61b1b; padding-inline-start: 10px; }
.cpms-portal-login__password-reset { margin-block-start: 12px; }
</style>
<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- style tags from wp_print_styles (registered local handles only).
echo $cpms_styles_html;
?>
</head>
<body class="<?php echo esc_attr( $cpms_body_class ); ?>">
<?php \ClinicCore\Application\Licensing\DemoNotice::render(); ?>
<div
    id="cpms-staff-portal-shell"
    class="<?php echo esc_attr( $cpms_wrap_class ); ?>"
    data-cpms-staff-portal-shell="v1"
    data-cpms-portal="staff"
    data-shell-contract="staff-v1"
    data-shell-user="<?php echo esc_attr( $cpms_shell_user ); ?>"
>
    <header class="cpms-doctor-portal-shell__header cpms-staff-portal-shell__header" role="banner" data-role="portal-header">
        <div class="cpms-doctor-portal-shell__brand">
            <span class="cpms-doctor-portal-shell__mark" aria-hidden="true">CPMS</span>
            <div class="cpms-doctor-portal-shell__titles">
                <p class="cpms-doctor-portal-shell__product">پورتال کارکنان</p>
                <h1 class="cpms-doctor-portal-shell__title" data-role="portal-header-title"><?php echo esc_html( $cpms_header_title ); ?></h1>
            </div>
        </div>
        <?php if ( $cpms_logged_in ) : ?>
            <div class="cpms-doctor-portal-shell__session">
                <span class="cpms-doctor-portal-shell__who" data-role="portal-user"><?php echo esc_html( $cpms_login_name ); ?></span>
                <a class="cpms-doc-btn cpms-doc-btn--ghost" data-role="portal-logout" href="<?php echo esc_url( $cpms_logout_url ); ?>">خروج</a>
            </div>
        <?php endif; ?>
    </header>

    <?php if ( $cpms_logged_in && array() !== $cpms_modules ) : ?>
        <?php \ClinicCore\Frontend\LicenseStatusNotice::render(); ?>
    <?php endif; ?>

    <?php if ( array() !== $cpms_modules ) : ?>
        <nav class="cpms-staff-portal-shell__nav" data-role="staff-nav" aria-label="ماژول‌های عملیاتی">
            <ul class="cpms-staff-portal-shell__nav-list">
                <?php foreach ( $cpms_modules as $cpms_module ) : ?>
                    <?php
                    // Module-aware href: the doctor link stays the bare canonical
                    // portal URL (established journey), the reception link selects
                    // its module explicitly. aria-current marks the ACTIVE module.
                    $cpms_module_active = $cpms_module['id'] === $cpms_module_id;
                    $cpms_module_href   = StaffPortalShell::MODULE_DOCTOR === $cpms_module['id']
                        ? $cpms_portal_url
                        : add_query_arg( StaffPortalShell::MODULE_PARAM, (string) $cpms_module['id'], $cpms_portal_url );
                    ?>
                    <li><a class="cpms-staff-portal-shell__nav-link" data-role="staff-module-link" data-cpms-staff-module="<?php echo esc_attr( $cpms_module['id'] ); ?>"<?php echo $cpms_module_active ? ' aria-current="page"' : ''; ?> href="<?php echo esc_url( $cpms_module_href ); ?>"><?php echo esc_html( $cpms_module['title'] ); ?></a></li>
                <?php endforeach; ?>
            </ul>
        </nav>
    <?php endif; ?>

<?php if ( $cpms_doctor_mod ) : ?>
    <?php
    // Mount the delivered doctor operational module in embed mode: this shell
    // owns the document, header and navigation; the module contributes <main>,
    // its runtime config and its REST/AJAX behaviour unchanged, and closes the
    // shell wrapper exactly as it does in the legacy document.
    $cpms_staff_embed = true;
    $cpms_is_doctor   = true;
    include StaffPortalShell::module_template_path();
    ?>
<?php elseif ( $cpms_reception_mod ) : ?>
    <?php
    // Mount the delivered reception module (Phase 11 Slice 1) in embed mode:
    // this shell owns the document, header and navigation; the module
    // contributes <main>, its runtime config and its REST/AJAX behaviour, and
    // closes the shell wrapper exactly like the doctor module.
    $cpms_staff_embed = true;
    include StaffPortalShell::reception_module_template_path();
    ?>
<?php elseif ( $cpms_finance_mod ) : ?>
    <?php
    // Phase 12 Slice 1 — a read-only finance board, never wp-admin chrome.
    $cpms_staff_embed = true;
    include StaffPortalShell::finance_module_template_path();
    ?>
<?php elseif ( $cpms_reports_mod ) : ?>
    <?php
    // Phase 14 Slice 1 — read-only Average Waiting report, never wp-admin chrome.
    $cpms_staff_embed = true;
    include StaffPortalShell::reports_module_template_path();
    ?>
<?php elseif ( $cpms_messages_mod && StaffPortalShell::STAFF_MESSAGING_AVAILABLE ) : ?>
    <?php
    // R1 (1.0): mounted only when the switch is on; hidden means never rendered.
    // Iran V1 — internal Doctor/Receptionist messaging (self-contained module).
    $cpms_staff_embed = true;
    include StaffPortalShell::messages_module_template_path();
    ?>
<?php elseif ( $cpms_pricing_mod ) : ?>
    <?php
    // Iran V1 — doctor consultation fees and draft treatment charges.
    $cpms_staff_embed = true;
    include StaffPortalShell::pricing_module_template_path();
    ?>
<?php else : ?>
    <main class="cpms-staff-portal-shell__main" role="main" data-role="portal-main">
        <?php if ( ! $cpms_logged_in ) : ?>
            <?php PortalLogin::render( 'staff' ); ?>
        <?php else : ?>
            <section class="cpms-staff-portal-shell__notice" role="alert" data-role="portal-access-denied">
                <h2>بخش عملیاتی در دسترس نیست</h2>
                <p>برای حساب شما در حال حاضر هیچ بخش عملیاتی فعالی در پورتال کارکنان وجود ندارد.</p>
            </section>
        <?php endif; ?>
    </main>
</div>
<?php endif; ?>

<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- script tags from wp_print_scripts (registered local handles only).
echo $cpms_scripts_html;
?>
</body>
</html>
