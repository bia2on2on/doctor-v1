<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Backup;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Infrastructure\Db\CpmsDb;
use WP_Session_Tokens;
use WP_User;

/**
 * Restore-side WP user and ID-policy component (M2).
 *
 * Guarantees:
 *  - Decides per user: `create`, `already_same_person`, or `refuse`.
 *  - Never overwrites, demotes, or re-passwords existing users.
 *  - Created users get a NEW id from the WordPress user API (no explicit ID);
 *    the caller receives old => new ids and completes the restore map before
 *    any reference is remapped.
 *  - Created users receive an unusable password sentinel (`!`), zero
 *    application passwords, zero sessions, and only the 5 allowed `cpms_*`
 *    roles (never `administrator` or arbitrary WordPress roles).
 *  - Fails closed on any ID, login, or email collision, duplicate snapshot
 *    record, or disallowed role before mutating any target user.
 */
final class WpUserRestorePolicy {

    public const DECISION_CREATE              = 'create';
    public const DECISION_ALREADY_SAME_PERSON = 'already_same_person';
    public const DECISION_REFUSE              = 'refuse';

    /**
     * Non-hash password sentinel rejected by WordPress `wp_check_password()`.
     */
    public const UNUSABLE_PASSWORD_SENTINEL = '!';

    /** Usermeta journal of a created user: the snapshot (source) id it was restored from. */
    public const SOURCE_ID_META = 'cpms_restore_source_id';

    /**
     * Closed set of roles permitted for restored CPMS-referenced users.
     *
     * @var list<string>
     */
    public const ALLOWED_CPMS_ROLES = [
        RolesAndCapabilities::ROLE_PATIENT,
        RolesAndCapabilities::ROLE_SECRETARY,
        RolesAndCapabilities::ROLE_DOCTOR,
        RolesAndCapabilities::ROLE_ACCOUNTANT,
        RolesAndCapabilities::ROLE_MANAGER,
    ];

    public function __construct( private readonly CpmsDb $db ) {
    }

    /**
     * Evaluates a single snapshot user record against the current target `wp_users`.
     *
     * @param array<string, mixed> $snapshot_user Exported snapshot user entry.
     *
     * @return array{decision: string, error_code: ?string, reason: string, user: array<string, mixed>, existing_id: ?int}
     */
    public function evaluate_user( array $snapshot_user ): array {
        $id    = is_int( $snapshot_user['ID'] ?? null ) ? $snapshot_user['ID'] : 0;
        $login = is_string( $snapshot_user['user_login'] ?? null ) ? trim( $snapshot_user['user_login'] ) : '';
        $email = is_string( $snapshot_user['user_email'] ?? null ) ? trim( $snapshot_user['user_email'] ) : '';
        $roles = $this->normalize_roles( $snapshot_user['roles'] ?? null );

        if ( $id <= 0 || '' === $login || '' === $email || null === $roles ) {
            return [
                'decision'    => self::DECISION_REFUSE,
                'error_code'  => 'RESTORE_USER_SNAPSHOT_INVALID',
                'reason'      => 'Snapshot user entry is missing required ID, login, email, or roles.',
                'user'        => $snapshot_user,
                'existing_id' => null,
            ];
        }

        $users_table = $this->db->wpdb()->users;
        $by_id_rows  = $this->db->fetch_all_strict(
            'SELECT ID, user_login, user_email FROM %i WHERE ID = %d LIMIT 1',
            [ $users_table, $id ]
        );
        $by_login    = $this->db->fetch_all_strict(
            'SELECT ID, user_login, user_email FROM %i WHERE LOWER(user_login) = LOWER(%s) LIMIT 2',
            [ $users_table, $login ]
        );
        $by_email    = $this->db->fetch_all_strict(
            'SELECT ID, user_login, user_email FROM %i WHERE LOWER(user_email) = LOWER(%s) LIMIT 2',
            [ $users_table, $email ]
        );

        if ( [] !== $by_id_rows ) {
            $existing       = $by_id_rows[0];
            $existing_login = trim( (string) ( $existing['user_login'] ?? '' ) );
            $existing_email = trim( (string) ( $existing['user_email'] ?? '' ) );
            $same_login     = strtolower( $existing_login ) === strtolower( $login );
            $same_email     = strtolower( $existing_email ) === strtolower( $email );

            $login_points_elsewhere = false;
            foreach ( $by_login as $row ) {
                if ( (int) ( $row['ID'] ?? 0 ) !== $id ) {
                    $login_points_elsewhere = true;
                }
            }
            $email_points_elsewhere = false;
            foreach ( $by_email as $row ) {
                if ( (int) ( $row['ID'] ?? 0 ) !== $id ) {
                    $email_points_elsewhere = true;
                }
            }

            if ( ! $same_login || ! $same_email || $login_points_elsewhere || $email_points_elsewhere ) {
                return [
                    'decision'    => self::DECISION_REFUSE,
                    'error_code'  => 'RESTORE_USER_ID_COLLISION',
                    'reason'      => 'Target WP user ID already belongs to a different person.',
                    'user'        => $snapshot_user,
                    'existing_id' => $id,
                ];
            }

            $disallowed = $this->first_disallowed_role( $roles );
            if ( null !== $disallowed || [] === $roles ) {
                return [
                    'decision'    => self::DECISION_REFUSE,
                    'error_code'  => 'RESTORE_USER_DISALLOWED_ROLE',
                    'reason'      => 'Snapshot user carries a disallowed role; only the 5 cpms_* roles are allowed.',
                    'user'        => $snapshot_user,
                    'existing_id' => $id,
                ];
            }

            return [
                'decision'    => self::DECISION_ALREADY_SAME_PERSON,
                'error_code'  => null,
                'reason'      => 'Existing target WP user matches ID, login, and email.',
                'user'        => $snapshot_user,
                'existing_id' => $id,
            ];
        }

        if ( [] !== $by_login ) {
            return [
                'decision'    => self::DECISION_REFUSE,
                'error_code'  => 'RESTORE_USER_LOGIN_COLLISION',
                'reason'      => 'Target WP user_login already belongs to a different user ID.',
                'user'        => $snapshot_user,
                'existing_id' => (int) ( $by_login[0]['ID'] ?? 0 ),
            ];
        }

        if ( [] !== $by_email ) {
            return [
                'decision'    => self::DECISION_REFUSE,
                'error_code'  => 'RESTORE_USER_EMAIL_COLLISION',
                'reason'      => 'Target WP user_email already belongs to a different user ID.',
                'user'        => $snapshot_user,
                'existing_id' => (int) ( $by_email[0]['ID'] ?? 0 ),
            ];
        }

        $disallowed = $this->first_disallowed_role( $roles );
        if ( null !== $disallowed || [] === $roles ) {
            return [
                'decision'    => self::DECISION_REFUSE,
                'error_code'  => 'RESTORE_USER_DISALLOWED_ROLE',
                'reason'      => 'Snapshot user carries a disallowed role; only the 5 cpms_* roles are allowed.',
                'user'        => $snapshot_user,
                'existing_id' => null,
            ];
        }

        return [
            'decision'    => self::DECISION_CREATE,
            'error_code'  => null,
            'reason'      => 'Target has no conflicting user; safe to create through the WordPress user API.',
            'user'        => $snapshot_user,
            'existing_id' => null,
        ];
    }

    /**
     * Validates an entire snapshot and builds a fail-closed restore plan.
     *
     * @param array<string, mixed> $snapshot Verified WP user snapshot payload.
     *
     * @return list<array{decision: string, error_code: ?string, reason: string, user: array<string, mixed>, existing_id: ?int}>
     */
    public function plan( array $snapshot ): array {
        $users = $snapshot['users'] ?? null;
        if ( ! is_array( $users ) ) {
            throw BackupException::of(
                'RESTORE_USER_SNAPSHOT_INVALID',
                'WP user snapshot users list is missing.'
            );
        }

        $seen_ids    = [];
        $seen_logins = [];
        $seen_emails = [];
        $plan        = [];

        foreach ( $users as $entry ) {
            if ( ! is_array( $entry ) ) {
                throw BackupException::of(
                    'RESTORE_USER_SNAPSHOT_INVALID',
                    'WP user snapshot contains a non-array user entry.'
                );
            }

            $eval = $this->evaluate_user( $entry );
            if ( self::DECISION_REFUSE === $eval['decision'] ) {
                throw BackupException::of(
                    (string) ( $eval['error_code'] ?? 'RESTORE_USER_REFUSED' ),
                    $eval['reason'],
                    [ 'wp_user_id' => (int) ( $entry['ID'] ?? 0 ) ]
                );
            }

            $id        = (int) $entry['ID'];
            $login_key = strtolower( trim( (string) $entry['user_login'] ) );
            $email_key = strtolower( trim( (string) $entry['user_email'] ) );

            if ( isset( $seen_ids[ $id ] ) || isset( $seen_logins[ $login_key ] ) || isset( $seen_emails[ $email_key ] ) ) {
                throw BackupException::of(
                    'RESTORE_USER_SNAPSHOT_DUPLICATE',
                    'WP user snapshot contains duplicate ID, login, or email entries.',
                    [ 'wp_user_id' => $id ]
                );
            }
            $seen_ids[ $id ]           = true;
            $seen_logins[ $login_key ] = true;
            $seen_emails[ $email_key ] = true;

            $plan[] = $eval;
        }

        return $plan;
    }

    /**
     * Applies a validated plan: creates missing users through the WordPress user API
     * (new ids) with unusable passwords, while leaving `already_same_person` users untouched.
     *
     * @param list<array{decision: string, error_code: ?string, reason: string, user: array<string, mixed>, existing_id: ?int}> $plan Validated restore plan.
     * @param array<int, int> $assigned old id => new id, one entry per created user.
     *
     * @return array{created: int, preserved: int}
     */
    public function apply_plan( array $plan, array &$assigned = [] ): array {
        foreach ( $plan as $step ) {
            if ( self::DECISION_REFUSE === $step['decision'] ) {
                throw BackupException::of(
                    (string) ( $step['error_code'] ?? 'RESTORE_USER_REFUSED' ),
                    $step['reason']
                );
            }
        }

        $created    = 0;
        $preserved  = 0;
        $was_strict = $this->db->is_strict();
        $this->db->setStrict( true );
        try {
            foreach ( $plan as $step ) {
                if ( self::DECISION_ALREADY_SAME_PERSON === $step['decision'] ) {
                    ++$preserved;
                    continue;
                }

                if ( self::DECISION_CREATE !== $step['decision'] ) {
                    throw BackupException::of( 'RESTORE_USER_REFUSED', 'Unsupported WP user restore decision.' );
                }

                $this->create_user_through_wp_api( $step['user'], $assigned );
                ++$created;
            }
        } finally {
            $this->db->setStrict( $was_strict );
        }

        return [
            'created'   => $created,
            'preserved' => $preserved,
        ];
    }

    /**
     * Creates a WP user through `wp_insert_user()` WITHOUT an explicit ID (WordPress treats a
     * supplied ID as an update), then gives it an unusable password, zero sessions, zero
     * application passwords, and allowlisted CPMS roles/meta. The new id is recorded in
     * `$assigned` as soon as WordPress returns it, so a later failure still reports it.
     *
     * @param array<string, mixed> $snapshot_user Exported snapshot user entry.
     * @param array<int, int>      $assigned      old id => new id (written here).
     */
    private function create_user_through_wp_api( array $snapshot_user, array &$assigned ): void {
        $old_id         = (int) $snapshot_user['ID'];
        $this->clear_orphan_credentials( $old_id );
        $login          = substr( trim( (string) $snapshot_user['user_login'] ), 0, 60 );
        $email          = substr( trim( (string) $snapshot_user['user_email'] ), 0, 100 );
        $raw_nicename   = is_string( $snapshot_user['user_nicename'] ?? null ) ? trim( $snapshot_user['user_nicename'] ) : '';
        $nicename       = substr( '' !== $raw_nicename ? $raw_nicename : sanitize_title( $login ), 0, 50 );
        $url            = substr( is_string( $snapshot_user['user_url'] ?? null ) ? $snapshot_user['user_url'] : '', 0, 100 );
        $raw_registered = is_string( $snapshot_user['user_registered'] ?? null ) ? trim( $snapshot_user['user_registered'] ) : '';
        $registered     = ( '' !== $raw_registered && '0000-00-00 00:00:00' !== $raw_registered )
            ? $raw_registered
            : $this->db->nowUtcSql();
        $status         = is_int( $snapshot_user['user_status'] ?? null ) ? $snapshot_user['user_status'] : 0;
        $display_name   = substr( is_string( $snapshot_user['display_name'] ?? null ) ? $snapshot_user['display_name'] : $login, 0, 250 );
        $roles          = $this->normalize_roles( $snapshot_user['roles'] ?? null );

        if (
            $old_id <= 0 || '' === $login || '' === $email || null === $roles || [] === $roles
            || null !== $this->first_disallowed_role( $roles )
        ) {
            throw BackupException::of( 'RESTORE_USER_DISALLOWED_ROLE', 'Refusing to create WP user with invalid payload or disallowed role.' );
        }

        // A random password satisfies WordPress (an empty one only warns); the sentinel replaces it below.
        $created = wp_insert_user(
            [
                'user_login'      => $login,
                'user_pass'       => wp_generate_password( 64, true, true ),
                'user_email'      => $email,
                'user_nicename'   => $nicename,
                'user_url'        => $url,
                'user_registered' => $registered,
                'display_name'    => $display_name,
                'role'            => $roles[0],
            ]
        );
        if ( is_wp_error( $created ) || (int) $created <= 0 ) {
            throw BackupException::of(
                'RESTORE_USER_CREATE_FAILED',
                'WordPress refused to create the restored WP user.',
                [ 'wp_user_id' => $old_id ]
            );
        }
        $id                  = (int) $created;
        $assigned[ $old_id ] = $id;

        $affected = $this->db->execute(
            'UPDATE %i SET user_pass = %s, user_activation_key = %s, user_status = %d WHERE ID = %d',
            [ $this->db->wpdb()->users, self::UNUSABLE_PASSWORD_SENTINEL, '', $status, $id ]
        );
        if ( 1 !== $affected ) {
            throw BackupException::of( 'RESTORE_USER_CREATE_FAILED', 'Failed to seal the restored WP user password.' );
        }

        clean_user_cache( $id );
        $wp_user = new WP_User( $id );
        if ( ! $wp_user->exists() ) {
            throw BackupException::of( 'RESTORE_USER_CREATE_FAILED', 'Inserted WP user could not be loaded.' );
        }

        $cap_key = $this->db->dbPrefix() . 'capabilities';
        $lvl_key = $this->db->dbPrefix() . 'user_level';
        $caps_value = array_fill_keys( $roles, true );
        update_user_meta( $id, $cap_key, $caps_value );
        $this->assert_user_meta_reads_back( $id, $cap_key, $caps_value );
        update_user_meta( $id, $lvl_key, 0 );
        $this->assert_user_meta_reads_back( $id, $lvl_key, '0' );
        // Journal (not an account key): lets teardown and step 4 find the users this restore created.
        update_user_meta( $id, self::SOURCE_ID_META, (string) $old_id );
        $this->assert_user_meta_reads_back( $id, self::SOURCE_ID_META, (string) $old_id );

        $usermeta = is_array( $snapshot_user['usermeta'] ?? null ) ? $snapshot_user['usermeta'] : [];
        foreach ( $usermeta as $meta_key => $meta_value ) {
            if ( ! is_string( $meta_key ) || ! in_array( $meta_key, WpUserSnapshotExporter::INCLUDED_META_KEYS, true ) ) {
                continue;
            }
            if ( is_scalar( $meta_value ) ) {
                update_user_meta( $id, $meta_key, (string) $meta_value );
                $this->assert_user_meta_reads_back( $id, $meta_key, (string) $meta_value );
            }
        }

        delete_user_meta( $id, '_application_passwords' );
        WP_Session_Tokens::get_instance( $id )->destroy_all();
        delete_user_meta( $id, 'session_tokens' );
        $this->assert_user_meta_absent( $id, '_application_passwords' );
        $this->assert_user_meta_absent( $id, 'session_tokens' );
        clean_user_cache( $id );
    }

    /**
     * Credential rows keyed by the snapshot id are removed when no user holds that id, so a later
     * user that takes over the id does not receive the old application passwords or sessions.
     */
    private function clear_orphan_credentials( int $old_id ): void {
        if ( $old_id <= 0 || ( new WP_User( $old_id ) )->exists() ) {
            return;
        }
        $this->db->execute(
            'DELETE FROM %i WHERE user_id = %d AND meta_key IN (%s, %s)',
            [ $this->db->wpdb()->usermeta, $old_id, '_application_passwords', 'session_tokens' ]
        );
        wp_cache_delete( $old_id, 'user_meta' );
    }

    /**
     * Reads a usermeta value back after a write; a value that differs is refused.
     *
     * @param mixed $expected
     * @throws BackupException RESTORE_USER_CREATE_FAILED
     */
    private function assert_user_meta_reads_back( int $id, string $key, mixed $expected ): void {
        if ( get_user_meta( $id, $key, true ) !== $expected ) {
            throw BackupException::of(
                'RESTORE_USER_CREATE_FAILED',
                'WP user meta write did not read back.',
                [ 'wp_user_id' => $id ]
            );
        }
    }

    /**
     * @throws BackupException RESTORE_USER_CREATE_FAILED
     */
    private function assert_user_meta_absent( int $id, string $key ): void {
        if ( metadata_exists( 'user', $id, $key ) ) {
            throw BackupException::of(
                'RESTORE_USER_CREATE_FAILED',
                'WP user meta delete did not take effect.',
                [ 'wp_user_id' => $id ]
            );
        }
    }

    /**
     * Normalizes a raw snapshot roles field into a unique list of non-empty role slugs.
     *
     * @param mixed $raw_roles Raw roles value from snapshot JSON.
     *
     * @return list<string>|null
     */
    private function normalize_roles( mixed $raw_roles ): ?array {
        if ( ! is_array( $raw_roles ) ) {
            return null;
        }
        $normalized = [];
        foreach ( $raw_roles as $role ) {
            if ( ! is_string( $role ) ) {
                return null;
            }
            $trimmed = trim( $role );
            if ( '' !== $trimmed ) {
                $normalized[] = $trimmed;
            }
        }

        return array_values( array_unique( $normalized ) );
    }

    /**
     * Returns the first role outside `ALLOWED_CPMS_ROLES`, or null if all are allowed.
     *
     * @param list<string> $roles Normalized role list.
     */
    private function first_disallowed_role( array $roles ): ?string {
        foreach ( $roles as $role ) {
            if ( ! in_array( $role, self::ALLOWED_CPMS_ROLES, true ) ) {
                return $role;
            }
        }

        return null;
    }
}
