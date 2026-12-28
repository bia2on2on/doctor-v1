<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Bootstrap\App;
use ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService as Org;
use ClinicCore\Application\Backup\RestoreBarrierGate;
use ClinicCore\Frontend\ManagementPortalShell;

final class P3BuildingPractices {
	public static function buildings(): array {
		$actor = get_current_user_id();
		$rows  = array();
		foreach ( App::organization_clinic_provisioning_service()->management_organizations( $actor ) as $org ) {
			$plan = App::management_portal_service()->facility_plan( $actor, (int) $org['id'] );
			if ( 'medical_building' === ( $plan['flow'] ?? '' ) ) {
				$rows[] = $org;
			}
		}
		return $rows;
	}
	public static function rename( int $org, int $clinic, string $name, string $nonce ): bool {
		if ( $clinic <= 0 || ! wp_verify_nonce( $nonce, 'cpms_building_name_' . $org . '_' . $clinic ) || RestoreBarrierGate::blocked() || ! in_array( $org, array_map( 'intval', array_column( self::buildings(), 'id' ) ), true ) ) {
			return false;
		}
		try {
			App::organization_clinic_provisioning_service()->update_clinic_profile( get_current_user_id(), $org, $clinic, array( 'name' => $name ), true );
			return true;
		} catch ( \Throwable ) {
			return false;
		}
	}

	public static function handle_name(): void {
		$org    = (int) filter_input( INPUT_POST, 'org', FILTER_VALIDATE_INT );
		$clinic = (int) filter_input( INPUT_POST, 'clinic', FILTER_VALIDATE_INT );
		$name   = sanitize_text_field( (string) filter_input( INPUT_POST, 'name' ) );
		$nonce  = sanitize_text_field( (string) filter_input( INPUT_POST, '_wpnonce' ) );
		if ( ! self::rename( $org, $clinic, $name, $nonce ) ) {
			wp_die( 'تغییر نام پذیرفته نشد.', '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=cpms-organizations&section=building' ) );
		exit;
	}

	private static function name_form( int $org, int $clinic ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'cpms_building_name_' . $org . '_' . $clinic );
		printf( '<input type="hidden" name="action" value="cpms_building_name"><input type="hidden" name="org" value="%s"><input type="hidden" name="clinic" value="%s">', esc_attr( (string) $org ), esc_attr( (string) $clinic ) );
		echo '<label>نام تازهٔ مطب <input required maxlength="190" name="name"></label> <button class="button">ذخیرهٔ نام</button></form>';
	}
	public static function render(): void {
		$rows = self::buildings();
		if ( ! $rows ) {
			wp_die( 'برای این ساختمان مجوز ندارید.', '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap" dir="rtl"><h1>مطب‌ها</h1>';
		echo '<p>برای راه‌اندازی یا مدیریت مطب، از <a href="' . esc_url( ManagementPortalShell::portal_url() ) . '">پورتال مدیریت</a> استفاده کنید؛ دسترسی به این بخش نیازمند مجوز مدیریت سازه است.</p>';
		foreach ( $rows as $org ) {
			echo '<h2>' . esc_html( $org['name'] ) . '</h2><ul>';
			foreach ( App::organization_clinic_provisioning_service()->clinics_for_organization( get_current_user_id(), (int) $org['id'] ) as $clinic ) {
				echo '<li>' . esc_html( $clinic['name'] );
				BuildingPracticeForms::building( (int) $org['id'], (int) $clinic['id'] );
				if ( App::organization_clinic_provisioning_service()->can( get_current_user_id(), (int) $org['id'], Org::CAPABILITY_PROFILE_UPDATE ) ) {
					self::name_form( (int) $org['id'], (int) $clinic['id'] );
				}
				if ( P3PracticeSettings::clinic_manager( (int) $clinic['id'] ) ) {
					echo ' <a href="' . esc_url( add_query_arg( ManagementPortalShell::CLINIC_PARAM, $clinic['id'], ManagementPortalShell::portal_url() ) ) . '">پزشکان و کارکنان مطب</a>';
				}
				echo '</li>';
			}
			echo '</ul><a class="button" href="' . esc_url( add_query_arg( ManagementPortalShell::ORG_PARAM, $org['id'], ManagementPortalShell::portal_url() ) ) . '">مشاهده و مدیریت مطب‌های این ساختمان</a>';
		}
		echo '<p>تغییر نام و مدیریت اعضا فقط در بخش‌هایی که برای حساب شما مجاز است انجام می‌شود.</p></div>';
	}
}
