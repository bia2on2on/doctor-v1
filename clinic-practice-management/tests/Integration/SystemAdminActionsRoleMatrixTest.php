<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Admin\SystemPage;
use ClinicCore\Admin\UninstallModeAdmin;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStatus;
use WP_UnitTestCase;

/**
 * Role matrix for installation-admin actions that the earlier matrices did not
 * reach: system backup request, system restore request, the offline license
 * entry form, and the uninstall-mode setting.
 *
 * Each cell enters through the surface a browser really reaches: the
 * admin-post handlers `cpms_backup_run`, `cpms_restore_apply`,
 * `cpms_license_offline`, `cpms_save_delete_mode`, plus the system page render
 * for the offline license form. Restore and uninstall are destructive, so the
 * allowed cells stop at the validation response that production sends before
 * a destructive step.
 *
 * The denied cells compare stored state (options, license rows, backup
 * artifacts, transients) before and after the attempt, not only the reply.
 */
final class SystemAdminActionsRoleMatrixTest extends WP_UnitTestCase
{
    private const GUARD_MESSAGE = 'اعتبارسنجی ناموفق';
    private const PAGE_MESSAGE  = 'دسترسی ندارید';
    private const CUSTOM_ROLE   = 'cpms_matrix_nocap';

    /** @var list<string> */
    private const SYSTEM_ALLOWED = ['administrator', 'manager'];

    private int $clinicId = 0;
    private string $tmpBase = '';
    private ?array $deleteModeRow = null;

    /** @var array<string, int> */
    private array $actors = [];

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        App::resetScope();
        RolesAndCapabilities::register();
        add_filter('cpms_license_dev_mode', '__return_true');
        wp_set_current_user(0);
        add_role(self::CUSTOM_ROLE, 'Matrix no capability', ['read' => true]);

        global $wpdb;
        self::assertSame(
            1,
            (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'cpms_clinics'),
            'the matrix runs on the single-Clinic baseline of the integration install'
        );
        $this->clinicId = (int) $wpdb->get_var('SELECT id FROM ' . $wpdb->prefix . 'cpms_clinics LIMIT 1');
        self::assertGreaterThan(0, $this->clinicId);

        $this->tmpBase = sys_get_temp_dir() . '/cpms-rolematrix-' . bin2hex(random_bytes(4));
        self::assertTrue(@mkdir($this->tmpBase, 0700, true) || is_dir($this->tmpBase));
        self::assertTrue(@mkdir($this->tmpBase . '/clinic-files', 0700, true) || is_dir($this->tmpBase . '/clinic-files'));
        App::installationSettings()->setBackupStoragePath($this->tmpBase . '/backups');
        // Active clinical roots are read while a backup runs; keep the fixture root
        // in the documented place (outside the web root) instead of inheriting a default.
        App::settingsFactory()->forClinic($this->clinicId)->set('files.storage_path', $this->tmpBase . '/clinic-files');
        \ClinicCore\Settings\Settings::flushCache();

        $this->deleteModeRow = $this->optionRow(DeleteModeResolver::OPTION_SETTING);

        $this->actors = [
            'anonymous'     => 0,
            'administrator' => $this->makeUser('administrator', RolesAndCapabilities::ROLE_MANAGER),
            'secretary'     => $this->makeUser(RolesAndCapabilities::ROLE_SECRETARY, RolesAndCapabilities::ROLE_SECRETARY),
            'doctor'        => $this->makeUser(RolesAndCapabilities::ROLE_DOCTOR, RolesAndCapabilities::ROLE_DOCTOR),
            'accountant'    => $this->makeUser(RolesAndCapabilities::ROLE_ACCOUNTANT, RolesAndCapabilities::ROLE_ACCOUNTANT),
            'manager'       => $this->makeUser(RolesAndCapabilities::ROLE_MANAGER, RolesAndCapabilities::ROLE_MANAGER),
            'custom'        => $this->makeUser(self::CUSTOM_ROLE, self::CUSTOM_ROLE),
            'subscriber'    => $this->makeUser('subscriber', 'subscriber'),
            'patient'       => $this->makeUser(RolesAndCapabilities::ROLE_PATIENT),
        ];
    }

    protected function tearDown(): void
    {
        $_POST    = [];
        $_REQUEST = [];
        $_GET     = [];
        wp_set_current_user(0);
        ScopeContext::clear();
        App::resetScope();
        remove_filter('cpms_license_dev_mode', '__return_true');
        $this->restoreOptionRow(DeleteModeResolver::OPTION_SETTING, $this->deleteModeRow);
        $this->removeTree($this->tmpBase);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        remove_role(self::CUSTOM_ROLE);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Handlers under test, entered the way a browser enters them.
    // ------------------------------------------------------------------

    private function runHandler(callable $handler): array
    {
        $captured = ['died' => false, 'code' => 0, 'message' => '', 'redirect' => ''];

        $die = static function ($message, $title, $args) use (&$captured): void {
            $captured['died']    = true;
            $captured['code']    = is_array($args) ? (int) ($args['response'] ?? 0) : 0;
            $captured['message'] = is_scalar($message) ? (string) $message : '';
            throw new \RuntimeException('MATRIX_DIE');
        };
        $jump = static function ($location) use (&$captured) {
            $captured['redirect'] = (string) $location;
            throw new \RuntimeException('MATRIX_REDIRECT');
        };

        $dieFilter = static fn () => $die;
        add_filter('wp_die_handler', $dieFilter);
        add_filter('wp_redirect', $jump);

        try {
            $handler();
        } catch (\RuntimeException $exception) {
            if (!in_array($exception->getMessage(), ['MATRIX_DIE', 'MATRIX_REDIRECT'], true)) {
                throw $exception;
            }
        } finally {
            remove_filter('wp_die_handler', $dieFilter);
            remove_filter('wp_redirect', $jump);
        }

        return $captured;
    }

    /** @param array<string, mixed> $post */
    private function postAs(string $actor, string $nonceAction, array $post): array
    {
        $userId = $this->actors[$actor];
        wp_set_current_user($userId);
        ScopeContext::clear();
        App::resetScope();
        delete_transient('cpms_sys_notice');

        $_POST    = array_merge(['_wpnonce' => wp_create_nonce($nonceAction)], $post);
        $_REQUEST = $_POST;

        return $_POST;
    }

    private function clearRequest(): void
    {
        $_POST    = [];
        $_REQUEST = [];
        $_GET     = [];
        ScopeContext::clear();
        App::resetScope();
    }

    // ------------------------------------------------------------------
    // State probes.
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function optionRow(string $name): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed>|null $row */
    private function restoreOptionRow(string $name, ?array $row): void
    {
        global $wpdb;
        delete_option($name);
        if ($row !== null) {
            $wpdb->insert($wpdb->options, [
                'option_name'  => $name,
                'option_value' => (string) $row['option_value'],
                'autoload'     => (string) $row['autoload'],
            ]);
        }
        wp_cache_delete($name, 'options');
    }

    private function removeTree(string $path): void
    {
        if ($path === '' || !is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }

    /** @return list<string> */
    private function backupIds(): array
    {
        $ids = [];
        foreach (glob($this->tmpBase . '/backups/cpms-backup-*') ?: [] as $dir) {
            $ids[] = basename($dir);
        }
        sort($ids);

        return $ids;
    }

    /** @return list<array<string, mixed>> */
    private function licenseRows(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . $wpdb->prefix . 'cpms_license_state ORDER BY id', ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    private function isAllowed(string $actor): bool
    {
        return in_array($actor, self::SYSTEM_ALLOWED, true);
    }

    private function makeUser(string $wpRole, ?string $membershipRole = null): int
    {
        $userId = (int) self::factory()->user->create(['role' => $wpRole]);
        self::assertGreaterThan(0, $userId);
        if ($membershipRole !== null) {
            cpms_test_seed_membership($userId, $this->clinicId, $membershipRole);
        }

        return $userId;
    }

    private function assertGuardDenial(array $result, string $message): void
    {
        self::assertTrue($result['died'], 'the guard must stop the request');
        self::assertSame(0, $result['code'], 'production sends the denial without a response code');
        self::assertSame($message, $result['message'], 'the denial message is the one production sends');
        self::assertSame('', $result['redirect'], 'a denied request does not reach the redirect');
    }

    // ------------------------------------------------------------------
    // Operation 1 — system backup request (cpms_backup_run).
    // ------------------------------------------------------------------

    private function attemptBackup(string $actor): void
    {
        $before = $this->backupIds();
        $this->postAs($actor, 'cpms_backup_run', []);
        $result = $this->runHandler(static function (): void {
            SystemPage::backupRun();
        });
        $this->clearRequest();

        if (!$this->isAllowed($actor)) {
            $this->assertGuardDenial($result, self::GUARD_MESSAGE);
            self::assertSame($before, $this->backupIds(), $actor . ' backup denial creates no artifact');
            self::assertFalse(get_transient('cpms_sys_notice'), $actor . ' backup denial writes no operator notice');

            return;
        }

        // The harness simulates the terminal redirect with an exception. SystemPage::backupRun
        // wraps its service call in catch (\Throwable), so that simulation re-notifies the
        // operator branch; the committed outcome is therefore read from the artifact itself.
        self::assertFalse($result['died'], $actor . ' passes the guard');
        self::assertStringContainsString('page=cpms-system', $result['redirect'], $actor . ' backup returns to the system page');

        $created = array_values(array_diff($this->backupIds(), $before));
        self::assertCount(1, $created, $actor . ' backup request creates exactly one artifact');
        $backupId = (string) $created[0];

        $manifest = $this->tmpBase . '/backups/' . $backupId . '/manifest.json';
        self::assertFileExists($manifest, 'the backup carries its manifest');
        self::assertFileExists($this->tmpBase . '/backups/' . $backupId . '/db.sql', 'the backup carries its database dump');
        $decoded = json_decode((string) file_get_contents($manifest), true);
        self::assertIsArray($decoded);
        self::assertSame('manual-admin', $decoded['note'] ?? null, 'the artifact records the admin-post origin');
        self::assertSame($backupId, $decoded['backup_id'] ?? null);
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check an anonymous visitor reaches the backup service.
     */
    public function testBackupRequestAnonymous(): void
    {
        $this->attemptBackup('anonymous');
    }

    /**
     * Reached guard: SystemPage::backupRun() runs the backup service and writes its artifact.
     * Fails without: removing guard() lets a role without cpms_config create a backup artifact.
     */
    public function testBackupRequestAdministrator(): void
    {
        $this->attemptBackup('administrator');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a secretary could trigger a backup.
     */
    public function testBackupRequestSecretary(): void
    {
        $this->attemptBackup('secretary');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a doctor could trigger a backup.
     */
    public function testBackupRequestDoctor(): void
    {
        $this->attemptBackup('doctor');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check an accountant could trigger a backup.
     */
    public function testBackupRequestAccountant(): void
    {
        $this->attemptBackup('accountant');
    }

    /**
     * Reached guard: SystemPage::backupRun() runs the backup service and writes its artifact.
     * Fails without: removing guard() lets a role without cpms_config create a backup artifact.
     */
    public function testBackupRequestManager(): void
    {
        $this->attemptBackup('manager');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a custom role reaches the backup service.
     */
    public function testBackupRequestCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptBackup('custom');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a subscriber reaches the backup service.
     */
    public function testBackupRequestSubscriber(): void
    {
        $this->attemptBackup('subscriber');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a patient session reaches the backup service.
     */
    public function testBackupRequestPatientSession(): void
    {
        $this->attemptBackup('patient');
    }

    // ------------------------------------------------------------------
    // Operation 2 — system restore request (cpms_restore_apply).
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $extra
     */
    private function attemptRestore(string $actor, array $extra = []): array
    {
        $this->postAs($actor, 'cpms_restore_apply', $extra);
        $result = $this->runHandler(static function (): void {
            SystemPage::restoreApply();
        });
        $this->clearRequest();

        return $result;
    }

    private function assertRestoreDenied(string $actor): void
    {
        $before = $this->backupIds();
        $license = $this->licenseRows();
        $result  = $this->attemptRestore($actor, ['backup_id' => 'matrix-none', 'ack' => '1', 'confirm_text' => 'RESTORE']);

        $this->assertGuardDenial($result, self::GUARD_MESSAGE);
        self::assertSame($before, $this->backupIds(), $actor . ' restore denial creates no artifact');
        self::assertSame($license, $this->licenseRows(), $actor . ' restore denial keeps the license rows');
        self::assertFalse(get_transient('cpms_sys_notice'), $actor . ' restore denial writes no operator notice');
    }

    private function assertRestoreValidationOnly(string $actor): void
    {
        $before = $this->backupIds();

        $missingAck = $this->attemptRestore($actor, ['backup_id' => 'matrix-none', 'confirm_text' => 'RESTORE']);
        self::assertFalse($missingAck['died'], $actor . ' passes the restore guard');
        self::assertStringContainsString('page=cpms-system', $missingAck['redirect'], $actor . ' restore returns to the system page');
        $notice = (string) get_transient('cpms_sys_notice');
        self::assertStringContainsString('تیک', $notice, 'the missing acknowledgement is named, actual: ' . $notice);
        self::assertStringContainsString('بازیابی انجام نشد', $notice);

        $wrongWord = $this->attemptRestore($actor, ['backup_id' => 'matrix-none', 'ack' => '1', 'confirm_text' => 'NOT-RESTORE']);
        self::assertFalse($wrongWord['died'], $actor . ' passes the restore guard again');
        self::assertStringContainsString('page=cpms-system', $wrongWord['redirect']);
        $wordNotice = (string) get_transient('cpms_sys_notice');
        self::assertStringContainsString('عبارت تأیید اشتباه است', $wordNotice, 'the wrong confirmation word is named, actual: ' . $wordNotice);
        self::assertStringContainsString('بازیابی انجام نشد', $wordNotice);

        self::assertSame($before, $this->backupIds(), $actor . ' the validation responses create no safety backup');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check an anonymous visitor reaches restoreApply().
     */
    public function testRestoreRequestAnonymous(): void
    {
        $this->assertRestoreDenied('anonymous');
    }

    /**
     * Reached guard: SystemPage::restoreApply() confirmation checks before the service call.
     * Fails without: removing the confirmation checks lets an acknowledged post reach the restore service.
     */
    public function testRestoreRequestAdministrator(): void
    {
        $this->assertRestoreValidationOnly('administrator');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a secretary reaches restoreApply().
     */
    public function testRestoreRequestSecretary(): void
    {
        $this->assertRestoreDenied('secretary');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a doctor reaches restoreApply().
     */
    public function testRestoreRequestDoctor(): void
    {
        $this->assertRestoreDenied('doctor');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check an accountant reaches restoreApply().
     */
    public function testRestoreRequestAccountant(): void
    {
        $this->assertRestoreDenied('accountant');
    }

    /**
     * Reached guard: SystemPage::restoreApply() confirmation checks before the service call.
     * Fails without: removing the confirmation checks lets an acknowledged post reach the restore service.
     */
    public function testRestoreRequestManager(): void
    {
        $this->assertRestoreValidationOnly('manager');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a custom role reaches restoreApply().
     */
    public function testRestoreRequestCustomRoleWithoutCpmsCapability(): void
    {
        $this->assertRestoreDenied('custom');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a subscriber reaches restoreApply().
     */
    public function testRestoreRequestSubscriber(): void
    {
        $this->assertRestoreDenied('subscriber');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a patient session reaches restoreApply().
     */
    public function testRestoreRequestPatientSession(): void
    {
        $this->assertRestoreDenied('patient');
    }

    // ------------------------------------------------------------------
    // Operation 3 — offline license entry form (cpms_license_offline).
    // ------------------------------------------------------------------

    private function attemptOfflineLicense(string $actor): void
    {
        $license = $this->licenseRows();
        $this->postAs($actor, 'cpms_license_offline', ['payload_json' => 'not-a-document', 'signature_b64' => 'AAAA']);
        $result = $this->runHandler(static function (): void {
            SystemPage::licenseOffline();
        });
        $this->clearRequest();

        if (!$this->isAllowed($actor)) {
            $this->assertGuardDenial($result, self::GUARD_MESSAGE);
            self::assertSame($license, $this->licenseRows(), $actor . ' license denial keeps the stored license rows');
            self::assertFalse(get_transient('cpms_sys_notice'), $actor . ' license denial writes no operator notice');

            return;
        }

        self::assertFalse($result['died'], $actor . ' passes the license guard');
        self::assertStringContainsString('page=cpms-system', $result['redirect'], $actor . ' license entry returns to the system page');
        $notice = (string) get_transient('cpms_sys_notice');
        self::assertStringContainsString('سند نامعتبر: CLINIC_LICENSE_MALFORMED', $notice, 'the invalid document is rejected by name, actual: ' . $notice);
        self::assertSame($license, $this->licenseRows(), $actor . ' a rejected document stores no license row');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check an anonymous visitor reaches the license service.
     */
    public function testOfflineLicenseAnonymous(): void
    {
        $this->attemptOfflineLicense('anonymous');
    }

    /**
     * Reached guard: SystemPage::licenseOffline() licence document validation.
     * Fails without: removing the document validation would store an unverified license row.
     */
    public function testOfflineLicenseAdministrator(): void
    {
        $this->attemptOfflineLicense('administrator');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a secretary reaches the license service.
     */
    public function testOfflineLicenseSecretary(): void
    {
        $this->attemptOfflineLicense('secretary');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a doctor reaches the license service.
     */
    public function testOfflineLicenseDoctor(): void
    {
        $this->attemptOfflineLicense('doctor');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check an accountant reaches the license service.
     */
    public function testOfflineLicenseAccountant(): void
    {
        $this->attemptOfflineLicense('accountant');
    }

    /**
     * Reached guard: SystemPage::licenseOffline() licence document validation.
     * Fails without: removing the document validation would store an unverified license row.
     */
    public function testOfflineLicenseManager(): void
    {
        $this->attemptOfflineLicense('manager');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a custom role reaches the license service.
     */
    public function testOfflineLicenseCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptOfflineLicense('custom');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a subscriber reaches the license service.
     */
    public function testOfflineLicenseSubscriber(): void
    {
        $this->attemptOfflineLicense('subscriber');
    }

    /**
     * Reached guard: SystemPage::guard() capability branch (cpms_config).
     * Fails without: without that capability check a patient session reaches the license service.
     */
    public function testOfflineLicensePatientSession(): void
    {
        $this->attemptOfflineLicense('patient');
    }

    /**
     * The offline licence form renders only for a pre-activation licence status
     * (SystemPage::render decision). The integration bootstrap activates a demo
     * document, so this probe clears the stored document for the length of the
     * test transaction to reach the branch a fresh install has, answers the
     * documented dev-mode filter with false, and restores the development answer
     * afterwards.
     */
    private function renderSystemPage(string $actor): array
    {
        global $wpdb;
        // The bootstrap document is fixture data, not a role decision: without it the
        // page takes the pre-activation branch, which carries the offline entry form.
        $wpdb->query($wpdb->prepare('DELETE FROM %i', $wpdb->prefix . 'cpms_license_state'));

        wp_set_current_user($this->actors[$actor]);
        ScopeContext::clear();
        App::resetScope();
        $development = static fn (): bool => false;
        add_filter('cpms_license_dev_mode', $development, 99);

        $html   = '';
        $status = '';
        try {
            $result = $this->runHandler(static function () use (&$html, &$status): void {
                // Read the state the render itself will branch on, while the
                // development answer is still switched off for this request.
                $status = (string) App::licenseService()->statusMeta()['status'];
                ob_start();
                try {
                    SystemPage::render();
                } finally {
                    $html = (string) ob_get_clean();
                }
            });
        } finally {
            remove_filter('cpms_license_dev_mode', $development, 99);
        }
        $this->clearRequest();

        return ['result' => $result, 'html' => $html, 'status' => $status];
    }

    /**
     * Reached guard: SystemPage::render() first capability check gives the form to cpms_config.
     * Fails without: without the render guard a role without cpms_config could load the form.
     */
    public function testOfflineLicenseFormRendersForAdministrator(): void
    {
        $rendered = $this->renderSystemPage('administrator');
        self::assertFalse($rendered['result']['died'], 'the administrator reaches the system page');
        $status = $rendered['status'];
        self::assertContains(
            $status,
            [
                LicenseStatus::NOT_CONFIGURED,
                LicenseStatus::ACTIVATION_PENDING,
                LicenseStatus::ACTIVATION_GRACE,
                LicenseStatus::UNREACHABLE,
                LicenseStatus::INVALID,
                LicenseStatus::RESTRICTED,
            ],
            'the form section needs a pre-activation licence status, actual: ' . $status
        );
        self::assertStringContainsString('<h2>مجوز</h2>', $rendered['html'], 'the licence section is drawn');
        self::assertStringContainsString('name="payload_json"', $rendered['html'], 'the offline document field is rendered');
        self::assertStringContainsString('name="signature_b64"', $rendered['html'], 'the signature field is rendered');
        self::assertStringContainsString('value="cpms_license_offline"', $rendered['html'], 'the form posts to the offline licence action');
    }

    /**
     * Reached guard: SystemPage::render() first capability check (cpms_config).
     * Fails without: without the render guard a secretary could load the licence document form.
     */
    public function testOfflineLicenseFormHiddenFromSecretary(): void
    {
        $rendered = $this->renderSystemPage('secretary');
        // CPMS-20261224-059 (box D): the page guard now sends the uniform
        // explained refusal (RefusalNotice, HTTP 403) instead of the bare
        // wp_die message the other guards still use. Assert that contract
        // directly instead of the shared bare-denial helper.
        self::assertTrue($rendered['result']['died'], 'the page guard must stop the request');
        self::assertSame(403, $rendered['result']['code'], 'production sends the explained 403 refusal');
        self::assertStringContainsString('شما به این بخش دسترسی ندارید', $rendered['result']['message'], 'the refusal explains itself (RefusalNotice no_capability)');
        self::assertSame('', $rendered['result']['redirect'], 'a denied request does not reach the redirect');
        self::assertStringNotContainsString('name="payload_json"', $rendered['html'], 'no licence form reaches a denied role');
    }

    // ------------------------------------------------------------------
    // Operation 4 — uninstall-mode setting (cpms_save_delete_mode).
    // ------------------------------------------------------------------

    private function attemptDeleteMode(string $actor): void
    {
        // A stored non-default mode makes "unchanged" a real observation.
        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);
        wp_cache_delete(DeleteModeResolver::OPTION_SETTING, 'options');
        self::assertSame(DeleteModeResolver::MODE_FULL, get_option(DeleteModeResolver::OPTION_SETTING));

        $this->postAs($actor, UninstallModeAdmin::POST_ACTION, [
            'cpms_delete_mode' => DeleteModeResolver::MODE_KEEP,
            'cpms_delete_mode_word' => '',
        ]);
        $result = $this->runHandler(static function (): void {
            UninstallModeAdmin::save();
        });
        $stored = get_option(DeleteModeResolver::OPTION_SETTING);
        $this->clearRequest();

        self::assertFalse($result['died'], $actor . ' uninstall-mode save answers with a redirect, not a die');
        if (!$this->isAllowed($actor)) {
            self::assertStringContainsString(
                'cpms_delete_mode_notice=insufficient_capability',
                $result['redirect'],
                $actor . ' denial is reported as an insufficient capability, actual: ' . $result['redirect']
            );
            self::assertSame(DeleteModeResolver::MODE_FULL, $stored, $actor . ' denial leaves the stored mode untouched');

            return;
        }

        self::assertStringContainsString('cpms_delete_mode_notice=saved', $result['redirect'], $actor . ' accepted save reports success, actual: ' . $result['redirect']);
        self::assertSame(DeleteModeResolver::MODE_KEEP, $stored, $actor . ' accepted save stores the posted mode');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() capability branch.
     * Fails without: without the capability branch an anonymous visitor could store an uninstall mode.
     */
    public function testUninstallModeSettingAnonymous(): void
    {
        $this->attemptDeleteMode('anonymous');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() plus DeleteModeStore::save_setting().
     * Fails without: removing the capability branch lets a role without cpms_config change the mode.
     */
    public function testUninstallModeSettingAdministrator(): void
    {
        $this->attemptDeleteMode('administrator');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() capability branch.
     * Fails without: without the capability branch a secretary could store an uninstall mode.
     */
    public function testUninstallModeSettingSecretary(): void
    {
        $this->attemptDeleteMode('secretary');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() capability branch.
     * Fails without: without the capability branch a doctor could store an uninstall mode.
     */
    public function testUninstallModeSettingDoctor(): void
    {
        $this->attemptDeleteMode('doctor');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() capability branch.
     * Fails without: without the capability branch an accountant could store an uninstall mode.
     */
    public function testUninstallModeSettingAccountant(): void
    {
        $this->attemptDeleteMode('accountant');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() plus DeleteModeStore::save_setting().
     * Fails without: removing the capability branch lets a role without cpms_config change the mode.
     */
    public function testUninstallModeSettingManager(): void
    {
        $this->attemptDeleteMode('manager');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() capability branch.
     * Fails without: without the capability branch a custom role could store an uninstall mode.
     */
    public function testUninstallModeSettingCustomRoleWithoutCpmsCapability(): void
    {
        $this->attemptDeleteMode('custom');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() capability branch.
     * Fails without: without the capability branch a subscriber could store an uninstall mode.
     */
    public function testUninstallModeSettingSubscriber(): void
    {
        $this->attemptDeleteMode('subscriber');
    }

    /**
     * Reached guard: DeleteModeIntake::decide() capability branch.
     * Fails without: without the capability branch a patient session could store an uninstall mode.
     */
    public function testUninstallModeSettingPatientSession(): void
    {
        $this->attemptDeleteMode('patient');
    }
}
