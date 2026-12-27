<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\ClinicReceptionRecoveryPage;
use ClinicCore\Admin\SettingsAdmin;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Tests\Integration\Fixtures\IranV1Fixture;
use ClinicCore\Tests\Integration\Fixtures\RefusalPageAssert;
use WP_UnitTestCase;

require_once __DIR__ . '/Fixtures/IranV1Fixture.php';

/**
 * UNIFORM403-1 (admin-post side) — a forbidden role answers HTTP 403 from the
 * admin-post handlers instead of a friendly redirect.
 *
 * Cells: item 3 (reception recovery page) and item 7 (settings save).
 *
 * wp_die and wp_safe_redirect both terminate the request in production, so the
 * harness replaces the die handler and the redirect filter with throwers and
 * records what the handler asked for.
 */
final class Uniform403AdminTest extends WP_UnitTestCase {
    use IranV1Fixture;

    /** The heading the reception-recovery refusal carries (RefusalNotice 'clinic_not_allowed'). */
    private const RECOVERY_REFUSAL_TITLE = 'به این مطب دسترسی ندارید';

    /** The heading the capability refusal carries (RefusalNotice 'no_capability'). */
    private const CAPABILITY_REFUSAL_TITLE = 'شما به این بخش دسترسی ندارید';

    private int $clinic = 0;
    private int $otherClinic = 0;
    private int $location = 0;
    private int $manager = 0;
    private int $outsiderManager = 0;
    private int $secretary = 0;
    private int $clinician = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->iv1_boot();

        $this->clinic      = $this->iv1_clinic( $this->iv1_org( 'u403a' ) );
        $this->otherClinic = $this->iv1_clinic( $this->iv1_org( 'u403b' ) );
        $this->location    = $this->iv1_location( $this->clinic );

        $this->manager         = $this->iv1_user( RolesAndCapabilities::ROLE_MANAGER, 'u403a_mgr' );
        $this->outsiderManager = $this->iv1_user( RolesAndCapabilities::ROLE_MANAGER, 'u403a_out' );
        $this->secretary       = $this->iv1_user( RolesAndCapabilities::ROLE_SECRETARY, 'u403a_sec' );
        $this->iv1_membership( $this->manager, $this->clinic, RolesAndCapabilities::ROLE_MANAGER );
        $this->iv1_membership( $this->outsiderManager, $this->otherClinic, RolesAndCapabilities::ROLE_MANAGER );
        $this->iv1_membership( $this->secretary, $this->clinic, RolesAndCapabilities::ROLE_SECRETARY );
        $this->clinician = $this->iv1_clinician( $this->clinic, null, 'پزشک بازیابی' );
    }

    protected function tearDown(): void
    {
        $_POST = array();
        $_REQUEST = array();
        wp_set_current_user( 0 );
        $this->iv1_reset();
        parent::tearDown();
    }

    /**
     * Runs $handler with wp_die and wp_redirect turned into throwers.
     *
     * @param callable(): void $handler
     * @return array{died: bool, code: int, message: string, redirect: string}
     */
    private function terminate( callable $handler ): array
    {
        $died     = false;
        $code     = 0;
        $message  = '';
        $redirect = '';

        $die = static function ( $msg, $title, $args ) use ( &$died, &$code, &$message ): void {
            $died    = true;
            $code    = is_array( $args ) ? (int) ( $args['response'] ?? 0 ) : 0;
            $message = is_string( $msg ) ? $msg : '';
            throw new \RuntimeException( 'U403_DIE' );
        };
        $jump = static function ( $location ) use ( &$redirect ) {
            $redirect = (string) $location;
            throw new \RuntimeException( 'U403_REDIRECT' );
        };

        $die_handler = static fn () => $die;
        add_filter( 'wp_die_handler', $die_handler );
        add_filter( 'wp_redirect', $jump );

        try {
            $handler();
        } catch ( \RuntimeException $e ) {
            if ( ! in_array( $e->getMessage(), array( 'U403_DIE', 'U403_REDIRECT' ), true ) ) {
                throw $e;
            }
        } finally {
            remove_filter( 'wp_die_handler', $die_handler );
            remove_filter( 'wp_redirect', $jump );
        }

        return array( 'died' => $died, 'code' => $code, 'message' => $message, 'redirect' => $redirect );
    }

    /** @param array<string, mixed> $payload */
    private function post_assign( array $payload ): void
    {
        $_POST    = array_merge( array( '_wpnonce' => wp_create_nonce( 'cpms_reception_recovery' ) ), $payload );
        $_REQUEST = $_POST;
        ClinicReceptionRecoveryPage::handle_assign();
    }

    public function testItem3RecoveryPageDeniesForbiddenRoleWith403(): void
    {
        wp_set_current_user( $this->outsiderManager );
        $denied = $this->terminate( fn () => $this->post_assign(
            array(
                'clinic_id'           => (string) $this->clinic,
                'clinician_id'        => (string) $this->clinician,
                'location_ids'        => array( (string) $this->location ),
                'primary_location_id' => '',
            )
        ) );

        // Reached guard: AdminClinicSelector::establish refused a manager whose
        // membership sits in another Clinic, so the page answered wp_die.
        // Fails without: the wp_die branch in ClinicReceptionRecoveryPage::handle_assign.
        self::assertTrue( $denied['died'], 'item 3 forbidden — the handler must die' );
        self::assertSame( 403, $denied['code'], 'item 3 forbidden — response code' );
        RefusalPageAssert::is_explanatory_refusal( $denied['message'], self::RECOVERY_REFUSAL_TITLE, 'item 3 forbidden — message' );
        self::assertSame( '', $denied['redirect'], 'item 3 forbidden — no friendly redirect' );
    }

    public function testItem3RecoveryPageAdmitsAuthorizedManagerPastTheGuard(): void
    {
        wp_set_current_user( $this->manager );
        $allowed = $this->terminate( fn () => $this->post_assign(
            array(
                'clinic_id'           => (string) $this->clinic,
                'clinician_id'        => '0',
                'location_ids'        => array(),
                'primary_location_id' => '',
            )
        ) );

        // Reached guard: the authorized manager passed establish() and stopped
        // at the input validation branch, which redirects with a notice.
        // Fails without: nothing — the positive control for the same guard.
        self::assertFalse( $allowed['died'], 'item 3 allowed — the handler must not die' );
        self::assertNotSame( '', $allowed['redirect'], 'item 3 allowed — the request continues to its redirect' );
    }

    public function testItem7SettingsSaveDeniesForbiddenRoleWith403(): void
    {
        wp_set_current_user( $this->secretary );
        $_POST    = array( '_wpnonce' => wp_create_nonce( 'cpms_save_settings' ) );
        $_REQUEST = $_POST;
        $denied   = $this->terminate( static fn () => SettingsAdmin::save() );

        // Reached guard: the split capability check sees a role without
        // cpms_config before the nonce gate is reached.
        // Fails without: the capability branch added in SettingsAdmin::save.
        self::assertTrue( $denied['died'], 'item 7 forbidden — the handler must die' );
        self::assertSame( 403, $denied['code'], 'item 7 forbidden — response code' );
        RefusalPageAssert::is_explanatory_refusal( $denied['message'], self::CAPABILITY_REFUSAL_TITLE, 'item 7 forbidden — message' );
        self::assertSame( '', $denied['redirect'], 'item 7 forbidden — no redirect' );
    }

    public function testItem7SettingsSaveAdmitsCapableRoleAndKeepsTheNonceGate(): void
    {
        wp_set_current_user( $this->manager );
        $_POST    = array( '_wpnonce' => wp_create_nonce( 'cpms_save_settings' ) );
        $_REQUEST = $_POST;
        $allowed  = $this->terminate( static fn () => SettingsAdmin::save() );

        // Reached guard: a manager holds cpms_config and a fresh nonce, so the
        // save path reaches its redirect.
        // Fails without: nothing — the positive control for the split.
        self::assertFalse( $allowed['died'], 'item 7 allowed — the handler must not die' );
        self::assertNotSame( '', $allowed['redirect'], 'item 7 allowed — the save path redirects' );

        wp_set_current_user( $this->manager );
        $_POST    = array( '_wpnonce' => 'invalid-nonce' );
        $_REQUEST = $_POST;
        $stale    = $this->terminate( static fn () => SettingsAdmin::save() );

        // Reached guard: the request gate still answers the generic validation
        // failure for a capable role with a stale nonce.
        // Fails without: nothing — the nonce gate this PR keeps in place.
        self::assertTrue( $stale['died'], 'item 7 stale nonce — the handler must die' );
        self::assertNotSame( 403, $stale['code'], 'item 7 stale nonce — not the permission branch' );
    }
}
