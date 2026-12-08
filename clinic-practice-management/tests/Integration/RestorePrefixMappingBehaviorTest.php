<?php

declare( strict_types=1 );

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\RestorePrefixMap;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;

require_once __DIR__ . '/RestorePrefixMappingFixture.php';

final class RestorePrefixMappingBehaviorTest extends RestorePrefixMappingFixture {
    /**
     * Reached guard: identifier map used for the prepared restore and user creation.
     * Fails without: the loader target-name check rejects the source tables.
     */
    public function test_different_prefix_loads_rows_and_user(): void {
        $source = $this->change_source_prefix();
        self::assertNotSame( App::db()->dbPrefix(), $source );
        $this->run_restore();
        $db = App::db();
        $id = (int) $db->fetchValue( 'SELECT ID FROM %i WHERE user_login = %s', [ $db->wpdb()->users, $this->login ] );
        self::assertGreaterThan( 0, $id );
        self::assertSame( $id, (int) $db->fetchValue( 'SELECT recipient_wp_user_id FROM %i WHERE template = %s', [ $db->table( 'cpms_notifications' ), 'restore.test' ] ) );
        self::assertNotEmpty( get_user_meta( $id, $db->dbPrefix() . 'capabilities', true ) );
    }

    /**
     * Reached guard: identity prefix map.
     * Fails without: a changed equal-prefix load path loses the clinic row.
     */
    public function test_equal_prefix_loads(): void {
        $this->run_restore();
        self::assertSame( 1, (int) App::db()->fetchValue( 'SELECT COUNT(*) FROM %i WHERE id = %d', [ App::db()->table( 'cpms_clinics' ), 8 ] ) );
        self::assertSame( 'source file', file_get_contents( $this->file ) );
    }

    /**
     * Reached guard: unique common source-prefix intersection.
     * Fails without: RestorePrefixMap::resolve accepts incompatible table names.
     */
    public function test_mixed_prefix_refuses(): void {
        $table = App::db()->table( 'cpms_patients' );
        $this->rewrite_dump( static fn ( string $sql ): string => str_replace( '-- ---- table: ' . $table . ' ----', '-- ---- table: other_' . $table . ' ----', $sql ) );
        $this->expectExceptionCodeForRestore( 'RESTORE_PREFIX_UNDETERMINED' );
    }

    /**
     * Reached guard: known suffix membership.
     * Fails without: RestorePrefixMap::resolve accepts an unknown dump table.
     */
    public function test_unknown_table_refuses(): void {
        $this->rewrite_dump( static fn ( string $sql ): string => $sql . "\n-- ---- table: unknown_cpms_not_registered ----\n" );
        $this->expectExceptionCodeForRestore( 'RESTORE_PREFIX_UNDETERMINED' );
    }

    /**
     * Reached guard: row values pass independently from parsed table identifiers.
     * Fails without: naive text replace changes the value.
     */
    public function test_source_prefix_in_value_is_preserved(): void {
        $source = $this->change_source_prefix();
        $value = 'value_' . $source . 'cpms_';
        $this->rewrite_dump( static fn ( string $sql ): string => str_replace( "'source-org'", "'" . $value . "'", $sql ) );
        $this->run_restore();
        self::assertSame( $value, (string) App::db()->fetchValue( 'SELECT slug FROM %i WHERE id = %d', [ App::db()->table( 'cpms_organizations' ), 8 ] ) );
    }

    /**
     * Reached guard: target identifier length check in RestorePrefixMap::resolve.
     * Fails without: an overlong target table is accepted.
     */
    public function test_overlong_target_identifier_refuses(): void {
        $db = App::db();
        $wpdb = $db->wpdb();
        $original = $wpdb->prefix;
        $wpdb->prefix = str_repeat( 'p', 60 );
        $code = '';
        try {
            ( new RestorePrefixMap( $db ) )->resolve( [ 'source_cpms_patients' ] );
        } catch ( BackupException $error ) {
            $code = $error->getErrorCode();
        } finally {
            $wpdb->prefix = $original;
        }
        self::assertSame( 'RESTORE_PREFIX_IDENTIFIER_TOO_LONG', $code );
    }

    /**
     * Reached guard: case-folded collision check in RestorePrefixMap::resolve.
     * Fails without: a different target table name is accepted.
     */
    public function test_collision_refuses(): void {
        $db = App::db();
        $wpdb = $db->wpdb();
        $original = $wpdb->prefix;
        self::assertNotSame( strtoupper( $original ), $original );
        $wpdb->prefix = strtoupper( $original );
        $code = '';
        try {
            ( new RestorePrefixMap( $db ) )->resolve( [ 'source_cpms_patients' ] );
        } catch ( BackupException $error ) {
            $code = $error->getErrorCode();
        } finally {
            $wpdb->prefix = $original;
        }
        self::assertSame( 'RESTORE_PREFIX_COLLISION', $code );
    }

    /**
     * Reached guard: RESTORE_APPLIED audit metadata.
     * Fails without: source_prefix and target_prefix are absent.
     */
    public function test_audit_records_prefixes(): void {
        $source = $this->change_source_prefix();
        $this->run_restore();
        $db = App::db();
        $json = (string) $db->fetchValue( 'SELECT meta_json FROM %i WHERE action = %s ORDER BY id DESC LIMIT 1', [ $db->table( 'cpms_audit_logs' ), 'RESTORE_APPLIED' ] );
        $meta = json_decode( $json, true );
        self::assertIsArray( $meta );
        self::assertSame( $source, $meta['source_prefix'] );
        self::assertSame( $db->dbPrefix(), $meta['target_prefix'] );
    }

    private function expectExceptionCodeForRestore( string $expected ): void {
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
        self::assertSame( $expected, $code );
        self::assertSame( [], $writes );
    }
}
