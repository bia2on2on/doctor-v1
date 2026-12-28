<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Bootstrap\App;

final class BuildingPracticeForms {
	public static function handle(): void {
		$org    = (int) filter_input( INPUT_POST, 'org', FILTER_VALIDATE_INT );
		$clinic = (int) filter_input( INPUT_POST, 'clinic', FILTER_VALIDATE_INT );
		$op     = sanitize_key( (string) filter_input( INPUT_POST, 'op' ) );
		$nonce  = sanitize_text_field( (string) filter_input( INPUT_POST, '_wpnonce' ) );
		$data   = array();
		foreach ( array( 'request_id', 'name', 'role', 'contact', 'year', 'month' ) as $key ) {
			$data[ $key ] = sanitize_text_field( (string) filter_input( INPUT_POST, $key ) );
		}
		$data['month'] = $data['year'] . '/' . $data['month'];
		try {
			if ( 'manager_approve' === $op ) {
				if ( \ClinicCore\Application\Backup\RestoreBarrierGate::blocked() || ! wp_verify_nonce( $nonce, "cpms_b1_{$op}_{$org}_{$clinic}" ) || ! P3PracticeSettings::clinic_manager( $clinic ) ) {
					throw new \RuntimeException();
				}
				$result = App::organization_clinic_provisioning_service()->approve_clinic_manager( get_current_user_id(), $org, $clinic, (int) $data['request_id'] );
			} else {
				$result = BuildingPracticeActions::execute( $org, $clinic, $op, $nonce, $data );
			}
		} catch ( \Throwable $e ) {
			// Fixed safe text reaches the screen; raw exception text stays out
			// of it. The log line records only the sanitized operation code and
			// the exception class — no message text, no submitted data.
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- op code and exception class only.
				'[cpms] building-practice refusal op=' . $op . ' error=' . get_class( $e )
			);
			wp_die( 'عملیات انجام نشد. لطفاً دوباره تلاش کنید؛ در صورت ادامهٔ مشکل با پشتیبانی سامانه تماس بگیرید.', '', array( 'response' => 403 ) );
		}
		if ( 'totals' === $op ) {
			nocache_headers();
			wp_die( 'خالص دریافتی ' . esc_html( BuildingMonth::period( $data['month'] )[2] ) . ': ' . esc_html( \ClinicCore\Domain\Time\PersianDigits::digits( $result['net'] ) ), 'جمع دوره', array( 'response' => 200, 'back_link' => true ) );
		}
		$url = in_array( $op, array( 'request', 'cancel' ), true ) ? 'admin.php?page=cpms-organizations&section=building' : 'admin.php?page=cpms-settings&tab=general&clinic_id=' . $clinic;
		wp_safe_redirect( admin_url( $url ) );
		exit;
	}

	public static function practice( int $clinic ): void {
		if ( ! P3PracticeSettings::clinic_manager( $clinic ) ) {
			return;
		}
		$org = (int) ( App::clinicRepository()->find( $clinic )['organization_id'] ?? 0 );
		foreach ( App::db()->fetchAll( 'SELECT id,target_user FROM ' . App::db()->table( 'cpms_manager_requests' ) . ' WHERE clinic_id=%d AND organization_id=%d AND approved_at IS NULL ORDER BY id', array( $clinic, $org ) ) as $pending ) {
			$user = get_userdata( (int) $pending['target_user'] );
			if ( $user ) {
				echo '<p>مدیر پیشنهادی: ' . esc_html( $user->display_name . ' — ' . $user->user_login ) . '</p>';
				self::form( $org, $clinic, 'manager_approve', (int) $pending['id'] );
			}
		}
		if ( ! App::facility_setup_service()->is_medical_building( $org ) ) {
			return;
		}
		echo '<section id="b1-settings"><h2>دسترسی مدیر ساختمان</h2><p>فقط جمع خالص دریافتی دورهٔ این مطب نمایش داده می‌شود.</p>';
		$grant = App::db()->fetchRow( 'SELECT revoked_at FROM ' . App::db()->table( 'cpms_building_totals_grants' ) . ' WHERE clinic_id=%d AND organization_id=%d', array( $clinic, $org ) );
		self::form( $org, $clinic, $grant && null === $grant['revoked_at'] ? 'revoke' : 'grant' );
		self::pending( $org, $clinic, true );
		echo '</section>';
	}

	public static function building( int $org, int $clinic ): void {
		self::form( $org, $clinic, 'request' );
		self::form( $org, $clinic, 'totals' );
		self::pending( $org, $clinic, false );
	}

	private static function pending( int $org, int $clinic, bool $manager ): void {
		$db   = App::db();
		$rows = $db->fetchAll( 'SELECT id,full_name,requested_by,contact,requested_role FROM ' . $db->table( 'cpms_building_staff_requests' ) . " WHERE clinic_id=%d AND organization_id=%d AND status='pending' ORDER BY id", array( $clinic, $org ) );
		foreach ( $rows as $row ) {
			if ( ! $manager && get_current_user_id() !== (int) $row['requested_by'] ) {
				continue;
			}
			echo '<p>' . esc_html( $row['full_name'] . ' — ' . $row['contact'] . ' — ' . ( 'doctor' === $row['requested_role'] ? 'پزشک' : 'منشی' ) ) . '</p>';
			foreach ( $manager ? array( 'approve', 'reject' ) : array( 'cancel' ) as $op ) {
				self::form( $org, $clinic, $op, (int) $row['id'] );
			}
		}
	}

	private static function form( int $org, int $clinic, string $op, int $id = 0 ): void {
		$labels = array( 'manager_approve' => 'تأیید مدیر تازهٔ مطب', 'grant' => 'اجازهٔ مشاهدهٔ جمع دوره', 'revoke' => 'لغو اجازهٔ مشاهده', 'request' => 'ارسال درخواست همکاری', 'approve' => 'تأیید درخواست', 'reject' => 'رد درخواست', 'cancel' => 'پس گرفتن درخواست', 'totals' => 'مشاهدهٔ خالص دریافتی' );
		echo '<form method="post" data-b1="' . esc_attr( $op ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( "cpms_b1_{$op}_{$org}_{$clinic}" );
		foreach ( array( 'action' => 'cpms_b1', 'org' => $org, 'clinic' => $clinic, 'op' => $op, 'request_id' => $id ) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		if ( 'request' === $op ) {
			echo '<p><label>نام و نام خانوادگی <input name="name" required maxlength="190"></label> <label>موبایل یا ایمیل <input name="contact" required maxlength="190"></label> <label>نقش <select name="role"><option value="doctor">پزشک</option><option value="secretary">منشی</option></select></label></p>';
		} elseif ( 'totals' === $op ) {
			BuildingMonth::chooser();
		}
		echo '<button class="button">' . esc_html( $labels[ $op ] ) . '</button></form>';
	}
}
