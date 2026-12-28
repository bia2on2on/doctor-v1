<?php

declare(strict_types=1);

namespace ClinicCore\Frontend;

use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Licensing\LicenseStatus;

/** Presentation-only notice: no authority or license document is passed to the browser. */
final class LicenseStatusNotice {
    /** @param array{status:string,reason?:string} $state */
    public static function text( array $state ): ?string {
        $status = $state['status'];
        if ( $status === LicenseStatus::GRACE ) {
            return 'مهلت پس از انقضای مجوز رسیده است؛ از زمان انقضا ثبت نوبت و بیمار جدید مسدود است. مراقبت بیماران موجود ادامه دارد. مدیر سامانه می‌تواند مجوز را تمدید کند.';
        }
        if ( $status === LicenseStatus::RESTRICTED ) {
            $reason = $state['reason'] ?? '';
            if ( $reason === 'expired' || $reason === 'expired_unreachable' ) {
                return 'مهلت مجوز منقضی شده است؛ ثبت بیمار و نوبت جدید محدود است. ادامهٔ مراقبت بیماران موجود، امور مالی مجاز، خروجی و پشتیبان‌گیری و بازیابی طبق مجوزهای کاربری برقرار است.';
            }
            if ( in_array( $reason, ['signature_invalid', 'invalid_signature', 'binding_mismatch', 'missing_expiry'], true ) ) {
                return 'اعتبار یا امضای مجوز تأیید نشده است؛ ثبت بیمار و نوبت جدید محدود است. با مدیر سامانه پیگیری کنید؛ مراقبت و عملیات مجاز برای سوابق موجود طبق کنترل دسترسی ادامه دارد.';
            }
            return 'مجوز معتبر برای فعالیت جدید تأیید نشده است؛ ثبت بیمار و نوبت جدید محدود است. فعال‌سازی و وضعیت مجوز را با مدیر سامانه بررسی کنید؛ عملیات مجاز برای سوابق موجود ادامه دارد.';
        }
        if ( $status === LicenseStatus::INVALID ) {
            return 'اعتبار مجوز تأیید نشده است؛ فعالیت تجاری جدید محدود است. با مدیر سامانه پیگیری کنید؛ عملیات مجاز برای سوابق موجود همچنان تابع کنترل دسترسی است.';
        }
        return null;
    }

    public static function render(): void {
        $text = self::text( App::licenseService()->currentState() );
        if ( $text !== null ) {
            echo '<div class="cpms-license-notice" role="status" dir="rtl" style="margin:1rem 0;padding:1rem;border:2px solid #a66b15;border-radius:.5rem;background:#fff8e8;color:#382a13;line-height:1.8">'
                . esc_html( $text );
            if ( current_user_can( \ClinicCore\Auth\RolesAndCapabilities::CONFIG ) ) {
                echo ' <a href="' . esc_url( admin_url( 'admin.php?page=cpms-system&section=license' ) ) . '">بررسی و تمدید مجوز</a>';
            } else {
                echo ' برای بررسی و تمدید مجوز با مدیر سامانه تماس بگیرید.';
            }
            echo '</div>';
        }
    }
}
