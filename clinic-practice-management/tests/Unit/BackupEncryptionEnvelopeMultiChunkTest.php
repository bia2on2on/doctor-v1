<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Infrastructure\Backup\BackupEncryptionEnvelope;
use ClinicCore\Infrastructure\Backup\BackupException;
use PHPUnit\Framework\TestCase;

/**
 * C1 — قالبِ فایلِ بکاپ: دورفت‌وسوختِ چند-تکه‌ای (بیش از یک CHUNK_BYTES) و
 * ردِ قطعیِ دستکاری/بریدگی، مستقل از اینکه تابع‌ها از ext/sodium بیایند یا از
 * نسخهٔ داخلیِ وردپرس.
 */
final class BackupEncryptionEnvelopeMultiChunkTest extends TestCase
{
    /** @var string */
    private $dir = '';

    protected function setUp(): void
    {
        if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $this->markTestSkipped('no secretstream functions in this environment');
        }
        $base = sys_get_temp_dir() . '/cpms-env-c1-' . bin2hex(random_bytes(6));
        if (!mkdir($base, 0700, true) && !is_dir($base)) {
            $this->fail('could not create temp dir');
        }
        $this->dir = $base;
    }

    protected function tearDown(): void
    {
        if ($this->dir === '' || !is_dir($this->dir)) {
            return;
        }
        foreach ((array) glob($this->dir . '/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->dir);
    }

    private function path(string $name): string
    {
        return $this->dir . '/' . $name;
    }

    /**
     * 2.5 MiB = دو تکهٔ کاملِ 1 MiB + یک تکهٔ نیم‌بایتیِ پایانی.
     */
    private function makePlain(): string
    {
        $bytes = BackupEncryptionEnvelope::CHUNK_BYTES * 2 + (int) (BackupEncryptionEnvelope::CHUNK_BYTES / 2);
        $payload = random_bytes($bytes);
        file_put_contents($this->path('plain.bin'), $payload);

        return $payload;
    }

    public function testRoundTripAcrossChunksPreservesBytes(): void
    {
        $payload = $this->makePlain();
        $key = random_bytes(32);

        BackupEncryptionEnvelope::encryptFile($this->path('plain.bin'), $this->path('enc.bin'), $key);
        BackupEncryptionEnvelope::decryptFile($this->path('enc.bin'), $this->path('dec.bin'), $key);

        $this->assertSame(hash('sha256', $payload), hash_file('sha256', $this->path('dec.bin')));
        $this->assertGreaterThan(strlen($payload), (int) filesize($this->path('enc.bin')));
    }

    public function testFlippedByteInSecondChunkIsRejected(): void
    {
        $this->makePlain();
        $key = random_bytes(32);
        BackupEncryptionEnvelope::encryptFile($this->path('plain.bin'), $this->path('enc.bin'), $key);

        $raw = (string) file_get_contents($this->path('enc.bin'));
        $offset = 8 + 24 + BackupEncryptionEnvelope::CHUNK_BYTES + 100; // داخلِ تکهٔ دوم
        $this->assertGreaterThan($offset, strlen($raw));
        $raw[$offset] = chr(ord($raw[$offset]) ^ 0x01);
        file_put_contents($this->path('tampered.bin'), $raw);

        try {
            BackupEncryptionEnvelope::decryptFile($this->path('tampered.bin'), $this->path('dec.bin'), $key);
            $this->fail('tampered multi-chunk ciphertext must be rejected');
        } catch (BackupException $e) {
            $this->assertSame('CLINIC_BACKUP_DECRYPTION_FAILED', $e->errorCode);
        }
    }

    public function testTruncatedCiphertextIsRejected(): void
    {
        $this->makePlain();
        $key = random_bytes(32);
        BackupEncryptionEnvelope::encryptFile($this->path('plain.bin'), $this->path('enc.bin'), $key);

        $raw = (string) file_get_contents($this->path('enc.bin'));
        file_put_contents($this->path('cut.bin'), substr($raw, 0, strlen($raw) - 100));

        try {
            BackupEncryptionEnvelope::decryptFile($this->path('cut.bin'), $this->path('dec.bin'), $key);
            $this->fail('truncated ciphertext must be rejected');
        } catch (BackupException $e) {
            $this->assertSame('CLINIC_BACKUP_DECRYPTION_FAILED', $e->errorCode);
        }
    }
}
