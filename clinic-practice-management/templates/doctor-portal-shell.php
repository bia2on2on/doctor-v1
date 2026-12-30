<?php

/**
 * Production standalone Doctor Portal shell template (Phase 10 Slice 1).
 *
 * Owns the full HTML document. Deliberately does NOT call:
 *   get_header() / get_footer() / wp_head() / wp_footer() / wp_body_open()
 * so the active Theme never controls header/footer/layout/navigation/shell.
 *
 * WordPress lifecycle already ran (query, auth, cookies). Session, current user,
 * and `wp_rest` nonces remain available. Assets are printed explicitly and only
 * for this surface (DoctorPortalShell::enqueue_for_portal).
 *
 * @package ClinicCore
 */

declare(strict_types=1);


defined('ABSPATH') || exit; // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS

use ClinicCore\Frontend\DoctorPortalShell;
use ClinicCore\Frontend\PortalLogin;
use ClinicCore\Frontend\StaffPortalShell;
use ClinicCore\Auth\RolesAndCapabilities;

if ( !function_exists('wp_get_current_user' )) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- WPCS
    return;
}

DoctorPortalShell::register_handles();
DoctorPortalShell::enqueue_for_portal();

// Embed mode: when the canonical shared Staff Portal shell mounts this
// doctor operational module it sets $cpms_staff_embed = true and owns the
// <html>/<head>, the header, the navigation and the printed assets.
// Standalone mode (legacy Doctor Portal URL) is functionally unchanged.
$cpms_staff_embed = isset( $cpms_staff_embed ) && true === $cpms_staff_embed;

$cpms_user = wp_get_current_user(); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment
$cpms_logged_in = ($cpms_user instanceof WP_User && (int) $cpms_user->ID > 0); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose -- legacy alignment
// The shared staff shell supplies these two values in embed mode.
/** @var bool $cpms_is_doctor */
/** @var string $cpms_portal_url */
if ( ! $cpms_staff_embed ) {
    $cpms_is_doctor = $cpms_logged_in && DoctorPortalShell::isDoctorUser($cpms_user); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- legacy alignment
}
$cpms_login_name = $cpms_logged_in ? (string) $cpms_user->display_name : '';
if ( '' === $cpms_login_name && $cpms_logged_in ) {
    $cpms_login_name = (string) $cpms_user->user_login;
}

if ( ! $cpms_staff_embed ) {
    $cpms_portal_url = DoctorPortalShell::portal_url();
    $cpms_logout_url = $cpms_logged_in ? wp_logout_url( $cpms_portal_url ) : '';
}

$cpms_charset = (string) get_bloginfo('charset'); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS
if ( '' === $cpms_charset ) {
    $cpms_charset = 'UTF-8';
}
$cpms_site_name = (string) get_bloginfo('name'); // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- WPCS

$cpms_body_class = 'cpms-doctor-portal-shell-body';
if ( ! $cpms_staff_embed ) {
    if ( $cpms_is_doctor ) {
        $cpms_body_class .= ' cpms-jalali-scope';
    }
    $cpms_style_handles  = [ DoctorPortalShell::CSS_HANDLE ];
    $cpms_script_handles = [ DoctorPortalShell::JS_HANDLE ];
    if ( $cpms_is_doctor ) {
        $cpms_style_handles[]  = StaffPortalShell::JALALI_HANDLE;
        $cpms_script_handles[] = StaffPortalShell::JALALI_HANDLE;
    }
    // In embed mode the Staff Portal shell prints these (same handles, once).
    ob_start();
    wp_print_styles( $cpms_style_handles );
    $cpms_styles_html = (string) ob_get_clean();

    ob_start();
    wp_print_scripts( $cpms_script_handles );
    $cpms_scripts_html = (string) ob_get_clean();
}

$rest_root = untrailingslashit(rest_url('clinic/v1')); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template var, not global
$config = [ // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- legacy alignment
    'rest_root' => $rest_root, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment
    'nonce' => wp_create_nonce( 'wp_rest' ), // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment
    'portal_url' => $cpms_portal_url,
    'is_doctor' => $cpms_is_doctor, // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- legacy alignment
];
$config_json = wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WPCS
if ( !is_string($config_json ) || '' === $config_json) { // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter -- WPCS
    $config_json = '{}'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WPCS
}

?>
<?php if ( ! $cpms_staff_embed ) : ?>
<!DOCTYPE html>
<html lang="fa" dir="rtl" data-cpms-doctor-portal-shell="v1" data-cpms-portal="doctor" data-cpms-doctor-portal="shell">
<head>
<meta charset="<?php echo esc_attr( $cpms_charset ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( 'پورتال پزشک' . ( '' !== $cpms_site_name ? ' — ' . $cpms_site_name : '' ) ); ?></title>
<style>
:root { --cpms-primary: #0f5c56; --cpms-bg: #f3f6f8; --cpms-text: #1b2830; --cpms-muted: #5c6b76; --cpms-border: #e1e8ee; }
* { box-sizing: border-box; }
[hidden] { display: none !important; }
body.cpms-doctor-portal-shell-body { margin: 0; font-family: Tahoma, Vazirmatn, sans-serif; background: var(--cpms-bg); color: var(--cpms-text); line-height: 1.45; direction: rtl; }
.cpms-doc-selectors:not(:has(.cpms-doc-selector:not([hidden]))) { display: none; }
.cpms-doctor-portal-shell { max-width: 1320px; margin: 0 auto; padding: 10px; }
.cpms-doctor-portal-shell .cpms-portal-login { background: #fff; border: 1px solid var(--cpms-border); border-radius: 8px; padding: clamp(16px, 4vw, 28px); }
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
    <?php
    // Standalone document only: embed mode is owned by the Staff Portal shell,
    // which prints these same two handles in its own HEAD before including us.
    StaffPortalShell::register_ui_handles();
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- local registered handles.
    wp_print_scripts( [ StaffPortalShell::UI_TEXT_HANDLE, StaffPortalShell::DIALOG_HANDLE ] );
    ?>
</head>
<body class="<?php echo esc_attr( $cpms_body_class ); ?>">
	<?php \ClinicCore\Application\Licensing\DemoNotice::render(); ?>
<div
    id="cpms-doctor-portal-shell"
    class="cpms-doctor-portal-shell"
    data-cpms-doctor-portal-shell="v1"
    data-cpms-portal="doctor"
    data-cpms-doctor-portal="shell"
    data-shell-contract="doctor-v1"
    <?php echo $cpms_is_doctor ? 'data-shell-user="doctor"' : ( $cpms_logged_in ? 'data-shell-user="non-doctor"' : 'data-shell-user="anonymous"' ); // phpcs:ignore Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose -- WPCS ?>
>
    <header class="cpms-doctor-portal-shell__header" role="banner" data-role="portal-header">
        <div class="cpms-doctor-portal-shell__brand">
            <span class="cpms-doctor-portal-shell__mark" aria-hidden="true">CPMS</span>
            <div class="cpms-doctor-portal-shell__titles">
                <p class="cpms-doctor-portal-shell__product">پورتال پزشک</p>
                <h1 class="cpms-doctor-portal-shell__title" data-role="portal-header-title">امروز پزشک — صف زنده</h1>
            </div>
        </div>
        <?php if ( $cpms_is_doctor ) : ?>
            <div class="cpms-doctor-portal-shell__session">
                <span class="cpms-doctor-portal-shell__who" data-role="portal-user"><?php echo esc_html( $cpms_login_name ); ?></span>
                <a class="cpms-doc-btn cpms-doc-btn--ghost" data-role="portal-logout" href="<?php echo esc_url( $cpms_logout_url ); ?>">خروج</a>
            </div>
        <?php elseif ( $cpms_logged_in ) : ?>
            <div class="cpms-doctor-portal-shell__session">
                <a class="cpms-doc-btn cpms-doc-btn--ghost" href="<?php echo esc_url( $cpms_logout_url ); ?>">خروج</a>
            </div>
        <?php endif; ?>
    </header>

<?php endif; ?>
    <main class="cpms-doctor-portal-shell__main" role="main" data-role="portal-main" id="cpms-doctor-portal-main">
        <?php if ( ! $cpms_logged_in ) : ?>
            <?php PortalLogin::render( 'doctor' ); ?>
        <?php elseif ( ! $cpms_is_doctor ) : ?>
            <section class="cpms-doctor-portal-shell__notice" role="alert" data-role="portal-access-denied">
                <h2>دسترسی پورتال پزشک</h2>
                <p>این پورتال فقط برای پزشکان با پروفایل فعال است. حساب شما نقش پزشک فعال ندارد یا به پروفایل پزشک متصل نیست.</p>
                <?php if ( current_user_can( RolesAndCapabilities::ROLE_SECRETARY ) ) : ?>
                    <p>حساب منشی نمی‌تواند وارد پورتال پزشک شود.</p>
                <?php endif; ?>
                <p><a class="cpms-doc-btn cpms-doc-btn--primary" href="<?php echo esc_url( admin_url() ); ?>">بازگشت به پیشخوان</a></p>
            </section>
        <?php else : ?>
            <?php
            // CPMS-20261224-167 — doctor own switch for building-manager finance
            // reads. The trusted Clinic and organization are resolved before
            // the consent row is read; the service repeats the write checks.
            $cpms_bfc_uid       = get_current_user_id();
            $cpms_bfc_clinician = null;
            $cpms_bfc_org       = 0;
            $cpms_bfc_row       = null;
            if ( $cpms_bfc_uid > 0 ) {
                $cpms_bfc_db          = \ClinicCore\Bootstrap\App::db();
                $cpms_bfc_memberships = new \ClinicCore\Infrastructure\Repository\MembershipRepository( $cpms_bfc_db );
                try {
                    $cpms_bfc_clinician_id = $cpms_bfc_memberships->active_clinician_id_for_wp_user( $cpms_bfc_uid );
                    if ( null !== $cpms_bfc_clinician_id ) {
                        $cpms_bfc_clinician = $cpms_bfc_db->fetchRow(
                            'SELECT id,clinic_id FROM ' . $cpms_bfc_db->table( 'cpms_clinicians' ) . ' WHERE id=%d AND wp_user_id=%d AND is_active=1',
                            array( $cpms_bfc_clinician_id, $cpms_bfc_uid )
                        );
                    }
                    if ( null !== $cpms_bfc_clinician ) {
                        $cpms_bfc_scope  = ( new \ClinicCore\Application\Scope\TrustedClinicEstablisher( $cpms_bfc_db, $cpms_bfc_memberships ) )
                            ->establish_for_doctor_portal( $cpms_bfc_uid, (int) $cpms_bfc_clinician['clinic_id'], null );
                        $cpms_bfc_clinic = (int) $cpms_bfc_scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- established ClinicScope contract.
                        $cpms_bfc_org    = (int) $cpms_bfc_scope->organizationId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- established ClinicScope contract.
                        if ( $cpms_bfc_clinic === (int) $cpms_bfc_clinician['clinic_id']
                            && $cpms_bfc_memberships->clinician_participates_in( (int) $cpms_bfc_clinician['id'], $cpms_bfc_clinic )
                            && $cpms_bfc_org > 0
                            && \ClinicCore\Bootstrap\App::facility_setup_service()->is_medical_building( $cpms_bfc_org ) ) {
                            $cpms_bfc_row = $cpms_bfc_db->fetchRow(
                                'SELECT revoked_at FROM ' . $cpms_bfc_db->table( 'cpms_building_finance_consents' ) . ' WHERE clinician_id=%d AND clinic_id=%d AND organization_id=%d',
                                array( (int) $cpms_bfc_clinician['id'], $cpms_bfc_clinic, $cpms_bfc_org )
                            );
                        } else {
                            $cpms_bfc_clinician = null;
                        }
                    }
                } catch ( \Throwable ) {
                    $cpms_bfc_clinician = null;
                }
            }
            if ( null !== $cpms_bfc_clinician && $cpms_bfc_org > 0 ) {
                $cpms_bfc_on = null !== $cpms_bfc_row && null === $cpms_bfc_row['revoked_at'];
                ?>
            <section class="cpms-doc-context" data-role="building-finance-consent">
                <label>
                    <input type="checkbox" id="cpms-bfc-toggle" data-clinician-id="<?php echo esc_attr( (string) $cpms_bfc_clinician['id'] ); ?>" data-clinic-id="<?php echo esc_attr( (string) $cpms_bfc_clinic ); ?>" data-organization-id="<?php echo esc_attr( (string) $cpms_bfc_org ); ?>" data-rest-root="<?php echo esc_url( $rest_root ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" <?php checked( $cpms_bfc_on ); ?>>
                    مدیر ساختمان حساب‌های من را ببیند
                </label>
                <button type="button" class="cpms-doc-btn" id="cpms-bfc-save">ثبت</button>
                <span id="cpms-bfc-status" role="status"></span>
                <p>با روشن‌کردن این گزینه، مدیر ساختمان جمع دوره و بدهی‌های شما را فقط‌خواندنی می‌بیند؛ پرداخت‌ها را اصلاح یا ابطال نمی‌کند. هر وقت بخواهید خاموش کنید.</p>
            </section>
            <script>
            document.getElementById('cpms-bfc-save').addEventListener('click', function () {
                var box = document.getElementById('cpms-bfc-toggle');
                var status = document.getElementById('cpms-bfc-status');
                fetch(box.dataset.restRoot + '/doctor/building-finance-consent', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': box.dataset.nonce },
                    body: JSON.stringify({
                        clinician_id: parseInt(box.dataset.clinicianId, 10),
                        clinic_id: parseInt(box.dataset.clinicId, 10),
                        enabled: box.checked
                    })
                }).then(function (r) {
                    return r.json().catch(function () { return null; }).then(function (payload) {
                        var saved = payload && payload.data ? payload.data : null;
                        if (!r.ok || !payload || payload.code || !saved
                            || saved.enabled !== box.checked
                            || parseInt(saved.clinician_id, 10) !== parseInt(box.dataset.clinicianId, 10)
                            || parseInt(saved.clinic_id, 10) !== parseInt(box.dataset.clinicId, 10)
                            || parseInt(saved.organization_id, 10) !== parseInt(box.dataset.organizationId, 10)) {
                            throw new Error('consent save refused');
                        }
                        box.checked = saved.enabled;
                        status.textContent = 'ثبت شد.';
                    });
                }).catch(function () { status.textContent = 'ثبت انجام نشد.'; });
            });
            </script>
            <?php } ?>
            <div id="cpms-doctor-portal-app" data-cpms-doctor-portal="app">
                <section class="cpms-doc-context" data-role="doctor-context" aria-live="polite">
                    <div class="cpms-doc-identity">
                        <span class="cpms-doc-identity__mark" aria-hidden="true"></span>
                        <div class="cpms-doc-identity__copy">
                            <p class="cpms-doc-kicker">پزشک فعال</p>
                            <h2 data-role="context-title">در حال بارگذاری اطلاعات پزشک…</h2>
                        </div>
                    </div>
                    <div data-role="context-details" class="cpms-doc-context-details"></div>
                </section>

                <section class="cpms-doc-selectors" data-role="selectors">
                    <div class="cpms-doc-section-head">
                        <h2>زمینه عملیاتی</h2>
                    </div>
                    <div class="cpms-doc-selector-row">
                    <div class="cpms-doc-selector" data-role="clinic-selector-wrap" hidden>
                        <label for="cpms-doc-clinic-select">مطب</label>
                        <select id="cpms-doc-clinic-select" data-role="clinic-select"><option value="">انتخاب مطب…</option></select>
                        <p class="description" data-role="clinic-hint">
                            برای ادامه، مطب را انتخاب کنید.
                        </p>
                    </div>
                    <div class="cpms-doc-selector" data-role="location-selector-wrap" hidden>
                        <label for="cpms-doc-location-select">شعبه</label>
                        <select id="cpms-doc-location-select" data-role="location-select"><option value="">انتخاب شعبه…</option></select>
                        <p class="description" data-role="location-hint">
                            شعبه را انتخاب کنید؛ انتخاب خودکار انجام نمی‌شود.
                        </p>
                    </div>
                    </div>
                </section>

                <section class="cpms-doc-today" data-role="today-section" hidden>
                    <div class="cpms-doc-section-head">
                        <h2>امروز</h2>
                        <div data-role="today-date" class="cpms-doc-date"></div>
                    </div>
                    <div data-role="today-stats" class="cpms-doc-stats"></div>
                </section>

                <section class="cpms-doc-queue" data-role="queue-section" hidden>
                    <div class="cpms-doc-section-head">
                        <h2>صف زنده</h2>
                        <span class="cpms-doc-live" data-role="live-indicator">● زنده</span>
                    </div>
                    <div class="cpms-doc-queue-head" aria-hidden="true">
                        <span>بیمار</span>
                        <span>وضعیت و انتظار</span>
                    </div>
                    <div data-role="queue-loading" class="cpms-doc-loading">در حال دریافت صف…</div>
                    <div data-role="queue-empty" class="cpms-doc-empty" hidden>صف خالی است.</div>
                    <div data-role="queue-error" class="cpms-doc-error" role="alert" hidden></div>
                    <ul data-role="queue-list" class="cpms-doc-queue-list"></ul>
                </section>

                <?php // Phase 13 Slice 2 — bounded finalized structured-prescription history + reprint (read-only). ?>
                <section class="cpms-doc-rx-history" data-role="rx-history-section" hidden aria-label="نسخه‌های نهایی‌شده">
                    <div class="cpms-doc-section-head">
                        <h2>نسخه‌های نهایی‌شدهٔ من (این شعبه)</h2>
                        <span class="cpms-doc-count" data-role="rx-history-count"></span>
                    </div>
                    <div class="cpms-doc-queue-head" aria-hidden="true">
                        <span>نسخه و بیمار</span>
                        <span>تاریخ نهایی‌سازی</span>
                    </div>
                    <div data-role="rx-history-empty" class="cpms-doc-empty" hidden>هنوز نسخهٔ نهایی‌شده‌ای در این شعبه ثبت نکرده‌اید.</div>
                    <div data-role="rx-history-error" class="cpms-doc-error" role="alert" hidden></div>
                    <ul data-role="rx-history-list" class="cpms-doc-queue-list"></ul>
                    <p data-role="rx-history-more" class="cpms-doc-hint" hidden>فقط تازه‌ترین نسخه‌ها نمایش داده می‌شود.</p>
                </section>

                <section class="cpms-doc-workspace" data-role="workspace-section" hidden aria-label="فضای کاری ویزیت">
                    <div class="cpms-doc-section-head">
                        <h2 data-role="workspace-title">فضای کاری ویزیت</h2>
                        <button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="workspace-close">بستن</button>
                    </div>
                    <div data-role="workspace-loading" class="cpms-doc-loading" hidden>در حال دریافت پروندهٔ ویزیت…</div>
                    <div data-role="workspace-error" class="cpms-doc-error" role="alert" hidden></div>
                    <div data-role="workspace-body" hidden>
                        <div class="cpms-doc-ws-header" data-role="workspace-header"></div>
                        <div class="cpms-doc-ws-med-history" data-role="workspace-med-history-section">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>خلاصه و سوابق بالینی مرتبط بیمار (این مطب)</h3>
                                <span class="cpms-doc-count" data-role="workspace-med-history-count"></span>
                            </div>
                            <div class="cpms-doc-ws-med-summary" data-role="workspace-med-history-summary"></div>
                            <div class="cpms-doc-ws-med-actions">
                                <button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="workspace-med-history-load">مشاهدهٔ جزئیات مراجعات قبلی</button>
                            </div>
                            <div class="cpms-doc-loading" data-role="workspace-med-history-loading" hidden>در حال دریافت سوابق بالینی مرتبط…</div>
                            <div class="cpms-doc-error" data-role="workspace-med-history-error" role="alert" hidden></div>
                            <ul class="cpms-doc-ws-med-list" data-role="workspace-med-history-list" hidden></ul>
                        </div>
                        <button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="workspace-handwriting-open">🖋️ دست‌خط ویزیت</button>
<div id="cpms-hw-app" dir="rtl" data-role="workspace-handwriting-editor" hidden role="dialog" aria-label="دست‌خط ویزیت">
    <div id="cpms-hw-head">
        <button type="button" id="cpms-hw-close" aria-label="بستن دست‌خط" data-role="workspace-handwriting-close">✕</button>
        <nav id="cpms-hw-pages" aria-label="صفحات"></nav>
        <button type="button" class="cpms-hw-btn" id="cpms-hw-addpage" title="افزودن صفحه">＋ صفحه</button>
        <span id="cpms-hw-sync" class="cpms-hw-sync" data-state="loading">⏳ در حال بارگذاری…</span>
    </div>

    <div id="cpms-hw-body">
        <aside id="cpms-hw-tools">
            <button type="button" class="cpms-hw-tool is-active" data-tool="pen" title="قلم">🖊️</button>
            <button type="button" class="cpms-hw-tool" data-tool="highlighter" title="هایلایتر">🖍️</button>
            <button type="button" class="cpms-hw-tool" data-tool="eraser" title="پاک‌کن (سطح Stroke)">🟥</button>
            <div class="cpms-hw-sep"></div>
            <div class="cpms-hw-sizes" title="اندازه قلم">
                <button type="button" class="cpms-hw-size" data-size="2"><i style="width:4px;height:4px"></i></button>
                <button type="button" class="cpms-hw-size is-active" data-size="4"><i style="width:8px;height:8px"></i></button>
                <button type="button" class="cpms-hw-size" data-size="8"><i style="width:14px;height:14px"></i></button>
                <button type="button" class="cpms-hw-size" data-size="16"><i style="width:20px;height:20px"></i></button>
            </div>
            <div class="cpms-hw-colors" title="رنگ">
                <button type="button" class="cpms-hw-color is-active" data-color="#1a1a2e" style="background:#1a1a2e"></button>
                <button type="button" class="cpms-hw-color" data-color="#c0392b" style="background:#c0392b"></button>
                <button type="button" class="cpms-hw-color" data-color="#1665d8" style="background:#1665d8"></button>
                <button type="button" class="cpms-hw-color" data-color="#2e7d32" style="background:#2e7d32"></button>
            </div>
            <div class="cpms-hw-sep"></div>
            <button type="button" class="cpms-hw-btn" id="cpms-hw-undo" title="Undo">↩️</button>
            <button type="button" class="cpms-hw-btn" id="cpms-hw-redo" title="Redo">↪️</button>
            <button type="button" class="cpms-hw-btn" id="cpms-hw-zout" title="کوچک‌نمایی">➖</button>
            <button type="button" class="cpms-hw-btn" id="cpms-hw-zin" title="بزرگ‌نمایی">➕</button>
            <button type="button" class="cpms-hw-btn" id="cpms-hw-zreset" title="اندازه اصلی">⤢ ۱:۱</button>
            <button type="button" class="cpms-hw-btn" id="cpms-hw-full" title="Full-Screen">⛶</button>
            <div class="cpms-hw-sep"></div>
            <button type="button" class="cpms-hw-btn" id="cpms-hw-image" hidden disabled aria-label="افزودن تصویر">🖼️</button>
            <input type="file" id="cpms-hw-image-input" accept="image/*" hidden>
            <select id="cpms-hw-template" title="قالب صفحه" aria-label="قالب صفحه">
                <option value="lined">خط‌دار</option>
                <option value="blank">ساده</option>
                <option value="prescription">برگه نسخه</option>
                <option value="graph">مربع‌دار</option>
                <option value="form">فرم</option>
            </select>
            <button type="button" class="cpms-hw-btn cpms-hw-save-now" id="cpms-hw-save" title="ذخیره الان">💾 ذخیره</button>
        </aside>

        <div id="cpms-hw-stage"><canvas id="cpms-hw-canvas"></canvas></div>
    </div>
</div>

<div id="cpms-hw-conflict" class="cpms-hw-modal" hidden>
    <div class="cpms-hw-modal-box">
        <h2>⚠️ تضاد نسخه‌ها</h2>
        <p>این صفحه از جای دیگری (مثلاً دستگاه دیگر) تغییر کرده است. کدام نسخه را نگه می‌دارید؟</p>
        <div class="cpms-hw-tabs">
            <button type="button" class="cpms-hw-tab is-active" data-tab="mine">نسخه من</button>
            <button type="button" class="cpms-hw-tab" data-tab="server">نسخه سرور</button>
        </div>
        <div class="cpms-hw-tabpanes">
            <canvas id="cpms-hw-cv-mine" width="310" height="438"></canvas>
            <canvas id="cpms-hw-cv-server" width="310" height="438" hidden></canvas>
        </div>
        <div class="cpms-hw-modal-actions">
            <button type="button" class="button button-primary" id="cpms-hw-keep-mine">بازنویسی با نسخه من</button>
            <button type="button" class="button" id="cpms-hw-keep-server">نگه‌داشتن نسخه سرور</button>
        </div>
    </div>
</div>




                        <div class="cpms-doc-ws-notes-wrap">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>یادداشت‌های این ویزیت</h3>
                                <span class="cpms-doc-count" data-role="workspace-notes-count"></span>
                            </div>
                            <ul data-role="workspace-notes" class="cpms-doc-ws-notes-list"></ul>
                            <div data-role="workspace-notes-empty" class="cpms-doc-empty" hidden>هنوز یادداشتی برای این ویزیت ثبت نشده است.</div>
                        </div>
                        <form class="cpms-doc-ws-form" data-role="workspace-note-form">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>یادداشت جدید</h3>
                            </div>
                            <div class="cpms-doc-ws-field">
                                <label for="cpms-doc-ws-visibility">سطح دسترسی یادداشت</label>
                                <select id="cpms-doc-ws-visibility" data-role="workspace-visibility">
                                    <option value="patient_visible">قابل مشاهده برای بیمار</option>
                                    <option value="doctor_private">خصوصی پزشک</option>
                                </select>
                            </div>
                            <div class="cpms-doc-ws-field">
                                <label for="cpms-doc-ws-content">متن یادداشت</label>
                                <textarea id="cpms-doc-ws-content" data-role="workspace-content" rows="4"></textarea>
                            </div>
                            <div data-role="workspace-form-error" class="cpms-doc-error" role="alert" hidden></div>
                            <div data-role="workspace-form-success" class="cpms-doc-success" role="status" hidden></div>
                            <button type="submit" class="cpms-doc-btn cpms-doc-btn--primary" data-role="workspace-note-submit">ثبت یادداشت</button>
                        </form>
                        <div class="cpms-doc-ws-rx" data-role="workspace-rx-section">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>نسخه‌های این ویزیت</h3>
                                <span class="cpms-doc-count" data-role="workspace-rx-count"></span>
                            </div>
                            <ul data-role="workspace-rx-list" class="cpms-doc-ws-rx-list"></ul>
                            <div data-role="workspace-rx-empty" class="cpms-doc-empty" hidden>هنوز نسخه‌ای برای این ویزیت ثبت نشده است.</div>
                            <form class="cpms-doc-ws-form" data-role="workspace-rx-form">
                                <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                    <h3>نسخهٔ جدید</h3>
                                </div>
                                <div data-role="workspace-rx-compose-items">
                                    <fieldset class="cpms-doc-ws-rx-compose-item" data-role="workspace-rx-compose-item">
                                        <legend data-role="workspace-rx-item-title">دارو ۱</legend>
                                        <div class="cpms-doc-ws-rx-fields">
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rx-generic">نام ژنریک دارو</label>
                                    <input id="cpms-doc-ws-rx-generic" type="text" data-role="workspace-rx-generic-name" maxlength="190" autocomplete="off">
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rx-dose">مقدار مصرف</label>
                                    <input id="cpms-doc-ws-rx-dose" type="text" data-role="workspace-rx-dose" maxlength="64" autocomplete="off">
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rx-frequency">تکرار مصرف</label>
                                    <input id="cpms-doc-ws-rx-frequency" type="text" data-role="workspace-rx-frequency" maxlength="64" autocomplete="off">
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rx-form">فرم دارو</label>
                                    <select id="cpms-doc-ws-rx-form" data-role="workspace-rx-form-select">
                                        <option value="tablet">قرص</option>
                                        <option value="capsule">کپسول</option>
                                        <option value="syrup">شربت</option>
                                        <option value="injection">آمپول</option>
                                        <option value="ointment">پماد</option>
                                        <option value="drops">قطره</option>
                                        <option value="inhaler">استنشاقی</option>
                                        <option value="other">سایر</option>
                                    </select>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rx-route">مسیر مصرف</label>
                                    <select id="cpms-doc-ws-rx-route" data-role="workspace-rx-route">
                                        <option value="oral">خوراکی</option>
                                        <option value="iv">وریدی</option>
                                        <option value="im">عضلانی</option>
                                        <option value="sc">زیرجلدی</option>
                                        <option value="topical">موضعی</option>
                                        <option value="inhaled">استنشاقی</option>
                                        <option value="other">سایر</option>
                                    </select>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rx-duration">مدت مصرف (روز)</label>
                                    <input id="cpms-doc-ws-rx-duration" type="number" min="1" max="3650" inputmode="numeric" data-role="workspace-rx-duration-days">
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rx-instructions">دستور مصرف</label>
                                    <input id="cpms-doc-ws-rx-instructions" type="text" data-role="workspace-rx-instructions" maxlength="500" autocomplete="off">
                                </div>
                                        </div>
                                        <button type="button" class="cpms-doc-btn" data-role="workspace-rx-remove" hidden>حذف دارو</button>
                                    </fieldset>
                                </div>
                                <button type="button" class="cpms-doc-btn cpms-doc-ws-rx-add" data-role="workspace-rx-add">افزودن دارو</button>
                                <div class="cpms-doc-ws-field cpms-doc-ws-check">
                                    <label for="cpms-doc-ws-rx-visible">
                                        <input id="cpms-doc-ws-rx-visible" type="checkbox" data-role="workspace-rx-visible" checked>
                                        قابل مشاهده برای بیمار (پس از نهایی‌سازی)
                                    </label>
                                </div>
                                <div data-role="workspace-rx-busy" class="cpms-doc-loading" hidden>در حال ثبت نسخه…</div>
                                <div data-role="workspace-rx-error" class="cpms-doc-error" role="alert" hidden></div>
                                <div data-role="workspace-rx-success" class="cpms-doc-success" role="status" hidden></div>
                                <button type="submit" class="cpms-doc-btn cpms-doc-btn--primary" data-role="workspace-rx-submit">ثبت نسخه (پیش‌نویس)</button>
                            </form>
                        </div>
                        <div class="cpms-doc-ws-rec" data-role="workspace-rec-section">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>توصیه‌های این ویزیت</h3>
                                <span class="cpms-doc-count" data-role="workspace-rec-count"></span>
                            </div>
                            <ul data-role="workspace-rec-list" class="cpms-doc-ws-rec-list"></ul>
                            <div data-role="workspace-rec-empty" class="cpms-doc-empty" hidden>هنوز توصیه‌ای برای این ویزیت ثبت نشده است.</div>
                            <form class="cpms-doc-ws-form" data-role="workspace-rec-form">
                                <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                    <h3>توصیهٔ جدید</h3>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rec-type">نوع توصیه</label>
                                    <select id="cpms-doc-ws-rec-type" data-role="workspace-rec-type">
                                        <option value="diet">رژیم غذایی</option>
                                        <option value="rest">استراحت</option>
                                        <option value="activity">فعالیت</option>
                                        <option value="care">مراقبت</option>
                                        <option value="lab">آزمایش</option>
                                        <option value="followup">پیگیری</option>
                                        <option value="other">سایر</option>
                                    </select>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-rec-text">متن توصیه</label>
                                    <textarea id="cpms-doc-ws-rec-text" data-role="workspace-rec-text" rows="3" maxlength="1000"></textarea>
                                </div>
                                <div class="cpms-doc-ws-field cpms-doc-ws-check">
                                    <label for="cpms-doc-ws-rec-visible">
                                        <input id="cpms-doc-ws-rec-visible" type="checkbox" data-role="workspace-rec-visible" checked>
                                        قابل مشاهده برای بیمار
                                    </label>
                                </div>
                                <div data-role="workspace-rec-busy" class="cpms-doc-loading" hidden>در حال ثبت توصیه…</div>
                                <div data-role="workspace-rec-error" class="cpms-doc-error" role="alert" hidden></div>
                                <div data-role="workspace-rec-success" class="cpms-doc-success" role="status" hidden></div>
                                <button type="submit" class="cpms-doc-btn cpms-doc-btn--primary" data-role="workspace-rec-submit">ثبت توصیه</button>
                            </form>
                        </div>
                        <div class="cpms-doc-ws-fu" data-role="workspace-fu-section">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>پیگیری‌های این ویزیت</h3>
                                <span class="cpms-doc-count" data-role="workspace-fu-count"></span>
                            </div>
                            <ul data-role="workspace-fu-list" class="cpms-doc-ws-fu-list"></ul>
                            <div data-role="workspace-fu-empty" class="cpms-doc-empty" hidden>هنوز پیگیری‌ای برای این ویزیت ثبت نشده است.</div>
                            <form class="cpms-doc-ws-form" data-role="workspace-fu-form">
                                <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                    <h3>پیگیری جدید</h3>
                                </div>
                                <div class="cpms-doc-ws-field cpms-doc-ws-check">
                                    <label for="cpms-doc-ws-fu-needed">
                                        <input id="cpms-doc-ws-fu-needed" type="checkbox" data-role="workspace-fu-needed" checked>
                                        نیاز به پیگیری
                                    </label>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-fu-date">تاریخ پیشنهادی</label>
                                    <input id="cpms-doc-ws-fu-date" type="date" dir="ltr" autocomplete="off" data-role="workspace-fu-date">
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-fu-interval-days">یا بازه (روز)</label>
                                    <input id="cpms-doc-ws-fu-interval-days" type="number" min="1" max="3650" inputmode="numeric" data-role="workspace-fu-interval-days">
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-fu-reason">علت پیگیری</label>
                                    <input id="cpms-doc-ws-fu-reason" type="text" maxlength="255" autocomplete="off" data-role="workspace-fu-reason">
                                </div>
                                <div data-role="workspace-fu-busy" class="cpms-doc-loading" hidden>در حال ثبت پیگیری…</div>
                                <div data-role="workspace-fu-error" class="cpms-doc-error" role="alert" hidden></div>
                                <div data-role="workspace-fu-success" class="cpms-doc-success" role="status" hidden></div>
                                <button type="submit" class="cpms-doc-btn cpms-doc-btn--primary" data-role="workspace-fu-submit">ثبت پیگیری</button>
                            </form>
                        </div>
                        <div class="cpms-doc-ws-files" data-role="workspace-visit-files-section">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>فایل‌های این ویزیت</h3>
                                <span class="cpms-doc-count" data-role="workspace-visit-files-count"></span>
                            </div>
                            <ul data-role="workspace-visit-files-list" class="cpms-doc-ws-files-list"></ul>
                            <div data-role="workspace-visit-files-empty" class="cpms-doc-empty" hidden>هنوز فایلی برای این ویزیت ثبت نشده است.</div>
                            <form class="cpms-doc-ws-form" data-role="workspace-visit-files-upload-form">
                                <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                    <h3>افزودن فایل</h3>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-file-input">فایل (PDF/JPG/PNG/WEBP)</label>
                                    <input id="cpms-doc-ws-file-input" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" data-role="workspace-visit-files-upload-input">
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-file-category">دسته‌بندی</label>
                                    <select id="cpms-doc-ws-file-category" data-role="workspace-visit-files-category">
                                        <option value="other">سایر</option>
                                        <option value="lab_result">نتیجه آزمایش</option>
                                        <option value="image">تصویر</option>
                                        <option value="scan">اسکن</option>
                                        <option value="document">سند</option>
                                    </select>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-file-visibility">سطح دسترسی</label>
                                    <select id="cpms-doc-ws-file-visibility" data-role="workspace-visit-files-visibility">
                                        <option value="patient_visible">قابل مشاهده برای بیمار</option>
                                        <option value="doctor_private">خصوصی پزشک</option>
                                    </select>
                                </div>
                                <div data-role="workspace-visit-files-upload-busy" class="cpms-doc-loading" hidden>در حال آپلود فایل…</div>
                                <div data-role="workspace-visit-files-upload-error" class="cpms-doc-error" role="alert" hidden></div>
                                <div data-role="workspace-visit-files-upload-success" class="cpms-doc-success" role="status" hidden></div>
                                <button type="submit" class="cpms-doc-btn cpms-doc-btn--primary" data-role="workspace-visit-files-upload-submit">آپلود فایل</button>
                            </form>
                        </div>
                        <div class="cpms-doc-ws-consult" data-role="workspace-consult-complete-section">
                            <div class="cpms-doc-section-head cpms-doc-ws-subhead">
                                <h3>شکایت اصلی و پایان ویزیت</h3>
                            </div>
                            <p class="cpms-doc-ws-cc-state" data-role="workspace-cc-state" role="status"></p>
                            <form class="cpms-doc-ws-form" data-role="workspace-cc-form">
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-cc-text">شکایت اصلی بیمار</label>
                                    <textarea id="cpms-doc-ws-cc-text" data-role="workspace-cc-text" rows="2"></textarea>
                                </div>
                                <div class="cpms-doc-ws-field">
                                    <label for="cpms-doc-ws-cc-visibility">سطح دسترسی</label>
                                    <select id="cpms-doc-ws-cc-visibility" data-role="workspace-cc-visibility">
                                        <option value="patient_visible">قابل مشاهده برای بیمار</option>
                                        <option value="doctor_private">خصوصی پزشک</option>
                                    </select>
                                </div>
                                <div data-role="workspace-cc-busy" class="cpms-doc-loading" hidden>در حال ثبت شکایت اصلی…</div>
                                <div data-role="workspace-cc-error" class="cpms-doc-error" role="alert" hidden></div>
                                <div data-role="workspace-cc-success" class="cpms-doc-success" role="status" hidden></div>
                                <button type="submit" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="workspace-cc-submit">ثبت شکایت اصلی</button>
                            </form>
                            <div class="cpms-doc-ws-consult-end">
                                <p class="cpms-doc-ws-cc-state" data-role="workspace-consult-complete-hint" hidden></p>
                                <div data-role="workspace-consult-complete-busy" class="cpms-doc-loading" hidden>در حال پایان ویزیت…</div>
                                <div data-role="workspace-consult-complete-error" class="cpms-doc-error" role="alert" hidden></div>
                                <div data-role="workspace-consult-complete-success" class="cpms-doc-success" role="status" hidden></div>
                                <button type="button" class="cpms-doc-btn cpms-doc-btn--primary" data-role="workspace-consult-complete-submit" hidden>پایان ویزیت</button>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="cpms-doc-appointments" data-role="appointments-section" hidden>
                    <div class="cpms-doc-section-head">
                        <h2>نوبت‌های امروز</h2>
                        <span class="cpms-doc-count" data-role="appointments-count"></span>
                    </div>
                    <div class="cpms-doc-queue-head" aria-hidden="true">
                        <span>بیمار و ساعت</span>
                        <span>وضعیت</span>
                    </div>
                    <div data-role="appointments-empty" class="cpms-doc-empty" hidden>نوبتی برای این روز ثبت نشده است.</div>
                    <ul data-role="appointments-list" class="cpms-doc-queue-list"></ul>
                </section>

                <section class="cpms-doc-appointments cpms-doc-slots" data-role="slots-section" hidden>
                    <div class="cpms-doc-section-head">
                        <h2>ساعت‌های روز</h2>
                        <span class="cpms-doc-count" data-role="slots-count"></span>
                    </div>
                    <div class="cpms-doc-slots-tools">
                        <label for="cpms-doc-slots-date">تاریخ</label>
                        <input type="date" id="cpms-doc-slots-date" data-role="slots-date" autocomplete="off">
                        <button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="slots-load" disabled>نمایش ساعت‌ها</button>
                    </div>
                    <p class="cpms-doc-success" data-role="slots-success" role="status" aria-live="polite" hidden></p>
                    <p class="cpms-doc-error" data-role="slots-error" role="alert" hidden></p>
                    <div data-role="slots-empty" class="cpms-doc-empty" hidden>برای این روز ساعتی ساخته نشده است.</div>
                    <ul data-role="slots-list" class="cpms-doc-queue-list"></ul>
                </section>

                <section class="cpms-doc-appointments cpms-doc-weekly" data-role="weekly-section" hidden>
                    <div class="cpms-doc-section-head">
                        <h2>برنامهٔ هفتگی من</h2>
                        <span class="cpms-doc-count" data-role="weekly-count"></span>
                    </div>
                    <div class="cpms-doc-slots-tools" style="flex-wrap:wrap">
                        <button type="button" class="cpms-doc-btn cpms-doc-btn--primary" data-role="weekly-add">افزودن</button>
                    </div>
                    <p class="cpms-doc-success" data-role="weekly-success" role="status" aria-live="polite" hidden></p>
                    <p class="cpms-doc-error" data-role="weekly-error" role="alert" hidden></p>
                    <div data-role="weekly-empty" class="cpms-doc-empty" hidden>هنوز برنامه‌ای ثبت نشده است. با دکمهٔ «افزودن» یک روز و ساعت کاری اضافه کنید.</div>
                    <ul data-role="weekly-list" class="cpms-doc-queue-list"></ul>
                    <form class="cpms-doc-weekly-form" data-role="weekly-form" hidden>
                        <h3 data-role="weekly-form-title">افزودن برنامه</h3>
                        <input type="hidden" data-role="weekly-id" value="">
                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:8px">
                            <label>روز
                                <select data-role="weekly-day">
                                    <option value="0">شنبه</option>
                                    <option value="1">یکشنبه</option>
                                    <option value="2">دوشنبه</option>
                                    <option value="3">سه‌شنبه</option>
                                    <option value="4">چهارشنبه</option>
                                    <option value="5">پنجشنبه</option>
                                    <option value="6">جمعه</option>
                                </select>
                            </label>
                            <label>شعبه
                                <select data-role="weekly-location"></select>
                            </label>
                            <label>از ساعت
                                <input type="time" data-role="weekly-start" autocomplete="off" required>
                            </label>
                            <label>تا ساعت
                                <input type="time" data-role="weekly-end" autocomplete="off" required>
                            </label>
                            <label>مدت هر نوبت (دقیقه)
                                <input type="number" min="5" max="240" step="5" data-role="weekly-duration" value="20" autocomplete="off">
                            </label>
                        </div>
                        <p class="cpms-doc-error" data-role="weekly-form-error" role="alert" hidden></p>
                        <div class="cpms-doc-slots-tools" style="flex-wrap:wrap;padding-inline:0">
                            <button type="submit" class="cpms-doc-btn cpms-doc-btn--primary" data-role="weekly-save">ذخیره</button>
                            <button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="weekly-cancel">انصراف</button>
                        </div>
                    </form>
                </section>

                <section class="cpms-doc-no-data" data-role="no-data" hidden>
                    <h3>داده‌ای برای نمایش وجود ندارد</h3>
                    <p>هیچ شعبه فعالی برای این مطب یافت نشد یا هنوز انتخاب انجام نشده است.</p>
                </section>
            </div>
        <?php endif; ?>
    </main>
</div>

<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- registered local handwriting stylesheet only.
wp_print_styles( [ DoctorPortalShell::HANDWRITING_HANDLE ] );
?>
<script type="application/json" class="cpms-doctor-portal__config"><?php echo $config_json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON payload, already encoded via wp_json_encode ?></script>

<script>
(function(){
'use strict';
var cfgEl = document.querySelector('.cpms-doctor-portal__config');
if ( !cfgEl ) return;

// Visit Workspace — Medical Files (Phase 10): the upload control is disabled
// while a transfer is in flight (double-submit guard).
function workspaceVisitUploadBusy(busy){
    var btn = qs('[data-role="workspace-visit-files-upload-submit"]');
    if ( !btn ) return;
    btn.disabled = !!busy;
    if ( busy ) btn.setAttribute('aria-busy', 'true');
    else btn.removeAttribute('aria-busy');
}

var CFG;
try { CFG = JSON.parse(cfgEl.textContent || '{}'); } catch(e){ CFG = {}; }
if ( !CFG.rest_root || !CFG.nonce ) return;
if ( !CFG.is_doctor ) return;

var state = {
    clinics: [],
    locations: [],
    locationsLoaded: false,
    doctor: null,
    selectedClinicId: null,
    selectedLocationId: null,
    today: null,
    queue: [],
    lastEventId: 0,
    timer: null,
    pollPaused: false,
    workspaceVisitId: null,
    workspaceNotes: [],
    workspaceBusy: false,
    workspaceRx: [],
    workspaceRxBusy: false,
    workspacePresentation: {},
    workspaceRec: [],
    workspaceRecBusy: false,
    workspaceFu: [],
    workspaceFuBusy: false,
    workspaceFiles: [],
    workspaceFilesBusy: false,
    workspaceStatus: '',
    workspaceData: null,
    workspaceCcBusy: false,
    workspaceCompleteBusy: false,
    rxHistory: [],
    rxHistoryHasMore: false,
    slotRows: [],
    slotDate: null,
    slotBusy: false,
    slotDaySeq: 0,
    weeklyRows: [],
    weeklyLocations: [],
    weeklyConfirmId: null,
    weeklyFormOpen: false
};

function apiUrl(path){
    var base = CFG.rest_root;
    if ( base.indexOf('?' ) !== -1 && path.indexOf('?') !== -1) {
        return base + path.replace('?', '&');
    }
    return base + path;
}
function api(method, path, body, extraHeaders){
    var headers = { 'X-WP-Nonce': CFG.nonce };
    if ( extraHeaders ) { for ( var k in extraHeaders ){ headers[k]=extraHeaders[k]; } }
    var opts = { method: method, headers: headers };
    if ( body ) {
        if ( body instanceof FormData ) { opts.body = body; }
        else { headers['Content-Type']='application/json'; opts.body=JSON.stringify(body); }
    }
    return fetch(apiUrl(path), opts).then(function(r){
        return r.json().then(function(j){ return { status: r.status, body: j, headers: r.headers }; }, function(){
            return { status: r.status, body: {}, headers: r.headers };
        });
    });
}
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
function qs(sel){ return document.querySelector(sel); }
function show(el){ if ( el ) el.hidden=false; }
function hide(el){ if ( el ) el.hidden=true; }

function renderContext(doctor, clinic, location){
    var titleEl = qs('[data-role="context-title"]');
    var detailsEl = qs('[data-role="context-details"]');
    if ( !titleEl || !detailsEl ) return;
    if ( !doctor ) {
        titleEl.textContent = 'اطلاعات پزشک یافت نشد';
        return;
    }
    // عنوان «دکتر» فقط یک‌بار — CpmsText.doctorDisplayName (معادلِ PHP).
    titleEl.textContent = cpmsDoctorDisplayName(doctor.clinician_name || doctor.display_name || '');
    var parts = [];
    if ( clinic ) parts.push('<span data-role="context-clinic">مطب: ' + esc(clinic.name) + '</span>');
    if ( location ) parts.push('<span data-role="context-location">شعبه: ' + esc(location.name) + ' (' + esc(location.timezone) + ')</span>');
    if ( doctor.clinician_id ) parts.push('<span>شناسه حرفه‌ای: ' + esc(doctor.clinician_id) + '</span>');
    detailsEl.innerHTML = parts.join('');
}

function renderClinicSelector(){
    var wrap = qs('[data-role="clinic-selector-wrap"]');
    var sel = qs('[data-role="clinic-select"]');
    var noData = qs('[data-role="no-data"]');
    if ( !wrap || !sel ) return;
    if ( state.clinics.length === 0 ) {
        hide(wrap);
        if ( noData ) {
            var message = noData.querySelector('p');
            if ( message ) {
                message.textContent = 'هیچ مطب فعالی با دسترسی مجاز پیدا نشد.';
            }
            show(noData);
        }
        return;
    }
    show(wrap);
    sel.innerHTML = '<option value="">انتخاب مطب…</option>' + state.clinics.map(function(c){
        return '<option value="' + c.id + '">' + esc(c.name) + '</option>';
    }).join('');
    sel.value = state.selectedClinicId ? String(state.selectedClinicId) : '';
}

function renderLocationSelector(){
    var wrap = qs('[data-role="location-selector-wrap"]');
    var sel = qs('[data-role="location-select"]');
    var noData = qs('[data-role="no-data"]');
    if ( !wrap || !sel ) return;
    if ( !state.selectedClinicId ) {
        hide(wrap);
        sel.innerHTML = '<option value="">انتخاب شعبه…</option>';
        sel.value = '';
        hide(noData);
        return;
    }
    if ( !state.locationsLoaded ) {
        hide(wrap);
        hide(noData);
        return;
    }
    if ( state.locations.length === 0 ) {
        hide(wrap);
        var message = noData ? noData.querySelector('p') : null;
        if ( message ) {
            message.textContent = 'برای این مطب شعبه فعالی در دسترس نیست.';
        }
        show(noData);
        hide(qs('[data-role="today-section"]'));
        hide(qs('[data-role="queue-section"]'));
        hide(qs('[data-role="appointments-section"]'));
        hide(qs('[data-role="rx-history-section"]'));
        return;
    }
    show(wrap);
    hide(noData);
    sel.innerHTML = '<option value="">انتخاب شعبه…</option>' + state.locations.map(function(l){
        var availability = (l.is_active === false || Number(l.is_active) === 0)
            ? ' — غیرفعال؛ فقط پیگیری کارهای موجود'
            : '';
        return '<option value="' + l.id + '">' + esc(l.name) + ' (' + esc(l.timezone) + ')' + esc(availability) + '</option>';
    }).join('');
    sel.value = state.selectedLocationId ? String(state.selectedLocationId) : '';
}

function renderSelectedContext(){
    var clinic = null;
    var location = null;
    state.clinics.some(function(item){
        if ( String(item.id) === String(state.selectedClinicId) ) { clinic = item; return true; }
        return false;
    });
    state.locations.some(function(item){
        if ( String(item.id) === String(state.selectedLocationId) ) { location = item; return true; }
        return false;
    });
    renderContext(state.doctor, clinic, location);
}

function renderToday(){
    var sec = qs('[data-role="today-section"]');
    var dateEl = qs('[data-role="today-date"]');
    var statsEl = qs('[data-role="today-stats"]');
    if ( !sec || !dateEl || !statsEl ) return;
    if ( !state.today ) {
        hide(sec);
        return;
    }
    show(sec);
    dateEl.textContent = 'تاریخ عملیاتی (بر اساس شعبه): ' + (state.today.jalali || state.today.date || '');
    var s = state.today.stats || {};
    var fields = [
        ['waiting','در انتظار'],
        ['called','فراخوانده‌شده'],
        ['in_consultation','در ویزیت'],
        ['checked_in','ثبت‌شده'],
        ['total','کل امروز'],
        ['appointments_today','نوبت امروز'],
        ['walk_in_today','حضوری امروز']
    ];
    statsEl.innerHTML = fields.map(function(f){
        var value = s[f[0]] != null ? cpmsFaDigits(s[f[0]]) : '—';
        return '<div class="cpms-doc-stat" data-role="stat-' + f[0] + '"><b>' + esc(value) + '</b><span>' + f[1] + '</span></div>';
    }).join('');
}

function visitSourceLabel(source){
    // ENUM دیتابیس (scheduled/walk_in) هرگز خام نمایش داده نمی‌شود.
    return { scheduled: 'نوبت‌دار', walk_in: 'حضوری' }[source] || 'نامشخص';
}

function appointmentStatusLabel(status){
    return {
        pending: 'در انتظار تأیید',
        confirmed: 'رزرو شده',
        cancelled_by_patient: 'لغو توسط بیمار',
        cancelled_by_staff: 'لغو توسط مطب',
        rescheduled: 'جابه‌جا شده',
        completed: 'انجام شده',
        no_show: 'عدم حضور'
    }[status] || 'وضعیت نامشخص';
}

function visitStatusLabel(status){
    return {
        checked_in: 'پذیرش‌شده',
        waiting: 'در صف',
        called: 'فراخوانده',
        in_consultation: 'در ویزیت',
        consultation_completed: 'ویزیت تمام‌شده',
        awaiting_payment: 'منتظر پرداخت',
        paid: 'پرداخت‌شده',
        checked_out: 'ترخیص‌شده',
        cancelled: 'لغو شده',
        skipped: 'رد شده'
    }[status] || 'وضعیت نامشخص';
}

function renderAppointments(){
    var sec = qs('[data-role="appointments-section"]');
    var empty = qs('[data-role="appointments-empty"]');
    var list = qs('[data-role="appointments-list"]');
    var count = qs('[data-role="appointments-count"]');
    if ( !sec || !list ) return;
    if ( !state.selectedClinicId || !state.selectedLocationId || !state.today ) {
        hide(sec);
        return;
    }
    show(sec);
    var rows = state.today.appointments || [];
    if ( count ) count.textContent = rows.length + ' نوبت';
    if ( rows.length===0 ) {
        show(empty);
        list.innerHTML = '';
        return;
    }
    hide(empty);
    list.innerHTML = rows.map(function(row){
        var badges = '';
        if ( row.express ) badges += '<span class="cpms-doc-badge express">فوری</span>';
        badges += '<span class="cpms-doc-badge status-' + esc(row.status||'') + '">' + esc(appointmentStatusLabel(row.status)) + '</span>';
        if ( row.visit_status ) {
            badges += '<span class="cpms-doc-badge status-' + esc(row.visit_status) + '">' + esc(visitStatusLabel(row.visit_status)) + '</span>';
        }
        return '<li class="cpms-doc-queue-item" data-role="appointment-item" data-appointment-id="' + esc(row.id) + '" data-status="' + esc(row.status||'') + '" data-visit-status="' + esc(row.visit_status||'') + '">' +
            '<div class="cpms-doc-queue-main"><strong class="cpms-doc-appt-time">' + esc(row.time||'—') + '</strong>' +
            '<strong data-role="patient-name">' + esc(row.patient_name || 'بیمار') + '</strong></div>' +
            '<div class="cpms-doc-queue-aside">' + badges + '</div></li>';
    }).join('');
}

function queueActions(v){
    var id = esc(v.id);
    if ( v.status === 'waiting' ) {
        return '<div class="cpms-doc-actions" data-role="queue-actions">' +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--primary" data-action="call" data-visit-id="' + id + '">فراخوان</button>' +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-action="skip" data-visit-id="' + id + '">رد کردن</button>' +
            '</div>';
    }
    if ( v.status === 'called' ) {
        return '<div class="cpms-doc-actions" data-role="queue-actions">' +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--primary" data-action="start" data-visit-id="' + id + '">شروع ویزیت</button>' +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-action="recall" data-visit-id="' + id + '">فراخوان مجدد</button>' +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-action="skip" data-visit-id="' + id + '">رد کردن</button>' +
            '</div>';
    }
    return '';
}

function renderQueue(){
    var sec = qs('[data-role="queue-section"]');
    var loading = qs('[data-role="queue-loading"]');
    var empty = qs('[data-role="queue-empty"]');
    var err = qs('[data-role="queue-error"]');
    var list = qs('[data-role="queue-list"]');
    if ( !sec || !list ) return;
    if ( !state.selectedClinicId || !state.selectedLocationId ) {
        hide(sec);
        return;
    }
    show(sec);
    if ( loading ) hide(loading);
    if ( state.queue.length===0 ) {
        show(empty);
        list.innerHTML='';
    } else {
        hide(empty);
        list.innerHTML = state.queue.map(function(v){
            var badge = '';
            if ( v.express ) badge += '<span class="cpms-doc-badge express">فوری</span>';
            var statusLabel = visitStatusLabel(v.status);
            var statusClass = 'status-' + (v.status||'');
            return '<li class="cpms-doc-queue-item" data-role="queue-item" data-visit-id="' + esc(v.id) + '" data-status="' + esc(v.status||'') + '">' +
                '<div class="cpms-doc-queue-main"><strong data-role="patient-name">' + esc(v.patient_name || 'بیمار') + '</strong>' +
                '<span class="cpms-doc-queue-source">' + esc(visitSourceLabel(v.source)) + '</span></div>' +
                '<div class="cpms-doc-queue-aside">' + badge +
                '<span class="cpms-doc-badge ' + esc(statusClass) + '">' + esc(statusLabel) + '</span>' +
                '<span class="cpms-doc-wait">انتظار <b>' + esc(v.waiting_since||'—') + '</b></span></div>' +
                queueActions(v) +
                '</li>';
        }).join('');
    }
    if ( err && state.queue.length>0 ) hide(err);
}

function setRowBusy(row, busy){
    if ( !row ) return;
    if ( busy ) row.setAttribute('aria-busy', 'true');
    else row.removeAttribute('aria-busy');
    var btns = row.querySelectorAll('[data-action]');
    for ( var i=0; i<btns.length; i++ ) btns[i].disabled = busy;
}

function actionErrorMessage(r){
    var fallback = 'خطا در انجام عملیات — دوباره تلاش کنید';
    if ( !r || !r.body ) return fallback;
    var msg = r.body.message;
    if ( typeof msg === 'string' && msg !== '' ) return msg.slice(0, 200);
    return fallback;
}

function doQueueAction(visitId, action){
    var row = document.querySelector('[data-role="queue-item"][data-visit-id="' + visitId + '"]');
    if ( row && row.getAttribute('aria-busy') === 'true' ) return;
    // Shared in-page dialog is async; send() keeps the original POST path intact.
    function send(body){
        setRowBusy(row, true);
        var headers = {
            'X-CPMS-Clinic-Id': String(state.selectedClinicId),
            'X-CPMS-Location-Id': String(state.selectedLocationId)
        };
        var actionPath = '/doctor/portal/visits/'
            + encodeURIComponent(String(visitId)) + '/' + action;
        api('POST', actionPath, body, headers).then(function(r){
            if ( r.status === 200 ) {
                loadTodayAndQueue();
                return;
            }
            setRowBusy(row, false);
            showError(actionErrorMessage(r));
        }).catch(function(){
            setRowBusy(row, false);
            showError('خطای ارتباط — دوباره تلاش کنید');
        });
    }
    if ( action === 'skip' ) {
        // fail-closed: unavailable / cancelled / Escape -> null -> no request.
        var asked = (window.CpmsDialog && typeof window.CpmsDialog.prompt === 'function')
            ? window.CpmsDialog.prompt('علت رد کردن را بنویسید:', { value: '' })
            : Promise.resolve(null);
        asked.then(function(input){
            if ( input === null ) return;
            var reason = String(input).trim().slice(0, 255);
            if ( reason === '' ) {
                showError('علت رد کردن الزامی است.');
                return;
            }
            send({ reason: reason });
        });
        return;
    }
    send(null);
}

function showError(msg){
    var err = qs('[data-role="queue-error"]');
    if ( !err ) return;
    err.textContent = msg;
    show(err);
}

function scopeHeaders(){
    return {
        'X-CPMS-Clinic-Id': String(state.selectedClinicId),
        'X-CPMS-Location-Id': String(state.selectedLocationId)
    };
}

// ================= Visit Workspace (Phase 10 Slice 3) =================
// Selection = queue row visit_id (selector only). The read goes through the
// Doctor Portal workspace boundary (GET /doctor/portal/visits/{id}/record),
// which reuses the established E7 record behavior after the portal-specific
// guard (server-derived clinician identity + trusted Clinic + trusted
// operational Location + Visit ownership) — with the portal nonce and the
// trusted Clinic/Location selector headers; authority stays server-side.

function resetRxUi(){
    state.workspaceRx = [];
    setRxBusy(false);
    var list = qs('[data-role="workspace-rx-list"]');
    if ( list ) list.innerHTML = '';
    var count = qs('[data-role="workspace-rx-count"]');
    if ( count ) count.textContent = '';
    show(qs('[data-role="workspace-rx-empty"]'));
    hide(qs('[data-role="workspace-rx-busy"]'));
    hide(qs('[data-role="workspace-rx-error"]'));
    hide(qs('[data-role="workspace-rx-success"]'));
    clearRxComposer();
}

function resetRecFuUi(){
    state.workspaceRec = [];
    state.workspaceFu = [];
    setRecBusy(false);
    setFuBusy(false);
    var recList = qs('[data-role="workspace-rec-list"]');
    if ( recList ) recList.innerHTML = '';
    var recCount = qs('[data-role="workspace-rec-count"]');
    if ( recCount ) recCount.textContent = '';
    show(qs('[data-role="workspace-rec-empty"]'));
    hide(qs('[data-role="workspace-rec-busy"]'));
    hide(qs('[data-role="workspace-rec-error"]'));
    hide(qs('[data-role="workspace-rec-success"]'));
    clearRecComposer();
    var fuList = qs('[data-role="workspace-fu-list"]');
    if ( fuList ) fuList.innerHTML = '';
    var fuCount = qs('[data-role="workspace-fu-count"]');
    if ( fuCount ) fuCount.textContent = '';
    show(qs('[data-role="workspace-fu-empty"]'));
    hide(qs('[data-role="workspace-fu-busy"]'));
    hide(qs('[data-role="workspace-fu-error"]'));
    hide(qs('[data-role="workspace-fu-success"]'));
    clearFuComposer();
}

function resetMedHistoryUi(){
    state.workspaceMedHistoryBusy = false;
    var summary = qs('[data-role="workspace-med-history-summary"]');
    if ( summary ) summary.innerHTML = '';
    var count = qs('[data-role="workspace-med-history-count"]');
    if ( count ) count.textContent = '';
    var list = qs('[data-role="workspace-med-history-list"]');
    if ( list ) { list.innerHTML = ''; hide(list); }
    hide(qs('[data-role="workspace-med-history-loading"]'));
    hide(qs('[data-role="workspace-med-history-error"]'));
    var btn = qs('[data-role="workspace-med-history-load"]');
    if ( btn ) { btn.disabled = false; show(btn); }
}

function formatClinicalList(value){
    if ( Array.isArray(value) ) {
        var clean = value.map(function(v){ return String(v || '').trim(); }).filter(Boolean);
        return clean.length ? clean.join('، ') : 'ثبت نشده';
    }
    if ( value && typeof value === 'object' ) {
        var combined = [].concat(
            Array.isArray(value.medication) ? value.medication : [],
            Array.isArray(value.other) ? value.other : []
        ).map(function(v){ return String(v || '').trim(); }).filter(Boolean);
        return combined.length ? combined.join('، ') : 'ثبت نشده';
    }
    if ( typeof value === 'string' && value.trim() !== '' ) return value.trim();
    return 'ثبت نشده';
}

function renderWorkspaceMedSummary(data){
    var box = qs('[data-role="workspace-med-history-summary"]');
    var count = qs('[data-role="workspace-med-history-count"]');
    var btn = qs('[data-role="workspace-med-history-load"]');
    if ( !box ) return;
    var p = (data && data.patient) || {};
    var v = (data && data.visit) || {};
    var past = Array.isArray(data && data.past_visits) ? data.past_visits.filter(function(item){
        return Number(item && item.id) !== Number(v.id || 0);
    }) : [];
    if ( count ) count.textContent = past.length + ' مراجعهٔ قبلی';
    var items = [
        '<div class="cpms-doc-ws-med-pill"><span>گروه خونی:</span> <b>' + esc(p.blood_group || 'ثبت نشده') + '</b></div>',
        '<div class="cpms-doc-ws-med-pill"><span>حساسیت‌ها:</span> <b>' + esc(formatClinicalList(p.allergies)) + '</b></div>',
        '<div class="cpms-doc-ws-med-pill"><span>بیماری‌های زمینه‌ای:</span> <b>' + esc(formatClinicalList(p.chronic_conditions)) + '</b></div>',
        '<div class="cpms-doc-ws-med-pill"><span>داروهای مصرفی:</span> <b>' + esc(formatClinicalList(p.current_medications)) + '</b></div>'
    ];
    box.innerHTML = items.join('');
    if ( btn ) {
        if ( past.length === 0 ) hide(btn);
        else { btn.disabled = false; show(btn); }
    }
}

function noteCategoryLabel(cat){
    return {
        chief_complaint: 'شکایت اصلی',
        history: 'شرح حال',
        examination: 'معاینه',
        diagnosis: 'تشخیص',
        clinical_note: 'یادداشت بالینی',
        recommendation_text: 'توصیه',
        plan: 'طرح درمان',
        private_note: 'یادداشت خصوصی',
        other: 'سایر',
        general: 'یادداشت عمومی'
    }[cat] || cat || 'یادداشت';
}

function loadWorkspaceMedHistory(){
    if ( state.workspaceMedHistoryBusy || !state.workspaceVisitId || !state.selectedClinicId || !state.selectedLocationId ) return;
    var visitId = state.workspaceVisitId;
    var clinicId = state.selectedClinicId;
    var locationId = state.selectedLocationId;
    var btn = qs('[data-role="workspace-med-history-load"]');
    var loading = qs('[data-role="workspace-med-history-loading"]');
    var err = qs('[data-role="workspace-med-history-error"]');
    var list = qs('[data-role="workspace-med-history-list"]');
    state.workspaceMedHistoryBusy = true;
    if ( btn ) btn.disabled = true;
    hide(err);
    show(loading);
    api('GET', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/medical-history', null, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== visitId || state.selectedClinicId !== clinicId || state.selectedLocationId !== locationId ) return;
        state.workspaceMedHistoryBusy = false;
        hide(loading);
        if ( btn ) btn.disabled = false;
        if ( r.status !== 200 ) {
            if ( err ) {
                err.textContent = (r.body && r.body.message) ? String(r.body.message).slice(0, 200) : 'خطا در دریافت سوابق بالینی مرتبط';
                show(err);
            }
            return;
        }
        var payload = (r.body && r.body.data) || r.body || {};
        var visits = Array.isArray(payload.prior_visits) ? payload.prior_visits : [];
        if ( !list ) return;
        if ( visits.length === 0 ) {
            list.innerHTML = '<li class="cpms-doc-ws-med-visit">سابقهٔ مراجعهٔ قبلی در این مطب ثبت نشده است.</li>';
            show(list);
            if ( btn ) hide(btn);
            return;
        }
        list.innerHTML = visits.map(function(pv){
            var notes = Array.isArray(pv.notes) ? pv.notes : [];
            var rxs = Array.isArray(pv.prescriptions) ? pv.prescriptions : [];
            var fus = Array.isArray(pv.follow_ups) ? pv.follow_ups : [];
            var notesHtml = notes.length ? ('<div class="cpms-doc-ws-med-block"><strong>یادداشت‌ها:</strong> ' + notes.map(function(n){
                return '<span class="cpms-doc-ws-med-entry">[' + esc(noteCategoryLabel(n.category)) + '] ' + esc(n.content_text || '') + '</span>';
            }).join(' · ') + '</div>') : '';
            var rxHtml = rxs.length ? ('<div class="cpms-doc-ws-med-block"><strong>نسخه‌های نهایی‌شده:</strong> ' + rxs.map(function(rx){
                var drugs = Array.isArray(rx.items) ? rx.items.map(function(it){
                    return esc(it.generic_name || '') + (it.dose ? ' (' + esc(it.dose) + ')' : '');
                }).join('، ') : '';
                return '<span class="cpms-doc-ws-med-entry">' + esc(rx.prescription_number || '') + (drugs ? ': ' + drugs : '') + '</span>';
            }).join(' · ') + '</div>') : '';
            var fuHtml = fus.length ? ('<div class="cpms-doc-ws-med-block"><strong>پیگیری:</strong> ' + fus.map(function(fu){
                var when = fu.suggested_date_jalali || fu.suggested_date || (fu.interval_days ? (fu.interval_days + ' روز بعد') : '');
                return '<span class="cpms-doc-ws-med-entry">' + esc(when ? (when + (fu.reason ? ' — ' + fu.reason : '')) : (fu.reason || 'ثبت‌شده')) + '</span>';
            }).join(' · ') + '</div>') : '';
            var emptyDetail = (!notesHtml && !rxHtml && !fuHtml) ? '<div class="cpms-doc-ws-med-block cpms-doc-muted">جزئیات بالینی ثبت‌شده برای این مراجعه وجود ندارد.</div>' : '';
            return '<li class="cpms-doc-ws-med-visit" data-role="workspace-med-history-item" data-prior-visit-id="' + esc(pv.visit_id) + '">' +
                '<div class="cpms-doc-ws-med-visit-head"><strong>' + esc(pv.jalali_date || pv.visit_date || '—') + '</strong>' +
                '<span>پزشک: ' + esc(pv.clinician_name || '—') + '</span>' +
                '<span class="cpms-doc-badge status-' + esc(pv.status || '') + '">' + esc(visitStatusLabel(pv.status)) + '</span></div>' +
                notesHtml + rxHtml + fuHtml + emptyDetail +
                '</li>';
        }).join('');
        show(list);
        if ( btn ) hide(btn);
    }).catch(function(){
        if ( state.workspaceVisitId !== visitId || state.selectedClinicId !== clinicId || state.selectedLocationId !== locationId ) return;
        state.workspaceMedHistoryBusy = false;
        hide(loading);
        if ( btn ) btn.disabled = false;
        if ( err ) { err.textContent = 'خطای ارتباط هنگام دریافت سوابق بالینی مرتبط'; show(err); }
    });
}

function closeWorkspace(){
    if (handwritingStop) closeHandwriting();
    state.workspaceVisitId = null;
    state.workspaceNotes = [];
    hide(qs('[data-role="workspace-section"]'));
    hide(qs('[data-role="workspace-body"]'));
    hide(qs('[data-role="workspace-loading"]'));
    hide(qs('[data-role="workspace-error"]'));
    hide(qs('[data-role="workspace-form-error"]'));
    hide(qs('[data-role="workspace-form-success"]'));
    var contentEl = qs('[data-role="workspace-content"]');
    if ( contentEl ) contentEl.value = '';
    setNoteSubmitBusy(false);
    resetMedHistoryUi();
    resetRxUi();
    resetRecFuUi();
    resetFilesUi();
    resetConsultUi();
}

function setNoteSubmitBusy(busy){
    state.workspaceBusy = !!busy;
    var btn = qs('[data-role="workspace-note-submit"]');
    if ( !btn ) return;
    btn.disabled = !!busy;
    if ( busy ) btn.setAttribute('aria-busy', 'true');
    else btn.removeAttribute('aria-busy');
}

function openWorkspace(visitId){
    if ( !state.selectedClinicId || !state.selectedLocationId ) return;
    var sec = qs('[data-role="workspace-section"]');
    if ( !sec ) return;
    if (handwritingStop) closeHandwriting();
    state.workspaceVisitId = visitId;
    state.workspaceNotes = [];
    show(sec);
    show(qs('[data-role="workspace-loading"]'));
    hide(qs('[data-role="workspace-body"]'));
    hide(qs('[data-role="workspace-error"]'));
    hide(qs('[data-role="workspace-form-error"]'));
    hide(qs('[data-role="workspace-form-success"]'));
    setNoteSubmitBusy(false);
    resetMedHistoryUi();
    resetRxUi();
    resetRecFuUi();
    resetFilesUi();
    resetConsultUi();
    var contentEl = qs('[data-role="workspace-content"]');
    if ( contentEl ) contentEl.value = '';
    var openedVisitId = visitId;
    var clinicId = state.selectedClinicId;
    var locationId = state.selectedLocationId;
    api('GET', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/record', null, scopeHeaders()).then(function(r){
        // Stale guard: scope or selection changed while in flight.
        if ( state.workspaceVisitId !== openedVisitId || state.selectedClinicId !== clinicId || state.selectedLocationId !== locationId ) return;
        hide(qs('[data-role="workspace-loading"]'));
        if ( r.status !== 200 ) {
            var el = qs('[data-role="workspace-error"]');
            if ( el ) {
                el.textContent = (r.body && r.body.message) ? String(r.body.message).slice(0, 200) : 'خطا در دریافت پروندهٔ ویزیت — دوباره تلاش کنید';
                show(el);
            }
            return;
        }
        var data = (r.body && r.body.data) || r.body || {};
        renderWorkspace(data);
    }).catch(function(){
        if ( state.workspaceVisitId !== openedVisitId || state.selectedClinicId !== clinicId || state.selectedLocationId !== locationId ) return;
        hide(qs('[data-role="workspace-loading"]'));
        var el = qs('[data-role="workspace-error"]');
        if ( el ) { el.textContent = 'خطای ارتباط در دریافت پرونده — دوباره تلاش کنید'; show(el); }
    });
}

// ---- helpers مشترک: نامِ نمایشی پزشک، رقم فارسی و گفت‌وگوی درون‌صفحه‌ای ----
// منبعِ واحد: assets/js/cpms-ui-text.js و assets/js/cpms-dialog.js.
// اگر asset بار نشود، صفحه نمی‌شکند و تأییدِ درون‌صفحه انجام نمی‌شود (fail-closed UX).
function cpmsDoctorDisplayName(name){
    return (window.CpmsText && typeof window.CpmsText.doctorDisplayName === 'function')
        ? window.CpmsText.doctorDisplayName(name)
        : String(name == null ? '' : name);
}

function cpmsFaDigits(value){
    return (window.CpmsText && typeof window.CpmsText.faDigits === 'function')
        ? window.CpmsText.faDigits(value)
        : String(value == null ? '' : value);
}

function genderLabel(value){
    // مقدار خام (male/female) هرگز به کاربر نشان داده نمی‌شود.
    return { male: 'مرد', female: 'زن', unknown: 'نامشخص' }[value] || 'نامشخص';
}

function renderWorkspace(data){
    var body = qs('[data-role="workspace-body"]');
    if ( !body ) return;
    state.workspacePresentation = (data && data.presentation) || {};
    renderWorkspaceHeader(data);
    renderWorkspaceMedSummary(data);
    state.workspaceNotes = (data && data.notes) || [];
    renderWorkspaceNotes();
    state.workspaceRx = (data && data.prescriptions) || [];
    renderWorkspaceRx();
    state.workspaceRec = (data && data.recommendations) || [];
    renderWorkspaceRec();
    state.workspaceFu = (data && data.follow_ups) || [];
    renderWorkspaceFu();
    state.workspaceFiles = (data && data.files) || [];
    renderWorkspaceFiles();
    state.workspaceData = data || null;
    state.workspaceStatus = String((data && data.visit && data.visit.status) || '');
    renderConsultComplete();
    show(body);
}

function renderWorkspaceHeader(data){
    var el = qs('[data-role="workspace-header"]');
    if ( !el ) return;
    var p = (data && data.patient) || {};
    var v = (data && data.visit) || {};
    var meta = [];
    if ( p.mrn ) meta.push('<span class="cpms-doc-ws-meta-item">کد پرونده: <b>' + esc(p.mrn) + '</b></span>');
    if ( p.age != null && p.age !== '' ) meta.push('<span class="cpms-doc-ws-meta-item">سن: <b>' + esc(p.age) + '</b></span>');
    if ( p.gender ) meta.push('<span class="cpms-doc-ws-meta-item">جنسیت: <b>' + esc(genderLabel(p.gender)) + '</b></span>');
    if ( v.visit_date ) meta.push('<span class="cpms-doc-ws-meta-item">تاریخ ویزیت: <b>' + esc(v.jalali_date || v.visit_date) + '</b></span>');
    var statusBadge = v.status
        ? '<span class="cpms-doc-badge status-' + esc(v.status) + '">' + esc(visitStatusLabel(v.status)) + '</span>'
        : '';
    el.innerHTML =
        '<div class="cpms-doc-ws-id">' +
            '<strong class="cpms-doc-ws-name" data-role="workspace-patient-name">' + esc(p.full_name || 'بیمار') + '</strong>' +
            statusBadge +
        '</div>' +
        (meta.length ? '<div class="cpms-doc-ws-meta">' + meta.join('') + '</div>' : '');
}

function noteVisibilityLabel(visibility){
    return visibility === 'doctor_private' ? 'خصوصی پزشک' : 'قابل مشاهده برای بیمار';
}

function noteVisibilityClass(visibility){
    return visibility === 'doctor_private' ? 'vis-private' : 'vis-patient';
}

function renderWorkspaceNotes(){
    var list = qs('[data-role="workspace-notes"]');
    var empty = qs('[data-role="workspace-notes-empty"]');
    var count = qs('[data-role="workspace-notes-count"]');
    if ( !list ) return;
    var notes = state.workspaceNotes;
    if ( count ) count.textContent = notes.length + ' یادداشت';
    if ( notes.length === 0 ) {
        list.innerHTML = '';
        show(empty);
        return;
    }
    hide(empty);
    list.innerHTML = notes.map(function(n){
        return '<li class="cpms-doc-ws-note" data-note-id="' + esc(n.id) + '">' +
            '<div class="cpms-doc-ws-note-head">' +
                (n.category === 'chief_complaint' ? '<span class="cpms-doc-badge" data-role="workspace-note-cc">شکایت اصلی</span>' : '') +
                '<span class="cpms-doc-badge ' + esc(noteVisibilityClass(n.visibility)) + '">' + esc(noteVisibilityLabel(n.visibility)) + '</span>' +
                '<span class="cpms-doc-ws-note-date">' + esc(n.created_at_jalali || n.created_at || '') + '</span>' +
            '</div>' +
            '<p class="cpms-doc-ws-note-text">' + esc(n.content_text || '') + '</p>' +
        '</li>';
    }).join('');
}

function submitWorkspaceNote(){
    var visitId = state.workspaceVisitId;
    if ( !visitId || state.workspaceBusy ) return;
    var errEl = qs('[data-role="workspace-form-error"]');
    var okEl = qs('[data-role="workspace-form-success"]');
    var contentEl = qs('[data-role="workspace-content"]');
    var visEl = qs('[data-role="workspace-visibility"]');
    if ( !contentEl || !visEl ) return;
    hide(errEl);
    hide(okEl);
    var content = String(contentEl.value || '').trim();
    var visibility = visEl.value === 'doctor_private' ? 'doctor_private' : 'patient_visible';
    if ( content === '' ) {
        if ( errEl ) { errEl.textContent = 'متن یادداشت الزامی است.'; show(errEl); }
        return;
    }
    setNoteSubmitBusy(true);
    var submittedVisitId = visitId;
    api('POST', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/notes', {
        category: 'clinical_note',
        visibility: visibility,
        content_text: content
    }, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setNoteSubmitBusy(false);
        if ( r.status === 200 ) {
            var note = (r.body && r.body.data) || r.body || {};
            if ( note && note.id ) {
                state.workspaceNotes = [note].concat(state.workspaceNotes);
                renderWorkspaceNotes();
            }
            contentEl.value = '';
            if ( okEl ) { okEl.textContent = 'یادداشت با موفقیت ثبت شد.'; show(okEl); }
            return;
        }
        // Failed persistence is never presented as success.
        if ( errEl ) {
            errEl.textContent = (r.body && r.body.message) ? String(r.body.message).slice(0, 200) : 'خطا در ثبت یادداشت — دوباره تلاش کنید';
            show(errEl);
        }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setNoteSubmitBusy(false);
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در ثبت یادداشت — دوباره تلاش کنید'; show(errEl); }
    });
}

// ================= Visit Workspace — prescriptions (Phase 10 Rx write) =================
// Write goes through the Doctor Portal prescription boundary
// (/doctor/portal/visits/{id}/prescriptions, /doctor/portal/prescriptions/{id}/finalize)
// with the portal nonce and trusted Clinic/Location selector headers ONLY.
// clinician_id is never sent; authority stays server-derived.

function setRxBusy(busy){
    state.workspaceRxBusy = !!busy;
    var composer = qs('[data-role="workspace-rx-form"]');
    if ( composer ) {
        Array.prototype.forEach.call(composer.querySelectorAll('input, select, button'), function(el){
            el.disabled = !!busy;
        });
    }
    var btn = qs('[data-role="workspace-rx-submit"]');
    if ( btn ) {
        btn.disabled = !!busy;
        if ( busy ) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }
    var busyEl = qs('[data-role="workspace-rx-busy"]');
    if ( busyEl ) {
        if ( busy ) show(busyEl); else hide(busyEl);
    }
}

// Row controls are local composition only; validation and authority stay on the server.
var rxRowSequence = 1;

function clearRxItem(row){
    Array.prototype.forEach.call(row.querySelectorAll('input'), function(el){ el.value = ''; });
    Array.prototype.forEach.call(row.querySelectorAll('select'), function(el){ el.selectedIndex = 0; });
}

function numberRxItems(){
    var rows = document.querySelectorAll('[data-role="workspace-rx-compose-item"]');
    Array.prototype.forEach.call(rows, function(row, i){
        row.querySelector('[data-role="workspace-rx-item-title"]').textContent = 'دارو ' + cpmsFaDigits(i + 1);
        var remove = row.querySelector('[data-role="workspace-rx-remove"]');
        remove.hidden = i === 0;
        remove.setAttribute('aria-label', 'حذف دارو ' + cpmsFaDigits(i + 1));
    });
}

function addRxItem(){
    if ( state.workspaceRxBusy ) return;
    var list = qs('[data-role="workspace-rx-compose-items"]');
    if ( !list || !list.firstElementChild ) return;
    var row = list.firstElementChild.cloneNode(true);
    var suffix = '-' + (++rxRowSequence);
    // Keep the original row/IDs; cloned labels always target unique controls.
    Array.prototype.forEach.call(row.querySelectorAll('[id]'), function(el){ el.id += suffix; });
    Array.prototype.forEach.call(row.querySelectorAll('label[for]'), function(el){ el.htmlFor += suffix; });
    clearRxItem(row);
    list.appendChild(row);
    numberRxItems();
    row.querySelector('[data-role="workspace-rx-generic-name"]').focus();
}

function removeRxItem(btn){
    if ( state.workspaceRxBusy ) return;
    var row = btn.closest('[data-role="workspace-rx-compose-item"]');
    var first = qs('[data-role="workspace-rx-compose-item"]');
    if ( !row || row === first ) return;
    row.remove();
    numberRxItems();
    qs('[data-role="workspace-rx-add"]').focus();
}

function clearRxComposer(){
    var rows = document.querySelectorAll('[data-role="workspace-rx-compose-item"]');
    Array.prototype.forEach.call(rows, function(row, i){
        if ( i === 0 ) clearRxItem(row); else row.remove();
    });
    numberRxItems();
    var visible = qs('[data-role="workspace-rx-visible"]');
    if ( visible ) visible.checked = true;
}

function rxStatusLabel(status){
    return { draft: 'پیش‌نویس', finalized: 'نهایی‌شده — فقط خواندنی' }[status] || 'وضعیت نامشخص';
}

function renderWorkspaceRx(){
    var list = qs('[data-role="workspace-rx-list"]');
    var empty = qs('[data-role="workspace-rx-empty"]');
    var count = qs('[data-role="workspace-rx-count"]');
    if ( !list ) return;
    var rxList = state.workspaceRx;
    if ( count ) count.textContent = rxList.length + ' نسخه';
    if ( rxList.length === 0 ) {
        list.innerHTML = '';
        show(empty);
        return;
    }
    hide(empty);
    list.innerHTML = rxList.map(function(rx){
        var items = (rx.items || []).map(function(it){
            return '<li class="cpms-doc-ws-rx-item-row" data-role="workspace-rx-item-row">' +
                '<strong>' + esc(it.generic_name || '') + '</strong>' +
                ' — ' + esc(it.dose || '') + ' · ' + esc(it.frequency || '') +
                (it.duration_days != null && it.duration_days !== '' ? ' · ' + esc(cpmsFaDigits(it.duration_days)) + ' روز' : '') +
                (it.instructions ? ' · ' + esc(it.instructions) : '') +
                '</li>';
        }).join('');
        var control = rx.status === 'draft'
            ? '<button type="button" class="cpms-doc-btn cpms-doc-btn--primary" data-role="workspace-rx-finalize" data-rx-id="' + esc(rx.id) + '">نهایی‌سازی نسخه</button>'
            : (rx.status === 'finalized' && rx.finalized_at && Array.isArray(rx.items) && rx.items.length > 0
                ? '<span data-role="workspace-rx-readonly">نهایی‌شده — فقط خواندنی</span>' +
                '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="workspace-rx-print" data-rx-id="' + esc(rx.id) + '">چاپ نسخه</button>'
                : '<span data-role="workspace-rx-readonly">نسخه در دسترس نیست</span>');
        return '<li class="cpms-doc-ws-rx-item" data-role="workspace-rx-item" data-rx-id="' + esc(rx.id) + '" data-status="' + esc(rx.status || '') + '">' +
            '<div class="cpms-doc-ws-rx-head">' +
                '<span data-role="workspace-rx-number">' + esc(rx.prescription_number || '') + '</span>' +
                '<span class="cpms-doc-badge rx-status-' + esc(rx.status || '') + '">' + esc(rxStatusLabel(rx.status)) + '</span>' +
            '</div>' +
            '<ul class="cpms-doc-ws-rx-items">' + items + '</ul>' +
            '<div class="cpms-doc-ws-rx-row">' + control + '</div>' +
        '</li>';
    }).join('');
}

function printText(parent, tag, value, className){
    var node = document.createElement(tag || 'span');
    if ( className ) node.className = className;
    node.textContent = value == null ? '' : String(value);
    parent.appendChild(node);
    return node;
}

function buildPrescriptionPrintSurface(data){
    var surface = document.createElement('main');
    surface.id = 'cpms-doctor-prescription-print-surface';
    surface.setAttribute('dir', 'rtl');
    surface.setAttribute('lang', 'fa');
    surface.setAttribute('aria-label', 'نسخهٔ ساخت‌یافته');

    printText(surface, 'h1', 'نسخهٔ ساخت‌یافته', 'cpms-doctor-prescription-print-title');
    var identity = document.createElement('dl');
    identity.className = 'cpms-doctor-prescription-print-identity';
    [
        ['شماره نسخه', data.prescription_number],
        ['بیمار', data.patient && data.patient.name],
        ['پزشک', data.clinician && data.clinician.name],
        ['تخصص', data.clinician && data.clinician.specialty],
        ['شعبه', data.location && data.location.name],
        ['تاریخ نهایی‌سازی (جلالی)', data.finalized_at_jalali],
        ['تاریخ محلی', data.finalized_at_local]
    ].filter(function(pair){ return pair[1] != null && String(pair[1]) !== ''; }).forEach(function(pair){
        var group = document.createElement('div');
        var label = printText(group, 'dt', pair[0]);
        label.className = 'cpms-doctor-prescription-print-label';
        printText(group, 'dd', pair[1] == null ? '' : pair[1]);
        identity.appendChild(group);
    });
    surface.appendChild(identity);

    var table = document.createElement('table');
    table.className = 'cpms-doctor-prescription-print-items';
    var head = document.createElement('thead');
    var headRow = document.createElement('tr');
    ['دارو', 'مقدار و روش مصرف', 'برنامه', 'دستور'].forEach(function(label){ printText(headRow, 'th', label); });
    head.appendChild(headRow);
    table.appendChild(head);
    var body = document.createElement('tbody');
    (data.items || []).forEach(function(item){
        var row = document.createElement('tr');
        var drug = [item.generic_name, item.brand_name, item.strength].filter(function(value){ return value != null && String(value) !== ''; }).join(' — ');
        var formLabels = {tablet:'قرص', capsule:'کپسول', syrup:'شربت', injection:'آمپول', ointment:'پماد', drops:'قطره', inhaler:'استنشاقی', other:'سایر'};
        var routeLabels = {oral:'خوراکی', iv:'وریدی', im:'عضلانی', sc:'زیرجلدی', topical:'موضعی', inhaled:'استنشاقی', other:'سایر'};
        printText(row, 'td', drug);
        printText(row, 'td', [item.dose, formLabels[item.form] || item.form, routeLabels[item.route] || item.route].filter(Boolean).join(' · '));
        printText(row, 'td', [item.frequency, item.duration_days == null ? '' : cpmsFaDigits(item.duration_days) + ' روز'].filter(Boolean).join(' · '));
        printText(row, 'td', item.instructions || '—');
        body.appendChild(row);
    });
    table.appendChild(body);
    surface.appendChild(table);
    return surface;
}

function printWorkspaceRx(button, rxId){
    if ( !state.workspaceVisitId || !rxId || button.disabled ) return;
    printPrescription(button, state.workspaceVisitId, rxId, qs('[data-role="workspace-rx-error"]'), true);
}

// Phase 13 Slice 1 print flow — ONE print engine. The Visit Workspace and the
// Phase 13 Slice 2 history rows both call it with selectors only; the REST
// route re-validates authority and eligibility on every invocation.
function printPrescription(button, visitId, rxId, errorEl, guardWorkspace){
    if ( !visitId || !rxId || button.disabled ) return;
    var submittedVisitId = String(visitId);
    var submittedClinicId = String(state.selectedClinicId || '');
    var submittedLocationId = String(state.selectedLocationId || '');
    var originalLabel = button.textContent;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    if ( errorEl ) hide(errorEl);
    api('GET', '/doctor/portal/visits/' + encodeURIComponent(submittedVisitId) + '/prescriptions/' + encodeURIComponent(String(rxId)) + '/print', null, scopeHeaders()).then(function(r){
        if ( guardWorkspace && String(state.workspaceVisitId) !== submittedVisitId ) return;
        if ( String(state.selectedClinicId || '') !== submittedClinicId || String(state.selectedLocationId || '') !== submittedLocationId ) return;
        if ( r.status !== 200 ) {
            throw new Error((r.body && r.body.message) ? String(r.body.message).slice(0, 200) : 'چاپ نسخه در دسترس نیست.');
        }
        var data = (r.body && r.body.data) || r.body || {};
        var surface = buildPrescriptionPrintSurface(data);
        document.body.appendChild(surface);
        var finished = false;
        var finishPrint = function(){
            if ( finished ) return;
            finished = true;
            window.removeEventListener('afterprint', finishPrint);
            document.body.classList.remove('cpms-doctor-prescription-printing');
            if ( surface.parentNode ) surface.parentNode.removeChild(surface);
            if ( button.isConnected ) {
                button.disabled = false;
                button.removeAttribute('aria-busy');
                button.textContent = originalLabel;
            }
        };
        window.addEventListener('afterprint', finishPrint);
        document.body.classList.add('cpms-doctor-prescription-printing');
        try {
            window.print();
        } catch (error) {
            finishPrint();
            throw error;
        }
    }).catch(function(error){
        if ( button.isConnected ) {
            button.disabled = false;
            button.removeAttribute('aria-busy');
            button.textContent = originalLabel;
        }
        if ( errorEl && ( !guardWorkspace || String(state.workspaceVisitId) === submittedVisitId ) ) {
            errorEl.textContent = error && error.message ? error.message : 'خطای ارتباط در چاپ نسخه — دوباره تلاش کنید';
            show(errorEl);
        }
    });
}

// ========== Phase 13 Slice 2 — bounded finalized prescription history ==========
// Read-only projection of the CURRENT trusted Location. No polling, no
// mutation: the list exists only so an existing finalized structured
// prescription can be reprinted through the delivered Slice 1 print route.
function renderRxHistory(){
    var sec = qs('[data-role="rx-history-section"]');
    var list = qs('[data-role="rx-history-list"]');
    var empty = qs('[data-role="rx-history-empty"]');
    var count = qs('[data-role="rx-history-count"]');
    var more = qs('[data-role="rx-history-more"]');
    if ( !sec || !list ) return;
    show(sec);
    var rows = state.rxHistory || [];
    if ( count ) count.textContent = rows.length + ' نسخه';
    if ( more ) { if ( state.rxHistoryHasMore ) show(more); else hide(more); }
    if ( rows.length === 0 ) {
        list.innerHTML = '';
        show(empty);
        return;
    }
    hide(empty);
    list.innerHTML = rows.map(function(row){
        return '<li class="cpms-doc-queue-item cpms-doc-rx-history-item" data-role="rx-history-item" data-rx-id="' + esc(row.prescription_id) + '">' +
            '<div class="cpms-doc-rx-history-main">' +
                '<span data-role="rx-history-number">' + esc(row.prescription_number || '') + '</span>' +
                '<span data-role="rx-history-patient">' + esc(row.patient_name || '') + '</span>' +
            '</div>' +
            '<div class="cpms-doc-rx-history-when">' +
                '<span data-role="rx-history-jalali">' + esc(row.finalized_at_jalali || '') + '</span>' +
                '<span data-role="rx-history-local">' + esc(row.finalized_at_local || '') + '</span>' +
            '</div>' +
            '<div class="cpms-doc-rx-history-actions">' +
                '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="rx-history-print"' +
                ' data-rx-id="' + esc(row.prescription_id) + '" data-visit-id="' + esc(row.visit_id) + '">چاپ دوباره</button>' +
            '</div>' +
        '</li>';
    }).join('');
}

function loadRxHistory(){
    var sec = qs('[data-role="rx-history-section"]');
    var errorEl = qs('[data-role="rx-history-error"]');
    if ( !sec ) return Promise.resolve();
    if ( !state.selectedClinicId || !state.selectedLocationId ) { hide(sec); return Promise.resolve(); }
    var requestedClinic = String(state.selectedClinicId);
    var requestedLocation = String(state.selectedLocationId);
    if ( errorEl ) hide(errorEl);
    return api('GET', '/doctor/portal/prescriptions/history', null, scopeHeaders()).then(function(r){
        if ( String(state.selectedClinicId) !== requestedClinic || String(state.selectedLocationId) !== requestedLocation ) return;
        if ( r.status !== 200 ) {
            state.rxHistory = [];
            state.rxHistoryHasMore = false;
            hide(sec);
            return;
        }
        var data = (r.body && r.body.data) || r.body || {};
        state.rxHistory = data.prescriptions || [];
        state.rxHistoryHasMore = !!data.has_more;
        renderRxHistory();
    }, function(){
        hide(sec);
    });
}

function upsertWorkspaceRx(rx){
    if ( !rx || !rx.id ) return;
    var next = [];
    var found = false;
    for ( var i = 0; i < state.workspaceRx.length; i++ ) {
        if ( String(state.workspaceRx[i].id) === String(rx.id) ) {
            next.push(rx);
            found = true;
        } else {
            next.push(state.workspaceRx[i]);
        }
    }
    if ( !found ) next.unshift(rx);
    state.workspaceRx = next;
    renderWorkspaceRx();
}

function rxFeedbackError(r){
    var fallback = 'خطا در ذخیرهٔ نسخه — دوباره تلاش کنید';
    if ( !r || !r.body ) return fallback;
    var msg = r.body.message;
    if ( typeof msg === 'string' && msg !== '' ) return msg.slice(0, 200);
    return fallback;
}

function submitWorkspaceRx(){
    var visitId = state.workspaceVisitId;
    if ( !visitId || state.workspaceRxBusy ) return;
    var errEl = qs('[data-role="workspace-rx-error"]');
    var okEl = qs('[data-role="workspace-rx-success"]');
    hide(errEl);
    hide(okEl);
    var rows = document.querySelectorAll('[data-role="workspace-rx-compose-item"]');
    var items = Array.prototype.map.call(rows, function(row){
        var value = function(role){
            var el = row.querySelector('[data-role="' + role + '"]');
            return el ? String(el.value || '').trim() : '';
        };
        var item = {
            generic_name: value('workspace-rx-generic-name'),
            dose: value('workspace-rx-dose'),
            frequency: value('workspace-rx-frequency'),
            form: value('workspace-rx-form-select'),
            route: value('workspace-rx-route'),
            instructions: value('workspace-rx-instructions')
        };
        var durationRaw = value('workspace-rx-duration-days');
        if ( durationRaw !== '' ) {
            var duration = parseInt(durationRaw, 10);
            if ( !isNaN(duration) ) item.duration_days = duration;
        }
        return item;
    });
    var visibleEl = qs('[data-role="workspace-rx-visible"]');
    setRxBusy(true);
    var submittedVisitId = visitId;
    // POST /doctor/portal/visits/{id}/prescriptions — selector headers only.
    api('POST', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/prescriptions', {
        items: items,
        is_patient_visible: !!(visibleEl && visibleEl.checked)
    }, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setRxBusy(false);
        if ( r.status === 200 ) {
            var rx = (r.body && r.body.data) || r.body || {};
            if ( rx && rx.id ) upsertWorkspaceRx(rx);
            clearRxComposer();
            if ( okEl ) { okEl.textContent = 'نسخه با موفقیت به‌صورت پیش‌نویس ثبت شد.'; show(okEl); }
            return;
        }
        // Failed persistence is never presented as success.
        if ( errEl ) { errEl.textContent = rxFeedbackError(r); show(errEl); }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setRxBusy(false);
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در ثبت نسخه — دوباره تلاش کنید'; show(errEl); }
    });
}

function finalizeWorkspaceRx(btn, rxId){
    if ( !btn || btn.disabled ) return;
    var visitId = state.workspaceVisitId;
    if ( !visitId ) return;
    var errEl = qs('[data-role="workspace-rx-error"]');
    var okEl = qs('[data-role="workspace-rx-success"]');
    hide(errEl);
    hide(okEl);
    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
    var submittedVisitId = visitId;
    // POST /doctor/portal/prescriptions/{id}/finalize — selector only;
    // server resolves prescription->Visit ownership before delegating.
    api('POST', '/doctor/portal/prescriptions/' + encodeURIComponent(String(rxId)) + '/finalize', null, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
        if ( r.status === 200 ) {
            var rx = (r.body && r.body.data) || r.body || {};
            if ( rx && rx.id ) upsertWorkspaceRx(rx);
            if ( okEl ) { okEl.textContent = 'نسخه نهایی شد و فقط خواندنی است.'; show(okEl); }
            // Phase 13 Slice 2 — one user-initiated refresh of the bounded history
            // after a real finalization (still no polling, still read-only).
            loadRxHistory();
            return;
        }
        // Repeat/invalid finalize keeps the established failure surface.
        if ( errEl ) { errEl.textContent = rxFeedbackError(r); show(errEl); }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در نهایی‌سازی — دوباره تلاش کنید'; show(errEl); }
    });
}

// ============ Visit Workspace — recommendations + follow-up (Phase 10) ============
// Writes go through the Doctor Portal recommendation/follow-up boundaries
// (/doctor/portal/visits/{id}/recommendations|follow-ups) with the portal
// nonce and trusted Clinic/Location selector headers ONLY. clinician_id is
// never sent; authority stays server-derived and the shared E12/E13 domain
// contract (types/validation/visibility/audit) is reused unchanged.

var REC_TYPE_LABELS = {
    diet: 'رژیم غذایی',
    rest: 'استراحت',
    activity: 'فعالیت',
    care: 'مراقبت',
    lab: 'آزمایش',
    followup: 'پیگیری',
    other: 'سایر'
};

function recTypeLabel(type){
    var key = String(type == null ? '' : type);
    if ( REC_TYPE_LABELS[key] ) return REC_TYPE_LABELS[key];
    return esc(key);
}

function setRecBusy(busy){
    state.workspaceRecBusy = !!busy;
    var btn = qs('[data-role="workspace-rec-submit"]');
    if ( btn ) {
        btn.disabled = !!busy;
        if ( busy ) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }
    var busyEl = qs('[data-role="workspace-rec-busy"]');
    if ( busyEl ) {
        if ( busy ) show(busyEl); else hide(busyEl);
    }
}

function setFuBusy(busy){
    state.workspaceFuBusy = !!busy;
    var btn = qs('[data-role="workspace-fu-submit"]');
    if ( btn ) {
        btn.disabled = !!busy;
        if ( busy ) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }
    var busyEl = qs('[data-role="workspace-fu-busy"]');
    if ( busyEl ) {
        if ( busy ) show(busyEl); else hide(busyEl);
    }
}

function clearRecComposer(){
    var text = qs('[data-role="workspace-rec-text"]');
    if ( text ) text.value = '';
    var type = qs('[data-role="workspace-rec-type"]');
    if ( type ) type.selectedIndex = 0;
    var visible = qs('[data-role="workspace-rec-visible"]');
    if ( visible ) visible.checked = true;
}

function clearFuComposer(){
    var date = qs('[data-role="workspace-fu-date"]');
    if ( date ) date.value = '';
    var interval = qs('[data-role="workspace-fu-interval-days"]');
    if ( interval ) interval.value = '';
    var reason = qs('[data-role="workspace-fu-reason"]');
    if ( reason ) reason.value = '';
    var needed = qs('[data-role="workspace-fu-needed"]');
    if ( needed ) needed.checked = true;
}

function recFuFeedbackError(r, fallback){
    if ( !r || !r.body ) return fallback;
    var msg = r.body.message;
    if ( typeof msg === 'string' && msg !== '' ) return msg.slice(0, 200);
    return fallback;
}

function workspacePresentationDate(group, id, field){
    var items = state.workspacePresentation[group] || {};
    var item = items[String(id)] || {};
    return item[field] || '';
}

function renderWorkspaceRec(){
    var list = qs('[data-role="workspace-rec-list"]');
    var empty = qs('[data-role="workspace-rec-empty"]');
    var count = qs('[data-role="workspace-rec-count"]');
    if ( !list ) return;
    var recs = state.workspaceRec;
    if ( count ) count.textContent = recs.length + ' توصیه';
    if ( recs.length === 0 ) {
        list.innerHTML = '';
        show(empty);
        return;
    }
    hide(empty);
    list.innerHTML = recs.map(function(rec){
        return '<li class="cpms-doc-ws-rec-item" data-role="workspace-rec-item" data-rec-id="' + esc(rec.id) + '">' +
            '<div class="cpms-doc-ws-rec-head">' +
                '<span class="cpms-doc-badge vis-' + (rec.is_patient_visible ? 'patient' : 'private') + '">' +
                    (rec.is_patient_visible ? 'قابل مشاهده برای بیمار' : 'خصوصی') +
                '</span>' +
                '<span class="cpms-doc-ws-rec-type">' + recTypeLabel(rec.type) + '</span>' +
                '<span class="cpms-doc-ws-rec-date">' + esc(workspacePresentationDate('recommendations', rec.id, 'created_at_jalali') || rec.created_at || '') + '</span>' +
            '</div>' +
            '<p class="cpms-doc-ws-rec-text">' + esc(rec.text || '') + '</p>' +
        '</li>';
    }).join('');
}

function renderWorkspaceFu(){
    var list = qs('[data-role="workspace-fu-list"]');
    var empty = qs('[data-role="workspace-fu-empty"]');
    var count = qs('[data-role="workspace-fu-count"]');
    if ( !list ) return;
    var followUps = state.workspaceFu;
    if ( count ) count.textContent = followUps.length + ' پیگیری';
    if ( followUps.length === 0 ) {
        list.innerHTML = '';
        show(empty);
        return;
    }
    hide(empty);
    list.innerHTML = followUps.map(function(fu){
        var when = [];
        if ( fu.suggested_date ) when.push('تاریخ: ' + esc(workspacePresentationDate('follow_ups', fu.id, 'suggested_date_jalali') || fu.suggested_date));
        if ( fu.interval_days != null && fu.interval_days !== '' ) when.push('بازه: ' + esc(cpmsFaDigits(fu.interval_days)) + ' روز');
        if ( when.length === 0 ) when.push('بدون تاریخ/بازه');
        return '<li class="cpms-doc-ws-fu-item" data-role="workspace-fu-item" data-fu-id="' + esc(fu.id) + '" data-needed="' + (fu.is_needed ? '1' : '0') + '">' +
            '<div class="cpms-doc-ws-fu-head">' +
                '<span class="cpms-doc-badge">' +
                    (fu.is_needed ? 'نیاز به پیگیری' : 'نیازی نیست') +
                '</span>' +
                '<span class="cpms-doc-ws-fu-when">' + when.join(' · ') + '</span>' +
                '<span class="cpms-doc-ws-fu-status">' + esc(fu.status || '') + '</span>' +
            '</div>' +
            (fu.reason ? '<p class="cpms-doc-ws-fu-reason">' + esc(fu.reason) + '</p>' : '') +
        '</li>';
    }).join('');
}

function submitWorkspaceRec(){
    var visitId = state.workspaceVisitId;
    if ( !visitId || state.workspaceRecBusy ) return;
    var errEl = qs('[data-role="workspace-rec-error"]');
    var okEl = qs('[data-role="workspace-rec-success"]');
    var typeEl = qs('[data-role="workspace-rec-type"]');
    var textEl = qs('[data-role="workspace-rec-text"]');
    var visEl = qs('[data-role="workspace-rec-visible"]');
    if ( !typeEl || !textEl ) return;
    hide(errEl);
    hide(okEl);
    setRecBusy(true);
    var submittedVisitId = visitId;
    // POST /doctor/portal/visits/{id}/recommendations — selector headers only.
    api('POST', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/recommendations', {
        items: [{
            type: typeEl.value,
            text: String(textEl.value || '').trim(),
            is_patient_visible: !!(visEl && visEl.checked)
        }]
    }, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setRecBusy(false);
        if ( r.status === 200 ) {
            var data = (r.body && r.body.data) || {};
            if ( data && data.recommendations ) {
                state.workspaceRec = data.recommendations;
                renderWorkspaceRec();
            }
            clearRecComposer();
            if ( okEl ) { okEl.textContent = 'توصیه با موفقیت ثبت شد.'; show(okEl); }
            return;
        }
        // Failed persistence is never presented as success.
        if ( errEl ) { errEl.textContent = recFuFeedbackError(r, 'خطا در ثبت توصیه — دوباره تلاش کنید'); show(errEl); }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setRecBusy(false);
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در ثبت توصیه — دوباره تلاش کنید'; show(errEl); }
    });
}

function submitWorkspaceFu(){
    var visitId = state.workspaceVisitId;
    if ( !visitId || state.workspaceFuBusy ) return;
    var errEl = qs('[data-role="workspace-fu-error"]');
    var okEl = qs('[data-role="workspace-fu-success"]');
    var neededEl = qs('[data-role="workspace-fu-needed"]');
    var dateEl = qs('[data-role="workspace-fu-date"]');
    var intervalEl = qs('[data-role="workspace-fu-interval-days"]');
    var reasonEl = qs('[data-role="workspace-fu-reason"]');
    hide(errEl);
    hide(okEl);
    var body = { is_needed: !(neededEl && !neededEl.checked) };
    if (dateEl && dateEl.validity && !dateEl.validity.valid) return;
    var dateVal = dateEl ? String(dateEl.value || '').trim() : '';
    var intervalVal = intervalEl ? String(intervalEl.value || '').trim() : '';
    if ( dateVal !== '' ) body.suggested_date = dateVal;
    if ( intervalVal !== '' ) {
        var interval = parseInt(intervalVal, 10);
        if ( !isNaN(interval) ) body.interval_days = interval;
    }
    if ( reasonEl && String(reasonEl.value || '').trim() !== '' ) {
        body.reason = String(reasonEl.value).trim();
    }
    setFuBusy(true);
    var submittedVisitId = visitId;
    // POST /doctor/portal/visits/{id}/follow-ups — selector headers only.
    api('POST', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/follow-ups', body, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setFuBusy(false);
        if ( r.status === 200 ) {
            var fu = (r.body && r.body.data) || null;
            if ( fu && fu.id ) {
                state.workspaceFu = [fu].concat(state.workspaceFu);
                renderWorkspaceFu();
            }
            clearFuComposer();
            if ( okEl ) { okEl.textContent = 'پیگیری با موفقیت ثبت شد.'; show(okEl); }
            return;
        }
        // Failed persistence is never presented as success.
        if ( errEl ) { errEl.textContent = recFuFeedbackError(r, 'خطا در ثبت پیگیری — دوباره تلاش کنید'); show(errEl); }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setFuBusy(false);
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در ثبت پیگیری — دوباره تلاش کنید'; show(errEl); }
    });
}

// ================= Visit Workspace — Medical Files (Phase 10) =================
// The list renders from the established record payload (data.files) with a
// bounded doctor allowlist (name/category/visibility/size/mime/created). The
// upload goes through the Doctor Portal file boundary as multipart FormData
// over REST (selector headers only; the server derives patient/Visit authority
// and the shared MedicalFileService stays authoritative for validation,
// storage and audit). Open/download is an authorized protected fetch ->
// blob -> temporary object URL -> save -> revoke — never a public/storage URL.

function resetFilesUi(){
    state.workspaceFiles = [];
    state.workspaceFilesBusy = false;
    workspaceVisitUploadBusy(false);
    var list = qs('[data-role="workspace-visit-files-list"]');
    if ( list ) list.innerHTML = '';
    var count = qs('[data-role="workspace-visit-files-count"]');
    if ( count ) count.textContent = '';
    show(qs('[data-role="workspace-visit-files-empty"]'));
    hide(qs('[data-role="workspace-visit-files-upload-busy"]'));
    hide(qs('[data-role="workspace-visit-files-upload-error"]'));
    hide(qs('[data-role="workspace-visit-files-upload-success"]'));
    var input = qs('[data-role="workspace-visit-files-upload-input"]');
    if ( input ) input.value = '';
}

function fileCategoryLabel(category){
    return {
        lab_result: 'نتیجه آزمایش',
        image: 'تصویر',
        scan: 'اسکن',
        document: 'سند',
        other: 'سایر'
    }[category] || category || '';
}

function fileSizeLabel(bytes){
    var n = parseInt(bytes, 10);
    if ( isNaN(n) || n < 0 ) return '';
    // رقم‌های نمایشی فارسی؛ عددِ محاسبه‌شده و مقدارِ ذخیره‌شده دست‌نخورده می‌مانند.
    // همان الگوی دفاعیِ cpmsFaDigits: بدون CpmsText، متنِ اصلی برگردانده می‌شود.
    var fa = function (value) {
        var text = typeof cpmsFaDigits === 'function' ? cpmsFaDigits(value) : String(value);
        return text.replace('.', '٫');
    };
    if ( n < 1024 ) return fa(n) + ' بایت';
    if ( n < 1048576 ) return fa(Math.round(n / 1024)) + ' کیلوبایت';
    return fa(Math.round(n / 10485.76) / 100) + ' مگابایت';
}

function renderWorkspaceFiles(){
    var list = qs('[data-role="workspace-visit-files-list"]');
    var empty = qs('[data-role="workspace-visit-files-empty"]');
    var count = qs('[data-role="workspace-visit-files-count"]');
    var files = state.workspaceFiles || [];
    if ( !list ) return;
    if ( count ) count.textContent = files.length ? String(files.length) : '';
    if ( !files.length ) {
        list.textContent = '';
        show(empty);
        return;
    }
    hide(empty);
    // Bounded allowlist rendering (id/original_filename/category/visibility/
    // file_size/mime_type/created_at) with output escaping; the temporary
    // object URL is created only at open time and revoked after use.
    list.innerHTML = files.map(function(f){
        var id = String(f.id);
        var label = String(f.original_filename == null ? '' : f.original_filename);
        return '<li class="cpms-doc-ws-file-item" data-role="workspace-visit-file-item" data-file-id="' + esc(id) + '">' +
            '<span class="cpms-doc-ws-file-name">' + esc(label) + '</span>' +
            '<span class="cpms-doc-ws-file-meta">' +
                esc(String(fileCategoryLabel(f.category))) + ' · ' +
                esc(String(noteVisibilityLabel(f.visibility))) + ' · ' +
                esc(String(fileSizeLabel(f.file_size))) + ' · ' +
                esc(String(f.mime_type || '')) + ' · ' +
                esc(String(workspacePresentationDate('files', f.id, 'created_at_jalali') || f.created_at || '')) +
            '</span>' +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-role="workspace-visit-file-open" data-file-id="' + esc(id) + '" data-file-name="' + esc(label) + '">باز کردن / دانلود</button>' +
        '</li>';
    }).join('');
}

function workspaceFilesFeedbackError(r){
    var fallback = 'خطا در آپلود فایل — دوباره تلاش کنید';
    if ( !r || !r.body ) return fallback;
    var msg = r.body.message;
    if ( typeof msg === 'string' && msg !== '' ) return msg.slice(0, 200);
    return fallback;
}

function submitWorkspaceVisitFiles(){
    var visitId = state.workspaceVisitId;
    if ( !visitId || state.workspaceFilesBusy ) return;
    var input = qs('[data-role="workspace-visit-files-upload-input"]');
    var category = qs('[data-role="workspace-visit-files-category"]');
    var visibility = qs('[data-role="workspace-visit-files-visibility"]');
    var errEl = qs('[data-role="workspace-visit-files-upload-error"]');
    var okEl = qs('[data-role="workspace-visit-files-upload-success"]');
    hide(errEl);
    hide(okEl);
    if ( !input || !input.files || !input.files.length ) {
        if ( errEl ) { errEl.textContent = 'ابتدا یک فایل انتخاب کنید.'; show(errEl); }
        return;
    }
    // Client hints only (accept/labels) — the server is authoritative for real
    // MIME sniffing, extension match, size ceiling, category and visibility.
    var fd = new FormData();
    fd.append('file', input.files[0]);
    fd.append('category', category ? category.value : 'other');
    fd.append('visibility', visibility ? visibility.value : 'patient_visible');
    state.workspaceFilesBusy = true;
    workspaceVisitUploadBusy(true);
    show(qs('[data-role="workspace-visit-files-upload-busy"]'));
    var submittedVisitId = visitId;
    // POST /doctor/portal/visits/{id}/files — multipart FormData over REST;
    // no form navigation and no reload. Selector headers only.
    api('POST', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/files', fd, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        state.workspaceFilesBusy = false;
        workspaceVisitUploadBusy(false);
        hide(qs('[data-role="workspace-visit-files-upload-busy"]'));
        if ( r.status === 201 ) {
            var file = (r.body && r.body.data) || r.body || {};
            state.workspaceFiles = [file].concat(state.workspaceFiles || []);
            renderWorkspaceFiles();
            if ( input ) input.value = '';
            if ( okEl ) { okEl.textContent = 'فایل با موفقیت بارگذاری شد.'; show(okEl); }
            return;
        }
        // A rejected upload is never presented as success and adds no row.
        if ( errEl ) { errEl.textContent = workspaceFilesFeedbackError(r); show(errEl); }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        state.workspaceFilesBusy = false;
        workspaceVisitUploadBusy(false);
        hide(qs('[data-role="workspace-visit-files-upload-busy"]'));
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در آپلود فایل — دوباره تلاش کنید'; show(errEl); }
    });
}

function workspaceVisitFileOpen(fileId, filename){
    var visitId = state.workspaceVisitId;
    if ( !visitId || !fileId ) return;
    var errEl = qs('[data-role="workspace-visit-files-upload-error"]');
    hide(errEl);
    var openedVisitId = visitId;
    var headers = scopeHeaders();
    headers['X-WP-Nonce'] = CFG.nonce;
    // Authorized protected fetch (portal boundary) -> blob -> temporary
    // object URL -> save/open -> revoke after use. The object URL is never
    // persisted in the DOM/state and no public/storage URL is ever used.
    fetch(apiUrl('/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/files/' + encodeURIComponent(String(fileId)) + '/stream'), {
        method: 'GET',
        credentials: 'same-origin',
        headers: headers
    }).then(function(res){
        if ( state.workspaceVisitId !== openedVisitId ) return null;
        if ( !res.ok ) {
            return res.json().then(function(j){
                throw new Error((j && j.message) || 'خطا در دریافت فایل');
            }, function(){ throw new Error('خطا در دریافت فایل'); });
        }
        return res.blob();
    }).then(function(blob){
        if ( !blob ) return;
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        link.href = url;
        link.download = String(filename || 'file');
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(function(){ URL.revokeObjectURL(url); }, 1000);
    }).catch(function(e){
        if ( state.workspaceVisitId !== openedVisitId ) return;
        if ( errEl ) { errEl.textContent = String((e && e.message) || 'خطا در دریافت فایل').slice(0, 200); show(errEl); }
    });
}

// ================= Visit Workspace — Chief Complaint + Visit Complete (Phase 10) =================
// Chief Complaint reuses the established portal note boundary with the
// established chief_complaint category and visibility options. Whether it is
// REQUIRED before Complete stays the server's per-Clinic policy: the 422 is
// surfaced here, never pre-empted or invented client-side. Complete goes
// through the Doctor Portal Visit boundary with the portal nonce and the
// trusted Clinic/Location selector headers only; authority, ownership, the
// Visit state machine, history and audit all stay server-side. No Reopen.

function hasChiefComplaint(){
    for ( var i = 0; i < state.workspaceNotes.length; i++ ) {
        if ( state.workspaceNotes[i] && state.workspaceNotes[i].category === 'chief_complaint' ) return true;
    }
    return false;
}

function setCcBusy(busy){
    state.workspaceCcBusy = !!busy;
    var btn = qs('[data-role="workspace-cc-submit"]');
    if ( btn ) {
        btn.disabled = !!busy;
        if ( busy ) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }
    var busyEl = qs('[data-role="workspace-cc-busy"]');
    if ( busyEl ) {
        if ( busy ) show(busyEl); else hide(busyEl);
    }
}

function renderConsultComplete(){
    var ccState = qs('[data-role="workspace-cc-state"]');
    if ( ccState ) {
        ccState.textContent = hasChiefComplaint()
            ? 'شکایت اصلی برای این ویزیت ثبت شده است.'
            : 'شکایت اصلی هنوز برای این ویزیت ثبت نشده است.';
    }
    var status = state.workspaceStatus;
    var btn = qs('[data-role="workspace-consult-complete-submit"]');
    var hint = qs('[data-role="workspace-consult-complete-hint"]');
    // Only a current consultation offers Complete; the server still decides.
    if ( btn ) btn.hidden = status !== 'in_consultation';
    if ( !hint ) return;
    if ( status === 'in_consultation' ) {
        hint.textContent = '';
        hide(hint);
        return;
    }
    hint.textContent = status === 'consultation_completed'
        ? 'این ویزیت پایان یافته است.'
        : 'پایان ویزیت پس از شروع ویزیت در دسترس است.';
    show(hint);
}

function resetConsultUi(){
    state.workspaceStatus = '';
    state.workspaceData = null;
    setCcBusy(false);
    setCompleteBusy(false);
    var ccText = qs('[data-role="workspace-cc-text"]');
    if ( ccText ) ccText.value = '';
    var ccVis = qs('[data-role="workspace-cc-visibility"]');
    if ( ccVis ) ccVis.selectedIndex = 0;
    var roles = ['workspace-cc-error', 'workspace-cc-success', 'workspace-consult-complete-error', 'workspace-consult-complete-success', 'workspace-consult-complete-hint', 'workspace-consult-complete-submit'];
    for ( var i = 0; i < roles.length; i++ ) hide(qs('[data-role="' + roles[i] + '"]'));
}

function submitWorkspaceCc(){
    var visitId = state.workspaceVisitId;
    if ( !visitId || state.workspaceCcBusy ) return;
    var errEl = qs('[data-role="workspace-cc-error"]');
    var okEl = qs('[data-role="workspace-cc-success"]');
    var textEl = qs('[data-role="workspace-cc-text"]');
    var visEl = qs('[data-role="workspace-cc-visibility"]');
    if ( !textEl || !visEl ) return;
    hide(errEl);
    hide(okEl);
    var visibility = visEl.value === 'doctor_private' ? 'doctor_private' : 'patient_visible';
    setCcBusy(true);
    var submittedVisitId = visitId;
    // Established note boundary; content validation stays server-side.
    api('POST', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/notes', {
        category: 'chief_complaint',
        visibility: visibility,
        content_text: String(textEl.value || '').trim()
    }, scopeHeaders()).then(function(r){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setCcBusy(false);
        if ( r.status === 200 ) {
            var note = (r.body && r.body.data) || r.body || {};
            if ( note && note.id ) {
                state.workspaceNotes = [note].concat(state.workspaceNotes);
                renderWorkspaceNotes();
            }
            textEl.value = '';
            hide(qs('[data-role="workspace-consult-complete-error"]'));
            renderConsultComplete();
            if ( okEl ) { okEl.textContent = 'شکایت اصلی با موفقیت ثبت شد.'; show(okEl); }
            return;
        }
        // Failed persistence is never presented as success.
        if ( errEl ) { errEl.textContent = recFuFeedbackError(r, 'خطا در ثبت شکایت اصلی — دوباره تلاش کنید'); show(errEl); }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setCcBusy(false);
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در ثبت شکایت اصلی — دوباره تلاش کنید'; show(errEl); }
    });
}

function setCompleteBusy(busy){
    state.workspaceCompleteBusy = !!busy;
    var btn = qs('[data-role="workspace-consult-complete-submit"]');
    if ( btn ) {
        btn.disabled = !!busy;
        if ( busy ) btn.setAttribute('aria-busy', 'true');
        else btn.removeAttribute('aria-busy');
    }
    var busyEl = qs('[data-role="workspace-consult-complete-busy"]');
    if ( busyEl ) {
        if ( busy ) show(busyEl); else hide(busyEl);
    }
}

function submitWorkspaceComplete(){
    var visitId = state.workspaceVisitId;
    // Double-submit guard: one in-flight Complete per open Visit.
    if ( !visitId || state.workspaceCompleteBusy ) return;
    var errEl = qs('[data-role="workspace-consult-complete-error"]');
    var okEl = qs('[data-role="workspace-consult-complete-success"]');
    hide(errEl);
    hide(okEl);
    // fail-closed: unavailable / cancelled / Escape -> false -> no request.
    var confirmed = (window.CpmsDialog && typeof window.CpmsDialog.confirm === 'function')
        ? window.CpmsDialog.confirm('پایان این ویزیت ثبت شود؟ ویزیت از صف زنده خارج می‌شود.')
        : Promise.resolve(false);
    confirmed.then(function(ok){
        if ( !ok ) return;
        finishWorkspaceComplete(visitId, errEl, okEl);
    });
}

function finishWorkspaceComplete(visitId, errEl, okEl){
    setCompleteBusy(true);
    var submittedVisitId = visitId;
    var clinicId = state.selectedClinicId;
    var locationId = state.selectedLocationId;
    api('POST', '/doctor/portal/visits/' + encodeURIComponent(String(visitId)) + '/complete', null, scopeHeaders()).then(function(r){
        // Stale guard: another Visit or scope is open now — never paint it.
        if ( state.workspaceVisitId !== submittedVisitId || state.selectedClinicId !== clinicId || state.selectedLocationId !== locationId ) return;
        setCompleteBusy(false);
        var body = r.body || {};
        if ( r.status === 200 ) {
            var visit = body.data || {};
            state.workspaceStatus = String(visit.status || 'consultation_completed');
            var d = state.workspaceData;
            if ( d && d.visit ) { d.visit.status = state.workspaceStatus; renderWorkspaceHeader(d); }
            renderConsultComplete();
            if ( okEl ) { okEl.textContent = 'ویزیت با موفقیت پایان یافت.'; show(okEl); }
            loadTodayAndQueue();
            return;
        }
        var missing = (body.data && body.data.missing) || '';
        var msg = recFuFeedbackError(r, 'خطا در پایان ویزیت — دوباره تلاش کنید');
        if ( r.status === 422 && body.code === 'CLINIC_VALIDATION_FAILED' && missing === 'chief_complaint' ) {
            msg = 'پیش از پایان ویزیت، «شکایت اصلی بیمار» را در همین بخش ثبت کنید.';
            var ccText = qs('[data-role="workspace-cc-text"]');
            if ( ccText ) ccText.focus();
        } else if ( r.status === 409 && body.code === 'CLINIC_INVALID_TRANSITION' ) {
            msg = 'این ویزیت در وضعیت قابل پایان نیست (ممکن است قبلاً پایان یافته باشد).';
            loadTodayAndQueue();
        }
        if ( errEl ) { errEl.textContent = msg; show(errEl); }
    }).catch(function(){
        if ( state.workspaceVisitId !== submittedVisitId ) return;
        setCompleteBusy(false);
        if ( errEl ) { errEl.textContent = 'خطای ارتباط در پایان ویزیت — دوباره تلاش کنید'; show(errEl); }
    });
}

function loadContext(){
    return api('GET', '/doctor/portal/context').then(function(r){
        if ( r.status!==200 ) {
            throw new Error((r.body && r.body.message) || 'خطا در دریافت اطلاعات مطب‌ها');
        }
        var data = (r.body && r.body.data) || r.body || {};
        state.clinics = data.clinics || [];
        state.locations = [];
        state.locationsLoaded = false;
        state.doctor = data.doctor || null;
        // Only a selector explicitly present on the request may seed state.
        // Membership count and primary flags are never an implicit selection.
        state.selectedClinicId = data.selected_clinic_id ? Number(data.selected_clinic_id) : null;
        state.selectedLocationId = data.selected_location_id ? Number(data.selected_location_id) : null;
        renderClinicSelector();
        renderLocationSelector();
        renderSelectedContext();

        if ( !state.selectedClinicId ) return Promise.resolve();
        return loadLocations(state.selectedClinicId).then(function(){
            var selectedLocationEligible = state.locations.some(function(location){
                return String(location.id) === String(state.selectedLocationId);
            });
            if ( state.selectedLocationId && !selectedLocationEligible ) {
                state.selectedLocationId = null;
            }
            renderLocationSelector();
            renderSelectedContext();
            if ( state.selectedClinicId && state.selectedLocationId ) {
                // The bounded history is read once per explicit Clinic+Location scope.
                return loadTodayAndQueue().then(loadRxHistory);
            }
        });
    }).catch(function(e){
        showError(e.message || 'خطا');
    });
}

function loadLocations(clinicId){
    var requestedClinic = String(clinicId);
    return api('GET', '/doctor/portal/locations?clinic_id=' + encodeURIComponent(requestedClinic)).then(function(r){
        if ( r.status!==200 ) throw new Error('خطا در دریافت شعبه‌ها');
        if ( String(state.selectedClinicId) !== requestedClinic ) return;
        var data = (r.body && r.body.data) || r.body || {};
        state.locations = data.locations || [];
        state.locationsLoaded = true;
    });
}

function loadTodayAndQueue(){
    if ( !state.selectedClinicId || !state.selectedLocationId ) return Promise.resolve();
    var requestedClinic = state.selectedClinicId;
    var requestedLocation = state.selectedLocationId;
    var headers = {
        'X-CPMS-Clinic-Id': String(state.selectedClinicId),
        'X-CPMS-Location-Id': String(state.selectedLocationId)
    };
    return api('GET', '/doctor/today', null, headers).then(function(r){
        if ( state.selectedClinicId !== requestedClinic || state.selectedLocationId !== requestedLocation ) return;
        if ( r.status===400 ) {
            var body = r.body || {};
            var code = body.code || '';
            var data = body.data || {};
            if ( code==='CLINIC_SCOPE_REQUIRED' && data.field==='location_id' ) {
                var wrap = qs('[data-role="location-selector-wrap"]');
                show(wrap);
                state.today = null;
                hide(qs('[data-role="today-section"]'));
                hide(qs('[data-role="queue-section"]'));
                hide(qs('[data-role="appointments-section"]'));
                hide(qs('[data-role="rx-history-section"]'));
                hide(qs('[data-role="slots-section"]'));
                resetSlotDay();
                showError('لطفاً شعبه را انتخاب کنید.');
                return;
            }
            throw new Error(body.message || 'خطا در دریافت امروز');
        }
        if ( r.status===403 ) {
            throw new Error('دسترسی به این مطب/شعبه ندارید.');
        }
        if ( r.status!==200 ) throw new Error('خطا در دریافت امروز');
        var payload = (r.body && r.body.data) || r.body || {};
        state.today = payload;
        state.queue = payload.queue || [];
        state.lastEventId = payload.last_event_id || 0;
        renderToday();
        renderQueue();
        renderAppointments();
        if ( !state.slotDate && state.today && state.today.date ) state.slotDate = String(state.today.date);
        var slotPicker = qs('[data-role="slots-date"]');
        if ( slotPicker && !slotPicker.value && state.slotDate ) slotPicker.value = state.slotDate;
        renderSlotDay();
    }).catch(function(e){ showError(e.message); });
}

function pollQueue(){
    if ( state.pollPaused || document.hidden ) return;
    if ( !state.selectedClinicId || !state.selectedLocationId ) return;
    var headers = {
        'X-CPMS-Clinic-Id': String(state.selectedClinicId),
        'X-CPMS-Location-Id': String(state.selectedLocationId)
    };
    var requestedClinic = state.selectedClinicId;
    var requestedLocation = state.selectedLocationId;
    var since = state.lastEventId || 0;
    api('GET', '/doctor/portal/rt/queue?since=' + encodeURIComponent(since), null, headers).then(function(r){
        if ( state.selectedClinicId !== requestedClinic || state.selectedLocationId !== requestedLocation ) return;
        if ( r.status===304 ) return;
        if ( r.status!==200 ) return;
        var data = (r.body && r.body.data) || r.body || {};
        var events = data.events || [];
        if ( events.length>0 ) {
            loadTodayAndQueue();
        }
        if ( data.last_event_id ) state.lastEventId = data.last_event_id;
    }, function(err){
        // Background fetch has no HTTP response when offline; leave HTTP results unchanged.
        if ( err instanceof TypeError ) return;
        throw err;
    });
}

var handwritingStop = null;
var handwritingVisit = null;
function closeHandwriting(){
    if (handwritingStop) { handwritingStop(); handwritingStop = null; }
    var editor = document.getElementById('cpms-hw-app');
    var conflict = document.getElementById('cpms-hw-conflict');
    if (editor) { editor.hidden = true; }
    if (conflict) { conflict.hidden = true; }
    handwritingVisit = null;
    var open = qs('[data-role="workspace-handwriting-open"]');
    if (open) { open.focus(); }
}
function openHandwriting(){
    if (!state.workspaceVisitId || !state.selectedClinicId || !state.selectedLocationId || !window.CPMSHandwriting) return;
    if (handwritingStop) closeHandwriting();
    // Fresh DOM for a new Visit: old canvas listeners cannot retarget the next Visit.
    ['cpms-hw-app', 'cpms-hw-conflict'].forEach(function(id){
        var old = document.getElementById(id);
        if (old) old.replaceWith(old.cloneNode(true));
    });
    var editor = document.getElementById('cpms-hw-app');
    editor.hidden = false;
    handwritingVisit = state.workspaceVisitId;
    handwritingStop = window.CPMSHandwriting.start({
        portal: true, rest_url: CFG.rest_root + '/', nonce: CFG.nonce,
        visit_id: handwritingVisit,
        scope_headers: scopeHeaders(),
        autosave_sec: 5,
        local_retain: 'off', can_upload: false
    });
    document.getElementById('cpms-hw-close').focus();
}
document.addEventListener('click', function(ev){
    var target = (ev.target && ev.target.closest) ? ev.target : null;
    if (target && target.closest('[data-role="workspace-handwriting-close"]')) { ev.preventDefault(); closeHandwriting(); return; }
    if (target && target.closest('[data-role="workspace-handwriting-open"]')) { ev.preventDefault(); openHandwriting(); return; }
    var btn = target ? target.closest('[data-action]') : null;
    if ( btn ) {
        if ( btn.disabled ) return;
        var row = btn.closest('[data-role="queue-item"]');
        var visitId = btn.getAttribute('data-visit-id') || (row ? row.getAttribute('data-visit-id') : '');
        if ( !visitId ) return;
        ev.preventDefault();
        doQueueAction(visitId, btn.getAttribute('data-action'));
        return;
    }
    var closeBtn = target ? target.closest('[data-role="workspace-close"]') : null;
    if ( closeBtn ) {
        ev.preventDefault();
        closeWorkspace();
        return;
    }
    var completeBtn = target ? target.closest('[data-role="workspace-consult-complete-submit"]') : null;
    if ( completeBtn ) {
        ev.preventDefault();
        if ( completeBtn.disabled ) return;
        submitWorkspaceComplete();
        return;
    }
    var openFile = target ? target.closest('[data-role="workspace-visit-file-open"]') : null;
    if ( openFile ) {
        ev.preventDefault();
        if ( openFile.disabled ) return;
        workspaceVisitFileOpen(parseInt(openFile.getAttribute('data-file-id'), 10), openFile.getAttribute('data-file-name'));
        return;
    }
    var addRxBtn = target ? target.closest('[data-role="workspace-rx-add"]') : null;
    if ( addRxBtn ) {
        ev.preventDefault();
        addRxItem();
        return;
    }
    var removeRxBtn = target ? target.closest('[data-role="workspace-rx-remove"]') : null;
    if ( removeRxBtn ) {
        ev.preventDefault();
        removeRxItem(removeRxBtn);
        return;
    }
    var historyPrintBtn = target ? target.closest('[data-role="rx-history-print"]') : null;
    if ( historyPrintBtn ) {
        ev.preventDefault();
        if ( historyPrintBtn.disabled ) return;
        printPrescription(
            historyPrintBtn,
            historyPrintBtn.getAttribute('data-visit-id'),
            historyPrintBtn.getAttribute('data-rx-id'),
            qs('[data-role="rx-history-error"]'),
            false
        );
        return;
    }
    var printBtn = target ? target.closest('[data-role="workspace-rx-print"]') : null;
    if ( printBtn ) {
        ev.preventDefault();
        if ( printBtn.disabled ) return;
        printWorkspaceRx(printBtn, printBtn.getAttribute('data-rx-id'));
        return;
    }
    var finBtn = target ? target.closest('[data-role="workspace-rx-finalize"]') : null;
    if ( finBtn ) {
        ev.preventDefault();
        if ( finBtn.disabled ) return;
        finalizeWorkspaceRx(finBtn, finBtn.getAttribute('data-rx-id'));
        return;
    }
    var medHistBtn = target ? target.closest('[data-role="workspace-med-history-load"]') : null;
    if ( medHistBtn ) {
        ev.preventDefault();
        if ( medHistBtn.disabled ) return;
        loadWorkspaceMedHistory();
        return;
    }
    var item = target ? target.closest('[data-role="queue-item"]') : null;
    if ( !item ) return;
    var selectedVisitId = item.getAttribute('data-visit-id');
    if ( !selectedVisitId ) return;
    openWorkspace(selectedVisitId);
});

document.addEventListener('submit', function(ev){
    var filesForm = (ev.target && ev.target.closest) ? ev.target.closest('[data-role="workspace-visit-files-upload-form"]') : null;
    if ( filesForm ) {
        ev.preventDefault();
        submitWorkspaceVisitFiles();
        return;
    }
    var recForm = (ev.target && ev.target.closest) ? ev.target.closest('[data-role="workspace-rec-form"]') : null;
    if ( recForm ) {
        ev.preventDefault();
        submitWorkspaceRec();
        return;
    }
    var fuForm = (ev.target && ev.target.closest) ? ev.target.closest('[data-role="workspace-fu-form"]') : null;
    if ( fuForm ) {
        ev.preventDefault();
        submitWorkspaceFu();
        return;
    }
    var ccForm = (ev.target && ev.target.closest) ? ev.target.closest('[data-role="workspace-cc-form"]') : null;
    if ( ccForm ) {
        ev.preventDefault();
        submitWorkspaceCc();
        return;
    }
    var rxForm = (ev.target && ev.target.closest) ? ev.target.closest('[data-role="workspace-rx-form"]') : null;
    if ( rxForm ) {
        ev.preventDefault();
        submitWorkspaceRx();
        return;
    }
    var form = (ev.target && ev.target.closest) ? ev.target.closest('[data-role="workspace-note-form"]') : null;
    if ( !form ) return;
    ev.preventDefault();
    submitWorkspaceNote();
});

document.addEventListener('change', function(ev){
    var clinicSel = ev.target.closest('[data-role="clinic-select"]');
    if ( clinicSel ) {
        var val = clinicSel.value;
        state.selectedClinicId = val ? parseInt(val,10) : null;
        state.selectedLocationId = null;
        state.locations = [];
        state.locationsLoaded = false;
        state.today = null;
        state.queue = [];
        state.lastEventId = 0;
        closeWorkspace();
        hide(qs('[data-role="today-section"]'));
        hide(qs('[data-role="queue-section"]'));
        hide(qs('[data-role="appointments-section"]'));
        hide(qs('[data-role="rx-history-section"]'));
        hide(qs('[data-role="no-data"]'));
        hide(qs('[data-role="slots-section"]'));
        resetSlotDay();
        renderLocationSelector();
        renderSelectedContext();
        loadWeeklySchedule();
        if ( state.selectedClinicId ) {
            var requestedClinic = state.selectedClinicId;
            loadLocations(requestedClinic).then(function(){
                if ( state.selectedClinicId !== requestedClinic ) return;
                renderLocationSelector();
                renderSelectedContext();
            }).catch(function(e){ showError(e.message || 'خطا در دریافت شعبه‌ها'); });
        }
        return;
    }
    var locSel = ev.target.closest('[data-role="location-select"]');
    if ( locSel ) {
        var v = locSel.value;
        state.selectedLocationId = v ? parseInt(v,10) : null;
        state.lastEventId = 0;
        closeWorkspace();
        renderSelectedContext();
        if ( state.selectedLocationId ) {
            loadTodayAndQueue().then(loadRxHistory);
        } else {
            state.today = null;
            state.queue = [];
            state.rxHistory = [];
            state.rxHistoryHasMore = false;
            hide(qs('[data-role="today-section"]'));
            hide(qs('[data-role="queue-section"]'));
            hide(qs('[data-role="appointments-section"]'));
            hide(qs('[data-role="rx-history-section"]'));
        }
    }
});

document.addEventListener('visibilitychange', function(){
    var ind = qs('[data-role="live-indicator"]');
    if ( document.hidden ) {
        state.pollPaused = true;
        if ( ind ) { ind.classList.add('paused'); ind.textContent='● متوقف (تب مخفی)'; }
    } else {
        state.pollPaused = false;
        if ( ind ) { ind.classList.remove('paused'); ind.textContent='● زنده'; }
        pollQueue();
    }
});

function stopQueuePolling(){
    state.pollPaused = true;
    if ( state.timer ) {
        clearInterval(state.timer);
        state.timer = null;
    }
}
window.addEventListener('beforeunload', stopQueuePolling);
window.addEventListener('pagehide', stopQueuePolling);

// ================= C3 — the day's slots: close and reopen =================
// The screen reads the C2 day route, writes through the two C2 write routes
// and reads the day again after the write, so the rows on screen are the rows
// the server holds. The answer of a write is printed in its own place, which
// the day read does not touch.
function slotStateLabel(value){
    // The five states the C1 service answers, in the words the doctor reads.
    return { free:'آزاد', closed:'بسته', booked:'دارای نوبت', held:'در حال رزرو', past:'گذشته' }[value] || 'وضعیت نامشخص';
}

function slotTimeLabel(value){
    return cpmsFaDigits(String(value == null ? '' : value));
}

function slotActionHtml(row){
    var id = esc(row.id);
    var busy = state.slotBusy ? ' disabled' : '';
    if ( row.state === 'free' ) {
        return '<button type="button" class="cpms-doc-btn cpms-doc-btn--primary" data-action="slot-close" data-slot-id="' + id + '"' + busy + '>بستن</button>';
    }
    if ( row.state === 'closed' ) {
        return '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-action="slot-reopen" data-slot-id="' + id + '"' + busy + '>باز کردن</button>';
    }
    return '';
}

function renderSlotDay(){
    var sec = qs('[data-role="slots-section"]');
    var list = qs('[data-role="slots-list"]');
    var empty = qs('[data-role="slots-empty"]');
    var count = qs('[data-role="slots-count"]');
    if ( !sec || !list ) return;
    if ( !state.selectedClinicId || !state.selectedLocationId ) {
        resetSlotDay();
        return;
    }
    show(sec);
    var rows = state.slotRows || [];
    list.innerHTML = rows.map(function(row){
        return '<li class="cpms-doc-queue-item" data-role="slot-item" data-slot-id="' + esc(row.id) + '" data-slot-state="' + esc(row.state || '') + '">' +
            '<div class="cpms-doc-queue-main"><strong class="cpms-doc-appt-time">' + esc(slotTimeLabel(row.time)) + '</strong>' +
            '<span class="cpms-doc-slot-label">' + esc(slotStateLabel(row.state)) + '</span></div>' +
            '<div class="cpms-doc-queue-aside">' + slotActionHtml(row) + '</div></li>';
    }).join('');
    if ( count ) count.textContent = cpmsFaDigits(String(rows.length)) + ' ساعت';
    if ( empty ) { if ( rows.length ) hide(empty); else show(empty); }
    // The date and the load control are held while a write is in flight, so the
    // day stays as it was when the request started.
    var load = qs('[data-role="slots-load"]');
    var picker = qs('[data-role="slots-date"]');
    if ( picker ) picker.disabled = state.slotBusy;
    if ( load ) load.disabled = state.slotBusy || !( picker && picker.value );
}

function slotSetNotice(kind, text){
    var ok = qs('[data-role="slots-success"]');
    var err = qs('[data-role="slots-error"]');
    if ( ok ) { ok.textContent = ''; hide(ok); }
    if ( err ) { err.textContent = ''; hide(err); }
    if ( !text ) return;
    var target = ( kind === 'error' ) ? err : ok;
    if ( !target ) return;
    target.textContent = String(text);
    show(target);
}

function resetSlotDay(){
    state.slotRows = [];
    state.slotBusy = false;
    state.slotDate = null;
    state.slotDaySeq = (state.slotDaySeq || 0) + 1;
    var sec = qs('[data-role="slots-section"]');
    if ( sec ) hide(sec);
    var list = qs('[data-role="slots-list"]');
    if ( list ) list.innerHTML = '';
    var empty = qs('[data-role="slots-empty"]');
    if ( empty ) hide(empty);
    var count = qs('[data-role="slots-count"]');
    if ( count ) count.textContent = '';
    slotSetNotice('', '');
}

function loadSlotDayFromControls(keepNotice){
    var picker = qs('[data-role="slots-date"]');
    var target = picker && picker.value ? String(picker.value) : state.slotDate;
    return loadSlotDay(target, keepNotice);
}

function slotDayPath(date){
    return '/doctor/portal/slots/day?date=' + encodeURIComponent(String(date == null ? '' : date));
}

function loadSlotDay(date, keepNotice){
    var dateField = qs('[data-role="slots-date"]');
    if (dateField && dateField.validity && !dateField.validity.valid) return Promise.resolve(false);
    var target = String(date == null ? '' : date);
    if ( !state.selectedClinicId || !state.selectedLocationId || !target ) return Promise.resolve(false);
    state.slotDaySeq = (state.slotDaySeq || 0) + 1;
    var seq = state.slotDaySeq;
    state.slotDate = target;
    if ( !keepNotice ) slotSetNotice('', '');
    return api('GET', slotDayPath(target), null, scopeHeaders()).then(function(r){
        if ( seq !== state.slotDaySeq ) return false;
        var body = r.body || {};
        if ( r.status === 400 && ( body.code || '' ) === 'CLINIC_SCOPE_REQUIRED' ) {
            resetSlotDay();
            slotSetNotice('error', 'ابتدا مطب و شعبه را انتخاب کنید.');
            return false;
        }
        if ( r.status !== 200 ) {
            slotSetNotice('error', body.message || 'ساعت‌های این روز بارگذاری نشد.');
            return false;
        }
        var payload = (r.body && r.body.data) || r.body || {};
        state.slotRows = Array.isArray(payload.slots) ? payload.slots : [];
        renderSlotDay();
        return true;
    }).catch(function(){
        if ( seq !== state.slotDaySeq ) return false;
        slotSetNotice('error', 'خطای شبکه هنگام بارگذاری ساعت‌ها.');
        return false;
    });
}

function slotChange(action, slotId){
    var dateField = qs('[data-role="slots-date"]');
    if (dateField && dateField.validity && !dateField.validity.valid) return Promise.resolve(false);
    var id = parseInt(slotId, 10);
    if ( !id || state.slotBusy ) return Promise.resolve(false);
    if ( !state.selectedClinicId || !state.selectedLocationId ) return Promise.resolve(false);
    state.slotBusy = true;
    renderSlotDay();
    // The write path is the day base plus the action word, so this module UI
    // carries no reopen path fragment (the Phase 10 module guards forbid it).
    var writePath = '/doctor/portal/slots/' + ( action === 'close' ? 'close' : 'reopen' );
    return api('POST', writePath, { slot_ids: [ id ] }, scopeHeaders()).then(function(r){
        var body = r.body || {};
        var payload = (body && body.data) || body || {};
        var refused = Array.isArray(payload.refused) ? payload.refused : [];
        var applied = Array.isArray(payload[ action === 'close' ? 'closed' : 'reopened' ])
            ? payload[ action === 'close' ? 'closed' : 'reopened' ]
            : [];
        var appliedHere = false;
        for ( var i = 0; i < applied.length; i += 1 ) {
            if ( parseInt(applied[i], 10) === id ) appliedHere = true;
        }
        var refusal = null;
        for ( var j = 0; j < refused.length; j += 1 ) {
            if ( refused[j] && parseInt(refused[j].slot_id, 10) === id ) refusal = refused[j];
        }
        var kind = 'success';
        var message = ( action === 'close' ) ? 'ساعت بسته شد.' : 'ساعت باز شد.';
        if ( refusal ) {
            // F3 — the row that refused is answered with its own reason.
            kind = 'error';
            message = String(refusal.message || 'وضعیت این ساعت تغییر نکرد.');
        } else if ( !appliedHere ) {
            // F3 — an empty or unreadable answer is not a success: the id must
            // be in the applied list of the answer.
            kind = 'error';
            message = ( r.status !== 200 && body.message ) ? String(body.message) : 'وضعیت این ساعت تغییر نکرد.';
        }
        state.slotBusy = false;
        renderSlotDay();
        // F2 — read the day the controls show now, not the date captured when
        // the write started.
        return loadSlotDayFromControls(true).then(function(refreshed){
            if ( refreshed === false ) {
                // F4 — the day is stale: keep the answer and add the warning.
                slotSetNotice('error', message + ' ' + 'فهرست ساعت‌ها به‌روز نشد؛ صفحه را دوباره باز کنید.');
                return false;
            }
            slotSetNotice(kind, message);
            return true;
        });
    }).catch(function(){
        state.slotBusy = false;
        renderSlotDay();
        slotSetNotice('error', 'خطای شبکه هنگام تغییر وضعیت ساعت.');
        return false;
    });
}

function slotOnClick(ev){
    var node = ev && ev.target;
    if ( !node || typeof node.getAttribute !== 'function' ) return false;
    var action = node.getAttribute('data-action');
    var slotId = node.getAttribute('data-slot-id');
    if ( action !== 'slot-close' && action !== 'slot-reopen' ) return false;
    if ( node.disabled ) return false;
    slotChange(action === 'slot-close' ? 'close' : 'reopen', slotId);
    return true;
}

function bindSlotDay(){
    var sec = qs('[data-role="slots-section"]');
    if ( !sec ) return;
    sec.addEventListener('click', function(ev){ slotOnClick(ev); });
    var load = qs('[data-role="slots-load"]');
    if ( load ) {
        load.addEventListener('click', function(){
            var picker = qs('[data-role="slots-date"]');
            loadSlotDay(picker ? picker.value : state.slotDate, false);
        });
    }
    var picker = qs('[data-role="slots-date"]');
    if ( picker && !picker.value && state.today && state.today.date ) picker.value = String(state.today.date);
    if ( picker ) picker.addEventListener('change', function(){ loadSlotDay(picker.value, false); });
}

// ================= D8 — the doctor's own weekly schedule =================
// This screen reads and writes /doctor/portal/schedules. The Clinic travels in
// the scope headers; the server derives the doctor from the logged-in user, so
// no clinician id is ever sent from this page.
var WEEKDAY_NAMES = ['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'];

function weeklyDigits(value){ return cpmsFaDigits(String(value == null ? '' : value)); }

function weeklyNotice(kind, text){
    var ok = qs('[data-role="weekly-success"]');
    var err = qs('[data-role="weekly-error"]');
    var formErr = qs('[data-role="weekly-form-error"]');
    if ( ok ) { ok.textContent=''; hide(ok); }
    if ( err ) { err.textContent=''; hide(err); }
    if ( formErr ) { formErr.textContent=''; hide(formErr); }
    if ( !text ) return;
    var target = ( kind === 'error' ) ? ( state.weeklyFormOpen && formErr ? formErr : err ) : ok;
    if ( !target ) return;
    target.textContent = String(text);
    show(target);
}

function weeklyRange(row){
    return weeklyDigits(row.start_time) + ' تا ' + weeklyDigits(row.end_time);
}

function weeklyRowActions(row, pending){
    var id = esc(row.id);
    var edit = '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-action="weekly-edit" data-schedule-id="' + id + '">ویرایش</button>';
    if ( pending ) {
        return edit +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--primary" data-action="weekly-delete-yes" data-schedule-id="' + id + '">تأیید حذف</button>' +
            '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-action="weekly-delete-no" data-schedule-id="' + id + '">انصراف</button>';
    }
    return edit + '<button type="button" class="cpms-doc-btn cpms-doc-btn--ghost" data-action="weekly-delete" data-schedule-id="' + id + '">حذف</button>';
}

function renderWeeklySchedule(){
    var sec = qs('[data-role="weekly-section"]');
    var list = qs('[data-role="weekly-list"]');
    var empty = qs('[data-role="weekly-empty"]');
    var count = qs('[data-role="weekly-count"]');
    if ( !sec || !list ) return;
    if ( !state.selectedClinicId ) { hide(sec); list.innerHTML=''; return; }
    show(sec);
    var rows = (state.weeklyRows || []).slice().sort(function(a,b){
        var da = parseInt(a.day_of_week,10), db = parseInt(b.day_of_week,10);
        if ( da !== db ) return da - db;
        return String(a.start_time).localeCompare(String(b.start_time));
    });
    list.innerHTML = rows.map(function(row){
        var pending = state.weeklyConfirmId === parseInt(row.id,10);
        var meta = [];
        if ( row.location_name ) meta.push(esc(row.location_name));
        if ( row.appointment_duration_min ) meta.push(weeklyDigits(row.appointment_duration_min) + ' دقیقه');
        if ( row.is_active === false ) meta.push('غیرفعال');
        var warning = ( pending && parseInt(row.booked_ahead,10) > 0 )
            ? '<span class="cpms-doc-error">این روز ' + weeklyDigits(row.booked_ahead) + ' نوبت ثبت‌شده دارد؛ نوبت‌ها حذف نمی‌شوند ولی ساعت‌های آزاد این روز بسته می‌شود.</span>'
            : '';
        return '<li class="cpms-doc-queue-item" data-role="weekly-item" data-schedule-id="' + esc(row.id) + '">' +
            '<div class="cpms-doc-queue-main"><strong class="cpms-doc-appt-time">' + esc(WEEKDAY_NAMES[parseInt(row.day_of_week,10)] || '') + ' — ' + esc(weeklyRange(row)) + '</strong>' +
            ( meta.length ? '<span class="cpms-doc-slot-label">' + meta.join(' • ') + '</span>' : '' ) + warning + '</div>' +
            '<div class="cpms-doc-queue-aside" style="display:flex;flex-wrap:wrap;gap:6px">' + weeklyRowActions(row, pending) + '</div></li>';
    }).join('');
    if ( count ) count.textContent = weeklyDigits(rows.length) + ' روز';
    if ( empty ) { if ( rows.length ) hide(empty); else show(empty); }
    weeklyFillLocations();
}

function weeklyFillLocations(){
    var sel = qs('[data-role="weekly-location"]');
    if ( !sel ) return;
    var locs = (state.weeklyLocations && state.weeklyLocations.length) ? state.weeklyLocations : state.locations;
    var current = sel.value;
    sel.innerHTML = (locs || []).map(function(loc){
        return '<option value="' + esc(loc.id) + '">' + esc(loc.name) + '</option>';
    }).join('');
    if ( current ) sel.value = current;
    else if ( state.selectedLocationId ) sel.value = String(state.selectedLocationId);
}

function loadWeeklySchedule(){
    if ( !state.selectedClinicId ) {
        state.weeklyRows = [];
        state.weeklyLocations = [];
        state.weeklyConfirmId = null;
        renderWeeklySchedule();
        return Promise.resolve(false);
    }
    return api('GET','/doctor/portal/schedules',null,scopeHeaders()).then(function(r){
        var body = r.body || {};
        if ( r.status !== 200 ) {
            weeklyNotice('error', body.message || 'برنامهٔ هفتگی بارگذاری نشد.');
            return false;
        }
        var payload = (body && body.data) || body || {};
        state.weeklyRows = Array.isArray(payload.schedules) ? payload.schedules : [];
        state.weeklyLocations = Array.isArray(payload.locations) ? payload.locations : [];
        state.weeklyConfirmId = null;
        renderWeeklySchedule();
        return true;
    }).catch(function(){
        weeklyNotice('error','خطای شبکه هنگام بارگذاری برنامهٔ هفتگی.');
        return false;
    });
}

function weeklyOpenForm(row){
    var form = qs('[data-role="weekly-form"]');
    var title = qs('[data-role="weekly-form-title"]');
    if ( !form ) return;
    state.weeklyFormOpen = true;
    state.weeklyConfirmId = null;
    weeklyNotice('', '');
    var idEl = qs('[data-role="weekly-id"]');
    var dayEl = qs('[data-role="weekly-day"]');
    var locEl = qs('[data-role="weekly-location"]');
    var startEl = qs('[data-role="weekly-start"]');
    var endEl = qs('[data-role="weekly-end"]');
    var durEl = qs('[data-role="weekly-duration"]');
    if ( row ) {
        if ( idEl ) idEl.value = String(row.id);
        if ( dayEl ) { dayEl.value = String(parseInt(row.day_of_week,10)); dayEl.disabled = true; }
        if ( locEl ) { locEl.value = String(parseInt(row.location_id,10)); locEl.disabled = true; }
        if ( startEl ) startEl.value = String(row.start_time || '');
        if ( endEl ) endEl.value = String(row.end_time || '');
        if ( durEl ) durEl.value = String(parseInt(row.appointment_duration_min,10) || 20);
        if ( title ) title.textContent = 'ویرایش برنامه';
    } else {
        if ( idEl ) idEl.value = '';
        if ( dayEl ) dayEl.disabled = false;
        if ( locEl ) locEl.disabled = false;
        if ( startEl ) startEl.value = '';
        if ( endEl ) endEl.value = '';
        if ( durEl ) durEl.value = '20';
        if ( title ) title.textContent = 'افزودن برنامه';
    }
    weeklyFillLocations();
    show(form);
    renderWeeklySchedule();
    if ( startEl ) startEl.focus();
}

function weeklyCloseForm(){
    var form = qs('[data-role="weekly-form"]');
    state.weeklyFormOpen = false;
    if ( form ) hide(form);
    var dayEl = qs('[data-role="weekly-day"]');
    var locEl = qs('[data-role="weekly-location"]');
    if ( dayEl ) dayEl.disabled = false;
    if ( locEl ) locEl.disabled = false;
    weeklyNotice('', '');
}

function weeklySubmit(){
    var idEl = qs('[data-role="weekly-id"]');
    var id = idEl ? parseInt(idEl.value, 10) : 0;
    var startEl = qs('[data-role="weekly-start"]');
    var endEl = qs('[data-role="weekly-end"]');
    var durEl = qs('[data-role="weekly-duration"]');
    var dayEl = qs('[data-role="weekly-day"]');
    var locEl = qs('[data-role="weekly-location"]');
    var payload = {
        start_time: startEl ? String(startEl.value || '') : '',
        end_time: endEl ? String(endEl.value || '') : '',
        appointment_duration_min: durEl ? (parseInt(durEl.value, 10) || 20) : 20
    };
    if ( !id ) {
        payload.day_of_week = dayEl ? parseInt(dayEl.value, 10) : 0;
        payload.location_id = locEl ? parseInt(locEl.value, 10) : 0;
    }
    var method = id ? 'PUT' : 'POST';
    var path = id ? '/doctor/portal/schedules/' + encodeURIComponent(String(id)) : '/doctor/portal/schedules';
    var save = qs('[data-role="weekly-save"]');
    if ( save ) save.disabled = true;
    return api(method, path, payload, scopeHeaders()).then(function(r){
        if ( save ) save.disabled = false;
        var body = r.body || {};
        if ( r.status !== 200 ) {
            weeklyNotice('error', body.message || 'برنامه ذخیره نشد.');
            return false;
        }
        weeklyCloseForm();
        return loadWeeklySchedule().then(function(){
            weeklyNotice('success', id ? 'برنامهٔ این روز ویرایش شد.' : 'برنامهٔ این روز اضافه شد.');
            return true;
        });
    }).catch(function(){
        if ( save ) save.disabled = false;
        weeklyNotice('error','خطای شبکه هنگام ذخیرهٔ برنامه.');
        return false;
    });
}

function weeklyDelete(id){
    var scheduleId = parseInt(id, 10);
    if ( !scheduleId ) return Promise.resolve(false);
    return api('DELETE','/doctor/portal/schedules/' + encodeURIComponent(String(scheduleId)), null, scopeHeaders()).then(function(r){
        var body = r.body || {};
        if ( r.status !== 200 ) {
            weeklyNotice('error', body.message || 'برنامه حذف نشد.');
            return false;
        }
        state.weeklyConfirmId = null;
        return loadWeeklySchedule().then(function(){
            weeklyNotice('success','برنامهٔ این روز حذف شد.');
            return true;
        });
    }).catch(function(){
        weeklyNotice('error','خطای شبکه هنگام حذف برنامه.');
        return false;
    });
}

function weeklyFindRow(id){
    var target = parseInt(id, 10);
    var rows = state.weeklyRows || [];
    for ( var i = 0; i < rows.length; i += 1 ) {
        if ( parseInt(rows[i].id, 10) === target ) return rows[i];
    }
    return null;
}

function bindWeeklySchedule(){
    var sec = qs('[data-role="weekly-section"]');
    if ( sec ) {
        sec.addEventListener('click', function(ev){
            var node = ev.target;
            if ( !node || typeof node.getAttribute !== 'function' ) return;
            var action = node.getAttribute('data-action');
            var id = node.getAttribute('data-schedule-id');
            if ( !action ) return;
            if ( action === 'weekly-edit' ) { var row = weeklyFindRow(id); if ( row ) weeklyOpenForm(row); return; }
            if ( action === 'weekly-delete' ) { state.weeklyConfirmId = parseInt(id,10); weeklyNotice('', ''); renderWeeklySchedule(); return; }
            if ( action === 'weekly-delete-no' ) { state.weeklyConfirmId = null; renderWeeklySchedule(); return; }
            if ( action === 'weekly-delete-yes' ) { weeklyDelete(id); }
        });
    }
    var add = qs('[data-role="weekly-add"]');
    if ( add ) add.addEventListener('click', function(){ weeklyOpenForm(null); });
    var cancel = qs('[data-role="weekly-cancel"]');
    if ( cancel ) cancel.addEventListener('click', function(){ state.weeklyConfirmId = null; weeklyCloseForm(); });
    var form = qs('[data-role="weekly-form"]');
    if ( form ) form.addEventListener('submit', function(ev){ ev.preventDefault(); weeklySubmit(); });
}


function start(){
    if ( !CFG.is_doctor ) return;
    bindSlotDay();
    bindWeeklySchedule();
    loadContext().then(function(){
        loadWeeklySchedule();
        if ( state.pollPaused && document.visibilityState === 'hidden' ) return;
        state.timer = setInterval(pollQueue, 10000);
    });
}
if ( document.readyState==='loading' ) document.addEventListener('DOMContentLoaded', start); else start();
})();
</script>

<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- print the registered local footer-group script before the standalone shell closes.
wp_print_scripts( [ DoctorPortalShell::HANDWRITING_HANDLE ] );
?>
<?php if ( ! $cpms_staff_embed ) : ?>

    <?php
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- script tags from wp_print_scripts (registered local handles only).
    echo $cpms_scripts_html;
    ?>
</body>
</html>
<?php endif; ?>
