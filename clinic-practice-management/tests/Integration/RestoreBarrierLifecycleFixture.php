<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestoreBarrierLifecycle;
use ClinicCore\Application\Backup\RestoreBarrierStore;
use ClinicCore\Application\Backup\RestoreFileFence;
use ClinicCore\Application\Backup\RestoreIdentityCleanup;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;

trait RestoreBarrierLifecycleFixture {
    private const ATTEMPT = '0123456789abcdef0123456789abcdef';
    private const OTHER_ATTEMPT = 'fedcba9876543210fedcba9876543210';
    private const BACKUP = 'cpms-backup-20261120-000000-01234567';
    private string $directory;
    private string $lock;
    private RestoreFileFence $fence;
    private RestoreBarrierStore $store;
    private RestoreBarrierLifecycle $lifecycle;

    protected function setUp(): void {
        parent::setUp();
        $this->directory = realpath( sys_get_temp_dir() ) . '/cpms-rbl-' . bin2hex( random_bytes( 10 ) );
        $this->lock      = $this->directory . '/.cpms-restore-staging.lock';
        self::assertTrue( mkdir( $this->directory, 0700 ) );
        self::assertTrue( touch( $this->lock ) );
        self::assertTrue( chmod( $this->lock, 0600 ) );
        $this->fence    = new RestoreFileFence( static fn (): array => [ '1 0 0:0 / / rw - ext4 /dev/test rw' ] );
        $this->store    = new RestoreBarrierStore( $this->directory );
        $this->lifecycle = new RestoreBarrierLifecycle( $this->store, new RestoreIdentityCleanup( App::db() ), $this->fence, $this->directory );
    }

    protected function tearDown(): void {
        delete_option( RestoreBarrierStore::OPTION );
        foreach ( [ $this->lock, $this->lock . '.moved' ] as $file ) {
            if ( is_file( $file ) ) {
                unlink( $file );
            }
        }
        rmdir( $this->directory );
        parent::tearDown();
    }

    private function run_fenced(callable $callback): mixed {
        return $this->fence->run( $this->directory, $callback );
    }

    private function error_code(callable $callback): ?string {
        try {
            $callback();
        } catch ( BackupException $exception ) {
            return $exception->getErrorCode();
        }
        return null;
    }
}
