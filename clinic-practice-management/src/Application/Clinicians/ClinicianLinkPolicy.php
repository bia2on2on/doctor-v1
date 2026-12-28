<?php

declare(strict_types=1);

namespace ClinicCore\Application\Clinicians;

use ClinicCore\Application\Patients\PatientAccountPolicy;
use ClinicCore\Bootstrap\App;

/**
 * CPMS-20261224-141 — shared link-target guard for clinician profiles.
 *
 * One rule feeds the Classic clinician admin screen (create + update)
 * and the management portal registration path behind the setup wizard:
 *  - the actor may link their own account, even a site administrator
 *    account or a practice-manager account;
 *  - an unchanged link (target equals the profile current owner) stays
 *    accepted, so an unrelated edit keeps working;
 *  - another person's administrator account is refused;
 *  - a target with no active membership in this Clinic is refused
 *    (a user of a foreign Clinic, or a plain account);
 *  - an unknown user id is refused.
 * Refusals carry a Persian message with a next step. The patient-account
 * boundary stays in PatientAccountPolicy::is_patient_account() at the
 * call sites and is not repeated here.
 */
final class ClinicianLinkPolicy {

    /**
     * @return string|null Persian refusal with a next step, or null when the link may proceed.
     */
    public static function refusal_for( int $clinic_id, int $target_wp_user_id, int $actor_wp_user_id, int $current_owner_wp_user_id = 0 ): ?string {
        if ( $clinic_id <= 0 || $target_wp_user_id <= 0 ) {
            return null;
        }
        if ( $target_wp_user_id === $actor_wp_user_id ) {
            return null;
        }
        if ( $current_owner_wp_user_id > 0 && $target_wp_user_id === $current_owner_wp_user_id ) {
            return null;
        }
        $user = get_userdata( $target_wp_user_id );
        if ( false === $user ) {
            return 'خطا: کاربر انتخاب‌شده پیدا نشد. گام بعد: از فهرست کاربران واجد شرایط یک حساب انتخاب کنید.';
        }
        if ( in_array( 'administrator', (array) $user->roles, true ) ) {
            return 'خطا: پروفایل پزشک را نمی‌توان به حساب مدیر سایتِ شخص دیگری وصل کرد. گام بعد: حساب کاربری خود پزشک را انتخاب کنید؛ اگر پزشک همان مدیر سایت است، از فهرست فقط حساب خود او را برگزینید.';
        }
        if ( null === App::membership_service()->active_membership_for( $clinic_id, $target_wp_user_id ) ) {
            return 'خطا: کاربر انتخاب‌شده عضو فعال این مطب نیست و نمی‌تواند پزشک این مطب باشد. گام بعد: نخست از بخش کاربران و نقش‌ها برای این کاربر در همین مطب عضویت ثبت کنید، سپس پروفایل را به او وصل کنید.';
        }

        return null;
    }

    public static function is_eligible( int $clinic_id, int $target_wp_user_id, int $actor_wp_user_id, int $current_owner_wp_user_id = 0 ): bool {
        return null === self::refusal_for( $clinic_id, $target_wp_user_id, $actor_wp_user_id, $current_owner_wp_user_id );
    }

    /**
     * Account ids the link picker may offer for this Clinic: active
     * members, the actor, and the profile current owner, minus patient
     * accounts and minus targets refusal_for() rejects.
     *
     * @return list<int>
     */
    public static function eligible_user_ids( int $clinic_id, int $actor_wp_user_id, int $current_owner_wp_user_id = 0 ): array {
        $ids  = [ $actor_wp_user_id, $current_owner_wp_user_id ];
        $rows = App::db()->fetchAll(
            'SELECT wp_user_id FROM ' . App::db()->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d AND status = %s',
            [ $clinic_id, 'active' ]
        );
        if ( is_array( $rows ) ) {
            foreach ( $rows as $row ) {
                $ids[] = (int) ( $row['wp_user_id'] ?? 0 );
            }
        }
        $out = [];
        foreach ( array_unique( $ids ) as $id ) {
            if ( $id <= 0 || PatientAccountPolicy::is_patient_account( $id ) ) {
                continue;
            }
            if ( null === self::refusal_for( $clinic_id, $id, $actor_wp_user_id, $current_owner_wp_user_id ) ) {
                $out[] = $id;
            }
        }

        return $out;
    }
}
