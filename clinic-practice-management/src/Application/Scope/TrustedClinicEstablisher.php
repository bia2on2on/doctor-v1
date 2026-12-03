<?php

declare(strict_types=1);

namespace ClinicCore\Application\Scope;

use ClinicCore\Application\Location\DoctorPortalLocationEligibility;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\MembershipRepository;

/**
 * استقرار ClinicScope مورد اعتماد — transport-agnostic (ADR-0031).
 *
 * ورودی (clinic/location) درخواست است نه اعتماد؛ اعتماد بعد از:
 * عضویت فعال + وجود Clinic/Organization در DB (+ تعلق Location در صورت ارسال).
 *
 * SystemClinicResolver اینجا عمداً صدا زده نمی‌شود: حتی نصب تک‌کلینیکی
 * بدون عضویت فعال، برای عملیات staff بسته است.
 */
final class TrustedClinicEstablisher {
	public function __construct(
		private readonly CpmsDb $db,
		private readonly MembershipRepository $memberships
	) {
	}

	/**
	 * @throws ScopeRequiredException
	 */
	public function establish( int $wp_user_id, ?int $clinic_id, ?int $location_id = null, bool $for_update = false ): ClinicScope {
		if ( $wp_user_id <= 0 ) {
			$this->unavailable( 'unauthenticated' );
		}

		if ( null === $clinic_id ) {
			if ( null !== $location_id ) {
				throw new ScopeRequiredException(
					'CLINIC_VALIDATION_FAILED',
					'Location cannot establish Clinic.',
					[ 'field' => 'location_id' ],
					422
				);
			}

			return $this->from_unique_membership( $wp_user_id, $for_update );
		}

		return $this->from_requested_clinic( $wp_user_id, $clinic_id, $location_id, $for_update );
	}

	/**
	 * Doctor Portal scope binding: inactive Locations are admitted only through
	 * the narrow continuity policy; all ordinary staff callers remain active-only.
	 *
	 * @throws ScopeRequiredException
	 */
	public function establish_for_doctor_portal( int $wp_user_id, ?int $clinic_id, ?int $location_id, ?int $visit_id = null ): ClinicScope {
		if ( $wp_user_id <= 0 ) {
			$this->unavailable( 'unauthenticated' );
		}
		if ( null === $clinic_id ) {
			if ( null !== $location_id ) {
				throw new ScopeRequiredException(
					'CLINIC_VALIDATION_FAILED',
					'Location cannot establish Clinic.',
					[ 'field' => 'location_id' ],
					422
				);
			}
			throw new ScopeRequiredException(
				'CLINIC_SCOPE_REQUIRED',
				'Explicit Clinic is required for Doctor Portal scope.',
				[ 'field' => 'clinic_id', 'reason' => 'clinic_required' ],
				400
			);
		}
		if ( $clinic_id <= 0 ) {
			throw new ScopeRequiredException(
				'CLINIC_VALIDATION_FAILED',
				'Invalid clinic id.',
				[ 'field' => 'clinic_id' ],
				422
			);
		}

		return $this->verified_scope( $wp_user_id, $clinic_id, $location_id, false, true, $visit_id );
	}

	/**
	 * @throws ScopeRequiredException
	 */
	private function from_unique_membership( int $wp_user_id, bool $for_update ): ClinicScope {
		$ids = $this->memberships->active_clinic_ids_for_user( $wp_user_id );
		if ( [] === $ids ) {
			$this->unavailable( 'no_membership' );
		}
		if ( 1 !== count( $ids ) ) {
			throw new ScopeRequiredException(
				'CLINIC_SCOPE_REQUIRED',
				'Explicit clinic is required when the user has more than one active membership.',
				[],
				400
			);
		}

		return $this->verified_scope( $wp_user_id, $ids[0], null, $for_update );
	}

	/**
	 * @throws ScopeRequiredException
	 */
	private function from_requested_clinic( int $wp_user_id, int $clinic_id, ?int $location_id, bool $for_update ): ClinicScope {
		if ( $clinic_id <= 0 ) {
			throw new ScopeRequiredException(
				'CLINIC_VALIDATION_FAILED',
				'Invalid clinic id.',
				[ 'field' => 'clinic_id' ],
				422
			);
		}

		return $this->verified_scope( $wp_user_id, $clinic_id, $location_id, $for_update );
	}

	/**
	 * Shared establisher validates explicit Location selector against Clinic/membership/location assignment.
	 * It does NOT force N>1 eligible Locations to select a Location — that stricter rule lives in Doctor Portal boundary.
	 *
	 * @throws ScopeRequiredException
	 */
	private function verified_scope(
		int $wp_user_id,
		int $clinic_id,
		?int $location_id,
		bool $for_update,
		bool $allow_doctor_portal_continuity = false,
		?int $portal_visit_id = null
	): ClinicScope {
		$membership = $this->memberships->find_active( $clinic_id, $wp_user_id, $for_update );
		if ( null === $membership ) {
			$this->unavailable( 'membership' );
		}

		$read   = $for_update ? 'fetchRowForUpdate' : 'fetchRow';
		$clinic = $this->db->$read(
			'SELECT c.id, c.organization_id, o.status AS organization_status
			   FROM ' . $this->db->table( 'cpms_clinics' ) . ' c
			   INNER JOIN ' . $this->db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id
			  WHERE c.id = %d
			  LIMIT 1',
			[ $clinic_id ]
		);
		if ( $for_update && $this->db->wpdb()->last_error !== '' ) {
			throw new \RuntimeException( 'trusted Clinic locking read failed' );
		}
		if ( null === $clinic ) {
			$this->unavailable( 'clinic' );
		}
		if ( 'active' !== (string) ( $clinic['organization_status'] ?? '' ) ) {
			$this->unavailable( 'organization' );
		}
		// Clinic lifecycle (cpms_clinics.status) is deliberately NOT a scope gate: a
		// suspended Clinic must keep read/continuity access to existing clinical
		// records, medical files, treatment completion, existing appointments, finance
		// settlement and refunds, reports, export, backup and recovery. Suspension is
		// enforced operation-by-operation at the new-demand boundaries
		// (BookingService, patient self-enrollment, slot generation).

		$organization_id = (int) $clinic['organization_id'];
		$scope           = ClinicScope::forClinic( $clinic_id )->withOrganization( $organization_id );

		// Explicit Location path — validate against Clinic + active + assignment.
		if ( null === $location_id ) {
			// Pre-PR behavior: no auto-bind, no REQUIRED. Return scope without Location.
			// Doctor Portal will enforce 0/1/N>1 via its own boundary.
			return $scope;
		}

		if ( $location_id <= 0 ) {
			throw new ScopeRequiredException(
				'CLINIC_VALIDATION_FAILED',
				'Invalid location id.',
				[ 'field' => 'location_id' ],
				422
			);
		}

		$location_clinic = $this->memberships->location_clinic_map( [ $location_id ] );
		if ( ( $location_clinic[ $location_id ] ?? null ) !== $clinic_id ) {
			$this->unavailable( 'location' );
		}

		if ( $allow_doctor_portal_continuity ) {
			$scope_mode = (string) ( $membership['scope_mode'] ?? 'clinic' );
			if ( 'location' === $scope_mode && ! in_array( $location_id, array_map( 'intval', $this->memberships->location_ids_for( (int) $membership['id'] ) ), true ) ) {
				$this->unavailable( 'location' );
			}

			$active = $this->db->fetchValue(
				'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) .
				' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
				[ $location_id, $clinic_id ]
			);
			// An ACTIVE Location binds on Clinic membership alone. The stricter
			// 0/1/N + clinician-identity policy belongs to the endpoint boundary,
			// so a denied doctor still gets a bound trusted Clinic (and the
			// documented capability denial) instead of a tenant-scope denial.
			if ( null !== $active ) {
				return $scope->withLocation( $location_id );
			}

			// Inactive Locations remain available only through the narrow
			// continuity policy (active Visit there for this clinician).
			$portal_locations = new DoctorPortalLocationEligibility( $this->db, $this->memberships );
			if ( ! in_array( $location_id, $portal_locations->eligible_location_ids( $clinic_id, $wp_user_id ), true ) ) {
				$this->unavailable( 'location' );
			}
			if ( null !== $portal_visit_id && ! $portal_locations->has_active_visit( $clinic_id, $wp_user_id, $location_id, $portal_visit_id ) ) {
				$this->unavailable( 'location' );
			}

			return $scope->withLocation( $location_id );
		}

		$active = $this->db->fetchValue(
			'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) .
			' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
			[ $location_id, $clinic_id ]
		);
		if ( null === $active ) {
			$this->unavailable( 'location' );
		}

		// Validate eligibility (assigned when scope_mode=location).
		$active_location_ids = $this->active_location_ids_for_clinic( $clinic_id );
		$scope_mode          = (string) ( $membership['scope_mode'] ?? 'clinic' );
		if ( 'location' === $scope_mode ) {
			$assigned = $this->memberships->location_ids_for( (int) $membership['id'] );
			$eligible = array_values( array_intersect( $assigned, $active_location_ids ) );
			$eligible = array_values( array_unique( array_map( 'intval', $eligible ) ) );
			sort( $eligible );
		} else {
			$eligible = $active_location_ids;
		}

		if ( ! in_array( $location_id, $eligible, true ) ) {
			$this->unavailable( 'location' );
		}

		return $scope->withLocation( $location_id );
	}

	/**
	 * @return list<int>
	 */
	private function active_location_ids_for_clinic( int $clinic_id ): array {
		$rows = $this->db->fetchAll(
			'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) .
			' WHERE clinic_id = %d AND is_active = 1 ORDER BY id ASC',
			[ $clinic_id ]
		);
		$ids = []; // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- legacy alignment, keep readability
		foreach ( ( is_array( $rows ) ? $rows : [] ) as $r ) {
			$ids[] = (int) ( $r['id'] ?? 0 );
		}
		$ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * @throws ScopeRequiredException
	 */
	private function unavailable( string $reason ): never {
		$data = [ 'reason' => $reason ];
		if ( 'location' !== $reason ) {
			$data['_cpms_uniform_403'] = true;
		}
		throw new ScopeRequiredException(
			'CLINIC_SCOPE_UNAVAILABLE',
			'Trusted clinic context is not available.',
			$data,
			403
		);
	}
}
