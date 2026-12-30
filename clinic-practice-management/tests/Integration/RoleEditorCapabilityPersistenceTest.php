<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\RoleCapabilitiesPage;
use ClinicCore\Auth\CustomRolePolicy;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

/**
 * CPMS-20261224-185 — ویرایشگر نقش (RoleCapabilitiesPage) نباید با ذخیرهٔ
 * بدون تغییرِ فرم، Capability اصلاح پرداخت (cpms_payment_correct) را از
 * نقش‌های منشی و مدیر بگیرد.
 *
 * ریشه: فهرست GROUPS صفحه فقط نمایشی نیست؛ چک‌باکس‌های رندرشده از GROUPS
 * ساخته می‌شوند و save() همان مقادیر ارسال‌شده را ذخیره می‌کند. چون
 * PAYMENT_CORRECT در GROUPS نبود، ذخیرهٔ فرم آن را از هر نقشی که داشت
 * حذف می‌کرد. این تست‌ها سه قرارداد را قفل می‌کنند:
 *
 *  1) GROUPS دقیقاً ALL_CAPS را پوشش می‌دهد (نه کم، نه اضافه، نه تکراری).
 *  2) ذخیرهٔ بدون تغییرِ فرم (دقیقاً مقادیر رندرشدهٔ امروز) هیچ نقشی را
 *     تغییر نمی‌دهد و PAYMENT_CORRECT پیش‌فرض منشی/مدیر سر جایش می‌ماند.
 *  3) نشانگرهای حساس ویرایشگر با SENSITIVE_CAPS در CustomRolePolicy یکی
 *     هستند (یک منبع حقیقت؛ هیچ نشانگری حذف نمی‌شود).
 */
final class RoleEditorCapabilityPersistenceTest extends WP_UnitTestCase
{
    private int $adminId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
        $this->adminId = self::factory()->user->create(array('role' => 'administrator'));
    }

    protected function tearDown(): void
    {
        $this->cleanup();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        delete_option(RolesAndCapabilities::OPTION_OVERRIDE);
        RolesAndCapabilities::register();
        wp_cache_flush();
    }

    /**
     * فهرست تخت Capabilityهای نمایشی ویرایشگر (بدون ترتیب گروه‌ها).
     *
     * @return list<string>
     */
    private function editorGroupCaps(): array
    {
        $groups = (new \ReflectionClass(RoleCapabilitiesPage::class))->getConstant('GROUPS');
        $flat = array();
        foreach ((array) $groups as $caps) {
            foreach ((array) $caps as $cap) {
                $flat[] = (string) $cap;
            }
        }

        return $flat;
    }

    public function testEditorGroupsCoverEveryRegisteredCapabilityExactlyOnce(): void
    {
        $flat = $this->editorGroupCaps();
        $this->assertSame($flat, array_values(array_unique($flat)), 'هیچ Capabilityی نباید در دو گروه تکرار شود');

        $sortedFlat = $flat;
        sort($sortedFlat);
        $sortedAll = RolesAndCapabilities::ALL_CAPS;
        sort($sortedAll);
        $this->assertSame(
            $sortedAll,
            $sortedFlat,
            'گروه‌های ویرایشگر نقش باید دقیقاً مجموعهٔ ALL_CAPS را پوشش دهند؛ گم‌شدن یک Capability یعنی ذخیرهٔ فرم آن را از نقش‌ها حذف می‌کند'
        );
    }

    public function testSavingUnchangedRolesKeepsPaymentCorrect(): void
    {
        $groupCaps = $this->editorGroupCaps();
        $presets = array(
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_ACCOUNTANT,
            RolesAndCapabilities::ROLE_MANAGER,
        );

        // دقیقاً همان چیزی که فرم امروز ارسال می‌کند: از هر نقش، فقط
        // Capabilityهایی که چک‌باکس‌شان رندر شده و امروز فعال‌اند.
        $input = array();
        foreach ($presets as $role) {
            $enabled = array_keys(array_filter(RolesAndCapabilities::capsMap($role)));
            $input[$role] = array_values(array_intersect($groupCaps, $enabled));
        }

        $report = RoleCapabilitiesPage::apply_capability_matrix($input, $this->adminId);

        $this->assertSame(array(), $report, 'ذخیرهٔ بدون تغییر فرم نباید هیچ نقشی را تغییر دهد');
        foreach (array(RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_MANAGER) as $role) {
            $roleObject = get_role($role);
            $this->assertNotFalse($roleObject);
            $this->assertTrue(
                $roleObject->has_cap(RolesAndCapabilities::PAYMENT_CORRECT),
                'نقش ' . $role . ' باید پس از ذخیرهٔ بدون تغییر، اصلاح پرداخت را حفظ کند'
            );
        }
    }

    public function testEditorSensitiveMarkersMatchCustomRolePolicy(): void
    {
        $policy = CustomRolePolicy::SENSITIVE_CAPS;
        sort($policy);

        $reflection = new \ReflectionClass(RoleCapabilitiesPage::class);
        if ($reflection->hasConstant('SENSITIVE')) {
            $editorSensitive = $reflection->getConstant('SENSITIVE');
            sort($editorSensitive);
            $this->assertSame(
                $policy,
                $editorSensitive,
                'نشانگرهای حساس ویرایشگر و CustomRolePolicy باید یک مجموعه باشند'
            );

            return;
        }

        // پس از یک‌منبعی‌شدن: ویرایشگر از CustomRolePolicy می‌خواند و چهار
        // نشانگری که قبلاً فقط در Policy بودند نباید گم شده باشند.
        foreach (array('cpms_rx_void', 'cpms_payment_correct', 'cpms_config', 'cpms_sms_config') as $cap) {
            $this->assertContains($cap, $policy, 'نشانگر حساس ' . $cap . ' نباید حذف شود');
        }
    }
}
