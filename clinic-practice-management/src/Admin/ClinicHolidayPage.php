<?php
declare( strict_types=1 );

namespace ClinicCore\Admin;

use ClinicCore\Application\Scheduling\ClinicHolidayCalendar;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use RuntimeException;

/**
 * CPMS-20261224-059 (box F) — the Clinic-wide holiday calendar screen.
 *
 * The audit (CPMS-20261224-048, item S6) found a per-clinician day exception and
 * no Clinic-wide calendar. This screen is where the practice manager keeps it:
 * add a closed date, edit its title and note, remove it.
 *
 * A date that is closed stops NEW bookings. Appointments that already sit on that
 * date are listed beside a warning and are left exactly as they are — the box
 * says "listed with a warning, not cancelled", and nothing here cancels anything.
 *
 * Permission is the existing Clinic CONFIG capability; this screen adds no new
 * role and widens nothing.
 */
final class ClinicHolidayPage {

	/** The admin-post action this screen posts to. */
	public const SAVE_ACTION = 'cpms_holiday_save';

	/** The admin-post action that removes one row. */
	public const DELETE_ACTION = 'cpms_holiday_delete';

	/** The nonce action shared by both forms. */
	public const NONCE_ACTION = 'cpms_holiday';

	/** The query argument that carries the notice back after a redirect. */
	public const NOTICE_ARG = 'cpms_holiday_note';

	/** Register the two write handlers. The screen itself is rendered by the caller. */
	public static function register(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, [ self::class, 'handle_save' ] );
		add_action( 'admin_post_' . self::DELETE_ACTION, [ self::class, 'handle_delete' ] );
	}

	/** The calendar service for this request. */
	private static function calendar(): ClinicHolidayCalendar {
		return new ClinicHolidayCalendar( App::db() );
	}

	/** Verify the form nonce and re-establish the selected Clinic for this write. */
	private static function clinic_id(): int {
		check_admin_referer( self::NONCE_ACTION . ':' . (int) AdminClinicSelector::requested_clinic_id( $_POST ) );
		$clinic_id = AdminClinicSelector::requested_clinic_id( $_POST );
		$scope     = AdminClinicSelector::establish( (int) get_current_user_id(), $clinic_id, RolesAndCapabilities::CONFIG );

		return null === $scope ? 0 : (int) $clinic_id;
	}

	private static function form_scope( int $clinic_id ): void {
		echo '<input type="hidden" name="clinic_id" value="' . (int) $clinic_id . '">';
		wp_nonce_field( self::NONCE_ACTION . ':' . $clinic_id );
	}

	/** Whether the reader may change the calendar for this Clinic. */
	public static function may_edit(): bool {
		return current_user_can( RolesAndCapabilities::CONFIG );
	}

	/**
	 * Add or edit one holiday, then redirect back with a Persian notice.
	 */
	public static function handle_save(): void {
		$clinic_id = self::clinic_id();
		if ( ! self::may_edit() ) {
			RefusalNotice::die_with( 'no_capability' );

			return;
		}
		if ( $clinic_id <= 0 ) {
			RefusalNotice::die_with( 'no_clinic_selected' );

			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer() above verified the nonce for this action.
		$holiday_id = isset( $_POST['holiday_id'] ) ? absint( wp_unslash( $_POST['holiday_id'] ) ) : 0;
		$jalali     = isset( $_POST['holiday_jalali'] ) ? sanitize_text_field( wp_unslash( $_POST['holiday_jalali'] ) ) : '';
		$title      = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$note       = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		try {
			if ( $holiday_id > 0 ) {
				self::calendar()->update( $clinic_id, $holiday_id, $title, $note );
				$notice = 'changed';
			} else {
				$actor = (int) get_current_user_id();
				self::calendar()->add( $clinic_id, $jalali, $title, $note, $actor );
				$notice = 'added';
			}
		} catch ( RuntimeException $e ) {
			$notice = 'error:' . rawurlencode( $e->getMessage() );
		}

		self::redirect_back( $notice );
	}

	/**
	 * Remove one holiday. Appointments on that date keep their status.
	 */
	public static function handle_delete(): void {
		$clinic_id = self::clinic_id();
		if ( ! self::may_edit() ) {
			RefusalNotice::die_with( 'no_capability' );

			return;
		}
		if ( $clinic_id <= 0 ) {
			RefusalNotice::die_with( 'no_clinic_selected' );

			return;
		}

		$holiday_id = isset( $_POST['holiday_id'] ) ? absint( wp_unslash( $_POST['holiday_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above verified the nonce for this action.

		$notice = self::calendar()->remove( $clinic_id, $holiday_id ) ? 'removed' : 'missing';
		self::redirect_back( $notice );
	}

	/** Send the reader back to the screen with the notice in the query string. */
	private static function redirect_back( string $notice ): void {
		$back = wp_get_referer();
		$url  = is_string( $back ) && $back !== '' ? $back : admin_url( 'admin.php?page=cpms-settings' );
		$url  = add_query_arg( self::NOTICE_ARG, rawurlencode( $notice ), $url );

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Render the calendar. The caller has already checked the reader may see it.
	 */
	public static function render( int $clinic_id ): void {
		$calendar = self::calendar();
		$rows     = $calendar->all_for_clinic( $clinic_id );
		$can_edit = self::may_edit();

		echo '<div dir="rtl" id="cpms-holidays">';
		echo '<h2>تقویم تعطیلی مطب</h2>';
		echo '<p class="description">روزهایی که مطب تعطیل است این‌جا ثبت می‌شود. '
			. 'در روز تعطیل، نوبت تازه ثبت نمی‌شود. نوبت‌هایی که پیش‌تر برای همان روز ثبت شده‌اند '
			. 'لغو نمی‌شوند و در همین فهرست با هشدار نشان داده می‌شوند.</p>';

		self::render_notice();

		if ( ! $can_edit ) {
			RefusalNotice::render_notice( 'no_capability', 'مدیر مطب می‌تواند تقویم تعطیلی را ویرایش کند.' );
		} else {
			self::render_form( $clinic_id );
		}

		if ( $rows === [] ) {
			echo '<p><strong>هنوز روز تعطیلی ثبت نشده است.</strong></p>';
			echo '<p>اگر مطب شما روزهای تعطیل مشخصی دارد (مثلاً تعطیلات رسمی یا تعطیل هفتگی)، '
				. 'از فرم بالا آن‌ها را اضافه کنید تا بیمار نتواند برای آن روزها نوبت بگیرد.</p>';
			echo '</div>';

			return;
		}

		echo '<table class="widefat striped"><thead><tr>'
			. '<th>تاریخ (شمسی)</th><th>عنوان</th><th>توضیح</th><th>نوبت‌های ثبت‌شده در این روز</th><th>عملیات</th>'
			. '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$date   = (string) $row['holiday_date'];
			$jalali = (string) $row['holiday_jalali'];
			$booked = $calendar->appointments_on( $clinic_id, $date );
			echo '<tr>';
			echo '<td>' . esc_html( $jalali ) . '</td>';
			echo '<td>' . esc_html( (string) $row['title'] ) . '</td>';
			echo '<td>' . esc_html( (string) ( $row['note'] ?? '' ) ) . '</td>';
			echo '<td>';
			if ( $booked === [] ) {
				echo '<span class="cpms-badge">نوبتی ثبت نشده</span>';
			} else {
				echo '<strong>هشدار: ' . esc_html( self::persian_count( count( $booked ) ) )
					. ' نوبت در این روز ثبت شده است. این نوبت‌ها لغو نشده‌اند.</strong><ul>';
				foreach ( $booked as $appt ) {
					echo '<li>' . esc_html( (string) $appt['slot_time'] ) . ' — '
						. esc_html( trim( (string) ( $appt['patient_name'] ?? '' ) ) ) . ' — '
						. esc_html( (string) ( $appt['clinician_name'] ?? '' ) ) . '</li>';
				}
				echo '</ul><p class="description">برای جابه‌جایی یا لغو این نوبت‌ها به صفحهٔ نوبت‌ها بروید.</p>';
			}
			echo '</td>';
			echo '<td>';
			if ( $can_edit ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::DELETE_ACTION ) . '">';
				echo '<input type="hidden" name="holiday_id" value="' . (int) $row['id'] . '">';
				self::form_scope( $clinic_id );
				echo '<button type="submit" class="button button-small">حذف</button>';
				echo '</form>';
			} else {
				echo '—';
			}
			echo '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		if ( $can_edit ) {
			self::render_edit_form( $rows, $clinic_id );
		}

		echo '</div>';
	}

	/** The add form. */
	private static function render_form( int $clinic_id ): void {
		$today = \ClinicCore\Domain\Time\Jalali::today_display_jalali();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0;padding:12px;background:#fff;border:1px solid #c3c4c7">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		self::form_scope( $clinic_id );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="cpms-holiday-date">تاریخ تعطیلی (شمسی)</label></th>'
			. '<td><input type="text" id="cpms-holiday-date" name="holiday_jalali" data-cpms-jalali-post="1" class="regular-text" dir="ltr" '
			. 'placeholder="' . esc_attr( $today ) . '" required>'
			. '<p class="description">مثال: ' . esc_html( $today ) . ' — تاریخ را شمسی بنویسید.</p></td></tr>';
		echo '<tr><th scope="row"><label for="cpms-holiday-title">عنوان</label></th>'
			. '<td><input type="text" id="cpms-holiday-title" name="title" class="regular-text" required '
			. 'placeholder="مثلاً تعطیل رسمی نوروز"></td></tr>';
		echo '<tr><th scope="row"><label for="cpms-holiday-note">توضیح (اختیاری)</label></th>'
			. '<td><textarea id="cpms-holiday-note" name="note" class="large-text" rows="2"></textarea></td></tr>';
		echo '</tbody></table>';
		echo '<p><button type="submit" class="button button-primary">افزودن روز تعطیل</button></p>';
		echo '</form>';
	}

	/** A small form that edits the title and note of one existing row. */
	private static function render_edit_form( array $rows, int $clinic_id ): void {
		echo '<details style="margin-top:12px"><summary>ویرایش عنوان یا توضیح یک تعطیلی</summary>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		self::form_scope( $clinic_id );
		echo '<p><label for="cpms-holiday-edit-id">کدام تعطیلی</label> ';
		echo '<select id="cpms-holiday-edit-id" name="holiday_id">';
		foreach ( $rows as $row ) {
			echo '<option value="' . (int) $row['id'] . '">' . esc_html( (string) $row['holiday_jalali'] . ' — ' . (string) $row['title'] ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="cpms-holiday-edit-title">عنوان تازه</label> '
			. '<input type="text" id="cpms-holiday-edit-title" name="title" class="regular-text" required></p>';
		echo '<p><label for="cpms-holiday-edit-note">توضیح تازه</label> '
			. '<textarea id="cpms-holiday-edit-note" name="note" class="large-text" rows="2"></textarea></p>';
		echo '<p><button type="submit" class="button">ذخیرهٔ تغییر</button></p>';
		echo '</form></details>';
	}

	/** The Persian notice after a redirect. */
	private static function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice selector after our own redirect; it authorises nothing.
		if ( ! isset( $_GET[ self::NOTICE_ARG ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read-only selector.
		$notice = sanitize_text_field( wp_unslash( $_GET[ self::NOTICE_ARG ] ) );

		if ( strpos( $notice, 'error:' ) === 0 ) {
			$text = rawurldecode( substr( $notice, 6 ) );
			echo '<div class="notice notice-error inline"><p>' . esc_html( $text ) . '</p></div>';

			return;
		}

		$map  = [
			'added'   => 'روز تعطیل ثبت شد.',
			'changed' => 'تغییر ذخیره شد.',
			'removed' => 'روز تعطیل حذف شد. نوبت‌های آن روز دست‌نخورده ماندند.',
			'missing' => 'این تعطیلی پیدا نشد؛ شاید پیش‌تر حذف شده است.',
		];
		$text = $map[ $notice ] ?? '';
		if ( $text === '' ) {
			return;
		}
		echo '<div class="notice notice-success inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** A plain Persian count, e.g. «۳». */
	private static function persian_count( int $count ): string {
		return \ClinicCore\Domain\Time\PersianDigits::digits( (string) $count );
	}
}
