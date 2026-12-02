<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SettingsAdmin;
use ClinicCore\Admin\UninstallModeAdmin;
use ClinicCore\Application\Uninstall\DeleteModeIntake;
use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Auth\RolesAndCapabilities;
use WP_UnitTestCase;

/**
 * T11 (بخش ذخیره/arm) — مقدار armed با عمر ۱۵ دقیقه و ثبتِ endpointها.
 *
 * هندلرهای `save()` و `arm()` با `wp_safe_redirect`+`exit` و `wp_send_json_*`
 * کار می‌کنند و بارگذاری‌شان در PHPUnit فرآیند را خاتمه می‌دهد؛ بنابراین تصمیم
 * (پوششِ Nonce/قابلیت/کلمه) در
 * `tests/Unit/UninstallDeleteModeIntakeTest.php` سنجیده می‌شود و آنچه این‌جا
 * افزوده می‌شود، ذخیره‌سازی و ثبتِ همان endpointهاست.
 */
final class UninstallModeAdminTest extends WP_UnitTestCase
{
    /** @var array<string, array<string, string>|null> */
    private array $savedSharedOptions = [];

    private function saveSharedOptions(): void
    {
        global $wpdb;
        foreach ([DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::OPTION_ARMED, DeleteModeResolver::LEGACY_WIPE_OPTION] as $name) {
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

    public function testArmedValueExpiresFifteenMinutesAfterArming(): void
    {
        $store = new DeleteModeStore();
        $armed = $store->arm(DeleteModeResolver::MODE_FULL, 7, 1000);

        self::assertSame(1900, $armed['expires_at'], 'armed expiry must be arming time + 900');
        self::assertSame(7, $armed['user_id'], 'armed user id');
        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            $store->resolve(1899, false),
            'one second before expiry the armed full must win'
        );
        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            $store->resolve(1900, false),
            'at the armed expiry time the fallback (keep) applies'
        );

        $store->save_setting(DeleteModeResolver::MODE_FULL);
        self::assertSame(
            DeleteModeResolver::MODE_FULL,
            $store->resolve(1900, false),
            'after the armed value expires the persisted full setting applies'
        );

        $store->save_setting('nonsense');
        self::assertSame(
            DeleteModeResolver::MODE_KEEP,
            get_option(DeleteModeResolver::OPTION_SETTING, null),
            'an unknown setting value must be stored as keep'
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
        self::assertNotFalse(
            has_action('wp_ajax_' . UninstallModeAdmin::AJAX_ACTION, [UninstallModeAdmin::class, 'arm']),
            'the dialog endpoint must be registered'
        );
        self::assertNotFalse(
            has_action('admin_enqueue_scripts', [UninstallModeAdmin::class, 'enqueue']),
            'the plugins.php script must be registered'
        );
        self::assertSame('cpms_uninstall_arm', UninstallModeAdmin::AJAX_ACTION, 'ajax action name');
        self::assertSame('cpms_save_delete_mode', UninstallModeAdmin::POST_ACTION, 'admin-post action name');
    }

    public function testDialogScriptTargetsThisPluginOnly(): void
    {
        self::assertSame(
            'clinic-practice-management/clinic-practice-management.php',
            UninstallModeAdmin::plugin_file(),
            'the plugin file basename used by the dialog'
        );
        self::assertFileExists(
            dirname(__DIR__, 2) . '/clinic-practice-management.php',
            'the main plugin file must exist at the derived path'
        );
        self::assertFileExists(
            dirname(__DIR__, 2) . '/assets/js/cpms-uninstall-mode.js',
            'the dialog script must exist'
        );
        self::assertSame('حذف کامل', DeleteModeIntake::CONFIRM_WORD, 'the typed word is shared by both entry paths');
    }
}
