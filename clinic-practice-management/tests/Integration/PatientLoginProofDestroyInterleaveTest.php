<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Auth\PatientSessionProofStore;
use WP_Session_Tokens;
use WP_UnitTestCase;

/**
 * T-L31 — a session destroy (logout) interleaved with a patient-proof update.
 *
 * DESIGN SOURCE (docs/architecture/patient-identity-login-design.md:419, row T-L31):
 * "force the write to race a logout; a request made after `destroy` with the old cookie;
 * wait past the absolute 60-minute limit with the session still alive", with the outcomes
 * that row names: "the write fails closed when the token is gone", "the post-destroy
 * liveness check alone gives `none`", "a proof past the absolute limit is unusable even
 * though the session lives", and "the race is documented, not claimed fixed".
 *
 * ORDERED INTERLEAVING, NOT TRUE CONCURRENT EXECUTION. No thread, no second process and no
 * real sleep: a test-only session manager places the destroy at a chosen point between two
 * production statements, so each interleaving below is a fixed order of events.
 *
 * SEAM (production code, unchanged by this PR):
 *   - src/Application/Auth/PatientSessionProofStore.php:47-52 — the constructor takes an
 *     optional session-manager resolver, and resolve_manager() at :618-632 uses it in place
 *     of WP_Session_Tokens::get_instance().
 *   - The interleaving sits in the two protected hooks WordPress 7.1.3 declares abstract:
 *     get_session( $verifier ) at class-wp-session-tokens.php:254 and
 *     update_session( $verifier, $session = null ) at :266, read from
 *     https://github.com/WordPress/wordpress-develop/tree/7.1.3
 *     (src/wp-includes/class-wp-session-tokens.php). WP_Session_Tokens::get() at :82-85
 *     calls get_session(), and update() at :160-163 calls update_session(), so overriding
 *     those hooks places the destroy between the production re-read at
 *     PatientSessionProofStore.php:93-95 and the write at :97, or between that write and
 *     the confirmation at :100.
 *   - The same hook technique is already used in this suite at
 *     tests/Integration/PatientLoginSlice1Test.php:633-671.
 *
 * CODE READING, NOT ASSERTED BY A TEST: record_binding_proof() mirrors the same three
 * points at :128-131, :146-148 and :152. tests/Integration/PatientTwoProofGapsTest.php
 * :157-172 already asserts both writers refusing once the token is gone at the INITIAL
 * guard (:77-80 and :128-131); this file does not repeat that leg.
 */
final class PatientLoginProofDestroyInterleaveTest extends WP_UnitTestCase
{
    private const MOBILE = '09120038888';

    private int $userId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->userId = (int) self::factory()->user->create( [ 'role' => 'cpms_patient' ] );
        self::assertGreaterThan( 0, $this->userId, 'fixture: a patient user exists' );
    }

    /**
     * Interleaving 1 — the destroy lands at the production re-read
     * (PatientSessionProofStore.php:93-95), so the write at :97 is not reached.
     *
     * Removal that makes this test fail: delete the re-read guard at
     * PatientSessionProofStore.php:93-95 and the write proceeds, returning true.
     */
    public function testProofWriteRefusesWhenTheDestroyLandsAtThePreMutationReRead(): void
    {
        $manager = $this->interleavedManager( 're_read' );
        $store   = new PatientSessionProofStore(
            static fn ( int $user_id ): WP_Session_Tokens => $manager,
            null
        );
        $token = $this->liveSessionToken();
        $now   = time();

        self::assertFalse(
            $store->record_mobile_proof( $this->userId, self::MOBILE, $now, $token ),
            'T-L31: the mobile-proof write refuses when the destroy lands at the re-read (:93-95)'
        );
        self::assertSame( 2, $manager->reads, 'the production re-read at :93 ran' );
        self::assertSame( 0, $manager->writes, 'the production write at :97 was not reached' );
        self::assertNull(
            WP_Session_Tokens::get_instance( $this->userId )->get( $token ),
            'the destroyed token is absent from the real session store'
        );
        self::assertSame(
            [],
            WP_Session_Tokens::get_instance( $this->userId )->get_all(),
            'the refused write left no session behind'
        );
    }

    /**
     * Interleaving 2 — the destroy lands after the write at :97 persisted, so the
     * confirmation at :100 sees the token gone and the write reports failure.
     *
     * Removal that makes this test fail: replace the confirmation at
     * PatientSessionProofStore.php:100 with `return true;` and the write reports success.
     */
    public function testProofWriteRefusesWhenTheDestroyLandsAfterTheWritePersisted(): void
    {
        $manager = $this->interleavedManager( 'after_write' );
        $store   = new PatientSessionProofStore(
            static fn ( int $user_id ): WP_Session_Tokens => $manager,
            null
        );
        $token = $this->liveSessionToken();
        $now   = time();

        self::assertFalse(
            $store->record_mobile_proof( $this->userId, self::MOBILE, $now, $token ),
            'T-L31: the mobile-proof write refuses when the destroy lands after the write (:97)'
        );
        self::assertSame( 1, $manager->writes, 'the production write at :97 ran' );
        self::assertSame( 3, $manager->reads, 'the confirmation read at :100 ran' );
        self::assertNull(
            WP_Session_Tokens::get_instance( $this->userId )->get( $token ),
            'the destroyed token is absent from the real session store'
        );
        self::assertFalse(
            $store->has_valid_mobile_proof( $this->userId, self::MOBILE, $now + 1, $token ),
            'T-L31: the session holds no usable mobile proof after the destroy'
        );
    }

    /**
     * Interleaving 3 — the absolute 60-minute proof window
     * (PatientSessionProofStore::PROOF_TTL_SECONDS = 3600 at :32) inside a session that is
     * still live (SESSION_TTL_SECONDS = 28800 at :31). No clock waiting: the proof is
     * stamped in the past and read at a chosen instant.
     *
     * Removal that makes this test fail: drop the window comparison
     * `( $now_ts - $issued_ts ) <= self::PROOF_TTL_SECONDS` at
     * PatientSessionProofStore.php:591 and the aged proof reads as valid.
     */
    public function testProofPastTheAbsoluteWindowIsUnusableWhileTheSessionIsLive(): void
    {
        $store = new PatientSessionProofStore();
        $now   = time();
        $token = $this->liveSessionToken();

        $session = WP_Session_Tokens::get_instance( $this->userId )->get( $token );
        self::assertIsArray( $session, 'fixture: the session exists before the proof write' );
        self::assertGreaterThan( $now, (int) $session['expiration'], 'fixture: the session expires after now' );
        self::assertFalse(
            $store->has_valid_mobile_proof( $this->userId, self::MOBILE, $now, $token ),
            'fixture: the session holds no mobile proof before the write'
        );

        $issued = $now - PatientSessionProofStore::PROOF_TTL_SECONDS;
        self::assertTrue(
            $store->record_mobile_proof( $this->userId, self::MOBILE, $issued, $token ),
            'control: the proof write at the past stamp succeeded on a live session'
        );
        self::assertTrue(
            $store->has_valid_mobile_proof( $this->userId, self::MOBILE, $now, $token ),
            'control: at an age of 3600 seconds the proof sits inside the absolute window'
        );
        self::assertFalse(
            $store->has_valid_mobile_proof( $this->userId, self::MOBILE, $now + 1, $token ),
            'T-L31: at an age of 3601 seconds the proof sits outside the absolute window'
        );

        $stillLive = WP_Session_Tokens::get_instance( $this->userId )->get( $token );
        self::assertIsArray( $stillLive, 'fixture: the session is still present at that instant' );
        self::assertGreaterThan(
            $now + 1,
            (int) $stillLive['expiration'],
            'T-L31: the session itself is still live while the proof is outside the window'
        );
    }

    /**
     * A real session for this test's user, created through the WordPress session manager.
     * The returned token is the value the non-persistent auth cookie carries
     * (PatientSessionProofStore::issue_non_persistent_auth_cookie() at :493-535); this test
     * drives the store with the token directly, as tests/Integration/PatientLoginSlice1Test.php:472 does.
     */
    private function liveSessionToken(): string
    {
        $token = WP_Session_Tokens::get_instance( $this->userId )->create(
            time() + PatientSessionProofStore::SESSION_TTL_SECONDS
        );
        self::assertNotSame( '', $token, 'fixture: a session token was created' );

        return $token;
    }

    /**
     * Test-only session manager: the destroy is placed at a chosen production point.
     *
     * @param string $mode 're_read' destroys on the second read, 'after_write' destroys
     *                     once a proof write has been handed to the manager.
     * @return \WP_User_Meta_Session_Tokens
     */
    private function interleavedManager( string $mode ): \WP_User_Meta_Session_Tokens
    {
        if ( ! class_exists( \WP_User_Meta_Session_Tokens::class ) ) {
            require_once ABSPATH . WPINC . '/class-wp-user-meta-session-tokens.php';
        }

        return new class( $this->userId, $mode ) extends \WP_User_Meta_Session_Tokens {
            public int $reads  = 0;
            public int $writes = 0;
            private string $mode;

            public function __construct(
                int $user_id,
                string $mode
            ) {
                parent::__construct( $user_id );
                $this->mode = $mode;
            }

            /**
             * @param string $verifier
             * @return array<string, mixed>|null
             */
            protected function get_session( $verifier )
            {
                ++$this->reads;
                if ( 're_read' === $this->mode && 2 === $this->reads ) {
                    parent::update_session( $verifier, null );

                    return null;
                }

                return parent::get_session( $verifier );
            }

            /**
             * @param string                    $verifier
             * @param array<string, mixed>|null $session
             */
            protected function update_session( $verifier, $session = null )
            {
                if ( null !== $session ) {
                    ++$this->writes;
                }
                parent::update_session( $verifier, $session );
                if ( null !== $session && 'after_write' === $this->mode ) {
                    parent::update_session( $verifier, null );
                }
            }
        };
    }
}
