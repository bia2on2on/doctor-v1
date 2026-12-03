<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SettingsAdmin;
use ClinicCore\Admin\UninstallModeAdmin;
use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

/**
 * T11 (بخش صفحهٔ تنظیمات) — ذخیرهٔ ماندگار حالت و ثبتِ endpoint تنظیمات.
 *
 * هندلرِ `save()` با `wp_safe_redirect`+`exit` کار می‌کند و بارگذاری‌اش در
 * PHPUnit فرآیند را خاتمه می‌دهد؛ بنابراین تصمیم (پوششِ Nonce/قابلیت/کلمه) در
 * `tests/Unit/UninstallDeleteModeIntakeTest.php` سنجیده می‌شود و آنچه این‌جا
 * افزوده می‌شود، ذخیره‌سازی و ثبتِ همان endpointِ تنظیمات است. دیالوگِ
 * فهرست افزونه‌ها و AJAX arming حذف شده‌اند و دیگر چیزی برای سنجیدن ندارند.
 */
final class UninstallModeAdminTest extends WP_UnitTestCase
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
    }

    protected function tearDown(): void
    {

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testSaveSettingPersistsFullAndNormalizesUnknownValues(): void
    {
        $store = new DeleteModeStore();

        $store->save_setting(DeleteModeResolver::MODE_FULL);
        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            $store->resolve(0, false),
            'the persisted full setting must resolve to full'
        );

        $store->save_setting('nonsense');
        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            get_option(DeleteModeResolver::OPTION_SETTING, null),
            'an unknown setting value must be stored as keep, actual: ' . var_export(get_option(DeleteModeResolver::OPTION_SETTING, null), true)
        );
    }

    public function testSettingHelperDefaultsToKeep(): void
    {
        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            (new DeleteModeStore())->setting(),
            'with no persisted option the setting is keep'
        );

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);
        self::assertSame(DeleteModeResolver::MODE_FULL, (new DeleteModeStore())->setting(), 'persisted full');
    }

    public function testSelectedRolesAndAnonymousDoNotHoldTheInstallationCapability(): void
    {
        foreach ([
            RolesAndCapabilities::ROLE_PATIENT,
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_ACCOUNTANT,
        ] as $role) {
            self::assertArrayNotHasKey(
                RolesAndCapabilities::CONFIG,
                RolesAndCapabilities::capsMap($role),
                'role ' . $role . ' must not carry ' . RolesAndCapabilities::CONFIG
            );
        }

        self::assertArrayHasKey(
            RolesAndCapabilities::CONFIG,
            RolesAndCapabilities::capsMap(RolesAndCapabilities::ROLE_MANAGER),
            'the manager capability map contains ' . RolesAndCapabilities::CONFIG
        );

        wp_set_current_user(0);
        self::assertFalse(
            current_user_can(RolesAndCapabilities::CONFIG),
            'an anonymous request must not hold ' . RolesAndCapabilities::CONFIG
        );
    }

    public function testEndpointsAreRegisteredByTheExistingSettingsAdmin(): void
    {
        SettingsAdmin::register();

        self::assertNotFalse(
            has_action('admin_post_' . UninstallModeAdmin::POST_ACTION, [UninstallModeAdmin::class, 'save']),
            'the settings form handler must be registered'
        );
        self::assertSame('cpms_save_delete_mode', UninstallModeAdmin::POST_ACTION, 'admin-post action name');
        self::assertFalse(
            has_action('wp_ajax_cpms_uninstall_arm'),
            'the removed dialog AJAX endpoint must not be registered, actual: ' . var_export(has_action('wp_ajax_cpms_uninstall_arm'), true)
        );
        self::assertFalse(
            has_action('admin_enqueue_scripts', [UninstallModeAdmin::class, 'enqueue']),
            'the removed plugins.php enqueue must not be registered'
        );
    }
}
