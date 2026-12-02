<?php
/**
 * UNINSTALL-TWO-MODES — نقطهٔ ورودِ حذف افزونه (پوستهٔ نازک).
 *
 * این فایل هیچ تصمیمی نمی‌گیرد و هیچ بوت‌استرپی اجرا نمی‌کند؛ فقط کلاس‌های
 * لازم را صریح require می‌کند و اجرا را به لایهٔ Application می‌سپارد تا منطقِ
 * حذف آزمون‌پذیر بماند.
 *
 * دو حالت (تصمیم مالک):
 *  - «حذف موقت» (پیش‌فرض): فقط اقلام موقت — Transientهای cpms_*، رویدادهای
 *    WP-Cron با پیشوند cpms_* و مقدار armed.
 *  - «حذف کامل»: هر چیزی که افزونه ساخته است، و هیچ چیز دیگر.
 *
 * مرجع تصمیم (D1): مقدار armedِ منقضی‌نشده، وگرنه Option `cpms_delete_mode`،
 * وگرنه «حذف موقت». پرچم قدیمی `cpms_wipe_on_uninstall` دیگر هیچ حذفی را
 * مجاز نمی‌کند (در حالت keep باقی می‌ماند و فقط با حذف کامل پاک می‌شود)؛ این
 * پاک‌سازی عمدی است چون حذفِ داده فقط با تصمیم صریحِ دوحالته انجام می‌شود.
 *
 * Multisite: حالت مؤثر در همهٔ موارد «حذف موقت» است (بدون کار چندسایتی).
 *
 * @package ClinicCore
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$cpms_uninstall_dir = __DIR__ . '/src/';

require_once $cpms_uninstall_dir . 'Auth/RolesAndCapabilities.php';
require_once $cpms_uninstall_dir . 'Infrastructure/Storage/PrivateStorageLocation.php';
require_once $cpms_uninstall_dir . 'Application/Uninstall/DeleteModeResolver.php';
require_once $cpms_uninstall_dir . 'Application/Uninstall/DeleteModeStore.php';
require_once $cpms_uninstall_dir . 'Application/Uninstall/DeleteTargets.php';
require_once $cpms_uninstall_dir . 'Application/Uninstall/DeletePathGuard.php';
require_once $cpms_uninstall_dir . 'Application/Uninstall/UninstallExecutor.php';

try {
    global $wpdb;

    $cpms_mode_store = new \ClinicCore\Application\Uninstall\DeleteModeStore();
    $cpms_executor   = new \ClinicCore\Application\Uninstall\UninstallExecutor( $wpdb, $cpms_mode_store );
    $cpms_report     = $cpms_executor->run();

    // هیچ داده پزشکی یا مسیری چاپ نمی‌شود؛ فقط شمارش‌ها برای لاگِ ادمین.
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log( 'CPMS uninstall: ' . wp_json_encode( $cpms_report ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    }
} catch ( \Throwable $cpms_uninstall_error ) {
    // حذف هرگز به‌خاطر خطا متوقف نمی‌شود؛ فقط ثبت می‌شود.
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log( 'CPMS uninstall error: ' . get_class( $cpms_uninstall_error ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    }
}

unset( $cpms_uninstall_dir, $cpms_mode_store, $cpms_executor, $cpms_report, $cpms_uninstall_error );
