<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Patients\PatientCsvImportService;
use ClinicCore\Application\Patients\PatientCsvParser;
use ClinicCore\Application\Patients\PatientCsvRowNormalizer;
use ClinicCore\Domain\Validators\MobileValidator;
use ClinicCore\Domain\Validators\NationalIdValidator;
use PHPUnit\Framework\TestCase;

final class PatientCsvRowNormalizerTest extends TestCase
{
    public function testPersianDigitsPhoneSeparatorsAndShortNationalIdNormalize(): void
    {
        $normalized = PatientCsvRowNormalizer::normalize([
            'first_name' => ' آوا ',
            'last_name' => ' نمونه ',
            'national_id' => '۰۰۰۰۰۱۴۰',
            'mobile' => '۹۱۲ ۱۲۳-۴۵۶۷',
        ]);

        self::assertSame('0000000140', $normalized['fields']['national_id']);
        self::assertSame('09121234567', $normalized['fields']['mobile']);
        self::assertTrue($normalized['corrected']);
        self::assertSame([], $normalized['reasons']);

        $nineDigits = PatientCsvRowNormalizer::normalize([
            'first_name' => 'مانی',
            'last_name' => 'ساختگی',
            'national_id' => '000000061',
            'mobile' => '09120000013',
        ]);
        self::assertSame('0000000061', $nineDigits['fields']['national_id']);
        self::assertTrue($nineDigits['corrected']);
        self::assertSame([], $nineDigits['reasons']);
    }

    public function testArabicIndicDigitsUseExistingValidators(): void
    {
        $normalized = PatientCsvRowNormalizer::normalize([
            'first_name' => 'رها',
            'last_name' => 'آزمایشی',
            'national_id' => '0000000061',
            'mobile' => '٠٩١٢٣٤٥٦٧٨٩',
        ]);

        self::assertSame('09123456789', $normalized['fields']['mobile']);
        self::assertTrue(NationalIdValidator::isValid($normalized['fields']['national_id']));
        self::assertTrue(MobileValidator::isValid($normalized['fields']['mobile']));
    }

    public function testChecksumAndMissingMobileAreReported(): void
    {
        $normalized = PatientCsvRowNormalizer::normalize([
            'first_name' => 'مانی',
            'last_name' => 'ساختگی',
            'national_id' => '0000000141',
            'mobile' => '',
        ]);

        self::assertContains('کد ملی معتبر نیست.', $normalized['reasons']);
        self::assertContains('شماره تماس الزامی است.', $normalized['reasons']);
        self::assertSame('', $normalized['fields']['national_id']);
    }

    public function testSampleFileHasThreeFakeRowsAcceptedByRealValidators(): void
    {
        $sample = PatientCsvImportService::sample_csv();
        self::assertStringStartsWith("\xEF\xBB\xBF", $sample);
        self::assertStringNotContainsString('=', $sample);
        $parsed = (new PatientCsvParser())->parse($sample);

        self::assertSame(3, $parsed['data_rows']);
        foreach ($parsed['rows'] as $row) {
            self::assertTrue(NationalIdValidator::isValid($row['national_id']));
            self::assertTrue(MobileValidator::isValid($row['mobile']));
        }
    }
}
