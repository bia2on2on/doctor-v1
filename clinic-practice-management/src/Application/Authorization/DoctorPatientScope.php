<?php
/**
 * Own-patient rule for people who work as a doctor.
 *
 * @package ClinicCore
 */

declare(strict_types=1);

namespace ClinicCore\Application\Authorization;

use ClinicCore\Auth\CustomRolePolicy;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\MembershipRepository;

/**
 * Who is limited to their own patients, and which records count as their own.
 *
 * Limited: a doctor, a manager who practises in this Clinic, and a custom role
 * with a clinician profile, active or not. A patient is theirs when the patient
 * has a visit, or an appointment that is not cancelled, with that clinician. A
 * visit, and what is written on it, is theirs when it is booked to them.
 *
 * Secretary, accountant, manager without a practising profile and patient are
 * not limited. The one active doctor of a Clinic is not limited either.
 */
final class DoctorPatientScope {

	/** Rights that make a custom role without a profile an assistant. */
	private const CLINICAL_RIGHTS = array(
		RolesAndCapabilities::MEDICAL_READ,
		RolesAndCapabilities::NOTE_CREATE,
		RolesAndCapabilities::NOTE_UPDATE,
		RolesAndCapabilities::REC_CREATE,
		RolesAndCapabilities::RX_READ,
		RolesAndCapabilities::RX_CREATE,
		RolesAndCapabilities::CONSULT_START,
		RolesAndCapabilities::CONSULT_COMPLETE,
	);

	public function __construct(
		private readonly CpmsDb $db,
		private readonly MembershipRepository $memberships,
		private readonly AuthorizationService $authorization
	) {
	}

	/**
	 * The clinician this actor is limited to in this Clinic.
	 *
	 * @return int|null Null: not limited. 0: limited and owns nothing.
	 */
	public function clinician_limit( int $actor_wp_user_id, int $clinic_id ): ?int {
		if ( $actor_wp_user_id <= 0 || $clinic_id <= 0 ) {
			return null;
		}
		$membership = $this->memberships->find_active( $clinic_id, $actor_wp_user_id );
		if ( null === $membership ) {
			$user = get_userdata( $actor_wp_user_id );
			if ( false === $user || ! in_array( RolesAndCapabilities::ROLE_DOCTOR, (array) $user->roles, true ) ) {
				return null;
			}
			$role_key = RolesAndCapabilities::ROLE_DOCTOR;
		} else {
			$role_key = (string) ( $membership['role_key'] ?? '' );
		}

		$built_in = CustomRolePolicy::is_built_in_role_key( $role_key );
		if ( $built_in && ! in_array( $role_key, array( RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::ROLE_MANAGER ), true ) ) {
			return null;
		}
		try {
			$clinician_id = $this->memberships->active_clinician_id_for_wp_user( $actor_wp_user_id );
		} catch ( \RuntimeException $e ) {
			$clinician_id = 0;
		}

		if ( RolesAndCapabilities::ROLE_DOCTOR === $role_key ) {
			$limit = (int) $clinician_id;
		} elseif ( null === $clinician_id ) {
			if ( $built_in ) {
				return null;
			}
			// A deactivated profile is a former doctor, not an assistant.
			if ( $this->memberships->has_clinician_profile( $actor_wp_user_id ) ) {
				return 0;
			}

			return $this->holds_clinical_right( $actor_wp_user_id, $clinic_id ) ? $this->assistant_limit() : null;
		} elseif ( $built_in && ! $this->memberships->clinician_practises_in( $clinician_id, $clinic_id ) ) {
			return null;
		} else {
			$limit = $clinician_id;
		}

		// A doctor whose own profile is switched off owns nothing, alone or not.
		if ( $limit <= 0 && $this->memberships->has_clinician_profile( $actor_wp_user_id ) ) {
			return 0;
		}

		return $this->has_other_doctor( $clinic_id, $limit ) ? $limit : null;
	}

	/**
	 * Owner choice, kept in this one place: a clinical custom role with no
	 * clinician profile (an assistant) keeps the earlier Clinic-wide access.
	 * Return 0 to show such a person no patients.
	 */
	private function assistant_limit(): ?int {
		return null;
	}

	/**
	 * Whether the actor may work on this visit or appointment row.
	 *
	 * @param array<string, mixed> $row Stored row with clinic_id and clinician_id.
	 */
	public function allows_visit( int $actor_wp_user_id, array $row ): bool {
		$limit = $this->clinician_limit( $actor_wp_user_id, (int) ( $row['clinic_id'] ?? 0 ) );

		return null === $limit || (int) ( $row['clinician_id'] ?? 0 ) === $limit;
	}

	/** Whether the patient row itself belongs to the given Clinic (tenant binding). */
	public function patient_belongs_to_clinic( int $patient_id, int $clinic_id ): bool {
		if ( $patient_id <= 0 || $clinic_id <= 0 ) {
			return false;
		}

		return 1 === (int) $this->db->fetchValue(
			'SELECT CASE WHEN EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d AND clinic_id = %d) THEN 1 ELSE 0 END',
			array( $patient_id, $clinic_id )
		);
	}

	public function allows_patient( int $actor_wp_user_id, int $clinic_id, int $patient_id ): bool {
		$limit = $this->clinician_limit( $actor_wp_user_id, $clinic_id );
		if ( null === $limit ) {
			return true;
		}
		list( $sql, $params ) = $this->patient_condition( $limit, $clinic_id, '%d' );

		return 1 === (int) $this->db->fetchValue(
			'SELECT CASE WHEN ' . $sql . ' THEN 1 ELSE 0 END',
			array( $patient_id, $params[0], $params[1], $patient_id, $params[2], $params[3] )
		);
	}

	/**
	 * SQL condition "this patient has an appointment or visit with the clinician".
	 *
	 * @param string $patient_column Trusted column name or placeholder.
	 * @return array{0: string, 1: array<int, int>}
	 */
	public function patient_condition( int $clinician_id, int $clinic_id, string $patient_column ): array {
		$sql = '(EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_appointments' ) . ' oa WHERE oa.patient_id = ' . $patient_column . ' AND oa.clinic_id = %d AND oa.clinician_id = %d AND oa.status NOT IN (\'cancelled_by_patient\', \'cancelled_by_staff\'))'
			. ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_visits' ) . ' ov WHERE ov.patient_id = ' . $patient_column . ' AND ov.clinic_id = %d AND ov.clinician_id = %d))';

		return array( $sql, array( $clinic_id, $clinician_id, $clinic_id, $clinician_id ) );
	}

	private function holds_clinical_right( int $actor_wp_user_id, int $clinic_id ): bool {
		foreach ( self::CLINICAL_RIGHTS as $right ) {
			if ( $this->authorization->can_from_membership( $actor_wp_user_id, $clinic_id, $right ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Another doctor is an active profile that practises in this Clinic: it is
	 * the home Clinic, or the profile has a Location here. Former doctors do not
	 * count. A failed query counts as "yes".
	 */
	private function has_other_doctor( int $clinic_id, int $clinician_id ): bool {
		$found = $this->db->fetchValue(
			'SELECT CASE WHEN EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c WHERE c.id <> %d AND c.is_active = 1'
			. ' AND (c.clinic_id = %d OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinician_locations' ) . ' cl'
			. ' INNER JOIN ' . $this->db->table( 'cpms_locations' ) . ' l ON l.id = cl.location_id WHERE cl.clinician_id = c.id AND l.clinic_id = %d)))'
			. ' THEN 1 ELSE 0 END',
			array( $clinician_id, $clinic_id, $clinic_id )
		);

		return null === $found || 1 === (int) $found;
	}
}
