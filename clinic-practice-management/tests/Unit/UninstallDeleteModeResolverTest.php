<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use PHPUnit\Framework\TestCase;

/**
 * T1 — قطعیت تصمیم حالت حذف (D1، خالص و بدون I/O).
 *
 * ترتیب: تنظیم ماندگار (`cpms_delete_mode`) → keep. تنها رشتهٔ دقیق `full` حالت
 * کامل است. لایهٔ armed حذف شده (انتخاب حالت فقط در صفحهٔ تنظیمات) پس هیچ ورودی
 * وابسته به زمان در این تست نیست و هیچ sleep واقعی وجود ندارد.
 */
final class UninstallDeleteModeResolverTest extends TestCase
{
    public function testMissingGarbageLegacyAndNonExactStringsResolveToKeep(): void
    {
        $cases = [
            'null setting'   => [null],
            'garbage'        => ['nope'],
            'uppercase FULL' => ['FULL'],
            'leading space'  => [' full'],
            'trailing space' => ['full '],
            'legacy flag on' => ['1'],
            'empty string'   => [''],
        ];

        foreach ($cases as $label => [$setting]) {
            self::assertSame(
                DeleteModeResolver::MODE_KEEP,
                DeleteModeResolver::resolve($setting, false),
                'case "' . $label . '" with setting=' . var_export($setting, true) . ' must resolve to keep'
            );
        }
    }

    public function testExactFullStringResolvesToFull(): void
    {
        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            DeleteModeResolver::resolve('full', false),
            'the exact string "full" must resolve to full'
        );
    }

    public function testMultisiteResolvesToKeep(): void
    {
        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            DeleteModeResolver::resolve('full', true),
            'multisite with persisted full must resolve to keep'
        );
    }

    public function testLegacyWipeOptionConstantIsNotAMode(): void
    {
        self::assertSame(
            'cpms_wipe_on_uninstall',
            DeleteModeResolver::LEGACY_WIPE_OPTION,
            'the legacy option name is kept for documentation only'
        );
        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            DeleteModeResolver::normalize_setting(DeleteModeResolver::LEGACY_WIPE_OPTION),
            'the legacy option name must not normalize to full'
        );
    }
}
