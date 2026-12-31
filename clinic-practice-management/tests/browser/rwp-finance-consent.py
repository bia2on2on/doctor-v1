#!/usr/bin/env python3
"""Real WordPress browser acceptance for the finance consent fixture.

The 1280 pass performs the mutations. The 390 pass uses fresh browser contexts
and verifies the persisted state; it does not repeat a mutation.
"""

import json
import os
import re
import sys
import time
from datetime import datetime, timedelta, timezone
from urllib.parse import parse_qs, urlparse

from playwright.sync_api import sync_playwright

BIN_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", "bin"))
if BIN_DIR not in sys.path:
    sys.path.insert(0, BIN_DIR)

from cpms_page_error_watch import attach as attach_error_watch
from cpms_page_error_watch import format_line as format_error_watch
from cpms_page_error_watch import page_path as error_page_path
from cpms_page_error_watch import url_digest

BASE = os.environ.get("BASE", "http://localhost:8080").rstrip("/")
OUT = os.environ.get("OUT", "/tmp/acc/browser-consent")
CMGR_USER = os.environ.get("FIN179_CMGR_USER", "fin179_clinic_manager")
CMGR_PASS = os.environ.get("FIN179_CMGR_PASS", "Acceptance-2026!")
BMGR_USER = os.environ.get("FIN179_BMGR_USER", "fin179_building_manager")
BMGR_PASS = os.environ.get("FIN179_BMGR_PASS", "Acceptance-2026!")
DUAL_USER = os.environ.get("FIN179_DUAL_USER", "fin179_dual_manager")
DUAL_PASS = os.environ.get("FIN179_DUAL_PASS", "Acceptance-2026!")
DOCA_USER = os.environ.get("FIN179_DOCTOR_A_USER", "fin179_doctor_a")
DOCA_PASS = os.environ.get("FIN179_DOCTOR_A_PASS", "Acceptance-2026!")
SEC_USER = os.environ.get("FIN179_SEC_USER", "fin179_secretary")
SEC_PASS = os.environ.get("FIN179_SEC_PASS", "Acceptance-2026!")
READONLY_USER = os.environ.get("FIN179_READONLY_USER", "fin179_readonly_manager")
READONLY_PASS = os.environ.get("FIN179_READONLY_PASS", "Acceptance-2026!")
CLINIC_ID = int(os.environ.get("FIN179_CLINIC_ID", "0"))
ORG_ID = int(os.environ.get("FIN179_ORG_ID", "0"))
STAFF_PORTAL_ID = int(os.environ.get("STAFF_PORTAL_ID", "0"))
FIXTURE_TODAY = os.environ.get("FIN179_TODAY", "").strip()
FIXTURE_EARLIER = os.environ.get("FIN179_EARLIER_C", "").strip()
INVOICE_IDS = {
    key: int(os.environ.get(f"FIN179_INVOICE_{key.upper()}", "0"))
    for key in ("a", "b", "c", "d")
}
VISIT_A = int(os.environ.get("FIN179_VISIT_A", "0"))
INVOICE_NUMBERS = {key: f"INV179-{key.upper()}" for key in INVOICE_IDS}

RESULTS = []
FAILURES = []
PAGE_ERRORS = []
CURRENT_WIDTH = 0
CURRENT_STEP = "setup"
EXPECTED_REFUSALS = []
ACCEPTED_REFUSALS = []


def norm(value):
    fa = "۰۱۲۳۴۵۶۷۸۹"
    ar = "٠١٢٣٤٥٦٧٨٩"
    output = []
    for char in str(value or ""):
        if char in fa:
            output.append(str(fa.index(char)))
        elif char in ar:
            output.append(str(ar.index(char)))
        elif char in " \t\r\n,٬‌‍\u200c\u200d":
            continue
        else:
            output.append(char)
    return "".join(output)


def annotation_text(value):
    """Keep workflow-command details bounded and on one annotation line."""
    text = str(value or "")
    return text.replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")[:1000]


def note(kind, message):
    print(f"::{kind}::{annotation_text(message)}", flush=True)


def check(label, condition, detail="", width=None):
    width = CURRENT_WIDTH if width is None else width
    ok = bool(condition)
    suffix = f" {detail}" if detail else ""
    print(f"[browser-consent] {'PASS' if ok else 'FAIL'} w{width} {label}{suffix}", flush=True)
    RESULTS.append({"width": width, "label": label, "status": "PASS" if ok else "FAIL", "detail": str(detail)})
    if not ok:
        FAILURES.append(f"w{width} {label}")
        note("error", f"[browser-consent] FAIL w{width} {label}{suffix}")
    return ok


def shot(page, name):
    try:
        page.screenshot(path=os.path.join(OUT, f"{name}-w{CURRENT_WIDTH}.png"), animations="disabled", timeout=60000)
    except Exception as exc:  # noqa: BLE001
        print(f"[browser-consent] screenshot {name}: {exc}", flush=True)


def overflow(page, label):
    try:
        dims = page.evaluate("() => ({scroll: document.documentElement.scrollWidth, viewport: window.innerWidth})")
        return check(label, dims["scroll"] <= dims["viewport"] + 1, f"scroll={dims['scroll']} viewport={dims['viewport']}")
    except Exception as exc:  # noqa: BLE001
        return check(label, False, str(exc))


def login(page, username, password, tag):
    try:
        page.goto(BASE + "/wp-login.php", wait_until="domcontentloaded", timeout=90000)
        page.fill("#user_login", username)
        page.fill("#user_pass", password)
        with page.expect_navigation(wait_until="domcontentloaded", timeout=90000):
            page.click("#wp-submit")
        return "wp-login.php" not in page.url and page.locator("#user_login").count() == 0, page.url
    except Exception as exc:  # noqa: BLE001
        return False, str(exc)


def watch_context(user):
    return lambda: {"width": CURRENT_WIDTH, "step": CURRENT_STEP, "user": user}


def manager_session(browser, width, height):
    manager_ctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR", reduced_motion="reduce")
    manager_page = manager_ctx.new_page()
    attach_error_watch(manager_page, PAGE_ERRORS, context=watch_context("clinic manager"))
    ok, detail = login(manager_page, CMGR_USER, CMGR_PASS, "clinic-manager")
    check(f"clinic-manager login w{width}", ok, detail)
    return manager_ctx, manager_page


def readonly_session(browser, width, height):
    readonly_ctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR", reduced_motion="reduce")
    readonly_page = readonly_ctx.new_page()
    attach_error_watch(readonly_page, PAGE_ERRORS, context=watch_context("read-only manager"))
    ok, detail = login(readonly_page, READONLY_USER, READONLY_PASS, "readonly-manager")
    check(f"read-only manager login w{width}", ok, detail)
    return readonly_ctx, readonly_page


def building_session(browser, width, height):
    building_ctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR", reduced_motion="reduce")
    building_page = building_ctx.new_page()
    attach_error_watch(building_page, PAGE_ERRORS, context=watch_context("building manager"))
    ok, detail = login(building_page, BMGR_USER, BMGR_PASS, "building-manager")
    check(f"building-manager login w{width}", ok, detail)
    return building_ctx, building_page


def dual_session(browser, width, height):
    dual_ctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR", reduced_motion="reduce")
    dual_page = dual_ctx.new_page()
    attach_error_watch(dual_page, PAGE_ERRORS, context=watch_context("dual-role manager"))
    ok, detail = login(dual_page, DUAL_USER, DUAL_PASS, "dual-manager")
    check(f"dual-role manager login w{width}", ok, detail)
    return dual_ctx, dual_page


def doctor_session(browser, width, height):
    doctor_ctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR", reduced_motion="reduce")
    doctor_page = doctor_ctx.new_page()
    attach_error_watch(doctor_page, PAGE_ERRORS, context=watch_context("doctor"))
    ok, detail = login(doctor_page, DOCA_USER, DOCA_PASS, "doctor-a")
    check(f"doctor consent login w{width}", ok, detail)
    return doctor_ctx, doctor_page


def secretary_session(browser, width, height):
    secretary_ctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR", reduced_motion="reduce")
    secretary_page = secretary_ctx.new_page()
    attach_error_watch(secretary_page, PAGE_ERRORS, context=watch_context("secretary"))
    ok, detail = login(secretary_page, SEC_USER, SEC_PASS, "secretary")
    check(f"secretary login w{width}", ok, detail)
    return secretary_ctx, secretary_page


def make_sessions(browser, width, height):
    sessions = {
        "manager": manager_session(browser, width, height),
        "readonly": readonly_session(browser, width, height),
        "building": building_session(browser, width, height),
        "dual": dual_session(browser, width, height),
        "doctor": doctor_session(browser, width, height),
        "secretary": secretary_session(browser, width, height),
    }
    return sessions


def close_sessions(sessions):
    for ctx, _page in sessions.values():
        try:
            ctx.close()
        except Exception:  # noqa: BLE001
            pass


def finance_url():
    url = BASE + "/wp-admin/admin.php?page=cpms-finance"
    if CLINIC_ID:
        url += f"&clinic_id={CLINIC_ID}"
    return url


def goto_finance(page):
    try:
        page.goto(finance_url(), wait_until="domcontentloaded", timeout=90000)
        page.wait_for_function(
            """() => window.CPMS_FIN && document.getElementById('cpms-fin-from')
                && document.getElementById('cpms-fin-to')
                && document.getElementById('cpms-fin-summary-btn')
                && document.getElementById('cpms-fin-payments-tbody')""",
            timeout=90000,
        )
        page.wait_for_function(
            """() => {
                const stats = document.querySelectorAll('#cpms-fin-stats .cpms-fin-stat');
                const body = document.getElementById('cpms-fin-payments-tbody');
                return stats.length === 5 && body && !body.innerText.includes('در حال بارگذاری');
            }""",
            timeout=90000,
        )
        today = FIXTURE_TODAY or tehran_day()
        response, data = revenue_range(page, today, today)
        if response.status != 200:
            print(f"[browser-consent] finance summary w{CURRENT_WIDTH}: status={response.status}", flush=True)
            return False
        wait_payment_rows(page, data)
        page.wait_for_function(
            """() => {
                const stats = document.querySelectorAll('#cpms-fin-stats .cpms-fin-stat');
                const body = document.getElementById('cpms-fin-payments-tbody');
                return stats.length === 5 && body && !body.innerText.includes('در حال بارگذاری');
            }""",
            timeout=90000,
        )
        return True
    except Exception as exc:  # noqa: BLE001
        print(f"[browser-consent] finance load w{CURRENT_WIDTH}: {exc}", flush=True)
        shot(page, "finance-load-failed")
        return False


def rest_request(page, method, path, body=None, extra_headers=None):
    return page.evaluate(
        """async ({method, path, body, extraHeaders, clinicId}) => {
            const cfg = window.CPMS_FIN;
            if (!cfg) return {error: 'missing CPMS_FIN', status: 0, payload: null};
            const url = cfg.rest_url.includes('?') && path.includes('?')
                ? cfg.rest_url + path.replace('?', '&') : cfg.rest_url + path;
            const headers = Object.assign({
                'X-WP-Nonce': cfg.nonce,
                'Content-Type': 'application/json'
            }, extraHeaders || {});
            if (clinicId) headers['X-CPMS-Clinic-Id'] = String(clinicId);
            const options = {method, credentials: 'same-origin', headers};
            if (body !== null) options.body = JSON.stringify(body);
            const response = await fetch(url, options);
            const payload = await response.json().catch(() => null);
            return {status: response.status, payload, url, response_url: response.url};
        }""",
        {
            "method": method,
            "path": path,
            "body": body,
            "extraHeaders": extra_headers or {},
            "clinicId": CLINIC_ID,
        },
    )


def expect_refusal(result, label, page, method, user, width):
    payload = result.get("payload") or {}
    ok = result.get("status") == 403 and payload.get("code") == "CLINIC_PERMISSION_DENIED"
    request_url = str(result.get("url") or "")
    response_url = str(result.get("response_url") or "")
    if ok:
        EXPECTED_REFUSALS.append({
            "step": CURRENT_STEP,
            "user": user,
            "width": width,
            "page": error_page_path(page.url),
            "method": method,
            "url": request_url,
            "response_url": response_url,
            "digests": list(dict.fromkeys(
                url_digest(value) for value in (request_url, response_url) if value
            )),
        })
    detail = f"status={result.get('status')} code={payload.get('code')} url={request_url}"
    return check(label, ok, detail, width=width)


def response_data(response):
    try:
        payload = response.json()
        return payload.get("data", {}) if isinstance(payload, dict) else {}
    except Exception:  # noqa: BLE001
        return {}


def rest_data(result):
    payload = result.get("payload") or {}
    return payload.get("data", {}) if isinstance(payload, dict) else {}


def money_int(value):
    try:
        return int(round(float(value or 0)))
    except (TypeError, ValueError):
        return -1


def invoice_state(page, key):
    result = rest_request(page, "GET", f"invoices/{INVOICE_IDS[key]}")
    return result, rest_data(result)


def payment(invoice, number):
    for row in invoice.get("payments", []):
        if row.get("payment_number") == number:
            return row
    return {}


def invoice_matches(invoice, total=None, paid=None, balance=None):
    if not invoice:
        return False
    return (
        (total is None or money_int(invoice.get("total")) == total)
        and (paid is None or money_int(invoice.get("paid_amount")) == paid)
        and (balance is None or money_int(invoice.get("balance")) == balance)
    )


def live_payment_total(invoice, day):
    return sum(
        money_int(row.get("amount")) - money_int(row.get("refunded_amount"))
        for row in invoice.get("payments", [])
        if row.get("status") in ("captured", "refunded")
        and str(row.get("paid_at", "")).startswith(day)
    )


def patient_total(page):
    raw = page.evaluate(
        """() => {
            const rows = [...document.querySelectorAll('#cpms-fin-balances-tbody tr')];
            for (const row of rows) {
                if (row.innerText.includes('جمع بدهی')) return row.innerText;
            }
            return '';
        }"""
    )
    match = re.search(r"جمعبدهی:([0-9]+)", norm(raw))
    return match.group(1) if match else ""


def stat_value(page, label_fragment):
    raw = page.evaluate(
        """(fragment) => {
            const cards = [...document.querySelectorAll('#cpms-fin-stats .cpms-fin-stat')];
            for (const card of cards) {
                const label = card.querySelector('span');
                if (label && label.innerText.includes(fragment)) {
                    const value = card.querySelector('b');
                    return value ? value.innerText : '';
                }
            }
            return '';
        }""",
        label_fragment,
    )
    return norm(raw)


def drawer_text(page):
    return page.evaluate("() => { const e = document.getElementById('cpms-fin-inv-body'); return e ? e.innerText : ''; }")


def queue_drawer_text(page):
    return page.evaluate("() => { const e = document.getElementById('cpms-q-drawer-body'); return e ? e.innerText : ''; }")


def wait_text(page, getter, fragments, timeout_s=60):
    needles = [norm(fragment) for fragment in fragments]
    deadline = time.time() + timeout_s
    while time.time() < deadline:
        text = norm(getter(page))
        if all(needle in text for needle in needles):
            return True
        page.wait_for_timeout(250)
    return False


def wait_drawer(page, fragments, timeout_s=60):
    return wait_text(page, drawer_text, fragments, timeout_s)


def wait_queue_drawer(page, fragments, timeout_s=60):
    return wait_text(page, queue_drawer_text, fragments, timeout_s)


def wait_notice(page, fragment, timeout_s=60):
    def getter(current_page):
        return current_page.evaluate(
            "() => { const e = document.getElementById('cpms-fin-notice'); return e ? e.innerText : ''; }"
        )

    return wait_text(page, getter, [fragment], timeout_s)


def close_invoice(page):
    page.click("#cpms-fin-inv-close")
    page.wait_for_function(
        "() => { const e = document.getElementById('cpms-fin-inv'); return !e || getComputedStyle(e).display === 'none'; }",
        timeout=15000,
    )


def fill_date(page, native_id, iso):
    native = page.locator(f"#{native_id}")
    entry = page.locator(f"#{native_id} + .cpms-jalali-entry")
    page.wait_for_function(
        """(id) => {
            const input = document.getElementById(id);
            if (!input) return false;
            const entry = input.nextElementSibling;
            return (entry && entry.classList.contains('cpms-jalali-entry'))
                || input.getClientRects().length > 0;
        }""",
        arg=native_id,
        timeout=90000,
    )
    if entry.count():
        entry.wait_for(state="visible", timeout=90000)
        jalali = page.evaluate("(iso) => window.CpmsJalali.isoToJalaliText(iso)", iso)
        if not jalali and iso:
            raise ValueError(f"date conversion failed for {native_id}: {iso}")
        entry.fill(jalali, timeout=90000)
        entry.press("Enter", timeout=90000)
    else:
        native.fill(iso, timeout=90000)
    page.wait_for_function(
        """({id, iso}) => document.getElementById(id)?.value === iso""",
        arg={"id": native_id, "iso": iso},
        timeout=90000,
    )


def clear_debt_filters(page):
    page.click('a[data-tab="balances"]')
    page.fill("#debt-q", "")
    fill_date(page, "debt-start", "")
    fill_date(page, "debt-end", "")
    summary_action(page, lambda: page.locator("#debt-search > button.button").click(), summary_request_params(page))


def open_invoice(page, key):
    if page.locator("#cpms-fin-inv").is_visible():
        close_invoice(page)
    page.click('a[data-tab="balances"]')
    button = page.locator(f'#cpms-fin-balances-tbody button[data-inv="{INVOICE_IDS[key]}"]')
    try:
        button.wait_for(state="visible", timeout=10000)
    except Exception:  # noqa: BLE001
        clear_debt_filters(page)
        button.wait_for(state="visible", timeout=90000)
    button.click()
    page.wait_for_function(
        """(number) => {
            const drawer = document.getElementById('cpms-fin-inv');
            const title = document.getElementById('cpms-fin-inv-title');
            const body = document.getElementById('cpms-fin-inv-body');
            return drawer && title && body && getComputedStyle(drawer).display !== 'none'
                && title.innerText.includes(number) && body.innerText.includes('باقیمانده');
        }""",
        arg=INVOICE_NUMBERS[key],
        timeout=90000,
    )
    return True


def wait_dialog_message(page, fragment):
    page.wait_for_function(
        """(fragment) => {
            const message = document.getElementById('cpms-dialog-message');
            return message && message.textContent.includes(fragment);
        }""",
        arg=fragment,
        timeout=60000,
    )
    page.wait_for_selector(".cpms-dialog__input", state="visible", timeout=60000)


def fill_dialog(page, value):
    page.fill(".cpms-dialog__input", value)
    page.click(".cpms-modal-confirm")


def correct_payment(page, key, payment_number, new_amount, new_balance):
    if not open_invoice(page, key):
        return check(f"open {key} for correction", False)
    row = page.locator("#cpms-fin-inv-body tr").filter(has_text=payment_number).first
    button = row.locator('button[data-pact="correct"]')
    if not check(f"{key} correction control for {payment_number}", button.count() == 1):
        return False
    button.click()
    wait_dialog_message(page, "دلیل اصلاح مبلغ")
    fill_dialog(page, "browser acceptance correction reason")
    wait_dialog_message(page, "مبلغ درست")
    with page.expect_response(
        lambda response: response.request.method == "POST" and re.search(r"/correct(?:$|\?)", response.url),
        timeout=90000,
    ) as pending:
        fill_dialog(page, str(new_amount))
    response = pending.value
    check(f"{key} correction HTTP 200", response.status == 200, f"status={response.status}")
    check(f"{key} correction success notice", wait_notice(page, "مبلغ پرداخت اصلاح شد"))
    updated = wait_drawer(page, [str(new_amount), str(new_balance)])
    check(
        f"{key} corrected drawer shows {new_amount} and balance {new_balance}",
        updated,
        norm(drawer_text(page))[-1200:],
    )
    close_invoice(page)
    return updated


def void_payment(page, key, payment_number, new_balance):
    if not open_invoice(page, key):
        return check(f"open {key} for void", False)
    row = page.locator("#cpms-fin-inv-body tr").filter(has_text=payment_number).first
    button = row.locator('button[data-pact="void"]')
    if not check(f"{key} void control for {payment_number}", button.count() == 1):
        return False
    button.click()
    wait_dialog_message(page, "دلیل ابطال")
    with page.expect_response(
        lambda response: response.request.method == "POST" and re.search(r"/void-correction(?:$|\?)", response.url),
        timeout=90000,
    ) as pending:
        fill_dialog(page, "browser acceptance void reason")
    response = pending.value
    check(f"{key} void HTTP 200", response.status == 200, f"status={response.status}")
    check(f"{key} void success notice", wait_notice(page, "پرداخت ابطال شد"))
    updated = wait_drawer(page, ["voided", str(new_balance)])
    check(
        f"{key} voided drawer shows balance {new_balance}",
        updated,
        norm(drawer_text(page))[-1200:],
    )
    close_invoice(page)
    return updated

def summary_request_params(page):
    return {
        "from": page.locator("#cpms-fin-from").input_value(),
        "to": page.locator("#cpms-fin-to").input_value(),
        "search": page.locator("#debt-q").input_value(),
        "start": page.locator("#debt-start").input_value(),
        "end": page.locator("#debt-end").input_value(),
    }


def summary_response(response, expected):
    if "/finance/summary" not in response.url or response.request.method != "GET":
        return False
    params = parse_qs(urlparse(response.url).query, keep_blank_values=True)
    return all(params.get(key, [""])[0] == value for key, value in expected.items())


def summary_action(page, action, expected):
    with page.expect_response(
        lambda response: summary_response(response, expected),
        timeout=90000,
    ) as pending:
        action()
    response = pending.value
    return response, response_data(response)


def wait_invoice_rows(page, data):
    ids = sorted(str(row.get("id")) for row in data.get("open_balances", {}).get("invoices", []))
    page.wait_for_function(
        """(expected) => {
            const actual = [...document.querySelectorAll('#cpms-fin-balances-tbody button[data-inv]')]
                .map(button => button.getAttribute('data-inv')).sort();
            return JSON.stringify(actual) === JSON.stringify(expected);
        }""",
        arg=ids,
        timeout=60000,
    )


def wait_payment_rows(page, data):
    expected = sorted(str(row.get("payment_number") or "") for row in data.get("payments", []))
    page.wait_for_function(
        """(expected) => {
            const rows = [...document.querySelectorAll('#cpms-fin-payments-tbody tr')];
            const actual = rows.map(row => row.querySelector('td')?.textContent.trim() || '')
                .filter(text => text && !text.includes('پرداختی در این بازه نیست'));
            return JSON.stringify(actual.sort()) === JSON.stringify(expected.sort());
        }""",
        arg=expected,
        timeout=60000,
    )


def debt_search(page, query, start="", end=""):
    page.click('a[data-tab="balances"]')
    page.fill("#debt-q", query)
    fill_date(page, "debt-start", start)
    fill_date(page, "debt-end", end)
    return summary_action(page, lambda: page.locator("#debt-search > button.button").click(), summary_request_params(page))


def revenue_range(page, start, end):
    dashboard = page.locator("#cpms-fin-tab-dashboard")
    if not dashboard.is_visible():
        page.click('a[data-tab="dashboard"]')
    dashboard.wait_for(state="visible", timeout=90000)
    fill_date(page, "cpms-fin-from", start)
    fill_date(page, "cpms-fin-to", end)
    return summary_action(page, lambda: page.click("#cpms-fin-summary-btn"), summary_request_params(page))


def tehran_day(days_ago=0):
    zone = timezone(timedelta(hours=3, minutes=30))
    return (datetime.now(zone) - timedelta(days=days_ago)).date().isoformat()


def item_a(page, width, mutate):
    tag = f"a-w{width}"
    if not check(f"{tag} finance loading", goto_finance(page)):
        return
    if width == 390:
        overflow(page, f"{tag} finance no horizontal overflow")
    if mutate:
        expected_payments = (("PAY179-A1", 700), ("PAY179-B1", 300), ("PAY179-B2", 250))
    else:
        _result, invoice_a = invoice_state(page, "a")
        corrected = next(
            (
                row for row in invoice_a.get("payments", [])
                if row.get("status") == "captured" and money_int(row.get("amount")) == 650
            ),
            {},
        )
        corrected_number = corrected.get("payment_number")
        check(f"{tag} corrected replacement available", bool(corrected_number), str(corrected))
        expected_payments = [("PAY179-B2", 250)]
        if corrected_number:
            expected_payments.append((corrected_number, 650))
    for number, amount in expected_payments:
        row = page.locator("#cpms-fin-payments-tbody tr").filter(has_text=number)
        rendered_amount = row.locator("td").nth(2).inner_text() if row.count() == 1 else ""
        check(
            f"{tag} rendered {number} amount {amount}",
            row.count() == 1 and money_int(norm(rendered_amount)) == amount,
            f"rows={row.count()} amount_text={rendered_amount}",
        )
    if mutate:
        _result, invoice_a = invoice_state(page, "a")
        _result, invoice_b = invoice_state(page, "b")
        check(f"{tag} seed invoice A arithmetic", invoice_matches(invoice_a, 1200, 700, 500), str(invoice_a)[:500])
        check(f"{tag} seed invoice B arithmetic", invoice_matches(invoice_b, 750, 550, 200), str(invoice_b)[:500])
        check(f"{tag} seed payment A 700 captured", payment(invoice_a, "PAY179-A1").get("status") == "captured" and money_int(payment(invoice_a, "PAY179-A1").get("amount")) == 700)
        check(f"{tag} seed payment B 300 captured", payment(invoice_b, "PAY179-B1").get("status") == "captured" and money_int(payment(invoice_b, "PAY179-B1").get("amount")) == 300)
        check(f"{tag} seed payment B 250 captured", payment(invoice_b, "PAY179-B2").get("status") == "captured" and money_int(payment(invoice_b, "PAY179-B2").get("amount")) == 250)
        correct_payment(page, "a", "PAY179-A1", 650, 550)
        void_payment(page, "b", "PAY179-B1", 500)
    for key, fragments in (("a", ["650", "550"]), ("b", ["250", "500", "voided"])):
        if check(f"{tag} open invoice {key} for persisted readback", open_invoice(page, key)):
            check(f"{tag} invoice {key} persisted drawer values", wait_drawer(page, fragments), norm(drawer_text(page))[-1000:])
            if key == "a":
                controls = page.evaluate(
                    """() => ({
                        pay: document.querySelectorAll('#cpms-fin-pay-submit').length,
                        refund: document.querySelectorAll('#cpms-fin-inv-body button[data-pact="refund"]').length,
                        issue: document.querySelectorAll('#cpms-fin-awaiting-tbody button[data-act="issue"]').length
                    })"""
                )
                check(
                    f"{tag} clinic manager has no collect, refund or issue controls",
                    controls["pay"] == 0 and controls["refund"] == 0 and controls["issue"] == 0,
                    str(controls),
                )
            close_invoice(page)
    _result, invoice_a = invoice_state(page, "a")
    _result, invoice_b = invoice_state(page, "b")
    check(f"{tag} invoice A final state", invoice_matches(invoice_a, 1200, 650, 550), str(invoice_a)[:500])
    check(f"{tag} Doctor A original payment is voided", payment(invoice_a, "PAY179-A1").get("status") == "voided")
    check(f"{tag} invoice B final state", invoice_matches(invoice_b, 750, 250, 500), str(invoice_b)[:500])
    check(f"{tag} Doctor B payment 300 is voided", payment(invoice_b, "PAY179-B1").get("status") == "voided")
    today = FIXTURE_TODAY or tehran_day()
    _result, invoice_a = invoice_state(page, "a")
    _result, invoice_b = invoice_state(page, "b")
    expected_live_total = live_payment_total(invoice_a, today) + live_payment_total(invoice_b, today)
    response, data = revenue_range(page, today, today)
    check(f"{tag} post-change summary HTTP 200", response.status == 200, f"status={response.status}")
    wait_payment_rows(page, data)
    check(
        f"{tag} voided originals excluded from revenue total",
        money_int(data.get("revenue", {}).get("total")) == expected_live_total,
        f"expected={expected_live_total} actual={data.get('revenue', {}).get('total')}",
    )
    for number, amount in (("PAY179-A1", 700), ("PAY179-B1", 300)):
        row = page.locator("#cpms-fin-payments-tbody tr").filter(has_text=number)
        rendered_amount = row.locator("td").nth(2).inner_text() if row.count() == 1 else ""
        rendered_status = row.locator("td").nth(4).inner_text() if row.count() == 1 else ""
        check(
            f"{tag} voided original {number} visible with marker",
            row.count() == 1
            and money_int(norm(rendered_amount)) == amount
            and norm(rendered_status) == "voided",
            f"rows={row.count()} amount_text={rendered_amount} status_text={rendered_status}",
        )
    shot(page, f"itemA-final-{width}")


def totals_net(text):
    match = re.search(r"خالصدریافتی[^:]*:([0-9]+)", norm(text))
    return match.group(1) if match else ""


def totals_form(page):
    if CLINIC_ID and ORG_ID:
        return page.locator(
            f'form[data-b1="totals"]:has(input[name="org"][value="{ORG_ID}"])'
            f':has(input[name="clinic"][value="{CLINIC_ID}"])'
        )
    return page.locator('form[data-b1="totals"]')


def submit_totals(page):
    form = totals_form(page)
    form.wait_for(state="visible", timeout=90000)
    with page.expect_navigation(wait_until="domcontentloaded", timeout=90000):
        form.locator("button").click()
    return page.evaluate("() => document.body ? document.body.innerText : ''")


def building_url():
    return BASE + "/wp-admin/admin.php?page=cpms-organizations&section=building"


def item_c_off(page, width):
    tag = f"c-w{width}-off"
    page.goto(building_url(), wait_until="domcontentloaded", timeout=90000)
    result = submit_totals(page)
    check(f"{tag} totals response", bool(result), f"url={page.url}")
    check(f"{tag} net zero with consent off", totals_net(result) == "0", f"net={totals_net(result)}")
    check(f"{tag} net label shown", norm("خالصدریافتی") in norm(result), result[:500])
    check(f"{tag} hidden-data note present", norm("نمایشدادهنمی‌شود") in norm(result))
    check(f"{tag} hidden doctor names", norm("دکتر الف براوو") in norm(result) and norm("دکتر ب چارلی") in norm(result))
    check(f"{tag} doctor amounts hidden with consent off", "650" not in norm(result) and "250" not in norm(result), norm(result)[:500])
    if width == 390:
        overflow(page, f"{tag} no horizontal overflow")
    shot(page, f"itemC-off-{width}")


def item_c_on(page, width):
    tag = f"c-w{width}-on"
    page.goto(building_url(), wait_until="domcontentloaded", timeout=90000)
    result = submit_totals(page)
    check(f"{tag} totals response", bool(result), f"url={page.url}")
    check(f"{tag} net is Doctor A corrected payment", totals_net(result) == "650", f"net={totals_net(result)}")
    check(f"{tag} Doctor B remains hidden", norm("دکتر ب چارلی") in norm(result) and norm("دکتر الف براوو") not in norm(result))
    check(f"{tag} Doctor B amount remains hidden", "250" not in norm(result), norm(result)[:500])
    if width == 390:
        overflow(page, f"{tag} no horizontal overflow")
    shot(page, f"itemC-on-{width}")


def item_b(page, width, phase):
    tag = f"b-w{width}-{phase}"
    if not check(f"{tag} finance loading", goto_finance(page)):
        return
    today = FIXTURE_TODAY or tehran_day()
    summary = rest_request(page, "GET", f"finance/summary?from={today}&to={today}")
    check(f"{tag} summary REST 200", summary.get("status") == 200, f"status={summary.get('status')}")
    ui_response, data = revenue_range(page, today, today)
    check(f"{tag} dated summary HTTP 200", ui_response.status == 200, f"status={ui_response.status}")
    wait_payment_rows(page, data)
    rows = data.get("payments", [])
    if phase == "off":
        check(f"{tag} no revenue visible", money_int(data.get("revenue", {}).get("total")) == 0, str(data.get("revenue")))
        check(f"{tag} no payment rows visible", rows == [], str(rows)[:500])
        check(f"{tag} no open debt visible", money_int(data.get("open_balances", {}).get("total")) == 0)
    else:
        check(f"{tag} Doctor A revenue visible", money_int(data.get("revenue", {}).get("total")) == 650, str(data.get("revenue")))
        check(
            f"{tag} only Doctor A payment rows visible",
            bool(rows) and all(str(row.get("invoice_id") or "") == str(INVOICE_IDS["a"]) for row in rows),
            str(rows)[:800],
        )
        check(
            f"{tag} captured corrected payment visible",
            any(row.get("status") == "captured" and money_int(row.get("amount")) == 650 for row in rows),
            str(rows)[:800],
        )
        invoice_ids = [str(row.get("id") or "") for row in data.get("open_balances", {}).get("invoices", [])]
        check(f"{tag} only Doctor A debt visible", invoice_ids == [str(INVOICE_IDS["a"])], str(invoice_ids))
    payments_text = page.locator("#cpms-fin-payments-tbody").inner_text()
    if phase == "off":
        check(f"{tag} rendered payment list empty of fixture payments", "PAY179-" not in payments_text, payments_text[:500])
    else:
        visible_numbers = [str(row.get("payment_number") or "") for row in rows]
        hidden_numbers = ("PAY179-B1", "PAY179-B2", "PAY179-C1", "PAY179-D1")
        check(
            f"{tag} rendered Doctor A payments visible and Doctor B hidden",
            all(number in payments_text for number in visible_numbers)
            and not any(number in payments_text for number in hidden_numbers),
            payments_text[:800],
        )
    if width == 390:
        overflow(page, f"{tag} finance no horizontal overflow")
    shot(page, f"itemB-finance-{phase}-{width}")

    report = rest_request(page, "GET", f"reports/revenue?from={today}&to={today}")
    expect_refusal(report, f"{tag} finance report REST refused", page, "GET", "dual-role manager", width)
    report_url = BASE + f"/wp-admin/admin.php?page=cpms-reports&report_type=revenue&from={today}&to={today}"
    if CLINIC_ID:
        report_url += f"&clinic_id={CLINIC_ID}"
    page.goto(report_url, wait_until="domcontentloaded", timeout=90000)
    page.wait_for_selector(".cpms-reports [role='alert']", timeout=90000)
    report_text = page.locator(".cpms-reports").inner_text()
    check(f"{tag} admin report Persian refusal", "گزارش قابل نمایش نیست" in report_text, report_text[:800])
    check(f"{tag} admin report contains no fixture payment", "PAY179-" not in report_text)
    if width == 390:
        overflow(page, f"{tag} reports no horizontal overflow")
    shot(page, f"itemB-reports-{phase}-{width}")

def set_consent(page, width, want_on, mutate=True):
    tag = f"doctor-w{width}-{'on' if want_on else 'off'}"
    portal = BASE + f"/?page_id={STAFF_PORTAL_ID}&cpms-module=doctor"
    page.goto(portal, wait_until="domcontentloaded", timeout=90000)
    page.wait_for_selector("#cpms-bfc-toggle", timeout=90000)
    current = bool(page.locator("#cpms-bfc-toggle").is_checked())
    if current != want_on:
        if not mutate:
            check(f"{tag} persisted consent mismatch", False, f"current={current}")
            return
        with page.expect_response(
            lambda response: "/doctor/building-finance-consent" in response.url and response.request.method == "POST",
            timeout=90000,
        ) as pending:
            page.locator("#cpms-bfc-toggle").click()
            page.click("#cpms-bfc-save")
        response = pending.value
        payload = response.json()
        saved = (payload.get("data") or {}).get("enabled") if isinstance(payload, dict) else None
        check(f"{tag} consent POST accepted", response.status == 200 and saved is want_on, f"status={response.status} payload={payload}")
        page.wait_for_function(
            "() => document.getElementById('cpms-bfc-status')?.textContent.includes('ثبت شد.')",
            timeout=15000,
        )
    page.reload(wait_until="domcontentloaded", timeout=90000)
    page.wait_for_selector("#cpms-bfc-toggle", timeout=90000)
    persisted = bool(page.locator("#cpms-bfc-toggle").is_checked())
    check(f"{tag} persisted checkbox", persisted is want_on, f"persisted={persisted}")
    if width == 390:
        overflow(page, f"{tag} no horizontal overflow")
    shot(page, f"itemD-consent-{want_on}-{width}")


def current_debt_expectations(page, tag):
    invoices = {}
    reads = []
    for key in ("a", "b", "c", "d"):
        result, invoice = invoice_state(page, key)
        reads.append(result.get("status") == 200 and bool(invoice))
        invoices[key] = invoice
    check(f"{tag} current invoice state read", all(reads), str(reads))
    total = sum(
        money_int(invoice.get("balance"))
        for invoice in invoices.values()
        if invoice.get("status") in ("open", "partial")
    )
    others = total - money_int(invoices["a"].get("balance"))
    earlier = FIXTURE_EARLIER or tehran_day(3)
    live_c = [
        row
        for row in invoices["c"].get("payments", [])
        if row.get("status") == "captured"
        and str(row.get("paid_at", "")).startswith(earlier)
    ]
    expected_c = money_int(live_c[0].get("amount")) if len(live_c) == 1 else -1
    return total, others, expected_c


def item_e(page, width):
    tag = f"e-w{width}"
    if not check(f"{tag} secretary finance loading", goto_finance(page)):
        return
    expected_total, expected_others, expected_c = current_debt_expectations(page, tag)
    today = FIXTURE_TODAY or tehran_day()
    earlier = FIXTURE_EARLIER or tehran_day(3)

    response, data = debt_search(page, "M179-1")
    check(f"{tag} MRN debt search HTTP 200", response.status == 200, f"status={response.status}")
    wait_invoice_rows(page, data)
    check(f"{tag} MRN finds four invoices", data.get("open_balances", {}).get("invoice_count") == 4, str(data.get("open_balances", {}).get("invoice_count")))
    check(f"{tag} patient debt total", money_int(data.get("open_balances", {}).get("total")) == expected_total, f"expected={expected_total} actual={data.get('open_balances', {}).get('total')}")
    patient_before = patient_total(page)
    stat_before = stat_value(page, "بدهی باز")
    check(f"{tag} patient total rendered", patient_before == str(expected_total), f"expected={expected_total} actual={patient_before}")
    check(f"{tag} clinic debt stat rendered", stat_before == str(expected_total), f"expected={expected_total} actual={stat_before}")
    check(f"{tag} patient name rendered", "بیمار براوو" in page.locator("#cpms-fin-balances-tbody").inner_text())
    if width == 390:
        overflow(page, f"{tag} debt search no horizontal overflow")
    shot(page, f"itemE-search-{width}")

    response, data = debt_search(page, "M179-1", today, today)
    check(f"{tag} debt date range HTTP 200", response.status == 200, f"status={response.status}")
    wait_invoice_rows(page, data)
    check(f"{tag} debt date range lists today invoices only", data.get("open_balances", {}).get("invoice_count") == 2, str(data.get("open_balances", {}).get("invoice_count")))
    check(f"{tag} debt date range leaves total invariant", money_int(data.get("open_balances", {}).get("total")) == expected_total, str(data.get("open_balances", {}).get("total")))
    patient_after = patient_total(page)
    stat_after = stat_value(page, "بدهی باز")
    check(f"{tag} patient total unchanged by date filter", patient_after == patient_before and bool(patient_before), f"before={patient_before} after={patient_after}")
    check(f"{tag} clinic debt stat unchanged by date filter", stat_after == stat_before and bool(stat_before), f"before={stat_before} after={stat_after}")

    response, data = revenue_range(page, earlier, earlier)
    check(f"{tag} earlier revenue range HTTP 200", response.status == 200, f"status={response.status}")
    payments = data.get("payments", [])
    check(
        f"{tag} earlier payment date selects C payment",
        any(
            row.get("status") == "captured"
            and money_int(row.get("amount")) == expected_c
            and str(row.get("paid_at", "")).startswith(earlier)
            for row in payments
        ),
        str(payments)[:800],
    )
    check(f"{tag} revenue date leaves debt total invariant", money_int(data.get("open_balances", {}).get("total")) == expected_total, str(data.get("open_balances", {}).get("total")))
    if width == 390:
        overflow(page, f"{tag} dated finance no horizontal overflow")
    shot(page, f"itemE-dates-{width}")

    clear_debt_filters(page)
    if check(f"{tag} open earlier invoice C", open_invoice(page, "c")):
        text = drawer_text(page)
        check(f"{tag} payment date column", "تاریخ پرداخت" in text, text[:500])
        check(f"{tag} Jalali payment date visible", re.search(r"[0-9]{4}[/-][0-9]{1,2}[/-][0-9]{1,2}", norm(text)) is not None, norm(text)[-800:])
        check(f"{tag} earlier C amount visible", str(expected_c) in norm(text))
        close_invoice(page)

    if check(f"{tag} open invoice A for earlier debt", open_invoice(page, "a")):
        check(
            f"{tag} invoice drawer earlier debt {expected_others}",
            wait_drawer(page, ["مانده سایر فاکتورهای بیمار", str(expected_others)]),
            norm(drawer_text(page))[-1200:],
        )
        close_invoice(page)

    queue_url = BASE + f"/wp-admin/admin.php?page=cpms-queue&clinic_id={CLINIC_ID}"
    page.goto(queue_url, wait_until="domcontentloaded", timeout=90000)
    row = page.locator(f'#cpms-q-tbody tr[data-id="{VISIT_A}"]')
    row.wait_for(state="visible", timeout=90000)
    row.locator('button[data-act="open"]').click()
    page.wait_for_selector("#cpms-q-drawer", state="visible", timeout=60000)
    check(
        f"{tag} reception earlier debt {expected_others}",
        wait_queue_drawer(page, ["مانده سایر فاکتورهای بیمار", str(expected_others)]),
        norm(queue_drawer_text(page))[-1200:],
    )
    if width == 390:
        overflow(page, f"{tag} reception drawer no horizontal overflow")
    shot(page, f"itemE-reception-{width}")


def item_f(page, width, mutate):
    tag = f"f-w{width}"
    if not check(f"{tag} secretary finance loading", goto_finance(page)):
        return
    if mutate:
        correct_payment(page, "c", "PAY179-C1", 110, 290)
        void_payment(page, "d", "PAY179-D1", 320)
    for key, fragments in (("c", ["110", "290"]), ("d", ["voided", "320"])):
        if check(f"{tag} open invoice {key} persisted readback", open_invoice(page, key)):
            check(f"{tag} invoice {key} persisted values", wait_drawer(page, fragments), norm(drawer_text(page))[-1000:])
            close_invoice(page)
    _result, invoice_c = invoice_state(page, "c")
    _result, invoice_d = invoice_state(page, "d")
    check(f"{tag} invoice C final state", invoice_matches(invoice_c, 400, 110, 290), str(invoice_c)[:500])
    check(f"{tag} invoice D final state", invoice_matches(invoice_d, 320, 0, 320), str(invoice_d)[:500])
    check(f"{tag} Doctor B earlier payment voided", payment(invoice_d, "PAY179-D1").get("status") == "voided")
    if width == 390:
        overflow(page, f"{tag} no horizontal overflow")
    shot(page, f"itemF-final-{width}")


def item_g(page, width):
    tag = f"g-w{width}"
    if not check(f"{tag} read-only finance loading", goto_finance(page)):
        return
    awaiting_tab = page.locator('a[data-tab="awaiting"]')
    awaiting_body = page.locator("#cpms-fin-awaiting-tbody")
    can_queue = page.evaluate("() => Boolean(window.CPMS_FIN && CPMS_FIN.can_queue)")
    if can_queue:
        if not check(f"{tag} awaiting tab present for queue-capable manager", awaiting_tab.count() == 1, f"count={awaiting_tab.count()}"):
            return
        awaiting_tab.click()
        awaiting_body.wait_for(state="attached", timeout=90000)
        check(f"{tag} awaiting tbody present", awaiting_body.count() == 1, f"count={awaiting_body.count()}")
        page.wait_for_function(
            """() => {
                const body = document.getElementById('cpms-fin-awaiting-tbody');
                return body && !body.innerText.includes('در حال بارگذاری');
            }""",
            timeout=90000,
        )
    else:
        check(
            f"{tag} awaiting screen absent without queue capability",
            awaiting_tab.count() == 0 and awaiting_body.count() == 0,
            f"tab={awaiting_tab.count()} tbody={awaiting_body.count()}",
        )
    issue_count = page.evaluate(
        "() => document.querySelectorAll('#cpms-fin-awaiting-tbody button[data-act=\"issue\"]').length"
    )
    check(f"{tag} no invoice-issue button for manager", issue_count == 0, f"count={issue_count}")
    shot(page, f"itemG-awaiting-{width}")
    if not check(f"{tag} open read-only invoice", open_invoice(page, "a")):
        return
    check(f"{tag} manager reads balance line", "باقیمانده" in norm(drawer_text(page)), norm(drawer_text(page))[:500])
    counts = page.evaluate(
        """() => ({
            actions: document.querySelectorAll('#cpms-fin-inv-body button[data-pact]').length,
            pay: document.querySelectorAll('#cpms-fin-pay-submit').length,
            refund: document.querySelectorAll('#cpms-fin-inv-body button[data-pact="refund"]').length,
            issue: document.querySelectorAll('#cpms-fin-awaiting-tbody button[data-act="issue"]').length,
            cfg: {correct: CPMS_FIN.can_correct, void: CPMS_FIN.can_void, refund: CPMS_FIN.can_refund, payment: CPMS_FIN.can_payment}
        })"""
    )
    check(f"{tag} no finance write controls", counts["actions"] == 0 and counts["pay"] == 0 and counts["refund"] == 0 and counts["issue"] == 0, str(counts))
    check(f"{tag} read-only capabilities false", not any(counts["cfg"].values()), str(counts["cfg"]))
    close_invoice(page)
    _result, invoice = invoice_state(page, "a")
    target = next(
        (
            row for row in invoice.get("payments", [])
            if row.get("status") == "captured" and money_int(row.get("amount")) == 650
        ),
        {},
    )
    payment_id = target.get("id")
    payment_number = target.get("payment_number")
    target_available = bool(target) and payment_id is not None
    if not check(f"{tag} read-only captured replacement available", target_available, str(target)):
        return
    if width == 1280:
        headers = {"Idempotency-Key": f"00000000-0000-4000-8000-{width:012d}"}
        refused = rest_request(page, "POST", f"payments/{payment_id}/correct", {"amount": 651, "reason": "read-only manager probe"}, headers)
        expect_refusal(refused, f"{tag} server refuses correction", page, "POST", "read-only manager", width)
        _result, after = invoice_state(page, "a")
        after_target = payment(after, payment_number)
        check(
            f"{tag} refused correction leaves replacement unchanged",
            after_target.get("status") == "captured" and money_int(after_target.get("amount")) == 650,
            str(after_target),
        )
    else:
        check(
            f"{tag} persisted replacement remains captured at 650",
            target.get("status") == "captured" and money_int(target.get("amount")) == 650,
            str(target),
        )
    if width == 390:
        overflow(page, f"{tag} no horizontal overflow")
    shot(page, f"itemG-readonly-{width}")

def item_h(page, width):
    tag = f"h-w{width}"
    url = BASE + f"/wp-admin/admin.php?page=cpms-settings&tab=general&clinic_id={CLINIC_ID}"
    page.goto(url, wait_until="domcontentloaded", timeout=90000)
    page.wait_for_selector("#b1-settings", timeout=90000)
    section = page.locator("#b1-settings").inner_text()
    check(f"{tag} settings heading", norm("دسترسی مدیر ساختمان") in norm(section), section[:500])
    if width == 1280:
        check(f"{tag} pending doctor request listed", norm("دکتر ب چارلی") in norm(section), section[:800])
        reject = page.locator('#b1-settings form[data-b1="reject"]')
        check(f"{tag} reject form present", reject.count() == 1, f"count={reject.count()}")
        if reject.count() == 1:
            with page.expect_navigation(wait_until="domcontentloaded", timeout=90000):
                reject.locator("button").click()
            page.wait_for_selector("#b1-settings", timeout=90000)
        after = page.locator("#b1-settings").inner_text()
        check(f"{tag} request removed after rejection", norm("دکتر ب چارلی") not in norm(after), after[:800])
        check(f"{tag} readable Persian result heading", norm("دسترسی مدیر ساختمان") in norm(after), after[:800])
    else:
        check(f"{tag} rejected request remains absent", norm("دکتر ب چارلی") not in norm(section), section[:800])
        check(f"{tag} readable Persian result heading", norm("دسترسی مدیر ساختمان") in norm(section), section[:800])
        check(f"{tag} no reject form after rejection", page.locator('#b1-settings form[data-b1="reject"]').count() == 0)
    if width == 390:
        overflow(page, f"{tag} settings no horizontal overflow")
    shot(page, f"itemH-settings-{width}")


def emit_width_summary(width):
    rows = [row for row in RESULTS if row["width"] == width]
    passed = [row for row in rows if row["status"] == "PASS"]
    failed = [row for row in rows if row["status"] == "FAIL"]
    note("notice", f"[browser-consent] w{width} PASSED: {len(passed)} checks")
    if failed:
        reasons = "; ".join(
            f"{row['label']}: {(row['detail'] or 'assertion failed')[:140]}"
            for row in failed
        )
        print(f"[browser-consent] w{width} FAILED: {len(failed)} checks; {reasons}", flush=True)
    else:
        note("notice", f"[browser-consent] w{width} FAILED: none")


def consume_expected_refusals():
    remaining = []
    used = set()
    for error in PAGE_ERRORS:
        match = None
        message = str(error.get("message") or "")
        if error.get("kind") == "console" and "status of 403 (Forbidden)" in message:
            for index, probe in enumerate(EXPECTED_REFUSALS):
                if index in used:
                    continue
                if (
                    error.get("source_sha256") in probe["digests"]
                    and error.get("page") == probe["page"]
                    and error.get("step") == probe["step"]
                    and error.get("user") == probe["user"]
                    and error.get("width") == probe["width"]
                ):
                    match = index
                    break
        if match is None:
            remaining.append(error)
            continue
        used.add(match)
        probe = EXPECTED_REFUSALS[match]
        accepted = {key: value for key, value in probe.items() if key != "digests"}
        accepted["error"] = format_error_watch(error)
        ACCEPTED_REFUSALS.append(accepted)
        note(
            "notice",
            "[browser-consent] accepted intentional refusal "
            f"w{probe['width']} step={probe['step']} user={probe['user']} "
            f"method={probe['method']} url={probe['url']} status=403",
        )
    PAGE_ERRORS[:] = remaining


def run_step(label, function):
    try:
        function()
    except Exception as exc:  # noqa: BLE001
        check(label, False, f"{type(exc).__name__}: {exc}")


def main():
    global CURRENT_WIDTH, CURRENT_STEP
    os.makedirs(OUT, exist_ok=True)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True)
        try:
            for width, height in ((1280, 800), (390, 844)):
                CURRENT_WIDTH = width
                CURRENT_STEP = f"w{width} session setup"
                sessions = {}
                try:
                    sessions = make_sessions(browser, width, height)
                except Exception as exc:  # noqa: BLE001
                    check(f"w{width} session setup", False, f"{type(exc).__name__}: {exc}")
                    close_sessions(sessions)
                    continue
                manager = sessions["manager"][1]
                readonly = sessions["readonly"][1]
                building = sessions["building"][1]
                dual = sessions["dual"][1]
                doctor = sessions["doctor"][1]
                secretary = sessions["secretary"][1]
                # Establish the consent state at each viewport before the
                # off/on checks. The 1280 pass still owns invoice and settings
                # mutations; the 390 pass also exercises consent ON explicitly.
                steps = [
                    (f"w{width} clinic-manager item", lambda: item_a(manager, width, mutate=width == 1280)),
                    (f"w{width} read-only manager item", lambda: item_g(readonly, width)),
                    (f"w{width} settings item", lambda: item_h(manager, width)),
                    (f"w{width} consent off before checks item", lambda: set_consent(doctor, width, False)),
                    (f"w{width} building totals off item", lambda: item_c_off(building, width)),
                    (f"w{width} dual-role off item", lambda: item_b(dual, width, "off")),
                    (f"w{width} consent on item", lambda: set_consent(doctor, width, True)),
                    (f"w{width} building totals on item", lambda: item_c_on(building, width)),
                    (f"w{width} dual-role on item", lambda: item_b(dual, width, "on")),
                    (f"w{width} consent off item", lambda: set_consent(doctor, width, False)),
                ]
                steps.extend([
                    (f"w{width} secretary debt item", lambda: item_e(secretary, width)),
                    (f"w{width} secretary mutations item", lambda: item_f(secretary, width, mutate=width == 1280)),
                ])
                for label, function in steps:
                    CURRENT_STEP = label
                    run_step(label, function)
                CURRENT_STEP = f"w{width} cleanup"
                close_sessions(sessions)
        finally:
            browser.close()
    consume_expected_refusals()
    for error in PAGE_ERRORS:
        width = error.get("width") or CURRENT_WIDTH
        step = error.get("step") or "unknown"
        user = error.get("user") or "unknown"
        check(
            f"browser page errors {step}",
            False,
            f"user={user} {format_error_watch(error)}",
            width=width,
        )
    for width in (1280, 390):
        emit_width_summary(width)
    summary = {
        "results": RESULTS,
        "failures": FAILURES,
        "pageerrors": PAGE_ERRORS,
        "accepted_refusals": ACCEPTED_REFUSALS,
    }
    with open(os.path.join(OUT, "browser-consent-results.json"), "w", encoding="utf-8") as handle:
        json.dump(summary, handle, ensure_ascii=False, indent=1)
    if FAILURES:
        print(f"[browser-consent] FAILED checks: {', '.join(FAILURES)}", flush=True)
        return 1
    print("[browser-consent] PASSED checks", flush=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
