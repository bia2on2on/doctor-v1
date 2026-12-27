<?php
declare( strict_types=1 );

namespace ClinicCore\Admin;

use ClinicCore\Application\Sms\SmsSetupGuide;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;

/**
 * CPMS-20261224-059 (box A) — renders the Persian SMS setup guide and the status
 * checklist.
 *
 * The same three blocks appear in three places, which is why they live here: the
 * SMS settings page carries the full guide, the manager dashboard carries the
 * warning when a code is missing, and the setup wizard's finish step carries the
 * same warning with a link.
 *
 * Reading only. This class changes no setting and sends no message.
 */
final class SmsSetupGuideView {

	/** The templates setting for one Clinic, or an empty array when unreadable. */
	public static function templates( int $clinic_id ): array {
		if ( $clinic_id <= 0 ) {
			return [];
		}
		try {
			$settings = App::settingsFactory()->forClinic( $clinic_id );
			$value    = $settings->get( 'sms.templates', [] );

			return is_array( $value ) ? $value : [];
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/** The SMS settings URL for the reader, or an empty string when they may not open it. */
	public static function settings_url(): string {
		if ( ! current_user_can( RolesAndCapabilities::SMS_CONFIG ) ) {
			return '';
		}
		$clinic_id = 0;
		try {
			$clinic_id = (int) App::scope()->clinicId;
		} catch ( \Throwable $e ) {
			$clinic_id = 0;
		}
		$args = [ 'page' => 'cpms-settings', 'tab' => 'sms' ];
		if ( $clinic_id > 0 ) {
			$args['clinic_id'] = $clinic_id;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The full guide for the SMS settings page: the plain statement, the status
	 * checklist, the general steps, the provider-specific steps and the error table.
	 */
	public static function render_full( int $clinic_id ): void {
		$templates = self::templates( $clinic_id );

		echo '<div dir="rtl" id="cpms-sms-guide" style="margin:16px 0;padding:16px;background:#fff;border:1px solid #c3c4c7;border-radius:4px">';
		echo '<h2>راهنمای راه‌اندازی پیامک — گام‌به‌گام</h2>';

		echo '<div class="notice notice-warning inline" style="margin:8px 0"><p><strong>'
			. esc_html( SmsSetupGuide::plain_statement() ) . '</strong></p></div>';

		self::render_checklist( $templates );

		echo '<h3>گام‌های کلی</h3><ol>';
		foreach ( SmsSetupGuide::general_steps() as $step ) {
			echo '<li>' . esc_html( $step ) . '</li>';
		}
		echo '</ol>';

		echo '<h3>کار هر رویداد چیست</h3>';
		echo '<table class="widefat striped"><thead><tr><th>رویداد</th><th>چه می‌فرستد</th><th>چرا لازم است</th><th>چه وقت آماده است</th></tr></thead><tbody>';
		foreach ( SmsSetupGuide::pattern_events() as $event => $info ) {
			unset( $event );
			echo '<tr><td><strong>' . esc_html( (string) $info['label'] ) . '</strong></td>'
				. '<td>' . esc_html( (string) $info['what'] ) . '</td>'
				. '<td>' . esc_html( (string) $info['why'] ) . '</td>'
				. '<td>' . esc_html( (string) $info['ready_when'] ) . '</td></tr>';
		}
		echo '</tbody></table>';

		self::render_provider_steps();
		self::render_errors();

		echo '</div>';
	}

	/**
	 * The status checklist: which of the four pattern events are ready.
	 */
	public static function render_checklist( array $templates ): void {
		$status = SmsSetupGuide::status( $templates );
		$ready  = SmsSetupGuide::ready_count( $templates );
		$total  = count( $status );

		echo '<h3>وضعیت آمادگی چهار رویداد</h3>';
		echo '<p><strong>' . esc_html( self::persian( (string) $ready ) . ' از ' . self::persian( (string) $total ) . ' رویداد آماده است.' ) . '</strong></p>';
		echo '<table class="widefat striped" id="cpms-sms-checklist"><thead><tr>'
			. '<th>رویداد</th><th>وضعیت</th><th>کد الگو</th></tr></thead><tbody>';
		foreach ( $status as $row ) {
			$badge = $row['ready']
				? '<span class="cpms-badge cpms-ok">آماده</span>'
				: '<span class="cpms-badge cpms-danger">ناقص — کد الگو وارد نشده</span>';
			echo '<tr><td>' . esc_html( $row['label'] ) . '</td><td>' . $badge // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both branches are literal markup.
				. '</td><td dir="ltr">' . esc_html( $row['ready'] ? $row['code'] : '—' ) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ( $ready < $total ) {
			echo '<p>رویدادهایی که «ناقص» نشان می‌دهند پیامک نمی‌فرستند. '
				. esc_html( SmsSetupGuide::plain_statement() ) . '</p>';
		}
	}

	/**
	 * The provider-specific steps, each with the official URL it was read from.
	 */
	private static function render_provider_steps(): void {
		echo '<h3>گام‌های مخصوص هر سرویس‌دهنده</h3>';
		echo '<p class="description">این بخش از مستندات رسمی خودِ سرویس‌دهنده‌ها نوشته شده است. '
			. 'نام منوهای پنل از مستندات رسمی برداشته شده و جایی که مستندات نامی نبرده، همین را نوشته‌ایم.</p>';

		foreach ( SmsSetupGuide::provider_steps() as $id => $info ) {
			echo '<details style="margin:6px 0"><summary><strong>' . esc_html( (string) $info['label'] ) . '</strong></summary>';
			echo '<ul>';
			echo '<li>' . esc_html( (string) $info['key_where'] ) . '</li>';
			echo '<li>' . esc_html( (string) $info['pattern_where'] ) . '</li>';
			echo '<li>' . esc_html( (string) $info['menu_note'] ) . '</li>';
			if ( (string) $info['docs'] !== '' ) {
				echo '<li>مستندات رسمی: <a href="' . esc_url( (string) $info['docs'] )
					. '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) $info['docs'] ) . '</a></li>';
			}
			echo '</ul></details>';
			unset( $id );
		}
	}

	/** The common errors with their meaning and the fix. */
	private static function render_errors(): void {
		echo '<h3>خطاهای رایج، معنی هرکدام و راه‌حل</h3>';
		echo '<table class="widefat striped"><thead><tr><th>نشانه</th><th>معنی</th><th>چه کنید</th></tr></thead><tbody>';
		foreach ( SmsSetupGuide::common_errors() as $row ) {
			echo '<tr><td>' . esc_html( $row['symptom'] ) . '</td><td>' . esc_html( $row['meaning'] )
				. '</td><td>' . esc_html( $row['fix'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The warning for the manager dashboard and the wizard finish step.
	 *
	 * Prints nothing when the four codes are present. Prints the reason, the plain
	 * statement and a link the reader may open otherwise.
	 */
	public static function render_missing_warning( int $clinic_id, string $where ): void {
		$templates = self::templates( $clinic_id );
		if ( SmsSetupGuide::all_ready( $templates ) ) {
			return;
		}
		$ready = SmsSetupGuide::ready_count( $templates );

		echo '<div class="notice notice-warning" dir="rtl" style="padding:12px 16px" id="cpms-sms-missing-' . esc_attr( $where ) . '">';
		echo '<p><strong>کد الگوی پیامک کامل نیست ('
			. esc_html( self::persian( (string) $ready ) . ' از ۴ رویداد آماده است' ) . ')</strong></p>';
		echo '<p>' . esc_html( SmsSetupGuide::plain_statement() ) . '</p>';
		echo '<p>برای دیدن این‌که کدام رویداد ناقص است و کدش را از کجا بیاورید، به راهنمای راه‌اندازی پیامک بروید.</p>';

		$url = self::settings_url();
		if ( $url !== '' ) {
			echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">رفتن به «پیامک و اعلان‌ها» و دیدن راهنما</a></p>';
		} else {
			echo '<p>حساب شما مجوز باز کردن تنظیمات پیامک را ندارد؛ این متن را به مدیر مطب بدهید تا کدها را وارد کند.</p>';
		}
		echo '</div>';
	}

	/** Persian digits for a small number. */
	private static function persian( string $value ): string {
		return \ClinicCore\Domain\Time\PersianDigits::digits( $value );
	}
}
