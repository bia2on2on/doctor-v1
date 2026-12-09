<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Backup\BackupService;
use ClinicCore\Application\Backup\RestoreFileFence;
use ClinicCore\Bootstrap\App;
use ClinicCore\Infrastructure\Backup\BackupException;
use ClinicCore\Infrastructure\Backup\BackupSqlDumper;
use ClinicCore\Infrastructure\Backup\ProtectedBackupStore;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Queue\JobQueue;
use ClinicCore\Infrastructure\Security\ClientIp;
use ClinicCore\Infrastructure\Security\LoginRateLimiter;
use ClinicCore\Infrastructure\Security\RateLimiter;
use WP_UnitTestCase;

/**
 * RESTORE-P1 (steps 1-2): the prepared-restore allowlist of
 * BackupService::require_empty_restore_target() — the install-time seeds plus
 * the first page-load rows installer PROBE-9 observed pass, rows outside the
 * allowlist are refused with RESTORE_TARGET_NOT_EMPTY, and preflight reports
 * the same verdicts that restoreApply enforces.
 *
 * Restore opens only under the verified local file fence and durable barrier.
 * DDL is not used here (DML only; the WP test transaction rolls back).
 */
final class RestorePreparedEmptyTest extends WP_UnitTestCase
{
    private string $tmpBase;
    private string $filesBase;
    private string $staging;
    private BackupService $service;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();

        $this->tmpBase = sys_get_temp_dir() . '/cpms-prepared-empty-' . bin2hex(random_bytes(5));
        $this->filesBase = $this->tmpBase . '/clinic-files';
        @mkdir($this->tmpBase, 0750, true);
        @mkdir($this->filesBase, 0750, true);
        $this->staging = $this->tmpBase . '/staging';
        mkdir( $this->staging, 0700 );
        touch( $this->staging . '/.cpms-restore-staging.lock' );
        chmod( $this->staging . '/.cpms-restore-staging.lock', 0600 );

        $this->service = new BackupService(
            App::db(),
            ProtectedBackupStore::active($this->tmpBase . '/backups'),
            new BackupSqlDumper(App::db()),
            App::installationSettings(),
            App::audit(),
            App::op(),
            $this->filesBase,
            new RestoreFileFence( static fn (): array => [ '1 0 0:0 / / rw - ext4 /dev/test rw' ] ),
            $this->staging
        );

        $this->prepareFreshTarget();
    }

    protected function tearDown(): void
    {
        \ClinicCore\Settings\Settings::flushCache();
        if (function_exists('delete_option')) {
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_ENABLED);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_INTERVAL_HOURS);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_KEEP_COUNT);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_STORAGE_PATH);
            delete_option(\ClinicCore\Settings\InstallationSettings::OPTION_BACKUP_LAST_RUN_AT);
        }
        $this->rm($this->tmpBase);
        parent::tearDown();
    }

    /**
     * Cell 1 — production line: BackupService::require_empty_restore_target()
     * + has_disallowed_row() allowlist. Fresh install-time seeds pass.
     * Counterfactual: without the allowlist clauses (pre-slice zero-row rule),
     * the seed rows refuse and this cell fails.
     * Reached guard: guard returns null on the install-time seeds.
     * Fails without: the allowlist clauses or assertInstallSeedsPresent.
     */
    public function test_fresh_install_time_seeds_pass_empty_target_check(): void
    {
        $this->assertInstallSeedsPresent('fresh baseline');
        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'fresh install-time seeds must pass the empty-target check, actual=' . var_export($code, true));
    }

    /**
     * Cell 2 — production line: has_disallowed_row() cpms_clinics clause
     * (id = 1 AND slug = 'default'). An extra row in the allowlisted clinics
     * table is refused.
     * Counterfactual: without the cpms_clinics clause, the extra row passes
     * and this cell fails.
     * Reached guard: guard returns null, then RESTORE_TARGET_NOT_EMPTY with the extra row.
     * Fails without: the cpms_clinics clause.
     */
    public function test_extra_row_in_allowlisted_clinics_table_refuses(): void
    {
        $this->assertInstallSeedsPresent('baseline before extra clinic');
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline passes before the extra row, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [1, 'Extra Clinic', 'extra-clinic', 'Asia/Tehran', $now, $now]
        ));
        $extraId = (int) $wpdb->insert_id;
        $extra = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d AND slug = %s', [$extraId, 'extra-clinic']);
        $this->assertSame(1, $extra, 'fixture precondition: extra clinic row exists, actual=' . $extra . ' id=' . $extraId);
        $this->assertGreaterThan(1, $extraId, 'extra row id differs from the seed id, actual=' . $extraId);

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'extra allowlisted-table row must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell 3 — production line: has_disallowed_row() cpms_clinics clause
     * (id = 1 AND slug = 'default'). A modified seed row is refused.
     * Counterfactual: without the slug predicate, the modified seed passes
     * and this cell fails.
     * Reached guard: guard returns null, then RESTORE_TARGET_NOT_EMPTY with the modified seed.
     * Fails without: the cpms_clinics slug predicate.
     */
    public function test_modified_default_clinic_seed_refuses_empty_target(): void
    {
        $seed = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $seed, 'fixture precondition: default clinic seed exists, actual=' . $seed);
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: unmodified seed passes, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query($wpdb->prepare('UPDATE ' . $db->table('cpms_clinics') . ' SET slug = %s WHERE id = 1', ['changed-seed']));
        $modified = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['changed-seed']);
        $this->assertSame(1, $modified, 'fixture precondition: seed row modified, actual=' . $modified);

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'modified seed row must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell C7 — production line: has_disallowed_row() cpms_jobs type clause
     * (list from App::RECURRING_JOBS). A foreign job type is refused even at
     * attempts 0. Row built by this test via INSERT, not written by real code;
     * PROBE-9 saw only the 12 recurring types.
     * Counterfactual: without the type predicate the foreign job passes and
     * this cell fails.
     * Fails without: the jobs type predicate.
     * Reached guard: guard returns RESTORE_TARGET_NOT_EMPTY on the foreign job row.
     */
    public function test_c7_foreign_job_type_refuses_empty_target(): void
    {
        $this->assertInstallSeedsPresent('baseline before foreign job');
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline without foreign job, actual=' . var_export($before, true));

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_jobs') . ' (type, status, priority, attempts, run_after, created_at) VALUES (%s, %s, %d, 0, %s, %s)',
            ['oneshot.demo', 'queued', 5, $now, $now]
        ));
        $foreignId = (int) $wpdb->insert_id;
        $this->assertFixtureRowExists('cpms_jobs', $foreignId, 'C7 fixture');

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'foreign job type must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell 5 — production line: has_disallowed_row() cpms_settings key
     * clause. A settings key other than jobs.last_tick_at is refused.
     * Row built by this test via INSERT, not written by real code.
     * Counterfactual: without the key predicate the settings row passes
     * and this cell fails.
     * Fails without: the settings key predicate.
     * Reached guard: guard returns null, then RESTORE_TARGET_NOT_EMPTY with the extra key.
     */
    public function test_settings_key_other_than_tick_refuses_empty_target(): void
    {
        $baseline = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_settings') . ' WHERE `key` IS NULL OR `key` <> %s',
            ['jobs.last_tick_at']
        );
        $this->assertSame(0, $baseline, 'fixture precondition: settings keys other than jobs.last_tick_at hold zero rows, actual=' . $baseline);
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: no other settings key passes, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_settings') . ' (clinic_id, `key`, value_json, updated_at) VALUES (1, %s, %s, %s)',
            ['restorep1.extra', '"x"', $db->nowUtcSql()]
        ));
        $extraId = (int) $wpdb->insert_id;
        $this->assertFixtureRowExists('cpms_settings', $extraId, 'cell5 fixture');

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'settings key other than jobs.last_tick_at must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell 6 — production line: require_empty_restore_target() ledger skip
     * (schema_migrations compared before has_disallowed_row()). Ledger rows
     * coexist with a passing check.
     * Counterfactual: without the ledger skip, ledger rows refuse and this
     * cell fails.
     * Fails without: the schema_migrations ledger skip in require_empty_restore_target.
     * Reached guard: guard returns null beside the migration ledger rows.
     */
    public function test_migration_ledger_rows_are_exempt_from_empty_target(): void
    {
        $ledgerRow = App::db()->fetchValue('SELECT version FROM ' . App::db()->table('schema_migrations') . ' LIMIT 1');
        $this->assertNotSame(null, $ledgerRow, 'fixture precondition: migration ledger holds rows, actual=' . var_export($ledgerRow, true));
        $this->assertInstallSeedsPresent('baseline beside ledger rows');

        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'ledger rows are schema metadata, check must pass, actual=' . var_export($code, true) . ' ledger_row=' . var_export($ledgerRow, true));
    }

    /**
     * Cell 7 — production lines: restorePreflight target_prepared/schema_ok
     * (same functions as restoreApply) + restoreApply's require_empty_restore_target,
     * require_restore_schema and require_restore_host ordering.
     * Positive: fresh baseline -> preflight true/true and the fenced orchestrator applies.
     * Negative: a populated target -> preflight false and apply refuses with RESTORE_TARGET_NOT_EMPTY.
     * Reached guard: fresh apply crosses the barrier; repeat apply reaches the prepared-target refusal.
     * Fails without: the shared preflight/apply prepared-target calls or the fence/barrier lifecycle.
     */
    public function test_preflight_and_apply_share_prepared_target_verdict(): void
    {
        $backupId = $this->createArtifactOnCleanTarget();

        $pre = $this->service->restorePreflight($backupId);
        $this->assertTrue($pre['restore_safe'], 'artifact integrity, actual=' . var_export($pre['restore_safe'], true));
        $this->assertTrue(
            $pre['target_prepared'],
            sprintf('fresh baseline: preflight target_prepared, actual=%s schema_ok=%s', var_export($pre['target_prepared'], true), var_export($pre['schema_ok'], true))
        );
        $this->assertTrue($pre['schema_ok'], 'fresh baseline: preflight schema_ok, actual=' . var_export($pre['schema_ok'], true));

        try {
            $applied = $this->service->restoreApply($backupId, true);
        } catch ( BackupException $error ) {
            $this->fail(
                'Supported-fence restore apply threw '
                . get_class( $error ) . ' code=' . $error->getCode() . ' errorCode=' . $error->getErrorCode()
                . ': ' . $error->getMessage() . ' at ' . $error->getFile() . ':' . $error->getLine()
                . ( $error->getPrevious() instanceof \Throwable
                    ? ' previous=' . get_class( $error->getPrevious() ) . ' code=' . $error->getPrevious()->getCode()
                        . ' message=' . $error->getPrevious()->getMessage() . ' at ' . $error->getPrevious()->getFile() . ':' . $error->getPrevious()->getLine()
                    : '' )
            );
        }
        $this->assertSame( 'skipped_prepared_empty', $applied['safety_backup'], 'fresh baseline reaches the real fenced orchestrator' );

        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [1, 'Dirty Clinic', 'dirty-clinic', 'Asia/Tehran', $now, $now]
        ));
        $dirtyId = (int) $wpdb->insert_id;
        $dirty = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d AND slug = %s', [$dirtyId, 'dirty-clinic']);
        $this->assertSame(1, $dirty, 'fixture precondition: extra clinic row exists, actual=' . $dirty . ' id=' . $dirtyId);
        $this->assertGreaterThan(1, $dirtyId, 'dirty row id differs from the seed id, actual=' . $dirtyId);

        $pre2 = $this->service->restorePreflight($backupId);
        $this->assertFalse(
            $pre2['target_prepared'],
            sprintf('dirty target: preflight target_prepared must be false, actual=%s restore_safe=%s', var_export($pre2['target_prepared'], true), var_export($pre2['restore_safe'], true))
        );

        $dirtyCode = '';
        try {
            $this->service->restoreApply($backupId, true);
            $this->fail('apply on dirty target must refuse at the empty-target check');
        } catch (BackupException $e) {
            $dirtyCode = $e->getErrorCode();
        }
        $this->assertSame(
            'RESTORE_TARGET_NOT_EMPTY',
            $dirtyCode,
            sprintf('dirty target: apply refuses with the same verdict preflight reported, actual=%s preflight_target_prepared=%s', $dirtyCode, var_export($pre2['target_prepared'], true))
        );
    }

    /**
     * Cell C1 — activation state: two MIGRATION_START, two MIGRATION_DONE and
     * one CPMS_ACTIVATED op-log rows plus the 12 recurring jobs at status
     * queued attempts 0. Rows copied from installer PROBE-9 observation, not
     * written by real code (this test INSERTs them).
     * Production lines: has_disallowed_row() operational_logs allow-set and
     * jobs type clause. Counterfactual: without those clauses the activation
     * state refuses and this cell fails.
     * Fails without: seedActivationOpLogRows/seedQueuedRecurringJobs
     * returning their ids or the operational_logs/jobs predicates.
     * Reached guard: guard returns null with the activation fixtures.
     */
    public function test_c1_activation_state_is_prepared(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline, actual=' . var_export($baseline, true));

        $opIds = $this->seedActivationOpLogRows();
        $jobIds = $this->seedQueuedRecurringJobs();
        foreach ($opIds as $rowId) {
            $this->assertFixtureRowExists('cpms_operational_logs', $rowId, 'C1 before check');
        }
        foreach ($jobIds as $rowId) {
            $this->assertFixtureRowExists('cpms_jobs', $rowId, 'C1 before check');
        }

        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'activation state is prepared, actual=' . var_export($code, true));

        foreach ($opIds as $rowId) {
            $this->assertFixtureRowExists('cpms_operational_logs', $rowId, 'C1 after check');
        }
        foreach ($jobIds as $rowId) {
            $this->assertFixtureRowExists('cpms_jobs', $rowId, 'C1 after check');
        }
    }

    /**
     * Cell C2 — first cron tick: 12 recurring types x 3 rows (installer
     * OBSERVED 12 x 3 success rows after one tick) written through the real
     * JobQueue::enqueue/claim/complete (payload [], max_attempts 3, run_after
     * -1h, status success, attempts 1, started_at/completed_at — JobQueue.php:
     * 55-65, 95-112), plus cpms_settings jobs.last_tick_at copied from
     * App::recordTick (App.php:1189 time(), App.php:1200 set(...),
     * Settings.php:251 wp_json_encode → integer), not written by real code
     * in this cell.
     * Production lines: has_disallowed_row() jobs type clause (whatever status
     * or attempt count) and cpms_settings key clause. Counterfactual: without
     * those clauses the post-tick state refuses and this cell fails.
     * Fails without: seedPostTickState returning its enqueued ids or the
     * jobs/settings predicates.
     * Reached guard: guard returns null with the post-tick fixtures.
     */
    public function test_c2_after_tick_state_is_prepared(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline, actual=' . var_export($baseline, true));

        $jobIds = $this->seedPostTickState();
        foreach ($jobIds as $rowId) {
            $this->assertCompletedJobRow($rowId);
        }

        $tickId = App::db()->fetchValue(
            'SELECT id FROM ' . App::db()->table('cpms_settings') . ' WHERE `key` = %s',
            ['jobs.last_tick_at']
        );
        $this->assertNotSame(null, $tickId, 'fixture: jobs.last_tick_at row exists by key, actual=' . var_export($tickId, true));

        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'post-tick state is prepared, actual=' . var_export($code, true));
        foreach ($jobIds as $rowId) {
            $this->assertFixtureRowExists('cpms_jobs', $rowId, 'C2 after check');
        }
    }

    /**
     * Cell C3 — wrong-password login: one LOGIN_FAILED warning op-log row and
     * two cpms_rate_limits windows (login-ip / login-user), written through
     * the real LoginRateLimiter::recordFailure (LoginRateLimiter.php:117;
     * count_failure :158-172 with WINDOW_SEC 900 from :49, ClientIp from
     * REMOTE_ADDR per ClientIp.php:54, 32-hex HMAC user key per user_key
     * :191-195, window_id/window_sec per RateLimiter.php:24-39).
     * Production lines: has_disallowed_row() operational_logs allow-set and
     * cpms_rate_limits clause. Counterfactual: without those clauses the
     * failed-login state refuses and this cell fails.
     * Fails without: seedFailedLoginState, loginWindowProbe keys, or the
     * operational_logs allow-set and rate-limit clauses.
     * Reached guard: guard returns null with the failed-login fixtures.
     */
    public function test_c3_after_failed_login_is_prepared(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline, actual=' . var_export($baseline, true));

        $loginBefore = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_operational_logs') . ' WHERE CAST(message AS BINARY) = %s',
            ['LOGIN_FAILED']
        );
        $probe = $this->loginWindowProbe();
        $ipBefore = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['ip_key'], $probe['window_id']]
        );
        $userBefore = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['user_key'], $probe['window_id']]
        );
        $this->assertLessThan(LoginRateLimiter::MAX_PER_IP, $ipBefore, 'precondition: current-window hits for ' . $probe['ip_key'] . ' below the cap, actual=' . $ipBefore);
        $this->assertLessThan(LoginRateLimiter::MAX_PER_USERNAME, $userBefore, 'precondition: current-window hits for ' . $probe['user_key'] . ' below the cap, actual=' . $userBefore);

        $this->seedFailedLoginState();

        $loginAfter = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_operational_logs') . ' WHERE CAST(message AS BINARY) = %s',
            ['LOGIN_FAILED']
        );
        $this->assertSame($loginBefore + 1, $loginAfter, 'LOGIN_FAILED rows after = before + 1 byte-exact, before=' . $loginBefore . ' after=' . $loginAfter);
        $ipAfter = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['ip_key'], $probe['window_id']]
        );
        $this->assertSame(1, $ipAfter - $ipBefore, 'current-window hits for ' . $probe['ip_key'] . ' after = before + 1, before=' . $ipBefore . ' after=' . $ipAfter);
        $userAfter = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['user_key'], $probe['window_id']]
        );
        $this->assertSame(1, $userAfter - $userBefore, 'current-window hits for ' . $probe['user_key'] . ' after = before + 1, before=' . $userBefore . ' after=' . $userAfter);

        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'failed-login state is prepared, actual=' . var_export($code, true));
    }

    /**
     * Cell C4 — PROBE-9 accumulation: activation op-log rows, the post-tick
     * job rows and jobs.last_tick_at, and the failed-login rows together —
     * the same real-writer states as C1-C3 (JobQueue.php:55-65, 95-112;
     * App.php:1189/1200; LoginRateLimiter.php:117, 158-172; RateLimiter.php:
     * 24-39). The activation op-log rows are inserted by this test, not
     * written by real code here.
     * Production lines: the operational_logs allow-set, jobs type,
     * cpms_settings key and cpms_rate_limits clauses together.
     * Counterfactual: without one of them the combined state refuses and
     * this cell fails.
     * Fails without: the seed helpers returning their ids, loginWindowProbe
     * keys, or the four allowlist clauses.
     * Reached guard: guard returns null with the four prepared fixtures.
     */
    public function test_c4_combined_first_load_state_is_prepared(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline, actual=' . var_export($baseline, true));

        $opIds = $this->seedActivationOpLogRows();
        foreach ($opIds as $rowId) {
            $this->assertFixtureRowExists('cpms_operational_logs', $rowId, 'C4 before check');
        }
        $loginBefore = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_operational_logs') . ' WHERE CAST(message AS BINARY) = %s',
            ['LOGIN_FAILED']
        );
        $probe = $this->loginWindowProbe();
        $ipBefore = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['ip_key'], $probe['window_id']]
        );
        $userBefore = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['user_key'], $probe['window_id']]
        );
        $this->assertLessThan(LoginRateLimiter::MAX_PER_IP, $ipBefore, 'precondition: current-window hits for ' . $probe['ip_key'] . ' below the cap, actual=' . $ipBefore);
        $this->assertLessThan(LoginRateLimiter::MAX_PER_USERNAME, $userBefore, 'precondition: current-window hits for ' . $probe['user_key'] . ' below the cap, actual=' . $userBefore);

        $jobIds = $this->seedPostTickState();
        foreach ($jobIds as $rowId) {
            $this->assertCompletedJobRow($rowId);
        }
        $this->seedFailedLoginState();

        $loginAfter = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_operational_logs') . ' WHERE CAST(message AS BINARY) = %s',
            ['LOGIN_FAILED']
        );
        $this->assertSame($loginBefore + 1, $loginAfter, 'combined state LOGIN_FAILED after = before + 1, before=' . $loginBefore . ' after=' . $loginAfter);
        $ipAfter = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['ip_key'], $probe['window_id']]
        );
        $this->assertSame(1, $ipAfter - $ipBefore, 'current-window hits for ' . $probe['ip_key'] . ' after = before + 1, before=' . $ipBefore . ' after=' . $ipAfter);
        $userAfter = (int) App::db()->fetchValue(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . App::db()->table('cpms_rate_limits') . ' WHERE window_key = %s AND window_id = %d',
            [$probe['user_key'], $probe['window_id']]
        );
        $this->assertSame(1, $userAfter - $userBefore, 'current-window hits for ' . $probe['user_key'] . ' after = before + 1, before=' . $userBefore . ' after=' . $userAfter);

        $code = $this->invokeEmptyCheck();
        $this->assertNull($code, 'combined first-load state is prepared, actual=' . var_export($code, true));
        foreach ($opIds as $rowId) {
            $this->assertFixtureRowExists('cpms_operational_logs', $rowId, 'C4 after check');
        }
        foreach ($jobIds as $rowId) {
            $this->assertFixtureRowExists('cpms_jobs', $rowId, 'C4 after check');
        }
    }

    /**
     * Cell C5 — production line: has_disallowed_row() operational_logs
     * allow-set. An operational-log message outside MIGRATION_START,
     * MIGRATION_DONE, CPMS_ACTIVATED, PHASE2_TZ_DIVERGENCE and LOGIN_FAILED
     * is refused. Row built by this test via INSERT, not written by real code;
     * PROBE-9 saw no such row.
     * Counterfactual: without the allow-set the other message passes and
     * this cell fails.
     * Fails without: the operational_logs allow-set predicate.
     * Reached guard: guard returns RESTORE_TARGET_NOT_EMPTY with the extra message.
     */
    public function test_c5_other_oplog_message_refuses_empty_target(): void
    {
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: allowlisted messages pass, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_operational_logs') . ' (level, message, created_at) VALUES (%s, %s, %s)',
            ['info', 'BACKUP_CREATED', $db->nowUtcSql()]
        ));
        $otherId = (int) $wpdb->insert_id;
        $this->assertFixtureRowExists('cpms_operational_logs', $otherId, 'C5 fixture');

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'other op-log message must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell C6 — production line: has_disallowed_row() cpms_settings key
     * clause. A settings key other than jobs.last_tick_at is refused.
     * Row built by this test via INSERT, not written by real code; PROBE-9
     * saw only jobs.last_tick_at.
     * Counterfactual: without the key predicate the other settings row passes and
     * this cell fails.
     * Fails without: the settings key predicate.
     * Reached guard: guard returns RESTORE_TARGET_NOT_EMPTY with the extra key.
     */
    public function test_c6_other_settings_key_refuses_empty_target(): void
    {
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline without extra key, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_settings') . ' (clinic_id, `key`, value_json, updated_at) VALUES (1, %s, %s, %s)',
            ['clinic.theme', '"dark"', $db->nowUtcSql()]
        ));
        $otherId = (int) $wpdb->insert_id;
        $this->assertFixtureRowExists('cpms_settings', $otherId, 'C6 fixture');

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'other settings key must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell R1 — refusal kept from the fix-round brief: an audit row outside
     * the ledger is refused (default branch). Row built by this test via
     * INSERT, not written by real code; PROBE-9 saw no audit row on the
     * browsed pages.
     * Counterfactual: widening the default branch lets the audit row pass and
     * this cell fails.
     * Fails without: the default branch of has_disallowed_row.
     * Reached guard: guard returns RESTORE_TARGET_NOT_EMPTY with the audit row.
     */
    public function test_r1_audit_row_refuses_empty_target(): void
    {
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline without audit row, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $hash = str_repeat('0', 64);
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_audit_logs') . ' (clinic_id, actor_role, action, resource_type, prev_hash, row_hash, created_at) VALUES (%d, %s, %s, %s, %s, %s, %s)',
            [1, 'system', 'TEST_STAND_IN', 'backup', $hash, $hash, $db->nowUtcSql()]
        ));
        $auditId = (int) $wpdb->insert_id;
        $this->assertFixtureRowExists('cpms_audit_logs', $auditId, 'R1 fixture');

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'audit row must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell R2 — refusal kept from the fix-round brief: a registered license
     * document (cpms_license_state) is refused (default branch); restore must
     * happen before license registration. Row built by this test via INSERT,
     * not written by real code; PROBE-9 registered no license document.
     * Counterfactual: widening the default branch lets license state pass and
     * this cell fails.
     * Fails without: the default branch of has_disallowed_row.
     * Reached guard: guard returns RESTORE_TARGET_NOT_EMPTY with the license row.
     */
    public function test_r2_license_state_refuses_empty_target(): void
    {
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline without license document, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_license_state') . ' (license_id, install_id, updated_at) VALUES (%s, %s, %s)',
            ['probe9-stand-in', 'restorep1fixinstallid0000000000', $db->nowUtcSql()]
        ));
        $stateId = (int) $wpdb->insert_id;
        $this->assertFixtureRowExists('cpms_license_state', $stateId, 'R2 fixture');

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'license state row must refuse, actual=' . var_export($code, true));
    }

    /**
     * Cell R3 — refusal kept from the fix-round brief: a business row
     * (cpms_patients) is refused (default branch). Row built by this test
     * via INSERT, not written by real code; PROBE-9 created no patient.
     * Counterfactual: widening the default branch lets the business row pass
     * and this cell fails.
     * Fails without: the default branch of has_disallowed_row.
     * Reached guard: guard returns RESTORE_TARGET_NOT_EMPTY with the business row.
     */
    public function test_r3_business_row_refuses_empty_target(): void
    {
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline without business row, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_patients') . ' (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %s)',
            [1, 'FIX1-P001', 'Stand', 'In', '09120000001', 'active', $now, $now]
        ));
        $patientId = (int) $wpdb->insert_id;
        $this->assertFixtureRowExists('cpms_patients', $patientId, 'R3 fixture');

        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'business row must refuse, actual=' . var_export($code, true));
    }

    /**
     * INSERT two MIGRATION_START, two MIGRATION_DONE and one CPMS_ACTIVATED
     * rows (PROBE-9 counts scaled to representatives) and return their ids.
     */
    private function seedActivationOpLogRows(): array
    {
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $ids = [];
        $counts = ['MIGRATION_START' => 2, 'MIGRATION_DONE' => 2, 'CPMS_ACTIVATED' => 1];
        foreach ($counts as $message => $count) {
            for ($i = 0; $i < $count; $i++) {
                $wpdb->query($wpdb->prepare(
                    'INSERT INTO ' . $db->table('cpms_operational_logs') . ' (level, message, created_at) VALUES (%s, %s, %s)',
                    ['info', $message, $now]
                ));
                $ids[] = (int) $wpdb->insert_id;
            }
        }
        return $ids;
    }

    /** INSERT the 12 recurring jobs as activation leaves them (queued, attempts 0) and return their ids. */
    private function seedQueuedRecurringJobs(): array
    {
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $ids = [];
        foreach (App::RECURRING_JOBS as $type => $priority) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO ' . $db->table('cpms_jobs') . ' (type, status, priority, attempts, run_after, created_at) VALUES (%s, %s, %d, 0, %s, %s)',
                [$type, 'queued', (int) $priority, $now, $now]
            ));
            $ids[] = (int) $wpdb->insert_id;
        }
        return $ids;
    }

    /**
     * Build the post-tick state with the real job writer: JobQueue::enqueue /
     * claim / complete per row (payload [], max_attempts 3, run_after -1h,
     * status success, attempts 1, started_at/completed_at — JobQueue.php:55-65
     * and 95-112), 3 rows per recurring type (installer OBSERVED 12 x 3 after
     * one tick), plus jobs.last_tick_at copied from App::recordTick
     * (App.php:1189 time(), App.php:1200 set('jobs.last_tick_at', $now),
     * Settings.php:251 wp_json_encode → integer value), not written by real
     * code in this cell. Returns the enqueued ids; the claim loop keeps
     * claiming/completing until that enqueued id is completed, so callers
     * can assert each of their own jobs by id.
     */
    private function seedPostTickState(): array
    {
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $queue = new JobQueue($db, new OpLogger($db));
        $ids = [];
        foreach (App::RECURRING_JOBS as $type => $priority) {
            for ($i = 0; $i < 3; $i++) {
                $enqueued = $queue->enqueue($type, [], new \DateTimeImmutable('-1 hour', new \DateTimeZone('UTC')), (int) $priority, 3);
                $ids[] = $enqueued;
                for ($guard = 0; $guard < 100; $guard++) {
                    $claimed = $queue->claim('restore-p1-fix4');
                    if ($claimed === null) {
                        break;
                    }
                    $queue->complete((int) $claimed['id']);
                    if ((int) $claimed['id'] === $enqueued) {
                        break;
                    }
                }
            }
        }
        $tick = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_settings') . ' WHERE `key` = %s', ['jobs.last_tick_at']);
        if ($tick === 0) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO ' . $db->table('cpms_settings') . ' (clinic_id, `key`, value_json, updated_at) VALUES (1, %s, %s, %s)',
                ['jobs.last_tick_at', (string) json_encode((int) time()), $now]
            ));
        }
        return $ids;
    }

    /**
     * Assert one fixture row is present, selected by its own primary key id.
     * Fails without: the helper or inline insert that produced the id.
     */
    private function assertFixtureRowExists(string $table, int $rowId, string $label): void
    {
        $found = App::db()->fetchValue('SELECT id FROM ' . App::db()->table($table) . ' WHERE id = %d', [$rowId]);
        $this->assertNotSame(null, $found, $label . ': fixture row exists by id ' . $rowId . ', actual=' . var_export($found, true));
    }

    /**
     * Assert the enqueued job's own row, selected by the id enqueue returned:
     * status success, attempts 1, payload [], max_attempts 3, started_at and
     * completed_at present.
     */
    private function assertCompletedJobRow(int $jobId): void
    {
        $job = App::db()->fetchRow(
            'SELECT status, attempts, payload_json, max_attempts, started_at, completed_at FROM ' . App::db()->table('cpms_jobs') . ' WHERE id = %d',
            [$jobId]
        );
        $this->assertIsArray($job, 'enqueued job row exists by id, actual=' . var_export($job, true));
        $this->assertSame('success', (string) ($job['status'] ?? ''), 'job status, actual=' . var_export($job['status'] ?? null, true));
        $this->assertSame(1, (int) ($job['attempts'] ?? -1), 'job attempts, actual=' . var_export($job['attempts'] ?? null, true));
        $this->assertSame('[]', (string) ($job['payload_json'] ?? ''), 'job payload_json, actual=' . var_export($job['payload_json'] ?? null, true));
        $this->assertSame(3, (int) ($job['max_attempts'] ?? -1), 'job max_attempts, actual=' . var_export($job['max_attempts'] ?? null, true));
        $this->assertNotNull($job['started_at'] ?? null, 'job started_at, actual=' . var_export($job['started_at'] ?? null, true));
        $this->assertNotNull($job['completed_at'] ?? null, 'job completed_at, actual=' . var_export($job['completed_at'] ?? null, true));
    }

    /**
     * Write the failed-login state with the real writer:
     * LoginRateLimiter::recordFailure (LoginRateLimiter.php:117) →
     * count_failure :158-172 hits login-ip (ClientIp from REMOTE_ADDR,
     * ClientIp.php:54) and login-user (32-hex HMAC key, user_key :191-195)
     * with WINDOW_SEC 900 (:49), window_id/window_sec per RateLimiter.php:24-39,
     * and records the LOGIN_FAILED warning (:171, record :245-252).
     */
    private function seedFailedLoginState(): void
    {
        $db = App::db();
        $prev = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        try {
            $limiter = new LoginRateLimiter(new RateLimiter($db), new OpLogger($db));
            $limiter->recordFailure('stand-in-user');
        } finally {
            if ($prev === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $prev;
            }
        }
    }

    /**
     * Exact current-window rate-limit keys the login writer touches:
     * 'login-ip:' . ClientIp::resolve() under REMOTE_ADDR 203.0.113.9 and
     * 'login-user:' . LoginRateLimiter::user_key('stand-in-user') invoked
     * through reflection on the private production function, with the window
     * id intdiv(time(), WINDOW_SEC) exactly as RateLimiter::hit computes it
     * (RateLimiter.php:29; LoginRateLimiter.php:158-182).
     * Fails without: ClientIp::resolve, LoginRateLimiter::user_key or the
     * REMOTE_ADDR fixture.
     *
     * @return array{ip_key: string, user_key: string, window_id: int}
     */
    private function loginWindowProbe(): array
    {
        $prev = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $ip = ClientIp::resolve();
        if ($prev === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $prev;
        }
        $this->assertSame('203.0.113.9', (string) $ip, 'fixture IP as ClientIp::resolve sees it, actual=' . var_export($ip, true));
        $probe = new LoginRateLimiter(new RateLimiter(App::db()), new OpLogger(App::db()));
        $userKey = (new \ReflectionMethod(LoginRateLimiter::class, 'user_key'))->invoke($probe, 'stand-in-user');
        return [
            'ip_key' => 'login-ip:' . (string) $ip,
            'user_key' => 'login-user:' . (string) $userKey,
            'window_id' => intdiv(time(), LoginRateLimiter::WINDOW_SEC),
        ];
    }

    /**
     * Cell R4 — case/space blindness: a seed clinic slug `DEFAULT` and an
     * operational-log message `login_failed` must both refuse because the
     * seed and allowlist comparisons run through CAST(... AS BINARY). The
     * state is built by INSERT/UPDATE in this test, not written by real code.
     * Counterfactual: without the byte-exact casts each row compares equal
     * to its allowed literal and this cell fails.
     * Reached guard: guard alternates null and RESTORE_TARGET_NOT_EMPTY across both R4 variants.
     * Fails without: the byte-exact casts on the clinics slug and op-log message predicates.
     */
    public function test_r4_case_variant_rows_refuse_empty_target(): void
    {
        $before = $this->invokeEmptyCheck();
        $this->assertNull($before, 'positive control: baseline passes, actual=' . var_export($before, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query('UPDATE ' . $db->table('cpms_clinics') . " SET slug = 'DEFAULT' WHERE id = 1");
        $variant = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['DEFAULT']);
        $this->assertSame(1, $variant, 'fixture precondition: DEFAULT slug row exists, actual=' . $variant);
        $codeSlug = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $codeSlug, 'seed slug DEFAULT must refuse, actual=' . var_export($codeSlug, true));

        $wpdb->query('UPDATE ' . $db->table('cpms_clinics') . " SET slug = 'default' WHERE id = 1");
        $reverted = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $reverted, 'fixture: seed slug restored, actual=' . $reverted);
        $clean = $this->invokeEmptyCheck();
        $this->assertNull($clean, 'positive control after slug revert, actual=' . var_export($clean, true));

        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_operational_logs') . ' (level, message, created_at) VALUES (%s, %s, %s)',
            ['warning', 'login_failed', $db->nowUtcSql()]
        ));
        $msgId = (int) $wpdb->insert_id;
        $msgRow = App::db()->fetchValue('SELECT message FROM ' . $db->table('cpms_operational_logs') . ' WHERE id = %d', [$msgId]);
        $this->assertSame('login_failed', (string) $msgRow, 'fixture: inserted row read back by its id, actual=' . var_export($msgRow, true));
        $codeMsg = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $codeMsg, 'message login_failed must refuse, actual=' . var_export($codeMsg, true));
    }

    /**
     * Predicate: cpms_clinics.slug = 'default'. Fixture variant: id 1 slug
     * DEFAULT via UPDATE (the unique key blocks a second row).
     * Removing CAST(... AS BINARY) from the clinics slug predicate makes
     * this test fail because ordinary = matches DEFAULT against the 'default'
     * literal under utf8mb4_unicode_ci, so the variant passes and the refusal
     * assert fails. State built by UPDATE in this test, not written by real code.
     * Reached guard: guard returns null, RESTORE_TARGET_NOT_EMPTY on the variant, null after restore.
     * Fails without: the clinics slug predicate's CAST.
     */
    public function test_predicate_clinics_slug_refuses_case_variant(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline passes, actual=' . var_export($baseline, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query('UPDATE ' . $db->table('cpms_clinics') . " SET slug = 'DEFAULT' WHERE id = 1");
        $ciMatch = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $ciMatch, 'ordinary = matches the variant under the column collation, actual=' . $ciMatch);
        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'clinics slug variant must refuse, actual=' . var_export($code, true));

        $wpdb->query('UPDATE ' . $db->table('cpms_clinics') . " SET slug = 'default' WHERE id = 1");
        $restored = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $restored, 'seed slug restored, actual=' . $restored);
        $again = $this->invokeEmptyCheck();
        $this->assertNull($again, 'baseline accepted after restore, actual=' . var_export($again, true));
    }

    /**
     * Predicate: cpms_organizations.slug = 'default'. Fixture variant: id 1
     * slug DEFAULT via UPDATE (the unique key blocks a second row).
     * Removing CAST(... AS BINARY) from the organizations slug predicate
     * makes this test fail because ordinary = matches DEFAULT against the
     * 'default' literal under utf8mb4_unicode_ci, so the variant passes and
     * the refusal assert fails. State built by UPDATE in this test, not
     * written by real code.
     * Reached guard: guard returns null, RESTORE_TARGET_NOT_EMPTY on the variant, null after restore.
     * Fails without: the organizations slug predicate's CAST.
     */
    public function test_predicate_organizations_slug_refuses_case_variant(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline passes, actual=' . var_export($baseline, true));

        global $wpdb;
        $db = App::db();
        $wpdb->query('UPDATE ' . $db->table('cpms_organizations') . " SET slug = 'DEFAULT' WHERE id = 1");
        $ciMatch = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_organizations') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $ciMatch, 'ordinary = matches the variant under the column collation, actual=' . $ciMatch);
        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'organizations slug variant must refuse, actual=' . var_export($code, true));

        $wpdb->query('UPDATE ' . $db->table('cpms_organizations') . " SET slug = 'default' WHERE id = 1");
        $restored = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_organizations') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $restored, 'seed slug restored, actual=' . $restored);
        $again = $this->invokeEmptyCheck();
        $this->assertNull($again, 'baseline accepted after restore, actual=' . var_export($again, true));
    }

    /**
     * Predicate: cpms_locations.slug = 'main'. Fixture variant: the seed row
     * updated to a trailing space form `main ` (VARCHAR stores it; the
     * unique key blocks a second row).
     * Removing CAST(... AS BINARY) from the locations slug predicate makes
     * this test fail because ordinary = matches `main ` against 'main' under
     * the PAD SPACE collation utf8mb4_unicode_ci, so the variant passes and
     * the refusal assert fails. State built by UPDATE in this test, not
     * written by real code.
     * Fails without: the locations slug predicate's CAST.
     * Reached guard: guard returns null, RESTORE_TARGET_NOT_EMPTY on the variant, null after restore.
     */
    public function test_predicate_locations_slug_refuses_case_variant(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline passes, actual=' . var_export($baseline, true));

        global $wpdb;
        $db = App::db();
        $locId = (int) $db->fetchValue('SELECT id FROM ' . $db->table('cpms_locations') . ' WHERE slug = %s', ['main']);
        $wpdb->query($wpdb->prepare('UPDATE ' . $db->table('cpms_locations') . ' SET slug = %s WHERE id = %d', ['main ', $locId]));
        $ciMatch = $db->fetchValue('SELECT id FROM ' . $db->table('cpms_locations') . ' WHERE id = %d AND slug = %s', [$locId, 'main']);
        $this->assertNotSame(null, $ciMatch, 'ordinary = matches the trailing-space variant under the column collation, id=' . $locId . ' actual=' . var_export($ciMatch, true));
        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'locations slug variant must refuse, actual=' . var_export($code, true));

        $wpdb->query($wpdb->prepare('UPDATE ' . $db->table('cpms_locations') . ' SET slug = %s WHERE id = %d', ['main', $locId]));
        $restored = $db->fetchValue('SELECT id FROM ' . $db->table('cpms_locations') . ' WHERE id = %d AND slug = %s', [$locId, 'main']);
        $this->assertNotSame(null, $restored, 'seed slug restored, id=' . $locId . ' actual=' . var_export($restored, true));
        $again = $this->invokeEmptyCheck();
        $this->assertNull($again, 'baseline accepted after restore, actual=' . var_export($again, true));
    }

    /**
     * Predicate: cpms_operational_logs message allow-set. Fixture variants,
     * one row at a time: `login_failed` (case variant of the allowlisted
     * LOGIN_FAILED) and `migration_start` (allowlisted legal message in
     * other case), each inserted as its own row and removed by its id.
     * Removing CAST(... AS BINARY) from the operational_logs message
     * predicate makes this test fail because ordinary = matches each variant
     * against its allowlisted literal under utf8mb4_unicode_ci, so the
     * variant passes and the refusal assert fails. State built by INSERT in
     * this test, not written by real code.
     * Reached guard: guard returns null, RESTORE_TARGET_NOT_EMPTY on each variant, null after removal.
     * Fails without: the operational_logs message predicate's CAST.
     */
    public function test_predicate_operational_logs_message_refuses_case_variant(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline passes, actual=' . var_export($baseline, true));

        global $wpdb;
        $db = App::db();
        $variants = ['login_failed' => 'LOGIN_FAILED', 'migration_start' => 'MIGRATION_START'];
        foreach ($variants as $variant => $allowed) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO ' . $db->table('cpms_operational_logs') . ' (level, message, created_at) VALUES (%s, %s, %s)',
                ['warning', $variant, $db->nowUtcSql()]
            ));
            $rowId = (int) $wpdb->insert_id;
            $ciMatch = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_operational_logs') . ' WHERE id = %d AND message = %s', [$rowId, $allowed]);
            $this->assertSame(1, $ciMatch, 'ordinary = matches variant ' . $variant . ' under the column collation, actual=' . $ciMatch);
            $code = $this->invokeEmptyCheck();
            $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'message variant ' . $variant . ' must refuse, actual=' . var_export($code, true));
            $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_operational_logs') . ' WHERE id = %d', [$rowId]));
        }
        $again = $this->invokeEmptyCheck();
        $this->assertNull($again, 'baseline accepted after removing the variants, actual=' . var_export($again, true));
    }

    /**
     * Predicate: cpms_settings key = 'jobs.last_tick_at'. Fixture variant:
     * the legal tick row updated to JOBS.LAST_TICK_AT (the unique key
     * (clinic_id, key) blocks a second row).
     * Removing CAST(... AS BINARY) from the settings key predicate makes
     * this test fail because ordinary = matches JOBS.LAST_TICK_AT against
     * 'jobs.last_tick_at' under utf8mb4_unicode_ci, so the variant passes
     * and the refusal assert fails. State built by INSERT/UPDATE in this
     * test, not written by real code.
     * Fails without: the settings key predicate's CAST.
     * Reached guard: guard returns null, RESTORE_TARGET_NOT_EMPTY on the variant, null after restore.
     */
    public function test_predicate_settings_key_refuses_case_variant(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline passes, actual=' . var_export($baseline, true));

        global $wpdb;
        $db = App::db();
        $tickId = $db->fetchValue('SELECT id FROM ' . $db->table('cpms_settings') . ' WHERE `key` = %s', ['jobs.last_tick_at']);
        if ($tickId === null) {
            $wpdb->query($wpdb->prepare(
                'INSERT INTO ' . $db->table('cpms_settings') . ' (clinic_id, `key`, value_json, updated_at) VALUES (1, %s, %s, %s)',
                ['jobs.last_tick_at', (string) json_encode((int) time()), $db->nowUtcSql()]
            ));
            $tickId = $db->fetchValue('SELECT id FROM ' . $db->table('cpms_settings') . ' WHERE `key` = %s', ['jobs.last_tick_at']);
        }
        $this->assertNotSame(null, $tickId, 'fixture: tick key row exists by id, actual=' . var_export($tickId, true));
        $legal = $this->invokeEmptyCheck();
        $this->assertNull($legal, 'positive control: legal tick key passes, actual=' . var_export($legal, true));

        $wpdb->query($wpdb->prepare('UPDATE ' . $db->table('cpms_settings') . ' SET `key` = %s WHERE `key` = %s', ['JOBS.LAST_TICK_AT', 'jobs.last_tick_at']));
        $ciMatch = $db->fetchValue('SELECT id FROM ' . $db->table('cpms_settings') . ' WHERE id = %d AND `key` = %s', [$tickId, 'jobs.last_tick_at']);
        $this->assertNotSame(null, $ciMatch, 'ordinary = matches the key variant under the column collation, id=' . var_export($tickId, true) . ' actual=' . var_export($ciMatch, true));
        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'settings key variant must refuse, actual=' . var_export($code, true));

        $wpdb->query($wpdb->prepare('UPDATE ' . $db->table('cpms_settings') . ' SET `key` = %s WHERE `key` = %s', ['jobs.last_tick_at', 'JOBS.LAST_TICK_AT']));
        $restored = $db->fetchValue('SELECT id FROM ' . $db->table('cpms_settings') . ' WHERE id = %d AND `key` = %s', [$tickId, 'jobs.last_tick_at']);
        $this->assertNotSame(null, $restored, 'tick key restored, id=' . var_export($tickId, true) . ' actual=' . var_export($restored, true));
        $again = $this->invokeEmptyCheck();
        $this->assertNull($again, 'baseline accepted after restore, actual=' . var_export($again, true));
    }

    /**
     * Predicate: cpms_jobs type IN the App::RECURRING_JOBS list. Fixture
     * variant: a legal holds.expire row updated to HOLDS.EXPIRE.
     * Removing CAST(... AS BINARY) from the jobs type predicate makes this
     * test fail because ordinary = matches HOLDS.EXPIRE against
     * 'holds.expire' under utf8mb4_unicode_ci, so the variant passes and the
     * refusal assert fails. State built by INSERT/UPDATE in this test, not
     * written by real code.
     * Reached guard: guard returns null, RESTORE_TARGET_NOT_EMPTY on the variant, null after restore.
     * Fails without: the jobs type predicate's CAST.
     */
    public function test_predicate_jobs_type_refuses_case_variant(): void
    {
        $baseline = $this->invokeEmptyCheck();
        $this->assertNull($baseline, 'positive control: prepared baseline passes, actual=' . var_export($baseline, true));

        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_jobs') . ' (type, status, priority, attempts, run_after, created_at) VALUES (%s, %s, %d, 0, %s, %s)',
            ['holds.expire', 'queued', 10, $now, $now]
        ));
        $jobId = (int) $wpdb->insert_id;
        $legal = $this->invokeEmptyCheck();
        $this->assertNull($legal, 'positive control: legal recurring job passes, actual=' . var_export($legal, true));

        $wpdb->query('UPDATE ' . $db->table('cpms_jobs') . " SET type = 'HOLDS.EXPIRE' WHERE id = " . $jobId);
        $ciMatch = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_jobs') . ' WHERE id = %d AND type = %s', [$jobId, 'holds.expire']);
        $this->assertSame(1, $ciMatch, 'ordinary = matches the type variant under the column collation, actual=' . $ciMatch);
        $code = $this->invokeEmptyCheck();
        $this->assertSame('RESTORE_TARGET_NOT_EMPTY', $code, 'jobs type variant must refuse, actual=' . var_export($code, true));

        $wpdb->query('UPDATE ' . $db->table('cpms_jobs') . " SET type = 'holds.expire' WHERE id = " . $jobId);
        $restored = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_jobs') . ' WHERE id = %d AND type = %s', [$jobId, 'holds.expire']);
        $this->assertSame(1, $restored, 'job type restored, actual=' . $restored);
        $again = $this->invokeEmptyCheck();
        $this->assertNull($again, 'baseline accepted after restore, actual=' . var_export($again, true));
    }

    /** Fixture-existence proof for the install-time seed rows of the allowlist. */
    private function assertInstallSeedsPresent(string $where): void
    {
        $db = App::db();
        $clinics = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_clinics') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $clinics, $where . ': default clinic seed, actual=' . $clinics);
        $orgs = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_organizations') . ' WHERE id = 1 AND slug = %s', ['default']);
        $this->assertSame(1, $orgs, $where . ': default organization seed, actual=' . $orgs);
        $locId = $db->fetchValue('SELECT id FROM ' . $db->table('cpms_locations') . ' WHERE slug = %s', ['main']);
        $this->assertNotSame(null, $locId, $where . ': main location seed, actual=' . var_export($locId, true));
        $license = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_license_install') . ' WHERE id = 1');
        $this->assertSame(1, $license, $where . ': license install seed, actual=' . $license);
        $audit = (int) $db->fetchValue('SELECT COUNT(*) FROM ' . $db->table('cpms_audit_seq') . ' WHERE id = 1');
        $this->assertSame(1, $audit, $where . ': audit guard seed, actual=' . $audit);
    }

    /**
     * Fresh-install shape inside this test's transaction: install-time seeds
     * and the allowlisted first-load rows (migration/activation op-log
     * messages, jobs.last_tick_at, recurring jobs, rate-limit windows) stay;
     * rows a new installer does not have yet (bootstrap license document,
     * audit rows, other op-log messages, other settings keys, foreign job
     * types) are deleted. The WP test transaction rolls the deletion back at
     * teardown; no test needs an allowed row deleted.
     */
    private function prepareFreshTarget(): void
    {
        global $wpdb;
        $db = App::db();
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $db->fetch_all_strict(
            'SELECT TABLE_NAME AS table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            [ $db->esc_like( $db->table( '' ) ) . '%' ]
        );
        foreach ($tables as $row) {
            $table = (string) $row['table_name'];
            if ($table === $db->table('schema_migrations')) {
                continue;
            }
            if ($table === $db->table('cpms_clinics')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE NOT (id = 1 AND slug = \'default\')');
                continue;
            }
            if ($table === $db->table('cpms_organizations')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE NOT (id = 1 AND slug = \'default\')');
                continue;
            }
            if ($table === $db->table('cpms_locations')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE slug IS NULL OR slug <> \'main\'');
                continue;
            }
            if ($table === $db->table('cpms_license_install')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE id <> 1');
                continue;
            }
            if ($table === $db->table('cpms_audit_seq')) {
                $wpdb->query('DELETE FROM `' . $table . '` WHERE id <> 1');
                continue;
            }
            if ($table === $db->table('cpms_operational_logs')) {
                $messages = ['MIGRATION_START', 'MIGRATION_DONE', 'CPMS_ACTIVATED', 'PHASE2_TZ_DIVERGENCE', 'LOGIN_FAILED'];
                $in_m = implode(', ', array_fill(0, count($messages), '%s'));
                $wpdb->query($wpdb->prepare(
                    'DELETE FROM `' . $table . '` WHERE message IS NULL OR message NOT IN (' . $in_m . ')',
                    $messages
                ));
                continue;
            }
            if ($table === $db->table('cpms_settings')) {
                $wpdb->query($wpdb->prepare('DELETE FROM `' . $table . '` WHERE `key` IS NULL OR `key` <> %s', ['jobs.last_tick_at']));
                continue;
            }
            if ($table === $db->table('cpms_rate_limits')) {
                continue;
            }
            if ($table === $db->table('cpms_jobs')) {
                $types = array_keys(App::RECURRING_JOBS);
                $in = implode(', ', array_fill(0, count($types), '%s'));
                $wpdb->query($wpdb->prepare(
                    'DELETE FROM `' . $table . '` WHERE type IS NULL OR type NOT IN (' . $in . ')',
                    $types
                ));
                continue;
            }
            $wpdb->query('DELETE FROM `' . $table . '`');
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS = 1');
        \ClinicCore\Settings\Settings::flushCache();
    }

    /** Invoke the production empty-target check; null = pass, string = BackupException error code. */
    private function invokeEmptyCheck(): ?string
    {
        $method = new \ReflectionMethod(BackupService::class, 'require_empty_restore_target');
        $method->setAccessible(true);
        try {
            $method->invoke($this->service);

            return null;
        } catch (BackupException $e) {
            return $e->getErrorCode();
        }
    }

    /**
     * Build a real backup artifact on disk, then remove only the rows this
     * helper created (temp org/clinic/settings plus the audit and op-log rows
     * the backup wrote), leaving the install-time baseline untouched so
     * preflight/apply run against a clean prepared target.
     */
    private function createArtifactOnCleanTarget(): string
    {
        global $wpdb;
        $db = App::db();
        $now = $db->nowUtcSql();
        $maxAudit = (int) $db->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_audit_logs'));
        $maxOp = (int) $db->fetchValue('SELECT COALESCE(MAX(id), 0) FROM ' . $db->table('cpms_operational_logs'));
        $orgSlug = 'restorep1-org-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_organizations') . ' (name, slug, status, created_at, updated_at) VALUES (%s, %s, %s, %s, %s)',
            ['RestoreP1 Org', $orgSlug, 'active', $now, $now]
        ));
        $orgId = (int) $wpdb->insert_id;
        $clinicSlug = 'restorep1-clinic-' . bin2hex(random_bytes(4));
        $wpdb->query($wpdb->prepare(
            'INSERT INTO ' . $db->table('cpms_clinics') . ' (organization_id, name, slug, timezone, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s)',
            [$orgId, 'RestoreP1 Clinic', $clinicSlug, 'Asia/Tehran', $now, $now]
        ));
        $clinicId = (int) $wpdb->insert_id;
        App::settingsFactory()->forClinic($clinicId)->set('files.storage_path', $this->filesBase);
        // The install-time seed clinic 1 has no files.storage_path row, so the
        // backup enumerates the shared default root (PrivateStorageLocation
        // path 'clinic-files' under ABSPATH) for it. Other integration tests
        // leave files of clinics that do not exist in this database there, and
        // restore refuses those ids. Point clinic 1 at a per-test empty root
        // while the artifact is created, then drop that row again.
        $seedFilesBase = $this->tmpBase . '/clinic-files-seed';
        @mkdir($seedFilesBase, 0750, true);
        App::settingsFactory()->forClinic(1)->set('files.storage_path', $seedFilesBase);
        \ClinicCore\Settings\Settings::flushCache();
        $fileDir = $this->filesBase . '/' . $clinicId . '/a3';
        @mkdir($fileDir, 0750, true);
        file_put_contents($fileDir . '/' . str_repeat('c', 32) . '.pdf', 'restore-p1-artifact');

        $meta = $this->service->createBackup('restore-p1-cell7');
        $backupId = (string) $meta['backup_id'];
        $this->assertNotEmpty($backupId, 'artifact created for cell 7');

        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_audit_logs') . ' WHERE id > %d', [$maxAudit]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_operational_logs') . ' WHERE id > %d', [$maxOp]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d', [$clinicId]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_settings') . ' WHERE clinic_id = %d AND `key` = %s', [1, 'files.storage_path']));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_clinics') . ' WHERE id = %d', [$clinicId]));
        $wpdb->query($wpdb->prepare('DELETE FROM ' . $db->table('cpms_organizations') . ' WHERE id = %d', [$orgId]));
        \ClinicCore\Settings\Settings::flushCache();

        return $backupId;
    }

    private function rm(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($path);
    }
}
