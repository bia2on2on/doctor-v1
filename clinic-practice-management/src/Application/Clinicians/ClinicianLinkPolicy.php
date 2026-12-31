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
 * Refusals share one neutral Persian message with a next step, so the reply
 * reveals nothing about the target account class. The patient-account
 * boundary stays in PatientAccountPolicy::is_patient_account() at the
 * call sites and is not repeated here.
 */
final class ClinicianLinkPolicy {

    /**
     * One shared neutral wording: the reply reveals nothing about the
     * target account class (administrator, foreign user or unknown id).
     */
    private const NEUTRAL_REFUSAL = 'خطا: حساب انتخاب‌شده برای اتصال به پروفایل پزشک این مطب واجد شرایط نیست. گام بعد: از فهرست کاربران واجد شرایط یک حساب انتخاب کنید.';

    /**
     * Facility-assignment refusal (CPMS-20261224-160): the 154 org-known
     * exception as one entry point for the portal and wp-admin facility
     * paths. Another person's administrator account refuses outright; a
     * target with no active membership in the target Clinic refuses
     * unless the account is already known inside this Organization (an
     * active membership in a sister Clinic, or a clinician profile owned
     * in this Organization). An unresolved target Clinic fails closed
     * with the neutral wording instead of skipping the guard.
     *
     * @return string|null Persian refusal, or null when the assignment may proceed.
     */
    public static function assignment_refusal( int $clinic_id, int $organization_id, int $target_wp_user_id, int $actor_wp_user_id ): ?string {
        if ( $target_wp_user_id <= 0 || $target_wp_user_id === $actor_wp_user_id ) {
            return null;
        }
        if ( $clinic_id <= 0 ) {
            return self::NEUTRAL_REFUSAL;
        }
        $user = get_userdata( $target_wp_user_id );
        if ( $user instanceof \WP_User && in_array( 'administrator', (array) $user->roles, true ) ) {
            return self::refusal_for( $clinic_id, $target_wp_user_id, $actor_wp_user_id );
        }
        $org_known = false;
        if ( $organization_id > 0 ) {
            $db        = App::db();
            $org_known = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM ' . $db->table( 'cpms_clinic_memberships' ) . ' AS m'
                . ' INNER JOIN ' . $db->table( 'cpms_clinics' ) . ' AS c ON c.id = m.clinic_id'
                . ' WHERE m.wp_user_id = %d AND m.status = %s AND c.organization_id = %d',
                array( $target_wp_user_id, 'active', $organization_id )
            ) > 0;
            if ( ! $org_known ) {
                $home_clinic = (int) $db->fetchValue(
                    'SELECT clinic_id FROM ' . $db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d LIMIT 1',
                    array( $target_wp_user_id )
                );
                if ( $home_clinic > 0 ) {
                    $org_known = $organization_id === (int) $db->fetchValue(
                        'SELECT organization_id FROM ' . $db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                        array( $home_clinic )
                    );
                }
            }
        }

        return self::refusal_for( $clinic_id, $target_wp_user_id, $actor_wp_user_id, $org_known ? $target_wp_user_id : 0 );
    }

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
        $refusal = self::NEUTRAL_REFUSAL;
        $user    = get_userdata( $target_wp_user_id );
        if ( false === $user ) {
            return $refusal;
        }
        if ( in_array( 'administrator', (array) $user->roles, true ) ) {
            return $refusal;
        }
        if ( null === App::membership_service()->active_membership_for( $clinic_id, $target_wp_user_id ) ) {
            return $refusal;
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
