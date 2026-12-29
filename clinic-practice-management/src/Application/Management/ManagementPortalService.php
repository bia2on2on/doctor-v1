<?php
/**
 * Dedicated (non-wp-admin) Management Portal — read model and authorized writes.
 *
 * Business-access architecture (Owner-approved 2026-10-20):
 *   - only WordPress Administrators need wp-admin;
 *   - every other CPMS user completes authorized business workflows through
 *     dedicated frontend portals;
 *   - CPMS business authority comes from authenticated identity + durable
 *     Organization/Clinic membership + explicit GRANT/DENY rules, never from a
 *     WordPress business role or a global WordPress capability.
 *
 * This service is a thin, fail-closed orchestration boundary. It does not
 * introduce a second authorization engine:
 *   - Organization authority is resolved by OrganizationClinicProvisioningService
 *     (Organization membership + DENY > GRANT > Organization-Manager preset);
 *   - Clinic authority is resolved by AuthorizationService
 *     (ACTIVE Clinic membership + DENY > GRANT > role preset > deny);
 *   - object ownership is established from durable storage before mutation;
 *   - every write re-authorizes itself inside the domain service.
 *
 * It never exposes clinical or financial data. Operational reads are limited to
 * Clinic configuration data (profile, Locations, staff membership metadata,
 * clinician directory, schedule configuration) and are gated by CPMS
 * capabilities. Reports/tariff links are decided by their own capabilities and
 * are not data reads here.
 *
 * @package ClinicCore
 */

declare(strict_types=1);

namespace ClinicCore\Application\Management;

// The portal read model returns several small associative arrays whose keys have
// very different lengths. This file follows the project idiom (compact arrays,
// one key per line) rather than the WordPress multi-statement alignment, which is
// purely cosmetic and would fight the surrounding code.
// phpcs:disable WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
// phpcs:disable Generic.Formatting.MultipleStatementAlignment.NotSameWarning

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Authorization\AuthorizationService;
use ClinicCore\Application\Clinicians\ClinicianLinkPolicy;
use ClinicCore\Application\Patients\PatientAccountPolicy;
use ClinicCore\Application\Location\LocationException;
use ClinicCore\Application\Onboarding\FacilitySetupException;
use ClinicCore\Application\Onboarding\OrganizationClinicProvisioningService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Auth\CustomRolePolicy;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Clinical\MedicalSpecialtyCatalog;
use ClinicCore\Domain\Geography\IranProvinceCityCatalog;
use ClinicCore\Domain\Membership\MembershipException;
use ClinicCore\Infrastructure\UserCacheRollback;
use ClinicCore\Infrastructure\Repository\ClinicRepository;
use ClinicCore\Infrastructure\Repository\ClinicianRepository;
use ClinicCore\Infrastructure\Repository\LocationRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use WP_User;

/**
 * Read model + authorized write orchestration for the dedicated Management Portal.
 */
final class ManagementPortalService {

	/** Organization Manager surface. */
	public const SECTION_ORGANIZATION = 'organization';

	/** Clinic Manager surface. */
	public const SECTION_CLINIC = 'clinic';

	/**
	 * Built-in staff role keys a Clinic Manager may assign through the portal —
	 * the APPROVED OPERATIONAL roles (doctors, receptionists/secretaries,
	 * accountants) plus the empty-preset patient membership role. WordPress
	 * roles (administrator, editor, …) are deliberately absent: portal role
	 * assignment is Clinic membership data, never a WordPress-global role.
	 *
	 * The Clinic Manager role is deliberately absent too: designating a Clinic
	 * Manager is EXPLICIT Organization authority
	 * (cpms_org_clinic_manager_assign, OrganizationClinicProvisioningService)
	 * and is never delegated through the staff surface — and nothing on this
	 * path ever touches cpms_organization_memberships, so no Organization
	 * Manager delegation can happen here.
	 *
	 * B0-PR2 — the PATIENT role (`cpms_patient`) is deliberately absent as well:
	 * no staff path may mint a patient account, hand out patient binding, or set a
	 * patient credential. may_assign_role() refuses that key explicitly too, so
	 * editing this list alone cannot re-open the path.
	 *
	 * @var list<string>
	 */
	public const ASSIGNABLE_BUILT_IN_ROLES = array(
		RolesAndCapabilities::ROLE_DOCTOR,
		RolesAndCapabilities::ROLE_SECRETARY,
		RolesAndCapabilities::ROLE_ACCOUNTANT,
	);

	/**
	 * Explicit capability a Clinic Manager needs for the Clinic configuration
	 * surface (profile, Locations, staff membership). No new vocabulary.
	 */
	public const CLINIC_MANAGE_CAPABILITY = RolesAndCapabilities::CONFIG;

	/**
	 * Reports are only ever a link decided by this read capability; no report
	 * data is produced here.
	 */
	public const CLINIC_REPORT_CAPABILITY = RolesAndCapabilities::REPORT_READ;

	/**
	 * Package E — the authorized-manager copy for a shift that overlaps the same
	 * doctor at another Location of the same Clinic. A fixed string: the answer
	 * carries no Location label, id or count.
	 */
	private const SCHEDULE_OTHER_LOCATION_REFUSAL = 'این پزشک در این بازهٔ زمانی در مکان دیگری برنامه دارد.';

	/**
	 * Package A — the authorized-manager copy for a shift that overlaps the same
	 * doctor at another Clinic. A fixed string: the answer carries no Clinic
	 * label, id or count.
	 */
	private const SCHEDULE_OTHER_CLINIC_REFUSAL = 'این پزشک در این بازهٔ زمانی در مطب دیگری برنامه دارد.';

	public function __construct(
		private readonly OrganizationClinicProvisioningService $organizations,
		private readonly AuthorizationService $authorization,
		private readonly TrustedClinicEstablisher $scope,
		private readonly MembershipRepository $memberships,
		private readonly LocationRepository $locations,
		private readonly ClinicianRepository $clinicians,
		private readonly ClinicRepository $clinics
	) {
	}

	// ==================================================================
	// Surface eligibility (visibility only — every write re-authorizes)
	// ==================================================================

	/**
	 * Organizations this actor may manage, with per-capability flags.
	 *
	 * Visibility is the UNION of the independent Organization capabilities;
	 * a DENY on one never hides another grant (resolution stays per capability
	 * inside OrganizationClinicProvisioningService).
	 *
	 * @return list<array{id:int, name:string, can_create:bool, can_update:bool, can_lifecycle:bool, can_designate:bool, can_manage_members:bool}>
	 */
	public function organizations( int $actor_wp_user_id ): array {
		if ( $actor_wp_user_id <= 0 ) {
			return array();
		}

		$out = array();
		foreach ( $this->organizations->management_organizations( $actor_wp_user_id ) as $organization ) {
			$organization_id = (int) ( $organization['id'] ?? 0 );
			if ( $organization_id <= 0 ) {
				continue;
			}
			$out[] = array(
				'id'                 => $organization_id,
				'name'               => (string) ( $organization['name'] ?? '' ),
				'can_create'         => $this->organizations->can( $actor_wp_user_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY ),
				'can_update'         => $this->organizations->can( $actor_wp_user_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY_PROFILE_UPDATE ),
				'can_lifecycle'      => $this->organizations->can( $actor_wp_user_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY_LIFECYCLE ),
				'can_designate'      => $this->organizations->can( $actor_wp_user_id, $organization_id, OrganizationClinicProvisioningService::CAPABILITY_CLINIC_MANAGER ),
				'can_manage_members' => $this->organizations->can( $actor_wp_user_id, $organization_id, OrganizationClinicProvisioningService::MEMBERSHIP_CAPABILITY ),
			);
		}

		return $out;
	}

	/**
	 * Clinics this actor may manage through the portal, derived ONLY from a
	 * durable ACTIVE Clinic membership plus the explicit Clinic management
	 * capability. No WordPress role and no global capability is consulted.
	 *
	 * @return list<array{id:int, name:string, status:string, can_manage:bool, can_view_reports:bool}>
	 */
	public function clinics( int $actor_wp_user_id ): array {
		if ( $actor_wp_user_id <= 0 ) {
			return array();
		}

		$out = array();
		foreach ( $this->memberships->active_clinic_ids_for_user( $actor_wp_user_id ) as $clinic_id ) {
			$clinic = $this->clinics->find( (int) $clinic_id );
			if ( $clinic === null ) {
				continue;
			}
			$can_manage  = $this->authorization->can( $actor_wp_user_id, (int) $clinic_id, self::CLINIC_MANAGE_CAPABILITY );
			$can_reports = $this->authorization->can( $actor_wp_user_id, (int) $clinic_id, self::CLINIC_REPORT_CAPABILITY );
			if ( ! $can_manage && ! $can_reports ) {
				continue;
			}
			$out[] = array(
				'id'               => (int) $clinic_id,
				'name'             => (string) ( $clinic['name'] ?? '' ),
				'status'           => (string) ( $clinic['status'] ?? 'active' ),
				'can_manage'       => $can_manage,
				'can_view_reports' => $can_reports,
			);
		}

		return $out;
	}

	/**
	 * Whether the actor has at least one management surface. Visibility only.
	 */
	public function has_any_surface( int $actor_wp_user_id ): bool {
		return $this->organizations( $actor_wp_user_id ) !== array()
			|| $this->clinics( $actor_wp_user_id ) !== array();
	}

	// ==================================================================
	// Organization overview (Organization authority only)
	// ==================================================================

	/**
	 * Organization overview: Clinics, lifecycle status, Location count and the
	 * durable Clinic-manager designations. No clinical/financial row is read.
	 *
	 * @return array{organization:array{id:int,name:string}, clinics:list<array<string,mixed>>, can:array<string,bool>}|null
	 */
	public function organization_overview( int $actor_wp_user_id, int $organization_id ): ?array {
		if ( $actor_wp_user_id <= 0 || $organization_id <= 0 ) {
			return null;
		}

		$organization = null;
		foreach ( $this->organizations( $actor_wp_user_id ) as $candidate ) {
			if ( $candidate['id'] === $organization_id ) {
				$organization = $candidate;
				break;
			}
		}
		if ( $organization === null ) {
			return null; // fail closed: not an authorized Organization for this actor
		}

		$clinics = array();
		foreach ( $this->organizations->clinics_for_organization( $actor_wp_user_id, $organization_id ) as $clinic ) {
			$clinic_id = (int) ( $clinic['id'] ?? 0 );
			if ( $clinic_id <= 0 ) {
				continue;
			}
			// Durable Organization ownership is re-checked server-side.
			if ( (int) ( $clinic['organization_id'] ?? 0 ) !== $organization_id ) {
				continue;
			}
			$clinics[] = array(
				'id'               => $clinic_id,
				'name'             => (string) ( $clinic['name'] ?? '' ),
				'slug'             => (string) ( $clinic['slug'] ?? '' ),
				'status'           => (string) ( $clinic['status'] ?? 'active' ),
				'address'          => (string) ( $clinic['address'] ?? '' ),
				'phone'            => (string) ( $clinic['phone'] ?? '' ),
				'location_count'   => $this->locations->active_count_for_clinic( $clinic_id ),
				'manager_user_ids' => $this->clinic_manager_user_ids( $clinic_id ),
			);
		}

		return array(
			'organization' => array(
				'id'           => $organization_id,
				'name'         => $organization['name'],
			),
			'clinics'   => $clinics,
			'can'       => array(
				'create'    => $organization['can_create'],
				'update'    => $organization['can_update'],
				'lifecycle' => $organization['can_lifecycle'],
				'designate' => $organization['can_designate'],
				'members'   => $organization['can_manage_members'],
			),
		);
	}

	/**
	 * Active Clinic-manager memberships of one Clinic (durable rows only).
	 *
	 * @return list<int>
	 */
	private function clinic_manager_user_ids( int $clinic_id ): array {
		$ids = array();
		foreach ( $this->memberships->list_for_clinic( $clinic_id ) as $membership ) {
			if ( (string) ( $membership['role_key'] ?? '' ) !== OrganizationClinicProvisioningService::CLINIC_MANAGER_ROLE_KEY ) {
				continue;
			}
			if ( (string) ( $membership['status'] ?? '' ) !== 'active' ) {
				continue;
			}
			$ids[] = (int) ( $membership['wp_user_id'] ?? 0 );
		}

		return array_values( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Organization managers of one Organization (Organization authority only).
	 *
	 * @return list<array{wp_user_id:int,status:string,display_name:string}>
	 */
	public function organization_managers( int $actor_wp_user_id, int $organization_id ): array {
		$overview = $this->organization_overview( $actor_wp_user_id, $organization_id );
		if ( $overview === null || ! $overview['can']['members'] ) {
			return array();
		}

		$out = array();
		foreach ( $this->db()->fetchAll(
			'SELECT wp_user_id, status FROM ' . $this->db()->table( 'cpms_organization_memberships' )
				. ' WHERE organization_id = %d AND role_key = %s ORDER BY status, wp_user_id',
			array( $organization_id, 'organization_manager' )
		) as $row ) {
			$user_id = (int) ( $row['wp_user_id'] ?? 0 );
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
			$out[]   = array(
				'wp_user_id'   => $user_id,
				'status'       => (string) ( $row['status'] ?? '' ),
				'display_name' => $user === false ? '' : (string) $user->display_name,
			);
		}

		return $out;
	}

	// ==================================================================
	// Clinic workspace (Clinic authority only, configuration data only)
	// ==================================================================

	/**
	 * Clinic management workspace for one explicitly selected Clinic.
	 *
	 * Fail closed: requires an ACTIVE membership and the Clinic management
	 * capability in that exact Clinic. Returns configuration/operational
	 * metadata only — never a clinical note, prescription, medical file,
	 * invoice or payment row.
	 *
	 * @return array<string,mixed>|null
	 */
	public function clinic_workspace( int $actor_wp_user_id, int $clinic_id ): ?array {
		if ( $actor_wp_user_id <= 0 || $clinic_id <= 0 ) {
			return null;
		}
		if ( ! $this->authorization->can( $actor_wp_user_id, $clinic_id, self::CLINIC_MANAGE_CAPABILITY ) ) {
			return null;
		}
		$clinic = $this->clinics->find( $clinic_id );
		if ( $clinic === null || (int) ( $clinic['id'] ?? 0 ) !== $clinic_id ) {
			return null;
		}

		$staff = array();
		foreach ( $this->memberships->list_for_clinic( $clinic_id ) as $membership ) {
			if ( (int) ( $membership['clinic_id'] ?? 0 ) !== $clinic_id ) {
				continue; // durable ownership must agree
			}
			$user_id = (int) ( $membership['wp_user_id'] ?? 0 );
			$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
			$membership_id = (int) ( $membership['id'] ?? 0 );
			$staff[]       = array(
				'wp_user_id'    => $user_id,
				'membership_id' => $membership_id,
				'display_name'  => $user === false ? '' : (string) $user->display_name,
				'role_key'      => (string) ( $membership['role_key'] ?? '' ),
				'status'        => (string) ( $membership['status'] ?? '' ),
				'scope_mode'    => (string) ( $membership['scope_mode'] ?? '' ),
				'locations'     => $membership_id > 0 ? $this->memberships->location_ids_for( $membership_id ) : array(),
				'capabilities'  => $membership_id > 0
					? array_map(
						static fn( array $row ): array => array(
							'capability' => (string) ( $row['capability'] ?? '' ),
							'effect'     => (string) ( $row['effect'] ?? '' ),
						),
						$this->memberships->capabilities_for( $membership_id )
					)
					: array(),
			);
		}

		$locations = array();
		foreach ( $this->locations->listForClinic( $clinic_id ) as $location ) {
			if ( (int) ( $location['clinic_id'] ?? 0 ) !== $clinic_id ) {
				continue;
			}
			$locations[] = array(
				'id'         => (int) ( $location['id'] ?? 0 ),
				'name'       => (string) ( $location['name'] ?? '' ),
				'slug'       => (string) ( $location['slug'] ?? '' ),
				'address'    => (string) ( $location['address'] ?? '' ),
				'phone'      => (string) ( $location['phone'] ?? '' ),
				'timezone'   => (string) ( $location['timezone'] ?? '' ),
				'is_active'  => (int) ( $location['is_active'] ?? 0 ),
				'is_primary' => (int) ( $location['is_primary'] ?? 0 ),
			);
		}

		// Clinician visibility is the UNION of the Clinic's own professional rows
		// and out-of-Clinic profiles that hold an ACTIVE membership here. A
		// clinician serving several Clinics of the same Organization therefore
		// appears in every one of them without a duplicate profile row.
		$clinicians = array();
		$seen       = array();
		$candidates = array_merge(
			$this->clinicians->listAll( $clinic_id ),
			$this->clinicians->list_participating_in_clinic( $clinic_id )
		);
		foreach ( $candidates as $clinician ) {
			$clinician_id = (int) ( $clinician['id'] ?? 0 );
			if ( $clinician_id <= 0 || isset( $seen[ $clinician_id ] ) ) {
				continue;
			}
			$seen[ $clinician_id ] = true;
			// Participating rows are read from another Clinic and do not carry
			// clinic_id; the durable home Clinic is re-read instead of assumed.
			$home_clinic = (int) ( $clinician['clinic_id'] ?? 0 );
			if ( $home_clinic <= 0 ) {
				$profile = $this->clinicians->find( $clinician_id );
				$home_clinic = $profile === null ? 0 : (int) ( $profile['clinic_id'] ?? 0 );
			}
			$clinicians[] = array(
				'id'                  => $clinician_id,
				'full_name'           => (string) ( $clinician['full_name'] ?? '' ),
				// Persisted specialty label, re-displayed exactly as stored: a canonical
				// catalogue label or a user-defined ("Other / سایر") one. Read-only here.
				'specialty'           => (string) ( $clinician['specialty'] ?? '' ),
				'is_active'           => (int) ( $clinician['is_active'] ?? 1 ),
				'home_clinic'         => $home_clinic,
				'home_clinic_matches' => $home_clinic === $clinic_id,
			);
		}

		$public_listing_enabled = false;
		try {
			$public_listing = App::settingsFactory()->forClinic( $clinic_id )->get( 'public.listing_opt_in', false );
			$public_listing_enabled = \ClinicCore\Application\Clinic\PublicClinicDirectory::normalize_consent( $public_listing );
		} catch ( \Throwable $e ) {
			$public_listing_enabled = false;
		}

		// Custom roles the actor may actually delegate inside this Clinic.
		$custom_roles = array();
		try {
			$assignable   = App::custom_role_assignment_service()->assignable_definitions( $actor_wp_user_id, $clinic_id );
			$custom_roles = $assignable['definitions'];
		} catch ( \Throwable $e ) {
			$custom_roles = array(); // fail closed: no delegation options
		}

		return array(
			'clinic'                 => array(
				'id'              => $clinic_id,
				'name'            => (string) ( $clinic['name'] ?? '' ),
				'slug'            => (string) ( $clinic['slug'] ?? '' ),
				'address'         => (string) ( $clinic['address'] ?? '' ),
				'phone'           => (string) ( $clinic['phone'] ?? '' ),
				'timezone'        => (string) ( $clinic['timezone'] ?? '' ),
				'status'          => (string) ( $clinic['status'] ?? 'active' ),
				'organization_id' => (int) ( $clinic['organization_id'] ?? 0 ),
			),
			'locations'              => $locations,
			'public_listing_enabled' => $public_listing_enabled,
			'staff'                  => $staff,
			'clinicians'             => $clinicians,
			'assignable_roles'       => self::ASSIGNABLE_BUILT_IN_ROLES,
			// Delegation vocabulary: only capabilities this actor actually holds in
			// this Clinic may be granted or denied here (no self-escalation).
			'delegable_caps'         => $this->delegable_caps( $actor_wp_user_id, $clinic_id ),
			'custom_roles'           => array_map(
				static fn( array $role ): array => array(
					'role_key'     => (string) ( $role['role_key'] ?? '' ),
					'display_name' => (string) ( $role['display_name'] ?? '' ),
				),
				is_array( $custom_roles ) ? $custom_roles : array()
			),
			'can_view_reports'       => $this->authorization->can(
				$actor_wp_user_id,
				$clinic_id,
				self::CLINIC_REPORT_CAPABILITY
			),
			'can_view_finance'       => $this->authorization->can(
				$actor_wp_user_id,
				$clinic_id,
				RolesAndCapabilities::FINANCE_READ
			),
		);
	}

	// ==================================================================
	// Authorized writes — each delegates to the existing domain service
	// ==================================================================

	/**
	 * Organization: create a Clinic (Organization authority + per-op DENY).
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function create_clinic( int $actor_wp_user_id, int $organization_id, array $input ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			// FIX 3 — Iranian address: validate province/city via offline catalog (Persian RTL, no external service).
			try {
				$__resolved = self::resolve_portal_address( $input );
				if ( null !== $__resolved ) {
					$input['address'] = $__resolved;
				}
			} catch ( \InvalidArgumentException $e ) {
				return self::failure();
			}
			$result = $this->organizations->provision(
				$actor_wp_user_id,
				$organization_id,
				self::string_value( $input, 'name' ),
				self::string_value( $input, 'slug' ),
				self::string_value( $input, 'timezone' ),
				self::nullable_string_value( $input, 'location_name' ),
				self::nullable_string_value( $input, 'address' ),
				self::nullable_string_value( $input, 'phone' )
			);
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array(
			'ok'      => true,
			'message' => 'درمانگاه ایجاد شد (شناسه: ' . (int) ( $result['clinic_id'] ?? 0 ) . ').',
		);
	}

	/**
	 * Organization: update Clinic profile (name/address/phone).
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function update_clinic_profile( int $actor_wp_user_id, int $organization_id, int $clinic_id, array $input ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			// FIX 3 — Iranian address: validate province/city via offline catalog (Persian RTL, no external service).
			try {
				$__resolved = self::resolve_portal_address( $input );
				if ( null !== $__resolved ) {
					$input['address'] = $__resolved;
				}
			} catch ( \InvalidArgumentException $e ) {
				return self::failure();
			}
			$this->organizations->update_clinic_profile( $actor_wp_user_id, $organization_id, $clinic_id, $input );
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'پروفایل درمانگاه به‌روزرسانی شد.' );
	}

	/**
	 * Organization: activate/deactivate a Clinic (history is preserved).
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function set_clinic_status( int $actor_wp_user_id, int $organization_id, int $clinic_id, bool $active ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			$this->organizations->set_clinic_status( $actor_wp_user_id, $organization_id, $clinic_id, $active );
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array(
			'ok'      => true,
			'message' => $active ? 'درمانگاه فعال شد.' : 'درمانگاه غیرفعال شد (سابقه حفظ می‌شود).',
		);
	}

	/**
	 * Organization: designate an explicit Clinic manager.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function designate_clinic_manager( int $actor_wp_user_id, int $organization_id, int $clinic_id, int $target_wp_user_id ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			$decision = $this->organizations->request_clinic_manager( $actor_wp_user_id, $organization_id, $clinic_id, $target_wp_user_id );
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => isset( $decision['request_id'] ) ? 'درخواست برای تأیید مدیر مطب ثبت شد.' : 'مدیر درمانگاه تعیین شد.' );
	}

	/**
	 * Organization: grant/revoke an Organization manager membership.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function set_organization_manager( int $actor_wp_user_id, int $organization_id, int $target_wp_user_id, bool $active ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			$this->organizations->set_manager( $actor_wp_user_id, $organization_id, $target_wp_user_id, $active );
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'عضویت مدیر ساختمان پزشکان ثبت شد.' );
	}

	/**
	 * Clinic: update the Clinic profile through the Clinic-scoped service
	 * (ACTIVE membership + CONFIG in the explicitly selected Clinic).
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function update_clinic_settings( int $actor_wp_user_id, int $clinic_id, array $input ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			// FIX 3 — Iranian address: validate province/city via offline catalog (Persian RTL, no external service).
			try {
				$__resolved = self::resolve_portal_address( $input );
				if ( null !== $__resolved ) {
					$input['address'] = $__resolved;
				}
			} catch ( \InvalidArgumentException $e ) {
				return self::failure();
			}
			$trusted = $this->trusted_clinic( $actor_wp_user_id, $clinic_id );
			if ( $trusted === null ) {
				return self::failure();
			}
			App::clinic_profile_service()->updateProfile( $actor_wp_user_id, $trusted, $input );
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'تنظیمات درمانگاه به‌روزرسانی شد.' );
	}

	/**
	 * Clinic: create a Location inside the trusted Clinic.
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	/**
	 * Clinic: create a Location.
	 *
	 * Order is deliberate: trusted Clinic scope is established from durable
	 * membership FIRST, then the scoped management capability is authorized, and
	 * only then is any caller-controlled value examined.
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function create_location( int $actor_wp_user_id, int $clinic_id, array $input ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}

		try {
			try {
				$__resolved = self::resolve_portal_address( $input );
				if ( null !== $__resolved ) {
					$input['address'] = $__resolved;
				}
			} catch ( \InvalidArgumentException $e ) {
				return self::failure();
			}

			// D6 audit atomicity: the Location write and its mandatory audit
			// event share one transaction boundary (nested service/audit calls
			// run on SAVEPOINTs). A failed audit INSERT rolls the Location
			// creation back, so no mutation can survive without its audit row.
			//
			// D7: the LOCATION_CREATED event is written exactly once, by
			// LocationService::createLocation() inside its own boundary (with
			// the full after-state and the explicit trusted clinic_id). The
			// portal's former second LOCATION_CREATED row was a proven duplicate
			// of the same mutation and has been removed; this outer boundary is
			// retained for callers that rely on the portal-level SAVEPOINT.
			$this->db()->transactional(
				function () use ( $actor_wp_user_id, $trusted, $input ) {
					App::location_service()->createLocation( $actor_wp_user_id, $trusted, $input );
				}
			);
		} catch ( LocationException $e ) {
			return self::failure();
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'شعبه ایجاد شد.' );
	}

	/**
	 * Clinic: update a Location that durably belongs to the trusted Clinic.
	 *
	 * The scoped management capability is authorized BEFORE the target row is
	 * read, so an unauthorized actor cannot use this path as an existence probe.
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function update_location( int $actor_wp_user_id, int $clinic_id, int $location_id, array $input ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null || $location_id <= 0 ) {
			return self::failure();
		}

		$location = array();
		try {
			try {
				$__resolved = self::resolve_portal_address( $input );
				if ( null !== $__resolved ) {
					$input['address'] = $__resolved;
				}
			} catch ( \InvalidArgumentException $e ) {
				return self::failure();
			}

			$found = $this->locations->find( $location_id );
			if ( $found === null || (int) ( $found['clinic_id'] ?? 0 ) !== $trusted ) {
				return self::failure(); // durable ownership mismatch / forged id
			}
			// D6 audit atomicity: Location update + mandatory audit in one boundary.
			//
			// D7: the LOCATION_UPDATED event is written exactly once, by
			// LocationService::updateLocation() inside its own boundary (with
			// before/after state and the explicit trusted clinic_id). The
			// portal's former second LOCATION_UPDATED row was a proven duplicate
			// of the same mutation and has been removed; the portal-level
			// boundary is retained for the nested SAVEPOINT contract.
			$this->db()->transactional(
				function () use ( $actor_wp_user_id, $trusted, $location_id, $input ) {
					App::location_service()->updateLocation( $actor_wp_user_id, $trusted, $location_id, $input );
				}
			);
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'شعبه به‌روزرسانی شد.' );
	}

	/**
	 * Clinic: activate/deactivate a Location of the trusted Clinic.
	 *
	 * Capability is authorized before the row is read.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function set_location_active( int $actor_wp_user_id, int $clinic_id, int $location_id, bool $active ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null || $location_id <= 0 ) {
			return self::failure();
		}

		$location = array();
		try {
			$found = $this->locations->find( $location_id );
			if ( $found === null || (int) ( $found['clinic_id'] ?? 0 ) !== $trusted ) {
				return self::failure();
			}
			$location = $found;
			// D6 audit atomicity: status write + mandatory audit in one boundary.
			$this->db()->transactional(
				function () use ( $actor_wp_user_id, $trusted, $location_id, $active, $location ) {
					App::location_service()->set_active( $actor_wp_user_id, $trusted, $location_id, $active );

					$this->audit_change(
						$active ? 'LOCATION_ACTIVATED' : 'LOCATION_DEACTIVATED',
						$actor_wp_user_id,
						'location',
						$location_id,
						array( 'is_active' => (int) ( $location['is_active'] ?? 0 ) ),
						array( 'is_active' => $active ? 1 : 0 ),
						$trusted
					);
				}
			);
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'وضعیت شعبه به‌روزرسانی شد.' );
	}

	/**
	 * Clinic: assign an existing ACTIVE member a built-in CPMS membership role.
	 *
	 * Security contract (review P0-2, corrected role-assignment policy 2026-10-21):
	 *  - trusted Clinic scope + scoped staff-management capability are authorized
	 *    BEFORE the target membership is read (no probing, no ordering leak);
	 *  - an actor may never change its OWN membership role (no self-escalation);
	 *  - delegation follows the precise, auditable role-assignment policy
	 *    (may_assign_role): explicit staff-management authority in this Clinic
	 *    may hand out the APPROVED OPERATIONAL roles without possessing every
	 *    clinical or financial capability being delegated. The assignment
	 *    confers exactly the role preset — never an arbitrary capability set,
	 *    never a manager/manager designation, never a WordPress role.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function assign_built_in_role( int $actor_wp_user_id, int $clinic_id, int $target_wp_user_id, string $role_key ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		if ( ! $this->may_assign_role( $role_key ) ) {
			// Input-level refusal: unknown/non-operational role keys (including
			// manager and any WordPress role) are never assignable here.
			return self::invalid( 'نقش انتخابی از این صفحه قابل انتساب نیست؛ انتساب مدیر درمانگاه فقط با اختیار ساختمان پزشکان و از گام تعیین مدیر انجام می‌شود.' );
		}
		if ( $target_wp_user_id <= 0 ) {
			return self::invalid( 'کاربر هدف باید صریحاً انتخاب شود.' );
		}
		if ( $target_wp_user_id === $actor_wp_user_id ) {
			return self::invalid( 'تغییر نقش عضویت خودتان مجاز نیست.' ); // self-role changes are never allowed here.
		}

		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}

		$membership = array();
		try {
			$membership = (array) $this->memberships->find( $trusted, $target_wp_user_id );
			if ( $membership === null || (string) ( $membership['status'] ?? '' ) !== 'active' ) {
				return self::failure();
			}
			if ( ! $this->staff_target_is_eligible( $target_wp_user_id ) ) {
				return self::failure();
			}
			$this->authorization->authorizeForObject(
				$actor_wp_user_id,
				$trusted,
				self::CLINIC_MANAGE_CAPABILITY,
				(int) ( $membership['clinic_id'] ?? 0 )
			);
			// D6 audit atomicity: role write + mandatory audit in one boundary.
			$this->db()->transactional(
				function () use ( $membership, $role_key, $actor_wp_user_id, $target_wp_user_id, $trusted ) {
					App::membership_service()->set_role_key( (int) $membership['id'], $role_key );

					$this->audit_change(
						'MEMBERSHIP_ROLE_CHANGED',
						$actor_wp_user_id,
						'membership',
						(int) $membership['id'],
						array( 'role_key' => (string) ( $membership['role_key'] ?? '' ) ),
						array( 'role_key' => $role_key, 'target_wp_user_id' => $target_wp_user_id ),
						$trusted
					);
				}
			);
		} catch ( AuthorizationException $e ) {
			return self::failure();
		} catch ( \Throwable $e ) {
			return self::operational_failure();
		}

		return array( 'ok' => true, 'message' => 'نقش عضویت به‌روزرسانی شد.' );
	}

	/**
	 * Clinic: assign an ACTIVE Clinic-local custom role (delegation limits are
	 * enforced inside CustomRoleAssignmentService; capability is authorized here
	 * before the call, and the assignment is audited).
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function assign_custom_role( int $actor_wp_user_id, int $clinic_id, int $target_wp_user_id, string $role_key ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		if ( ! CustomRolePolicy::is_well_formed_role_key( $role_key ) || $target_wp_user_id <= 0 ) {
			return self::failure();
		}

		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}

		// B0-PR2 — a patient account never receives staff capability from this
		// staff surface (refused before any role/capability/audit write).
		if ( PatientAccountPolicy::is_patient_account( $target_wp_user_id ) ) {
			return self::failure();
		}

		try {
			// D6 audit atomicity: the assignment service is atomic itself (role
			// write + its own audit on a SAVEPOINT); this outer boundary also
			// covers the portal-level audit event, so a failed portal audit
			// rolls the role assignment and the inner audit back together.
			$this->db()->transactional_snapshot_retry(
				function () use ( $actor_wp_user_id, $trusted, $target_wp_user_id, $role_key ) {
					App::custom_role_assignment_service()->assign( $actor_wp_user_id, $trusted, $target_wp_user_id, $role_key );

					$this->audit_change(
						'CUSTOM_ROLE_ASSIGNED',
						$actor_wp_user_id,
						'membership',
						null,
						null,
						array(
							'clinic_id'        => $trusted,
							'target_wp_user_id' => $target_wp_user_id,
							'role_key'         => $role_key,
						),
						$trusted
					);
				}
			);
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'نقش سفارشی اختصاص یافت.' );
	}

	/**
	 * Clinic: enroll a staff member by linking an existing WordPress account or
	 * provisioning a brand-new plain Subscriber account.
	 *
	 * Safety contract (corrected role-assignment policy 2026-10-21):
	 *  - trusted Clinic scope + scoped staff-management capability are authorized
	 *    BEFORE the target account is resolved or provisioned;
	 *  - delegation follows may_assign_role(): the approved operational roles
	 *    (doctor, secretary/receptionist, accountant) are assignable on
	 *    staff-management authority ALONE — the Clinic
	 *    Manager does not need to hold the clinical/financial capabilities being
	 *    delegated (they come from the role preset, never an arbitrary set);
	 *  - manager/manager designation is never assignable here (explicit
	 *    Organization authority only) and no Organization membership is touched;
	 *  - the only WordPress role this method can ever assign is `subscriber`; an
	 *    existing account is linked, never re-roled, and a WordPress
	 *    Administrator is never a CPMS staff target;
	 *  - an existing membership is never silently overwritten (fail closed);
	 *  - a SUSPENDED Clinic accepts no new enrollment (new-demand boundary), while
	 *    existing memberships, ongoing care and historical records stay untouched;
	 *  - the write is audited (hash-chained log).
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function enroll_staff(
		int $actor_wp_user_id,
		int $clinic_id,
		string $identifier,
		string $role_key,
		string $temp_password = ''
	): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$identifier = trim( $identifier );
		if ( '' === $identifier ) {
			return self::invalid( 'نام کاربری یا ایمیل کاربر الزامی است.' );
		}
		if ( ! $this->may_assign_role( $role_key ) ) {
			return self::invalid( 'نقش انتخابی برای ثبت کارکنان مجاز نیست؛ نقش‌های مجاز پزشک، منشی/پذیرش و حسابدار هستند (انتساب مدیر درمانگاه فقط با اختیار ساختمان پزشکان).' );
		}

		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}

		// B0-PR2 — resolve an EXISTING target before the boundary opens, so a
		// refused target is refused before anything is provisioned. Provisioning
		// (only for an e-mail that resolves to nothing) stays inside the boundary
		// and is rolled back if the re-check below refuses it.
		$existing_target = $this->resolve_existing_subscriber( $identifier );
		// Neutral refusal text: one wording covers each ineligible existing target.
		if ( $existing_target > 0
			&& $existing_target !== $actor_wp_user_id
			&& ! $this->staff_target_is_eligible( $existing_target ) ) {
			return self::prerequisite( 'این حساب برای ثبت کارکنان مطب از این مسیر مجاز نیست. از موبایل یا ایمیل دیگری استفاده کنید.' );
		}
		if ( 0 === $existing_target && is_email( $identifier ) ) {
			$password_length = mb_strlen( $temp_password );
			if ( $password_length < 12 || $password_length > 128 ) {
				return self::invalid( 'رمز موقت باید دست‌کم ۱۲ و حداکثر ۱۲۸ نویسه باشد.' );
			}
		}

		$membership_id = 0;
		$target        = 0;
		// Descriptor of a subscriber provisioned inside the boundary; populated
		// by reference so the post-rollback catches can evict its WP cache keys.
		$provisioned = null;
		try {
			// D6 audit atomicity: subscriber provisioning, membership creation
			// and the mandatory audit event share ONE boundary. Refusal branches
			// return through the callback (nothing was written); an audit or
			// persistence failure throws and rolls everything back, including a
			// freshly provisioned WordPress subscriber.
			$refusal = $this->db()->transactional(
				function () use (
					$identifier,
					$temp_password,
					$actor_wp_user_id,
					$trusted,
					$role_key,
					&$membership_id,
					&$target,
					&$provisioned
				) {
					$target = $this->resolve_or_provision_subscriber( $identifier, $temp_password, $provisioned );
					if ( $target <= 0 ) {
						return self::invalid( 'کاربری با این نام کاربری/ایمیل یافت نشد و ساخت حساب فقط با ایمیل معتبر انجام می‌شود.' );
					}
					if ( $target === $actor_wp_user_id ) {
						return self::invalid( 'افزودن خودتان به کارکنان این درمانگاه مجاز نیست.' );
					}
					if ( ! $this->staff_target_is_eligible( $target ) ) {
						// A fresh account can only reach this line through a failed
						// evidence read; THROW so the boundary rolls the provisioned
						// subscriber (and anything else) back instead of committing a
						// refusal that silently created an account.
						throw new \RuntimeException( 'staff target refused inside the boundary' );
					}
					if ( $this->memberships->find( $trusted, $target ) !== null ) {
						return self::prerequisite(
							'این کاربر از قبل در همین درمانگاه عضویت دارد؛ برای تغییر نقش یا وضعیت از فهرست کارکنان همان درمانگاه اقدام کنید.'
						);
					}
					$membership_id = App::membership_service()->create_membership(
						$trusted,
						$target,
						$role_key,
						'clinic', // MembershipService::SCOPE_CLINIC (Clinic-wide membership).
						$actor_wp_user_id
					);

					$this->audit_change(
						'STAFF_MEMBERSHIP_CREATED',
						$actor_wp_user_id,
						'membership',
						$membership_id,
						null,
						array(
							'clinic_id'        => $trusted,
							'target_wp_user_id' => $target,
							'role_key'         => $role_key,
							'scope_mode'       => 'clinic',
						),
						$trusted
					);

					return null;
				}
			);
			if ( $refusal !== null ) {
				return $refusal;
			}
		} catch ( AuthorizationException $e ) {
			// The boundary rolled back; evict any ghost subscriber's WP cache
			// keys (persistent Redis/Memcached backends survive the request).
			UserCacheRollback::invalidate( $provisioned !== null ? array( $provisioned ) : array() );
			return self::failure();
		} catch ( MembershipException $e ) {
			// Lifecycle/prerequisite refusals carry an operator-facing Persian reason
			// (e.g. a previously active, now suspended Clinic accepts no NEW enrollment).
			UserCacheRollback::invalidate( $provisioned !== null ? array( $provisioned ) : array() );
			return self::prerequisite( $e->getMessage() );
		} catch ( \Throwable $e ) {
			UserCacheRollback::invalidate( $provisioned !== null ? array( $provisioned ) : array() );
			return self::operational_failure();
		}

		if ( $provisioned !== null ) {
			return array(
				'ok'      => true,
				'message' => 'حساب کاربری ساخته شد؛ رمز موقت را از راهی امن به فرد '
					. 'بدهید و از او بخواهید پس از نخستین ورود آن را تغییر دهد.',
				'notice'  => 'staff_created',
			);
		}

		return array( 'ok' => true, 'message' => 'کاربر به درمانگاه افزوده شد.' );
	}

	/**
	 * Clinic: activate or suspend one membership of this Clinic.
	 *
	 * Capability is authorized before the membership row is read; acting on your
	 * own membership is refused (no self-suspension lock-out, no self-reactivation).
	 * Suspension is a durable deny because AuthorizationService requires ACTIVE.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function set_staff_status( int $actor_wp_user_id, int $clinic_id, int $membership_id, bool $active ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}

		$membership = array();
		try {
			$found = $this->membership_in_clinic( $trusted, $membership_id );
			if ( $found === null || (int) ( $found['wp_user_id'] ?? 0 ) === $actor_wp_user_id ) {
				return self::failure();
			}
			$membership = $found;

			// B0-PR2 — revocation is the safe direction: SUSPENDING a patient or
			// mixed account stays allowed (it only withdraws access), while
			// REACTIVATING one re-opens participation and is refused here with the
			// uniform portal failure, before any membership or audit write.
			if ( $active && PatientAccountPolicy::is_patient_account( (int) ( $membership['wp_user_id'] ?? 0 ) ) ) {
				return self::failure();
			}

			// D6 audit atomicity: the lifecycle transition and its mandatory
			// audit event commit or roll back together. A failed audit rolls
			// the suspension/reactivation back — no un-audited membership
			// change and no false success response.
			$this->db()->transactional(
				function () use ( $active, $membership_id, $actor_wp_user_id, $membership, $trusted ) {
					if ( $active ) {
						App::membership_service()->reactivate_membership( $membership_id );
					} else {
						App::membership_service()->suspend_membership( $membership_id );
					}

					$this->audit_change(
						$active ? 'MEMBERSHIP_REACTIVATED' : 'MEMBERSHIP_SUSPENDED',
						$actor_wp_user_id,
						'membership',
						$membership_id,
						array( 'status' => (string) ( $membership['status'] ?? '' ) ),
						array(
							'status'            => $active ? 'active' : 'suspended',
							'clinic_id'         => $trusted,
							'target_wp_user_id' => (int) ( $membership['wp_user_id'] ?? 0 ),
						),
						$trusted
					);
				}
			);
		} catch ( MembershipException $e ) {
			// Lifecycle refusals carry an operator-facing Persian reason: reactivating a
			// membership is NEW participation, so a suspended operational Clinic - and a
			// Clinic whose lifecycle evidence is unverified - refuses it. Suspending is
			// never gated, so revoking access always stays possible.
			return self::prerequisite( $e->getMessage() );
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => $active ? 'عضویت فعال شد.' : 'عضویت معلق شد.' );
	}

	/**
	 * Clinic: set the Location scope of one membership (Clinic-wide or an
	 * explicit, verified subset of this Clinic's ACTIVE Locations).
	 *
	 * Capability is authorized before the membership row is read.
	 *
	 * @param list<int> $location_ids
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function set_staff_locations( int $actor_wp_user_id, int $clinic_id, int $membership_id, array $location_ids ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$location_ids = array_values( array_unique( array_filter( array_map( 'intval', $location_ids ), static fn( int $id ): bool => $id > 0 ) ) );

		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}

		$before     = array();
		$membership = array();
		try {
			$found = $this->membership_in_clinic( $trusted, $membership_id );
			if ( $found === null ) {
				return self::failure();
			}
			$membership = $found;
			$before = array(
				'scope_mode'   => (string) ( $membership['scope_mode'] ?? '' ),
				'location_ids' => array_values( array_map( 'intval', $this->memberships->location_ids_for( $membership_id ) ) ),
			);

			// B0-PR2-G6 — a patient/mixed/unknown member is never WIDENED here:
			// clinic-wide from a Location-scoped membership, or any added Location,
			// is refused. Narrowing (fewer Locations, or clinic → Location subset)
			// stays allowed, and the comparison is made before the write boundary.
			$widens = 'clinic' === (string) $before['scope_mode']
				? false
				: ( array() === $location_ids || array() !== array_diff( $location_ids, $before['location_ids'] ) );
			if ( $widens && PatientAccountPolicy::is_patient_account( (int) ( $membership['wp_user_id'] ?? 0 ) ) ) {
				return self::failure();
			}

			// Every Location must be real, ACTIVE and owned by this Clinic.
			foreach ( $location_ids as $location_id ) {
				if ( $this->locations->findActiveForClinic( $trusted, $location_id ) === null ) {
					return self::failure();
				}
			}

			// D6 audit atomicity: scope/location write + mandatory audit in
			// one boundary (the membership service runs on a nested SAVEPOINT).
			$this->db()->transactional(
				function () use ( $location_ids, $membership_id, $actor_wp_user_id, $before, $membership, $trusted ) {
					// B0-PR2-B4 — lock this membership row and RE-DECIDE inside the
					// write boundary: a narrowing that commits after the pre-flight read
					// must be what this write is judged against. Widening a
					// patient/mixed/unknown member is refused before any write.
					if ( ! $this->memberships->lock_row_for_update( $membership_id ) ) {
						throw new \RuntimeException( 'membership row could not be locked' );
					}
					// R2 — every input of this decision is re-read STRICTLY under the
					// lock: a failed read throws (fail closed), and a row that moved or
					// is no longer active refuses the write instead of trusting the
					// pre-lock view.
					$locked = $this->memberships->read_membership_strict( $membership_id );
					// R3 — the row must still be the one this request decided about: any
					// moved clinic, user or role refuses, and the classification below uses
					// the LOCKED row's user id, never the pre-lock view.
					if ( null === $locked
						|| 'active' !== (string) ( $locked['status'] ?? '' )
						|| (int) $locked['clinic_id'] !== $trusted
						|| (int) $locked['wp_user_id'] !== (int) ( $membership['wp_user_id'] ?? 0 )
						|| (string) $locked['role_key'] !== (string) ( $membership['role_key'] ?? '' )
					) {
						throw new \RuntimeException( 'membership row moved or is unreadable' );
					}
					$target_user_id = (int) $locked['wp_user_id'];
					$current_mode = (string) ( $locked['scope_mode'] ?? '' );
					$current_locs = $this->memberships->location_ids_for_strict( $membership_id );
					if ( (string) ( $before['scope_mode'] ?? '' ) !== $current_mode || $before['location_ids'] !== $current_locs ) {
						throw new \RuntimeException( 'scope changed inside the write boundary' );
					}
					$widens_now = 'clinic' === $current_mode
						? false
						: ( array() === $location_ids || array() !== array_diff( $location_ids, $current_locs ) );
					if ( $widens_now && PatientAccountPolicy::is_patient_account( $target_user_id ) ) {
						throw new \RuntimeException( 'scope widening refused inside the write boundary' );
					}

					if ( array() === $location_ids ) {
						App::membership_service()->set_scope_mode( $membership_id, 'clinic' );
					} else {
						App::membership_service()->set_scope_mode( $membership_id, 'location', $location_ids );
					}

					$this->audit_change(
						'MEMBERSHIP_SCOPE_CHANGED',
						$actor_wp_user_id,
						'membership',
						$membership_id,
						$before,
						array(
							'scope_mode'        => array() === $location_ids ? 'clinic' : 'location',
							'location_ids'      => $location_ids,
							'clinic_id'         => $trusted,
							'target_wp_user_id' => $target_user_id,
						),
						$trusted
					);
				}
			);
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'دامنهٔ مکانی عضویت ذخیره شد.' );
	}

	/**
	 * Clinic: record an explicit capability GRANT / DENY on one membership, or
	 * clear an override so the role preset applies again.
	 *
	 * Security contract (review P0-1):
	 *  - scoped management capability (`cpms_config`) is authorized BEFORE any
	 *    membership lookup, so a non-manager holding some other capability can
	 *    never mutate a membership;
	 *  - the capability being granted or denied must also be effective for the
	 *    actor in this Clinic (no delegation beyond own authority);
	 *  - DENY > GRANT > preset is unchanged;
	 *  - every mutation is audited with before/after state.
	 *
	 * @param string $effect One of `grant`, `deny`, `clear`.
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function set_staff_capability( int $actor_wp_user_id, int $clinic_id, int $membership_id, string $capability, string $effect ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		if ( ! in_array( $capability, RolesAndCapabilities::ALL_CAPS, true ) || ! in_array( $effect, array( 'grant', 'deny', 'clear' ), true ) ) {
			return self::failure();
		}

		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}
		// F1 (access review 011): delegation is measured on the membership, not on
		// the doctor preset a practising manager also holds. A manager who practises
		// therefore hands out no doctor right, to another member or to himself.
		if ( ! $this->authorization->can_from_membership( $actor_wp_user_id, $trusted, $capability, true ) ) {
			return self::failure(); // no delegation beyond your own membership authority
		}

		$before     = array();
		$membership = array();
		try {
			$found = $this->membership_in_clinic( $trusted, $membership_id );
			if ( $found === null || (string) ( $found['status'] ?? '' ) !== 'active' ) {
				return self::failure();
			}
			// B0-PR2-G5 — the prior override is read STRICTLY: a failed read must
			// never look like "no DENY" (that is what let CLEAR widen access). An
			// unreadable prior state refuses the mutation outright.
			$prior_effect = $this->capability_effect_strict( $membership_id, $capability );
			$membership   = $found;
			$before       = array(
				'effect'      => $prior_effect,
				'target_user' => (int) ( $membership['wp_user_id'] ?? 0 ),
			);

			// B0-PR2 — a patient account never gains access here: a GRANT, or a CLEAR
			// that removes an explicit DENY, would widen it and is refused with the
			// stable denial. Adding a DENY, or clearing a GRANT, only narrows access
			// and stays allowed.
			$widens = 'grant' === $effect || ( 'clear' === $effect && 'deny' === (string) $before['effect'] );
			if ( $widens && PatientAccountPolicy::is_patient_account( (int) ( $membership['wp_user_id'] ?? 0 ) ) ) {
				return self::failure();
			}

			// D6 audit atomicity: the GRANT/DENY/clear override and its
			// mandatory audit event share one boundary (DENY > GRANT policy is
			// resolved by the authorization checks above and stays unchanged).
			$this->db()->transactional(
				function () use ( $effect, $membership_id, $capability, $actor_wp_user_id, $before, $membership, $trusted ) {
					// B0-PR2-B4 — lock the membership and re-read the prior effect here:
					// a DENY that committed after the pre-flight read must not be cleared
					// by a stale CLEAR, and a moved state refuses the write outright.
					if ( ! $this->memberships->lock_row_for_update( $membership_id ) ) {
						throw new \RuntimeException( 'membership row could not be locked' );
					}
					// R2 — the membership itself is re-read strictly too: a suspended or
					// vanished row must refuse the override, not take it.
					$locked = $this->memberships->read_membership_strict( $membership_id );
					// R3 — identity is proved from the LOCKED row, and the widening
					// classification below uses that row's user id.
					if ( null === $locked
						|| 'active' !== (string) ( $locked['status'] ?? '' )
						|| (int) $locked['clinic_id'] !== $trusted
						|| (int) $locked['wp_user_id'] !== (int) ( $membership['wp_user_id'] ?? 0 )
						|| (string) $locked['role_key'] !== (string) ( $membership['role_key'] ?? '' )
					) {
						throw new \RuntimeException( 'membership row moved or is unreadable' );
					}
					$target_user_id = (int) $locked['wp_user_id'];
					$prior_now      = $this->capability_effect_strict( $membership_id, $capability );
					$state_held = (string) ( $before['effect'] ?? '' ) === $prior_now;
					$widens_now = 'grant' === $effect || ( 'clear' === $effect && 'deny' === $prior_now );
					if ( ! $state_held
						|| ( $widens_now && PatientAccountPolicy::is_patient_account( $target_user_id ) )
					) {
						throw new \RuntimeException( 'concurrent capability change refused inside the write boundary' );
					}

					if ( 'clear' === $effect ) {
						App::membership_service()->remove_capability( $membership_id, $capability );
					} else {
						App::membership_service()->set_capability( $membership_id, $capability, $effect );
					}

					$this->audit_change(
						'MEMBERSHIP_CAPABILITY_CHANGED',
						$actor_wp_user_id,
						'membership',
						$membership_id,
						$before,
						array(
							'capability'        => $capability,
							'effect'            => 'clear' === $effect ? '' : $effect,
							'clinic_id'         => $trusted,
							'target_wp_user_id' => $target_user_id,
						),
						$trusted
					);
				}
			);
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'مجوز عضویت به‌روزرسانی شد.' );
	}

	/**
	 * Clinic: register a clinician record owned by this Clinic.
	 *
	 * A clinician optionally linked to a WordPress account must already hold an
	 * ACTIVE staff membership in the SAME Clinic. One WordPress account keeps a
	 * single professional profile (1:1); participation in further Clinics of the
	 * same Organization reuses that profile through the membership, never a second
	 * profile row and never a WordPress role change.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function register_clinician(
		int $actor_wp_user_id,
		int $clinic_id,
		string $full_name,
		string $specialty,
		int $wp_user_id = 0,
		array $location_ids = array()
	): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$full_name = trim( $full_name );

		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}
		if ( '' === $full_name && $wp_user_id <= 0 ) {
			return self::failure();
		}

		// Defence in depth: the specialty label is re-resolved HERE, so no caller
		// (portal controller, REST, test, future surface) can persist an overlong or
		// unparseable value into `cpms_clinicians.specialty VARCHAR(190)`. A canonical
		// catalogue label collapses to the catalogue; a user-defined ("Other / سایر")
		// label is validated and persisted verbatim; anything unusable is rejected.
		try {
			$specialty = (string) ( MedicalSpecialtyCatalog::resolve_submitted(
				'' !== trim( $specialty ) ? trim( $specialty ) : null,
				null
			) ?? '' );
		} catch ( \InvalidArgumentException $e ) {
			return self::invalid( $e->getMessage() );
		}

		$active_location_ids = array();
		foreach ( $this->locations->listForClinic( $trusted ) as $location ) {
			if ( (int) ( $location['clinic_id'] ?? 0 ) === $trusted && 1 === (int) ( $location['is_active'] ?? 0 ) ) {
				$active_location_ids[] = (int) ( $location['id'] ?? 0 );
			}
		}
		$active_location_ids = array_values( array_filter( $active_location_ids, static fn( int $id ): bool => $id > 0 ) );
		$location_ids = array_values( array_unique( array_map( 'intval', $location_ids ) ) );
		foreach ( $location_ids as $location_id ) {
			$location = $location_id > 0 ? $this->locations->findActiveForClinic( $trusted, $location_id ) : null;
			if ( ! in_array( $location_id, $active_location_ids, true )
				|| null === $location
				|| (int) ( $location['clinic_id'] ?? 0 ) !== $trusted
				|| 1 !== (int) ( $location['is_active'] ?? 0 ) ) {
				return self::invalid( 'موقعیت انتخاب‌شده معتبر نیست.' );
			}
		}
		if ( array() === $location_ids ) {
			if ( 1 === count( $active_location_ids ) ) {
				$location_ids = $active_location_ids;
			} elseif ( count( $active_location_ids ) > 1 ) {
				return self::invalid( 'یک یا چند موقعیت فعال را برای پزشک انتخاب کنید.' );
			}
		}

		$clinician_id = 0;
		try {
			// D6 audit atomicity: clinician creation and its mandatory audit
			// event share one boundary. Read-only membership/profile checks and
			// their refusals stay inside the callback but perform no writes.
			$refusal = $this->db()->transactional(
				function () use (
					$wp_user_id,
					$trusted,
					$full_name,
					$specialty,
					$actor_wp_user_id,
					$location_ids,
					&$clinician_id
				) {
					if ( $wp_user_id > 0 ) {
						// CPMS-20261224-141 — shared link-target guard (same rule as
						// the Classic clinician screen): another person's
						// administrator account is refused here as well; the
						// membership + patient checks below keep their meaning.
						if ( ClinicianLinkPolicy::refusal_for( $trusted, $wp_user_id, $actor_wp_user_id ) !== null ) {
							return self::failure();
						}
						$membership = $this->memberships->find( $trusted, $wp_user_id );
						if ( $membership === null || (string) ( $membership['status'] ?? '' ) !== 'active' ) {
							return self::failure();
						}
						// B0-PR2-G7 — a patient/mixed/unknown account is never linked to a
						// clinician profile from here (it would hand out a clinician identity).
						if ( PatientAccountPolicy::is_patient_account( $wp_user_id ) ) {
							return self::failure();
						}
						// Existing profile: adopt it only inside the same Organization so a
						// clinician can serve several Clinics without a duplicate row.
						$existing = $this->clinicians->find_by_wp_user( $wp_user_id );
						if ( $existing !== null ) {
							$home_clinic = (int) ( $existing['clinic_id'] ?? 0 );
							$home        = $home_clinic > 0 ? $this->clinics->find( $home_clinic ) : null;
							$target      = $this->clinics->find( $trusted );
							if ( $home === null || $target === null
								|| (int) ( $home['organization_id'] ?? 0 ) !== (int) ( $target['organization_id'] ?? 0 ) ) {
								return self::failure(); // cross-Organization sharing is unsupported
							}
							$clinician_id = (int) ( $existing['id'] ?? 0 );
							if ( $clinician_id > 0 && $this->memberships->add_clinician_locations( $clinician_id, $location_ids ) ) {
								$this->audit_change(
									'CLINICIAN_LOCATIONS_ASSIGNED',
									$actor_wp_user_id,
									'clinician',
									$clinician_id,
									null,
									array( 'clinic_id' => $trusted, 'location_ids' => $location_ids ),
									$trusted
								);
							}
							return null;
						}
						$clinician_id = $this->clinicians->create(
							$trusted,
							array(
								'full_name'  => $full_name,
								'specialty'  => '' !== trim( $specialty ) ? trim( $specialty ) : null,
								'wp_user_id' => $wp_user_id,
								'is_active'  => 1,
							)
						);
					} else {
						$clinician_id = $this->clinicians->create(
							$trusted,
							array(
								'full_name'  => $full_name,
								'specialty'  => '' !== trim( $specialty ) ? trim( $specialty ) : null,
								'wp_user_id' => null,
								'is_active'  => 1,
							)
						);
					}

					$this->memberships->add_clinician_locations( $clinician_id, $location_ids );
					$this->audit_change(
						'CLINICIAN_CREATED',
						$actor_wp_user_id,
						'clinician',
						$clinician_id,
						null,
						array(
							'clinic_id'  => $trusted,
							'full_name'  => $full_name,
							'specialty'  => $specialty,
							'wp_user_id'  => $wp_user_id,
							'location_ids' => $location_ids,
						),
						$trusted
					);

					return null;
				}
			);
			if ( $refusal !== null ) {
				return $refusal;
			}
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		if ( array() === $active_location_ids ) {
			return array(
				'ok'      => true,
				'message' => 'پزشک ثبت شد؛ برای پیوند پزشک به شعبه، ابتدا یک '
				. 'موقعیت فعال بسازید.',
				'notice'  => 'clinician_location_needed',
			);
		}

		return array( 'ok' => true, 'message' => 'پزشک ثبت شد.' );
	}

	/**
	 * Clinic: create a weekly schedule entry through the published
	 * ScheduleService contract (same conflict, overlap and lifecycle rules as
	 * REST). Capability is authorized before any object is read; the trusted
	 * Clinic scope is established here because the service reads it from
	 * ScopeContext and never from the payload.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function create_schedule( int $actor_wp_user_id, int $clinic_id, int $clinician_id, int $location_id, int $day_of_week, string $start_time, string $end_time, int $appointment_duration_min = 20, int $slot_capacity = 1 ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		if ( $clinician_id <= 0 || $location_id <= 0 || $day_of_week < 0 || $day_of_week > 6 ) {
			return self::failure();
		}

		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id, true );
		if ( $trusted === null ) {
			return self::failure();
		}

		$created = 0;
		try {
			if ( $this->locations->findActiveForClinic( $trusted, $location_id ) === null ) {
				return self::failure();
			}
			if ( ! $this->memberships->clinician_participates_in( $clinician_id, $trusted ) ) {
				return self::failure();
			}

			$previous = ScopeContext::tryGet();
			try {
				ScopeContext::set( ClinicScope::forClinic( $trusted, $location_id ) );
				// D6 audit atomicity: the schedule write and its mandatory audit
				// event share one boundary (the schedule service runs on a nested
				// SAVEPOINT). A failed audit rolls the schedule row back.
				//
				// D7: the SCHEDULE_CREATED event is written exactly once, by
				// ScheduleService::create() inside its own boundary (explicit
				// trusted clinic_id included). The portal's former second
				// SCHEDULE_CREATED row was a proven duplicate of the same
				// mutation and has been removed; the portal boundary is retained
				// for the nested SAVEPOINT contract.
				$this->db()->transactional(
					function () use ( $actor_wp_user_id, $clinician_id, $location_id, $day_of_week, $start_time, $end_time, $appointment_duration_min, $slot_capacity, &$created ) {
						$view    = App::scheduleService()->create(
							$actor_wp_user_id,
							array(
								'clinician_id'             => $clinician_id,
								'location_id'              => $location_id,
								'day_of_week'              => $day_of_week,
								'start_time'               => $start_time,
								'end_time'                 => $end_time,
								'appointment_duration_min' => $appointment_duration_min,
								'slot_capacity'            => $slot_capacity,
								'is_active'                => 1,
							)
						);
						$created = (int) ( $view['id'] ?? 0 );
					}
				);
			} finally {
				if ( $previous === null ) {
					ScopeContext::clear();
				} else {
					ScopeContext::set( $previous );
				}
			}
		} catch ( BookingException $e ) {
			// Package E — the same Clinic, another Location of it. Recognised by
			// its structured reason key, not by its text; the fixed copy below
			// names no Location, so nothing about the other site is disclosed.
			if ( 'CLINIC_VALIDATION_FAILED' === $e->errorCode // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookingException exposes $errorCode.
				&& 'overlapping_shift_other_location' === ( $e->data['errors']['start_time,end_time'] ?? null ) ) {
				return array(
					'ok'      => false,
					'message' => self::SCHEDULE_OTHER_LOCATION_REFUSAL,
					'notice'  => 'denied',
				);
			}
			// Package A — the same doctor, another Clinic. Recognised by its
			// structured reason key, not by its text; the fixed copy below names
			// no Clinic, so nothing about the other practice is disclosed.
			if ( 'CLINIC_VALIDATION_FAILED' === $e->errorCode // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- BookingException exposes $errorCode.
				&& 'overlapping_shift_other_clinic' === ( $e->data['errors']['start_time,end_time'] ?? null ) ) {
				return array(
					'ok'      => false,
					'message' => self::SCHEDULE_OTHER_CLINIC_REFUSAL,
					'notice'  => 'denied',
				);
			}

			return self::failure();
		} catch ( \Throwable $e ) {
			return self::failure();
		}

		return array( 'ok' => true, 'message' => 'برنامهٔ هفتگی ثبت شد.' );
	}

	/**
	 * Establish the trusted Clinic from durable membership and authorize the
	 * scoped management capability BEFORE any caller-controlled identifier or
	 * target object is read.
	 *
	 * Returns the trusted Clinic id, or null on any refusal (uniform failure).
	 */
	private function clinic_manager_scope( int $actor_wp_user_id, int $clinic_id, bool $for_update = false ): ?int {
		$trusted = $this->trusted_clinic( $actor_wp_user_id, $clinic_id, $for_update );
		if ( $trusted === null ) {
			return null;
		}

		try {
			$this->authorization->authorize( $actor_wp_user_id, $trusted, self::CLINIC_MANAGE_CAPABILITY, $for_update );
		} catch ( AuthorizationException $e ) {
			return null;
		} catch ( \Throwable $e ) {
			return null;
		}

		return $trusted;
	}

	/**
	 * Precise, auditable role-assignment policy for the staff surface.
	 *
	 * Delegation is authorized by STAFF-MANAGEMENT AUTHORITY, not by capability
	 * possession: the actor must hold explicit staff-management authority
	 * (CLINIC_MANAGE_CAPABILITY = cpms_config) in this Clinic — already
	 * established by clinic_manager_scope() with DENY > GRANT > role preset
	 * precedence (an explicit DENY on cpms_config therefore blocks every staff
	 * write) — and the requested role must be one of the approved operational
	 * roles in ASSIGNABLE_BUILT_IN_ROLES. A Clinic Manager does NOT need to
	 * possess the clinical or financial capabilities of the role being handed
	 * out: the assignment confers exactly that role's preset (plus the target's
	 * own explicit overrides), never an arbitrary capability set, so it can
	 * never escalate beyond the approved preset. Manager designation and
	 * Organization Manager membership are NOT assignable here (explicit
	 * Organization authority only), and no WordPress role is ever written.
	 */

	private function may_assign_role( string $role_key ): bool {
		// B0-PR2 — the patient role is never assignable from a staff surface,
		// whatever the constants say (defence in depth, not the only gate).
		if ( PatientAccountPolicy::is_patient_role_key( $role_key ) ) {
			return false;
		}

		return in_array( $role_key, self::ASSIGNABLE_BUILT_IN_ROLES, true );
	}

	/**
	 * Whether a resolved enrollment/role target may receive a Clinic staff
	 * membership: an existing WordPress Administrator is never a CPMS staff
	 * target (the boundary the Classic staff screen enforces too), and a plain
	 * Subscriber (or any non-administrator account) is.
	 */
	private function staff_target_is_eligible( int $target_wp_user_id ): bool {
		if ( $target_wp_user_id <= 0 ) {
			return false;
		}
		$user = get_userdata( $target_wp_user_id );
		if ( false === $user ) {
			return false;
		}

		// B0-PR2 — a patient account (patient role, patient-role membership or a
		// durable patient link) is never a staff target, and mixed accounts fail
		// closed. Checked before any membership/role/audit write.
		if ( PatientAccountPolicy::is_patient_account( $target_wp_user_id ) ) {
			return false;
		}

		return ! in_array( 'administrator', (array) $user->roles, true );
	}

	/**
	 * Strict variant: throws when the override rows cannot be read, so callers can
	 * refuse instead of treating an unknown state as "no override".
	 *
	 * @throws \RuntimeException
	 */
	private function capability_effect_strict( int $membership_id, string $capability ): string {
		$rows = $this->db()->fetch_all_strict(
			'SELECT capability, effect FROM ' . $this->db()->table( 'cpms_membership_capabilities' )
			. ' WHERE membership_id = %d',
			array( $membership_id )
		);

		foreach ( $rows as $row ) {
			if ( (string) ( $row['capability'] ?? '' ) === $capability ) {
				return (string) ( $row['effect'] ?? '' );
			}
		}

		return '';
	}

	/**
	 * Hash-chained audit entry for one sensitive portal mutation.
	 *
	 * @param array<string,mixed>|null $before
	 * @param array<string,mixed>      $after
	 */
	private function audit_change( string $action, int $actor_wp_user_id, string $resource_type, ?int $resource_id, ?array $before, array $after, int $clinic_id ): void {
		$after['via'] = 'management_portal';

		App::audit()->log(
			$action,
			array(
				'wp_user_id' => $actor_wp_user_id,
				'role'       => 'clinic_portal',
			),
			$resource_type,
			$resource_id,
			null,
			$before,
			$after,
			array( 'surface' => 'management_portal' ),
			$clinic_id
		);
	}

	/**
	 * Capabilities this actor may grant or deny inside the Clinic.
	 *
	 * @return list<string>
	 */
	private function delegable_caps( int $actor_wp_user_id, int $clinic_id ): array {
		$held = array();
		foreach ( RolesAndCapabilities::ALL_CAPS as $capability ) {
			// F1: the offered set is the membership set; the doctor preset stays out.
			if ( $this->authorization->can_from_membership( $actor_wp_user_id, $clinic_id, $capability ) ) {
				$held[] = $capability;
			}
		}

		return $held;
	}

	/**
	 * Durable membership row, re-read from storage and required to belong to the
	 * trusted Clinic (the id submitted by the browser is only a selector).
	 *
	 * @return array<string,mixed>|null
	 */
	private function membership_in_clinic( int $trusted_clinic_id, int $membership_id ): ?array {
		if ( $membership_id <= 0 ) {
			return null;
		}
		$membership = $this->memberships->find_by_id( $membership_id );
		if ( $membership === null || (int) ( $membership['clinic_id'] ?? 0 ) !== $trusted_clinic_id ) {
			return null;
		}

		return $membership;
	}

	/**
	 * Read-only resolution of an EXISTING account by e-mail/login (0 when the
	 * identifier matches no account). Used before the enrollment boundary opens,
	 * so an existing refused target is refused before anything can be written;
	 * provisioning itself stays inside the boundary (see below).
	 */
	private function resolve_existing_subscriber( string $identifier ): int {
		if ( ! is_email( $identifier ) ) {
			$by_login = get_user_by( 'login', $identifier );

			return $by_login instanceof WP_User ? (int) $by_login->ID : 0;
		}

		$existing = get_user_by( 'email', $identifier );

		return $existing instanceof WP_User ? (int) $existing->ID : 0;
	}

	/**
	 * Resolve an existing account by e-mail/login, or provision a plain
	 * Subscriber account for a new e-mail address. Nothing else can be created
	 * here: no role other than `subscriber`, no password disclosure, no e-mail.
	 */
	private function resolve_or_provision_subscriber(
		string $identifier,
		string $temp_password,
		?array &$provisioned = null
	): int {
		if ( ! is_email( $identifier ) ) {
			$by_login = get_user_by( 'login', $identifier );
			if ( $by_login instanceof WP_User ) {
				return (int) $by_login->ID;
			}

			return 0; // never provision from a login string
		}

		$existing = get_user_by( 'email', $identifier );
		if ( $existing instanceof WP_User ) {
			return (int) $existing->ID;
		}

		$local = strtolower( (string) strstr( $identifier, '@', true ) );
		$local = preg_replace( '/[^a-z0-9._-]/', '', $local );
		if ( ! is_string( $local ) || '' === $local ) {
			return 0;
		}

		$login = $local;
		$suffix = 1;
		while ( get_user_by( 'login', $login ) instanceof WP_User || username_exists( $login ) ) {
			++$suffix;
			if ( $suffix > 50 ) {
				return 0; // fail closed instead of guessing forever
			}
			$login = $local . '-' . (string) $suffix;
		}

		$created = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $identifier,
				'user_pass'    => $temp_password,
				'display_name' => $local,
				'role'         => 'subscriber', // the only WP role this path can assign
			)
		);

		if ( is_int( $created ) ) {
			// Descriptor for post-rollback WP cache invalidation in enroll_staff().
			$provisioned = array(
				'id'    => $created,
				'login' => $login,
				'email' => $identifier,
			);

			return $created;
		}

		return 0;
	}

	// ==================================================================
	// Organization: facility-aware onboarding (frontend, no wp-admin)
	//
	// The published FacilitySetupService already owns this journey: it authorizes
	// by ORGANIZATION authority, keeps the plan durable, and activates every held
	// Clinic in ONE transaction. The portal only exposes it in the frontend; it
	// grants no Clinic authority to an Organization Manager (each Clinic step that
	// needs Clinic authority is delegated to the Clinic manager persona) and it
	// never lowers any wp-admin gate.
	// ==================================================================

	/**
	 * Current durable facility plan for one Organization (null when none exists).
	 *
	 * @return array<string,mixed>|null
	 */
	public function facility_plan( int $actor_wp_user_id, int $organization_id ): ?array {
		if ( $actor_wp_user_id <= 0 || $organization_id <= 0 ) {
			return null;
		}

		try {
			return App::facility_setup_service()->plan( $actor_wp_user_id, $organization_id );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Start (or re-target) the facility plan for one Organization.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function start_facility_setup( int $actor_wp_user_id, int $organization_id, string $facility_type, string $structure, string $display_name ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->start( $actor_wp_user_id, $organization_id, $facility_type, $structure, $display_name );
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'راه‌اندازی مرکز آغاز شد؛ اطلاعات مرکز ذخیره شد.' );
	}

	/**
	 * Hospital only: explicit outpatient-only acknowledgment.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function acknowledge_facility_outpatient( int $actor_wp_user_id, int $organization_id ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->acknowledge_outpatient( $actor_wp_user_id, $organization_id, true );
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'محدودهٔ فقط سرپایی تأیید شد.' );
	}

	/**
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function add_facility_site( int $actor_wp_user_id, int $organization_id, string $label, string $address ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->add_site( $actor_wp_user_id, $organization_id, $label, $address );
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'ساختمان ثبت شد.' );
	}

	/**
	 * Clinic creation inside the plan, held suspended until activation.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function add_facility_clinic( int $actor_wp_user_id, int $organization_id, string $name, string $site_key, string $timezone ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->add_clinic(
				$actor_wp_user_id,
				$organization_id,
				bin2hex( random_bytes( 16 ) ), // server-issued idempotency key
				$name,
				$site_key,
				$timezone
			);
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'درمانگاه در برنامه ثبت شد (تا فعال‌سازی معلق).' );
	}

	/**
	 * Room/Location inside a plan Clinic.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function add_facility_room( int $actor_wp_user_id, int $organization_id, string $clinic_key, string $name, string $site_key ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->add_room(
				$actor_wp_user_id,
				$organization_id,
				$clinic_key,
				bin2hex( random_bytes( 16 ) ),
				$name,
				$site_key
			);
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'اتاق/مکان ثبت شد.' );
	}

	/**
	 * Explicit Clinic-manager designation for a plan Clinic (Organization authority).
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function designate_facility_manager( int $actor_wp_user_id, int $organization_id, string $clinic_key, int $target_wp_user_id ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->designate_manager( $actor_wp_user_id, $organization_id, $clinic_key, $target_wp_user_id );
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'مدیر درمانگاه تعیین شد.' );
	}

	/**
	 * Clinic-manager designation addressed by a login or e-mail — the same
	 * human-friendly identifier the staff-enrollment step uses. The identifier is
	 * resolved server-side to an existing WordPress user; this path NEVER
	 * provisions an account and never changes a WordPress role. Authority stays
	 * the actor's Organization designation capability.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function designate_facility_manager_by_identifier( int $actor_wp_user_id, int $organization_id, string $clinic_key, string $identifier ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$identifier = trim( $identifier );
		if ( '' === $identifier ) {
			// Invalid INPUT (empty field), distinct from an authorization refusal.
			return self::invalid( 'برای تعیین مدیر باید نام کاربری یا ایمیل وارد شود؛ هیچ تغییری ثبت نشد.' );
		}

		// Authorize (and resolve the plan Clinic) BEFORE identifying any user, so a
		// failed attempt is not a user-existence probe.
		try {
			App::facility_setup_service()->authorize_manager_designation( $actor_wp_user_id, $organization_id, $clinic_key );
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		$target = 0;
		// Robust resolution: try e-mail first when it looks like an e-mail, then
		// always try login. This covers logins that resemble e-mails and avoids
		// a false negative when is_email's strict validation rejects a valid login.
		if ( is_email( $identifier ) ) {
			$by_email = get_user_by( 'email', $identifier );
			$target   = $by_email instanceof WP_User ? (int) $by_email->ID : 0;
		}
		if ( $target <= 0 ) {
			$by_login = get_user_by( 'login', $identifier );
			$target   = $by_login instanceof WP_User ? (int) $by_login->ID : 0;
		}
		if ( $target <= 0 ) {
			// Authorization already succeeded; the referenced WordPress account is
			// a missing PREREQUISITE of designation (never a permission denial and
			// never a probe of any tenant row).
			return self::prerequisite( 'کاربری با این شناسه یافت نشد؛ حساب کاربری باید از قبل موجود باشد و هیچ تغییری ثبت نشد.' );
		}

		return $this->designate_facility_manager( $actor_wp_user_id, $organization_id, $clinic_key, $target );
	}

	/**
	 * Plan Clinics and their selectable rooms/locations, with the clinicians that
	 * may be scheduled there — the server-side source for portal selectors, so no
	 * free-text key ever has to be typed by a human.
	 *
	 * @return list<array{key:string, clinic_id:int, name:string, rooms:list<array{key:string,name:string}>, clinicians:list<array{id:int,full_name:string}>}>
	 */
	public function facility_selectors( int $actor_wp_user_id, int $organization_id ): array {
		$plan = $this->facility_plan( $actor_wp_user_id, $organization_id );
		if ( null === $plan || ! isset( $plan['clinics'] ) || ! is_array( $plan['clinics'] ) ) {
			return array();
		}

		$out = array();
		foreach ( $plan['clinics'] as $entry ) {
			$clinic_key = (string) ( $entry['key'] ?? '' );
			if ( '' === $clinic_key ) {
				continue;
			}
			$rooms = array(
				array(
					'key'  => 'primary',
					'name' => 'مکان اصلی',
				),
			);
			foreach ( (array) ( $entry['rooms'] ?? array() ) as $room ) {
				$rooms[] = array(
					'key'  => (string) ( $room['key'] ?? '' ),
					'name' => (string) ( $room['name'] ?? '' ),
				);
			}

			$clinicians = array();
			try {
				foreach ( App::facility_setup_service()->clinic_clinicians( $actor_wp_user_id, $organization_id, $clinic_key ) as $clinician ) {
					$clinicians[] = array(
						'id'        => (int) ( $clinician['id'] ?? 0 ),
						'full_name' => (string) ( $clinician['full_name'] ?? '' ),
					);
				}
			} catch ( \Throwable $e ) {
				$clinicians = array();
			}

			$out[] = array(
				'key'           => $clinic_key,
				'clinic_id'     => (int) ( $entry['clinic_id'] ?? 0 ),
				'name'          => (string) ( $entry['name'] ?? '' ),
				'rooms'         => $rooms,
				'clinicians'    => $clinicians,
				// Organization authority NEVER implies Clinic authority: a Clinic step
				// form is only rendered for an actor who really holds CONFIG there.
				'can_configure' => $this->authorization->can( $actor_wp_user_id, (int) ( $entry['clinic_id'] ?? 0 ), self::CLINIC_MANAGE_CAPABILITY ),
			);
		}

		return $out;
	}

	/**
	 * Assign a clinician to a plan Clinic (Organization authority + the actor's
	 * delegated Clinic authority, enforced inside FacilitySetupService).
	 *
	 * @param list<string> $room_keys
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function assign_facility_clinician( int $actor_wp_user_id, int $organization_id, string $clinic_key, int $target_wp_user_id, string $full_name, array $room_keys ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		// CPMS-20261224-154 — shared link-target guard (ClinicianLinkPolicy),
		// the same rule the Classic clinician screen and the portal register
		// path apply, adapted to facility assignment: another person's
		// administrator account is refused outright, and a user holding no
		// active membership in the target Clinic is refused too unless the
		// account is already known inside this Organization (an active
		// membership in a sister Clinic, or a clinician profile owned in
		// this Organization), so a professional serving several Clinics of
		// one Organization keeps assigning. The actor's own account passes
		// through the policy actor exception. The Clinic is resolved from
		// the actor's own Organization plan; an unresolved key falls
		// through to the facility service, which refuses it with its own
		// message.
		$clinic_id = 0;
		$plan      = $this->facility_plan( $actor_wp_user_id, $organization_id );
		if ( null !== $plan && isset( $plan['clinics'] ) && is_array( $plan['clinics'] ) ) {
			foreach ( $plan['clinics'] as $entry ) {
				if ( (string) ( $entry['key'] ?? '' ) === $clinic_key ) {
					$clinic_id = (int) ( $entry['clinic_id'] ?? 0 );
					break;
				}
			}
		}
		if ( $clinic_id > 0 && $target_wp_user_id > 0 && $target_wp_user_id !== $actor_wp_user_id ) {
			$target_user      = get_userdata( $target_wp_user_id );
			$is_administrator = $target_user instanceof WP_User && in_array( 'administrator', (array) $target_user->roles, true );
			if ( $is_administrator ) {
				$link_refusal = ClinicianLinkPolicy::refusal_for( $clinic_id, $target_wp_user_id, $actor_wp_user_id );
			} else {
				$org_known = (int) $this->db()->fetchValue(
					'SELECT COUNT(*) FROM ' . $this->db()->table( 'cpms_clinic_memberships' ) . ' AS m'
					. ' INNER JOIN ' . $this->db()->table( 'cpms_clinics' ) . ' AS c ON c.id = m.clinic_id'
					. ' WHERE m.wp_user_id = %d AND m.status = %s AND c.organization_id = %d',
					array( $target_wp_user_id, 'active', $organization_id )
				) > 0;
				if ( ! $org_known ) {
					$existing = $this->clinicians->find_by_wp_user( $target_wp_user_id );
					if ( null !== $existing ) {
						$home_clinic = (int) ( $existing['clinic_id'] ?? 0 );
						$home        = $home_clinic > 0 ? $this->clinics->find( $home_clinic ) : null;
						$org_known   = null !== $home && (int) ( $home['organization_id'] ?? 0 ) === $organization_id;
					}
				}
				$link_refusal = ClinicianLinkPolicy::refusal_for(
					$clinic_id,
					$target_wp_user_id,
					$actor_wp_user_id,
					$org_known ? $target_wp_user_id : 0
				);
			}
			if ( null !== $link_refusal ) {
				return self::prerequisite( $link_refusal );
			}
		}
		try {
			App::facility_setup_service()->assign_clinician(
				$actor_wp_user_id,
				$organization_id,
				$clinic_key,
				$target_wp_user_id,
				$full_name,
				$room_keys
			);
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'پزشک به درمانگاه اختصاص یافت.' );
	}

	/**
	 * Weekly schedule for one assigned clinician at one room/Location.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function add_facility_schedule( int $actor_wp_user_id, int $organization_id, string $clinic_key, int $clinician_id, string $room_key, int $day_of_week, string $start_time, string $end_time ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->add_weekly_schedule(
				$actor_wp_user_id,
				$organization_id,
				$clinic_key,
				$clinician_id,
				$room_key,
				array(
					'day_of_week' => $day_of_week,
					'start_time'  => $start_time,
					'end_time'    => $end_time,
				)
			);
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'برنامهٔ هفتگی ثبت شد.' );
	}

	/**
	 * Booking policy for one plan Clinic (required by hospital readiness).
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function save_facility_booking_policy( int $actor_wp_user_id, int $organization_id, string $clinic_key, array $input ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->save_booking_policy( $actor_wp_user_id, $organization_id, $clinic_key, $input );
		} catch ( \Throwable $e ) {
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'سیاست رزرو ذخیره شد.' );
	}

	/**
	 * The designated Clinic Manager's own view of the held Clinic they must
	 * complete: live-row readiness + what is still missing. Authorized by their
	 * own ACTIVE membership + CONFIG in that Clinic (never by Organization
	 * authority), and it never exposes another Clinic.
	 *
	 * @return array<string,mixed>|null
	 */
	public function clinic_facility_readiness( int $actor_wp_user_id, int $clinic_id ): ?array {
		if ( $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id ) === null ) {
			return null;
		}

		try {
			return App::facility_setup_service()->clinic_readiness( $actor_wp_user_id, $clinic_id );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Booking policy of one Clinic, written from that Clinic's own manager portal.
	 * The Clinic id is a selector only: FacilitySetupService re-establishies the
	 * actor's ACTIVE membership + CONFIG in exactly that Clinic.
	 *
	 * @param array<string,mixed> $input
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function save_clinic_booking_policy( int $actor_wp_user_id, int $clinic_id, array $input ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		$trusted = $this->clinic_manager_scope( $actor_wp_user_id, $clinic_id );
		if ( $trusted === null ) {
			return self::failure();
		}

		try {
			App::facility_setup_service()->save_booking_policy_for_clinic( $actor_wp_user_id, $trusted, $input );
		} catch ( \Throwable $e ) {
			// Classify: invalid input vs missing prerequisites vs operational
			// failure (never relabel a validation problem as a permission denial).
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'سیاست رزرو و ظرفیت این درمانگاه ذخیره شد.' );
	}

	/**
	 * Consolidated review computed from live rows.
	 *
	 * @return array<string,mixed>|null
	 */
	public function review_facility_setup( int $actor_wp_user_id, int $organization_id ): ?array {
		if ( $actor_wp_user_id <= 0 || $organization_id <= 0 ) {
			return null;
		}

		try {
			return App::facility_setup_service()->review( $actor_wp_user_id, $organization_id );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Atomic activation of every held Clinic of the plan (single transaction under
	 * the Organization row lock; a failure anywhere activates nothing).
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	public function activate_facility_setup( int $actor_wp_user_id, int $organization_id ): array {
		if ( $this->settings_write_blocked() ) {
			return self::failure();
		}
		try {
			App::facility_setup_service()->activate( $actor_wp_user_id, $organization_id, true );
		} catch ( \Throwable $e ) {
			// Classify: not_ready/confirm_required/ack_required are MISSING
			// PREREQUISITES for an authorized manager — not permission denials.
			return self::facility_failure( $e );
		}

		return array( 'ok' => true, 'message' => 'مرکز به‌صورت اتمیک فعال شد.' );
	}

	// ==================================================================
	// Helpers
	// ==================================================================

	/**
	 * Resolve the trusted Clinic from durable ACTIVE membership. The requested
	 * value is only a selector; it is never authorization by itself.
	 */
	private function trusted_clinic( int $actor_wp_user_id, int $clinic_id, bool $for_update = false ): ?int {
		if ( $actor_wp_user_id <= 0 || $clinic_id <= 0 ) {
			return null;
		}
		try {
			$scope = $this->scope->establish( $actor_wp_user_id, $clinic_id, null, $for_update );
		} catch ( ScopeRequiredException $e ) {
			return null;
		}

		return $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the existing published scope API.
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function string_value( array $input, string $key ): string {
		$value = $input[ $key ] ?? '';

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * @param array<string,mixed> $input
	 */
	private static function nullable_string_value( array $input, string $key ): ?string {
		$value = $input[ $key ] ?? null;
		if ( $value === null ) {
			return null;
		}
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$string = trim( (string) $value );

		return '' === $string ? null : $string;
	}

	/**
	 * Offline Iran province/city address resolution for portal forms (FIX 3).
	 *
	 * Uses IranProvinceCityCatalog (31 provinces, offline, no external call) to validate
	 * province-city relationship server-side, preserve Persian RTL and allow safe retries
	 * (composed as `province، city، detail`). Returns resolved address or null if nothing
	 * submitted; throws InvalidArgumentException on mismatch (city without province or
	 * city not belonging to province) — caller maps it to a uniform failure.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function resolve_portal_address( array $input ): ?string {
		$raw_address     = $input['address'] ?? null;
		$raw_province    = $input['address_province'] ?? null;
		$raw_city        = $input['address_city'] ?? null;
		$raw_city_custom = $input['address_city_custom'] ?? null;
		if (
			( null === $raw_address || '' === trim( (string) $raw_address ) )
			&& ( null === $raw_province || '' === trim( (string) $raw_province ) )
			&& ( null === $raw_city || '' === trim( (string) $raw_city ) )
			&& ( null === $raw_city_custom || '' === trim( (string) $raw_city_custom ) )
		) {
			return null;
		}

		// The manual ("Other / سایر") city is validated inside the catalogue and is
		// always bound to the selected province; it can never float free or forge an
		// extra address segment.
		return IranProvinceCityCatalog::resolve_submitted_address(
			is_scalar( $raw_address ) ? (string) $raw_address : null,
			is_scalar( $raw_province ) ? (string) $raw_province : null,
			is_scalar( $raw_city ) ? (string) $raw_city : null,
			is_scalar( $raw_city_custom ) ? (string) $raw_city_custom : null
		);
	}

	/**
	 * Map one facility-setup refusal to a categorized, safe user-facing result.
	 *
	 * FacilitySetupException messages are already crafted safe Persian (stable
	 * machine reason + a short sentence with no SQL, no patient data and no
	 * other tenant's information), so they are surfaced verbatim, grouped into
	 * the three user-facing categories — invalid input, missing prerequisites,
	 * insufficient permissions. Anything else (database, transaction, runtime)
	 * is an operational failure that never leaks exception text.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function facility_failure( \Throwable $e ): array {
		if ( $e instanceof FacilitySetupException ) {
			$reason = $e->reason();
			if ( str_starts_with( $reason, 'invalid' )
				|| in_array( $reason, [ 'incompatible_structure', 'duplicate_clinic', 'duplicate_room', 'limit', 'conflict', 'unsupported_flow', 'not_hospital' ], true ) ) {
				return self::invalid( $e->getMessage() );
			}
			if ( in_array( $reason, [ 'no_plan', 'ack_required', 'confirm_required', 'not_ready', 'not_found', 'user_not_found', 'user_not_eligible', 'membership_exists', 'membership_suspended', 'membership_failed', 'flow_locked', 'hold_failed', 'plan_write_failed' ], true ) ) {
				return self::prerequisite( $e->getMessage() );
			}

			return array(
				'ok'      => false,
				'message' => $e->getMessage(),
				'notice'  => 'denied',
			);
		}

		return self::operational_failure();
	}

	/**
	 * Three-stage license (design §7.3 staff/settings row, final 2026-11-17):
	 * at/after T1 the management surface is view-only; only offline license
	 * activation/renewal remains writable. Every write refuses with the same
	 * uniform non-disclosing failure as any other authorization refusal.
	 */
	private function settings_write_blocked(): bool {
		$gate = \ClinicCore\Bootstrap\App::licenseGate();
		$decision = $gate->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
		if ( $decision->allowed ) {
			return false;
		}
		\ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, 'reason' => $decision->reason ] );

		return true;
	}

	/**
	 * Uniform, non-disclosing authorization failure. Never reveals tenant
	 * topology, whether a Clinic exists, or whether a membership is suspended.
	 * The notice kind ('denied') distinguishes INSUFFICIENT PERMISSIONS from
	 * invalid input and missing prerequisites without saying which check failed.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function failure(): array {
		return array(
			'ok'      => false,
			'message' => 'عملیات انجام نشد؛ دسترسی لازم را ندارید یا داده‌های ارسالی معتبر نیستند و هیچ تغییری ثبت نشد.',
			'notice'  => 'denied',
		);
	}

	/**
	 * Validation failure: the INPUT is invalid (unknown role, empty identifier,
	 * malformed value). Distinct from an authorization refusal so the form can
	 * show an actionable Persian hint without disclosing any tenant state.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function invalid( string $message ): array {
		return array(
			'ok'      => false,
			'message' => $message,
			'notice'  => 'invalid',
		);
	}

	/**
	 * Missing-prerequisite failure: the input is valid and the actor is
	 * authorized, but a precondition of the operation is not met (e.g. the
	 * facility plan step must happen first). Never discloses tenant data.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function prerequisite( string $message ): array {
		return array(
			'ok'      => false,
			'message' => $message,
			'notice'  => 'prerequisite',
		);
	}

	/**
	 * Operational failure (database/transaction/runtime) — never a refusal
	 * label and never an exception or SQL detail. Fail closed with a retry hint.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function operational_failure(): array {
		return array(
			'ok'      => false,
			'message' => 'خطای داخلی در انجام عملیات رخ داد و هیچ تغییری ثبت نشد؛ لطفاً دوباره تلاش کنید.',
			'notice'  => 'failed',
		);
	}

	/**
	 * Success result with its user-facing Persian message.
	 *
	 * @return array{ok:bool, message:string, notice?:string}
	 */
	private static function success( string $message ): array {
		return array(
			'ok'      => true,
			'message' => $message,
			'notice'  => 'done',
		);
	}

	private function db(): \ClinicCore\Infrastructure\Db\CpmsDb {
		return App::db();
	}
}
