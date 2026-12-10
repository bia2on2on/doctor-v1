<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Patients\PatientCsvParseException;
use ClinicCore\Application\Patients\PatientCsvParser;
use PHPUnit\Framework\TestCase;

final class PatientCsvParserTest extends TestCase
{
    public function testBomAndPersianHeadersParseAsUtf8(): void
    {
        $csv = "\xEF\xBB\xBFنام,نام خانوادگی,کد ملی,شماره تماس\r\n"
            . "آوا,نمونه,0000000140,09120000011\r\n";
        $parsed = (new PatientCsvParser())->parse($csv);

        self::assertSame(',', $parsed['delimiter']);
        self::assertSame('آوا', $parsed['rows'][0]['first_name']);
        self::assertSame('نمونه', $parsed['rows'][0]['last_name']);
        self::assertSame('0000000140', $parsed['rows'][0]['national_id']);
    }

    public function testSemicolonAliasesAndColumnOrder(): void
    {
        $csv = " mobile ;نام خانوادگی;کد ملی;نام\n09120000012;آزمایشی;0000000061;رها\n";
        $parsed = (new PatientCsvParser())->parse($csv);

        self::assertSame(';', $parsed['delimiter']);
        self::assertSame('رها', $parsed['rows'][0]['first_name']);
        self::assertSame('09120000012', $parsed['rows'][0]['mobile']);
    }

    public function testEnglishAliasesIgnoreCaseAndWhitespace(): void
    {
        $csv = " MOBILE , Last_Name , NATIONAL_ID , First_Name \n09120000013,ساختگی,0000000302,مانی\n";
        $parsed = (new PatientCsvParser())->parse($csv);

        self::assertSame('مانی', $parsed['rows'][0]['first_name']);
        self::assertSame('0000000302', $parsed['rows'][0]['national_id']);
    }

    public function testQuotedDelimiterAndNewlineStayInsideTheField(): void
    {
        $csv = "first_name,last_name,mobile\r\n\"نام,\r\nنمونه\",آزمایش,09120000014\r\n";
        $parsed = (new PatientCsvParser())->parse($csv);

        self::assertSame("نام,\nنمونه", $parsed['rows'][0]['first_name']);
        self::assertSame('', $parsed['rows'][0]['national_id']);
    }

    public function testCrLfLfAndCrRecordsParse(): void
    {
        $parser = new PatientCsvParser();
        foreach (["\r\n", "\n", "\r"] as $ending) {
            $contents = 'first_name,last_name,mobile' . $ending
                . 'نام,نمونه,09120000015' . $ending;
            $parsed = $parser->parse($contents);
            self::assertCount(1, $parsed['rows']);
            self::assertSame('نام', $parsed['rows'][0]['first_name']);
        }
    }

    public function testUnknownHeaderIsReportedAndNationalIdMayBeAbsent(): void
    {
        $csv = "first_name,last_name,mobile,extra\n"
            . "نام,نمونه,09120000016,ignored\n";
        $parsed = (new PatientCsvParser())->parse($csv);

        self::assertSame(['extra'], $parsed['ignored_headers']);
        self::assertSame('', $parsed['rows'][0]['national_id']);
    }

    public function testMissingRequiredHeaderIsRefused(): void
    {
        $this->assertErrorCode("first_name,national_id,mobile\nنام,0000000140,09120000017\n", 'header_required');
    }

    public function testBlankRecordsAreSkippedFromDataCount(): void
    {
        $parsed = (new PatientCsvParser())->parse("first_name,last_name,mobile\n\nنام,نمونه,09120000018\n\n");

        self::assertSame(1, $parsed['data_rows']);
        self::assertCount(1, $parsed['rows']);
        self::assertSame(3, $parsed['rows'][0]['row_number']);
    }

    public function testInvalidUtf8IsRefused(): void
    {
        $this->assertErrorCode("first_name,last_name,mobile\n\xFF,نمونه,09120000019\n", 'encoding');
    }

    public function testFiveHundredRowsPassAndFiveHundredOneRowsFail(): void
    {
        $header = "first_name,last_name,mobile\n";
        $record = "نام,نمونه,09120000020\n";
        $parsed = (new PatientCsvParser())->parse($header . str_repeat($record, 500));
        self::assertSame(500, $parsed['data_rows']);

        $this->assertErrorCode($header . str_repeat($record, 501), 'row_limit');
    }

    public function testByteLimitIsEnforced(): void
    {
        $contents = str_repeat('x', PatientCsvParser::MAX_BYTES + 1);
        $this->assertErrorCode($contents, 'file_size');
    }

    private function assertErrorCode(string $contents, string $expected): void
    {
        try {
            (new PatientCsvParser())->parse($contents);
            self::fail('CSV input should be refused.');
        } catch (PatientCsvParseException $exception) {
            self::assertSame($expected, $exception->error_code);
        }
    }
}
