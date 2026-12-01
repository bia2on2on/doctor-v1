<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Backup;

use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use WP_Session_Tokens;
use WP_User_Meta_Session_Tokens;

/**
 * Restore-side validation and recomputation for `cpms_patient_logins.account_key` (M3).
 *
 * In `cpms_patient_logins` (Migration 0032 / `PatientLoginRepository`):
 *  - `kind='account'` rows derive `account_key = wp_user_id` (unique index `u_pl_account`)
 *    and keep `live_key = NULL`.
 *  - `kind='binding'` rows keep `account_key = NULL` and must be closed
 *    (`state='closed', live_key=NULL`) on restore.
 *
 * Fails closed before mutating any row when an account row has a mismatched
 * `account_key`, a binding row carries a non-null `account_key`, or any row
 * references a `wp_user_id` missing from `wp_users`.
 */
final class RestorePatientLoginKeyValidator {

    public function __construct( private readonly CpmsDb $db ) {
    }

    /**
     * Validates `cpms_patient_logins` WP-user bindings and recomputes keys on restore.
     *
     * @return array{table_present: bool, accounts_verified: int, accounts_recomputed: int, bindings_closed: int}
     */
    public function validate_and_recompute(): array {
        $table      = $this->db->table( 'cpms_patient_logins' );
        $table_rows = $this->db->fetch_all_strict( 'SHOW TABLES LIKE %s', [ $table ] );
        if ( [] === $table_rows ) {
            return [
                'table_present'       => false,
                'accounts_verified'   => 0,
                'accounts_recomputed' => 0,
                'bindings_closed'     => 0,
            ];
        }

        $rows = $this->db->fetch_all_strict(
            'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i ORDER BY id ASC',
            [ $table ]
        );
        if ( [] === $rows ) {
            return [
                'table_present'       => true,
                'accounts_verified'   => 0,
                'accounts_recomputed' => 0,
                'bindings_closed'     => 0,
            ];
        }

        $referenced_uids   = [];
        $accounts_verified = 0;
        $needs_recompute   = 0;

        foreach ( $rows as $row ) {
            $kind        = (string) ( $row['kind'] ?? '' );
            $wp_user_id  = (int) ( $row['wp_user_id'] ?? 0 );
            $account_key = $row['account_key'] ?? null;
            $live_key    = $row['live_key'] ?? null;

            if ( $wp_user_id <= 0 ) {
                throw BackupException::of(
                    'RESTORE_PATIENT_LOGIN_USER_MISSING',
                    'Patient login row has an invalid wp_user_id.'
                );
            }
            $referenced_uids[ $wp_user_id ] = true;

            if ( PatientLoginRepository::KIND_ACCOUNT === $kind ) {
                if ( null !== $account_key && (int) $account_key !== $wp_user_id ) {
                    throw BackupException::of(
                        'RESTORE_ACCOUNT_KEY_MISMATCH',
                        'Patient login account_key does not match wp_user_id.',
                        [ 'wp_user_id' => $wp_user_id ]
                    );
                }
                if ( null === $account_key || null !== $live_key ) {
                    ++$needs_recompute;
                }
                ++$accounts_verified;
                continue;
            }

            if ( PatientLoginRepository::KIND_BINDING === $kind ) {
                if ( null !== $account_key ) {
                    throw BackupException::of(
                        'RESTORE_ACCOUNT_KEY_MISMATCH',
                        'Patient login binding row unexpectedly carries a non-null account_key.',
                        [ 'wp_user_id' => $wp_user_id ]
                    );
                }
                continue;
            }

            throw BackupException::of(
                'RESTORE_ACCOUNT_KEY_MISMATCH',
                'Patient login row has an unrecognized kind.'
            );
        }

        $uid_list     = array_keys( $referenced_uids );
        $placeholders = implode( ',', array_fill( 0, count( $uid_list ), '%d' ) );
        $found_rows   = $this->db->fetch_all_strict(
            'SELECT ID FROM %i WHERE ID IN (' . $placeholders . ')',
            array_merge( [ $this->db->wpdb()->users ], $uid_list )
        );
        $found_map    = [];
        foreach ( $found_rows as $found ) {
            $found_map[ (int) ( $found['ID'] ?? 0 ) ] = true;
        }
        foreach ( $uid_list as $uid ) {
            if ( ! isset( $found_map[ $uid ] ) ) {
                throw BackupException::of(
                    'RESTORE_PATIENT_LOGIN_USER_MISSING',
                    'Restored patient login references a WP user that does not exist.',
                    [ 'wp_user_id' => $uid ]
                );
            }
        }

        $now        = $this->db->nowUtcSql();
        $was_strict = $this->db->is_strict();
        $this->db->setStrict( true );
        try {
            $bindings_closed = $this->db->execute(
                'UPDATE %i SET state = %s, live_key = NULL, updated_at = %s'
                . ' WHERE kind = %s AND (state <> %s OR live_key IS NOT NULL)',
                [
                    $table,
                    PatientLoginRepository::STATE_CLOSED,
                    $now,
                    PatientLoginRepository::KIND_BINDING,
                    PatientLoginRepository::STATE_CLOSED,
                ]
            );

            $accounts_recomputed = 0;
            if ( $needs_recompute > 0 ) {
                $accounts_recomputed = $this->db->execute(
                    'UPDATE %i SET account_key = wp_user_id, live_key = NULL, updated_at = %s'
                    . ' WHERE kind = %s AND (account_key IS NULL OR live_key IS NOT NULL)',
                    [
                        $table,
                        $now,
                        PatientLoginRepository::KIND_ACCOUNT,
                    ]
                );
            }

            return [
                'table_present'       => true,
                'accounts_verified'   => $accounts_verified,
                'accounts_recomputed' => $accounts_recomputed,
                'bindings_closed'     => $bindings_closed,
            ];
        } finally {
            $this->db->setStrict( $was_strict );
        }
    }

    /**
     * Destroys all WordPress session tokens after restore and verifies none remain.
     */
    public function clear_all_wp_sessions(): void {
        $manager = apply_filters( 'session_token_manager', WP_User_Meta_Session_Tokens::class ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Reuse the WordPress core session backend selector.
        if ( WP_User_Meta_Session_Tokens::class !== $manager ) {
            throw BackupException::of( 'RESTORE_SESSION_MANAGER_UNSUPPORTED', 'Cannot verify custom session storage.' );
        }

        WP_Session_Tokens::destroy_all_for_all_users();
        if ( [] !== $this->db->fetch_all_strict(
            'SELECT 1 FROM %i WHERE meta_key = %s LIMIT 1',
            [ $this->db->wpdb()->usermeta, 'session_tokens' ]
        ) ) {
            throw BackupException::of( 'RESTORE_SESSION_REVOCATION_FAILED', 'WordPress sessions remain after revocation.' );
        }
    }
}
