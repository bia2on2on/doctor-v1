<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * UNINSTALL-GAPS-1 — سنجهٔ ساختاریِ گاردِ چندسایتی در منبعِ صفحهٔ تنظیمات.
 *
 * الگو: همان UninstallEntryGuardTest/UninstallStepGuardsTest — خواندنِ فایلِ
 * منبع و سنجشِ متن، نه اجرا.
 *
 * چرا رفتاری نیست: is_multisite() در وردپرس 7.1.3 فقط ثابت‌ها را می‌خواند
 * (wordpress-develop برگ 7.1.3، src/wp-includes/load.php:1448-1458 —
 * MULTISITE / SUBDOMAIN_INSTALL / VHOST / SUNRISE) و هیچ فیلتر یا سراسریِ
 * زمانِ اجرا ندارد؛ define() کردن MULTISITE در میانِ مجموعهٔ تست به
 * تست‌های بعدیِ همان فرآیند نشت می‌کند (حالتِ مؤثرِ همهٔ اجراهای حذف به
 * keep برمی‌گشت). پس نمایشِ اعلان در چندسایتی واقعی «code reading, not
 * asserted by a test» است و این تست فقط وجودِ گارد و متنِ اعلان را در
 * منبع می‌سنجد.
 */
final class UninstallModeAdminMultisiteSourceTest extends TestCase
{
    private function source(): string
    {
        $path = __DIR__ . '/../../src/Admin/UninstallModeAdmin.php';
        self::assertFileExists($path, 'settings admin source must exist at ' . $path);

        return (string) file_get_contents($path);
    }

    public function testMultisiteGuardAndNoticeTextExistInSettingsSource(): void
    {
        $source = $this->source();

        self::assertStringContainsString(
            'is_multisite()',
            $source,
            'the settings render must consult is_multisite(); containment actual: ' . var_export(str_contains($source, 'is_multisite()'), true)
        );
        self::assertStringContainsString(
            'این سایت چندسایتی است؛ در چندسایتی «حذف کامل» اجرا نمی‌شود و حذف موقت اعمال می‌شود.',
            $source,
            'the multisite notice text must exist verbatim in the source'
        );
        self::assertStringNotContainsString(
            'همه‌چیزِ ساختهٔ افزونه پاک می‌شود',
            $source,
            'the over-claim must be gone from the source; containment actual: ' . var_export(str_contains($source, 'همه‌چیزِ ساختهٔ افزونه پاک می‌شود'), true)
        );
    }
}
