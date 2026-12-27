<?php
/**
 * Iran V1 — doctor consultation fee + draft treatment charges (Staff Portal).
 *
 * Doctor-owned module. Default fee, per-visit override and additional service
 * charges remain three distinct values. Settled invoices/payments are shown
 * read-only; draft charges can be corrected or removed before settlement.
 * All amounts are integer Rial (IRR) with an explicit «ریال» label.
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( empty( $cpms_staff_embed ) ) {
    ?><!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>تعرفه و خدمات ویزیت</title></head><body><p>این صفحه فقط از طریق پورتال کارکنان در دسترس است.</p></body></html>
    <?php
    return;
}

use ClinicCore\Bootstrap\App;

$cpms_pricing_user_id = (int) get_current_user_id();
$cpms_pricing_clinics = array();
// 067 — واحدِ نمایشِ مبلغِ هر مطب («ui.currency»): مبلغِ ذخیره‌شده و payload
// ریال می‌ماند؛ فقط نمایش و ورودیِ فرم همان مطب تبدیل می‌شود (۱ تومان = ۱۰ ریال).
$cpms_pricing_money_units = array();
foreach ( App::membership_service()->active_memberships_for_user( $cpms_pricing_user_id ) as $cpms_membership ) {
    $cpms_cid = (int) ( $cpms_membership['clinic_id'] ?? 0 );
    if ( $cpms_cid > 0 ) {
        $cpms_pricing_clinics[] = array(
            'id'   => $cpms_cid,
            'name' => (string) ( $cpms_membership['clinic_name'] ?? ( 'مطب ' . $cpms_cid ) ),
        );
        $cpms_pricing_unit_raw  = '';
        try {
            $cpms_pricing_unit_raw = (string) App::settingsFactory()->forClinic( $cpms_cid )->get( 'ui.currency' );
        } catch ( \Throwable ) {
            $cpms_pricing_unit_raw = '';
        }
        $cpms_pricing_money_units[ (string) $cpms_cid ] = 'toman' === $cpms_pricing_unit_raw ? 'toman' : 'rial';
    }
}
$cpms_pricing_config      = array(
    'rest_root'   => esc_url_raw( untrailingslashit( rest_url( 'clinic/v1' ) ) ),
    'nonce'       => (string) wp_create_nonce( 'wp_rest' ),
    'clinics'     => $cpms_pricing_clinics,
    'money_units' => $cpms_pricing_money_units,
);
$cpms_pricing_config_json = wp_json_encode( $cpms_pricing_config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE );
if ( ! is_string( $cpms_pricing_config_json ) ) {
    $cpms_pricing_config_json = '{}';
}
?>
<style>
.cpms-pricing { --cpms-primary: #0f5c56; --cpms-border: #e1e8ee; --cpms-muted: #5c6b76; --cpms-error: #a12828; max-width: 1120px; display: grid; gap: 12px; }
.cpms-pricing * { box-sizing: border-box; }
.cpms-pricing__panel { min-width: 0; padding: 14px; border: 1px solid var(--cpms-border); border-radius: 10px; background: #fff; }
.cpms-pricing__heading { margin: 0 0 8px; font-size: 1.12rem; }
.cpms-pricing__hint { margin: 0 0 10px; color: var(--cpms-muted); font-size: .88rem; }
.cpms-pricing__status { min-height: 1.5em; margin: 0; overflow-wrap: anywhere; }
.cpms-pricing__status[data-kind="error"] { color: var(--cpms-error); }
.cpms-pricing__fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 8px; align-items: end; }
.cpms-pricing__field { display: grid; gap: 4px; min-width: 0; color: var(--cpms-muted); font-size: .86rem; }
.cpms-pricing__input, .cpms-pricing__select { width: 100%; min-height: 42px; padding: 8px 10px; border: 1px solid var(--cpms-border); border-radius: 8px; background: #fff; color: inherit; font: inherit; }
.cpms-pricing__input:focus-visible, .cpms-pricing__select:focus-visible, .cpms-pricing__btn:focus-visible { outline: 3px solid var(--cpms-primary); outline-offset: 2px; }
.cpms-pricing__actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.cpms-pricing__btn { min-height: 40px; padding: 6px 14px; border: 1px solid var(--cpms-border); border-radius: 8px; background: #fff; color: inherit; font: inherit; cursor: pointer; }
.cpms-pricing__btn--primary { background: var(--cpms-primary); border-color: var(--cpms-primary); color: #fff; }
.cpms-pricing__btn[disabled] { opacity: .6; cursor: default; }
.cpms-pricing__grid { display: grid; grid-template-columns: minmax(220px, 30%) minmax(0, 1fr); gap: 12px; align-items: start; }
.cpms-pricing__visits { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; max-height: 340px; overflow-y: auto; }
.cpms-pricing__visit { width: 100%; min-height: 44px; padding: 8px 10px; border: 1px solid var(--cpms-border); border-radius: 8px; background: #fff; color: inherit; font: inherit; text-align: right; cursor: pointer; }
.cpms-pricing__visit[aria-current="true"] { border-color: var(--cpms-primary); background: #f0f8f7; }
.cpms-pricing__stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 8px; margin: 10px 0; }
.cpms-pricing__stat { padding: 10px; border: 1px solid var(--cpms-border); border-radius: 8px; background: #f8fafc; display: grid; gap: 3px; }
.cpms-pricing__stat span { color: var(--cpms-muted); font-size: .82rem; }
.cpms-pricing__stat strong { font-size: 1.02rem; overflow-wrap: anywhere; }
.cpms-pricing__table-wrap { width: 100%; overflow-x: auto; }
.cpms-pricing__table { width: 100%; border-collapse: collapse; }
.cpms-pricing__table th, .cpms-pricing__table td { padding: 8px 6px; border-bottom: 1px solid var(--cpms-border); text-align: right; vertical-align: top; overflow-wrap: anywhere; }
.cpms-pricing__table th { color: var(--cpms-muted); font-size: .82rem; white-space: nowrap; }
.cpms-pricing__muted { color: var(--cpms-muted); }
.cpms-pricing__form { display: grid; gap: 8px; margin-top: 12px; padding-top: 12px; border-top: 1px solid var(--cpms-border); }
@media (max-width: 760px) {
    .cpms-pricing { padding: 4px; }
    .cpms-pricing__panel { padding: 10px; }
    .cpms-pricing__grid { grid-template-columns: minmax(0, 1fr); }
    .cpms-pricing__visits { max-height: 200px; }
    .cpms-pricing__table thead { display: none; }
    .cpms-pricing__table, .cpms-pricing__table tbody, .cpms-pricing__table tr, .cpms-pricing__table td { display: block; width: 100%; }
    .cpms-pricing__table tr { padding: 8px 0; border-bottom: 1px solid var(--cpms-border); }
    .cpms-pricing__table td { display: grid; grid-template-columns: minmax(95px, 34%) minmax(0, 1fr); gap: 8px; padding: 3px 0; border: 0; }
    .cpms-pricing__table td::before { content: attr(data-label); color: var(--cpms-muted); font-size: .82rem; }
    .cpms-pricing__actions .cpms-pricing__btn { flex: 1 1 auto; }
}
@media (max-width: 390px) {
    .cpms-pricing__input, .cpms-pricing__select, .cpms-pricing__btn { min-height: 44px; }
    .cpms-pricing__fields { grid-template-columns: minmax(0, 1fr); }
}
@media (max-width: 340px) {
    .cpms-pricing__panel { padding: 8px; }
    .cpms-pricing__table td { grid-template-columns: minmax(0, 1fr); }
}
</style>
<main class="cpms-pricing" data-role="pricing-root" aria-labelledby="cpms-pricing-title">
    <section class="cpms-pricing__panel" aria-label="تعرفه پیشفرض ویزیت">
        <h2 class="cpms-pricing__heading" id="cpms-pricing-title">تعرفه پیشفرض ویزیت پزشک</h2>
        <p class="cpms-pricing__hint">مبالغ به <strong data-cpms-money-unit>ریال</strong> وارد میشوند. تعرفه فقط برای ویزیتهای جدید همان پزشک، مطب و موقعیت اعمال میشود؛ فاکتورهای پرداختشده تغییر نمیکنند.</p>
        <div class="cpms-pricing__fields">
            <label class="cpms-pricing__field">مطب
                <select class="cpms-pricing__select" data-role="pricing-clinic" aria-label="انتخاب مطب"></select>
            </label>
            <label class="cpms-pricing__field" data-role="pricing-clinician-field" hidden>پزشک
                <select class="cpms-pricing__select" data-role="pricing-clinician" aria-label="انتخاب پزشک"></select>
            </label>
            <label class="cpms-pricing__field">تعرفه پیشفرض (<span data-cpms-money-unit>ریال</span>)
                <input class="cpms-pricing__input" type="number" min="0" step="any" inputmode="decimal" data-role="pricing-default-amount" data-cpms-money-aria="تعرفه پیشفرض به" aria-label="تعرفه پیشفرض به ریال">
            </label>
            <label class="cpms-pricing__field">موقعیت عملیاتی
                <select class="cpms-pricing__select" data-role="pricing-default-location" aria-label="موقعیت عملیاتی تعرفه">
                    <option value="0">همهٔ موقعیت‌ها (سراسری مطب)</option>
                </select>
            </label>
            <div class="cpms-pricing__field"><button type="button" class="cpms-pricing__btn cpms-pricing__btn--primary" data-role="pricing-save-default">ذخیره تعرفه</button></div>
        </div>
        <p class="cpms-pricing__hint" data-role="pricing-context-label" style="margin-top:10px">در حال دریافت تعرفه…</p>
    </section>
    <p class="cpms-pricing__panel cpms-pricing__status" data-role="pricing-status" role="status" aria-live="polite">در حال بارگذاری…</p>
    <div class="cpms-pricing__grid">
        <section class="cpms-pricing__panel" aria-label="ویزیتهای امروز پزشک">
            <h3 class="cpms-pricing__heading">ویزیتهای امروز</h3>
            <ul class="cpms-pricing__visits" data-role="pricing-visits"></ul>
        </section>
        <section class="cpms-pricing__panel" aria-label="صورتحساب ویزیت" data-role="pricing-billing" hidden>
            <h3 class="cpms-pricing__heading" data-role="pricing-visit-title">ویزیت انتخاب نشده است</h3>
            <div class="cpms-pricing__stats" data-role="pricing-stats"></div>
            <h4 class="cpms-pricing__heading">خدمات و درمانهای اضافی</h4>
            <div class="cpms-pricing__table-wrap">
                <table class="cpms-pricing__table">
                    <thead><tr><th>شرح خدمت</th><th>مبلغ واحد (<span data-cpms-money-unit>ریال</span>)</th><th>تعداد</th><th>جمع (<span data-cpms-money-unit>ریال</span>)</th><th>توضیح</th><th>اقدام</th></tr></thead>
                    <tbody data-role="pricing-charges"></tbody>
                </table>
            </div>
            <form class="cpms-pricing__form" data-role="pricing-charge-form">
                <div class="cpms-pricing__fields">
                    <label class="cpms-pricing__field">شرح خدمت
                        <input class="cpms-pricing__input" type="text" maxlength="255" required data-role="pricing-charge-description" aria-label="شرح خدمت">
                    </label>
                    <label class="cpms-pricing__field">مبلغ واحد (<span data-cpms-money-unit>ریال</span>)
                        <input class="cpms-pricing__input" type="number" min="1" step="any" required data-role="pricing-charge-amount" data-cpms-money-aria="مبلغ خدمت به" aria-label="مبلغ خدمت به ریال">
                    </label>
                    <label class="cpms-pricing__field">تعداد
                        <input class="cpms-pricing__input" type="number" min="0.01" max="100" step="0.01" value="1" data-role="pricing-charge-quantity" aria-label="تعداد خدمت">
                    </label>
                    <label class="cpms-pricing__field">توضیح (اختیاری)
                        <input class="cpms-pricing__input" type="text" maxlength="500" data-role="pricing-charge-note" aria-label="توضیح خدمت">
                    </label>
                </div>
                <div class="cpms-pricing__actions">
                    <button type="submit" class="cpms-pricing__btn cpms-pricing__btn--primary" data-role="pricing-charge-add">افزودن خدمت</button>
                </div>
            </form>
            <form class="cpms-pricing__form" data-role="pricing-override-form">
                <div class="cpms-pricing__fields">
                    <label class="cpms-pricing__field">تعرفه این ویزیت (<span data-cpms-money-unit>ریال</span>) — جایگزین پیشفرض
                        <input class="cpms-pricing__input" type="number" min="0" step="any" required data-role="pricing-override-amount" data-cpms-money-aria="تعرفه اختصاصی ویزیت به" aria-label="تعرفه اختصاصی ویزیت به ریال">
                    </label>
                    <div class="cpms-pricing__field"><button type="submit" class="cpms-pricing__btn" data-role="pricing-override-save">ثبت تعرفه ویزیت</button></div>
                </div>
            </form>
            <h4 class="cpms-pricing__heading" style="margin-top:14px">فاکتور و پرداخت</h4>
            <div class="cpms-pricing__table-wrap">
                <table class="cpms-pricing__table">
                    <thead><tr><th>شرح قلم فاکتور</th><th>تعداد</th><th>مبلغ واحد (<span data-cpms-money-unit>ریال</span>)</th><th>مبلغ (<span data-cpms-money-unit>ریال</span>)</th></tr></thead>
                    <tbody data-role="pricing-invoice-items"></tbody>
                </table>
            </div>
        </section>
    </div>
</main>
<script type="application/json" id="cpms-pricing-config"><?php echo $cpms_pricing_config_json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON encoded with HEX flags by wp_json_encode. ?></script>
<?php
// Deterministic Persian money display (whole Rial, Persian digits, «٬»).
// Printed EXPLICITLY: the staff shell's <head> prints styles only, so an
// enqueued HEAD script never reaches the page and `window.CpmsMoney` would stay
// undefined, leaving this module on its Latin fallback. Printed before the
// inline module script so the helper is defined while it initialises.
$cpms_money_handle = \ClinicCore\Frontend\StaffPortalShell::MONEY_HANDLE;
if ( function_exists( 'wp_print_scripts' ) && wp_script_is( $cpms_money_handle, 'registered' ) ) {
    wp_print_scripts( array( $cpms_money_handle ) );
}
?>
<script>
(function () {
    'use strict';
    var configNode = document.getElementById('cpms-pricing-config');
    var config;
    try { config = JSON.parse(configNode.textContent); } catch (error) { return; }
    var root = String(config.rest_root || '').replace(/\/$/, '');
    var state = { clinicId: 0, clinicianId: 0, clinicianPicked: false, visitId: 0, billing: null, busy: false };
    var statusNode = document.querySelector('[data-role="pricing-status"]');
    var clinicSelect = document.querySelector('[data-role="pricing-clinic"]');
    var visitsNode = document.querySelector('[data-role="pricing-visits"]');
    var chargesNode = document.querySelector('[data-role="pricing-charges"]');
    var itemsNode = document.querySelector('[data-role="pricing-invoice-items"]');
    var statsNode = document.querySelector('[data-role="pricing-stats"]');
    var billingNode = document.querySelector('[data-role="pricing-billing"]');
    var contextLabel = document.querySelector('[data-role="pricing-context-label"]');
    var locationSelect = document.querySelector('[data-role="pricing-default-location"]');
    var clinicianSelect = document.querySelector('[data-role="pricing-clinician"]');
    var clinicianField = document.querySelector('[data-role="pricing-clinician-field"]');
    // Shared deterministic money formatter (assets/js/cpms-money.js). Absent
    // only if the asset did not load; then the pre-existing Latin form is kept
    // so the screen still works instead of throwing.
    var money = window.CpmsMoney || null;

    function setStatus(message, kind) {
        statusNode.textContent = message || '';
        statusNode.dataset.kind = kind || '';
    }
    function node(tag, className, text) {
        var el = document.createElement(tag);
        if (className) el.className = className;
        if (text !== undefined && text !== null) el.textContent = String(text);
        return el;
    }
    // 067 — واحدِ نمایشِ مبلغِ همان مطبِ انتخاب‌شده: payload ریال می‌ماند؛ فقط
    // نمایش و ورودیِ فرم تبدیل می‌شود (۱ تومان = ۱۰ ریال). thead/برچسب‌هایِ
    // data-label واحد را از MONEY_LABEL می‌گیرند تا متنِ سلول بی‌واحد نماند.
    var MONEY_UNITS = (config && config.money_units) || {};
    function moneyUnit() {
        return MONEY_UNITS[String(state.clinicId)] === 'toman' ? 'toman' : 'rial';
    }
    function moneyLabel() {
        return moneyUnit() === 'toman' ? 'تومان' : 'ریال';
    }
    // ریالِ ذخیره‌شده → مقدارِ نمایش (تومان: تقسیم بر ۱۰، حداکثر یک رقمِ اعشار)
    function dispVal(value) {
        var v = Math.round(Number(value || 0));
        return moneyUnit() === 'toman' ? v / 10 : v;
    }
    // مقدارِ نمایش (ورودی فرم) → ریالِ ذخیره‌شده (عدد صحیح)
    function toRial(value) {
        var n = Number(value || 0);
        return moneyUnit() === 'toman' ? Math.round(n * 10) : Math.round(n);
    }
    // ورودیِ واحدِ نمایش → عددِ ریالِ ذخیره‌شده؛ خطای اعشارِ بیش از یک رقم
    function checkDispMoney(value) {
        var n = Number(value);
        if (!isFinite(n) || n < 0) { return 'مبلغ باید عدد غیرمنفی (' + moneyLabel() + ') باشد.'; }
        if (moneyUnit() === 'toman' && Math.round(n * 10) !== n * 10) { return 'مبلغ در حالت تومان حداکثر یک رقم اعشار می‌پذیرد.'; }
        if (moneyUnit() !== 'toman' && Math.floor(n) !== n) { return 'مبلغ باید عدد صحیح (' + moneyLabel() + ') باشد.'; }
        return null;
    }
    // نمایشِ مبلغِ payload با واحدِ همین مطب (جایگزینِ rial() در همهٔ نمایش‌ها)
    function dispMoney(value) {
        var v = dispVal(value);
        var cur = moneyUnit() === 'toman' ? 'تومان' : 'IRR';
        if (money) return money.format(v, cur);
        return String(v === null || v === undefined ? '—' : v) + ' ' + moneyLabel();
    }
    // برچسبِ واحدِ متن‌های ثابت صفحه + aria-label ورودی‌ها را هم‌راستا می‌کند
    function refreshUnitLabels() {
        document.querySelectorAll('[data-cpms-money-unit]').forEach(function (el) { el.textContent = moneyLabel(); });
        document.querySelectorAll('[data-cpms-money-aria]').forEach(function (el) { el.setAttribute('aria-label', String(el.getAttribute('data-cpms-money-aria')) + ' ' + moneyLabel()); });
    }
    function rial(value) {
        if (money) return money.rial(value);
        return String(value === null || value === undefined ? '—' : value) + ' ریال';
    }
    // B1 clinician picker: a doctor is bound to his own clinician row, so the
    // service sends no list for him and this field stays hidden. A staff actor
    // picks the clinician he prices; the choice is sent as `clinician_id` on
    // the read routes and on the default-fee write, and the service re-checks
    // it against the (clinician, Location) assignment on each call.
    function renderClinicians(list, selectedId) {
        var rows = Array.isArray(list) ? list : [];
        var keep = String(selectedId || state.clinicianId || '');
        clinicianField.hidden = rows.length === 0;
        while (clinicianSelect.options.length) clinicianSelect.remove(0);
        rows.forEach(function (row) {
            var option = node('option', '', row.name || ('پزشک ' + row.id));
            option.value = String(row.id);
            clinicianSelect.appendChild(option);
        });
        if (!rows.length) { state.clinicianId = 0; return; }
        clinicianSelect.value = keep;
        if (!clinicianSelect.value) clinicianSelect.value = String(rows[0].id);
        state.clinicianId = Number(clinicianSelect.value) || 0;
    }
    function pricingPath(path) {
        if (!state.clinicianId) return path;
        return path + (path.indexOf('?') === -1 ? '?' : '&') + 'clinician_id=' + encodeURIComponent(String(state.clinicianId));
    }
    // The Location target the screen is about to save to (0 = clinic-wide).
    function selectedLocationId() {
        return Number(locationSelect.value || 0) || 0;
    }
    // B3 — the context is read for that same target, so the fee shown is the
    // fee of the Location that will be written, not the clinic-wide one by default.
    // Pack B — target 0 is the clinic-wide policy target, not a row id: the route
    // rejects `location_id=0` on the read, and an omitted parameter already means
    // clinic-wide, so the query carries the field only for a positive target.
    function contextPath(locationId) {
        var path = pricingPath('/staff/portal/pricing/context');
        if (!Number(locationId)) return path;
        return path + (path.indexOf('?') === -1 ? '?' : '&') + 'location_id=' + encodeURIComponent(String(locationId));
    }
    // Truthful label: a positive target with no own fee row shows the
    // clinic-wide number, and the label says exactly that.
    function contextLabelText(data) {
        var head = 'پزشک: ' + (data.clinician_name || '') + ' — ';
        var fee;
        if (data.default_fee === null || data.default_fee === undefined) {
            fee = 'تعرفه پیشفرض فعلی: تنظیم نشده';
        } else if (!Number(data.location_id)) {
            fee = 'تعرفه پیشفرض فعلی (کلی مطب): ' + dispMoney(data.default_fee);
        } else if (data.default_fee_is_location_own) {
            fee = 'تعرفهٔ این محل: ' + dispMoney(data.default_fee);
        } else {
            fee = 'تعرفهٔ کلی مطب؛ برای این محل تعرفهٔ جدا ثبت نشده است: ' + dispMoney(data.default_fee);
        }
        return head + fee + ' — سیاست: ' + (data.fee_policy || 'تعرفه هر ویزیت هنگام پذیرش ثبت میشود');
    }
    // Location picker: option 0 is the clinic-wide fee target (a policy target,
    // not a Location); the rest come from the permitted Locations the service
    // resolved for this actor. The submitted field is unchanged (location_id).
    function renderLocations(locations) {
        var list = Array.isArray(locations) ? locations : [];
        var keep = String(locationSelect.value || '0');
        while (locationSelect.options.length > 1) locationSelect.remove(1);
        list.forEach(function (location) {
            var option = node('option', '', location.name || ('موقعیت ' + location.id));
            option.value = String(location.id);
            locationSelect.appendChild(option);
        });
        locationSelect.value = keep;
        if (String(locationSelect.value) !== keep) locationSelect.value = '0';
    }
    function headers() {
        var value = { 'X-WP-Nonce': String(config.nonce || ''), 'Accept': 'application/json' };
        if (state.clinicId) value['X-CPMS-Clinic-Id'] = String(state.clinicId);
        return value;
    }
    function restUrl(path) {
        var base = String(config.rest_root || '');
        var q = path.indexOf('?');
        var restPath = q === -1 ? path : path.slice(0, q);
        var query = q === -1 ? '' : path.slice(q + 1);
        if (base.indexOf('rest_route=') === -1) {
            return base.replace(/\/$/, '') + restPath + (query ? '?' + query : '');
        }
        var url = new URL(base);
        var route = url.searchParams.get('rest_route') || '/clinic/v1';
        url.searchParams.set('rest_route', route.replace(/\/$/, '') + restPath);
        if (query) {
            query.split('&').forEach(function (pair) {
                if (!pair) return;
                var idx = pair.indexOf('=');
                var key = idx === -1 ? pair : pair.slice(0, idx);
                var value = idx === -1 ? '' : pair.slice(idx + 1);
                url.searchParams.set(key, decodeURIComponent(value));
            });
        }
        return url.toString();
    }
    function request(path, method, body) {
        var options = { method: method || 'GET', headers: headers(), credentials: 'same-origin', cache: 'no-store' };
        if (body !== undefined) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(body);
        }
        return fetch(restUrl(path), options).then(function (response) {
            return response.json().then(function (payload) {
                if (!response.ok || !payload || !payload.data) {
                    var error = new Error((payload && payload.message) || 'خطای ارتباط');
                    error.status = response.status;
                    throw error;
                }
                return payload.data;
            });
        });
    }
    function renderClinics() {
        var clinics = Array.isArray(config.clinics) ? config.clinics : [];
        clinics.forEach(function (clinic) {
            var option = node('option', '', clinic.name || ('مطب ' + clinic.id));
            option.value = String(clinic.id);
            clinicSelect.appendChild(option);
        });
        if (clinics.length) { state.clinicId = Number(clinics[0].id) || 0; clinicSelect.value = String(state.clinicId); }
        clinicSelect.hidden = clinics.length < 2;
    }
    function loadContext() {
        var askedLocation = selectedLocationId();
        return request(contextPath(askedLocation)).then(function (data) {
            state.clinicId = Number(data.clinic_id) || state.clinicId;
            clinicSelect.value = String(state.clinicId);
            renderLocations(data.locations);
            renderClinicians(data.clinicians, data.clinician_id);
            if (Array.isArray(data.clinicians) && data.clinician_id === null && state.clinicianId && !state.clinicianPicked) {
                // First load for a staff actor with several eligible clinicians:
                // the picker is filled now, so read the context once more with
                // the chosen one to show its default fee.
                state.clinicianPicked = true;
                return loadContext();
            }
            if (selectedLocationId() !== askedLocation) {
                // The picker dropped a target it no longer offers, so the number
                // that just arrived belongs to a Location the screen is not on.
                // Read once more for the target that is really selected; the
                // second pass compares equal and stops.
                return loadContext();
            }
            contextLabel.textContent = contextLabelText(data);
            document.querySelector('[data-role="pricing-default-amount"]').value = data.default_fee === null ? '' : String(dispVal(data.default_fee));
            if (!data.can_edit) setStatus('دسترسی ویرایش تعرفه برای این حساب فعال نیست.', 'error');
        });
    }
    function loadVisits() {
        return request(pricingPath('/staff/portal/pricing/visits')).then(function (data) {
            visitsNode.textContent = '';
            var visits = Array.isArray(data.visits) ? data.visits : [];
            if (!visits.length) { visitsNode.appendChild(node('li', 'cpms-pricing__hint', 'ویزیتی برای امروز ثبت نشده است.')); return; }
            visits.forEach(function (visit) {
                var li = document.createElement('li');
                var visitLabel = visit.clinician_name
                    ? visit.clinician_name + ' — ' + visit.patient_name + ' — ویزیت ' + visit.visit_id
                    : visit.patient_name + ' — ویزیت ' + visit.visit_id;
                var button = node('button', 'cpms-pricing__visit', visitLabel);
                button.type = 'button';
                if (Number(visit.visit_id) === state.visitId) button.setAttribute('aria-current', 'true');
                button.addEventListener('click', function () { state.visitId = Number(visit.visit_id); loadBilling().then(loadVisits); });
                li.appendChild(button);
                visitsNode.appendChild(li);
            });
        });
    }
    function stat(label, value) {
        var box = node('div', 'cpms-pricing__stat');
        box.appendChild(node('span', '', label));
        box.appendChild(node('strong', '', value));
        statsNode.appendChild(box);
    }
    function feeSourceLabel(source) {
        if (source === 'visit_override') return 'تعرفه اختصاصی پزشک';
        if (source === 'checkin_snapshot') return 'تعرفه ثبتشده هنگام پذیرش';
        if (source === 'snapshot_failed') return 'ثبت تعرفه هنگام پذیرش ناموفق بود؛ تعیین دستی لازم است';
        if (source === 'doctor_default') return 'پیشفرض پزشک';
        return 'تنظیم نشده';
    }
    function cell(text, label) {
        var td = node('td', '', text);
        if (label) td.dataset.label = label;
        return td;
    }
    function renderBilling(data) {
        state.billing = data;
        billingNode.hidden = false;
        document.querySelector('[data-role="pricing-visit-title"]').textContent = 'صورتحساب ویزیت ' + data.visit_id + ' — ' + (data.patient_name || '');
        statsNode.textContent = '';
        stat('تعرفه پیشفرض پزشک', data.default_fee === null ? 'تنظیم نشده' : dispMoney(data.default_fee));
        stat('تعرفه ثبتشده هنگام پذیرش', data.snapshot_fee === null && typeof data.override_fee === 'number' ? 'مبلغ فعلی ویزیت: ' + dispMoney(data.override_fee) : (data.snapshot_fee === null ? 'ثبت نشده' : dispMoney(data.snapshot_fee)));
        stat('تعرفه اختصاصی این ویزیت', data.override_fee === null ? 'بدون تغییر' : dispMoney(data.override_fee));
        stat('تعرفه اعمالشده ویزیت', dispMoney(data.effective_fee === null ? 0 : data.effective_fee));
        stat('جمع خدمات اضافی', dispMoney(data.charges_total));
        stat('جمع کل', dispMoney(data.expected_total));
        stat('مبلغ پرداختشده', dispMoney(data.paid_amount));
        stat('مانده بدهی', dispMoney(data.remaining_balance));
        stat('وضعیت پرداخت', data.payment_status_label);
        stat('منبع تعرفه', feeSourceLabel(data.fee_source));
        stat('سیاست تعرفه', data.fee_policy || 'تغییر تعرفه پیشفرض، ویزیتهای ثبتشده را تغییر نمیدهد');

        chargesNode.textContent = '';
        var charges = Array.isArray(data.charges) ? data.charges : [];
        if (!charges.length) {
            var emptyRow = document.createElement('tr');
            var emptyCell = cell('خدمت اضافی ثبت نشده است.', 'خدمات');
            emptyCell.colSpan = 6;
            emptyRow.appendChild(emptyCell);
            chargesNode.appendChild(emptyRow);
        }
        charges.forEach(function (charge) {
            var row = document.createElement('tr');
            row.appendChild(cell(charge.description, 'شرح'));
            row.appendChild(cell(dispMoney(charge.unit_amount), 'مبلغ واحد'));
            row.appendChild(cell(String(charge.quantity), 'تعداد'));
            row.appendChild(cell(dispMoney(charge.line_total), 'جمع'));
            row.appendChild(cell(charge.note || '—', 'توضیح'));
            var actionCell = document.createElement('td');
            actionCell.dataset.label = 'اقدام';
            if (charge.editable) {
                var edit = node('button', 'cpms-pricing__btn', 'اصلاح');
                edit.type = 'button';
                edit.addEventListener('click', function () { editCharge(charge); });
                var remove = node('button', 'cpms-pricing__btn', 'حذف');
                remove.type = 'button';
                remove.addEventListener('click', function () {
                    removeCharge(charge);
                });
                actionCell.appendChild(edit); actionCell.appendChild(remove);
            } else {
                actionCell.appendChild(node('span', 'cpms-pricing__muted', 'قطعی'));
            }
            row.appendChild(actionCell);
            chargesNode.appendChild(row);
        });

        itemsNode.textContent = '';
        var invoice = data.invoice;
        var items = invoice && Array.isArray(invoice.items) ? invoice.items : [];
        if (!items.length) {
            var emptyInvoiceRow = document.createElement('tr');
            var emptyInvoiceCell = cell('فاکتوری صادر نشده است؛ اقلام بالا پس از صدور فاکتور نمایش داده میشوند.', 'فاکتور');
            emptyInvoiceCell.colSpan = 4;
            emptyInvoiceRow.appendChild(emptyInvoiceCell);
            itemsNode.appendChild(emptyInvoiceRow);
        }
        items.forEach(function (item) {
            var row = document.createElement('tr');
            row.appendChild(cell(item.description, 'شرح'));
            row.appendChild(cell(String(item.quantity), 'تعداد'));
            row.appendChild(cell(dispMoney(item.unit_price), 'مبلغ واحد'));
            row.appendChild(cell(dispMoney(item.amount), 'مبلغ'));
            itemsNode.appendChild(row);
        });

        var editable = !!data.can_edit_pricing;
        ['pricing-charge-add', 'pricing-override-save'].forEach(function (role) {
            var button = document.querySelector('[data-role="' + role + '"]');
            if (button) button.disabled = !editable;
        });
        document.querySelector('[data-role="pricing-override-amount"]').value = data.override_fee === null ? '' : String(data.override_fee);
        if (!editable) setStatus('این ویزیت تسویه یا فاکتور شده است؛ اقلام فقط خواندنی هستند.', '');
        else setStatus('', '');
    }
    function removeCharge(charge) {
        if (!window.CpmsDialog || typeof window.CpmsDialog.confirm !== 'function') {
            setStatus('پنجره تأیید در دسترس نیست؛ دوباره تلاش کنید.', 'error');
            return;
        }
        var visitId = state.visitId;
        return window.CpmsDialog.confirm('این خدمت حذف شود؟', { confirmLabel: 'حذف خدمت' }).then(function (confirmed) {
            if (confirmed !== true || state.visitId !== visitId) return;
            mutate('/staff/portal/pricing/visits/' + visitId + '/charges/' + charge.id, 'DELETE', null, 'خدمت حذف شد.');
        });
    }
    function editCharge(charge) {
        if (!window.CpmsDialog || typeof window.CpmsDialog.prompt !== 'function') {
            setStatus('پنجره ویرایش در دسترس نیست؛ دوباره تلاش کنید.', 'error');
            return;
        }
        var visitId = state.visitId;
        var description;
        var amount;
        return window.CpmsDialog.prompt('شرح خدمت', {
            value: charge.description,
            required: true,
            requiredMessage: 'شرح خدمت الزامی است.'
        }).then(function (value) {
            if (value === null || state.visitId !== visitId) return null;
            description = value;
            return window.CpmsDialog.prompt('مبلغ واحد (' + moneyLabel() + ')', {
                value: String(dispVal(charge.unit_amount)),
                required: true,
                requiredMessage: 'مبلغ واحد الزامی است.'
            });
        }).then(function (value) {
            if (value === null || state.visitId !== visitId) return null;
            amount = value;
            return window.CpmsDialog.prompt('تعداد', {
                value: String(charge.quantity),
                required: true,
                requiredMessage: 'تعداد الزامی است.'
            });
        }).then(function (quantity) {
            if (quantity === null || state.visitId !== visitId) return;
            var amountError = checkDispMoney(amount);
            if (amountError) { setStatus(amountError, 'error'); return; }
            mutate('/staff/portal/pricing/visits/' + visitId + '/charges/' + charge.id, 'PUT', {
                description: description, amount: toRial(Number(amount)), quantity: Number(quantity), note: charge.note || ''
            }, 'خدمت به‌روز شد.');
        });
    }
    function loadBilling() {
        if (!state.visitId) return Promise.resolve();
        return request('/staff/portal/pricing/visits/' + state.visitId + '/billing').then(renderBilling);
    }
    function mutate(path, method, body, successMessage) {
        if (state.busy) return;
        state.busy = true;
        request(path, method, body).then(function () {
            return loadBilling().then(function () { setStatus(successMessage || 'تغییرات ذخیره شد.', ''); });
        }).catch(function (error) {
            setStatus(error.message || 'ذخیره تغییرات ناموفق بود.', 'error');
        }).then(function () { state.busy = false; });
    }
    function connect() {
        return loadContext().then(loadVisits).then(loadBilling);
    }
    clinicSelect.addEventListener('change', function () {
        state.clinicId = Number(clinicSelect.value || 0);
        state.visitId = 0; state.billing = null; billingNode.hidden = true;
        refreshUnitLabels();
        connect().catch(function (error) { setStatus(error.message || 'دریافت اطلاعات ناموفق بود.', 'error'); });
    });
    clinicianSelect.addEventListener('change', function () {
        state.clinicianId = Number(clinicianSelect.value || 0);
        state.clinicianPicked = true;
        state.visitId = 0; state.billing = null; billingNode.hidden = true;
        connect().catch(function (error) { setStatus(error.message || 'دریافت اطلاعات ناموفق بود.', 'error'); });
    });

    // B3 — a Location change re-reads the context for the newly selected
    // target, so the number on screen and its label describe the target the
    // save button will write (0 = clinic-wide).
    locationSelect.addEventListener('change', function () {
        loadContext().catch(function (error) { setStatus(error.message || 'دریافت اطلاعات ناموفق بود.', 'error'); });
    });
    document.querySelector('[data-role="pricing-save-default"]').addEventListener('click', function () {
        var amount = Number(document.querySelector('[data-role="pricing-default-amount"]').value);
        var locationId = Number(document.querySelector('[data-role="pricing-default-location"]').value || 0);
        var defaultFeeError = checkDispMoney(amount);
        if (defaultFeeError) { setStatus(defaultFeeError, 'error'); return; }
        var payload = { amount: toRial(amount), location_id: locationId };
        if (state.clinicianId) payload.clinician_id = state.clinicianId;
        request('/staff/portal/pricing/default-fee', 'POST', payload)
            .then(function () { return connect().then(function () { setStatus('تعرفه ذخیره شد.', ''); }); })
            .catch(function (error) { setStatus(error.message || 'ذخیره تعرفه ناموفق بود.', 'error'); });
    });
    document.querySelector('[data-role="pricing-charge-form"]').addEventListener('submit', function (event) {
        event.preventDefault();
        if (!state.visitId) { setStatus('ابتدا یک ویزیت انتخاب کنید.', 'error'); return; }
        var chargeAmount = Number(document.querySelector('[data-role="pricing-charge-amount"]').value);
        var chargeError = checkDispMoney(chargeAmount);
        if (chargeError) { setStatus(chargeError, 'error'); return; }
        mutate('/staff/portal/pricing/visits/' + state.visitId + '/charges', 'POST', {
            description: document.querySelector('[data-role="pricing-charge-description"]').value,
            amount: toRial(chargeAmount),
            quantity: Number(document.querySelector('[data-role="pricing-charge-quantity"]').value || 1),
            note: document.querySelector('[data-role="pricing-charge-note"]').value
        }, 'خدمت اضافه شد.');
        document.querySelector('[data-role="pricing-charge-form"]').reset();
    });
    document.querySelector('[data-role="pricing-override-form"]').addEventListener('submit', function (event) {
        event.preventDefault();
        if (!state.visitId) { setStatus('ابتدا یک ویزیت انتخاب کنید.', 'error'); return; }
        var overrideAmount = Number(document.querySelector('[data-role="pricing-override-amount"]').value);
        var overrideError = checkDispMoney(overrideAmount);
        if (overrideError) { setStatus(overrideError, 'error'); return; }
        mutate('/staff/portal/pricing/visits/' + state.visitId + '/consultation-fee', 'POST', {
            amount: toRial(overrideAmount)
        }, 'تعرفه ویزیت ثبت شد.');
    });
    renderClinics();
    refreshUnitLabels();
    connect().catch(function (error) { setStatus(error.message || 'دریافت اطلاعات ناموفق بود.', 'error'); });
    window.setInterval(function () {
        if (document.visibilityState !== 'visible' || !state.visitId) return;
        loadBilling().catch(function () {});
    }, 15000);
}());
</script>
</div>
