<?php

declare(strict_types=1);

namespace ClinicCore\Application\Backup;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WeakMap;
use WP_Error;
use WP_User;

/** Request-bound restrictions for a durable restore marker. */
final class RestoreBarrierGate {
    public const ERROR_CODE = 'cpms_restore_blocked';

    /** @var WeakMap<WP_Error, list<string>>|null */
    private static ?WeakMap $login_denials = null;

    public static function register(): void {
        add_action( 'login_init', [ self::class, 'guard_login_action' ], PHP_INT_MIN ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress login entry point.
        add_action( 'init', [ self::class, 'guard_worker' ], PHP_INT_MIN ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register on an existing WordPress core hook.
        add_action( 'admin_init', [ self::class, 'guard_admin' ], PHP_INT_MIN ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register on an existing WordPress core hook.
        add_action( 'template_redirect', [ self::class, 'guard_frontend' ], PHP_INT_MIN ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register on an existing WordPress core hook.
        add_filter( 'wp_authenticate_user', [ self::class, 'guard_password_check' ], PHP_INT_MIN ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core applies this before password rehash.
        add_filter( 'wp_is_application_passwords_available_for_user', [ self::class, 'guard_application_passwords' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core checks availability before recording usage.
        add_filter( 'authenticate', [ self::class, 'guard_login' ], PHP_INT_MAX, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register on an existing WordPress core hook.
        add_filter( 'rest_authentication_errors', [ self::class, 'guard_rest' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register on an existing WordPress core hook.
        add_filter( 'rest_pre_dispatch', [ self::class, 'guard_rest' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register on an existing WordPress core hook.
        add_filter( 'pre_do_shortcode_tag', [ self::class, 'guard_shortcode' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register on an existing WordPress core hook.
        add_action( 'shutdown', [ RestoreBarrierStore::class, 'flush_memo' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Drop the per-request presence memo at request end.
        add_action( 'add_option_' . RestoreBarrierStore::OPTION, [ RestoreBarrierStore::class, 'flush_memo' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- External option writes must not be served from a stale memo.
        add_action( 'update_option_' . RestoreBarrierStore::OPTION, [ RestoreBarrierStore::class, 'flush_memo' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- External option writes must not be served from a stale memo.
        add_action( 'delete_option_' . RestoreBarrierStore::OPTION, [ RestoreBarrierStore::class, 'flush_memo' ], PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- External option deletes must not be served from a stale memo.
    }

    public static function guard_rest( mixed $result ): mixed {
        return self::blocked() ? self::error() : $result;
    }

    public static function guard_login_action(): void {
        // Core resolves the action (including key-based resets) before login_init.
        global $action;
        if ( ! in_array( $action, [ 'login', 'logout' ], true ) && self::blocked() ) {
            self::deny();
        }
    }

    public static function guard_password_check( mixed $result ): mixed {
        if ( ! self::blocked() ) {
            return $result;
        }
        if ( ! self::is_recovery_user( $result ) ) {
            return self::error();
        }

        try {
            return App::loginRateLimiter()->is_login_throttled( $result->user_login ) ? self::error() : $result;
        } catch ( \Throwable ) {
            // WP 7.1.3 applies wp_authenticate_user without a catch (user.php:203).
            // Fail closed with the same error the guard already returns — no new
            // error code, no session/cookie state, no escape. The error is
            // identical for known and unknown accounts (self::error() is
            // parameterless).
            return self::error();
        }
    }

    public static function guard_login( mixed $result, string $identifier = '' ): mixed {
        if ( ! self::blocked() || self::is_recovery_user( $result ) ) {
            return $result;
        }

        // WP can try both a username and an email lookup for one identifier.
        // Account only for eligible accounts, using the same bucket as the precheck.
        $accounts = [];
        if ( '' !== $identifier ) {
            $candidates = [ get_user_by( 'login', $identifier ), is_email( $identifier ) ? get_user_by( 'email', $identifier ) : false ];
            foreach ( $candidates as $candidate ) {
                if ( self::is_recovery_user( $candidate ) ) {
                    $accounts[ $candidate->ID ] = $candidate->user_login;
                }
            }
        }
        $error                         = self::error();
        self::$login_denials         ??= new WeakMap();
        self::$login_denials[ $error ] = array_values( $accounts );

        return $error;
    }

    /**
     * Null means this exact error was not issued by the final barrier login gate.
     *
     * @return list<string>|null
     */
    public static function recovery_failure_accounts( WP_Error $error ): ?array {
        return self::$login_denials[ $error ] ?? null;
    }

    /** @phpstan-assert-if-true WP_User $user */
    private static function is_recovery_user( mixed $user ): bool {
        return $user instanceof WP_User && user_can( $user, 'manage_options' ) && user_can( $user, RolesAndCapabilities::CONFIG );
    }

    public static function guard_application_passwords( bool $available ): bool {
        return $available && ! self::blocked();
    }

    public static function guard_shortcode( mixed $result ): mixed {
        return self::blocked() ? '' : $result;
    }

    public static function guard_frontend(): void {
        if ( self::blocked() ) {
            self::deny();
        }
    }

    public static function guard_worker(): void {
        if ( ! self::blocked() ) {
            return;
        }
        $script    = isset( $_SERVER['SCRIPT_FILENAME'] ) ? realpath( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_FILENAME'] ) ) ) : false;
        $arguments = isset( $GLOBALS['argv'] ) && is_array( $GLOBALS['argv'] ) ? $GLOBALS['argv'] : [];
        if ( self::is_restore_teardown_cli( $script, $arguments ) ) {
            return;
        }
        if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || dirname( __DIR__, 3 ) . '/bin/cpms' === $script ) {
            self::deny();
        }
    }

    /** Permit only the existing CLI teardown command to reach the fenced recovery path. */
    private static function is_restore_teardown_cli( string|false $script, array $arguments ): bool {
        return PHP_SAPI === 'cli'
            && dirname( __DIR__, 3 ) . '/bin/cpms' === $script
            && 3 === count( $arguments )
            && 'restore' === ( $arguments[1] ?? null )
            && 'teardown' === ( $arguments[2] ?? null );
    }

    public static function guard_admin(): void {
        if ( ! self::blocked() ) {
            return;
        }
        global $pagenow;
        // Only the read-only recovery screen; no admin-post action is exempted.
        $page   = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Classify a read-only screen, not a mutation.
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        if ( 'admin.php' === $pagenow && 'GET' === $method && 'cpms-system' === $page && current_user_can( 'manage_options' ) && current_user_can( RolesAndCapabilities::CONFIG ) ) {
            return;
        }
        self::deny();
    }

    public static function blocked(): bool {
        return ( new RestoreBarrierStore() )->is_set();
    }

    private static function error(): WP_Error {
        return new WP_Error( self::ERROR_CODE, 'Site access is temporarily unavailable during restore.', [ 'status' => 503 ] );
    }

    private static function deny(): void {
        wp_die( 'Site access is temporarily unavailable during restore.', '', [ 'response' => 503 ] );
    }
}
