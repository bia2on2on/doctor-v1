<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\UninstallModeAdmin;
use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

/**
 * UNINSTALL-GAPS-1 — متنِ بخشِ «حالت حذف افزونه» (بند B).
 *
 * سنجه‌ها روی خروجیِ واقعیِ render_section() (ob_start/ob_get_clean):
 *  - جملهٔ ادعای بی‌پایهٔ قدیمی («همه‌چیزِ ساختهٔ افزونه پاک می‌شود»)
 *    از خروجی رفته است.
 *  - ارجاع به امکانِ واقعیِ بکاپِ خودِ افزونه در متن هست: صفحهٔ
 *    «سلامت سیستم»، بخش «بکاپ» و دکمهٔ «اجرای بکاپ دستی» — برچسب‌ها از
 *    SystemPage.php:61-62 (برچسب منو/صفحه)، :283 (سرِصفحهٔ بخش بکاپ) و
 *    :301 (دکمهٔ اجرای بکاپ دستی).
 *  - جملهٔ راستینِ «هیچ دکمهٔ دانلودِ بکاپ ندارد» دست‌نخورده مانده است.
 *  - در نصبِ تک‌سایتی (شرطِ این محیط): اعلانِ چندسایتی نمایش داده نمی‌شود
 *    و حالتِ مؤثر برابرِ مقدارِ ذخیره‌شده نشان داده می‌شود.
 *
 * شاخهٔ «اعلان در چندسایتی» با تست سنجیده نمی‌شود: is_multisite() در
 * وردپرس 7.1.3 فقط ثابت‌ها را می‌خواند (load.php:1448-1458 — MULTISITE /
 * SUBDOMAIN_INSTALL / VHOST / SUNRISE) و هیچ درزِ تزریقِ زمانِ اجرا ندارد؛
 * define() کردن MULTISITE در میانِ اجرا به بقیهٔ تست‌های همان فرآیند نشت
 * می‌کند. این بند «code reading, not asserted by a test» است و
 * tests/Unit/UninstallModeAdminMultisiteSourceTest.php فقط وجودِ گارد و
 * متنِ اعلان را در منبع می‌سنجد (ساختاری).
 */
final class UninstallFullSettingsTextTest extends WP_UnitTestCase
{
    /** @var array<string, array<string, string>|null> */
    private array $savedSharedOptions = [];

    private function saveSharedOptions(): void
    {
        global $wpdb;
        foreach ([DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::LEGACY_WIPE_OPTION] as $name) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
                $name
            ), ARRAY_A);
            $this->savedSharedOptions[$name] = is_array($row) ? $row : null;
            delete_option($name);
        }
    }

    private function restoreSharedOptions(): void
    {
        global $wpdb;
        foreach ($this->savedSharedOptions as $name => $row) {
            delete_option($name);
            if ($row !== null) {
                $wpdb->insert($wpdb->options, [
                    'option_name' => $name,
                    'option_value' => $row['option_value'],
                    'autoload' => $row['autoload'],
                ]);
            }
            wp_cache_delete($name, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->saveSharedOptions();
        unset($_GET[UninstallModeAdmin::NOTICE_QUERY]);

        // کاربرِ معمولی با Capabilityهای لازم — بدون اتکا به نگاشتِ نقش.
        $user_id = self::factory()->user->create(['role' => 'subscriber']);
        $user    = get_userdata((int) $user_id);
        self::assertInstanceOf(\WP_User::class, $user, 'user fixture must exist for ' . $user_id);
        $user->add_cap(RolesAndCapabilities::CONFIG);
        $user->add_cap('delete_plugins');
        wp_set_current_user((int) $user_id);

        // پیش‌شرط‌های صریحِ رندر (پیام‌ها وضعیتِ واقعیِ capability را چاپ می‌کنند).
        self::assertTrue(
            current_user_can(RolesAndCapabilities::CONFIG),
            'the render gate requires the CONFIG capability; actual: ' . var_export(current_user_can(RolesAndCapabilities::CONFIG), true)
        );
        self::assertTrue(
            current_user_can('delete_plugins'),
            'the render path consults the delete_plugins capability; actual: ' . var_export(current_user_can('delete_plugins'), true)
        );
    }

    protected function tearDown(): void
    {
        wp_set_current_user(0);
        unset($_GET[UninstallModeAdmin::NOTICE_QUERY]);

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    private function renderSection(): string
    {
        $html = '';
        try {
            ob_start();
            UninstallModeAdmin::render_section();
            $html = (string) ob_get_clean();
        } catch (\Throwable $throwable) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $throwable;
        }

        return $html;
    }

    public function testSettingsFullBulletDropsOverclaimAndNamesBackupSection(): void
    {
        self::assertTrue(current_user_can(RolesAndCapabilities::CONFIG), 'the render gate requires the CONFIG capability, granted to the fixture above; actual: ' . var_export(current_user_can(RolesAndCapabilities::CONFIG), true));

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_KEEP, false);
        $html = $this->renderSection();

        self::assertStringNotContainsString(
            'همه‌چیزِ ساختهٔ افزونه پاک می‌شود',
            $html,
            'the over-claim must be gone; containment actual: ' . var_export(str_contains($html, 'همه‌چیزِ ساختهٔ افزونه پاک می‌شود'), true)
        );
        self::assertStringContainsString(
            'آنچه افزونه ساخته',
            $html,
            'the truthful replacement opening must render; containment actual: ' . var_export(str_contains($html, 'آنچه افزونه ساخته'), true)
        );
        self::assertStringContainsString(
            'صفحهٔ «سلامت سیستم»',
            $html,
            'the real page label must be named; containment actual: ' . var_export(str_contains($html, 'صفحهٔ «سلامت سیستم»'), true)
        );
        self::assertStringContainsString(
            'بخش «بکاپ»',
            $html,
            'the real backup section label must be named; containment actual: ' . var_export(str_contains($html, 'بخش «بکاپ»'), true)
        );
        self::assertStringContainsString(
            '«اجرای بکاپ دستی»',
            $html,
            'the real manual backup button label must be named; containment actual: ' . var_export(str_contains($html, '«اجرای بکاپ دستی»'), true)
        );
        self::assertStringContainsString(
            'هیچ دکمهٔ <em>دانلودِ بکاپ</em> ندارد',
            $html,
            'the truthful no-download-button sentence must stay; containment actual: ' . var_export(str_contains($html, 'هیچ دکمهٔ <em>دانلودِ بکاپ</em> ندارد'), true)
        );
        self::assertStringContainsString(
            'بیرون از سرور نگه دارید',
            $html,
            'the external-copy guidance must stay; containment actual: ' . var_export(str_contains($html, 'بیرون از سرور نگه دارید'), true)
        );
        self::assertStringContainsString(
            'آثار جزئی ممکن است باقی بماند',
            $html,
            'the residual-traces honesty clause must render; containment actual: ' . var_export(str_contains($html, 'آثار جزئی ممکن است باقی بماند'), true)
        );
    }

    public function testSettingsSingleSiteOmitsNoticeAndShowsEffectiveFull(): void
    {
        self::assertFalse(is_multisite(), 'this test requires the single-site test install; actual: ' . var_export(is_multisite(), true));

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);
        $html = $this->renderSection();

        self::assertStringNotContainsString(
            'این سایت چندسایتی است',
            $html,
            'a single-site render must not show the multisite notice; containment actual: ' . var_export(str_contains($html, 'این سایت چندسایتی است'), true)
        );
        self::assertStringNotContainsString(
            'data-cpms-multisite-notice',
            $html,
            'the multisite notice container must not render on single site; containment actual: ' . var_export(str_contains($html, 'data-cpms-multisite-notice'), true)
        );
        self::assertStringContainsString(
            'حالت فعلی: <strong>حذف کامل</strong>',
            $html,
            'on single site a stored full setting is the effective state; containment actual: ' . var_export(str_contains($html, 'حالت فعلی: <strong>حذف کامل</strong>'), true)
        );
    }
}
