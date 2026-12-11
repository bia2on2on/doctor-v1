<?php

declare(strict_types=1);

namespace ClinicCore\Application\Patients;

/** Pure CSV cell neutralizer for spreadsheet formula prefixes. */
final class PatientCsvFormulaNeutralizer
{
    /** Return a spreadsheet-safe CSV cell value. */
    public static function neutralize( string $value ): string
    {
        if ( $value === '' || preg_match( '/^[+-]?[0-9]+$/D', $value ) === 1 ) {
            return $value;
        }

        if ( str_contains( "=@\t\r+-", $value[0] ) ) {
            return "'" . $value;
        }

        return $value;
    }
}
