<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Application\Backup\RestoreTableLoader;
use ClinicCore\Application\Backup\RestoreUserIdMap;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Backup\RestoreDumpReader;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use WP_Session_Tokens;
use WP_UnitTestCase;

/**
 * RESTORE-STEP3 — restore of WordPress users with old => new id mapping.
 *
 * Each restore cell runs the real map-mode loader path (RestoreUserIdMap::build(),
 * RestoreTableLoader::preflight() and load() inside its single transaction), the same entry the
 * existing restore tests use. restoreApply() itself stays hard-closed (see the R6 cell).
 *
 * Absence checks read the database directly, so a stale object cache does not hide or fake a row.
 * Each cell asserts the positive state first. DDL is not executed here, so withRealTables() is not used.
 */
final class RestoreUserRemapTest extends WP_UnitTestCase {

    private string $dump_file;
    private string $tmp_base;
    /** @var array<int, string> one stable login per snapshot id: the map entry and each lookup must name the same user */
    private array $logins = [];

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
        $this->dump_file = sys_get_temp_dir() . '/cpms-restore-remap-' . bin2hex( random_bytes( 6 ) ) . '.sql';
        $this->tmp_base  = sys_get_temp_dir() . '/cpms-restore-remap-base-' . bin2hex( random_bytes( 5 ) );
        @mkdir( $this->tmp_base . '/files', 0750, true );
    }

    protected function tearDown(): void {
        foreach ( (array) glob( $this->dump_file . '*' ) as $path ) {
            if ( is_file( (string) $path ) ) {
                unlink( (string) $path );
            }
        }
        $this->remove_tree( $this->tmp_base );
        parent::tearDown();
    }

    /**
     * Cell old_user_id_now_belongs_to_someone_else — the target already has a user whose id equals
     * an old backup user id. The restore must refuse that entry before a write, and the
     * target user must keep its own login, email and password hash.
     * Reached guard: RestoreUserIdMap::build() refuses RESTORE_USER_ID_COLLISION before the first write.
     * Fails without: the entry would be planned and the restored person's rows would attach to that user.
     */
    public function test_old_user_id_now_belongs_to_someone_else_is_refused_before_any_write(): void {
        $db       = App::db();
        $login    = 'rur_t4_' . $this->token();
        $target   = (int) self::factory()->user->create(
            [
                'user_login' => $login,
                'user_email' => $login . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_MANAGER,
            ]
        );
        $before   = $this->user_row($target);
        self::assertNotNull($before, 'positive state: the target user exists before the restore');

        $writes = [];
        $spy    = $this->write_spy($writes);
        $code   = '';
        add_filter('query', $spy);
        try {
            ( new RestoreUserIdMap($db) )->build(
                [ 'users' => [ $this->user_entry($target, 'rur_other_' . $this->token(), RolesAndCapabilities::ROLE_PATIENT) ] ],
                1
            );
            self::fail('Expected RESTORE_USER_ID_COLLISION; the build succeeded.');
        } catch (BackupException $error) {
            $code = $error->getErrorCode();
        } finally {
            remove_filter('query', $spy);
        }

        self::assertSame('RESTORE_USER_ID_COLLISION', $code, 'an old id that belongs to someone else is refused');
        self::assertSame([], $writes, 'the refusal performs zero writes');
        self::assertSame($before, $this->user_row($target), 'the target user keeps its login, email and password hash');
    }

    /**
     * Cell created_user_gets_the_id_the_map_holds — a missing non-administrator user is created
     * through the WordPress user API, the map receives its new id before a remap, and the
     * restored patient login points at that id.
     * Reached guard: WpUserRestorePolicy::apply_plan() then RestoreUserIdMap::assign_created() inside load().
     * Fails without: the row would keep the snapshot id, which no user row carries.
     */
    public function test_created_user_gets_the_id_the_map_holds_before_any_remap(): void {
        $db  = App::db();
        $old = $this->fresh_id();
        $this->dump_fixture(
            function () use ($old): void {
                $this->insert_account_row(1, $old, $old, '09121000001');
            }
        );

        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_PATIENT) ]);
        self::assertSame([ $old ], $map->pending_ids(), 'fixture: the missing user waits for its new id');
        self::assertArrayNotHasKey($old, $map->ids(), 'fixture: no id is mapped before the user API returns one');

        $this->load_with($map);

        $new = $this->user_id_by_login($this->login_of($old));
        self::assertNotNull($new, 'positive state: the created user exists after the load');
        self::assertSame($new, $map->ids()[ $old ] ?? null, 'the map holds the id WordPress returned');
        self::assertSame([], $map->pending_ids(), 'the map is complete after the user step');
        self::assertSame(
            (string) $new,
            (string) $db->fetchValue('SELECT wp_user_id FROM %i WHERE id = %d', [ $db->table('cpms_patient_logins'), 1 ]),
            'the restored login is remapped to the created user'
        );
    }

    /**
     * Cell created_user_has_no_usable_password — the created user keeps the unusable sentinel
     * instead of a password hash, with no application passwords and no sessions.
     * Reached guard: create_user_through_wp_api() seals user_pass with the sentinel after wp_insert_user().
     * Fails without: wp_insert_user() would leave a usable random-password hash behind.
     */
    public function test_created_user_has_no_usable_password(): void {
        $old = $this->fresh_id();
        $this->dump_fixture(
            function () use ($old): void {
                $this->insert_account_row(1, $old, $old, '09121000002');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_PATIENT) ]);

        $this->load_with($map);

        $new = $this->user_id_by_login($this->login_of($old));
        self::assertNotNull($new, 'positive state: the created user exists');
        self::assertSame(WpUserRestorePolicy::UNUSABLE_PASSWORD_SENTINEL, (string) $this->user_row($new)['user_pass'], 'the password is the sentinel');
        self::assertFalse(wp_check_password('', WpUserRestorePolicy::UNUSABLE_PASSWORD_SENTINEL, $new), 'an empty password does not match');
        self::assertSame([], WP_Session_Tokens::get_instance($new)->get_all(), 'the created user has no sessions');
        self::assertSame('', (string) get_user_meta($new, '_application_passwords', true), 'the created user has no application passwords');
    }

    /**
     * Cell created_user_journals_its_source_id — the usermeta journal keeps the snapshot id of a
     * created user, so teardown and step 4 can find the users this restore created.
     * Reached guard: create_user_through_wp_api() writes SOURCE_ID_META with the snapshot id.
     * Fails without: no record would link the created user to its backup source.
     */
    public function test_created_user_journals_its_source_id(): void {
        $old = $this->fresh_id();
        $this->dump_fixture(
            function () use ($old): void {
                $this->insert_account_row(1, $old, $old, '09121000003');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_PATIENT) ]);

        $this->load_with($map);

        $new = $this->user_id_by_login($this->login_of($old));
        self::assertNotNull($new, 'positive state: the created user exists');
        self::assertSame((string) $old, (string) get_user_meta($new, WpUserRestorePolicy::SOURCE_ID_META, true), 'the journal holds the snapshot id');
    }

    /**
     * Cell created_user_carries_only_the_allowed_role — the created user gets the single allowed
     * CPMS role and no administrator capability.
     * Reached guard: the capabilities usermeta is rewritten to the allowlisted roles after creation.
     * Fails without: the WordPress default role would stay on the restored user.
     */
    public function test_created_user_carries_only_the_allowed_role(): void {
        $db  = App::db();
        $old = $this->fresh_id();
        $this->dump_fixture(
            function () use ($old): void {
                $this->insert_account_row(1, $old, $old, '09121000004');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_DOCTOR) ]);

        $this->load_with($map);

        $new = $this->user_id_by_login($this->login_of($old));
        self::assertNotNull($new, 'positive state: the created user exists');
        $caps = get_user_meta($new, $db->dbPrefix() . 'capabilities', true);
        self::assertIsArray($caps, 'the capabilities usermeta is written');
        self::assertSame([ RolesAndCapabilities::ROLE_DOCTOR ], array_keys($caps), 'only the snapshot CPMS role is granted');
        self::assertArrayNotHasKey('administrator', $caps, 'no administrator capability is granted');
    }

    /**
     * Cell same_person_keeps_its_id_and_hash — a target user that matches id, login and email is
     * mapped to itself and its password hash, journal and rows stay as they were.
     * Reached guard: the already_same_person branch of build() maps old => old and apply_plan() skips it.
     * Fails without: the existing user would be re-created or re-passworded.
     */
    public function test_same_person_keeps_its_id_and_hash(): void {
        $db    = App::db();
        $login = 'rur_same_' . $this->token();
        $uid   = (int) self::factory()->user->create(
            [
                'user_login' => $login,
                'user_email' => $login . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_PATIENT,
            ]
        );
        $before = $this->user_row($uid);
        self::assertNotNull($before, 'positive state: the target user exists');
        $this->dump_fixture(
            function () use ($uid): void {
                $this->insert_account_row(1, $uid, $uid, '09121000005');
            }
        );

        $map = $this->build_map([ $this->user_entry($uid, $login, RolesAndCapabilities::ROLE_PATIENT) ]);
        self::assertSame($uid, $map->ids()[ $uid ] ?? null, 'the same person maps to itself');

        $this->load_with($map);

        self::assertSame($before, $this->user_row($uid), 'the existing user row is unchanged');
        self::assertSame('', (string) get_user_meta($uid, WpUserRestorePolicy::SOURCE_ID_META, true), 'no journal is written for an existing user');
        self::assertSame(
            (string) $uid,
            (string) $db->fetchValue('SELECT wp_user_id FROM %i WHERE id = %d', [ $db->table('cpms_patient_logins'), 1 ]),
            'the restored login keeps the same id'
        );
    }

    /**
     * Cell skipped_administrator_notification_is_dropped_and_counted — a notification whose recipient is a
     * skipped administrator is dropped and counted (D-N1); a notification of a created user is kept with its new id.
     * Reached guard: RestoreUserIdMap::remap_row() returns null for cpms_notifications when recipient_is_skipped().
     * Fails without: the row would keep the administrator id, which names another person after the restore.
     */
    public function test_skipped_administrator_notification_is_dropped_and_counted(): void {
        $db    = App::db();
        $admin = $this->make_administrator();
        $fresh = $this->fresh_id();
        $this->dump_fixture(
            function () use ($admin, $fresh): void {
                $this->insert_org_clinic();
                $this->insert_notification(1, $admin);
                $this->insert_notification(2, $fresh);
            }
        );
        $map = $this->build_map([
            [ 'ID' => $admin, 'user_login' => $this->login_of($admin), 'user_email' => $this->login_of($admin) . '@example.test', 'roles' => [ 'administrator' ] ],
            $this->user_entry($fresh, $this->login_of($fresh), RolesAndCapabilities::ROLE_PATIENT),
        ]);
        self::assertSame([ $admin ], $map->skipped_ids(), 'fixture: the administrator is skipped');

        $this->load_with($map);

        $new = $map->ids()[ $fresh ] ?? 0;
        self::assertGreaterThan(0, $new, 'fixture: the created user has a new id');
        self::assertSame(1, $map->notifications_dropped(), 'the notification of the skipped administrator is dropped and counted');
        $rows = $db->fetch_all_strict('SELECT id, recipient_wp_user_id FROM %i ORDER BY id', [ $db->table('cpms_notifications') ]);
        self::assertCount(1, $rows, 'one notification remains');
        self::assertSame('2', (string) $rows[0]['id']);
        self::assertSame((string) $new, (string) $rows[0]['recipient_wp_user_id'], 'the kept notification names the created user');
    }

    /**
     * Cell unmapped_notification_recipient_still_refuses — a notification whose recipient is neither mapped nor a
     * skipped administrator still refuses the load; no created user and no notification row survive.
     * Reached guard: refuse_reference() in remap_row() for cpms_notifications.recipient_wp_user_id (reason E_UNMAPPED).
     * Fails without: the row would be written with an id that names a person outside the restore.
     */
    public function test_unmapped_notification_recipient_still_refuses(): void {
        $db      = App::db();
        $fresh   = $this->fresh_id();
        $unknown = $fresh + 1000;
        $this->dump_fixture(
            function () use ($unknown): void {
                $this->insert_org_clinic();
                $this->insert_notification(1, $unknown);
            }
        );
        $map = $this->build_map([ $this->user_entry($fresh, $this->login_of($fresh), RolesAndCapabilities::ROLE_PATIENT) ]);

        $code = $this->load_expecting_refusal($map);

        self::assertSame('RESTORE_USER_UNMAPPED_REFERENCE', $code, 'an unmapped recipient refuses the load');
        self::assertSame(0, $map->notifications_dropped(), 'nothing is dropped for an unmapped recipient');
        self::assertNull($this->user_id_by_login($this->login_of($fresh)), 'the refused load leaves no created user');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_notifications') ]), 'no notification row survives');
    }

    /**
     * Cell failure_after_user_creation_leaves_no_half_mapped_rows — the created user is inserted
     * first, then a later row refuses. The read-back shows neither the user nor its rows.
     * The later row names an id that is neither mapped nor skipped (a skipped administrator would be dropped, D-N1).
     * Reached guard: the single loader transaction rolls back after apply_plan() has created the user.
     * Fails without: the user and the account row would stay as a half-mapped restore.
     */
    public function test_failure_after_user_creation_leaves_no_half_mapped_rows(): void {
        $db    = App::db();
        $admin = $this->make_administrator();
        $fresh   = $this->fresh_id();
        $login   = $this->login_of($fresh);
        $unknown = $fresh + 1000;
        $this->dump_fixture(
            function () use ($unknown, $fresh): void {
                $this->insert_org_clinic();
                $this->insert_account_row(1, $fresh, $fresh, '09121000006');
                $this->insert_notification(2, $unknown);
            }
        );
        $map = $this->build_map([
            [ 'ID' => $admin, 'user_login' => $this->login_of($admin), 'user_email' => $this->login_of($admin) . '@example.test', 'roles' => [ 'administrator' ] ],
            $this->user_entry($fresh, $login, RolesAndCapabilities::ROLE_PATIENT),
        ]);

        $inserts = [];
        $spy     = $this->insert_spy($inserts, $db->wpdb()->users);
        add_filter('query', $spy);
        try {
            $code = $this->load_expecting_refusal($map);
        } finally {
            remove_filter('query', $spy);
        }

        self::assertSame('RESTORE_USER_UNMAPPED_REFERENCE', $code, 'the later row refuses the load');
        self::assertNotEmpty($inserts, 'positive state: the user creation reached the database before the refusal');
        self::assertNull($this->user_id_by_login($login), 'the created user is rolled back');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_patient_logins') ]), 'the account row is rolled back');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_notifications') ]), 'no notification row survives');
    }

    /**
     * Cell account_key_follows_the_created_users_new_id — the account key of a created user is
     * recomputed from its new id, not carried over from the snapshot.
     * Reached guard: RestoreUserIdMap::remap_row() sets account_key to the mapped wp_user_id.
     * Fails without: the account key would still hold the snapshot id.
     */
    public function test_account_key_follows_the_created_users_new_id(): void {
        $db  = App::db();
        $old = $this->fresh_id();
        $this->dump_fixture(
            function () use ($old): void {
                $this->insert_account_row(1, $old, $old, '09121000007');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_PATIENT) ]);

        $this->load_with($map);

        $new = $this->user_id_by_login($this->login_of($old));
        self::assertNotNull($new, 'positive state: the created user exists');
        self::assertNotSame($old, $new, 'fixture: the created id differs from the snapshot id');
        $row = $db->fetchRow('SELECT kind, state, wp_user_id, account_key, live_key FROM %i WHERE id = %d', [ $db->table('cpms_patient_logins'), 1 ]);
        self::assertSame(
            [ 'kind' => 'account', 'state' => 'active', 'wp_user_id' => (string) $new, 'account_key' => (string) $new, 'live_key' => null ],
            $row,
            'the account key is the new id and the row stays active'
        );
    }

    /**
     * Cell account_key_mismatch_refuses_a_created_user_load — a snapshot account key that differs
     * from the snapshot user id refuses the load, and the created user is rolled back too.
     * Reached guard: source_account_key() in remap_row() refuses RESTORE_ACCOUNT_KEY_MISMATCH.
     * Fails without: the mismatched key would be written to the target.
     */
    public function test_account_key_mismatch_refuses_a_created_user_load(): void {
        $db  = App::db();
        $old = $this->fresh_id();
        $login = $this->login_of($old);
        $this->dump_fixture(
            function () use ($old): void {
                $this->insert_account_row(1, $old, $old + 100000, '09121000008');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $login, RolesAndCapabilities::ROLE_PATIENT) ]);

        $inserts = [];
        $spy     = $this->insert_spy($inserts, $db->wpdb()->users);
        add_filter('query', $spy);
        try {
            $code = $this->load_expecting_refusal($map);
        } finally {
            remove_filter('query', $spy);
        }

        self::assertSame('RESTORE_ACCOUNT_KEY_MISMATCH', $code, 'the mismatched account key refuses the load');
        self::assertNotEmpty($inserts, 'positive state: the user creation reached the database before the refusal');
        self::assertNull($this->user_id_by_login($login), 'the created user is rolled back');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_patient_logins') ]), 'the account row is rolled back');
    }

    /**
     * Cell overlapping_account_ids — the first created user takes the id the second snapshot user
     * had, and the reverse. Each account row must end on the person it belonged to.
     * Reached guard: one remap per row against the completed map, with account_key following the row.
     * Fails without: a second application of the map would send each row to the other person.
     */
    public function test_overlapping_account_ids_attach_each_row_to_the_right_person(): void {
        $db    = App::db();
        $probe = (int) self::factory()->user->create();
        $old_a = $probe + 2;
        $old_b = $probe + 1;
        $this->dump_fixture(
            function () use ($old_a, $old_b): void {
                $this->insert_account_row(1, $old_a, $old_a, '09121000009');
                $this->insert_account_row(2, $old_b, $old_b, '09121000010');
            }
        );
        $login_a = $this->login_of($old_a);
        $login_b = $this->login_of($old_b);
        $map     = $this->build_map([
            $this->user_entry($old_a, $login_a, RolesAndCapabilities::ROLE_PATIENT),
            $this->user_entry($old_b, $login_b, RolesAndCapabilities::ROLE_PATIENT),
        ]);

        $this->load_with($map);

        $new_a = $this->user_id_by_login($login_a);
        $new_b = $this->user_id_by_login($login_b);
        self::assertNotNull($new_a, 'positive state: user A exists');
        self::assertNotNull($new_b, 'positive state: user B exists');
        self::assertSame($probe + 1, $new_a, 'overlap proven: user A took the id that was user B snapshot id');
        self::assertSame($probe + 2, $new_b, 'overlap proven: user B took the id that was user A snapshot id');
        $rows = $db->fetchAll('SELECT id, wp_user_id, account_key FROM %i WHERE id IN (1, 2) ORDER BY id', [ $db->table('cpms_patient_logins') ]);
        self::assertSame(
            [
                [ 'id' => '1', 'wp_user_id' => (string) $new_a, 'account_key' => (string) $new_a ],
                [ 'id' => '2', 'wp_user_id' => (string) $new_b, 'account_key' => (string) $new_b ],
            ],
            $rows,
            'each account row is attached to the person it belonged to'
        );
    }

    /**
     * Cell overlapping_notification_ids — the same crossing for a plain relational column: each
     * notification keeps the author it had, mapped once.
     * Reached guard: remap_row() on recipient_wp_user_id for each row of the notification batch.
     * Fails without: the notifications would name the wrong recipient after the crossing.
     */
    public function test_overlapping_notification_ids_attach_each_row_to_the_right_person(): void {
        $db    = App::db();
        $probe = (int) self::factory()->user->create();
        $old_a = $probe + 2;
        $old_b = $probe + 1;
        $this->dump_fixture(
            function () use ($old_a, $old_b): void {
                $this->insert_org_clinic();
                $this->insert_notification(1, $old_a);
                $this->insert_notification(2, $old_b);
            }
        );
        $login_a = $this->login_of($old_a);
        $login_b = $this->login_of($old_b);
        $map     = $this->build_map([
            $this->user_entry($old_a, $login_a, RolesAndCapabilities::ROLE_PATIENT),
            $this->user_entry($old_b, $login_b, RolesAndCapabilities::ROLE_PATIENT),
        ]);

        $this->load_with($map);

        $new_a = $this->user_id_by_login($login_a);
        $new_b = $this->user_id_by_login($login_b);
        self::assertNotNull($new_a, 'positive state: user A exists');
        self::assertSame($probe + 1, $new_a, 'overlap proven: user A took the id that was user B snapshot id');
        self::assertSame(
            [ (string) $new_a, (string) $new_b ],
            [
                (string) $db->fetchValue('SELECT recipient_wp_user_id FROM %i WHERE id = %d', [ $db->table('cpms_notifications'), 1 ]),
                (string) $db->fetchValue('SELECT recipient_wp_user_id FROM %i WHERE id = %d', [ $db->table('cpms_notifications'), 2 ]),
            ],
            'each notification keeps the author it had'
        );
    }

    /**
     * Cell user_keyed_rate_buckets_are_dropped — the buckets whose keys name a WordPress user id
     * are absent after the load; the number of dropped rows is the number seeded.
     * Reached guard: insert_batch() drops rows whose window_key fails rate_key_is_restorable().
     * Fails without: restored buckets would throttle whichever person now holds the old id.
     */
    public function test_user_keyed_rate_buckets_are_dropped(): void {
        $db  = App::db();
        $old = $this->fresh_id();
        $keys = [ 'pl-acct:%d', 'reg-acct:%d', 'booking-%d', 'files:upload:%d', 'msg_send_%d', 'msg_read_%d', 'rt_notif_%d', 'rt_queue_%d', 'rt_queue_portal_%d', 'sms-patient-%d', 'sms-test-%d', 'sms-send-%d', 'sms-tmpl-%d', 'pricing_write_%d' ];
        $this->dump_fixture(
            function () use ($db, $old, $keys): void {
                $this->insert_account_row(1, $old, $old, '09121000011');
                foreach ( $keys as $pattern ) {
                    $this->insert_rate_row(sprintf( $pattern, $old ));
                }
                self::assertSame(count($keys), (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_rate_limits') ]), 'fixture: the user-keyed buckets are seeded');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_PATIENT) ]);

        [ , $loader ] = $this->load_with($map);

        self::assertSame(count($keys), $loader->rate_rows_dropped(), 'the user-keyed buckets are dropped and counted');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_rate_limits') ]), 'no user-keyed bucket survives the load');
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_patient_logins') ]), 'positive state: the account row is loaded');
    }

    /**
     * Cell non_user_buckets_survive — buckets keyed by IP, hashed mobile or hashed national id are
     * kept, while an unclassified bucket is dropped and counted.
     * Reached guard: rate_key_is_restorable() admits only the positively classified prefixes.
     * Fails without: the classifier would drop login and OTP limits, or keep an unknown bucket.
     */
    public function test_non_user_buckets_survive_and_unclassified_ones_are_dropped(): void {
        $db  = App::db();
        $old = $this->fresh_id();
        $kept = [ 'login-ip:203.0.113.7', 'otp-day:' . str_repeat('a', 64), 'pl-ip:' . str_repeat('b', 64), 'nid:' . str_repeat('c', 64) ];
        $this->dump_fixture(
            function () use ($db, $old, $kept): void {
                $this->insert_account_row(1, $old, $old, '09121000012');
                foreach ( $kept as $key ) {
                    $this->insert_rate_row($key);
                }
                $this->insert_rate_row('mystery-bucket');
                self::assertSame(count($kept) + 1, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_rate_limits') ]), 'fixture: the buckets are seeded');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_PATIENT) ]);

        [ , $loader ] = $this->load_with($map);

        self::assertSame(1, $loader->rate_rows_dropped(), 'only the unclassified bucket is dropped');
        $survivors = array_map(
            static fn (array $row): string => (string) $row['window_key'],
            $db->fetchAll('SELECT window_key FROM %i ORDER BY window_key', [ $db->table('cpms_rate_limits') ])
        );
        sort($kept);
        self::assertSame($kept, $survivors, 'the surviving buckets are exactly the classified non-user buckets');
    }

    /**
     * Cell classifier_refuses_user_keyed_patterns — the classifier admits no key that a user-id
     * builder produces, and admits the non-user builders.
     * Reached guard: RestoreTableLoader::rate_key_is_restorable() prefix list.
     * Fails without: a user-keyed prefix added to the allowlist would survive the restore.
     */
    public function test_classifier_refuses_the_user_keyed_builder_patterns(): void {
        $user_keys = [ 'pl-acct:7', 'reg-acct:7', 'booking-7', 'files:upload:7', 'msg_send_7', 'msg_read_7', 'rt_notif_7', 'rt_queue_7', 'rt_queue_portal_7', 'sms-patient-7', 'sms-test-7', 'sms-send-7', 'sms-tmpl-7', 'pricing_write_7' ];
        foreach ( $user_keys as $key ) {
            self::assertFalse(RestoreTableLoader::rate_key_is_restorable($key), 'a user-keyed bucket is not restorable: ' . $key);
        }
        foreach ( [ 'login-ip:x', 'login-user:x', 'otp-ip:x', 'otp-verify-ip:x', 'otp-day:x', 'otp-hour:x', 'pl-ip:x', 'pl-mob:x', 'nid:x', 'reg-ip:x', 'reg-mob:x', 'reg-nid:x' ] as $key ) {
            self::assertTrue(RestoreTableLoader::rate_key_is_restorable($key), 'a non-user bucket is restorable: ' . $key);
        }
    }

    /**
     * Cell no_stale_user_derived_value — after a load with a created user, no account key, no
     * patient login and no user-keyed bucket still carries the snapshot id.
     * Reached guard: the map-mode load (remap, account key, bucket drop) in one transaction.
     * Fails without: one of the three checked places would still name the snapshot id.
     */
    public function test_no_stale_user_derived_value_is_left_after_load(): void {
        $db  = App::db();
        $old = $this->fresh_id();
        $this->dump_fixture(
            function () use ($db, $old): void {
                $this->insert_account_row(1, $old, $old, '09121000013');
                $this->insert_rate_row('pl-acct:' . $old);
                $this->insert_rate_row('login-ip:198.51.100.9');
            }
        );
        $map = $this->build_map([ $this->user_entry($old, $this->login_of($old), RolesAndCapabilities::ROLE_PATIENT) ]);

        $this->load_with($map);

        $new = $this->user_id_by_login($this->login_of($old));
        self::assertNotNull($new, 'positive state: the created user exists');
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM %i WHERE wp_user_id = %d', [ $db->table('cpms_patient_logins'), $new ]), 'positive state: the login points at the new id');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i WHERE wp_user_id = %d', [ $db->table('cpms_patient_logins'), $old ]), 'no login keeps the snapshot id');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i WHERE kind = %s AND account_key <> wp_user_id', [ $db->table('cpms_patient_logins'), 'account' ]), 'no account key differs from its user id');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i WHERE window_key = %s', [ $db->table('cpms_rate_limits'), 'pl-acct:' . $old ]), 'the user-keyed bucket is dropped');
        self::assertSame(1, (int) $db->fetchValue('SELECT COUNT(*) FROM %i WHERE window_key = %s', [ $db->table('cpms_rate_limits'), 'login-ip:198.51.100.9' ]), 'the non-user bucket survives');
    }

    /**
     * Cell hard_closes_stay_closed — restore_teardown() still refuses with
     * RESTORE_LEGACY_LINK_GATE_REQUIRED, and the file-lock gate still refuses with
     * RESTORE_FILE_LOCK_UNSUPPORTED (the gate restoreApply() calls before a user write).
     * Reached guard: BackupService::restore_teardown() and BackupService::require_restore_host().
     * Fails without: opening either gate would let the restore run past the closed step.
     * Not covered here: a full restoreApply() on a real artifact; it stays an OPEN ITEM for step 4.
     */
    public function test_hard_closes_stay_closed(): void {
        $service = new BackupService(
            App::db(),
            ProtectedBackupStore::active($this->tmp_base . '/backups'),
            new BackupSqlDumper(App::db()),
            App::installationSettings(),
            App::audit(),
            App::op(),
            $this->tmp_base . '/files'
        );

        $teardown = '';
        try {
            $service->restore_teardown();
            self::fail('restore_teardown must stay closed.');
        } catch (BackupException $error) {
            $teardown = $error->getErrorCode();
        }
        self::assertSame('RESTORE_LEGACY_LINK_GATE_REQUIRED', $teardown, 'teardown refuses with the legacy link gate code');

        $gate = new \ReflectionMethod(BackupService::class, 'require_restore_host');
        $lock = '';
        try {
            $gate->invoke($service);
            self::fail('require_restore_host must stay closed.');
        } catch (BackupException $error) {
            $lock = $error->getErrorCode();
        }
        self::assertSame('RESTORE_FILE_LOCK_UNSUPPORTED', $lock, 'the file-lock gate refuses with its code');
    }

    /**
     * Cell assign_created_is_validated_before_any_change — a duplicate target id refuses without
     * changing the pending set, and an incomplete map refuses before the first remap.
     * Reached guard: RestoreUserIdMap::assign_created() and assert_complete().
     * Fails without: two users could share one target id, or a row could be remapped before its user exists.
     */
    public function test_assign_created_is_validated_before_any_change(): void {
        $x = $this->fresh_id();
        $y = $x + 1;
        $map = $this->build_map([
            $this->user_entry($x, $this->login_of($x), RolesAndCapabilities::ROLE_PATIENT),
            $this->user_entry($y, $this->login_of($y), RolesAndCapabilities::ROLE_PATIENT),
        ]);
        self::assertSame([ $x, $y ], $map->pending_ids(), 'positive state: both created users wait for an id');

        $code = '';
        try {
            $map->assert_complete();
            self::fail('an incomplete map must refuse');
        } catch (BackupException $error) {
            $code = $error->getErrorCode();
        }
        self::assertSame('RESTORE_USER_MAP_INCOMPLETE', $code, 'an incomplete map refuses before a remap');

        $code = '';
        try {
            $map->assign_created([ $x => $x + 5000, $y => $x + 5000 ]);
            self::fail('a duplicate target id must refuse');
        } catch (BackupException $error) {
            $code = $error->getErrorCode();
        }
        self::assertSame('RESTORE_USER_MAP_INVALID', $code, 'a duplicate target id refuses');
        self::assertSame([ $x, $y ], $map->pending_ids(), 'the refused assignment changes nothing');
        self::assertSame([], $map->ids(), 'no mapping is written by the refused assignment');
    }


    /**
     * Cell nullable_reference_of_a_skipped_administrator_is_cleared — the backup lists an administrator
     * under an id that another, existing user holds. That administrator is skipped, so its reference in the
     * nullable column cpms_clinics.status_updated_by_wp_user_id becomes NULL; the holder keeps its account.
     * A skipped administrator in a notification recipient is dropped (test_skipped_administrator_notification_is_dropped_and_counted);
     * an unmapped recipient still refuses (test_unmapped_notification_recipient_still_refuses).
     * Reached guard: RestoreUserIdMap::remap_row() clears the reference when is_nullable() is true and the column is in CLEARABLE_REFERENCES (cpms_clinics.status_updated_by_wp_user_id is listed).
     * Fails without: the load would refuse with RESTORE_USER_UNMAPPED_REFERENCE, or the reference would name the holder.
     */
    public function test_skipped_admin_id_held_by_another_user_clears_a_nullable_reference(): void {
        $db   = App::db();
        $held = (int) self::factory()->user->create(
            [
                'user_login' => 'rur_held_' . $this->token(),
                'user_email' => 'rur_held_' . $this->token() . '@example.test',
                'role'       => RolesAndCapabilities::ROLE_PATIENT,
            ]
        );
        self::assertNotSame(1, $held, 'fixture: the held id is not the recovery admin id 1');
        $before = $this->user_row($held);
        self::assertNotNull($before, 'positive state: the holder exists before the restore');

        $this->dump_fixture(
            function () use ($db, $held): void {
                $this->insert_org_clinic();
                $db->execute( 'UPDATE %i SET status_updated_by_wp_user_id = %d WHERE id = 1', [ $db->table('cpms_clinics'), $held ] );
            }
        );
        $backup_login = 'rur_backup_admin_' . $this->token();
        $map          = $this->build_map(
            [ [ 'ID' => $held, 'user_login' => $backup_login, 'user_email' => $backup_login . '@example.test', 'roles' => [ 'administrator' ] ] ]
        );
        self::assertSame([ $held ], $map->skipped_ids(), 'fixture: the backup administrator is skipped');

        $this->load_with($map);

        $row = $db->fetchRow( 'SELECT status_updated_by_wp_user_id AS ref FROM %i WHERE id = 1', [ $db->table('cpms_clinics') ] );
        self::assertIsArray($row, 'positive state: the clinic row is loaded');
        self::assertNull($row['ref'], 'the reference of the skipped administrator is NULL, not the holder id');
        self::assertSame($before, $this->user_row($held), 'the holder keeps its login, email and password hash');
    }

    /**
     * Cell idempotency_rows_are_dropped_and_counted — an idempotency row is a replay record, so the restore
     * drops it and counts it. The row names a skipped administrator, so keeping it would attribute a request to a stranger.
     * Reached guard: RestoreUserIdMap::remap_row() returns null for cpms_idempotency_keys and insert_batch() skips it.
     * Fails without: the row would be inserted with a wp_user_id that names another person after the restore.
     */
    public function test_idempotency_rows_are_dropped_and_counted(): void {
        $db    = App::db();
        $admin = $this->make_administrator();
        $this->dump_fixture(
            function () use ($db, $admin): void {
                $this->insert_org_clinic();
                self::assertTrue(
                    $db->insert(
                        'cpms_idempotency_keys',
                        [
                            'key'           => 'rur-idem-' . $this->token(),
                            'clinic_id'     => 1,
                            'wp_user_id'    => $admin,
                            'endpoint'      => 'rur.test',
                            'status'        => 0,
                            'response_json' => '{"ok":true}',
                            'created_at'    => '2026-12-01 00:00:00.000',
                        ]
                    )
                );
            }
        );
        $map = $this->build_map([ [ 'ID' => $admin, 'user_login' => $this->login_of($admin), 'user_email' => $this->login_of($admin) . '@example.test', 'roles' => [ 'administrator' ] ] ]);

        $this->load_with($map);

        self::assertSame(1, $map->json_rows_dropped(), 'the dropped idempotency row is counted');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_idempotency_keys') ]), 'no idempotency row is restored');
    }

    /**
     * Cell job_of_a_skipped_administrator_is_dropped_and_a_created_actor_is_remapped — a job whose payload
     * actor_id names a skipped administrator is dropped and counted; a job of a created user gets the new id.
     * Reached guard: RestoreUserIdMap::remap_job_payload() for cpms_jobs.
     * Fails without: the job would keep the old actor id, which after restore names another person.
     */
    public function test_job_of_a_skipped_admin_is_dropped_and_a_created_actor_is_remapped(): void {
        $db    = App::db();
        $admin = $this->make_administrator();
        $fresh = $this->fresh_id();
        $this->dump_fixture(
            function () use ($db, $admin, $fresh): void {
                $this->insert_org_clinic();
                $this->insert_job_row(1, [ 'actor_id' => $admin, 'type' => 'report.export' ]);
                $this->insert_job_row(2, [ 'actor_id' => $fresh, 'type' => 'report.export' ]);
            }
        );
        $map = $this->build_map(
            [
                [ 'ID' => $admin, 'user_login' => $this->login_of($admin), 'user_email' => $this->login_of($admin) . '@example.test', 'roles' => [ 'administrator' ] ],
                $this->user_entry($fresh, $this->login_of($fresh), RolesAndCapabilities::ROLE_PATIENT),
            ]
        );

        $this->load_with($map);

        $new = $map->ids()[ $fresh ] ?? 0;
        self::assertGreaterThan(0, $new, 'fixture: the created user has a new id');
        self::assertSame(1, $map->json_rows_dropped(), 'only the skipped administrator job is dropped and counted');
        $rows = $db->fetch_all_strict('SELECT id, payload_json FROM %i ORDER BY id', [ $db->table('cpms_jobs') ]);
        self::assertCount(1, $rows, 'one job remains');
        self::assertSame('2', (string) $rows[0]['id']);
        self::assertSame($new, (int) json_decode( (string) $rows[0]['payload_json'], true )['actor_id'], 'the created actor carries its new id');
    }

    /**
     * Cell operational_context_naming_a_skipped_administrator_becomes_null — wp_user_id of an operational
     * log context that names a skipped administrator becomes JSON null and is counted; a created actor
     * takes its new id; free text is left unchanged.
     * Reached guard: RestoreUserIdMap::remap_operational_context() for cpms_operational_logs.
     * Fails without: the context would keep the administrator id, which names another person after restore.
     */
    public function test_operational_context_naming_a_skipped_administrator_becomes_null(): void {
        $db    = App::db();
        $admin = $this->make_administrator();
        $fresh = $this->fresh_id();
        $this->dump_fixture(
            function () use ($db, $admin, $fresh): void {
                $this->insert_org_clinic();
                self::assertTrue(
                    $db->insert(
                        'cpms_operational_logs',
                        [
                            'id'           => 1,
                            'level'        => 'info',
                            'message'      => 'booking.rescheduled',
                            'context_json' => json_encode( [ 'wp_user_id' => $admin, 'actor' => $fresh, 'note' => 'keep me' ] ),
                            'created_at'   => '2026-12-01 00:00:00.000',
                        ]
                    )
                );
            }
        );
        $map = $this->build_map(
            [
                [ 'ID' => $admin, 'user_login' => $this->login_of($admin), 'user_email' => $this->login_of($admin) . '@example.test', 'roles' => [ 'administrator' ] ],
                $this->user_entry($fresh, $this->login_of($fresh), RolesAndCapabilities::ROLE_PATIENT),
            ]
        );

        $this->load_with($map);

        $new     = $map->ids()[ $fresh ] ?? 0;
        $context = json_decode( (string) $db->fetchValue( 'SELECT context_json FROM %i WHERE id = 1', [ $db->table('cpms_operational_logs') ] ), true );
        self::assertIsArray($context, 'positive state: the context is restored');
        self::assertArrayHasKey('wp_user_id', $context);
        self::assertNull($context['wp_user_id'], 'the skipped administrator field is JSON null');
        self::assertSame($new, (int) $context['actor'], 'the created actor carries its new id');
        self::assertSame('keep me', $context['note'], 'free text is unchanged');
        self::assertSame(1, $map->json_fields_nulled(), 'the nulled field is counted');
    }

    /**
     * Cell absent_json_user_ids_drop_the_job_and_null_the_log_field — a job and an operational log name JSON user ids
     * that the snapshot does not carry. The load does not refuse; the job is dropped and counted; the log field is JSON null.
     * Reached guard: RestoreUserIdMap::json_user_target() returns [true, null] for an id the map does not hold.
     * Fails without: the load would refuse, or the job would keep an id that names nobody in the new install.
     */
    public function test_absent_json_user_ids_drop_the_job_and_null_the_log_field(): void {
        $db     = App::db();
        $absent = $this->fresh_id() + 5000;
        $this->dump_fixture(
            function () use ($db, $absent): void {
                $this->insert_org_clinic();
                $this->insert_job_row(1, [ 'actor_id' => $absent, 'type' => 'report.export' ]);
                self::assertTrue(
                    $db->insert(
                        'cpms_operational_logs',
                        [
                            'id'           => 1,
                            'level'        => 'info',
                            'message'      => 'booking.rescheduled',
                            'context_json' => json_encode( [ 'wp_user_id' => $absent, 'note' => 'keep me' ] ),
                            'created_at'   => '2026-12-01 00:00:00.000',
                        ]
                    )
                );
            }
        );
        $map = $this->build_map( [] );

        $this->load_with($map);

        self::assertSame(1, $map->json_rows_dropped(), 'the job of an absent actor is dropped and counted');
        self::assertSame(1, $map->json_fields_nulled(), 'the absent log field is counted');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_jobs') ]), 'no job of the absent actor is restored');
        $context = json_decode( (string) $db->fetchValue( 'SELECT context_json FROM %i WHERE id = 1', [ $db->table('cpms_operational_logs') ] ), true );
        self::assertIsArray($context, 'positive state: the log row is restored');
        self::assertArrayHasKey('wp_user_id', $context);
        self::assertNull($context['wp_user_id'], 'the absent user field is JSON null');
        self::assertSame('keep me', $context['note'], 'free text is unchanged');
    }

    /**
     * Cell idempotency_row_of_a_mapped_user_is_dropped_and_counted — an idempotency row is a replay record even when
     * its user is mapped: it is dropped and counted, while the mapped user is restored with its new id.
     * Reached guard: RestoreUserIdMap::remap_row() returns null for cpms_idempotency_keys before the column loop.
     * Fails without: the replay record would be restored with an id that the new install does not own.
     */
    public function test_idempotency_row_of_a_mapped_user_is_dropped_and_counted(): void {
        $db    = App::db();
        $fresh = $this->fresh_id();
        $this->dump_fixture(
            function () use ($db, $fresh): void {
                $this->insert_org_clinic();
                self::assertTrue(
                    $db->insert(
                        'cpms_idempotency_keys',
                        [
                            'key'           => 'rur-mapped-' . $this->token(),
                            'clinic_id'     => 1,
                            'wp_user_id'    => $fresh,
                            'endpoint'      => 'rur.test',
                            'status'        => 0,
                            'response_json' => '{"ok":true}',
                            'created_at'    => '2026-12-01 00:00:00.000',
                        ]
                    )
                );
            }
        );
        $map = $this->build_map([ $this->user_entry($fresh, $this->login_of($fresh), RolesAndCapabilities::ROLE_PATIENT) ]);

        $this->load_with($map);

        self::assertGreaterThan(0, $map->ids()[ $fresh ] ?? 0, 'fixture: the mapped user has a new id');
        self::assertSame(1, $map->json_rows_dropped(), 'the idempotency row of the mapped user is dropped and counted');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_idempotency_keys') ]), 'no idempotency row is restored');
    }

    /**
     * Cell audit_blob_naming_a_skipped_administrator_stays_byte_identical — an audit row whose before and after blobs
     * name a skipped administrator keeps both blobs byte for byte, and its actor column keeps the source id (OI-7, D-N3).
     * Reached guard: RestoreUserIdMap::remap_row() neither rewrites cpms_audit_logs blobs nor its excluded actor column.
     * Fails without: the audit trail would name a different person after the restore.
     */
    public function test_audit_blob_naming_a_skipped_administrator_stays_byte_identical(): void {
        $db     = App::db();
        $admin  = $this->make_administrator();
        $before = '';
        $after  = '';
        $this->dump_fixture(
            function () use ($db, $admin, &$before, &$after): void {
                $this->insert_org_clinic();
                self::assertTrue(
                    $db->insert(
                        'cpms_audit_logs',
                        [
                            'id'               => 1,
                            'clinic_id'        => 1,
                            'actor_wp_user_id' => $admin,
                            'actor_role'       => 'administrator',
                            'action'           => 'rur.test',
                            'resource_type'    => 'rur',
                            'before_json'      => json_encode( [ 'owner' => $admin, 'note' => 'before' ] ),
                            'after_json'       => json_encode( [ 'owner' => $admin, 'note' => 'after' ] ),
                            'prev_hash'        => str_repeat( '0', 64 ),
                            'row_hash'         => str_repeat( 'a', 64 ),
                            'created_at'       => '2026-12-01 00:00:00.000',
                        ]
                    )
                );
                $before = (string) $db->fetchValue( 'SELECT before_json FROM %i WHERE id = 1', [ $db->table('cpms_audit_logs') ] );
                $after  = (string) $db->fetchValue( 'SELECT after_json FROM %i WHERE id = 1', [ $db->table('cpms_audit_logs') ] );
            }
        );
        $map = $this->build_map([
            [ 'ID' => $admin, 'user_login' => $this->login_of($admin), 'user_email' => $this->login_of($admin) . '@example.test', 'roles' => [ 'administrator' ] ],
        ]);
        self::assertSame([ $admin ], $map->skipped_ids(), 'fixture: the administrator is skipped');

        $this->load_with($map);

        $row = $db->fetchRow( 'SELECT actor_wp_user_id, before_json, after_json FROM %i WHERE id = 1', [ $db->table('cpms_audit_logs') ] );
        self::assertSame((string) $admin, (string) $row['actor_wp_user_id'], 'the actor column keeps the source id');
        self::assertSame($before, (string) $row['before_json'], 'the before blob is byte-identical');
        self::assertSame($after, (string) $row['after_json'], 'the after blob is byte-identical');
    }

    /**
     * Cell usermeta_write_that_does_not_read_back_refuses_and_rolls_back — a filter that short-circuits the
     * journal write (update_user_metadata for SOURCE_ID_META) makes the read-back fail; the load refuses and
     * the transaction removes the created user. Delete read-back is not covered here (see the report OPEN ITEM).
     * Reached guard: create_user_through_wp_api() calls assert_user_meta_reads_back() after the journal write.
     * Fails without: the restore would go on with a user whose journal is missing.
     */
    public function test_usermeta_write_that_does_not_read_back_refuses_and_rolls_back(): void {
        $db    = App::db();
        $fresh = $this->fresh_id();
        $login = $this->login_of($fresh);
        $this->dump_fixture(
            function (): void {
                $this->insert_org_clinic();
            }
        );
        $map   = $this->build_map([ $this->user_entry($fresh, $login, RolesAndCapabilities::ROLE_PATIENT) ]);
        $short = static fn ($check, $object_id, $meta_key) => WpUserRestorePolicy::SOURCE_ID_META === $meta_key ? false : $check;

        add_filter('update_user_metadata', $short, 10, 5);
        try {
            $code = $this->load_expecting_refusal($map);
        } finally {
            remove_filter('update_user_metadata', $short, 10);
        }

        self::assertSame('RESTORE_USER_CREATE_FAILED', $code, 'the unread journal write refuses the load');
        self::assertNull($this->user_id_by_login($login), 'the transaction rolls back the created user');
        self::assertSame(0, (int) $db->fetchValue('SELECT COUNT(*) FROM %i', [ $db->table('cpms_clinics') ]), 'no restored row remains');
    }


    /** @return array{0: int, 1: RestoreTableLoader} result is loaded through the real map-mode path */
    private function load_with(RestoreUserIdMap $map): array {
        $db      = App::db();
        $version = (string) $db->fetchValue('SELECT MAX(version) FROM %i', [ $db->table('schema_migrations') ]);
        $loader  = new RestoreTableLoader($db);
        $plan    = $loader->preflight(new RestoreDumpReader($this->dump_file), $version, $map);
        $result  = $loader->load($plan, new RestoreDumpReader($this->dump_file), $map);

        return [ (int) $result['bindings_closed'], $loader ];
    }

    /** Runs the load and returns the refusal code (the load must refuse). */
    private function load_expecting_refusal(RestoreUserIdMap $map): string {
        $db      = App::db();
        $version = (string) $db->fetchValue('SELECT MAX(version) FROM %i', [ $db->table('schema_migrations') ]);
        $loader  = new RestoreTableLoader($db);
        $code    = '';
        try {
            $plan = $loader->preflight(new RestoreDumpReader($this->dump_file), $version, $map);
            $loader->load($plan, new RestoreDumpReader($this->dump_file), $map);
            self::fail('the load must refuse.');
        } catch (BackupException $error) {
            $code = $error->getErrorCode();
        }

        return $code;
    }

    /** @param list<array<string, mixed>> $users */
    private function build_map(array $users): RestoreUserIdMap {
        return ( new RestoreUserIdMap(App::db()) )->build([ 'users' => $users ], 1);
    }

    /** @return array{ID: int, user_login: string, user_email: string, roles: list<string>} */
    private function user_entry(int $id, string $login, string $role): array {
        return [
            'ID'         => $id,
            'user_login' => $login,
            'user_email' => $login . '@example.test',
            'roles'      => [ $role ],
        ];
    }

    /** Seeds in an emptied target, dumps them with BackupSqlDumper, then empties the target again. */
    private function dump_fixture(callable $seed): void {
        $this->empty_target();
        $seed();
        ( new BackupSqlDumper(App::db()) )->dumpToFile($this->dump_file);
        $this->empty_target();
    }

    private function empty_target(): void {
        $db = App::db();
        self::assertTrue($db->query('SET FOREIGN_KEY_CHECKS = 0'));
        foreach ($this->target_tables() as $table) {
            self::assertTrue($db->query('DELETE FROM %i', [ $table ]));
        }
        self::assertTrue($db->query('SET FOREIGN_KEY_CHECKS = 1'));
    }

    /** @return list<string> the CPMS tables of the target except the ledger and the one-row audit guard */
    private function target_tables(): array {
        $db     = App::db();
        $skip   = array_map(static fn (string $short): string => $db->table($short), RestoreTableLoader::SKIP_TABLES);
        $rows   = $db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $db->esc_like($db->table('')) . '%' ]
        );
        $tables = [];
        foreach ($rows as $row) {
            $name = (string) $row['table_name'];
            if (! in_array($name, $skip, true)) {
                $tables[] = $name;
            }
        }
        sort($tables);

        return $tables;
    }

    private function insert_account_row(int $id, int $user, ?int $account_key, string $mobile): void {
        $now = '2026-12-01 00:00:00.000';
        self::assertTrue(
            App::db()->insert(
                'cpms_patient_logins',
                [
                    'id'          => $id,
                    'kind'        => 'account',
                    'wp_user_id'  => $user,
                    'state'       => 'active',
                    'mobile'      => $mobile,
                    'account_key' => $account_key,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            )
        );
    }

    /** Inserts one cpms_jobs row with a JSON payload (non-audit blob used by the W1 cells). */
    private function insert_job_row(int $id, array $payload): void {
        self::assertTrue(
            App::db()->insert(
                'cpms_jobs',
                [
                    'id'           => $id,
                    'type'         => (string) $payload['type'],
                    'payload_json' => json_encode($payload),
                    'status'       => 'queued',
                    'run_after'    => '2026-12-01 00:00:00.000',
                    'created_at'   => '2026-12-01 00:00:00.000',
                ]
            )
        );
    }

    private function insert_org_clinic(): void {
        $now = '2026-12-01 00:00:00.000';
        self::assertTrue(App::db()->insert('cpms_organizations', [ 'id' => 1, 'name' => 'Remap Org', 'slug' => 'remap-org', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ]));
        self::assertTrue(App::db()->insert('cpms_clinics', [ 'id' => 1, 'organization_id' => 1, 'name' => 'Remap Clinic', 'slug' => 'remap-clinic', 'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now ]));
    }

    private function insert_notification(int $id, int $recipient): void {
        self::assertTrue(
            App::db()->insert(
                'cpms_notifications',
                [
                    'id'                   => $id,
                    'clinic_id'            => 1,
                    'recipient_wp_user_id' => $recipient,
                    'channel'              => 'internal',
                    'template'             => 'rur.test',
                    'payload_json'         => '{}',
                    'status'               => 'queued',
                    'attempts'             => 0,
                    'created_at'           => '2026-12-01 00:00:00.000',
                ]
            )
        );
    }

    private function insert_rate_row(string $key): void {
        self::assertTrue(
            App::db()->insert(
                'cpms_rate_limits',
                [
                    'window_key' => $key,
                    'window_id'  => 1,
                    'window_sec' => 60,
                    'hits'       => 1,
                ]
            )
        );
    }

    /** Captures INSERT statements into the users table (the positive proof that creation ran). */
    private function insert_spy(array &$sink, string $users_table): callable {
        return static function (string $statement) use (&$sink, $users_table): string {
            if (preg_match('/\AINSERT INTO `' . preg_quote($users_table, '/') . '`/', $statement) === 1) {
                $sink[] = $statement;
            }

            return $statement;
        };
    }

    /** Captures each write statement. */
    private function write_spy(array &$sink): callable {
        return static function (string $statement) use (&$sink): string {
            if (preg_match('/\A\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE|RENAME)\b/i', $statement) === 1) {
                $sink[] = $statement;
            }

            return $statement;
        };
    }

    /** @return array<string, mixed>|null the users row, read from the database */
    private function user_row(int $id): ?array {
        $db  = App::db();
        $row = $db->fetchRow('SELECT ID, user_login, user_email, user_pass FROM %i WHERE ID = %d', [ $db->wpdb()->users, $id ]);

        return is_array($row) ? $row : null;
    }

    private function user_id_by_login(string $login): ?int {
        $db    = App::db();
        $value = $db->fetchValue('SELECT ID FROM %i WHERE user_login = %s', [ $db->wpdb()->users, $login ]);

        return null === $value ? null : (int) $value;
    }

    /** A snapshot id that is not in the target: above the current maximum, far from the auto-increment. */
    private function fresh_id(): int {
        $db = App::db();

        return (int) $db->fetchValue('SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ]) + 900 + random_int(1, 50);
    }

    private function login_of(int $id): string {
        return $this->logins[$id] ??= 'rur_u' . $id . '_' . $this->token();
    }

    private function make_administrator(): int {
        $login = 'rur_admin_' . $this->token();

        return (int) self::factory()->user->create(
            [
                'user_login' => $login,
                'user_email' => $login . '@example.test',
                'role'       => 'administrator',
            ]
        );
    }

    private function token(): string {
        return bin2hex(random_bytes(4));
    }

    private function remove_tree(string $path): void {
        if (! is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), [ '.', '..' ]) as $entry) {
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->remove_tree($child) : unlink($child);
        }
        rmdir($path);
    }
}
