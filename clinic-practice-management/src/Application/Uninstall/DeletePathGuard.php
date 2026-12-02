<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

/**
 * UNINSTALL-TWO-MODES — D5f دروازهٔ مسیرِ فایل (pure, filesystem read-only).
 *
 * هیچ حذفی پیش از عبور از این دروازه انجام نمی‌شود. رد می‌شوند: مسیر خالی،
 * نسبی، دارای `..`، Symlink، مسیری که `realpath` نمی‌شود، ریشهٔ فایل‌سیستم، و
 * هر مسیری که برابر یا والدِ یکی از ریشه‌های ممنوعه باشد (ABSPATH،
 * WP_CONTENT_DIR، پوشهٔ آپلودها، ریشهٔ فایل‌سیستم).
 */
final class DeletePathGuard {
    public const OK           = 'ok';
    public const EMPTY_PATH   = 'empty';
    public const RELATIVE     = 'relative';
    public const TRAVERSAL    = 'traversal';
    public const SYMLINK      = 'symlink';
    public const UNRESOLVED   = 'unresolved';
    public const FORBIDDEN    = 'forbidden_root';

    /**
     * @param list<string> $forbidden_roots
     *
     * @return array{allowed:bool, reason:string, real:string}
     */
    public static function classify( string $path, array $forbidden_roots ): array {
        $path = trim( $path );
        if ( $path === '' ) {
            return self::verdict( false, self::EMPTY_PATH );
        }

        if ( $path[0] !== DIRECTORY_SEPARATOR ) {
            return self::verdict( false, self::RELATIVE );
        }

        if ( preg_match( '#(^|/)\.\.(/|$)#', $path ) === 1 ) {
            return self::verdict( false, self::TRAVERSAL );
        }

        if ( is_link( $path ) ) {
            return self::verdict( false, self::SYMLINK );
        }

        $real = realpath( $path );
        if ( ! is_string( $real ) || $real === '' ) {
            return self::verdict( false, self::UNRESOLVED );
        }

        if ( rtrim( $real, DIRECTORY_SEPARATOR ) === '' ) {
            return self::verdict( false, self::FORBIDDEN );
        }

        foreach ( $forbidden_roots as $root ) {
            $root_real  = realpath( $root );
            $normalized = is_string( $root_real ) && $root_real !== ''
                ? $root_real
                : rtrim( str_replace( '\\', '/', $root ), '/' );

            if ( $normalized === '' ) {
                continue;
            }

            if ( self::sameOrAncestor( $real, $normalized ) ) {
                return self::verdict( false, self::FORBIDDEN );
            }
        }

        return ['allowed' => true, 'reason' => self::OK, 'real' => $real];
    }

    /**
     * آیا `$candidate` برابر یا والدِ `$target` است؟
     */
    public static function sameOrAncestor( string $candidate, string $target ): bool {
        $candidate = rtrim( str_replace( '\\', '/', $candidate ), '/' );
        $target    = rtrim( str_replace( '\\', '/', $target ), '/' );

        if ( $candidate === '' || $target === '' ) {
            return false;
        }

        return $target === $candidate || str_starts_with( $target, $candidate . '/' );
    }

    /**
     * نام‌های زیرشاخهٔ شناخته‌شدهٔ افزونه — برای ریشهٔ سفارشیِ ادمین فقط همین‌ها
     * حذف می‌شوند و خودِ ریشه دست‌نخورده می‌ماند.
     *
     * @return list<string>
     */
    public static function knownSubdirectories(): array {
        return ['cpms-private', 'cpms-backups', 'clinic-files'];
    }

    /**
     * @param false $allowed
     * @return array{allowed:false, reason:string, real:string}
     */
    private static function verdict( bool $allowed, string $reason ): array {
        return ['allowed' => $allowed, 'reason' => $reason, 'real' => ''];
    }
}
