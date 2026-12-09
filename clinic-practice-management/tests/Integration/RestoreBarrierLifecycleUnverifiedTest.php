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

    /** Reached guard: recover_current() requires an existing unfinished marker. Fails without: teardown could clear an absent or completed attempt. */
    public function test_recovery_refuses_when_marker_is_absent_or_completed(): void {
        $absent = $this->run_fenced( fn (): ?string => $this->error_code( fn () => $this->lifecycle->recover_current() ) );
        self::assertSame( 'RESTORE_RECOVERY_NOTHING_TO_DO', $absent );

        $completed = $this->run_fenced( function (): ?string {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $this->lifecycle->complete_verified( self::ATTEMPT, true );
            return $this->error_code( fn () => $this->lifecycle->recover_current() );
        } );
        self::assertSame( 'RESTORE_RECOVERY_NOTHING_TO_DO', $completed );
    }
}
