<?php

declare(strict_types=1);

namespace ClinicCore\Application\Onboarding;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Authorization\AuthorizationService;
use ClinicCore\Application\Booking\ScheduleService;
use ClinicCore\Application\Location\LocationException;
use ClinicCore\Application\Location\LocationService;
use ClinicCore\Application\Membership\MembershipService;
use ClinicCore\Application\Patients\PatientAccountPolicy;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Domain\Membership\MembershipException;
use ClinicCore\Domain\Validators\VisibleText;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\ClinicianRepository;
use ClinicCore\Infrastructure\Repository\LocationRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Settings\SettingsFactory;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Top-down, facility-adaptive Organization setup for every approved facility
 * type (solo practices, multi-doctor clinics, hospital outpatient network,
 * medical building). Required steps depend on the selected type/structure
 * (FacilityTypeCatalog::plan_rules) — a solo practice runs a compact flow and
 * is never forced through hospital-only steps.
 *
 * Tenant model (unchanged): Organization → Clinic → Location. This service adds
 * no tenant layer and no table. The durable setup plan is wizard state stored in
 * one installation option per Organization; it records only identifiers of real
 * entities created through the existing services and descriptive metadata:
 *  - a physical site/building is descriptive metadata (label + address). It is
 *    never a Clinic, never a Location and never schedulable by itself; a Clinic's
 *    Locations copy the chosen site's address;
 *  - Clinic + primary Location creation goes through
 *    OrganizationClinicProvisioningService::provision() (Organization authority);
 *  - each Clinic's manager is designated explicitly (Organization authority,
 *    cpms_org_clinic_manager_assign) — never inferred, never implicit;
 *  - consultation rooms, clinicians, staff roles (explicit Clinic-wide or
 *    Location-scoped access, DENY-only overrides), weekly schedules and the
 *    booking policy are Clinic-scoped writes. They require the actor's own
 *    ACTIVE membership + CONFIG in that Clinic (AuthorizationService, DENY >
 *    GRANT > preset); Organization authority alone never configures a Clinic
 *    and never reads its patients.
 *
 * Reliability: every create is idempotent per server-issued request key (a
 * deterministic slug is derived from it, so a retry after a lost response adopts
 * the already-created row instead of duplicating it). Clinics created here are
 * held suspended (no new patient demand) until the consolidated review passes and
 * the actor explicitly activates the facility.
 */
final class FacilitySetupService {

    public const OPTION_PREFIX = 'cpms_facility_setup_plan_';

    /**
     * Flows this service can plan end-to-end. Type-adaptive (2026-10-21): every
     * approved facility type resolves to one of these flows
     * (FacilityTypeCatalog::resolve_flow), so all 12 types can run a REAL
     * frontend wizard with flow-dependent required steps (FacilityTypeCatalog::
     * plan_rules). The hospital outpatient network and the medical building
     * keep their proven step sets; solo practices get the compact flow and
     * multi-doctor clinics their operational flow.
     *
     * @var list<string>
     */
    public const FLOWS = [ 'simple_practice', 'multi_doctor_clinic', 'hospital_network', 'medical_building' ];

    /** Label of the automatically seeded central site of the compact solo flow. */
    public const DEFAULT_SITE_LABEL = 'ساختمان مرکز';

    /**
     * Built-in staff roles assignable by the staff step (reception, finance).
     * Clinic managers come from the Organization designation step, clinicians
     * from the clinician step; custom roles stay in the existing management page.
     *
     * @var list<string>
     */
    public const STAFF_ROLES = [ RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_ACCOUNTANT ];

    public const STAFF_AUDIT_ACTION = 'FACILITY_STAFF_ROLE_ASSIGNED';

    /** Clinician step: new doctor membership and/or changed Location set of one Clinic. */
    public const CLINICIAN_AUDIT_ACTION = 'FACILITY_CLINICIAN_ASSIGNED';

    /** Organization-level plan change (identity, outpatient scope, sites, Clinic/room records, activation). */
    public const PLAN_AUDIT_ACTION = 'FACILITY_SETUP_PLAN_CHANGED';

    /**
     * WordPress capability that opens each built-in role's CPMS screens.
     *
     * Admin ENTRY only: the Clinic membership stays the sole source of Clinic
     * authority, and no facility step changes anyone's WordPress role — an
     * account without the matching WordPress role is reported, never promoted.
     */
    public const ENTRY_CAPABILITIES = [
        RolesAndCapabilities::ROLE_MANAGER    => RolesAndCapabilities::CONFIG,
        RolesAndCapabilities::ROLE_DOCTOR     => RolesAndCapabilities::QUEUE_READ,
        RolesAndCapabilities::ROLE_SECRETARY  => RolesAndCapabilities::QUEUE_READ,
        RolesAndCapabilities::ROLE_ACCOUNTANT => RolesAndCapabilities::FINANCE_READ,
    ];

    private const MAX_SITES   = 20;
    private const MAX_CLINICS = 50;
    private const MAX_ROOMS   = 50;

    private const REQUEST_KEY_PATTERN = '/^[a-f0-9]{32}$/';

    /**
     * Three-stage license (design §7.3 staff/settings row, final 2026-11-17):
     * at/after T1 the facility/settings surface is view-only; only offline
     * license activation/renewal remains writable. Every write refuses through
     * the same non-disclosing 'denied' FacilitySetupException shape.
     */
    private function assert_settings_writable(): void {
        $gate     = \ClinicCore\Bootstrap\App::licenseGate();
        $decision = $gate->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
        if ( $decision->allowed ) {
            return;
        }
        \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, 'reason' => $decision->reason ] );
        throw new FacilitySetupException( 'denied', 'مجوز سامانه اجازه ثبت تغییرات مرکز را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند.' );
    }

    public function __construct(
        private readonly CpmsDb $db,
        private readonly OrganizationClinicProvisioningService $provisioning,
        private readonly LocationService $locations,
        private readonly LocationRepository $location_rows,
        private readonly AuthorizationService $authz,
        private readonly MembershipService $membership_service,
        private readonly MembershipRepository $membership_rows,
        private readonly ClinicianRepository $clinicians,
        private readonly ScheduleService $schedules,
        private readonly SettingsFactory $settings,
        private readonly ?AuditLogger $audit = null
    ) {
    }

    /**
     * Whether an account can already open the CPMS (frontend) screens of one
     * built-in role in THIS Clinic.
     *
     * Eligibility is CPMS data only: an ACTIVE durable membership plus the
     * scoped capability that opens that role's surface. A WordPress business
     * role or a global WordPress capability is never consulted, so the answer is
     * exactly the authority the frontend portals use, and it is per Clinic.
     *
     * This is a REPORT, not a grant: no facility step changes any WordPress role
     * or promotes an account.
     */
    public function has_cpms_entry( int $wp_user_id, string $role_key, int $clinic_id ): bool {
        $capability = self::ENTRY_CAPABILITIES[ $role_key ] ?? '';
        if ( '' === $capability || $wp_user_id <= 0 || $clinic_id <= 0 ) {
            return false;
        }
        if ( null === $this->membership_rows->find_active( $clinic_id, $wp_user_id ) ) {
            return false;
        }

        return $this->authz->can( $wp_user_id, $clinic_id, $capability );
    }

    /**
     * Fresh server-issued idempotency key for one create form.
     */
    public static function new_request_key(): string {
        return bin2hex( random_bytes( 16 ) );
    }

    /**
     * Organizations in which the actor may run this setup (explicit choice list).
     *
     * @return list<array<string, mixed>>
     */
    public function organizations( int $actor_id ): array {
        return $this->provisioning->organizations_for_manager( $actor_id, OrganizationClinicProvisioningService::CAPABILITY );
    }

    /**
     * Stored plan for an Organization the actor is authorized for, or null.
     *
     * @return array<string, mixed>|null
     */
    public function plan( int $actor_id, int $organization_id, ?int $run_clinic_id = null ): ?array {
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY, $run_clinic_id );

        return $this->read_plan( $organization_id );
    }

    /**
     * Step 1 — facility type and Organization/hospital identity.
     *
     * @return array<string, mixed>
     */
    public function start( int $actor_id, int $organization_id, string $facility_type, string $structure, string $display_name, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY, $run_clinic_id );
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY_LIFECYCLE, $run_clinic_id );

        if ( ! FacilityTypeCatalog::is_valid( $facility_type ) ) {
            throw new FacilitySetupException( 'invalid_facility', 'نوع مرکز معتبر نیست.' );
        }
        if ( ! FacilityTypeCatalog::structure_is_compatible( $facility_type, $structure ) ) {
            throw new FacilitySetupException( 'incompatible_structure', FacilityTypeCatalog::structure_incompatibility_message( $facility_type, $structure ) );
        }
        $flow = FacilityTypeCatalog::resolve_flow( $facility_type, $structure );
        if ( ! in_array( $flow, self::FLOWS, true ) ) {
            // Fail closed for any future catalogue flow this service cannot plan
            // end-to-end. Every one of the 12 approved types resolves to a flow
            // in self::FLOWS, so a real wizard is startable for all of them.
            throw new FacilitySetupException( 'unsupported_flow', 'این نوع مرکز هنوز در جریان راه‌اندازی این سرویس پشتیبانی نمی‌شود؛ تغییری ثبت نشد.' );
        }
        $display_name = trim( $display_name );
        if ( '' === $display_name || mb_strlen( $display_name ) > 190 ) {
            throw new FacilitySetupException( 'invalid_identity', 'نام نمایشی مرکز الزامی است (حداکثر ۱۹۰ نویسه).' );
        }

        return $this->mutate(
            $actor_id,
            $organization_id,
            static function ( ?array $plan ) use ( $actor_id, $organization_id, $facility_type, $flow, $display_name ): array {
                if ( null === $plan ) {
                    $plan = [
                        'version'           => 1,
                        'organization_id'   => $organization_id,
                        'facility_type'     => $facility_type,
                        'flow'              => $flow,
                        'display_name'      => $display_name,
                        'outpatient_ack_by' => 0,
                        'outpatient_ack_at' => '',
                        'sites'             => [],
                        'clinics'           => [],
                        'activated_at'      => '',
                        'activated_by'      => 0,
                        'started_by'        => $actor_id,
                    ];
                } else {
                    if ( (string) $plan['flow'] !== $flow && [] !== $plan['clinics'] ) {
                        throw new FacilitySetupException( 'flow_locked', 'پس از ایجاد نخستین درمانگاه، نوع جریان این ساختمان پزشکان تغییر نمی‌کند؛ تاریخچهٔ پیکربندی بازنویسی نمی‌شود.' );
                    }
                    if ( (string) $plan['flow'] !== $flow ) {
                        $plan['outpatient_ack_by'] = 0;
                        $plan['outpatient_ack_at'] = '';
                    }
                    $plan['facility_type'] = $facility_type;
                    $plan['flow']          = $flow;
                    $plan['display_name']  = $display_name;
                }
                // Compact solo flow: the central site is descriptive metadata and
                // is seeded automatically, so a solo practice never has to run a
                // separate site step before its one Clinic. Idempotent and never
                // destructive (an existing site list is left untouched).
                if ( FacilityTypeCatalog::plan_rules( $flow )['auto_site'] && [] === $plan['sites'] ) {
                    $plan['sites'][] = [
                        'key'     => 's' . substr( hash( 'sha256', mb_strtolower( self::DEFAULT_SITE_LABEL ) ), 0, 10 ),
                        'label'   => self::DEFAULT_SITE_LABEL,
                        'address' => '',
                    ];
                }

                return $plan;
            }
        );
    }

    /**
     * Hospital only — explicit outpatient-only acknowledgment (no inpatient/HIS).
     *
     * @return array<string, mixed>
     */
    public function acknowledge_outpatient( int $actor_id, int $organization_id, bool $confirmed ): array {
        $this->assert_settings_writable();
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY );
        if ( ! $confirmed ) {
            throw new FacilitySetupException( 'ack_required', 'برای ادامه باید صریحاً تأیید کنید که فقط درمانگاه‌ها و فرایندهای سرپایی پشتیبانی می‌شود.' );
        }

        return $this->mutate(
            $actor_id,
            $organization_id,
            static function ( ?array $plan ) use ( $actor_id ): array {
                $plan = self::require_plan( $plan );
                if ( 'hospital_network' !== (string) $plan['flow'] ) {
                    throw new FacilitySetupException( 'not_hospital', 'تأیید محدودهٔ سرپایی فقط برای بیمارستان است.' );
                }
                if ( (int) $plan['outpatient_ack_by'] <= 0 ) {
                    $plan['outpatient_ack_by'] = $actor_id;
                    $plan['outpatient_ack_at'] = gmdate( 'Y-m-d H:i:s' );
                }

                return $plan;
            }
        );
    }

    /**
     * Step 2 — physical site/building (descriptive metadata only).
     *
     * @return array<string, mixed>
     */
    public function add_site( int $actor_id, int $organization_id, string $label, string $address, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY, $run_clinic_id );
        $label   = trim( $label );
        $address = trim( $address );
        if ( '' === $label || mb_strlen( $label ) > 120 ) {
            throw new FacilitySetupException( 'invalid_site', 'نام ساختمان/سایت الزامی است (حداکثر ۱۲۰ نویسه).' );
        }
        if ( mb_strlen( $address ) > 255 ) {
            throw new FacilitySetupException( 'invalid_site', 'نشانی حداکثر ۲۵۵ نویسه است.' );
        }
        $key = 's' . substr( hash( 'sha256', mb_strtolower( $label ) ), 0, 10 );

        return $this->mutate(
            $actor_id,
            $organization_id,
            static function ( ?array $plan ) use ( $key, $label, $address ): array {
                $plan = self::require_plan( $plan );
                foreach ( $plan['sites'] as $site ) {
                    if ( (string) $site['key'] === $key ) {
                        return $plan;
                    }
                }
                if ( count( $plan['sites'] ) >= self::MAX_SITES ) {
                    throw new FacilitySetupException( 'limit', 'حداکثر ۲۰ ساختمان/سایت در یک راه‌اندازی.' );
                }
                $plan['sites'][] = [
                    'key'     => $key,
                    'label'   => $label,
                    'address' => $address,
                ];

                return $plan;
            }
        );
    }

    /**
     * Step 3 — repeatable Clinic creation (Clinic + primary Location at a site).
     *
     * @return array<string, mixed> The plan entry of the Clinic.
     */
    public function add_clinic( int $actor_id, int $organization_id, string $request_key, string $name, string $site_key, string $timezone, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY, $run_clinic_id );
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY_LIFECYCLE, $run_clinic_id );
        $this->assert_request_key( $request_key );
        $name = trim( $name );
        if ( '' === $name || mb_strlen( $name ) > 150 ) {
            throw new FacilitySetupException( 'invalid_clinic', 'نام درمانگاه الزامی است (حداکثر ۱۵۰ نویسه).' );
        }
        if ( ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
            throw new FacilitySetupException( 'invalid_clinic', 'منطقهٔ زمانی باید شناسهٔ معتبر IANA باشد.' );
        }

        // The whole creation (checks against the LOCKED plan, Clinic + primary
        // Location, hold, plan entry) runs in ONE transaction that holds the
        // Organization row lock: concurrent submissions serialize, a duplicate
        // name can never pass a stale check, and a failure anywhere leaves no
        // Clinic outside the plan (all-or-nothing; nested writes are savepoints).
        $result = [];
        $this->mutate(
            $actor_id,
            $organization_id,
            function ( ?array $plan ) use ( $actor_id, $organization_id, $request_key, $name, $site_key, $timezone, $run_clinic_id, &$result ): array {
                $plan = self::require_plan( $plan );
                if ( 'hospital_network' === (string) $plan['flow'] && (int) $plan['outpatient_ack_by'] <= 0 ) {
                    throw new FacilitySetupException( 'ack_required', 'پیش از ایجاد درمانگاه، محدودهٔ فقط سرپایی بیمارستان را صریحاً تأیید کنید.' );
                }
                $existing = self::clinic_entry_by_request( $plan, $request_key );
                if ( null !== $existing ) {
                    $result = $existing;

                    return $plan;
                }
                self::assert_unique_clinic_name( $plan, $name );
                if ( count( $plan['clinics'] ) >= self::MAX_CLINICS ) {
                    throw new FacilitySetupException( 'limit', 'حداکثر ۵۰ درمانگاه در یک راه‌اندازی.' );
                }
                $entry                = $this->create_held_clinic( $actor_id, $organization_id, $request_key, $name, self::site( $plan, $site_key ), $timezone, $run_clinic_id );
                $plan['clinics'][]    = $entry;
                $plan['activated_at'] = '';
                $result               = $entry;

                return $plan;
            }
        );

        return $result;
    }

    /**
     * Clinic + primary Location for one request (or adoption of that request's
     * deterministic slug inside the same Organization), held until activation.
     * Called only inside the plan transaction, so nothing survives a later failure.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed> The plan entry.
     */
    private function create_held_clinic( int $actor_id, int $organization_id, string $request_key, string $name, array $site, string $timezone, ?int $run_clinic_id = null ): array {
        $slug          = 'org' . $organization_id . '-' . substr( hash( 'sha256', $organization_id . ':' . $request_key ), 0, 12 );
        $location_name = mb_substr( $name . ' — ' . (string) $site['label'], 0, 190 );
        $address       = '' !== (string) $site['address'] ? (string) $site['address'] : null;

        // The Clinic is CREATED held (status 'suspended', no new demand) by the
        // explicit provisioning API: it is never active — not even inside this
        // transaction — until the consolidated review and an explicit, authorized
        // activation. Any failure aborts the plan transaction (nothing survives).
        $clinic_id   = 0;
        $location_id = 0;
        try {
            $created     = $this->provisioning->provision_held( $actor_id, $organization_id, $name, $slug, $timezone, $location_name, $address, null, $run_clinic_id );
            $clinic_id   = (int) $created['clinic_id'];
            $location_id = (int) $created['location_id'];
        } catch ( InvalidArgumentException $e ) {
            throw new FacilitySetupException( 'invalid_clinic', 'مشخصات درمانگاه معتبر نیست؛ چیزی ایجاد نشد.' );
        } catch ( RuntimeException $e ) {
            $failure = $e->getMessage();
            if ( 'organization provisioning denied' === $failure ) {
                throw new FacilitySetupException( 'denied', 'ایجاد درمانگاه انجام نشد؛ دسترسی ساختمان پزشکان یا وضعیت ساختمان پزشکان معتبر نیست و تغییری ثبت نشد.' );
            }
            if ( 'held clinic readback failed' === $failure ) {
                throw self::hold_failure();
            }
            if ( 'clinic slug unavailable' !== $failure ) {
                // Any other failure (database, audit, rollback) aborts the plan
                // transaction as itself: it is never re-labelled as a refusal.
                throw $e;
            }
            // Retry after a lost response: the deterministic slug already exists.
            // Adopt it only when it belongs to this same Organization AND is still
            // held; an ACTIVE Clinic is never treated as held (nor silently suspended).
            $row = $this->db->fetchRowForUpdate(
                'SELECT id, organization_id, status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE slug = %s LIMIT 1',
                [ $slug ]
            );
            if ( null === $row || (int) $row['organization_id'] !== $organization_id ) {
                throw new FacilitySetupException( 'conflict', 'شناسهٔ این درمانگاه در دسترس نیست؛ چیزی ایجاد نشد.' );
            }
            if ( 'suspended' !== (string) $row['status'] ) {
                throw new FacilitySetupException( 'hold_failed', 'درمانگاهی با شناسهٔ همین درخواست وجود دارد و فعال است؛ به‌عنوان درمانگاه نگه‌داشته پذیرفته نشد و تغییری ثبت نشد. آن را در «ساختمان‌های پزشکان» مدیریت کنید.' );
            }
            $clinic_id   = (int) $row['id'];
            $location_id = (int) ( $this->db->fetchValue(
                'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_primary = 1 ORDER BY id LIMIT 1',
                [ $clinic_id ]
            ) ?? 0 );
        }

        // Fail closed: the plan records the Clinic as held only after a locking
        // readback proves it is suspended inside this transaction.
        $status = $this->db->fetchValue(
            'SELECT status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d AND organization_id = %d LIMIT 1 FOR UPDATE',
            [ $clinic_id, $organization_id ]
        );
        if ( 'suspended' !== (string) $status ) {
            throw self::hold_failure();
        }

        $entry = [
            'key'         => 'c' . substr( $request_key, 0, 12 ),
            'request_key' => $request_key,
            'name'        => $name,
            'slug'        => $slug,
            'site_key'    => (string) $site['key'],
            'clinic_id'   => $clinic_id,
            'location_id' => $location_id,
            'held'        => true,
            'rooms'       => [],
        ];

        return $entry;
    }

    /**
     * A Clinic whose held (suspended) status cannot be proven is never recorded:
     * the step fails as a hold failure, and nothing of it is committed.
     */
    private static function hold_failure(): FacilitySetupException {
        return new FacilitySetupException( 'hold_failed', 'درمانگاه در حالت تعلیق (بدون پذیرش نوبت تا فعال‌سازی نهایی) نگه داشته نشد؛ هیچ درمانگاهی ایجاد نشد و تغییری ثبت نشد.' );
    }

    /**
     * Step 4 authorization, without touching any target identity: the EXACT
     * manager-assignment authority (cpms_org_clinic_manager_assign, DENY > GRANT >
     * preset), Organization authority, and the Clinic's place in this
     * Organization's plan. Callers that resolve a login or email (the admin page)
     * run this BEFORE that lookup; designate_manager() runs it again first.
     *
     * @return array<string, mixed> The Clinic's plan entry.
     */
    public function authorize_manager_designation( int $actor_id, int $organization_id, string $clinic_key, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY_CLINIC_MANAGER, $run_clinic_id );
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY, $run_clinic_id );

        return $this->clinic_entry( $organization_id, $clinic_key );
    }

    /**
     * Step 4 — explicit Clinic manager designation (Organization authority).
     *
     * @return array{clinic_id:int, membership_id:int, noop:bool, audit_id:int|null}
     */
    public function designate_manager( int $actor_id, int $organization_id, string $clinic_key, int $target_user_id, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        // Authorize before identifying: nothing about the target user is evaluated
        // before this passes, so a caller without the authority cannot tell
        // existing from nonexistent users.
        $entry = $this->authorize_manager_designation( $actor_id, $organization_id, $clinic_key, $run_clinic_id );

        try {
            return $this->provisioning->designate_clinic_manager( $actor_id, $organization_id, (int) $entry['clinic_id'], $target_user_id, $run_clinic_id );
        } catch ( InvalidArgumentException $e ) {
            throw new FacilitySetupException( 'user_not_found', 'کاربر انتخاب‌شده یافت نشد؛ عضویتی ایجاد نشد.' );
        } catch ( RuntimeException $e ) {
            $failure = $e->getMessage();
            if ( 'clinic membership already exists' === $failure ) {
                throw new FacilitySetupException( 'membership_exists', 'این کاربر از قبل عضویتی (با نقش یا وضعیت دیگر) در این درمانگاه دارد؛ عضویت موجود بازنویسی نمی‌شود و باید در «کاربران و دسترسی‌ها» همان درمانگاه بررسی شود.' );
            }
            if ( 'organization clinic manager designation denied' === $failure || 'clinic not found in organization' === $failure ) {
                throw new FacilitySetupException( 'denied', 'تعیین مدیر درمانگاه مجاز نیست (اختیار ساختمان پزشکان cpms_org_clinic_manager_assign لازم است؛ DENY صریح اولویت دارد).' );
            }
            // Any other failure (database, audit, rollback) surfaces as itself: it is
            // never re-labelled as a refusal.
            throw $e;
        }
    }

    /**
     * Step 5 — consultation room / Location inside one Clinic (Clinic authority).
     *
     * @return array<string, mixed> The room entry.
     */
    public function add_room( int $actor_id, int $organization_id, string $clinic_key, string $request_key, string $name, string $site_key ): array {
        $this->assert_settings_writable();
        $this->assert_clinic_step( $actor_id, $organization_id, $clinic_key );
        $this->assert_request_key( $request_key );
        $name = trim( $name );
        if ( '' === $name || mb_strlen( $name ) > 190 ) {
            throw new FacilitySetupException( 'invalid_room', 'نام اتاق/مکان الزامی است (حداکثر ۱۹۰ نویسه).' );
        }
        // Live ownership pre-check; the authoritative checks below run against the
        // LOCKED plan inside the same transaction as the Location write (serialized
        // per Organization, all-or-nothing: no Location outside the plan).
        $this->clinic_entry( $organization_id, $clinic_key );

        $result = [];
        $this->mutate(
            $actor_id,
            $organization_id,
            function ( ?array $plan ) use ( $actor_id, $organization_id, $clinic_key, $request_key, $name, $site_key, &$result ): array {
                $plan = self::require_plan( $plan );
                foreach ( $plan['clinics'] as $index => $clinic ) {
                    if ( (string) $clinic['key'] !== $clinic_key ) {
                        continue;
                    }
                    foreach ( $clinic['rooms'] as $existing ) {
                        if ( (string) $existing['request_key'] === $request_key ) {
                            $result = $existing;

                            return $plan;
                        }
                        if ( mb_strtolower( (string) $existing['name'] ) === mb_strtolower( $name ) ) {
                            throw new FacilitySetupException( 'duplicate_room', 'اتاقی با همین نام در این درمانگاه ثبت شده است؛ اتاق تکراری ساخته نشد.' );
                        }
                    }
                    if ( count( $clinic['rooms'] ) >= self::MAX_ROOMS ) {
                        throw new FacilitySetupException( 'limit', 'حداکثر ۵۰ اتاق برای هر درمانگاه.' );
                    }
                    $room                                 = $this->create_room( $actor_id, $organization_id, (int) $clinic['clinic_id'], $request_key, $name, self::site( $plan, $site_key ) );
                    $plan['clinics'][ $index ]['rooms'][] = $room;
                    $result                               = $room;

                    return $plan;
                }

                throw new FacilitySetupException( 'not_found', 'درمانگاه انتخاب‌شده در راه‌اندازی این ساختمان پزشکان نیست.' );
            }
        );

        return $result;
    }

    /**
     * One room Location of one Clinic for one request (or adoption of that
     * request's deterministic slug in the same Clinic). Called only inside the
     * plan transaction; LocationService enforces the actor's Clinic authority.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed> The room entry.
     */
    private function create_room( int $actor_id, int $organization_id, int $clinic_id, string $request_key, string $name, array $site ): array {
        // Ownership revalidated under the Organization row lock, in Organization →
        // Clinic → Location order: the Clinic row is locked and must still belong to
        // this Organization before any Location is written.
        $clinic = $this->db->fetchRowForUpdate(
            'SELECT id, timezone FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d AND organization_id = %d LIMIT 1',
            [ $clinic_id, $organization_id ]
        );
        if ( null === $clinic ) {
            throw new FacilitySetupException( 'not_found', 'درمانگاه انتخاب‌شده دیگر به این ساختمان پزشکان تعلق ندارد؛ چیزی ایجاد نشد.' );
        }
        $timezone = (string) $clinic['timezone'];
        $slug     = 'room-' . substr( hash( 'sha256', $clinic_id . ':' . $request_key ), 0, 12 );

        $location_id = 0;
        try {
            $created     = $this->locations->createLocation(
                $actor_id,
                $clinic_id,
                [
                    'name'     => $name,
                    'slug'     => $slug,
                    'address'  => (string) $site['address'],
                    'phone'    => null,
                    'timezone' => $timezone,
                ]
            );
            $location_id = (int) $created['location_id'];
        } catch ( LocationException $e ) {
            if ( LocationException::CONFLICT !== $e->getErrorCode() ) {
                throw $this->room_refusal( $e );
            }
            $row = $this->location_rows->findBySlug( $clinic_id, $slug );
            if ( null === $row ) {
                throw new FacilitySetupException( 'conflict', 'شناسهٔ این اتاق در دسترس نیست؛ چیزی ایجاد نشد.' );
            }
            $location_id = (int) $row['id'];
        }

        $room = [
            'key'         => 'r' . substr( $request_key, 0, 12 ),
            'request_key' => $request_key,
            'name'        => $name,
            'slug'        => $slug,
            'site_key'    => (string) $site['key'],
            'location_id' => $location_id,
        ];

        return $room;
    }

    /**
     * Step 6 — clinician assignment to one Clinic and its rooms (Clinic authority).
     *
     * One WordPress user keeps ONE professional profile (u_clinician_user). The first
     * Clinic creates it (home); any further Clinic of the SAME Organization adds an
     * explicit ACTIVE membership (participation), never a second identity. Existing
     * memberships are never re-roled or re-activated here. Location assignment is
     * additive: assignments in other Clinics are preserved.
     *
     * Atomic: the whole step runs in ONE transaction under the Organization row lock
     * (lock order Organization → Clinic → membership → profile, as in the plan and
     * schedule writes). Every check that can refuse — including the state of an
     * existing membership — runs before the first write; the nested service writes
     * are savepoints of this transaction; the audit rows (CLINICIAN_CREATED for a new
     * profile, CLINICIAN_AUDIT_ACTION for a new membership or a changed Location set)
     * commit with the change. Any failure rolls everything back, so no partial
     * profile, membership or Location association survives, a retry starts clean,
     * and concurrent assignments of the same professional serialize instead of
     * overwriting each other's Locations. An identical retry is a no-op (no write,
     * no audit row).
     *
     * @param list<string> $room_keys Plan room keys; 'primary' = the Clinic's primary Location.
     * @return array{clinician_id:int, profile_created:bool, membership_created:bool, location_ids:list<int>, noop:bool}
     */
    public function assign_clinician( int $actor_id, int $organization_id, string $clinic_key, int $wp_user_id, string $full_name, array $room_keys ): array {
        $this->assert_settings_writable();
        $this->assert_clinic_step( $actor_id, $organization_id, $clinic_key );
        $entry     = $this->clinic_entry( $organization_id, $clinic_key );
        $clinic_id = (int) $entry['clinic_id'];
        $this->clinic_scope( $actor_id, $clinic_id );
        if ( $wp_user_id <= 0 || false === get_userdata( $wp_user_id ) ) {
            throw new FacilitySetupException( 'user_not_found', 'کاربر انتخاب‌شده یافت نشد.' );
        }

        // B0-PR2 — a patient account is never taken on as a clinician from this
        // staff onboarding step. The refusal reuses the neutral "not found"
        // wording so the target's patient status is not observable.
        if ( PatientAccountPolicy::is_patient_account( $wp_user_id ) ) {
            throw new FacilitySetupException( 'user_not_found', 'کاربر انتخاب‌شده یافت نشد.' );
        }
        $location_ids = $this->room_location_ids( $entry, $room_keys );
        $full_name    = trim( $full_name );
        if ( mb_strlen( $full_name ) > 190 ) {
            throw new FacilitySetupException( 'invalid_clinician', 'نام کامل پزشک حداکثر ۱۹۰ نویسه است؛ چیزی ثبت نشد.' );
        }
        // همان قاعدهٔ واحدِ نامِ خوانا (همانِ ClinicianAdminPage و نام‌های بیمار):
        // نامِ فقط-نامرئی رد می‌شود؛ نامِ خالی همچنان فقط در مسیرِ ساختِ پروفایل
        // (در ادامهٔ این متد) رد می‌شود تا رفتارِ اتصالِ پروفایلِ موجود ثابت بماند.
        // چیزی ثبت نمی‌شود.
        if ( '' !== $full_name && ! VisibleText::has_visible_content( $full_name ) ) {
            throw new FacilitySetupException(
                'invalid_clinician',
                'نام کامل پزشک نمی‌تواند فقط نویسهٔ نامرئی یا فاصله باشد؛ چیزی ثبت نشد.'
            );
        }

        return $this->db->transactional(
            function () use ( $actor_id, $organization_id, $clinic_id, $wp_user_id, $full_name, $location_ids ): array {
                return $this->assign_clinician_locked( $actor_id, $organization_id, $clinic_id, $wp_user_id, $full_name, $location_ids );
            }
        );
    }

    /**
     * Body of assign_clinician(); runs only inside its transaction.
     *
     * @param list<int> $location_ids Requested Locations of this Clinic (validated).
     * @return array{clinician_id:int, profile_created:bool, membership_created:bool, location_ids:list<int>, noop:bool}
     */
    private function assign_clinician_locked( int $actor_id, int $organization_id, int $clinic_id, int $wp_user_id, string $full_name, array $location_ids ): array {
        $organization = $this->db->fetchRowForUpdate(
            'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
            [ $organization_id ]
        );
        if ( null === $organization || 'active' !== (string) $organization['status'] ) {
            throw new FacilitySetupException( 'denied', 'برای این ساختمان پزشکان اختیار ساختمان پزشکان لازم را ندارید؛ نقش مدیر وردپرس به‌تنهایی کافی نیست.' );
        }
        $owner = $this->db->fetchRowForUpdate(
            'SELECT id, organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $clinic_id ]
        );
        if ( null === $owner || (int) $owner['organization_id'] !== $organization_id ) {
            throw new FacilitySetupException( 'not_found', 'درمانگاه انتخاب‌شده در راه‌اندازی این ساختمان پزشکان نیست.' );
        }

        // Existing membership state first — before any write. A suspended (or any
        // non-active) membership is refused, never re-activated or overwritten.
        $membership = $this->db->fetchRowForUpdate(
            'SELECT id, role_key, status FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d AND wp_user_id = %d LIMIT 1',
            [ $clinic_id, $wp_user_id ]
        );
        if ( null !== $membership && 'active' !== (string) $membership['status'] ) {
            throw new FacilitySetupException( 'membership_suspended', 'عضویت این کاربر در این درمانگاه تعلیق است؛ فعال‌سازی دوباره فقط در «کاربران و دسترسی‌ها» و به‌صورت صریح انجام می‌شود.' );
        }

        // The ONE professional profile: adopted only inside the same Organization.
        $profile = $this->db->fetchRowForUpdate(
            'SELECT id, clinic_id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d LIMIT 1',
            [ $wp_user_id ]
        );
        if ( null !== $profile ) {
            $home_org = (int) ( $this->db->fetchValue(
                'SELECT organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                [ (int) $profile['clinic_id'] ]
            ) ?? 0 );
            if ( $home_org !== $organization_id ) {
                throw new FacilitySetupException( 'cross_organization', 'پروفایل حرفه‌ای این کاربر به ساختمان پزشکان دیگری تعلق دارد؛ اشتراک میان ساختمان‌های پزشکان پشتیبانی نمی‌شود.' );
            }
        } elseif ( '' === $full_name ) {
            throw new FacilitySetupException( 'invalid_clinician', 'نام کامل پزشک برای ساخت پروفایل حرفه‌ای الزامی است.' );
        }

        // Writes start here; any failure below rolls back the whole step.
        $profile_created = false;
        if ( null === $profile ) {
            $this->clinicians->create(
                $clinic_id,
                [
                    'full_name'  => $full_name,
                    'wp_user_id' => $wp_user_id,
                    'is_active'  => 1,
                ]
            );
            // Authoritative id by the unique user link (never a stale insert id).
            $clinician_id    = (int) ( $this->db->fetchValue(
                'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id = %d LIMIT 1',
                [ $wp_user_id ]
            ) ?? 0 );
            $profile_created = true;
        } else {
            $clinician_id = (int) $profile['id'];
        }
        if ( $clinician_id <= 0 ) {
            throw new FacilitySetupException( 'failed', 'ساخت پروفایل پزشک انجام نشد؛ هیچ بخشی از این گام ثبت نشد.' );
        }

        $membership_created = false;
        $membership_id      = null !== $membership ? (int) $membership['id'] : 0;
        $role_key           = null !== $membership ? (string) $membership['role_key'] : RolesAndCapabilities::ROLE_DOCTOR;
        if ( null === $membership ) {
            try {
                $membership_id = $this->membership_service->create_membership( $clinic_id, $wp_user_id, RolesAndCapabilities::ROLE_DOCTOR, 'clinic', $actor_id );
            } catch ( MembershipException $e ) {
                throw new FacilitySetupException( 'membership_failed', 'عضویت پزشک در این درمانگاه ایجاد نشد؛ هیچ بخشی از این گام ثبت نشد.' );
            }
            $membership_created = true;
        }

        // Additive Location set, read and replaced under the same locks.
        $before         = $this->sorted_ids( $this->membership_service->clinician_location_ids( $clinician_id ) );
        $primary_before = $this->membership_service->primary_clinician_location_id( $clinician_id );
        $merged         = $this->sorted_ids( array_merge( $before, $location_ids ) );
        $primary        = ( null === $primary_before || ! in_array( $primary_before, $merged, true ) ) ? $location_ids[0] : $primary_before;
        $changed        = $merged !== $before || $primary !== $primary_before;
        if ( $changed ) {
            try {
                $this->membership_service->assign_clinician_locations( $clinician_id, $merged, $primary );
            } catch ( MembershipException $e ) {
                throw new FacilitySetupException( 'assignment_conflict', 'تخصیص مکان فقط برای درمانگاه‌هایی ممکن است که پزشک در آن‌ها عضویت فعال دارد.' );
            }
            // Readback: a silently incomplete replacement must never commit.
            $after = $this->sorted_ids( $this->membership_service->clinician_location_ids( $clinician_id ) );
            if ( $after !== $merged || $this->membership_service->primary_clinician_location_id( $clinician_id ) !== $primary ) {
                throw new FacilitySetupException( 'assignment_failed', 'تخصیص مکان‌های پزشک کامل ثبت نشد؛ هیچ بخشی از این گام ثبت نشد.' );
            }
        }

        if ( null !== $this->audit && $profile_created ) {
            $this->audit->log(
                'CLINICIAN_CREATED',
                [
                    'wp_user_id' => $actor_id,
                    'role'       => 'clinic_config',
                ],
                'clinician',
                $clinician_id,
                null,
                null,
                [
                    'wp_user_id'     => $wp_user_id,
                    'home_clinic_id' => $clinic_id,
                ],
                [
                    'op'              => 'facility_clinician_assign',
                    'organization_id' => $organization_id,
                ],
                $clinic_id
            );
        }
        if ( null !== $this->audit && ( $membership_created || $changed ) ) {
            $here = $this->clinic_location_ids( $clinic_id );
            $this->audit->log(
                self::CLINICIAN_AUDIT_ACTION,
                [
                    'wp_user_id' => $actor_id,
                    'role'       => 'clinic_config',
                ],
                'clinic_membership',
                $membership_id,
                null,
                [ 'location_ids' => array_values( array_intersect( $before, $here ) ) ],
                [
                    'wp_user_id'         => $wp_user_id,
                    'clinician_id'       => $clinician_id,
                    'role_key'           => $role_key,
                    'membership_created' => $membership_created,
                    'location_ids'       => array_values( array_intersect( $merged, $here ) ),
                ],
                [
                    'op'              => 'facility_clinician_assign',
                    'organization_id' => $organization_id,
                    'profile_created' => $profile_created,
                ],
                $clinic_id
            );
        }

        return [
            'clinician_id'       => $clinician_id,
            'profile_created'    => $profile_created,
            'membership_created' => $membership_created,
            'location_ids'       => $location_ids,
            'noop'               => ! $profile_created && ! $membership_created && ! $changed,
        ];
    }

    /**
     * @param array<int|string, mixed> $ids
     * @return list<int>
     */
    private function sorted_ids( array $ids ): array {
        $ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
        sort( $ids );

        return $ids;
    }

    /**
     * Location ids of one Clinic (audit rows of a Clinic never list another Clinic's Locations).
     *
     * @return list<int>
     */
    private function clinic_location_ids( int $clinic_id ): array {
        $rows = $this->db->fetchAll(
            'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d',
            [ $clinic_id ]
        );

        return $this->sorted_ids( array_column( $rows, 'id' ) );
    }

    /**
     * Step 6b — staff role with explicit Clinic/Location permissions (Clinic authority).
     *
     * Only the built-in staff roles (reception, finance) are assignable here. The
     * access scope is an explicit choice: the whole Clinic, or an explicit subset of
     * that Clinic's ACTIVE Locations (location-scoped membership). Optional explicit
     * DENY rows may only narrow the role preset (DENY > GRANT > preset); this step
     * never writes a GRANT, so it can never widen access beyond the preset. The
     * membership, its Location scope and its DENY rows are written in ONE
     * transaction, so a failure never leaves a Clinic-wide membership behind. An
     * existing membership is never overwritten: an identical retry is a no-op and
     * any other existing row (role, status, scope or overrides differ) is refused.
     *
     * @param list<string> $room_keys Plan room keys ('primary' = primary Location); only with $access = 'locations'.
     * @param list<string> $deny_caps Capabilities of the role preset to DENY explicitly.
     * @return array{membership_id:int, noop:bool, scope_mode:string, location_ids:list<int>, denied:list<string>}
     */
    public function assign_staff( int $actor_id, int $organization_id, string $clinic_key, int $wp_user_id, string $role_key, string $access, array $room_keys, array $deny_caps ): array {
        $this->assert_settings_writable();
        $this->assert_clinic_step( $actor_id, $organization_id, $clinic_key );
        $entry     = $this->clinic_entry( $organization_id, $clinic_key );
        $clinic_id = (int) $entry['clinic_id'];
        $this->clinic_scope( $actor_id, $clinic_id );
        if ( ! in_array( $role_key, self::STAFF_ROLES, true ) ) {
            throw new FacilitySetupException( 'invalid_role', 'نقش کارکنان باید صریحاً از نقش‌های پذیرش یا مالی انتخاب شود؛ مدیر و پزشک در گام‌های خودشان تعیین می‌شوند.' );
        }
        $user = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : false;
        if ( false === $user || in_array( 'administrator', (array) $user->roles, true ) ) {
            throw new FacilitySetupException( 'user_not_eligible', 'کاربر انتخاب‌شده یافت نشد یا برای نقش کارکنان این درمانگاه قابل انتخاب نیست؛ چیزی ثبت نشد.' );
        }

        // B0-PR2 — staff membership is never granted to a patient account; same
        // neutral wording as the eligibility refusal above (no enumeration).
        if ( PatientAccountPolicy::is_patient_account( $wp_user_id ) ) {
            throw new FacilitySetupException( 'user_not_eligible', 'کاربر انتخاب‌شده یافت نشد یا برای نقش کارکنان این درمانگاه قابل انتخاب نیست؛ چیزی ثبت نشد.' );
        }

        if ( 'clinic' === $access ) {
            if ( [] !== $room_keys ) {
                throw new FacilitySetupException( 'invalid_access', 'برای دسترسی به کل درمانگاه اتاقی انتخاب نکنید؛ برای محدودسازی، «فقط مکان‌های انتخاب‌شده» را برگزینید.' );
            }
            $location_ids = [];
        } elseif ( 'locations' === $access ) {
            $location_ids = $this->room_location_ids( $entry, $room_keys );
            sort( $location_ids );
        } else {
            throw new FacilitySetupException( 'invalid_access', 'محدودهٔ دسترسی (کل درمانگاه یا مکان‌های مشخص) باید صریحاً انتخاب شود.' );
        }

        $preset = RolesAndCapabilities::capsMap( $role_key );
        $denied = [];
        foreach ( $deny_caps as $capability ) {
            $capability = (string) $capability;
            if ( true !== ( $preset[ $capability ] ?? null ) ) {
                throw new FacilitySetupException( 'invalid_capability', 'فقط مجوزهای موجود در همان نقش را می‌توان صریحاً منع (DENY) کرد؛ چیزی ثبت نشد.' );
            }
            $denied[] = $capability;
        }
        $denied = array_values( array_unique( $denied ) );
        sort( $denied );
        $scope_mode = [] === $location_ids ? 'clinic' : 'location';

        return $this->db->transactional(
            function () use ( $actor_id, $organization_id, $clinic_id, $wp_user_id, $role_key, $scope_mode, $location_ids, $denied ): array {
                $owner = $this->db->fetchRowForUpdate(
                    'SELECT id, organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                    [ $clinic_id ]
                );
                if ( null === $owner || (int) $owner['organization_id'] !== $organization_id ) {
                    throw new FacilitySetupException( 'not_found', 'درمانگاه انتخاب‌شده در راه‌اندازی این ساختمان پزشکان نیست.' );
                }
                $existing = $this->db->fetchRowForUpdate(
                    'SELECT id, role_key, scope_mode, status FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' WHERE clinic_id = %d AND wp_user_id = %d LIMIT 1',
                    [ $clinic_id, $wp_user_id ]
                );
                if ( null !== $existing ) {
                    $membership_id = (int) $existing['id'];
                    if ( $this->staff_membership_matches( $existing, $role_key, $scope_mode, $location_ids, $denied ) ) {
                        return [
                            'membership_id' => $membership_id,
                            'noop'          => true,
                            'scope_mode'    => $scope_mode,
                            'location_ids'  => $location_ids,
                            'denied'        => $denied,
                        ];
                    }
                    throw new FacilitySetupException( 'membership_exists', 'این کاربر از قبل عضویتی (با نقش، وضعیت یا محدودهٔ دیگر) در این درمانگاه دارد؛ عضویت موجود بازنویسی نمی‌شود و باید در «کاربران و دسترسی‌ها» همان درمانگاه بررسی شود.' );
                }

                try {
                    $membership_id = $this->membership_service->create_membership( $clinic_id, $wp_user_id, $role_key, 'clinic', $actor_id );
                    if ( 'location' === $scope_mode ) {
                        $this->membership_service->set_scope_mode( $membership_id, 'location', $location_ids );
                    }
                    foreach ( $denied as $capability ) {
                        $this->membership_service->set_capability( $membership_id, $capability, 'deny' );
                    }
                } catch ( MembershipException $e ) {
                    throw new FacilitySetupException( 'membership_failed', 'عضویت کارکنان ایجاد نشد؛ هیچ بخشی از آن ثبت نشد.' );
                }

                if ( null !== $this->audit ) {
                    $this->audit->log(
                        self::STAFF_AUDIT_ACTION,
                        [
                            'wp_user_id' => $actor_id,
                            'role'       => 'clinic_config',
                        ],
                        'clinic_membership',
                        $membership_id,
                        null,
                        null,
                        [
                            'wp_user_id'   => $wp_user_id,
                            'role_key'     => $role_key,
                            'scope_mode'   => $scope_mode,
                            'location_ids' => $location_ids,
                            'denied'       => $denied,
                        ],
                        [
                            'op'              => 'facility_staff_assign',
                            'organization_id' => $organization_id,
                        ],
                        $clinic_id
                    );
                }

                return [
                    'membership_id' => $membership_id,
                    'noop'          => false,
                    'scope_mode'    => $scope_mode,
                    'location_ids'  => $location_ids,
                    'denied'        => $denied,
                ];
            }
        );
    }

    /**
     * Staff memberships of one plan Clinic (actor's own Clinic-authorized view only).
     *
     * @return list<array{wp_user_id:int, login:string, role_key:string, status:string, scope_mode:string, locations:int, denied:int, entry:bool}>
     */
    public function clinic_staff( int $actor_id, int $organization_id, string $clinic_key ): array {
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY );
        $entry     = $this->clinic_entry( $organization_id, $clinic_key );
        $clinic_id = (int) $entry['clinic_id'];
        $this->clinic_scope( $actor_id, $clinic_id );

        $rows = $this->db->fetchAll(
            'SELECT m.id, m.wp_user_id, m.role_key, m.status, m.scope_mode,'
            . ' (SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_membership_locations' ) . ' ml WHERE ml.membership_id = m.id) AS locations,'
            . ' (SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_membership_capabilities' ) . ' mc WHERE mc.membership_id = m.id AND mc.effect = %s) AS denied'
            . ' FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = %d AND m.role_key IN (%s, %s)'
            . ' ORDER BY m.id LIMIT 200',
            [ 'deny', $clinic_id, RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_ACCOUNTANT ]
        );
        $out  = [];
        foreach ( $rows as $row ) {
            $user  = get_userdata( (int) $row['wp_user_id'] );
            $out[] = [
                'wp_user_id' => (int) $row['wp_user_id'],
                'login'      => false === $user ? '' : (string) $user->user_login,
                'role_key'   => (string) $row['role_key'],
                'status'     => (string) $row['status'],
                'scope_mode' => (string) $row['scope_mode'],
                'locations'  => (int) $row['locations'],
                'denied'     => (int) $row['denied'],
                'entry'      => $this->has_cpms_entry( (int) $row['wp_user_id'], (string) $row['role_key'], $clinic_id ),
            ];
        }

        return $out;
    }

    /**
     * Step 7 — one weekly schedule row for a clinician at one room of one Clinic.
     *
     * The Clinic scope is established for THIS actor (active membership + CONFIG)
     * and the existing ScheduleService enforces clinician participation, Location
     * ownership/activity and shift conflicts. An identical existing row is a no-op.
     *
     * @param array<string, mixed> $input {day_of_week, start_time, end_time, appointment_duration_min, slot_capacity}
     * @return array{schedule_id:int, noop:bool}
     */
    public function add_weekly_schedule( int $actor_id, int $organization_id, string $clinic_key, int $clinician_id, string $room_key, array $input ): array {
        $this->assert_settings_writable();
        $this->assert_clinic_step( $actor_id, $organization_id, $clinic_key );
        $entry       = $this->clinic_entry( $organization_id, $clinic_key );
        $clinic_id   = (int) $entry['clinic_id'];
        $scope       = $this->clinic_scope( $actor_id, $clinic_id );
        $location_id = $this->room_location_ids( $entry, [ $room_key ] )[0];
        $day         = (int) ( $input['day_of_week'] ?? -1 );
        $start       = substr( trim( (string) ( $input['start_time'] ?? '' ) ), 0, 5 );
        $end         = substr( trim( (string) ( $input['end_time'] ?? '' ) ), 0, 5 );

        if ( 1 !== preg_match( '/^\d{2}:\d{2}$/', $start ) || 1 !== preg_match( '/^\d{2}:\d{2}$/', $end ) ) {
            throw new FacilitySetupException( 'invalid_schedule', 'ساعت شروع و پایان باید به‌صورت HH:MM باشد.' );
        }
        $existing = $this->db->fetchValue(
            'SELECT id FROM ' . $this->db->table( 'cpms_schedule' )
            . ' WHERE clinician_id = %d AND clinic_id = %d AND location_id = %d AND day_of_week = %d AND start_time = %s AND end_time = %s LIMIT 1',
            [ $clinician_id, $clinic_id, $location_id, $day, $start . ':00', $end . ':00' ]
        );
        if ( null !== $existing ) {
            return [
                'schedule_id' => (int) $existing,
                'noop'        => true,
            ];
        }

        $view     = [];
        $previous = ScopeContext::tryGet();
        ScopeContext::set( $scope );
        try {
            $view = $this->schedules->create(
                $actor_id,
                [
                    'clinician_id'             => $clinician_id,
                    'location_id'              => $location_id,
                    'day_of_week'              => $day,
                    'start_time'               => $start,
                    'end_time'                 => $end,
                    'appointment_duration_min' => (int) ( $input['appointment_duration_min'] ?? 20 ),
                    'slot_capacity'            => (int) ( $input['slot_capacity'] ?? 1 ),
                    'is_active'                => 1,
                ]
            );
        } catch ( Throwable $e ) {
            throw new FacilitySetupException( 'invalid_schedule', 'برنامهٔ هفتگی ثبت نشد: ' . $e->getMessage() );
        } finally {
            if ( null !== $previous ) {
                ScopeContext::set( $previous );
            } else {
                ScopeContext::clear();
            }
        }

        return [
            'schedule_id' => (int) ( $view['id'] ?? 0 ),
            'noop'        => false,
        ];
    }

    /**
     * Step 8 — booking policy and capacity of one Clinic (Clinic authority).
     *
     * Same keys and bounds as the Classic wizard booking step; the per-Clinic
     * wizard progress records the booking step as completed for that Clinic only.
     *
     * @param array<string, mixed> $input {duration, capacity, lead, future, cancel}
     * @return array<string, int>
     */
    public function save_booking_policy( int $actor_id, int $organization_id, string $clinic_key, array $input ): array {
        $this->assert_settings_writable();
        $clinic_id = $this->assert_clinic_step( $actor_id, $organization_id, $clinic_key );

        return $this->apply_booking_policy( $actor_id, $clinic_id, $input );
    }

    /**
     * Booking policy addressed by Clinic id — the path the designated Clinic
     * Manager's own portal uses (no Organization capability, no plan key typed).
     * Authority is the actor's ACTIVE membership + CONFIG in that Clinic.
     *
     * @param array<string,mixed> $input
     * @return array<string,int>
     */
    public function save_booking_policy_for_clinic( int $actor_id, int $clinic_id, array $input ): array {
        $this->assert_settings_writable();
        if ( $clinic_id <= 0 ) {
            throw new FacilitySetupException( 'not_found', 'درمانگاه باید صریحاً انتخاب شود.' );
        }
        $this->clinic_scope( $actor_id, $clinic_id );

        return $this->apply_booking_policy( $actor_id, $clinic_id, $input );
    }

    /**
     * Shared booking-policy write (validation + settings + setup progress).
     *
     * @param array<string,mixed> $input
     * @return array<string,int>
     */
    private function apply_booking_policy( int $actor_id, int $clinic_id, array $input ): array {
        foreach ( [ 'duration', 'capacity', 'lead', 'future', 'cancel' ] as $required ) {
            if ( ! isset( $input[ $required ] ) || ! is_scalar( $input[ $required ] ) || '' === trim( (string) $input[ $required ] ) ) {
                throw new FacilitySetupException( 'invalid_booking', 'تمام گزینه‌های سیاست رزرو الزامی هستند.' );
            }
        }
        $policy = [
            'booking.duration_default_min'  => max( 5, min( 240, (int) $input['duration'] ) ),
            'booking.slot_capacity_default' => max( 1, min( 20, (int) $input['capacity'] ) ),
            'booking.min_lead_hours'        => max( 1, min( 72, (int) $input['lead'] ) ),
            'booking.max_future_days'       => max( 1, min( 365, (int) $input['future'] ) ),
            'booking.cancel_deadline_hours' => max( 0, min( 168, (int) $input['cancel'] ) ),
        ];
        // مهلت جابه‌جایی نوبت اختیاری است: فقط وقتی فرستاده شود نوشته می‌شود،
        // تا مسیر فعلی ویزارد دقیقاً همان کلیدهای قبلی را بنویسد. صفحهٔ
        // «تنظیمات ← نوبت‌دهی» (ClinicSettingsService) نویسندهٔ اصلی این کلید است.
        if ( isset( $input['reschedule'] ) && is_scalar( $input['reschedule'] ) && '' !== trim( (string) $input['reschedule'] ) ) {
            $policy['booking.reschedule_deadline_hours'] = max( 0, min( 168, (int) $input['reschedule'] ) );
        }

        $settings = $this->settings->forClinic( $clinic_id );
        // The completed-steps merge is read-modify-write: compute it from a
        // verified snapshot, then commit policy + progress as ONE atomic
        // transition (previously six sequential writes could partially
        // commit a policy without its progress marker, or vice versa).
        $settings->require_verified_snapshot();
        $writes    = $policy;
        $completed = array_filter( array_map( 'trim', explode( ',', (string) ( $settings->get( 'setup.completed_steps', '' ) ?? '' ) ) ) );
        if ( ! in_array( 'booking', $completed, true ) ) {
            $completed[]                     = 'booking';
            $writes['setup.completed_steps'] = implode( ',', $completed );
        }
        $settings->set_many( $writes, $actor_id );

        return $policy;
    }

    /**
     * Readiness of ONE Clinic from its own manager's point of view.
     *
     * The designated Clinic Manager holds no Organization capability, so the
     * Organization-wide review() is not available to them. This reports the same
     * live-row facts for their Clinic only (active Locations, clinicians with an
     * active weekly schedule, booking policy) and is authorized by their own
     * ACTIVE membership + CONFIG in that Clinic. It never discloses another
     * Clinic and never reports completion from typed-in numbers.
     *
     * @return array{clinic_id:int, organization_id:int, name:string, status:string, hospital:bool, flow:string, requires_booking:bool, summary:array<string,mixed>, blocking:list<string>, ready:bool}
     */
    public function clinic_readiness( int $actor_id, int $clinic_id ): array {
        if ( $clinic_id <= 0 ) {
            throw new FacilitySetupException( 'not_found', 'درمانگاه باید صریحاً انتخاب شود.' );
        }
        $this->clinic_scope( $actor_id, $clinic_id );
        $row = $this->db->fetchRow(
            'SELECT id, organization_id, name, COALESCE(status, %s) AS status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ 'active', $clinic_id ]
        );
        if ( null === $row ) {
            throw new FacilitySetupException( 'not_found', 'درمانگاه یافت نشد.' );
        }
        $organization_id = (int) $row['organization_id'];
        $plan            = $this->read_plan( $organization_id );
        $flow            = is_array( $plan ) ? (string) ( $plan['flow'] ?? '' ) : '';
        $rules           = FacilityTypeCatalog::plan_rules( $flow );
        $hospital        = 'hospital_network' === $flow;

        $summary  = $this->clinic_summary( $clinic_id );
        $blocking = [];
        if ( $summary['active_locations'] < 1 ) {
            $blocking[] = 'هیچ مکان فعالی ندارد؛ دست‌کم یک مکان/اتاق ویزیت ثبت کنید.';
        }
        if ( $rules['min_scheduled_clinicians'] > 0 && $summary['scheduled_clinicians'] < $rules['min_scheduled_clinicians'] ) {
            $blocking[] = 'دست‌کم ' . self::persian_number( $rules['min_scheduled_clinicians'] ) . ' پزشک با برنامهٔ هفتگی لازم است.';
        }
        if ( $rules['require_booking_policy'] && ! $summary['booking_policy'] ) {
            $blocking[] = 'سیاست رزرو و ظرفیت ثبت نشده است.';
        }

        return [
            'clinic_id'        => $clinic_id,
            'organization_id'  => $organization_id,
            'name'             => (string) $row['name'],
            'status'           => (string) $row['status'],
            'hospital'         => $hospital,
            'flow'             => $flow,
            'requires_booking' => (bool) $rules['require_booking_policy'],
            'summary'          => $summary,
            'blocking'         => $blocking,
            'ready'            => [] === $blocking,
        ];
    }

    /**
     * Step 9a — consolidated review computed from live rows (never from counts typed in).
     *
     * @return array{plan: array<string, mixed>, clinics: list<array<string, mixed>>, blocking: list<string>, ready: bool}
     */
    public function review( int $actor_id, int $organization_id, ?int $run_clinic_id = null ): array {
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY, $run_clinic_id );
        $plan = self::require_plan( $this->read_plan( $organization_id ) );
        // Type-adaptive required steps (FacilityTypeCatalog::plan_rules): the
        // hospital outpatient acknowledgment and the per-Clinic operational
        // prerequisites are required exactly when the selected flow says so.
        $rules    = FacilityTypeCatalog::plan_rules( (string) $plan['flow'] );
        $blocking = [];
        if ( $rules['outpatient_ack'] && (int) $plan['outpatient_ack_by'] <= 0 ) {
            $blocking[] = 'تأیید صریح محدودهٔ فقط سرپایی ثبت نشده است.';
        }
        if ( [] === $plan['sites'] ) {
            $blocking[] = 'هیچ ساختمان/سایتی ثبت نشده است.';
        }
        if ( [] === $plan['clinics'] ) {
            $blocking[] = 'هیچ درمانگاهی ایجاد نشده است.';
        }

        $clinics = [];
        foreach ( $plan['clinics'] as $entry ) {
            $clinic_id = (int) $entry['clinic_id'];
            $row       = $this->db->fetchRow(
                'SELECT id, organization_id, name, COALESCE(status, %s) AS status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
                [ 'active', $clinic_id ]
            );
            if ( null === $row || (int) $row['organization_id'] !== $organization_id ) {
                $blocking[] = 'یکی از درمانگاه‌های این راه‌اندازی دیگر به این ساختمان پزشکان تعلق ندارد.';
                continue;
            }
            $summary   = $this->clinic_summary( $clinic_id );
            $label     = (string) $row['name'];
            $clinics[] = $summary + [
                'key'           => (string) $entry['key'],
                'clinic_id'     => $clinic_id,
                'name'          => $label,
                'status'        => (string) $row['status'],
                'site_key'      => (string) $entry['site_key'],
                'rooms'         => $entry['rooms'],
                'location_id'   => (int) $entry['location_id'],
                'can_configure' => $this->authz->can( $actor_id, $clinic_id, RolesAndCapabilities::CONFIG ),
            ];
            if ( $summary['managers'] < 1 ) {
                $blocking[] = '«' . $label . '»: مدیر درمانگاه به‌صورت صریح تعیین نشده است.';
            }
            if ( $summary['active_locations'] < 1 ) {
                $blocking[] = '«' . $label . '»: هیچ مکان فعالی ندارد.';
            }
            if ( $rules['min_scheduled_clinicians'] > 0 && $summary['scheduled_clinicians'] < $rules['min_scheduled_clinicians'] ) {
                $blocking[] = '«' . $label . '»: دست‌کم ' . self::persian_number( $rules['min_scheduled_clinicians'] ) . ' پزشک با برنامهٔ هفتگی لازم است.';
            }
            if ( $rules['require_booking_policy'] && ! $summary['booking_policy'] ) {
                $blocking[] = '«' . $label . '»: سیاست رزرو و ظرفیت ثبت نشده است.';
            }
        }

        return [
            'plan'     => $plan,
            'clinics'  => $clinics,
            'blocking' => $blocking,
            'ready'    => [] === $blocking,
        ];
    }

    /**
     * Step 9b — explicit activation: re-activates every held Clinic of the plan.
     *
     * The review, every Clinic lifecycle write (including its audit row), and the
     * final plan marker are one transaction under the Organization lock. A failure
     * at Clinic N therefore rolls Clinics 1..N-1 back to suspended and leaves the
     * plan unactivated; concurrent setup mutations cannot enter between review and
     * activation. Nested provisioning/mutate transactions are savepoints.
     *
     * @return array{activated: list<int>, plan: array<string, mixed>}
     */
    public function activate( int $actor_id, int $organization_id, bool $confirmed, ?int $run_clinic_id = null ): array {
        $this->assert_settings_writable();
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY_LIFECYCLE, $run_clinic_id );
        if ( ! $confirmed ) {
            throw new FacilitySetupException( 'confirm_required', 'برای فعال‌سازی، بازبینی را صریحاً تأیید کنید.' );
        }

        return $this->db->transactional(
            function () use ( $actor_id, $organization_id, $run_clinic_id ): array {
                // Serialize the review-to-activation boundary with every facility
                // mutation before reading the plan or any readiness evidence.
                $organization = $this->db->fetchRowForUpdate(
                    'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                    [ $organization_id ]
                );
                if ( null === $organization || 'active' !== (string) $organization['status'] ) {
                    throw new FacilitySetupException( 'denied', 'ساختمان پزشکان فعال نیست؛ فعال‌سازی انجام نشد.' );
                }

                $review = $this->review( $actor_id, $organization_id, $run_clinic_id );
                if ( ! $review['ready'] ) {
                    throw new FacilitySetupException( 'not_ready', 'فعال‌سازی انجام نشد: ' . implode( ' ', $review['blocking'] ) );
                }

                $activated = [];
                foreach ( $review['clinics'] as $clinic ) {
                    try {
                        $this->provisioning->set_clinic_status( $actor_id, $organization_id, (int) $clinic['clinic_id'], true, $run_clinic_id );
                    } catch ( RuntimeException $e ) {
                        if ( 'organization clinic lifecycle denied' === $e->getMessage() ) {
                            throw new FacilitySetupException( 'denied', 'فعال‌سازی درمانگاه مجاز نیست (اختیار ساختمان پزشکان چرخهٔ عمر لازم است).' );
                        }
                        if ( 'clinic not found in organization' === $e->getMessage() ) {
                            throw new FacilitySetupException( 'not_found', 'یکی از درمانگاه‌های راه‌اندازی دیگر به این ساختمان پزشکان تعلق ندارد؛ هیچ درمانگاهی فعال نشد.' );
                        }
                        // Database, audit, readback and transaction failures are
                        // operational failures, not authorization refusals.
                        throw $e;
                    }
                    $activated[] = (int) $clinic['clinic_id'];
                }

                $plan = $this->mutate(
                    $actor_id,
                    $organization_id,
                    static function ( ?array $plan ) use ( $actor_id ): array {
                        $plan                 = self::require_plan( $plan );
                        $plan['activated_at'] = gmdate( 'Y-m-d H:i:s' );
                        $plan['activated_by'] = $actor_id;

                        return $plan;
                    }
                );

                return [
                    'activated' => $activated,
                    'plan'      => $plan,
                ];
            }
        );
    }

    /**
     * Clinicians participating in one plan Clinic (home or ACTIVE membership), for
     * the actor's own Clinic-authorized view only.
     *
     * @return list<array{id:int, full_name:string, schedule_rows:int}>
     */
    public function clinic_clinicians( int $actor_id, int $organization_id, string $clinic_key ): array {
        $this->assert_organization( $actor_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY );
        $entry     = $this->clinic_entry( $organization_id, $clinic_key );
        $clinic_id = (int) $entry['clinic_id'];
        $this->clinic_scope( $actor_id, $clinic_id );

        $rows = $this->db->fetchAll(
            'SELECT c.id, c.full_name,'
            . ' (SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_schedule' ) . ' s WHERE s.clinician_id = c.id AND s.clinic_id = %d AND s.is_active = 1) AS schedule_rows'
            . ' FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' LEFT JOIN ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m ON m.wp_user_id = c.wp_user_id AND m.clinic_id = %d AND m.status = %s'
            . ' WHERE c.is_active = 1 AND ( c.clinic_id = %d OR m.id IS NOT NULL )'
            . ' ORDER BY c.full_name, c.id LIMIT 200',
            [ $clinic_id, $clinic_id, 'active', $clinic_id ]
        );
        $out  = [];
        foreach ( $rows as $row ) {
            $out[] = [
                'id'            => (int) $row['id'],
                'full_name'     => (string) $row['full_name'],
                'schedule_rows' => (int) $row['schedule_rows'],
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Persian-digit rendering of a small positive integer for user-facing
     * readiness text (bounded inputs only; never used for data).
     */
    private static function persian_number( int $value ): string {
        return strtr( (string) $value, [ '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹' ] );
    }

    /**
     * Live, non-PHI readiness facts of one Clinic.
     *
     * @return array{managers:int, active_locations:int, scheduled_clinicians:int, schedule_rows:int, staff:int, staff_location_scope:int, booking_policy:bool, entry_missing:int, managers_no_entry:int}
     */
    private function clinic_summary( int $clinic_id ): array {
        $memberships = $this->db->table( 'cpms_clinic_memberships' );
        $managers    = (int) ( $this->db->fetchValue(
            'SELECT COUNT(*) FROM ' . $memberships . ' WHERE clinic_id = %d AND status = %s AND role_key = %s',
            [ $clinic_id, 'active', OrganizationClinicProvisioningService::CLINIC_MANAGER_ROLE_KEY ]
        ) ?? 0 );
        $staff       = (int) ( $this->db->fetchValue(
            'SELECT COUNT(*) FROM ' . $memberships . ' WHERE clinic_id = %d AND status = %s AND role_key NOT IN (%s, %s)',
            [ $clinic_id, 'active', OrganizationClinicProvisioningService::CLINIC_MANAGER_ROLE_KEY, RolesAndCapabilities::ROLE_DOCTOR ]
        ) ?? 0 );
        $scoped      = (int) ( $this->db->fetchValue(
            'SELECT COUNT(*) FROM ' . $memberships . ' WHERE clinic_id = %d AND status = %s AND scope_mode = %s AND role_key NOT IN (%s, %s)',
            [ $clinic_id, 'active', 'location', OrganizationClinicProvisioningService::CLINIC_MANAGER_ROLE_KEY, RolesAndCapabilities::ROLE_DOCTOR ]
        ) ?? 0 );
        $locations   = (int) ( $this->db->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE clinic_id = %d AND is_active = 1',
            [ $clinic_id ]
        ) ?? 0 );
        $scheduled   = (int) ( $this->db->fetchValue(
            'SELECT COUNT(DISTINCT clinician_id) FROM ' . $this->db->table( 'cpms_schedule' ) . ' WHERE clinic_id = %d AND is_active = 1',
            [ $clinic_id ]
        ) ?? 0 );
        $rows        = (int) ( $this->db->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_schedule' ) . ' WHERE clinic_id = %d AND is_active = 1',
            [ $clinic_id ]
        ) ?? 0 );
        $booking     = null !== $this->db->fetchValue(
            'SELECT id FROM ' . $this->db->table( 'cpms_settings' ) . ' WHERE clinic_id = %d AND `key` = %s LIMIT 1',
            [ $clinic_id, 'booking.duration_default_min' ]
        );

        // CPMS frontend entry readiness (ACTIVE membership + scoped capability),
        // reported per Clinic as counts only; no WordPress role is consulted.
        $entry_missing    = 0;
        $managers_missing = 0;
        $members          = $this->db->fetchAll(
            'SELECT wp_user_id, role_key FROM ' . $memberships . ' WHERE clinic_id = %d AND status = %s AND role_key IN (%s, %s, %s, %s)',
            array_merge( [ $clinic_id, 'active' ], array_keys( self::ENTRY_CAPABILITIES ) )
        );
        foreach ( $members as $member ) {
            if ( $this->has_cpms_entry( (int) $member['wp_user_id'], (string) $member['role_key'], $clinic_id ) ) {
                continue;
            }
            ++$entry_missing;
            if ( RolesAndCapabilities::ROLE_MANAGER === (string) $member['role_key'] ) {
                ++$managers_missing;
            }
        }

        return [
            'managers'             => $managers,
            'active_locations'     => $locations,
            'scheduled_clinicians' => $scheduled,
            'schedule_rows'        => $rows,
            'staff'                => $staff,
            'staff_location_scope' => $scoped,
            'booking_policy'       => $booking,
            'entry_missing'        => $entry_missing,
            'managers_no_entry'    => $managers_missing,
        ];
    }

    /**
     * Organization authority for one capability (DENY > GRANT > preset) + active Organization.
     */
    private function assert_organization( int $actor_id, int $organization_id, string $permission, ?int $run_clinic_id = null ): void {
        if ( $actor_id <= 0 || $organization_id <= 0 ) {
            throw new FacilitySetupException( 'denied', 'ساختمان پزشکان باید صریحاً انتخاب شود.' );
        }
        $status = $this->db->fetchValue(
            'SELECT status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
            [ $organization_id ]
        );
        if ( 'active' !== (string) $status || ! $this->provisioning->can( $actor_id, $organization_id, $permission, $run_clinic_id ) ) {
            throw new FacilitySetupException( 'denied', 'برای این ساختمان پزشکان اختیار ساختمان پزشکان لازم را ندارید؛ نقش مدیر وردپرس به‌تنهایی کافی نیست.' );
        }
    }

    /**
     * Trusted Clinic scope for the actor: ACTIVE membership + CONFIG in that Clinic.
     */
    private function clinic_scope( int $actor_id, int $clinic_id ): ClinicScope {
        try {
            $scope = ( new TrustedClinicEstablisher( $this->db, $this->membership_rows ) )->establish( $actor_id, $clinic_id );
            $this->authz->authorize( $actor_id, $clinic_id, RolesAndCapabilities::CONFIG );
        } catch ( ScopeRequiredException | AuthorizationException $e ) {
            throw new FacilitySetupException( 'clinic_denied', 'این بخش فقط با عضویت فعال و مجوز پیکربندی در همین درمانگاه انجام می‌شود (مثلاً مدیر تعیین‌شدهٔ همان درمانگاه). اختیار ساختمان پزشکان به‌تنهایی دسترسی درمانگاه نمی‌دهد.' );
        }

        return $scope;
    }

    /**
     * Clinic-level wizard step: authority comes from the actor's OWN membership in
     * that plan Clinic (ACTIVE + CONFIG), never from Organization authority.
     *
     * "Do not grant Organization Managers implicit Clinic rights": an Organization
     * Manager who is not a member of the Clinic is refused here by clinic_scope(),
     * exactly as before. A designated Subscriber Clinic Manager — who holds no
     * Organization capability at all — may now complete their own Clinic.
     *
     * The Clinic↔Organization ownership is re-read from the database inside
     * clinic_entry(); nothing is taken from the browser beyond the selector.
     */
    private function assert_clinic_step( int $actor_id, int $organization_id, string $clinic_key ): int {
        if ( $actor_id <= 0 || $organization_id <= 0 ) {
            throw new FacilitySetupException( 'denied', 'ساختمان پزشکان باید صریحاً انتخاب شود.' );
        }
        // Organization LIFECYCLE still applies (a suspended Organization can host no
        // new configuration), but Organization AUTHORITY is neither required nor
        // implied. Order: organization status → plan Clinic ownership → the actor's
        // own Clinic membership + CONFIG.
        $status = $this->db->fetchValue(
            'SELECT status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
            [ $organization_id ]
        );
        if ( 'active' !== (string) $status ) {
            throw new FacilitySetupException( 'denied', 'ساختمان پزشکان فعال نیست؛ تغییری ثبت نشد.' );
        }
        $entry     = $this->clinic_entry( $organization_id, $clinic_key );
        $clinic_id = (int) $entry['clinic_id'];
        $this->clinic_scope( $actor_id, $clinic_id );

        return $clinic_id;
    }

    /**
     * Whether an existing membership row is exactly the requested staff state
     * (identical retry). Anything else is a different membership and is refused.
     *
     * @param array<string, mixed> $existing
     * @param list<int>            $location_ids
     * @param list<string>         $denied
     */
    private function staff_membership_matches( array $existing, string $role_key, string $scope_mode, array $location_ids, array $denied ): bool {
        if ( 'active' !== (string) $existing['status'] || (string) $existing['role_key'] !== $role_key || (string) $existing['scope_mode'] !== $scope_mode ) {
            return false;
        }
        $membership_id = (int) $existing['id'];
        $current       = array_map( 'intval', $this->membership_service->membership_location_ids( $membership_id ) );
        sort( $current );
        if ( $current !== $location_ids ) {
            return false;
        }
        $overrides = [];
        foreach ( $this->membership_service->capabilities_for( $membership_id ) as $row ) {
            if ( 'deny' !== (string) $row['effect'] ) {
                return false;
            }
            $overrides[] = (string) $row['capability'];
        }
        sort( $overrides );

        return $overrides === $denied;
    }

    private function room_refusal( LocationException $e ): FacilitySetupException {
        if ( in_array( $e->getErrorCode(), [ LocationException::PERMISSION_DENIED, LocationException::AUTH_REQUIRED, LocationException::SCOPE_REQUIRED ], true ) ) {
            return new FacilitySetupException( 'clinic_denied', 'ساخت اتاق/مکان فقط با عضویت فعال و مجوز پیکربندی در همین درمانگاه ممکن است؛ اختیار ساختمان پزشکان به‌تنهایی کافی نیست.' );
        }
        if ( LocationException::VALIDATION === $e->getErrorCode() ) {
            return new FacilitySetupException( 'invalid_room', 'مشخصات اتاق/مکان معتبر نیست؛ چیزی ایجاد نشد.' );
        }

        return new FacilitySetupException( 'failed', 'ساخت اتاق/مکان انجام نشد؛ چیزی ثبت نشد.' );
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string>         $room_keys
     * @return list<int>
     */
    private function room_location_ids( array $entry, array $room_keys ): array {
        $clinic_id = (int) $entry['clinic_id'];
        $map       = [ 'primary' => (int) $entry['location_id'] ];
        foreach ( $entry['rooms'] as $room ) {
            $map[ (string) $room['key'] ] = (int) $room['location_id'];
        }
        $ids = [];
        foreach ( $room_keys as $room_key ) {
            $room_key = (string) $room_key;
            if ( ! isset( $map[ $room_key ] ) ) {
                throw new FacilitySetupException( 'invalid_room', 'اتاق/مکان انتخاب‌شده متعلق به این درمانگاه نیست.' );
            }
            $location_id = $map[ $room_key ];
            if ( null === $this->location_rows->findActiveForClinic( $clinic_id, $location_id ) ) {
                throw new FacilitySetupException( 'inactive_location', 'اتاق/مکان انتخاب‌شده فعال نیست یا به این درمانگاه تعلق ندارد.' );
            }
            $ids[] = $location_id;
        }
        $ids = array_values( array_unique( $ids ) );
        if ( [] === $ids ) {
            throw new FacilitySetupException( 'invalid_room', 'دست‌کم یک اتاق/مکان باید صریحاً انتخاب شود.' );
        }

        return $ids;
    }

    /**
     * CPMS-20261224-160 — resolve a plan Clinic key to its Clinic id with
     * no actor authority involved. Resolution grants nothing: callers
     * still pass through the step authority inline (assert_clinic_step)
     * before a write lands. A missing plan, an unknown key or a Clinic
     * row owned by a different Organization resolves to null, so a caller
     * can fail closed on the result.
     */
    public function clinic_id_for_key( int $organization_id, string $clinic_key ): ?int {
        if ( $organization_id <= 0 || '' === $clinic_key ) {
            return null;
        }
        try {
            $entry = $this->clinic_entry( $organization_id, $clinic_key );
        } catch ( \Throwable $e ) {
            return null;
        }

        return (int) $entry['clinic_id'];
    }

    /**
     * Plan entry of a Clinic, re-verified against the live Clinic row.
     *
     * @return array<string, mixed>
     */
    private function clinic_entry( int $organization_id, string $clinic_key ): array {
        $plan  = self::require_plan( $this->read_plan( $organization_id ) );
        $entry = self::find_clinic_entry( $plan, $clinic_key );
        if ( null === $entry ) {
            throw new FacilitySetupException( 'not_found', 'درمانگاه انتخاب‌شده در راه‌اندازی این ساختمان پزشکان نیست.' );
        }
        $owner = $this->db->fetchValue(
            'SELECT organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ (int) $entry['clinic_id'] ]
        );
        if ( (int) $owner !== $organization_id ) {
            throw new FacilitySetupException( 'not_found', 'درمانگاه انتخاب‌شده در راه‌اندازی این ساختمان پزشکان نیست.' );
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>|null
     */
    private static function find_clinic_entry( array $plan, string $clinic_key ): ?array {
        if ( '' === $clinic_key ) {
            return null;
        }
        foreach ( $plan['clinics'] as $entry ) {
            if ( (string) $entry['key'] === $clinic_key ) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>|null
     */
    private static function clinic_entry_by_request( array $plan, string $request_key ): ?array {
        foreach ( $plan['clinics'] as $entry ) {
            if ( (string) $entry['request_key'] === $request_key ) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $plan
     */
    private static function assert_unique_clinic_name( array $plan, string $name ): void {
        foreach ( $plan['clinics'] as $entry ) {
            if ( mb_strtolower( (string) $entry['name'] ) === mb_strtolower( $name ) ) {
                throw new FacilitySetupException( 'duplicate_clinic', 'درمانگاهی با همین نام در این راه‌اندازی ایجاد شده است؛ درمانگاه تکراری ساخته نشد.' );
            }
        }
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private static function site( array $plan, string $site_key ): array {
        foreach ( $plan['sites'] as $site ) {
            if ( (string) $site['key'] === $site_key && '' !== $site_key ) {
                return $site;
            }
        }
        throw new FacilitySetupException( 'invalid_site', 'ساختمان/سایت باید صریحاً از فهرست همین راه‌اندازی انتخاب شود.' );
    }

    /**
     * @param array<string, mixed>|null $plan
     * @return array<string, mixed>
     */
    private static function require_plan( ?array $plan ): array {
        if ( null === $plan ) {
            throw new FacilitySetupException( 'no_plan', 'ابتدا نوع مرکز و هویت ساختمان پزشکان را در گام نخست ثبت کنید.' );
        }

        return $plan;
    }

    private function assert_request_key( string $request_key ): void {
        if ( 1 !== preg_match( self::REQUEST_KEY_PATTERN, $request_key ) ) {
            throw new FacilitySetupException( 'invalid_request', 'درخواست نامعتبر است؛ فرم را دوباره باز کنید.' );
        }
    }

    public function is_medical_building( int $organization_id ): bool {
        return 'medical_building' === ( $this->read_plan( $organization_id )['flow'] ?? '' );
    }

    /**
     * The plan as stored in the database — never from the WordPress object cache,
     * which is neither transactional nor invalidated by a rollback. Inside mutate()
     * the read is a locking read taken after the Organization row lock, so it
     * returns the latest committed plan regardless of the transaction snapshot.
     *
     * @return array<string, mixed>|null
     */
    private function read_plan( int $organization_id, bool $for_update = false ): ?array {
        $value = $this->stored_plan( $organization_id, $for_update );
        if ( ! is_array( $value ) || (int) ( $value['organization_id'] ?? 0 ) !== $organization_id ) {
            return null;
        }
        $value['sites']   = is_array( $value['sites'] ?? null ) ? array_values( $value['sites'] ) : [];
        $value['clinics'] = is_array( $value['clinics'] ?? null ) ? array_values( $value['clinics'] ) : [];
        foreach ( $value['clinics'] as $index => $clinic ) {
            $value['clinics'][ $index ]['rooms'] = is_array( $clinic['rooms'] ?? null ) ? array_values( $clinic['rooms'] ) : [];
        }

        return $value;
    }

    /**
     * Serialized plan write under the Organization row lock.
     *
     * @param callable(array<string, mixed>|null): array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function mutate( int $actor_id, int $organization_id, callable $change ): array {
        $this->assert_transactional_plan_storage();
        $option = self::OPTION_PREFIX . $organization_id;
        try {
            return $this->db->transactional(
                function () use ( $actor_id, $organization_id, $change, $option ): array {
                    // Lock order: Organization row first (as every Organization →
                    // Clinic → Location write), then the plan row; the complete
                    // read → validate → create → record sequence runs under it.
                    $organization = $this->db->fetchRowForUpdate(
                        'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
                        [ $organization_id ]
                    );
                    if ( null === $organization || 'active' !== (string) $organization['status'] ) {
                        throw new FacilitySetupException( 'denied', 'ساختمان پزشکان فعال نیست؛ تغییری ثبت نشد.' );
                    }
                    $before             = $this->read_plan( $organization_id, true );
                    $plan               = $change( $before );
                    $plan['updated_at'] = gmdate( 'Y-m-d H:i:s' );
                    $plan['updated_by'] = $actor_id;
                    self::forget_cached_plan( $option );
                    update_option( $option, $plan, false );
                    // Verified write: a silently skipped or partial plan write must
                    // never commit the entities created above outside the plan.
                    if ( $this->stored_plan( $organization_id, true ) !== $plan ) {
                        throw new FacilitySetupException( 'plan_write_failed', 'ثبت راه‌اندازی تأیید نشد؛ هیچ تغییری ذخیره نشد. دوباره تلاش کنید.' );
                    }
                    $this->audit_plan_change( $actor_id, $organization_id, $before, $plan );

                    return $plan;
                }
            );
        } finally {
            // The object cache is not transactional: after a commit OR a rollback the
            // next reader must reload the plan from the database.
            self::forget_cached_plan( $option );
        }
    }

    /**
     * Raw stored plan value (unserialized) straight from the options table.
     *
     * @return mixed
     */
    private function stored_plan( int $organization_id, bool $for_update ) {
        $wpdb = $this->db->wpdb();
        $sql  = 'SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s LIMIT 1';
        $raw  = $for_update
            ? $this->db->fetchValue( $sql . ' FOR UPDATE', [ self::OPTION_PREFIX . $organization_id ] )
            : $this->db->fetchValue( $sql, [ self::OPTION_PREFIX . $organization_id ] );

        return null === $raw ? null : maybe_unserialize( (string) $raw );
    }

    private static function forget_cached_plan( string $option ): void {
        wp_cache_delete( $option, 'options' );
        $not_options = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $not_options ) && isset( $not_options[ $option ] ) ) {
            unset( $not_options[ $option ] );
            wp_cache_set( 'notoptions', $not_options, 'options' );
        }
    }

    /**
     * The plan lives in the WordPress options table: its writes roll back with the
     * Clinic/Location writes only if that table is transactional. Fail closed
     * otherwise instead of risking a plan that disagrees with the live rows.
     */
    private function assert_transactional_plan_storage(): void {
        static $engine = null;
        if ( null === $engine ) {
            $engine = strtolower(
                (string) $this->db->fetchValue(
                    'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s LIMIT 1',
                    [ $this->db->wpdb()->options ]
                )
            );
        }
        if ( 'innodb' !== $engine ) {
            throw new FacilitySetupException( 'storage', 'جدول تنظیمات وردپرس تراکنشی (InnoDB) نیست؛ راه‌اندازی چنددرمانگاهی برای جلوگیری از ثبت ناقص متوقف شد و تغییری ثبت نشد.' );
        }
    }

    /**
     * Audits a real plan change inside the plan-write transaction (an identical
     * retry changes nothing and is not re-audited). Organization-level event:
     * no Clinic scope and no patient data — only which plan sections changed.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>      $after
     */
    private function audit_plan_change( int $actor_id, int $organization_id, ?array $before, array $after ): void {
        if ( null === $this->audit ) {
            return;
        }
        $changed = [];
        foreach ( $after as $section => $value ) {
            if ( 'updated_at' === $section || 'updated_by' === $section ) {
                continue;
            }
            if ( null === $before || ! array_key_exists( $section, $before ) || $before[ $section ] !== $value ) {
                $changed[] = (string) $section;
            }
        }
        if ( [] === $changed ) {
            return;
        }
        $this->audit->log(
            self::PLAN_AUDIT_ACTION,
            [
                'wp_user_id' => $actor_id,
                'role'       => 'organization_manager',
            ],
            'organization',
            $organization_id,
            null,
            null,
            [
                'changed' => $changed,
                'sites'   => count( (array) ( $after['sites'] ?? [] ) ),
                'clinics' => count( (array) ( $after['clinics'] ?? [] ) ),
            ],
            [ 'op' => 'facility_setup_plan' ],
            null,
            true
        );
    }
}
