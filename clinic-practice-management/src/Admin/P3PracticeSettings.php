<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Backup\RestoreBarrierGate;
use ClinicCore\Auth\RolesAndCapabilities as Caps;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseGate;

final class P3PracticeSettings {
	private const HOOK = 'cpms_practice_sms_archive_tick';

	public static function register(): void {
		add_action( 'admin_post_cpms_b1', array( BuildingPracticeForms::class, 'handle' ) );
		add_action( 'admin_post_cpms_building_name', array( P3BuildingPractices::class, 'handle_name' ) );
		add_action( self::HOOK, array( self::class, 'cleanup' ) );
		add_action( 'admin_post_cpms_system_days', array( P3SystemRetention::class, 'handle' ) );
		add_action( 'admin_post_cpms_p3_sms', array( self::class, 'handle' ) );
	}

	public static function permitted( int $clinic ): bool {
		return self::clinic_manager( $clinic ) && App::authorization_service()->can( get_current_user_id(), $clinic, Caps::SMS_CONFIG );
	}

	public static function clinic_manager( int $clinic ): bool {
		$actor = get_current_user_id();
		if ( $clinic <= 0 || $actor <= 0 || ! AdminClinicSelector::establish( $actor, $clinic, Caps::CONFIG ) ) {
			return false;
		}
		$member = App::membership_service()->active_membership_for( $clinic, $actor );
		return Caps::ROLE_MANAGER === ( $member['role_key'] ?? '' );
	}

	public static function save( int $clinic, string $nonce, int $timeout, int $attempts, int $days ): bool {
		if ( ! wp_verify_nonce( $nonce, 'cpms_p3_sms_' . $clinic ) || ! self::permitted( $clinic ) || RestoreBarrierGate::blocked() || ! App::licenseGate()->assert( LicenseGate::OP_SETTINGS_WRITE )->allowed ) {
			return false;
		}
		if ( $timeout < 1 || $timeout > 30 || $attempts < 1 || $attempts > 10 || $days < 0 || $days > 3650 ) {
			return false;
		}
		$settings                = App::settingsFactory()->forClinic( $clinic );
		$advanced                = (array) $settings->get( 'sms.advanced', array() );
		$advanced['timeout_sec'] = $timeout;
		$advanced['retry_count'] = $attempts;
		if ( $days > 0 && ! wp_next_scheduled( self::HOOK, array( $clinic ) ) && ! wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK, array( $clinic ) ) ) {
			return false;
		}
		$settings->set_many( array( 'sms.advanced' => $advanced, 'sms.archive_days' => $days ), get_current_user_id() );
		if ( 0 === $days ) {
			wp_clear_scheduled_hook( self::HOOK, array( $clinic ) );
		}
		return true;
	}

	public static function cleanup( int $clinic ): int {
		if ( $clinic <= 0 || RestoreBarrierGate::blocked() ) {
			return 0;
		}
		$db = App::db();
		return $db->transactional(
            static function () use ( $db, $clinic ): int {
				$row  = $db->fetchRowForUpdate( 'SELECT value_json FROM ' . $db->table( 'cpms_settings' ) . ' WHERE clinic_id = %d AND `key` = %s', array( $clinic, 'sms.archive_days' ) );
				$days = json_decode( (string) ( $row['value_json'] ?? '' ), true );
				if ( ! is_int( $days ) || $days < 1 || $days > 3650 ) {
					return 0;
				}
				return $db->execute( 'DELETE FROM ' . $db->table( 'cpms_sms_messages' ) . " WHERE clinic_id = %d AND dedupe_key IS NULL AND status IN ('SENT','DELIVERED','FAILED') AND COALESCE(updated_at,created_at) < %s ORDER BY id LIMIT 500", array( $clinic, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS * $days ) ) );
			}
        );
	}

	public static function handle(): void {
		$clinic = (int) filter_input( INPUT_POST, 'clinic_id', FILTER_VALIDATE_INT );
		$nonce  = sanitize_text_field( (string) filter_input( INPUT_POST, '_wpnonce' ) );
		$number = static function ( string $key ): int {
			$value = filter_input( INPUT_POST, $key, FILTER_VALIDATE_INT );
			return is_int( $value ) ? $value : -1;
		};
		$back   = array( 'page' => 'cpms-settings', 'tab' => 'sms' );
		if ( $clinic > 0 ) {
			$back['clinic_id'] = $clinic;
		}
		if ( ! self::save( $clinic, $nonce, $number( 'timeout' ), $number( 'attempts' ), $number( 'days' ) ) ) {
			// شکست با پیامِ خطای فارسی به همان برگه برمی‌گردد؛ wp_die حذف شد تا
			// کاربر پیغام را روی خودِ فرم ببیند و برگهٔ تنظیمات از دست نرود.
			wp_safe_redirect( add_query_arg( array_merge( $back, array( 'cpms_notice' => 'error_sms' ) ), admin_url( 'admin.php' ) ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( array_merge( $back, array( 'cpms_notice' => 'saved_sms' ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function form( int $clinic ): void {
		if ( ! self::permitted( $clinic ) ) {
			return;
		}
		$s = App::settingsFactory()->forClinic( $clinic );
		$a = (array) $s->get( 'sms.advanced', array() );
		echo '<form class="card" id="cpms-p3-sms" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><h2>ارسال و نگهداری پیامک</h2>';
		wp_nonce_field( 'cpms_p3_sms_' . $clinic );
		echo '<input type="hidden" name="action" value="cpms_p3_sms"><input type="hidden" name="clinic_id" value="' . esc_attr( (string) $clinic ) . '">';
		foreach ( array( array( 'timeout', 'مهلت پاسخ سرویس (ثانیه)', 1, 30, $a['timeout_sec'] ?? 5 ), array( 'attempts', 'سقف تلاش ارسال', 1, 10, $a['retry_count'] ?? 3 ), array( 'days', 'مدت نگهداری پیامک (روز؛ صفر یعنی بدون حذف)', 0, 3650, $s->get( 'sms.archive_days', 0 ) ) ) as $field ) {
			printf( '<p><label>%s <input required type="number" name="%s" min="%d" max="%d" value="%d"></label></p>', esc_html( $field[1] ), esc_attr( $field[0] ), (int) $field[2], (int) $field[3], (int) $field[4] );
		}
		echo '<p>با ثبت عدد مثبت، پیامک‌های پایان‌یافتهٔ همین مطب که از آخرین تغییرشان بیش از این تعداد روز گذشته، همراه با متن و شمارهٔ گیرنده برای همیشه حذف می‌شوند. پیام‌های در صف و ردیف‌های جلوگیری از ارسال تکراری حفظ می‌شوند. این کار پرونده یا سابقهٔ حسابرسی را حذف نمی‌کند.</p><button class="button button-primary">ذخیره تنظیمات ارسال و نگهداری</button></form>';
	}
}
