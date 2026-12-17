<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Auth;

use ClinicCore\Application\Clinic\PublicClinicDirectory;
use ClinicCore\Application\Licensing\DemoLimits;
use ClinicCore\Application\Patients\PatientIdentityActivator;
use ClinicCore\Application\Patients\PatientIdentityService;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Validators\MobileValidator;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Repository\PatientIdentityRepository;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Infrastructure\Security\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * Single atomic two-factor binding promoter (`cpms_patient_logins`, §5 / §6.2).
 *
 * Enforces every security invariant of the approved two-proof design:
 *  - Must execute at CpmsDb transaction depth 0 (`tx_depth() === 0`).
 *  - Caller must be an authenticated pure-patient account (no staff roles/caps/memberships).
 *  - Rate-limits by account, keyed mobile hash, keyed NID HMAC, and IP (never raw NID).
 *  - Requires a live WordPress session and EITHER a fresh single-use `verify_mobile`
 *    OTP consumed at depth 0 OR an existing valid `cpms_mobile_proofs` entry in the
 *    same live session for the account's own mobile.
 *  - Looks up the candidate patient strictly by `(clinic_id, mobile)` under `FOR UPDATE`
 *    (never placing `national_id` in SQL WHERE) and compares normalized NIDs in PHP via
 *    `hash_equals()`.
 *  - Atomically promotes the four artefacts inside one depth-0 transaction:
 *      1) `cpms_patient_logins` account row (`pending` -> `active`)
 *      2) `cpms_patients.identity_id` (clinical edge)
 *      3) `cpms_patient_identity_links` (identity <-> wp_user edge)
 *      4) `cpms_patient_user_links` (Clinic link) + `cpms_patient_logins` `active` `two_factor` binding
 *  - Writes `cpms_proofs` to the live `WP_Session_Tokens` session ONLY after commit.
 *  - Returns the uniform `403 CLINIC_PATIENT_PROOF_FAILED` envelope for every failure cause.
 */
final class PatientBindingPromoter {

    public const RATE_ACCOUNT_MAX = 5;
    public const RATE_MOBILE_MAX  = 8;
    public const RATE_NID_MAX     = 8;
    public const RATE_IP_MAX      = 20;
    public const RATE_WINDOW_SEC  = 900;

    /** @var (callable(int, string, int): void)|null */
    private $sms_notifier;

    /**
     * @param (callable(int, string, int): void)|null $sms_notifier Optional post-commit SMS hook (receives clinic_id, mobile, patient_id; never NID).
     */
    public function __construct(
        private readonly CpmsDb $db,
        private readonly PatientAccess $access,
        private readonly PatientLoginRepository $logins,
        private readonly PatientSessionProofStore $proofs,
        private readonly OtpService $otp,
        private readonly RateLimiter $rate,
        private readonly PatientNidHmac $hmac,
        private readonly PatientIdentityRepository $identity_repo,
        private readonly PatientIdentityService $identity_service,
        private readonly PatientIdentityActivator $identity_activator,
        private readonly AuditLogger $audit,
        private readonly OpLogger $op,
        ?callable $sms_notifier = null
    ) {
        $this->sms_notifier = $sms_notifier;
    }

    /**
     * Promotes a two-factor patient binding and stamps the live session proof.
     *
     * @return array{binding_id: int, patient_id: int, clinic_id: int, verified_at: string}
     * @throws BookingException Always `403 CLINIC_PATIENT_PROOF_FAILED` on any refusal or error.
     */
    public function promote(
        int $wp_user_id,
        int $clinic_id,
        string $raw_mobile,
        string $raw_national_id,
        ?string $otp_code = null,
        string $ip = '0.0.0.0',
        ?int $now = null,
        ?string $session_token = null
    ): array {
        if ( $this->db->tx_depth() !== 0 ) {
            $this->log_failure( 'nested_transaction', $wp_user_id, $clinic_id );
            throw $this->uniform_failure();
        }

        if ( $wp_user_id <= 0 || $clinic_id <= 0 || ! $this->access->is_pure_patient_actor( $wp_user_id ) ) {
            $this->log_failure( 'actor_rejected', $wp_user_id, $clinic_id );
            throw $this->uniform_failure();
        }

        $mobile         = MobileValidator::normalize( $raw_mobile );
        $normalized_nid = PatientNidHmac::normalize( $raw_national_id );

        // Charge account and IP limits before input rejection so brute-force
        // attempts on malformed payloads cannot bypass throttling.
        $this->enforce_pre_limits( $wp_user_id, $mobile, $normalized_nid, $ip );

        if ( null === $mobile || null === $normalized_nid ) {
            $this->log_failure( 'invalid_input', $wp_user_id, $clinic_id );
            throw $this->uniform_failure();
        }

        $now_ts = $now ?? time();

        // Step 1: Verify mobile possession inside THIS live session (depth 0).
        if ( null !== $otp_code && '' !== trim( $otp_code ) ) {
            try {
                $this->otp->verify( $mobile, trim( $otp_code ), OtpService::PURPOSE_VERIFY_MOBILE, $ip );
            } catch ( Throwable ) {
                $this->log_failure( 'otp_verify_failed', $wp_user_id, $clinic_id );
                throw $this->uniform_failure();
            }

            if ( ! $this->proofs->record_mobile_proof( $wp_user_id, $mobile, $now_ts, $session_token ) ) {
                $this->log_failure( 'session_mobile_stamp_failed', $wp_user_id, $clinic_id );
                throw $this->uniform_failure();
            }
        } else {
            // Without a fresh OTP code, the mobile MUST already be proved in THIS
            // session AND match the account's own registered mobile (dependents
            // with distinct numbers always require an OTP to that number).
            if ( ! $this->proofs->has_valid_mobile_proof( $wp_user_id, $mobile, $now_ts, $session_token ) ) {
                $this->log_failure( 'mobile_proof_missing', $wp_user_id, $clinic_id );
                throw $this->uniform_failure();
            }
            try {
                $pre_account = $this->logins->find_account_by_user_id( $wp_user_id );
            } catch ( Throwable ) {
                $this->log_failure( 'account_read_failed', $wp_user_id, $clinic_id );
                throw $this->uniform_failure();
            }
            if ( null === $pre_account || (string) ( $pre_account['mobile'] ?? '' ) !== $mobile ) {
                $this->log_failure( 'distinct_mobile_requires_otp', $wp_user_id, $clinic_id );
                throw $this->uniform_failure();
            }
        }

        // Step 2: Atomic depth-0 promotion over all four durable artefacts (§5).
        try {
            $promoted = $this->db->transactional(
                function () use ( $wp_user_id, $clinic_id, $mobile, $normalized_nid ): array {
                    $was_strict = $this->db->is_strict();
                    $this->db->setStrict( true );
                    try {
                        // Lock order (§8): account row first.
                        $account = $this->logins->find_account_by_user_id( $wp_user_id, true );
                        if ( null === $account ) {
                            throw new RuntimeException( 'account_missing' );
                        }
                        $account_state = (string) ( $account['state'] ?? '' );
                        if ( PatientLoginRepository::STATE_CLOSED === $account_state ) {
                            throw new RuntimeException( 'account_closed' );
                        }

                        // Resolve active Clinic + Organization server-side.
                        $clinic_rows = $this->db->fetch_all_strict(
                            'SELECT c.id, c.organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' c'
                            . ' INNER JOIN ' . $this->db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id'
                            . " WHERE c.id = %d AND c.status = 'active' AND o.status = 'active'"
                            . ' LIMIT 1 FOR UPDATE',
                            [ $clinic_id ]
                        );
                        if ( [] === $clinic_rows ) {
                            throw new RuntimeException( 'clinic_inactive' );
                        }
                        $organization_id = (int) $clinic_rows[0]['organization_id'];

                        // H1 / K1: Lookup candidate record by (clinic_id, OTP-verified mobile)
                        // only — NEVER place `national_id` in SQL WHERE.
                        $patient_rows = $this->db->fetch_all_strict(
                            'SELECT id, clinic_id, mobile, national_id, status, identity_id'
                            . ' FROM ' . $this->db->table( 'cpms_patients' )
                            . " WHERE clinic_id = %d AND mobile = %s AND status = 'active'"
                            . ' LIMIT 1 FOR UPDATE',
                            [ $clinic_id, $mobile ]
                        );
                        if ( [] === $patient_rows ) {
                            throw new RuntimeException( 'patient_not_found' );
                        }
                        $patient        = $patient_rows[0];
                        $patient_id     = (int) $patient['id'];
                        $record_mobile  = MobileValidator::normalize( (string) ( $patient['mobile'] ?? '' ) );
                        $stored_nid_raw = $patient['national_id'] ?? null;
                        $stored_nid     = is_string( $stored_nid_raw ) ? PatientNidHmac::normalize( $stored_nid_raw ) : null;

                        // M1 & M2 & PHP constant-time comparison.
                        if ( null === $record_mobile || $record_mobile !== $mobile ) {
                            throw new RuntimeException( 'mobile_mismatch' );
                        }
                        if ( null === $stored_nid || ! hash_equals( $stored_nid, $normalized_nid ) ) {
                            throw new RuntimeException( 'nid_mismatch' );
                        }

                        // Artefact 1: account pending -> active.
                        if ( PatientLoginRepository::STATE_PENDING === $account_state ) {
                            $this->logins->activate_account_from_pending( (int) $account['id'], $wp_user_id );
                        } elseif ( PatientLoginRepository::STATE_ACTIVE !== $account_state ) {
                            throw new RuntimeException( 'account_invalid_state' );
                        }

                        // Artefact 2: clinical identity edge (`cpms_patients.identity_id`).
                        $identity_id = $this->identity_activator->activate_for_new_patient(
                            $clinic_id,
                            $patient_id,
                            $mobile,
                            $wp_user_id
                        );

                        // Artefact 3: identity <-> WP user edge (`cpms_patient_identity_links`).
                        if ( ! $this->identity_repo->user_link_exists( $identity_id, $wp_user_id ) ) {
                            $this->identity_service->link_user( $organization_id, $identity_id, $wp_user_id, $mobile );
                        }
                        if ( ! $this->identity_repo->user_link_exists( $identity_id, $wp_user_id ) ) {
                            throw new RuntimeException( 'identity_user_link_postcondition_failed' );
                        }

                        // Artefact 4a: Clinic patient <-> WP user link (`cpms_patient_user_links`).
                        $this->ensure_patient_user_link( $clinic_id, $patient_id, $wp_user_id, $mobile );

                        // Artefact 4b: active two_factor binding in `cpms_patient_logins`.
                        $verified_at = $this->db->nowUtcSql();
                        $binding     = $this->logins->upsert_active_binding( $wp_user_id, $clinic_id, $patient_id, $verified_at );

                        // Audit: IDs and closed codes only (no NID, no mobile, no name, no SQL).
                        $this->audit->log(
                            'PATIENT_BINDING_PROMOTED',
                            [ 'wp_user_id' => $wp_user_id, 'role' => 'patient' ],
                            'patient_login_binding',
                            $binding['id'],
                            $patient_id,
                            null,
                            [
                                'binding_id'          => $binding['id'],
                                'verification_method' => PatientLoginRepository::METHOD_TWO_FACTOR,
                                'state'               => PatientLoginRepository::STATE_ACTIVE,
                            ],
                            [ 'clinic_id' => $clinic_id ],
                            $clinic_id
                        );

                        return [
                            'binding_id'  => $binding['id'],
                            'patient_id'  => $patient_id,
                            'clinic_id'   => $clinic_id,
                            'verified_at' => $binding['verified_at'],
                        ];
                    } finally {
                        $this->db->setStrict( $was_strict );
                    }
                }
            );
        } catch ( Throwable $e ) {
            $this->log_failure( 'promotion_failed', $wp_user_id, $clinic_id );
            throw $this->uniform_failure();
        }

        // Step 3: Post-commit session binding proof stamp (§2.7).
        $stamped = $this->proofs->record_binding_proof(
            $wp_user_id,
            $promoted['clinic_id'],
            $promoted['patient_id'],
            $promoted['binding_id'],
            $promoted['verified_at'],
            $now_ts,
            $session_token
        );
        if ( ! $stamped ) {
            $this->log_failure( 'session_binding_stamp_failed', $wp_user_id, $clinic_id );
            throw $this->uniform_failure();
        }

        // Step 4: Optional post-commit SMS notice (M6, never includes NID).
        if ( null !== $this->sms_notifier ) {
            try {
                ( $this->sms_notifier )( $promoted['clinic_id'], $mobile, $promoted['patient_id'] );
            } catch ( Throwable ) {
                // Non-fatal post-commit notification failure never breaks committed proof.
                $this->log_failure( 'sms_notice_failed', $wp_user_id, $clinic_id );
            }
        }

        return $promoted;
    }

    /**
     * Enforces per-account, per-mobile, per-NID-HMAC, and per-IP rate limits (§9).
     */
    private function enforce_pre_limits(
        int $wp_user_id,
        ?string $mobile,
        ?string $normalized_nid,
        string $ip
    ): void {
        try {
            $acct_rl = $this->rate->hit( $this->hmac->account_rate_limit_key( $wp_user_id ), self::RATE_ACCOUNT_MAX, self::RATE_WINDOW_SEC );
            $ip_rl   = $this->rate->hit( $this->hmac->ip_rate_limit_key( $ip ), self::RATE_IP_MAX, self::RATE_WINDOW_SEC );
            if ( ! $acct_rl['allowed'] || ! $ip_rl['allowed'] ) {
                $this->log_failure( 'rate_limited_account_or_ip', $wp_user_id, 0 );
                throw $this->uniform_failure();
            }

            if ( null !== $mobile ) {
                $mob_rl = $this->rate->hit( $this->hmac->mobile_rate_limit_key( $mobile ), self::RATE_MOBILE_MAX, self::RATE_WINDOW_SEC );
                if ( ! $mob_rl['allowed'] ) {
                    $this->log_failure( 'rate_limited_mobile', $wp_user_id, 0 );
                    throw $this->uniform_failure();
                }
            }

            if ( null !== $normalized_nid ) {
                $read_keys = $this->hmac->rate_limit_keys_for_read( $normalized_nid );
                foreach ( $read_keys as $candidate_key ) {
                    if ( $this->rate->peek( $candidate_key, self::RATE_WINDOW_SEC ) >= self::RATE_NID_MAX ) {
                        $this->log_failure( 'rate_limited_nid', $wp_user_id, 0 );
                        throw $this->uniform_failure();
                    }
                }
                $nid_rl = $this->rate->hit( $this->hmac->rate_limit_key( $normalized_nid ), self::RATE_NID_MAX, self::RATE_WINDOW_SEC );
                if ( ! $nid_rl['allowed'] ) {
                    $this->log_failure( 'rate_limited_nid', $wp_user_id, 0 );
                    throw $this->uniform_failure();
                }
            }
        } catch ( BookingException $e ) {
            throw $e;
        } catch ( Throwable ) {
            $this->log_failure( 'rate_limit_key_failed', $wp_user_id, 0 );
            throw $this->uniform_failure();
        }
    }

    /**
     * @return array{prepared: bool}
     * @throws BookingException Refuses with the shared proof failure response.
     */
    public function prepare_booking_clinic(
        int $wp_user_id,
        int $clinician_id,
        string $slot_date,
        string $slot_time,
        int $slot_id,
        int $location_id,
        ?int $now = null,
        ?string $session_token = null
    ): array {
        if ( 0 !== $this->db->tx_depth() ) {
            throw $this->uniform_failure();
        }
        $now_ts = $now ?? time();
        $token  = $session_token ?? wp_get_session_token();
        if ( $wp_user_id <= 0 || $clinician_id <= 0 || $slot_id <= 0 || $location_id <= 0
            || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $slot_date )
            || 1 !== preg_match( '/^\d{2}:\d{2}$/', $slot_time )
            || '' === $token
            || ! $this->access->is_pure_patient_actor( $wp_user_id ) ) {
            throw $this->uniform_failure();
        }

        try {
            $slot = $this->db->fetchRow(
                'SELECT id, clinic_id, clinician_id, location_id, slot_date, slot_time, is_open, capacity, booked_count, held_count'
                . ' FROM ' . $this->db->table( 'cpms_schedule_slots' ) . ' WHERE id = %d LIMIT 1',
                [ $slot_id ]
            );
            if ( null === $slot || (int) $slot['clinician_id'] !== $clinician_id
                || (int) $slot['location_id'] !== $location_id
                || (string) $slot['slot_date'] !== $slot_date
                || substr( (string) $slot['slot_time'], 0, 5 ) !== $slot_time
                || 1 !== (int) $slot['is_open']
                || (int) $slot['capacity'] <= (int) $slot['booked_count'] + (int) $slot['held_count'] ) {
                throw $this->uniform_failure();
            }
            $availability = App::bookingService()->quote( $clinician_id, $slot_date, $slot_time, $slot_id, $location_id );
            if ( true !== ( $availability['available'] ?? false ) ) {
                throw $this->uniform_failure();
            }
            $clinic_id = (int) $slot['clinic_id'];
            $clinic    = $this->db->fetchRow(
                'SELECT c.id, c.organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' c'
                . ' INNER JOIN ' . $this->db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id'
                . " WHERE c.id = %d AND c.status = 'active' AND o.status = 'active' LIMIT 1",
                [ $clinic_id ]
            );
            $clinician = $this->db->fetchRow(
                'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE id = %d AND is_active = 1 LIMIT 1',
                [ $clinician_id ]
            );
            $location  = $this->db->fetchRow(
                'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
                [ $location_id, $clinic_id ]
            );
            if ( null === $clinic || null === $clinician || null === $location
                || ! ( new MembershipRepository( $this->db ) )->clinician_participates_in( $clinician_id, $clinic_id )
                || ! ( new PublicClinicDirectory() )->is_listed( $clinic_id )
                || ! ( new PublicClinicDirectory() )->may_see_clinic( $clinic_id, null, true ) ) {
                throw $this->uniform_failure();
            }

            $account = $this->logins->find_account_by_user_id( $wp_user_id );
            $mobile  = MobileValidator::normalize( (string) ( $account['mobile'] ?? '' ) );
            if ( null === $account || PatientLoginRepository::STATE_ACTIVE !== (string) ( $account['state'] ?? '' )
                || null === $mobile || ! $this->proofs->has_valid_mobile_proof( $wp_user_id, $mobile, $now_ts, $token ) ) {
                throw $this->uniform_failure();
            }

            $target_ids = $this->access->proved_patient_ids( $wp_user_id, $clinic_id, $now_ts, $token );
            foreach ( $target_ids as $target_id ) {
                $target = $this->db->fetchRow(
                    'SELECT id, mobile, status FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d AND clinic_id = %d LIMIT 1',
                    [ (int) $target_id, $clinic_id ]
                );
                if ( null !== $target && 'active' === (string) $target['status']
                    && MobileValidator::normalize( (string) $target['mobile'] ) === $mobile ) {
                    $binding = $this->logins->find_binding( $wp_user_id, $clinic_id, (int) $target['id'], true );
                    if ( null !== $binding && $this->stamp_prepared_clinic( $wp_user_id, $clinic_id, (int) $target['id'], (int) $binding['id'], (string) $binding['verified_at'], $now_ts, $token ) ) {
                        return [ 'prepared' => true ];
                    }
                }
            }

            $source_ids = $this->access->proved_patient_ids( $wp_user_id, null, $now_ts, $token );
            $source_ids = array_values( array_unique( array_filter( array_map( 'intval', $source_ids ), static fn ( int $id ): bool => $id > 0 ) ) );
            if ( [] === $source_ids ) {
                throw $this->uniform_failure();
            }
            $marks       = implode( ',', array_fill( 0, count( $source_ids ), '%d' ) );
            $source_rows = $this->db->fetchAll(
                'SELECT id, clinic_id, mobile, national_id, first_name, last_name, birth_date, status'
                . ' FROM ' . $this->db->table( 'cpms_patients' ) . " WHERE id IN ({$marks}) ORDER BY id",
                $source_ids
            );
            $candidates  = [];
            foreach ( $source_rows as $source_row ) {
                $source_mobile = MobileValidator::normalize( (string) ( $source_row['mobile'] ?? '' ) );
                $national_id   = NationalIdValidator::exact_ascii_digits( (string) ( $source_row['national_id'] ?? '' ) );
                if ( (int) $source_row['clinic_id'] === $clinic_id || 'active' !== (string) $source_row['status']
                    || $source_mobile !== $mobile || null === $national_id || ! NationalIdValidator::isValid( $national_id ) ) {
                    continue;
                }
                $candidates[] = $source_row;
            }
            if ( [] === $candidates ) {
                throw $this->uniform_failure();
            }
            $source        = $candidates[0];
            $copied_fields = [ 'first_name', 'last_name', 'mobile', 'national_id', 'birth_date' ];
            foreach ( array_slice( $candidates, 1 ) as $candidate ) {
                foreach ( $copied_fields as $field ) {
                    if ( ( $candidate[ $field ] ?? null ) !== ( $source[ $field ] ?? null ) ) {
                        throw $this->uniform_failure();
                    }
                }
            }
            $retry_rows = $this->db->fetchAll(
                'SELECT id, mobile, national_id, status FROM ' . $this->db->table( 'cpms_patients' )
                . ' WHERE clinic_id = %d AND (mobile = %s OR national_id = %s) ORDER BY id',
                [ $clinic_id, $mobile, (string) $source['national_id'] ]
            );
            if ( 1 === count( $retry_rows ) && 'active' === (string) $retry_rows[0]['status']
                && MobileValidator::normalize( (string) $retry_rows[0]['mobile'] ) === $mobile
                && NationalIdValidator::exact_ascii_digits( (string) $retry_rows[0]['national_id'] ) === NationalIdValidator::exact_ascii_digits( (string) $source['national_id'] ) ) {
                $retry_patient_id = (int) $retry_rows[0]['id'];
                $retry_owners     = $this->db->fetchAll(
                    'SELECT wp_user_id FROM ' . $this->db->table( 'cpms_patient_user_links' ) . ' WHERE clinic_id = %d AND patient_id = %d',
                    [ $clinic_id, $retry_patient_id ]
                );
                $owner_match      = true;
                foreach ( $retry_owners as $retry_owner ) {
                    if ( $wp_user_id !== (int) $retry_owner['wp_user_id'] ) {
                        $owner_match = false;
                    }
                }
                $retry_binding = $this->logins->find_binding( $wp_user_id, $clinic_id, $retry_patient_id, true );
                if ( $owner_match && null !== $retry_binding
                    && $this->stamp_prepared_clinic( $wp_user_id, $clinic_id, $retry_patient_id, (int) $retry_binding['id'], (string) $retry_binding['verified_at'], $now_ts, $token ) ) {
                    return [ 'prepared' => true ];
                }
            }

            /** @var array{patient_id: int, binding_id: int, verified_at: string} $result */
            $result = $this->db->transactional(
                function () use ( $wp_user_id, $clinic_id, $clinician_id, $slot_id, $location_id, $slot_date, $slot_time, $mobile, $source, $source_ids, $marks, $now_ts, $token ): array {
                    $account = $this->logins->find_account_by_user_id( $wp_user_id, true );
                    if ( null === $account || PatientLoginRepository::STATE_ACTIVE !== (string) $account['state']
                        || MobileValidator::normalize( (string) $account['mobile'] ) !== $mobile ) {
                        throw new RuntimeException( 'account_rejected' );
                    }
                    $clinic_ids = array_values( array_unique( [ $clinic_id, (int) $source['clinic_id'] ] ) );
                    sort( $clinic_ids, SORT_NUMERIC );
                    $clinic_rows = $this->db->fetchAllForUpdate(
                        'SELECT c.id, c.organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' c'
                        . ' INNER JOIN ' . $this->db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id'
                        . ' WHERE c.id IN (' . implode( ',', array_fill( 0, count( $clinic_ids ), '%d' ) ) . ") AND c.status = 'active' AND o.status = 'active' ORDER BY c.id",
                        $clinic_ids
                    );
                    if ( count( $clinic_rows ) !== count( $clinic_ids ) ) {
                        throw new RuntimeException( 'clinic_rejected' );
                    }
                    $locked_clinician = $this->db->fetchRowForUpdate(
                        'SELECT id FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE id = %d AND is_active = 1 LIMIT 1',
                        [ $clinician_id ]
                    );
                    $locked_location  = $this->db->fetchRowForUpdate(
                        'SELECT id FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
                        [ $location_id, $clinic_id ]
                    );
                    if ( null === $locked_clinician || null === $locked_location
                        || ! ( new MembershipRepository( $this->db ) )->clinician_participates_in( $clinician_id, $clinic_id )
                        || ! ( new PublicClinicDirectory() )->is_listed( $clinic_id ) ) {
                        throw new RuntimeException( 'target_lifecycle_rejected' );
                    }
                    $locked_source_rows = $this->db->fetchAllForUpdate(
                        'SELECT id, clinic_id, mobile, national_id, first_name, last_name, birth_date, status'
                        . ' FROM ' . $this->db->table( 'cpms_patients' ) . " WHERE id IN ({$marks}) ORDER BY id ASC",
                        $source_ids
                    );
                    $proved_locked_ids  = array_map( 'intval', $this->access->proved_patient_ids( $wp_user_id, null, $now_ts, $token ) );
                    if ( ! $this->proofs->has_valid_mobile_proof( $wp_user_id, $mobile, $now_ts, $token ) ) {
                        throw new RuntimeException( 'source_rejected' );
                    }
                    $locked_candidates = [];
                    foreach ( $locked_source_rows as $row ) {
                        $locked_mobile      = MobileValidator::normalize( (string) ( $row['mobile'] ?? '' ) );
                        $locked_national_id = NationalIdValidator::exact_ascii_digits( (string) ( $row['national_id'] ?? '' ) );
                        if ( ! in_array( (int) $row['id'], $proved_locked_ids, true )
                            || (int) $row['clinic_id'] === $clinic_id || 'active' !== (string) $row['status']
                            || $locked_mobile !== $mobile || null === $locked_national_id
                            || ! NationalIdValidator::isValid( $locked_national_id ) ) {
                            continue;
                        }
                        $locked_candidates[] = $row;
                    }
                    if ( [] === $locked_candidates ) {
                        throw new RuntimeException( 'source_rejected' );
                    }
                    $locked_source = $locked_candidates[0];
                    foreach ( array_slice( $locked_candidates, 1 ) as $candidate ) {
                        foreach ( [ 'first_name', 'last_name', 'mobile', 'national_id', 'birth_date' ] as $field ) {
                            if ( ( $candidate[ $field ] ?? null ) !== ( $locked_source[ $field ] ?? null ) ) {
                                throw new RuntimeException( 'source_ambiguous' );
                            }
                        }
                    }
                    $source         = $locked_source;
                    $persisted_slot = $this->db->fetchRowForUpdate(
                        'SELECT id, clinic_id, clinician_id, location_id, slot_date, slot_time, is_open, capacity, booked_count, held_count'
                        . ' FROM ' . $this->db->table( 'cpms_schedule_slots' ) . ' WHERE id = %d LIMIT 1',
                        [ $slot_id ]
                    );
                    if ( null === $persisted_slot || (int) $persisted_slot['clinic_id'] !== $clinic_id
                        || (int) $persisted_slot['clinician_id'] !== $clinician_id || (int) $persisted_slot['location_id'] !== $location_id
                        || (string) $persisted_slot['slot_date'] !== $slot_date || substr( (string) $persisted_slot['slot_time'], 0, 5 ) !== $slot_time
                        || 1 !== (int) $persisted_slot['is_open']
                        || (int) $persisted_slot['capacity'] <= (int) $persisted_slot['booked_count'] + (int) $persisted_slot['held_count'] ) {
                        throw new RuntimeException( 'slot_rejected' );
                    }
                    $target_rows = $this->db->fetchAllForUpdate(
                        'SELECT id, clinic_id, mobile, national_id, first_name, last_name, birth_date, status, identity_id'
                        . ' FROM ' . $this->db->table( 'cpms_patients' )
                        . ' WHERE clinic_id = %d AND (mobile = %s OR national_id = %s) ORDER BY id',
                        [ $clinic_id, $mobile, (string) $source['national_id'] ]
                    );
                    if ( count( $target_rows ) > 1 ) {
                        throw new RuntimeException( 'target_ambiguous' );
                    }
                    $patient_id = 0;
                    if ( [] !== $target_rows ) {
                        $patient = $target_rows[0];
                        if ( 'active' !== (string) $patient['status']
                            || MobileValidator::normalize( (string) $patient['mobile'] ) !== $mobile
                            || NationalIdValidator::exact_ascii_digits( (string) $patient['national_id'] ) !== NationalIdValidator::exact_ascii_digits( (string) $source['national_id'] ) ) {
                            throw new RuntimeException( 'target_conflict' );
                        }
                        $owners = $this->db->fetchAllForUpdate(
                            'SELECT wp_user_id FROM ' . $this->db->table( 'cpms_patient_user_links' ) . ' WHERE clinic_id = %d AND patient_id = %d ORDER BY wp_user_id',
                            [ $clinic_id, (int) $patient['id'] ]
                        );
                        foreach ( $owners as $owner ) {
                            if ( (int) $owner['wp_user_id'] !== $wp_user_id ) {
                                throw new RuntimeException( 'owner_conflict' );
                            }
                        }
                        $patient_id = (int) $patient['id'];
                    } else {
                        $license_decision = App::licenseGate()->assert( LicenseGate::OP_PATIENT_CREATE, [ 'clinic_id' => $clinic_id ] );
                        if ( ! $license_decision->allowed || ( new DemoLimits( $this->db ) )->patientCapReached() ) {
                            throw DemoLimits::refusal();
                        }
                        $now_sql  = $this->db->nowUtcSql();
                        $inserted = $this->db->insert(
                            'cpms_patients',
                            [
                                'clinic_id'   => $clinic_id,
                                'mrn'         => $this->prepare_clinic_mrn( $clinic_id ),
                                'first_name'  => $source['first_name'],
                                'last_name'   => $source['last_name'],
                                'mobile'      => $mobile,
                                'national_id' => $source['national_id'],
                                'birth_date'  => $source['birth_date'],
                                'status'      => 'active',
                                'created_at'  => $now_sql,
                                'updated_at'  => $now_sql,
                            ]
                        );
                        if ( ! $inserted || $this->db->wpdb_last_insert_id() <= 0 ) {
                            throw new RuntimeException( 'patient_insert_failed' );
                        }
                        $patient_id = $this->db->wpdb_last_insert_id();
                    }
                    $identity_id     = $this->identity_activator->activate_for_new_patient( $clinic_id, $patient_id, $mobile, $wp_user_id );
                    $organization_id = 0;
                    foreach ( $clinic_rows as $clinic_row ) {
                        if ( $clinic_id === (int) $clinic_row['id'] ) {
                            $organization_id = (int) $clinic_row['organization_id'];
                            break;
                        }
                    }
                    if ( $organization_id <= 0 ) {
                        throw new RuntimeException( 'organization_rejected' );
                    }
                    if ( ! $this->identity_repo->user_link_exists( $identity_id, $wp_user_id ) ) {
                        $this->identity_service->link_user( $organization_id, $identity_id, $wp_user_id, $mobile );
                    }
                    if ( ! $this->identity_repo->user_link_exists( $identity_id, $wp_user_id ) ) {
                        throw new RuntimeException( 'identity_link_failed' );
                    }
                    $this->ensure_patient_user_link( $clinic_id, $patient_id, $wp_user_id, $mobile );
                    $existing_binding = $this->logins->find_binding( $wp_user_id, $clinic_id, $patient_id, false, true );
                    if ( null !== $existing_binding && PatientLoginRepository::STATE_CLOSED === (string) $existing_binding['state'] ) {
                        throw new RuntimeException( 'closed_binding' );
                    }
                    $verified_at = $this->db->nowUtcSql();
                    $binding     = $this->logins->upsert_active_binding( $wp_user_id, $clinic_id, $patient_id, $verified_at );
                    if ( (int) ( $binding['id'] ?? 0 ) <= 0 || '' === (string) ( $binding['verified_at'] ?? '' ) ) {
                        throw new RuntimeException( 'binding_failed' );
                    }
                    $audit_id = $this->audit->log(
                        'PATIENT_BINDING_PROMOTED',
                        [ 'wp_user_id' => $wp_user_id, 'role' => 'patient' ],
                        'patient_login_binding',
                        (int) $binding['id'],
                        $patient_id,
                        null,
                        [ 'source' => 'prepare_booking_clinic', 'state' => PatientLoginRepository::STATE_ACTIVE ],
                        [ 'clinic_id' => $clinic_id, 'source_clinic_id' => (int) $source['clinic_id'] ],
                        $clinic_id
                    );
                    if ( $audit_id <= 0 ) {
                        throw new RuntimeException( 'audit_failed' );
                    }

                    return [ 'patient_id' => $patient_id, 'binding_id' => (int) $binding['id'], 'verified_at' => (string) $binding['verified_at'] ];
                }
            );
            if ( ! $this->stamp_prepared_clinic( $wp_user_id, $clinic_id, $result['patient_id'], $result['binding_id'], $result['verified_at'], $now_ts, $token ) ) {
                throw $this->uniform_failure();
            }

            return [ 'prepared' => true ];
        } catch ( Throwable ) {
            throw $this->uniform_failure();
        }
    }

    private function prepare_clinic_mrn( int $clinic_id ): string {
        for ( $attempt = 0; $attempt < 5; $attempt++ ) {
            $mrn = 'MR-' . gmdate( 'ymd' ) . '-' . strtoupper( substr( bin2hex( random_bytes( 4 ) ), 0, 5 ) );
            if ( 0 === (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE clinic_id = %d AND mrn = %s',
                [ $clinic_id, $mrn ]
            ) ) {
                return $mrn;
            }
        }
        throw $this->uniform_failure();
    }

    private function stamp_prepared_clinic( int $wp_user_id, int $clinic_id, int $patient_id, int $binding_id, string $verified_at, int $now_ts, string $token ): bool {
        $manager = \WP_Session_Tokens::get_instance( $wp_user_id );
        $session = $manager->get( $token );
        if ( ! is_array( $session ) || ! $this->proofs->record_binding_proof( $wp_user_id, $clinic_id, $patient_id, $binding_id, $verified_at, $now_ts, $token ) ) {
            return false;
        }
        $session = $manager->get( $token );
        if ( ! is_array( $session ) ) {
            return false;
        }
        $merged = array_merge( $session, App::patient_session_scope()->session_marker_for( $wp_user_id, $clinic_id ) );
        $manager->update( $token, $merged );
        $stored = $manager->get( $token );

        return is_array( $stored )
            && (int) ( $stored[ PatientSessionScope::SESSION_CLINIC_KEY ] ?? 0 ) === $clinic_id;
    }

    private function ensure_patient_user_link( int $clinic_id, int $patient_id, int $wp_user_id, string $mobile ): void {
        $existing = $this->db->fetch_all_strict(
            'SELECT id FROM ' . $this->db->table( 'cpms_patient_user_links' )
            . ' WHERE clinic_id = %d AND patient_id = %d AND wp_user_id = %d'
            . ' LIMIT 1 FOR UPDATE',
            [ $clinic_id, $patient_id, $wp_user_id ]
        );
        if ( [] === $existing ) {
            $inserted = $this->db->insert(
                'cpms_patient_user_links',
                [
                    'clinic_id'      => $clinic_id,
                    'patient_id'     => $patient_id,
                    'wp_user_id'     => $wp_user_id,
                    'mobile_at_link' => $mobile,
                    'is_primary'     => 0,
                    'linked_at'      => $this->db->nowUtcSql(),
                ]
            );
            if ( ! $inserted ) {
                throw new RuntimeException( 'patient_user_link_insert_failed' );
            }
        }

        $confirmed = $this->db->fetch_all_strict(
            'SELECT id FROM ' . $this->db->table( 'cpms_patient_user_links' )
            . ' WHERE clinic_id = %d AND patient_id = %d AND wp_user_id = %d'
            . ' LIMIT 1',
            [ $clinic_id, $patient_id, $wp_user_id ]
        );
        if ( [] === $confirmed ) {
            throw new RuntimeException( 'patient_user_link_postcondition_failed' );
        }
    }

    private function uniform_failure(): BookingException {
        return new BookingException(
            PatientAccess::PROOF_FAILED_CODE,
            PatientAccess::PROOF_FAILED_MESSAGE,
            403
        );
    }

    private function log_failure( string $category, int $wp_user_id, int $clinic_id ): void {
        $this->op->warning(
            'patient.two_proof_rejected',
            [
                'category'   => $category,
                'wp_user_id' => $wp_user_id,
                'clinic_id'  => $clinic_id,
            ]
        );
    }
}
