<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use PHPUnit\Framework\TestCase;

/**
 * T1 — قطعیت تصمیم حالت حذف (D1، خالص و بدون I/O).
 *
 * ترتیب: armed منقضی‌نشده → تنظیم ماندگار → keep. تنها رشتهٔ دقیق `full` حالت
 * کامل است. زمان‌های وابسته صریح‌اند و هیچ sleep واقعی وجود ندارد.
 */
final class UninstallDeleteModeResolverTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testMissingGarbageLegacyAndNonExactStringsResolveToKeep(): void
    {
        $cases = [
            'both null'          => [null, null],
            'garbage armed'      => ['yes', 'nope'],
            'uppercase FULL'     => [null, 'FULL'],
            'leading space'      => [null, ' full'],
            'trailing space'     => [null, 'full '],
            'legacy flag on'     => [null, '1'],
            'empty string'       => [null, ''],
        ];

        foreach ($cases as $label => [$armed, $setting]) {
            self::assertSame(
                DeleteModeResolver::MODE_KEEP,
                DeleteModeResolver::resolve($armed, $setting, self::NOW, false),
                'case "' . $label . '" with armed=' . var_export($armed, true)
                . ' setting=' . var_export($setting, true) . ' must resolve to keep'
            );
        }
    }

    public function testExactFullStringResolvesToFull(): void
    {
        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            DeleteModeResolver::resolve(null, 'full', self::NOW, false),
            'the exact string "full" must resolve to full'
        );
    }

    public function testUnexpiredArmedValueBeatsPersistedSetting(): void
    {
        $armed = ['mode' => 'full', 'expires_at' => self::NOW + 60, 'user_id' => 4];

        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            DeleteModeResolver::resolve($armed, 'keep', self::NOW, false),
            'an unexpired armed full must beat a persisted keep'
        );

        $armedKeep = ['mode' => 'keep', 'expires_at' => self::NOW + 60, 'user_id' => 4];

        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            DeleteModeResolver::resolve($armedKeep, 'full', self::NOW, false),
            'an unexpired armed keep must beat a persisted full'
        );
    }

    public function testArmedValueWithExpiresAtEqualToNowIsIgnored(): void
    {
        $expired = ['mode' => 'full', 'expires_at' => self::NOW, 'user_id' => 4];

        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            DeleteModeResolver::resolve($expired, 'keep', self::NOW, false),
            'expires_at equal to now (actual value ' . self::NOW . ') must be ignored'
        );

        $lastValid = ['mode' => 'full', 'expires_at' => self::NOW + 1, 'user_id' => 4];

        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            DeleteModeResolver::resolve($lastValid, 'keep', self::NOW, false),
            'expires_at = now + 1 (actual value ' . (self::NOW + 1) . ') must still win'
        );
    }

    public function testArmedValueWithUnknownModeOrMissingFieldsIsIgnored(): void
    {
        $cases = [
            'unknown mode'   => ['mode' => 'FULL', 'expires_at' => self::NOW + 60, 'user_id' => 1],
            'missing expiry' => ['mode' => 'full', 'user_id' => 1],
            'non numeric'    => ['mode' => 'full', 'expires_at' => 'soon', 'user_id' => 1],
            'string payload' => 'full',
        ];

        foreach ($cases as $label => $armed) {
            self::assertSame(
                DeleteModeResolver::MODE_KEEP,
                DeleteModeResolver::resolve($armed, 'keep', self::NOW, false),
                'armed payload "' . $label . '" (' . var_export($armed, true) . ') must be ignored'
            );
        }
    }

    public function testMultisiteAlwaysResolvesToKeep(): void
    {
        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            DeleteModeResolver::resolve(null, 'full', self::NOW, true),
            'multisite with persisted full must resolve to keep'
        );

        $armed = ['mode' => 'full', 'expires_at' => self::NOW + 60, 'user_id' => 4];

        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            DeleteModeResolver::resolve($armed, 'full', self::NOW, true),
            'multisite with an armed full must resolve to keep'
        );
    }

    public function testArmValueCarriesFifteenMinuteExpiry(): void
    {
        $value = DeleteModeResolver::armValue('full', 9, self::NOW);

        self::assertSame('full', $value['mode'], 'armed mode');
        self::assertSame(self::NOW + 900, $value['expires_at'], 'armed expiry must be now + 900');
        self::assertSame(9, $value['user_id'], 'armed user id');
        self::assertSame(900, DeleteModeResolver::ARMED_TTL_SECONDS, 'the armed lifetime constant');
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
            DeleteModeResolver::normalizeSetting(DeleteModeResolver::LEGACY_WIPE_OPTION),
            'the legacy option name must not normalize to full'
        );
    }
}
