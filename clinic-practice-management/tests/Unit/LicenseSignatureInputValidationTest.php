<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Domain\Licensing\LicenseSignature;
use PHPUnit\Framework\TestCase;

/**
 * C1 — ورودیِ بدشکل هرگز نباید بی‌صدا «معتبر» شود و هرگز نباید استثنا بدهد.
 *
 * روی میزبانِ بدونِ ext/sodium هم همین رفتار لازم است؛ چون تابعِ تأیید امضا را
 * نسخهٔ داخلیِ وردپرس (sodium_compat) تعریف می‌کند و گیت فقط وجودِ تابع را
 * می‌سنجد.
 */
final class LicenseSignatureInputValidationTest extends TestCase
{
    private function assertVerificationSurface(): void
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            $this->markTestSkipped('no Ed25519 verify function in this environment');
        }
    }

    public function testTruncatedSignatureIsRejected(): void
    {
        $this->assertVerificationSurface();
        $kp  = sodium_crypto_sign_keypair();
        $pub = sodium_crypto_sign_publickey($kp);
        $msg = LicenseSignature::canonicalJson(['license_id' => 'lic-1']);
        $sig = sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($kp));

        $this->assertFalse(LicenseSignature::verify($msg, base64_encode(substr($sig, 0, 63)), base64_encode($pub)));
    }

    public function testEmptyMessageDoesNotVerifyAgainstSignatureOfAnotherMessage(): void
    {
        $this->assertVerificationSurface();
        $kp  = sodium_crypto_sign_keypair();
        $pub = sodium_crypto_sign_publickey($kp);
        $sig = sodium_crypto_sign_detached(LicenseSignature::canonicalJson(['license_id' => 'lic-1']), sodium_crypto_sign_secretkey($kp));

        $this->assertFalse(LicenseSignature::verify('', base64_encode($sig), base64_encode($pub)));
    }

    public function testWrongLengthSignatureIsRejected(): void
    {
        $this->assertVerificationSurface();
        $kp  = sodium_crypto_sign_keypair();
        $pub = sodium_crypto_sign_publickey($kp);
        $msg = LicenseSignature::canonicalJson(['license_id' => 'lic-1']);

        $this->assertFalse(LicenseSignature::verify($msg, base64_encode(random_bytes(32)), base64_encode($pub)));
    }

    public function testWrongLengthPublicKeyIsRejected(): void
    {
        $this->assertVerificationSurface();
        $kp  = sodium_crypto_sign_keypair();
        $msg = LicenseSignature::canonicalJson(['license_id' => 'lic-1']);
        $sig = sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($kp));

        $this->assertFalse(LicenseSignature::verify($msg, base64_encode($sig), base64_encode(random_bytes(31))));
    }

    public function testNonBase64InputIsRejected(): void
    {
        $this->assertVerificationSurface();
        $kp  = sodium_crypto_sign_keypair();
        $pub = sodium_crypto_sign_publickey($kp);
        $msg = LicenseSignature::canonicalJson(['license_id' => 'lic-1']);
        $sig = sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($kp));

        $this->assertFalse(LicenseSignature::verify($msg, '***not-base64***', base64_encode($pub)));
        $this->assertFalse(LicenseSignature::verify($msg, base64_encode($sig), '***not-base64***'));
    }

    public function testAvailabilityFollowsTheVerifyFunctionNotTheExtension(): void
    {
        $this->assertSame(function_exists('sodium_crypto_sign_verify_detached'), LicenseSignature::available());
    }
}
