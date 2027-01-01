<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

// CPMS-20261224-059 (box D)
use ClinicCore\Admin\RefusalNotice;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Application\Finance\MoneyDisplay;
use ClinicCore\Application\Scope\TrustedClinicEstablisher;
use ClinicCore\Domain\Time\LocalFinanceDay;
use ClinicCore\Bootstrap\App;

/**
 * داشبورد مالی منشی (F6 — D12–D18/P3/G2).
 *
 * - فقط برای کاربر با cpms_finance_read (اکشن‌ها با cap خودشان در REST چک می‌شوند)
 * - تب «تعرفه‌ها» فقط با cpms_config (admin وردپرس — P-3)
 * - رسید: JSON ساخت‌یافته از REST → نمای چاپ (window.print) — PDF سمت سرور
 *   در Backlog است (بدون Dependency جدید — engineering-baseline §2)
 * - Idempotency-Key پرداخت: crypto.randomUUID (TP-02 — هر ارسال یک کلید ثابت)
 * - Assets فقط روی همین صفحه — JS inline بدون وابستگی؛ بدون PHI در HTML اولیه
 */
final class SecretaryFinancePage
{
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
    }

    public static function menu(): void
    {
        // Top-Level انتخاب‌شده بر اساس `cpms_finance_read` (نه parent صف): تا هم منشی
        // (با cpms_queue_read) و هم حسابدار (بدون cpms_queue_read — چ. G) بتوانند به
        // «مالی و تسویه» دسترسی داشته باشند؛ وگرنه زیرمنویِ زیر cpms-queue برای حسابدار
        // پنهان می‌شد. نمایش منو = Capability (نه نام نقش/نه parent).
        // B-1: زیر «مدیریت مطب». دلیلِ مستقل‌بودنِ ثبت (capability `cpms_finance_read`
        // و نه `cpms_queue_read`) همچنان برجاست: حسابدار صف را نمی‌بیند اما مالی را می‌بیند.
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'مالی و تسویه',
            'مالی و تسویه',
            RolesAndCapabilities::FINANCE_READ,
            'cpms-finance',
            [self::class, 'render']
        );
    }

    public static function render(): void
    {
        if (!current_user_can(RolesAndCapabilities::FINANCE_READ)) {
            RefusalNotice::die_with( 'finance_refused' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CPMS-20261224-059 (box D): same refusal and 403, now explained.
        }

        $config = [
            'rest_url'      => esc_url_raw( rest_url( 'clinic/v1/' ) ),
            'nonce'         => wp_create_nonce( 'wp_rest' ),
            'today'         => LocalFinanceDay::today( LocalFinanceDay::zone( '' ) ),
            'can_invoice'   => current_user_can( RolesAndCapabilities::INVOICE_CREATE ),
            'can_payment'   => current_user_can( RolesAndCapabilities::PAYMENT_CREATE ),
            'can_void'      => current_user_can( RolesAndCapabilities::PAYMENT_VOID ),
            'can_refund'    => current_user_can( RolesAndCapabilities::PAYMENT_REFUND ),
            'can_correct'   => current_user_can( RolesAndCapabilities::PAYMENT_CORRECT ),
            // CPMS-20261224-158 — ابطالِ بدون جایگزینِ پرداختِ روزهای گذشته با
            // مجوزِ اصلاح مبلغ (منشی/مدیر مطب)؛ بازنویسیِ Clinic-scoped زیر آن را می‌سازد.
            'can_void_late' => current_user_can( RolesAndCapabilities::PAYMENT_CORRECT ),
            'can_adjust'    => current_user_can( RolesAndCapabilities::INVOICE_ADJUST ),
            'can_config'    => current_user_can( RolesAndCapabilities::CONFIG ),
            // تب «در انتظار تسویه» با QUEUE_READ باز می‌شود؛ حسابدار (Ch. G) بدون
            // QUEUE_READ است → تب را برای او پنهان می‌کنیم تا به صف/بالینی دسترسی
            // نکند (UI hiding ≠ authz، ولی همین صفحه برای رست هم cap-گیت است).
            // ردیف‌های پایان‌یافته/در انتظار تسویه از منبع مالیِ مجزا می‌آیند؛ queue[]
            // امروز فقط وضعیت‌های زندهٔ صف را دارد و برای همین تب هرگز پر نمی‌شد.
            'can_queue'     => current_user_can( RolesAndCapabilities::QUEUE_READ ),
            // ویزیت انتخاب‌شده از صف امروز (?visit=ID) — پیش‌بارگذاری فرم صدور/تسویه
            'focus_visit'   => isset( $_GET['visit'] ) ? absint( wp_unslash( $_GET['visit'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- CPMS-20261224-165: read-only focus selector; it merely picks the visit preloaded into the issue/settle form, cast to int, and writes no data.
        ];

        // 067 — واحدِ نمایشِ مبلغ: همان مطبی که REST این صفحه با آن scope می‌گیرد
        // (عضویتِ فعالِ یکتا؛ TrustedClinicEstablisher::establish با clinic خالی).
        // اگر scope یکتا نبود، REST خودش خطای scope می‌دهد و هیچ مبلغی رندر
        // نمی‌شود — نمایش در آن حالت پیش‌فرضِ ریال می‌ماند (بدونِ تبدیل).
        // مبلغِ ذخیره‌شده و payloadها ریال می‌مانند؛ فقط نمایش/ورودی تبدیل می‌شود.
        $money_unit      = MoneyDisplay::UNIT_RIAL;
        $money_clinic_id = 0;
        try {
            $money_scope     = ( new TrustedClinicEstablisher( App::db(), new \ClinicCore\Infrastructure\Repository\MembershipRepository( App::db() ) ) )
                ->establish( (int) get_current_user_id(), null );
            $money_clinic_id = (int) $money_scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- established ClinicScope contract.
            $money_unit      = MoneyDisplay::normalize_unit(
                App::settingsFactory()->forClinic( $money_clinic_id )->get( 'ui.currency' )
            );
        } catch ( \Throwable ) {
            $money_unit      = MoneyDisplay::UNIT_RIAL;
            $money_clinic_id = 0;
        }
        foreach ( array( 'can_read_invoice' => RolesAndCapabilities::INVOICE_READ, 'can_void' => RolesAndCapabilities::PAYMENT_VOID, 'can_refund' => RolesAndCapabilities::PAYMENT_REFUND, 'can_correct' => RolesAndCapabilities::PAYMENT_CORRECT, 'can_void_late' => RolesAndCapabilities::PAYMENT_CORRECT ) as $flag => $cap ) {
            $config[ $flag ] = $money_clinic_id > 0 && App::authorization_service()->can( get_current_user_id(), $money_clinic_id, $cap );
        }
        $config['money_unit']  = $money_unit;
        $config['money_label'] = MoneyDisplay::unit_label( $money_unit );
        // F3 — the finance dialog's today is the Clinic's local day, not UTC.
        if ( $money_clinic_id > 0 ) {
            $clinic_tz       = (string) App::db()->fetchValue(
                'SELECT timezone FROM ' . App::db()->table( 'cpms_clinics' ) . ' WHERE id = %d',
                [ $money_clinic_id ]
            );
            $config['today'] = LocalFinanceDay::today( LocalFinanceDay::zone( $clinic_tz ) );
        }

        // 067 — تنظیمات چاپِ رسیدِ همین مطب: کاغذ + سربرگ/پانوشتِ اضافه؛ خالی = بدونِ اضافه.
        $config['print_paper']     = 'A4';
        $config['print_rc_header'] = '';
        $config['print_rc_footer'] = '';
        try {
            $print_cfg                 = 0 === $money_clinic_id ? null : App::settingsFactory()->forClinic( $money_clinic_id );
            $config['print_paper']     = ( null === $print_cfg || 'A5' !== (string) $print_cfg->get( 'print.paper', 'A4' ) ) ? 'A4' : 'A5';
            $config['print_rc_header'] = (string) $print_cfg->get( 'print.rc_header', '' );
            $config['print_rc_footer'] = (string) $print_cfg->get( 'print.rc_footer', '' );
        } catch ( \Throwable ) {
            $config['print_paper']     = 'A4';
            $config['print_rc_header'] = '';
            $config['print_rc_footer'] = '';
        }
        ?>
<div class="wrap" dir="rtl" id="cpms-fin-wrap">
    <h1 class="cpms-fin-title">مالی و تسویه</h1>

    <div id="cpms-fin-notice" class="notice" style="display:none"></div>

    <h2 class="nav-tab-wrapper" id="cpms-fin-tabs">
        <a href="#dashboard" class="nav-tab nav-tab-active" data-tab="dashboard">داشبورد</a>
        <?php if ($config['can_queue']): ?>
            <a href="#awaiting" class="nav-tab" data-tab="awaiting">در انتظار تسویه</a>
        <?php endif; ?>
        <a href="#balances" class="nav-tab" data-tab="balances">بدهی‌های باز</a>
        <?php if ($config['can_config']): ?>
            <a href="#services" class="nav-tab" data-tab="services">تعرفه‌ها</a>
        <?php endif; ?>
    </h2>

    <!-- ================= داشبورد (D18) ================= -->
    <div id="cpms-fin-tab-dashboard" class="cpms-fin-tab">
        <div class="cpms-fin-toolbar">
            <label for="cpms-fin-from">از</label> <input type="date" id="cpms-fin-from" dir="ltr">
            <label for="cpms-fin-to">تا</label> <input type="date" id="cpms-fin-to" dir="ltr">
            <button type="button" class="button" id="cpms-fin-summary-btn">به‌روزرسانی</button>
        </div>
        <div class="cpms-fin-stats" id="cpms-fin-stats"></div>
        <h3>روش‌های دریافت امروز</h3>
        <div class="cpms-fin-stats" id="cpms-fin-methods"></div>
        <h3>آخرین پرداخت‌های بازه</h3>
        <table class="widefat striped">
            <thead>
                <tr><th>شماره</th><th>فاکتور</th><th>مبلغ (<?php echo esc_html( $config['money_label'] ); ?>)</th><th>روش</th><th>وضعیت</th><th>تاریخ</th></tr>
            </thead>
            <tbody id="cpms-fin-payments-tbody">
                <tr><td colspan="6">در حال بارگذاری…</td></tr>
            </tbody>
        </table>
    </div>

    <!-- ================= در انتظار تسویه (صدور فاکتور D12) ================= -->
    <?php if ($config['can_queue']): ?>
    <div id="cpms-fin-tab-awaiting" class="cpms-fin-tab" style="display:none">
        <p class="description">
            مراجععین امروز که ویزیتشان پایان یافته ولی هنوز تسویه نشده‌اند.
            «صدور فاکتور» فقط برای <code>consultation_completed</code> و «تسویه» برای <code>awaiting_payment</code>.
        </p>
        <table class="widefat striped">
            <thead>
                <tr><th>بیمار</th><th>پزشک</th><th>وضعیت ویزیت</th><th>ساعت ورود</th><th>اقدام</th></tr>
            </thead>
            <tbody id="cpms-fin-awaiting-tbody">
                <tr><td colspan="5">در حال بارگذاری…</td></tr>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <!-- ================= بدهی‌های باز (FR-14.8) ================= -->
    <div id="cpms-fin-tab-balances" class="cpms-fin-tab" style="display:none">
        <form id="debt-search"><label>نام بیمار، موبایل یا شماره پرونده <input id="debt-q" maxlength="190"></label>
        <label>تاریخ صدور از <input type="date" id="debt-start"></label> <label>تا <input type="date" id="debt-end"></label>
        <button class="button">جستجو</button></form>
        <p><button type="button" class="button" id="debt-prev">صفحه قبل</button> <span id="debt-count" aria-live="polite"></span> <button type="button" class="button" id="debt-next">صفحه بعد</button></p>
        <table class="widefat striped">
            <thead>
                <tr><th>شماره فاکتور</th><th>بیمار</th><th>کد پرونده</th><th>باقیمانده (<?php echo esc_html( $config['money_label'] ); ?>)</th><th>وضعیت</th><th>اقدام</th></tr>
            </thead>
            <tbody id="cpms-fin-balances-tbody">
                <tr><td colspan="6">در حال بارگذاری…</td></tr>
            </tbody>
        </table>
    </div>

    <!-- ================= تعرفه‌ها (G2 — cpms_config) ================= -->
    <?php if ($config['can_config']): ?>
    <div id="cpms-fin-tab-services" class="cpms-fin-tab" style="display:none">
        <div class="card cpms-fin-panel">
            <h3>افزودن / ویرایش تعرفه</h3>
            <div class="cpms-fin-form">
                <input type="hidden" id="cpms-fin-svc-id" value="">
                <label>کد <input type="text" id="cpms-fin-svc-code" dir="ltr" placeholder="VISIT"></label>
                <label>نام <input type="text" id="cpms-fin-svc-name" placeholder="ویزیت تخصصی"></label>
                <label>قیمت (<?php echo esc_html( $config['money_label'] ); ?>) <input type="number" id="cpms-fin-svc-price" dir="ltr" min="0" step="any"></label>
                <div>
                    <button type="button" class="button button-primary" id="cpms-fin-svc-save">ذخیره</button>
                    <button type="button" class="button" id="cpms-fin-svc-cancel" style="display:none">انصراف</button>
                </div>
            </div>
        </div>
        <table class="widefat striped">
            <thead>
                <tr><th>کد</th><th>نام</th><th>قیمت (<?php echo esc_html( $config['money_label'] ); ?>)</th><th>وضعیت</th><th>اقدام</th></tr>
            </thead>
            <tbody id="cpms-fin-svc-tbody">
                <tr><td colspan="5">در حال بارگذاری…</td></tr>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<!-- Drawer صدور فاکتور (D12) -->
<div id="cpms-fin-issue" class="cpms-fin-drawer" dir="rtl" style="display:none">
    <div class="cpms-fin-drawer-head">
        <strong id="cpms-fin-issue-title">صدور فاکتور</strong>
        <button type="button" class="button" id="cpms-fin-issue-close" title="Esc">✕</button>
    </div>
    <div class="cpms-fin-drawer-body" id="cpms-fin-issue-body"></div>
</div>

<!-- Drawer تسویه فاکتور (D13/D14/P3/D15/D17) -->
<div id="cpms-fin-inv" class="cpms-fin-drawer" dir="rtl" style="display:none">
    <div class="cpms-fin-drawer-head">
        <strong id="cpms-fin-inv-title">فاکتور</strong>
        <button type="button" class="button" id="cpms-fin-inv-close" title="Esc">✕</button>
    </div>
    <div class="cpms-fin-drawer-body" id="cpms-fin-inv-body"></div>
</div>
<div id="cpms-fin-backdrop" style="display:none"></div>

<style>
.cpms-fin-title { margin-bottom: 12px; }
.cpms-fin-tab { margin-top: 12px; }
.cpms-fin-toolbar { display: flex; gap: 10px; align-items: center; margin: 10px 0 14px; flex-wrap: wrap; }
.cpms-fin-stats { display: flex; gap: 8px; flex-wrap: wrap; margin: 12px 0; }
.cpms-fin-stat { background: #fff; border: 1px solid #dcdcde; border-inline-start: 4px solid #2271b1;
    border-radius: 4px; padding: 8px 14px; min-width: 120px; }
.cpms-fin-stat b { display: block; font-size: 20px; }
.cpms-fin-stat span { color: #646970; font-size: 12px; }
.cpms-fin-panel { max-width: 560px; margin-bottom: 16px; padding: 8px 14px; }
.cpms-fin-form { display: flex; flex-direction: column; gap: 8px; }
.cpms-fin-form label { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
.cpms-fin-form input, .cpms-fin-form select { flex: 1; }
.cpms-fin-items { margin: 8px 0; }
.cpms-fin-item { display: grid; grid-template-columns: 1fr 70px 110px 100px 34px; gap: 6px; margin: 4px 0; align-items: center; }
.cpms-fin-drawer { position: fixed; top: 0; bottom: 0; inset-inline-start: 0; width: 460px; max-width: 94vw;
    background: #fff; box-shadow: 0 0 20px rgba(0,0,0,.25); z-index: 100002; overflow-y: auto; }
.cpms-fin-drawer-head { display: flex; justify-content: space-between; align-items: center;
    padding: 12px 16px; border-bottom: 1px solid #dcdcde; position: sticky; top: 0; background: #fff; }
.cpms-fin-drawer-body { padding: 12px 16px; }
#cpms-fin-backdrop { position: fixed; inset: 0; background: rgba(0,0,0,.3); z-index: 100001; }
.cpms-fin-badge { display: inline-block; font-size: 11px; border-radius: 8px; padding: 1px 8px; }
.cpms-fin-badge.paid { background: #edfaef; color: #1c7c3c; border: 1px solid #1c7c3c; }
.cpms-fin-badge.partial { background: #fcf0f1; color: #b32d2e; border: 1px solid #b32d2e; }
.cpms-fin-badge.open { background: #f0f6fc; color: #2271b1; border: 1px solid #2271b1; }
.cpms-fin-badge.captured { background: #edfaef; color: #1c7c3c; }
.cpms-fin-badge.voided, .cpms-fin-badge.refunded { background: #f6f7f7; color: #8c8f94; }
.cpms-fin-sep { border-top: 1px solid #dcdcde; margin: 12px 0; }
.cpms-fin-muted { color: #646970; font-size: 12px; }
.cpms-fin-why { color: #646970; font-size: 12px; }
</style>

<script>
window.CPMS_FIN = <?php echo wp_json_encode($config); ?>;
</script>
<script>
(function () {
    'use strict';
    if (!window.CPMS_FIN) { return; }
    var CFG = window.CPMS_FIN;
    var state = { summary: null, services: [], issueVisit: null, invoice: null, lastIdemKey: null };

    var STATUS_LABELS = {
        consultation_completed: 'پایان ویزیت', awaiting_payment: 'در انتظار پرداخت', paid: 'پرداخت‌شده'
    };
    var METHOD_LABELS = { cash: 'نقدی', card_to_card: 'کارت به کارت', card_pos: 'کارتخوان', online: 'آنلاین', other: 'سایر' };

    // دیالوگِ مشترکِ داخل‌صفحه (assets/js/cpms-dialog.js؛ در <head> لود می‌شود).
    // fail-closed: اگر در دسترس نبود، «لغو» فرض می‌شود و هیچ عملی انجام نمی‌شود.
    function askConfirm(message) {
        if (!window.CpmsDialog || typeof window.CpmsDialog.confirm !== 'function') {
            return Promise.resolve(false);
        }
        return window.CpmsDialog.confirm(message, { title: 'تأیید عملیات' });
    }

    function askPrompt(message, options) {
        if (!window.CpmsDialog || typeof window.CpmsDialog.prompt !== 'function') {
            return Promise.resolve(null);
        }
        return window.CpmsDialog.prompt(message, options);
    }

    function apiUrl(path) {
        // Permalink ساده: rest_url خودش شامل ?rest_route=... است — Queryِ path
        // باید با & ضمیمه شود (نه ?)؛ در غیر اینصورت route شکسته می‌شود (rest_no_route).
        if (CFG.rest_url.indexOf('?') !== -1 && path.indexOf('?') !== -1) {
            return CFG.rest_url + path.replace('?', '&');
        }
        return CFG.rest_url + path;
    }

    function api(method, path, body, extraHeaders) {
        var opts = { method: method, headers: Object.assign({
            'X-WP-Nonce': CFG.nonce, 'Content-Type': 'application/json'
        }, extraHeaders || {}) };
        if (body) { opts.body = JSON.stringify(body); }
        return fetch(apiUrl(path), opts).then(function (r) {
            return r.json().then(function (j) { return { __status: r.status, body: j }; });
        });
    }

    function notice(msg, kind) {
        var el = document.getElementById('cpms-fin-notice');
        el.className = 'notice notice-' + (kind || 'info');
        el.textContent = msg;
        el.style.display = 'block';
        clearTimeout(notice._t);
        notice._t = setTimeout(function () { el.style.display = 'none'; }, 5000);
    }

    function errMessage(resp) {
        if (!resp || !resp.body) { return 'خطای نامشخص'; }
        // CPMS-20261224-158 (B5) — خطاهای REST پیامِ فارسی را در سطحِ بالا می‌آورند
        // ({code, message, data:{status}})؛ خواندن از data به‌تنهایی توضیحِ سرور را پنهان می‌کرد.
        var b = resp.body;
        return b.message || b.code || (b.data && (b.data.message || b.data.code)) || 'خطا';
    }

    // Client-side money and quantity validation (strict subset of server rules):
    // - Money storage DECIMAL(12,2), integer Rial only: max 9999999999.
    // - Invoice-item quantity accepts positive values through DECIMAL(8,2)'s 999999.99 maximum; max 2 decimals.
    // - Rejects browser validity.badInput, invisible/control/bidi/BOM characters on raw
    //   input before ASCII whitespace trim, exponents, signs, and fullwidth digits.
    // - Normalizes Persian (U+06F0-U+06F9) and Arabic-Indic (U+0660-U+0669) digits to ASCII.
    // - CPMS-20261224-158: thousands separators (',' and U+066C) are accepted and
    //   removed; the Arabic decimal separator U+066B reads as '.'.
    // - CPMS-20261224-162: separators pass only as correct three-digit grouping
    //   (ungroupThousands below); a misplaced separator refuses the input with
    //   a Persian message instead of silently changing the amount.
    // - CPMS-20261224-164: '.' or U+066B followed by three or more digits
    //   refuses with a short Persian message (write 300000 or 300,000);
    //   one or two zero decimals keep passing. Grouping is
    //   not checked, matching the loose entry style of the money fields.
    var MAX_MONEY = 9999999999;
    var MAX_QUANTITY_HUNDREDTHS = 99999999;
    var MAX_INPUT_LEN = 40;
    var INVISIBLE_RE = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F-\u009F\u00AD\u034F\u061C\u180E\u200B-\u200F\u2028-\u202E\u2060-\u206F\u3164\uFE00-\uFE0F\uFEFF\uFFA0\uFFF9-\uFFFB]/;

    // 067 — واحدِ نمایشِ مبلغ («ui.currency» همین مطب): مبلغِ ذخیره‌شده و
    // payload ریال می‌ماند؛ فقط نمایش و ورودیِ فرم تبدیل می‌شود (۱ تومان = ۱۰ ریال).
    // مقداردهی با گاردِ typeof تا ناحیهٔ استخراج‌شدهٔ spec (بدون CFG) هم ریال بماند.
    var MONEY_UNIT = (typeof CFG !== 'undefined' && CFG && CFG.money_unit === 'toman') ? 'toman' : 'rial';
    // ریالِ ذخیره‌شده → مقدارِ نمایش (تومان: تقسیم بر ۱۰، حداکثر یک رقمِ اعشار)
    function dispVal(n) {
        var v = Math.round(Number(n || 0));
        return MONEY_UNIT === 'toman' ? v / 10 : v;
    }
    // مقدارِ نمایش (ورودی فرم) → ریالِ ذخیره‌شده (عدد صحیح)
    function toRial(v) {
        var n = Number(v || 0);
        return MONEY_UNIT === 'toman' ? Math.round(n * 10) : Math.round(n);
    }

    function hasBadInput(el) {
        return Boolean(el && el.validity && el.validity.badInput === true);
    }

    function trimAsciiWhitespace(raw) {
        return raw.replace(/^[ \t\r\n]+|[ \t\r\n]+$/g, '');
    }

    function normalizeDigits(str) {
        return str.replace(/[\u06F0-\u06F9]/g, function (ch) {
            return String.fromCharCode(ch.charCodeAt(0) - 0x06F0 + 0x30);
        }).replace(/[\u0660-\u0669]/g, function (ch) {
            return String.fromCharCode(ch.charCodeAt(0) - 0x0660 + 0x30);
        });
    }

    // CPMS-20261224-162 — thousands separators (',' or U+066C) pass only as
    // correct three-digit grouping: a lead group of 1-3 digits, then groups
    // of 3 digits, with a single separator kind in the integer part. Returns
    // the separator-free string, or null for a misplaced separator so the
    // caller refuses the input instead of changing the amount silently.
    // U+066B reads as the decimal point, matching the prior entry style.
    function ungroupThousands(digitStr) {
        var unified = digitStr.replace(/٫/g, '.');
        var dotAt = unified.indexOf('.');
        var intPart = dotAt >= 0 ? unified.slice(0, dotAt) : unified;
        var fracPart = dotAt >= 0 ? unified.slice(dotAt + 1) : '';
        if (fracPart.indexOf(',') >= 0 || fracPart.indexOf('٬') >= 0) {
            return null;
        }
        var hasComma = intPart.indexOf(',') >= 0;
        var hasAfsSep = intPart.indexOf('٬') >= 0;
        if (!hasComma && !hasAfsSep) {
            return unified;
        }
        if (hasComma && hasAfsSep) {
            return null;
        }
        var sep = hasComma ? ',' : '٬';
        var groups = intPart.split(sep);
        for (var g = 0; g < groups.length; g++) {
            var shape = g === 0 ? /^[0-9]{1,3}$/ : /^[0-9]{3}$/;
            if (!shape.test(groups[g])) {
                return null;
            }
        }
        return groups.join('') + (dotAt >= 0 ? '.' + fracPart : '');
    }

    function validateMoneyAmount(input, options) {
        var opts = options || {};
        var required = opts.required !== false;
        var allowZero = opts.allowZero === true;
        var min = (opts.min !== undefined && opts.min !== null) ? opts.min : (allowZero ? 0 : 1);
        var max = (opts.max !== undefined && opts.max !== null) ? opts.max : MAX_MONEY;
        if (typeof input !== 'string') {
            return { ok: false, error: 'مبلغ نامعتبر است.' };
        }
        if (INVISIBLE_RE.test(input)) {
            return { ok: false, error: 'مبلغ نامعتبر است. کاراکترهای نامرئی یا کنترلی مجاز نیستند.' };
        }
        var str = trimAsciiWhitespace(input);
        if (str === '') {
            return required
                ? { ok: false, error: opts.blankError || 'این مقدار الزامی است.' }
                : { ok: true, blank: true };
        }
        if (str.length > MAX_INPUT_LEN) {
            return { ok: false, error: 'مبلغ نامعتبر است. طول ورودی بیش از حد مجاز است.' };
        }
        var normalized = ungroupThousands(normalizeDigits(str));
        if (normalized === null) {
            return { ok: false, error: 'مبلغ نامعتبر است. جداکنندهٔ هزارگان باید پس از هر سه رقم قرار گیرد.' };
        }
        if (/\.[0-9]{3,}/.test(normalized)) {
            return { ok: false, error: 'مبلغ نامعتبر است. آن را به‌صورت 300000 یا 300,000 بنویسید.' };
        }
        if (normalized.charAt(0) === '.') {
            if (!/^\.0+$/.test(normalized)) {
                return { ok: false, error: 'مبلغ نامعتبر است. فقط عدد صحیح به ریال مجاز است.' };
            }
            normalized = '0' + normalized;
        }
        var match = /^([0-9]+)(?:\.0*)?$/.exec(normalized);
        if (!match) {
            return { ok: false, error: 'مبلغ نامعتبر است. فقط عدد صحیح به ریال مجاز است.' };
        }
        var intDigits = match[1].replace(/^0+(?=[0-9])/, '');
        var value = Number(intDigits);
        if (!Number.isSafeInteger(value) || value < min || value > max) {
            return { ok: false, error: 'مبلغ خارج از محدوده مجاز است.' };
        }
        return { ok: true, value: value };
    }

    // 067 — ورودیِ مبلغ در واحدِ نمایش → عددِ ریالِ ذخیره‌شده. در حالتِ تومان
    // حداکثر یک رقمِ اعشار مجاز است (۱٫۵ تومان = ۱۵ ریال)؛ در ریال همان قانونِ
    // عددِ صحیحِ سخت‌گیرانه برقرار می‌ماند. خروجی: value همیشه ریال است.
    function validateDispMoney(input, options) {
        var opts = options || {};
        if (MONEY_UNIT !== 'toman') { return validateMoneyAmount(input, opts); }
        if (typeof input !== 'string') { return { ok: false, error: 'مبلغ نامعتبر است.' }; }
        if (INVISIBLE_RE.test(input)) {
            return { ok: false, error: 'مبلغ نامعتبر است. کاراکترهای نامرئی یا کنترلی مجاز نیستند.' };
        }
        var str = trimAsciiWhitespace(input);
        if (str === '') {
            return opts.required === false
                ? { ok: true, blank: true }
                : { ok: false, error: opts.blankError || 'این مقدار الزامی است.' };
        }
        var normalized = ungroupThousands(normalizeDigits(str));
        if (normalized === null) {
            return { ok: false, error: 'مبلغ نامعتبر است. جداکنندهٔ هزارگان باید پس از هر سه رقم قرار گیرد.' };
        }
        if (/\.[0-9]{3,}/.test(normalized)) {
            return { ok: false, error: 'مبلغ نامعتبر است. آن را به‌صورت 300000 یا 300,000 بنویسید.' };
        }
        if (!/^[0-9]+(?:\.[0-9])?$/.test(normalized)) {
            return { ok: false, error: 'مبلغ نامعتبر است. عدد تومان با حداکثر یک رقم اعشار مجاز است.' };
        }
        var rial = toRial(Number(normalized));
        var min = (opts.min !== undefined && opts.min !== null) ? opts.min : (opts.allowZero === true ? 0 : 1);
        if (!Number.isSafeInteger(rial) || rial < min || rial > MAX_MONEY) {
            return { ok: false, error: 'مبلغ خارج از محدوده مجاز است.' };
        }
        return { ok: true, value: rial };
    }

    function validateRefundAmount(input) {
        return validateDispMoney(input, {
            required: true,
            allowZero: false,
            min: 1,
            max: MAX_MONEY,
            blankError: 'مبلغ بازپرداخت الزامی است.'
        });
    }

    function validateQuantity(input) {
        if (typeof input !== 'string') {
            return { ok: false, error: 'تعداد نامعتبر است.' };
        }
        if (INVISIBLE_RE.test(input)) {
            return { ok: false, error: 'تعداد نامعتبر است. کاراکترهای نامرئی یا کنترلی مجاز نیستند.' };
        }
        var str = trimAsciiWhitespace(input);
        if (str === '') {
            return { ok: true, value: 1 };
        }
        if (str.length > MAX_INPUT_LEN) {
            return { ok: false, error: 'تعداد نامعتبر است. طول ورودی بیش از حد مجاز است.' };
        }
        var normalized = normalizeDigits(str);
        if (normalized.charAt(0) === '.') {
            normalized = '0' + normalized;
        }
        var match = /^([0-9]+)(?:\.([0-9]{0,2}))?$/.exec(normalized);
        if (!match) {
            return { ok: false, error: 'تعداد نامعتبر است. حداکثر دو رقم اعشار بدون جداکننده یا نماد علمی مجاز است.' };
        }
        var intDigits = match[1].replace(/^0+(?=[0-9])/, '');
        var fracPadded = (match[2] || '') + '00';
        var hundredths = Number(intDigits) * 100 + parseInt(fracPadded.slice(0, 2), 10);
        if (!Number.isSafeInteger(hundredths) || hundredths < 1 || hundredths > MAX_QUANTITY_HUNDREDTHS) {
            return { ok: false, error: 'تعداد باید بین ۰٫۰۱ تا ۹۹۹۹۹۹٫۹۹ باشد.' };
        }
        return { ok: true, value: hundredths / 100 };
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // Shared deterministic money formatter (assets/js/cpms-money.js). It is an
    // explicit digit table, never `toLocaleString`/`Intl`, so the same value
    // renders the same way on every browser. `fmt()` = digits + «٬» grouping
    // (counts, quantities, and amounts whose column header already says
    // «(ریال)»); `money()` = the same digits plus the «ریال» unit.
    var MONEY = window.CpmsMoney || null;
    function fmt(n) {
        if (MONEY) { return MONEY.number(n); }
        return Number(n || 0).toLocaleString('fa-IR');
    }
    function money(n, currency) {
        if (MONEY) { return MONEY.format(n, currency || 'IRR'); }
        return fmt(n) + ' ' + String(currency || 'ریال');
    }

    // 067 — برچسبِ واحدِ نمایش (هم‌زوجِ MONEY_UNIT در ناحیهٔ اعتبارسنجی بالا)
    // + نمایشِ مبلغِ payload با واحدِ همین مطب.
    var MONEY_LABEL = CFG.money_label || 'ریال';
    function dispMoney(n) {
        return money(dispVal(n), MONEY_UNIT === 'toman' ? MONEY_LABEL : 'IRR');
    }

    function fmtTime(dt) {
        if (!dt) { return '—'; }
        var d = new Date(String(dt).replace(' ', 'T') + 'Z');
        return isNaN(d) ? dt : d.toLocaleString('fa-IR', {timeZone:'Asia/Tehran'});
    }

    // ---------- تب‌ها ----------

    document.getElementById('cpms-fin-tabs').addEventListener('click', function (e) {
        var a = e.target.closest('a[data-tab]');
        if (!a) { return; }
        e.preventDefault();
        document.querySelectorAll('#cpms-fin-tabs a').forEach(function (x) { x.classList.remove('nav-tab-active'); });
        a.classList.add('nav-tab-active');
        document.querySelectorAll('.cpms-fin-tab').forEach(function (t) { t.style.display = 'none'; });
        document.getElementById('cpms-fin-tab-' + a.getAttribute('data-tab')).style.display = 'block';
    });

    // ---------- داشبورد (D18) ----------

    var debtPage = 1, debtRequest = 0, debtPatient = Number(new URLSearchParams(location.search).get('patient'));
    if (debtPatient > 0) { document.querySelector('[data-tab=balances]').click(); }
    function loadSummary() {
        if (['cpms-fin-from', 'cpms-fin-to'].some(function (id) { return !document.getElementById(id).validity.valid; })) {
            return Promise.reject(new Error('تاریخ بازه را به شمسی و به‌صورت کامل وارد کنید.'));
        }
        var from = document.getElementById('cpms-fin-from').value || CFG.today;
        var to = document.getElementById('cpms-fin-to').value || CFG.today;
        var params = new URLSearchParams({from:from,to:to,page:debtPage,search:document.getElementById('debt-q').value});
        if (debtPatient > 0) { params.set('patient', debtPatient); }
        for (var key of ['start','end']) {
            var field = document.getElementById('debt-' + key);
            if (!field.validity.valid) { return Promise.reject(new Error('تاریخ را به شمسی و کامل وارد کنید.')); }
            if (field.value) { params.set(key, field.value); }
        }
        if (params.get('end') && params.get('start') > params.get('end')) { return Promise.reject(new Error('تاریخ پایان باید پس از تاریخ شروع باشد.')); }
        var request = ++debtRequest;
        return api('GET', 'finance/summary?' + params).then(function (r) {
            if (request !== debtRequest) { return; }
            if (r.__status !== 200) { throw new Error(errMessage(r)); }
            state.summary = r.body.data;
            renderSummary();
        });
    }

    function renderSummary() {
        var s = state.summary;
        var rev = s.revenue || {};
        var ob = s.open_balances || {};
        var stats = [
            ['دریافتی بازه', fmt(dispVal(rev.total)), '#1c7c3c'],
            ['بازپرداختی', fmt(dispVal(rev.refunded)), '#b32d2e'],
            ['تعداد تراکنش', fmt(rev.payment_count), '#2271b1'],
            ['بدهی باز (کل)', fmt(dispVal(ob.total)), '#e07b39'],
            ['فاکتور باز', fmt(ob.invoice_count), '#8c8f94']
        ];
        document.getElementById('cpms-fin-stats').innerHTML = stats.map(function (c) {
            return '<div class="cpms-fin-stat" style="border-inline-start-color:' + c[2] + '">' +
                '<b>' + c[1] + '</b><span>' + c[0] + '</span></div>';
        }).join('');

        var methods = rev.by_method || {};
        var mHtml = Object.keys(METHOD_LABELS).map(function (m) {
            return '<div class="cpms-fin-stat"><b>' + fmt(methods[m] || 0) + '</b><span>' + METHOD_LABELS[m] + '</span></div>';
        }).join('');
        document.getElementById('cpms-fin-methods').innerHTML = mHtml;

        document.getElementById('cpms-fin-payments-tbody').innerHTML = (s.payments || []).length === 0
            ? '<tr><td colspan="6">پرداختی در این بازه نیست.</td></tr>'
            : s.payments.map(function (p) {
                return '<tr><td dir="ltr">' + esc(p.payment_number) + '</td>' +
                    '<td dir="ltr">#' + p.invoice_id + '</td>' +
                    '<td>' + fmt(dispVal(p.amount)) + '</td>' +
                    '<td>' + (METHOD_LABELS[p.method] || esc(p.method)) + '</td>' +
                    '<td><span class="cpms-fin-badge ' + esc(p.status) + '">' + esc(p.status) + '</span></td>' +
                    '<td dir="ltr">' + fmtTime(p.paid_at) + '</td></tr>';
            }).join('');

        renderBalances();
    }

    document.getElementById('cpms-fin-summary-btn').addEventListener('click', function () {
        loadSummary().catch(function (e) { notice(String(e.message || e), 'error'); });
    });

    // ---------- در انتظار تسویه (منبع مالیِ مجزا — D1) ----------

    // ردیف‌های این تب از خواندنِ مالیِ اختصاصیِ همین تب می‌آیند، نه از queue[] صف
    // امروز: آن صف فقط waiting/called/in_consultation را دارد و همین تب هرگز پر
    // نمی‌شد. سرور هر دو حالت را می‌دهد — ویزیت پایان‌یافتهٔ بدون فاکتور (قابل صدور)
    // و ویزیتِ دارای فاکتور فعال (قابل تسویه) — و «صدور فاکتور» فقط برای ردیفِ
    // بدون فاکتور می‌آید، پس ویزیتِ فاکتوردار دوباره برای صدور پیشنهاد نمی‌شود.
    function loadAwaiting() {
        if (!CFG.can_queue) { return Promise.resolve(); }
        var tbody = document.getElementById('cpms-fin-awaiting-tbody');
        if (!tbody) { return Promise.resolve(); }
        tbody.innerHTML = '<tr><td colspan="5">در حال بارگذاری…</td></tr>';
        return api('GET', 'secretary/awaiting').then(function (r) {
            if (r.__status !== 200) {
                tbody.innerHTML = '<tr><td colspan="5">' + esc(errMessage(r)) + '</td></tr>';
                return;
            }
            var payload = (r.body && r.body.data) || {};
            var rows = payload.visits || [];
            tbody.innerHTML = rows.length === 0
                ? '<tr><td colspan="5">مراجعه تسویه‌نشده‌ای نیست. 👌</td></tr>'
                : rows.map(function (v) {
                    var act = v.has_invoice
                        ? '<button class="button button-small button-primary" data-act="settle" data-id="' + v.id + '">تسویه</button>'
                        : (CFG.can_invoice
                            ? '<button class="button button-small button-primary" data-act="issue" data-id="' + v.id + '">صدور فاکتور</button>'
                            : '—');
                    return '<tr><td><strong>' + esc(v.patient_name) + '</strong></td>' +
                        '<td>' + esc(v.clinician_name || '—') + '</td>' +
                        '<td>' + (STATUS_LABELS[v.status] || esc(v.status)) + '</td>' +
                        '<td dir="ltr">' + fmtTime(v.check_in_at) + '</td>' +
                        '<td>' + act + '</td></tr>';
                }).join('');
        });
    }

    var awaitingTbody = document.getElementById('cpms-fin-awaiting-tbody');
    if (awaitingTbody) {
        awaitingTbody.addEventListener('click', function (e) {
            var btn = e.target.closest('button[data-act]');
            if (!btn) { return; }
            var id = parseInt(btn.getAttribute('data-id'), 10);
            if (btn.getAttribute('data-act') === 'issue') { openIssue(id); return; }
            openInvoiceByVisit(id);
        });
    }

    // ---------- بدهی‌های باز (FR-14.8) ----------

    function updateDebts(page) { debtPage = page; loadSummary().catch(function(e){notice(e.message,'error');}); }
    document.getElementById('debt-search').onsubmit = function(e){ e.preventDefault(); debtPatient = 0; updateDebts(1); };
    document.getElementById('debt-prev').onclick = function(){updateDebts(debtPage-1);};
    document.getElementById('debt-next').onclick = function(){updateDebts(debtPage+1);};
    function renderBalances() {
        var ob = state.summary.open_balances, previous = null;
        debtPage = Number(ob.page);
        document.getElementById('debt-count').textContent = fmt(ob.invoice_count) + ' فاکتور؛ صفحه ' + fmt(debtPage);
        document.getElementById('debt-prev').disabled = debtPage <= 1;
        document.getElementById('debt-next').disabled = debtPage * 50 >= ob.invoice_count;
        var invs = (state.summary && state.summary.open_balances && state.summary.open_balances.invoices) || [];
        document.getElementById('cpms-fin-balances-tbody').innerHTML = invs.length === 0
            ? '<tr><td colspan="6">بدهی بازی وجود ندارد.</td></tr>'
            : invs.map(function (v) {
                var head = previous === v.patient_id ? '' : '<tr><th colspan="6">' + esc(v.patient_name) + ' — جمع بدهی: ' + fmt(dispVal(v.patient_total)) + ' ' + esc(MONEY_LABEL) + '</th></tr>';
                previous = v.patient_id;
                return head + '<tr><td dir="ltr">' + esc(v.invoice_number) + '</td>' +
                    '<td>' + esc(v.patient_name) + '</td>' +
                    '<td dir="ltr">' + esc(v.mrn) + '</td>' +
                    '<td><strong>' + fmt(dispVal(v.balance)) + '</strong></td>' +
                    '<td><span class="cpms-fin-badge ' + esc(v.status) + '">' + esc(v.status) + '</span></td>' +
                    '<td>' + (CFG.can_read_invoice ? '<button class="button button-small" data-inv="' + Number(v.id) + '">جزئیات</button>' : 'مشاهده جزئیات با مسئول مالی مطب است.') + '</td></tr>';
            }).join('');
    }

    document.getElementById('cpms-fin-balances-tbody').addEventListener('click', function (e) {
        var btn = e.target.closest('button[data-inv]');
        if (!btn) { return; }
        openInvoice(parseInt(btn.getAttribute('data-inv'), 10));
    });

    // ---------- تعرفه‌ها (G2 — فقط با cpms_config؛ المان‌ها فقط در آن حالت رندر می‌شوند) ----------

    function loadServices() {
        if (!document.getElementById('cpms-fin-svc-tbody')) { return Promise.resolve(); }
        return api('GET', 'config/services?scope=all').then(function (r) {
            if (r.__status !== 200) { throw new Error(errMessage(r)); }
            state.services = r.body.data || [];
            renderServices();
        });
    }

    function renderServices() {
        document.getElementById('cpms-fin-svc-tbody').innerHTML = state.services.length === 0
            ? '<tr><td colspan="5">تعرفه‌ای ثبت نشده است.</td></tr>'
            : state.services.map(function (s) {
                return '<tr><td dir="ltr">' + esc(s.code) + '</td>' +
                    '<td>' + esc(s.name) + '</td>' +
                    '<td>' + fmt(dispVal(s.price)) + '</td>' +
                    '<td>' + (s.is_active ? 'فعال' : 'غیرفعال') + '</td>' +
                    '<td>' +
                    '<button class="button button-small" data-sact="edit" data-id="' + s.id + '">ویرایش</button> ' +
                    (s.is_active ? '<button class="button button-small" data-sact="deactivate" data-id="' + s.id + '">غیرفعال</button>' : '') +
                    '</td></tr>';
            }).join('');
    }

    var svcTbody = document.getElementById('cpms-fin-svc-tbody');
    if (svcTbody) {
        svcTbody.addEventListener('click', function (e) {
            var btn = e.target.closest('button[data-sact]');
            if (!btn) { return; }
            var id = parseInt(btn.getAttribute('data-id'), 10);
            var s = state.services.filter(function (x) { return x.id === id; })[0];
            if (!s) { return; }
            if (btn.getAttribute('data-sact') === 'edit') {
                document.getElementById('cpms-fin-svc-id').value = s.id;
                document.getElementById('cpms-fin-svc-code').value = s.code;
                document.getElementById('cpms-fin-svc-name').value = s.name;
                document.getElementById('cpms-fin-svc-price').value = dispVal(s.price);
                document.getElementById('cpms-fin-svc-cancel').style.display = 'inline-block';
            } else {
                askConfirm('تعرفه «' + s.name + '» غیرفعال شود؟ (اقلام فاکتور تاریخی حفظ می‌شوند)')
                    .then(function (ok) {
                        if (!ok) { return; }
                        api('DELETE', 'config/services/' + id).then(function (r) {
                            if (r.__status !== 200) { notice(errMessage(r), 'error'); return; }
                            notice('تعرفه غیرفعال شد', 'success');
                            loadServices().catch(function () {});
                        });
                    });
            }
        });
    }

    var svcSave = document.getElementById('cpms-fin-svc-save');
    if (svcSave) {
        svcSave.addEventListener('click', function () {
            var svcPriceEl = document.getElementById('cpms-fin-svc-price');
            if (hasBadInput(svcPriceEl)) {
                notice('قیمت تعرفه نامعتبر است. عدد صحیح وارد کنید.', 'warning');
                return;
            }
            var svcPriceRes = validateDispMoney(svcPriceEl.value, {
                required: true, allowZero: true, min: 0, max: MAX_MONEY
            });
            if (!svcPriceRes.ok) {
                notice('قیمت تعرفه: ' + svcPriceRes.error, 'warning');
                return;
            }
            var id = document.getElementById('cpms-fin-svc-id').value;
            var body = {
                code: document.getElementById('cpms-fin-svc-code').value.trim(),
                name: document.getElementById('cpms-fin-svc-name').value.trim(),
                price: svcPriceRes.value
            };
            if (!body.code || !body.name) {
                notice('کد، نام و قیمت صحیح وارد کنید', 'warning');
                return;
            }
            api('POST', id ? 'config/services/' + id : 'config/services', body).then(function (r) {
                if (r.__status !== 200 && r.__status !== 201) { notice(errMessage(r), 'error'); return; }
                notice('ذخیره شد', 'success');
                resetSvcForm();
                loadServices().catch(function () {});
            });
        });
        document.getElementById('cpms-fin-svc-cancel').addEventListener('click', resetSvcForm);
    }

    function resetSvcForm() {
        document.getElementById('cpms-fin-svc-id').value = '';
        document.getElementById('cpms-fin-svc-code').value = '';
        document.getElementById('cpms-fin-svc-name').value = '';
        document.getElementById('cpms-fin-svc-price').value = '';
        document.getElementById('cpms-fin-svc-cancel').style.display = 'none';
    }

    // ---------- صدور فاکتور (D12) ----------

    function openIssue(visitId) {
        state.issueVisit = visitId;
        var body = document.getElementById('cpms-fin-issue-body');
        var options = state.services.filter(function (s) { return s.is_active; })
            .map(function (s) { return '<option value="' + s.id + '">' + esc(s.name) + ' — ' + fmt(dispVal(s.price)) + ' ' + MONEY_LABEL + '</option>'; })
            .join('');
        body.innerHTML =
            '<p class="description">اقلام فاکتور — از تعرفه یا قلم دستی (شرح + قیمت). مبالغ به ' + MONEY_LABEL + '.</p>' +
            '<div class="cpms-fin-items" id="cpms-fin-items"></div>' +
            '<button type="button" class="button" id="cpms-fin-add-svc"' + (options ? '' : ' style="display:none"') + '>＋ از تعرفه‌ها</button> ' +
            '<button type="button" class="button" id="cpms-fin-add-manual">＋ قلم دستی</button>' +
            '<div class="cpms-fin-sep"></div>' +
            '<div class="cpms-fin-form">' +
            '<label>تخفیف کل (' + MONEY_LABEL + ') <input type="number" id="cpms-fin-inv-discount" dir="ltr" min="0" step="any" value="0"></label>' +
            '<label>مالیات (' + MONEY_LABEL + ') <input type="number" id="cpms-fin-inv-tax" dir="ltr" min="0" step="any" value="0"></label>' +
            '<button type="button" class="button button-primary" id="cpms-fin-issue-submit">صدور فاکتور</button>' +
            '</div>';
        document.getElementById('cpms-fin-issue-title').textContent = 'صدور فاکتور — ویزیت #' + visitId;
        document.getElementById('cpms-fin-issue').style.display = 'block';
        document.getElementById('cpms-fin-backdrop').style.display = 'block';
        document.getElementById('cpms-fin-add-svc').addEventListener('click', function () { addItem(true, options); });
        document.getElementById('cpms-fin-add-manual').addEventListener('click', function () { addItem(false, ''); });
        if (!options) { addItem(false, ''); } else { addItem(true, options); }
        document.getElementById('cpms-fin-issue-submit').addEventListener('click', submitIssue);
    }

    function addItem(fromCatalog, options) {
        var wrap = document.getElementById('cpms-fin-items');
        var row = document.createElement('div');
        row.className = 'cpms-fin-item';
        if (fromCatalog) {
            row.innerHTML = '<select class="cpms-fin-i-svc">' + options + '</select>' +
                '<input type="number" class="cpms-fin-i-qty" dir="ltr" min="0.01" step="1" value="1" title="تعداد">' +
                '<input type="number" class="cpms-fin-i-price" dir="ltr" min="0" step="any" placeholder="قیمت (خالی=تعرفه)">' +
                '<input type="number" class="cpms-fin-i-disc" dir="ltr" min="0" step="any" value="0" title="تخفیف قلم">' +
                '<button type="button" class="button" title="حذف">✕</button>';
        } else {
            row.innerHTML = '<input type="text" class="cpms-fin-i-desc" placeholder="شرح قلم">' +
                '<input type="number" class="cpms-fin-i-qty" dir="ltr" min="0.01" step="1" value="1" title="تعداد">' +
                '<input type="number" class="cpms-fin-i-price" dir="ltr" min="0" step="any" placeholder="قیمت واحد">' +
                '<input type="number" class="cpms-fin-i-disc" dir="ltr" min="0" step="any" value="0" title="تخفیف قلم">' +
                '<button type="button" class="button" title="حذف">✕</button>';
        }
        row.querySelector('button').addEventListener('click', function () {
            row.remove();
            if (document.querySelectorAll('#cpms-fin-items .cpms-fin-item').length === 0) { addItem(false, ''); }
        });
        wrap.appendChild(row);
    }

    function submitIssue() {
        var items = [];
        var ok = true;
        var notified = false;
        document.querySelectorAll('#cpms-fin-items .cpms-fin-item').forEach(function (row) {
            if (!ok) { return; }
            var svc = row.querySelector('.cpms-fin-i-svc');
            var desc = row.querySelector('.cpms-fin-i-desc');
            var qtyEl = row.querySelector('.cpms-fin-i-qty');
            var priceEl = row.querySelector('.cpms-fin-i-price');
            var discEl = row.querySelector('.cpms-fin-i-disc');
            if (hasBadInput(qtyEl)) {
                notice('تعداد قلم نامعتبر است.', 'warning');
                notified = true; ok = false; return;
            }
            var qtyRes = validateQuantity(qtyEl.value);
            if (!qtyRes.ok) {
                notice('تعداد قلم: ' + qtyRes.error, 'warning');
                notified = true; ok = false; return;
            }
            if (hasBadInput(discEl)) {
                notice('تخفیف قلم نامعتبر است.', 'warning');
                notified = true; ok = false; return;
            }
            var itemDiscRes = validateDispMoney(discEl.value, {
                required: false, allowZero: true, min: 0, max: MAX_MONEY
            });
            if (!itemDiscRes.ok) {
                notice('تخفیف قلم: ' + itemDiscRes.error, 'warning');
                notified = true; ok = false; return;
            }
            if (hasBadInput(priceEl)) {
                notice('قیمت واحد نامعتبر است.', 'warning');
                notified = true; ok = false; return;
            }
            var itemPriceRes = validateDispMoney(priceEl.value, {
                required: !svc, allowZero: true, min: 0, max: MAX_MONEY
            });
            if (!itemPriceRes.ok) {
                notice('قیمت واحد: ' + itemPriceRes.error, 'warning');
                notified = true; ok = false; return;
            }
            var item = { quantity: qtyRes.value, discount: itemDiscRes.blank ? 0 : itemDiscRes.value };
            if (svc) {
                item.service_id = parseInt(svc.value, 10);
                if (!item.service_id) { ok = false; return; }
            } else {
                item.description = desc.value.trim();
                if (!item.description) { ok = false; return; }
            }
            if (!itemPriceRes.blank) { item.unit_price = itemPriceRes.value; }
            items.push(item);
        });
        if (!ok || items.length === 0) {
            if (!notified) { notice('هر قلم باید شرح/تعرفه و مقادیر معتبر داشته باشد', 'warning'); }
            return;
        }
        var invDiscEl = document.getElementById('cpms-fin-inv-discount');
        if (hasBadInput(invDiscEl)) {
            notice('تخفیف فاکتور نامعتبر است.', 'warning');
            return;
        }
        var invDiscRes = validateDispMoney(invDiscEl.value, {
            required: false, allowZero: true, min: 0, max: MAX_MONEY
        });
        if (!invDiscRes.ok) {
            notice('تخفیف فاکتور: ' + invDiscRes.error, 'warning');
            return;
        }
        var invTaxEl = document.getElementById('cpms-fin-inv-tax');
        if (hasBadInput(invTaxEl)) {
            notice('مالیات فاکتور نامعتبر است.', 'warning');
            return;
        }
        var invTaxRes = validateDispMoney(invTaxEl.value, {
            required: false, allowZero: true, min: 0, max: MAX_MONEY
        });
        if (!invTaxRes.ok) {
            notice('مالیات فاکتور: ' + invTaxRes.error, 'warning');
            return;
        }
        var body = {
            visit_id: state.issueVisit,
            items: items,
            discount: invDiscRes.blank ? 0 : invDiscRes.value,
            tax: invTaxRes.blank ? 0 : invTaxRes.value
        };
        // Busy-lock (double-submit window): the issue button stays disabled until
        // the POST settles, then re-enables. Body and messages are unchanged.
        var submitBtn = document.getElementById('cpms-fin-issue-submit');
        var releaseIssue = function () { if (submitBtn) { submitBtn.disabled = false; } };
        if (submitBtn) { submitBtn.disabled = true; }
        var issueRequest = api('POST', 'invoices', body).then(function (r) {
            if (r.__status !== 201) { notice(errMessage(r), 'error'); return; }
            notice('فاکتور ' + r.body.data.invoice_number + ' صادر شد', 'success');
            closeDrawers();
            refreshAll();
            openInvoice(r.body.data.id);
        }).catch(function () { notice('خطای شبکه', 'error'); });
        issueRequest.then(releaseIssue, releaseIssue);
    }

    // ---------- فاکتور: تسویه/ابطال/بازپرداخت/اصلاح/رسید ----------

    function openInvoiceByVisit(visitId) {
        api('GET', 'visits/' + visitId + '/invoice').then(function (r) {
            if (r.__status !== 200) { notice(errMessage(r), 'error'); return; }
            openInvoice(r.body.data.id, r.body.data);
        });
    }

    function openInvoice(invoiceId, cached) {
        var render = function (inv) {
            state.invoice = inv;
            document.getElementById('cpms-fin-inv-title').textContent = 'فاکتور ' + inv.invoice_number;
            document.getElementById('cpms-fin-inv-body').innerHTML = renderInvoice(inv);
            document.getElementById('cpms-fin-inv').style.display = 'block';
            document.getElementById('cpms-fin-backdrop').style.display = 'block';
            bindInvoiceActions(inv);
        };
        if (cached) { render(cached); return; }
        api('GET', 'invoices/' + invoiceId).then(function (r) {
            if (r.__status !== 200) { notice(errMessage(r), 'error'); return; }
            render(r.body.data);
        });
    }

    function renderInvoice(inv) {
        var items = (inv.items || []).map(function (i) {
            return '<tr><td>' + esc(i.description) + '</td><td>' + fmt(i.quantity) + '</td>' +
                '<td>' + fmt(dispVal(i.unit_price)) + '</td><td>' + fmt(dispVal(i.amount)) + '</td></tr>';
        }).join('');
        var pays = (inv.payments || []).map(function (p) {
            return '<tr><td dir="ltr">' + esc(p.payment_number) + '</td><td>' + fmt(dispVal(p.amount)) + '</td>' +
                '<td>' + (METHOD_LABELS[p.method] || esc(p.method)) + '</td>' +
                '<td><span class="cpms-fin-badge ' + esc(p.status) + '">' + esc(p.status) + '</span></td>' +
                '<td>' + esc(fmtTime(p.paid_at)) + '</td><td>' + fmt(dispVal(p.refunded_amount || 0)) + '</td>' +
                '<td>' + paymentActions(p) + '</td></tr>';
        }).join('');
        var adj = inv.adjustments || { credit: 0, debit: 0 };
        var open = inv.status === 'open' || inv.status === 'partial';
        var html =
            '<table class="widefat striped"><tbody>' +
            '<tr><td style="width:110px">وضعیت</td><td><span class="cpms-fin-badge ' + esc(inv.status) + '">' + esc(inv.status) + '</span></td></tr>' +
            '<tr><td>جمع اقلام</td><td>' + fmt(dispVal(inv.subtotal)) + '</td></tr>' +
            '<tr><td>تخفیف</td><td>' + fmt(dispVal(inv.discount)) + '</td></tr>' +
            '<tr><td>مالیات</td><td>' + fmt(dispVal(inv.tax)) + '</td></tr>' +
            '<tr><td>جمع کل</td><td><strong>' + fmt(dispVal(inv.total)) + '</strong></td></tr>' +
            '<tr><td>پرداخت‌شده</td><td>' + fmt(dispVal(inv.paid_amount)) + '</td></tr>' +
            '<tr><td>باقیمانده</td><td><strong style="color:#b32d2e">' + fmt(dispVal(inv.balance)) + '</strong></td></tr>' +
            '<tr><td>اصلاحات</td><td>اعتبار: ' + fmt(dispVal(adj.credit)) + ' / بدهی: ' + fmt(dispVal(adj.debit)) + '</td></tr>' +
            '</tbody></table>' +
            '<h3>اقلام</h3><table class="widefat striped"><thead><tr><th>شرح</th><th>تعداد</th><th>قیمت واحد</th><th>مبلغ</th></tr></thead><tbody>' + items + '</tbody></table>';
        if (pays) {
            html += '<h3>پرداخت‌ها</h3><table class="widefat striped"><thead><tr><th>شماره</th><th>مبلغ</th><th>روش</th><th>وضعیت</th><th>تاریخ پرداخت</th><th>بازپرداختی</th><th>اقدام</th></tr></thead><tbody>' + pays + '</tbody></table>';
        }
        var history = (inv.payments || []).filter(function (p) { return p.status === 'voided'; }).map(function (p) {
            return '<tr><td dir="ltr">' + esc(p.payment_number) + '</td><td>' + fmt(dispVal(p.amount)) + '</td>' +
                '<td>' + esc(p.void_reason || '—') + '</td><td>' + esc(p.voided_by || '—') + '</td>' +
                '<td>' + esc(fmtTime(p.voided_at)) + '</td></tr>';
        }).join('');
        if (history) {
            html += '<h3>تاریخچه پرداخت‌های ابطال‌شده</h3><table class="widefat striped"><thead><tr><th>شماره</th><th>مبلغ</th><th>دلیل</th><th>انجام‌دهنده</th><th>زمان ابطال</th></tr></thead><tbody>' + history + '</tbody></table>';
        }
        html += '<div class="cpms-fin-sep"></div>';
        if (CFG.can_payment && open) {
            html += '<h3>ثبت پرداخت (D13)</h3><div class="cpms-fin-form">' +
                '<label>مبلغ (' + MONEY_LABEL + ') <input type="text" inputmode="numeric" id="cpms-fin-pay-amount" dir="ltr" value="' + dispVal(inv.balance) + '"></label>' +
                '<label>روش <select id="cpms-fin-pay-method">' +
                '<option value="cash">نقدی</option><option value="card_to_card">کارت به کارت</option>' +
                '<option value="card_pos">کارتخوان</option></select></label>' +
                '<label>مرجع (اختیاری) <input type="text" id="cpms-fin-pay-ref" dir="ltr"></label>' +
                '<button type="button" class="button button-primary" id="cpms-fin-pay-submit">ثبت پرداخت</button>' +
                '</div><p class="cpms-fin-muted">برای جلوگیری از ثبت تکراری، کلید هر پرداخت یک‌بار ساخته می‌شود — ارسال دوباره همان پرداخت را برمی‌گرداند.</p>';
        }
        if (CFG.can_adjust && open) {
            html += '<h3>اصلاح فاکتور (D15)</h3><div class="cpms-fin-form">' +
                '<label>نوع <select id="cpms-fin-adj-type"><option value="credit">اعتبار (کسر از بدهی)</option><option value="debit">بدهی (افزایش)</option></select></label>' +
                '<label>مبلغ (' + MONEY_LABEL + ') <input type="text" inputmode="numeric" id="cpms-fin-adj-amount" dir="ltr"></label>' +
                '<label>دلیل <input type="text" id="cpms-fin-adj-reason"></label>' +
                '<button type="button" class="button" id="cpms-fin-adj-submit">ثبت اصلاح</button>' +
                '</div>';
        }
        html += '<div class="cpms-fin-sep"></div>' +
            '<button type="button" class="button" id="cpms-fin-receipt-btn">🧾 رسید / چاپ</button>';
        return html;
    }

    function paymentActions(p) {
        var btns = [];
        if (p.status === 'captured') {
            // CPMS-20261224-158 — ابطال پرداختِ روزهای گذشته با مجوزِ اصلاح مبلغ
            // هم در دسترس است؛ روزِ پرداخت روی دکمه می‌نشیند تا handler مسیرِ درست را بردارد.
            if (CFG.can_void || CFG.can_void_late) {
                var paidDay = p.paid_at ? String(p.paid_at).slice(0, 10) : '';
                btns.push('<button class="button button-small" data-pact="void" data-id="' + p.id + '" data-day="' + paidDay + '">ابطال</button>');
            }
            if (CFG.can_refund) { btns.push('<button class="button button-small" data-pact="refund" data-id="' + p.id + '">بازپرداخت</button>'); }
            if (CFG.can_correct && !(p.refunded_amount > 0)) { btns.push('<button class="button button-small" data-pact="correct" data-id="' + p.id + '">اصلاح مبلغ</button>'); }
            // CPMS-20261224-158 (B5) — پنهان‌شدنِ دکمهٔ اصلاح برای پرداختِ بازپرداخت‌شده
            // بی‌دلیل نمی‌ماند؛ توضیحِ کوتاه کنارِ ردیفِ پرداخت دیده می‌شود.
            if (p.refunded_amount > 0) {
                btns.push('<span class="cpms-fin-why">بازپرداخت‌شده؛ اصلاح مبلغ ممکن نیست</span>');
            }
        } else if (p.status === 'voided') {
            btns.push('<span class="cpms-fin-why">ابطال‌شده</span>');
        } else if (p.status === 'refunded') {
            btns.push('<span class="cpms-fin-why">بازپرداخت‌شده</span>');
        }
        return btns.join(' ') || '—';
    }

    function bindInvoiceActions(inv) {
        var body = document.getElementById('cpms-fin-inv-body');
        var earlier = document.createElement('p'); body.prepend(earlier);
        api('GET', 'finance/summary?patient=' + Number(inv.patient_id) + '&exclude_visit=' + Number(inv.visit_id)).then(function(r){
            if(r.__status !== 200){ earlier.textContent = 'دریافت بدهی قبلی ممکن نشد.'; return; }
            earlier.textContent = 'مانده سایر فاکتورهای بیمار: ' + dispMoney(r.body.data.open_balances.total) + ' ';
            var link = document.createElement('a'); link.href = '?page=cpms-finance&patient=' + Number(inv.patient_id) + '#balances'; link.textContent = 'دیدن فاکتورهای بیمار'; earlier.appendChild(link);
        }).catch(function(){earlier.textContent = 'ارتباط با بخش مالی برقرار نشد.';});
        var payBtn = document.getElementById('cpms-fin-pay-submit');
        if (payBtn) {
            payBtn.addEventListener('click', function () {
                var payAmountEl = document.getElementById('cpms-fin-pay-amount');
                if (hasBadInput(payAmountEl)) {
                    notice('مبلغ پرداخت نامعتبر است.', 'warning');
                    return;
                }
                var payAmountRes = validateDispMoney(payAmountEl.value, {
                    required: true, allowZero: false, min: 1, max: MAX_MONEY
                });
                if (!payAmountRes.ok) {
                    notice('مبلغ پرداخت: ' + payAmountRes.error, 'warning');
                    return;
                }
                var headers = { 'Idempotency-Key': newIdempotencyKey() };
                var paymentBody = {
                    amount: payAmountRes.value,
                    method: document.getElementById('cpms-fin-pay-method').value
                };
                var transactionRef = document.getElementById('cpms-fin-pay-ref').value;
                if (transactionRef !== '') { paymentBody.transaction_ref = transactionRef; }
                if (payBtn.disabled) { return; }
                payBtn.disabled = true;
                api('POST', 'invoices/' + inv.id + '/payments', paymentBody, headers).then(function (r) {
                    if (r.__status === 409 && r.body.code === 'CLINIC_REFERENCE_CONFIRMATION') {
                        return askConfirm(errMessage(r)).then(function (approved) {
                            if (!approved) { return; }
                            paymentBody.confirm_reference = true;
                            return api('POST', 'invoices/' + inv.id + '/payments', paymentBody, headers).then(handleCapture);
                        });
                    }
                    return handleCapture(r);
                }).catch(function () { notice('خطای شبکه', 'error'); }).finally(function () { payBtn.disabled = false; });
                function handleCapture(r) {
                    if (r.__status !== 200 && r.__status !== 201) { notice(errMessage(r), 'error'); return; }
                    var replay = r.__status === 200;
                    notice(replay ? 'این پرداخت پیش‌تر ثبت شده است؛ همان نتیجه بازگردانده شد.' : 'پرداخت ' + r.body.data.payment_number + ' ثبت شد', replay ? 'warning' : 'success');
                    refreshAll();
                    openInvoice(inv.id);
                }
            });
        }
        var adjBtn = document.getElementById('cpms-fin-adj-submit');
        if (adjBtn) {
            adjBtn.addEventListener('click', function () {
                var adjAmountEl = document.getElementById('cpms-fin-adj-amount');
                if (hasBadInput(adjAmountEl)) {
                    notice('مبلغ اصلاح نامعتبر است.', 'warning');
                    return;
                }
                var adjAmountRes = validateDispMoney(adjAmountEl.value, {
                    required: true, allowZero: false, min: 1, max: MAX_MONEY
                });
                if (!adjAmountRes.ok) {
                    notice('مبلغ اصلاح: ' + adjAmountRes.error, 'warning');
                    return;
                }
                var reason = document.getElementById('cpms-fin-adj-reason').value.trim();
                if (!reason) { notice('مبلغ و دلیل اصلاح الزامی است', 'warning'); return; }
                api('POST', 'invoices/' + inv.id + '/adjustments', {
                    type: document.getElementById('cpms-fin-adj-type').value,
                    amount: adjAmountRes.value,
                    reason: reason
                }).then(function (r) {
                    if (r.__status !== 200) { notice(errMessage(r), 'error'); return; }
                    notice('اصلاح ثبت شد', 'success');
                    refreshAll();
                    openInvoice(inv.id);
                }).catch(function () { notice('خطای شبکه', 'error'); });
            });
        }
        body.querySelectorAll('button[data-pact]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var id = parseInt(btn.getAttribute('data-id'), 10);
                if (btn.getAttribute('data-pact') === 'void') {
                    // CPMS-20261224-158 — پرداختِ غیرِ امروز (یا کاربری که فقط مجوزِ
                    // اصلاح مبلغ دارد) از مسیرِ ابطالِ بدون جایگزین می‌رود؛ پرداختِ
                    // امروز با مجوزِ ابطال از مسیرِ پیشین می‌رود.
                    var paidDay = btn.getAttribute('data-day') || '';
                    var useLateVoid = !CFG.can_void || (CFG.can_void_late && paidDay !== '' && paidDay !== CFG.today);
                    askPrompt('دلیل ابطال (الزامی):', {
                        required: true,
                        requiredMessage: 'دلیل ابطال الزامی است.'
                    }).then(function (vr) {
                        if (vr === null) { return; }
                        api('POST', 'payments/' + id + (useLateVoid ? '/void-correction' : '/void'), { reason: vr }).then(function (r) {
                            if (r.__status !== 200) { notice(errMessage(r), 'error'); return; }
                            notice('پرداخت ابطال شد', 'success');
                            refreshAll();
                            openInvoice(inv.id);
                        });
                    });
                } else if (btn.getAttribute('data-pact') === 'correct') {
                    btn.disabled = true;
                    askPrompt('دلیل اصلاح مبلغ (الزامی):', {
                        required: true,
                        requiredMessage: 'دلیل اصلاح مبلغ الزامی است.'
                    }).then(function (cr) {
                        if (cr === null) { btn.disabled = false; return; }
                        var amtMsg = 'مبلغ درست به ' + MONEY_LABEL + ' (بزرگ‌تر از صفر):';
                        return askPrompt(amtMsg, { inputMode: 'numeric', raw: true }).then(function (amt) {
                            if (amt === null) { btn.disabled = false; return; }
                            var amtRes = validateDispMoney(amt, {
                                required: true, allowZero: false, min: 1, max: MAX_MONEY
                            });
                            if (!amtRes.ok) {
                                notice('مبلغ درست: ' + amtRes.error, 'error');
                                btn.disabled = false;
                                return;
                            }
                            var headers = { 'Idempotency-Key': newIdempotencyKey() };
                            api('POST', 'payments/' + id + '/correct', { reason: cr, amount: amtRes.value }, headers).then(function (r) {
                                if (r.__status !== 200) { notice(errMessage(r), 'error'); btn.disabled = false; return; }
                                notice('مبلغ پرداخت اصلاح شد', 'success');
                                refreshAll();
                                openInvoice(inv.id);
                            }).catch(function () { notice('خطای شبکه', 'error'); btn.disabled = false; });
                        });
                    });
                } else {
                    if (btn.disabled) { return; }
                    btn.disabled = true;
                    askPrompt('دلیل بازپرداخت (الزامی):', {
                        required: true,
                        requiredMessage: 'دلیل بازپرداخت الزامی است.'
                    }).then(function (rr) {
                        if (rr === null) { btn.disabled = false; return; }
                        // مبلغ بازپرداخت الزامی است؛ خالی یا نامعتبر خطا می‌دهد؛ لغو = انصرافِ کامل.
                        var amtMsg = 'مبلغ بازپرداخت به ' + MONEY_LABEL + ' (الزامی):';
                        return askPrompt(amtMsg, { inputMode: 'numeric', raw: true }).then(function (amt) {
                            if (amt === null) { btn.disabled = false; return; }
                            var refundRes = validateRefundAmount(amt);
                            if (!refundRes.ok) {
                                notice(refundRes.error, 'error');
                                btn.disabled = false;
                                return;
                            }
                            var body2 = { reason: rr, amount: refundRes.value };
                            var headers2 = { 'Idempotency-Key': refundKeyFor(id, refundRes.value) };
                            return api('POST', 'payments/' + id + '/refund', body2, headers2).then(function (r) {
                                if (r.__status !== 200) { notice(refundRetryMessage(errMessage(r)), 'error'); return; }
                                clearRefundIntent();
                                notice('بازپرداخت ثبت شد', 'success');
                                refreshAll();
                                openInvoice(inv.id);
                            });
                        });
                    }).catch(function () {
                        notice(refundRetryMessage('خطای شبکه'), 'error');
                    }).finally(function () { btn.disabled = false; });
                }
            });
        });
        document.getElementById('cpms-fin-receipt-btn').addEventListener('click', function () {
            api('GET', 'invoices/' + inv.id + '/receipt').then(function (r) {
                if (r.__status !== 200) { notice(errMessage(r), 'error'); return; }
                printReceipt(r.body.data.receipt);
            });
        });
    }

    // CPMS-20261224-219 — one refund intent = one payment plus one amount.
    // A retry after a lost response reuses the key; a confirmed success,
    // another payment or another amount starts a fresh intent.
    var refundIntent = null;
    function refundKeyFor(paymentId, amount) {
        if (!refundIntent || refundIntent.paymentId !== paymentId || refundIntent.amount !== amount) {
            refundIntent = { paymentId: paymentId, amount: amount, key: newIdempotencyKey() };
        }
        return refundIntent.key;
    }
    function clearRefundIntent() { refundIntent = null; }
    function refundRetryMessage(detail) {
        return detail + ' — پیش از تلاش دوباره، وضعیت پرداخت را بررسی کنید.';
    }
    function newIdempotencyKey() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return String(window.crypto.randomUUID()).toLowerCase();
        }
        return uidFallback();
    }

    function uidFallback() {
        // Plain HTTP has no crypto.randomUUID; getRandomValues is available in
        // a non-secure context, so the key keeps 122 random bits there too.
        var bytes = new Uint8Array(16);
        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            window.crypto.getRandomValues(bytes);
        } else {
            for (var i = 0; i < 16; i++) { bytes[i] = Math.floor(Math.random() * 256); }
        }
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        var hex = '';
        for (var j = 0; j < 16; j++) { hex += ('0' + bytes[j].toString(16)).slice(-2); }
        return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
    }

    // ---------- رسید (D17 — M-5 Deterministic) ----------

    function printReceipt(rc) {
        var w = window.open('', '_blank', 'width=420,height=640');
        if (!w) { notice('پنجره چاپ توسط مرورگر مسدود شد', 'error'); return; }
        var rows = (rc.items || []).map(function (i) {
            return '<tr><td>' + esc(i.description) + '</td><td>' + fmt(i.quantity) + '</td><td>' +
                dispMoney(i.unit_price) + '</td><td>' + dispMoney(i.amount) + '</td></tr>';
        }).join('');
        var pays = (rc.payments || []).map(function (p) {
            return '<tr><td>' + esc(p.payment_number) + '</td><td>' +
                (METHOD_LABELS[p.method] || esc(p.method)) + '</td><td>' + dispMoney(p.amount) +
                '</td><td>' + esc(p.jalali_paid_at) + '</td></tr>';
        }).join('');
        var t = rc.totals || {};
        // 067 — تنظیمات چاپِ رسیدِ همین مطب: کاغذِ A4/A5 و سربرگ/پانوشتِ اضافه
        // (متنِ خالی یعنی بدونِ اضافه — خروجیِ پیشین حفظ می‌شود).
        var paper = CFG.print_paper === 'A5' ? 'A5' : 'A4';
        var bodyPad = paper === 'A5' ? '10px' : '16px';
        var rcHeader = String(CFG.print_rc_header || '');
        var rcFooter = String(CFG.print_rc_footer || '');
        w.document.write('<!DOCTYPE html><html dir="rtl" lang="fa"><head><meta charset="utf-8">' +
            '<title>رسید ' + esc(rc.invoice_number) + '</title>' +
            '<style>@page{size:' + paper + ' portrait;margin:12mm}' +
            'body{font-family:Tahoma,Arial,sans-serif;padding:' + bodyPad + ';font-size:12px;max-width:' + (paper === 'A5' ? '420px' : '640px') + ';margin:0 auto}' +
            'h1{font-size:15px;text-align:center;margin:4px 0}table{width:100%;border-collapse:collapse;margin:8px 0}' +
            'td,th{border-bottom:1px solid #ddd;padding:4px;text-align:right}.tot td{font-weight:bold}.muted{color:#777;text-align:center}' +
            '.rc-extra-header{margin:0 0 8px;font-size:12px;text-align:center;white-space:pre-line}' +
            '.rc-extra-footer{margin:12px 0 0;font-size:11px;text-align:center;white-space:pre-line}</style>' +
            '</head><body>' +
            (rcHeader !== '' ? '<div class="rc-extra-header">' + esc(rcHeader) + '</div>' : '') +
            '<h1>' + esc((rc.clinic || {}).name || 'رسید مطب') + '</h1>' +
            '<p class="muted">' + esc(((rc.clinic || {}).address || '') + ' ' + ((rc.clinic || {}).phone || '')) + '</p>' +
            '<table><tr><th>رسید فاکتور</th><td dir="ltr">' + esc(rc.invoice_number) + '</td></tr>' +
            '<tr><th>تاریخ</th><td>' + esc(rc.jalali_date) + '</td></tr>' +
            '<tr><th>بیمار</th><td>' + esc((rc.patient || {}).name || '') + ' (' + esc((rc.patient || {}).mrn || '') + ')</td></tr></table>' +
            '<table><thead><tr><th>شرح</th><th>تعداد</th><th>قیمت</th><th>مبلغ</th></tr></thead><tbody>' + rows + '</tbody></table>' +
            '<table>' +
            '<tr><th>جمع اقلام</th><td>' + dispMoney(t.subtotal) + '</td></tr>' +
            '<tr><th>تخفیف</th><td>' + dispMoney(t.discount) + '</td></tr>' +
            '<tr><th>مالیات</th><td>' + dispMoney(t.tax) + '</td></tr>' +
            '<tr class="tot"><th>جمع کل</th><td>' + dispMoney(t.total) + '</td></tr>' +
            '<tr><th>پرداخت‌شده</th><td>' + dispMoney(t.paid_amount) + '</td></tr>' +
            '<tr class="tot"><th>باقی‌مانده</th><td>' +
            dispMoney(t.balance) + '</td></tr></table>' +
            (pays ? '<table><thead><tr><th>پرداخت</th><th>روش</th><th>مبلغ</th><th>تاریخ</th></tr></thead><tbody>' + pays + '</tbody></table>' : '') +
            (rcFooter !== '' ? '<div class="rc-extra-footer">' + esc(rcFooter) + '</div>' : '') +
            '<p class="muted">این رسید به‌صورت سیستمی تولید شده است.</p>' +
            '<script>window.onload=function(){window.print();}<\/script>' +
            '</body></html>');
        w.document.close();
    }

    // ---------- Drawerها ----------

    function closeDrawers() {
        document.getElementById('cpms-fin-issue').style.display = 'none';
        document.getElementById('cpms-fin-inv').style.display = 'none';
        document.getElementById('cpms-fin-backdrop').style.display = 'none';
    }

    document.getElementById('cpms-fin-issue-close').addEventListener('click', closeDrawers);
    document.getElementById('cpms-fin-inv-close').addEventListener('click', closeDrawers);
    document.getElementById('cpms-fin-backdrop').addEventListener('click', closeDrawers);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { closeDrawers(); }
    });

    // ---------- شروع ----------

    function refreshAll() {
        loadSummary().catch(function (e) { notice(String(e.message || e), 'error'); });
        loadAwaiting().catch(function () {});
    }

    document.getElementById('cpms-fin-from').value = CFG.today;
    document.getElementById('cpms-fin-to').value = CFG.today;
    loadServices().catch(function (e) { notice(String(e.message || e), 'error'); });
    refreshAll();

    // ویزیت ارجاع‌شده از صف (?visit=ID) — فقط با QUEUE_READ (حسابدار این flow را ندارد).
    if (CFG.can_queue && CFG.focus_visit > 0) {
        api('GET', 'secretary/today').then(function (r) {
            if (r.__status !== 200) { return; }
            var v = (r.body.data.queue || []).filter(function (x) { return x.id === CFG.focus_visit; })[0];
            if (!v) { return; }
            if (v.status === 'consultation_completed') { openIssue(v.id); }
            else if (v.status === 'awaiting_payment') { openInvoiceByVisit(v.id); }
        });
    }
})();
</script>
        <?php
    }
}
