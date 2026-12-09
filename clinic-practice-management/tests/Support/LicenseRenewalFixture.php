<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Support;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Infrastructure\Licensing\LicenseGatewayException;

/**
 * LICENSE-RENEW-1 — test-only helper for signed license documents.
 *
 * A document from this trait is signed with a keypair generated in the test; the
 * product receives only that public key through the existing legacy verifier
 * filter (`cpms_license_public_key`), the same route the earlier licence tests
 * use. Nothing in this trait reaches production code and it writes no row by
 * itself: the cells decide whether the document goes through the paste path or
 * through the offline activation path.
 */
trait LicenseRenewalFixture
{
    /** @var string raw sodium keypair used by this test instance */
    private string $licenseRenewalKeypair = '';

    /**
     * Generate the test keypair and install its public key on the legacy path.
     */
    private function install_renewal_keypair(): void
    {
        if (!LicenseSignature::available()) {
            $this->markTestSkipped('sodium not available — signed document fixtures need real sodium');
        }
        $this->licenseRenewalKeypair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($this->licenseRenewalKeypair));
        remove_all_filters('cpms_license_public_key');
        add_filter('cpms_license_public_key', static fn (): string => $public);
    }

    private function remove_renewal_keypair(): void
    {
        remove_all_filters('cpms_license_public_key');
        remove_all_filters('cpms_license_public_keys');
        remove_all_filters('cpms_license_dev_mode');
    }

    /**
     * A legacy-shape document for this installation.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function renewal_payload(array $overrides = []): array
    {
        $now = time();

        return array_merge([
            'product' => 'cpms',
            'license_id' => 'lic-renewal-01',
            'install_id' => App::licenseService()->installId(),
            'issued_at' => $now - 3600,
            'expires_at' => $now + 30 * 86400,
            'revoked' => false,
            'suspended' => false,
            'entitlements' => ['features' => ['handwriting' => true, 'updates' => true]],
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{payload_json: string, signature_b64: string}
     */
    private function renewal_document(array $payload): array
    {
        $message = LicenseSignature::canonicalJson($payload);

        return [
            'payload_json' => $message,
            'signature_b64' => base64_encode(sodium_crypto_sign_detached(
                $message,
                sodium_crypto_sign_secretkey($this->licenseRenewalKeypair)
            )),
        ];
    }

    /**
     * Sign the payload with an unrelated keypair so only the signature can fail.
     *
     * @param array<string, mixed> $payload
     */
    private function renewal_bad_signature(array $payload): string
    {
        $stranger = sodium_crypto_sign_keypair();

        return base64_encode(sodium_crypto_sign_detached(
            LicenseSignature::canonicalJson($payload),
            sodium_crypto_sign_secretkey($stranger)
        ));
    }

    /**
     * Apply a document through the System-page paste path.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function paste_document(array $payload): array
    {
        $document = $this->renewal_document($payload);

        return App::licenseService()->activateWithPastedDocument(
            $document['payload_json'],
            $document['signature_b64']
        );
    }

    /**
     * Expected refusal of one pasted document; returns the API code so the cell
     * can pin it.
     *
     * @param array<string, mixed> $payload
     */
    private function paste_document_expecting_refusal(array $payload, string $signature_b64 = ''): string
    {
        $document = $this->renewal_document($payload);
        $signature = '' !== $signature_b64 ? $signature_b64 : $document['signature_b64'];

        try {
            App::licenseService()->activateWithPastedDocument($document['payload_json'], $signature);
        } catch (LicenseGatewayException $exception) {
            return $exception->apiCode();
        }

        $this->fail('the pasted document was expected to be refused');
    }

    /**
     * Write a stored licence row straight through the database layer.
     *
     * Production never writes such a row without a verified document, so a cell
     * that needs an unverifiable or malformed stored row cannot go through
     * paste_document(); the same technique is used by the restore fixtures
     * (tests/Integration/RestorePreparedEmptyTest.php:608-613). The columns are
     * the ones created by migration 2026_09_07_0008; no schema is touched here.
     *
     * @param string               $payload_json  Raw payload text as it would sit in the row.
     * @param array<string, mixed> $overrides     Extra column values.
     */
    private function renewal_insert_state_row(string $payload_json, array $overrides = []): int
    {
        global $wpdb;

        $now = App::db()->nowUtcSql();
        $row = array_merge(
            [
                'license_id'    => 'lic-renewal-fixture',
                'install_id'    => App::licenseService()->installId(),
                'payload_json'  => $payload_json,
                'signature_b64' => '',
                'verified_at'   => $now,
                'updated_at'    => $now,
            ],
            $overrides
        );

        $wpdb->insert(App::db()->table('cpms_license_state'), $row); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test-only fixture row.

        return (int) $wpdb->insert_id;
    }

    /**
     * Stored licence row (single row by design).
     *
     * @return array<string, mixed>|null
     */
    private function renewal_state_row(): ?array
    {
        $row = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_license_state') . ' ORDER BY id ASC LIMIT 1'
        );

        return is_array($row) ? $row : null;
    }

    private function renewal_state_row_count(): int
    {
        return (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_license_state')
        );
    }

    private function renewal_clear_state(): void
    {
        App::db()->query('DELETE FROM ' . App::db()->table('cpms_license_state'));
    }
}
