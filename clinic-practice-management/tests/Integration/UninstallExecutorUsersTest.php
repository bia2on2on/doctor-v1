<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Application\Uninstall\DeleteTargets;
use ClinicCore\Application\Uninstall\UninstallExecutor;
use WP_UnitTestCase;

require_once __DIR__ . '/RealTableMigrations.php';

/**
 * T7 — کاربران در حالت کامل (D5d) + منشأ (F4).
 *
 * حذف فقط برای کاربری که خودِ افزونه در زمانِ ساختِ حساب منشأ را ثبت کرده
 * (ردیف پیوند در جدول بیمار)، فقط نقشِ افزونه دارد، مدیر یا کاربرِ جاری نیست
 * و پرس‌وجوی محتوایش موفق و خالی است. الگوی لاگین یا دامنهٔ ایمیل به‌تنهایی
 * منشأ نیست. بقیه (از جمله کاربرِ موجودِ بدونِ پیوند که کپِ افزونه دارد) فقط
 * «برهنه» می‌شوند و در users_kept فهرست می‌شوند.
 */
final class UninstallExecutorUsersTest extends WP_UnitTestCase
{
    use RealTableMigrations;

    private const CPMS_ROLES = ['cpms_patient', 'cpms_secretary', 'cpms_doctor', 'cpms_accountant', 'cpms_manager'];

    private string $unique = '';
    private string $tablePrefix = '';
    private string $optionPrefix = '';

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

    /** @var array<string, string>|null */
    private ?array $savedRoleRegistry = null;

    private function saveRoleRegistry(): void
    {
        global $wpdb;
        $this->savedRoleRegistry = $wpdb->get_row($wpdb->prepare(
            "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s",
            $wpdb->get_blog_prefix() . 'user_roles'
        ), ARRAY_A);
    }

    private function restoreRoleRegistry(): void
    {
        global $wpdb;
        $name = $wpdb->get_blog_prefix() . 'user_roles';
        delete_option($name);
        if ($this->savedRoleRegistry !== null) {
            $wpdb->insert($wpdb->options, [
                'option_name' => $name,
                'option_value' => $this->savedRoleRegistry['option_value'],
                'autoload' => $this->savedRoleRegistry['autoload'],
            ]);
        }
        wp_cache_delete($name, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_roles()->for_site();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->saveSharedOptions();
        $this->saveRoleRegistry();

        global $wpdb;

        $this->unique       = bin2hex(random_bytes(6));
        $this->tablePrefix  = $wpdb->prefix . 'un' . $this->unique . '_cpms_';
        $this->optionPrefix = 'cpms_' . $this->unique . '_';

        foreach (self::CPMS_ROLES as $role) {
            if (get_role($role) === null) {
                add_role($role, $role, []);
            }
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;

        wp_set_current_user(0);

        $wpdb->query('DROP TABLE IF EXISTS `' . $this->tablePrefix . 'patient_user_links`');

        $this->restoreRoleRegistry();
        $this->restoreSharedOptions();
        parent::tearDown();
    }

    public function testDeletionKeepsUsersThePluginDidNotCreate(): void
    {
        global $wpdb;

        $patientLogin = $this->patientLogin();
        $patientOnly = $this->makeUser($patientLogin, $patientLogin . DeleteTargets::PATIENT_EMAIL_SUFFIX, ['cpms_patient']);
        $outsideLogin = $this->patientLogin();
        $outside = $this->makeUser($outsideLogin, $outsideLogin . DeleteTargets::PATIENT_EMAIL_SUFFIX, ['cpms_patient']);

        $adminLogin = 'siteadmin' . $this->unique;
        $admin = $this->makeUser($adminLogin, $adminLogin . '@example.test', ['administrator']);

        $adminCpmsLogin = $this->patientLogin();
        $adminWithCpms = $this->makeUser($adminCpmsLogin, $adminCpmsLogin . DeleteTargets::PATIENT_EMAIL_SUFFIX, ['administrator', 'cpms_patient']);

        $mixedLogin = $this->patientLogin();
        $mixed = $this->makeUser($mixedLogin, $mixedLogin . DeleteTargets::PATIENT_EMAIL_SUFFIX, ['subscriber', 'cpms_patient']);

        $currentLogin = $this->patientLogin();
        $current = $this->makeUser($currentLogin, $currentLogin . DeleteTargets::PATIENT_EMAIL_SUFFIX, ['cpms_patient']);

        $unknownLogin = 'stranger' . $this->unique;
        $unknown = $this->makeUser($unknownLogin, $unknownLogin . '@example.test', ['cpms_patient']);

        $unlinkedLogin = 'unlinked' . $this->unique;
        $unlinked = $this->makeUser($unlinkedLogin, $unlinkedLogin . '@example.test', ['cpms_patient']);
        $capsKey = $wpdb->get_blog_prefix() . 'capabilities';
        $unlinkedCapsBefore = get_user_meta($unlinked, $capsKey, true);
        self::assertIsArray($unlinkedCapsBefore, 'unlinked capabilities fixture: ' . var_export($unlinkedCapsBefore, true));
        self::assertArrayHasKey('cpms_patient', $unlinkedCapsBefore, 'unlinked capabilities fixture: ' . var_export($unlinkedCapsBefore, true));

        $ownerLogin = $this->patientLogin();
        $owner = $this->makeUser($ownerLogin, $ownerLogin . DeleteTargets::PATIENT_EMAIL_SUFFIX, ['cpms_patient']);
        $postId = self::factory()->post->create(['post_author' => $owner, 'post_title' => 'Owned ' . $this->unique]);

        $reusedLogin = 'reusedstaff' . $this->unique;
        $reused = $this->makeUser($reusedLogin, $reusedLogin . '@example.test', ['cpms_doctor']);
        update_user_meta($reused, 'cpms_previous_role', 'subscriber');

        wp_set_current_user($current);

        // پیش‌شرط‌ها.
        foreach ([$patientOnly, $outside, $admin, $adminWithCpms, $mixed, $current, $unknown, $unlinked, $owner, $reused] as $id) {
            self::assertInstanceOf(\WP_User::class, get_userdata($id), 'user fixture ' . $id . ' must exist');
        }
        self::assertInstanceOf(\WP_Post::class, get_post($postId), 'authored post fixture must exist');
        self::assertSame(true, in_array('cpms_patient', $this->rolesOf($unknown), true), 'unknown role fixture: ' . var_export($this->rolesOf($unknown), true));
        self::assertSame('subscriber', (string) get_user_meta($reused, 'cpms_previous_role', true), 'previous-role marker');

        $report = $this->withRealTables(function () use ($wpdb, $reused, $unknown, $unlinked, $patientOnly, $admin, $adminWithCpms, $mixed, $current, $owner): array {
            $clinicians = $this->tablePrefix . 'clinicians';
            self::assertNotFalse(
                $wpdb->query('CREATE TABLE `' . $clinicians . '` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, wp_user_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB'),
                'link table creation: ' . (string) $wpdb->last_error
            );

            // F4: منشأِ ثبت‌شده توسط افزونه در زمانِ ساختِ حسابِ بیمار —
            // ردیف پیوند در cpms_patient_user_links (منبع: PatientRegistrationService).
            $provenanceTable = $this->tablePrefix . 'patient_user_links';
            self::assertNotFalse(
                $wpdb->query('CREATE TABLE `' . $provenanceTable . '` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, wp_user_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB'),
                'provenance table creation: ' . (string) $wpdb->last_error
            );
            self::assertNotFalse(
                $wpdb->query($wpdb->prepare('INSERT INTO `' . $provenanceTable . '` (wp_user_id) VALUES (%d)', $patientOnly)),
                'provenance row insert: ' . (string) $wpdb->last_error
            );
            self::assertSame(
                '1',
                (string) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `' . $provenanceTable . '` WHERE wp_user_id = %d', $patientOnly)),
                'provenance fixture row must exist for patient ' . $patientOnly
            );

            try {
                self::assertNotFalse(
                    $wpdb->query($wpdb->prepare('INSERT INTO `' . $clinicians . '` (wp_user_id) VALUES (%d)', $reused)),
                    'link row insert: ' . (string) $wpdb->last_error
                );
                self::assertSame(
                    '1',
                    (string) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `' . $clinicians . '` WHERE wp_user_id = %d', $reused)),
                    'link row fixture must exist for user ' . $reused
                );

                self::assertNotFalse(
                    $wpdb->query($wpdb->prepare('INSERT INTO `' . $clinicians . '` (wp_user_id) VALUES (%d)', $unknown)),
                    'unknown-provenance link row insert: ' . (string) $wpdb->last_error
                );
                self::assertSame(
                    '1',
                    (string) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `' . $clinicians . '` WHERE wp_user_id = %d', $unknown)),
                    'unknown-provenance link fixture for user ' . $unknown
                );
                update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

                return (new UninstallExecutor($wpdb, new DeleteModeStore(), [
                    'table_prefix'     => $this->tablePrefix,
                    'option_prefix'    => $this->optionPrefix,
                    'allowed_user_ids' => [$patientOnly, $admin, $adminWithCpms, $mixed, $current, $unknown, $unlinked, $owner, $reused],
                    'cron_prefix'      => 'cpms_un' . $this->unique . '_',
                    'file_roots'       => [],
                    'page_options'     => [],
                    'user_link_tables' => ['clinicians'],
                    'delete_users'     => true,
                    'role_names'       => self::CPMS_ROLES,
                    'cap_names'        => [],
                ]))->run();
            } finally {
                $wpdb->query('DROP TABLE IF EXISTS `' . $clinicians . '`');
                $wpdb->query('DROP TABLE IF EXISTS `' . $provenanceTable . '`');
            }
        });

        self::assertFalse(get_userdata($patientOnly), 'a plugin-created cpms-only user must be deleted');
        self::assertInstanceOf(\WP_User::class, get_userdata($outside), 'user outside the allowed fixture ids must stay');
        self::assertInstanceOf(\WP_User::class, get_userdata($admin), 'an administrator must be kept');
        self::assertTrue(in_array('administrator', $this->rolesOf($admin), true), 'the administrator role must stay');

        self::assertInstanceOf(\WP_User::class, get_userdata($adminWithCpms), 'an administrator with a CPMS role must be kept');
        self::assertTrue(in_array('administrator', $this->rolesOf($adminWithCpms), true), 'administrator role must stay');
        self::assertFalse(
            in_array('cpms_patient', $this->rolesOf($adminWithCpms), true),
            'the CPMS role must be stripped from the administrator, got ' . var_export($this->rolesOf($adminWithCpms), true)
        );

        self::assertInstanceOf(\WP_User::class, get_userdata($current), 'the current user must be kept');

        self::assertInstanceOf(\WP_User::class, get_userdata($unlinked), 'unlinked user must be kept');
        $unlinkedCapsAfter = get_user_meta($unlinked, $capsKey, true);
        // استثنای مصوب F10-A (انتظارِ قابلیتِ کاربرِ بدونِ پیوند): کاربرِ موجودِ
        // بدونِ پیوند که کپِ افزونه دارد، از طریق اسکن کپ‌ها (collect_user_ids)
        // نامزدِ کندنِ نقش/کپ می‌شود؛ خودِ کاربر می‌ماند و کپِ افزونه برداشته می‌شود.
        self::assertIsArray($unlinkedCapsAfter, 'unlinked capabilities actual: ' . var_export($unlinkedCapsAfter, true));
        self::assertArrayNotHasKey('cpms_patient', (array) $unlinkedCapsAfter, 'unlinked capabilities actual: ' . var_export($unlinkedCapsAfter, true));
        self::assertContains($unlinked, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));

        self::assertInstanceOf(\WP_User::class, get_userdata($unknown), 'a user without a reliable marker must be kept');
        self::assertSame(false, in_array('cpms_patient', $this->rolesOf($unknown), true), 'unknown user roles: ' . var_export($this->rolesOf($unknown), true));
        $unknownCaps = (array) get_user_meta($unknown, $wpdb->get_blog_prefix() . 'capabilities', true);
        self::assertArrayNotHasKey('cpms_patient', $unknownCaps, 'unknown user capabilities: ' . var_export($unknownCaps, true));

        self::assertInstanceOf(\WP_User::class, get_userdata($owner), 'a user who owns content must be kept');
        self::assertFalse(
            in_array('cpms_patient', $this->rolesOf($owner), true),
            'the CPMS role must be stripped from the author, got ' . var_export($this->rolesOf($owner), true)
        );

        self::assertInstanceOf(\WP_User::class, get_userdata($reused), 'a reused staff account must be kept');
        self::assertTrue(
            in_array('subscriber', $this->rolesOf($reused), true),
            'the recorded previous role must be restored, got ' . var_export($this->rolesOf($reused), true)
        );
        self::assertSame('', (string) get_user_meta($reused, 'cpms_previous_role', true), 'the CPMS meta must be removed');

        self::assertSame(1, (int) $report['users_deleted'], 'deleted user count');
        self::assertGreaterThanOrEqual(2, (int) $report['users_stripped'], 'stripped user count');
    }

    public function testLoginPagePatternWithoutRecordedProvenanceKeepsTheUser(): void
    {
        global $wpdb;

        $login = $this->patientLogin();
        $id    = $this->makeUser($login, $login . DeleteTargets::PATIENT_EMAIL_SUFFIX, ['cpms_patient']);

        self::assertInstanceOf(\WP_User::class, get_userdata($id), 'user fixture must exist');
        self::assertTrue(
            DeleteTargets::is_plugin_created_login($login, $login . DeleteTargets::PATIENT_EMAIL_SUFFIX),
            'login fixture must match the plugin pattern'
        );
        self::assertSame(true, in_array('cpms_patient', $this->rolesOf($id), true), 'role fixture: ' . var_export($this->rolesOf($id), true));

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'allowed_user_ids' => [$id],
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => [],
            'delete_users'     => true,
            'role_names'       => self::CPMS_ROLES,
            'cap_names'        => [],
        ]))->run();

        self::assertInstanceOf(\WP_User::class, get_userdata($id), 'a login-pattern user without recorded provenance must be kept');
        self::assertSame(0, (int) $report['users_deleted'], 'deleted actual: ' . var_export($report['users_deleted'], true));
        self::assertContains($id, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));
        self::assertFalse(in_array('cpms_patient', $this->rolesOf($id), true), 'the CPMS role must be stripped, got ' . var_export($this->rolesOf($id), true));
    }

    public function testAdministratorWithProvenanceIsKeptAndStripped(): void
    {
        // G7(a): دروازهٔ administrator — کاربرِ administrator حتی با منشأ و
        // نقش‌های plugin حذف نمی‌شود (UninstallExecutor.php:403).
        global $wpdb;

        $id = self::factory()->user->create([
            'user_login' => 'cpms_admin_' . $this->unique,
            'user_email' => 'cpms_admin_' . $this->unique . '@example.invalid',
        ]);

        $user = new \WP_User($id);
        $user->set_role('administrator');
        $user->add_role('cpms_patient');

        $this->insertProvenance($wpdb, $id);

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'allowed_user_ids' => [$id],
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => ['patient_user_links'],
            'delete_users'     => true,
            'role_names'       => self::CPMS_ROLES,
            'cap_names'        => [],
        ]))->run();

        self::assertInstanceOf(\WP_User::class, get_userdata($id), 'administrator must survive');
        self::assertContains('administrator', $this->rolesOf($id), 'administrator role actual: ' . var_export($this->rolesOf($id), true));
        self::assertSame(0, (int) $report['users_deleted'], 'deleted actual: ' . var_export($report['users_deleted'], true));
        self::assertContains($id, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));
        self::assertFalse(in_array('cpms_patient', $this->rolesOf($id), true), 'the plugin role must be stripped, actual: ' . var_export($this->rolesOf($id), true));
    }

    public function testCurrentUserWithProvenanceIsKept(): void
    {
        // G7(b): دروازهٔ current-user — کاربرِ جاری حذف نمی‌شود حتی با منشأ
        // (UninstallExecutor.php:395).
        global $wpdb;

        $id = self::factory()->user->create([
            'user_login' => 'cpms_current_' . $this->unique,
            'user_email' => 'cpms_current_' . $this->unique . '@example.invalid',
        ]);

        $user = new \WP_User($id);
        $user->set_role('cpms_patient');

        $this->insertProvenance($wpdb, $id);

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $before = wp_set_current_user($id);
        self::assertSame($id, get_current_user_id(), 'current user fixture actual: ' . var_export(get_current_user_id(), true));

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'allowed_user_ids' => [$id],
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => ['patient_user_links'],
            'delete_users'     => true,
            'role_names'       => self::CPMS_ROLES,
            'cap_names'        => [],
        ]))->run();

        self::assertInstanceOf(\WP_User::class, get_userdata($id), 'current user must survive');
        self::assertSame(0, (int) $report['users_deleted'], 'deleted actual: ' . var_export($report['users_deleted'], true));
        self::assertContains($id, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));

        wp_set_current_user(0);
        $this->dropProvenance($wpdb);
    }

    public function testSuperAdminWithProvenanceIsKept(): void
    {
        // G7(c): دروازهٔ super-admin (UninstallExecutor.php:404).
        // در نصبِ تک‌سایتی grant_super_admin() مقدار false برمی‌گرداند:
        // capabilities.php:1213-1214 → `if ( isset( $GLOBALS['super_admins'] )
        // || ! is_multisite() ) { return false; }`. پس fixture با قابلیت
        // delete_users ساخته می‌شود، چون در تک‌سایتی is_super_admin() به همان
        // قابلیت برمی‌گردد: capabilities.php:1193-1194 →
        // `} elseif ( $user->has_cap( 'delete_users' ) ) { return true; }`.
        global $wpdb;

        $id = self::factory()->user->create([
            'user_login' => 'cpms_super_' . $this->unique,
            'user_email' => 'cpms_super_' . $this->unique . '@example.invalid',
        ]);
        $controlId = self::factory()->user->create([
            'user_login' => 'cpms_ctrl_' . $this->unique,
            'user_email' => 'cpms_ctrl_' . $this->unique . '@example.invalid',
        ]);

        // تنها تفاوتِ دو کاربر قابلیت delete_users است؛ هر دو نقشِ plugin و
        // منشأِ ثبت‌شده دارند. پس دروازهٔ مدیر (:409) و دروازهٔ زیرمجموعهٔ
        // نقش‌ها (:422) هر دو را عبور می‌کنند و فقط دروازهٔ super-admin (:404)
        // تصمیم‌گیر است.
        $user = new \WP_User($id);
        $user->set_role('cpms_patient');
        $user->add_cap('delete_users');

        $control = new \WP_User($controlId);
        $control->set_role('cpms_patient');

        $this->insertProvenance($wpdb, $id);
        $this->insertProvenance($wpdb, $controlId);

        // پیش‌شرط: مقدارِ واقعیِ is_super_admin پیش از.act چاپ می‌شود.
        self::assertTrue(is_super_admin($id), 'super-admin fixture actual: ' . var_export(is_super_admin($id), true));
        self::assertFalse(is_super_admin($controlId), 'control fixture actual: ' . var_export(is_super_admin($controlId), true));
        self::assertSame(['cpms_patient'], $this->rolesOf($id), 'fixture roles actual: ' . var_export($this->rolesOf($id), true));
        self::assertSame(['cpms_patient'], $this->rolesOf($controlId), 'control roles actual: ' . var_export($this->rolesOf($controlId), true));

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'allowed_user_ids' => [$id, $controlId],
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => ['patient_user_links'],
            'delete_users'     => true,
            'role_names'       => self::CPMS_ROLES,
            'cap_names'        => [],
        ]))->run();

        // کنترلِ مثبت: کاربرِ بدون قابلیت، با همان منشأ و همان نقش، حذف می‌شود.
        self::assertSame(1, (int) $report['users_deleted'], 'deleted actual: ' . var_export($report['users_deleted'], true));
        self::assertFalse(get_userdata($controlId), 'the control user must be deleted');
        self::assertNotContains($controlId, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));

        // دروازهٔ super-admin: کاربرِ دارای قابلیت نگه داشته می‌شود.
        self::assertInstanceOf(\WP_User::class, get_userdata($id), 'super-admin must survive');
        self::assertContains($id, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));
    }

    public function testUserWithForeignRoleIsKeptAndStripped(): void
    {
        // G7(d): دروازهٔ roles-subset — کاربری با نقش plugin و یک نقش بیگانه
        // حذف نمی‌شود؛ فقط برهنه می‌شود (UninstallExecutor.php:418).
        global $wpdb;

        $id = self::factory()->user->create([
            'user_login' => 'cpms_mixed_' . $this->unique,
            'user_email' => 'cpms_mixed_' . $this->unique . '@example.invalid',
        ]);

        $user = new \WP_User($id);
        $user->set_role('');
        $user->add_role('cpms_patient');
        $user->add_role('subscriber');

        $this->insertProvenance($wpdb, $id);

        // پیش‌شرط fixtureها.
        self::assertContains('subscriber', $this->rolesOf($id), 'foreign role fixture actual: ' . var_export($this->rolesOf($id), true));

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
            'table_prefix'     => $this->tablePrefix,
            'option_prefix'    => $this->optionPrefix,
            'allowed_user_ids' => [$id],
            'cron_prefix'      => 'cpms_un' . $this->unique . '_',
            'file_roots'       => [],
            'page_options'     => [],
            'user_link_tables' => ['patient_user_links'],
            'delete_users'     => true,
            'role_names'       => self::CPMS_ROLES,
            'cap_names'        => [],
        ]))->run();

        self::assertInstanceOf(\WP_User::class, get_userdata($id), 'mixed-role user must survive');
        self::assertSame(0, (int) $report['users_deleted'], 'deleted actual: ' . var_export($report['users_deleted'], true));
        self::assertContains($id, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));
        self::assertContains('subscriber', $this->rolesOf($id), 'the foreign role must stay, actual: ' . var_export($this->rolesOf($id), true));
        self::assertFalse(in_array('cpms_patient', $this->rolesOf($id), true), 'the plugin role must be stripped, actual: ' . var_export($this->rolesOf($id), true));
    }

    public function testFailedAuthoredContentQueryKeepsTheProvenancedUser(): void
    {
        // G7(e): خوانشِ ناموفق — وقتی کوئری محتوا false/NULL برمی‌گرداند
        // (حالت DB نرم، CpmsDb.php:26) کاربر نگه داشته می‌شود
        // (UninstallExecutor.php:407 + :434/:444). فیلترِ query فقط روی همین
        // کوئری‌ها جواب false می‌دهد؛ بقیهٔ کوئری‌ها دست‌نخورده.
        global $wpdb;

        $id = self::factory()->user->create([
            'user_login' => 'cpms_soft_' . $this->unique,
            'user_email' => 'cpms_soft_' . $this->unique . '@example.invalid',
        ]);

        $user = new \WP_User($id);
        $user->set_role('cpms_patient');

        $this->insertProvenance($wpdb, $id);

        update_option(DeleteModeResolver::OPTION_SETTING, DeleteModeResolver::MODE_FULL, false);

        $postsQuery = 'SELECT COUNT(*) FROM ' . $wpdb->posts . ' WHERE post_author = ' . $id;
        $commentsQuery = 'SELECT COUNT(*) FROM ' . $wpdb->comments . ' WHERE user_id = ' . $id;

        // فیلترِ `query` یک آرگومان می‌گیرد (class-wpdb.php:2230؛
        // class-wp-hook.php:352-353). برگرداندنِ false باعث می‌شود
        // class-wpdb.php:2232-2234 کوئری لغو شود و get_var مقدار null دهد؛
        // آن‌گاه user_owns_content() مقدار true می‌دهد (خط ۴۳۸-۴۴۰).
        $failing = static function ($query) use ($postsQuery, $commentsQuery) {
            if (is_string($query) && (str_contains($query, $postsQuery) || str_contains($query, $commentsQuery))) {
                return false;
            }

            return $query;
        };

        add_filter('query', $failing, 10, 1);

        try {
            $report = (new UninstallExecutor($wpdb, new DeleteModeStore(), [
                'table_prefix'     => $this->tablePrefix,
                'option_prefix'    => $this->optionPrefix,
                'allowed_user_ids' => [$id],
                'cron_prefix'      => 'cpms_un' . $this->unique . '_',
                'file_roots'       => [],
                'page_options'     => [],
                'user_link_tables' => ['patient_user_links'],
                'delete_users'     => true,
                'role_names'       => self::CPMS_ROLES,
                'cap_names'        => [],
            ]))->run();
        } finally {
            remove_filter('query', $failing, 10);
            $this->dropProvenance($wpdb);
        }

        self::assertInstanceOf(\WP_User::class, get_userdata($id), 'user must survive a failed content query');
        self::assertSame(0, (int) $report['users_deleted'], 'deleted actual: ' . var_export($report['users_deleted'], true));
        self::assertContains($id, (array) $report['users_kept'], 'kept list actual: ' . var_export($report['users_kept'], true));
    }

    /**
     * @param int $wp_user_id
     */
    private function insertProvenance(\wpdb $wpdb, int $wp_user_id): void
    {
        $table = $this->tablePrefix . 'patient_user_links';

        self::assertNotFalse(
            $wpdb->query('CREATE TABLE IF NOT EXISTS `' . $table . '` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, wp_user_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB'),
            'provenance table creation: ' . (string) $wpdb->last_error
        );
        self::assertNotFalse(
            $wpdb->query($wpdb->prepare('INSERT INTO `' . $table . '` (wp_user_id) VALUES (%d)', $wp_user_id)),
            'provenance row insert: ' . (string) $wpdb->last_error
        );
        self::assertSame(
            '1',
            (string) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE wp_user_id = %d', $wp_user_id)),
            'provenance fixture row must exist for user ' . $wp_user_id
        );
    }

    private function dropProvenance(\wpdb $wpdb): void
    {
        $wpdb->query('DROP TABLE IF EXISTS `' . $this->tablePrefix . 'patient_user_links`');
    }

    /**
     * @param list<string> $roles
     */
    private function makeUser(string $login, string $email, array $roles): int
    {
        $id = self::factory()->user->create([
            'user_login' => $login,
            'user_email' => $email,
            'user_pass'  => 'fixture-pass-' . $this->unique,
        ]);

        $user = new \WP_User($id);
        $user->set_role('');
        foreach ($roles as $role) {
            $user->add_role($role);
        }

        return $id;
    }

    /**
     * @return list<string>
     */
    private function rolesOf(int $userId): array
    {
        $user = get_userdata($userId);

        return $user instanceof \WP_User ? array_values($user->roles) : [];
    }

    private function patientLogin(): string
    {
        return 'cpms_p_' . bin2hex(random_bytes(8));
    }
}
