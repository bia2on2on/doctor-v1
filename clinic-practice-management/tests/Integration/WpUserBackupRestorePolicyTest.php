<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Infrastructure\Backup\RestorePatientLoginKeyValidator;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use ClinicCore\Infrastructure\Backup\WpUserSnapshotExporter;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Settings\InstallationSettings;
use ClinicCore\Settings\Settings;
use WP_Session_Tokens;
use WP_UnitTestCase;
use WP_User;

/**
 * Integration tests for WPUSERS-BACKUP-1 (T1-T9): allowlisted WP user snapshot
 * export, restore ID-policy decisions without ID remapping or admin escalation,
 * `cpms_patient_logins.account_key` validation/recomputation, and closed restore gates.
 *
 * ACTOR / FLOW MATRIX:
 * - T1   | BackupService + WpUserSnapshotExporter | Referenced doctor & patient exported; unrelated subscriber excluded.
 * - T1b  | WpUserSnapshotExporter                 | `REFERENCE_COLUMNS` covers 31 tables and 38 WP-user-id columns plus `cpms_patient_logins.account_key` in the migrated DB.
 * - T2   | BackupService + WpUserSnapshotExporter | Planted secrets verified in DB before export; snapshot excludes them and retains allowlisted fields & CPMS roles.
 * - T3   | WpUserRestorePolicy                    | Missing target users created through the WordPress user API (new ids) with seeded orphan credential meta, `!` pass, zero sessions/app passwords, valid cpms_* roles.
 * - T4   | WpUserRestorePolicy                    | Matching existing user (`already_same_person`) succeeds without overwriting login, email, role, password, or display_name.
 * - T5a  | WpUserRestorePolicy                    | `WpUserRestorePolicy::plan()` refuses ID collision (`RESTORE_USER_ID_COLLISION`) and leaves existing user row and uncreated ID unchanged; `apply_plan()` is not called by this test.
 * - T5b  | WpUserRestorePolicy                    | Login/email collisions on different IDs fail closed (`RESTORE_USER_LOGIN_COLLISION`, `RESTORE_USER_EMAIL_COLLISION`).
 * - T5c  | WpUserRestorePolicy                    | Malformed snapshot entry fails closed (`RESTORE_USER_SNAPSHOT_INVALID`); valid entry passes positive control.
 * - T5d  | WpUserRestorePolicy                    | Duplicate snapshot ID, login, email, or case-insensitive login/email fails closed (`RESTORE_USER_SNAPSHOT_DUPLICATE`); distinct entries pass positive controls.
 * - T6   | WpUserRestorePolicy                    | `administrator` and non-`cpms_*` roles are refused (`RESTORE_USER_DISALLOWED_ROLE`); the 5 `cpms_*` roles pass positive control.
 * - T7   | WpUserSnapshotExporter + BackupService | Old backup lacking `wp_users` stays verifiable and `BackupService::restorePreflight()`-readable while `read_and_verify_snapshot()` refuses (`RESTORE_WP_USERS_SNAPSHOT_MISSING`); tampered in-memory manifest array fails embedded count/structure check (`RESTORE_WP_USERS_SNAPSHOT_INVALID`, `Embedded WP user snapshot payload is malformed.`).
 * - T7b  | WpUserSnapshotExporter                 | Legacy `wp-users.json` sidecar passes when intact, rejects `{"tampered":true}` via the SHA-256 check (`RESTORE_WP_USERS_SNAPSHOT_INVALID`, `WP user snapshot integrity mismatch.`) before structure validation, and rejects verified-on-disk non-structural `display_name` tamper via the SHA-256 check.
 * - T8a  | RestorePatientLoginKeyValidator        | Validator-level `account_key != wp_user_id` and missing WP user refuse (`RESTORE_ACCOUNT_KEY_MISMATCH`, `RESTORE_PATIENT_LOGIN_USER_MISSING`) with unchanged rows.
 * - T8b  | RestorePatientLoginKeyValidator        | Valid/null `account_key` recomputes `account_key = wp_user_id` and closes active bindings.
 * - T8c  | RestorePatientLoginKeyValidator        | Binding row with non-null `account_key` refuses (`RESTORE_ACCOUNT_KEY_MISMATCH`) with unchanged rows; null binding closes in positive control.
 * - T8d  | RestorePatientLoginKeyValidator        | `clear_all_wp_sessions()` removes persisted `session_tokens` usermeta across two seeded users of different roles.
 * - T9   | BackupService                          | `BackupService::restoreApply()` refuses populated target (`RESTORE_TARGET_NOT_EMPTY`); `require_restore_host()` via reflection yields `RESTORE_FILE_LOCK_UNSUPPORTED`, and direct `BackupService::restore_teardown()` yields `RESTORE_LEGACY_LINK_GATE_REQUIRED`.
 */
final class WpUserBackupRestorePolicyTest extends WP_UnitTestCase {

    private static int $seq = 0;

    private string $tmp_base   = '';
    private string $files_base = '';
    private BackupService $backups;
    private int $org_id    = 0;
    private int $clinic_id = 0;

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        Settings::flushCache();
        App::resetScope();

        $this->tmp_base   = sys_get_temp_dir() . '/cpms-wpusers-test-' . bin2hex( random_bytes( 5 ) );
        $this->files_base = $this->tmp_base . '/clinic-files';
        @mkdir( $this->tmp_base, 0750, true );
        @mkdir( $this->files_base, 0750, true );

        $db  = App::db();
        $now = $db->nowUtcSql();

        $this->org_id = (int) $db->fetchValue(
            'SELECT id FROM ' . $db->table( 'cpms_organizations' ) . ' ORDER BY id ASC LIMIT 1'
        );
        if ( $this->org_id <= 0 ) {
            self::assertTrue(
                $db->insert(
                    'cpms_organizations',
                    [
                        'name'       => 'WB1 Org ' . $this->next_token(),
                        'slug'       => 'wb1-org-' . $this->next_token(),
                        'status'     => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]
                )
            );
            $this->org_id = $db->wpdb_last_insert_id();
        }
        self::assertGreaterThan( 0, $this->org_id, 'fixture precondition: organization must exist' );

        $clinic_slug = 'wb1-clinic-' . $this->next_token();
        self::assertTrue(
            $db->insert(
                'cpms_clinics',
                [
                    'organization_id' => $this->org_id,
                    'name'            => 'WB1 Clinic ' . $clinic_slug,
                    'slug'            => $clinic_slug,
                    'timezone'        => 'UTC',
                    'status'          => 'active',
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]
            )
        );
        $this->clinic_id = $db->wpdb_last_insert_id();
        self::assertGreaterThan( 0, $this->clinic_id, 'fixture precondition: clinic must exist' );

        App::settingsFactory()->forClinic( $this->clinic_id )->set( 'files.storage_path', $this->files_base );
        Settings::flushCache();

        $this->backups = new BackupService(
            $db,
            ProtectedBackupStore::active( $this->tmp_base . '/backups' ),
            new BackupSqlDumper( $db ),
            App::installationSettings(),
            App::audit(),
            App::op(),
            $this->files_base
        );
    }

    protected function tearDown(): void {
        $this->remove_tree( $this->tmp_base );
        if ( function_exists( 'delete_option' ) ) {
            delete_option( InstallationSettings::OPTION_BACKUP_ENABLED );
            delete_option( InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS );
            delete_option( InstallationSettings::OPTION_BACKUP_KEEP_COUNT );
            delete_option( InstallationSettings::OPTION_BACKUP_STORAGE_PATH );
            delete_option( InstallationSettings::OPTION_BACKUP_LAST_RUN_AT );
        }
        Settings::flushCache();
        App::resetScope();
        parent::tearDown();
    }

    /** T1: Backup exports ONLY CPMS-referenced WP users; unrelated WP user is excluded. */
    public function testT1BackupExportsOnlyCpmsReferencedWpUsers(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();

        $doc_id = (int) self::factory()->user->create(
            [
                'user_login' => 'wb1_doc_' . $this->next_token(),
                'user_email' => 'wb1_doc_' . $this->next_token() . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_DOCTOR,
            ]
        );
        self::assertGreaterThan( 0, $doc_id, 'fixture precondition: doctor WP user' );
        self::assertTrue(
            $db->insert(
                'cpms_clinicians',
                [
                    'clinic_id'  => $this->clinic_id,
                    'wp_user_id' => $doc_id,
                    'full_name'  => 'Dr WB1',
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );

        $pat_id = (int) self::factory()->user->create(
            [
                'user_login' => 'wb1_pat_' . $this->next_token(),
                'user_email' => 'wb1_pat_' . $this->next_token() . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_PATIENT,
            ]
        );
        self::assertGreaterThan( 0, $pat_id, 'fixture precondition: patient WP user' );
        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'kind'        => PatientLoginRepository::KIND_ACCOUNT,
                    'wp_user_id'  => $pat_id,
                    'mobile'      => $this->next_mobile(),
                    'state'       => PatientLoginRepository::STATE_ACTIVE,
                    'account_key' => $pat_id,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            )
        );

        $unrelated_id = (int) self::factory()->user->create(
            [
                'user_login' => 'wb1_unrel_' . $this->next_token(),
                'user_email' => 'wb1_unrel_' . $this->next_token() . '@example.test',
                'role'       => 'subscriber',
            ]
        );
        self::assertGreaterThan( 0, $unrelated_id, 'fixture precondition: unrelated subscriber WP user' );

        $meta       = $this->backups->createBackup( 'wb1-t1' );
        $backup_dir = $this->tmp_base . '/backups/' . $meta['backup_id'];
        self::assertFileExists( $backup_dir . '/manifest.json' );
        self::assertFileDoesNotExist( $backup_dir . '/' . WpUserSnapshotExporter::SNAPSHOT_FILE );

        $manifest = json_decode( (string) file_get_contents( $backup_dir . '/manifest.json' ), true );
        self::assertIsArray( $manifest );
        $snapshot = ( new WpUserSnapshotExporter( $db ) )->read_and_verify_snapshot( $backup_dir, $manifest );
        $ids      = array_column( $snapshot['users'], 'ID' );

        self::assertContains( $doc_id, $ids, 'referenced doctor must be exported' );
        self::assertContains( $pat_id, $ids, 'referenced patient must be exported' );
        self::assertNotContains( $unrelated_id, $ids, 'unrelated WP user must NOT be exported' );
    }

    /** T1b: Listed `WpUserSnapshotExporter::REFERENCE_COLUMNS` pairs (31 tables, 38 WP-user-id columns plus `cpms_patient_logins.account_key`) exist in the migrated DB. */
    public function testT1bReferenceColumnsListedExistInMigratedDatabase(): void {
        $db               = App::db();
        $map              = WpUserSnapshotExporter::REFERENCE_COLUMNS;
        $wp_user_col_cnt  = 0;
        $has_account_key  = false;

        self::assertCount( 31, $map, 'REFERENCE_COLUMNS must list 31 CPMS tables' );

        foreach ( $map as $short_table => $columns ) {
            $physical = $db->table( $short_table );
            foreach ( $columns as $col ) {
                if ( 'cpms_patient_logins' === $short_table && 'account_key' === $col ) {
                    $has_account_key = true;
                } else {
                    ++$wp_user_col_cnt;
                }

                $found = $db->fetchValue(
                    'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s LIMIT 1',
                    [ $physical, $col ]
                );
                self::assertSame(
                    $col,
                    $found,
                    sprintf( 'Missing expected column %s.%s in migrated DB', $physical, $col )
                );
            }
        }

        self::assertSame( 38, $wp_user_col_cnt, 'REFERENCE_COLUMNS must contain 38 WP-user-id columns excluding account_key' );
        self::assertTrue( $has_account_key, 'REFERENCE_COLUMNS must include cpms_patient_logins.account_key separately' );
    }

    /** T2: Snapshot excludes planted secrets (verified persisted before export) and retains allowlisted fields + CPMS roles. */
    public function testT2SnapshotContainsZeroSecretsAndPreservesNonSecretFields(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();

        $secret_password = 'SuperSecretPass!2026#' . $this->next_token();
        $secret_act_key  = 'actkey_' . bin2hex( random_bytes( 12 ) );
        $secret_app_pass = 'app_pass_secret_' . bin2hex( random_bytes( 8 ) );
        $secret_meta_val = 'secret_token_val_' . bin2hex( random_bytes( 8 ) );

        $doc_login = 'wb1_t2_doc_' . $this->next_token();
        $doc_email = 'wb1_t2_' . $this->next_token() . '@example.test';
        $doc_id    = (int) self::factory()->user->create(
            [
                'user_login'   => $doc_login,
                'user_email'   => $doc_email,
                'user_pass'    => $secret_password,
                'display_name' => 'Dr NonSecret Name',
                'role'         => RolesAndCapabilities::ROLE_DOCTOR,
            ]
        );
        self::assertGreaterThan( 0, $doc_id, 'fixture precondition: doctor user' );

        // Plant activation key, live session, application password meta, arbitrary secret meta, and allowlisted meta.
        $db->execute(
            'UPDATE %i SET user_activation_key = %s WHERE ID = %d',
            [ $db->wpdb()->users, $secret_act_key, $doc_id ]
        );
        $session_token = WP_Session_Tokens::get_instance( $doc_id )->create( time() + 3600 );
        self::assertNotSame( '', $session_token, 'fixture precondition: session created' );
        update_user_meta( $doc_id, '_application_passwords', [ [ 'uuid' => 'u1', 'password' => $secret_app_pass ] ] );
        update_user_meta( $doc_id, 'cpms_secret_auth_salt', $secret_meta_val );
        update_user_meta( $doc_id, 'cpms_previous_role', RolesAndCapabilities::ROLE_SECRETARY );

        // Read back each planted secret from DB/WP before backup to verify persistence.
        $pre_backup_hash = (string) $db->fetchValue(
            'SELECT user_pass FROM %i WHERE ID = %d',
            [ $db->wpdb()->users, $doc_id ]
        );
        self::assertNotSame( '', $pre_backup_hash, 'fixture read-back: user_pass hash must exist before backup' );
        self::assertTrue( wp_check_password( $secret_password, $pre_backup_hash, $doc_id ), 'fixture read-back: user_pass hash must verify planted password before backup' );

        $persisted_act_key = (string) $db->fetchValue(
            'SELECT user_activation_key FROM %i WHERE ID = %d',
            [ $db->wpdb()->users, $doc_id ]
        );
        self::assertSame( $secret_act_key, $persisted_act_key, 'fixture read-back: user_activation_key did not persist before backup' );

        $persisted_session_meta = (string) $db->fetchValue(
            'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s',
            [ $db->wpdb()->usermeta, $doc_id, 'session_tokens' ]
        );
        self::assertNotSame( '', $persisted_session_meta, 'fixture read-back: session_tokens usermeta did not persist before backup' );
        self::assertNotEmpty( WP_Session_Tokens::get_instance( $doc_id )->get_all(), 'fixture read-back: session token not active before backup' );

        $persisted_app_pass = get_user_meta( $doc_id, '_application_passwords', true );
        self::assertIsArray( $persisted_app_pass, 'fixture read-back: _application_passwords usermeta did not persist as array' );
        self::assertStringContainsString(
            $secret_app_pass,
            (string) wp_json_encode( $persisted_app_pass ),
            'fixture read-back: _application_passwords secret value did not persist before backup'
        );

        self::assertSame(
            $secret_meta_val,
            get_user_meta( $doc_id, 'cpms_secret_auth_salt', true ),
            'fixture read-back: cpms_secret_auth_salt usermeta did not persist before backup'
        );
        self::assertSame(
            RolesAndCapabilities::ROLE_SECRETARY,
            get_user_meta( $doc_id, 'cpms_previous_role', true ),
            'fixture read-back: cpms_previous_role allowlisted usermeta did not persist before backup'
        );

        self::assertTrue(
            $db->insert(
                'cpms_clinicians',
                [
                    'clinic_id'  => $this->clinic_id,
                    'wp_user_id' => $doc_id,
                    'full_name'  => 'Dr T2',
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );

        $meta              = $this->backups->createBackup( 'wb1-t2' );
        $backup_dir        = $this->tmp_base . '/backups/' . $meta['backup_id'];
        $raw_manifest_json = (string) file_get_contents( $backup_dir . '/manifest.json' );
        self::assertNotSame( '', $raw_manifest_json );

        $stored_hash = (string) $db->fetchValue(
            'SELECT user_pass FROM %i WHERE ID = %d',
            [ $db->wpdb()->users, $doc_id ]
        );
        self::assertNotSame( '', $stored_hash );

        // Assert zero planted secrets anywhere in raw manifest JSON.
        self::assertStringNotContainsString( $secret_password, $raw_manifest_json );
        self::assertStringNotContainsString( $stored_hash, $raw_manifest_json );
        self::assertStringNotContainsString( $secret_act_key, $raw_manifest_json );
        self::assertStringNotContainsString( $session_token, $raw_manifest_json );
        self::assertStringNotContainsString( $secret_app_pass, $raw_manifest_json );
        self::assertStringNotContainsString( $secret_meta_val, $raw_manifest_json );
        self::assertStringNotContainsString( 'cpms_secret_auth_salt', $raw_manifest_json );

        $manifest = json_decode( $raw_manifest_json, true );
        self::assertIsArray( $manifest );
        $decoded = ( new WpUserSnapshotExporter( $db ) )->read_and_verify_snapshot( $backup_dir, $manifest );
        self::assertFalse( (bool) ( $decoded['encrypted'] ?? true ), 'snapshot must honestly report encrypted=false' );

        $users_json = (string) wp_json_encode( $decoded['users'] );
        self::assertStringNotContainsString( '"user_pass"', $users_json );
        self::assertStringNotContainsString( '"user_activation_key"', $users_json );
        self::assertStringNotContainsString( '"session_tokens"', $users_json );
        self::assertStringNotContainsString( '"_application_passwords"', $users_json );

        $by_id = [];
        foreach ( $decoded['users'] as $u ) {
            $by_id[ (int) $u['ID'] ] = $u;
        }
        self::assertArrayHasKey( $doc_id, $by_id );
        $exported = $by_id[ $doc_id ];

        foreach ( WpUserSnapshotExporter::EXCLUDED_USER_FIELDS as $excluded_col ) {
            self::assertArrayNotHasKey( $excluded_col, $exported );
        }
        self::assertSame( $doc_login, $exported['user_login'] );
        self::assertSame( $doc_email, $exported['user_email'] );
        self::assertSame( 'Dr NonSecret Name', $exported['display_name'] );
        self::assertNotSame( '', (string) $exported['user_registered'] );
        self::assertSame( [ RolesAndCapabilities::ROLE_DOCTOR ], $exported['roles'] );
        self::assertSame( RolesAndCapabilities::ROLE_SECRETARY, $exported['usermeta']['cpms_previous_role'] ?? null );
        self::assertArrayNotHasKey( 'session_tokens', $exported['usermeta'] );
        self::assertArrayNotHasKey( '_application_passwords', $exported['usermeta'] );
    }

    /** T3: Restore creates missing WP users through the WordPress user API (new ids), no usable password, no app passwords, no sessions, and valid CPMS roles. */
    public function testT3RestoreCreatesMissingUsersWithNewIdsAndNoCredentials(): void {
        $db     = App::db();
        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $id_doc = $max_id + 501;
        $id_pat = $max_id + 502;

        self::assertFalse( get_userdata( $id_doc ), 'fixture precondition: doctor ID must not exist yet' );
        self::assertFalse( get_userdata( $id_pat ), 'fixture precondition: patient ID must not exist yet' );

        // Seed stale orphan credential meta for $id_doc before apply_plan() to test cleanup.
        $db->execute(
            'INSERT INTO %i (user_id, meta_key, meta_value) VALUES (%d, %s, %s), (%d, %s, %s)',
            [
                $db->wpdb()->usermeta,
                $id_doc,
                '_application_passwords',
                'a:1:{i:0;a:1:{s:4:"uuid";s:6:"orphan";}}',
                $id_doc,
                'session_tokens',
                'a:1:{s:6:"orphan";a:1:{s:10:"expiration";i:1999999999;}}',
            ]
        );
        $seeded_orphan_rows = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key IN (%s, %s)',
            [ $db->wpdb()->usermeta, $id_doc, '_application_passwords', 'session_tokens' ]
        );
        self::assertSame( 2, $seeded_orphan_rows, 'fixture read-back: seeded orphan credential usermeta rows must exist before apply' );

        $doc_login = 'wb1_t3_doc_' . $this->next_token();
        $pat_login = 'wb1_t3_pat_' . $this->next_token();
        $snapshot  = [
            'schema_version' => WpUserSnapshotExporter::SNAPSHOT_SCHEMA_VERSION,
            'users'          => [
                [
                    'ID'              => $id_doc,
                    'user_login'      => $doc_login,
                    'user_nicename'   => $doc_login,
                    'user_email'      => $doc_login . '@example.test',
                    'user_url'        => '',
                    'user_registered' => '2026-11-20 10:00:00',
                    'user_status'     => 0,
                    'display_name'    => 'Restored Doctor',
                    'roles'           => [ RolesAndCapabilities::ROLE_DOCTOR ],
                    'usermeta'        => [ 'first_name' => 'Reza' ],
                ],
                [
                    'ID'              => $id_pat,
                    'user_login'      => $pat_login,
                    'user_nicename'   => $pat_login,
                    'user_email'      => $pat_login . '@example.test',
                    'user_url'        => '',
                    'user_registered' => '2026-11-20 10:05:00',
                    'user_status'     => 0,
                    'display_name'    => 'Restored Patient',
                    'roles'           => [ RolesAndCapabilities::ROLE_PATIENT ],
                    'usermeta'        => [],
                ],
            ],
        ];

        $policy = new WpUserRestorePolicy( $db );
        $plan   = $policy->plan( $snapshot );
        self::assertCount( 2, $plan );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $plan[0]['decision'] );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $plan[1]['decision'] );

        $assigned = [];
        $result   = $policy->apply_plan( $plan, $assigned );
        self::assertSame( [ 'created' => 2, 'preserved' => 0 ], $result );
        self::assertSame( [ $id_doc, $id_pat ], array_keys( $assigned ), 'each created snapshot id is recorded once, in plan order' );

        $doc_user = get_userdata( (int) $assigned[ $id_doc ] );
        $pat_user = get_userdata( (int) $assigned[ $id_pat ] );
        self::assertInstanceOf( WP_User::class, $doc_user );
        self::assertInstanceOf( WP_User::class, $pat_user );
        self::assertSame( $doc_login, $doc_user->user_login );
        self::assertSame( $pat_login, $pat_user->user_login );
        self::assertSame( (string) $id_doc, (string) get_user_meta( $doc_user->ID, WpUserRestorePolicy::SOURCE_ID_META, true ), 'the created user journals its snapshot id' );
        self::assertSame( [ RolesAndCapabilities::ROLE_DOCTOR ], array_values( $doc_user->roles ) );
        self::assertSame( [ RolesAndCapabilities::ROLE_PATIENT ], array_values( $pat_user->roles ) );
        self::assertSame( 'Reza', get_user_meta( $doc_user->ID, 'first_name', true ) );

        foreach ( [ $doc_user, $pat_user ] as $restored ) {
            self::assertSame( WpUserRestorePolicy::UNUSABLE_PASSWORD_SENTINEL, $restored->user_pass );
            self::assertFalse( wp_check_password( '', $restored->user_pass ) );
            self::assertFalse( wp_check_password( WpUserRestorePolicy::UNUSABLE_PASSWORD_SENTINEL, $restored->user_pass ) );
            self::assertFalse( wp_check_password( 'password', $restored->user_pass ) );
            self::assertTrue( is_wp_error( wp_authenticate( $restored->user_login, '' ) ) );
            self::assertTrue( is_wp_error( wp_authenticate( $restored->user_login, WpUserRestorePolicy::UNUSABLE_PASSWORD_SENTINEL ) ) );
            self::assertSame( '', get_user_meta( $restored->ID, '_application_passwords', true ) );
            self::assertSame( '', get_user_meta( $restored->ID, 'session_tokens', true ) );
            self::assertSame( [], WP_Session_Tokens::get_instance( $restored->ID )->get_all() );
            $remaining_cred_rows = (int) $db->fetchValue(
                'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key IN (%s, %s)',
                [ $db->wpdb()->usermeta, $restored->ID, '_application_passwords', 'session_tokens' ]
            );
            self::assertSame( 0, $remaining_cred_rows, 'seeded orphan credential meta rows must be deleted on restore apply' );
        }
    }

    /** T4: Existing matching user (`already_same_person`) succeeds without overwriting login, email, role, password, or display_name. */
    public function testT4AlreadySamePersonSucceedsWithoutOverwritingExistingUser(): void {
        $db       = App::db();
        $login    = 'wb1_t4_same_' . $this->next_token();
        $email    = 'wb1_t4_' . $this->next_token() . '@example.test';
        $orig_pw  = 'ExistingPass#999!' . $this->next_token();
        $uid      = (int) self::factory()->user->create(
            [
                'user_login'   => $login,
                'user_email'   => $email,
                'user_pass'    => $orig_pw,
                'display_name' => 'Existing Target Display',
                'role'         => RolesAndCapabilities::ROLE_DOCTOR,
            ]
        );
        self::assertGreaterThan( 0, $uid, 'fixture precondition: existing matching user' );
        $before = get_userdata( $uid );
        self::assertInstanceOf( WP_User::class, $before );
        $before_pass  = (string) $before->user_pass;
        $before_login = (string) $before->user_login;
        $before_email = (string) $before->user_email;

        $snapshot = [
            'schema_version' => WpUserSnapshotExporter::SNAPSHOT_SCHEMA_VERSION,
            'users'          => [
                [
                    'ID'           => $uid,
                    'user_login'   => $login,
                    'user_email'   => strtoupper( $email ),
                    'display_name' => 'Different Snapshot Display',
                    'roles'        => [ RolesAndCapabilities::ROLE_SECRETARY ],
                    'usermeta'     => [],
                ],
            ],
        ];

        $policy = new WpUserRestorePolicy( $db );
        $plan   = $policy->plan( $snapshot );
        self::assertCount( 1, $plan );
        self::assertSame( WpUserRestorePolicy::DECISION_ALREADY_SAME_PERSON, $plan[0]['decision'] );

        $result = $policy->apply_plan( $plan );
        self::assertSame( [ 'created' => 0, 'preserved' => 1 ], $result );

        clean_user_cache( $uid );
        $after = get_userdata( $uid );
        self::assertInstanceOf( WP_User::class, $after );
        self::assertSame( $before_login, $after->user_login, 'existing user_login must remain byte-unchanged' );
        self::assertSame( $before_email, $after->user_email, 'existing user_email must remain byte-unchanged' );
        self::assertSame( $before_pass, $after->user_pass, 'existing password hash must not be overwritten' );
        self::assertSame( 'Existing Target Display', $after->display_name, 'existing display_name must not be overwritten' );
        self::assertSame( [ RolesAndCapabilities::ROLE_DOCTOR ], array_values( $after->roles ), 'existing role must not be overwritten or demoted' );
    }

    /** T5a: `WpUserRestorePolicy::plan()` refuses with `RESTORE_USER_ID_COLLISION` and the existing user row is unchanged; the apply step is not called by this test. */
    public function testT5IdCollisionOldIdBelongsToSomeoneElseFailsClosed(): void {
        $db           = App::db();
        $target_login = 'wb1_t5_target_' . $this->next_token();
        $target_email = 'wb1_t5_target_' . $this->next_token() . '@example.test';
        $target_uid   = (int) self::factory()->user->create(
            [
                'user_login'   => $target_login,
                'user_email'   => $target_email,
                'display_name' => 'Target Person',
                'role'         => RolesAndCapabilities::ROLE_MANAGER,
            ]
        );
        self::assertGreaterThan( 0, $target_uid, 'fixture precondition: existing target user' );
        $before      = get_userdata( $target_uid );
        self::assertInstanceOf( WP_User::class, $before );
        $before_pass = (string) $before->user_pass;

        $max_id   = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $clean_id = $max_id + 510;
        self::assertFalse( get_userdata( $clean_id ) );

        $snapshot = [
            'schema_version' => WpUserSnapshotExporter::SNAPSHOT_SCHEMA_VERSION,
            'users'          => [
                [
                    'ID'         => $clean_id,
                    'user_login' => 'wb1_t5_clean_' . $this->next_token(),
                    'user_email' => 'wb1_t5_clean_' . $this->next_token() . '@example.test',
                    'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                ],
                [
                    'ID'         => $target_uid,
                    'user_login' => 'wb1_t5_other_' . $this->next_token(),
                    'user_email' => 'wb1_t5_other_' . $this->next_token() . '@example.test',
                    'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                ],
            ],
        ];

        $policy = new WpUserRestorePolicy( $db );
        $code   = '';
        $msg    = '';
        try {
            $policy->plan( $snapshot );
            self::fail( 'Expected BackupException for ID collision; plan succeeded.' );
        } catch ( BackupException $e ) {
            $code = $e->getErrorCode();
            $msg  = $e->getMessage();
        }

        self::assertSame(
            'RESTORE_USER_ID_COLLISION',
            $code,
            sprintf( 'Expected RESTORE_USER_ID_COLLISION; got errorCode=%s message=%s', $code, $msg )
        );

        clean_user_cache( $target_uid );
        $after = get_userdata( $target_uid );
        self::assertInstanceOf( WP_User::class, $after );
        self::assertSame( $target_login, $after->user_login );
        self::assertSame( $target_email, $after->user_email );
        self::assertSame( $before_pass, $after->user_pass );
        self::assertSame( [ RolesAndCapabilities::ROLE_MANAGER ], array_values( $after->roles ) );
        self::assertFalse( get_userdata( $clean_id ), 'plan() refusal leaves clean_id uncreated; apply_plan() is not called by this test' );
    }

    /** T5b: Login or email collision on a different ID fails closed; distinct user passes positive control. */
    public function testT5LoginAndEmailCollisionsOnDifferentIdFailClosed(): void {
        $db             = App::db();
        $existing_login = 'wb1_t5b_log_' . $this->next_token();
        $existing_email = 'wb1_t5b_' . $this->next_token() . '@example.test';
        $existing_uid   = (int) self::factory()->user->create(
            [
                'user_login' => $existing_login,
                'user_email' => $existing_email,
                'role'       => RolesAndCapabilities::ROLE_SECRETARY,
            ]
        );
        self::assertGreaterThan( 0, $existing_uid, 'fixture precondition: existing user for login/email collision' );

        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $policy = new WpUserRestorePolicy( $db );

        // Login collision on a different ID.
        $login_code = '';
        try {
            $policy->plan(
                [
                    'users' => [
                        [
                            'ID'         => $max_id + 521,
                            'user_login' => $existing_login,
                            'user_email' => 'distinct_' . $this->next_token() . '@example.test',
                            'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                        ],
                    ],
                ]
            );
            self::fail( 'Expected BackupException on login collision.' );
        } catch ( BackupException $e ) {
            $login_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_USER_LOGIN_COLLISION',
            $login_code,
            sprintf( 'Expected RESTORE_USER_LOGIN_COLLISION; got errorCode=%s', $login_code )
        );

        // Email collision (case-insensitive) on a different ID.
        $email_code = '';
        try {
            $policy->plan(
                [
                    'users' => [
                        [
                            'ID'         => $max_id + 522,
                            'user_login' => 'distinct_' . $this->next_token(),
                            'user_email' => strtoupper( $existing_email ),
                            'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                        ],
                    ],
                ]
            );
            self::fail( 'Expected BackupException on email collision.' );
        } catch ( BackupException $e ) {
            $email_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_USER_EMAIL_COLLISION',
            $email_code,
            sprintf( 'Expected RESTORE_USER_EMAIL_COLLISION; got errorCode=%s', $email_code )
        );

        // Positive control: distinct ID, login, and email is accepted as `create`.
        $ok_plan = $policy->plan(
            [
                'users' => [
                    [
                        'ID'         => $max_id + 523,
                        'user_login' => 'distinct_ok_' . $this->next_token(),
                        'user_email' => 'distinct_ok_' . $this->next_token() . '@example.test',
                        'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                    ],
                ],
            ]
        );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_plan[0]['decision'] );
    }

    /** T5c: Malformed snapshot entries fail closed (`RESTORE_USER_SNAPSHOT_INVALID`); valid entry passes positive control. */
    public function testT5cInvalidSnapshotEntryFailsClosed(): void {
        $db     = App::db();
        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $policy = new WpUserRestorePolicy( $db );

        $invalid_cases = [
            [
                'ID'         => $max_id + 524,
                'user_login' => '',
                'user_email' => 'wb1_t5c_' . $this->next_token() . '@example.test',
                'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
            ],
            [
                'ID'         => 0,
                'user_login' => 'wb1_t5c_badid_' . $this->next_token(),
                'user_email' => 'wb1_t5c_badid_' . $this->next_token() . '@example.test',
                'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
            ],
        ];
        foreach ( $invalid_cases as $entry ) {
            $code = '';
            try {
                $policy->plan( [ 'users' => [ $entry ] ] );
                self::fail( 'Expected RESTORE_USER_SNAPSHOT_INVALID for malformed snapshot entry.' );
            } catch ( BackupException $e ) {
                $code = $e->getErrorCode();
            }
            self::assertSame(
                'RESTORE_USER_SNAPSHOT_INVALID',
                $code,
                sprintf( 'Expected RESTORE_USER_SNAPSHOT_INVALID; got errorCode=%s', $code )
            );
        }

        // Positive control: complete entry passes `plan()`.
        $ok_plan = $policy->plan(
            [
                'users' => [
                    [
                        'ID'         => $max_id + 525,
                        'user_login' => 'wb1_t5c_ok_' . $this->next_token(),
                        'user_email' => 'wb1_t5c_ok_' . $this->next_token() . '@example.test',
                        'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                    ],
                ],
            ]
        );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_plan[0]['decision'] );
    }

    /** T5d: Duplicate snapshot ID, duplicate login, duplicate email, and case-insensitive duplicate login/email fail closed (`RESTORE_USER_SNAPSHOT_DUPLICATE`); distinct entries pass positive controls. */
    public function testT5dDuplicateSnapshotEntryFailsClosed(): void {
        $db     = App::db();
        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $policy = new WpUserRestorePolicy( $db );

        // 1) Duplicate ID (distinct logins and emails).
        $dup_id   = $max_id + 526;
        $dup_code = '';
        try {
            $policy->plan(
                [
                    'users' => [
                        [
                            'ID'         => $dup_id,
                            'user_login' => 'wb1_t5d_a_' . $this->next_token(),
                            'user_email' => 'wb1_t5d_a_' . $this->next_token() . '@example.test',
                            'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                        ],
                        [
                            'ID'         => $dup_id,
                            'user_login' => 'wb1_t5d_b_' . $this->next_token(),
                            'user_email' => 'wb1_t5d_b_' . $this->next_token() . '@example.test',
                            'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                        ],
                    ],
                ]
            );
            self::fail( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE for duplicate snapshot ID.' );
        } catch ( BackupException $e ) {
            $dup_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_USER_SNAPSHOT_DUPLICATE',
            $dup_code,
            sprintf( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE on duplicate ID; got errorCode=%s', $dup_code )
        );

        // Positive control for ID case: distinct IDs, logins, and emails plan as create.
        $ok_id_plan = $policy->plan(
            [
                'users' => [
                    [
                        'ID'         => $max_id + 527,
                        'user_login' => 'wb1_t5d_ok1_' . $this->next_token(),
                        'user_email' => 'wb1_t5d_ok1_' . $this->next_token() . '@example.test',
                        'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                    ],
                    [
                        'ID'         => $max_id + 528,
                        'user_login' => 'wb1_t5d_ok2_' . $this->next_token(),
                        'user_email' => 'wb1_t5d_ok2_' . $this->next_token() . '@example.test',
                        'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                    ],
                ],
            ]
        );
        self::assertCount( 2, $ok_id_plan );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_id_plan[0]['decision'] );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_id_plan[1]['decision'] );

        // 2) Case (a): Duplicate login (distinct IDs and distinct emails).
        $shared_login   = 'wb1_t5d_shared_login_' . $this->next_token();
        $dup_login_code = '';
        try {
            $policy->plan(
                [
                    'users' => [
                        [
                            'ID'         => $max_id + 529,
                            'user_login' => $shared_login,
                            'user_email' => 'wb1_t5d_la_' . $this->next_token() . '@example.test',
                            'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                        ],
                        [
                            'ID'         => $max_id + 530,
                            'user_login' => $shared_login,
                            'user_email' => 'wb1_t5d_lb_' . $this->next_token() . '@example.test',
                            'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                        ],
                    ],
                ]
            );
            self::fail( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE for duplicate snapshot login.' );
        } catch ( BackupException $e ) {
            $dup_login_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_USER_SNAPSHOT_DUPLICATE',
            $dup_login_code,
            sprintf( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE on duplicate login; got errorCode=%s', $dup_login_code )
        );

        // Positive control for login case: distinct login plans as create.
        $ok_login_plan = $policy->plan(
            [
                'users' => [
                    [
                        'ID'         => $max_id + 529,
                        'user_login' => $shared_login,
                        'user_email' => 'wb1_t5d_la_' . $this->next_token() . '@example.test',
                        'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                    ],
                    [
                        'ID'         => $max_id + 530,
                        'user_login' => $shared_login . '_b',
                        'user_email' => 'wb1_t5d_lb_' . $this->next_token() . '@example.test',
                        'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                    ],
                ],
            ]
        );
        self::assertCount( 2, $ok_login_plan );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_login_plan[0]['decision'] );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_login_plan[1]['decision'] );

        // 3) Case (b): Duplicate email (distinct IDs and distinct logins).
        $shared_email   = 'wb1_t5d_shared_' . $this->next_token() . '@example.test';
        $dup_email_code = '';
        try {
            $policy->plan(
                [
                    'users' => [
                        [
                            'ID'         => $max_id + 531,
                            'user_login' => 'wb1_t5d_ea_' . $this->next_token(),
                            'user_email' => $shared_email,
                            'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                        ],
                        [
                            'ID'         => $max_id + 532,
                            'user_login' => 'wb1_t5d_eb_' . $this->next_token(),
                            'user_email' => $shared_email,
                            'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                        ],
                    ],
                ]
            );
            self::fail( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE for duplicate snapshot email.' );
        } catch ( BackupException $e ) {
            $dup_email_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_USER_SNAPSHOT_DUPLICATE',
            $dup_email_code,
            sprintf( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE on duplicate email; got errorCode=%s', $dup_email_code )
        );

        // Positive control for email case: distinct email plans as create.
        $ok_email_plan = $policy->plan(
            [
                'users' => [
                    [
                        'ID'         => $max_id + 531,
                        'user_login' => 'wb1_t5d_ea_' . $this->next_token(),
                        'user_email' => $shared_email,
                        'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                    ],
                    [
                        'ID'         => $max_id + 532,
                        'user_login' => 'wb1_t5d_eb_' . $this->next_token(),
                        'user_email' => 'distinct_' . $shared_email,
                        'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                    ],
                ],
            ]
        );
        self::assertCount( 2, $ok_email_plan );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_email_plan[0]['decision'] );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_email_plan[1]['decision'] );

        // 4) Case (c): Case-insensitive duplicate login and email (`strtolower` in WpUserRestorePolicy::plan()).
        $mixed_login      = 'Wb1_T5d_Case_' . $this->next_token();
        $mixed_email      = 'Wb1_T5d_Mail_' . $this->next_token() . '@Example.Test';
        $case_login_code  = '';
        try {
            $policy->plan(
                [
                    'users' => [
                        [
                            'ID'         => $max_id + 533,
                            'user_login' => $mixed_login,
                            'user_email' => 'wb1_t5d_ca_' . $this->next_token() . '@example.test',
                            'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                        ],
                        [
                            'ID'         => $max_id + 534,
                            'user_login' => strtolower( $mixed_login ),
                            'user_email' => 'wb1_t5d_cb_' . $this->next_token() . '@example.test',
                            'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                        ],
                    ],
                ]
            );
            self::fail( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE for case-only login duplicate.' );
        } catch ( BackupException $e ) {
            $case_login_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_USER_SNAPSHOT_DUPLICATE',
            $case_login_code,
            sprintf( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE on case-only login duplicate; got errorCode=%s', $case_login_code )
        );

        $case_email_code = '';
        try {
            $policy->plan(
                [
                    'users' => [
                        [
                            'ID'         => $max_id + 535,
                            'user_login' => 'wb1_t5d_ma_' . $this->next_token(),
                            'user_email' => $mixed_email,
                            'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                        ],
                        [
                            'ID'         => $max_id + 536,
                            'user_login' => 'wb1_t5d_mb_' . $this->next_token(),
                            'user_email' => strtolower( $mixed_email ),
                            'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                        ],
                    ],
                ]
            );
            self::fail( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE for case-only email duplicate.' );
        } catch ( BackupException $e ) {
            $case_email_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_USER_SNAPSHOT_DUPLICATE',
            $case_email_code,
            sprintf( 'Expected RESTORE_USER_SNAPSHOT_DUPLICATE on case-only email duplicate; got errorCode=%s', $case_email_code )
        );

        // Positive control for case-insensitive duplicates: distinct login and email plan as create.
        $ok_case_plan = $policy->plan(
            [
                'users' => [
                    [
                        'ID'         => $max_id + 535,
                        'user_login' => $mixed_login,
                        'user_email' => $mixed_email,
                        'roles'      => [ RolesAndCapabilities::ROLE_DOCTOR ],
                    ],
                    [
                        'ID'         => $max_id + 536,
                        'user_login' => $mixed_login . '_other',
                        'user_email' => 'other_' . $mixed_email,
                        'roles'      => [ RolesAndCapabilities::ROLE_PATIENT ],
                    ],
                ],
            ]
        );
        self::assertCount( 2, $ok_case_plan );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_case_plan[0]['decision'] );
        self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $ok_case_plan[1]['decision'] );
    }

    /** T6: Administrator and non-cpms_* roles are refused; the 5 cpms_* roles pass positive control. */
    public function testT6PrivilegeEscalationAndNonCpmsRolesAreRefused(): void {
        $db     = App::db();
        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $policy = new WpUserRestorePolicy( $db );

        foreach ( [ [ 'administrator' ], [ RolesAndCapabilities::ROLE_DOCTOR, 'administrator' ], [ 'editor' ], [] ] as $idx => $bad_roles ) {
            $code = '';
            try {
                $policy->plan(
                    [
                        'users' => [
                            [
                                'ID'         => $max_id + 530 + $idx,
                                'user_login' => 'wb1_t6_bad_' . $idx . '_' . $this->next_token(),
                                'user_email' => 'wb1_t6_bad_' . $idx . '_' . $this->next_token() . '@example.test',
                                'roles'      => $bad_roles,
                            ],
                        ],
                    ]
                );
                self::fail( 'Expected RESTORE_USER_DISALLOWED_ROLE for roles=' . implode( ',', $bad_roles ) );
            } catch ( BackupException $e ) {
                $code = $e->getErrorCode();
            }
            self::assertSame(
                'RESTORE_USER_DISALLOWED_ROLE',
                $code,
                sprintf( 'Expected RESTORE_USER_DISALLOWED_ROLE; got errorCode=%s', $code )
            );
        }

        // Positive control: the 5 allowed cpms_* roles are planned as `create`.
        $good_users = [];
        foreach ( WpUserRestorePolicy::ALLOWED_CPMS_ROLES as $offset => $allowed_role ) {
            $good_users[] = [
                'ID'         => $max_id + 540 + $offset,
                'user_login' => 'wb1_t6_ok_' . $offset . '_' . $this->next_token(),
                'user_email' => 'wb1_t6_ok_' . $offset . '_' . $this->next_token() . '@example.test',
                'roles'      => [ $allowed_role ],
            ];
        }
        $plan = $policy->plan( [ 'users' => $good_users ] );
        self::assertCount( 5, $plan );
        foreach ( $plan as $step ) {
            self::assertSame( WpUserRestorePolicy::DECISION_CREATE, $step['decision'] );
        }
    }

    /** T7: Old backup without `wp_users` stays verifiable and `BackupService::restorePreflight()`-readable while `WpUserSnapshotExporter::read_and_verify_snapshot()` refuses; tampered in-memory manifest array is rejected by the embedded count/structure check before digest verification. */
    public function testT7OldBackupWithoutSnapshotIsReadableButRefusedOnRestore(): void {
        $meta       = $this->backups->createBackup( 'wb1-t7' );
        $backup_id  = (string) $meta['backup_id'];
        $backup_dir = $this->tmp_base . '/backups/' . $backup_id;

        // Positive control: newly created backup passes snapshot verification.
        $fresh_manifest = json_decode( (string) file_get_contents( $backup_dir . '/manifest.json' ), true );
        self::assertIsArray( $fresh_manifest );
        $exporter = new WpUserSnapshotExporter( App::db() );
        $verified = $exporter->read_and_verify_snapshot( $backup_dir, $fresh_manifest );
        self::assertArrayHasKey( 'users', $verified );

        // Tampered in-memory manifest array (1 user vs count=0) is rejected at the embedded count/structure check (lines 335-346) before SHA-256 digest verification (lines 347-353).
        self::assertSame(
            0,
            $fresh_manifest['wp_users']['count'] ?? null,
            sprintf( 'fixture precondition: expected embedded wp_users descriptor count=0; got=%s', var_export( $fresh_manifest['wp_users']['count'] ?? null, true ) )
        );
        $tampered_manifest                                  = $fresh_manifest;
        $tampered_manifest['wp_users']['snapshot']['users'] = [ [ 'ID' => 999999 ] ];
        self::assertCount( 1, $tampered_manifest['wp_users']['snapshot']['users'], 'fixture precondition: tampered embedded snapshot users count must be 1' );
        $tamper_code = '';
        $tamper_msg  = '';
        try {
            $exporter->read_and_verify_snapshot( $backup_dir, $tampered_manifest );
            self::fail( 'Expected RESTORE_WP_USERS_SNAPSHOT_INVALID for tampered in-memory manifest array.' );
        } catch ( BackupException $e ) {
            $tamper_code = $e->getErrorCode();
            $tamper_msg  = $e->getMessage();
        }
        self::assertSame(
            'RESTORE_WP_USERS_SNAPSHOT_INVALID',
            $tamper_code,
            sprintf( 'Expected RESTORE_WP_USERS_SNAPSHOT_INVALID; got errorCode=%s message=%s', $tamper_code, $tamper_msg )
        );
        self::assertSame(
            'Embedded WP user snapshot payload is malformed.',
            $tamper_msg,
            sprintf( 'Expected count/structure branch message before digest check; got errorCode=%s message=%s', $tamper_code, $tamper_msg )
        );

        // Simulate legacy/old backup: remove wp_users from manifest + re-sign manifest.json.sha256.
        unset( $fresh_manifest['wp_users'] );
        $legacy_json = (string) json_encode( $fresh_manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
        file_put_contents( $backup_dir . '/manifest.json', $legacy_json );
        file_put_contents( $backup_dir . '/manifest.json.sha256', hash( 'sha256', $legacy_json ) );

        $verify    = $this->backups->verifyBackup( $backup_id );
        $preflight = $this->backups->restorePreflight( $backup_id );
        self::assertTrue( $verify['ok'], 'old backup without wp_users must remain verifiable/readable' );
        self::assertTrue( $preflight['restore_safe'], 'old backup without wp_users must remain BackupService::restorePreflight()-readable' );

        // Component-level reader refuses; BackupService::restoreApply() fails earlier at RESTORE_TARGET_NOT_EMPTY / RESTORE_FILE_LOCK_UNSUPPORTED.
        $missing_code = '';
        try {
            $exporter->read_and_verify_snapshot( $backup_dir, $fresh_manifest );
            self::fail( 'Expected RESTORE_WP_USERS_SNAPSHOT_MISSING from WpUserSnapshotExporter::read_and_verify_snapshot().' );
        } catch ( BackupException $e ) {
            $missing_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_WP_USERS_SNAPSHOT_MISSING',
            $missing_code,
            sprintf( 'Expected RESTORE_WP_USERS_SNAPSHOT_MISSING; got errorCode=%s', $missing_code )
        );
    }

    /** T7b: Legacy `wp-users.json` sidecar passes when intact, rejects `{"tampered":true}` via the SHA-256 check before structure validation, and rejects verified-on-disk non-structural `display_name` tamper via the SHA-256 check. */
    public function testT7bLegacyWpUsersSidecarFileVerification(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();

        $doc_id = (int) self::factory()->user->create(
            [
                'user_login'   => 'wb1_t7b_doc_' . $this->next_token(),
                'user_email'   => 'wb1_t7b_doc_' . $this->next_token() . '@example.test',
                'display_name' => 'Legacy Sidecar Doctor',
                'role'         => RolesAndCapabilities::ROLE_DOCTOR,
            ]
        );
        self::assertGreaterThan( 0, $doc_id, 'fixture precondition: doctor WP user for legacy sidecar' );
        self::assertTrue(
            $db->insert(
                'cpms_clinicians',
                [
                    'clinic_id'  => $this->clinic_id,
                    'wp_user_id' => $doc_id,
                    'full_name'  => 'Dr T7b',
                    'is_active'  => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            )
        );

        $sidecar_dir  = $this->tmp_base . '/legacy-sidecar';
        $sidecar_path = $sidecar_dir . '/' . WpUserSnapshotExporter::SNAPSHOT_FILE;
        @mkdir( $sidecar_dir, 0750, true );

        $exporter   = new WpUserSnapshotExporter( $db );
        $descriptor = $exporter->export_to_file( $sidecar_path );
        $manifest   = [ 'wp_users' => $descriptor ];
        $intact_raw = (string) file_get_contents( $sidecar_path );
        self::assertNotSame( '', $intact_raw, 'fixture read-back: intact wp-users.json sidecar written' );

        // Positive control: intact sidecar passes read_and_verify_snapshot().
        $decoded = $exporter->read_and_verify_snapshot( $sidecar_dir, $manifest );
        self::assertArrayHasKey( 'users', $decoded );
        self::assertCount( 1, $decoded['users'] );
        self::assertSame( 'Legacy Sidecar Doctor', $decoded['users'][0]['display_name'] );

        // Case 1 (digest rejection before structure validation): {"tampered":true} fails the SHA-256 check (lines 382-388) before json_decode and schema/count checks (lines 390-401) are reached.
        $case1_raw     = '{"tampered":true}';
        $case1_written = file_put_contents( $sidecar_path, $case1_raw );
        self::assertNotFalse( $case1_written, 'Case 1 write of tampered wp-users.json must succeed' );
        $tamper_code = '';
        $tamper_msg  = '';
        try {
            $exporter->read_and_verify_snapshot( $sidecar_dir, $manifest );
            self::fail( 'Expected RESTORE_WP_USERS_SNAPSHOT_INVALID for tampered wp-users.json sidecar.' );
        } catch ( BackupException $e ) {
            $tamper_code = $e->getErrorCode();
            $tamper_msg  = $e->getMessage();
        }
        self::assertSame(
            'RESTORE_WP_USERS_SNAPSHOT_INVALID',
            $tamper_code,
            sprintf( 'Expected RESTORE_WP_USERS_SNAPSHOT_INVALID; got errorCode=%s message=%s', $tamper_code, $tamper_msg )
        );
        self::assertSame(
            'WP user snapshot integrity mismatch.',
            $tamper_msg,
            sprintf( 'Expected digest mismatch message before structure check; got errorCode=%s message=%s', $tamper_code, $tamper_msg )
        );

        // Case 2 (digest-only rejection): schema_version (1), users array type, and user count (1) match $manifest['wp_users'];
        // WpUserSnapshotExporter::read_and_verify_snapshot() lines 390-401 do not inspect display_name, so structure validation
        // accepts this JSON and only the SHA-256 digest check (lines 382-388) rejects it.
        $tampered_payload = json_decode( $intact_raw, true );
        self::assertIsArray( $tampered_payload, 'fixture precondition: intact sidecar JSON decodes to array' );
        self::assertArrayHasKey( 'users', $tampered_payload );
        self::assertCount( 1, $tampered_payload['users'] );
        $tampered_payload['users'][0]['display_name'] = 'Tampered Sidecar Doctor';
        $tampered_json                                = wp_json_encode( $tampered_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
        self::assertIsString( $tampered_json );
        self::assertNotSame( '', $tampered_json );
        $case2_written = file_put_contents( $sidecar_path, $tampered_json );
        self::assertNotFalse( $case2_written, 'Case 2 write of tampered wp-users.json must succeed' );

        $case2_readback = file_get_contents( $sidecar_path );
        self::assertIsString( $case2_readback, 'Case 2 sidecar read-back must return string bytes' );
        self::assertNotSame( $intact_raw, $case2_readback, 'Case 2 disk bytes must differ from intact sidecar bytes' );
        self::assertNotSame( $case1_raw, $case2_readback, 'Case 2 disk bytes must differ from Case 1 bytes' );

        $case2_decoded = json_decode( $case2_readback, true );
        self::assertIsArray( $case2_decoded, 'Case 2 disk JSON must decode to array' );
        self::assertSame( WpUserSnapshotExporter::SNAPSHOT_SCHEMA_VERSION, $case2_decoded['schema_version'] ?? null, 'Case 2 schema_version must remain intact' );
        self::assertIsArray( $case2_decoded['users'] ?? null, 'Case 2 users must remain an array' );
        self::assertCount( (int) $descriptor['count'], $case2_decoded['users'], 'Case 2 user count must equal descriptor count' );
        self::assertSame( 'Tampered Sidecar Doctor', $case2_decoded['users'][0]['display_name'] ?? null, 'Case 2 disk payload must carry tampered display_name' );

        $digest_code = '';
        $digest_msg  = '';
        try {
            $exporter->read_and_verify_snapshot( $sidecar_dir, $manifest );
            self::fail( 'Expected RESTORE_WP_USERS_SNAPSHOT_INVALID for display_name-tampered wp-users.json sidecar.' );
        } catch ( BackupException $e ) {
            $digest_code = $e->getErrorCode();
            $digest_msg  = $e->getMessage();
        }
        self::assertSame(
            'RESTORE_WP_USERS_SNAPSHOT_INVALID',
            $digest_code,
            sprintf( 'Expected RESTORE_WP_USERS_SNAPSHOT_INVALID on non-structural display_name tamper; got errorCode=%s message=%s', $digest_code, $digest_msg )
        );
        self::assertSame(
            'WP user snapshot integrity mismatch.',
            $digest_msg,
            sprintf( 'Expected digest mismatch message; got errorCode=%s message=%s', $digest_code, $digest_msg )
        );
    }

    /** T8a: Validator-level refusal for `cpms_patient_logins.account_key` mismatch or missing WP user leaves rows unchanged. */
    public function testT8ValidatorRefusesAccountKeyMismatchAndMissingUser(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();
        $tbl = $db->table( 'cpms_patient_logins' );

        $pat_uid = (int) self::factory()->user->create(
            [
                'user_login' => 'wb1_t8a_' . $this->next_token(),
                'user_email' => 'wb1_t8a_' . $this->next_token() . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_PATIENT,
            ]
        );
        self::assertGreaterThan( 0, $pat_uid, 'fixture precondition: patient WP user' );

        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'kind'        => PatientLoginRepository::KIND_ACCOUNT,
                    'wp_user_id'  => $pat_uid,
                    'mobile'      => $this->next_mobile(),
                    'state'       => PatientLoginRepository::STATE_ACTIVE,
                    'account_key' => $pat_uid + 999,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            )
        );
        $before_mismatch = $db->fetchAll( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i ORDER BY id ASC', [ $tbl ] );
        self::assertNotEmpty( $before_mismatch, 'fixture precondition: mismatched account row must exist before validator call' );

        $validator = new RestorePatientLoginKeyValidator( $db );
        $code      = '';
        $msg       = '';
        try {
            $validator->validate_and_recompute();
            self::fail( 'Expected RESTORE_ACCOUNT_KEY_MISMATCH for mismatched account_key.' );
        } catch ( BackupException $e ) {
            $code = $e->getErrorCode();
            $msg  = $e->getMessage();
        }
        self::assertSame(
            'RESTORE_ACCOUNT_KEY_MISMATCH',
            $code,
            sprintf( 'Expected RESTORE_ACCOUNT_KEY_MISMATCH; got errorCode=%s message=%s', $code, $msg )
        );
        $after_mismatch = $db->fetchAll( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i ORDER BY id ASC', [ $tbl ] );
        self::assertSame( $before_mismatch, $after_mismatch, 'RESTORE_ACCOUNT_KEY_MISMATCH refusal must leave cpms_patient_logins rows unchanged' );

        // Fix account_key but introduce a missing wp_user_id row to prove orphan-user refusal with unchanged rows too.
        $max_uid = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $db->execute(
            'UPDATE %i SET wp_user_id = %d, account_key = %d WHERE wp_user_id = %d',
            [ $tbl, $max_uid + 888, $max_uid + 888, $pat_uid ]
        );
        $before_missing = $db->fetchAll( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i ORDER BY id ASC', [ $tbl ] );
        self::assertNotEmpty( $before_missing, 'fixture precondition: orphan-user row must exist before validator call' );

        $missing_code = '';
        try {
            $validator->validate_and_recompute();
            self::fail( 'Expected RESTORE_PATIENT_LOGIN_USER_MISSING for missing WP user.' );
        } catch ( BackupException $e ) {
            $missing_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_PATIENT_LOGIN_USER_MISSING',
            $missing_code,
            sprintf( 'Expected RESTORE_PATIENT_LOGIN_USER_MISSING; got errorCode=%s', $missing_code )
        );
        $after_missing = $db->fetchAll( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i ORDER BY id ASC', [ $tbl ] );
        self::assertSame( $before_missing, $after_missing, 'RESTORE_PATIENT_LOGIN_USER_MISSING refusal must leave cpms_patient_logins rows unchanged' );
        // Positive control is exercised by testT8ValidAndNullAccountKeyRecomputesAndClosesBindings().
    }

    /** T8b: Valid/null `account_key` recomputes `account_key = wp_user_id` and closes active bindings. */
    public function testT8ValidAndNullAccountKeyRecomputesAndClosesBindings(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();

        $uid1 = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
        $uid2 = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
        self::assertGreaterThan( 0, $uid1 );
        self::assertGreaterThan( 0, $uid2 );

        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'kind'        => PatientLoginRepository::KIND_ACCOUNT,
                    'wp_user_id'  => $uid1,
                    'mobile'      => $this->next_mobile(),
                    'state'       => PatientLoginRepository::STATE_ACTIVE,
                    'account_key' => $uid1,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            )
        );
        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'kind'        => PatientLoginRepository::KIND_ACCOUNT,
                    'wp_user_id'  => $uid2,
                    'mobile'      => $this->next_mobile(),
                    'state'       => PatientLoginRepository::STATE_ACTIVE,
                    'live_key'    => '1:901',
                    'account_key' => null,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            )
        );
        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'kind'                => PatientLoginRepository::KIND_BINDING,
                    'wp_user_id'          => $uid1,
                    'state'               => PatientLoginRepository::STATE_ACTIVE,
                    'clinic_id'           => $this->clinic_id,
                    'patient_id'          => 7001,
                    'verified_at'         => $now,
                    'verification_method' => PatientLoginRepository::METHOD_TWO_FACTOR,
                    'live_key'            => PatientLoginRepository::live_key( $this->clinic_id, 7001 ),
                    'account_key'         => null,
                    'created_at'          => $now,
                    'updated_at'          => $now,
                ]
            )
        );

        $summary = ( new RestorePatientLoginKeyValidator( $db ) )->validate_and_recompute();
        self::assertTrue( $summary['table_present'] );
        self::assertGreaterThanOrEqual( 2, $summary['accounts_verified'] );
        self::assertSame( 1, $summary['accounts_recomputed'] );
        self::assertSame( 1, $summary['bindings_closed'] );

        $tbl  = $db->table( 'cpms_patient_logins' );
        $row2 = $db->fetchRow( 'SELECT account_key, live_key FROM %i WHERE kind = %s AND wp_user_id = %d', [ $tbl, PatientLoginRepository::KIND_ACCOUNT, $uid2 ] );
        self::assertSame( [ 'account_key' => (string) $uid2, 'live_key' => null ], $row2 );

        $bind = $db->fetchRow( 'SELECT state, live_key FROM %i WHERE kind = %s AND wp_user_id = %d', [ $tbl, PatientLoginRepository::KIND_BINDING, $uid1 ] );
        self::assertSame( [ 'state' => PatientLoginRepository::STATE_CLOSED, 'live_key' => null ], $bind );
    }

    /** T8c: Binding row with non-null `account_key` refuses (`RESTORE_ACCOUNT_KEY_MISMATCH`) with unchanged rows; null binding closes in positive control. */
    public function testT8cBindingRowWithNonNullAccountKeyRefuses(): void {
        $db  = App::db();
        $now = $db->nowUtcSql();
        $tbl = $db->table( 'cpms_patient_logins' );

        $pat_uid = (int) self::factory()->user->create(
            [
                'user_login' => 'wb1_t8c_' . $this->next_token(),
                'user_email' => 'wb1_t8c_' . $this->next_token() . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_PATIENT,
            ]
        );
        self::assertGreaterThan( 0, $pat_uid, 'fixture precondition: patient WP user' );

        self::assertTrue(
            $db->insert(
                'cpms_patient_logins',
                [
                    'kind'                => PatientLoginRepository::KIND_BINDING,
                    'wp_user_id'          => $pat_uid,
                    'state'               => PatientLoginRepository::STATE_ACTIVE,
                    'clinic_id'           => $this->clinic_id,
                    'patient_id'          => 7002,
                    'verified_at'         => $now,
                    'verification_method' => PatientLoginRepository::METHOD_TWO_FACTOR,
                    'live_key'            => PatientLoginRepository::live_key( $this->clinic_id, 7002 ),
                    'account_key'         => $pat_uid,
                    'created_at'          => $now,
                    'updated_at'          => $now,
                ]
            )
        );
        $before_rows = $db->fetchAll( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i ORDER BY id ASC', [ $tbl ] );
        self::assertNotEmpty( $before_rows, 'fixture precondition: binding row with non-null account_key must exist' );

        $validator = new RestorePatientLoginKeyValidator( $db );
        $code      = '';
        try {
            $validator->validate_and_recompute();
            self::fail( 'Expected RESTORE_ACCOUNT_KEY_MISMATCH for binding row with non-null account_key.' );
        } catch ( BackupException $e ) {
            $code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_ACCOUNT_KEY_MISMATCH',
            $code,
            sprintf( 'Expected RESTORE_ACCOUNT_KEY_MISMATCH; got errorCode=%s', $code )
        );
        $after_rows = $db->fetchAll( 'SELECT id, kind, wp_user_id, state, live_key, account_key FROM %i ORDER BY id ASC', [ $tbl ] );
        self::assertSame( $before_rows, $after_rows, 'binding non-null account_key refusal must leave rows unchanged' );

        // Positive control: clearing binding account_key to null allows validator to succeed and close binding.
        $db->execute(
            'UPDATE %i SET account_key = NULL WHERE kind = %s AND wp_user_id = %d AND patient_id = %d',
            [ $tbl, PatientLoginRepository::KIND_BINDING, $pat_uid, 7002 ]
        );
        $summary = $validator->validate_and_recompute();
        self::assertGreaterThanOrEqual( 1, $summary['bindings_closed'] );
        $closed = $db->fetchRow(
            'SELECT state, live_key FROM %i WHERE kind = %s AND wp_user_id = %d AND patient_id = %d',
            [ $tbl, PatientLoginRepository::KIND_BINDING, $pat_uid, 7002 ]
        );
        self::assertSame( [ 'state' => PatientLoginRepository::STATE_CLOSED, 'live_key' => null ], $closed );
    }

    /** T8d: `clear_all_wp_sessions()` removes persisted `session_tokens` usermeta for two different seeded users and empties `WP_User_Meta_Session_Tokens::get_all()` for both. */
    public function testT8dClearAllWpSessionsDestroysPersistedTokens(): void {
        $db   = App::db();
        $uid1 = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_DOCTOR ] );
        $uid2 = (int) self::factory()->user->create( [ 'role' => RolesAndCapabilities::ROLE_PATIENT ] );
        self::assertGreaterThan( 0, $uid1, 'fixture precondition: doctor WP user' );
        self::assertGreaterThan( 0, $uid2, 'fixture precondition: patient WP user' );
        self::assertNotSame( $uid1, $uid2, 'fixture precondition: two distinct users required' );

        $mgr1   = WP_Session_Tokens::get_instance( $uid1 );
        $mgr2   = WP_Session_Tokens::get_instance( $uid2 );
        self::assertInstanceOf( \WP_User_Meta_Session_Tokens::class, $mgr1 );
        self::assertInstanceOf( \WP_User_Meta_Session_Tokens::class, $mgr2 );
        $token1 = $mgr1->create( time() + 3600 );
        $token2 = $mgr2->create( time() + 3600 );
        self::assertNotSame( '', $token1, 'fixture precondition: user 1 session token created' );
        self::assertNotSame( '', $token2, 'fixture precondition: user 2 session token created' );

        $before_uid1 = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key = %s',
            [ $db->wpdb()->usermeta, $uid1, 'session_tokens' ]
        );
        $before_uid2 = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key = %s',
            [ $db->wpdb()->usermeta, $uid2, 'session_tokens' ]
        );
        self::assertGreaterThanOrEqual( 1, $before_uid1, 'fixture read-back: user 1 session_tokens row must exist before clearing' );
        self::assertGreaterThanOrEqual( 1, $before_uid2, 'fixture read-back: user 2 session_tokens row must exist before clearing' );
        self::assertNotEmpty( $mgr1->get_all(), 'fixture read-back: user 1 session manager must hold active token before clearing' );
        self::assertNotEmpty( $mgr2->get_all(), 'fixture read-back: user 2 session manager must hold active token before clearing' );

        ( new RestorePatientLoginKeyValidator( $db ) )->clear_all_wp_sessions();

        $after_count = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM %i WHERE meta_key = %s',
            [ $db->wpdb()->usermeta, 'session_tokens' ]
        );
        $after_uid1 = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key = %s',
            [ $db->wpdb()->usermeta, $uid1, 'session_tokens' ]
        );
        $after_uid2 = (int) $db->fetchValue(
            'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key = %s',
            [ $db->wpdb()->usermeta, $uid2, 'session_tokens' ]
        );
        self::assertSame( 0, $after_count, 'clear_all_wp_sessions() must leave zero session_tokens usermeta rows globally' );
        self::assertSame( 0, $after_uid1, 'clear_all_wp_sessions() must leave zero session_tokens usermeta rows for user 1' );
        self::assertSame( 0, $after_uid2, 'clear_all_wp_sessions() must leave zero session_tokens usermeta rows for user 2' );
        self::assertSame( [], WP_Session_Tokens::get_instance( $uid1 )->get_all() );
        self::assertSame( [], WP_Session_Tokens::get_instance( $uid2 )->get_all() );
    }

    /** T9: `BackupService::restoreApply()` refuses populated target (`RESTORE_TARGET_NOT_EMPTY`); `require_restore_host()` via reflection yields `RESTORE_FILE_LOCK_UNSUPPORTED`, and direct `BackupService::restore_teardown()` yields `RESTORE_LEGACY_LINK_GATE_REQUIRED`. */
    public function testT9ExistingRestoreGatesRemainClosed(): void {
        $meta      = $this->backups->createBackup( 'wb1-t9' );
        $backup_id = (string) $meta['backup_id'];

        $apply_code = '';
        try {
            $this->backups->restoreApply( $backup_id, true );
            self::fail( 'Expected restoreApply on populated target to refuse.' );
        } catch ( BackupException $e ) {
            $apply_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_TARGET_NOT_EMPTY',
            $apply_code,
            sprintf( 'Expected RESTORE_TARGET_NOT_EMPTY on populated target; got errorCode=%s', $apply_code )
        );

        $host_guard = new \ReflectionMethod( BackupService::class, 'require_restore_host' );
        $host_guard->setAccessible( true );
        $host_code = '';
        try {
            $host_guard->invoke( $this->backups );
            self::fail( 'Expected RESTORE_FILE_LOCK_UNSUPPORTED from require_restore_host.' );
        } catch ( BackupException $e ) {
            $host_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_FILE_LOCK_UNSUPPORTED',
            $host_code,
            sprintf( 'Expected RESTORE_FILE_LOCK_UNSUPPORTED; got errorCode=%s', $host_code )
        );

        $teardown_code = '';
        try {
            $this->backups->restore_teardown();
            self::fail( 'Expected RESTORE_LEGACY_LINK_GATE_REQUIRED from restore_teardown.' );
        } catch ( BackupException $e ) {
            $teardown_code = $e->getErrorCode();
        }
        self::assertSame(
            'RESTORE_LEGACY_LINK_GATE_REQUIRED',
            $teardown_code,
            sprintf( 'Expected RESTORE_LEGACY_LINK_GATE_REQUIRED; got errorCode=%s', $teardown_code )
        );
    }

    /**
     * W5 branch 1: orphan credential rows keyed by a free snapshot id are removed when the user is created.
     * Reached guard: WpUserRestorePolicy::clear_orphan_credentials() runs before wp_insert_user().
     * Fails without: a later user that takes the snapshot id would inherit the old application passwords and sessions.
     */
    public function testW5OrphanCredentialsUnderAFreeSnapshotIdAreCleared(): void {
        $db     = App::db();
        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $old_id = $max_id + 621;
        self::assertFalse( get_userdata( $old_id ), 'fixture precondition: the snapshot id is free' );
        $db->execute(
            'INSERT INTO %i (user_id, meta_key, meta_value) VALUES (%d, %s, %s), (%d, %s, %s)',
            [
                $db->wpdb()->usermeta,
                $old_id,
                '_application_passwords',
                'a:1:{i:0;a:1:{s:4:"uuid";s:6:"w5orph";}}',
                $old_id,
                'session_tokens',
                'a:1:{s:6:"w5orph";a:1:{s:10:"expiration";i:1999999999;}}',
            ]
        );
        $login    = 'wb1_w5_' . $this->next_token();
        $snapshot = [
            'schema_version' => WpUserSnapshotExporter::SNAPSHOT_SCHEMA_VERSION,
            'users'          => [
                [
                    'ID'              => $old_id,
                    'user_login'      => $login,
                    'user_nicename'   => $login,
                    'user_email'      => $login . '@example.test',
                    'user_url'        => '',
                    'user_registered' => '2026-11-20 10:00:00',
                    'user_status'     => 0,
                    'display_name'    => 'W5 Patient',
                    'roles'           => [ RolesAndCapabilities::ROLE_PATIENT ],
                    'usermeta'        => [],
                ],
            ],
        ];
        $policy   = new WpUserRestorePolicy( $db );
        $assigned = [];
        $policy->apply_plan( $policy->plan( $snapshot ), $assigned );

        self::assertArrayHasKey( $old_id, $assigned, 'fixture: the user is created' );
        self::assertNotSame( $old_id, $assigned[ $old_id ], 'fixture: the created user has a new id' );
        self::assertSame(
            0,
            (int) $db->fetchValue(
                'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key IN (%s, %s)',
                [ $db->wpdb()->usermeta, $old_id, '_application_passwords', 'session_tokens' ]
            ),
            'the orphan credential rows under the snapshot id are gone'
        );
    }

    /**
     * W5 branch 2: when an existing user holds the snapshot id, its credentials are not touched.
     * Reached guard: clear_orphan_credentials() returns early when the snapshot id is held (called by reflection;
     * the create path refuses an id that is held, so this branch is reachable only through this unit).
     * Fails without: the existing user would lose its application passwords and sessions.
     */
    public function testW5SnapshotIdHeldByAnExistingUserKeepsItsCredentials(): void {
        $db   = App::db();
        $held = (int) self::factory()->user->create(
            [
                'user_login' => 'wb1_w5h_' . $this->next_token(),
                'user_email' => 'wb1_w5h_' . $this->next_token() . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_PATIENT,
            ]
        );
        $apps     = [ [ 'uuid' => 'w5held', 'name' => 'kept' ] ];
        $sessions = [ 'w5held' => [ 'expiration' => 1999999999 ] ];
        update_user_meta( $held, '_application_passwords', $apps );
        update_user_meta( $held, 'session_tokens', $sessions );

        $method = new \ReflectionMethod( WpUserRestorePolicy::class, 'clear_orphan_credentials' );
        $method->setAccessible( true );
        $method->invoke( new WpUserRestorePolicy( $db ), $held );

        self::assertSame( $apps, get_user_meta( $held, '_application_passwords', true ), 'the holder keeps its application passwords' );
        self::assertSame( $sessions, get_user_meta( $held, 'session_tokens', true ), 'the holder keeps its sessions' );
    }

    private function next_token(): string {
        ++self::$seq;

        return dechex( self::$seq ) . bin2hex( random_bytes( 3 ) );
    }

    private function next_mobile(): string {
        ++self::$seq;

        return '0912' . str_pad( (string) ( ( self::$seq % 8999999 ) + 1000000 ), 7, '0', STR_PAD_LEFT );
    }

    private function remove_tree( string $path ): void {
        if ( '' === $path || ! is_dir( $path ) ) {
            return;
        }
        $items = @scandir( $path );
        if ( ! is_array( $items ) ) {
            return;
        }
        foreach ( $items as $item ) {
            if ( '.' === $item || '..' === $item ) {
                continue;
            }
            $full = $path . '/' . $item;
            if ( is_dir( $full ) ) {
                $this->remove_tree( $full );
            } else {
                @unlink( $full );
            }
        }
        @rmdir( $path );
    }
}
