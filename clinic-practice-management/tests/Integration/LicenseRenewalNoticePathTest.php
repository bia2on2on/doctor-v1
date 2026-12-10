<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SystemPage;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Tests\Support\LicenseRenewalFixture;
use WP_UnitTestCase;

/**
 * LICENSE-RENEW-1 scope B — the refusal reaches the System-page notice path.
 *
 * One cell: the administrator posts the offline form exactly as the browser
 * does (nonce + slashed values) with a document whose issue date is older than
 * the stored one. The stored row must stay untouched and the operator must read
 * the Persian sentence of the refusal, not the generic signature message.
 *
 * Signing uses `LicenseRenewalFixture`; the public key goes through the legacy
 * verifier filter and is removed in tearDown.
 */
final class LicenseRenewalNoticePathTest extends WP_UnitTestCase
{
    use LicenseRenewalFixture;

    private const NOTICE_KEY = 'cpms_sys_notice';
    private const NOTICE_TEXT = 'سند چسبانده‌شده از سند فعلی قدیمی‌تر است (تاریخ صدور کمتر). سند تازه‌تر را بچسبانید.';
    private const OLDER_CODE = 'CLINIC_LICENSE_DOCUMENT_OLDER_THAN_CURRENT';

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
        delete_transient(self::NOTICE_KEY);
        ScopeContext::clear();
        App::resetScope();
    }

    protected function tearDown(): void
    {
        $_POST    = [];
        $_REQUEST = [];
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        delete_transient(self::NOTICE_KEY);
        $this->remove_renewal_keypair();
        parent::tearDown();
    }

    /**
     * Reached guard: SystemPage::licenseOffline() -> the dedicated
     * CLINIC_LICENSE_DOCUMENT_OLDER_THAN_CURRENT arm of the catch block, which
     * answers the Persian sentence instead of the generic refusal text.
     * Fails without: the handler routing that code to the generic message, or a
     * guard that stores the older document.
     */
    public function testOlderDocumentReachesThePersianRefusalNotice(): void
    {
        $base = time() - 7200;
        $this->paste_document($this->renewal_payload([
            'license_id' => 'lic-renewal-notice',
            'issued_at' => $base + 3600,
            'expires_at' => $base + 90 * 86400,
        ]));
        $before = $this->renewal_state_row();
        self::assertIsArray($before);

        $older = $this->renewal_document($this->renewal_payload([
            'license_id' => 'lic-renewal-notice-older',
            'issued_at' => $base,
            'expires_at' => $base + 30 * 86400,
        ]));

        $_POST = [
            '_wpnonce'      => wp_create_nonce('cpms_license_offline'),
            'action'        => 'cpms_license_offline',
            'payload_json'  => wp_slash($older['payload_json']),
            'signature_b64' => wp_slash($older['signature_b64']),
        ];
        $_REQUEST = $_POST;
        delete_transient(self::NOTICE_KEY);

        $captured = ['died' => false, 'redirect' => ''];
        $die = static function ($message) use (&$captured): void {
            $captured['died'] = true;
            throw new \RuntimeException('RENEWAL_DIE');
        };
        $jump = static function ($location) use (&$captured): void {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException('RENEWAL_REDIRECT');
        };
        $dieFilter = static fn () => $die;
        add_filter('wp_die_handler', $dieFilter);
        add_filter('wp_redirect', $jump);

        try {
            SystemPage::licenseOffline();
        } catch (\RuntimeException $exception) {
            if (!in_array($exception->getMessage(), ['RENEWAL_DIE', 'RENEWAL_REDIRECT'], true)) {
                throw $exception;
            }
        } finally {
            remove_filter('wp_die_handler', $dieFilter);
            remove_filter('wp_redirect', $jump);
        }

        self::assertFalse($captured['died'], 'the administrator passes the capability + nonce guard');
        $notice = (string) get_transient(self::NOTICE_KEY);
        self::assertStringContainsString(self::NOTICE_TEXT, $notice, 'actual: ' . $notice);
        self::assertStringNotContainsString(self::OLDER_CODE, $notice, 'the operator reads the sentence, actual: ' . $notice);

        $after = $this->renewal_state_row();
        self::assertIsArray($after);
        self::assertSame((string) $before['payload_json'], (string) $after['payload_json'], 'no write on refusal');
        self::assertSame((string) $before['signature_b64'], (string) $after['signature_b64']);
        self::assertSame(1, $this->renewal_state_row_count());
    }
}
