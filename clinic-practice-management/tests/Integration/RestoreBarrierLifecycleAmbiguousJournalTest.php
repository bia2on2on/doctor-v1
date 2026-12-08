<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestoreBarrierStore;
use WP_UnitTestCase;

final class RestoreBarrierLifecycleAmbiguousJournalTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: recovery validates the complete event record. Fails without: malformed recovery data is trusted. */
    public function test_malformed_journal_refuses_recovery_and_keeps_marker(): void {
        $this->run_fenced( function (): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
        } );
        $marker = get_option( RestoreBarrierStore::OPTION );
        $marker['journal'] = [ [ 'attempt_id' => self::OTHER_ATTEMPT, 'state' => 'RESTORE_IN_PROGRESS' ] ];
        update_option( RestoreBarrierStore::OPTION, $marker, false );
        $failure = $this->run_fenced( fn (): ?string => $this->error_code( fn () => $this->lifecycle->recover( self::ATTEMPT ) ) );
        self::assertSame( 'RESTORE_BARRIER_JOURNAL_AMBIGUOUS', $failure );
        self::assertTrue( $this->store->is_set() );
    }
}
