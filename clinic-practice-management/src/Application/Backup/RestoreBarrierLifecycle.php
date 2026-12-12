<?php

declare(strict_types=1);

namespace ClinicCore\Application\Backup;

use ClinicCore\Infrastructure\Backup\BackupException;

final class RestoreBarrierLifecycle {
    private const IN_PROGRESS = 'RESTORE_IN_PROGRESS';
    private const FAILED      = 'RESTORE_FAILED_NEEDS_TEARDOWN';

    public function __construct(
        private readonly RestoreBarrierStore $store,
        private readonly RestoreIdentityCleanup $cleanup,
        private readonly RestoreFileFence $fence,
        private readonly string $directory
    ) {
    }

    public function begin( string $attempt_id, string $backup_id ): void {
        $this->fence->assert_held( $this->directory );
        if ( $this->store->is_set() ) {
            throw BackupException::of(
                'RESTORE_BARRIER_BEGIN_REFUSED',
                'An active restore marker already exists; use `bin/cpms restore teardown` to recover an unfinished attempt.'
            );
        }
        $this->store->set( $this->fence, $attempt_id, $backup_id );
    }

    public function complete_verified( string $attempt_id, bool $verification ): void {
        if ( true !== $verification ) {
            throw BackupException::of(
                'RESTORE_BARRIER_VERIFICATION_REQUIRED',
                'Restore verification is not confirmed.'
            );
        }
        $marker = $this->read_marker( $attempt_id );
        if ( self::IN_PROGRESS !== $marker['state'] ) {
            throw BackupException::of(
                'RESTORE_BARRIER_COMPLETION_REFUSED',
                'Restore marker state does not permit completion.'
            );
        }
        $this->cleanup->forget_journaled_users();
        $this->store->clear_if_owner( $this->fence, $attempt_id, $marker );
    }

    public function record_failure( string $attempt_id, string $reason ): void {
        $marker = $this->read_marker( $attempt_id );
        if ( self::IN_PROGRESS !== $marker['state'] ) {
            throw BackupException::of(
                'RESTORE_BARRIER_FAILURE_REFUSED',
                'Restore marker state does not permit another failure event.'
            );
        }
        $this->store->append( $this->fence, $attempt_id, self::FAILED, $reason );
    }

    public function recover( string $attempt_id ): void {
        $marker = $this->read_marker( $attempt_id );
        $this->require_recoverable_state( $marker );
        $this->cleanup->revoke();
        $this->store->clear_if_owner( $this->fence, $attempt_id, $marker );
    }

    /** Recover the single current unfinished attempt after validating its full journal. */
    public function recover_current(): void {
        $marker = $this->read_current_marker();
        $this->require_recoverable_state( $marker );
        $this->cleanup->revoke();
        $this->store->clear_if_owner( $this->fence, $marker['attempt_id'], $marker );
    }

    /** @param array{state:string} $marker */
    private function require_recoverable_state( array $marker ): void {
        if ( ! in_array( $marker['state'], [ self::IN_PROGRESS, self::FAILED ], true ) ) {
            throw BackupException::of( 'RESTORE_RECOVERY_STATE_REFUSED', 'Only an unfinished or failed restore can be recovered.' );
        }
    }

    /** @return array{version:int,attempt_id:string,backup_id:string,started_at:string,state:string,journal:list<array<string,mixed>>} */
    private function read_current_marker(): array {
        $this->fence->assert_held( $this->directory );
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, RestoreBarrierStore::OPTION ) );
        if ( '' !== $wpdb->last_error ) {
            throw BackupException::of( 'RESTORE_BARRIER_JOURNAL_UNREADABLE', 'Restore marker journal is unavailable.' );
        }
        if ( ! is_string( $raw ) ) {
            throw BackupException::of( 'RESTORE_RECOVERY_NOTHING_TO_DO', 'No unfinished restore marker is present.' );
        }
        $payload    = maybe_unserialize( $raw );
        $attempt_id = is_array( $payload ) && is_string( $payload['attempt_id'] ?? null ) ? $payload['attempt_id'] : '';
        if ( 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $attempt_id ) ) {
            throw BackupException::of( 'RESTORE_BARRIER_JOURNAL_AMBIGUOUS', 'Restore marker journal is ambiguous.' );
        }
        return $this->read_marker( $attempt_id );
    }

    /**
     * @return array{version:int,attempt_id:string,backup_id:string,started_at:string,state:string,
     *     journal:list<array<string,mixed>>}
     */
    private function read_marker( string $attempt_id ): array {
        $this->fence->assert_held( $this->directory );
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $raw = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s',
                $wpdb->options,
                RestoreBarrierStore::OPTION
            )
        );
        if ( '' !== $wpdb->last_error || ! is_string( $raw ) ) {
            throw BackupException::of(
                'RESTORE_BARRIER_JOURNAL_UNREADABLE',
                'Restore marker journal is unavailable.'
            );
        }
        $marker            = maybe_unserialize( $raw );
        $valid_marker_keys = [ 'version', 'attempt_id', 'backup_id', 'started_at', 'state', 'journal' ];
        if (
            ! is_array( $marker ) || 6 !== count( $marker ) ||
            [] !== array_diff( array_keys( $marker ), $valid_marker_keys ) ||
            1 !== ( $marker['version'] ?? null ) ||
            1 !== preg_match( '/\A[a-f0-9]{32}\z/', $attempt_id ) ||
            $attempt_id !== ( $marker['attempt_id'] ?? null ) ||
            1 !== preg_match(
                '/\Acpms-backup-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/',
                (string) ( $marker['backup_id'] ?? '' )
            ) ||
            ! is_string( $marker['started_at'] ?? null ) ||
            1 !== preg_match(
                '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/',
                $marker['started_at']
            ) ||
            ! in_array( $marker['state'] ?? null, [ self::IN_PROGRESS, self::FAILED ], true ) ||
            ! is_array( $marker['journal'] ?? null ) ||
            ! array_is_list( $marker['journal'] ) ||
            count( $marker['journal'] ) > 256
        ) {
            throw BackupException::of(
                'RESTORE_BARRIER_JOURNAL_AMBIGUOUS',
                'Restore marker journal is ambiguous.'
            );
        }
        foreach ( $marker['journal'] as $index => $event ) {
            $event_keys = is_array( $event ) ? array_keys( $event ) : [];
            if (
                ! is_array( $event ) || ! in_array( count( $event ), [ 3, 4 ], true ) ||
                [] !== array_diff( $event_keys, [ 'attempt_id', 'state', 'at', 'reason' ] ) ||
                $attempt_id !== ( $event['attempt_id'] ?? null ) ||
                ! in_array( $event['state'] ?? null, [ self::IN_PROGRESS, self::FAILED ], true ) ||
                ! is_string( $event['at'] ?? null ) ||
                1 !== preg_match(
                    '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/',
                    $event['at']
                ) ||
                ( array_key_exists( 'reason', $event ) && (
                    ! is_string( $event['reason'] ) || '' === trim( $event['reason'] ) ||
                    strlen( $event['reason'] ) > 500
                ) ) ||
                ( self::FAILED === ( $event['state'] ?? null ) && $index !== count( $marker['journal'] ) - 1 )
            ) {
                throw BackupException::of(
                    'RESTORE_BARRIER_JOURNAL_AMBIGUOUS',
                    'Restore marker journal is ambiguous.'
                );
            }
        }
        $last_event = $marker['journal'] === []
            ? self::IN_PROGRESS
            : ( $marker['journal'][ count( $marker['journal'] ) - 1 ]['state'] ?? null );
        if ( $last_event !== $marker['state'] ) {
            throw BackupException::of(
                'RESTORE_BARRIER_JOURNAL_AMBIGUOUS',
                'Restore marker journal is ambiguous.'
            );
        }
        /**
         * @var array{
         *     version:int,
         *     attempt_id:string,
         *     backup_id:string,
         *     started_at:string,
         *     state:string,
         *     journal:list<array<string,mixed>>
         * } $validated_marker
         */
        $validated_marker = $marker;
        return $validated_marker;
    }
}
