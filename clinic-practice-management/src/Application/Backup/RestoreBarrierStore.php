<?php

declare(strict_types=1);

namespace ClinicCore\Application\Backup;

use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Storage\PrivateStorageLocation;

/** Standalone marker and journal. Not an authorization to start importing. */
final class RestoreBarrierStore {
    public const OPTION       = 'cpms_restore_barrier';
    private const IN_PROGRESS = 'RESTORE_IN_PROGRESS';
    private const FAILED      = 'RESTORE_FAILED_NEEDS_TEARDOWN';
    private const MAX_EVENTS  = 256;

    /**
     * Per-request memo of the last direct presence probe.
     *
     * The presence check is an access decision, so it reads the core options
     * table directly instead of the option cache. Within one request the marker
     * only changes through set()/append()/clear_if_owner(), each of which calls
     * invalidate_option_cache() — which also clears this memo. A database error
     * never uses the memo: it fails closed on every call.
     */
    private static ?bool $is_set_memo = null;

    /** Override staging only for an isolated component test. */
    public function __construct( private readonly ?string $test_directory = null ) {
    }

    public function is_set(): bool {
        global $wpdb;
        // A database error at any point fails closed; never serve a cached
        // "not set" while the connection is in an error state.
        if ( '' !== $wpdb->last_error ) {
            return true;
        }
        if ( null !== self::$is_set_memo ) {
            return self::$is_set_memo;
        }
        // Probe the core options table directly: cached defaults cannot distinguish a DB error from absence.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An uncached presence check is the access decision.
        $present = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::OPTION ) );

        if ( '' !== $wpdb->last_error ) {
            return true;
        }
        // Another worker can start a restore while this request is running.
        // Cache only a denial: a cached absence cannot be invalidated across workers.
        if ( null === $present ) {
            return false;
        }
        self::$is_set_memo = true;
        return true;
    }

    public function set( RestoreFileFence $fence, string $attempt_id, string $backup_id ): void {
        if ( 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $attempt_id ) || 1 !== preg_match( '/\Acpms-backup-[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\z/', $backup_id ) ) {
            throw BackupException::of( 'RESTORE_BARRIER_INVALID', 'Invalid restore attempt identifiers.' );
        }
        $payload = [
            'version'    => 1,
            'attempt_id' => $attempt_id,
            'backup_id'  => $backup_id,
            'started_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
            'state'      => self::IN_PROGRESS,
            'journal'    => [],
        ];
        global $wpdb;
        $this->assert_fence( $fence );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert must never replace an existing attempt.
        $written = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_name = option_name', $wpdb->options, self::OPTION, maybe_serialize( $payload ), 'no' ) );
        if ( 1 !== $written ) {
            throw $this->ambiguous();
        }
        $this->invalidate_option_cache();
        // Preserve the WordPress post-insert notification for this option.
        do_action( 'add_option_' . self::OPTION, self::OPTION, $payload ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Match the core option notification.
        $this->confirm( $fence, $payload );
    }

    /** Append an attempt state event without allowing a transition out of failure. */
    public function append( RestoreFileFence $fence, string $attempt_id, string $state, ?string $reason = null ): void {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare the exact persisted value, not a cache or filter result.
        $raw     = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) );
        $payload = maybe_unserialize( $raw );
        if ( ! is_array( $payload ) || 1 !== ( $payload['version'] ?? null ) || $attempt_id !== ( $payload['attempt_id'] ?? null ) || self::IN_PROGRESS !== ( $payload['state'] ?? null ) || ! isset( $payload['journal'] ) || ! is_array( $payload['journal'] ) || count( $payload['journal'] ) >= self::MAX_EVENTS || ! in_array( $state, [ self::IN_PROGRESS, self::FAILED ], true ) ) {
            throw BackupException::of( 'RESTORE_JOURNAL_REFUSED', 'Restore journal cannot accept this event.' );
        }
        $event = [
            'attempt_id' => $attempt_id,
            'state'      => $state,
            'at'         => gmdate( 'Y-m-d\TH:i:s\Z' ),
        ];
        if ( null !== $reason ) {
            if ( '' === trim( $reason ) || strlen( $reason ) > 500 ) {
                throw BackupException::of( 'RESTORE_JOURNAL_REFUSED', 'Restore journal reason is invalid.' );
            }
            $event['reason'] = $reason;
        }
        $payload['journal'][] = $event;
        $payload['state']     = $state;
        $this->assert_fence( $fence );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- CAS refuses a stale journal, including case-only changes.
        $written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s, autoload = %s WHERE option_name = %s AND BINARY option_value = %s', $wpdb->options, maybe_serialize( $payload ), 'no', self::OPTION, $raw ) );
        if ( 1 !== $written ) {
            throw $this->ambiguous();
        }
        $this->confirm( $fence, $payload );
    }

    public function clear_if_owner( RestoreFileFence $fence, string $attempt_id, array $expected_payload ): void {
        global $wpdb;
        $this->assert_fence( $fence );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $raw     = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s',
                $wpdb->options,
                self::OPTION
            )
        );
        $payload = maybe_unserialize( $raw );
        if (
            '' !== $wpdb->last_error || ! is_array( $payload ) ||
            $attempt_id !== ( $payload['attempt_id'] ?? null ) || $expected_payload !== $payload
        ) {
            throw BackupException::of(
                'RESTORE_BARRIER_CLEAR_REFUSED',
                'Restore marker owner could not be confirmed.'
            );
        }
        $this->assert_fence( $fence );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE option_name = %s AND BINARY option_value = %s',
                $wpdb->options,
                self::OPTION,
                $raw
            )
        );
        if ( 1 !== $deleted ) {
            throw BackupException::of(
                'RESTORE_BARRIER_CLEAR_REFUSED',
                'Restore marker was not cleared by its owner.'
            );
        }
        $this->invalidate_option_cache();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $remaining = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT 1 FROM %i WHERE option_name = %s LIMIT 1',
                $wpdb->options,
                self::OPTION
            )
        );
        $this->assert_fence( $fence );
        if ( '' !== $wpdb->last_error || null !== $remaining ) {
            throw BackupException::of(
                'RESTORE_BARRIER_CLEAR_REFUSED',
                'Restore marker clearance could not be confirmed.'
            );
        }
    }

    private function confirm( RestoreFileFence $fence, array $expected ): void {
        $this->invalidate_option_cache();
        $observed = get_option( self::OPTION );
        $this->assert_fence( $fence );
        if ( $expected !== $observed ) {
            throw $this->ambiguous();
        }
    }

    private function assert_fence( RestoreFileFence $fence ): void {
        $fence->assert_held( $this->test_directory ?? PrivateStorageLocation::path( 'cpms-restore-staging' ) );
    }

    private function invalidate_option_cache(): void {
        wp_cache_delete( self::OPTION, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        self::$is_set_memo = null;
    }

    /**
     * Drop the per-request presence memo.
     *
     * Static state survives the request in a long-lived PHP process, so the
     * memo must be cleared at request end. Called from the gate's shutdown
     * hook; write paths clear it immediately through invalidate_option_cache().
     */
    public static function flush_memo(): void {
        self::$is_set_memo = null;
    }

    private function ambiguous(): BackupException {
        return BackupException::of( 'RESTORE_BARRIER_WRITE_AMBIGUOUS', 'Restore marker persistence could not be confirmed.' );
    }
}
