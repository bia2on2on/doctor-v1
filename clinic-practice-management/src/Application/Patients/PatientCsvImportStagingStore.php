<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

use ClinicCore\Infrastructure\Storage\PrivateStorageLocation;
use JsonException;
use RuntimeException;

// phpcs:disable WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
// Private off-webroot staging needs exclusive create, atomic rename, and chmod;
// WP_Filesystem cannot preserve those local semantics. Critical results are
// checked, and suppressed calls are limited to best-effort cleanup/negative probes.

/** Private file staging with owner binding and rename-based single-use claiming. */
final class PatientCsvImportStagingStore {

    public const TTL_SECONDS = 3600;

    private string $root;

    public function __construct( ?string $root = null ) {
        $this->root = $root ?? PrivateStorageLocation::path( 'patient-csv-imports' );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function save(
        int $user_id,
        int $clinic_id,
        string $token,
        array $payload,
        ?int $expires_at = null
    ): void {
        $this->assert_identifiers( $user_id, $clinic_id, $token );
        $this->ensure_root();

        $document = [
            'version'    => 1,
            'user_id'    => $user_id,
            'clinic_id'  => $clinic_id,
            'token'      => $token,
            'expires_at' => $expires_at ?? time() + self::TTL_SECONDS,
            'payload'    => $payload,
        ];
        try {
            $contents = json_encode( $document, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
        } catch ( JsonException $exception ) {
            throw new RuntimeException( 'Patient CSV staging encode failed.', 0, $exception );
        }

        $path      = $this->path_for( $user_id, $clinic_id );
        $temporary = $path . '.tmp-' . bin2hex( random_bytes( 8 ) );
        $stream    = @fopen( $temporary, 'xb' );
        if ( $stream === false ) {
            throw new RuntimeException( 'Patient CSV staging write failed.' );
        }
        if ( ! @chmod( $temporary, 0600 ) ) {
            @fclose( $stream );
            @unlink( $temporary );
            throw new RuntimeException( 'Patient CSV staging storage is unavailable.' );
        }

        $written = 0;
        $length  = strlen( $contents );
        try {
            while ( $written < $length ) {
                $part = fwrite( $stream, substr( $contents, $written ) );
                if ( $part === false || $part === 0 ) {
                    throw new RuntimeException( 'Patient CSV staging write failed.' );
                }
                $written += $part;
            }
            if ( ! fflush( $stream ) ) {
                throw new RuntimeException( 'Patient CSV staging write failed.' );
            }
        } catch ( RuntimeException $exception ) {
            @fclose( $stream );
            @unlink( $temporary );
            throw $exception;
        }
        if ( ! fclose( $stream ) ) {
            @unlink( $temporary );
            throw new RuntimeException( 'Patient CSV staging write failed.' );
        }

        if ( ! @rename( $temporary, $path ) ) {
            @unlink( $temporary );
            throw new RuntimeException( 'Patient CSV staging write failed.' );
        }
        $mode = @fileperms( $path );
        if ( ! is_int( $mode ) || ( $mode & 0777 ) !== 0600 ) {
            @unlink( $path );
            throw new RuntimeException( 'Patient CSV staging storage is unavailable.' );
        }
    }

    /**
     * @return array{token:string,expires_at:int,payload:array<string,mixed>}|null
     */
    public function pending( int $user_id, int $clinic_id ): ?array {
        $this->assert_identifiers( $user_id, $clinic_id );
        $this->ensure_root();
        $document = $this->read_document( $user_id, $clinic_id );
        if ( $document === null ) {
            return null;
        }

        return [
            'token'      => $document['token'],
            'expires_at' => $document['expires_at'],
            'payload'    => $document['payload'],
        ];
    }

    /**
     * Move the pending document out of its owner slot before returning its data.
     *
     * @return array{token:string,expires_at:int,payload:array<string,mixed>}|null
     */
    public function claim( int $user_id, int $clinic_id, string $token ): ?array {
        $this->assert_identifiers( $user_id, $clinic_id, $token );
        $this->ensure_root();
        $document = $this->read_document( $user_id, $clinic_id );
        if ( $document === null || ! hash_equals( $document['token'], $token ) ) {
            return null;
        }
        if ( $document['expires_at'] <= time() ) {
            @unlink( $this->path_for( $user_id, $clinic_id ) );
            return null;
        }

        $source  = $this->path_for( $user_id, $clinic_id );
        $claimed = $source . '.claim-' . bin2hex( random_bytes( 8 ) ) . '.json';
        if ( ! @rename( $source, $claimed ) ) {
            return null;
        }
        $claimed_document = $this->decode_document( $claimed );
        if ( $claimed_document === null
            || $claimed_document['user_id'] !== $user_id
            || $claimed_document['clinic_id'] !== $clinic_id
            || ! hash_equals( $claimed_document['token'], $token )
            || $claimed_document['expires_at'] <= time()
        ) {
            if ( ! is_file( $source ) ) {
                @rename( $claimed, $source );
            } else {
                @unlink( $claimed );
            }
            return null;
        }
        if ( ! @unlink( $claimed ) ) {
            return null;
        }

        return [
            'token'      => $claimed_document['token'],
            'expires_at' => $claimed_document['expires_at'],
            'payload'    => $claimed_document['payload'],
        ];
    }

    public function cancel( int $user_id, int $clinic_id, string $token ): bool {
        $this->assert_identifiers( $user_id, $clinic_id, $token );
        $this->ensure_root();
        $document = $this->read_document( $user_id, $clinic_id );
        if ( $document === null || ! hash_equals( $document['token'], $token ) ) {
            return false;
        }

        $source  = $this->path_for( $user_id, $clinic_id );
        $claimed = $source . '.claim-' . bin2hex( random_bytes( 8 ) ) . '.json';
        if ( ! @rename( $source, $claimed ) ) {
            return false;
        }
        $claimed_document = $this->decode_document( $claimed );
        if ( $claimed_document === null
            || $claimed_document['user_id'] !== $user_id
            || $claimed_document['clinic_id'] !== $clinic_id
            || ! hash_equals( $claimed_document['token'], $token )
        ) {
            if ( ! is_file( $source ) ) {
                @rename( $claimed, $source );
            } else {
                @unlink( $claimed );
            }
            return false;
        }

        return @unlink( $claimed );
    }

    /** Remove expired entries and files left by interrupted writes or claims. */
    public function cleanup_expired(): int {
        $this->ensure_root();
        $removed = 0;
        $paths   = glob( $this->root . DIRECTORY_SEPARATOR . '*' );
        foreach ( is_array( $paths ) ? $paths : [] as $path ) {
            if ( is_link( $path ) ) {
                if ( @unlink( $path ) ) {
                    ++$removed;
                }
                continue;
            }
            if ( ! is_file( $path ) ) {
                continue;
            }
            $name = basename( $path );
            if ( preg_match( '/\.claim-[a-f0-9]{16}\.json$/D', $name ) === 1
                || preg_match( '/\.tmp-[a-f0-9]{16}$/D', $name ) === 1
            ) {
                $modified_at = @filemtime( $path );
                if ( is_int( $modified_at )
                    && $modified_at <= time() - self::TTL_SECONDS
                    && @unlink( $path )
                ) {
                    ++$removed;
                }
                continue;
            }
            if ( preg_match( '/^[a-f0-9]{64}\.json$/D', $name ) !== 1 ) {
                continue;
            }
            $document = $this->decode_document( $path );
            if ( $document === null || $document['expires_at'] <= time() ) {
                if ( @unlink( $path ) ) {
                    ++$removed;
                }
            }
        }

        return $removed;
    }

    private function ensure_root(): void {
        $root    = PrivateStorageLocation::assertOutsideWebRoot( $this->root, 'درون‌ریزی CSV بیمار' );
        $created = false;
        if ( ! is_dir( $root ) ) {
            $created = @mkdir( $root, 0700, true );
            if ( ! $created && ! is_dir( $root ) ) {
                throw new RuntimeException( 'Patient CSV staging storage is unavailable.' );
            }
        }
        $root     = PrivateStorageLocation::assertOutsideWebRoot( $root, 'درون‌ریزی CSV بیمار' );
        $resolved = realpath( $root );
        if ( $resolved === false || ! is_dir( $resolved ) || dirname( $resolved ) === $resolved ) {
            throw new RuntimeException( 'Patient CSV staging storage is unavailable.' );
        }
        $this->root = rtrim( $resolved, DIRECTORY_SEPARATOR );
        if ( $this->root === '' ) {
            throw new RuntimeException( 'Patient CSV staging storage is unavailable.' );
        }
        if ( $created && ! @chmod( $this->root, 0700 ) ) {
            throw new RuntimeException( 'Patient CSV staging storage is unavailable.' );
        }
        $mode = @fileperms( $this->root );
        if ( ! is_int( $mode ) || ( $mode & 0777 ) !== 0700 ) {
            throw new RuntimeException( 'Patient CSV staging storage is unavailable.' );
        }
    }

    /**
     * @return array{version:int,user_id:int,clinic_id:int,token:string,expires_at:int,payload:array<string,mixed>}|null
     */
    private function read_document( int $user_id, int $clinic_id ): ?array {
        $path = $this->path_for( $user_id, $clinic_id );
        if ( is_link( $path ) ) {
            @unlink( $path );
            return null;
        }
        if ( ! is_file( $path ) ) {
            return null;
        }
        $document = $this->decode_document( $path );
        if ( $document === null
            || $document['user_id'] !== $user_id
            || $document['clinic_id'] !== $clinic_id
        ) {
            @unlink( $path );
            return null;
        }
        if ( $document['expires_at'] <= time() ) {
            @unlink( $path );
            return null;
        }

        return $document;
    }

    /**
     * @return array{version:int,user_id:int,clinic_id:int,token:string,expires_at:int,payload:array<string,mixed>}|null
     */
    private function decode_document( string $path ): ?array {
        $contents = @file_get_contents( $path );
        if ( ! is_string( $contents ) ) {
            return null;
        }
        try {
            $document = json_decode( $contents, true, 512, JSON_THROW_ON_ERROR );
        } catch ( JsonException ) {
            return null;
        }
        if ( ! is_array( $document )
            || ( $document['version'] ?? null ) !== 1
            || ! is_int( $document['user_id'] ?? null )
            || ! is_int( $document['clinic_id'] ?? null )
            || ! is_string( $document['token'] ?? null )
            || preg_match( '/^[a-f0-9]{64}$/D', $document['token'] ) !== 1
            || ! is_int( $document['expires_at'] ?? null )
            || ! is_array( $document['payload'] ?? null )
        ) {
            return null;
        }

        return [
            'version'    => 1,
            'user_id'    => $document['user_id'],
            'clinic_id'  => $document['clinic_id'],
            'token'      => $document['token'],
            'expires_at' => $document['expires_at'],
            'payload'    => $document['payload'],
        ];
    }

    private function path_for( int $user_id, int $clinic_id ): string {
        return $this->root . DIRECTORY_SEPARATOR . hash( 'sha256', $user_id . ':' . $clinic_id ) . '.json';
    }

    private function assert_identifiers( int $user_id, int $clinic_id, ?string $token = null ): void {
        if ( $user_id <= 0 || $clinic_id <= 0 ) {
            throw new RuntimeException( 'Patient CSV staging identity is invalid.' );
        }
        if ( $token !== null && preg_match( '/^[a-f0-9]{64}$/D', $token ) !== 1 ) {
            throw new RuntimeException( 'Patient CSV staging token is invalid.' );
        }
    }
}
