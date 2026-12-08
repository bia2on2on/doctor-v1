<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;

require_once __DIR__ . '/RestorePrefixMappingFixture.php';

final class RestorePrefixMappingUnsafeMarkerTest extends RestorePrefixMappingFixture {
    /**
     * Reached guard: malformed marker rejection in RestoreDumpReader::tables.
     * Fails without: removing the marker rejection leaves the empty table invisible.
     */
    public function test_unsafe_empty_marker_refuses_with_code(): void {
        $this->add_unsafe_marker();
        $code = '';
        try {
            $this->run_restore();
        } catch ( BackupException $error ) {
            $code = $error->getErrorCode();
        }
        self::assertSame( 'RESTORE_DUMP_SYNTAX', $code );
    }

    /**
     * Reached guard: malformed marker rejection before load and file copy.
     * Fails without: removing the marker rejection permits restore writes.
     */
    public function test_unsafe_empty_marker_has_no_effects(): void {
        $this->add_unsafe_marker();
        $db = App::db();
        $before = (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE action = %s', [ $db->table( 'cpms_audit_logs' ), 'RESTORE_APPLIED' ] );
        $writes = [];
        $filter = static function ( string $sql ) use ( &$writes ): string {
            if ( preg_match( '/\\A\\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|TRUNCATE)\\b/i', $sql ) ) {
                $writes[] = $sql;
            }
            return $sql;
        };
        $code = '';
        add_filter( 'query', $filter );
        try {
            $this->run_restore();
        } catch ( BackupException $error ) {
            $code = $error->getErrorCode();
        } finally {
            remove_filter( 'query', $filter );
        }
        self::assertSame( 'RESTORE_DUMP_SYNTAX', $code );
        self::assertSame( [], $writes );
        self::assertSame( 1, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = 1', [ $db->table( 'cpms_clinics' ) ] ) );
        self::assertSame( 0, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE user_login = %s', [ $db->wpdb()->users, $this->login ] ) );
        self::assertFileDoesNotExist( $this->file );
        self::assertSame( $before, (int) $db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE action = %s', [ $db->table( 'cpms_audit_logs' ), 'RESTORE_APPLIED' ] ) );
    }

    private function add_unsafe_marker(): void {
        $this->rewrite_dump( static fn ( string $sql ): string => $sql . "\n-- ---- table: unsafe-prefix_cpms_patients ----\n" );
    }
}
