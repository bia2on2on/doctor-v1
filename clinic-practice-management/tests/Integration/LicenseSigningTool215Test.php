<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseSignature;
use ClinicCore\Domain\Licensing\LicenseStatus;
use WP_UnitTestCase;

/**
 * CPMS-20261224-215 F4 — the owner's legacy sign.php output activates.
 *
 * A disposable Ed25519 pair is generated in a temporary directory, so no
 * private key is written to the repository. The legacy shape carries neither
 * schema_version nor key_id.
 */
final class LicenseSigningTool215Test extends WP_UnitTestCase
{
    public function testSignToolLegacyDocumentIsAcceptedForActivation(): void
    {
        $this->assertTrue(LicenseSignature::available(), 'sodium verification is available in hosted CI');
        $pair = sodium_crypto_sign_keypair();
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        $secret = base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n";
        $dir = sys_get_temp_dir() . '/cpms-215-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700);

        $filter = static fn (): string => $public;
        try {
            $keyFile = $dir . '/license.key';
            $docFile = $dir . '/doc.json';
            file_put_contents($keyFile, $secret);
            chmod($keyFile, 0600);
            $payload = [
                'product' => 'cpms',
                'license_id' => 'CPMS-215-TEST',
                'install_id' => App::licenseService()->installId(),
                'issued_at' => 1796083200,
                'expires_at' => 1893456000,
                'entitlements' => ['features' => ['handwriting' => true]],
            ];
            file_put_contents($docFile, (string) json_encode($payload, JSON_UNESCAPED_UNICODE));

            $script = dirname(__DIR__, 3) . '/tools/license-signing/sign.php';
            $this->assertFileExists($script);
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
                . ' ' . escapeshellarg($docFile) . ' ' . escapeshellarg($keyFile);
            $output = [];
            $exit = 0;
            exec($command, $output, $exit);
            $this->assertSame(0, $exit, implode("\n", $output));
            $this->assertCount(3, $output);
            [$message, $separator, $signature] = $output;
            $this->assertSame('---', $separator);
            $this->assertSame(LicenseSignature::canonicalJson($payload), $message);
            $this->assertArrayNotHasKey('key_id', $payload);
            $this->assertArrayNotHasKey('schema_version', $payload);

            add_filter('cpms_license_public_key', $filter);
            $this->assertTrue(
                LicenseSignature::verify_license_document($payload, $signature),
                'tool signature verifies against the legacy public key'
            );
            $meta = App::licenseService()->activateWithDocument($message, $signature);
            $this->assertSame(LicenseStatus::ACTIVE, $meta['status']);
        } finally {
            remove_filter('cpms_license_public_key', $filter);
            if (is_file($dir . '/license.key')) {
                unlink($dir . '/license.key');
            }
            if (is_file($dir . '/doc.json')) {
                unlink($dir . '/doc.json');
            }
            rmdir($dir);
        }
    }
}
