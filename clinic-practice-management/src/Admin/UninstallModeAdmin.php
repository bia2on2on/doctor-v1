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
 * دو چیز این‌جاست و همهٔ تصمیم‌ها در لایهٔ Application گرفته می‌شود:
 *  ۱. بخشِ «حالت حذف» در صفحهٔ موجود «فنی و لاگ» (منبع اصلی/ماندگار).
 *  ۲. هندلرِ `admin_post_cpms_save_delete_mode` (Nonce + cpms_config؛ برای
 *     «حذف کامل» علاوه بر آن `delete_plugins` + کلمهٔ تأییدِ تایپ‌شده).
 *
 * انتخاب حالت فقط در صفحهٔ تنظیمات انجام می‌شود؛ دیالوگِ فهرست افزونه‌ها و
 * AJAX arming حذف شده‌اند چون وردپرس پیش از Delete باید افزونه غیرفعال باشد
 * و آن دیالوگ هرگز بارگذاری نمی‌شد. `uninstall.php` تنظیم را مستقل از مرورگر
 * می‌خواند (D1).
 */
final class UninstallModeAdmin {
    public const POST_ACTION  = 'cpms_save_delete_mode';
    public const POST_NONCE   = '_wpnonce';
    public const NOTICE_QUERY = 'cpms_delete_mode_notice';

    public static function register(): void {
        add_action( 'admin_post_' . self::POST_ACTION, [self::class, 'save'] );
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

        $store       = new DeleteModeStore();
        $current     = $store->setting();
        // چندسایتی: حالتِ مؤثر همیشه keep است (DeleteModeResolver::resolve)؛
        // اعلان نمایش داده می‌شود و «حذف کامل» به‌عنوان حالتِ مؤثر نشان داده
        // نمی‌شود. مقدارِ ذخیره‌شده و هندلرِ ذخیره دست‌نخورده می‌مانند.
        $multisite   = is_multisite();
        $effective   = $multisite ? DeleteModeResolver::MODE_KEEP : $current;
        $notice      = isset( $_GET[ self::NOTICE_QUERY ] ) ? sanitize_key( (string) wp_unslash( (string) $_GET[ self::NOTICE_QUERY ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- فقط پیامِ نمایشی
        $can_full    = current_user_can( 'delete_plugins' );

        $messages = [
            'saved'                   => 'حالت حذف ذخیره شد.',
            'invalid_mode'            => 'حالت درخواستی نامعتبر بود؛ چیزی تغییر نکرد.',
            'invalid_nonce'           => 'اعتبارسنجی فرم ناموفق بود؛ چیزی تغییر نکرد.',
            'insufficient_capability' => 'برای «حذف کامل» این حساب به مجوز حذفِ افزونه‌ها در وردپرس نیاز دارد؛ چیزی تغییر نکرد.',
            'confirm_word_mismatch'   => 'کلمهٔ تأیید مطابقت نداشت؛ چیزی تغییر نکرد.',
        ];
        ?>
        <h2 id="cpms-delete-mode">حالت حذف افزونه</h2>
        <?php if ( $multisite ) : ?>
            <div class="notice notice-warning inline" data-cpms-multisite-notice="1">
                <p><?php echo esc_html( 'این سایت چندسایتی است؛ در چندسایتی «حذف کامل» اجرا نمی‌شود و حذف موقت اعمال می‌شود.' ); ?></p>
            </div>
        <?php endif; ?>
        <?php if ( isset( $messages[ $notice ] ) ) : ?>
            <div class="notice notice-info inline" data-cpms-delete-mode-notice="<?php echo esc_attr( $notice ); ?>">
                <p><?php echo esc_html( $messages[ $notice ] ); ?></p>
            </div>
        <?php endif; ?>
        <p class="description">
            حالت فعلی: <strong><?php echo $effective === DeleteModeResolver::MODE_FULL ? 'حذف کامل' : 'حذف موقت'; ?></strong>
            (ذخیره‌شده در گزینهٔ <code><?php echo esc_html( DeleteModeResolver::OPTION_SETTING ); ?></code>).
        </p>
        <ul class="description" style="list-style:disc;padding-inline-start:20px">
            <li><strong>حذف موقت (پیش‌فرض):</strong> هنگام حذف افزونه فقط اقلام موقت — Transientها و رویدادهای WP-Cron — پاک می‌شوند؛ جدول‌ها، تنظیمات، اسرار، نقش‌ها، کاربران، صفحه‌ها، فایل‌های بیماران و بکاپ‌ها باقی می‌مانند.</li>
            <li><strong>حذف کامل:</strong> آنچه افزونه ساخته و ساخت خود افزونه‌بودنش قابل اثبات است پاک می‌شود — از جمله جدول‌های داده، پرونده‌های خصوصی بیماران و بکاپ‌های افزونه روی سرور. حساب‌ها، صفحه‌ها، پرونده‌ها و تنظیماتی که پیش از افزونه بوده یا افزونه نساخته حذف نمی‌شوند و آثار جزئی ممکن است باقی بماند. این افزونه هیچ دکمهٔ <em>دانلودِ بکاپ</em> ندارد؛ پیش از انتخاب این حالت، در صفحهٔ «سلامت سیستم» از بخش «بکاپ» یک نسخه بسازید (دکمهٔ «اجرای بکاپ دستی») و آن را بیرون از سرور نگه دارید؛ چون بکاپ‌های افزونه روی سرور هم در این حالت پاک می‌شوند.</li>
        </ul>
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
