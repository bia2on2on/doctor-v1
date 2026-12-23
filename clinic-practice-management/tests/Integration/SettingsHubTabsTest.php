<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\PublicShortcodeAdminPage;
use ClinicCore\Admin\SettingsAdmin;
use ClinicCore\Admin\SmsSettingsPage;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

/**
 * هابِ «تنظیمات» (cpms-settings) و برگه‌های آن.
 *
 * سه چیز سنجیده می‌شود: (۱) فقط برگه‌های مجازِ کاربر نمایش داده می‌شوند و
 * برگهٔ ناشناخته/غیرمجاز به اولین برگهٔ مجاز برمی‌گردد، (۲) بدنهٔ هر برگه همان
 * چیزی است که صفحهٔ مستقلِ قدیمی چاپ می‌کرد، (۳) صفحه‌های قدیمی cpms-sms و
 * cpms-shortcodes مستقل و بدون تغییر کار می‌کنند.
 */
final class SettingsHubTabsTest extends WP_UnitTestCase
{
    private function render(callable $callback, array $get = []): string
    {
        $previous = $_GET;
        $_GET     = $get;
        ob_start();
        try {
            $callback();
            return (string) ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        } finally {
            $_GET = $previous;
        }
    }

    public function testUnknownOrForbiddenTabFallsBackToTheFirstAllowedTab(): void
    {
        $manager = (int) self::factory()->user->create(['role' => RolesAndCapabilities::ROLE_MANAGER]);
        wp_set_current_user($manager);
        self::assertTrue((bool) current_user_can(RolesAndCapabilities::CONFIG));
        self::assertFalse((bool) current_user_can('manage_options'), 'مدیر مطب نباید manage_options داشته باشد');

        $html = $this->render(
            static function (): void {
                SettingsAdmin::render();
            },
            ['page' => 'cpms-settings', 'tab' => 'shortcodes']
        );

        self::assertStringContainsString('nav-tab-wrapper', $html, 'هاب باید نوارِ برگه داشته باشد');
        self::assertStringContainsString('tab=general', $html, 'برگهٔ عمومی همیشه مجاز است');
        self::assertStringNotContainsString('tab=shortcodes', $html, 'مدیر مطب برگهٔ کدهای کوتاه را نمی‌بیند');
        self::assertStringContainsString('nav-tab-active', $html, 'یک برگه باید فعال باشد');
        self::assertStringContainsString('اطلاعات و تنظیمات سطح نصب', $html, 'برگهٔ نامجاز باید به بدنهٔ «عمومی و لاگ» برگردد');
        self::assertStringNotContainsString('کد کوتاه را در محتوای برگه', $html, 'بدنهٔ کدهای کوتاه نباید رندر شود');
    }

    public function testAdministratorSeesAndCanOpenTheShortcodeTab(): void
    {
        wp_set_current_user((int) self::factory()->user->create(['role' => 'administrator']));

        $hub = $this->render(
            static function (): void {
                SettingsAdmin::render();
            },
            ['page' => 'cpms-settings', 'tab' => 'shortcodes']
        );
        self::assertStringContainsString('tab=shortcodes', $hub, 'مدیر وردپرس برگهٔ کدهای کوتاه را می‌بیند');
        self::assertStringContainsString('کد کوتاه را در محتوای برگه', $hub, 'بدنهٔ برگهٔ فعال باید رندر شود');

        $fallback = $this->render(
            static function (): void {
                SettingsAdmin::render();
            },
            ['page' => 'cpms-settings', 'tab' => 'no-such-tab']
        );
        self::assertStringContainsString('اطلاعات و تنظیمات سطح نصب', $fallback, 'برگهٔ ناشناخته به برگهٔ اول برمی‌گردد');
        self::assertStringNotContainsString('کد کوتاه را در محتوای برگه', $fallback);
    }

    public function testLegacySmsPageStillRendersStandalone(): void
    {
        $user = (int) self::factory()->user->create(['role' => RolesAndCapabilities::ROLE_MANAGER]);
        get_user_by('id', $user)->add_cap(RolesAndCapabilities::SMS_CONFIG);
        wp_set_current_user($user);
        self::assertTrue((bool) current_user_can(RolesAndCapabilities::SMS_CONFIG));

        $html = $this->render(
            static function (): void {
                SmsSettingsPage::render();
            },
            ['page' => 'cpms-sms']
        );

        self::assertStringContainsString('id="cpms-sms-wrap"', $html, 'صفحهٔ مستقل پیامک wrapper خودش را دارد');
        self::assertStringContainsString('<h1>تنظیمات پیامک</h1>', $html, 'سرفصل صفحهٔ مستقل حفظ می‌شود');
        // کاربرِ بدونِ درمانگاه مجاز، همان اعلانِ قبلی را می‌بیند (بدونِ انتخابگر).
        self::assertStringContainsString('data-cpms-clinic-scope="unavailable"', $html, 'شاخهٔ «درمانگاه مجاز ندارید» حفظ شده است');
    }

    public function testLegacyShortcodePageStillRendersStandalone(): void
    {
        wp_set_current_user((int) self::factory()->user->create(['role' => 'administrator']));

        $html = $this->render(
            static function (): void {
                PublicShortcodeAdminPage::render();
            },
            ['page' => 'cpms-shortcodes']
        );

        self::assertStringContainsString('<div class="wrap" dir="rtl">', $html, 'صفحهٔ مستقل wrapper خودش را دارد');
        self::assertStringContainsString('<h1>کدهای کوتاه و نمایش در سایت</h1>', $html, 'سرفصل صفحهٔ مستقل حفظ می‌شود');
        self::assertStringContainsString('این ابزار برگه‌ای به‌صورت خودکار ایجاد نمی‌کند', $html, 'بدنهٔ صفحهٔ مستقل رندر می‌شود');
        // خارج از هاب، مقصدِ فرم‌ها همان صفحهٔ قدیمی است (بدونِ تغییرِ رفتار).
        self::assertSame('cpms-shortcodes', SettingsAdmin::body_page_slug('cpms-shortcodes'));
        self::assertSame([], SettingsAdmin::body_extra_hidden('shortcodes'));
    }
}
