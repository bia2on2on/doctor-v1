<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Domain\Sms\SmsMessageStatus;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * بایگانی پیامک (v1.1) — هر وضعیتِ ذخیره‌شدنی باید نام فارسی داشته باشد.
 *
 * این آزمون از خودِ کلاس می‌خواند (نه از فهرستِ دستی)، پس افزودنِ ثابتِ وضعیتِ
 * تازه بدونِ برچسب فارسی همین‌جا سرخ می‌شود.
 */
final class SmsMessageStatusLabelsTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function statusConstants(): array
    {
        $reflection = new ReflectionClass(SmsMessageStatus::class);
        $values     = [];
        foreach ($reflection->getConstants() as $value) {
            if (is_string($value)) {
                $values[] = $value;
            }
        }
        sort($values);

        return $values;
    }

    public function testEveryStatusConstantHasAPersianLabel(): void
    {
        $labels = SmsMessageStatus::status_labels();
        $statuses = $this->statusConstants();

        $this->assertCount(6, $statuses, 'فهرستِ ثابت‌های متنی وضعیت تغییر کرده است؛ برچسب تازه لازم است');

        foreach ($statuses as $status) {
            $this->assertArrayHasKey($status, $labels, "وضعیت {$status} برچسب فارسی ندارد");
            $this->assertNotSame('', trim($labels[$status]), "برچسب وضعیت {$status} خالی است");
        }
    }

    public function testLabelsContainNoStrayKeys(): void
    {
        $labels   = SmsMessageStatus::status_labels();
        $statuses = $this->statusConstants();

        foreach (array_keys($labels) as $key) {
            $this->assertContains($key, $statuses, "کلید {$key} هیچ ثابتِ وضعیتی نیست");
        }
    }

    public function testFilterableIsASubsetOfTheLabelledStatuses(): void
    {
        $labels = SmsMessageStatus::status_labels();
        $filterable = SmsMessageStatus::filterable();

        $this->assertSame(
            [SmsMessageStatus::QUEUED, SmsMessageStatus::SENDING, SmsMessageStatus::SENT, SmsMessageStatus::FAILED, SmsMessageStatus::RETRYING],
            $filterable
        );
        foreach ($filterable as $status) {
            $this->assertArrayHasKey($status, $labels, "وضعیت فیلترپذیر {$status} برچسب ندارد");
            $this->assertTrue(SmsMessageStatus::isValid($status), "وضعیت فیلترپذیر {$status} معتبر نیست");
        }
        $this->assertNotContains(SmsMessageStatus::DELIVERED, $filterable, 'DELIVERED در این نسخه نوشته نمی‌شود و نباید پیشنهاد شود');
    }
}
