<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestoreBarrierStore;
use WP_UnitTestCase;

final class RestoreBarrierLifecycleFailureTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: failure recording appends the reason to the marker journal. Fails without: a failure event could clear the barrier. */
    public function test_failure_event_retains_the_marker(): void {
        $this->run_fenced( function (): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $this->lifecycle->record_failure( self::ATTEMPT, 'verification mismatch' );
        } );
        $marker = get_option( RestoreBarrierStore::OPTION );
        self::assertTrue( $this->store->is_set() );
        self::assertSame( 'RESTORE_FAILED_NEEDS_TEARDOWN', $marker['state'] );
        self::assertSame( 'verification mismatch', $marker['journal'][0]['reason'] );
    }
}
