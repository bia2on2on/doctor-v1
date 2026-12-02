<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Infrastructure\Storage\PrivateStorageLocation;

/**
 * UNINSTALL-TWO-MODES — اجراکنندهٔ حذف با دو حالت.
 *
 * D4 (keep): فقط اقلام موقت — Transientهای cpms_*، رویدادهای WP-Cron با پیشوند
 * `cpms_`، و مقدار armed. جدول‌ها، دفتر مهاجرت، تنظیم‌ها، اسرار، نقش‌ها،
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
    private string $tablePrefix;
    private string $optionPrefix;
    private string $cronPrefix;

    /** @var list<array{path:string, wholesale:bool}> */
    private array $fileRoots;

    /** @var array<string, string> */
    private array $pageOptions;

    private bool $deleteUsers;

    /** @var list<string> */
    private array $userLinkTables;

    /** @var list<string> */
    private array $roleNames;

    /** @var list<string> */
    private array $capNames;

    /**
     * @param array{
     *   table_prefix?:string,
     *   option_prefix?:string,
     *   cron_prefix?:string,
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
        $this->tablePrefix  = (string) ( $config['table_prefix'] ?? ( $this->db->prefix . DeleteTargets::OPTION_PREFIX ) );
        $this->optionPrefix = (string) ( $config['option_prefix'] ?? DeleteTargets::OPTION_PREFIX );
        $this->cronPrefix   = (string) ( $config['cron_prefix'] ?? DeleteTargets::CRON_HOOK_PREFIX );
        $this->fileRoots    = isset( $config['file_roots'] ) && is_array( $config['file_roots'] )
            ? array_values( $config['file_roots'] )
            : self::defaultFileRoots();
        $this->pageOptions  = isset( $config['page_options'] ) && is_array( $config['page_options'] )
            ? $config['page_options']
            : DeleteTargets::PAGE_OPTIONS;
        $this->deleteUsers  = (bool) ( $config['delete_users'] ?? true );
        $this->userLinkTables = isset( $config['user_link_tables'] ) && is_array( $config['user_link_tables'] )
            ? array_values( $config['user_link_tables'] )
            : self::defaultUserLinkTables();
        $this->roleNames = isset( $config['role_names'] ) && is_array( $config['role_names'] )
            ? array_values( $config['role_names'] )
            : self::cpmsRoles();
        $this->capNames = isset( $config['cap_names'] ) && is_array( $config['cap_names'] )
            ? array_values( $config['cap_names'] )
            : self::cpmsCaps();
    }

    /**
     * اجرای حالت مؤثر (D1).
     *
     * @return array<string, mixed>
     */
    public function run( int $now = 0 ): array {
        $mode = $this->store->resolve( $now );

        return $mode === DeleteModeResolver::MODE_FULL ? $this->executeFull( $now ) : $this->executeKeep();
    }

    // ================= KEEP =================

    /**
     * @return array<string, mixed>
     */
    public function executeKeep(): array {
        $counts = [
            'mode'        => DeleteModeResolver::MODE_KEEP,
            'transients'  => 0,
            'cron'        => 0,
            'armed'       => 0,
            'errors'      => [],
        ];

        $counts['transients'] = $this->guard( fn (): int => $this->deletePluginTransients(), $counts['errors'] );
        $counts['cron']       = $this->guard( fn (): int => $this->deletePluginCronEvents(), $counts['errors'] );
        $counts['armed']      = $this->guard( function (): int {
            $had = $this->store->armed() !== null;
            $this->store->clearArmed();

            return $had ? 1 : 0;
        }, $counts['errors'] );

        return $counts;
    }

    // ================= FULL =================

    /**
     * @return array<string, mixed>
     */
    public function executeFull( int $now = 0 ): array {
        $counts = [
            'mode'          => DeleteModeResolver::MODE_FULL,
            'users_deleted' => 0,
            'users_stripped' => 0,
            'pages'         => 0,
            'files'         => 0,
            'roots_skipped' => 0,
            'tables'        => 0,
            'options'       => 0,
            'transients'    => 0,
            'roles'         => 0,
            'caps'          => 0,
            'cron'          => 0,
            'errors'        => [],
        ];

        // (1) بازبینی دوبارهٔ حالت با همان زمان — تصمیم پیش از هر حذف.
        if ( $this->store->resolve( $now ) !== DeleteModeResolver::MODE_FULL ) {
            return $this->executeKeep();
        }

        // (2) COLLECT — پیش از هر drop.
        $collection = $this->collectTargets();

        // (3) کاربران.
        $users = $this->guard( fn (): array => $this->removePluginUsers( $collection['user_ids'] ), $counts['errors'], [] );
        $counts['users_deleted']  = (int) ( $users['deleted'] ?? 0 );
        $counts['users_stripped'] = (int) ( $users['stripped'] ?? 0 );

        // (4) صفحه‌ها.
        $counts['pages'] = $this->guard( fn (): int => $this->deletePortalPages( $collection['page_ids'] ), $counts['errors'], 0 );

        // (5) فایل‌ها و بکاپ‌ها.
        $files = $this->guard( fn (): array => $this->deleteFileRoots( $collection['file_roots'] ), $counts['errors'], [] );
        $counts['files']         = (int) ( $files['removed'] ?? 0 );
        $counts['roots_skipped'] = (int) ( $files['skipped'] ?? 0 );

        // (6) جدول‌ها.
        $counts['tables'] = $this->guard( fn (): int => $this->dropPluginTables(), $counts['errors'], 0 );

        // (7) گزینه‌ها، Transientها، نقش‌ها/قابلیت‌ها، کرون.
        $counts['options']    = $this->guard( fn (): int => $this->deletePluginOptions(), $counts['errors'], 0 );
        $roles = $this->guard( fn (): array => $this->removePluginRolesAndCaps(), $counts['errors'], [] );
        $counts['roles'] = (int) ( $roles['roles'] ?? 0 );
        $counts['caps']  = (int) ( $roles['caps'] ?? 0 );
        $counts['cron']  = $this->guard( fn (): int => $this->deletePluginCronEvents(), $counts['errors'], 0 );

        return $counts;
    }

    // ================= COLLECT =================

    /**
     * @return array{user_ids:list<int>, page_ids:array<string,int>, file_roots:list<array{path:string, wholesale:bool}>}
     */
    private function collectTargets(): array {
        $errors = [];

        return [
            'user_ids'   => $this->guard( fn (): array => $this->collectUserIds(), $errors, [] ),
            'page_ids'   => $this->guard( fn (): array => $this->collectPageIds(), $errors, [] ),
            'file_roots' => $this->collectFileRoots(),
        ];
    }

    /**
     * @return list<int>
     */
    private function collectUserIds(): array {
        $ids = [];

        foreach ( $this->userLinkTables as $suffix ) {
            $table = $this->tablePrefix . $suffix;
            if ( ! $this->tableExists( $table ) ) {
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
            if ( $id > 0 && DeleteTargets::isPluginCreatedLogin( $login, $email ) ) {
                $ids[ $id ] = $id;
            }
        }

        return array_values( $ids );
    }

    /**
     * @return array<string, int>
     */
    private function collectPageIds(): array {
        $found = [];
        foreach ( $this->pageOptions as $option => $slug ) {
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
    private function collectFileRoots(): array {
        $roots = $this->fileRoots;

        $configured = get_option( 'cpms_backup_storage_path', '' );
        if ( is_string( $configured ) && trim( $configured ) !== '' ) {
            $roots[] = ['path' => trim( $configured ), 'wholesale' => false];
        }

        // `files.storage_path` سطح Clinic در جدول settings — پیش از drop خوانده می‌شود.
        $settings_table = $this->tablePrefix . 'settings';
        if ( $this->tableExists( $settings_table ) ) {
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
     * @param list<int> $candidateIds
     *
     * @return array{deleted:int, stripped:int}
     */
    private function removePluginUsers( array $candidateIds ): array {
        $deleted  = 0;
        $stripped = 0;

        if ( ! $this->deleteUsers ) {
            return ['deleted' => 0, 'stripped' => 0];
        }

        if ( ! function_exists( 'wp_delete_user' ) ) {
            require_once ABSPATH . 'wp-admin/includes/user.php'; // @phpstan-ignore requireOnce.fileNotFound
        }

        foreach ( $candidateIds as $userId ) {
            $user = get_userdata( (int) $userId );
            if ( ! $user instanceof \WP_User ) {
                continue;
            }

            $decision = $this->userDecision( $user );
            if ( $decision === 'delete' ) {
                if ( wp_delete_user( (int) $user->ID ) ) {
                    $deleted++;
                }
                continue;
            }

            if ( $this->stripPluginUser( $user ) ) {
                $stripped++;
            }
        }

        return ['deleted' => $deleted, 'stripped' => $stripped];
    }

    private function userDecision( \WP_User $user ): string {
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

        if ( $this->userOwnsContent( $id ) ) {
            return 'keep';
        }

        $createdByPlugin = DeleteTargets::isPluginCreatedLogin( (string) $user->user_login, (string) $user->user_email );

        if ( $createdByPlugin && $roles !== [] && array_diff( $roles, $this->roleNames ) === [] ) {
            return 'delete';
        }

        return 'strip';
    }

    private function userOwnsContent( int $userId ): bool {
        $posts = (int) $this->db->get_var(
            $this->db->prepare( 'SELECT COUNT(*) FROM ' . $this->db->posts . ' WHERE post_author = %d', $userId )
        );
        if ( $posts > 0 ) {
            return true;
        }

        $comments = (int) $this->db->get_var(
            $this->db->prepare( 'SELECT COUNT(*) FROM ' . $this->db->comments . ' WHERE user_id = %d', $userId )
        );

        return $comments > 0;
    }

    private function stripPluginUser( \WP_User $user ): bool {
        $touched = false;
        $id      = (int) $user->ID;

        $previous = get_user_meta( $id, 'cpms_previous_role', true );

        foreach ( $this->roleNames as $role ) {
            if ( in_array( $role, (array) $user->roles, true ) ) {
                $user->remove_role( $role );
                $touched = true;
            }
        }

        foreach ( $this->capNames as $cap ) {
            if ( $user->has_cap( $cap ) ) {
                $user->remove_cap( $cap );
                $touched = true;
            }
        }

        foreach ( $this->pluginUserMetaKeys( $id ) as $key ) {
            delete_user_meta( $id, $key );
            $touched = true;
        }

        if ( is_string( $previous ) && $previous !== '' && ! in_array( $previous, $this->roleNames, true ) && get_role( $previous ) !== null ) {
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
    private function pluginUserMetaKeys( int $userId ): array {
        $keys = get_user_meta( $userId, '', false );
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
     * @param array<string, int> $pageIds option => post id
     */
    private function deletePortalPages( array $pageIds ): int {
        $deleted = 0;

        foreach ( array_values( $pageIds ) as $postId ) {
            $post = get_post( (int) $postId );
            if ( ! $post instanceof \WP_Post ) {
                continue;
            }

            if ( $post->post_type !== 'page' || $post->post_status !== 'publish' ) {
                continue;
            }

            $slug = array_search( (string) $post->post_name, $this->pageOptions, true );
            if ( $slug === false ) {
                continue;
            }

            if ( wp_delete_post( (int) $post->ID, true ) ) {
                $deleted++;
            }
        }

        return $deleted;
    }

    // ================= FILES =================

    /**
     * @param list<array{path:string, wholesale:bool}> $roots
     *
     * @return array{removed:int, skipped:int}
     */
    private function deleteFileRoots( array $roots ): array {
        $removed = 0;
        $skipped = 0;

        foreach ( $roots as $root ) {
            $path = (string) ( $root['path'] ?? '' );
            $verdict = DeletePathGuard::classify( $path, $this->forbiddenRoots() );
            if ( ! $verdict['allowed'] ) {
                $skipped++;
                continue;
            }

            $target = (string) $verdict['real'];
            if ( (bool) ( $root['wholesale'] ?? true ) ) {
                if ( ! is_dir( $target ) ) {
                    continue;
                }
                $this->removeTree( $target );
                $removed++;
                continue;
            }

            foreach ( DeletePathGuard::knownSubdirectories() as $name ) {
                $child = rtrim( $target, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . $name;
                if ( is_dir( $child ) && ! is_link( $child ) ) {
                    $this->removeTree( $child );
                    $removed++;
                }
            }
        }

        return ['removed' => $removed, 'skipped' => $skipped];
    }

    private function removeTree( string $path ): void {
        if ( is_link( $path ) ) {
            unlink( $path );

            return;
        }

        if ( is_file( $path ) ) {
            unlink( $path );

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
                    unlink( $child );
                    continue;
                }

                if ( is_dir( $child ) ) {
                    $this->removeTree( $child );
                }
            }
        }

        rmdir( $path );
    }

    /**
     * @return list<string>
     */
    private function forbiddenRoots(): array {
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

    private function dropPluginTables(): int {
        $pattern = DeleteTargets::tableLikePattern( $this->tablePrefix, [$this->db, 'esc_like'] );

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
                $dropped++;
            }
        } finally {
            $restore = is_numeric( $previous ) && (int) $previous === 0 ? 0 : 1;
            $this->db->query( $this->db->prepare( 'SET FOREIGN_KEY_CHECKS=%d', $restore ) );
        }

        return $dropped;
    }

    // ================= OPTIONS =================

    private function deletePluginOptions(): int {
        $patterns = array_merge(
            [DeleteTargets::optionLikePattern( [$this->db, 'esc_like'], $this->optionPrefix )],
            DeleteTargets::transientLikePatterns( [$this->db, 'esc_like'], $this->optionPrefix )
        );

        $placeholders = implode( ' OR ', array_fill( 0, count( $patterns ), 'option_name LIKE %s' ) );
        $names = $this->db->get_col(
            $this->db->prepare(
                'SELECT option_name FROM ' . $this->db->options . ' WHERE ' . $placeholders,
                $patterns
            )
        );

        $deleted = 0;
        foreach ( (array) $names as $name ) {
            $option = (string) $name;
            if ( ! DeleteTargets::isPluginOptionName( $option, $this->optionPrefix ) ) {
                continue;
            }

            delete_option( $option );
            $deleted++;
        }

        return $deleted;
    }

    private function deletePluginTransients(): int {
        $patterns = DeleteTargets::transientLikePatterns( [$this->db, 'esc_like'], $this->optionPrefix );

        $placeholders = implode( ' OR ', array_fill( 0, count( $patterns ), 'option_name LIKE %s' ) );
        $names = $this->db->get_col(
            $this->db->prepare(
                'SELECT option_name FROM ' . $this->db->options . ' WHERE ' . $placeholders,
                $patterns
            )
        );

        $deleted = 0;
        foreach ( (array) $names as $name ) {
            $option = (string) $name;
            if ( ! DeleteTargets::isPluginOptionName( $option, $this->optionPrefix ) ) {
                continue;
            }

            delete_option( $option );
            $deleted++;
        }

        return $deleted;
    }

    // ================= ROLES / CAPS =================

    /**
     * @return array{roles:int, caps:int}
     */
    private function removePluginRolesAndCaps(): array {
        $removedRoles = 0;

        foreach ( $this->roleNames as $role ) {
            if ( get_role( $role ) !== null ) {
                remove_role( $role );
                $removedRoles++;
            }
        }

        $removedCaps = 0;
        if ( function_exists( 'wp_roles' ) ) {
            $wpRoles = wp_roles();
            foreach ( array_keys( (array) $wpRoles->roles ) as $roleName ) {
                $role = get_role( (string) $roleName );
                if ( $role === null ) {
                    continue;
                }

                foreach ( $this->capNames as $cap ) {
                    if ( $role->has_cap( $cap ) ) {
                        $role->remove_cap( $cap );
                        $removedCaps++;
                    }
                }
            }
        }

        return ['roles' => $removedRoles, 'caps' => $removedCaps];
    }

    /**
     * @return list<string>
     */
    private static function cpmsRoles(): array {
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
    private static function cpmsCaps(): array {
        return array_values( array_unique( array_merge(
            RolesAndCapabilities::ALL_CAPS,
            [RolesAndCapabilities::CONFIG, RolesAndCapabilities::SMS_CONFIG]
        ) ) );
    }

    // ================= CRON =================

    private function deletePluginCronEvents(): int {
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
                if ( ! str_starts_with( $name, $this->cronPrefix ) ) {
                    continue;
                }

                foreach ( (array) $events as $event ) {
                    $args = is_array( $event ) && isset( $event['args'] ) ? (array) $event['args'] : [];
                    wp_unschedule_event( (int) $timestamp, $name, $args );
                    $removed++;
                }
            }
        }

        return $removed;
    }

    // ================= HELPERS =================

    private function tableExists( string $table ): bool {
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
    private function guard( callable $fn, array &$errors, mixed $default = 0 ): mixed {
        try {
            return $fn();
        } catch ( \Throwable $e ) {
            $errors[] = get_class( $e ) . ':' . $e->getMessage();

            return $default;
        }
    }

    /**
     * جدول‌های پیوندِ کاربر (نسبت به پیشوندِ جدول) — منبع شناسه‌های نامزد.
     *
     * @return list<string>
     */
    private static function defaultUserLinkTables(): array {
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
    private static function defaultFileRoots(): array {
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
