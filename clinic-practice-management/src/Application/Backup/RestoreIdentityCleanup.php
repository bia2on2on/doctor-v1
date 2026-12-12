<?php

declare(strict_types=1);

namespace ClinicCore\Application\Backup;

use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use ClinicCore\Infrastructure\Db\CpmsDb;
use WP_Session_Tokens;
use WP_User;
use WP_User_Meta_Session_Tokens;

/** Post-import identity revocation for use under a closed restore barrier. */
final class RestoreIdentityCleanup {
    public function __construct( private readonly CpmsDb $db ) {
    }

    public function revoke(): void {
        $manager = apply_filters( 'session_token_manager', WP_User_Meta_Session_Tokens::class ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Reuse the WordPress core session backend selector.
        if ( WP_User_Meta_Session_Tokens::class !== $manager ) {
            throw BackupException::of( 'RESTORE_SESSION_MANAGER_UNSUPPORTED', 'Cannot verify custom session storage.' );
        }

        $table = $this->db->table( 'patient_logins' );
        if ( ! $this->db->query(
            'UPDATE %i SET state = %s, live_key = NULL WHERE kind = %s AND state <> %s',
            [ $table, 'closed', 'binding', 'closed' ]
        ) ) {
            throw BackupException::of( 'RESTORE_BINDING_CLOSURE_FAILED', 'Patient login closure failed.' );
        }

        WP_Session_Tokens::destroy_all_for_all_users();
        // The WordPress bulk API returns no status; check storage independently.
        if ( [] !== $this->db->fetch_all_strict(
            'SELECT 1 FROM %i WHERE meta_key = %s LIMIT 1',
            [ $this->db->wpdb()->usermeta, 'session_tokens' ]
        ) ) {
            throw BackupException::of( 'RESTORE_SESSION_REVOCATION_FAILED', 'WordPress sessions remain after revocation.' );
        }

        $this->delete_journaled_users();
    }

    /** Remove restore-created-user markers after their restore has completed successfully. */
    public function forget_journaled_users(): void {
        $table      = $this->db->wpdb()->usermeta;
        $was_strict = $this->db->is_strict();
        $this->db->setStrict( true );
        try {
            $rows = $this->db->fetchAll(
                'SELECT DISTINCT user_id AS uid FROM %i WHERE meta_key = %s',
                [ $table, WpUserRestorePolicy::SOURCE_ID_META ]
            );
        } finally {
            $this->db->setStrict( $was_strict );
        }
        $user_ids = [];
        foreach ( $rows as $row ) {
            $user_id = (int) ( $row['uid'] ?? 0 );
            if ( $user_id > 0 ) {
                $user_ids[] = $user_id;
            }
        }

        if ( ! $this->db->query(
            'DELETE FROM %i WHERE meta_key = %s',
            [ $table, WpUserRestorePolicy::SOURCE_ID_META ]
        ) ) {
            throw BackupException::of( 'RESTORE_IDENTITY_JOURNAL_CLEAR_FAILED', 'Restored WP user journal could not be cleared.' );
        }
        foreach ( $user_ids as $user_id ) {
            wp_cache_delete( $user_id, 'user_meta' );
        }

        $was_strict = $this->db->is_strict();
        $this->db->setStrict( true );
        try {
            try {
                $remaining = $this->db->fetchValue(
                    'SELECT COUNT(*) FROM %i WHERE meta_key = %s',
                    [ $table, WpUserRestorePolicy::SOURCE_ID_META ]
                );
            } catch ( \Throwable ) {
                throw BackupException::of(
                    'RESTORE_IDENTITY_JOURNAL_CLEAR_FAILED',
                    'Restored WP user journal count read failed.'
                );
            }
        } finally {
            $this->db->setStrict( $was_strict );
        }
        if ( null === $remaining ) {
            throw BackupException::of( 'RESTORE_IDENTITY_JOURNAL_CLEAR_FAILED', 'Restored WP user journal count read failed.' );
        }
        if ( 0 !== (int) $remaining ) {
            throw BackupException::of( 'RESTORE_IDENTITY_JOURNAL_CLEAR_FAILED', 'Restored WP user journal remains after completion.' );
        }
    }

    /**
     * Deletes the non-administrator users that a restore created (journaled with SOURCE_ID_META).
     * Administrators and users without the journal are left as they are.
     *
     * @throws BackupException RESTORE_IDENTITY_DELETE_FAILED
     */
    private function delete_journaled_users(): void {
        $rows = $this->db->fetch_all_strict(
            'SELECT DISTINCT user_id AS uid FROM %i WHERE meta_key = %s',
            [ $this->db->wpdb()->usermeta, WpUserRestorePolicy::SOURCE_ID_META ]
        );
        if ( ! function_exists( 'wp_delete_user' ) ) {
            // Runtime WP path: unresolvable statically (ABSPATH is a constant), as in WpUpdateBridge.
            require_once ABSPATH . 'wp-admin/includes/user.php'; // @phpstan-ignore requireOnce.fileNotFound
        }
        foreach ( $rows as $row ) {
            $uid = (int) ( $row['uid'] ?? 0 );
            if ( $uid <= 0 ) {
                continue;
            }
            $user = new WP_User( $uid );
            if ( ! $user->exists() || in_array( 'administrator', (array) $user->roles, true ) ) {
                continue;
            }
            if ( ! wp_delete_user( $uid ) ) {
                throw BackupException::of(
                    'RESTORE_IDENTITY_DELETE_FAILED',
                    'Restored WP user could not be deleted.',
                    [ 'wp_user_id' => $uid ]
                );
            }
        }
    }
}
