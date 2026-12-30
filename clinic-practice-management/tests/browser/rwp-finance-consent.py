#!/usr/bin/env python3
"""rwp-finance-consent.py — browser acceptance for finance consent gates.

Runs on GitHub runners (Real WordPress Acceptance workflow, browser job).
Seed fixture: tests/browser/seed-finance-consent.php (medical building,
Doctor A paid 700, Doctor B paid 300 + 250, one patient owing both).

Checks, at 1280 and 390, in Persian:
  A. Clinic manager: finance dashboard loads payment rows (60 s budget,
     summary request recorded), corrects 700 -> 650, voids 300.
  B. Dual-role manager: with Doctor A consent off, no Doctor A/B amounts
     on finance screens and a readable Persian refusal on finance reports;
     after consent on, Doctor A amounts show and Doctor B amounts stay hidden.
  C. Building manager: period totals with consent off (net excludes both
     doctors, hidden names listed) and on (only Doctor A counted).
  D. No horizontal overflow at 390 on these screens.

Each result prints one workflow annotation (::notice / ::error). Any
failure exits nonzero. Screenshots land in OUT for the artifact upload.

Isolation contract (acceptance-isolation-check.py): one BrowserContext
per persona per viewport; login() receives a literal user per call site.
"""

import json
import os
import sys
import time

from playwright.sync_api import sync_playwright

BASE = os.environ.get("BASE", "http://localhost:8080").rstrip("/")
OUT = os.environ.get("OUT", "/tmp/acc/browser-consent")
STAFF_PORTAL_ID = os.environ.get("STAFF_PORTAL_ID", "")

CMGR_USER = os.environ.get("FIN179_CMGR_USER", "fin179_clinic_manager")
CMGR_PASS = os.environ.get("FIN179_CMGR_PASS", "Acceptance-2026!")
BMGR_USER = os.environ.get("FIN179_BMGR_USER", "fin179_building_manager")
BMGR_PASS = os.environ.get("FIN179_BMGR_PASS", "Acceptance-2026!")
DUAL_USER = os.environ.get("FIN179_DUAL_USER", "fin179_dual_manager")
DUAL_PASS = os.environ.get("FIN179_DUAL_PASS", "Acceptance-2026!")
DOCA_USER = os.environ.get("FIN179_DOCTOR_A_USER", "fin179_doctor_a")
DOCA_PASS = os.environ.get("FIN179_DOCTOR_A_PASS", "Acceptance-2026!")

AMT_A_BEFORE = "700"
AMT_A_CORRECTED = "650"
AMT_B_VOID = "300"
AMT_B_KEEP = "250"
NAME_A = "دکترالفبراوو"
NAME_B = "دکتربچارلی"

FAILURES = []
PAGE_ERRORS = []


def note(kind, message):
    print(f"::{kind}::{message}", flush=True)


def check(label, ok, detail=""):
    tag = "PASS" if ok else "FAIL"
    note("notice" if ok else "error", f"[browser-consent] {tag} {label} {detail}".strip())
    if not ok:
        FAILURES.append(label)
    return ok


def norm(text):
    fa = "۰۱۲۳۴۵۶۷۸۹"
    ar = "٠١٢٣٤٥٦٧٨٩"
    out = []
    for ch in text or "":
        if ch in fa:
            out.append(str(fa.index(ch)))
        elif ch in ar:
            out.append(str(ar.index(ch)))
        elif ch in " ,٬‌‍\u200c":
            continue
        else:
            out.append(ch)
    return "".join(out)


def shot(page, name):
    path = os.path.join(OUT, name + ".png")
    try:
        page.screenshot(path=path, animations="disabled", timeout=60000)
    except Exception as exc:  # noqa: BLE001 - screenshot failure is reported, not fatal here
        note("error", f"[browser-consent] screenshot failed {name}: {exc}")
    return path


def body_norm(page):
    try:
        return norm(page.evaluate("() => document.body ? document.body.innerText : ''"))
    except Exception:
        return ""


def overflow_ok(page):
    try:
        dims = page.evaluate(
            "() => ({sw: document.documentElement.scrollWidth, iw: window.innerWidth})"
        )
        return dims["sw"] <= dims["iw"] + 1, f"scrollWidth={dims['sw']} innerWidth={dims['iw']}"
    except Exception as exc:  # noqa: BLE001
        return False, f"overflow probe failed: {exc}"


def login(page, user, password, tag):
    page.goto(BASE + "/wp-login.php", wait_until="commit", timeout=90000)
    page.wait_for_selector("#user_login", timeout=90000)
    page.fill("#user_login", user)
    page.fill("#user_pass", password)
    page.click("#wp-submit")
    page.wait_for_timeout(4000)
    note("notice", f"[browser-consent] logged in {tag} url={page.url}")


def wait_tbody_loaded(page, timeout_s=60):
    """True once the payments table shows rows instead of the loading text."""
    deadline = time.time() + timeout_s
    while time.time() < deadline:
        state = page.evaluate(
            """() => {
                const tb = document.getElementById('cpms-fin-payments-tbody');
                if (!tb) return {rows: -1, text: ''};
                return {rows: tb.querySelectorAll('tr').length, text: tb.innerText};
            }"""
        )
        if state["rows"] > 1 or (state["rows"] == 1 and "بارگذاری" not in state["text"]):
            return True
        page.wait_for_timeout(3000)
    return False


def dialog_answer(page, value):
    page.wait_for_selector(".cpms-dialog__input", timeout=60000)
    page.fill(".cpms-dialog__input", value)
    page.click(".cpms-dialog__btn--primary")
    page.wait_for_timeout(3000)


def wait_notice(page, fragment, timeout_s=60):
    needle = norm(fragment)
    deadline = time.time() + timeout_s
    while time.time() < deadline:
        text = page.evaluate(
            "() => { const n = document.getElementById('cpms-fin-notice'); return n ? n.innerText : ''; }"
        )
        if needle in norm(text):
            return True
        page.wait_for_timeout(2500)
    return False


def open_invoice_modal(page, balance_marker):
    """Open the invoice detail modal for the row carrying balance_marker."""
    page.click('a[data-tab="balances"]')
    page.wait_for_selector("button[data-inv]", timeout=60000)
    clicked = page.evaluate(
        """(marker) => {
            const rows = [...document.querySelectorAll('#cpms-fin-balances-tbody tr')];
            for (const row of rows) {
                const btn = row.querySelector('button[data-inv]');
                if (!btn) continue;
                let tx = row.innerText.replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/,/g, '');
                if (tx.includes(marker)) { btn.click(); return true; }
            }
            return false;
        }""",
        balance_marker,
    )
    if not clicked:
        return False
    page.wait_for_selector('#cpms-fin-inv-body button[data-pact]', timeout=60000)
    return True


def modal_act(page, pact, amount):
    return page.evaluate(
        """([pact, amount]) => {
            const btns = [...document.querySelectorAll('#cpms-fin-inv-body button[data-pact="' + pact + '"]')];
            for (const btn of btns) {
                const row = btn.closest('tr');
                let tx = row ? row.innerText : '';
                tx = tx.replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).replace(/,/g, '');
                if (tx.includes(amount)) { btn.click(); return true; }
            }
            return false;
        }""",
        [pact, amount],
    )


def modal_norm(page):
    return norm(
        page.evaluate(
            "() => { const e = document.getElementById('cpms-fin-inv-body'); return e ? e.innerText : ''; }"
        )
    )


def close_modal(page):
    page.evaluate(
        "() => { const b = document.getElementById('cpms-fin-inv-close'); if (b) b.click(); }"
    )
    page.wait_for_timeout(2000)


def item_a(browser, width, height):
    tag_w = f"a-w{width}"
    actx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
    apage = actx.new_page()
    summary_rec = {}

    def on_request(req):
        if "finance/summary" in req.url:
            summary_rec["started"] = time.time()

    def on_response(resp):
        if "finance/summary" in resp.url:
            started = summary_rec.get("started", time.time())
            summary_rec["status"] = resp.status
            summary_rec["duration_s"] = round(time.time() - started, 1)

    apage.on("request", on_request)
    apage.on("response", on_response)
    apage.on("pageerror", lambda e: PAGE_ERRORS.append(str(e)[:200]))

    login(apage, CMGR_USER, CMGR_PASS, "clinic-manager")
    apage.goto(BASE + "/wp-admin/admin.php?apage=cpms-finance", wait_until="commit", timeout=90000)
    loaded = wait_tbody_loaded(apage, 60)
    detail = f"summary_status={summary_rec.get('status')} summary_secs={summary_rec.get('duration_s')} pageerrors={len(PAGE_ERRORS)}"
    if not check(f"{tag_w} finance dashboard payments loaded", loaded, detail):
        shot(apage, f"itemA_finance_stuck_{width}")
        actx.close()
        return
    note("notice", f"[browser-consent] {tag_w} summary request {detail}")

    before = body_norm(apage)
    check(f"{tag_w} amounts before: 700/300/250 visible",
          AMT_A_BEFORE in before and AMT_B_VOID in before and AMT_B_KEEP in before)
    shot(apage, f"itemA_finance_before_{width}")
    if width == 390:
        ok, dims = overflow_ok(apage)
        check(f"{tag_w} no horizontal overflow", ok, dims)

    # Correct Doctor A payment 700 -> 650 (invoice balance 500 row).
    if check(f"{tag_w} open Doctor A invoice", open_invoice_modal(apage, "500")):
        if check(f"{tag_w} correct button for 700", modal_act(apage, "correct", AMT_A_BEFORE)):
            dialog_answer(apage, "اصلاح مبلغ در آزمون مرورگر ۱۷۹")
            dialog_answer(apage, AMT_A_CORRECTED)
            check(f"{tag_w} correct notice shown", wait_notice(apage, "مبلغ پرداخت اصلاح شد"))
            check(f"{tag_w} corrected amount 650 in modal", AMT_A_CORRECTED in modal_norm(apage))
            shot(apage, f"itemA_after_correct_{width}")
        close_modal(apage)

    # Void Doctor B payment 300 (invoice balance 200 row).
    if check(f"{tag_w} open Doctor B invoice", open_invoice_modal(apage, "200")):
        if check(f"{tag_w} void button for 300", modal_act(apage, "void", AMT_B_VOID)):
            dialog_answer(apage, "ابطال در آزمون مرورگر ۱۷۹")
            check(f"{tag_w} void notice shown", wait_notice(apage, "پرداخت ابطال شد"))
            shot(apage, f"itemA_after_void_{width}")
        close_modal(apage)
    actx.close()


def finance_amounts(page, label):
    loaded = wait_tbody_loaded(page, 60)
    return loaded


def submit_totals(cpage):
    """Submit the building totals form; return normalized result text or ''."""
    try:
        cpage.wait_for_selector('form[data-b1=totals]', timeout=90000)
    except Exception:  # noqa: BLE001
        return None
    with cpage.expect_navigation(timeout=90000):
        cpage.evaluate(
            "() => { const f = document.querySelector('form[data-b1=totals]'); f.querySelector('button').click(); }"
        )
    cpage.wait_for_timeout(5000)
    return body_norm(cpage)


def item_c_off(browser, width, height):
    """Building manager totals with Doctor A consent off (seed default)."""
    tag_w = f"c-w{width}-off"
    cctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
    cpage = cctx.new_page()
    login(cpage, BMGR_USER, BMGR_PASS, "building-manager")
    cpage.goto(
        BASE + "/wp-admin/admin.php?cpage=cpms-organizations&section=building",
        wait_until="commit", timeout=90000,
    )
    result = submit_totals(cpage)
    check(f"{tag_w} totals form submitted", result is not None, f"url={cpage.url}")
    shot(cpage, f"itemC_totals_off_{width}")
    if result is None:
        return cctx, cpage
    check(f"{tag_w} totals net label shown", "خالصدریافتی" in result)
    check(f"{tag_w} hidden-data note present", "نمایشدادهنمی‌شود" in result)
    check(f"{tag_w} both doctor names in note", NAME_A in result and NAME_B in result)
    check(f"{tag_w} no doctor amounts in result",
          AMT_A_CORRECTED not in result and AMT_B_KEEP not in result)
    if width == 390:
        ok, dims = overflow_ok(cpage)
        check(f"{tag_w} no horizontal overflow", ok, dims)
    return cctx, cpage


def item_b(browser, width, height, doctor_ctx_page, phase):
    """Dual-role finance + reports for one consent phase (doctor bpage toggles consent)."""
    tag_w = f"b-w{width}-{phase}"
    if doctor_ctx_page is None:
        bctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
        bpage = bctx.new_page()
        login(bpage, DUAL_USER, DUAL_PASS, "dual-manager")
        pair = (bctx, bpage)
    else:
        bctx, bpage = doctor_ctx_page
    bpage.goto(BASE + "/wp-admin/admin.php?bpage=cpms-finance", wait_until="commit", timeout=90000)
    loaded = finance_amounts(bpage, tag_w)
    body = body_norm(bpage)
    shot(bpage, f"itemB_finance_{phase}_{width}")
    if check(f"{tag_w} finance dashboard loaded", loaded):
        check(f"{tag_w} Doctor B kept amount 250 hidden", AMT_B_KEEP not in body)
        check(f"{tag_w} Doctor B void amount 300 hidden", AMT_B_VOID not in body)
        if phase == "off":
            check(f"{tag_w} Doctor A corrected amount hidden while consent off",
                  AMT_A_CORRECTED not in body)
        else:
            check(f"{tag_w} Doctor A corrected amount visible while consent on",
                  AMT_A_CORRECTED in body)
    if width == 390:
        ok, dims = overflow_ok(bpage)
        check(f"{tag_w} finance no horizontal overflow", ok, dims)

    bpage.goto(BASE + "/wp-admin/admin.php?bpage=cpms-reports", wait_until="commit", timeout=90000)
    bpage.wait_for_timeout(6000)
    bpage.evaluate(
        """() => {
            const sels = [...document.querySelectorAll('select')];
            for (const s of sels) {
                const opt = [...s.options].find(o => /revenue/.test(o.value));
                if (opt) { s.value = opt.value; s.dispatchEvent(new Event('change', {bubbles: true})); return; }
            }
        }"""
    )
    bpage.evaluate(
        """() => {
            const btns = [...document.querySelectorAll('button, input[type=submit]')];
            const b = btns.find(x => /تهیه|اجرا|نمایش/.test(x.innerText || x.value || ''));
            if (b) b.click();
        }"""
    )
    bpage.wait_for_timeout(10000)
    rep = body_norm(bpage)
    shot(bpage, f"itemB_reports_{phase}_{width}")
    refusal = "دسترسیلازم" in rep and "ندارید" in rep
    a_only_run = AMT_A_CORRECTED in rep
    if phase == "off":
        check(f"{tag_w} reports refused with readable Persian text", refusal, f"refusal={refusal}")
    else:
        check(f"{tag_w} reports: refusal text or Doctor-A-only figures",
              refusal or a_only_run, f"refusal={refusal} a_only={a_only_run}")
    check(f"{tag_w} reports: Doctor B amount hidden", AMT_B_KEEP not in rep)
    if width == 390:
        ok, dims = overflow_ok(bpage)
        check(f"{tag_w} reports no horizontal overflow", ok, dims)
    return pair


def doctor_consent_on(browser, width, height):
    dctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
    dpage = dctx.new_page()
    login(dpage, DOCA_USER, DOCA_PASS, "doctor-a")
    portal = f"{BASE}/?page_id={STAFF_PORTAL_ID}" if STAFF_PORTAL_ID else f"{BASE}/?page_id=6"
    dpage.goto(portal, wait_until="commit", timeout=90000)
    dpage.wait_for_selector("#cpms-bfc-toggle", timeout=90000)
    if not dpage.locator("#cpms-bfc-toggle").is_checked():
        dpage.locator("#cpms-bfc-toggle").click()
        dpage.click("#cpms-bfc-save")
        dpage.wait_for_timeout(4000)
    on = dpage.locator("#cpms-bfc-toggle").is_checked()
    check(f"doctor-w{width} consent switched on", bool(on))
    if width == 390:
        shot(dpage, f"itemD_doctor_on_{width}")
        ok, dims = overflow_ok(dpage)
        check(f"doctor-w{width} no horizontal overflow", ok, dims)
    dctx.close()


def main():
    os.makedirs(OUT, exist_ok=True)
    viewports = [(1280, 800), (390, 844)]
    with sync_playwright() as browser:
        for width, height in viewports:
            item_a(browser, width, height)
            bmgr_ctx, bmgr_page = item_c_off(browser, width, height)
            dual_pair = item_b(browser, width, height, None, "off")
            doctor_consent_on(browser, width, height)
            # Consent is on now: building totals count Doctor A only.
            bmgr_page.reload(wait_until="commit", timeout=90000)
            bmgr_page.wait_for_timeout(6000)
            result_on = submit_totals(bmgr_page)
            check(f"c-w{width}-on totals form submitted", result_on is not None)
            shot(bmgr_page, f"itemC_totals_on_{width}")
            if result_on is not None:
                check(f"c-w{width}-on Doctor A amount counted (650)", AMT_A_CORRECTED in result_on)
                check(f"c-w{width}-on Doctor B name only in note", NAME_B in result_on and NAME_A not in result_on)
                check(f"c-w{width}-on Doctor B amount hidden", AMT_B_KEEP not in result_on)
            if width == 390:
                ok, dims = overflow_ok(bmgr_page)
                check(f"c-w{width}-on no horizontal overflow", ok, dims)
            bmgr_ctx.close()
            item_b(browser, width, height, dual_pair, "on")
            dual_pair[0].close()
    summary = {"failures": FAILURES, "pageerrors": PAGE_ERRORS}
    with open(os.path.join(OUT, "browser-consent-results.json"), "w", encoding="utf-8") as fh:
        json.dump(summary, fh, ensure_ascii=False, indent=1)
    if FAILURES:
        note("error", f"[browser-consent] FAILED checks: {', '.join(FAILURES)}")
        return 1
    note("notice", "[browser-consent] PASSED checks")
    return 0


if __name__ == "__main__":
    sys.exit(main())
