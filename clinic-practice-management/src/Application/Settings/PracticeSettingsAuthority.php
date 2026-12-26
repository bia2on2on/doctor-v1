<?php

declare(strict_types=1);

namespace ClinicCore\Application\Settings;

use ClinicCore\Application\Backup\RestoreBarrierGate;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use Throwable;

/**
 * «چه کسی may-changeِ تنظیماتِ مطب است» — یک نقطهٔ تصمیم برای همهٔ کنترل‌های این بسته.
 *
 * قاعدهٔ مالک (جعبهٔ CPMS-20261224-028):
 *   «چه کسی تغییر می‌دهد: مدیرِ مطب، برای مطبِ خودش (عضویت فعال، اختیارِ پیکربندی،
 *    nonce). رد: منشی، پزشک، دستیار، مدیرِ ساختمان پزشکان، مدیرِ مطبی دیگر، کاربرِ
 *    بدون مطب.»
 *
 * این کلاس همان قاعده را یک‌جا و fail-closed اجرا می‌کند و **هیچ موتورِ مجوزِ دومی
 * نمی‌سازد**: دقیقاً همان primitiveهای موجود را ترکیب می‌کند، با همان ترتیب و همان
 * فهرستِ رد که مالک پیش‌تر برای یک تنظیمِ per-Clinic منتشر کرده است
 * (`Admin\PublicListingAdminAction::may_save`، خطوط ۱۸–۳۶):
 *
 *   ۱. عضویتِ **فعال** در همان Clinic (MembershipService::active_membership_for)؛
 *      نبودِ عضویت = «کاربرِ بدون مطب» یا «مدیرِ مطبی دیگر» → رد.
 *   ۲. نقشِ عضویت و نقش‌های وردپرس در فهرستِ رد نباشد
 *      (cpms_doctor / cpms_secretary / assistant / cpms_assistant).
 *   ۳. اختیارِ Clinic-scoped `cpms_config` در همان Clinic برقرار باشد
 *      (AuthorizationService: DENY صریح > GRANT صریح > نقش > ردِ پیش‌فرض).
 *   ۴. کاربر، مدیرِ **فعالِ** ساختمان پزشکان نباشد — حتی اگر در آن Clinic عضویت هم
 *      داشته باشد (جملهٔ منتشرشدهٔ `OrganizationManagerMembershipPage`: این عضویت مجوزِ
 *      مطب/مالی نمی‌دهد).
 *
 * nonce و «همان کاربرِ واردشده» در نقطهٔ ورود (ادمین/REST) بررسی می‌شود و سپس این
 * کلاس فراخوانی می‌شود؛ این کلاس خودش به `$_POST`/`$_GET` دست نمی‌زند تا هم در
 * REST و هم در wp-admin و هم در تست قابل استفاده بماند.
 *
 * مجوزِ سه‌مرحله‌ای و سدِ بازیابی (RestoreBarrier) نیز همین‌جا اعمال می‌شوند، چون
 * نوشتنِ تنظیمات در Stage 3 view-only است (الگوی ClinicProfileService خط ۵۴ و
 * PublicListingAdminAction خط ۵۸).
 */
final class PracticeSettingsAuthority {

	/** اختیارِ لازم برای تغییرِ تنظیماتِ مطب. */
	public const CAPABILITY = RolesAndCapabilities::CONFIG;

	/**
	 * نقش‌هایی که مالک صریحاً رد کرده است: منشی، پزشک، دستیار.
	 *
	 * 'assistant' و 'cpms_assistant' هر دو آمده‌اند چون هر دو نام در پایگاه کد به
	 * کار رفته‌اند (PublicListingAdminAction خط ۲۳ و DoctorPatientScope خط ۳۰).
	 *
	 * @var array<int, string>
	 */
	private const REFUSED_ROLES = array( 'cpms_doctor', 'cpms_secretary', 'assistant', 'cpms_assistant' );

	/** @return array<int, string> فهرستِ نقش‌های ردشده (برای تست/نمایش). */
	public static function refused_roles(): array {
		return self::REFUSED_ROLES;
	}

	/**
	 * آیا این کاربر may change تنظیماتِ همین مطب را دارد؟
	 *
	 * ورودی‌ها صریح‌اند: هیچ Clinicی حدس زده نمی‌شود و هیچ `clinic_id` خامی به‌عنوان
	 * مجوز پذیرفته نمی‌شود — فراخواننده باید Clinic معتبر را از انتخابگرِ مجاز داده باشد.
	 */
	public static function may_change( int $actor_user_id, int $clinic_id ): bool {
		if ( $actor_user_id <= 0 || $clinic_id <= 0 ) {
			return false;
		}

		try {
			$membership = App::membership_service()->active_membership_for( $clinic_id, $actor_user_id );
		} catch ( Throwable ) {
			return false;
		}
		if ( ! is_array( $membership ) || array() === $membership ) {
			return false;
		}

		$role_key = (string) ( $membership['role_key'] ?? '' );
		if ( in_array( $role_key, self::REFUSED_ROLES, true ) ) {
			return false;
		}
		if ( self::user_has_refused_role( $actor_user_id ) ) {
			return false;
		}

		try {
			if ( ! App::authorization_service()->can( $actor_user_id, $clinic_id, self::CAPABILITY ) ) {
				return false;
			}
		} catch ( Throwable ) {
			return false;
		}

		// مدیرِ ساختمان پزشکان، حتی با عضویتِ Clinic، رد است.
		return ! self::is_building_manager( $actor_user_id );
	}

	/**
	 * همان بررسی، با خطای دامنهٔ صریح — برای مسیرهای نوشتن.
	 *
	 * @throws PracticeSettingsException
	 */
	public static function assert_may_change( int $actor_user_id, int $clinic_id ): void {
		if ( $actor_user_id <= 0 ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::AUTH_REQUIRED,
				'احراز هویت لازم است',
				401
			);
		}
		if ( $clinic_id <= 0 ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::SCOPE_REQUIRED,
				'زمینهٔ مطب معتبر لازم است',
				400
			);
		}
		if ( ! self::may_change( $actor_user_id, $clinic_id ) ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::PERMISSION_DENIED,
				'فقط مدیرِ همین مطب با عضویت فعال و اختیار پیکربندی می‌تواند این تنظیم را تغییر دهد',
				403,
				array( 'clinic_id' => $clinic_id )
			);
		}
		self::assert_writable_now();
	}

	/**
	 * مجوزِ سه‌مرحله‌ای + سدِ بازیابی — پیش از هر نوشتن.
	 *
	 * @throws PracticeSettingsException
	 */
	public static function assert_writable_now(): void {
		$decision = App::licenseGate()->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
		if ( ! $decision->allowed ) {
			App::op()->warning(
				'license.blocked',
				array(
					'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE,
					'reason'    => $decision->reason,
				)
			);
			throw PracticeSettingsException::of(
				PracticeSettingsException::LICENSE_BLOCKED,
				'مجوز سامانه اجازهٔ تغییر تنظیمات را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند',
				503
			);
		}
		if ( RestoreBarrierGate::blocked() ) {
			throw PracticeSettingsException::of(
				PracticeSettingsException::RESTORE_BLOCKED,
				'سامانه در حال بازیابی است و تغییر تنظیمات پذیرفته نمی‌شود',
				503
			);
		}
	}

	/** نقش‌های وردپرسِ کاربر نیز نباید در فهرستِ رد باشد. */
	private static function user_has_refused_role( int $actor_user_id ): bool {
		if ( ! function_exists( 'get_userdata' ) ) {
			return false;
		}
		$user = get_userdata( $actor_user_id );
		if ( ! is_object( $user ) || ! isset( $user->roles ) ) {
			return false;
		}

		return array() !== array_intersect( (array) $user->roles, self::REFUSED_ROLES );
	}

	/**
	 * عضویتِ فعالِ «مدیر ساختمان پزشکان» در هر سازمانی؟
	 *
	 * همان پرس‌وجوی PublicListingAdminAction (خطوط ۲۸–۳۲)؛ خطای خواندن = رد (fail-closed).
	 */
	private static function is_building_manager( int $actor_user_id ): bool {
		try {
			$rows = App::db()->fetch_all_strict(
				'SELECT id FROM ' . App::db()->table( 'cpms_organization_memberships' ) . ' WHERE wp_user_id = %d AND role_key = %s AND status = %s LIMIT 1',
				array( $actor_user_id, 'organization_manager', 'active' )
			);

			return array() !== $rows;
		} catch ( Throwable ) {
			return true;
		}
	}
}
