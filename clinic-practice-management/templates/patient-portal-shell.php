<?php
/**
 * Production standalone Patient Portal shell template (Phase 9 Slice 3).
 *
 * Owns the full HTML document. Deliberately does NOT call:
 *   get_header() / get_footer() / wp_head() / wp_footer() / wp_body_open()
 * so the active Theme never controls header/footer/layout/navigation/shell.
 *
 * WordPress lifecycle already ran (query, auth, cookies). Session, current user,
 * and `wp_rest` nonces remain available. Assets are printed explicitly and only
 * for this surface (PatientPortalShell::enqueue_for_portal).
 *
 * @package ClinicCore
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

use ClinicCore\Admin\PatientPortalPage;
use ClinicCore\Frontend\PatientOtpLogin;
use ClinicCore\Frontend\PatientPortalShell;
use ClinicCore\Frontend\PublicBookingAssets;
use ClinicCore\Frontend\StaffPortalShell;

// Fail-safe: if loaded outside the normal request lifecycle, exit quietly.
if ( ! function_exists( 'wp_get_current_user' ) ) {
	return;
}

// Ensure portal-scoped handles are registered/enqueued even if template_include
// runs before wp_enqueue_scripts in some test paths.
PatientPortalShell::register_handles();
PatientPortalShell::enqueue_for_portal();

$cpms_user       = wp_get_current_user();
$cpms_logged_in  = ( $cpms_user instanceof WP_User && (int) $cpms_user->ID > 0 );
$cpms_is_patient = $cpms_logged_in && PatientPortalPage::isPatientOnly( $cpms_user );
$cpms_login_name = '';
if ( $cpms_logged_in ) {
	$cpms_login_name   = trim( (string) $cpms_user->first_name . ' ' . (string) $cpms_user->last_name );
	$cpms_display_name = trim( (string) $cpms_user->display_name );
	if ( '' === $cpms_login_name && '' !== $cpms_display_name && $cpms_display_name !== (string) $cpms_user->user_login && $cpms_display_name !== (string) $cpms_user->user_email ) {
		$cpms_login_name = $cpms_display_name;
	}
}
if ( '' === $cpms_login_name && $cpms_logged_in ) {
	$cpms_login_name = 'کاربر گرامی';
}

$cpms_portal_url = PatientPortalShell::portal_url();
$cpms_logout_url = $cpms_logged_in ? wp_logout_url( $cpms_portal_url ) : '';

$cpms_charset = (string) get_bloginfo( 'charset' );
if ( $cpms_charset === '' ) {
	$cpms_charset = 'UTF-8';
}
$cpms_site_name = (string) get_bloginfo( 'name' );

// Capture body content without theme chrome.
ob_start();
if ( $cpms_is_patient ) {
	// Existing Slice 1/2 portal surface (appointments, cancel, notifications, config).
	PatientPortalPage::render();
} elseif ( $cpms_logged_in ) {
	// Staff / multi-role / non-patient: no Patient data, no Patient authority.
	echo '<section class="cpms-patient-portal-shell__notice" role="status" data-role="portal-access-denied">';
	echo '<h2>دسترسی پورتال بیمار</h2>';
	echo '<p>این پورتال فقط برای بیماران است. حساب کاربری شما نقش بیمارِ خالص ندارد.</p>';
	echo '<p><a class="cpms-pp-btn cpms-pp-btn--primary" href="' . esc_url( admin_url() ) . '">بازگشت به پیشخوان</a></p>';
	echo '</section>';
} else {
	// Unauthenticated: no Patient queries/PHI; use the existing OTP login routes.
	PatientOtpLogin::render();
}
$cpms_body_html = (string) ob_get_clean();

// Collect only the portal-scoped local assets (no theme wp_head/wp_footer).
// The existing public-booking handles are added only when the authenticated
// portal body actually rendered a trusted Clinic booking surface.
$cpms_style_handles    = [ PatientPortalShell::CSS_HANDLE ];
$cpms_script_handles   = [ PatientPortalShell::JS_HANDLE ];
$cpms_has_booking_body = str_contains( $cpms_body_html, 'class="cpms-public-booking' );
if ( $cpms_is_patient ) {
	$cpms_style_handles[]  = StaffPortalShell::JALALI_HANDLE;
	$cpms_script_handles[] = StaffPortalShell::JALALI_HANDLE;
}
$cpms_body_class = $cpms_is_patient
	? 'cpms-patient-portal-shell-body cpms-jalali-scope'
	: 'cpms-patient-portal-shell-body';
if ( $cpms_has_booking_body && ( wp_style_is( PublicBookingAssets::HANDLE, 'enqueued' ) || wp_style_is( PublicBookingAssets::HANDLE, 'queue' ) ) ) {
	$cpms_style_handles[] = PublicBookingAssets::HANDLE;
}
if ( $cpms_has_booking_body && ( wp_script_is( PublicBookingAssets::HANDLE, 'enqueued' ) || wp_script_is( PublicBookingAssets::HANDLE, 'queue' ) ) ) {
	$cpms_script_handles[] = PublicBookingAssets::HANDLE;
}

ob_start();
wp_print_styles( $cpms_style_handles );
$cpms_styles_html = (string) ob_get_clean();

// The shared Persian text helper and the in-page confirm/prompt dialog load in
// the HEAD, in the same dependency order the staff/doctor shells register them
// (`cpms-dialog` depends on `cpms-ui-text`), so inline server-rendered scripts
// can rely on `window.CpmsDialog` while they parse. Styles are injected by the
// script itself — there is no separate dialog stylesheet to print.
$cpms_dialog_handles = [];
foreach ( [ StaffPortalShell::UI_TEXT_HANDLE, StaffPortalShell::DIALOG_HANDLE ] as $cpms_handle ) {
	if ( wp_script_is( $cpms_handle, 'registered' ) ) {
		$cpms_dialog_handles[] = $cpms_handle;
	}
}
$cpms_dialog_scripts_html = '';
if ( [] !== $cpms_dialog_handles ) {
	ob_start();
	wp_print_scripts( $cpms_dialog_handles );
	$cpms_dialog_scripts_html = (string) ob_get_clean();
}

ob_start();
wp_print_scripts( $cpms_script_handles );
$cpms_scripts_html = (string) ob_get_clean();

?><!DOCTYPE html>
<html lang="fa" dir="rtl" data-cpms-patient-portal="shell" data-cpms-portal="patient">
<head>
<meta charset="<?php echo esc_attr( $cpms_charset ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( 'پورتال بیمار' . ( $cpms_site_name !== '' ? ' — ' . $cpms_site_name : '' ) ); ?></title>
<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- style tags from wp_print_styles (registered local handles only).
echo $cpms_styles_html;
?>
<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_print_scripts tags.
echo $cpms_dialog_scripts_html;
?>
</head>
<body class="<?php echo esc_attr( $cpms_body_class ); ?>">
<?php \ClinicCore\Application\Licensing\DemoNotice::render(); ?>
<div
	id="cpms-patient-portal-shell"
	class="cpms-patient-portal-shell"
	data-cpms-patient-portal-shell="v1"
	data-shell-contract="patient-v1"
	<?php echo $cpms_is_patient ? 'data-shell-user="patient"' : ( $cpms_logged_in ? 'data-shell-user="non-patient"' : 'data-shell-user="anonymous"' ); ?>
>
	<header class="cpms-patient-portal-shell__header" role="banner" data-role="portal-header">
		<div class="cpms-patient-portal-shell__brand">
			<span class="cpms-patient-portal-shell__mark" aria-hidden="true">CPMS</span>
			<div class="cpms-patient-portal-shell__titles">
				<p class="cpms-patient-portal-shell__product">پورتال بیمار</p>
				<?php if ( $cpms_is_patient ) : ?>
					<p class="cpms-patient-portal-shell__title" data-role="portal-header-title">داشبورد بیمار</p>
				<?php else : ?>
					<h1 class="cpms-patient-portal-shell__title">پورتال بیمار</h1>
				<?php endif; ?>
			</div>
		</div>
		<?php if ( $cpms_is_patient ) : ?>
			<div class="cpms-patient-portal-shell__session">
				<span class="cpms-patient-portal-shell__who" data-role="portal-user"><?php echo esc_html( $cpms_login_name ); ?></span>
				<a class="cpms-pp-btn cpms-pp-btn--ghost" data-role="portal-logout" href="<?php echo esc_url( $cpms_logout_url ); ?>">خروج</a>
			</div>
		<?php elseif ( $cpms_logged_in ) : ?>
			<div class="cpms-patient-portal-shell__session">
				<a class="cpms-pp-btn cpms-pp-btn--ghost" href="<?php echo esc_url( $cpms_logout_url ); ?>">خروج</a>
			</div>
		<?php endif; ?>
	</header>

	<?php if ( $cpms_is_patient ) : ?>
	<nav class="cpms-patient-portal-shell__nav" role="navigation" aria-label="ناوبری پورتال بیمار" data-role="patient-nav">
		<ul class="cpms-patient-portal-shell__nav-list">
			<li><a class="is-active" href="<?php echo esc_url( $cpms_portal_url ); ?>#dashboard" data-role="nav-dashboard" aria-current="page">داشبورد</a></li>
			<li><a href="<?php echo esc_url( $cpms_portal_url ); ?>#booking" data-role="nav-booking">رزرو نوبت</a></li>
			<li><a href="<?php echo esc_url( $cpms_portal_url ); ?>#appointments" data-role="nav-appointments">نوبت‌های من</a></li>
			<li><a href="<?php echo esc_url( $cpms_portal_url ); ?>#profile" data-role="nav-profile">پروفایل</a></li>
			<li><a href="<?php echo esc_url( $cpms_portal_url ); ?>#enrollment" data-role="nav-enrollment">ثبت پرونده</a></li>
			<li><a href="<?php echo esc_url( $cpms_portal_url ); ?>#visits" data-role="nav-visits"><?php esc_html_e( 'ویزیت‌های من', 'cpms' ); ?></a></li>
			<li><a href="<?php echo esc_url( $cpms_portal_url ); ?>#prescriptions" data-role="nav-prescriptions"><?php esc_html_e( 'نسخه‌های من', 'cpms' ); ?></a></li>
			<li><a href="<?php echo esc_url( $cpms_portal_url ); ?>#files" data-role="nav-files"><?php esc_html_e( 'فایل‌های من', 'cpms' ); ?></a></li>
		</ul>
	</nav>
	<?php endif; ?>

	<main class="cpms-patient-portal-shell__main" role="main" data-role="portal-main" id="cpms-patient-portal-main">
		<?php
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup produced by PatientPortalPage (escaped internally) or static safe notices above.
		echo $cpms_body_html;
		?>
	</main>

	<footer class="cpms-patient-portal-shell__footer" role="contentinfo" data-role="portal-footer">
		<p class="cpms-patient-portal-shell__footer-text">پورتال بیمار · CPMS</p>
	</footer>
</div>
<?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- script tags from wp_print_scripts (registered local handles only).
echo $cpms_scripts_html;
?>
</body>
</html>
