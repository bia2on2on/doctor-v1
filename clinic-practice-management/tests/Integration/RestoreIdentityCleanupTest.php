<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestoreBarrierStore;
use ClinicCore\Application\Backup\RestoreIdentityCleanup;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use WP_Session_Tokens;
use WP_UnitTestCase;

final class RestoreIdentityCleanupTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;
    /** RB-01: global revocation, hash preservation and repeat execution. */
    public function testGlobalRevocationIsIdempotent(): void {
        $db = App::db();
        $table = $db->table('patient_logins');
        $users = [];
        foreach (['active', 'pending', 'closed'] as $index => $state) {
            $user = self::factory()->user->create();
            $sessions = WP_Session_Tokens::get_instance($user);
            $token = $sessions->create(time() + 3600);
            self::assertTrue($sessions->verify($token));
            $users[$user] = [get_userdata($user)->user_pass, $token];
            self::assertTrue($db->insert('patient_logins', [
                'kind' => 'binding', 'state' => $state, 'wp_user_id' => $user,
                'clinic_id' => 1000 + $index, 'patient_id' => 2000 + $index,
                'live_key' => $state === 'closed' ? null : 'restore-fixture-' . $index,
                'created_at' => '2026-11-20 00:00:00', 'updated_at' => '2026-11-20 00:00:00',
            ]));
        }
        $cleanup = new RestoreIdentityCleanup($db);
        for ($run = 0; $run < 2; ++$run) {
            $cleanup->revoke();
            foreach ($users as $user => [$hash, $token]) {
                $row = $db->fetchRow('SELECT state, live_key FROM %i WHERE wp_user_id = %d', [$table, $user]);
                self::assertSame(['state' => 'closed', 'live_key' => null], $row);
                self::assertFalse(WP_Session_Tokens::get_instance($user)->verify($token));
                self::assertSame($hash, $db->fetchValue('SELECT user_pass FROM %i WHERE ID = %d', [$db->wpdb()->users, $user]));
            }
        }
    }

    /** RB-02: the exact closure statement reaches the DB, and a DB error is not success. */
    public function testClosureDatabaseFailureStopsBeforeSessionDeletion(): void {
        $db = App::db();
        $wpdb = $db->wpdb();
        $user = self::factory()->user->create();
        $sessions = WP_Session_Tokens::get_instance($user);
        $token = $sessions->create(time() + 3600);
        $sql = 'UPDATE `' . $db->table('patient_logins') . "` SET state = 'closed', live_key = NULL WHERE kind = 'binding' AND state <> 'closed'";
        $pattern = '/\A' . preg_quote($sql, '/') . '\z/';
        $hits = 0;
        $filter = static function (string $statement) use ($pattern, &$hits): string {
            if (preg_match($pattern, $statement) !== 1) {
                return $statement;
            }
            ++$hits;
            return 'INVALID SQL FOR RESTORE TEST';
        };
        $strict = $db->is_strict();
        $suppressed = $wpdb->suppress_errors(true);
        $failure = null;
        $db->setStrict(false);
        add_filter('query', $filter);
        try {
            (new RestoreIdentityCleanup($db))->revoke();
        } catch (BackupException $exception) {
            $failure = $exception->getErrorCode();
        } finally {
            remove_filter('query', $filter);
            $db->setStrict($strict);
            $wpdb->suppress_errors($suppressed);
        }
        self::assertSame(1, $hits);
        self::assertSame('RESTORE_BINDING_CLOSURE_FAILED', $failure);
        self::assertSame($strict, $db->is_strict());
        self::assertTrue($sessions->verify($token));
        (new RestoreIdentityCleanup($db))->revoke();
        self::assertFalse($sessions->verify($token));
    }

    /**
     * W4 teardown unit: a non-administrator user journaled by the restore is deleted; an administrator
     * carrying the journal and a user without the journal are kept. The recovery administrator is an
     * administrator, so it is kept by the same branch; the test does not create a separate recovery account.
     * Reached guard: RestoreIdentityCleanup::delete_journaled_users() after the session revocation.
     * Fails without: the journaled restore user would stay in the target after teardown.
     */
    public function test_journaled_non_admin_is_deleted_and_administrator_and_unjournaled_user_stay(): void {
        $journaled = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        update_user_meta( $journaled, WpUserRestorePolicy::SOURCE_ID_META, '4242' );
        $admin = (int) self::factory()->user->create( [ 'role' => 'administrator' ] );
        update_user_meta( $admin, WpUserRestorePolicy::SOURCE_ID_META, '4243' );
        $plain = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        self::assertNotFalse( get_userdata( $journaled ), 'fixture: journaled user exists before teardown' );

        ( new RestoreIdentityCleanup( App::db() ) )->revoke();

        self::assertFalse( get_userdata( $journaled ), 'the journaled non-administrator is deleted' );
        self::assertNotFalse( get_userdata( $admin ), 'the journaled administrator is kept' );
        self::assertNotFalse( get_userdata( $plain ), 'the unjournaled user is kept' );
    }

    /**
     * W4 entry: fenced teardown revokes restored identities before clearing an unfinished marker.
     * Reached guard: RestoreBarrierLifecycle::recover_current() runs cleanup under the held fence.
     * Fails without: a journaled imported user remains active after recovery clears the access barrier.
     */
    public function test_fenced_teardown_recovers_the_current_attempt(): void {
        $journaled = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        update_user_meta( $journaled, WpUserRestorePolicy::SOURCE_ID_META, '4244' );
        $this->run_fenced( function (): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $this->lifecycle->recover_current();
        } );
        self::assertFalse( get_userdata( $journaled ), 'recovery removes the imported non-administrator' );
        self::assertFalse( $this->store->is_set(), 'recovery clears the matching barrier' );
    }

    public function test_successful_restore_leaves_restored_users_alone_on_a_later_failed_teardown(): void {
        $successful_user = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        update_user_meta( $successful_user, WpUserRestorePolicy::SOURCE_ID_META, '4245' );
        self::assertSame( '4245', (string) get_user_meta( $successful_user, WpUserRestorePolicy::SOURCE_ID_META, true ), 'prime the user meta cache before completion' );
        $failed_user = 0;

        $this->run_fenced( function () use ( $successful_user, &$failed_user ): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $this->lifecycle->complete_verified( self::ATTEMPT, true );
            $this->lifecycle->begin( self::OTHER_ATTEMPT, self::BACKUP );
            $failed_user = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
            update_user_meta( $failed_user, WpUserRestorePolicy::SOURCE_ID_META, '4246' );
            $this->lifecycle->record_failure( self::OTHER_ATTEMPT, 'RESTORE_APPLY_FAILED' );
            $this->lifecycle->recover_current();
        } );

        self::assertNotFalse( get_userdata( $successful_user ), 'completed restore user stays after later teardown' );
        self::assertSame( '', (string) get_user_meta( $successful_user, WpUserRestorePolicy::SOURCE_ID_META, true ), 'completed user marker is cleared' );
        self::assertFalse( get_userdata( $failed_user ), 'failed attempt user is removed by teardown' );
        self::assertFalse( $this->store->is_set(), 'later teardown clears its barrier' );
    }

    public function test_failed_attempt_still_removes_its_own_users(): void {
        $failed_user = 0;
        $this->run_fenced( function () use ( &$failed_user ): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $failed_user = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
            update_user_meta( $failed_user, WpUserRestorePolicy::SOURCE_ID_META, '4247' );
            $this->lifecycle->record_failure( self::ATTEMPT, 'RESTORE_APPLY_FAILED' );
            $this->lifecycle->recover_current();
        } );

        self::assertFalse( get_userdata( $failed_user ), 'failed attempt user is removed by teardown' );
        self::assertFalse( $this->store->is_set(), 'teardown clears the attempt barrier' );
    }

    public function test_completion_failure_keeps_marker_and_recovery_deletes_journaled_user(): void {
        global $wpdb;
        $user_id = 0;
        $failure = null;
        $this->run_fenced( function () use ( &$user_id, &$failure, $wpdb ): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $user_id = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
            update_user_meta( $user_id, WpUserRestorePolicy::SOURCE_ID_META, '4248' );
            $previous_suppression = (bool) $wpdb->suppress_errors( true );
            $fault = static function ( string $query ) use ( $wpdb ): string {
                if (
                    stripos( $query, 'DELETE FROM' ) !== false &&
                    stripos( $query, $wpdb->usermeta ) !== false &&
                    stripos( $query, WpUserRestorePolicy::SOURCE_ID_META ) !== false
                ) {
                    return 'DELETE FROM ' . $wpdb->usermeta . ' WHERE missing_restore_column = 1';
                }
                return $query;
            };
            add_filter( 'query', $fault, 5 );
            try {
                $this->lifecycle->complete_verified( self::ATTEMPT, true );
            } catch ( BackupException $exception ) {
                $failure = $exception->getErrorCode();
            } finally {
                remove_filter( 'query', $fault, 5 );
                $wpdb->suppress_errors( $previous_suppression );
            }
            $this->lifecycle->record_failure( self::ATTEMPT, 'RESTORE_APPLY_FAILED' );
            $marker = get_option( RestoreBarrierStore::OPTION );
            self::assertSame( 'RESTORE_FAILED_NEEDS_TEARDOWN', $marker['state'] ?? null, 'failed completion keeps the failed marker' );
            $this->lifecycle->recover_current();
        } );

        self::assertSame( 'RESTORE_IDENTITY_JOURNAL_CLEAR_FAILED', $failure );
        self::assertFalse( get_userdata( $user_id ), 'recovery deletes the journaled account after clear failure' );
        self::assertFalse( $this->store->is_set(), 'recovery clears the failed marker' );
    }

    public function test_journal_count_read_failure_throws_clear_error(): void {
        global $wpdb;
        $user_id = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        update_user_meta( $user_id, WpUserRestorePolicy::SOURCE_ID_META, '4249' );
        $previous_suppression = (bool) $wpdb->suppress_errors( true );
        $fault = static function ( string $query ) use ( $wpdb ): string {
            if (
                stripos( $query, 'SELECT COUNT(*) FROM' ) !== false &&
                stripos( $query, $wpdb->usermeta ) !== false &&
                stripos( $query, WpUserRestorePolicy::SOURCE_ID_META ) !== false
            ) {
                return 'SELECT missing_restore_column FROM ' . $wpdb->usermeta;
            }
            return $query;
        };
        add_filter( 'query', $fault, 5 );
        $failure = null;
        $message = '';
        try {
            ( new RestoreIdentityCleanup( App::db() ) )->forget_journaled_users();
        } catch ( BackupException $exception ) {
            $failure = $exception->getErrorCode();
            $message = $exception->getMessage();
        } finally {
            remove_filter( 'query', $fault, 5 );
            $wpdb->suppress_errors( $previous_suppression );
        }

        self::assertSame( 'RESTORE_IDENTITY_JOURNAL_CLEAR_FAILED', $failure );
        self::assertStringContainsString( 'read failed', $message );
        self::assertNotFalse( get_userdata( $user_id ), 'count read failure does not delete the account' );
    }
}
