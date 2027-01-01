#!/usr/bin/env python3
"""Real-browser proof for CPMS-20261224-219 (refund dialog, 1280 + 390).

Against the live WordPress fixture of the Browser finance consent job:
  * a double click produces one POST, one Idempotency-Key and one refund;
  * a failed request (network abort or a lost 200 replaced by 502) shows the
    Persian check-before-retry message; the retry reuses the same key and
    produces one refund;
  * no plugin-owned browser page error is recorded.

Env: BASE (WP_URL), WP_DIR, FIN179_CLINIC_ID, OUT. Exit code is non-zero when a
check fails. The 1280 and 390 passes each use their own two payments.
"""

import json
import os
import re
import subprocess
import sys

from playwright.sync_api import sync_playwright

BIN_DIR = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", "bin"))
if BIN_DIR not in sys.path:
    sys.path.insert(0, BIN_DIR)

from cpms_page_error_watch import attach as attach_error_watch
from cpms_page_error_watch import report as report_page_errors

BASE = os.environ.get("BASE", "http://localhost:8080").rstrip("/")
WP_DIR = os.environ.get("WP_DIR", "/home/runner/rwp")
OUT = os.environ.get("OUT", "/tmp/acc/browser-refund-dialog-219")
CLINIC_ID = int(os.environ.get("FIN179_CLINIC_ID", "0"))
USER = os.environ.get("FIN219_USER", "fin219_refunder")
PASSWORD = os.environ.get("FIN219_PASS", "Acceptance-2026!")
INVOICE_NUMBER = "INV219-A"
AMOUNT = 300000
PERSIAN_HINT = "وضعیت پرداخت را بررسی کنید"
SUCCESS = "بازپرداخت ثبت شد"

RESULTS = []
PAGE_ERRORS = []
CURRENT_WIDTH = 0
CURRENT_STEP = "setup"
REFUND_URL = re.compile(r"/refund(?:\?|$)")


def note(kind, message):
    text = str(message).replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")[:1000]
    print(f"::{kind}::{text}", flush=True)


def check(label, condition, detail=""):
    ok = bool(condition)
    suffix = (" :: " + str(detail)[:300]) if detail else ""
    print(f"[refund-dialog-219] {'PASS' if ok else 'FAIL'} w{CURRENT_WIDTH} {label}{suffix}", flush=True)
    RESULTS.append({"width": CURRENT_WIDTH, "label": label, "status": "PASS" if ok else "FAIL", "detail": str(detail)[:300]})
    if not ok:
        note("error", f"[refund-dialog-219] FAIL w{CURRENT_WIDTH} {label}{suffix}")
    return ok


def wp_eval(code):
    res = subprocess.run(
        ["wp", "eval", code, f"--path={WP_DIR}", "--allow-root"],
        capture_output=True, text=True, timeout=120,
    )
    if res.returncode != 0:
        raise RuntimeError("wp eval failed rc=%s: %s" % (res.returncode, res.stderr[:400]))
    return res.stdout


def db_state():
    code = (
        "global $wpdb; "
        "$p = $wpdb->get_results(\"SELECT id, payment_number, refunded_amount, status FROM {$wpdb->prefix}cpms_payments "
        "WHERE payment_number LIKE 'PAY219-%' ORDER BY payment_number\", ARRAY_A); "
        "$c = $wpdb->get_results(\"SELECT idempotency_key, payment_id, amount FROM {$wpdb->prefix}cpms_refunds\", ARRAY_A); "
        "echo 'DB219 ' . json_encode(array('payments' => $p, 'claims' => $c));"
    )
    match = re.search(r"DB219 (\{.*\})", wp_eval(code))
    if not match:
        raise RuntimeError("DB219 marker missing")
    return json.loads(match.group(1))


def payment_id(number):
    state = db_state()
    for row in state["payments"]:
        if row["payment_number"] == number:
            return int(row["id"])
    raise RuntimeError("seeded payment missing: " + number)


def state_for(pid):
    state = db_state()
    row = next((r for r in state["payments"] if int(r["id"]) == pid), None)
    claims = [c for c in state["claims"] if int(c["payment_id"]) == pid]
    refunded = float(row["refunded_amount"]) if row else -1.0
    return refunded, claims


def finance_url():
    url = BASE + "/wp-admin/admin.php?page=cpms-finance"
    if CLINIC_ID:
        url += f"&clinic_id={CLINIC_ID}"
    return url


def login(page):
    page.goto(BASE + "/wp-login.php", wait_until="domcontentloaded", timeout=90000)
    page.fill("#user_login", USER)
    page.fill("#user_pass", PASSWORD)
    with page.expect_navigation(wait_until="domcontentloaded", timeout=90000):
        page.click("#wp-submit")
    return "wp-login.php" not in page.url and page.locator("#user_login").count() == 0


def open_invoice(page):
    page.goto(finance_url(), wait_until="domcontentloaded", timeout=90000)
    page.wait_for_function("() => window.CPMS_FIN && document.getElementById('cpms-fin-balances-tbody')", timeout=90000)
    page.click('a[data-tab="balances"]')
    # The invoice id is read from the button whose row shows INV219-A.
    page.wait_for_function(
        """(number) => {
            const body = document.getElementById('cpms-fin-balances-tbody');
            return body && body.innerText.includes(number);
        }""",
        arg=INVOICE_NUMBER,
        timeout=90000,
    )
    row = page.locator('#cpms-fin-balances-tbody tr').filter(has_text=INVOICE_NUMBER).first
    detail = row.locator("button[data-inv]")
    detail.wait_for(state="visible", timeout=90000)
    detail.click()
    page.wait_for_function(
        """(number) => {
            const drawer = document.getElementById('cpms-fin-inv');
            const title = document.getElementById('cpms-fin-inv-title');
            const body = document.getElementById('cpms-fin-inv-body');
            return drawer && title && body && getComputedStyle(drawer).display !== 'none'
                && title.innerText.includes(number) && body.innerText.includes('باقیمانده');
        }""",
        arg=INVOICE_NUMBER,
        timeout=90000,
    )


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


def answer_refund_dialog(page):
    wait_dialog_message(page, "دلیل بازپرداخت")
    fill_dialog(page, "دلیل پذیرش ۲۱۹")
    wait_dialog_message(page, "مبلغ بازپرداخت")
    fill_dialog(page, str(AMOUNT))


def wait_notice(page, fragment):
    page.wait_for_function(
        """(fragment) => {
            const el = document.getElementById('cpms-fin-notice');
            return el && el.style.display !== 'none' && el.textContent.includes(fragment);
        }""",
        arg=fragment,
        timeout=60000,
    )


def shot(page, name):
    try:
        page.screenshot(path=os.path.join(OUT, f"{name}-w{CURRENT_WIDTH}.png"), animations="disabled", timeout=60000)
    except Exception as exc:  # noqa: BLE001
        print(f"[refund-dialog-219] screenshot {name}: {exc}", flush=True)


def record_requests(page, posts):
    def on_request(request):
        if request.method == "POST" and REFUND_URL.search(request.url):
            posts.append({"url": request.url, "key": request.headers.get("idempotency-key", "")})
    page.on("request", on_request)
    return on_request


def scenario(page, width, label, number, mode):
    global CURRENT_STEP
    CURRENT_STEP = f"w{width} {label} {mode}"
    pid = payment_id(number)
    refunded_before, claims_before = state_for(pid)
    check(f"{label} clean before", refunded_before == 0.0 and not claims_before,
          f"refunded={refunded_before} claims={len(claims_before)}")

    open_invoice(page)
    note("notice", f"[refund-dialog-219] w{width} {label} invoice opened")
    button = page.locator(f'#cpms-fin-inv-body button[data-pact="refund"][data-id="{pid}"]')
    check(f"{label} refund button", button.count() == 1, f"count={button.count()}")
    posts = []
    listener = record_requests(page, posts)
    state = {"lost": 0}
    route_handler = None
    try:
        if mode == "network":
            def route_handler(route, request):
                if request.method == "POST" and state["lost"] == 0:
                    state["lost"] += 1
                    route.abort("failed")
                else:
                    route.continue_()
            page.route(REFUND_URL, route_handler)
        elif mode == "lost-response":
            def route_handler(route, request):
                if request.method == "POST" and state["lost"] == 0:
                    state["lost"] += 1
                    route.fetch()  # the server performs the refund
                    route.fulfill(status=502, content_type="application/json",
                                  body='{"code":"CLINIC_BAD_GATEWAY","message":"پاسخ دریافت نشد"}')
                else:
                    route.continue_()
            page.route(REFUND_URL, route_handler)

        if mode == "double":
            # A REAL mouse double-click on the trigger. Its second physical
            # click arrives where the just-opened dialog overlay now sits; keep
            # the overlay non-interactive for those two events only so the test
            # measures the refund handler's own lock rather than the shared
            # dialog's backdrop-cancel behavior. Pointer behavior is restored
            # before the dialog controls are driven.
            overlay_style = page.add_style_tag(content=".cpms-dialog-overlay{pointer-events:none !important}")
            try:
                button.dblclick(timeout=60000)
            finally:
                overlay_style.evaluate("(node) => node.remove()")
            note("notice", f"[refund-dialog-219] w{width} {label} double click sent")
            dialog_count = page.locator(".cpms-modal[role=dialog]").count()
            check(f"{label} refund button disabled during confirmation", button.is_disabled(),
                  f"dialogs={dialog_count}")
            answer_refund_dialog(page)
            note("notice", f"[refund-dialog-219] w{width} {label} dialog answered posts={len(posts)}")
        else:
            button.click(timeout=60000)
            answer_refund_dialog(page)
            note("notice", f"[refund-dialog-219] w{width} {label} first dialog answered posts={len(posts)}")
            wait_notice(page, PERSIAN_HINT)
            notice_text = page.locator("#cpms-fin-notice").inner_text()
            check(f"{label} Persian check-before-retry notice", PERSIAN_HINT in notice_text, notice_text[:200])
            shot(page, f"{label}-error")
            page.unroute(REFUND_URL, route_handler)
            route_handler = None
            button = page.locator(f'#cpms-fin-inv-body button[data-pact="refund"][data-id="{pid}"]')
            button.click(timeout=60000)
            answer_refund_dialog(page)

        wait_notice(page, SUCCESS)
        note("notice", f"[refund-dialog-219] w{width} {label} success notice posts={len(posts)}")
        shot(page, f"{label}-success")
        expected_posts = 1 if mode == "double" else 2
        check(f"{label} POST count", len(posts) == expected_posts, f"posts={len(posts)} expected={expected_posts}")
        keys = {p["key"] for p in posts}
        check(f"{label} one Idempotency-Key per intent", len(keys) == 1 and bool(posts[0]["key"]), str(keys))
        refunded_after, claims_after = state_for(pid)
        check(f"{label} one refund of {AMOUNT}", refunded_after == float(AMOUNT), f"refunded={refunded_after}")
        check(f"{label} one claim row", len(claims_after) == 1, f"claims={len(claims_after)}")
        if claims_after:
            check(f"{label} claim amount", float(claims_after[0]["amount"]) == float(AMOUNT), str(claims_after[0]))
    finally:
        page.remove_listener("request", listener)
        if route_handler is not None:
            try:
                page.unroute(REFUND_URL, route_handler)
            except Exception:  # noqa: BLE001
                pass


def main():
    global CURRENT_WIDTH, CURRENT_STEP
    os.makedirs(OUT, exist_ok=True)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True)
        try:
            for width, height, scenarios in (
                (1280, 800, (("A1", "double"), ("A2", "lost-response"))),
                (390, 844, (("A3", "double"), ("A4", "network"))),
            ):
                CURRENT_WIDTH = width
                CURRENT_STEP = f"w{width} session setup"
                context = browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR", reduced_motion="reduce")
                page = context.new_page()
                attach_error_watch(page, PAGE_ERRORS, context=lambda: {"width": width, "step": CURRENT_STEP, "user": USER})
                try:
                    if not check(f"w{width} login", login(page)):
                        continue
                    for suffix, mode in scenarios:
                        number = "PAY219-" + suffix
                        label = f"{number} {mode}"
                        try:
                            scenario(page, width, label, number, mode)
                        except Exception as exc:  # noqa: BLE001
                            dialog_text = ""
                            notice_text = ""
                            try:
                                dialog_text = page.locator("#cpms-dialog-message").inner_text(timeout=2000)
                                notice_text = page.locator("#cpms-fin-notice").inner_text(timeout=2000)
                            except Exception:  # noqa: BLE001
                                pass
                            note("error", f"[refund-dialog-219] harness w{width} {label}: {type(exc).__name__}: {exc} url={page.url} dialog={dialog_text[:120]} notice={notice_text[:120]}")
                            check(f"{label} harness", False, f"{type(exc).__name__}: {exc}")
                    if width == 390:
                        dims = page.evaluate("() => ({scroll: document.documentElement.scrollWidth, viewport: window.innerWidth})")
                        check("w390 no horizontal overflow", dims["scroll"] <= dims["viewport"] + 1, str(dims))
                finally:
                    context.close()
        finally:
            browser.close()
    # The shared watch classifies by SOURCE: plugin-owned errors fail, other
    # sources are INFO. The simulated request failures deliberately produce
    # console error lines (ERR_FAILED, 502) from the WordPress index route;
    # those are the intercepted requests themselves, not a product defect.
    for line in report_page_errors(PAGE_ERRORS, "refund-dialog-219"):
        check("browser plugin page errors", False, line)
    with open(os.path.join(OUT, "refund-dialog-results.json"), "w", encoding="utf-8") as handle:
        json.dump({"results": RESULTS, "pageerrors": PAGE_ERRORS}, handle, ensure_ascii=False, indent=1)
    failures = [r for r in RESULTS if r["status"] == "FAIL"]
    if failures:
        print("[refund-dialog-219] FAILED checks: " + ", ".join(r["label"] for r in failures), flush=True)
        return 1
    print("[refund-dialog-219] PASSED checks", flush=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
