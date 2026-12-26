<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SystemPage;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStatus;
use WP_UnitTestCase;

/**
 * صفحهٔ «سلامت سیستم» باید شناسهٔ کامل نصب را فقط برای کسانی نشان دهد که
 * فرم فعال‌سازی آفلاین را می‌بینند؛ با فیلد متنیِ فقط‌خواندنی و مقدار
 * escape‌شده تا کاربر آن را لمس و کپی کند (بدون اسکریپت).
 *
 * سه سلول:
 *   1) مدیر با capability و status پیش از فعال‌سازی: شناسهٔ کامل در فیلد
 *      readonly هست و خط ماسک‌شده همچنان هست.
 *   2) کاربری بدون آن capability: همان wp_die و شناسهٔ کامل در خروجی نیست.
 *   3) شناسهٔ خالی: فیلد چاپ نمی‌شود (شاخهٔ دفاعی داخل helper با reflection).
 *
 * سلول‌ها با خواندنِ کد مسیر صفحه نوشته شده‌اند؛ PHP محلی اجرا نشده است.
 */
final class LicenseInstallIdDisplayTest extends WP_UnitTestCase
{
    // The no-capability refusal must include its reason and the safe next step.
    private const PAGE_MESSAGE = '<div dir="rtl" style="max-width:640px;margin:2rem auto;font-family:Tahoma,sans-serif;line-height:1.9"><h1 style="font-size:1.4rem">شما به این بخش دسترسی ندارید</h1><p><strong>چرا:</strong> این صفحه به یک مجوز مشخص نیاز دارد و آن مجوز به حساب شما داده نشده است.</p><p><strong>چه کسی می‌تواند درستش کند:</strong> مدیر مطب از صفحهٔ «کاربران و دسترسی‌ها» می‌تواند مجوز را اضافه کند.</p><p>برای دیدن صفحهٔ مربوطه دسترسی ندارید؛ همین متن را به مدیر مطب بدهید.</p></div>';
    private const FIELD_ID     = 'cpms-install-id-full';

    private int $administrator = 0;
    private int $subscriber    = 0;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        RolesAndCapabilities::register();
        wp_set_current_user(0);
        add_filter('cpms_license_dev_mode', '__return_true');

        $this->administrator = (int) self::factory()->user->create(['role' => 'administrator']);
        self::assertGreaterThan(0, $this->administrator);
        $this->subscriber = (int) self::factory()->user->create(['role' => 'subscriber']);
        self::assertGreaterThan(0, $this->subscriber);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        $_GET  = [];
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        remove_filter('cpms_license_dev_mode', '__return_true');
        parent::tearDown();
    }

    /**
     * سلول ۱ — مدیر؛ وضعیتِ پیش از فعال‌سازی (سند حذف‌شده برای این سلول).
     *
     * Reached guard: SystemPage::render() capability check (cpms_config) lets the
     *   administrator in; the offline-status branch gates the new readonly field.
     * Fails without: dropping the status gate renders the field for installs with a
     *   signed document; removing the field fails the value assertion; the masked
     *   substring assertion fails if the masked line is removed or altered.
     * Not reached: the denied-role branch (cell 2), the empty-id branch (cell 3),
     *   the signed-document branch (where the field must stay absent).
     */
    public function testFullInstallIdVisibleForAdministratorInOfflineBranch(): void
    {
        $rendered = $this->renderSystemPage('administrator');

        self::assertFalse($rendered['result']['died'], 'the administrator reaches the system page');
        self::assertContains(
            $rendered['status'],
            [
                LicenseStatus::NOT_CONFIGURED,
                LicenseStatus::ACTIVATION_PENDING,
                LicenseStatus::ACTIVATION_GRACE,
                LicenseStatus::UNREACHABLE,
                LicenseStatus::INVALID,
                LicenseStatus::RESTRICTED,
            ],
            'the offline branch needs a pre-activation licence status, actual: ' . $rendered['status']
        );

        $full = App::licenseService()->installId();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $full);

        self::assertStringContainsString('id="' . self::FIELD_ID . '"', $rendered['html'], 'the readonly field is rendered');
        self::assertStringContainsString('readonly', $rendered['html'], 'the field is read-only');
        self::assertStringContainsString('value="' . $full . '"', $rendered['html'], 'the full id is in the readonly field');
        self::assertStringContainsString('شناسهٔ کامل نصب', $rendered['html'], 'the label is rendered in the page language');
        self::assertStringContainsString(substr($full, 0, 8) . '…', $rendered['html'], 'the masked line stays rendered');
    }

    /**
     * سلول ۲ — کاربری بدون capability؛ همان wp_die موجود و شناسهٔ کامل هرگز
     * در خروجی نیست.
     *
     * Reached guard: SystemPage::render() first capability check (cpms_config) —
     *   The explained HTTP 403 refusal fires before licence output is produced.
     * Fails without: removing the capability check lets a role without cpms_config
     *   load the page and the readonly field carrying the full id.
     * Not reached: the license panel, the offline branch and the new field; the
     *   handler path (admin-post) is not entered here.
     */
    public function testFullInstallIdNeverAppearsForDeniedRole(): void
    {
        $rendered = $this->renderSystemPage('subscriber');

        self::assertTrue($rendered['result']['died'], 'the guard must stop the request');
        self::assertSame(403, $rendered['result']['code'], 'a denied role receives HTTP Forbidden');
        self::assertSame(self::PAGE_MESSAGE, $rendered['result']['message'], 'the existing denial message is sent');
        self::assertStringNotContainsString(self::FIELD_ID, $rendered['html'], 'the field markup is not sent to a denied role');
        self::assertStringNotContainsString(App::licenseService()->installId(), $rendered['html'], 'the full id is not sent to a denied role');
    }

    /**
     * سلول ۳ — شناسهٔ خالی: helper فیلد را چاپ نمی‌کند.
     *
     * Reached guard: render_install_id_field() empty-string branch returns without output.
     * Fails without: removing the empty check prints a labelled readonly input with an
     *   empty value instead of nothing.
     * Not reached: the browser render path with an empty id — the repository creates and
     *   returns a non-empty 32-hex id on this code path, so the branch is exercised
     *   directly on the private helper through reflection; render() itself takes the
     *   offline branch in cells 1 and 2.
     */
    public function testEmptyInstallIdRendersNothingForTheField(): void
    {
        $method = new \ReflectionMethod(SystemPage::class, 'render_install_id_field');
        $method->setAccessible(true);

        ob_start();
        try {
            $method->invoke(null, '');
            $empty = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        self::assertSame('', $empty, 'an empty id renders nothing for the field');

        ob_start();
        try {
            $method->invoke(null, str_repeat('a', 32));
            $present = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        self::assertStringContainsString('readonly', $present);
        self::assertStringContainsString('value="' . str_repeat('a', 32) . '"', $present);
    }

    // ------------------------------------------------------------------
    // رندر صفحه با همان الگوی Integration موجود (سند مجوز حذف می‌شود تا
    // شاخهٔ فرم آفلاین فعال شود؛ dev_mode برای همین درخواست خاموش می‌شود).
    // ------------------------------------------------------------------

    /** @return array{result: array{died: bool, code: int, message: string}, html: string, status: string} */
    private function renderSystemPage(string $actor): array
    {
        global $wpdb;
        // سند دموی bootstrap فعال است؛ بدون ردیفِ state شاخهٔ آفلاین فعال می‌شود.
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->prefix . 'cpms_license_state'));

        wp_set_current_user('administrator' === $actor ? $this->administrator : $this->subscriber);
        ScopeContext::clear();
        App::resetScope();
        $development = static fn (): bool => false;
        add_filter('cpms_license_dev_mode', $development, 99);

        $captured = ['died' => false, 'code' => 0, 'message' => ''];
        $die = static function ($message, $title, $args) use (&$captured): void {
            $captured['died']    = true;
            $captured['code']    = is_array($args) ? (int) ($args['response'] ?? 0) : 0;
            $captured['message'] = is_scalar($message) ? (string) $message : '';
            throw new \RuntimeException('LP_DIE');
        };
        $dieFilter = static fn () => $die;
        add_filter('wp_die_handler', $dieFilter);

        $html   = '';
        $status = '';
        try {
            try {
                $status = (string) App::licenseService()->statusMeta()['status'];
            } catch (\Throwable) {
                $status = '';
            }
            ob_start();
            try {
                SystemPage::render();
            } catch (\RuntimeException $exception) {
                if ('LP_DIE' !== $exception->getMessage()) {
                    throw $exception;
                }
            } finally {
                $html = (string) ob_get_clean();
            }
        } finally {
            remove_filter('wp_die_handler', $dieFilter);
            remove_filter('cpms_license_dev_mode', $development, 99);
            wp_set_current_user(0);
            ScopeContext::clear();
            App::resetScope();
        }

        return ['result' => $captured, 'html' => $html, 'status' => $status];
    }
}
