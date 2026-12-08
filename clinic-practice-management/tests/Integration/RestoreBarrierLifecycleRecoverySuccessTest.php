<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestoreBarrierStore;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\WpUserRestorePolicy;
use WP_Session_Tokens;
use WP_UnitTestCase;

final class RestoreBarrierLifecycleRecoverySuccessTest extends WP_UnitTestCase {
    use RestoreBarrierLifecycleFixture;

    /** Reached guard: recovery revokes binding and session state before owner-checked clearance. Fails without: imported identity data remains active. */
    public function test_verified_recovery_revokes_imported_identity_and_clears_marker(): void {
        $user = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        update_user_meta( $user, WpUserRestorePolicy::SOURCE_ID_META, '4242' );
        $tokens = WP_Session_Tokens::get_instance( $user );
        $token  = $tokens->create( time() + 3600 );
        $boundUser = (int) self::factory()->user->create( [ 'role' => 'subscriber' ] );
        $boundTokens = WP_Session_Tokens::get_instance( $boundUser );
        $boundToken = $boundTokens->create( time() + 3600 );
        $db     = App::db();
        self::assertTrue( $db->insert( 'patient_logins', [
            'kind' => 'binding',
            'state' => 'active',
            'wp_user_id' => $boundUser,
            'clinic_id' => 842,
            'patient_id' => 942,
            'live_key' => 'restore-lifecycle-fixture',
            'created_at' => '2026-11-20 00:00:00',
            'updated_at' => '2026-11-20 00:00:00',
        ] ) );
        $this->run_fenced( function (): void {
            $this->lifecycle->begin( self::ATTEMPT, self::BACKUP );
            $this->lifecycle->recover( self::ATTEMPT );
        } );
        self::assertFalse( get_userdata( $user ) );
        self::assertFalse( $tokens->verify( $token ) );
        self::assertFalse( $boundTokens->verify( $boundToken ) );
        self::assertFalse( $this->store->is_set() );
        self::assertSame( 'closed', $db->fetchValue( 'SELECT state FROM %i WHERE wp_user_id = %d', [ $db->table( 'patient_logins' ), $boundUser ] ) );
    }
}
