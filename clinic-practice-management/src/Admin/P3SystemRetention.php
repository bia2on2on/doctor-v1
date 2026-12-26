<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Backup\RestoreBarrierGate;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseGate;

final class P3SystemRetention {
	private const LABELS = array( 'notifications' => 'اعلان‌های داخلی بایگانی‌شده', 'operations' => 'گزارش‌های عملیاتی' );
	public static function save( string $kind, int $days, string $nonce ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! isset( self::LABELS[ $kind ] ) || ! wp_verify_nonce( $nonce, 'cpms_system_days_' . $kind ) || $days < 1 || $days > 36500 || RestoreBarrierGate::blocked() || ! App::licenseGate()->assert( LicenseGate::OP_SETTINGS_WRITE )->allowed ) {
			return false;
		}
		$s = App::installationSettings();
		if ( 'notifications' === $kind ) {
			$s->setNotifArchiveDays( $days );
			return $days === $s->getNotifArchiveDays();
		}
		$s->setOplogRetentionDays( $days );
		return $days === $s->getOplogRetentionDays();
	}
	public static function handle(): void {
		$days  = (int) filter_input( INPUT_POST, 'days', FILTER_VALIDATE_INT );
		$kind  = sanitize_key( (string) filter_input( INPUT_POST, 'kind' ) );
		$nonce = sanitize_text_field( (string) filter_input( INPUT_POST, '_wpnonce' ) );
		$back  = array( 'page' => 'cpms-system', 'section' => 'status' );
		if ( ! self::save( $kind, $days, $nonce ) ) {
			// شکست با پیامِ خطای فارسی به همان برگه برمی‌گردد تا کاربر پیغام را
			// کنارِ خودِ فرم ببیند؛ پیام قبلی فقط در صفحهٔ wp_die دیده می‌شد.
			wp_safe_redirect( add_query_arg( array_merge( $back, array( 'cpms_notice' => 'error_retention' ) ), admin_url( 'admin.php' ) ) . '#p3-system-days' );
			exit;
		}
		wp_safe_redirect( add_query_arg( array_merge( $back, array( 'cpms_notice' => 'saved_retention' ) ), admin_url( 'admin.php' ) ) . '#p3-system-days' );
		exit;
	}
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = App::installationSettings();
		echo '<section id="p3-system-days"><h2>نگهداری داده‌های فنی در کل سایت</h2><p>کاهش این مدت می‌تواند باعث حذف زودتر داده‌های فنی قدیمی شود؛ شامل سوابق پزشکی و حسابرسی نیست.</p>';
		// پیام «ذخیره شد / ذخیره نشد» پس از admin_post_cpms_system_days بازمی‌گردد.
		$notice = isset( $_GET['cpms_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['cpms_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- فقط نمایش پیام پس از بازگشت از همان فرم
		if ( 'saved_retention' === $notice ) {
			echo '<div class="notice notice-success inline" data-cpms-notice="saved"><p>' . esc_html( 'ذخیره شد؛ مدت نگهداری داده‌های فنی به‌روز شد.' ) . '</p></div>';
		} elseif ( 'error_retention' === $notice ) {
			echo '<div class="notice notice-error inline" data-cpms-notice="error"><p>' . esc_html( 'ذخیره نشد؛ تنظیم سراسری پذیرفته نشد و هیچ مقداری ذخیره نشد.' ) . '</p></div>';
		}
		foreach ( self::LABELS as $key => $label ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'cpms_system_days_' . $key );
			echo '<input type="hidden" name="action" value="cpms_system_days"><input type="hidden" name="kind" value="' . esc_attr( $key ) . '"><label>' . esc_html( $label ) . ' (روز) <input required type="number" min="1" max="36500" name="days" value="' . esc_attr( (string) ( 'notifications' === $key ? $s->getNotifArchiveDays() : $s->getOplogRetentionDays() ) ) . '"></label> <button class="button">ذخیره</button></form>';
		}
		echo '</section>';
	}
}
