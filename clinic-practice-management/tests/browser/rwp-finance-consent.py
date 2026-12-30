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
  E. (182) Secretary: debt search by MRN, per-patient total debt and the
     clinic-wide open-debt stat, date-filter invariance of both totals,
     payment dates in the invoice drawer, earlier debt of the patient
     shown in the invoice drawer and in the reception visit drawer.
  F. (182) Secretary: corrects an earlier-day wrong amount (140 -> 110)
     and voids an earlier-day payment (180); amounts checked before and
     after. Runs once at 1280; the 390 pass verifies the stored result.
  G. (182) Clinic manager: reads invoice details with no collect form,
     no refund button and no invoice-issue button.
  H. (182) Clinic manager refuses a pending doctor cooperation request
     in clinic settings; the settings screen stays readable Persian and
     the request leaves the pending list.

Each result prints one workflow annotation (::notice / ::error). Any
failure exits nonzero. Screenshots land in OUT for the artifact upload.

Isolation contract (acceptance-isolation-check.py): one BrowserContext
per persona per viewport; login() receives a literal user per call site.
"""

import json
import os
import re
import sys
import time
from datetime import datetime, timedelta, timezone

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
SEC_USER = os.environ.get("FIN179_SEC_USER", "fin179_secretary")
SEC_PASS = os.environ.get("FIN179_SEC_PASS", "Acceptance-2026!")
CLINIC_ID = os.environ.get("FIN179_CLINIC_ID", "")

AMT_A_BEFORE = "700"
AMT_A_CORRECTED = "650"
AMT_B_VOID = "300"
AMT_B_KEEP = "250"
NAME_A = "دکترالفبراوو"
NAME_B = "دکتربچارلی"
MRN = "M179-1"
PATIENT_NORM = "بیماربراوو"
AMT_C_BEFORE = "140"
AMT_C_CORRECTED = "110"
AMT_D_VOID = "180"
BAL_A_DONE = "550"
BAL_C_MUT = "260"
BAL_C_DONE = "290"
BAL_D_MUT = "140"
BAL_D_DONE = "320"
OTHERS_MUT = "600"
OTHERS_DONE = "780"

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


def wait_body_text(page, fragment, timeout_s=60):
    needle = norm(fragment)
    deadline = time.time() + timeout_s
    while time.time() < deadline:
        if needle in body_norm(page):
            return True
        page.wait_for_timeout(2500)
    return False


def wait_modal_text(page, fragment, timeout_s=60):
    needle = norm(fragment)
    deadline = time.time() + timeout_s
    while time.time() < deadline:
        if needle in modal_norm(page):
            return True
        page.wait_for_timeout(2500)
    return False


def stat_value(page, label_fragment):
    """Value text of the dashboard stat whose label contains label_fragment."""
    raw = page.evaluate(
        """(frag) => {
            const cards = [...document.querySelectorAll('#cpms-fin-stats .cpms-fin-stat')];
            for (const c of cards) {
                const span = c.querySelector('span');
                if (span && span.innerText.includes(frag)) {
                    const b = c.querySelector('b');
                    return b ? b.innerText : '';
                }
            }
            return '';
        }""",
        label_fragment,
    )
    return norm(raw)


def patient_total(page):
    """Per-patient total-debt figure from the balances group header."""
    raw = page.evaluate(
        """() => {
            const rows = [...document.querySelectorAll('#cpms-fin-balances-tbody tr')];
            for (const r of rows) {
                if (r.innerText.includes('جمع بدهی')) return r.innerText;
            }
            return '';
        }"""
    )
    m = re.search(r"جمعبدهی:([0-9]+)", norm(raw))
    return m.group(1) if m else ""


def section_norm(page, selector):
    raw = page.evaluate(
        "(sel) => { const e = document.querySelector(sel); return e ? e.innerText : ''; }",
        selector,
    )
    return norm(raw)


def tehran_days_ago(days):
    tz = timezone(timedelta(hours=3, minutes=30))
    return (datetime.now(tz) - timedelta(days=days)).date().isoformat()


def item_a(browser, width, height, mutate=True):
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
    if mutate:
        check(f"{tag_w} amounts before: 700/300/250 visible",
              AMT_A_BEFORE in before and AMT_B_VOID in before and AMT_B_KEEP in before)
    else:
        check(f"{tag_w} amounts after 1280 pass: 650/250 visible",
              AMT_A_CORRECTED in before and AMT_B_KEEP in before)
    shot(apage, f"itemA_finance_before_{width}")
    if width == 390:
        ok, dims = overflow_ok(apage)
        check(f"{tag_w} no horizontal overflow", ok, dims)

    if not mutate:
        actx.close()
        return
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


def doctor_consent_set(browser, width, height, want_on):
    dctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
    dpage = dctx.new_page()
    login(dpage, DOCA_USER, DOCA_PASS, "doctor-a")
    portal = f"{BASE}/?page_id={STAFF_PORTAL_ID}" if STAFF_PORTAL_ID else f"{BASE}/?page_id=6"
    dpage.goto(portal, wait_until="commit", timeout=90000)
    dpage.wait_for_selector("#cpms-bfc-toggle", timeout=90000)
    if bool(dpage.locator("#cpms-bfc-toggle").is_checked()) != want_on:
        dpage.locator("#cpms-bfc-toggle").click()
        dpage.click("#cpms-bfc-save")
        dpage.wait_for_timeout(4000)
    state_on = bool(dpage.locator("#cpms-bfc-toggle").is_checked())
    check(f"doctor-w{width} consent switched {'on' if want_on else 'off'}", state_on == want_on)
    if width == 390:
        shot(dpage, f"itemD_doctor_{'on' if want_on else 'off'}_{width}")
        ok, dims = overflow_ok(dpage)
        check(f"doctor-w{width} no horizontal overflow", ok, dims)
    dctx.close()


def item_e_secretary(browser, width, height):
    """Secretary debt screens: search, totals, date invariance, payment
    dates, earlier debt at payment and at reception (182a)."""
    tag_w = f"e-w{width}"
    sctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
    spage = sctx.new_page()
    login(spage, SEC_USER, SEC_PASS, "secretary")
    spage.goto(BASE + "/wp-admin/admin.php?epage=cpms-finance", wait_until="commit", timeout=90000)
    check(f"{tag_w} secretary finance dashboard loaded", wait_tbody_loaded(spage, 60))
    spage.click('a[data-tab="balances"]')
    spage.fill("#debt-q", MRN)
    spage.evaluate(
        "() => { const f = document.getElementById('debt-search'); if (f.requestSubmit) f.requestSubmit(); }"
    )
    spage.wait_for_timeout(6000)
    deadline = time.time() + 60
    while time.time() < deadline and not patient_total(spage):
        spage.wait_for_timeout(2500)
    tot_before = patient_total(spage)
    stat_before = stat_value(spage, "بدهی باز")
    check(f"{tag_w} patient total debt shown after MRN search", bool(tot_before), f"total={tot_before}")
    check(f"{tag_w} searched patient visible", PATIENT_NORM in body_norm(spage))
    check(f"{tag_w} open-debt stat matches patient total",
          stat_before == tot_before and bool(stat_before), f"stat={stat_before}")
    shot(spage, f"itemE_debts_{width}")
    # Date filter: earlier range must not move either total.
    cday = tehran_days_ago(3)
    spage.fill("#cpms-fin-from", cday)
    spage.fill("#cpms-fin-to", cday)
    spage.click("#cpms-fin-summary-btn")
    wait_tbody_loaded(spage, 30)
    spage.click('a[data-tab="balances"]')
    spage.wait_for_timeout(4000)
    tot_after = patient_total(spage)
    stat_after = stat_value(spage, "بدهی باز")
    check(f"{tag_w} patient total debt unchanged by date filter",
          tot_after == tot_before and bool(tot_before), f"before={tot_before} after={tot_after}")
    check(f"{tag_w} open-debt stat unchanged by date filter",
          stat_after == stat_before and bool(stat_before), f"before={stat_before} after={stat_after}")
    check(f"{tag_w} earlier-day amount 140 in dated range", AMT_C_BEFORE in body_norm(spage))
    shot(spage, f"itemE_dated_{width}")
    today = tehran_days_ago(0)
    spage.fill("#cpms-fin-from", today)
    spage.fill("#cpms-fin-to", today)
    spage.click("#cpms-fin-summary-btn")
    spage.wait_for_timeout(4000)
    # Payment dates on the earlier-day invoice drawer.
    bal_c = BAL_C_MUT if width == 1280 else BAL_C_DONE
    amt_c = AMT_C_BEFORE if width == 1280 else AMT_C_CORRECTED
    if check(f"{tag_w} open earlier-day invoice C", open_invoice_modal(spage, bal_c)):
        mtext = modal_norm(spage)
        check(f"{tag_w} payment dates column in drawer", "تاریخپرداخت" in mtext)
        check(f"{tag_w} Jalali payment date rendered",
              re.search(r"[0-9]{4}/[0-9]{2}/[0-9]{2}", mtext) is not None)
        check(f"{tag_w} earlier-day amount in drawer", amt_c in mtext)
        shot(spage, f"itemE_invoiceC_{width}")
        close_modal(spage)
    # Earlier debt at payment: invoice A drawer prepends the other invoices total.
    others = OTHERS_MUT if width == 1280 else OTHERS_DONE
    if check(f"{tag_w} open invoice A for earlier debt", open_invoice_modal(spage, BAL_A_DONE)):
        check(f"{tag_w} earlier-debt line in drawer", wait_modal_text(spage, "مانده سایر فاکتورهای بیمار"))
        check(f"{tag_w} earlier debt figure {others}", others in modal_norm(spage))
        shot(spage, f"itemE_earlier_at_payment_{width}")
        close_modal(spage)
    # Earlier debt at reception: queue visit drawer for today's visit A.
    if CLINIC_ID:
        qurl = BASE + f"/wp-admin/admin.php?epage=cpms-queue&clinic_id={CLINIC_ID}"
    else:
        qurl = BASE + "/wp-admin/admin.php?epage=cpms-queue"
    spage.goto(qurl, wait_until="commit", timeout=90000)
    spage.wait_for_timeout(8000)
    opened = spage.evaluate(
        """() => {
            const b = document.querySelector('button[data-act="open"]');
            if (b) { b.click(); return true; }
            const links = [...document.querySelectorAll('a')];
            const l = links.find(x => (x.innerText || '').includes('مطب براوو'));
            if (l) { l.click(); return 'clinic'; }
            return false;
        }"""
    )
    if opened == "clinic":
        spage.wait_for_timeout(8000)
        opened = spage.evaluate(
            "() => { const b = document.querySelector('button[data-act=open]'); if (b) { b.click(); return true; } return false; }"
        )
    check(f"{tag_w} reception visit drawer opened", opened is True)
    if opened:
        check(f"{tag_w} earlier-debt line at reception",
              wait_body_text(spage, "مانده سایر فاکتورهای بیمار"))
        check(f"{tag_w} reception earlier debt figure {others}", others in body_norm(spage))
        shot(spage, f"itemE_reception_{width}")
    if width == 390:
        ok, dims = overflow_ok(spage)
        check(f"{tag_w} debt screens no horizontal overflow", ok, dims)
    return sctx, spage


def item_f_secretary_actions(browser, width, height, pair):
    """Secretary corrects an earlier-day amount and voids an earlier-day
    payment (182b). Mutations run at 1280; 390 verifies stored results."""
    tag_w = f"f-w{width}"
    sctx, spage = pair
    spage.goto(BASE + "/wp-admin/admin.php?fpage=cpms-finance", wait_until="commit", timeout=90000)
    wait_tbody_loaded(spage, 60)
    if width == 1280:
        if check(f"{tag_w} open invoice C for correct", open_invoice_modal(spage, BAL_C_MUT)):
            if check(f"{tag_w} correct button for earlier-day 140",
                     modal_act(spage, "correct", AMT_C_BEFORE)):
                dialog_answer(spage, "اصلاح مبلغ در آزمون مرورگر ۱۸۲")
                dialog_answer(spage, AMT_C_CORRECTED)
                check(f"{tag_w} correct notice shown", wait_notice(spage, "مبلغ پرداخت اصلاح شد"))
            close_modal(spage)
        if check(f"{tag_w} reopen invoice C after correct", open_invoice_modal(spage, BAL_C_DONE)):
            check(f"{tag_w} corrected amount 110 stored", AMT_C_CORRECTED in modal_norm(spage))
            shot(spage, f"itemF_after_correct_{width}")
            close_modal(spage)
        if check(f"{tag_w} open invoice D for void", open_invoice_modal(spage, BAL_D_MUT)):
            if check(f"{tag_w} void button for earlier-day 180",
                     modal_act(spage, "void", AMT_D_VOID)):
                dialog_answer(spage, "ابطال در آزمون مرورگر ۱۸۲")
                check(f"{tag_w} void notice shown", wait_notice(spage, "پرداخت ابطال شد"))
            close_modal(spage)
        if check(f"{tag_w} reopen invoice D after void", open_invoice_modal(spage, BAL_D_DONE)):
            check(f"{tag_w} voided marker in drawer", "ابطالشده" in modal_norm(spage))
            shot(spage, f"itemF_after_void_{width}")
            close_modal(spage)
    else:
        if check(f"{tag_w} open corrected invoice C", open_invoice_modal(spage, BAL_C_DONE)):
            check(f"{tag_w} corrected amount 110 stored", AMT_C_CORRECTED in modal_norm(spage))
            close_modal(spage)
        if check(f"{tag_w} open voided invoice D", open_invoice_modal(spage, BAL_D_DONE)):
            check(f"{tag_w} voided marker in drawer", "ابطالشده" in modal_norm(spage))
            close_modal(spage)
    if width == 390:
        ok, dims = overflow_ok(spage)
        check(f"{tag_w} no horizontal overflow", ok, dims)
    sctx.close()


def item_g_manager_readonly(browser, width, height):
    """Clinic manager reads invoices with no collect, issue or refund
    action (182c)."""
    tag_w = f"g-w{width}"
    mctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
    mpage = mctx.new_page()
    login(mpage, CMGR_USER, CMGR_PASS, "clinic-manager")
    mpage.goto(BASE + "/wp-admin/admin.php?gpage=cpms-finance", wait_until="commit", timeout=90000)
    check(f"{tag_w} manager finance loaded", wait_tbody_loaded(mpage, 60))
    mpage.evaluate(
        "() => { const a = document.querySelector('a[data-tab=\"awaiting\"]'); if (a) a.click(); }"
    )
    mpage.wait_for_timeout(6000)
    issue_count = mpage.evaluate(
        "() => document.querySelectorAll('#cpms-fin-awaiting-tbody button[data-act=\"issue\"]').length"
    )
    check(f"{tag_w} no invoice-issue button for manager", issue_count == 0, f"count={issue_count}")
    shot(mpage, f"itemG_awaiting_{width}")
    if check(f"{tag_w} manager opens invoice A", open_invoice_modal(mpage, BAL_A_DONE)):
        mtext = modal_norm(mpage)
        check(f"{tag_w} manager reads balance line", "باقیمانده" in mtext)
        counts = mpage.evaluate(
            """() => ({
                pay: document.querySelectorAll('#cpms-fin-inv-body #cpms-fin-pay-submit').length,
                refund: document.querySelectorAll('#cpms-fin-inv-body button[data-pact="refund"]').length,
            })"""
        )
        check(f"{tag_w} no collect form in drawer", counts["pay"] == 0, f"count={counts['pay']}")
        check(f"{tag_w} no refund button in drawer", counts["refund"] == 0, f"count={counts['refund']}")
        shot(mpage, f"itemG_manager_invoice_{width}")
        if width == 390:
            ok, dims = overflow_ok(mpage)
            check(f"{tag_w} drawer no horizontal overflow", ok, dims)
        close_modal(mpage)
    mctx.close()


def item_h_doctor_request_refusal(browser, width, height):
    """Clinic manager refuses a pending doctor cooperation request in
    clinic settings (182d). Refusal runs at 1280; 390 checks the result."""
    tag_w = f"h-w{width}"
    rctx = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")
    rpage = rctx.new_page()
    login(rpage, CMGR_USER, CMGR_PASS, "clinic-manager")
    if CLINIC_ID:
        surl = BASE + f"/wp-admin/admin.php?hpage=cpms-settings&tab=general&clinic_id={CLINIC_ID}"
    else:
        surl = BASE + "/wp-admin/admin.php?hpage=cpms-settings&tab=general"
    rpage.goto(surl, wait_until="commit", timeout=90000)
    found = False
    try:
        rpage.wait_for_selector("#b1-settings", timeout=60000)
        found = True
    except Exception:  # noqa: BLE001
        found = False
    if not check(f"{tag_w} building section in clinic settings", found, f"url={rpage.url}"):
        shot(rpage, f"itemH_settings_missing_{width}")
        rctx.close()
        return
    if width == 1280:
        sec = section_norm(rpage, "#b1-settings")
        check(f"{tag_w} pending doctor request listed", NAME_B in sec and "پزشک" in sec)
        clicked = rpage.evaluate(
            """() => {
                const f = document.querySelector('#b1-settings form[data-b1="reject"]');
                if (!f) return false;
                f.querySelector('button').click();
                return true;
            }"""
        )
        check(f"{tag_w} reject form clicked", bool(clicked))
        rpage.wait_for_timeout(8000)
        try:
            rpage.wait_for_selector("#b1-settings", timeout=60000)
        except Exception:  # noqa: BLE001
            pass
        sec_after = section_norm(rpage, "#b1-settings")
        check(f"{tag_w} request left pending list", NAME_B not in sec_after)
        check(f"{tag_w} readable Persian result heading", "دسترسیمدیرساختمان" in sec_after)
    else:
        sec = section_norm(rpage, "#b1-settings")
        check(f"{tag_w} request absent after refusal", NAME_B not in sec)
        check(f"{tag_w} readable Persian result heading", "دسترسیمدیرساختمان" in sec)
    shot(rpage, f"itemH_settings_{width}")
    if width == 390:
        ok, dims = overflow_ok(rpage)
        check(f"{tag_w} no horizontal overflow", ok, dims)
    rctx.close()


def main():
    os.makedirs(OUT, exist_ok=True)
    viewports = [(1280, 800), (390, 844)]
    with sync_playwright() as browser:
        for width, height in viewports:
            item_a(browser, width, height, mutate=(width == 1280))
            bmgr_ctx, bmgr_page = item_c_off(browser, width, height)
            dual_pair = item_b(browser, width, height, None, "off")
            doctor_consent_set(browser, width, height, True)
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
            doctor_consent_set(browser, width, height, False)
            sec_pair = item_e_secretary(browser, width, height)
            item_f_secretary_actions(browser, width, height, sec_pair)
            item_g_manager_readonly(browser, width, height)
            item_h_doctor_request_refusal(browser, width, height)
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
