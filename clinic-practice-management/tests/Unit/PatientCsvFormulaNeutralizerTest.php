<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Patients\PatientCsvFormulaNeutralizer;
use PHPUnit\Framework\TestCase;

final class PatientCsvFormulaNeutralizerTest extends TestCase
{
    public function testSpreadsheetFormulaPrefixesAreNeutralized(): void
    {
        self::assertSame( 'Normal text', PatientCsvFormulaNeutralizer::neutralize( 'Normal text' ) );
        self::assertSame( "'=SUM(1)", PatientCsvFormulaNeutralizer::neutralize( '=SUM(1)' ) );
        self::assertSame( "'@x", PatientCsvFormulaNeutralizer::neutralize( '@x' ) );
        self::assertSame( "'+SUM(1)", PatientCsvFormulaNeutralizer::neutralize( '+SUM(1)' ) );
        self::assertSame( "'-5x", PatientCsvFormulaNeutralizer::neutralize( '-5x' ) );
        self::assertSame( '+989120000000', PatientCsvFormulaNeutralizer::neutralize( '+989120000000' ) );
        self::assertSame( '-5', PatientCsvFormulaNeutralizer::neutralize( '-5' ) );
        self::assertSame( "'\ttext", PatientCsvFormulaNeutralizer::neutralize( "\ttext" ) );
        self::assertSame( "'\rtext", PatientCsvFormulaNeutralizer::neutralize( "\rtext" ) );
        self::assertSame( 'نام فارسی', PatientCsvFormulaNeutralizer::neutralize( 'نام فارسی' ) );
        self::assertSame( '', PatientCsvFormulaNeutralizer::neutralize( '' ) );
    }
}
