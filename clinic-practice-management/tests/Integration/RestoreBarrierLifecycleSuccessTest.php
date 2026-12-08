<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use WP_UnitTestCase;

final class RestoreBarrierLifecycleSuccessTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: verified completion checks the stored attempt before clearing. Fails without: a completed restore leaves its marker set. */
    public function test_verified_completion_clears_the_marker(): void {
        $this->run_fenced( function (): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $this->lifecycle->complete_verified( self::ATTEMPT, true );
        } );
        self::assertFalse( $this->store->is_set() );
    }
}
