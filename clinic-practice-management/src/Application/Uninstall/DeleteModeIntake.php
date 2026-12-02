<?php

declare(strict_types=1);

namespace ClinicCore\Application\Uninstall;

/**
 * UNINSTALL-TWO-MODES — D2/D3 ورودیِ تغییر حالت (pure).
 *
 * هر دو مسیر (تنظیمِ صفحهٔ فنی و admin-ajaxِ دیالوگ) همین تابع را صدا می‌زنند تا
 * قاعدهٔ «حذف کامل» یک‌جا و آزمون‌پذیر بماند:
 *  - Nonce معتبر لازم است.
 *  - دروازهٔ موجودِ سطح نصب `cpms_config` لازم است.
 *  - برای `full` علاوه بر آن، دقیق‌ترین دروازهٔ وردپرس برای حذفِ افزونه لازم است:
 *    `delete_plugins` (WordPress 7.1.3، `wp-admin/includes/plugin.php`:
 *    `delete_plugins()` با `current_user_can( 'delete_plugins' )`).
 *  - و کلمهٔ تأیید تایپ‌شده که همین‌جا سمتِ سرور مقایسه می‌شود.
 */
final class DeleteModeIntake {
    /** کلمهٔ تأیید حالت کامل — مقایسهٔ سمتِ سرور. */
    public const CONFIRM_WORD = 'حذف کامل';

    public const ERROR_MODE       = 'invalid_mode';
    public const ERROR_NONCE      = 'invalid_nonce';
    public const ERROR_CAPABILITY = 'insufficient_capability';
    public const ERROR_WORD       = 'confirm_word_mismatch';

    /**
     * @return array{ok:bool, mode:string, error:string}
     */
    public static function decide(
        string $requested,
        string $word,
        bool $nonce_ok,
        bool $can_config,
        bool $can_delete_plugins
    ): array {
        $mode = self::mode_of( $requested );
        if ( $mode === '' ) {
            return self::failure( self::ERROR_MODE );
        }

        if ( ! $nonce_ok ) {
            return self::failure( self::ERROR_NONCE );
        }

        if ( ! $can_config ) {
            return self::failure( self::ERROR_CAPABILITY );
        }

        if ( $mode === DeleteModeResolver::MODE_FULL ) {
            if ( ! $can_delete_plugins ) {
                return self::failure( self::ERROR_CAPABILITY );
            }

            if ( ! self::word_matches( $word ) ) {
                return self::failure( self::ERROR_WORD );
            }
        }

        return ['ok' => true, 'mode' => $mode, 'error' => ''];
    }

    public static function word_matches( string $word ): bool {
        return trim( $word ) === self::CONFIRM_WORD;
    }

    private static function mode_of( string $requested ): string {
        if ( $requested === DeleteModeResolver::MODE_FULL ) {
            return DeleteModeResolver::MODE_FULL;
        }

        if ( $requested === DeleteModeResolver::MODE_KEEP ) {
            return DeleteModeResolver::MODE_KEEP;
        }

        return '';
    }

    /**
     * @return array{ok:false, mode:string, error:string}
     */
    private static function failure( string $error ): array {
        return ['ok' => false, 'mode' => '', 'error' => $error];
    }
}
