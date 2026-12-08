<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use WP_UnitTestCase;

final class RestoreBarrierLifecycleUnverifiedTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: completion rejects a false verification value. Fails without: unverified data can clear the marker. */
    public function test_false_verification_keeps_marker_set(): void {
        $failure = $this->run_fenced( function (): ?string {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            return $this->error_code( fn () => $this->lifecycle->complete_verified( self::ATTEMPT, false ) );
        } );
        self::assertSame( 'RESTORE_BARRIER_VERIFICATION_REQUIRED', $failure );
        self::assertTrue( $this->store->is_set() );
    }
}
