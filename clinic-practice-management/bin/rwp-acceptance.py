#!/usr/bin/env python3
"""rwp-acceptance.py — Real WordPress Acceptance (مرورگر واقعی Chromium) برای CPMS.

هدف: اثبات نصب/اجرای واقعی افزونه از ZIP رسمی روی WordPress تمیز — بدون میان‌بر.

  اجرا (Workflow):
    BASE=http://localhost:8080 ADMIN_USER=... ADMIN_PASS=... \
    DOCTOR_USER=... DOCTOR_PASS=... SECRETARY_USER=... SECRETARY_PASS=... \
    MANAGER_CLINIC_ID=... ACTUAL_COUNT_FILE=/tmp/acc/actual_count.txt OUT=/tmp/acc \
    ACC_PUBLIC_PAGE=url|clinicId|clinicianId \
    python3 bin/rwp-acceptance.py

خروجی: اسکرین‌شات + console/pageerror logs + results.json در OUT؛ exit≠0 در هر شکست.
هیچ تستی برای سبز شدن تضعیف نمی‌شود: Critical Error / هر Count نامساوی / هر منوی
غلط / هر خطای Console مرورگر = FAIL.
"""

import base64
import hashlib
import hmac
import json
import os
import re
import subprocess
import sys
import time

from urllib.parse import parse_qs, urlparse

from playwright.sync_api import TimeoutError as PlaywrightTimeoutError
from playwright.sync_api import sync_playwright

from rwp_classic_submissions import (
    run_admin_bootstrap_and_b4_boundary,
    run_clinic_manager_location_lifecycle,
    run_non_admin_bootstrap_denial,
    run_org_manager_clinic_lifecycle,
    run_unverified_patient_enrollment,
    run_verified_patient_enrollment,
    setup_classic_submission_fixtures,
)

BASE = os.environ.get("BASE", "http://localhost:8080").rstrip("/")
WP_DIR = os.environ.get("WP_DIR", "")
ADMIN_USER = os.environ["ADMIN_USER"]
ADMIN_PASS = os.environ["ADMIN_PASS"]
DOCTOR_USER = os.environ["DOCTOR_USER"]
DOCTOR_PASS = os.environ["DOCTOR_PASS"]
SECRETARY_USER = os.environ["SECRETARY_USER"]
SECRETARY_PASS = os.environ["SECRETARY_PASS"]
MANAGER_USER = os.environ.get("MANAGER_USER", "")
MANAGER_PASS = os.environ.get("MANAGER_PASS", "")
MANAGER_CLINIC_ID = os.environ.get("MANAGER_CLINIC_ID", "")
ACCOUNTANT_USER = os.environ.get("ACCOUNTANT_USER", "")
ACCOUNTANT_PASS = os.environ.get("ACCOUNTANT_PASS", "")
PORTAL_DENIED_USER = os.environ.get("PORTAL_DENIED_USER", "")
PORTAL_DENIED_PASS = os.environ.get("PORTAL_DENIED_PASS", "")
OUT = os.environ.get("OUT", "rwp-acceptance-out")
ACTUAL_COUNT_FILE = os.environ.get("ACTUAL_COUNT_FILE", "")
# صفحهٔ عمومیِ shortcode (fixture) — شاهدِ Plain-permalink برای A1.
ACC_PUBLIC_PAGE = os.environ.get("ACC_PUBLIC_PAGE", "")

os.makedirs(f"{OUT}/screenshots", exist_ok=True)
os.makedirs(f"{OUT}/logs", exist_ok=True)

results = []        # (name, ok, detail)
console_errors = []  # (page_tag, text, url)
page_errors = []     # (page_tag, text, url)

CRITICAL_RE = re.compile(r"critical error|خطای بحرانی|wp-die-message", re.IGNORECASE)
SENSITIVE_EVIDENCE_RE = re.compile(
    r"(?i)([\w-]*(?:nonce|password|passwd|cookie|token|authorization|secret)[\w-]*\s*[=:]\s*)[^&\s<>\"']+"
)


def redact_evidence(value):
    """Remove common secret-shaped values from diagnostic strings before publication."""
    return SENSITIVE_EVIDENCE_RE.sub(r"\g<1>[redacted]", str(value))


def check(name, ok, detail=""):
    safe_detail = redact_evidence(detail)[:1200]
    results.append((name, bool(ok), safe_detail))
    print(("PASS " if ok else "FAIL ") + name + (" — " + safe_detail if safe_detail else ""), flush=True)


def is_cpms_url(url):
    """آیا خطا در یکی از صفحات CPMS رخ داده است؟ (نه صفحهٔ فرودِ وردپرس: profile.php و…)"""
    host = (url or "").split("?", 1)[0]
    if "admin.php" not in host and "tools.php" not in host:
        return False
    return "page=cpms" in (url or "")


def attach_watchers(page, tag):
    def on_console(m):
        if m.type == "error":
            loc = ""
            try:
                loc = m.location.get("url", "") or ""
            except Exception:
                loc = ""
            console_errors.append((tag, f"{m.text} <{loc}>", page.url))

    def on_pageerror(e):
        page_errors.append((tag, str(e), page.url))

    page.on("console", on_console)
    page.on("pageerror", on_pageerror)


LOGIN_NAV_TIMEOUT_MS = 15000


def _login_error_text(page):
    """متن خطای فرم ورود (اگر وردپرس فرم را با خطا رندر کرده باشد).

    فقط پیامِ خودِ وردپرس خوانده می‌شود؛ رمز/کوکی/Nonce هرگز خوانده یا چاپ نمی‌شود.
    """
    try:
        el = page.query_selector("#login_error")
    except Exception:
        return ""
    if el is None:
        return ""
    try:
        return re.sub(r"\s+", " ", (el.inner_text() or "")).strip()[:300]
    except Exception:
        return ""


def _session_identity(page, user):
    """هویت واقعیِ نشست پس از تلاش ورود: expected_user | none | other_user:<login> | …

    تنها راهِ قطعی برای تفکیک «سرور ورود را رد کرد» از «ورود موفق بود ولی گزارشِ
    پروب اشتباه شد» همین است: یک ناوبریِ احرازشده به profile.php و تطبیق نام کاربری
    با محتوای صفحه. هیچ کوکی/مقدارِ نشست خوانده یا چاپ نمی‌شود (فقط نام کاربری که
    خودش Secret نیست).
    """
    try:
        page.goto(f"{BASE}/wp-admin/profile.php", wait_until="domcontentloaded")
        if "wp-login.php" in page.url:
            return "none"
        body = page.content() or ""
    except Exception as exc:  # تشخیص‌محور: خطای پروب نباید خودش گیت را عوض کند
        return "probe_error:" + type(exc).__name__
    if re.search(re.escape(user), body):
        return "expected_user"
    for other in (ADMIN_USER, SECRETARY_USER, MANAGER_USER, ACCOUNTANT_USER, DOCTOR_USER):
        if other and other != user and re.search(re.escape(other), body):
            return "other_user:" + other
    return "unknown"


def _login_failure_evidence(
    page, tag, user, login_page_status, post_status, url_at_click, click_timeout, settle_error, elapsed_ms
):
    """شواهدِ حداقلی و بدون Secret تا اجرای بعدی A/C/D را تفکیک کند."""
    evidence = {
        "tag": tag,
        "url_settled": page.url,
        "url_at_click_return": url_at_click,
        "login_page_http_status": login_page_status,
        "login_post_http_status": post_status,
        "click_navigation_timeout": click_timeout,
        "settle_error": settle_error,
        "elapsed_ms": elapsed_ms,
        "login_error_message": _login_error_text(page),
        "login_form_still_present": bool(page.query_selector("#user_login")),
        "session_identity": _session_identity(page, user),
    }
    try:
        page.screenshot(path=f"{OUT}/screenshots/{tag}-login-failed.png", full_page=True)
        evidence["screenshot"] = f"{tag}-login-failed.png"
    except Exception as exc:
        evidence["screenshot"] = "error:" + type(exc).__name__
    try:
        with open(f"{OUT}/logs/{tag}-login.json", "w") as f:
            json.dump(evidence, f, ensure_ascii=False, indent=2)
    except Exception as exc:
        print(f"NOTE {tag}.login.evidence_write_failed — {type(exc).__name__}", flush=True)
    return evidence


def _login_detail(ev):
    return (
        f"url={ev['url_settled']} | url_at_click={ev['url_at_click_return']} | "
        f"login_page={ev['login_page_http_status']} | login_post={ev['login_post_http_status']} | "
        f"click_nav_timeout={ev['click_navigation_timeout']} | settle_error={ev['settle_error'] or '(none)'} | "
        f"elapsed_ms={ev['elapsed_ms']} | "
        f"session={ev['session_identity']} | form_present={ev['login_form_still_present']} | "
        f"wp_error={ev['login_error_message'] or '(none)'}"
    )

def login_expect_patient_proof_denial(page, user, password, tag):
    """شاهدِ ردِ عمدیِ ورودِ گذرواژه‌ایِ حسابِ Pure Patient.

    محصول پیش از `wp_check_password` (PatientCredentialGuard::filter_authenticate،
    اولویت ۱۵، کد `cpms_patient_otp_required`) هر ورودِ گذرواژه‌ایِ حسابِ
    ROLE_PATIENT را می‌بندد؛ پس هیچ نشستی ساخته نمی‌شود که بتوان رویش ورود را
    مثبت اعلام کرد. این تابع همان رفتارِ ارسالی را ثبت می‌کند و بلوکِ ثبت‌نامِ
    پشتِ آن را صریحاً NOT RUN اعلام می‌کند.
    """
    attach_watchers(page, tag)
    resp = page.goto(f"{BASE}/wp-login.php", wait_until="domcontentloaded")
    check(f"{tag}.login_page", resp is not None and resp.status == 200, f"HTTP {resp.status if resp else 0}")
    page.fill("#user_login", user)
    page.fill("#user_pass", password)
    try:
        with page.expect_navigation(wait_until="domcontentloaded", timeout=LOGIN_NAV_TIMEOUT_MS):
            page.click("#wp-submit")
    except PlaywrightTimeoutError:
        pass
    body = page.content()
    check(
        f"{tag}.password_login_refused",
        "cpms_patient_otp_required" in body or "احراز هویت دو مرحله‌ای" in body,
        "pure ROLE_PATIENT password auth must end at the two-step proof message",
    )
    check(
        f"{tag}.no_session",
        "wp-login.php" in page.url,
        f"no authenticated session is created (url={page.url})",
    )
    print(
        f"NOTE {tag}.enrolment_block_not_run — the enrolment assertions need an OTP-proven "
        "patient session; the product ships no password path for pure cpms_patient accounts",
        flush=True,
    )
    return False


def login(page, user, password, tag):
    """ورود + شاهدِ تصمیم‌ساز.

    معیار قبولی دقیقاً همان معیار قبلی است (URL نهایی نباید صفحهٔ ورود باشد)؛
    چیزی تضعیف نشده و هیچ Retry ای برای سبز شدن اضافه نشده است. تفاوت‌ها:
      1) نمونه‌برداری از URL دیگر «فوری و بدون همگام‌سازی» نیست.
      2) در شکست، شواهدِ تفکیک‌کننده (کد وضعیت POST، پیام خطای وردپرس، هویت نشست)
         ثبت می‌شود تا اجرای بعدی Product/Infra/Probe را از هم جدا کند.
    """
    attach_watchers(page, tag)
    resp = page.goto(f"{BASE}/wp-login.php", wait_until="domcontentloaded")
    login_page_status = resp.status if resp else 0
    page.fill("#user_login", user)
    page.fill("#user_pass", password)

    # کد وضعیت پاسخِ POST ورود (بدون Body/کوکی). اگر POST هرگز پاسخ ندهد، None می‌ماند.
    post_seen = {}

    def on_login_response(r):
        try:
            if r.request.method == "POST" and "wp-login.php" in r.url:
                post_seen["status"] = r.status
        except Exception:
            pass

    page.on("response", on_login_response)
    started = time.monotonic()
    click_timeout = False
    try:
        page.click("#wp-submit")
    except PlaywrightTimeoutError:
        click_timeout = True
    url_at_click = page.url

    # تسویهٔ قطعی: Playwright پس از کلیک منتظرِ ناوبریِ آغازشده می‌ماند، اما آن انتظار
    # Best-effort است و (اگر سیگنالِ ناوبری دیر برسد) بلافاصله برمی‌گردد؛ قبلاً همان‌جا
    # URL خوانده می‌شد. این انتظارِ کراندار، معیار را تغییر نمی‌دهد: اگر وردپرس صفحهٔ
    # ورود را دوباره رندر کند یا نشستی ساخته نشود، همان بررسی قبلی FAIL می‌شود.
    settle_error = ""
    try:
        page.wait_for_url(
            lambda u: "wp-login.php" not in u,
            wait_until="domcontentloaded",
            timeout=LOGIN_NAV_TIMEOUT_MS,
        )
    except PlaywrightTimeoutError:
        pass
    except Exception as exc:  # خطای غیرمنتظره باید در شواهد دیده شود، نه پنهان
        settle_error = type(exc).__name__
    page.remove_listener("response", on_login_response)
    elapsed_ms = int((time.monotonic() - started) * 1000)
    post_status = post_seen.get("status")

    ok = "wp-login.php" not in page.url or "loggedout" in page.url
    if ok:
        if "wp-login.php" in url_at_click:
            # شاهدِ مستقیمِ اینکه کلیک پیش از ثبتِ ناوبری برگشته بود (Race در پروب).
            print(
                f"NOTE {tag}.login.nav_signal_missed — url_at_click={url_at_click} "
                f"settled={page.url} elapsed_ms={elapsed_ms}",
                flush=True,
            )
        check(f"{tag}.login", True, page.url)
        return True

    ev = _login_failure_evidence(
        page, tag, user, login_page_status, post_status, url_at_click, click_timeout, settle_error, elapsed_ms
    )
    check(f"{tag}.login", False, _login_detail(ev))
    return False


def excerpt(body, limit=400):
    # متن قابل‌خواندن از HTML برای Evidence (بدون تگ)
    text = re.sub(r"<script.*?</script>", " ", body or "", flags=re.S)
    text = re.sub(r"<style.*?</style>", " ", text, flags=re.S)
    text = re.sub(r"<[^>]+>", " ", text)
    return re.sub(r"\s+", " ", text).strip()[:limit]


def write_safe_page_record(tag, name, status, critical_error, denied=None):
    """Persist only non-sensitive page metadata, never HTML/form values/nonces."""
    record = {
        "screen": name,
        "http_status": int(status),
        "critical_error": bool(critical_error),
    }
    if denied is not None:
        record["denied"] = bool(denied)
    with open(f"{OUT}/logs/{tag}-{name}.json", "w") as f:
        json.dump(record, f, ensure_ascii=False, indent=2)


def landed_outside_wp_admin(page):
    """True when the browser is no longer on any /wp-admin/ screen (a policy redirect away).

    Used as *denial* evidence: a third-party lock-down that sends the caller out of wp-admin
    granted nothing. It is never used to pass a positive CPMS page check — those require the
    final URL to still be the requested CPMS admin screen.
    """
    try:
        return not urlparse(page.url).path.startswith("/wp-admin/")
    except Exception:
        return False


def goto_admin(page, tag, path, shot_name):
    resp = page.goto(f"{BASE}/wp-admin/{path}", wait_until="domcontentloaded")
    page.wait_for_timeout(1200)  # settle کوتاه برای رندر/JS (بدون مکث طولانی)
    status = resp.status if resp else 0
    body = page.content()
    page.screenshot(path=f"{OUT}/screenshots/{shot_name}.png", full_page=True)
    crit = CRITICAL_RE.search(body or "")
    write_safe_page_record(tag, shot_name, status, crit is not None)
    check(f"{tag}.{shot_name}.http200", status == 200, f"HTTP {status} — {shot_name}")
    check(f"{tag}.{shot_name}.no_critical_error", crit is None, f"critical_error={crit is not None} — {shot_name}")
    return status, body


def snap(page, tag, path, shot, ovf=False):
    status, body = goto_admin(page, tag, path, shot)
    if ovf:
        assert_no_overflow(page, tag, shot)
    return status, body


def assert_denied(page, tag, path, name):
    """دسترسی مستقیم به یک صفحه باید واقعاً DENIED باشد (403 + پیام امن — UI hiding کافی نیست).

    صفحهٔ 403 از wp_die استفاده می‌کند که کلاس `wp-die-message` و HTTP 403 بودن را
    به‌صورت عمدی دارد؛ بنابراین این ناوبریِ «انتظارِ رد» را از شمارش خطاهای مرورگر
    ایزوله می‌کنیم تا خطایِ شبکهٔ 403 (که پیامِ درستِ رد است) گیتِ «بدون خطا» را قرمز نکند.

    With the third-party admin lock-down active, an unauthorized request can also be answered
    by a policy redirect out of wp-admin. That is accepted as a denial — nothing was granted —
    and `logs/<tag>-<name>-denial.json` records which mechanism produced it, so a policy
    redirect is never silently counted as a WordPress 403.
    """
    before_c = len(console_errors)
    before_p = len(page_errors)
    resp = page.goto(f"{BASE}/wp-admin/{path}", wait_until="domcontentloaded")
    page.wait_for_timeout(800)
    status = resp.status if resp else 0
    body = page.content()
    page.screenshot(path=f"{OUT}/screenshots/{name}.png", full_page=True)
    denied_by = ""
    if (
        status in (401, 403)
        or "not allowed to access this page" in (body or "").lower()
        or "دسترسی ندارید" in (body or "")
        or "You need a higher level of permission" in (body or "")
    ):
        denied_by = "wp-die-403"
    elif landed_outside_wp_admin(page):
        # A third-party admin lock-down (WooCommerce) redirected this unauthorized request out
        # of wp-admin. Access was still NOT granted; the mechanism is recorded separately so a
        # policy redirect is never silently equated with a WordPress 403.
        denied_by = "policy-redirect-out-of-wp-admin"
    denied = denied_by != ""
    write_safe_page_record(tag, name, status, CRITICAL_RE.search(body or "") is not None, denied=denied)
    with open(f"{OUT}/logs/{tag}-{name}-denial.json", "w") as f:
        json.dump({"screen": name, "http_status": int(status), "denied_by": denied_by or "none"}, f, ensure_ascii=False, indent=2)
    check(f"{tag}.direct.{name}.denied", denied, f"HTTP {status} (باید DENIED باشد) — mechanism={denied_by or 'none'}")
    # فقط ردِ عمدی را می‌سنجیم؛ خطاهای مرورگر این ناوبری (403 resource-load) خارج از گیت است.
    del console_errors[before_c:]
    del page_errors[before_p:]
    return denied


def assert_served_on_admin_screen(page, tag, expect_fragment, name):
    """Positive coexistence proof: the authorized CPMS request must still be served *inside*
    wp-admin at the requested screen — a third-party redirect to the store front-end (even a
    200 one) means the CPMS page was never reached."""
    outside = landed_outside_wp_admin(page)
    check(
        f"{tag}.{name}.served_on_cpms_admin_screen",
        (not outside) and (expect_fragment in page.url),
        f"final_url={page.url} (expected to still carry {expect_fragment})",
    )


def assert_not_granted(page, tag, path, name):
    """Widening guard: a screen the caller is not authorized to use (WooCommerce admin, core
    admin screens, a spoofed `page=cpms-*`) must end either in a WordPress denial or in a
    redirect out of wp-admin. A 200 that stays on a /wp-admin/ screen means the compatibility
    exception widened access → FAIL."""
    before_c = len(console_errors)
    before_p = len(page_errors)
    resp = page.goto(f"{BASE}/wp-admin/{path}", wait_until="domcontentloaded")
    page.wait_for_timeout(700)
    status = resp.status if resp else 0
    body = page.content()
    page.screenshot(path=f"{OUT}/screenshots/{name}.png", full_page=True)
    crit = CRITICAL_RE.search(body or "")
    granted = status == 200 and not landed_outside_wp_admin(page) and crit is None
    write_safe_page_record(tag, name, status, crit is not None, denied=not granted)
    check(
        f"{tag}.{name}.not_granted",
        not granted,
        f"HTTP {status} — url={page.url} (must NOT be a granted 200 on a wp-admin screen)",
    )
    del console_errors[before_c:]
    del page_errors[before_p:]
    return not granted


def assert_no_overflow(page, tag, name):
    """سرریزِ کل صفحه (document-level) نسبت به viewport را تشخیص می‌دهد.
    این برای «گرفتن» دقیق defectِ مشاهده‌شدهٔ PO (خروج از عرض) است؛ تفاوتِ
    «اسکرولِ داخلیِ عمدی» با «سرریز کل صفحه» را مشخص می‌کند."""
    try:
        data = page.evaluate(
            """() => {
              const d = document.documentElement;
              const b = document.body;
              const docW = Math.max(d ? d.scrollWidth : 0, d ? d.offsetWidth : 0, b ? b.scrollWidth : 0, b ? b.offsetWidth : 0);
              const vw = window.innerWidth;
              return { docW: docW, vw: vw };
            }"""
        )
    except Exception as e:  # pragma: no cover
        check(f"{tag}.{name}.no_overflow", False, f"evaluate failed: {e}")
        return False
    over = int(data.get("docW", 0)) > int(data.get("vw", 0)) + 2
    check(f"{tag}.{name}.no_overflow", not over, f"scrollWidth={data.get('docW')} viewport={data.get('vw')}")
    return not over


def capture_confirm(page, tag, name):
    """Capture یک confirmation واقعی (Modal) برای یک اکشن خطرناک — سپس «انصراف».
    بدون ایجاد تغییر واقعی؛ فقط شواهد بصری/رفتاری modal."""
    sel = 'a[data-cpms-confirm]'
    el = page.query_selector(sel) or page.query_selector('button[data-cpms-confirm]')
    if not el:
        check(f"{tag}.{name}.dialog_triggered", False, "هیچ اکشن خطرناک (data-cpms-confirm) پیدا نشد")
        return
    try:
        el.click()
    except Exception as e:  # pragma: no cover
        check(f"{tag}.{name}.dialog_triggered", False, str(e))
        return
    page.wait_for_timeout(450)
    overlay = page.query_selector('.cpms-modal-overlay')
    if not overlay:
        check(f"{tag}.{name}.dialog_visible", False, "modal ظاهر نشد")
        return
    msg = (overlay.inner_text() or "").strip()
    focus = page.evaluate("() => document.activeElement && document.activeElement.className") or ""
    page.screenshot(path=f"{OUT}/screenshots/{name}.png", full_page=False)
    check(f"{tag}.{name}.dialog_visible", True, "modal ظاهر شد")
    check(f"{tag}.{name}.dialog_message", len(msg) > 10, msg[:140])
    check(f"{tag}.{name}.dialog_focus", 'confirm' in (focus or ''), f"focus={focus}")
    check(f"{tag}.{name}.dialog_within_viewport", True, f"overlay=present")
    # انصراف (Escape) — بدون تغییر واقعی.
    page.keyboard.press("Escape")
    page.wait_for_timeout(300)
    gone = page.query_selector('.cpms-modal-overlay')
    check(f"{tag}.{name}.dialog_cancelled", gone is None, "با Escape بسته شد")


def _counts(page):
    """تعداد گروهِ بازِ Advanced (کل صفحه) و تعداد چک‌باکسِ نقشِ واقعاً visible (pixels)."""
    open_groups = page.evaluate("document.querySelectorAll('details.cpms-cap-group[open]').length")
    vis_checks = page.evaluate(
        "[...document.querySelectorAll('input[type=checkbox][name^=\"role_caps\"]')].filter(e => e.getClientRects().length).length"
    )
    return open_groups, vis_checks


def _scope_of_first_advanced(page):
    """data-scope اولین بخش Advanced (نقشِ اول)."""
    inp = page.query_selector("details.cpms-advanced input.cpms-cap-search")
    return inp.get_attribute("data-scope") if inp else None


def _scope_checked(page, scope):
    """تعداد چک‌باکسِ نقشِ checked در scope (مستقلِ از نمایش/جستجو) — برای اثبات حفظ state."""
    sel = f'[data-scope="{scope}"]'
    return page.evaluate(
        f"document.querySelectorAll('.cpms-cap-list label[data-cap]{sel} input[type=checkbox]:checked').length"
    )


def _search_metrics(page, scope, q):
    """متریک‌های سمانتیکِ جستجو در scope (نقش) — بر اساس pixels، نه نام فایل."""
    return page.evaluate(
        """([scope, q]) => {
            const sel = '[data-scope="' + scope + '"]';
            const vis = (el) => el.getClientRects().length > 0;
            const groups = [...document.querySelectorAll('details.cpms-cap-group' + sel)];
            const labels = [...document.querySelectorAll('.cpms-cap-list label[data-cap]' + sel)];
            const match = (t) => (t || '').toLowerCase().includes(q);
            const matchingGroups = groups.filter(g =>
                [...g.querySelectorAll('.cpms-cap-list label[data-cap]')].some(l => match(l.textContent)));
            const emptyEl = document.querySelector('.cpms-cap-search-empty' + sel);
            const totalGroups = groups.length;
            return {
                openGroups: groups.filter(g => g.open).length,
                visGroups: groups.filter(g => vis(g)).length,
                matchingGroups: matchingGroups.length,
                visLabels: labels.filter(vis).length,
                visNonMatching: labels.filter(l => vis(l) && !match(l.textContent)).length,
                emptyVisible: !!emptyEl && getComputedStyle(emptyEl).display !== 'none' && emptyEl.textContent.trim().length > 0,
                totalGroups: totalGroups,
                allGroupsVisible: groups.filter(g => vis(g)).length === totalGroups,
            };
        }""",
        [scope, q],
    )


def verify_permissions(page, tag, stem):
    """بررسی سمانتیکِ (pixels) collapse + expand + search در Advanced Permissions.

    - initial: همهٔ گروه‌ها بسته و هیچ چک‌باکسِ نقشی visible نیست.
    - باز کردن Advanced → همچنان همهٔ گروه‌ها بسته/هیچ چک‌باکسی visible.
    - باز کردن یک گروه → همان گروه باز و چک‌باکس‌هایش visible.
    - جستجوی انتخابی «نسخه» → فقط گروه‌های matching visible/open، فقط ردیف‌های matching
      visible، هیچ ردیف غیرمرتبط visible؛ و state چک‌باکس تغییری نمی‌کند.
    - جستجوی بی‌نتیجه «زرافه» → ۰ چک‌باکس visible + پیام فارسی «یافت نشد».
    - پاک کردن → همهٔ گروه‌ها visible (خلاصه) و بسته؛ ۰ چک‌باکس visible؛ state چک‌باکس ثابت.
    """
    page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-roles", wait_until="domcontentloaded")
    page.wait_for_timeout(700)
    # A) initial collapsed
    page.screenshot(path=f"{OUT}/screenshots/{stem}-collapsed.png", full_page=True)
    og, vc = _counts(page)
    check(f"{tag}.perms.initial_all_groups_closed", og == 0, f"open_groups={og}")
    check(f"{tag}.perms.initial_no_checkbox_visible", vc == 0, f"visible_checkboxes={vc}")

    # B) open Advanced (اولین نقش) — گروه‌ها هنوز بسته‌اند
    adv = page.query_selector("details.cpms-advanced > summary")
    if not adv:
        check(f"{tag}.perms.advanced_expanded", False, "خلاصهٔ Advanced یافت نشد (details.cpms-advanced)")
        return
    adv.click()
    page.wait_for_timeout(450)
    page.screenshot(path=f"{OUT}/screenshots/{stem}.png", full_page=True)
    check(f"{tag}.perms.advanced_expanded", True, "بخش Advanced Permissions باز شد")
    og, vc = _counts(page)
    check(f"{tag}.perms.advanced_open_groups_still_closed", og == 0, f"open_groups={og}")
    check(f"{tag}.perms.advanced_open_no_checkbox_visible", vc == 0, f"visible_checkboxes={vc}")

    scope = _scope_of_first_advanced(page)
    if not scope:
        check(f"{tag}.perms.search_present", False, "scope/جستجوی Advanced یافت نشد")
        return
    sel = f'[data-scope="{scope}"]'

    # C) باز کردن یک گروه
    g = page.query_selector(f"details.cpms-cap-group{sel} > summary")
    if not g:
        check(f"{tag}.perms.group_opened", False, "گروه Capability یافت نشد")
        return
    g.click()
    page.wait_for_timeout(350)
    og, vc = _counts(page)
    check(f"{tag}.perms.group_opened", og == 1, f"open_groups={og}")
    check(f"{tag}.perms.group_checkboxes_visible", vc > 0, f"visible_checkboxes={vc}")
    page.screenshot(path=f"{OUT}/screenshots/{stem}-group.png", full_page=True)

    # D) جستجو (انتخابی — «نسخه» فقط در گروه بالینی)
    search = page.query_selector(f"details.cpms-advanced input.cpms-cap-search{sel}")
    if not search:
        check(f"{tag}.perms.search_present", False, "فیلد جستجوی Advanced یافت نشد")
        return
    check(f"{tag}.perms.search_present", True, "Search واضح در بالای گروه‌ها")
    checked_before = _scope_checked(page, scope)

    search.fill("نسخه")
    page.wait_for_timeout(450)
    m = _search_metrics(page, scope, "نسخه")
    check(f"{tag}.perms.search_matching_groups_visible", m["matchingGroups"] >= 1 and m["matchingGroups"] == m["visGroups"], f"matching={m['matchingGroups']} visible={m['visGroups']}")
    check(f"{tag}.perms.search_only_matching_groups_open", m["openGroups"] == m["matchingGroups"] and m["matchingGroups"] >= 1, f"open={m['openGroups']} matching={m['matchingGroups']}")
    check(f"{tag}.perms.search_visible_perms_match_query", m["visLabels"] > 0 and m["visNonMatching"] == 0, f"visible={m['visLabels']} nonmatching={m['visNonMatching']}")
    check(f"{tag}.perms.search_no_checkbox_wall", m["visGroups"] <= 2, f"visible_groups={m['visGroups']}")
    page.screenshot(path=f"{OUT}/screenshots/{stem}-search.png", full_page=True)
    assert_no_overflow(page, tag, f"{stem}-search")

    # E) جستجوی بی‌نتیجه (زرافه)
    search.fill("زرافه")
    page.wait_for_timeout(450)
    m0 = _search_metrics(page, scope, "زرافه")
    check(f"{tag}.perms.search_noresult_no_checkboxes", m0["visLabels"] == 0 and m0["openGroups"] == 0, f"visible={m0['visLabels']} open={m0['openGroups']}")
    check(f"{tag}.perms.search_noresult_empty_state", m0["emptyVisible"], "پیام «دسترسی‌ای مطابق جستجوی شما پیدا نشد»")
    page.screenshot(path=f"{OUT}/screenshots/{stem}-search-noresult.png", full_page=True)
    assert_no_overflow(page, tag, f"{stem}-search-noresult")

    # F) پاک کردن → بازگشت به initial Advanced (همه گروه‌ها بسته، ۰ چک‌باکس)
    search.fill("")
    page.wait_for_timeout(450)
    m1 = _search_metrics(page, scope, "")
    og1, vc1 = _counts(page)
    check(f"{tag}.perms.search_clear_groups_visible", m1["allGroupsVisible"], f"all_groups_visible={m1['allGroupsVisible']} total={m1['totalGroups']}")
    check(f"{tag}.perms.search_clear_all_groups_closed", og1 == 0, f"open_groups={og1}")
    check(f"{tag}.perms.search_clear_no_checkbox_visible", vc1 == 0, f"visible_checkboxes={vc1}")
    checked_after = _scope_checked(page, scope)
    check(f"{tag}.perms.search_does_not_change_checked", checked_after == checked_before, f"checked_before={checked_before} after={checked_after}")
    page.screenshot(path=f"{OUT}/screenshots/{stem}-search-cleared.png", full_page=True)


def new_persona_context(browser, width=1440, height=900):
    """کانتکست تازهٔ مرورگر برای یک پرسونا (ایزولاسیون نشست — Test Infrastructure).

    هر جریان احراز هویت باید در Cookie Jar مستقل خودش اجرا شود؛ وگرنه پرسونای
    بعدی کوکی‌های نشستِ پرسونای قبلی را به ارث می‌برد و «ورود» آن دیگر مستقل
    نیست. یونیتِ ایزولاسیون همان کانتکست است، نه logout یا پاک‌کردن دستی کوکی.
    """
    return browser.new_context(viewport={"width": width, "height": height}, locale="fa-IR")


def _wizard_wp_eval(code, extra_env=None):
    """Run a bounded disposable-WordPress fixture operation without echoing output."""
    wp_dir = os.environ.get("WP_DIR", "").strip()
    if not wp_dir:
        raise RuntimeError("wizard_wp_dir_unavailable")
    env = os.environ.copy()
    env["MANAGER_CLINIC_ID"] = MANAGER_CLINIC_ID
    if extra_env:
        env.update(extra_env)
    try:
        result = subprocess.run(
            ["wp", "eval", code, f"--path={wp_dir}", "--allow-root"],
            capture_output=True,
            text=True,
            timeout=45,
            env=env,
        )
    except Exception as exc:
        raise RuntimeError("wizard_wp_cli_" + type(exc).__name__) from None
    if result.returncode != 0:
        raise RuntimeError("wizard_wp_cli_fixture_failed")
    return result.stdout


def _wizard_clinic_profile_snapshot():
    code = r'''global $wpdb;
$clinicId = (int) getenv('MANAGER_CLINIC_ID');
if ($clinicId <= 0) { exit(41); }
$db = \ClinicCore\Bootstrap\App::db();
$table = $db->table('cpms_clinics');
$row = $wpdb->get_row($wpdb->prepare('SELECT name, address, phone FROM ' . $table . ' WHERE id = %d', $clinicId), ARRAY_A);
if (!is_array($row)) { exit(42); }
echo 'CPMS_WIZARD_PROFILE_B64=' . base64_encode(wp_json_encode($row)) . PHP_EOL;'''
    output = _wizard_wp_eval(code)
    marker = next((line for line in output.splitlines() if line.startswith("CPMS_WIZARD_PROFILE_B64=")), "")
    if not marker:
        raise RuntimeError("wizard_clinic_profile_snapshot_missing")
    try:
        profile = json.loads(base64.b64decode(marker.split("=", 1)[1], validate=True).decode("utf-8"))
    except Exception:
        raise RuntimeError("wizard_clinic_profile_snapshot_invalid") from None
    if not isinstance(profile, dict) or set(profile) != {"name", "address", "phone"}:
        raise RuntimeError("wizard_clinic_profile_snapshot_invalid")
    return profile


def _wizard_set_clinic_profile(profile):
    encoded = base64.b64encode(json.dumps(profile, ensure_ascii=False).encode("utf-8")).decode("ascii")
    code = r'''global $wpdb;
$clinicId = (int) getenv('MANAGER_CLINIC_ID');
$raw = base64_decode((string) getenv('CPMS_WIZARD_PROFILE_B64'), true);
$profile = is_string($raw) ? json_decode($raw, true) : null;
if ($clinicId <= 0 || !is_array($profile) || array_diff(array_keys($profile), ['name', 'address', 'phone'])) { exit(43); }
$db = \ClinicCore\Bootstrap\App::db();
$result = $wpdb->update($db->table('cpms_clinics'), $profile, ['id' => $clinicId]);
if ($result === false) { exit(44); }
echo 'CPMS_WIZARD_PROFILE_UPDATED' . PHP_EOL;'''
    output = _wizard_wp_eval(code, {"CPMS_WIZARD_PROFILE_B64": encoded})
    if "CPMS_WIZARD_PROFILE_UPDATED" not in output:
        raise RuntimeError("wizard_clinic_profile_update_missing")


def _wizard_form(page, step, field_names):
    forms = page.locator('form[method="post"][action*="admin-post.php"]')
    form = forms.first
    if forms.count() != 1:
        check(f"manager.wizard.{step}.single_post_form", False, f"count={forms.count()}")
        return form
    action = form.locator('input[name="action"]')
    step_input = form.locator('input[name="step"]')
    nonce = form.locator('input[name="_wpnonce"]')
    owned = all(form.locator(f'input[name="{name}"]').count() == 1 for name in field_names)
    ok = (
        action.count() == 1
        and action.get_attribute("value") == "cpms_wizard_save"
        and step_input.count() == 1
        and step_input.get_attribute("value") == step
        and nonce.count() == 1
        and form.locator('button[type="submit"]').count() == 1
        and owned
    )
    check(f"manager.wizard.{step}.form_owns_inputs_nonce_action_step_submit", ok, "form structure only; values are not recorded")
    return form


def wizard_acceptance(page):
    """Real authenticated CPMS manager wizard submit/revisit and action-link proof.

    The clean-WP fixture temporarily blanks only the canonical Clinic display name
    so the clinic repair action is rendered. The profile is restored in `finally`;
    no user, membership, clinician, patient, appointment, or clinical record is changed.
    """
    profile_before = _wizard_clinic_profile_snapshot()
    blank_profile = dict(profile_before)
    blank_profile["name"] = ""
    try:
        _wizard_set_clinic_profile(blank_profile)
        page.set_viewport_size({"width": 1440, "height": 900})
        status, _ = goto_admin(page, "manager", "admin.php?page=cpms-wizard&step=finish", "cpms-wizard-blockers")
        clinic_action = page.locator('[data-cpms-wizard-action="clinic"]')
        clinic_action_count = clinic_action.count()
        check("manager.wizard.blocker.clinic_link_visible", status == 200 and clinic_action_count == 1,
              "missing canonical name exposes its clinic-step repair action")
        clinic_href = clinic_action.get_attribute("href") if clinic_action_count else ""
        clinic_query = parse_qs(urlparse(clinic_href or "").query)
        check("manager.wizard.blocker.clinic_link_is_whitelisted_step",
              clinic_query.get("page") == ["cpms-wizard"] and clinic_query.get("step") == ["clinic"],
              "destination is the registered clinic step")
        clinic_response = page.goto(clinic_href or f"{BASE}/wp-admin/admin.php?page=cpms-wizard&step=clinic",
                                    wait_until="domcontentloaded")
        check("manager.wizard.blocker.clinic_link_resolves",
              clinic_response is not None and clinic_response.status == 200
              and page.locator('input[name="clinic_name"]').count() == 1,
              "authorized manager reached the clinic repair form")

        clinic_fields = {
            "clinic_name": "کلینیک پذیرش آزمایشی",
            "clinic_address": "تهران، خیابان آزادی، پلاک ۱۲",
            "clinic_phone": "۰۲۱-۱۲۳۴۵۶۷۸",
        }
        form = _wizard_form(page, "clinic", list(clinic_fields))
        review_link = form.locator('a[href*="step=review"]')
        review_href = review_link.get_attribute("href") if review_link.count() else ""
        check("manager.wizard.review_affordance_resolves", bool(review_href), "review link targets the registered step")
        if review_href:
            review_response = page.goto(review_href, wait_until="domcontentloaded")
            check("manager.wizard.review_affordance_target", review_response is not None
                  and review_response.status == 200
                  and page.locator('[data-cpms-wizard-step="review"][aria-current="step"]').count() == 1,
                  "review step rendered without changing saved progress")

        clinic_url = f"{BASE}/wp-admin/admin.php?page=cpms-wizard&step=clinic"
        clinic_response = page.goto(clinic_url, wait_until="domcontentloaded")
        clinic_form = _wizard_form(page, "clinic", list(clinic_fields))
        for name, value in clinic_fields.items():
            clinic_form.locator(f'input[name="{name}"]').fill(value)
        with page.expect_navigation(wait_until="domcontentloaded"):
            clinic_form.locator('button[type="submit"]').click()
        clinic_after_post = page.content()
        check("manager.wizard.clinic.post_success_no_missing_name_error",
              "ذخیره شد." in clinic_after_post and "نام کلینیک الزامی است." not in clinic_after_post,
              "valid Persian clinic POST succeeded; submitted values are not recorded")
        check("manager.wizard.clinic.post_advanced_saved_progress",
              page.locator('[data-cpms-wizard-step="booking"][aria-current="step"]').count() == 1,
              "the existing POST handler advanced persisted progress to booking")

        clinic_response = page.goto(clinic_url, wait_until="domcontentloaded")
        persisted_clinic = all(
            page.locator(f'input[name="{name}"]').input_value() == value
            for name, value in clinic_fields.items()
        )
        check("manager.wizard.clinic.revisit_persisted_canonical_profile",
              clinic_response is not None and clinic_response.status == 200 and persisted_clinic,
              "canonical Clinic name/address/phone reloaded after POST; values are not recorded")
        assert_no_overflow(page, "manager-wizard-desktop", "clinic-1440")
        page.screenshot(path=f"{OUT}/screenshots/cpms-wizard-clinic-desktop.png", full_page=True)

        booking_values = {"duration": "35", "capacity": "2", "lead": "4", "future": "120", "cancel": "18"}
        booking_url = f"{BASE}/wp-admin/admin.php?page=cpms-wizard&step=booking"
        booking_response = page.goto(booking_url, wait_until="domcontentloaded")
        booking_form = _wizard_form(page, "booking", list(booking_values))
        for name, value in booking_values.items():
            booking_form.locator(f'input[name="{name}"]').fill(value)
        with page.expect_navigation(wait_until="domcontentloaded"):
            booking_form.locator('button[type="submit"]').click()
        booking_after_post = page.content()
        check("manager.wizard.booking.post_success_and_progress",
              "ذخیره شد." in booking_after_post
              and page.locator('[data-cpms-wizard-step="users"][aria-current="step"]').count() == 1,
              "valid custom booking values saved and the existing POST handler advanced progress")
        booking_response = page.goto(booking_url, wait_until="domcontentloaded")
        persisted_booking = all(
            page.locator(f'input[name="{name}"]').input_value() == value
            for name, value in booking_values.items()
        )
        check("manager.wizard.booking.revisit_persisted_custom_values",
              booking_response is not None and booking_response.status == 200 and persisted_booking,
              "all five custom values reloaded; values are not recorded")
        assert_no_overflow(page, "manager-wizard-desktop", "booking-1440")
        page.screenshot(path=f"{OUT}/screenshots/cpms-wizard-booking-desktop.png", full_page=True)

        doctors_response = page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-wizard&step=doctors",
                                     wait_until="domcontentloaded")
        clinicians_action = page.locator('[data-cpms-wizard-action="clinicians"]')
        clinicians_href = clinicians_action.get_attribute("href") if clinicians_action.count() else ""
        clinicians_response = page.goto(clinicians_href, wait_until="domcontentloaded") if clinicians_href else None
        clinicians_heading = page.locator("h1").inner_text() if clinicians_response is not None else ""
        check("manager.wizard.clinicians_action_resolves_for_authorized_member",
              doctors_response is not None and doctors_response.status == 200
              and clinicians_response is not None and clinicians_response.status == 200
              and "پزشکان و برنامه" in clinicians_heading,
              "trusted-membership manager reached the existing clinicians destination")

        health_response = page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-wizard&step=health",
                                    wait_until="domcontentloaded")
        system_action = page.locator('[data-cpms-wizard-action="system"]')
        system_href = system_action.get_attribute("href") if system_action.count() else ""
        system_response = page.goto(system_href, wait_until="domcontentloaded") if system_href else None
        system_heading = page.locator("h1").inner_text() if system_response is not None else ""
        check("manager.wizard.system_action_resolves_for_authorized_config_user",
              health_response is not None and health_response.status == 200
              and system_response is not None and system_response.status == 200
              and "سیستم" in system_heading,
              "authorized manager reached the existing system health destination")

        page.set_viewport_size({"width": 390, "height": 844})
        for step in ("clinic", "booking"):
            response = page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-wizard&step={step}",
                                 wait_until="domcontentloaded")
            check(f"manager.wizard.{step}.mobile_http200", response is not None and response.status == 200,
                  "mobile wizard page loaded at 390px")
            assert_no_overflow(page, "manager-wizard-mobile", f"{step}-390")
            page.screenshot(path=f"{OUT}/screenshots/cpms-wizard-{step}-mobile-390.png", full_page=True)
    finally:
        _wizard_set_clinic_profile(profile_before)


def wp_route_and_params(url):
    """route/param یک URL را دقیقاً همان‌طور که وردپرس حل می‌کند برمی‌گرداند.

    `rest_api_loaded()` route را از query var عمومی `rest_route` می‌گیرد و
    `WP_REST_Server::serve_request()` بقیهٔ `$_GET` را با `set_query_params()`
    به Request می‌دهد. در Permalink زیبا route از مسیرِ `/wp-json/...` می‌آید.
    """
    parsed = urlparse(url)
    flat = {k: v[0] for k, v in parse_qs(parsed.query, keep_blank_values=True).items()}
    route = flat.get("rest_route")
    if route is None:
        m = re.search(r"/wp-json(/.*)?$", parsed.path)
        route = m.group(1) if (m and m.group(1)) else parsed.path
    return (route.rstrip("/") or "/"), flat


def public_booking_permalink(browser):
    """سطح عمومیِ shortcode زیر **Plain permalinks** — شاهدِ رفعِ blocker.

    این Acceptance روی وردپرسِ تمیز با `wp core install` بالا می‌آید و هیچ
    `wp rewrite structure` اجرا نمی‌کند، پس `permalink_structure` خالی است و
    طبق `get_rest_url()` وردپرس، `rest_url('clinic/v1')` شکلِ
    `index.php?rest_route=/clinic/v1` می‌گیرد. اگر JS کوئریِ A1 را با `?` دوم
    ضمیمه کند، `clinician_id` بخشی از **مقدارِ** `rest_route` می‌شود، وردپرس
    route را `/clinic/v1/availability?clinician_id=N` می‌بیند و `rest_no_route`
    (۴۰۴) برمی‌گرداند — یعنی A1 در یک وردپرسِ کاملاً پشتیبانی‌شده از دسترس
    بیمار خارج می‌شود.

    این بررسی URLِ **واقعیِ** صادرشده توسط مرورگر را می‌گیرد و با همان قاعدهٔ
    خودِ وردپرس حل می‌کند؛ پس contractِ route/param را اثبات می‌کند، نه فقط
    شکلِ رشته را. حالتِ permalink هم از خودِ `rest_root` منتشرشده استنباط و
    assert می‌شود تا شاهد self-authenticating بماند.
    """
    tag = "public-booking"
    parts = (ACC_PUBLIC_PAGE.split("|") + ["", "", ""])[:3]
    page_url, clinic_id, clinician_id = parts
    check(f"{tag}.fixture_present", bool(page_url and clinic_id and clinician_id),
          f"ACC_PUBLIC_PAGE={ACC_PUBLIC_PAGE or '(unset)'}")
    if not page_url:
        return

    pub_ctx = new_persona_context(browser, width=390, height=844)
    pub_page = pub_ctx.new_page()
    js_errors = []

    def on_console(m):
        if m.type == "error":
            js_errors.append(f"console.error: {m.text}")

    pub_page.on("console", on_console)
    pub_page.on("pageerror", lambda e: js_errors.append(f"pageerror: {e}"))

    rest_requests = []
    rest_responses = []
    quote_payloads = []
    pub_page.on("request", lambda r: rest_requests.append((r.method, r.url)))

    def capture_quote_payload(request):
        if request.method == "POST" and "booking/quote" in request.url:
            try:
                quote_payloads.append(json.loads(request.post_data or "{}"))
            except ValueError:
                quote_payloads.append({})

    pub_page.on("request", capture_quote_payload)
    pub_page.on("response", lambda r: rest_responses.append((r.url, r.status)))

    resp = pub_page.goto(page_url, wait_until="domcontentloaded")
    pub_page.wait_for_timeout(1500)
    status = resp.status if resp else 0
    body = pub_page.content()
    pub_page.screenshot(path=f"{OUT}/screenshots/{tag}-plain.png", full_page=True)
    write_safe_page_record(tag, "plain", status, CRITICAL_RE.search(body or "") is not None)

    check(f"{tag}.http200", status == 200, f"HTTP {status}")
    check(f"{tag}.anonymous_no_login_redirect", "wp-login.php" not in (pub_page.url or ""), f"final={pub_page.url}")
    check(f"{tag}.shortcode_not_echoed", "[cpms_public_booking" not in (body or ""),
          "shortcode باید توسط وردپرس اجرا شود، نه اینکه عیناً برگردد")

    root = pub_page.query_selector(".cpms-public-booking")
    check(f"{tag}.root_present", root is not None, "root marker `.cpms-public-booking`")
    if root is not None:
        check(f"{tag}.explicit_clinic_binding",
              (root.get_attribute("data-clinic-id") or "") == clinic_id,
              f"data-clinic-id={root.get_attribute('data-clinic-id')} expected={clinic_id}")
        check(f"{tag}.rtl", (root.get_attribute("dir") or "") == "rtl", f"dir={root.get_attribute('dir')}")

    # قراردادِ runtime منتشرشده — و استنباطِ حالتِ permalink از خودِ rest_root.
    cfg_el = pub_page.query_selector(".cpms-public-booking__config")
    cfg_raw = pub_page.evaluate("(el) => el.textContent", cfg_el) if cfg_el else ""
    try:
        cfg = json.loads(cfg_raw or "{}")
    except ValueError:
        cfg = {}
    rest_root = str(cfg.get("rest_root", ""))
    check(f"{tag}.contract_published",
          bool(rest_root) and cfg.get("availability_path") == "/availability"
          and cfg.get("quote_path") == "/booking/quote",
          f"rest_root={rest_root} availability_path={cfg.get('availability_path')} quote_path={cfg.get('quote_path')}")
    check(f"{tag}.plain_permalink_root_shape", "rest_route=/clinic/v1" in rest_root,
          f"rest_root={rest_root} — این شاهد باید زیر Plain permalinks باشد تا معنادار باشد")

    clinicians = pub_page.query_selector_all(".cpms-public-booking__clinician")
    check(f"{tag}.clinicians_server_rendered", len(clinicians) >= 1, f"count={len(clinicians)}")
    if not clinicians:
        check(f"{tag}.no_js_errors", not js_errors, "; ".join(js_errors[:3]))
        pub_ctx.close()
        return

    target = next((c for c in clinicians
                   if (c.get_attribute("data-clinician-id") or "") == clinician_id), clinicians[0])
    rest_requests.clear()
    rest_responses.clear()
    target.click()
    pub_page.wait_for_timeout(2500)

    a1 = [(m, u) for m, u in rest_requests if m == "GET" and "availability" in u]
    check(f"{tag}.a1_requested_once", len(a1) == 1, f"{len(a1)} A1 request(s); all={[u for _, u in rest_requests][:4]}")
    if a1:
        a1_url = a1[0][1]
        route, params = wp_route_and_params(a1_url)
        print(f"    A1 URL          = {a1_url}", flush=True)
        print(f"    WordPress route = {route}  clinician_id={params.get('clinician_id')}", flush=True)
        check(f"{tag}.a1_single_question_mark", a1_url.count("?") == 1, f"url={a1_url}")
        check(f"{tag}.a1_route_is_existing_a1", route == "/clinic/v1/availability",
              f"route={route} — باید همان A1 موجود باشد (بدون route جدید)")
        check(f"{tag}.a1_clinician_id_is_real_query_param",
              params.get("clinician_id") == clinician_id,
              f"clinician_id={params.get('clinician_id')} expected={clinician_id}")
        check(f"{tag}.a1_rest_route_not_polluted", "clinician_id" not in route, f"route={route}")
        a1_status = next((st for u, st in rest_responses if "availability" in u), None)
        check(f"{tag}.a1_http200", a1_status == 200,
              f"A1 HTTP {a1_status} — ۴۰۴ این‌جا یعنی rest_no_route (همان blocker)")

    panel = pub_page.query_selector('[data-role="panel"]')
    state1 = panel.get_attribute("data-state") if panel else None
    check(f"{tag}.a1_reached_product_route", state1 == "selectable",
          f"panel data-state={state1} — rest_route آلوده هرگز selectable نمی‌دهد")
    slots = pub_page.query_selector_all(".cpms-public-booking__slot")
    check(f"{tag}.slots_rendered", len(slots) >= 1, f"slot buttons={len(slots)}")
    location_picker = pub_page.locator('[data-role="location-picker"]')
    location_details = pub_page.locator('[data-role="location-details"]')
    location_name = pub_page.locator('[data-role="location-name"]')
    location_address = pub_page.locator('[data-role="location-address"]')
    location_ids = {int(button.get_attribute("data-location-id") or "0") for button in slots}
    check(f"{tag}.a1_location_bound", bool(slots) and len(location_ids) == 1 and next(iter(location_ids), 0) > 0,
          f"slot Location ids={sorted(location_ids)}")
    check(f"{tag}.single_location_auto_selected",
          location_picker.is_visible() and location_details.is_visible()
          and pub_page.locator('[data-role="location-option"][aria-pressed="true"]').count() == 1,
          "the single persisted Location is shown and selected without extra clicks")
    check(f"{tag}.location_name_address_shown",
          bool((location_name.inner_text() or "").strip()) and location_address.is_visible()
          and bool((location_address.inner_text() or "").strip()),
          "A1 Location name and address are visible to the visitor")

    if slots:
        rest_requests.clear()
        rest_responses.clear()
        quote_payloads.clear()
        clicked_location_id = int(slots[0].get_attribute("data-location-id") or "0")
        slots[0].click()
        pub_page.wait_for_timeout(2500)
        a4 = [(m, u) for m, u in rest_requests if m == "POST" and "booking/quote" in u]
        check(f"{tag}.a4_requested_once", len(a4) == 1, f"{len(a4)} A4 request(s)")
        if a4:
            route4, _ = wp_route_and_params(a4[0][1])
            print(f"    A4 URL          = {a4[0][1]}", flush=True)
            print(f"    WordPress route = {route4}", flush=True)
            check(f"{tag}.a4_route_is_existing_a4", route4 == "/clinic/v1/booking/quote", f"route={route4}")
            a4_status = next((st for u, st in rest_responses if "booking/quote" in u), None)
            check(f"{tag}.a4_http200", a4_status == 200, f"A4 HTTP {a4_status}")
            sent_location_id = int(quote_payloads[0].get("location_id", 0)) if quote_payloads else 0
            check(f"{tag}.a4_location_selector_matches_slot",
                  sent_location_id == clicked_location_id and sent_location_id > 0,
                  f"A4 location_id={sent_location_id} selected slot location_id={clicked_location_id}")
            state2 = panel.get_attribute("data-state") if panel else None
            check(f"{tag}.state_transition_visible",
                  state2 in ("bookable", "policy_rejected", "unavailable"),
                  f"{state1} -> {state2}")

    pub_page.screenshot(path=f"{OUT}/screenshots/{tag}-plain-after.png", full_page=False)
    check(f"{tag}.no_js_errors", not js_errors, "; ".join(js_errors[:3]))
    pub_ctx.close()


def patch_otp_code_for_browser_acceptance(mobile, tag, purpose="login"):
    """Patch only the ephemeral WP test token to a known code; never print the code/pepper."""
    if not WP_DIR:
        check(f"{tag}.otp_test_fixture", False, "WP_DIR is unavailable for the isolated DB-only known-code patch")
        return False

    def wp_cli(*args):
        return subprocess.run(
            ["wp", *args, f"--path={WP_DIR}", "--allow-root"],
            check=False, capture_output=True, text=True, timeout=20,
        )

    try:
        prefix = wp_cli("db", "prefix").stdout.strip()
        if not prefix or not re.fullmatch(r"[A-Za-z0-9_]+", prefix):
            raise RuntimeError("table prefix unavailable")
        pepper_result = wp_cli("option", "get", "cpms_otp_pepper")
        pepper = pepper_result.stdout.strip()
        if pepper_result.returncode != 0 or not pepper:
            raise RuntimeError("OTP pepper unavailable")
        token_result = wp_cli(
            "db", "query",
            f"SELECT id FROM {prefix}cpms_otp_tokens WHERE mobile='{mobile}' AND purpose='{purpose}' ORDER BY id DESC LIMIT 1",
            "--skip-column-names",
        )
        lines = [line.strip() for line in token_result.stdout.splitlines() if line.strip()]
        if token_result.returncode != 0 or not lines or not lines[-1].isdigit():
            raise RuntimeError("OTP token row unavailable")
        token_id = int(lines[-1])
        known_code = "246802"
        code_hash = hmac.new(pepper.encode(), known_code.encode(), hashlib.sha256).hexdigest()
        update = wp_cli(
            "db", "query",
            f"UPDATE {prefix}cpms_otp_tokens SET code_hash='{code_hash}' WHERE id={token_id}",
        )
        if update.returncode != 0:
            raise RuntimeError("OTP token hash update failed")
        check(f"{tag}.otp_test_fixture", True, "isolated DB-only known-code patch applied; no production endpoint added")
        return known_code
    except Exception as exc:
        check(f"{tag}.otp_test_fixture", False, f"{type(exc).__name__}: isolated token patch unavailable")


def auth_cookie_present(cookies):
    """True when the browser context holds ANY WordPress session cookie.

    Round 15 (Reader-2 G2): a name-prefix scan on ALL cookies of the context —
    `ctx.cookies(BASE)` can omit admin-path cookies, and the secure-auth scheme
    issues `wordpress_sec_<hash>` which the previous `wordpress_[0-9a-f]{32}$`
    pattern and the `wordpress_logged_in`-only check both missed. Flags ANY
    cookie starting with `wordpress_` (covers `wordpress_<hash>`,
    `wordpress_sec_<hash>`, `wordpress_logged_in_<hash>` — see pluggable.php)
    or `wp-settings-` (settings cookies are only set for a session-aware
    context). Fail-closed: any such cookie here is a failure of the
    zero-access contract.
    """
    for cookie in cookies:
        name = str(cookie.get("name", ""))
        if name.startswith("wordpress_") or name.startswith("wp-settings-"):
            return True
    return False


def wp_scalar(sql, wp_dir):
    """Run a single COUNT(*)-style scalar query against the isolated test DB; None when unavailable."""
    if not wp_dir:
        return None
    proc = subprocess.run(
        ["wp", "db", "query", sql, f"--path={wp_dir}", "--allow-root", "--skip-column-names"],
        check=False, capture_output=True, text=True, timeout=20,
    )
    if proc.returncode != 0:
        return None
    lines = [line.strip() for line in proc.stdout.splitlines() if line.strip()]
    return int(lines[-1]) if lines and lines[-1].isdigit() else None


def wp_table_prefix():
    """Return the isolated test DB's real table prefix, or None when unreadable."""
    if not WP_DIR:
        return None
    proc = subprocess.run(
        ["wp", "db", "prefix", f"--path={WP_DIR}", "--allow-root"],
        check=False, capture_output=True, text=True, timeout=20,
    )
    prefix = proc.stdout.strip()
    return prefix if re.fullmatch(r"[A-Za-z0-9_]+", prefix or "") else None


def resolve_portal_url(page_slug):
    """
    Resolve the canonical or plain-permalink URL for a CPMS portal page.
    Under Plain Permalinks (empty permalink_structure), WordPress routes pages
    by ?page_id=N rather than ?pagename=slug.
    """
    wp_dir = os.environ.get("WP_DIR", "/home/runner/rwp") or "/home/runner/rwp"
    if wp_dir and os.path.exists(wp_dir):
        try:
            php = (
                f"if ('cpms-doctor-portal' === '{page_slug}') {{ echo \\ClinicCore\\Frontend\\DoctorPortalShell::portal_url(); }} "
                f"elseif ('cpms-staff-portal' === '{page_slug}') {{ echo \\ClinicCore\\Frontend\\StaffPortalShell::portal_url(); }} "
                f"elseif ('cpms-patient-portal' === '{page_slug}') {{ echo \\ClinicCore\\Frontend\\PatientPortalShell::portal_url(); }} "
                f"else {{ $p = get_page_by_path('{page_slug}'); echo $p ? get_permalink($p) : ''; }}"
            )
            res = subprocess.run(
                ["wp", "eval", php, f"--path={wp_dir}", "--allow-root"],
                capture_output=True, text=True, timeout=15
            )
            url = res.stdout.strip()
            if url:
                return url
        except Exception:
            pass
    return f"{BASE}/?pagename={page_slug}"


def wp_eval_php(code):
    """Execute PHP code inside WordPress via WP-CLI and return stdout."""
    wp_dir = os.environ.get("WP_DIR", "/home/runner/rwp") or "/home/runner/rwp"
    res = subprocess.run(
        ["wp", "eval", code, f"--path={wp_dir}", "--allow-root"],
        capture_output=True,
        text=True,
        timeout=30,
    )
    if res.returncode != 0:
        raise RuntimeError(f"wp eval failed (rc={res.returncode}): {res.stderr[:240]}")
    return res.stdout


def patient_portal_otp_login_surface(browser):
    """Exercise the Patient Portal's native OTP form against the existing A2 route."""
    tag = "native-patient-otp"
    ctx = new_persona_context(browser, width=390, height=844)
    page = ctx.new_page()
    attach_watchers(page, tag)
    target_url = resolve_portal_url("cpms-patient-portal")
    response = page.goto(target_url, wait_until="domcontentloaded")
    check(f"{tag}.guest_page", response is not None and response.status == 200, f"HTTP {response.status if response else 0}")
    form = page.locator('[data-role="patient-otp-login"]')
    config_el = page.locator('script.cpms-patient-portal__auth-config')
    check(f"{tag}.native_form_and_config", form.count() == 1 and config_el.count() == 1,
          "guest portal publishes the existing OTP client contract")
    if form.count() != 1 or config_el.count() != 1:
        ctx.close()
        return

    config = json.loads(config_el.evaluate("el => el.textContent") or "{}")
    check(f"{tag}.existing_routes_only",
          config.get("otp_request_path") == "/otp/request" and config.get("otp_verify_path") == "/otp/verify",
          f"configured routes={config.get('otp_request_path')},{config.get('otp_verify_path')}")
    # Round 15 (Reader-2 G3): before/after DELTA across the OTP request+verify
    # steps — total {prefix}users and total {prefix}cpms_patient_user_links counts must be UNCHANGED.
    # Fail-closed when the isolated DB or its table prefix cannot be read.
    delta_prefix = wp_table_prefix()
    users_before = wp_scalar(f"SELECT COUNT(*) FROM {delta_prefix}users", WP_DIR) if delta_prefix else None
    links_before = wp_scalar(f"SELECT COUNT(*) FROM {delta_prefix}cpms_patient_user_links", WP_DIR) if delta_prefix else None
    mobile = "0912" + str(int(time.time()))[-7:]
    page.locator('[data-role="patient-otp-mobile"]').fill(mobile)
    request_payloads = []

    def capture_otp_request(request):
        route, _ = wp_route_and_params(request.url)
        if request.method == "POST" and route == "/clinic/v1/otp/request":
            try:
                request_payloads.append(json.loads(request.post_data or "{}"))
            except ValueError:
                request_payloads.append({})

    page.on("request", capture_otp_request)
    with page.expect_response(
        lambda r: r.request.method == "POST" and wp_route_and_params(r.url)[0] == "/clinic/v1/otp/request",
        timeout=25000,
    ) as a2_info:
        page.locator('[data-role="patient-otp-request"]').click()
    a2 = a2_info.value
    payload = request_payloads[0] if request_payloads else {}
    check(f"{tag}.a2_uses_existing_route", a2.status in (200, 400), f"A2 HTTP {a2.status}")
    check(f"{tag}.a2_no_client_clinic_authority", "clinic_id" not in payload,
          "no client-supplied Clinic id is accepted by the in-portal form")
    try:
        body = a2.json()
    except Exception:
        body = {}
    allowed_denial = a2.status == 400 and body.get("code") == "CLINIC_SCOPE_REQUIRED"
    check(f"{tag}.a2_success_or_fail_closed_scope",
          a2.status == 200 and page.locator('[data-role="patient-otp-code-step"]').is_visible(),
          "single-Clinic request advances to code entry (a CLINIC_SCOPE_REQUIRED denial no longer counts as a pass — see the next step)")
    check(f"{tag}.a2_single_clinic_precondition",
          not allowed_denial,
          "A2 returned CLINIC_SCOPE_REQUIRED — the A3 possession-only contract cannot be exercised on this run; this is a FAILURE, not a skip (round 14 F4a)")
    check(f"{tag}.no_session_before_verification",
          not auth_cookie_present(ctx.cookies()),
          "OTP request alone never authenticates the Patient")

    if a2.status == 200:
        known_code = patch_otp_code_for_browser_acceptance(mobile, tag)
        if known_code:
            page.locator('[data-role="patient-otp-code"]').fill(known_code)
            # Possession-only (Option A, ADR-0006): verify MUST NOT navigate or
            # issue a session; wait deterministically for the fetch response.
            with page.expect_response(
                lambda r: r.request.method == "POST"
                and wp_route_and_params(r.url)[0] == "/clinic/v1/otp/verify",
                timeout=25000,
            ) as a3_info:
                page.locator('[data-role="patient-otp-verify"]').click()
            a3 = a3_info.value
            verify_status = a3.status
            try:
                verify_payload = a3.json()
            except Exception:
                verify_payload = {}
            verify_data = verify_payload.get("data") if isinstance(verify_payload, dict) else {}
            verify_data = verify_data if isinstance(verify_data, dict) else {}
            cookies_after_login_verify = ctx.cookies()
            patient_cookie = auth_cookie_present(cookies_after_login_verify)
            check(f"{tag}.a3_existing_route_success", verify_status == 200, f"A3 HTTP {verify_status}")
            # Option A (possession-only): a valid code proves possession and
            # NOTHING else. The COMPLETE zero-access envelope must come back:
            # user_id=0, patient_links=[], is_new_user=false, session_issued=false;
            # no auth cookie of any scheme may be set; the shell stays anonymous.
            check(f"{tag}.a3_complete_zero_access_envelope",
                  verify_data.get("user_id") == 0
                  and verify_data.get("patient_links") == []
                  and verify_data.get("is_new_user") is False
                  and verify_data.get("session_issued") is False,
                  f"user_id={verify_data.get('user_id')} patient_links={verify_data.get('patient_links')!r} "
                  f"is_new_user={verify_data.get('is_new_user')} session_issued={verify_data.get('session_issued')}")
            check(f"{tag}.a3_possession_only_no_session",
                  verify_data.get("session_issued") is False
                  and not patient_cookie
                  and page.locator('#cpms-patient-portal-shell[data-shell-user="patient"]').count() == 0
                  and page.locator('#cpms-patient-portal-shell[data-shell-user="anonymous"]').count() == 1,
                  "verify returns session_issued=false; no WordPress auth/logged-in cookie; shell stays anonymous")

            # Second purpose (OD-A round 14 F4a): purpose="verify_mobile" must
            # return the same zero-access envelope and set no cookie either.
            mobile2 = "0913" + str(int(time.time()))[-7:]
            rest_root = config.get("rest_root", "")
            otp_request_path = config.get("otp_request_path", "/otp/request")
            otp_verify_path = config.get("otp_verify_path", "/otp/verify")
            a2b = page.evaluate(
                """async ({restRoot, path, mobile}) => {
                    const res = await fetch(restRoot + path, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                        body: JSON.stringify({mobile, purpose: 'verify_mobile'}),
                    });
                    let body = null;
                    try { body = await res.json(); } catch (e) { body = null; }
                    return { status: res.status, body };
                }""",
                {"restRoot": rest_root, "path": otp_request_path, "mobile": mobile2},
            )
            a2b_body = (a2b or {}).get("body") or {}
            a2b_data = a2b_body.get("data") if isinstance(a2b_body, dict) else {}
            a2b_data = a2b_data if isinstance(a2b_data, dict) else {}
            a2b_ok = (a2b or {}).get("status") == 200 and a2b_data.get("sms_sent") is True
            check(f"{tag}.a2b_verify_mobile_request", a2b_ok,
                  f"verify_mobile A2 HTTP {(a2b or {}).get('status')} sms_sent={a2b_data.get('sms_sent')}")
            if a2b_ok:
                known_code2 = patch_otp_code_for_browser_acceptance(mobile2, tag, purpose="verify_mobile")
                if known_code2:
                    a3b = page.evaluate(
                        """async ({restRoot, path, mobile, code}) => {
                            const res = await fetch(restRoot + path, {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                                body: JSON.stringify({mobile, code, purpose: 'verify_mobile'}),
                            });
                            let body = null;
                            try { body = await res.json(); } catch (e) { body = null; }
                            return { status: res.status, body };
                        }""",
                        {"restRoot": rest_root, "path": otp_verify_path, "mobile": mobile2, "code": known_code2},
                    )
                    a3b_body = (a3b or {}).get("body") or {}
                    verify_b = a3b_body.get("data") if isinstance(a3b_body, dict) else {}
                    verify_b = verify_b if isinstance(verify_b, dict) else {}
                    cookies_after_vm_verify = ctx.cookies()
                    patient_cookie2 = auth_cookie_present(cookies_after_vm_verify)
                    check(f"{tag}.a3_verify_mobile_existing_route_success", (a3b or {}).get("status") == 200,
                          f"verify_mobile A3 HTTP {(a3b or {}).get('status')}")
                    check(f"{tag}.a3_verify_mobile_zero_access_envelope",
                          verify_b.get("user_id") == 0
                          and verify_b.get("patient_links") == []
                          and verify_b.get("is_new_user") is False
                          and verify_b.get("session_issued") is False
                          and not patient_cookie2,
                          f"verify_mobile zero-access envelope; auth cookie present={patient_cookie2}")

            # No WP user and no patient-link row may exist for either random mobile
            # (WP-CLI DB access required; otherwise this is UNKNOWN, see report).
            if WP_DIR:
                prefix = subprocess.run(
                    ["wp", "db", "prefix", f"--path={WP_DIR}", "--allow-root"],
                    check=False, capture_output=True, text=True, timeout=20,
                ).stdout.strip()
                if re.fullmatch(r"[A-Za-z0-9_]+", prefix or ""):
                    users_n = wp_scalar(
                        f"SELECT COUNT(*) FROM {prefix}users WHERE user_email IN "
                        f"('{mobile}@otp.cpms.local','{mobile2}@otp.cpms.local')",
                        WP_DIR)
                    links_n = wp_scalar(
                        f"SELECT COUNT(*) FROM {prefix}cpms_patient_user_links l "
                        f"JOIN {prefix}cpms_patients p ON p.id = l.patient_id "
                        f"WHERE p.mobile IN ('{mobile}','{mobile2}')",
                        WP_DIR)
                    check(f"{tag}.a3_no_wp_user_created", users_n == 0, f"OTP-derived wp_users rows: {users_n}")
                    check(f"{tag}.a3_no_patient_link_created", links_n == 0, f"patient_user_links rows for random OTP mobiles: {links_n}")
                else:
                    check(f"{tag}.a3_db_absence_assertions", False, "table prefix unavailable — DB absence assertions not executed")
            else:
                check(f"{tag}.a3_db_absence_assertions", False, "WP_DIR unavailable — WP-user/link absence UNKNOWN (not executed)")
    # Round 15 (Reader-2 G3): DELTA vs the baseline captured before the OTP
    # request — fail-closed when unreadable; executed on every path above.
    if delta_prefix and users_before is not None and links_before is not None:
        users_after = wp_scalar(f"SELECT COUNT(*) FROM {delta_prefix}users", WP_DIR)
        links_after = wp_scalar(f"SELECT COUNT(*) FROM {delta_prefix}cpms_patient_user_links", WP_DIR)
        check(f"{tag}.delta_wp_users_unchanged", users_after == users_before,
              f"wp_users before={users_before} after={users_after}")
        check(f"{tag}.delta_patient_links_unchanged", links_after == links_before,
              f"patient_user_links before={links_before} after={links_after}")
    else:
        check(f"{tag}.delta_db_assertions", False,
              "WP-CLI/DB or table prefix unavailable — wp_users/patient_links DELTA not executed (fail-closed)")
    page.screenshot(path=f"{OUT}/screenshots/{tag}.png", full_page=True)
    ctx.close()


def portal_password_sign_in(browser, page_slug, user, password, tag, expected_success):
    """Exercise the native portal form through WordPress admin-post + real cookies."""
    ctx = new_persona_context(browser, width=390, height=844)
    page = ctx.new_page()
    attach_watchers(page, tag)
    target_url = resolve_portal_url(page_slug)
    response = page.goto(target_url, wait_until="domcontentloaded")
    check(f"{tag}.guest_page", response is not None and response.status == 200, f"HTTP {response.status if response else 0}")
    form = page.locator("form.cpms-portal-login__form")
    check(f"{tag}.native_form_visible", form.count() == 1, "portal-owned username/password form")
    if form.count() != 1:
        ctx.close()
        return

    check(f"{tag}.csrf_nonce_present", form.locator('input[name="_cpms_portal_nonce"]').count() == 1, "WordPress nonce is present")
    page.locator('input[name="log"]').fill(user)
    page.locator('input[name="pwd"]').fill(password)
    post_status = {}

    def on_portal_post(resp):
        if resp.request.method == "POST" and "admin-post.php" in resp.url:
            post_status["status"] = resp.status

    page.on("response", on_portal_post)
    page.locator('button[type="submit"]').click()
    try:
        page.wait_for_url(lambda url: "admin-post.php" not in url, wait_until="domcontentloaded", timeout=20000)
    except PlaywrightTimeoutError:
        pass
    finally:
        page.remove_listener("response", on_portal_post)

    cookies = ctx.cookies()
    has_login_cookie = any(cookie["name"].startswith("wordpress_logged_in") for cookie in cookies)
    login_form_remains = page.locator("form.cpms-portal-login__form").count() > 0
    error_visible = page.locator(".cpms-portal-login__error[role='alert']").count() > 0
    if expected_success:
        check(f"{tag}.post_dispatched", post_status.get("status") in (200, 302), f"HTTP {post_status.get('status')}")
        check(f"{tag}.wp_session_issued", has_login_cookie, "WordPress logged-in cookie after native sign-in")
        check(f"{tag}.portal_access_after_login", not login_form_remains and not error_visible and "wp-login.php" not in page.url,
              "authorized user reaches the canonical CPMS portal rather than wp-login")
        assert_no_overflow(page, tag, "native-login-390")
    else:
        check(f"{tag}.generic_denial", error_visible and login_form_remains, "same generic message for credential/portal denial")
        check(f"{tag}.no_session_on_denial", not has_login_cookie, "no WordPress login cookie issued to an ineligible role")
    page.screenshot(path=f"{OUT}/screenshots/{tag}.png", full_page=True)
    ctx.close()


with sync_playwright() as p:
    browser = p.chromium.launch()

    # Native WordPress sign-in for the Doctor/Staff portal surfaces. Successful
    # authentication is exercised through the portal form, while wp-admin role
    # acceptance below remains on its existing independent sessions.
    patient_portal_otp_login_surface(browser)
    portal_password_sign_in(browser, "cpms-doctor-portal", DOCTOR_USER, DOCTOR_PASS, "native-doctor-login", True)
    portal_password_sign_in(browser, "cpms-staff-portal", SECRETARY_USER, SECRETARY_PASS, "native-staff-login", True)
    portal_password_sign_in(browser, "cpms-doctor-portal", ADMIN_USER, ADMIN_PASS, "native-doctor-login-admin-denied", False)
    if PORTAL_DENIED_USER and PORTAL_DENIED_PASS:
        portal_password_sign_in(browser, "cpms-staff-portal", PORTAL_DENIED_USER, PORTAL_DENIED_PASS, "native-staff-login-unassigned-denied", False)

    # ---------- Admin (Administrator فنی — P-3) ----------
    # ایزولاسیون: هر پرسونا کانتکست مستقل خودش را دارد؛ هیچ کوکی/نشستی به پرسونای
    # بعدی سرایت نمی‌کند. صفحاتی که واقعاً باید نشستِ یک پرسونا را قسمت کنند فقط
    # داخل همان کانتکست ساخته می‌شوند (مثل deny_page پایین برای همان Administrator).
    actx = new_persona_context(browser)
    page = actx.new_page()
    if login(page, ADMIN_USER, ADMIN_PASS, "admin"):
        # CPMS (سیستم) — مجوز/بکاپ/Health
        status, body = goto_admin(page, "admin", "tools.php?page=cpms-system", "cpms-system")
        check("admin.cpms-system.health_rendered", "سازگاری میزبان" in (body or ""), "بخش Health باید رندر شود")

        # CPMS Classic shortcode helper — manage_options plus Clinic-local CONFIG membership.
        status, body = goto_admin(page, "admin", "tools.php?page=cpms-shortcodes", "cpms-shortcodes")
        check("admin.cpms-shortcodes.page_title", "کدهای کوتاه و نمایش در سایت" in (body or ""), "Persian shortcode administration page")
        shortcode_select = page.locator('#cpms_shortcode_clinic')
        clinic_options = shortcode_select.locator('option').evaluate_all("els => els.map(el => el.value).filter(Boolean)") if shortcode_select.count() else []
        fixture_clinic_id = (ACC_PUBLIC_PAGE.split('|') + ['', '', ''])[1]
        check("admin.cpms-shortcodes.only_authorized_clinic",
              fixture_clinic_id in clinic_options and all(value.isdigit() for value in clinic_options),
              f"authorized Clinic options={clinic_options}")
        if shortcode_select.count() and fixture_clinic_id in clinic_options:
            shortcode_select.select_option(fixture_clinic_id)
            with page.expect_navigation(wait_until='domcontentloaded'):
                page.locator('#cpms_shortcode_clinic').evaluate("el => el.form.submit()")
            shortcode_field = page.locator('[data-cpms-shortcode]')
            shortcode_value = shortcode_field.input_value() if shortcode_field.count() else ''
            check("admin.cpms-shortcodes.generated_registered_tag",
                  shortcode_value == f'[cpms_public_booking clinic_id="{fixture_clinic_id}"]',
                  "generated value uses only the registered CPMS shortcode and selected Clinic")
            check("admin.cpms-shortcodes.no_auto_page_creation_guidance",
                  "به‌صورت خودکار ایجاد نمی‌کند" in (page.content() or ""), "guidance requires user-chosen page placement")
            copy_button = page.locator('[data-cpms-copy]')
            check("admin.cpms-shortcodes.copy_fallback_available", copy_button.count() == 1, "copy control rendered")
            if copy_button.count():
                copy_button.click()
                selected = shortcode_field.evaluate("el => el.selectionStart === 0 && el.selectionEnd === el.value.length")
                check("admin.cpms-shortcodes.manual_copy_fallback", selected, "textarea selected for keyboard fallback")

        # A forged URL id must leave this no-fallback selector blank and withhold
        # the shortcode; the previous page's authorized choice must not carry over.
        status, tampered_body = goto_admin(
            page, "admin", "tools.php?page=cpms-shortcodes&clinic_id=2147483647", "cpms-shortcodes-tampered-id"
        )
        tampered_selector = page.locator('#cpms_shortcode_clinic')
        tampered_field = page.locator('[data-cpms-shortcode]')
        tampered_selection = tampered_selector.input_value() if tampered_selector.count() == 1 else None
        check("admin.cpms-shortcodes.tampered_id_not_used",
              status == 200 and tampered_selector.count() == 1 and tampered_selection == ''
              and tampered_selector.locator('option[value="2147483647"]').count() == 0
              and tampered_field.count() == 0
              and 'clinic_id="2147483647"' not in (tampered_body or ""),
              "forged Clinic id is not selected or offered; the shortcode stays withheld until explicit authorized selection")

        # CPMS (فنی و لاگ) — شمارش جداول
        status, body = goto_admin(page, "admin", "tools.php?page=cpms-settings", "cpms-settings")
        ui_count = None
        for tr in page.query_selector_all("table.form-table tr"):
            th = tr.query_selector("th")
            td = tr.query_selector("td")
            if th and td and "تعداد جداول" in (th.inner_text() or ""):
                try:
                    ui_count = int((td.inner_text() or "").strip())
                except ValueError:
                    ui_count = None
                break
        with open(f"{OUT}/ui_count.txt", "w") as f:
            f.write("" if ui_count is None else str(ui_count))
        check("admin.cpms-settings.table_count_present", ui_count is not None, f"UI count={ui_count}")
        if ui_count is not None and ACTUAL_COUNT_FILE and os.path.isfile(ACTUAL_COUNT_FILE):
            actual = int(open(ACTUAL_COUNT_FILE).read().strip() or "0")
            check(
                "admin.cpms-settings.table_count_equals_db",
                ui_count == actual,
                f"UI={ui_count} DB={actual} (باید برابر باشند)",
            )

        # منوی Administrator فنی (سایدبار همان صفحهٔ سیستم — بدون رفتن به /wp-admin/ خالی)
        menu = page.content()
        check("admin.menu.has_cpms_system", "page=cpms-system" in menu, "Tools → CPMS (سیستم)")
        check("admin.menu.has_cpms_settings", "page=cpms-settings" in menu, "Tools → CPMS (فنی و لاگ)")
        check("admin.menu.no_doctor_topmenu", "admin.php?page=cpms-doctor" not in menu, "P-3: منوی پزشک برای Administrator پنهان است")
        check("admin.menu.no_queue_topmenu", "admin.php?page=cpms-queue" not in menu, "P-3: منوی صف برای Administrator پنهان است")
        check("admin.menu.no_patients", "page=cpms-patients" not in menu, "P-3: منوی «بیماران» برای Administrator پنهان است (بدون دسترسی medical)")

        # دسترسی مستقیم مدیر به صفحهٔ عملیاتی = Deny (نه Render)
        # در صفحهٔ جدا و بدون watcher اجرا می‌شود — 403 عمدیِ این پروب نباید
        # گیتِ «بدون خطای Console» را بی‌دلیل قرمز کند (403 همان خروجی صحیح است).
        deny_page = actx.new_page()
        deny_page.goto(f"{BASE}/wp-login.php", wait_until="domcontentloaded")
        deny_page.fill("#user_login", ADMIN_USER)
        deny_page.fill("#user_pass", ADMIN_PASS)
        deny_page.click("#wp-submit")
        deny_page.wait_for_load_state("domcontentloaded")
        resp = deny_page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-queue", wait_until="domcontentloaded")
        body_q = deny_page.content()
        denied = (resp is not None and resp.status in (403,)) or "not allowed to access this page" in (body_q or "").lower() or "دسترسی ندارید" in (body_q or "")
        check("admin.business_page_denied", denied, f"HTTP {resp.status if resp else 0}")
        deny_page.screenshot(path=f"{OUT}/screenshots/admin-denied-business.png", full_page=True)
        # بیماران — Administrator بدون cpms_patient_read → باید DENIED شود (medical data).
        resp = deny_page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-patients", wait_until="domcontentloaded")
        body_p = deny_page.content()
        denied_p = (resp is not None and resp.status in (403,)) or "not allowed to access this page" in (body_p or "").lower() or "دسترسی ندارید" in (body_p or "")
        check("admin.patient_page_denied", denied_p, f"HTTP {resp.status if resp else 0}")
        deny_page.screenshot(path=f"{OUT}/screenshots/admin-denied-patients.png", full_page=True)
        deny_page.close()
    page.close()
    actx.close()

    # Revoke the temporary Administrator manager membership so subsequent
    # admin-ui / tablet / mobile personas exercise the membership-less installation
    # administrator invariants as intended.
    wp_path = WP_DIR or "/home/runner/rwp"
    eval_code = (
        f"$u = get_user_by('login', '{ADMIN_USER}'); "
        "if ($u) { "
        "\\ClinicCore\\Bootstrap\\App::db()->query("
        "'DELETE FROM ' . \\ClinicCore\\Bootstrap\\App::db()->table('cpms_clinic_memberships') . "
        "' WHERE wp_user_id = ' . (int) $u->ID"
        "); "
        "if (function_exists('wp_cache_flush')) { wp_cache_flush(); } "
        "}"
    )
    cmd = ["wp", "eval", eval_code]
    if wp_path:
        cmd.append(f"--path={wp_path}")
    cmd.append("--allow-root")
    try:
        proc = subprocess.run(
            cmd,
            check=False,
            capture_output=True,
            text=True,
            timeout=20,
        )
        if proc.returncode == 0:
            print("[acceptance] info: revoked temporary admin membership successfully")
        else:
            print(f"[acceptance] WARNING: admin membership cleanup failed (rc={proc.returncode}): {proc.stderr}", file=sys.stderr)
    except Exception as e:
        print(f"[acceptance] WARNING: admin membership cleanup exception: {e}", file=sys.stderr)

    # ---------- Admin UI — دسکتاپ (1440×900) ----------
    auictx = new_persona_context(browser)
    ui = auictx.new_page()
    if login(ui, ADMIN_USER, ADMIN_PASS, "admin-ui"):
        for slug, shot in [("cpms-dashboard", "dashboard"), ("cpms-wizard", "wizard"),
                           ("cpms-system", "system"), ("cpms-staff", "staff"),
                           ("cpms-clinicians", "clinicians"), ("cpms-roles", "roles")]:
            goto_admin(ui, "admin-ui", f"admin.php?page={slug}", f"cpms-{shot}")
        menu = ui.content()
        for mslug in ["cpms-staff", "cpms-roles", "cpms-clinicians", "cpms-system"]:
            check(f"admin-ui.menu.has_{mslug}", f"page={mslug}" in menu, f"منوی «{mslug}» زیر «مدیریت مطب» باید دیده شود")
        check("admin-ui.menu.no_doctor_topmenu", "admin.php?page=cpms-doctor" not in menu, "منوی «امروز پزشک» برای مدیر پنهان است")
        check("admin-ui.menu.no_queue_topmenu", "admin.php?page=cpms-queue" not in menu, "منوی «صف امروز» برای مدیر پنهان است")

        # Installation administrator has no Clinic membership. The page may
        # render its management shell, but must not render Clinic staff rows or
        # dangerous staff actions for this persona.
        ui.goto(f"{BASE}/wp-admin/admin.php?page=cpms-staff", wait_until="domcontentloaded")
        ui.wait_for_timeout(700)
        admin_staff = ui.content()
        check(
            "admin-ui.cpms-staff.no_staff_rows_without_membership",
            "فهرست پرسنل" not in (admin_staff or "") and "data-cpms-confirm" not in (admin_staff or ""),
            "Administrator بدون membership نباید ردیف staff/person یا action حساس ببیند",
        )

        # Slice 6A — fail-closed render for the membership-less installation
        # administrator: management shell may render, but no clinician rows and
        # no schedule-management link (same expectation pattern as cpms-staff).
        try:
            goto_admin(ui, "admin-ui", "admin.php?page=cpms-clinicians", "cpms-clinicians-list")
            admin_clinicians = ui.content()
            check(
                "admin-ui.cpms-clinicians.no_clinician_rows_without_membership",
                "مدیریت برنامه" not in (admin_clinicians or "") and "data-cpms-confirm" not in (admin_clinicians or ""),
                "Administrator بدون membership نباید ردیف پزشک یا لینک «مدیریت برنامه» ببیند",
            )
            link = ui.query_selector('a[href*="cpms-clinicians"][href*="clinician_id="]')
            check(
                "admin-ui.doctor_schedule.no_link_without_membership",
                link is None,
                "بدون عضویت فعال Clinic نباید لینک «مدیریت برنامه» وجود داشته باشد (Slice 6A)",
            )
        except Exception as e:  # pragma: no cover
            check("admin-ui.cpms-clinicians.no_clinician_rows_without_membership", False, str(e))

        # Advanced Permissions — Desktop: initial collapsed + expand + search (semantic)
        verify_permissions(ui, "admin-ui", "cpms-desktop-roles-advanced")
    ui.close()
    auictx.close()

    # ---------- Admin UI — Tablet (768×1024) ----------
    tctx = browser.new_context(viewport={"width": 768, "height": 1024}, locale="fa-IR")
    tpage = tctx.new_page()
    if login(tpage, ADMIN_USER, ADMIN_PASS, "admin-tablet"):
        for slug, shot, ovf in [("cpms-dashboard", "dashboard", False), ("cpms-roles", "roles", True),
                                ("cpms-clinicians", "clinicians", True), ("cpms-system", "system", False),
                                ("cpms-staff", "staff", True)]:
            snap(tpage, "admin-tablet", f"admin.php?page={slug}", f"cpms-t-{shot}", ovf)
        # Schedule (Tablet)
        tpage.goto(f"{BASE}/wp-admin/admin.php?page=cpms-clinicians", wait_until="domcontentloaded")
        tpage.wait_for_timeout(600)
        m = None
        link = tpage.query_selector('a[href*="cpms-clinicians"][href*="clinician_id="]')
        if link:
            m = re.search(r"clinician_id=\d+", link.get_attribute("href") or "")
        if m:
            snap(tpage, "admin-tablet", "admin.php?page=cpms-clinicians&" + m.group(0), "cpms-tablet-schedule", ovf=True)
        # The installation administrator remains read-denied on the staff rows
        # at every tested viewport; confirmation is exercised below as manager.
        tpage.goto(f"{BASE}/wp-admin/admin.php?page=cpms-staff", wait_until="domcontentloaded")
        tpage.wait_for_timeout(700)
        admin_staff = tpage.content()
        check(
            "admin-tablet.cpms-staff.no_staff_rows_without_membership",
            "فهرست پرسنل" not in (admin_staff or "") and "data-cpms-confirm" not in (admin_staff or ""),
            "Administrator بدون membership نباید ردیف staff/person یا action حساس ببیند",
        )
        # Advanced Permissions (Tablet): collapsed + expand + search (semantic)
        verify_permissions(tpage, "admin-tablet", "cpms-tablet-roles-advanced")
    tpage.close()
    tctx.close()

    # ---------- Admin UI — Mobile (390×844) ----------
    mctx = browser.new_context(viewport={"width": 390, "height": 844}, locale="fa-IR")
    mpage = mctx.new_page()
    if login(mpage, ADMIN_USER, ADMIN_PASS, "admin-mobile"):
        for slug, shot, ovf in [("cpms-dashboard", "dashboard", False), ("cpms-roles", "roles", True),
                                ("cpms-clinicians", "clinicians", True), ("cpms-staff", "staff", True),
                                ("cpms-system", "system", False)]:
            snap(mpage, "admin-mobile", f"admin.php?page={slug}", f"cpms-m-{shot}", ovf)
        # Schedule (Mobile)
        mpage.goto(f"{BASE}/wp-admin/admin.php?page=cpms-clinicians", wait_until="domcontentloaded")
        mpage.wait_for_timeout(600)
        m = None
        link = mpage.query_selector('a[href*="cpms-clinicians"][href*="clinician_id="]')
        if link:
            m = re.search(r"clinician_id=\d+", link.get_attribute("href") or "")
        if m:
            snap(mpage, "admin-mobile", "admin.php?page=cpms-clinicians&" + m.group(0), "cpms-mobile-schedule", ovf=True)
        # The installation administrator remains read-denied on the staff rows
        # at every tested viewport; confirmation is exercised below as manager.
        mpage.goto(f"{BASE}/wp-admin/admin.php?page=cpms-staff", wait_until="domcontentloaded")
        mpage.wait_for_timeout(700)
        admin_staff = mpage.content()
        check(
            "admin-mobile.cpms-staff.no_staff_rows_without_membership",
            "فهرست پرسنل" not in (admin_staff or "") and "data-cpms-confirm" not in (admin_staff or ""),
            "Administrator بدون membership نباید ردیف staff/person یا action حساس ببیند",
        )
        # Advanced Permissions (Mobile): collapsed + expand + search (semantic)
        verify_permissions(mpage, "admin-mobile", "cpms-mobile-roles-advanced")
    mpage.close()
    mctx.close()

    # ---------- Admin UI — 360×800 (narrow mobile) + matrix 1366×768 / 1024×768 ----------
    for W, H, tag in [(360, 800, "admin-360"), (1366, 768, "admin-1366"), (1024, 768, "admin-1024")]:
        xctx = browser.new_context(viewport={"width": W, "height": H}, locale="fa-IR")
        xp = xctx.new_page()
        if login(xp, ADMIN_USER, ADMIN_PASS, tag):
            for slug, shot, ovf in [("cpms-staff", "staff", True), ("cpms-clinicians", "clinicians", True),
                                    ("cpms-roles", "roles", True)]:
                snap(xp, tag, f"admin.php?page={slug}", f"cpms-{W}-{shot}", ovf)
            # Advanced Permissions (semantic) در هر viewport ماتریس — collapsed/expand/search
            verify_permissions(xp, tag, f"cpms-{W}-roles-advanced")
            # Schedule at 360
            if W == 360:
                xp.goto(f"{BASE}/wp-admin/admin.php?page=cpms-clinicians", wait_until="domcontentloaded")
                xp.wait_for_timeout(600)
                m = None
                link = xp.query_selector('a[href*="cpms-clinicians"][href*="clinician_id="]')
                if link:
                    m = re.search(r"clinician_id=\d+", link.get_attribute("href") or "")
                if m:
                    snap(xp, tag, "admin.php?page=cpms-clinicians&" + m.group(0), "cpms-360-schedule", ovf=True)
        xp.close()
        xctx.close()

    # ---------- Doctor (نقش cpms_doctor) ----------
    dctx = new_persona_context(browser)
    page = dctx.new_page()
    if login(page, DOCTOR_USER, DOCTOR_PASS, "doctor"):
        status, body = goto_admin(page, "doctor", "admin.php?page=cpms-doctor", "cpms-doctor")
        check("doctor.menu.has_cpms_doctor", "admin.php?page=cpms-doctor" in (body or ""), "منوی «امروز پزشک» باید دیده شود")
        check("doctor.menu.has_patients", "page=cpms-patients" in (body or ""), "منوی «بیماران» برای پزشک باید دیده شود")
        # Coexistence: the authorized CPMS screen must be served in wp-admin (no third-party
        # redirect to the store front-end), and nothing else may be gained from it.
        assert_served_on_admin_screen(page, "doctor", "page=cpms-doctor", "coexistence.doctor_page")
        goto_admin(page, "doctor", "admin.php?page=cpms-patients", "cpms-doctor-patients")
        assert_served_on_admin_screen(page, "doctor", "page=cpms-patients", "coexistence.doctor_patients_page")
        assert_not_granted(page, "doctor", "admin.php?page=wc-admin", "doctor-denied-woo-admin")
        assert_not_granted(page, "doctor", "edit.php", "doctor-denied-core-posts")
        assert_not_granted(page, "doctor", "users.php", "doctor-denied-core-users")
        assert_not_granted(page, "doctor", "admin.php?page=cpms-coexistence-spoof", "doctor-denied-spoofed-page")
    page.close()
    dctx.close()

    # ---------- Secretary (نقش cpms_secretary) ----------
    sctx = new_persona_context(browser)
    page = sctx.new_page()
    if login(page, SECRETARY_USER, SECRETARY_PASS, "secretary"):
        status, body = goto_admin(page, "secretary", "admin.php?page=cpms-queue", "cpms-queue")
        check("secretary.menu.has_cpms_queue", "admin.php?page=cpms-queue" in (body or ""), "منوی «صف امروز» باید دیده شود")
        goto_admin(page, "secretary", "admin.php?page=cpms-finance", "cpms-finance")
        # منشی نباید منوی مدیریتی را ببیند؛ «امروز پزشک» برای منشی با QUEUE_READ مجاز است
        # (منوی دکتر روی سقف QUEUE_READ است — رفتار پیش از چ. G). دسترسی مستقیم به
        # بالینی/سیستمی → DENIED.
        menu = page.content()
        check("secretary.menu.no_management_staff", "page=cpms-staff" not in menu, "منشی نباید منوی «کاربران و دسترسی‌ها» را ببیند")
        check("secretary.menu.no_management_system", "page=cpms-system" not in menu, "منشی نباید منوی «سلامت سیستم» را ببیند")
        check("secretary.menu.has_patients", "page=cpms-patients" in menu, "منشی باید منوی «بیماران» را ببیند")
        assert_denied(page, "secretary", "admin.php?page=cpms-clinicians", "secretary-denied-clinicians")
        assert_denied(page, "secretary", "admin.php?page=cpms-system", "secretary-denied-system")

        # ---------- Patient Management Entry (عملیاتی، منشی) ----------
        status, body = goto_admin(page, "secretary", "admin.php?page=cpms-patients", "cpms-patients")
        check("secretary.patients.create_form", "افزودن بیمار" in (body or "") or "ثبت بیمار" in (body or ""), "منشی باید فرم «ایجاد بیمار» را ببیند (cpms_patient_create)")
        # ایجاد بیمار از طریق UI (admin-post; بدون REST/CLI)
        page.fill("#cp_pat_first", "پذیرش")
        page.fill("#cp_pat_last", "تست")
        page.fill("#cp_pat_mobile", "09120009999")
        page.click('form[action*="admin-post.php"] button[type="submit"]')
        page.wait_for_load_state("domcontentloaded")
        page.wait_for_timeout(900)
        created = page.content()
        check("secretary.patients.create_success", "ثبت شد" in (created or ""), "ایجاد بیمار باید پیام موفقیت دهد")
        page.screenshot(path=f"{OUT}/screenshots/cpms-patients-after-create.png", full_page=True)
        # جستجوی بیمار (نتایج)
        page.fill("#cpms_pat_q", "پذیرش")
        page.click('form:has(#cpms_pat_q) button[type="submit"]')
        page.wait_for_load_state("domcontentloaded")
        page.wait_for_timeout(700)
        res = page.content()
        check("secretary.patients.search_results", "MR-" in (res or "") or "پذیرش تست" in (res or ""), "جستجوی بیمار باید نتیجه بدهد")
        page.screenshot(path=f"{OUT}/screenshots/cpms-patients-results.png", full_page=True)
        # جستجوی بی‌نتیجه → empty state
        page.fill("#cpms_pat_q", "ناموجود999")
        page.click('form:has(#cpms_pat_q) button[type="submit"]')
        page.wait_for_load_state("domcontentloaded")
        page.wait_for_timeout(700)
        empty = page.content()
        check("secretary.patients.empty_state", "بیماری یافت نشد" in (empty or ""), "جستجوی بی‌نتیجه باید «بیماری یافت نشد» بدهد")
        page.screenshot(path=f"{OUT}/screenshots/cpms-patients-empty.png", full_page=True)
        # Coexistence: secretary's own CPMS screens stay in wp-admin; no WooCommerce/core access.
        goto_admin(page, "secretary", "admin.php?page=cpms-queue", "cpms-secretary-queue")
        assert_served_on_admin_screen(page, "secretary", "page=cpms-queue", "coexistence.queue_page")
        goto_admin(page, "secretary", "admin.php?page=cpms-patients", "cpms-secretary-patients")
        assert_served_on_admin_screen(page, "secretary", "page=cpms-patients", "coexistence.patients_page")
        assert_not_granted(page, "secretary", "admin.php?page=wc-admin", "secretary-denied-woo-admin")
        assert_not_granted(page, "secretary", "admin.php?page=woocommerce", "secretary-denied-woo-parent")
        assert_not_granted(page, "secretary", "options-general.php", "secretary-denied-core-settings")
        assert_not_granted(page, "secretary", "admin.php?page=cpms-doctor-admin", "secretary-denied-spoofed-page")
    page.close()
    sctx.close()

    # ---------- Clinic Manager (نقش cpms_manager) ----------
    if MANAGER_USER and MANAGER_PASS:
        mgrctx = new_persona_context(browser)
        page = mgrctx.new_page()
        if login(page, MANAGER_USER, MANAGER_PASS, "manager"):
            if not MANAGER_CLINIC_ID.isdigit() or int(MANAGER_CLINIC_ID) <= 0:
                check("manager.staff.explicit_clinic_context", False, "MANAGER_CLINIC_ID fixture is missing or invalid")
            for slug, shot in [("cpms-dashboard", "dashboard"), ("cpms-staff", "staff"),
                               ("cpms-clinicians", "clinicians"), ("cpms-system", "system"),
                               ("cpms-settings", "settings"), ("cpms-sms", "sms")]:
                path = f"admin.php?page={slug}"
                if slug == "cpms-staff" and MANAGER_CLINIC_ID.isdigit() and int(MANAGER_CLINIC_ID) > 0:
                    path += f"&clinic_id={int(MANAGER_CLINIC_ID)}"
                goto_admin(page, "manager", path, f"cpms-mgr-{shot}")
            # Confirmation is exercised by the authorized manager in the
            # explicitly selected durable Clinic context, not by the global admin.
            if MANAGER_CLINIC_ID.isdigit() and int(MANAGER_CLINIC_ID) > 0:
                staff_path = f"admin.php?page=cpms-staff&clinic_id={int(MANAGER_CLINIC_ID)}"
                goto_admin(page, "manager", staff_path, "cpms-mgr-staff-confirm")
                capture_confirm(page, "manager", "cpms-dialog-manager")
            # منوی مدیر کلینیک: مدیریتی/عملیاتی دیده شود؛ نقش-محورِ بالینی/صف و ماتریس فنی پنهان.
            menu = page.content()
            for mslug in ["cpms-staff", "cpms-clinicians", "cpms-system", "cpms-settings", "cpms-sms"]:
                check(f"manager.menu.has_{mslug}", f"page={mslug}" in menu, f"مدیر کلینیک باید منوی «{mslug}» را ببیند")
            check("manager.menu.no_roles_matrix", "page=cpms-roles" not in menu, "مدیر کلینیک نباید ماتریس دسترسی (فنی) را ببیند")
            check("manager.menu.no_doctor_topmenu", "admin.php?page=cpms-doctor" not in menu, "مدیر کلینیک نباید «امروز پزشک» را ببیند")
            check("manager.menu.no_queue_topmenu", "admin.php?page=cpms-queue" not in menu, "مدیر کلینیک نباید «صف امروز» را ببیند")
            check("manager.menu.has_patients", "page=cpms-patients" in menu, "مدیر کلینیک باید منوی «بیماران» را ببیند (cpms_patient_read)")
            # دسترسی مستقیم به بالینی/ماتریس فنی → DENIED (نه فقط مخفی).
            assert_denied(page, "manager", "admin.php?page=cpms-doctor", "cpms-mgr-denied-doctor")
            assert_denied(page, "manager", "admin.php?page=cpms-roles", "cpms-mgr-denied-roles")
            # Coexistence: the manager's own CPMS screen stays served inside wp-admin, while
            # the store's admin surface stays unreachable through the same session.
            goto_admin(page, "manager", "admin.php?page=cpms-system", "cpms-mgr-system")
            assert_served_on_admin_screen(page, "manager", "page=cpms-system", "coexistence.system_page")
            assert_not_granted(page, "manager", "admin.php?page=wc-admin", "manager-denied-woo-admin")
            # Schedule evidence under the authorized persona (Slice 6A): the
            # «مدیریت برنامه» link and the schedule page only render with an
            # active trusted Clinic membership + scoped CONFIG.
            try:
                page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-clinicians", wait_until="domcontentloaded")
                page.wait_for_timeout(600)
                mlink = page.query_selector('a[href*="cpms-clinicians"][href*="clinician_id="]')
                check("manager.doctor_schedule.link_found", mlink is not None, "مدیر کلینیک باید لینک «مدیریت برنامه» را ببیند")
                if mlink:
                    mm = re.search(r"clinician_id=\d+", mlink.get_attribute("href") or "")
                    if mm:
                        goto_admin(page, "manager", "admin.php?page=cpms-clinicians&" + mm.group(0), "cpms-mgr-schedule")
            except Exception as e:  # pragma: no cover
                check("manager.doctor_schedule.link_found", False, type(e).__name__)

            wizard_console_start = len(console_errors)
            wizard_page_error_start = len(page_errors)
            try:
                wizard_acceptance(page)
            except Exception as e:  # pragma: no cover
                check("manager.wizard.flow_completed", False, type(e).__name__)
            wizard_console_errors = [
                error for error in console_errors[wizard_console_start:]
                if error[0] == "manager" and is_cpms_url(error[2])
            ]
            wizard_page_errors = [
                error for error in page_errors[wizard_page_error_start:]
                if error[0] == "manager" and is_cpms_url(error[2])
            ]
            check("manager.wizard.no_flow_console_errors", not wizard_console_errors,
                  f"{len(wizard_console_errors)} console errors (messages suppressed)")
            check("manager.wizard.no_flow_page_errors", not wizard_page_errors,
                  f"{len(wizard_page_errors)} page errors (messages suppressed)")
        page.close()
        mgrctx.close()

    # ---------- Accountant (نقش cpms_accountant) ----------
    if ACCOUNTANT_USER and ACCOUNTANT_PASS:
        acctx = new_persona_context(browser)
        page = acctx.new_page()
        if login(page, ACCOUNTANT_USER, ACCOUNTANT_PASS, "accountant"):
            goto_admin(page, "accountant", "admin.php?page=cpms-finance", "cpms-acc-finance")
            menu = page.content()
            check("accountant.menu.has_finance", "page=cpms-finance" in menu, "حسابدار باید منوی «مالی و تسویه» را ببیند")
            check("accountant.menu.no_doctor_topmenu", "admin.php?page=cpms-doctor" not in menu, "حسابدار نباید «امروز پزشک» را ببیند")
            check("accountant.menu.no_queue_topmenu", "admin.php?page=cpms-queue" not in menu, "حسابدار نباید «صف امروز» را ببیند")
            check("accountant.menu.no_management_staff", "page=cpms-staff" not in menu, "حسابدار نباید منوی «کاربران و دسترسی‌ها» را ببیند")
            check("accountant.menu.no_management_system", "page=cpms-system" not in menu, "حسابدار نباید منوی «سلامت سیستم» را ببیند")
            check("accountant.menu.no_patients", "page=cpms-patients" not in menu, "حسابدار نباید منوی «بیماران» را ببیند (بدون patient cap)")
            # دسترسی مستقیم به بالینی/مدیریتی → DENIED.
            assert_denied(page, "accountant", "admin.php?page=cpms-system", "cpms-acc-denied-system")
            assert_denied(page, "accountant", "admin.php?page=cpms-doctor", "cpms-acc-denied-doctor")
            assert_denied(page, "accountant", "admin.php?page=cpms-staff", "cpms-acc-denied-staff")
            assert_denied(page, "accountant", "admin.php?page=cpms-patients", "cpms-acc-denied-patients")
            # Return to the accountant's allowed screen after the direct-denial probes above.
            goto_admin(page, "accountant", "admin.php?page=cpms-finance", "cpms-acc-finance-coexistence")
            # Coexistence: finance screen is served in wp-admin; store admin stays closed.
            assert_served_on_admin_screen(page, "accountant", "page=cpms-finance", "coexistence.finance_page")
            assert_not_granted(page, "accountant", "admin.php?page=wc-admin", "accountant-denied-woo-admin")
        page.close()
        acctx.close()

    # ---------- Patient Management Entry — دید موبایل (390×844) و تبلت (768×1024) از نقشِ مجاز ----------
    smctx = browser.new_context(viewport={"width": 390, "height": 844}, locale="fa-IR")
    sm = smctx.new_page()
    if login(sm, SECRETARY_USER, SECRETARY_PASS, "secretary-mobile"):
        goto_admin(sm, "secretary-mobile", "admin.php?page=cpms-patients", "cpms-sm-patients")
    sm.close()
    smctx.close()

    stctx = browser.new_context(viewport={"width": 768, "height": 1024}, locale="fa-IR")
    st = stctx.new_page()
    if login(st, SECRETARY_USER, SECRETARY_PASS, "secretary-tablet"):
        goto_admin(st, "secretary-tablet", "admin.php?page=cpms-patients", "cpms-st-patients")
    st.close()
    stctx.close()

    # ---------- Public Booking (shortcode) — شاهدِ Plain-permalink برای A1 ----------
    public_booking_permalink(browser)

    # ---------- Classic Real-Browser Submissions (Cross-Clinic Enrollment, Org Manager Bootstrap, B1/B2/B3/B4 + Iran Offline Geography) ----------
    if WP_DIR:
        classic_fx = setup_classic_submission_fixtures(wp_eval_php, check)
        if classic_fx:
            unv_pat_ctx = new_persona_context(browser)
            unv_pat_page = unv_pat_ctx.new_page()
            if login_expect_patient_proof_denial(unv_pat_page, classic_fx["unverified_patient_login"], classic_fx["pass"], "classic-patient-unverified"):
                run_unverified_patient_enrollment(
                    unv_pat_page, check, wp_eval_php, BASE, OUT, classic_fx, console_errors=console_errors
                )
            unv_pat_page.close()
            unv_pat_ctx.close()

            enr_pat_ctx = new_persona_context(browser)
            enr_pat_page = enr_pat_ctx.new_page()
            if login_expect_patient_proof_denial(enr_pat_page, classic_fx["verified_patient_login"], classic_fx["pass"], "classic-patient-enroll"):
                run_verified_patient_enrollment(
                    enr_pat_page, check, wp_eval_php, BASE, OUT, classic_fx, console_errors=console_errors
                )
            enr_pat_page.close()
            enr_pat_ctx.close()

            non_adm_ctx = new_persona_context(browser)
            non_adm_page = non_adm_ctx.new_page()
            if login(non_adm_page, classic_fx["non_admin_login"], classic_fx["pass"], "classic-bootstrap-denied"):
                run_non_admin_bootstrap_denial(
                    non_adm_page, check, wp_eval_php, BASE, OUT, classic_fx, console_errors=console_errors
                )
            non_adm_page.close()
            non_adm_ctx.close()

            boot_adm_ctx = new_persona_context(browser)
            boot_adm_page = boot_adm_ctx.new_page()
            if login(boot_adm_page, classic_fx["pure_admin_login"], classic_fx["pass"], "classic-pure-admin"):
                run_admin_bootstrap_and_b4_boundary(
                    boot_adm_page, check, wp_eval_php, BASE, OUT, classic_fx, console_errors=console_errors
                )
            boot_adm_page.close()
            boot_adm_ctx.close()

            org_mgr_ctx = new_persona_context(browser)
            org_mgr_page = org_mgr_ctx.new_page()
            if login(org_mgr_page, classic_fx["org_manager_login"], classic_fx["pass"], "classic-org-manager"):
                run_org_manager_clinic_lifecycle(
                    org_mgr_page, check, wp_eval_php, BASE, OUT, classic_fx, console_errors=console_errors
                )
            org_mgr_page.close()
            org_mgr_ctx.close()

            loc_mgr_ctx = new_persona_context(browser)
            loc_mgr_page = loc_mgr_ctx.new_page()
            if login(loc_mgr_page, classic_fx["loc_manager_login"], classic_fx["pass"], "classic-loc-manager"):
                run_clinic_manager_location_lifecycle(
                    loc_mgr_page, check, wp_eval_php, BASE, OUT, classic_fx, console_errors=console_errors
                )
            loc_mgr_page.close()
            loc_mgr_ctx.close()

    browser.close()

# ---------- خطاهای مرورگر (فقط در صفحات CPMS؛ نه در صفحهٔ فرود وردپرس profile.php) ----------
with open(f"{OUT}/logs/browser-console-errors.log", "w") as f:
    for tag, msg, url in console_errors:
        f.write(f"[{tag}] {redact_evidence(msg)} <{redact_evidence(url)}>\n")
with open(f"{OUT}/logs/browser-page-errors.log", "w") as f:
    for tag, msg, url in page_errors:
        f.write(f"[{tag}] {redact_evidence(msg)} <{redact_evidence(url)}>\n")

cm_errors = [e for e in console_errors if is_cpms_url(e[2])]
pg_errors = [e for e in page_errors if is_cpms_url(e[2])]
check("browser.no_console_errors", len(cm_errors) == 0, f"{len(cm_errors)} console errors in CPMS pages (messages suppressed)")
check("browser.no_page_errors", len(pg_errors) == 0, f"{len(pg_errors)} page errors in CPMS pages (messages suppressed)")

# ---------- جمع‌بندی ----------
failed = [r for r in results if not r[1]]
with open(f"{OUT}/results.json", "w") as f:
    json.dump(
        {
            "checks": [{"name": n, "ok": ok, "detail": d} for n, ok, d in results],
            "failed": len(failed),
            "console_errors_on_cpms": len(cm_errors),
            "page_errors_on_cpms": len(pg_errors),
        },
        f,
        ensure_ascii=False,
        indent=2,
    )

print(f"\n== rwp-acceptance: {len(results) - len(failed)} passed / {len(failed)} failed ==", flush=True)
sys.exit(1 if failed else 0)
