<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use ClinicCore\Infrastructure\Backup\WpUserSnapshotExporter;
use WP_UnitTestCase;

/**
 * RESTORE-STEP4-1 W6: the assigned-id map of created users reaches the caller of apply_plan().
 *
 * The loader passes its map to apply_plan() and then to RestoreUserIdMap::assign_created(). The
 * BackupService::restoreApply() call (which now collects the map in $wp_user_assigned) does not run
 * in a test: restoreApply() is hard-closed (RESTORE_FILE_LOCK_UNSUPPORTED) before that line, so the
 * BackupService line itself is UNREACHABLE here. This class covers the policy contract that line relies on.
 */
final class RestoreAssignedMapWiringTest extends WP_UnitTestCase {

    protected function setUp(): void {
        parent::setUp();
        App::migrations()->migrate();
    }

    /**
     * Reached guard: WpUserRestorePolicy::apply_plan() writes old => new into the caller's $assigned array
     * for each created user, before a later step can fail.
     * Fails without: the caller would learn no new id, and the rows of that user would keep the snapshot id.
     */
    public function test_created_user_id_is_returned_through_the_assigned_map(): void {
        $db     = App::db();
        $max_id = (int) $db->fetchValue( 'SELECT COALESCE(MAX(ID), 0) FROM %i', [ $db->wpdb()->users ] );
        $old_id = $max_id + 611;
        self::assertFalse( get_userdata( $old_id ), 'fixture precondition: the snapshot id is free' );
        $login    = 'rawm_' . bin2hex( random_bytes( 4 ) );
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
                    'display_name'    => 'Assigned Map',
                    'roles'           => [ RolesAndCapabilities::ROLE_PATIENT ],
                    'usermeta'        => [],
                ],
            ],
        ];
        $policy   = new WpUserRestorePolicy( $db );
        $assigned = [];

        $policy->apply_plan( $policy->plan( $snapshot ), $assigned );

        self::assertArrayHasKey( $old_id, $assigned, 'the created user is reported under its snapshot id' );
        $new_id = $assigned[ $old_id ];
        self::assertGreaterThan( 0, $new_id, 'the reported id is a real user id' );
        self::assertSame( $login, get_userdata( $new_id )->user_login, 'the reported id is the id of the created user' );
    }
}
