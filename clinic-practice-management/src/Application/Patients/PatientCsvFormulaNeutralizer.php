<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

/** Pure CSV cell neutralizer for spreadsheet formula prefixes. */
final class PatientCsvFormulaNeutralizer {
    /**
     * Leading characters the exporter neutralises with one apostrophe.
     * The importer reads this same constant, so the two directions stay in step.
     */
    public const UNSAFE_PREFIXES = "=@\t\r+-";

    /** Return a spreadsheet-safe CSV cell value. */
    public static function neutralize( string $value ): string {
        if ( $value === '' || preg_match( '/^[+-]?[0-9]+$/D', $value ) === 1 ) {
            return $value;
        }

        if ( str_contains( self::UNSAFE_PREFIXES, $value[0] ) ) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Undo exactly ONE exporter apostrophe: only when the cell after it starts
     * with a character this class neutralises, and the cell is not a pure
     * integer (which neutralize() left alone, so an apostrophe there is
     * the user's own text). A leading apostrophe of another shape is preserved.
     */
    public static function restore( string $value ): string {
        if ( $value === '' || $value[0] !== "'" || strlen( $value ) < 2 ) {
            return $value;
        }

        $rest = substr( $value, 1 );
        if ( $rest === '' || ! str_contains( self::UNSAFE_PREFIXES, $rest[0] ) ) {
            return $value;
        }
        if ( preg_match( '/^[+-]?[0-9]+$/D', $rest ) === 1 ) {
            return $value;
        }

        return $rest;
    }
}
