<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Backup\RestoreBarrierGate;
use ClinicCore\Application\Clinic\PublicClinicDirectory;
use ClinicCore\Frontend\PublicBookingShortcode;
use ClinicCore\Application\Uninstall\DeleteTargets;
use WP_Error;

/** مدیریت برگه‌های افزونه؛ شناسهٔ دریافت‌شده از فرم دلیل مالکیت نیست. */
final class PluginOwnedPages {
	private const TITLES = array( 'staff' => 'ورود کارکنان', 'patient' => 'پورتال بیمار', 'doctor' => 'پورتال پزشک', 'management' => 'پورتال مدیریت' );

	public static function nonce_key( string $op, string $kind, int $clinic, int $id ): string {
		return 'cpms_page:' . $op . ':' . $kind . ':' . $clinic . ':' . $id;
	}

	private static function trash_enabled(): bool {
		return defined( 'EMPTY_TRASH_DAYS' ) && (int) constant( 'EMPTY_TRASH_DAYS' ) > 0;
	}

	private static function option( string $kind, int $clinic ): string {
		return 'booking' === $kind ? 'cpms_booking_page_' . $clinic : 'cpms_' . $kind . '_portal_page_id';
	}

	private static function owned( int $id, string $kind, int $clinic, bool $current = false ): bool {
		if ( $id <= 0 || 'page' !== get_post_type( $id ) || '1' !== get_post_meta( $id, DeleteTargets::PAGE_CREATED_META, true ) ) {
			return false;
		}
		$type  = get_post_meta( $id, '_cpms_page_kind', true );
		$scope = get_post_meta( $id, '_cpms_page_clinic', true );
		if ( '' === $type && '' === $scope ) {
			return $current && isset( self::TITLES[ $kind ] ) && 0 === $clinic && $id === (int) get_option( self::option( $kind, 0 ) );
		}
		return $kind === $type && (string) $clinic === $scope;
	}

	private static function code( int $clinic ): string {
		return sprintf( '[%s clinic_id="%d"]', PublicBookingShortcode::TAG, $clinic );
	}

	private static function make( string $kind, int $clinic ): int|WP_Error {
		$post = array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => self::TITLES[ $kind ] ?? 'رزرو نوبت مطب',
			'post_content' => 'booking' === $kind ? self::code( $clinic ) : '',
			'meta_input'   => array( DeleteTargets::PAGE_CREATED_META => '1', '_cpms_page_kind' => $kind, '_cpms_page_clinic' => (string) $clinic ),
		);
		return wp_insert_post( $post, true );
	}

	public static function change( string $op, string $kind, int $clinic, int $id, int $replacement, string $title, string $nonce ): int|WP_Error {
		$refused = new WP_Error( 'cpms_page_refused', 'این تغییر مجاز نیست. برگه، مطب و انتخاب جایگزین را بررسی کنید.' );
		if ( ! is_user_logged_in() || ! wp_verify_nonce( $nonce, self::nonce_key( $op, $kind, $clinic, $id ) ) || RestoreBarrierGate::blocked() ) {
			return $refused;
		}
		$shared = isset( self::TITLES[ $kind ] );
		if ( $shared ) {
			if ( 0 !== $clinic || ! current_user_can( 'manage_options' ) ) {
				return $refused;
			}
		} elseif ( 'booking' !== $kind || $clinic <= 0 || ! AdminClinicSelector::establish( get_current_user_id(), $clinic, 'cpms_config' ) ) {
			return $refused;
		}
		$key     = self::option( $kind, $clinic );
		$current = (int) get_option( $key, 0 );
		if ( $current !== $id ) {
			return $refused;
		}
		$owned = self::owned( $id, $kind, $clinic, true );
		if ( 'create' === $op ) {
			if ( $id > 0 && get_post( $id ) && ( ! $owned || 'trash' !== get_post_status( $id ) ) ) {
				return $refused;
			}
			$new = self::make( $kind, $clinic );
			if ( is_wp_error( $new ) || ! update_option( $key, $new, false ) ) {
				return $refused;
			}
			return $new;
		}
		if ( $id <= 0 || 'page' !== get_post_type( $id ) || 'trash' === get_post_status( $id ) ) {
			return $refused;
		}
		if ( 'rename' === $op && $owned && '' !== trim( $title ) ) {
			return wp_update_post( array( 'ID' => $id, 'post_title' => wp_slash( sanitize_text_field( $title ) ) ), true );
		}
		if ( 'trash' === $op && ! $shared && $owned && self::trash_enabled() ) {
			return wp_trash_post( $id ) ? $id : $refused;
		}
		if ( ! $shared ) {
			return $refused;
		}
		$pending_key = 'cpms_page_replacement_' . $kind;
		$pending     = (int) get_option( $pending_key, 0 );
		if ( 'prepare' === $op ) {
			if ( self::owned( $pending, $kind, 0 ) && 'publish' === get_post_status( $pending ) && $pending !== $id ) {
				return $pending;
			}
			$new = self::make( $kind, 0 );
			if ( is_wp_error( $new ) || ! update_option( $pending_key, $new, false ) ) {
				return $refused;
			}
			return $new;
		}
		if ( ! in_array( $op, array( 'replace', 'replace_trash' ), true ) || $replacement === $id || $replacement !== $pending || ! self::owned( $replacement, $kind, 0 ) || 'publish' !== get_post_status( $replacement ) || ( 'replace_trash' === $op && ( ! $owned || ! self::trash_enabled() ) ) ) {
			return $refused;
		}
		if ( ! update_option( $key, $replacement, false ) ) {
			return $refused;
		}
		delete_option( $pending_key );
		if ( 'replace_trash' === $op && ! wp_trash_post( $id ) ) {
			return new WP_Error( 'cpms_page_trash_failed', 'جایگزین فعال شد؛ انتقال برگهٔ قبلی به زباله‌دان انجام نشد.' );
		}
		return $replacement;
	}

	public static function handle(): void {
		$get    = static fn( string $key ): string => sanitize_text_field( (string) filter_input( INPUT_POST, $key, FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR ) );
		$clinic = (int) $get( 'clinic_id' );
		$result = self::change( $get( 'operation' ), $get( 'kind' ), $clinic, (int) $get( 'source' ), (int) $get( 'replacement' ), $get( 'title' ), $get( '_wpnonce' ) );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'cpms-settings', 'section' => 'owned', 'clinic_id' => $clinic, 'changed' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function form( string $op, string $kind, int $clinic, int $id, string $label, int $pending = 0 ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
		wp_nonce_field( self::nonce_key( $op, $kind, $clinic, $id ) );
		foreach ( array( 'action' => 'cpms_owned_page', 'operation' => $op, 'kind' => $kind, 'clinic_id' => $clinic, 'source' => $id ) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		if ( 'rename' === $op ) {
			echo '<label>نام تازه <input type="text" name="title" required></label> ';
		}
		if ( $pending > 0 ) {
			echo '<label>برگهٔ جایگزین <select name="replacement" required><option value="">انتخاب کنید</option><option value="' . esc_attr( (string) $pending ) . '">' . esc_html( get_the_title( $pending ) . ' — ' . (string) get_permalink( $pending ) ) . '</option></select></label> ';
		}
		echo '<button class="button">' . esc_html( $label ) . '</button></p></form>';
	}

	private static function copy_field( string $label, string $value ): void {
		echo '<p><label>' . esc_html( $label ) . ' <input dir="ltr" readonly class="regular-text" value="' . esc_attr( $value ) . '"></label> <button hidden type="button" class="button" data-page-copy>کپی</button> <span role="status"></span></p>';
	}

	private static function card( string $kind, int $clinic ): void {
		$id     = (int) get_option( self::option( $kind, $clinic ), 0 );
		$shared = 'booking' !== $kind;
		$manage = ! $shared || current_user_can( 'manage_options' );
		$owned  = self::owned( $id, $kind, $clinic, true );
		echo '<section class="card" data-page-kind="' . esc_attr( $kind ) . '"><h2>' . esc_html( self::TITLES[ $kind ] ?? 'رزرو نوبت مطب' ) . '</h2>';
		if ( $id <= 0 || ! get_post( $id ) || 'trash' === get_post_status( $id ) ) {
			echo '<p>' . esc_html( $id && 'trash' === get_post_status( $id ) ? 'در زباله‌دان؛ در وردپرس قابل بازیابی است.' : 'هنوز برگه‌ای ساخته نشده است.' ) . '</p>';
			if ( $manage ) {
				self::form( 'create', $kind, $clinic, $id, $shared ? 'ساخت برگه' : 'ساخت برگهٔ رزرو' );
			}
		} elseif ( ! $owned ) {
			echo '<p>برگهٔ فعلی ساختهٔ افزونه نیست یا نشان ساخت ندارد. افزونه نام آن را تغییر نمی‌دهد و آن را به زباله‌دان نمی‌برد.</p>';
		} else {
			$status = get_post_status_object( (string) get_post_status( $id ) );
			echo '<p>' . esc_html( get_the_title( $id ) ) . ' · ' . esc_html( $status ? $status->label : 'نامشخص' ) . '</p>';
			if ( 'publish' === get_post_status( $id ) ) {
				echo '<a class="button" href="' . esc_url( (string) get_permalink( $id ) ) . '">مشاهدهٔ برگه</a>';
				self::copy_field( 'نشانی برگه', (string) get_permalink( $id ) );
			}
			if ( $manage ) {
				self::form( 'rename', $kind, $clinic, $id, 'ذخیرهٔ نام' );
				if ( current_user_can( 'edit_post', $id ) ) {
					echo '<a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">ویرایش در وردپرس</a>';
				}
				if ( ! $shared && self::trash_enabled() ) {
					self::form( 'trash', $kind, $clinic, $id, 'انتقال به زباله‌دان' );
				}
			}
		}
		if ( $shared && $manage && $id > 0 && 'publish' === get_post_status( $id ) ) {
			$pending = (int) get_option( 'cpms_page_replacement_' . $kind, 0 );
			if ( self::owned( $pending, $kind, 0 ) && 'publish' === get_post_status( $pending ) && $pending !== $id ) {
				$trash = $owned && self::trash_enabled();
				self::form( $trash ? 'replace_trash' : 'replace', $kind, 0, $id, $trash ? 'فعال‌سازی جایگزین و انتقال قبلی به زباله‌دان' : 'فعال‌سازی جایگزین و نگهداری برگهٔ قبلی', $pending );
			} else {
				self::form( 'prepare', $kind, 0, $id, 'آماده‌سازی برگهٔ جایگزین' );
			}
		}
		echo '</section>';
	}

	public static function render( string $section ): void {
		$user    = get_current_user_id();
		$id      = AdminClinicSelector::requested_clinic_id( array( 'clinic_id' => filter_input( INPUT_GET, 'clinic_id', FILTER_VALIDATE_INT ) ) );
		$choices = AdminClinicSelector::choices( $user, 'cpms_config' );
		if ( null === $id ) {
			// کاربرِ تک‌مطبی نباید مطب را خودش انتخاب کند؛ فقط وقتی هیچ مطبی
			// خواسته نشده و دقیقاً یک گزینهٔ مجاز هست. establish دوباره مجوز را می‌سنجد.
			$sole = AdminClinicSelector::sole_choice( $user, 'cpms_config' );
			if ( null !== $sole ) {
				$id = $sole;
			}
		}
		if ( ! $choices && ! current_user_can( 'manage_options' ) ) {
			echo '<p>برای تنظیم نمایش عمومی از مدیر همان مطب بخواهید این گزینه را در کدهای آماده بررسی کند.</p>';
			AdminClinicSelector::render_no_practice_notice();
			return;
		}
		echo '<div class="wrap" dir="rtl"><h1>' . esc_html( 'codes' === $section ? 'کدهای آماده' : 'مدیریت برگه‌ها' ) . '</h1>';
		AdminClinicSelector::render_selector( 'cpms-settings', 'cpms-pages-clinic', $choices, (int) $id, 'مطب', array( 'section' => $section ) );
		if ( ! $choices ) {
			AdminClinicSelector::render_no_practice_notice();
		}
		if ( $id && AdminClinicSelector::establish( $user, $id, 'cpms_config' ) ) {
			$can = PublicListingAdminAction::may_save( $id, $user );
			if ( 'codes' === $section ) {
				$saved = PublicListingAdminAction::maybe_save( $id, $user );
				if ( null !== $saved ) {
					echo '<p role="status">' . esc_html( $saved ? 'تنظیم نمایش عمومی ذخیره شد.' : 'تنظیم نمایش عمومی ذخیره نشد.' ) . '</p>';
				}
			}
			$listed = ( new PublicClinicDirectory() )->is_listed( $id );
			if ( ! $listed ) {
				echo '<p class="notice notice-warning">نمایش عمومی این مطب خاموش است. ';
				if ( $can ) {
					echo '<a href="' . esc_url( add_query_arg( array( 'page' => 'cpms-settings', 'section' => 'codes', 'clinic_id' => $id ), admin_url( 'admin.php' ) ) . '#cpms-listing' ) . '">برای پذیرش نوبت اینترنتی، نمایش عمومی را روشن و ذخیره کنید.</a>';
				} else {
					echo 'از مدیر همین مطب بخواهید نمایش عمومی را روشن کند.';
				}
				echo '</p>';
			}
			if ( $can && 'codes' === $section ) {
				echo '<form id="cpms-listing" method="post">';
				wp_nonce_field( 'cpms_public_listing_' . $id, 'cpms_public_listing_nonce' );
				echo '<label><input type="checkbox" name="cpms_public_listing_enabled" value="1" ' . checked( $listed, true, false ) . '> نمایش عمومی نام مطب، پزشکان و زمان‌های آزاد</label> <button class="button" name="cpms_public_listing_save" value="1">ذخیرهٔ نمایش عمومی</button></form>';
			}
			if ( 'codes' === $section ) {
				echo '<p>این کد پزشکان و نوبت‌های قابل رزرو مطب انتخابی را نشان می‌دهد.</p>';
				self::copy_field( 'کد کوتاه رزرو', self::code( $id ) );
			}
			self::card( 'booking', $id );
		} else {
			echo '<p>برای تغییر نمایش عمومی، مدیر همان مطب باید مطب را انتخاب کند. اگر دسترسی ندارید از مدیر مطب بخواهید این کار را انجام دهد.</p>';
		}
		if ( 'owned' === $section ) {
			echo '<h2>ورودی‌های مشترک سایت</h2><p>تغییر این برگه‌ها فقط در اختیار مدیر سایت است.</p>';
			foreach ( array_keys( self::TITLES ) as $kind ) {
				self::card( $kind, 0 );
			}
		}
		echo '</div>';
		?>
		<script>document.querySelectorAll('[data-page-copy]').forEach(function(b){b.hidden=false;b.onclick=async function(){const a=b.parentElement.querySelector('input'),s=b.nextElementSibling;try{await navigator.clipboard.writeText(a.value);s.textContent='کپی شد.';}catch(e){a.focus();a.select();s.textContent='متن را کپی کنید.';}};});</script>
		<?php
	}
}
