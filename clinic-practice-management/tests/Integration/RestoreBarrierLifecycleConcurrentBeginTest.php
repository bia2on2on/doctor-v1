<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use WP_UnitTestCase;

final class RestoreBarrierLifecycleConcurrentBeginTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: begin sees the active marker before attempting a second write. Fails without: overlapping starts replace the owner. */
    public function test_second_begin_refuses_existing_marker(): void {
        $failure = $this->run_fenced( function (): ?string {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            return $this->error_code( fn () => $this->lifecycle->begin( self::OTHER_ATTEMPT, self::BACKUP ) );
        } );
        self::assertSame( 'RESTORE_BARRIER_BEGIN_REFUSED', $failure );
        self::assertSame( self::ATTEMPT, get_option( \ClinicCore\Application\Backup\RestoreBarrierStore::OPTION )['attempt_id'] );
    }
}
