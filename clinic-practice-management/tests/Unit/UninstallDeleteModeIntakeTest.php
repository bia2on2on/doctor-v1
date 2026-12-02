<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use ClinicCore\Application\Uninstall\DeleteModeIntake;
use PHPUnit\Framework\TestCase;

/**
 * T11 (بخش تصمیم) — همان تابعی که `UninstallModeAdmin::save()` و
 * `UninstallModeAdmin::arm()` صدا می‌زنند: Nonce، دروازهٔ cpms_config، دروازهٔ
 * delete_plugins برای حالت کامل، و تطبیق سمتِ سرورِ کلمهٔ تأیید.
 *
 * این تست فقط لایهٔ تصمیم را می‌سنجد؛ اتصال به هندلرها (ثبت اکشن‌ها و
 * wp_verify_nonce/check_ajax_referer) در
 * `tests/Integration/UninstallModeAdminWiringTest.php` و با خواندن کد سنجیده
 * می‌شود.
 */
final class UninstallDeleteModeIntakeTest extends TestCase
{
    public function testMissingOrFailedNonceIsDenied(): void
    {
        $result = DeleteModeIntake::decide('keep', '', false, true, true);

        self::assertFalse($result['ok'], 'a failed nonce must be denied');
        self::assertSame(DeleteModeIntake::ERROR_NONCE, $result['error'], 'error code');
    }

    public function testInstallationCapabilityIsRequiredForBothModes(): void
    {
        foreach (['keep', 'full'] as $mode) {
            $result = DeleteModeIntake::decide($mode, DeleteModeIntake::CONFIRM_WORD, true, false, true);

            self::assertFalse($result['ok'], 'mode ' . $mode . ' without cpms_config must be denied');
            self::assertSame(DeleteModeIntake::ERROR_CAPABILITY, $result['error'], 'error code for ' . $mode);
        }
    }

    public function testUnknownRequestedModeIsRejected(): void
    {
        foreach (['FULL', ' full', 'delete', ''] as $requested) {
            $result = DeleteModeIntake::decide($requested, DeleteModeIntake::CONFIRM_WORD, true, true, true);

            self::assertFalse(
                $result['ok'],
                'requested mode ' . var_export($requested, true) . ' must be rejected'
            );
            self::assertSame(DeleteModeIntake::ERROR_MODE, $result['error'], 'error code');
        }
    }

    public function testFullWithoutDeletePluginsCapabilityIsDenied(): void
    {
        $result = DeleteModeIntake::decide('full', DeleteModeIntake::CONFIRM_WORD, true, true, false);

        self::assertFalse($result['ok'], 'full without delete_plugins must be denied');
        self::assertSame(DeleteModeIntake::ERROR_CAPABILITY, $result['error'], 'error code');
    }

    public function testFullWithWrongOrMissingWordIsDenied(): void
    {
        foreach (['', 'حذف', 'کامل', 'remove everything', DeleteModeIntake::CONFIRM_WORD . 'x'] as $word) {
            $result = DeleteModeIntake::decide('full', $word, true, true, true);

            self::assertFalse(
                $result['ok'],
                'full with word ' . var_export($word, true) . ' must be denied'
            );
            self::assertSame(DeleteModeIntake::ERROR_WORD, $result['error'], 'error code');
        }
    }

    public function testFullWithExactWordIsAccepted(): void
    {
        $result = DeleteModeIntake::decide('full', DeleteModeIntake::CONFIRM_WORD, true, true, true);

        self::assertTrue($result['ok'], 'full with the exact word must be accepted, got ' . $result['error']);
        self::assertSame('full', $result['mode'], 'accepted mode');
    }

    public function testSurroundingWhitespaceInTheWordIsTolerated(): void
    {
        $result = DeleteModeIntake::decide('full', '  ' . DeleteModeIntake::CONFIRM_WORD . '  ', true, true, true);

        self::assertTrue($result['ok'], 'the server-side comparison trims the typed word');
        self::assertSame('full', $result['mode'], 'accepted mode');
    }

    public function testKeepNeedsOnlyNonceAndInstallationCapability(): void
    {
        $result = DeleteModeIntake::decide('keep', '', true, true, false);

        self::assertTrue($result['ok'], 'keep without delete_plugins must be accepted, got ' . $result['error']);
        self::assertSame('keep', $result['mode'], 'accepted mode');
    }

    public function testConfirmWordConstant(): void
    {
        self::assertSame('حذف کامل', DeleteModeIntake::CONFIRM_WORD, 'the typed confirmation word');
        self::assertTrue(DeleteModeIntake::word_matches(DeleteModeIntake::CONFIRM_WORD), 'word matches itself');
        self::assertFalse(DeleteModeIntake::word_matches(''), 'the empty string is not the word');
    }
}
