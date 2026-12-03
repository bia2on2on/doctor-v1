<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * T12 — نگهبانِ ورودیِ `uninstall.php`.
 *
 * این تست **فایل را اجرا نمی‌کند**: `defined( 'WP_UNINSTALL_PLUGIN' ) || exit;`
 * هر فرآیندِ PHPUnit را خاتمه می‌دهد، پس بارگذاریِ امن ممکن نیست. آنچه این‌جا
 * سنجیده می‌شود یک ادعای متنی/ساختاری روی خودِ فایل است (منبع: خواندن فایل)،
 * نه اجرای آن. ادعای رفتاری («بدون ثابت هیچ کاری نمی‌کند») فقط با خواندن کد
 * تأیید شده است و در گزارش هم همین‌طور علامت‌گذاری می‌شود.
 */
final class UninstallEntryGuardTest extends TestCase
{
    private function source(): string
    {
        $path = __DIR__ . '/../../uninstall.php';
        self::assertFileExists($path, 'uninstall.php must exist at ' . $path);

        return (string) file_get_contents($path);
    }

    public function testGuardPrecedesEveryRequireAndThereIsNoBootstrap(): void
    {
        $source = $this->source();

        $guard_pos = strpos($source, "defined( 'WP_UNINSTALL_PLUGIN' ) || exit;");
        self::assertNotFalse($guard_pos, 'the WP_UNINSTALL_PLUGIN guard statement must be present');

        $first_require = strpos($source, 'require_once');
        self::assertNotFalse($first_require, 'the file must load its classes with require_once');
        self::assertLessThan(
            $first_require,
            $guard_pos,
            'the guard (offset ' . $guard_pos . ') must precede the first require (offset ' . $first_require . ')'
        );

        self::assertStringNotContainsString(
            'Bootstrap\\App',
            $source,
            'uninstall.php must not depend on the plugin bootstrap'
        );
        self::assertStringNotContainsString(
            'vendor/autoload.php',
            $source,
            'uninstall.php must not depend on the composer autoloader'
        );
    }

    public function testUninstallerClassesAreRequiredExplicitly(): void
    {
        $source = $this->source();

        foreach ([
            'Application/Uninstall/DeleteModeResolver.php',
            'Application/Uninstall/DeleteModeStore.php',
            'Application/Uninstall/DeleteTargets.php',
            'Application/Uninstall/DeletePathGuard.php',
            'Application/Uninstall/UninstallExecutor.php',
            'Auth/RolesAndCapabilities.php',
        ] as $relative) {
            self::assertStringContainsString(
                $relative,
                $source,
                'uninstall.php must require ' . $relative . ' explicitly'
            );
        }
    }

    public function testLegacyWipeFlagIsNoLongerConsultedForDeletion(): void
    {
        $source = $this->source();

        self::assertSame(
            0,
            preg_match('/get_option\(\s*[\'"]cpms_wipe_on_uninstall/', $source),
            'uninstall.php must not read the legacy wipe flag as a deletion switch'
        );
        self::assertSame(
            0,
            preg_match('/update_option\(\s*[\'"]cpms_wipe_on_uninstall/', $source),
            'uninstall.php must not write the legacy wipe flag'
        );
        self::assertStringContainsString(
            'DeleteModeStore',
            $source,
            'the mode must come from the two-mode store'
        );
    }
}
