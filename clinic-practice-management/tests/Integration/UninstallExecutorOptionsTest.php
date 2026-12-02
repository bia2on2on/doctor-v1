<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

/**
 * T4 — پاک‌سازیِ Optionها در حالت کامل: فقط پیشوندِ تزریق‌شده و شکل‌های
 * Transient همان پیشوند؛ نام‌های شبیه (که فقط با الگوی escape‌نشده مطابقت
 * می‌کنند) و Optionهای واقعیِ بیرونِ پیشوند دست‌نخورده می‌مانند.
 */
final class UninstallExecutorOptionsTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private string $unique = '';
    private string $optionPrefix = '';
    private string $tablePrefix = '';

    /** @var list<string> */
    private array $createdOptions = [];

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

        global $wpdb;

        $this->unique       = bin2hex(random_bytes(6));
        $this->optionPrefix = 'cpms_' . $this->unique . '_';
        $this->tablePrefix  = $wpdb->prefix . 'un' . $this->unique . '_cpms_';
    }

    protected function tearDown(): void
    {
        foreach ($this->createdOptions as $name) {
            delete_option($name);
        }

        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testOnlyPrefixedOptionsAndTheirTransientsAreRemoved(): void
    {
        global $wpdb;

        $ownedPlain = $this->optionPrefix . 'alpha';
        $ownedTransient = $this->optionPrefix . 'beta';
        $underscoreLookalike = 'cpmsX' . $this->unique . '_gamma';
        $tailLookalike = 'cpms_' . $this->unique . 'Xdelta';
        $realCpmsOption = 'cpms_probe_' . $this->unique;
        $unrelated = 'plain_option_' . $this->unique;

        foreach ([$ownedPlain, $underscoreLookalike, $tailLookalike, $realCpmsOption, $unrelated] as $name) {
            update_option($name, 'v-' . $name, false);
            $this->createdOptions[] = $name;
        }

        set_transient($ownedTransient, 'transient-value', 3600);
        $this->createdOptions[] = '_transient_' . $ownedTransient;
        $this->createdOptions[] = '_transient_timeout_' . $ownedTransient;

        // پیش‌شرط‌ها.
        foreach ([$ownedPlain, $underscoreLookalike, $tailLookalike, $realCpmsOption, $unrelated] as $name) {
            self::assertNotFalse(get_option($name, false), 'option fixture ' . $name . ' must exist');
        }
        self::assertNotFalse(get_transient($ownedTransient), 'transient fixture must exist');

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => false,
            'role_names'       => [],
            'cap_names'        => [],
        ]))->run();

        self::assertSame(3, (int) $report['options'], 'options deleted (plain + transient + timeout)');

        self::assertFalse(get_option($ownedPlain, false), 'owned option ' . $ownedPlain . ' must be deleted');
        self::assertFalse(get_transient($ownedTransient), 'owned transient ' . $ownedTransient . ' must be deleted');
        self::assertFalse(
            get_option('_transient_timeout_' . $ownedTransient, false),
            'owned transient timeout row must be deleted'
        );

        self::assertSame(
            'v-' . $underscoreLookalike,
            get_option($underscoreLookalike, null),
            'the underscore look-alike ' . $underscoreLookalike . ' must survive'
        );
        self::assertSame(
            'v-' . $tailLookalike,
            get_option($tailLookalike, null),
            'the tail look-alike ' . $tailLookalike . ' must survive'
        );
        self::assertSame(
            'v-' . $realCpmsOption,
            get_option($realCpmsOption, null),
            'a cpms_ option outside the injected prefix must survive'
        );
        self::assertSame(
            'v-' . $unrelated,
            get_option($unrelated, null),
            'an unrelated option must survive'
        );
    }
}
