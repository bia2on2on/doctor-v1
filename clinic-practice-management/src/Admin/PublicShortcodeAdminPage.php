<?php
/**
 * Shortcode admin helper for CPMS public booking.
 *
 * @package ClinicCore
 */

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Clinic\PublicClinicDirectory;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Frontend\PublicBookingShortcode;

/**
 * Clinic-scoped shortcode examples and public listing consent.
 */
final class PublicShortcodeAdminPage {

	public const PAGE_SLUG = 'cpms-shortcodes';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
	}

	public static function menu(): void {
		// B-1: از «ابزارها» به «مدیریت مطب» (capability صفحه: manage_options).
		add_submenu_page(
			CpmsAdminMenu::parent_slug(),
			'کدهای کوتاه و نمایش در سایت',
			'کدهای کوتاه CPMS',
			'manage_options',
			self::PAGE_SLUG,
			array( self::class, 'render' )
		);
		// صفحهٔ کمکی در زیرمنو شلوغی نمی‌سازد؛ از ناوبری بخش‌ها و URL مستقیم در دسترس است.
		CpmsAdminMenu::hide_from_submenu( self::PAGE_SLUG );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			RefusalNotice::die_with( 'no_capability' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
		}

		echo '<div class="wrap" dir="rtl">';
		echo '<h1>کدهای کوتاه و نمایش در سایت</h1>';
		self::render_body();
		echo '</div>';
	}

	/**
	 * Body of the shortcode screen without its wrapper and heading.
	 *
	 * The standalone page (cpms-shortcodes) and the «کدهای کوتاه» tab of the
	 * settings hub both render this; the capability gate stays in render().
	 */
	public static function render_body(): void {
		$actor_user_id  = (int) get_current_user_id();
		$clinic_choices = self::authorized_clinic_choices( $actor_user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; never authority
		$requested_clinic_id = isset( $_GET['clinic_id'] ) && is_scalar( $_GET['clinic_id'] )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selector; never authority
			? absint( wp_unslash( (string) $_GET['clinic_id'] ) )
			: 0;
		$clinic_id = 0;
		foreach ( $clinic_choices as $choice ) {
			if ( (int) $choice['clinic_id'] === $requested_clinic_id ) {
				$clinic_id = $requested_clinic_id;
				break;
			}
		}
		$save_result     = PublicListingAdminAction::maybe_save( $clinic_id, $actor_user_id );
		$is_listed       = ( new PublicClinicDirectory() )->is_listed( $clinic_id );
		$registered_tags = self::registered_cpms_shortcodes();
		?>
			<p class="description">کد کوتاه را در محتوای برگه یا نوشتهٔ وردپرس، یا در بلوک «کد کوتاه»، قرار دهید. این ابزار برگه‌ای به‌صورت خودکار ایجاد نمی‌کند؛ محل نمایش را خودتان انتخاب کنید.</p>

			<?php if ( $clinic_choices !== array() ) : ?>
				<form method="get" action="<?php echo esc_url( SettingsAdmin::body_page_url( self::PAGE_SLUG, 'shortcodes' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( SettingsAdmin::body_page_slug( self::PAGE_SLUG ) ); ?>">
					<?php foreach ( SettingsAdmin::body_extra_hidden( 'shortcodes' ) as $hidden_name => $hidden_value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( (string) $hidden_name ); ?>" value="<?php echo esc_attr( (string) $hidden_value ); ?>">
					<?php endforeach; ?>
					<label for="cpms_shortcode_clinic">مطب مجاز</label>
					<select id="cpms_shortcode_clinic" name="clinic_id" required>
						<option value="">انتخاب مطب</option>
						<?php foreach ( $clinic_choices as $choice ) : ?>
							<option value="<?php echo (int) $choice['clinic_id']; ?>" <?php selected( $clinic_id, (int) $choice['clinic_id'] ); ?>><?php echo esc_html( (string) $choice['clinic_name'] ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button">نمایش کد</button>
					<p class="description">فهرست فقط مطبهایی را نشان می‌دهد که عضویت فعال و مجوز محلیِ پیکربندی برای آن‌ها دارید. شناسهٔ واردشده از نشانی صفحه به‌تنهایی دسترسی ایجاد نمی‌کند.</p>
				</form>
			<?php else : ?>
				<div class="notice notice-warning"><p>برای نمایش کد وابسته به مطب، علاوه بر دسترسی مدیریت وردپرس، عضویت فعال و مجوز پیکربندی همان مطب لازم است. از مدیر مطب بخواهید عضویت شما را بررسی کند. <a href="<?php echo esc_url( admin_url() ); ?>">بازگشت به پیشخوان</a></p></div>
			<?php endif; ?>

			<?php if ( $clinic_choices !== array() && $clinic_id <= 0 ) : ?>
				<div class="notice notice-info"><p>برای نمایش کد، مطب را صریحاً انتخاب کنید؛ هیچ مطب پیش‌فرضی حدس زده نمی‌شود. <a href="#cpms_shortcode_clinic">انتخاب مطب</a></p></div>
			<?php endif; ?>

			<?php if ( false === $save_result ) : ?>
				<div class="notice notice-error"><p>تنظیم نمایش عمومی ذخیره نشد یا تأیید آن ممکن نبود.</p></div>
			<?php elseif ( true === $save_result ) : ?>
				<div class="notice notice-success"><p>تنظیم نمایش عمومی ذخیره شد.</p></div>
			<?php endif; ?>

			<?php if ( $clinic_id > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( add_query_arg( 'clinic_id', $clinic_id, SettingsAdmin::body_page_url( self::PAGE_SLUG, 'shortcodes' ) ) ); ?>">
					<?php wp_nonce_field( 'cpms_public_listing_' . $clinic_id, 'cpms_public_listing_nonce' ); ?>
					<input type="hidden" name="cpms_public_listing_save" value="1">
					<label><input type="checkbox" name="cpms_public_listing_enabled" value="1" <?php checked( $is_listed ); ?>> نمایش عمومی این مرکز</label>
					<p class="description">با فعال کردن این گزینه، نام این مرکز، پزشکان، محل‌های نوبت‌پذیر و زمان‌های آزاد برای بازدیدکنندگان سایت قابل مشاهده می‌شوند.</p>
					<button type="submit" class="button">ذخیرهٔ تنظیم نمایش عمومی</button>
				</form>
			<?php endif; ?>

			<?php if ( $clinic_id > 0 && $registered_tags !== array() ) : ?>
				<h2>کدهای کوتاه ثبت‌شده</h2>
				<?php foreach ( $registered_tags as $tag ) : ?>
					<section class="card" style="max-width: 760px; padding: 16px;">
						<h3>رزرو نوبت در سایت</h3>
						<p>این نمونه فقط مطب انتخاب‌شده را به سطح عمومی رزرو پیوند می‌دهد؛ برای مطب دیگری، از فهرست بالا انتخاب کنید.</p>
						<label for="cpms-shortcode-<?php echo esc_attr( $tag ); ?>">کد کوتاه یک مرکز (تک‌مرکزی)</label>
						<textarea id="cpms-shortcode-<?php echo esc_attr( $tag ); ?>" class="large-text code" rows="2" readonly dir="ltr" data-cpms-shortcode><?php echo esc_textarea( sprintf( '[%s clinic_id="%d"]', $tag, $clinic_id ) ); ?></textarea>
						<p><button type="button" class="button button-primary" data-cpms-copy>کپی کد</button> <span role="status" aria-live="polite" data-cpms-copy-status></span></p>
						<p class="description">برای چیدمان، به محل درج کد در برگه/نوشته بروید. نام پزشک و نوبت‌های آزاد از مطب انتخاب‌شده نمایش داده می‌شود؛ رزرو همچنان با اعتبارسنجی سمت سرور انجام می‌گیرد.</p>

						<hr>
						<label for="cpms-shortcode-discovery-<?php echo esc_attr( $tag ); ?>">کد کوتاه «انتخاب مرکز» (چند‌مرکزی)</label>
						<textarea id="cpms-shortcode-discovery-<?php echo esc_attr( $tag ); ?>" class="large-text code" rows="2" readonly dir="ltr" data-cpms-shortcode-discovery><?php echo esc_textarea( sprintf( '[%s clinic_id="all"]', $tag ) ); ?></textarea>
						<p><button type="button" class="button button-primary" data-cpms-copy-discovery>کپی کد</button> <span role="status" aria-live="polite" data-cpms-copy-status-discovery></span></p>
						<p class="description">با این کد، بازدیدکننده ابتدا مرکز درمانی را انتخاب می‌کند، سپس با جست‌وجوی نام پزشک و فیلتر تخصص، پزشک و نوبت هفتگی (تقویم جلالی) را می‌بیند. <strong>هیچ مرکزی به‌صورت پیش‌فرض در این فهرست نمایش داده نمی‌شود</strong>؛ هر مرکز باید ابتدا گزینهٔ «نمایش عمومی این مرکز» را روشن کند (پیش‌فرض: خاموش). مرکز غیرفعال، ساختمان پزشکان غیرفعال، یا مرکز بدون محل فعالِ دارای پزشک واجد شرایط هرگز در این فهرست دیده نمی‌شود.</p>
					</section>
				<?php endforeach; ?>
			<?php elseif ( $clinic_id > 0 ) : ?>
				<div class="notice notice-info"><p>در این نسخه کد کوتاه مطب‌بان ثبت‌شده‌ای برای نمایش وجود ندارد.</p></div>
			<?php endif; ?>
		<script>
		(function () {
			var buttons = document.querySelectorAll('[data-cpms-copy], [data-cpms-copy-discovery]');
			for (var i = 0; i < buttons.length; i++) {
				buttons[i].addEventListener('click', function () {
					var card = this.closest('.card');
					// هر دکمه فقط فیلدِ خودش را کپی می‌کند (تک‌مرکزی یا «انتخاب مرکز»).
					var suffix = this.hasAttribute('data-cpms-copy-discovery') ? '-discovery' : '';
					var field = card ? card.querySelector('[data-cpms-shortcode' + suffix + ']') : null;
					var status = card ? card.querySelector('[data-cpms-copy-status' + suffix + ']') : null;
					if (!field || !status) { return; }
					field.focus();
					field.select();
					var copied = false;
					if (navigator.clipboard && window.isSecureContext) {
						navigator.clipboard.writeText(field.value).then(function () {
							status.textContent = 'کد کپی شد.';
						}, function () {
							status.textContent = 'کد انتخاب شده است؛ برای کپی از صفحه‌کلید استفاده کنید.';
						});
						return;
					}
					try { copied = document.execCommand('copy'); } catch (e) { copied = false; }
					status.textContent = copied ? 'کد کپی شد.' : 'کد انتخاب شده است؛ برای کپی از صفحه‌کلید استفاده کنید.';
				});
			}
		})();
		</script>
		<?php
	}

	/** @return list<array{clinic_id:int, clinic_name:string}> */
	private static function authorized_clinic_choices( int $actor_user_id ): array {
		if ( $actor_user_id <= 0 ) {
			return array();
		}
		$choices = array();
		foreach ( App::membership_service()->active_memberships_for_user( $actor_user_id ) as $membership ) {
			$clinic_id = (int) ( $membership['clinic_id'] ?? 0 );
			if ( $clinic_id <= 0 || ! App::authorization_service()->can( $actor_user_id, $clinic_id, RolesAndCapabilities::CONFIG ) ) {
				continue;
			}
			$choices[] = array(
				'clinic_id'   => $clinic_id,
				'clinic_name' => (string) ( $membership['clinic_name'] ?? ( 'مطب شمارهٔ ' . $clinic_id ) ),
			);
		}
		return $choices;
	}

	/** @return list<string> */
	private static function registered_cpms_shortcodes(): array {
		$known_cpms_tags = array( PublicBookingShortcode::TAG );
		$registered      = isset( $GLOBALS['shortcode_tags'] ) && is_array( $GLOBALS['shortcode_tags'] )
			? array_keys( $GLOBALS['shortcode_tags'] )
			: array();
		return array_values( array_intersect( $known_cpms_tags, $registered ) );
	}
}
