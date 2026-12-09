<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SystemPage;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Domain\Licensing\LicenseStatus;
use WP_UnitTestCase;

/**
 * Offline licence paste form (admin-post `cpms_license_offline`) entered the way
 * a browser enters it: the document sits in $_POST after WordPress slashed the
 * request values (wp_magic_quotes), so the handler has to unslash before the JSON
 * decode and the signature check.
 *
 * Two cells:
 *   1) a correctly signed legacy document, slashed as WordPress delivers it,
 *      activates the licence (state active). Without the wp_unslash() call in
 *      SystemPage::licenseOffline() the decode answer is CLINIC_LICENSE_MALFORMED
 *      and the cell fails.
 *   2) a slashed document with one changed character is refused with the
 *      signature-verification refusal and stores no licence row (the guard works).
 *
 * Signing uses a keypair generated here; the product receives only its public
 * key through the existing legacy verifier filter (the path the shop's release
 * key uses).
 */
final class LicensePasteFormSlashedPostTest extends WP_UnitTestCase
{
    private const NOTICE_KEY = 'cpms_sys_notice';

    private int $administrator = 0;
    private string $keypair = '';

    protected function setUp(): void
    {
        parent::setUp();
        // The standard entry the existing licence document tests use: migrate,
        // then clear the single licence row. No table of our own is created.
        App::migrations()->migrate();
        App::resetScope();
        RolesAndCapabilities::register();
        \ClinicCore\Settings\Settings::flushCache();
        remove_all_filters('cpms_license_dev_mode');

        App::db()->query('DELETE FROM ' . App::db()->table('cpms_license_state'));

        if (!LicenseSignature::available()) {
            $this->fail('sodium extension is required for licence document checks');
        }
        $this->keypair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($this->keypair));
        remove_all_filters('cpms_license_public_key');
        add_filter('cpms_license_public_key', static fn (): string => $public);

        $this->administrator = (int) self::factory()->user->create(['role' => 'administrator']);
        self::assertGreaterThan(0, $this->administrator);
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
        remove_all_filters('cpms_license_public_key');
        remove_all_filters('cpms_license_dev_mode');
        delete_transient(self::NOTICE_KEY);
        parent::tearDown();
    }

    /**
     * Reached guard: SystemPage::licenseOffline() -> LicenseService::activateWithDocument()
     * json_decode of the unslashed document, then the legacy Ed25519 verification.
     * Fails without: without wp_unslash() the slashed document decodes to null and the
     * handler answers CLINIC_LICENSE_MALFORMED instead of activating.
     */
    public function testSlashedSignedDocumentActivates(): void
    {
        $document = $this->signedDocument();

        $result = $this->postOffline($document['payload_json'], $document['signature_b64']);

        self::assertFalse($result['died'], 'the administrator passes the licence guard');
        $notice = (string) get_transient(self::NOTICE_KEY);
        self::assertStringContainsString('وضعیت: ' . LicenseStatus::ACTIVE, $notice, 'actual: ' . $notice);
        self::assertStringNotContainsString('CLINIC_LICENSE_MALFORMED', $notice, 'actual: ' . $notice);

        $row = App::db()->fetchRow(
            'SELECT license_id FROM ' . App::db()->table('cpms_license_state') . ' ORDER BY id ASC LIMIT 1'
        );
        self::assertIsArray($row, 'a verified document stores its licence row');
        self::assertSame('owner-paste-001', (string) $row['license_id']);
        self::assertSame(LicenseStatus::ACTIVE, App::licenseService()->currentState()['status']);
    }

    /**
     * Reached guard: LicenseSignature::verify_legacy_document() rejects a message that no
     * longer matches the detached signature (CLINIC_LICENSE_INVALID).
     * Fails without: without the signature check a tampered slashed document would be stored.
     */
    public function testSlashedTamperedDocumentIsRefused(): void
    {
        $document = $this->signedDocument();
        $tampered = str_replace('"license_id":"owner-paste-001"', '"license_id":"owner-paste-002"', $document['payload_json']);
        self::assertNotSame($document['payload_json'], $tampered, 'the fixture really changed one character');

        $result = $this->postOffline($tampered, $document['signature_b64']);

        self::assertFalse($result['died'], 'the administrator passes the licence guard');
        $notice = (string) get_transient(self::NOTICE_KEY);
        self::assertStringContainsString('CLINIC_LICENSE_INVALID', $notice, 'actual: ' . $notice);
        self::assertStringNotContainsString('وضعیت: ' . LicenseStatus::ACTIVE, $notice, 'actual: ' . $notice);
        self::assertFalse($this->stateRowExists(), 'a refused document stores no licence row');
    }

    /**
     * Slashed request body the way wp_magic_quotes() delivers it, then the handler.
     *
     * @return array{died:bool,message:string,redirect:string}
     */
    private function postOffline(string $payloadJson, string $signatureB64): array
    {
        $_POST = [
            '_wpnonce'      => wp_create_nonce('cpms_license_offline'),
            'action'        => 'cpms_license_offline',
            'payload_json'  => wp_slash($payloadJson),
            'signature_b64' => wp_slash($signatureB64),
        ];
        $_REQUEST = $_POST;
        delete_transient(self::NOTICE_KEY);

        $captured = ['died' => false, 'message' => '', 'redirect' => ''];
        $die = static function ($message) use (&$captured): void {
            $captured['died']    = true;
            $captured['message'] = is_scalar($message) ? (string) $message : '';
            throw new \RuntimeException('PASTE_DIE');
        };
        $jump = static function ($location) use (&$captured) {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException('PASTE_REDIRECT');
        };

        $dieFilter = static fn () => $die;
        add_filter('wp_die_handler', $dieFilter);
        add_filter('wp_redirect', $jump);

        try {
            SystemPage::licenseOffline();
        } catch (\RuntimeException $exception) {
            if (!in_array($exception->getMessage(), ['PASTE_DIE', 'PASTE_REDIRECT'], true)) {
                throw $exception;
            }
        } finally {
            remove_filter('wp_die_handler', $dieFilter);
            remove_filter('wp_redirect', $jump);
        }

        return $captured;
    }

    /**
     * @return array{payload_json:string,signature_b64:string}
     */
    private function signedDocument(): array
    {
        $payload = [
            'product'      => 'cpms',
            'license_id'   => 'owner-paste-001',
            'install_id'   => App::licenseService()->installId(),
            'issued_at'    => time() - 3600,
            'expires_at'   => time() + 365 * 86400,
            'revoked'      => false,
            'suspended'    => false,
            'entitlements' => ['features' => ['handwriting' => true]],
        ];
        $message   = LicenseSignature::canonicalJson($payload);
        $signature = base64_encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($this->keypair)));

        return [
            'payload_json'  => $message,
            'signature_b64' => $signature,
        ];
    }

    private function stateRowExists(): bool
    {
        $row = App::db()->fetchRow(
            'SELECT id FROM ' . App::db()->table('cpms_license_state') . ' ORDER BY id ASC LIMIT 1'
        );

        return is_array($row);
    }
}
