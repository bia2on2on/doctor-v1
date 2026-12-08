<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

final class RestoreBarrierLifecycleCleanupFailureTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: cleanup reports the binding update error. Fails without: partial cleanup could remove the marker. */
    public function test_cleanup_database_failure_keeps_marker_and_reports(): void {
        $db       = App::db();
        $wpdb     = $db->wpdb();
        $sql      = 'UPDATE `' . $db->table( 'patient_logins' ) . "` SET state = 'closed', live_key = NULL WHERE kind = 'binding' AND state <> 'closed'";
        $pattern  = '/\\A' . preg_quote( $sql, '/' ) . '\\z/';
        $hits     = 0;
        $filter   = static function ( string $statement ) use ( $pattern, &$hits ): string {
            if ( preg_match( $pattern, $statement ) !== 1 ) {
                return $statement;
            }
            ++$hits;
            return 'INVALID SQL FOR RESTORE TEST';
        };
        $strict     = $db->is_strict();
        $suppressed = $wpdb->suppress_errors( true );
        $db->setStrict( false );
        add_filter( 'query', $filter );
        try {
            $failure = $this->run_fenced( function (): ?string {
                $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
                return $this->error_code( fn () => $this->lifecycle->recover( self::ATTEMPT ) );
            } );
        } finally {
            remove_filter( 'query', $filter );
            $db->setStrict( $strict );
            $wpdb->suppress_errors( $suppressed );
        }
        self::assertSame( 1, $hits );
        self::assertSame( 'RESTORE_BINDING_CLOSURE_FAILED', $failure );
        self::assertTrue( $this->store->is_set() );
    }
}
