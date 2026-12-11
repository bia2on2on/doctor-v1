<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Patients\PatientCsvImportStagingStore;
use PHPUnit\Framework\TestCase;

final class PatientCsvImportStagingStoreTest extends TestCase
{
    private string $root;
    private PatientCsvImportStagingStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cpms-csv-stage-' . bin2hex(random_bytes(8));
        $this->store = new PatientCsvImportStagingStore($this->root);
    }

    protected function tearDown(): void
    {
        $paths = glob($this->root . '/*');
        foreach (is_array($paths) ? $paths : [] as $path) {
            if (is_file($path) || is_link($path)) {
                @unlink($path);
            }
        }
        if (is_dir($this->root)) {
            @rmdir($this->root);
        }
    }

    public function testStageIsBoundToOwnerAndClaimedOnce(): void
    {
        $token = str_repeat('a', 64);
        $this->store->save(41, 7, $token, ['ready_rows' => [['row_number' => 2]]]);

        $directory_mode = fileperms($this->root);
        self::assertIsInt($directory_mode);
        self::assertSame(0700, $directory_mode & 0777);
        $staged_file = $this->root . '/' . hash('sha256', '41:7') . '.json';
        $file_mode = fileperms($staged_file);
        self::assertIsInt($file_mode);
        self::assertSame(0600, $file_mode & 0777);

        self::assertNull($this->store->pending(42, 7));
        $pending = $this->store->pending(41, 7);
        self::assertNotNull($pending);
        self::assertSame(2, $pending['payload']['ready_rows'][0]['row_number']);
        self::assertNull($this->store->claim(42, 7, $token));
        $claimed = $this->store->claim(41, 7, $token);
        self::assertNotNull($claimed);
        self::assertSame($token, $claimed['token']);
        self::assertNull($this->store->claim(41, 7, $token));
        self::assertNull($this->store->pending(41, 7));
    }

    public function testClinicBindingCancelAndExpiredCleanup(): void
    {
        $token = str_repeat('b', 64);
        $this->store->save(41, 7, $token, ['preview_rows' => []]);

        self::assertNull($this->store->pending(41, 8));
        self::assertTrue($this->store->cancel(41, 7, $token));
        self::assertNull($this->store->pending(41, 7));

        $expiredToken = str_repeat('c', 64);
        $this->store->save(41, 7, $expiredToken, ['preview_rows' => []], time() - 10);
        self::assertSame(1, $this->store->cleanup_expired());
        self::assertNull($this->store->pending(41, 7));
    }
}
