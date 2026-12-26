<?php

declare(strict_types=1);

namespace ClinicCore\Application\Onboarding;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;

/**
 * ADR-0032 — the «ساختمان پزشکان» run of the SINGLE setup wizard (cpms-wizard).
 *
 * Owner requirement, approved by the technical manager, 2026-12-24: the medical
 * building is opened inside the single setup wizard. The approved authority is the
 * WordPress administrator who runs that wizard; the building manager is designated
 * explicitly; each practice has its own explicitly designated manager; no step of it
 * grants patient access.
 *
 * What this service is:
 *  - a thin orchestrator over the PRE-EXISTING facility-setup path. Building identity
 *    goes through FacilitySetupService::start()/add_site(); each practice goes through
 *    FacilitySetupService::add_clinic() (Clinic + primary Location created HELD, and
 *    idempotent per server-issued request key, so a reload or a back button does not
 *    duplicate a practice); each practice manager goes through
 *    FacilitySetupService::designate_manager(), which is the existing
 *    cpms_org_clinic_manager_assign designation path and is not widened here;
 *  - the one place that proves the ADR-0032 run authority before that work runs.
 *
 * What this service is NOT:
 *  - it is not a new tenant layer, a new table, a migration or a capability change.
 *    Practice «specialty» is descriptive metadata of this run, stored with the run
 *    record exactly like the facility-setup plan is stored, and is not read as
 *    authority;
 *  - it grants no Clinic, clinical, financial or patient permission. The
 *    building manager membership is the pre-existing organization_manager membership,
 *    which grants none of those (OrganizationClinicProvisioningService:14);
 *  - it does not touch the «راه‌اندازی مرکز چنددرمانگاهی» screen or its authority.
 *
 * @see \\docs\\adr\\ADR-0032-medical-building-in-the-single-setup-wizard.md
 */
final class BuildingSetupRunService {

    public const OPTION_PREFIX = 'cpms_building_setup_run_';

    /** Building-setup run actions recorded in the audit log. */
    public const AUDIT_BUILDING_SAVLED  = 'BUILDING_SETUP_RUN_BUILDING_SAVED';
    public const AUDIT_PRACTICE_ADDED   = 'BUILDING_SETUP_RUN_PRACTICE_ADDED';
    public const AUDIT_PRACTICE_MANAGER = 'BUILDING_SETUP_RUN_PRACTICE_MANAGER_DESIGNATED';
    public const AUDIT_ACTIVATED        = 'BUILDING_SETUP_RUN_ACTIVATED';

    /** Descriptive label of the single site a wizard-run building has. */
    public const SITE_LABEL_FALLBACK = 'ساختمان پزشکان';

    /** Upper bound on practices created from one wizard run. */
    public const MAX_PRACTICES = 20;

    private const REQUEST_KEY_PATTERN = '/^[a-f0-9]{32}$/';

    /**
     * The Organization that owns the Clinic whose setup wizard is open, or 0.
     * Read from the database on each call; not taken from the browser.
     */
    public function organization_for_clinic( int $clinic_id ): int {
        if ( $clinic_id <= 0 ) {
            return 0;
        }
        $organization_id = App::db()->fetchValue(
            'SELECT organization_id FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $clinic_id ]
        );

        return max( 0, (int) ( $organization_id ?? 0 ) );
    }

    /**
     * Read-only probe: may THIS actor run the building setup from the wizard of THIS
     * Clinic? Used to decide what to render; each write re-proves it itself.
     */
    public function can_run( int $actor_id, int $clinic_id ): bool {
        $organization_id = $this->organization_for_clinic( $clinic_id );
        if ( $organization_id <= 0 ) {
            return false;
        }

        try {
            return App::organization_clinic_provisioning_service()->can_run_building_setup( $actor_id, $organization_id, $clinic_id );
        } catch ( \Throwable ) {
            return false;
        }
    }

    /**
     * The stored run record for this Clinic (descriptive metadata only).
     *
     * @return array<string, mixed>
     */
    public function run_record( int $clinic_id ): array {
        $raw = get_option( self::OPTION_PREFIX . $clinic_id, [] );
        if ( ! is_array( $raw ) ) {
            $raw = [];
        }

        return $raw + [
            'version'                  => 1,
            'clinic_id'                => $clinic_id,
            'organization_id'          => $this->organization_for_clinic( $clinic_id ),
            'building_name'            => '',
            'building_manager_user_id' => 0,
            'building_manager_login'   => '',
            'specialties'              => [],
            'own_practice'             => [],
            'updated_at'               => '',
        ];
    }

    /**
     * Building step — the building's display identity and its explicitly designated
     * manager.
     *
     * The manager membership is created through the pre-existing owner-approved
     * WordPress-administrator bootstrap (OrganizationClinicProvisioningService::
     * bootstrap_owner): one organization_manager membership, idempotent for the same
     * account, refused for a patient account, refused when a conflicting membership
     * exists, and granting no clinical, financial or patient access. WordPress roles
     * stay unchanged.
     *
     * @return array<string, mixed> The refreshed run record.
     * @throws FacilitySetupException
     */
    public function save_building( int $actor_id, int $clinic_id, string $building_name, int $building_manager_user_id ): array {
        $organization_id = $this->assert_run( $actor_id, $clinic_id );

        $building_name = trim( $building_name );
        if ( '' === $building_name || mb_strlen( $building_name ) > 120 ) {
            throw new FacilitySetupException( 'invalid_building', 'نام ساختمان پزشکان الزامی است (حداکثر ۱۲۰ نویسه).' );
        }
        if ( $building_manager_user_id <= 0 || false === get_userdata( $building_manager_user_id ) ) {
            throw new FacilitySetupException( 'invalid_manager', 'مدیر ساختمان پزشکان باید صریحاً از فهرست کاربران انتخاب شود.' );
        }

        // 1) The building manager, through the existing owner-approved bootstrap.
        try {
            App::organization_clinic_provisioning_service()->bootstrap_owner( $actor_id, $organization_id, $building_manager_user_id );
        } catch ( \RuntimeException $e ) {
            $failure = $e->getMessage();
            if ( 'organization manager bootstrap conflict' === $failure ) {
                throw new FacilitySetupException( 'manager_conflict', 'برای این ساختمان پزشکان از قبل عضویت مدیریتی دیگری ثبت شده است؛ عضویت موجود بازنویسی نمی‌شود. مدیر ساختمان پزشکان را در «ساختمان‌های پزشکان» بررسی کنید و تغییری ثبت نشد.' );
            }
            throw new FacilitySetupException( 'manager_refused', 'فعال‌سازی مدیر ساختمان پزشکان انجام نشد؛ حساب انتخاب‌شده معتبر یا مجاز نیست و تغییری ثبت نشد.' );
        }

        // 2) Building identity and its single site, through the existing setup path.
        $facility = App::facility_setup_service();
        $facility->start( $actor_id, $organization_id, 'other', 'medical_building', $building_name, $clinic_id );
        $facility->add_site( $actor_id, $organization_id, $building_name, '', $clinic_id );

        $record                             = $this->run_record( $clinic_id );
        $record['organization_id']          = $organization_id;
        $record['building_name']            = $building_name;
        $record['building_manager_user_id'] = $building_manager_user_id;
        $user                               = get_userdata( $building_manager_user_id );
        $record['building_manager_login']   = false !== $user ? (string) $user->user_login : '';
        $record['updated_at']               = gmdate( 'Y-m-d H:i:s' );
        $this->write_record( $clinic_id, $record );

        App::organization_clinic_provisioning_service()->log_building_run(
            $actor_id,
            $organization_id,
            'organization',
            $organization_id,
            [
                'building_name'            => $building_name,
                'building_manager_user_id' => $building_manager_user_id,
                'run_clinic_id'            => $clinic_id,
            ],
            [ 'op' => 'building_identity_and_manager' ]
        );

        return $record;
    }

    /**
     * Practice step — one independent practice (Clinic + primary Location, created
     * HELD) with its own explicitly designated manager.
     *
     * Idempotent per $request_key: the same key submitted twice (reload, back button,
     * double click) adopts the already-created practice instead of creating a second
     * one, because FacilitySetupService::add_clinic() derives a deterministic slug
     * from that key and returns the existing plan entry.
     *
     * @return array<string, mixed> The practice entry: clinic_id, key, name, specialty.
     * @throws FacilitySetupException
     */
    public function add_practice( int $actor_id, int $clinic_id, string $request_key, string $practice_name, string $specialty, int $manager_user_id, bool $manager_is_building_manager ): array {
        $organization_id = $this->assert_run( $actor_id, $clinic_id );

        if ( ! preg_match( self::REQUEST_KEY_PATTERN, $request_key ) ) {
            throw new FacilitySetupException( 'invalid_request', 'درخواست ثبت مطب معتبر نیست؛ صفحه را دوباره باز کنید و تغییری ثبت نشد.' );
        }
        $practice_name = trim( $practice_name );
        if ( '' === $practice_name || mb_strlen( $practice_name ) > 150 ) {
            throw new FacilitySetupException( 'invalid_practice', 'نام مطب الزامی است (حداکثر ۱۵۰ نویسه).' );
        }
        $specialty = trim( $specialty );
        if ( mb_strlen( $specialty ) > 190 ) {
            throw new FacilitySetupException( 'invalid_specialty', 'تخصص مطب حداکثر ۱۹۰ نویسه است.' );
        }

        $record = $this->run_record( $clinic_id );
        if ( '' === (string) $record['building_name'] || (int) $record['building_manager_user_id'] <= 0 ) {
            throw new FacilitySetupException( 'building_first', 'پیش از افزودن مطب، نام ساختمان پزشکان و مدیر آن را در گام «ساختمان پزشکان» ثبت کنید.' );
        }

        // «این مطب متعلق به مدیر ساختمان پزشکان است» — an explicit, per-practice
        // choice. It designates the building manager as THIS practice's manager
        // through the same designation path, and widens no other practice.
        if ( $manager_is_building_manager ) {
            $manager_user_id = (int) $record['building_manager_user_id'];
        }
        if ( $manager_user_id <= 0 || false === get_userdata( $manager_user_id ) ) {
            throw new FacilitySetupException( 'invalid_manager', 'مدیر این مطب باید صریحاً از فهرست کاربران انتخاب شود، یا گزینهٔ «متعلق به مدیر ساختمان پزشکان» را بزنید.' );
        }

        $practices = $this->practices( $actor_id, $clinic_id );
        if ( count( $practices ) >= self::MAX_PRACTICES ) {
            throw new FacilitySetupException( 'limit', 'حداکثر ' . self::MAX_PRACTICES . ' مطب در یک راه‌اندازی.' );
        }

        $facility = App::facility_setup_service();

        // The site of this building (created by save_building); reuse it by label.
        $site_key = $this->site_key_for_building( $organization_id, (string) $record['building_name'] );

        // Timezone of the practice: the Clinic being set up, so a practice does not
        // silently gets a different timezone than the installation it belongs to.
        $timezone = (string) ( App::db()->fetchValue(
            'SELECT timezone FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $clinic_id ]
        ) ?? '' );
        if ( '' === $timezone ) {
            $timezone = 'Asia/Tehran';
        }

        // 1) The practice itself — HELD, idempotent per request key.
        $entry = $facility->add_clinic( $actor_id, $organization_id, $request_key, $practice_name, $site_key, $timezone, $clinic_id );

        // 2) Its manager, through the pre-existing designation path. This is the ONLY
        //    place a Clinic membership is created here; it is explicit, it is not
        //    implicit, it overwrites no existing membership, and it refuses a
        //    patient account.
        $designation = $facility->designate_manager( $actor_id, $organization_id, (string) $entry['key'], $manager_user_id, $clinic_id );

        // 3) Descriptive metadata of this run (not read as authority).
        $record                                   = $this->run_record( $clinic_id );
        $specialties                              = is_array( $record['specialties'] ) ? $record['specialties'] : [];
        $own                                      = is_array( $record['own_practice'] ) ? $record['own_practice'] : [];
        $specialties[ (int) $entry['clinic_id'] ] = $specialty;
        $own[ (int) $entry['clinic_id'] ]         = $manager_is_building_manager ? 1 : 0;
        $record['specialties']                    = $specialties;
        $record['own_practice']                   = $own;
        $record['updated_at']                     = gmdate( 'Y-m-d H:i:s' );
        $this->write_record( $clinic_id, $record );

        App::organization_clinic_provisioning_service()->log_building_run(
            $actor_id,
            $organization_id,
            'clinic',
            (int) $entry['clinic_id'],
            [
                'practice_name'   => (string) $entry['name'],
                'specialty'       => $specialty,
                'manager_user_id' => $manager_user_id,
                'own_practice'    => $manager_is_building_manager,
                'held'            => true,
            ],
            [ 'op' => 'practice_created_and_manager_designated' ]
        );

        return [
            'clinic_id'                   => (int) $entry['clinic_id'],
            'key'                         => (string) $entry['key'],
            'name'                        => (string) $entry['name'],
            'specialty'                   => $specialty,
            'manager_user_id'             => $manager_user_id,
            'manager_is_building_manager' => $manager_is_building_manager,
            'designation_noop'            => (bool) ( $designation['noop'] ?? false ),
        ];
    }

    /**
     * Practices of this run, read from the pre-existing facility-setup plan (the
     * source of truth) and enriched with this run's descriptive metadata.
     *
     * @return list<array<string, mixed>>
     */
    public function practices( int $actor_id, int $clinic_id ): array {
        $organization_id = $this->organization_for_clinic( $clinic_id );
        if ( $organization_id <= 0 ) {
            return [];
        }

        try {
            $plan = App::facility_setup_service()->plan( $actor_id, $organization_id, $clinic_id );
        } catch ( \Throwable ) {
            return [];
        }
        if ( null === $plan || ! isset( $plan['clinics'] ) || ! is_array( $plan['clinics'] ) ) {
            return [];
        }

        $record      = $this->run_record( $clinic_id );
        $specialties = is_array( $record['specialties'] ) ? $record['specialties'] : [];
        $own         = is_array( $record['own_practice'] ) ? $record['own_practice'] : [];
        $out         = [];

        foreach ( $plan['clinics'] as $entry ) {
            $practice_id = (int) ( $entry['clinic_id'] ?? 0 );
            if ( $practice_id <= 0 ) {
                continue;
            }
            $out[] = [
                'clinic_id'        => $practice_id,
                'key'              => (string) ( $entry['key'] ?? '' ),
                'name'             => (string) ( $entry['name'] ?? '' ),
                'specialty'        => (string) ( $specialties[ $practice_id ] ?? '' ),
                'own_practice'     => ! empty( $own[ $practice_id ] ),
                'manager_user_ids' => $this->manager_user_ids( $practice_id ),
            ];
        }

        return $out;
    }

    /**
     * Whether this run is genuinely complete: a building identity with an explicitly
     * designated building manager, at least one practice, and each practice holding
     * its own active designated manager. A numeric or declared count does not satisfy
     * this — each part is read back from the database.
     */
    public function run_is_complete( int $actor_id, int $clinic_id ): bool {
        $record = $this->run_record( $clinic_id );
        if ( '' === (string) $record['building_name'] || (int) $record['building_manager_user_id'] <= 0 ) {
            return false;
        }
        $practices = $this->practices( $actor_id, $clinic_id );
        if ( [] === $practices ) {
            return false;
        }
        foreach ( $practices as $practice ) {
            if ( [] === $practice['manager_user_ids'] ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Explicit activation of the held practices (they take no new demand before it).
     *
     * @return array<string, mixed>
     * @throws FacilitySetupException
     */
    public function activate( int $actor_id, int $clinic_id ): array {
        $organization_id = $this->assert_run( $actor_id, $clinic_id );
        $facility        = App::facility_setup_service();
        $result          = $facility->activate( $actor_id, $organization_id, true, $clinic_id );

        App::organization_clinic_provisioning_service()->log_building_run(
            $actor_id,
            $organization_id,
            'organization',
            $organization_id,
            [ 'activated' => array_map( 'intval', (array) ( $result['activated'] ?? [] ) ) ],
            [ 'op' => 'practices_activated' ]
        );

        return $result;
    }

    /**
     * Ready-to-render summary of this run (read-only, no mutation).
     *
     * @return array<string, mixed>
     */
    public function summary( int $actor_id, int $clinic_id ): array {
        $record    = $this->run_record( $clinic_id );
        $practices = $this->practices( $actor_id, $clinic_id );
        $can_run   = $this->can_run( $actor_id, $clinic_id );
        $complete  = $this->run_is_complete( $actor_id, $clinic_id );

        return [
            'can_run'                  => $can_run,
            'organization_id'          => $this->organization_for_clinic( $clinic_id ),
            'building_name'            => (string) $record['building_name'],
            'building_manager_user_id' => (int) $record['building_manager_user_id'],
            'building_manager_login'   => (string) $record['building_manager_login'],
            'practices'                => $practices,
            'complete'                 => $complete,
        ];
    }

    /**
     * The site key of this building inside the existing facility-setup plan.
     *
     * Derived exactly the way FacilitySetupService::add_site() derives it, so the
     * practice is attached to the site the previous call created. No authority is
     * involved in deriving a key, and this does not call the setup service with a
     * placeholder actor.
     */
    private function site_key_for_building( int $organization_id, string $building_name ): string {
        unset( $organization_id );

        return 's' . substr( hash( 'sha256', mb_strtolower( trim( $building_name ) ) ), 0, 10 );
    }

    /**
     * Active cpms_manager memberships of one practice Clinic.
     *
     * @return list<int>
     */
    private function manager_user_ids( int $practice_clinic_id ): array {
        $rows = App::db()->fetchAll(
            'SELECT wp_user_id FROM ' . App::db()->table( 'cpms_clinic_memberships' )
            . ' WHERE clinic_id = %d AND role_key = %s AND status = %s ORDER BY wp_user_id',
            [ $practice_clinic_id, RolesAndCapabilities::ROLE_MANAGER, 'active' ]
        );

        return array_values( array_map( static fn ( $row ): int => (int) $row['wp_user_id'], $rows ) );
    }

    /**
     * Proves the ADR-0032 run authority and returns the Organization in scope.
     *
     * @throws FacilitySetupException
     */
    private function assert_run( int $actor_id, int $clinic_id ): int {
        if ( $actor_id <= 0 || $actor_id !== (int) get_current_user_id() ) {
            throw new FacilitySetupException( 'denied', 'اجرای راه‌اندازی ساختمان پزشکان مجاز نیست؛ تغییری ثبت نشد.' );
        }
        $organization_id = $this->organization_for_clinic( $clinic_id );
        if ( $organization_id <= 0 ) {
            throw new FacilitySetupException( 'no_organization', 'این مطب به هیچ ساختمان پزشکان فعالی تعلق ندارد؛ راه‌اندازی ساختمان پزشکان از این‌جا ممکن نیست و تغییری ثبت نشد.' );
        }
        if ( ! App::organization_clinic_provisioning_service()->can_run_building_setup( $actor_id, $organization_id, $clinic_id ) ) {
            throw new FacilitySetupException( 'denied', 'راه‌اندازی ساختمان پزشکان فقط برای مدیر وردپرسی مجاز است که عضویت فعال و مجوز پیکربندی همین مطب را دارد؛ تغییری ثبت نشد.' );
        }

        return $organization_id;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function write_record( int $clinic_id, array $record ): void {
        update_option( self::OPTION_PREFIX . $clinic_id, $record, false );
    }
}
