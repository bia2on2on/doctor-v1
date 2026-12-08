<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use WP_UnitTestCase;

final class RestoreBarrierLifecycleCrashTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: begin persists the marker before completion. Fails without: an interrupted restore opens the site. */
    public function test_interrupted_attempt_leaves_marker_set(): void {
        $this->run_fenced( function (): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
        } );
        self::assertTrue( $this->store->is_set() );
        self::assertSame( self::ATTEMPT, get_option( \ClinicCore\Application\Backup\RestoreBarrierStore::OPTION )['attempt_id'] );
    }
}
