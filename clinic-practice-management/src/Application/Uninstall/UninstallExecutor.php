<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Infrastructure\Storage\PrivateStorageLocation;

/**
 * UNINSTALL-TWO-MODES — اجراکنندهٔ حذف با دو حالت.
 *
 * D4 (keep): فقط اقلام موقت — Transientهای cpms_* و رویدادهای WP-Cron با
 * پیشوند `cpms_`. جدول‌ها، دفتر مهاجرت، تنظیم‌ها، اسرار، نقش‌ها،
 * کاربران، صفحه‌ها، فایل‌ها و بکاپ‌ها دست‌نخورده می‌مانند.
 *
 * D5 (full): ترتیب کاربر/صفحه/فایل/جدول/گزینه‌ها-Transient-نقش‌ها-کرون؛ Option
 * حالت در آخرین گام؛ هر گام مستقل و خطای یک گام بقیه را متوقف نمی‌کند.
 * شمارش‌ها برمی‌گردند (بدون داده پزشکی).
 *
 * همهٔ پارامترهای مخرب (پیشوند جدول، پیشوند Option، پیشوند کرون، ریشه‌های فایل)
 * قابل تزریق‌اند تا تست‌ها با پیشوند/پوشهٔ ساختگی اجرا شوند و به دادهٔ واقعیِ
 * نصب دست نزنند.
 */
final class UninstallExecutor {
    /**
     * F4 — جدول‌هایی که افزونه در زمانِ ساختِ حسابِ بیمار ردیف پیوند می‌نویسد
     * (`PatientRegistrationService::provision_pending_account_in_tx` و
     * `PatientBindingPromoter`). وجود چنین ردیفی، «منشأ» (provenance) یگانه‌ای است
     * که حذف کاربر را مجاز می‌کند؛ الگوی نام کاربری یا دامنهٔ ایمیل به‌تنهایی
     * منشأ نیست. پسوندها نسبت به table_prefix هستند.
     */
    private const PATIENT_PROVENANCE_TABLE_SUFFIXES = ['patient_logins', 'patient_user_links', 'patient_identity_links'];

    /** الگوی دقیق نامِ پوشهٔ بکاپِ افزونه — منبع: BackupService::createBackupTo. */
    private const BACKUP_DIR_PATTERN = '/\Acpms-backup-[0-9]{8}-[0-9]{6}-[0-9a-f]{8}\z/';

    private string $table_prefix;
    private string $cron_prefix;
    /** @var list<int>|null */
    private ?array $allowed_user_ids;

    /** @var list<array{path:string, kind?:string}> */
    private array $file_roots;

    /** @var array<string, string> */
    private array $page_options;

    private bool $delete_users;

    /** @var list<string> */
    private array $user_link_tables;

    /** @var list<string> */
    private array $role_names;

    /** @var list<string> */
    private array $cap_names;

    /**
     * @param array{
     *   table_prefix?:string,
     *   cron_prefix?:string,
     *   allowed_user_ids?:list<int>,
     *   file_roots?:list<array{path:string, kind?:string}>,
     *   page_options?:array<string,string>,
     *   user_link_tables?:list<string>,
     *   role_names?:list<string>,
     *   cap_names?:list<string>,
     *   delete_users?:bool
     * } $config
     */
    public function __construct(
        private readonly \wpdb $db,
        private readonly DeleteModeStore $store,
        array $config = []
    ) {
        $this->table_prefix     = (string) ( $config['table_prefix'] ?? ( $this->db->prefix . DeleteTargets::OPTION_PREFIX ) );
        $this->cron_prefix      = (string) ( $config['cron_prefix'] ?? DeleteTargets::CRON_HOOK_PREFIX );
        $this->allowed_user_ids = isset( $config['allowed_user_ids'] ) && is_array( $config['allowed_user_ids'] )
            ? array_map( 'intval', array_values( $config['allowed_user_ids'] ) )
            : null;
        $this->file_roots       = isset( $config['file_roots'] ) && is_array( $config['file_roots'] )
            ? array_values( $config['file_roots'] )
            : self::default_file_roots();
        $this->page_options     = isset( $config['page_options'] ) && is_array( $config['page_options'] )
            ? $config['page_options']
            : DeleteTargets::PAGE_OPTIONS;
        $this->delete_users     = (bool) ( $config['delete_users'] ?? true );
        $this->user_link_tables = isset( $config['user_link_tables'] ) && is_array( $config['user_link_tables'] )
            ? array_values( $config['user_link_tables'] )
            : self::default_user_link_tables();
        $this->role_names       = isset( $config['role_names'] ) && is_array( $config['role_names'] )
            ? array_values( $config['role_names'] )
            : self::cpms_roles();
        $this->cap_names        = isset( $config['cap_names'] ) && is_array( $config['cap_names'] )
            ? array_values( $config['cap_names'] )
            : self::cpms_caps();
    }

    /**
     * اجرای حالت مؤثر (D1).
     *
     * @return array<string, mixed>
     */
    public function run( int $now = 0 ): array {
        $mode = $this->store->resolve( $now );

        return $mode === DeleteModeResolver::MODE_FULL ? $this->execute_full( $now ) : $this->execute_keep();
    }

    // ================= KEEP =================

    /**
     * @return array<string, mixed>
     */
    public function execute_keep(): array {
        $counts = [
            'mode'       => DeleteModeResolver::MODE_KEEP,
            'transients' => 0,
            'cron'       => 0,
            'errors'     => [],
        ];

        $counts['transients'] = $this->guard( fn (): int => $this->delete_plugin_transients(), $counts['errors'] );
        $counts['cron']       = $this->guard( fn (): int => $this->delete_plugin_cron_events(), $counts['errors'] );

        return $counts;
    }

    // ================= FULL =================

    /**
     * @return array<string, mixed>
     */
    public function execute_full( int $now = 0 ): array {
        $counts = [
            'mode'               => DeleteModeResolver::MODE_FULL,
            'users_deleted'      => 0,
            'users_stripped'     => 0,
            'users_kept'         => [],
            'pages'              => 0,
            'pages_kept'         => [],
            'files'              => 0,
            'roots_skipped'      => 0,
            'files_kept'         => [],
            'tables'             => 0,
            'tables_left_behind' => [],
            'options'            => 0,
            'transients'         => 0,
            'roles'              => 0,
            'caps'               => 0,
            'cron'               => 0,
            'errors'             => [],
        ];

        // (1) بازبینی دوبارهٔ حالت با همان زمان — تصمیم پیش از هر حذف.
        // F5: اگر بازبینی خطا بدهد، fail-closed به حالت keep برمی‌گردیم.
        $rechecked = $this->guard(
            fn (): string => $this->store->resolve( $now ),
            $counts['errors'],
            DeleteModeResolver::MODE_KEEP
        );
        if ( $rechecked !== DeleteModeResolver::MODE_FULL ) {
            return $this->execute_keep();
        }

        // (2) COLLECT — پیش از هر drop. F5: هر مجموعه دروازهٔ Throwable خودش را
        // دارد؛ خطای یک مجموعه گام‌های بعدی را متوقف نمی‌کند و در errors ثبت می‌شود.
        $collection = [
            'user_ids'   => $this->guard( fn (): array => $this->collect_user_ids(), $counts['errors'], [] ),
            'page_ids'   => $this->guard( fn (): array => $this->collect_page_ids(), $counts['errors'], [] ),
            'file_roots' => $this->guard( fn (): array => $this->collect_file_roots(), $counts['errors'], [] ),
        ];

        // (3) کاربران.
        $users                    = $this->guard( fn (): array => $this->remove_plugin_users( $collection['user_ids'] ), $counts['errors'], [] );
        $counts['users_deleted']  = (int) ( $users['deleted'] ?? 0 );
        $counts['users_stripped'] = (int) ( $users['stripped'] ?? 0 );
        $counts['users_kept']     = array_values( array_map( 'intval', (array) ( $users['kept'] ?? [] ) ) );

        // (4) صفحه‌ها.
        $pages                = $this->guard( fn (): array => $this->delete_portal_pages( $collection['page_ids'] ), $counts['errors'], [] );
        $counts['pages']      = (int) ( $pages['deleted'] ?? 0 );
        $counts['pages_kept'] = array_values( array_map( 'intval', (array) ( $pages['kept'] ?? [] ) ) );

        // (5) فایل‌ها و بکاپ‌ها.
        $files                   = $this->guard( fn (): array => $this->delete_file_roots( $collection['file_roots'] ), $counts['errors'], [] );
        $counts['files']         = (int) ( $files['removed'] ?? 0 );
        $counts['roots_skipped'] = (int) ( $files['skipped'] ?? 0 );
        $counts['files_kept']    = array_values( array_map( 'strval', (array) ( $files['kept'] ?? [] ) ) );

        // (6) جدول‌ها.
        $tables = $this->guard( fn (): array => $this->drop_plugin_tables(), $counts['errors'], [] );

        $counts['tables']             = (int) ( $tables['dropped'] ?? 0 );
        $counts['tables_left_behind'] = array_values( array_map( 'strval', (array) ( $tables['left_behind'] ?? [] ) ) );

        // (7) گزینه‌ها، Transientها، نقش‌ها/قابلیت‌ها، کرون.
        $registered_options   = $this->guard( fn (): int => $this->delete_plugin_options(), $counts['errors'], 0 );
        // نام‌های صریحِ فقط-حالتِ کامل به‌اضافهٔ ردیف‌های Option صفحه‌های
        // پورتال؛ ردیفِ Option مستقل از نشانِ صفحه حذف می‌شود و خودِ صفحه‌ها
        // در گام (4) طبق قاعدهٔ نشانِ موجود حذف یا نگه داشته می‌شوند.
        $full_mode_options    = $this->guard( fn (): int => $this->delete_full_mode_options(), $counts['errors'], 0 );
        $counts['options']    = (int) $registered_options + (int) $full_mode_options;
        // فهرستِ مشترکِ Transientها — همان تابعِ گام keep، با شمارشِ واقعی؛
        // delete_transient هر دو ردیف _transient_ و _transient_timeout_ را می‌برد.
        $counts['transients'] = $this->guard( fn (): int => $this->delete_plugin_transients(), $counts['errors'], 0 );
        $roles                = $this->guard( fn (): array => $this->remove_plugin_roles_and_caps(), $counts['errors'], [] );
        $counts['roles']      = (int) ( $roles['roles'] ?? 0 );
        $counts['caps']       = (int) ( $roles['caps'] ?? 0 );
        $counts['cron']       = $this->guard( fn (): int => $this->delete_plugin_cron_events(), $counts['errors'], 0 );

        // (8) Option حالتِ حذف — آخرین گام: پس از بازبینی دوبارهٔ حالت (1) و
        // پس از گام‌های (2) تا (7)، تا نصب دوبارهٔ افزونه حالتِ «حذف کامل»ِ
        // ذخیره‌شده را به‌ارث نیاورد.
        $mode_setting      = $this->guard( fn (): int => $this->delete_mode_setting(), $counts['errors'], 0 );
        $counts['options'] = (int) $counts['options'] + (int) $mode_setting;

        return $counts;
    }

    // ================= COLLECT =================

    /**
     * @return list<int>
     */
    private function collect_user_ids(): array {
        $ids = [];

        foreach ( $this->user_link_tables as $suffix ) {
            $table = $this->table_prefix . $suffix;
            if ( ! $this->table_exists( $table ) ) {
                continue;
            }

            $rows = $this->db->get_col(
                $this->db->prepare( 'SELECT DISTINCT wp_user_id FROM %i', $table )
            );
            foreach ( (array) $rows as $row ) {
                $id = (int) $row;
                if ( $id > 0 ) {
                    $ids[ $id ] = $id;
                }
            }
        }

        $pattern = $this->db->esc_like( 'cpms_p_' ) . '%';
        $rows    = $this->db->get_results(
            $this->db->prepare(
                'SELECT ID, user_login, user_email FROM ' . $this->db->users . ' WHERE user_login LIKE %s',
                $pattern
            ),
            ARRAY_A
        );
        foreach ( (array) $rows as $row ) {
            $id    = (int) ( $row['ID'] ?? 0 );
            $login = (string) ( $row['user_login'] ?? '' );
            $email = (string) ( $row['user_email'] ?? '' );
            if ( $id > 0 && DeleteTargets::is_plugin_created_login( $login, $email ) ) {
                $ids[ $id ] = $id;
            }
        }

        // F4: کاربرانِ دارندهٔ نقش/قابلیتِ افزونه — حتی بدون ردیف پیوند یا لاگین
        // cpms_p_ — نامزد می‌شوند؛ اما فقط برای کندن نقش/قابلیت/متای افزونه
        // (حذف همچنان منشأِ ثبت‌شده می‌خواهد).
        $cap_key = $this->capabilities_meta_key();
        foreach ( array_unique( array_merge( $this->role_names, $this->cap_names ) ) as $name ) {
            if ( $name === '' ) {
                continue;
            }

            $rows = $this->db->get_results(
                $this->db->prepare(
                    'SELECT user_id FROM ' . $this->db->usermeta . ' WHERE meta_key = %s AND meta_value LIKE %s',
                    $cap_key,
                    '%' . $this->db->esc_like( '"' . $name . '"' ) . '%'
                ),
                ARRAY_A
            );
            foreach ( (array) $rows as $row ) {
                $id = (int) ( $row['user_id'] ?? 0 );
                if ( $id > 0 ) {
                    $ids[ $id ] = $id;
                }
            }
        }

        if ( $this->allowed_user_ids !== null ) {
            $ids = array_intersect_key( $ids, array_fill_keys( $this->allowed_user_ids, true ) );
        }

        return array_values( $ids );
    }

    /**
     * @return array<string, int>
     */
    private function collect_page_ids(): array {
        $found = [];
        foreach ( $this->page_options as $option => $slug ) {
            $id = (int) get_option( $option, 0 );
            if ( $id > 0 ) {
                $found[ $option ] = $id;
            }
        }

        return $found;
    }

    /**
     * ریشه‌های فایل: تزریق‌شده یا پیش‌فرض + ریشه‌های پیکربندی‌شده (Option و
     * تنظیمات Clinic). F2: هر ریشه با kind برچسب می‌خورد؛ خودِ ریشه هرگز
     * هدفِ حذف نیست.
     *
     * @return list<array{path:string, kind:string}>
     */
    private function collect_file_roots(): array {
        $roots = [];
        foreach ( $this->file_roots as $root ) {
            $path = (string) ( $root['path'] ?? '' );
            if ( trim( $path ) === '' ) {
                continue;
            }
            $roots[] = [
                'path' => $path,
                'kind' => isset( $root['kind'] ) ? (string) $root['kind'] : 'private',
            ];
        }

        $configured = get_option( 'cpms_backup_storage_path', '' );
        if ( is_string( $configured ) && trim( $configured ) !== '' ) {
            $roots[] = ['path' => trim( $configured ), 'kind' => 'backups'];
        }

        // `files.storage_path` و `backup.storage_path` سطح Clinic در جدول
        // settings — پیش از drop خوانده می‌شوند.
        $settings_table = $this->table_prefix . 'settings';
        if ( $this->table_exists( $settings_table ) ) {
            $rows = $this->db->get_results(
                $this->db->prepare(
                    'SELECT DISTINCT `key`, value_json FROM %i WHERE `key` IN (%s, %s)',
                    $settings_table,
                    'files.storage_path',
                    'backup.storage_path'
                ),
                ARRAY_A
            );
            foreach ( (array) $rows as $row ) {
                $key     = (string) ( $row['key'] ?? '' );
                $decoded = json_decode( (string) ( $row['value_json'] ?? '' ), true );
                if ( ! is_string( $decoded ) || trim( $decoded ) === '' ) {
                    continue;
                }
                $roots[] = [
                    'path' => trim( $decoded ),
                    'kind' => $key === 'backup.storage_path' ? 'backups' : 'files',
                ];
            }
        }

        return $roots;
    }

    // ================= USERS =================

    /**
     * @param list<int> $candidate_ids
     *
     * @return array{deleted:int, stripped:int, kept:list<int>}
     */
    private function remove_plugin_users( array $candidate_ids ): array {
        $deleted  = 0;
        $stripped = 0;
        $kept     = [];

        if ( ! $this->delete_users ) {
            return ['deleted' => 0, 'stripped' => 0, 'kept' => []];
        }

        if ( ! function_exists( 'wp_delete_user' ) ) {
            require_once ABSPATH . 'wp-admin/includes/user.php'; // @phpstan-ignore requireOnce.fileNotFound
        }

        foreach ( $candidate_ids as $user_id ) {
            $user = get_userdata( (int) $user_id );
            if ( ! $user instanceof \WP_User ) {
                continue;
            }

            if ( $this->user_decision( $user ) === 'delete' && wp_delete_user( (int) $user->ID ) ) {
                ++$deleted;
                continue;
            }

            // حذف نشد (منشأِ ثبت‌شده ندارد، مدیر است، کاربرِ جاری است، محتوا دارد
            // یا حذف ناموفق بود): فقط نقش/قابلیت/متای افزونه کنده می‌شود و
            // نقش قبلیِ ثبت‌شده برمی‌گردد؛ شناسه در فهرست kept می‌ماند.
            $kept[] = (int) $user->ID;
            if ( $this->strip_plugin_user( $user ) ) {
                ++$stripped;
            }
        }

        return ['deleted' => $deleted, 'stripped' => $stripped, 'kept' => $kept];
    }

    private function user_decision( \WP_User $user ): string {
        $id = (int) $user->ID;

        if ( $id <= 0 || $id === get_current_user_id() ) {
            return 'keep';
        }

        if ( function_exists( 'is_super_admin' ) && is_super_admin( $id ) ) {
            return 'keep';
        }

        $roles = array_values( array_filter( array_map( 'strval', (array) $user->roles ), static fn ( string $r ): bool => $r !== '' ) );
        if ( in_array( 'administrator', $roles, true ) ) {
            return 'keep';
        }

        if ( $this->user_owns_content( $id ) ) {
            return 'keep';
        }

        // F4: حذف فقط با منشأِ ثبت‌شده توسط خودِ افزونه در زمانِ ساختِ حساب
        // (ردیف پیوند در جدول‌های بیمار). الگوی لاگین یا دامنهٔ ایمیل به‌تنهایی
        // منشأ نیست؛ بقیه فقط برهنه می‌شوند.
        $provenance = $this->user_has_recorded_provenance( $id );

        if ( $provenance && $roles !== [] && array_diff( $roles, $this->role_names ) === [] ) {
            return 'delete';
        }

        return 'strip';
    }

    /**
     * F4: خوانشِ ناموفق (false/NULL در حالت DB نرم) هرگز «بدون محتوا» حساب
     * نمی‌شود و نباید به صفر تبدیل شود؛ در آن حالت کاربر نگه داشته می‌شود
     * (و در فهرست kept گزارش می‌شود).
     */
    private function user_owns_content( int $user_id ): bool {
        $posts = $this->db->get_var(
            $this->db->prepare( 'SELECT COUNT(*) FROM ' . $this->db->posts . ' WHERE post_author = %d', $user_id )
        );
        if ( ! is_numeric( $posts ) ) {
            return true;
        }
        if ( (int) $posts > 0 ) {
            return true;
        }

        $comments = $this->db->get_var(
            $this->db->prepare( 'SELECT COUNT(*) FROM ' . $this->db->comments . ' WHERE user_id = %d', $user_id )
        );
        if ( ! is_numeric( $comments ) ) {
            return true;
        }

        return (int) $comments > 0;
    }

    /**
     * F4 — منشأ: ردیفِ پیوندی که خودِ افزونه در زمانِ ساختِ حساب نوشته است.
     * خوانشِ ناموفق یا جدولِ ناموجود هرگز منشأ حساب نمی‌شود (fail-closed).
     */
    private function user_has_recorded_provenance( int $user_id ): bool {
        foreach ( self::PATIENT_PROVENANCE_TABLE_SUFFIXES as $suffix ) {
            $table = $this->table_prefix . $suffix;
            if ( ! $this->table_exists( $table ) ) {
                continue;
            }

            $found = $this->db->get_var(
                $this->db->prepare( 'SELECT 1 FROM %i WHERE wp_user_id = %d LIMIT 1', $table, $user_id )
            );
            if ( (string) $found === '1' ) {
                return true;
            }
        }

        return false;
    }

    private function capabilities_meta_key(): string {
        $prefix = function_exists( 'get_blog_prefix' ) ? (string) get_blog_prefix() : (string) $this->db->prefix;

        return $prefix . 'capabilities';
    }

    private function strip_plugin_user( \WP_User $user ): bool {
        $touched = false;
        $id      = (int) $user->ID;

        $previous = get_user_meta( $id, 'cpms_previous_role', true );

        foreach ( $this->role_names as $role ) {
            if ( in_array( $role, (array) $user->roles, true ) ) {
                $user->remove_role( $role );
                $touched = true;
            }
        }

        foreach ( $this->cap_names as $cap ) {
            if ( $user->has_cap( $cap ) ) {
                $user->remove_cap( $cap );
                $touched = true;
            }
        }

        foreach ( $this->plugin_user_meta_keys( $id ) as $key ) {
            delete_user_meta( $id, $key );
            $touched = true;
        }

        if ( is_string( $previous ) && $previous !== '' && ! in_array( $previous, $this->role_names, true ) && get_role( $previous ) !== null ) {
            $fresh = get_userdata( $id );
            if ( $fresh instanceof \WP_User && (array) $fresh->roles === [] ) {
                $fresh->set_role( $previous );
                $touched = true;
            }
        }

        return $touched;
    }

    /**
     * @return list<string>
     */
    private function plugin_user_meta_keys( int $user_id ): array {
        $keys = get_user_meta( $user_id, '', false );
        if ( ! is_array( $keys ) ) {
            return [];
        }

        $out = [];
        foreach ( array_keys( $keys ) as $key ) {
            $name = (string) $key;
            if ( str_starts_with( $name, DeleteTargets::OPTION_PREFIX ) ) {
                $out[] = $name;
            }
        }

        return $out;
    }

    // ================= PAGES =================

    /**
     * F3: صفحه فقط وقتی حذف می‌شود که هر سه شرط برقرار باشد — شناسه در Option
     * صفحه ثبت شده، post_type آن page است، و نشانِ ساخت cpms_created_page مقدار
     * '1' را دارد. صفحه‌های ثبت‌شده ولی بی‌نشان (از جمله صفحهٔ سرکن‌گرفته/adopted)
     * می‌مانند و در فهرست kept گزارش می‌شوند.
     *
     * @param array<string, int> $page_ids option => post id
     *
     * @return array{deleted:int, kept:list<int>}
     */
    private function delete_portal_pages( array $page_ids ): array {
        $deleted = 0;
        $kept    = [];

        foreach ( array_values( $page_ids ) as $post_id ) {
            $post = get_post( (int) $post_id );
            if ( ! $post instanceof \WP_Post ) {
                $kept[] = (int) $post_id;
                continue;
            }

            if ( $post->post_type !== 'page' ) {
                $kept[] = (int) $post->ID;
                continue;
            }

            if ( get_post_meta( $post->ID, DeleteTargets::PAGE_CREATED_META, true ) !== '1' ) {
                $kept[] = (int) $post->ID;
                continue;
            }

            if ( $post->post_status !== 'publish' ) {
                $kept[] = (int) $post->ID;
                continue;
            }

            $slug = array_search( (string) $post->post_name, $this->page_options, true );
            if ( $slug === false ) {
                $kept[] = (int) $post->ID;
                continue;
            }

            if ( wp_delete_post( (int) $post->ID, true ) ) {
                ++$deleted;
                continue;
            }

            $kept[] = (int) $post->ID;
        }

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    // ================= FILES =================

    /**
     * F2 — حذف فایل‌ها فقط هدف‌های «ثابتاً افزونه‌ساخته» را می‌گیرد:
     *  - خودِ ریشهٔ پیکربندی‌شده/پیش‌فرض هرگز حذف نمی‌شود و بیرون از آن چیزی
     *    حذف نمی‌شود؛ هر هدف اول از DeletePathGuard عبور می‌کند و بعد از
     * realpath اکیداً داخل همان ریشه باشد و خودِ ریشه نباشد.
     *  - فقط پوشه‌های per-clinic که نامشان دقیقاً شناسهٔ درمانگاهِ خوانده‌شده
     *    از پایگاه داده است، و پوشه‌های بکاپ که نامشان با الگوی ساختِ افزونه
     *    می‌خواند و (وقتی manifest.json دارند) backup_id مانیفست با نام پوشه
     *    یکی است.
     *  - ورودی‌های ناشناس/بیگانه می‌مانند و در kept فهرست می‌شوند.
     *
     * @param list<array{path:string, kind?:string}> $roots
     *
     * @return array{removed:int, skipped:int, kept:list<string>}
     */
    private function delete_file_roots( array $roots ): array {
        $removed = 0;
        $skipped = 0;
        $kept    = [];

        $clinic_ids = $this->collect_clinic_ids();

        foreach ( $roots as $root ) {
            $path    = (string) ( $root['path'] ?? '' );
            $kind    = isset( $root['kind'] ) ? (string) $root['kind'] : 'private';
            $verdict = DeletePathGuard::classify( $path, $this->forbidden_roots() );
            if ( ! $verdict['allowed'] ) {
                ++$skipped;
                continue;
            }

            $root_real = (string) $verdict['real'];

            if ( $kind === 'files' || $kind === 'private' ) {
                $files_bases = $kind === 'private' ? [ $root_real . '/clinic-files' ] : [ $root_real ];
                foreach ( $files_bases as $base ) {
                    $deleted = [];
                    foreach ( $clinic_ids as $clinic_id ) {
                        if ( $this->remove_recorded_directory( $base . '/' . $clinic_id, $root_real ) ) {
                            ++$removed;
                            $deleted[] = $clinic_id;
                        }
                    }
                    $kept = array_merge( $kept, $this->unrecorded_entries( $base, $deleted ) );
                }
            }

            if ( $kind === 'backups' || $kind === 'private' ) {
                $backup_bases = $kind === 'private' ? [ $root_real . '/cpms-backups' ] : [ $root_real ];
                foreach ( $backup_bases as $base ) {
                    $deleted = [];
                    foreach ( $this->recorded_backup_dirs( $base ) as $dir ) {
                        if ( $this->remove_recorded_directory( $dir, $root_real ) ) {
                            ++$removed;
                            $deleted[] = basename( $dir );
                        }
                    }
                    $kept = array_merge( $kept, $this->unrecorded_entries( $base, $deleted ) );
                }
            }

            if ( $kind === 'private' ) {
                foreach ( $this->dir_entries( $root_real ) as $entry ) {
                    if ( $entry !== 'clinic-files' && $entry !== 'cpms-backups' ) {
                        $kept[] = $root_real . '/' . $entry;
                    }
                }
            }
        }

        return ['removed' => $removed, 'skipped' => $skipped, 'kept' => $kept];
    }

    /**
     * F2 — شناسه‌های درمانگاه از پایگاه داده خوانده می‌شوند؛ فقط پوشه‌هایی که
     * نامشان دقیقاً یکی از این شناسه‌هاست هدف حذف‌اند. جدول ناموجود یا خوانش
     * ناموفق یعنی «هیچ شناسه‌ای» (fail-closed: چیزی حذف نمی‌شود).
     *
     * @return list<string>
     */
    private function collect_clinic_ids(): array {
        $table = $this->table_prefix . 'clinics';
        if ( ! $this->table_exists( $table ) ) {
            return [];
        }

        $rows = $this->db->get_col( $this->db->prepare( 'SELECT id FROM %i', $table ) );

        $ids = [];
        foreach ( (array) $rows as $row ) {
            $id = trim( (string) $row );
            if ( preg_match( '/\A[1-9][0-9]*\z/', $id ) === 1 ) {
                $ids[] = $id;
            }
        }

        return array_values( array_unique( $ids ) );
    }

    /**
     * F2 — پوشه‌های بکاپِ «به نام شناسهٔ ثبت‌شده»: نام پوشه با الگوی ساختِ
     * افزونه می‌خواند و اگر manifest.json داخلش باشد، backup_id مانیفست باید
     * با نام پوشه یکی باشد؛ در غیر این صورت پوشه می‌ماند.
     *
     * @return list<string>
     */
    private function recorded_backup_dirs( string $base ): array {
        $dirs        = [];
        $read_errors = [];

        foreach ( $this->dir_entries( $base ) as $entry ) {
            $path = $base . '/' . $entry;
            if ( ! is_dir( $path ) || is_link( $path ) ) {
                continue;
            }

            if ( preg_match( self::BACKUP_DIR_PATTERN, $entry ) !== 1 ) {
                continue;
            }

            $manifest = $path . '/manifest.json';
            if ( is_file( $manifest ) ) {
                // Local manifest read; same sniff and use as WpUserSnapshotExporter.php:374.
                // phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                $manifest_json = $this->guard(
                    fn(): string|false => (string) file_get_contents( $manifest ),
                    $read_errors,
                    ''
                );
                // phpcs:enable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
                if ( ! is_string( $manifest_json ) || '' === $manifest_json ) {
                    continue; // خواندنی نبود → حذف نمی‌شود و در فهرستِ ماندنی می‌ماند.
                }
                $decoded = json_decode( $manifest_json, true );
                if ( ! is_array( $decoded ) || (string) ( $decoded['backup_id'] ?? '' ) !== $entry ) {
                    continue; // شناسهٔ ثبت‌شده نمی‌خواند → می‌ماند.
                }
            }

            $dirs[] = $path;
        }

        return $dirs;
    }

    /**
     * F2 — هر هدف فقط وقتی حذف می‌شود که پوشهٔ واقعی و غیر-link باشد،
     * realpath آن اکیداً داخل ریشهٔ پاس‌شده باشد (خودِ ریشه هرگز حذف نمی‌شود)
     * و از دروازهٔ DeletePathGuard عبور کند.
     */
    private function remove_recorded_directory( string $dir, string $root_real ): bool {
        if ( ! is_dir( $dir ) || is_link( $dir ) ) {
            return false;
        }

        $real = realpath( $dir );
        if ( ! is_string( $real ) || $real === '' ) {
            return false;
        }

        $root_normalized = rtrim( $root_real, '/' );
        $real_normalized = rtrim( $real, '/' );
        if ( $real_normalized === $root_normalized || ! DeletePathGuard::same_or_ancestor( $root_normalized, $real_normalized ) ) {
            return false;
        }

        $verdict = DeletePathGuard::classify( $dir, $this->forbidden_roots() );
        if ( ! $verdict['allowed'] ) {
            return false;
        }

        $this->remove_tree( (string) $verdict['real'] );

        return true;
    }

    /**
     * F2 — ورودی‌های زیرِ ریشه که هدفِ حذف نبودند می‌مانند و فهرست می‌شوند
     * (فقط نام مسیر، بدون محتوای پزشکی).
     *
     * @param list<string> $deleted_names
     *
     * @return list<string>
     */
    private function unrecorded_entries( string $base, array $deleted_names ): array {
        $kept = [];

        foreach ( $this->dir_entries( $base ) as $entry ) {
            if ( ! in_array( $entry, $deleted_names, true ) ) {
                $kept[] = $base . '/' . $entry;
            }
        }

        return $kept;
    }

    /**
     * @return list<string>
     */
    private function dir_entries( string $dir ): array {
        if ( ! is_dir( $dir ) || is_link( $dir ) ) {
            return [];
        }

        $entries = scandir( $dir );
        if ( ! is_array( $entries ) ) {
            return [];
        }

        $out = [];
        foreach ( $entries as $entry ) {
            if ( $entry !== '.' && $entry !== '..' ) {
                $out[] = (string) $entry;
            }
        }

        return $out;
    }

    private function remove_tree( string $path ): void {
        if ( is_link( $path ) ) {
            unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve the checked path and symlink handling.

            return;
        }

        if ( is_file( $path ) ) {
            unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve the checked path and symlink handling.

            return;
        }

        $entries = scandir( $path );
        if ( is_array( $entries ) ) {
            foreach ( $entries as $entry ) {
                if ( $entry === '.' || $entry === '..' ) {
                    continue;
                }

                $child = $path . DIRECTORY_SEPARATOR . $entry;
                if ( is_link( $child ) || is_file( $child ) ) {
                    unlink( $child ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Preserve the checked path and symlink handling.
                    continue;
                }

                if ( is_dir( $child ) ) {
                    $this->remove_tree( $child );
                }
            }
        }

        rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the checked directory without changing the path.
    }

    /**
     * @return list<string>
     */
    private function forbidden_roots(): array {
        $roots = [];

        foreach ( ['ABSPATH', 'WP_CONTENT_DIR'] as $constant ) {
            if ( defined( $constant ) ) {
                $value = (string) constant( $constant );
                if ( $value !== '' ) {
                    $roots[] = $value;
                }
            }
        }

        if ( function_exists( 'wp_upload_dir' ) ) {
            $uploads = wp_upload_dir( null, false );
            if ( is_array( $uploads ) && isset( $uploads['basedir'] ) && is_string( $uploads['basedir'] ) && $uploads['basedir'] !== '' ) {
                $roots[] = $uploads['basedir'];
            }
        }

        $roots[] = DIRECTORY_SEPARATOR;

        return $roots;
    }

    // ================= TABLES =================

    /**
     * نام فیزیکی جدولِ رجیستری از پسوندِ KNOWN_TABLE_SUFFIXES.
     *
     * پسوندهای آن فهرست خودشان `cpms_` دارند و CpmsDb::table()
     * (CpmsDb.php:364-369) یک `cpms_` می‌سازد، یعنی نام فیزیکی
     * `{wp_prefix}cpms_{bare}` است. پس یک `cpms_` از پسوند کم می‌شود تا
     * نام دوبرابر نشود؛ بدون این کار مسیرِ حذف با پیکربندی پیش‌فرضِ
     * production به `cpms_cpms_` می‌رسید و هیچ جدولی پیدا نمی‌شد.
     */
    public function registry_table_name( string $suffix ): string {
        if ( str_starts_with( $suffix, DeleteTargets::OPTION_PREFIX ) ) {
            return $this->table_prefix . substr( $suffix, strlen( DeleteTargets::OPTION_PREFIX ) );
        }

        return $this->table_prefix . $suffix;
    }

    private function drop_plugin_tables(): array {
        $previous = $this->db->get_var( 'SELECT @@SESSION.foreign_key_checks' );
        $this->db->query( 'SET FOREIGN_KEY_CHECKS=0' );

        $dropped = 0;
        try {
            // G1: فقط جدول‌هایی که خودِ افزونه تعریف کرده (فهرستِ خوانده‌شده از
            // src/Migrations/*.php) و واقعاً موجود. جدولِ بیگانه‌ای که فقط
            // پیشوند را دارد هرگز DROP نمی‌شود و در فهرست left-behind می‌آید.
            foreach ( DeleteTargets::KNOWN_TABLE_SUFFIXES as $suffix ) {
                $table = $this->registry_table_name( $suffix );
                if ( preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) !== 1 || ! $this->table_exists( $table ) ) {
                    continue;
                }

                $this->db->query( $this->db->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
                ++$dropped;
            }
        } finally {
            $restore = is_numeric( $previous ) && (int) $previous === 0 ? 0 : 1;
            $this->db->query( $this->db->prepare( 'SET FOREIGN_KEY_CHECKS=%d', $restore ) );
        }

        return ['dropped' => $dropped, 'left_behind' => $this->surviving_prefixed_tables()];
    }

    /**
     * G1: جدول‌های موجود با پیشوندِ تزریق‌شده که در فهرستِ KNOWN_TABLE_SUFFIXES
     * نیستند (ملکِ بیگانه) — هرگز DROP نمی‌شوند؛ فقط گزارش می‌شوند.
     *
     * @return list<string>
     */
    private function surviving_prefixed_tables(): array {
        $pattern = DeleteTargets::table_like_pattern( $this->table_prefix, [$this->db, 'esc_like'] );

        $names = $this->db->get_col(
            $this->db->prepare(
                'SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
                $pattern
            )
        );

        $registry = [];
        foreach ( DeleteTargets::KNOWN_TABLE_SUFFIXES as $suffix ) {
            $registry[ $this->registry_table_name( $suffix ) ] = true;
        }

        $survivors = [];
        foreach ( (array) $names as $name ) {
            $table = (string) $name;
            if ( preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) === 1
                && ! isset( $registry[ $table ] ) ) {
                $survivors[] = $table;
            }
        }

        return $survivors;
    }

    // ================= OPTIONS =================

    private function delete_plugin_options(): int {
        // G3/B12: حذف فقط از فهرستِ صریحِ نام‌ها (DeleteTargets::KNOWN_OPTION_NAMES)
        // به‌اضافهٔ خانوادهٔ دینامیک cpms_facility_setup_plan_{org} که نامش را
        // FacilitySetupService.php:64 (ثابت OPTION_PREFIX) و :1792 می‌سازند.
        // کشف با یک الگوی باریک انجام می‌شود و داوری نهایی با
        // is_owned_option_name() است؛ حذف دسته‌جمعیِ `cpms_` وجود ندارد.
        $candidates   = DeleteTargets::KNOWN_OPTION_NAMES;
        $placeholders = implode( ', ', array_fill( 0, count( $candidates ), '%s' ) );

        $listed = (array) $this->db->get_col(
            $this->db->prepare(
                'SELECT option_name FROM ' . $this->db->options . ' WHERE option_name IN (' . $placeholders . ')',
                $candidates
            )
        );

        // نویسهٔ `_` در LIKE جانشینِ یک نویسه است، پس این انتخاب فقط برای
        // کشفِ نام‌های همین خانواده است؛ صحتِ نام با str_starts_with سنجیده می‌شود.
        $discovered = (array) $this->db->get_col(
            $this->db->prepare(
                'SELECT option_name FROM ' . $this->db->options . ' WHERE option_name LIKE %s',
                DeleteTargets::FACILITY_SETUP_PLAN_OPTION_PREFIX . '%'
            )
        );

        $names   = array_values( array_unique( array_merge( $listed, $discovered ) ) );
        $deleted = 0;
        foreach ( $names as $name ) {
            $option = (string) $name;
            if ( ! DeleteTargets::is_owned_option_name( $option ) ) {
                continue;
            }

            delete_option( $option );
            ++$deleted;
        }

        return $deleted;
    }

    /**
     * نام‌های صریحِ فقط-حالتِ کامل: کلیدهای page_options (پیش‌فرض، چهار ردیف
     * page-id از DeleteTargets::PAGE_OPTIONS) به‌اضافهٔ
     * DeleteTargets::FULL_MODE_OPTION_NAMES. حذف فقط با delete_option و نامِ
     * دقیق — بدون الگو/LIKE. ردیفِ Option مستقل از نشانِ صفحه حذف می‌شود؛
     * خودِ صفحه‌ها کارِ گامِ صفحه‌ها با قاعدهٔ نشانِ موجود هستند.
     */
    private function delete_full_mode_options(): int {
        $names   = array_merge( array_keys( $this->page_options ), DeleteTargets::FULL_MODE_OPTION_NAMES );
        $deleted = 0;
        foreach ( array_unique( $names ) as $name ) {
            if ( delete_option( (string) $name ) ) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * گامِ پایانیِ حالتِ کامل: Option حالتِ حذف با نامِ دقیق
     * (DeleteModeResolver::OPTION_SETTING) — پس از بازبینی دوبارهٔ حالت و پس
     * از گام‌های دیگر.
     */
    private function delete_mode_setting(): int {
        return delete_option( DeleteModeResolver::OPTION_SETTING ) ? 1 : 0;
    }

    private function delete_plugin_transients(): int {
        // G4/B7: حذف با کلیدِ صریح و delete_transient()/delete_site_transient()
        // (امن در object-cache خارجی؛ بدون SQL مستقیم روی جدول options).
        // فهرست از grepِ set_transient در src/ ساخته شده (کلاس‌های همسایه،
        // فقط خوانده‌شده): notice/transientهای admin + throttles + update-check.
        $actors   = function_exists( 'get_users' ) ? array_map( 'intval', (array) get_users( [ 'fields' => 'ID' ] ) ) : [];
        $actors[] = 0;

        $keys = [
            'cpms_clinic_management_notice',
            'cpms_reception_recovery_notice',
            'cpms_clinic_notice',
            'cpms_activation_redirect_uid',
            'cpms_onboarding_seen',
            'cpms_wizard_notice',
            'cpms_custom_roles_notice',
            'cpms_facility_notice_',
            'cpms_finance_delegation_notice_',
            'cpms_first_practice_setup_notice',
            'cpms_location_notice',
            'cpms_org_bootstrap_notice_',
            'cpms_org_membership_notice_',
            'cpms_patient_notice',
            'cpms_roles_notice',
            'cpms_staff_notice',
            'cpms_sys_notice',
            'cpms_cron_autorepair_seen',
            'cpms_db_engine_unsupported_throttle',
            'cpms_db_engine_unreadable_throttle',
            'cpms_migrate_lock',
            // کشِ بررسیِ به‌روزرسانی — UpdateService.php:28 (CACHE_PREFIX) و
            // :114 (کلید = PREFIX . '_' . channel . '_' . fingerprint)؛ channel
            // فقط stable|beta است (SystemPage.php:621/:647) و fingerprint بدونِ
            // مرزِ حقوقی 'none' می‌شود (UpdateRightsBoundary.php:62-64). گونهٔ
            // مرزدار (until-<عدد>) در این فهرست نیست و با کلیدِ صریح پوشش
            // داده نمی‌شود.
            'cpms_update_check_stable_none',
            'cpms_update_check_beta_none',
            'cpms_mp_form_state_',
        ];
        foreach ( $actors as $actor ) {
            $keys[] = 'cpms_clinic_management_notice_' . $actor;
            $keys[] = 'cpms_reception_recovery_notice_' . $actor;
            $keys[] = 'cpms_custom_roles_notice_' . $actor;
            $keys[] = 'cpms_facility_notice_' . $actor;
            $keys[] = 'cpms_finance_delegation_notice_' . $actor;
            $keys[] = 'cpms_first_practice_setup_notice_' . $actor;
            $keys[] = 'cpms_org_bootstrap_notice_' . $actor;
            $keys[] = 'cpms_org_membership_notice_' . $actor;
            $keys[] = 'cpms_mp_form_state_' . $actor;
        }

        $deleted = 0;
        foreach ( array_unique( $keys ) as $key ) {
            if ( function_exists( 'delete_transient' ) && delete_transient( $key ) ) {
                ++$deleted;
            }
            if ( function_exists( 'delete_site_transient' ) && delete_site_transient( $key ) ) {
                ++$deleted;
            }
        }

        return $deleted;
    }

    // ================= ROLES / CAPS =================

    /**
     * @return array{roles:int, caps:int}
     */
    private function remove_plugin_roles_and_caps(): array {
        $removed_roles = 0;

        foreach ( $this->role_names as $role ) {
            if ( get_role( $role ) !== null ) {
                remove_role( $role );
                ++$removed_roles;
            }
        }

        $removed_caps = 0;
        if ( function_exists( 'wp_roles' ) ) {
            $wp_roles = wp_roles();
            foreach ( array_keys( (array) $wp_roles->roles ) as $role_name ) {
                $role = get_role( (string) $role_name );
                if ( $role === null ) {
                    continue;
                }

                foreach ( $this->cap_names as $cap ) {
                    if ( $role->has_cap( $cap ) ) {
                        $role->remove_cap( $cap );
                        ++$removed_caps;
                    }
                }
            }
        }

        return ['roles' => $removed_roles, 'caps' => $removed_caps];
    }

    /**
     * @return list<string>
     */
    private static function cpms_roles(): array {
        return [
            RolesAndCapabilities::ROLE_PATIENT,
            RolesAndCapabilities::ROLE_SECRETARY,
            RolesAndCapabilities::ROLE_DOCTOR,
            RolesAndCapabilities::ROLE_ACCOUNTANT,
            RolesAndCapabilities::ROLE_MANAGER,
        ];
    }

    /**
     * @return list<string>
     */
    private static function cpms_caps(): array {
        return array_values(
            array_unique(
                array_merge(
                    RolesAndCapabilities::ALL_CAPS,
                    [RolesAndCapabilities::CONFIG, RolesAndCapabilities::SMS_CONFIG]
                )
            )
        );
    }

    // ================= CRON =================

    private function delete_plugin_cron_events(): int {
        if ( ! function_exists( '_get_cron_array' ) || ! function_exists( 'wp_unschedule_event' ) ) {
            return 0;
        }

        $cron = _get_cron_array();
        if ( ! is_array( $cron ) ) {
            return 0;
        }

        $removed = 0;
        foreach ( $cron as $timestamp => $hooks ) {
            if ( ! is_array( $hooks ) ) {
                continue;
            }

            foreach ( $hooks as $hook => $events ) {
                $name = (string) $hook;
                if ( ! str_starts_with( $name, $this->cron_prefix ) ) {
                    continue;
                }

                foreach ( (array) $events as $event ) {
                    $args = is_array( $event ) && isset( $event['args'] ) ? (array) $event['args'] : [];
                    wp_unschedule_event( (int) $timestamp, $name, $args );
                    ++$removed;
                }
            }
        }

        return $removed;
    }

    // ================= HELPERS =================

    private function table_exists( string $table ): bool {
        $found = $this->db->get_var(
            $this->db->prepare(
                'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s LIMIT 1',
                $table
            )
        );

        return (string) $found === '1';
    }

    /**
     * اجرای یک گام؛ خطا در لیست خطاها ثبت می‌شود و گام‌های بعدی ادامه می‌یابند.
     */
    private function guard( callable $callback, array &$errors, mixed $fallback = 0 ): mixed {
        try {
            return $callback();
        } catch ( \Throwable $e ) {
            $errors[] = get_class( $e ) . ':' . $e->getMessage();

            return $fallback;
        }
    }

    /**
     * جدول‌های پیوندِ کاربر (نسبت به پیشوندِ جدول) — منبع شناسه‌های نامزد.
     *
     * @return list<string>
     */
    private static function default_user_link_tables(): array {
        return [
            'patient_logins',
            'patient_user_links',
            'patient_identity_links',
            'clinic_memberships',
            'clinicians',
            'organization_memberships',
        ];
    }

    /**
     * ریشهٔ پیش‌فرضِ خصوصی (OD-7) — F2: خودِ ریشه هرگز حذف نمی‌شود؛ فقط
     * پوشه‌های per-clinic و پوشه‌های بکاپِ ثبت‌شده زیر آن هدف‌اند. ریشه‌های
     * قدیمی داخل wp-content عمداً در این فهرست نیستند (ردپای کوچک، پذیرفته).
     *
     * @return list<array{path:string, kind:string}>
     */
    private static function default_file_roots(): array {
        $roots = [];

        if ( class_exists( PrivateStorageLocation::class ) ) {
            $private = PrivateStorageLocation::root();
            if ( $private !== '' ) {
                $roots[] = ['path' => $private, 'kind' => 'private'];
            }
        }

        return $roots;
    }
}
