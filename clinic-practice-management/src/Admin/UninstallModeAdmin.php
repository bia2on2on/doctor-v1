<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Application\Uninstall\DeleteModeIntake;
use ClinicCore\Application\Uninstall\DeleteModeResolver;
use ClinicCore\Application\Uninstall\DeleteModeStore;
use ClinicCore\Auth\RolesAndCapabilities;

/**
 * UNINSTALL-TWO-MODES — سطحِ مدیریتیِ انتخابِ حالتِ حذف.
 *
 * سه چیز این‌جاست و همهٔ تصمیم‌ها در لایهٔ Application گرفته می‌شود:
 *  ۱. بخشِ «حالت حذف» در صفحهٔ موجود «فنی و لاگ» (منبع اصلی/ماندگار).
 *  ۲. هندلرِ `admin_post_cpms_save_delete_mode` (Nonce + cpms_config؛ برای
 *     «حذف کامل» علاوه بر آن `delete_plugins` + کلمهٔ تأییدِ تایپ‌شده).
 *  ۳. endpointِ `wp_ajax_cpms_uninstall_arm` که دیالوگِ plugins.php پیش از
 *     ادامهٔ حذفِ خودِ وردپرس، مقدار armed را می‌نویسد (۱۵ دقیقه).
 *
 * دیالوگ فقط «راحتی» است: مقامِ تصمیم همان دو Option است و `uninstall.php`
 * مستقل از مرورگر آن‌ها را می‌خواند (D1).
 */
final class UninstallModeAdmin {
    public const AJAX_ACTION  = 'cpms_uninstall_arm';
    public const AJAX_NONCE   = 'cpms_uninstall_arm_nonce';
    public const POST_ACTION  = 'cpms_save_delete_mode';
    public const POST_NONCE   = '_wpnonce';
    public const NOTICE_QUERY = 'cpms_delete_mode_notice';

    public static function register(): void {
        add_action( 'admin_post_' . self::POST_ACTION, [self::class, 'save'] );
        add_action( 'wp_ajax_' . self::AJAX_ACTION, [self::class, 'arm'] );
        add_action( 'admin_enqueue_scripts', [self::class, 'enqueue'] );
    }

    // ================= plugins.php (dialog) =================

    /**
     * فقط در فهرست افزونه‌ها و فقط برای کسی که می‌تواند افزونه حذف کند.
     */
    public static function enqueue( string $hook = '' ): void {
        if ( $hook !== 'plugins.php' ) {
            return;
        }

        if ( ! current_user_can( 'delete_plugins' ) ) {
            return;
        }

        $base = \defined( 'CPMS_PLUGIN_URL' ) && CPMS_PLUGIN_URL !== '' ? rtrim( (string) CPMS_PLUGIN_URL, '/' ) : '';
        if ( $base === '' ) {
            return;
        }

        $version = \defined( 'CPMS_VERSION' ) ? CPMS_VERSION : 'dev';

        wp_enqueue_script( 'cpms-ui-text', $base . '/assets/js/cpms-ui-text.js', [], $version, false );
        wp_enqueue_script( 'cpms-dialog', $base . '/assets/js/cpms-dialog.js', ['cpms-ui-text'], $version, false );
        wp_enqueue_style( 'cpms-admin', $base . '/assets/css/cpms-admin.css', [], $version );
        wp_enqueue_script(
            'cpms-uninstall-mode',
            $base . '/assets/js/cpms-uninstall-mode.js',
            ['cpms-dialog'],
            $version,
            true
        );

        wp_localize_script(
            'cpms-uninstall-mode',
            'CpmsUninstallModeData',
            [
                'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
                'action'      => self::AJAX_ACTION,
                'nonce'       => wp_create_nonce( self::AJAX_ACTION ),
                'plugin_file' => self::plugin_file(),
                'fullWord'    => DeleteModeIntake::CONFIRM_WORD,
                'setting'     => ( new DeleteModeStore() )->setting(),
            ]
        );
    }

    /**
     * نام پوشه/فایلِ همین افزونه در فهرست افزونه‌ها (basename دایرکتوری).
     */
    public static function plugin_file(): string {
        if ( \defined( 'CPMS_PLUGIN_DIR' ) ) {
            return basename( rtrim( (string) CPMS_PLUGIN_DIR, '/' ) ) . '/clinic-practice-management.php';
        }

        return 'clinic-practice-management/clinic-practice-management.php';
    }

    // ================= admin-ajax: arm =================

    public static function arm(): void {
        check_ajax_referer( self::AJAX_ACTION, 'nonce' );

        $requested = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mode'] ) ) : '';
        $word      = isset( $_POST['confirm_word'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['confirm_word'] ) ) : '';

        $decision = DeleteModeIntake::decide(
            $requested,
            $word,
            true,
            current_user_can( RolesAndCapabilities::CONFIG ),
            current_user_can( 'delete_plugins' )
        );

        if ( ! $decision['ok'] ) {
            wp_send_json_error( ['error' => $decision['error']], 403 );
            return;
        }

        $store = new DeleteModeStore();
        $armed = $store->arm( $decision['mode'], (int) get_current_user_id(), time() );

        wp_send_json_success(
            [
                'mode'       => $decision['mode'],
                'expires_at' => (int) $armed['expires_at'],
            ]
        );
    }

    // ================= admin-post: setting =================

    public static function save(): void {
        if (
            ! isset( $_POST[ self::POST_NONCE ] )
            || wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::POST_NONCE ] ) ), self::POST_ACTION ) === false
        ) {
            self::redirect( DeleteModeIntake::ERROR_NONCE );

            return;
        }

        $word = isset( $_POST['cpms_delete_mode_word'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cpms_delete_mode_word'] ) ) : '';
        $raw  = isset( $_POST['cpms_delete_mode'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cpms_delete_mode'] ) ) : '';

        $decision = DeleteModeIntake::decide(
            $raw,
            $word,
            true,
            current_user_can( RolesAndCapabilities::CONFIG ),
            current_user_can( 'delete_plugins' )
        );

        if ( ! $decision['ok'] ) {
            self::redirect( $decision['error'] );
            return;
        }

        ( new DeleteModeStore() )->save_setting( $decision['mode'] );
        self::redirect( 'saved' );
    }

    private static function redirect( string $notice ): void {
        $target = admin_url( 'admin.php?page=cpms-settings&' . self::NOTICE_QUERY . '=' . rawurlencode( $notice ) );
        wp_safe_redirect( $target );
        exit;
    }

    // ================= settings UI =================

    /**
     * بخشِ «حالت حذف» — درست پیش از بستهٔ `</div>` صفحهٔ «فنی و لاگ».
     */
    public static function render_section(): void {
        if ( ! current_user_can( RolesAndCapabilities::CONFIG ) ) {
            return;
        }

        $store    = new DeleteModeStore();
        $current  = $store->setting();
        $armed    = $store->armed();
        $notice   = isset( $_GET[ self::NOTICE_QUERY ] ) ? sanitize_key( (string) wp_unslash( (string) $_GET[ self::NOTICE_QUERY ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- فقط پیامِ نمایشی
        $can_full = current_user_can( 'delete_plugins' );

        $messages = [
            'saved'                   => 'حالت حذف ذخیره شد.',
            'invalid_mode'            => 'حالت درخواستی نامعتبر بود؛ چیزی تغییر نکرد.',
            'invalid_nonce'           => 'اعتبارسنجی فرم ناموفق بود؛ چیزی تغییر نکرد.',
            'insufficient_capability' => 'برای «حذف کامل» این حساب به مجوز حذفِ افزونه‌ها در وردپرس نیاز دارد؛ چیزی تغییر نکرد.',
            'confirm_word_mismatch'   => 'کلمهٔ تأیید مطابقت نداشت؛ چیزی تغییر نکرد.',
        ];
        ?>
        <h2 id="cpms-delete-mode">حالت حذف افزونه</h2>
        <?php if ( isset( $messages[ $notice ] ) ) : ?>
            <div class="notice notice-info inline" data-cpms-delete-mode-notice="<?php echo esc_attr( $notice ); ?>">
                <p><?php echo esc_html( $messages[ $notice ] ); ?></p>
            </div>
        <?php endif; ?>
        <p class="description">
            حالت فعلی: <strong><?php echo $current === DeleteModeResolver::MODE_FULL ? 'حذف کامل' : 'حذف موقت'; ?></strong>
            (ذخیره‌شده در گزینهٔ <code><?php echo esc_html( DeleteModeResolver::OPTION_SETTING ); ?></code>).
        </p>
        <ul class="description" style="list-style:disc;padding-inline-start:20px">
            <li><strong>حذف موقت (پیش‌فرض):</strong> هنگام حذف افزونه فقط اقلام موقت — Transientها، رویدادهای WP-Cron و مقدار armed — پاک می‌شوند؛ جدول‌ها، تنظیمات، اسرار، نقش‌ها، کاربران، صفحه‌ها، فایل‌های بیماران و بکاپ‌ها باقی می‌مانند.</li>
            <li><strong>حذف کامل:</strong> همه‌چیزِ ساختهٔ افزونه پاک می‌شود — از جمله پرونده‌های خصوصی بیماران و بکاپ‌های سرور. این افزونه هیچ دکمهٔ <em>دانلودِ بکاپ</em> ندارد؛ پیش از انتخاب این حالت، خودتان یک نسخهٔ پشتیبانِ بیرونی بگیرید.</li>
        </ul>
        <?php if ( $armed !== null ) : ?>
            <p class="description" data-cpms-armed-mode="<?php echo esc_attr( (string) ( $armed['mode'] ?? '' ) ); ?>">
                یک انتخاب موقت از پنجرهٔ حذفِ فهرست افزونه‌ها ثبت شده است و بر این تنظیم اولویت دارد تا زمان انقضای آن.
            </p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::POST_ACTION ); ?>" />
            <?php wp_nonce_field( self::POST_ACTION ); ?>
            <p>
                <label><input type="radio" name="cpms_delete_mode" value="<?php echo esc_attr( DeleteModeResolver::MODE_KEEP ); ?>" <?php checked( $current, DeleteModeResolver::MODE_KEEP ); ?> /> حذف موقت (پیش‌فرض)</label><br />
                <label><input type="radio" name="cpms_delete_mode" value="<?php echo esc_attr( DeleteModeResolver::MODE_FULL ); ?>" <?php checked( $current, DeleteModeResolver::MODE_FULL ); ?> <?php disabled( ! $can_full ); ?> /> حذف کامل</label>
            </p>
            <p>
                <label for="cpms-delete-mode-word">برای ذخیرهٔ «حذف کامل» این عبارت را تایپ کنید: <code><?php echo esc_html( DeleteModeIntake::CONFIRM_WORD ); ?></code></label><br />
                <input type="text" id="cpms-delete-mode-word" name="cpms_delete_mode_word" value="" autocomplete="off" <?php disabled( ! $can_full ); ?> />
            </p>
            <?php if ( ! $can_full ) : ?>
                <p class="description">حساب فعلی مجوز <code>delete_plugins</code> وردپرس را ندارد؛ «حذف کامل» از این صفحه قابل انتخاب نیست.</p>
            <?php endif; ?>
            <button type="submit" class="button button-secondary">ذخیرهٔ حالت حذف</button>
        </form>
        <?php
    }
}
