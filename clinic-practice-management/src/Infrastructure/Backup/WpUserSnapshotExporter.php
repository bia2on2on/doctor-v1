<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Backup;

use ClinicCore\Infrastructure\Db\CpmsDb;

/**
 * Exports and verifies a strictly non-secret snapshot of WP users referenced
 * by CPMS tables (`wp-users.json`).
 *
 * Security invariants:
 *  - Collects ONLY WP user IDs referenced across the 32 CPMS tables (39 WP user
 *    ID columns plus `cpms_patient_logins.account_key`). Unrelated WordPress
 *    users are not exported.
 *  - Uses explicit column and usermeta allowlists. Never reads or serializes
 *    `user_pass`, `user_activation_key`, `session_tokens`,
 *    `_application_passwords`, salts, keys, or secret/token meta.
 *  - Snapshot JSON is plaintext (not encrypted); integrity is bound via SHA-256
 *    inside `manifest.json['wp_users']` (covered by `manifest.json.sha256`).
 */
final class WpUserSnapshotExporter {

    public const SNAPSHOT_FILE           = 'wp-users.json';
    public const SNAPSHOT_SCHEMA_VERSION = 1;

    /**
     * Explicit allowlist of `wp_users` columns exported in the snapshot.
     *
     * @var list<string>
     */
    public const INCLUDED_USER_FIELDS = [
        'ID',
        'user_login',
        'user_nicename',
        'user_email',
        'user_url',
        'user_registered',
        'user_status',
        'display_name',
    ];

    /**
     * Secret `wp_users` columns explicitly excluded from query and export.
     *
     * @var list<string>
     */
    public const EXCLUDED_USER_FIELDS = [
        'user_pass',
        'user_activation_key',
    ];

    /**
     * Explicit allowlist of non-secret `wp_usermeta` keys exported (in addition
     * to role slugs parsed from `{prefix}capabilities`).
     *
     * @var list<string>
     */
    public const INCLUDED_META_KEYS = [
        'cpms_previous_role',
        'cpms_parked_roles',
        'first_name',
        'last_name',
        'nickname',
        'cpms_onboarding_facility_type',
        'cpms_onboarding_structure',
    ];

    /**
     * Secret/session/credential `wp_usermeta` keys explicitly excluded.
     *
     * @var list<string>
     */
    public const EXCLUDED_META_KEYS = [
        'session_tokens',
        '_application_passwords',
        'default_password_nag',
    ];

    /**
     * Allowlist of CPMS table/column pairs from a manual inventory through
     * migration 0041 (32 tables, 39 WP-user-ID columns +
     * `cpms_patient_logins.account_key`).
     * A test checks that each listed pair exists in the migrated schema (it does
     * not detect an unlisted pair).
     *
     * @var array<string, list<string>>
     */
    public const REFERENCE_COLUMNS = [
        'cpms_appointments'                         => [ 'wp_user_id', 'cancelled_by_wp_user_id' ],
        'cpms_audit_logs'                           => [ 'actor_wp_user_id' ],
        'cpms_clinic_memberships'                   => [ 'wp_user_id', 'invited_by_wp_user_id' ],
        'cpms_clinical_note_versions'               => [ 'changed_by_wp_user_id' ],
        'cpms_clinical_notes'                       => [ 'created_by_wp_user_id', 'updated_by_wp_user_id' ],
        'cpms_clinicians'                           => [ 'wp_user_id' ],
        'cpms_clinics'                              => [ 'status_updated_by_wp_user_id' ],
        'cpms_doctor_consultation_fees'             => [ 'updated_by_wp_user_id' ],
        'cpms_idempotency_keys'                     => [ 'wp_user_id' ],
        'cpms_invoices'                             => [ 'issued_by_wp_user_id' ],
        'cpms_medical_attachments'                  => [ 'uploaded_by_wp_user_id' ],
        'cpms_message_participants'                 => [ 'wp_user_id' ],
        'cpms_message_threads'                      => [ 'created_by_wp_user_id' ],
        'cpms_messages'                             => [ 'sender_wp_user_id' ],
        'cpms_notifications'                        => [ 'recipient_wp_user_id' ],
        'cpms_ocr_jobs'                             => [ 'reviewed_by_wp_user_id' ],
        'cpms_organization_membership_capabilities' => [ 'created_by_wp_user_id' ],
        'cpms_organization_memberships'             => [ 'wp_user_id', 'created_by_wp_user_id' ],
        'cpms_patient_identity_links'               => [ 'wp_user_id' ],
        'cpms_patient_logins'                       => [ 'wp_user_id', 'account_key' ],
        'cpms_patient_merges'                       => [ 'merged_by_wp_user_id' ],
        'cpms_patient_user_links'                   => [ 'wp_user_id' ],
        'cpms_payment_adjustments'                  => [ 'approved_by_wp_user_id' ],
        'cpms_payments'                             => [ 'received_by_wp_user_id', 'voided_by_wp_user_id' ],
        'cpms_refunds'                              => [ 'actor_wp_user_id' ],
        'cpms_schedule_exceptions'                  => [ 'created_by_wp_user_id' ],
        'cpms_settings'                             => [ 'updated_by_wp_user_id' ],
        'cpms_slot_holds'                           => [ 'holder_wp_user_id' ],
        'cpms_visit_charge_items'                   => [ 'created_by_wp_user_id', 'updated_by_wp_user_id', 'removed_by_wp_user_id' ],
        'cpms_visit_consultation_fees'              => [ 'set_by_wp_user_id' ],
        'cpms_visit_status_history'                 => [ 'actor_wp_user_id' ],
        'cpms_visits'                               => [ 'cancelled_by_wp_user_id' ],
    ];

    public function __construct( private readonly CpmsDb $db ) {
    }

    /**
     * Collects sorted distinct positive WP user IDs referenced by existing CPMS tables.
     *
     * @return list<int>
     */
    public function collect_referenced_user_ids(): array {
        $pattern      = $this->db->esc_like( $this->db->dbPrefix() . 'cpms_' ) . '%';
        $table_rows   = $this->db->fetch_all_strict( 'SHOW TABLES LIKE %s', [ $pattern ] );
        $existing_map = [];
        foreach ( $table_rows as $row ) {
            $first = reset( $row );
            if ( is_string( $first ) && '' !== $first ) {
                $existing_map[ $first ] = true;
            }
        }

        $ids = [];
        foreach ( self::REFERENCE_COLUMNS as $short_table => $columns ) {
            $physical = $this->db->table( $short_table );
            if ( ! isset( $existing_map[ $physical ] ) ) {
                continue;
            }
            foreach ( $columns as $column ) {
                $rows = $this->db->fetch_all_strict(
                    'SELECT DISTINCT %i AS uid FROM %i WHERE %i IS NOT NULL AND %i > 0',
                    [ $column, $physical, $column, $column ]
                );
                foreach ( $rows as $row ) {
                    $uid = (int) ( $row['uid'] ?? 0 );
                    if ( $uid > 0 ) {
                        $ids[ $uid ] = true;
                    }
                }
            }
        }

        $result = array_keys( $ids );
        sort( $result, SORT_NUMERIC );

        return $result;
    }

    /**
     * Builds the non-secret WP user snapshot payload in memory.
     *
     * @return array{schema_version: int, encrypted: bool, included_fields: list<string>, excluded_fields: list<string>, included_meta_keys: list<string>, excluded_meta_keys: list<string>, users: list<array<string, mixed>>, missing_user_ids: list<int>}
     */
    public function build_snapshot(): array {
        $cap_key        = $this->db->dbPrefix() . 'capabilities';
        $referenced_ids = $this->collect_referenced_user_ids();
        $users          = [];
        $found_ids      = [];

        if ( [] !== $referenced_ids ) {
            $id_placeholders = implode( ',', array_fill( 0, count( $referenced_ids ), '%d' ) );
            $user_rows       = $this->db->fetch_all_strict(
                'SELECT ID, user_login, user_nicename, user_email, user_url, user_registered, user_status, display_name'
                . ' FROM %i WHERE ID IN (' . $id_placeholders . ') ORDER BY ID ASC',
                array_merge( [ $this->db->wpdb()->users ], $referenced_ids )
            );

            $meta_keys         = array_merge( [ $cap_key ], self::INCLUDED_META_KEYS );
            $meta_placeholders = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
            $meta_rows         = $this->db->fetch_all_strict(
                'SELECT user_id, meta_key, meta_value FROM %i'
                . ' WHERE user_id IN (' . $id_placeholders . ') AND meta_key IN (' . $meta_placeholders . ')'
                . ' ORDER BY user_id ASC, umeta_id ASC',
                array_merge( [ $this->db->wpdb()->usermeta ], $referenced_ids, $meta_keys )
            );

            $roles_by_user = [];
            $meta_by_user  = [];
            foreach ( $meta_rows as $meta_row ) {
                $uid = (int) ( $meta_row['user_id'] ?? 0 );
                $key = (string) ( $meta_row['meta_key'] ?? '' );
                $val = (string) ( $meta_row['meta_value'] ?? '' );
                if ( $uid <= 0 || '' === $key ) {
                    continue;
                }
                if ( $key === $cap_key ) {
                    $roles_by_user[ $uid ] = $this->extract_roles_from_capabilities( $val );
                    continue;
                }
                if ( in_array( $key, self::INCLUDED_META_KEYS, true ) ) {
                    if ( ! isset( $meta_by_user[ $uid ] ) ) {
                        $meta_by_user[ $uid ] = [];
                    }
                    $meta_by_user[ $uid ][ $key ] = $val;
                }
            }

            foreach ( $user_rows as $row ) {
                $uid               = (int) $row['ID'];
                $found_ids[ $uid ] = true;
                $users[]           = [
                    'ID'              => $uid,
                    'user_login'      => (string) ( $row['user_login'] ?? '' ),
                    'user_nicename'   => (string) ( $row['user_nicename'] ?? '' ),
                    'user_email'      => (string) ( $row['user_email'] ?? '' ),
                    'user_url'        => (string) ( $row['user_url'] ?? '' ),
                    'user_registered' => (string) ( $row['user_registered'] ?? '' ),
                    'user_status'     => (int) ( $row['user_status'] ?? 0 ),
                    'display_name'    => (string) ( $row['display_name'] ?? '' ),
                    'roles'           => $roles_by_user[ $uid ] ?? [],
                    'usermeta'        => $meta_by_user[ $uid ] ?? [],
                ];
            }
        }

        $missing_user_ids = [];
        foreach ( $referenced_ids as $uid ) {
            if ( ! isset( $found_ids[ $uid ] ) ) {
                $missing_user_ids[] = $uid;
            }
        }

        return [
            'schema_version'     => self::SNAPSHOT_SCHEMA_VERSION,
            'encrypted'          => false,
            'included_fields'    => self::INCLUDED_USER_FIELDS,
            'excluded_fields'    => self::EXCLUDED_USER_FIELDS,
            'included_meta_keys' => array_merge( [ $cap_key ], self::INCLUDED_META_KEYS ),
            'excluded_meta_keys' => self::EXCLUDED_META_KEYS,
            'users'              => $users,
            'missing_user_ids'   => $missing_user_ids,
        ];
    }

    /**
     * Builds the manifest-embedded `wp_users` descriptor and SHA-256 digest.
     *
     * @return array{schema_version: int, sha256: string, count: int, missing_count: int, snapshot: array<string, mixed>}
     */
    public function export_manifest_section(): array {
        $snapshot = $this->build_snapshot();
        $json     = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE );
        if ( ! is_string( $json ) || '' === $json ) {
            throw BackupException::of( 'CLINIC_BACKUP_IO', 'cannot encode WP user snapshot' );
        }

        return [
            'schema_version' => self::SNAPSHOT_SCHEMA_VERSION,
            'sha256'         => hash( 'sha256', $json ),
            'count'          => count( $snapshot['users'] ),
            'missing_count'  => count( $snapshot['missing_user_ids'] ),
            'snapshot'       => $snapshot,
        ];
    }

    /**
     * Writes the snapshot JSON to `$file_path` and returns manifest descriptor metadata.
     *
     * @return array{file: string, sha256: string, count: int, missing_count: int}
     */
    public function export_to_file( string $file_path ): array {
        $snapshot = $this->build_snapshot();
        $json     = wp_json_encode( $snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
        if ( ! is_string( $json ) || '' === $json ) {
            throw BackupException::of( 'CLINIC_BACKUP_IO', 'cannot encode WP user snapshot' );
        }
        if ( false === file_put_contents( $file_path, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Direct local backup artifact write.
            throw BackupException::of( 'CLINIC_BACKUP_IO', 'cannot write WP user snapshot' );
        }
        $sha = hash_file( 'sha256', $file_path );
        if ( ! is_string( $sha ) || 64 !== strlen( $sha ) ) {
            throw BackupException::of( 'CLINIC_BACKUP_IO', 'cannot hash WP user snapshot' );
        }

        return [
            'file'          => self::SNAPSHOT_FILE,
            'sha256'        => $sha,
            'count'         => count( $snapshot['users'] ),
            'missing_count' => count( $snapshot['missing_user_ids'] ),
        ];
    }

    /**
     * Reads and verifies the WP user snapshot from `manifest['wp_users']`
     * (embedded payload or legacy `wp-users.json` sidecar); refuses old backups without it.
     *
     * @param array<string, mixed> $manifest Parsed backup manifest array.
     *
     * @return array<string, mixed>
     */
    public function read_and_verify_snapshot( string $backup_dir, array $manifest ): array {
        $descriptor = $manifest['wp_users'] ?? null;
        if ( ! is_array( $descriptor ) ) {
            throw BackupException::of(
                'RESTORE_WP_USERS_SNAPSHOT_MISSING',
                'Backup manifest does not contain a WP user snapshot.'
            );
        }

        $expected_sha = $descriptor['sha256'] ?? null;
        $expected_cnt = $descriptor['count'] ?? null;
        if (
            ! is_string( $expected_sha )
            || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $expected_sha )
            || ! is_int( $expected_cnt )
            || $expected_cnt < 0
        ) {
            throw BackupException::of(
                'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                'WP user snapshot manifest descriptor is invalid.'
            );
        }

        if ( isset( $descriptor['snapshot'] ) ) {
            $embedded = $descriptor['snapshot'];
            if (
                self::SNAPSHOT_SCHEMA_VERSION !== ( $descriptor['schema_version'] ?? null )
                || ! is_array( $embedded )
                || self::SNAPSHOT_SCHEMA_VERSION !== ( $embedded['schema_version'] ?? null )
                || ! is_array( $embedded['users'] ?? null )
                || count( $embedded['users'] ) !== $expected_cnt
            ) {
                throw BackupException::of(
                    'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                    'Embedded WP user snapshot payload is malformed.'
                );
            }
            $encoded = wp_json_encode( $embedded, JSON_UNESCAPED_UNICODE );
            if ( ! is_string( $encoded ) || ! hash_equals( $expected_sha, hash( 'sha256', $encoded ) ) ) {
                throw BackupException::of(
                    'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                    'Embedded WP user snapshot integrity mismatch.'
                );
            }

            return $embedded;
        }

        $file = $descriptor['file'] ?? null;
        if ( self::SNAPSHOT_FILE !== $file ) {
            throw BackupException::of(
                'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                'WP user snapshot manifest file reference is invalid.'
            );
        }

        $path = rtrim( $backup_dir, '/' ) . '/' . self::SNAPSHOT_FILE;
        if ( ! is_file( $path ) || ! is_readable( $path ) ) {
            throw BackupException::of(
                'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                'WP user snapshot file is missing or unreadable.'
            );
        }

        $raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Direct local backup snapshot read.
        if ( ! is_string( $raw ) || '' === $raw ) {
            throw BackupException::of(
                'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                'WP user snapshot file is empty.'
            );
        }

        $actual_sha = hash( 'sha256', $raw );
        if ( ! hash_equals( $expected_sha, $actual_sha ) ) {
            throw BackupException::of(
                'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                'WP user snapshot integrity mismatch.'
            );
        }

        $decoded = json_decode( $raw, true );
        if (
            ! is_array( $decoded )
            || self::SNAPSHOT_SCHEMA_VERSION !== ( $decoded['schema_version'] ?? null )
            || ! is_array( $decoded['users'] ?? null )
            || count( $decoded['users'] ) !== $expected_cnt
        ) {
            throw BackupException::of(
                'RESTORE_WP_USERS_SNAPSHOT_INVALID',
                'WP user snapshot payload is malformed.'
            );
        }

        return $decoded;
    }

    /**
     * Extracts granted role/capability keys from serialized `{prefix}capabilities`.
     *
     * @return list<string>
     */
    private function extract_roles_from_capabilities( string $raw ): array {
        $decoded = maybe_unserialize( $raw );
        if ( ! is_array( $decoded ) ) {
            return [];
        }
        $roles = [];
        foreach ( $decoded as $role => $granted ) {
            if ( is_string( $role ) && '' !== $role && ! empty( $granted ) ) {
                $roles[] = $role;
            }
        }

        return $roles;
    }
}
