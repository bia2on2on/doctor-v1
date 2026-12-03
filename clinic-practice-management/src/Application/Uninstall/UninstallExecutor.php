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
 * D5 (full): ترتیب کاربر/صفحه/فایل/جدول/گزینه‌ها-نقش‌ها-کرون؛ هر گام مستقل و
 * خطای یک گام بقیه را متوقف نمی‌کند. شمارش‌ها برمی‌گردند (بدون داده پزشکی).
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

    private string $table_prefix;
    private string $option_prefix;
    private string $cron_prefix;
    /** @var list<int>|null */
    private ?array $allowed_user_ids;

    /** @var list<array{path:string, wholesale:bool}> */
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
     *   option_prefix?:string,
     *   cron_prefix?:string,
     *   allowed_user_ids?:list<int>,
     *   file_roots?:list<array{path:string, wholesale:bool}>,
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
        $this->option_prefix    = (string) ( $config['option_prefix'] ?? DeleteTargets::OPTION_PREFIX );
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
            'mode'           => DeleteModeResolver::MODE_FULL,
            'users_deleted'  => 0,
            'users_stripped' => 0,
            'users_kept'     => [],
            'pages'          => 0,
            'pages_kept'     => [],
            'files'          => 0,
            'roots_skipped'  => 0,
            'tables'         => 0,
            'options'        => 0,
            'transients'     => 0,
            'roles'          => 0,
            'caps'           => 0,
            'cron'           => 0,
            'errors'         => [],
        ];

        // (1) بازبینی دوبارهٔ حالت با همان زمان — تصمیم پیش از هر حذف.
        if ( $this->store->resolve( $now ) !== DeleteModeResolver::MODE_FULL ) {
            return $this->execute_keep();
        }

        // (2) COLLECT — پیش از هر drop.
        $collection = $this->collect_targets();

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

        // (6) جدول‌ها.
        $counts['tables'] = $this->guard( fn (): int => $this->drop_plugin_tables(), $counts['errors'], 0 );

        // (7) گزینه‌ها، Transientها، نقش‌ها/قابلیت‌ها، کرون.
        $counts['options'] = $this->guard( fn (): int => $this->delete_plugin_options(), $counts['errors'], 0 );
        $roles             = $this->guard( fn (): array => $this->remove_plugin_roles_and_caps(), $counts['errors'], [] );
        $counts['roles']   = (int) ( $roles['roles'] ?? 0 );
        $counts['caps']    = (int) ( $roles['caps'] ?? 0 );
        $counts['cron']    = $this->guard( fn (): int => $this->delete_plugin_cron_events(), $counts['errors'], 0 );

        return $counts;
    }

    // ================= COLLECT =================

    /**
     * @return array{user_ids:list<int>, page_ids:array<string,int>, file_roots:list<array{path:string, wholesale:bool}>}
     */
    private function collect_targets(): array {
        $errors = [];

        return [
            'user_ids'   => $this->guard( fn (): array => $this->collect_user_ids(), $errors, [] ),
            'page_ids'   => $this->guard( fn (): array => $this->collect_page_ids(), $errors, [] ),
            'file_roots' => $this->collect_file_roots(),
        ];
    }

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
     * @return list<array{path:string, wholesale:bool}>
     */
    private function collect_file_roots(): array {
        $roots = $this->file_roots;

        $configured = get_option( 'cpms_backup_storage_path', '' );
        if ( is_string( $configured ) && trim( $configured ) !== '' ) {
            $roots[] = ['path' => trim( $configured ), 'wholesale' => false];
        }

        // `files.storage_path` سطح Clinic در جدول settings — پیش از drop خوانده می‌شود.
        $settings_table = $this->table_prefix . 'settings';
        if ( $this->table_exists( $settings_table ) ) {
            $rows = $this->db->get_col(
                $this->db->prepare(
                    'SELECT DISTINCT value_json FROM %i WHERE `key` IN (%s, %s)',
                    $settings_table,
                    'files.storage_path',
                    'backup.storage_path'
                )
            );
            foreach ( (array) $rows as $raw ) {
                $decoded = json_decode( (string) $raw, true );
                if ( is_string( $decoded ) && trim( $decoded ) !== '' ) {
                    $roots[] = ['path' => trim( $decoded ), 'wholesale' => false];
                }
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
     * @param list<array{path:string, wholesale:bool}> $roots
     *
     * @return array{removed:int, skipped:int}
     */
    private function delete_file_roots( array $roots ): array {
        $removed = 0;
        $skipped = 0;

        foreach ( $roots as $root ) {
            $path    = (string) ( $root['path'] ?? '' );
            $verdict = DeletePathGuard::classify( $path, $this->forbidden_roots() );
            if ( ! $verdict['allowed'] ) {
                ++$skipped;
                continue;
            }

            $target = (string) $verdict['real'];
            if ( (bool) ( $root['wholesale'] ?? true ) ) {
                if ( ! is_dir( $target ) ) {
                    continue;
                }
                $this->remove_tree( $target );
                ++$removed;
                continue;
            }

            foreach ( DeletePathGuard::known_subdirectories() as $name ) {
                $child = rtrim( $target, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . $name;
                if ( is_dir( $child ) && ! is_link( $child ) ) {
                    $this->remove_tree( $child );
                    ++$removed;
                }
            }
        }

        return ['removed' => $removed, 'skipped' => $skipped];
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

    private function drop_plugin_tables(): int {
        $pattern = DeleteTargets::table_like_pattern( $this->table_prefix, [$this->db, 'esc_like'] );

        $names = $this->db->get_col(
            $this->db->prepare(
                'SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
                $pattern
            )
        );

        $previous = $this->db->get_var( 'SELECT @@SESSION.foreign_key_checks' );
        $this->db->query( 'SET FOREIGN_KEY_CHECKS=0' );

        $dropped = 0;
        try {
            foreach ( (array) $names as $name ) {
                $table = (string) $name;
                if ( preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) !== 1 ) {
                    continue;
                }

                $this->db->query( $this->db->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
                ++$dropped;
            }
        } finally {
            $restore = is_numeric( $previous ) && (int) $previous === 0 ? 0 : 1;
            $this->db->query( $this->db->prepare( 'SET FOREIGN_KEY_CHECKS=%d', $restore ) );
        }

        return $dropped;
    }

    // ================= OPTIONS =================

    private function delete_plugin_options(): int {
        $patterns = array_merge(
            [DeleteTargets::option_like_pattern( [$this->db, 'esc_like'], $this->option_prefix )],
            DeleteTargets::transient_like_patterns( [$this->db, 'esc_like'], $this->option_prefix )
        );

        $placeholders = implode( ' OR ', array_fill( 0, count( $patterns ), 'option_name LIKE %s' ) );
        $names        = $this->db->get_col(
            $this->db->prepare(
                'SELECT option_name FROM ' . $this->db->options . ' WHERE ' . $placeholders,
                $patterns
            )
        );

        $deleted = 0;
        foreach ( (array) $names as $name ) {
            $option = (string) $name;
            if ( ! DeleteTargets::is_plugin_option_name( $option, $this->option_prefix ) ) {
                continue;
            }

            delete_option( $option );
            ++$deleted;
        }

        return $deleted;
    }

    private function delete_plugin_transients(): int {
        $patterns = DeleteTargets::transient_like_patterns( [$this->db, 'esc_like'], $this->option_prefix );

        $placeholders = implode( ' OR ', array_fill( 0, count( $patterns ), 'option_name LIKE %s' ) );
        $names        = $this->db->get_col(
            $this->db->prepare(
                'SELECT option_name FROM ' . $this->db->options . ' WHERE ' . $placeholders,
                $patterns
            )
        );

        $deleted = 0;
        foreach ( (array) $names as $name ) {
            $option = (string) $name;
            if ( ! DeleteTargets::is_plugin_option_name( $option, $this->option_prefix ) ) {
                continue;
            }

            delete_option( $option );
            ++$deleted;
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
     * ریشه‌های پیش‌فرضِ ساختهٔ افزونه.
     *
     * @return list<array{path:string, wholesale:bool}>
     */
    private static function default_file_roots(): array {
        $roots = [];

        if ( class_exists( PrivateStorageLocation::class ) ) {
            $private = PrivateStorageLocation::root();
            if ( $private !== '' ) {
                $roots[] = ['path' => $private, 'wholesale' => true];
                $roots[] = ['path' => rtrim( $private, '/' ) . '/cpms-backups', 'wholesale' => true];
            }
        }

        if ( defined( 'WP_CONTENT_DIR' ) ) {
            $content = (string) WP_CONTENT_DIR;
            if ( $content !== '' ) {
                $roots[] = ['path' => rtrim( $content, '/' ) . '/clinic-files', 'wholesale' => true];
                $roots[] = ['path' => rtrim( $content, '/' ) . '/cpms-backups', 'wholesale' => true];
            }
        }

        return $roots;
    }
}
