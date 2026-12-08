<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use WP_UnitTestCase;

final class RestoreBarrierLifecycleWrongTokenTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: completion reads the persisted token before clearance. Fails without: a foreign token could clear the marker. */
    public function test_wrong_attempt_token_refuses_completion(): void {
        $this->run_fenced( function (): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
        } );
        $failure = $this->run_fenced( fn (): ?string => $this->error_code( fn () => $this->lifecycle->complete_verified( self::OTHER_ATTEMPT, true ) ) );
        self::assertSame( 'RESTORE_BARRIER_JOURNAL_AMBIGUOUS', $failure );
        self::assertTrue( $this->store->is_set() );
    }
}
