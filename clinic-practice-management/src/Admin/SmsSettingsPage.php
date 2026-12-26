<?php

declare(strict_types=1);

namespace ClinicCore\Admin;

use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Domain\Sms\SmsMessageStatus;

/**
 * صفحه تنظیمات پیامک — Settings → SMS/پیامک (ADR-0025، الزام §26).
 *
 * - فقط برای کاربر با cpms_sms_config
 * - Assets فقط روی این صفحه (Baseline §2)
 * - Credential ذخیره‌شده فقط به‌صورت Placeholder (••••••••abcd) — هرگز plaintext
 */
final class SmsSettingsPage
{
    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
    }

    public static function menu(): void
    {
        add_submenu_page(
            CpmsAdminMenu::parent_slug(),
            'پیامک و اعلان‌ها',
            'پیامک و اعلان‌ها',
            RolesAndCapabilities::SMS_CONFIG,
            'cpms-sms',
            [self::class, 'render']
        );
    }

    public static function render(): void
    {
        if (!current_user_can(RolesAndCapabilities::SMS_CONFIG)) {
            // CPMS-20261224-059 (box D) — same refusal, same 403.
            RefusalNotice::die_with( 'sms_refused' );
        }

        echo '<div class="wrap" dir="rtl" id="cpms-sms-wrap">';
        echo '<h1>تنظیمات پیامک</h1>';
        // CPMS-20261224-059 (box A) — the step-by-step guide for a buyer who is
        // not technical, plus the checklist that says which of the four pattern
        // events are ready. Reading only; the forms below are unchanged.
        $cpms_guide_clinic = 0;
        try {
            $cpms_guide_clinic = (int) \ClinicCore\Bootstrap\App::scope()->clinicId;
        } catch ( \Throwable $e ) {
            $cpms_guide_clinic = 0;
        }
        SmsSetupGuideView::render_full( $cpms_guide_clinic );
        self::render_body();
        echo '</div>';
    }

    /**
     * بدنهٔ تنظیمات پیامک — بدونِ wrapper و بدونِ سرفصل.
     *
     * صفحهٔ مستقل (cpms-sms) و برگهٔ «پیامک و اعلان‌ها» در هابِ تنظیمات هر دو
     * همین بدنه را رندر می‌کنند؛ مجوز همان است که render() می‌سنجد.
     */
    public static function render_body(): void {
        // CPMS Classic Admin UX (B) — پیکربندیِ SMS، Clinic-local است.
        // ریشهٔ نقص: این صفحه هیچ Clinic را در درخواست‌های REST نمی‌فرستاد؛ در
        // نصبِ چند-Clinic، `RestClinicContext` Clinic را از payload نمی‌سازد و
        // درخواست fail-closed می‌شد (یا بدتر: در نصبِ تک‌Clinic به Clinicِ
        // ضمنی تکیه می‌کرد). اکنون Clinic **صریحاً** انتخاب و در هر درخواست
        // ارسال می‌شود؛ سرور همچنان عضویت فعال + مجوز Clinic-scoped را مستقل
        // بررسی می‌کند ("انتخاب ≠ مجوز").
        echo '<noscript><p class="notice notice-info">برای ذخیرهٔ تنظیمات پیامک، جاوااسکریپت مرورگر را روشن کنید.</p></noscript>';
        // پیام «ذخیره شد / ذخیره نشد» پس از admin_post_cpms_p3_sms بازمی‌گردد.
        $cpms_notice = isset( $_GET['cpms_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['cpms_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- فقط نمایش پیام پس از بازگشت از همان فرم
        if ( 'saved_sms' === $cpms_notice ) {
            echo '<div class="notice notice-success inline" data-cpms-notice="saved"><p>' . esc_html( 'ذخیره شد؛ تنظیمات ارسال و نگهداری پیامک به‌روز شد.' ) . '</p></div>';
        } elseif ( 'error_sms' === $cpms_notice ) {
            echo '<div class="notice notice-error inline" data-cpms-notice="error"><p>' . esc_html( 'ذخیره نشد؛ تغییر تنظیمات پیامک پذیرفته نشد و هیچ مقداری ذخیره نشد.' ) . '</p></div>';
        }
        $actor_user_id       = (int) get_current_user_id();
        $requested_clinic_id = AdminClinicSelector::requested_clinic_id( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read-only display selector; the helper sanitises/validates the scalar itself and the value is verified against active membership + Clinic-scoped SMS_CONFIG before any read.
        if ( null === $requested_clinic_id ) {
            // کاربرِ تک‌مطبی نباید درمانگاه را خودش انتخاب کند؛ فقط وقتی هیچ
            // درمانگاهی خواسته نشده و دقیقاً یک گزینهٔ مجاز هست. مجوز دوباره سنجیده می‌شود.
            $sole = AdminClinicSelector::sole_choice( $actor_user_id, RolesAndCapabilities::SMS_CONFIG );
            if ( null !== $sole ) {
                $requested_clinic_id = $sole;
            }
        }
        $clinic_choices     = AdminClinicSelector::choices( $actor_user_id, RolesAndCapabilities::SMS_CONFIG );
        $clinic_scope       = AdminClinicSelector::establish( $actor_user_id, $requested_clinic_id, RolesAndCapabilities::SMS_CONFIG );
        $selected_clinic_id = null !== $clinic_scope ? (int) $clinic_scope->clinicId : 0; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the published scope API.

        if ( [] === $clinic_choices ) {
            echo '<div class="notice notice-warning inline" data-cpms-clinic-scope="unavailable"><p>';
            echo esc_html( 'برای دیدن یا تغییر تنظیمات پیامک، عضویت فعالِ یک درمانگاه با مجوز پیامک لازم است. مدیر وردپرس به‌تنهایی مجوز درمانگاه ایجاد نمی‌کند.' );
            echo '</p></div>';
            AdminClinicSelector::render_no_practice_notice();

            return;
        }

        if ( $selected_clinic_id <= 0 ) {
            AdminClinicSelector::render_selector(
                SettingsAdmin::body_page_slug( 'cpms-sms' ),
                'cpms_sms_clinic',
                $clinic_choices,
                0,
                'درمانگاه',
                SettingsAdmin::body_extra_hidden( 'sms' )
            );
            if ( null !== $requested_clinic_id ) {
                echo '<div class="notice notice-error inline" data-cpms-clinic-scope="denied"><p>' . esc_html( 'درمانگاه درخواست‌شده معتبر نیست یا عضویت فعال و مجوز پیامک آن را ندارید؛ هیچ تنظیمی نمایش داده یا ذخیره نشد.' ) . '</p></div>';
            } else {
                echo '<div class="notice notice-info inline" data-cpms-clinic-scope="required"><p>' . esc_html( 'تنظیمات پیامک برای هر درمانگاه جداست. درمانگاه را صریحاً انتخاب کنید؛ هیچ درمانگاهی پیش‌فرض حدس زده نمی‌شود.' ) . '</p></div>';
            }

            return;
        }

        $can_contact = \ClinicCore\Bootstrap\App::authorization_service()->can( $actor_user_id, $selected_clinic_id, RolesAndCapabilities::PATIENT_UPDATE );

        $config = [
            'rest_url' => esc_url_raw(rest_url('clinic/v1/sms/')),
            'nonce' => wp_create_nonce('wp_rest'),
            // Selector فقط زمینهٔ درخواست است؛ سرور عضویت/مجوز را دوباره می‌سنجد.
            'clinic_id' => $selected_clinic_id,
        ];
        // بایگانی (v1.1): برچسب‌های فارسی وضعیت و فهرست وضعیت‌های قابل‌فیلتر از یک منبع
        // می‌آیند (SmsMessageStatus) تا گزینه‌های فیلتر و سلول جدول هرگز از هم جدا نشوند.
        $config += [
            'status_labels'  => SmsMessageStatus::status_labels(),
            'status_options' => SmsMessageStatus::filterable(),
            'logs_page'      => 1,
            'logs_status'    => '',
        ];
        ?>
        <?php
        AdminClinicSelector::render_selector(
            SettingsAdmin::body_page_slug( 'cpms-sms' ),
            'cpms_sms_clinic',
            $clinic_choices,
            $selected_clinic_id,
            'درمانگاه',
            SettingsAdmin::body_extra_hidden( 'sms' )
        );
        ?>

        <?php P3PracticeSettings::form( $selected_clinic_id ); ?>
    <div class="notice notice-info" id="cpms-sms-state-banner" style="display:none"></div>

    <div class="card" style="max-width:860px">
        <h2>اتصال</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">وضعیت</th>
                <td>
                    <span id="cpms-sms-state" role="status" aria-live="polite"
                        >در حال بارگذاری…</span>
                </td>
            </tr>
            <tr>
                <th scope="row">ارائه‌دهنده</th>
                <td><select id="cpms-sms-provider"></select></td>
            </tr>
            <tr>
                <th scope="row">روش اتصال</th>
                <td><select id="cpms-sms-auth-method"></select></td>
            </tr>
            <tr id="cpms-sms-auth-fields-row">
                <th scope="row">اطلاعات اتصال</th>
                <td id="cpms-sms-auth-fields"></td>
            </tr>
            <tr>
                <th scope="row">شمارهٔ فرستنده</th>
                <td><input type="text" id="cpms-sms-sender" class="regular-text" dir="ltr" placeholder="1000…"></td>
            </tr>
            <tr>
                <th scope="row"></th>
                <td>
                    <button type="button" class="button" id="cpms-sms-test-conn">تست اتصال</button>
                    <span id="cpms-sms-test-conn-result"></span>
                </td>
            </tr>
        </table>

        <h3>اتصال به سامانهٔ سفارشی</h3>
        <table class="form-table" role="presentation" id="cpms-sms-generic-table">
            <tr>
                <th scope="row">نشانی اتصال</th>
                <td><input type="text" id="cpms-sms-generic-endpoint" class="large-text code" dir="ltr" placeholder="https://panel.example.com/api/v1/send-sms"></td>
            </tr>
            <tr>
                <th scope="row">قالب درخواست</th>
                <td>
                    <textarea id="cpms-sms-generic-request" rows="4" class="large-text code" dir="ltr"
                              placeholder='{"to": "{mobile}", "message": "{message}"}'></textarea>
                    <p class="description">جای‌نگهدارها: <code dir="ltr">{mobile} {message} {template_id} {vars} {sender}</code> — بدون برنامه‌نویسی.</p>
                </td>
            </tr>
            <tr>
                <th scope="row">قالب پاسخ</th>
                <td>
                    <table class="widefat" style="max-width:520px">
                        <tr><td><input type="text" id="cpms-sms-r-success" placeholder="success_field" dir="ltr"></td>
                            <td><input type="text" id="cpms-sms-r-values" placeholder="success_values: sent,1" dir="ltr"></td></tr>
                        <tr><td><input type="text" id="cpms-sms-r-id" placeholder="id_field" dir="ltr"></td>
                            <td><input type="text" id="cpms-sms-r-error" placeholder="error_field" dir="ltr"></td></tr>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    <div class="card" style="max-width:860px; margin-top:12px">
        <h2>الگوهای پیامک</h2>
        <p class="description">اگر سامانهٔ شما از الگو پشتیبانی می‌کند، شناسهٔ الگو را وارد کنید. در غیر این صورت متن پیش‌فرض داخلی استفاده می‌شود.</p>
        <div id="cpms-sms-templates"></div>
        <p>بازهٔ ارسال یادآوری (ساعت محلی محل؛ شب‌گذر پشتیبانی می‌شود):
            <input type="time" id="cpms-window-start" aria-label="شروع بازه" value="08:00">
            <input type="time" id="cpms-window-end" aria-label="پایان بازه" value="21:00">
        </p>
        <p class="description">انتخاب یادآوری بر پایهٔ روز تقویمی محل و بازهٔ مجاز ارسال است؛ ارسال ساعتی بر پایهٔ فاصله تا نوبت انجام نمی‌شود.</p>
        <p>ارسال پیام به یک بیمار: <input type="number" min="1" id="cpms-patient-id" aria-label="شناسهٔ بیمار">
            <textarea id="cpms-patient-message" maxlength="350" aria-label="متن پیام"></textarea>
            <button type="button" class="button" id="cpms-patient-send" <?php disabled( ! $can_contact ); ?>>ارسال پیام</button>
            <span class="description">مجوز ویرایش بیمار در همین درمانگاه لازم است.</span>
            <span id="cpms-patient-result" role="status"></span>
        </p>
    </div>

    <div class="card" style="max-width:860px; margin-top:12px">
        <h2>تست و اعتبار</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">پیامک آزمایشی</th>
                <td>
                    <input type="text" id="cpms-sms-test-mobile" class="regular-text" dir="ltr" placeholder="09xxxxxxxxx">
                    <input type="text" id="cpms-sms-test-message" class="regular-text" value="پیام آزمایشی سیستم مطب">
                    <button type="button" class="button" id="cpms-sms-test-send">ارسال آزمایشی</button>
                    <span id="cpms-sms-test-send-result" role="status" aria-live="polite"></span>
                </td>
            </tr>
            <tr>
                <th scope="row">اعتبار پنل</th>
                <td><span id="cpms-sms-balance">—</span></td>
            </tr>
        </table>
    </div>

    <div class="card" style="max-width:980px; margin-top:12px">
        <h2>گزارش ارسال</h2>
        <p class="description" id="cpms-sms-logs-help">آخرین پیامک‌های این مطب اینجا دیده می‌شود. شمارهٔ گیرنده کامل نمایش داده می‌شود و متن پیام ممکن است نام بیمار را داشته باشد؛ این صفحه فقط برای مدیر درمانگاه و مدیر سایت باز است.</p>
        <p>
            <label for="cpms-sms-logs-status">وضعیت</label>
            <select id="cpms-sms-logs-status">
                <option value="">همهٔ وضعیت‌ها</option>
                <?php foreach ( SmsMessageStatus::filterable() as $cpms_status_key ) : ?>
                    <option value="<?php echo esc_attr( $cpms_status_key ); ?>"><?php echo esc_html( SmsMessageStatus::status_labels()[ $cpms_status_key ] ?? $cpms_status_key ); ?></option>
                <?php endforeach; ?>
            </select>
        </p>
        <div style="overflow-x:auto" dir="ltr">
            <table class="widefat striped" id="cpms-sms-logs" dir="ltr" style="min-width:900px">
                <thead>
                <tr>
                    <th>شناسه</th><th>رویداد</th><th>گیرنده</th><th>متن پیام</th><th>ارائه‌دهنده</th>
                    <th>وضعیت</th><th>تلاش‌ها</th><th>شناسهٔ پیام ارائه‌دهنده</th><th>خطا</th><th>زمان ثبت</th>
                </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
        <p>
            <button type="button" class="button" id="cpms-sms-logs-refresh">تازه‌سازی</button>
            <span class="description" id="cpms-sms-logs-count"></span>
            <button type="button" class="button" id="cpms-sms-logs-prev" disabled>قبلی</button>
            <span id="cpms-sms-logs-page">صفحهٔ ۱</span>
            <button type="button" class="button" id="cpms-sms-logs-next">بعدی</button>
        </p>
    </div>

    <p style="max-width:860px">
        <button type="button" class="button button-primary" id="cpms-sms-save">ذخیره تنظیمات</button>
        <span id="cpms-sms-save-result"></span>
    </p>
<script>
window.CPMS_SMS = <?php echo wp_json_encode($config); ?>;
</script>
<script>
(function () {
    'use strict';
    var CFG = window.CPMS_SMS;
    var state = { providers: [], status: null, templates: null };

    // دیالوگِ مشترکِ داخل‌صفحه (assets/js/cpms-dialog.js؛ در <head> لود می‌شود).
    // fail-closed: اگر در دسترس نبود، «لغو» فرض می‌شود و هیچ عملی انجام نمی‌شود.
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

    function api(method, path, body) {
        var headers = { 'X-WP-Nonce': CFG.nonce };
        // صریح و همیشه: clinic انتخاب‌شده به‌عنوان Scope منتقل می‌شود
        // (Clinic-scoped SMS_CONFIG روی سرور دوباره اعتبارسنجی می‌شود).
        if (CFG.clinic_id) headers['X-CPMS-Clinic-Id'] = String(CFG.clinic_id);
        if (body) headers['Content-Type'] = 'application/json';
        return fetch(apiUrl(path), {
            method: method,
            credentials: 'same-origin',
            headers: headers,
            body: body ? JSON.stringify(body) : undefined
        }).then(function (r) {
            return r.json().then(function (data) {
                if (!r.ok) {
                    var msg = (data && data.message) ? data.message : 'خطا';
                    var err = new Error(msg);
                    err.data = data;
                    throw err;
                }
                return data.data;
            });
        });
    }

    function el(id) { return document.getElementById(id); }

    // Shared deterministic digit table (assets/js/cpms-money.js). Provider
    // balance is digits-only by design: it keeps the provider's own currency
    // code and never forces the «ریال» label onto a non-Rial balance.
    var MONEY = window.CpmsMoney || null;
    function balanceDigits(value) {
        if (MONEY) { return MONEY.number(value); }
        return String(value == null ? '—' : value);
    }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function result(id, text, ok) {
        var node = el(id);
        node.textContent = text || '';
        node.style.color = ok === null ? '' : (ok ? 'green' : '#b32d2e');
    }

    function loadProviders() {
        return api('GET', 'providers').then(function (list) {
            state.providers = list;
            var sel = el('cpms-sms-provider');
            sel.innerHTML = list.map(function (p) {
                // CPMS-20261224-052 (box B6): each provider carries its verification
                // state; the label is «آزمایش‌نشده» until a real account delivers.
                var name = ({ log: 'ثبت آزمایشی بدون ارسال', generic_api: 'سامانهٔ سفارشی' })[p.id] || p.label;
                var mark = p.verified_label ? ' — ' + p.verified_label : '';
                return '<option value="' + esc(p.id) + '">' + esc(name + mark) + '</option>';
            }).join('');
            sel.onchange = function () { renderAuth(); renderGeneric(); };
            renderAuth();
            renderGeneric();
        });
    }

    function currentProvider() {
        var id = el('cpms-sms-provider').value;
        for (var i = 0; i < state.providers.length; i++) {
            if (state.providers[i].id === id) return state.providers[i];
        }
        return null;
    }

    function renderAuth() {
        var p = currentProvider();
        var methodSel = el('cpms-sms-auth-method');
        var fieldsBox = el('cpms-sms-auth-fields');
        el('cpms-sms-auth-fields-row').style.display = '';
        if (!p || !p.auth_methods || p.auth_methods.length === 0) {
            methodSel.innerHTML = '<option value="">— (بدون نیاز)</option>';
            fieldsBox.innerHTML = '<span class="description">این Provider نیاز به اطلاعات اتصال ندارد.</span>';
            methodSel.disabled = true;
            return;
        }
        methodSel.disabled = false;
        methodSel.innerHTML = p.auth_methods.map(function (m) {
            var labels = { api_key: 'API Key', bearer: 'Bearer Token', username_password: 'Username + Password' };
            return '<option value="' + esc(m) + '">' + esc(labels[m] || m) + '</option>';
        }).join('');
        methodSel.onchange = renderAuthFields;
        renderAuthFields();
    }

    function renderAuthFields() {
        var p = currentProvider();
        var method = el('cpms-sms-auth-method').value;
        var fieldsBox = el('cpms-sms-auth-fields');
        if (!p) { fieldsBox.innerHTML = ''; return; }
        var map = {
            api_key: ['api_key'],
            bearer: ['bearer_token'],
            username_password: ['username', 'password']
        };
        var keys = map[method] || [];
        var saved = (state.status && state.status.credentials) || {};
        var html = keys.map(function (k) {
            var spec = (p.auth_fields || {})[k] || {};
            var placeholder = saved[k] ? ('' + saved[k] + ' (برای تغییر مقدار جدید را وارد کنید)') : esc(spec.label || k);
            var type = spec.secret ? 'password' : 'text';
            return '<label><span>' + esc(spec.label || k) + ' ' +
                (spec.required ? '(الزامی)' : '') + '</span><br>' +
                '<input type="' + type + '" class="regular-text" dir="ltr" data-field="' + esc(k) + '" ' +
                'placeholder="' + placeholder + '" value=""></label><br><br>';
        }).join('');
        html += '<label><input type="checkbox" id="cpms-sms-clear-creds"> حذف صریح اطلاعات ذخیره‌شده</label>';
        fieldsBox.innerHTML = html || '<span class="description">فیلدی لازم نیست.</span>';
    }

    function renderGeneric() {
        var p = currentProvider();
        el('cpms-sms-generic-table').style.display = (p && p.id === 'generic_api') ? '' : 'none';
    }

    function loadStatus() {
        return api('GET', 'status').then(function (s) {
            state.status = s;
            el('cpms-sms-sender').value = s.sender || '';
            var providerSel = el('cpms-sms-provider');
            for (var i = 0; i < providerSel.options.length; i++) {
                if (providerSel.options[i].value === s.provider) {
                    providerSel.selectedIndex = i;
                    break;
                }
            }
            renderAuth();
            renderGeneric();
            renderStateBanner();
            return s;
        });
    }

    function renderStateBanner() {
        var s = state.status;
        if (!s) return;
        var banner = el('cpms-sms-state-banner');
        var labels = {
            NOT_CONFIGURED: ['تنظیم نشده — ارائه‌دهنده و اطلاعات اتصال را وارد کنید.', 'info'],
            CONFIGURED: ['● تنظیم شد (تست اتصال انجام نشده).', 'info'],
            VERIFIED: ['● متصل — اتصال اخیراً تست و تأیید شد.', 'success'],
            ERROR: ['● خطا در اتصال اخیر — جزئیات در گزارش ارسال.', 'error']
        };
        var item = labels[s.state] || labels.NOT_CONFIGURED;
        banner.className = 'notice notice-' + item[1];
        banner.style.display = '';
        banner.innerHTML = '<p>' + esc(item[0]) + '</p>';
        el('cpms-sms-state').textContent = item[0];
        el('cpms-sms-test-conn-result').textContent = (s.last_test && s.last_test.message) ? ' (آخرین تست: ' + s.last_test.message + ')' : '';
    }

    function loadTemplates() {
        return api('GET', 'templates').then(function (t) {
            state.templates = t;
            renderTemplates();
        });
    }

    function renderTemplates() {
        var t = state.templates;
        if (!t) return;
        var box = el('cpms-sms-templates');
        el('cpms-window-start').value = t.window_start;
        el('cpms-window-end').value = t.window_end;
        var html = '';
        Object.keys(t.events).forEach(function (id) {
            var e = t.events[id];
            html += '<tr><th scope="row" style="width:220px">' + esc(e.label) + '</th><td>' +
                '<label><input type="checkbox" data-enabled="' + esc(id) + '" ' + (e.enabled ? 'checked ' : '') + (id === 'otp' ? 'disabled' : '') + '> فعال</label><br>' +
                '<textarea class="large-text" data-local="' + esc(id) + '" maxlength="1000">' + esc(e.local_text || '') + '</textarea>' +
                '<span class="description">متغیرهای مجاز: ' + esc(e.variables.join(', ')) + '</span><br>' +
                '<input type="text" class="regular-text" dir="ltr" data-event="' + esc(id) + '" placeholder="Template ID در پنل" value="' + esc(e.template_id) + '"> ' +
                '<button type="button" class="button" data-test-event="' + esc(id) + '">تست الگو</button> ' +
                '<span class="description" data-tmpl-status="' + esc(id) + '"></span><br>' +
                '<span class="description">متن آمادهٔ الگو: <span dir="rtl" data-pattern-text="' + esc(id) + '">' + esc(e.default_text) + '</span> ' +
                '<button type="button" class="button" data-copy-pattern="' + esc(id) + '">کپی متن الگو</button></span>' +
                (e.pattern_required ? '<br><span class="description">این رویداد فقط با کد الگو ارسال می‌شود؛ بدون کد الگو، پیامک فرستاده نمی‌شود.</span>' : '') +
                '</td></tr>';
        });
        box.innerHTML = '<table class="form-table" role="presentation">' + html + '</table>';
        box.querySelectorAll('[data-test-event]').forEach(function (btn) {
            btn.onclick = function () { testTemplate(btn.getAttribute('data-test-event')); };
        });
        // CPMS-20261224-052 (box B6): a ready Persian pattern text with a copy button.
        box.querySelectorAll('[data-copy-pattern]').forEach(function (btn) {
            btn.onclick = function () {
                var key = btn.getAttribute('data-copy-pattern');
                var node = box.querySelector('[data-pattern-text="' + key + '"]');
                var text = node ? node.textContent : '';
                var done = function () { result('cpms-sms-template-result', 'متن الگو کپی شد.', true); };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(done, function () { fallbackCopy(text); done(); });
                } else {
                    fallbackCopy(text); done();
                }
            };
        });
    }

    function fallbackCopy(text) {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', 'readonly');
        ta.style.position = 'absolute';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (err) { /* the text stays selectable on screen */ }
        document.body.removeChild(ta);

    }

    function collectTemplateVars(eventId) {
        var e = state.templates.events[eventId];
        return askPrompt('شماره موبایل تست:', { inputMode: 'tel' }).then(function (mobile) {
            if (!mobile) { return null; }
            var vars = {};
            var chain = Promise.resolve();
            e.required.forEach(function (v) {
                chain = chain.then(function () {
                    if (v === 'otp_code') { vars[v] = '123456'; return null; }
                    return askPrompt('مقدار متغیر ' + (e.variable_labels[v] || v) + ' (' + v + '):')
                        .then(function (val) {
                            if (val === null) { throw new Error('cancel'); }
                            vars[v] = val || '';
                        });
                });
            });
            e.variables.forEach(function (v) {
                chain = chain.then(function () {
                    if (!vars.hasOwnProperty(v) && v.indexOf('name') >= 0
                        || (v === 'clinic_name')) {
                        var label2 = e.variable_labels[v] || v;
                        return askPrompt('مقدار متغیر ' + label2 + ' (' + v + ') [اختیاری]:')
                            .then(function (val2) {
                                if (val2 !== null) { vars[v] = val2; }
                            });
                    }
                    return null;
                });
            });
            return chain.then(function () { return { mobile: mobile, vars: vars }; });
        });
    }

    function testTemplate(eventId) {
        collectTemplateVars(eventId).then(function (input) {
            if (!input) { return; }
            var payload = { event: eventId, mobile: input.mobile, vars: input.vars };
            api('POST', 'templates/test', payload)
                .then(function (r) {
                    el('cpms-sms-test-send-result').textContent = '';
                    var span = document.querySelector('[data-tmpl-status="' + eventId + '"]');
                    span.textContent = r.status === 'SENT' ? '✓ ارسال شد' : ('نتیجه: ' + r.status);
                    span.style.color = r.status === 'SENT' ? 'green' : '#b32d2e';
                })
                // خطای درون‌صفحه‌ای (نه دیالوگِ مرورگر): همان محلِ نتیجهٔ ارسال.
                .catch(function (err) {
                    result('cpms-sms-test-send-result', 'خطا: ' + err.message, false);
                });
        }).catch(function () { /* لغوِ کاربر — nothing to do */ });
    }

    function displayDigits(value) {
        if (window.CpmsText && typeof window.CpmsText.faDigits === 'function') {
            return window.CpmsText.faDigits(value);
        }
        var digits = '۰۱۲۳۴۵۶۷۸۹';
        return String(value == null ? '' : value).replace(/[0-9]/g, function (digit) {
            return digits.charAt(Number(digit));
        });
    }

    // Persian/Jalali presentation of a stored UTC SMS timestamp (Owner B).
    function smsTime(dt) {
        if (!dt) { return ''; }
        var d = new Date(String(dt).replace(' ', 'T') + 'Z');
        return isNaN(d) ? String(dt) : d.toLocaleString('fa-IR');
    }

    function loadLogs() {
        // بایگانی (v1.1): صفحه و فیلتر وضعیت در همان روترِ موجود می‌نشینند؛ پایهٔ
        // رشته دقیقاً 'logs?per_page=20' می‌ماند و پارامترها بعد از آن اضافه می‌شوند.
        var cfg = (typeof window !== 'undefined' && window.CPMS_SMS) ? window.CPMS_SMS : {};
        var page = parseInt(cfg.logs_page, 10) || 1;
        var status = cfg.logs_status || '';
        var route = 'logs?per_page=20';
        if (page > 1) { route += '&page=' + page; }
        if (status) { route += '&status=' + encodeURIComponent(status); }

        // گره‌های صفحه‌بندی اختیاری‌اند: اگر نبودند، فقط جدول و شمارش به‌روز می‌شود.
        function setText(id, text) {
            try {
                var node = el(id);
                if (node) { node.textContent = text; }
            } catch (e) { /* no such node on this surface */ }
        }
        function setDisabled(id, on) {
            try {
                var node = el(id);
                if (node) { node.disabled = !!on; }
            } catch (e) { /* no such node on this surface */ }
        }

        api('GET', route).then(function (r) {
            var labels = cfg.status_labels || {};
            var items = r.items || [];
            var tbody = el('cpms-sms-logs').querySelector('tbody');
            tbody.innerHTML = items.map(function (m) {
                return '<tr><td>' + esc(String(parseInt(m.id, 10) || 0)) + '</td><td>' + esc(m.event) +
                    '</td><td>' + esc(m.recipient) +
                    '</td><td>' + esc(m.message) + '</td><td>' + esc(m.provider) +
                    '</td><td>' + esc(labels[m.status] || m.status) +
                    '</td><td>' + esc(displayDigits(m.attempts)) + '</td><td>' +
                    esc(m.provider_msg_id || '') + '</td><td>' +
                    esc(({CLINIC_LICENSE_BLOCKED:'ارسال به دلیل وضعیت مجوز انجام نشد', CLINIC_SMS_EVENT_DISABLED:'ارسال این نوع پیام خاموش است', CLINIC_SMS_NO_RETRY:'تلاش دوباره مجاز نیست', CLINIC_SMS_MAX_ATTEMPTS:'تلاش‌های ارسال به پایان رسید'})[m.failure_code] || (m.failure_code ? 'خطای ارسال: ' + m.failure_code : '')) + '</td><td>' + esc(smsTime(m.created_at)) + '</td></tr>';
            }).join('') || '<tr><td colspan="10">موردی نیست.</td></tr>';
            el('cpms-sms-logs-count').textContent = 'مجموع: ' + displayDigits(r.total);

            // پاسخ REST مجموع را دارد؛ اگر نداشت، «بعدی» با پر بودن صفحه روشن می‌شود.
            var total = parseInt(r.total, 10);
            var hasNext = isNaN(total) ? (items.length >= 20) : (page * 20 < total);
            setText('cpms-sms-logs-page', 'صفحهٔ ' + displayDigits(page));
            setDisabled('cpms-sms-logs-prev', page <= 1);
            setDisabled('cpms-sms-logs-next', !hasNext);
        }).catch(function () { });
    }

    function loadBalance() {
        api('GET', 'balance').then(function (b) {
            el('cpms-sms-balance').textContent = b
                ? ('اعتبار پنل: ' + balanceDigits(b.balance) + ' ' + esc(String(b.currency || '')))
                : '— (پشتیبانی نمی‌شود)';
        }).catch(function () { });
    }

    // ===== Actions =====
    el('cpms-sms-test-conn').onclick = function () {
        var body = {
            provider: el('cpms-sms-provider').value,
            auth_method: el('cpms-sms-auth-method').value,
            credentials: collectCreds()
        };
        result('cpms-sms-test-conn-result', 'در حال تست…');
        api('POST', 'test-connection', body).then(function (r) {
            result('cpms-sms-test-conn-result', r.message, r.ok);
            loadStatus();
        }).catch(function (err) { result('cpms-sms-test-conn-result', 'خطا: ' + err.message, false); loadStatus(); });
    };

    el('cpms-sms-test-send').onclick = function () {
        var body = { mobile: el('cpms-sms-test-mobile').value, message: el('cpms-sms-test-message').value };
        result('cpms-sms-test-send-result', 'در حال ارسال…');
        api('POST', 'test-send', body).then(function (r) {
            result('cpms-sms-test-send-result', r.message + ' (' + r.status + (r.provider_msg_id ? ' — ref: ' + r.provider_msg_id : '') + ')', r.status === 'SENT');
            loadLogs();
        }).catch(function (err) { result('cpms-sms-test-send-result', 'خطا: ' + err.message, false); });
    };

    el('cpms-sms-logs-refresh').onclick = loadLogs;

    // فیلتر وضعیت: هر تغییر به صفحهٔ ۱ برمی‌گردد.
    var logsStatus = el('cpms-sms-logs-status');
    if (logsStatus) {
        logsStatus.onchange = function () {
            CFG.logs_status = logsStatus.value || '';
            CFG.logs_page = 1;
            loadLogs();
        };
    }
    var logsPrev = el('cpms-sms-logs-prev');
    if (logsPrev) {
        logsPrev.onclick = function () {
            var p = parseInt(CFG.logs_page, 10) || 1;
            if (p <= 1) { return; }
            CFG.logs_page = p - 1;
            loadLogs();
        };
    }
    var logsNext = el('cpms-sms-logs-next');
    if (logsNext) {
        logsNext.onclick = function () {
            var p = parseInt(CFG.logs_page, 10) || 1;
            CFG.logs_page = p + 1;
            loadLogs();
        };
    }

    el('cpms-sms-save').onclick = function () {
        var body = {
            provider: el('cpms-sms-provider').value,
            auth_method: el('cpms-sms-auth-method').value,
            credentials: collectCreds(),
            sender: el('cpms-sms-sender').value,
            advanced: {
                timeout_sec: 5,
                retry_count: 3
            },
            generic: {
                endpoint: el('cpms-sms-generic-endpoint').value,
                request_json: el('cpms-sms-generic-request').value,
                response: {
                    success_field: el('cpms-sms-r-success').value,
                    success_values: el('cpms-sms-r-values').value.split(',').map(function (s) { return s.trim(); }).filter(Boolean),
                    id_field: el('cpms-sms-r-id').value,
                    error_field: el('cpms-sms-r-error').value
                }
            }
        };
        // Templateهای ذخیره‌شده
        document.querySelectorAll('[data-event]').forEach(function (input) {
            body['template_' + input.getAttribute('data-event')] = input.value;
        });
        // Busy-lock (double-submit window): the save button stays disabled until
        // the whole save chain settles, then re-enables. No body/message change.
        var saveBtn = el('cpms-sms-save');
        saveBtn.disabled = true;
        result('cpms-sms-save-result', 'در حال ذخیره…');
        var chain = api('POST', 'settings', body);
        document.querySelectorAll('[data-event]').forEach(function (input) {
            var eventId = input.getAttribute('data-event');
            var value = (input.value || '').trim();
            chain = chain.then(function () {
                var active = document.querySelector('[data-enabled="' + eventId + '"]');
                var local = document.querySelector('[data-local="' + eventId + '"]');
                return api('POST', 'templates', { event: eventId, template_id: value, enabled: active.checked, local_text: local.value });
            });
        });
        chain = chain.then(function () { return api('POST', 'sending-window', { start: el('cpms-window-start').value, end: el('cpms-window-end').value }); });
        var chainDone = chain.then(function () {
            result('cpms-sms-save-result', '✓ ذخیره شد.', true);
            return loadStatus().then(loadTemplates);
        }).catch(function (err) { result('cpms-sms-save-result', 'خطا: ' + err.message, false); loadStatus(); });
        var releaseSave = function () { saveBtn.disabled = false; };
        chainDone.then(releaseSave, releaseSave);
    };

    el('cpms-patient-send').onclick = function () {
        api('POST', 'send-to-patient', { patient_id: Number(el('cpms-patient-id').value), message: el('cpms-patient-message').value })
            .then(function () { result('cpms-patient-result', 'پیام ارسال شد.', true); })
            .catch(function (err) { result('cpms-patient-result', err.message, false); });
    };

    function collectCreds() {
        var out = {};
        var clear = el('cpms-sms-clear-creds');
        document.querySelectorAll('[data-field]').forEach(function (input) {
            var v = (input.value || '').trim();
            out[input.getAttribute('data-field')] = v !== '' ? v : (clear && clear.checked ? '__CLEAR__' : '');
        });
        return out;
    }

    // ===== Init =====
    Promise.all([loadProviders(), loadStatus(), loadTemplates()])
        .then(function () { loadLogs(); loadBalance(); })
        // خطای درون‌صفحه‌ای (نه alert مرورگر) در ناحیهٔ وضعیتِ همین صفحه.
        .catch(function (err) { el('cpms-sms-state').textContent = 'خطا در بارگذاری تنظیمات پیامک: ' + err.message; });
})();
</script>
        <?php
    }
}
