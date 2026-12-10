<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SystemPage;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStatus;
use ClinicCore\Infrastructure\Licensing\HttpVendorGateway;
use ClinicCore\Tests\Support\LicenseRenewalFixture;
use WP_UnitTestCase;

/**
 * SYSTEMPAGE-UNSLASH-1 — SystemPage request reads and wp_unslash().
 *
 * Cell 1 (FIX row: license_key): the activation form posts the key the way a
 * browser posts it — wp_magic_quotes() slashes quotes and backslashes in
 * $_POST — and SystemPage::licenseActivate() must wp_unslash() the read before
 * LicenseService::activateWithKey() hands the key to the vendor gateway. The
 * outbound JSON body is captured through pre_http_request, so the assertion
 * compares the gateway payload with the key that was typed. Without the
 * wp_unslash() on that read the body carries the slashed key and the cell
 * fails.
 *
 * Cell 2 (control, LEAVE rows: payload_json + signature_b64): the offline
 * paste path already unslashes payload_json inside the handler, and a valid
 * base64 signature is text that slashing does not alter, so a correctly signed
 * document posted with slashed values still activates. The cell pins that this
 * PR leaves that path as it is.
 *
 * Signing uses `LicenseRenewalFixture` (keypair per test, legacy verifier
 * filter, removed in tearDown).
 */
final class SystemPageUnslashTest extends WP_UnitTestCase
{
    use LicenseRenewalFixture;

    private const NOTICE_KEY = 'cpms_sys_notice';

    private int $administrator = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        RolesAndCapabilities::register();
        \ClinicCore\Settings\Settings::flushCache();
        remove_all_filters('cpms_license_dev_mode');
        $this->renewal_clear_state();
        $this->install_renewal_keypair();

        $this->administrator = (int) self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->administrator);
        self::assertTrue(current_user_can(RolesAndCapabilities::CONFIG));
        delete_transient(self::NOTICE_KEY);
        ScopeContext::clear();
        App::resetScope();
    }

    protected function tearDown(): void
    {
        $_POST    = [];
        $_REQUEST = [];
        $_GET     = [];
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        $this->remove_renewal_keypair();
        \ClinicCore\Settings\Settings::flushCache();
        delete_transient(self::NOTICE_KEY);
        parent::tearDown();
    }

    /**
     * Reached guard: SystemPage::licenseActivate() -> guard() passes for the
     * administrator, then LicenseService::activateWithKey() ->
     * HttpVendorGateway::activate() posts the JSON body captured here, the 401
     * answer throws CLINIC_LICENSE_ACTIVATION_FAILED and the catch block
     * writes the refusal notice.
     * Fails without: the wp_unslash() on the license_key read in
     * SystemPage::licenseActivate() — the outbound body then carries
     * `cpms-key-7\"A\\B` instead of the typed key and the body assertion
     * reports the slashed bytes.
     */
    public function testSlashedLicenseKeyReachesTheGatewayAsTyped(): void
    {
        $original = 'cpms-key-7"A\B';
        self::assertNotSame(wp_slash($original), $original, 'the fixture key is sensitive to slashing, so the cell can tell the two paths apart');

        $capturedHttp = [];
        $httpHook     = static function ($pre, array $args, string $url) use (&$capturedHttp): array {
            $capturedHttp[] = ['url' => (string) $url, 'body' => (string) ($args['body'] ?? '')];

            return [
                'response' => ['code' => 401, 'message' => 'Unauthorized'],
                'body'     => '',
            ];
        };
        add_filter('pre_http_request', $httpHook, 10, 3);

        $reflection       = new \ReflectionClass(App::class);
        $gatewayProperty  = $reflection->getProperty('gateway');
        $licensesProperty = $reflection->getProperty('licenses');
        $gatewayProperty->setAccessible(true);
        $licensesProperty->setAccessible(true);
        $savedGateway  = $gatewayProperty->getValue();
        $savedLicenses = $licensesProperty->getValue();

        $_POST = [
            '_wpnonce'    => wp_create_nonce('cpms_license_activate'),
            'action'      => 'cpms_license_activate',
            'license_key' => wp_slash($original),
        ];
        $_REQUEST = $_POST;
        delete_transient(self::NOTICE_KEY);

        $captured = ['died' => false, 'message' => '', 'redirect' => ''];
        $die      = static function ($message) use (&$captured): void {
            $captured['died']    = true;
            $captured['message'] = is_scalar($message) ? (string) $message : '';
            throw new \RuntimeException('UNSLASH_DIE');
        };
        $jump = static function ($location) use (&$captured): void {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException('UNSLASH_REDIRECT');
        };
        $dieFilter = static fn () => $die;

        try {
            $gatewayProperty->setValue(null, new HttpVendorGateway(['server_url' => 'https://example.com/vendor']));
            $licensesProperty->setValue(null, null);

            add_filter('wp_die_handler', $dieFilter);
            add_filter('wp_redirect', $jump);

            try {
                SystemPage::licenseActivate();
            } catch (\RuntimeException $exception) {
                if (!in_array($exception->getMessage(), ['UNSLASH_DIE', 'UNSLASH_REDIRECT'], true)) {
                    throw $exception;
                }
            } finally {
                remove_filter('wp_die_handler', $dieFilter);
                remove_filter('wp_redirect', $jump);
            }
        } finally {
            $gatewayProperty->setValue(null, $savedGateway);
            $licensesProperty->setValue(null, $savedLicenses);
            remove_filter('pre_http_request', $httpHook, 10);
        }

        self::assertFalse($captured['died'], 'the administrator passes the licence guard; died=' . $captured['message']);
        self::assertNotSame('', $captured['redirect'], 'the handler reaches its redirect after the notice');
        self::assertCount(1, $capturedHttp, 'the activation request reaches the HTTP layer');
        $body = json_decode($capturedHttp[0]['body'], true);
        self::assertIsArray($body, 'the outbound body is JSON: ' . $capturedHttp[0]['body']);
        self::assertSame(
            $original,
            (string) ($body['license_key'] ?? ''),
            'the gateway receives the key as typed; body: ' . $capturedHttp[0]['body']
        );
        self::assertSame('https://example.com/vendor/activate', $capturedHttp[0]['url']);
        $notice = (string) get_transient(self::NOTICE_KEY);
        self::assertStringContainsString('CLINIC_LICENSE_ACTIVATION_FAILED', $notice, 'actual: ' . $notice);
    }

    /**
     * Control cell for the LEAVE rows of the offline paste path:
     * SystemPage::licenseOffline() already unslashes payload_json at the read,
     * and signature_b64 is base64 text that slashing leaves intact, so both
     * values posted the way the browser posts them still verify and store the
     * document. The behaviour is the same before and after this PR.
     * Fails without: nothing in this PR — the cell exists to pin that the
     * inspected LEAVE path keeps working.
     */
    public function testSlashedSignedDocumentPasteStillActivates(): void
    {
        $document = $this->renewal_document(
            $this->renewal_payload(['license_id' => 'lic-unslash-control'])
        );

        $_POST = [
            '_wpnonce'      => wp_create_nonce('cpms_license_offline'),
            'action'        => 'cpms_license_offline',
            'payload_json'  => wp_slash($document['payload_json']),
            'signature_b64' => wp_slash($document['signature_b64']),
        ];
        $_REQUEST = $_POST;
        delete_transient(self::NOTICE_KEY);

        $captured = ['died' => false, 'message' => '', 'redirect' => ''];
        $die      = static function ($message) use (&$captured): void {
            $captured['died']    = true;
            $captured['message'] = is_scalar($message) ? (string) $message : '';
            throw new \RuntimeException('CONTROL_DIE');
        };
        $jump = static function ($location) use (&$captured): void {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException('CONTROL_REDIRECT');
        };
        $dieFilter = static fn () => $die;

        add_filter('wp_die_handler', $dieFilter);
        add_filter('wp_redirect', $jump);

        try {
            SystemPage::licenseOffline();
        } catch (\RuntimeException $exception) {
            if (!in_array($exception->getMessage(), ['CONTROL_DIE', 'CONTROL_REDIRECT'], true)) {
                throw $exception;
            }
        } finally {
            remove_filter('wp_die_handler', $dieFilter);
            remove_filter('wp_redirect', $jump);
        }

        self::assertFalse($captured['died'], 'the administrator passes the paste guard; died=' . $captured['message']);
        self::assertNotSame('', $captured['redirect'], 'the handler reaches its redirect after the notice');
        $notice = (string) get_transient(self::NOTICE_KEY);
        self::assertStringContainsString('وضعیت: ' . LicenseStatus::ACTIVE, $notice, 'actual: ' . $notice);
        self::assertStringNotContainsString('CLINIC_LICENSE_MALFORMED', $notice, 'actual: ' . $notice);
        $row = $this->renewal_state_row();
        self::assertIsArray($row, 'a verified document stores its licence row');
        self::assertSame('lic-unslash-control', (string) $row['license_id']);
    }
}
