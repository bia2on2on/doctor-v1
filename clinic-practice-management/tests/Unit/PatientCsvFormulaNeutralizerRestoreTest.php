<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Patients\PatientCsvFormulaNeutralizer;
use ClinicCore\Application\Patients\PatientCsvParser;
use PHPUnit\Framework\TestCase;

/** The importer side of the export neutraliser: one apostrophe, one case. */
final class PatientCsvFormulaNeutralizerRestoreTest extends TestCase
{
    public function testExporterApostropheIsRemovedForNeutralisedPrefixes(): void
    {
        self::assertSame('=1+1', PatientCsvFormulaNeutralizer::restore("'=1+1"));
        self::assertSame('=SUM(A1)', PatientCsvFormulaNeutralizer::restore("'=SUM(A1)"));
        self::assertSame('@x', PatientCsvFormulaNeutralizer::restore("'@x"));
        self::assertSame('+SUM(1)', PatientCsvFormulaNeutralizer::restore("'+SUM(1)"));
        self::assertSame('-5x', PatientCsvFormulaNeutralizer::restore("'-5x"));
        self::assertSame("\ttext", PatientCsvFormulaNeutralizer::restore("'\ttext"));
        self::assertSame("\rtext", PatientCsvFormulaNeutralizer::restore("'\rtext"));
    }

    public function testOnlyTheExporterApostropheIsRemoved(): void
    {
        // Two apostrophes: the exporter wrote one, the user typed the other. The
        // second one is user text, so the value is not the exporter's own output.
        self::assertSame("''=1+1", PatientCsvFormulaNeutralizer::restore("''=1+1"));
        self::assertSame("'''=1+1", PatientCsvFormulaNeutralizer::restore("'''=1+1"));
    }

    public function testOtherLeadingApostrophesAreLeftUntouched(): void
    {
        self::assertSame("'علی", PatientCsvFormulaNeutralizer::restore("'علی"));
        self::assertSame("'abc", PatientCsvFormulaNeutralizer::restore("'abc"));
        self::assertSame("'", PatientCsvFormulaNeutralizer::restore("'"), 'a lone apostrophe is preserved');
        self::assertSame("'5", PatientCsvFormulaNeutralizer::restore("'5"));
        self::assertSame('', PatientCsvFormulaNeutralizer::restore(''));
    }

    public function testPureIntegerExceptionIsMirrored(): void
    {
        // neutralize() leaves a pure integer alone, so its apostrophe is user text.
        self::assertSame('+989120000000', PatientCsvFormulaNeutralizer::neutralize('+989120000000'));
        self::assertSame("'+989120000000", PatientCsvFormulaNeutralizer::restore("'+989120000000"));
        self::assertSame("'-5", PatientCsvFormulaNeutralizer::restore("'-5"));
    }

    public function testExporterOutputRoundTripsThroughTheParser(): void
    {
        $original = [
            'first_name'  => '=1+1',
            'last_name'   => '@cmd',
            'national_id' => '0012345679',
            'mobile'      => '09120000001',
        ];

        $header = 'first_name,last_name,national_id,mobile';
        $cells  = [];
        foreach ($original as $value) {
            $cells[] = PatientCsvFormulaNeutralizer::neutralize($value);
        }
        // The exporter writes these cells with fputcsv(..., ',', '"', ''); none of
        // them carries a delimiter or quote, so the recorded line is written as-is.
        $csv    = $header . "\n" . implode(',', $cells) . "\n";
        $parsed = (new PatientCsvParser())->parse($csv);

        self::assertCount(1, $parsed['rows']);
        foreach ($original as $field => $value) {
            self::assertSame($value, $parsed['rows'][0][$field], 'round trip keeps the exported value: ' . $field);
        }
    }
}
