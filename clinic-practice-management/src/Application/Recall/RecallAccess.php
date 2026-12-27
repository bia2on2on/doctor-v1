<?php

declare(strict_types=1);

namespace ClinicCore\Application\Recall;

use ClinicCore\Application\Authorization\AuthorizationService;
use ClinicCore\Application\Authorization\DoctorPatientScope;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use Throwable;

/**
 * Who may touch a return reminder (box B2).
 *
 * The rule the box states is: a doctor sees only their own patients, staff see
 * only their own practice, and no other access widens. This class does not
 * invent a second permission engine — it composes the two primitives the
 * product already publishes:
 *
 *   1. `MembershipRepository::find_active()` — an ACTIVE membership in exactly
 *      this Clinic. Without one the actor is from another practice, or has no
 *      practice, and is refused.
 *   2. `DoctorPatientScope::clinician_limit()` — the existing "a doctor is
 *      limited to their own patients" rule. It returns the clinician id the
 *      actor is limited to, null when they are not limited (secretary, manager
 *      without a practising profile), and 0 when they are limited and own
 *      nothing.
 *
 * A secretary therefore passes the membership check and is NOT clinician-limited,
 * so they see the whole practice; a doctor passes the membership check and IS
 * clinician-limited, so they see their own patients only. Everybody else fails
 * at the first step.
 */
final class RecallAccess {

    public const ROLE_DOCTOR    = RolesAndCapabilities::ROLE_DOCTOR;
    public const ROLE_SECRETARY = RolesAndCapabilities::ROLE_SECRETARY;
    public const ROLE_MANAGER   = RolesAndCapabilities::ROLE_MANAGER;

    /** Capability needed to read patients before a recall is possible. */
    public const CAPABILITY = RolesAndCapabilities::PATIENT_READ;

    public function __construct(
        private readonly MembershipRepository $memberships,
        private readonly AuthorizationService $authorization,
        private readonly DoctorPatientScope $patient_scope
    ) {
    }

    /**
     * The actor's standing in this Clinic, or null when they have none.
     *
     * @return array{role: string, clinician_limit: int|null}|null
     */
    public function standing( int $actor_user_id, int $clinic_id ): ?array {
        if ( $actor_user_id <= 0 || $clinic_id <= 0 ) {
            return null;
        }

        try {
            $membership = $this->memberships->find_active( $clinic_id, $actor_user_id );
        } catch ( Throwable ) {
            return null;
        }
        if ( ! is_array( $membership ) || $membership === [] ) {
            return null;
        }

        $role = (string) ( $membership['role_key'] ?? '' );
        if ( ! in_array( $role, [ self::ROLE_DOCTOR, self::ROLE_SECRETARY, self::ROLE_MANAGER ], true ) ) {
            return null;
        }

        try {
            if ( ! $this->authorization->can( $actor_user_id, $clinic_id, self::CAPABILITY ) ) {
                return null;
            }
        } catch ( Throwable ) {
            return null;
        }

        try {
            $limit = $this->patient_scope->clinician_limit( $actor_user_id, $clinic_id );
        } catch ( Throwable ) {
            return null;
        }

        return [ 'role' => $role, 'clinician_limit' => $limit ];
    }

    /**
     * May this actor record or change a return reminder for this patient and
     * this clinician?
     *
     * The clinician the recall is FOR matters as well as the actor's own limit:
     * a doctor may only record a recall against themselves, while a secretary
     * may record it against a clinician of their own practice.
     */
    public function may_write( int $actor_user_id, int $clinic_id, int $patient_id, int $clinician_id ): bool {
        $standing = $this->standing( $actor_user_id, $clinic_id );
        if ( $standing === null ) {
            return false;
        }
        if ( $patient_id <= 0 || $clinician_id <= 0 ) {
            return false;
        }

        $limit = $standing['clinician_limit'];
        if ( $limit !== null && $limit !== $clinician_id ) {
            return false;
        }

        // FIX-SCOPE-2 item 1 — the clinician must belong to THIS Clinic
        // (home Clinic, or an active membership of the clinician's user in
        // this Clinic): a secretary/manager of clinic A may not record a
        // recall against a clinician of clinic B.
        try {
            if ( ! $this->memberships->clinician_participates_in( $clinician_id, $clinic_id ) ) {
                return false;
            }
        } catch ( Throwable ) {
            return false;
        }

        return $this->patient_is_visible( $actor_user_id, $clinic_id, $patient_id );
    }

    /** May this actor read the recall list and the history of this patient? */
    public function may_read_patient( int $actor_user_id, int $clinic_id, int $patient_id ): bool {
        if ( $this->standing( $actor_user_id, $clinic_id ) === null ) {
            return false;
        }

        return $this->patient_is_visible( $actor_user_id, $clinic_id, $patient_id );
    }

    /** May this actor open the upcoming-returns list? */
    public function may_list( int $actor_user_id, int $clinic_id ): bool {
        return $this->standing( $actor_user_id, $clinic_id ) !== null;
    }

    /**
     * The clinician id the actor's list must be narrowed to, or null for the
     * whole practice. 0 means "limited and owns nothing" — the list is empty.
     */
    public function list_clinician_limit( int $actor_user_id, int $clinic_id ): ?int {
        $standing = $this->standing( $actor_user_id, $clinic_id );

        return $standing === null ? 0 : $standing['clinician_limit'];
    }

    /**
     * Whether this patient is inside the actor's own scope in this Clinic.
     *
     * Reuses `DoctorPatientScope::allows_patient()` so "own patient" means the
     * same thing here as it does on the rest of the product: the patient has a
     * visit, or an appointment that is not cancelled, with the actor's clinician.
     */
    private function patient_is_visible( int $actor_user_id, int $clinic_id, int $patient_id ): bool {
        try {
            // FIX-SCOPE-2 item 1 — tenant binding first: allows_patient()
            // answers true immediately for every unlimited actor (secretary,
            // manager), so without this check an actor of clinic A passes
            // for a patient of clinic B. The patient row itself must belong
            // to the actor's current Clinic.
            if ( ! $this->patient_scope->patient_belongs_to_clinic( $patient_id, $clinic_id ) ) {
                return false;
            }

            return $this->patient_scope->allows_patient( $actor_user_id, $clinic_id, $patient_id );
        } catch ( Throwable ) {
            return false;
        }
    }
}
