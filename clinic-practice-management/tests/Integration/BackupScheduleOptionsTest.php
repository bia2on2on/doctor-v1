<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SystemPage;
use ClinicCore\Application\Jobs\BackupRunHandler;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Settings\InstallationSettings;
use ClinicCore\Settings\Settings;
use WP_UnitTestCase;

final class BackupScheduleOptionsTest extends WP_UnitTestCase
{
    /** @var array<string, array{present:bool,value:mixed}> */
    private array $savedOptions = [];

    private array $savedPost = [];
    private array $savedRequest = [];
    private array $savedGet = [];
    private int $savedUser = 0;
    private int $administrator = 0;
    private string $backupDirectory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedUser = (int) get_current_user_id();
        foreach ([
            InstallationSettings::OPTION_BACKUP_ENABLED,
            InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS,
            InstallationSettings::OPTION_BACKUP_KEEP_COUNT,
            InstallationSettings::OPTION_BACKUP_STORAGE_PATH,
            InstallationSettings::OPTION_BACKUP_LAST_RUN_AT,
        ] as $key) {
            $missing = new \stdClass();
            $value = get_option($key, $missing);
            $this->savedOptions[$key] = [
                'present' => $value !== $missing,
                'value' => $value,
            ];
        }
        $this->savedPost = $_POST;
        $this->savedRequest = $_REQUEST;
        $this->savedGet = $_GET;

        App::migrations()->migrate();
        RolesAndCapabilities::register();
        App::resetScope();
        Settings::flushCache();
        $this->administrator = (int) self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->administrator);
        self::assertTrue(current_user_can(RolesAndCapabilities::CONFIG));
        delete_transient('cpms_sys_notice');
    }

    protected function tearDown(): void
    {
        try {
            $_POST = $this->savedPost;
            $_REQUEST = $this->savedRequest;
            $_GET = $this->savedGet;
            foreach ($this->savedOptions as $key => $saved) {
                if ($saved['present']) {
                    update_option($key, $saved['value'], false);
                } else {
                    delete_option($key);
                }
            }
            if ($this->backupDirectory !== '' && is_dir($this->backupDirectory)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($this->backupDirectory, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($iterator as $entry) {
                    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
                }
                @rmdir($this->backupDirectory);
            }
            delete_transient('cpms_sys_notice');
            wp_set_current_user($this->savedUser);
            ScopeContext::clear();
            App::resetScope();
            Settings::flushCache();
        } finally {
            parent::tearDown();
        }
    }

    public function testBackupSaveAcceptsMonthlyAndRetainsPresetIntervals(): void
    {
        $this->postBackupSettings('720', '14');
        self::assertSame(720, App::installationSettings()->getBackupIntervalHours());

        $this->postBackupSettings('24', '14');
        self::assertSame(24, App::installationSettings()->getBackupIntervalHours());

        $this->postBackupSettings('168', '14');
        self::assertSame(168, App::installationSettings()->getBackupIntervalHours());
    }

    public function testBackupSaveClampsValueAboveNewBound(): void
    {
        $this->postBackupSettings('721', '14');
        self::assertSame(720, App::installationSettings()->getBackupIntervalHours());
    }

    public function testLegacyIntervalIsSelectedAndRetainedWhenKeepCountChanges(): void
    {
        update_option(InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS, 48, false);
        $markup = $this->renderSystemPage();

        self::assertSame(
            1,
            preg_match('/<option value="48" selected="selected">سفارشی: 48 ساعت<\/option>/u', $markup),
            'legacy hours appear as the selected custom option'
        );

        $this->postBackupSettings('48', '15');
        self::assertSame(48, App::installationSettings()->getBackupIntervalHours());
        self::assertSame(15, App::installationSettings()->getBackupKeepCount());
    }

    public function testSystemPageShowsDailyWeeklyAndMonthlyPresets(): void
    {
        $markup = $this->renderSystemPage();

        self::assertStringContainsString('>روزانه</option>', $markup);
        self::assertStringContainsString('>هفتگی</option>', $markup);
        self::assertStringContainsString('>ماهانه (هر ۳۰ روز)</option>', $markup);
        self::assertStringContainsString('هر ۷۲۰ ساعت (۳۰ روز)', $markup);
    }

    public function testBackupRunHandlerUses720HourDueInterval(): void
    {
        $this->backupDirectory = sys_get_temp_dir() . '/cpms-backup-schedule-' . bin2hex(random_bytes(6));
        $settings = App::installationSettings();
        $settings->setBackupEnabled(true);
        $settings->setBackupIntervalHours(720);
        $settings->setBackupStoragePath($this->backupDirectory);

        $justUnderInterval = time() - ((720 * 3600) - 1);
        $settings->setBackupLastRunAt($justUnderInterval);
        $handler = new BackupRunHandler(App::backupService(), $settings, App::op());
        $handler();
        self::assertSame($justUnderInterval, $settings->getBackupLastRunAt());

        $justOverInterval = time() - ((720 * 3600) + 1);
        $settings->setBackupLastRunAt($justOverInterval);
        $handler();
        self::assertGreaterThan($justOverInterval, $settings->getBackupLastRunAt());
    }

    private function postBackupSettings(string $interval, string $keepCount): void
    {
        $_POST = wp_slash([
            '_wpnonce' => wp_create_nonce('cpms_backup_save'),
            'action' => 'cpms_backup_save',
            'enabled' => '1',
            'interval_hours' => $interval,
            'keep_count' => $keepCount,
        ]);
        $_REQUEST = $_POST;
        $redirect = static function ($location): void {
            throw new \RuntimeException('BACKUP_SCHEDULE_REDIRECT');
        };
        add_filter('wp_redirect', $redirect);

        try {
            SystemPage::backupSave();
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'BACKUP_SCHEDULE_REDIRECT') {
                throw $exception;
            }
        } finally {
            remove_filter('wp_redirect', $redirect);
        }
    }

    private function renderSystemPage(): string
    {
        ob_start();
        try {
            SystemPage::render([
                'checks' => [],
                'host' => ['status' => 'SUPPORTED', 'issues' => []],
            ]);

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
