<?php

declare( strict_types=1 );

namespace ClinicCore\Application\Backup;

use ClinicCore\Application\Uninstall\DeleteTargets;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Db\CpmsDb;

/** Validates dump table identifiers and maps them to the live installation. */
final class RestorePrefixMap {
    public function __construct( private readonly CpmsDb $db ) {
    }

    /**
     * @param list<string> $tables Dump table identifiers.
     * @return array{source: string, target: string, tables: array<string, string>}
     */
    public function resolve( array $tables ): array {
        $target = $this->db->dbPrefix();
        if ( 1 !== preg_match( '/\A[A-Za-z0-9_]*\z/', $target ) || [] === $tables ) {
            throw BackupException::of( 'RESTORE_PREFIX_UNDETERMINED', 'The table prefix is invalid or unavailable.' );
        }
        $possible = null;
        foreach ( $tables as $table ) {
            $candidates = [];
            foreach ( DeleteTargets::KNOWN_TABLE_SUFFIXES as $suffix ) {
                if ( str_ends_with( $table, $suffix ) ) {
                    $candidate = substr( $table, 0, -strlen( $suffix ) );
                    if ( 1 === preg_match( '/\A[A-Za-z0-9_]*\z/', $candidate ) ) {
                        $candidates[] = $candidate;
                    }
                }
            }
            $possible = null === $possible ? $candidates : array_values( array_intersect( $possible, $candidates ) );
        }
        if ( null === $possible || 1 !== count( $possible ) ) {
            throw BackupException::of( 'RESTORE_PREFIX_UNDETERMINED', 'The dump has no unique source prefix.' );
        }
        $source = $possible[0];
        $mapped = [];
        $names  = [];
        foreach ( $tables as $table ) {
            $name = $target . substr( $table, strlen( $source ) );
            if ( strlen( $name ) > 64 ) {
                throw BackupException::of( 'RESTORE_PREFIX_IDENTIFIER_TOO_LONG', 'A mapped table identifier exceeds the server limit.' );
            }
            $folded = strtolower( $name );
            if ( isset( $names[ $folded ] ) && $names[ $folded ] !== $name ) {
                throw BackupException::of( 'RESTORE_PREFIX_COLLISION', 'Mapped table identifiers collide.' );
            }
            $names[ $folded ] = $name;
            $mapped[ $table ] = $name;
        }
        $existing = $this->db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
        );
        foreach ( $existing as $row ) {
            $name = (string) $row['table_name'];
            $key  = strtolower( $name );
            if ( isset( $names[ $key ] ) && $names[ $key ] !== $name ) {
                throw BackupException::of( 'RESTORE_PREFIX_COLLISION', 'A mapped identifier collides with a target table.' );
            }
        }

        return [ 'source' => $source, 'target' => $target, 'tables' => $mapped ];
    }
}
