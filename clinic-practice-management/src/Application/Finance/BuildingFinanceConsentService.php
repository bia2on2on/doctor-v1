<?php

declare(strict_types=1);

namespace ClinicCore\Application\Finance;

use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use RuntimeException;

/**
 * CPMS-20261224-167 — per-doctor consent for building-manager finance reads.
 *
 * Owner rule (security, version 1.0.1): a medical-building manager
 * (organization_manager of a medical_building organization) may read a
 * doctor finance data only when that doctor switched consent on. The
 * switch lives in the doctor own panel (DoctorPortalController consent
 * route), defaults off (no row, or a revoked row, reads as off), is
 * revocable by the doctor alone, and each change writes an audit row.
 * Records with no resolvable doctor stay out of the consent-filtered
 * aggregates, so totals exclude them by construction (fail closed).
 * Clinic-scoped finance paths stay membership-gated as before; this
 * service governs the building-manager surface (totals plus overview).
 */
final class BuildingFinanceConsentService {

	private CpmsDb $db;

	public function __construct() {
		$this->db = App::db();
	}

	/**
	 * Active building-manager membership of one organization.
	 */
	public function is_building_manager( int $actor_wp_user_id, int $organization_id ): bool {
		if ( $actor_wp_user_id <= 0 || $organization_id <= 0 ) {
			return false;
		}
		return $this->is_active_building_manager( $actor_wp_user_id, $organization_id );
	}

	/**
	 * Doctor-only switch write. The actor must be the clinician own
	 * WordPress user; the clinic organization must be a medical building.
	 * Manager and site-admin actors hold no path to set the flag for a doctor.
	 *
	 * @return array{clinician_id:int,clinic_id:int,organization_id:int,enabled:bool}
	 */
	public function set_for_clinician( int $actor_wp_user_id, int $clinician_id, bool $enabled, ?int $clinic_id = null ): array {
		if ( $actor_wp_user_id <= 0 || $clinician_id <= 0 || ( null !== $clinic_id && $clinic_id <= 0 ) ) {
			throw new RuntimeException( 'invalid consent actor or clinician' );
		}
		return $this->db->transactional(
			function () use ( $actor_wp_user_id, $clinician_id, $enabled, $clinic_id ): array {
				$clinician = $this->db->fetchRowForUpdate(
					'SELECT id,clinic_id,wp_user_id,is_active FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE id=%d',
					array( $clinician_id )
				);
				if ( null === $clinician || 1 !== (int) ( $clinician['is_active'] ?? 0 ) ) {
					throw new RuntimeException( 'clinician not found' );
				}
				if ( $actor_wp_user_id !== (int) ( $clinician['wp_user_id'] ?? 0 ) ) {
					throw new RuntimeException( 'only the doctor own account may change consent' );
				}
				$clinic_id   = $clinic_id ?? (int) $clinician['clinic_id'];
				$memberships = new MembershipRepository( $this->db );
				$scope       = ( new TrustedClinicEstablisher( $this->db, $memberships ) )
					->establish_for_doctor_portal( $actor_wp_user_id, $clinic_id, null );

				$trusted_clinic_id = $scope->clinic_id();
				// Reads and writes use active membership in the target clinic;
				// the clinician profile remains restricted to its home clinic.
				if ( (int) $clinician['clinic_id'] !== $trusted_clinic_id || null === $memberships->find_active( $trusted_clinic_id, $actor_wp_user_id ) ) {
					throw new RuntimeException( 'clinician does not belong to the consent clinic' );
				}
				$clinic_id       = $trusted_clinic_id;
				$organization_id = (int) $scope->organization_id();
				if ( $clinic_id <= 0 || $organization_id <= 0 || ! App::facility_setup_service()->is_medical_building( $organization_id ) ) {
					throw new RuntimeException( 'consent applies inside a medical building only' );
				}
				$now = $this->db->nowUtcSql();
				// CpmsDb insert/update apply the table prefix internally; raw reads
				// below use the prefixed name.
				$table    = 'cpms_building_finance_consents';
				$existing = $this->db->fetchRowForUpdate(
					'SELECT clinician_id,clinic_id,organization_id,granted_at,revoked_at FROM ' . $this->db->table( $table ) . ' WHERE clinician_id=%d',
					array( $clinician_id )
				);
				if ( null !== $existing && ( (int) $existing['clinic_id'] !== $clinic_id || (int) $existing['organization_id'] !== $organization_id ) ) {
					throw new RuntimeException( 'consent scope mismatch' );
				}
				if ( $enabled ) {
					$values = array(
						'clinic_id'       => $clinic_id,
						'organization_id' => $organization_id,
						'granted_by'      => $actor_wp_user_id,
						'granted_at'      => $now,
						'revoked_by'      => null,
						'revoked_at'      => null,
					);
					$wrote  = null === $existing
						? $this->db->insert( $table, array( 'clinician_id' => $clinician_id ) + $values )
						: 1 === $this->db->update( $table, $values, array( 'clinician_id' => $clinician_id ), true );
				} else {
					if ( null === $existing || null !== ( $existing['revoked_at'] ?? null ) ) {
						throw new RuntimeException( 'consent already off' );
					}
					$wrote = 1 === $this->db->update(
						$table,
						array( 'revoked_by' => $actor_wp_user_id, 'revoked_at' => $now ),
						array( 'clinician_id' => $clinician_id ),
						true
					);
				}
				if ( ! $wrote ) {
					throw new RuntimeException( 'consent write failed' );
				}
				$action = $enabled ? 'BUILDING_FINANCE_CONSENT_GRANTED' : 'BUILDING_FINANCE_CONSENT_REVOKED';
				$audit  = App::audit()->log(
					$action,
					array( 'wp_user_id' => $actor_wp_user_id ),
					'building_finance_consent',
					$clinician_id,
					null,
					null,
					array( 'enabled' => $enabled ),
					array( 'clinic_id' => $clinic_id, 'organization_id' => $organization_id ),
					$clinic_id
				);
				if ( $audit <= 0 ) {
					throw new RuntimeException( 'consent audit failed' );
				}
				return array(
					'clinician_id'    => $clinician_id,
					'clinic_id'       => $clinic_id,
					'organization_id' => $organization_id,
					'enabled'         => $enabled,
				);
			}
		);
	}

	/**
	 * Clinician ids of one clinic whose consent is currently on.
	 *
	 * @return list<int>
	 */
	public function consented_clinician_ids( int $clinic_id, int $organization_id ): array {
		if ( $clinic_id <= 0 || $organization_id <= 0 ) {
			return array();
		}
		$rows = $this->db->fetchAll(
			'SELECT b.clinician_id FROM ' . $this->db->table( 'cpms_building_finance_consents' ) . ' b'
			. self::active_clinician_consent_join( $this->db )
			. ' WHERE b.clinic_id=%d AND b.organization_id=%d AND b.revoked_at IS NULL',
			array( $clinic_id, $organization_id )
		);
		return array_map( static fn ( array $row ): int => (int) $row['clinician_id'], $rows );
	}

	/**
	 * Display names of doctors with an active membership in this clinic and
	 * without an active consent. Names feed the explanation note only; amounts
	 * stay hidden.
	 *
	 * @return list<string>
	 */
	public function hidden_doctor_names( int $clinic_id, int $organization_id ): array {
		if ( $clinic_id <= 0 || $organization_id <= 0 ) {
			return array();
		}
		$rows = $this->db->fetchAll(
			'SELECT c.full_name FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
			. ' LEFT JOIN ' . $this->db->table( 'cpms_building_finance_consents' ) . ' b'
			. ' ON b.clinician_id=c.id AND b.clinic_id=c.clinic_id AND b.organization_id=%d AND b.revoked_at IS NULL'
			. ' WHERE c.clinic_id=%d AND c.is_active=1 AND ' . self::active_clinician_membership_predicate( $this->db )
			. ' AND b.clinician_id IS NULL ORDER BY c.full_name',
			array( $organization_id, $clinic_id )
		);
		return array_map( static fn ( array $row ): string => (string) $row['full_name'], $rows );
	}

	/**
	 * CPMS-20261224-168 — clinician row of the actor inside one clinic
	 * (0 when the actor holds no clinician profile there). Durable
	 * chain only: wp_user_id plus clinic.
	 */
	public function own_clinician_id_in_clinic( int $actor_wp_user_id, int $clinic_id ): int {
		if ( $actor_wp_user_id <= 0 || $clinic_id <= 0 ) {
			return 0;
		}
		$row = $this->db->fetchRow(
			'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE wp_user_id=%d AND clinic_id=%d AND is_active=1 LIMIT 1',
			array( $actor_wp_user_id, $clinic_id )
		);
		return (int) ( $row['id'] ?? 0 );
	}

	/**
	 * CPMS-20261224-168 — clinician ids a dual-role actor may read in
	 * one clinic. Null: the actor holds no building-manager seat for the
	 * clinic organization (or the organization is no medical building),
	 * so clinic membership rules decide on their own. A list: consenting
	 * doctors plus the actor own clinician row; an empty list reads
	 * no doctor finance data. The seat check pins role_key so a plain
	 * organization staff membership leaves the gate off.
	 *
	 * @return list<int>|null
	 */
	public function restricted_clinician_ids( int $actor_wp_user_id, int $clinic_id ): ?array {
		if ( $actor_wp_user_id <= 0 || $clinic_id <= 0 ) {
			return null;
		}
		$organization_id = (int) ( App::clinicRepository()->find( $clinic_id )['organization_id'] ?? 0 );
		if ( $organization_id <= 0 || ! App::facility_setup_service()->is_medical_building( $organization_id ) ) {
			return null;
		}
		if ( ! $this->is_active_building_manager( $actor_wp_user_id, $organization_id ) ) {
			return null;
		}
		$ids = $this->consented_clinician_ids( $clinic_id, $organization_id );
		$own = $this->own_clinician_id_in_clinic( $actor_wp_user_id, $clinic_id );
		if ( $own > 0 && ! in_array( $own, $ids, true ) ) {
			$ids[] = $own;
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * CPMS-20261224-168 — single-doctor read verdict for the dual-role
	 * gate: unrestricted actors read; restricted actors read consenting
	 * doctors and the own clinician row.
	 */
	public function actor_may_read_doctor( int $actor_wp_user_id, int $clinic_id, int $clinician_id ): bool {
		$ids = $this->restricted_clinician_ids( $actor_wp_user_id, $clinic_id );
		return null === $ids || in_array( $clinician_id, $ids, true );
	}

	/**
	 * SQL fragment for a consent query aliased as b. Eligibility requires an
	 * active membership in the consent clinic; account-wide role metadata is
	 * not part of this decision.
	 */
	public static function active_clinician_consent_join( CpmsDb $db ): string {
		return ' JOIN ' . $db->table( 'cpms_clinicians' ) . ' c'
			. ' ON c.id=b.clinician_id AND c.clinic_id=b.clinic_id AND c.is_active=1'
			. ' AND ' . self::active_clinician_membership_predicate( $db );
	}

	private static function active_clinician_membership_predicate( CpmsDb $db ): string {
		return 'EXISTS (SELECT 1 FROM ' . $db->table( 'cpms_clinic_memberships' )
			. " m WHERE m.clinic_id=c.clinic_id AND m.wp_user_id=c.wp_user_id AND m.status='active')";
	}

	private function is_active_building_manager( int $actor_wp_user_id, int $organization_id ): bool {
		$row = $this->db->fetchRow(
			'SELECT status FROM ' . $this->db->table( 'cpms_organization_memberships' ) . " WHERE wp_user_id=%d AND organization_id=%d AND role_key='organization_manager' LIMIT 1",
			array( $actor_wp_user_id, $organization_id )
		);
		return 'active' === (string) ( $row['status'] ?? '' );
	}

	/**
	 * Persian explanation shown where finance data is missing for
	 * consent reasons. Empty input returns an empty string.
	 *
	 * @param list<string> $hidden_names
	 */
	public static function missing_data_note( array $hidden_names ): string {
		if ( array() === $hidden_names ) {
			return '';
		}
		return 'دادهٔ مالی پزشکانی که اجازهٔ مشاهده نداده‌اند نمایش داده نمی‌شود: ' . implode( '، ', $hidden_names ) . '.';
	}

	/**
	 * Consent-filtered per-doctor finance aggregates for one clinic and
	 * period. Doctor resolution runs invoice -> visit -> clinician with
	 * an inner join to active consent rows, so records lacking a
	 * resolvable doctor, or belonging to a doctor without consent,
	 * contribute nothing. Actor gate: active building manager of the
	 * medical-building organization that owns the clinic.
	 *
	 * @return array{net:string,doctors:list<array<string,mixed>>,hidden_doctors:list<string>,note:string}
	 */
	public function overview( int $actor_wp_user_id, int $organization_id, int $clinic_id, string $start, string $end ): array {
		if ( $organization_id <= 0 || $clinic_id <= 0 ) {
			throw new RuntimeException( 'invalid building scope' );
		}
		if ( ! App::facility_setup_service()->is_medical_building( $organization_id ) ) {
			throw new RuntimeException( 'organization is not a medical building' );
		}
		if ( ! $this->is_building_manager( $actor_wp_user_id, $organization_id ) ) {
			throw new RuntimeException( 'actor is not the building manager' );
		}
		$clinic = App::clinicRepository()->find( $clinic_id );
		if ( null === $clinic || (int) ( $clinic['organization_id'] ?? 0 ) !== $organization_id ) {
			throw new RuntimeException( 'clinic outside the building' );
		}
		$consent_join = ' JOIN ' . $this->db->table( 'cpms_building_finance_consents' ) . ' b'
			. ' ON b.clinician_id=v.clinician_id AND b.clinic_id=%d AND b.organization_id=%d AND b.revoked_at IS NULL'
			. self::active_clinician_consent_join( $this->db );
		$payment_rows = $this->db->fetchAll(
			'SELECT v.clinician_id AS clinician_id, COALESCE(SUM(p.amount-p.refunded_amount),0) AS net, COUNT(DISTINCT p.invoice_id) AS invoices'
			. ' FROM ' . $this->db->table( 'cpms_payments' ) . ' p'
			. ' JOIN ' . $this->db->table( 'cpms_invoices' ) . ' i ON i.id=p.invoice_id AND i.clinic_id=p.clinic_id'
			. ' JOIN ' . $this->db->table( 'cpms_visits' ) . ' v ON v.id=i.visit_id AND v.clinic_id=p.clinic_id'
			. $consent_join
			. " WHERE p.clinic_id=%d AND p.paid_at >= %s AND p.paid_at < %s AND p.status IN ('captured','refunded')"
			. ' GROUP BY v.clinician_id ORDER BY v.clinician_id',
			array( $clinic_id, $organization_id, $clinic_id, $start, $end )
		);
		$debt_rows    = $this->db->fetchAll(
			'SELECT v.clinician_id AS clinician_id, COALESCE(SUM(i.balance),0) AS debt, COUNT(*) AS open_invoices'
			. ' FROM ' . $this->db->table( 'cpms_invoices' ) . ' i'
			. ' JOIN ' . $this->db->table( 'cpms_visits' ) . ' v ON v.id=i.visit_id AND v.clinic_id=i.clinic_id'
			. $consent_join
			. " WHERE i.clinic_id=%d AND i.status IN ('open','partial') AND i.balance > 0"
			. ' GROUP BY v.clinician_id ORDER BY v.clinician_id',
			array( $clinic_id, $organization_id, $clinic_id )
		);
		$names        = array();
		foreach ( $this->db->fetchAll(
			'SELECT id,full_name FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE clinic_id=%d',
			array( $clinic_id )
		) as $row ) {
			$names[ (int) $row['id'] ] = (string) $row['full_name'];
		}
		$by_doctor = array();
		$net_total = '0';
		foreach ( $payment_rows as $row ) {
			$doctor_id               = (int) $row['clinician_id'];
			$by_doctor[ $doctor_id ] = array(
				'clinician_id'  => $doctor_id,
				'name'          => $names[ $doctor_id ] ?? '',
				'net'           => (string) $row['net'],
				'invoices'      => (int) $row['invoices'],
				'debt'          => '0',
				'open_invoices' => 0,
			);
			$net_total               = bcadd( $net_total, (string) $row['net'], 2 );
		}
		foreach ( $debt_rows as $row ) {
			$doctor_id = (int) $row['clinician_id'];
			if ( ! isset( $by_doctor[ $doctor_id ] ) ) {
				$by_doctor[ $doctor_id ] = array(
					'clinician_id'  => $doctor_id,
					'name'          => $names[ $doctor_id ] ?? '',
					'net'           => '0',
					'invoices'      => 0,
					'debt'          => '0',
					'open_invoices' => 0,
				);
			}
			$by_doctor[ $doctor_id ]['debt']          = (string) $row['debt'];
			$by_doctor[ $doctor_id ]['open_invoices'] = (int) $row['open_invoices'];
		}
		$hidden = $this->hidden_doctor_names( $clinic_id, $organization_id );
		return array(
			'net'            => $net_total,
			'doctors'        => array_values( $by_doctor ),
			'hidden_doctors' => $hidden,
			'note'           => self::missing_data_note( $hidden ),
		);
	}
}
