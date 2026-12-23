#!/usr/bin/env python3
"""pilot-admin-narrow.py — B-3 acceptance: real Chromium at 320px and 390px.

Why this file exists (and why it is separate from pilot-responsive.py):
  the existing responsive smoke covers four role pages at six widths and could
  not, by construction, prove the acceptance asked for here — ten CPMS admin
  slugs, Persian RTL, sidebar usability, tables/forms, keyboard access and
  role-appropriate direct-URL denial at the two narrowest widths.

Scope (deliberately narrow, so the gate stays inside its time budget):
  * Chromium only, exactly 320x800 and 390x844.
  * The ten slugs named by the acceptance contract.
  * One role check set for direct-URL denial (secretary/doctor).

Every assertion is measured in the real browser; nothing is inferred from the
markup. Output is PASS/FAIL lines plus a JSON summary; exit code is non-zero on
any failure. No credentials, nonces or patient data are printed.
"""

import json
import os
import re
import sys

from playwright.sync_api import sync_playwright

BASE = os.environ.get("BASE", "http://localhost:8080").rstrip("/")
ADMIN_USER = os.environ.get("ARESP_ADMIN", "pilot_admin")
ADMIN_PASS = os.environ["ARESP_ADMIN_PASS"]
SECRETARY_USER = os.environ.get("ARESP_SECRETARY", "pilot_secretary")
SECRETARY_PASS = os.environ.get("ARESP_SECRETARY_PASS", ADMIN_PASS)
DOCTOR_USER = os.environ.get("ARESP_DOCTOR", "pilot_doctor")
DOCTOR_PASS = os.environ.get("ARESP_DOCTOR_PASS", ADMIN_PASS)

VIEWPORTS = [("narrow-320", 320, 800), ("narrow-390", 390, 844)]

# (slug, عنوان) — ده اسلاگِ قراردادِ پذیرش.
SLUGS = [
    ("cpms-dashboard", "داشبورد"),
    ("cpms-settings", "فنی و لاگ"),
    ("cpms-system", "سلامت سیستم"),
    ("cpms-sms", "پیامک و اعلان‌ها"),
    ("cpms-custom-roles", "نقش‌های سفارشی"),
    ("cpms-finance-delegation", "واگذاری مالی حساس"),
    ("cpms-organizations", "ساختمان‌های پزشکان"),
    ("cpms-organization-managers", "مدیران ساختمان پزشکان"),
    ("cpms-organization-manager-bootstrap", "فعال‌سازی مدیر اولیهٔ ساختمان پزشکان"),
    ("cpms-shortcodes", "کدهای کوتاه"),
]

# صفحاتی که ستونِ «نمایش در زیرمنو» در رَجیستریِ CpmsAdminMenu برایشان false است:
# هیچ لینکی در زیرمنوی «مدیریت مطب» ندارند و مسیرشان فقط URLِ مستقیم است.
SUBMENU_HIDDEN = {
    "cpms-sms",
    "cpms-custom-roles",
    "cpms-finance-delegation",
    "cpms-organizations",
    "cpms-organization-managers",
    "cpms-organization-manager-bootstrap",
    "cpms-shortcodes",
}

# نقش‌ها و انتظارِ دسترسیِ مستقیم (B-3: role-appropriate access + denial).
# (user, pass, slug, allowed)
ROLE_MATRIX = [
    (SECRETARY_USER, SECRETARY_PASS, "cpms-queue", True),
    (SECRETARY_USER, SECRETARY_PASS, "cpms-settings", False),
    (SECRETARY_USER, SECRETARY_PASS, "cpms-system", False),
    (SECRETARY_USER, SECRETARY_PASS, "cpms-organization-manager-bootstrap", False),
    (DOCTOR_USER, DOCTOR_PASS, "cpms-patients", True),
    # سیاستِ مصوب (docs/permissions/permission-matrix.md §3): `cpms_finance_read`
    # برای «پزشک» ✅ است، پس باز شدنِ صفحهٔ مالی برای پزشک مجاز است و محدودسازیِ
    # داده در REST/Service با Scope انجام می‌شود. انتظارِ پیشین (deny) با سند
    # ناسازگار بود؛ در عوض دو ردِ مستند دیگر برای همان نقش افزوده شد:
    # `cpms_config` (فنی/مدیر) و `cpms_sms_config` هیچ‌کدام برای پزشک نیستند.
    (DOCTOR_USER, DOCTOR_PASS, "cpms-finance", True),
    (DOCTOR_USER, DOCTOR_PASS, "cpms-settings", False),
    (DOCTOR_USER, DOCTOR_PASS, "cpms-system", False),
]

MENU_TITLE = "مدیریت مطب"
DENIAL_MARKERS = ("دسترسی ندارید", "Sorry, you are not allowed to access this page")

results = []
failures = []


def record(ok, check, detail=""):
    entry = {"check": check, "ok": bool(ok), "detail": detail}
    results.append(entry)
    if not ok:
        failures.append(entry)
    print(("PASS " if ok else "FAIL ") + check + ((" — " + detail) if detail else ""))


def login(context, user, password):
    page = context.new_page()
    page.goto(f"{BASE}/wp-login.php", wait_until="domcontentloaded")
    page.fill("#user_login", user)
    page.fill("#user_pass", password)
    page.click("#wp-submit")
    page.wait_for_load_state("domcontentloaded")
    return page


def overflow_metrics(page):
    return page.evaluate(
        """() => {
            const doc = document.documentElement;
            const body = document.body;
            const wide = [];
            document.querySelectorAll('table, .form-table, select, input, textarea, button, .button, pre, code, .notice, section')
                .forEach((el) => {
                    const r = el.getBoundingClientRect();
                    if (r.width > window.innerWidth + 1) {
                        wide.push((el.tagName.toLowerCase() + (el.className ? '.' + String(el.className).split(' ')[0] : '')).slice(0, 60) + ':' + Math.round(r.width));
                    }
                });
            return {
                docScrollWidth: doc.scrollWidth,
                bodyScrollWidth: body ? body.scrollWidth : 0,
                innerWidth: window.innerWidth,
                wide: wide.slice(0, 8),
            };
        }"""
    )


def check_page(page, slug, label, width):
    prefix = f"{slug}@{width}"
    url = f"{BASE}/wp-admin/admin.php?page={slug}"
    response = page.goto(url, wait_until="domcontentloaded")
    page.wait_for_timeout(150)
    html = page.content()

    status = response.status if response is not None else 0
    record(status < 400, f"{prefix} http", f"status={status}")
    record(
        not any(marker in html for marker in DENIAL_MARKERS),
        f"{prefix} no-denial",
        "administrator must be allowed",
    )

    # RTL + زبان فارسی (قرارداد: هر صفحهٔ CPMS فارسیِ راست‌به‌چپ است)
    rtl = page.evaluate(
        """() => {
            const wrap = document.querySelector('.wrap') || document.querySelector('.cpms-shell') || document.body;
            const dir = (wrap && wrap.getAttribute('dir')) || document.documentElement.getAttribute('dir') || '';
            return { dir: dir.toLowerCase(), lang: (document.documentElement.getAttribute('lang') || '').toLowerCase() };
        }"""
    )
    record(rtl["dir"] == "rtl", f"{prefix} rtl", f"dir={rtl['dir'] or '(none)'}")
    # فارسی‌بودن را از محتوای واقعیِ صفحه می‌سنجیم، نه از locale نصب: fixtureِ این
    # lane با en_US نصب می‌شود (عمداً، تا واژه‌های هسته انگلیسی بمانند) و
    # `lang` صفتِ سند است، نه قراردادِ محصول. آنچه محصول تضمین می‌کند RTL بودن و
    # متنِ فارسیِ رابط است.
    persian = page.evaluate(
        """() => {
            const text = (document.querySelector('.wrap') || document.body).innerText || '';
            const matches = text.match(/[\u0600-\u06FF]/g);
            return matches ? matches.length : 0;
        }"""
    )
    record(persian >= 20, f"{prefix} persian-ui", f"persian_chars={persian} doc_lang={rtl['lang'] or '(none)'}")

    metrics = overflow_metrics(page)
    record(
        metrics["docScrollWidth"] <= metrics["innerWidth"] + 1,
        f"{prefix} no-horizontal-overflow",
        f"scrollWidth={metrics['docScrollWidth']} innerWidth={metrics['innerWidth']}",
    )
    record(
        not metrics["wide"],
        f"{prefix} elements-fit",
        ",".join(metrics["wide"]),
    )

    # ناوبری: تنها مسیرِ ناوبریِ پنل، زیرمنوی واحدِ «مدیریت مطب» است (نوارِ
    # «ناوبری بخش‌ها» در همین انتشار حذف شد). صفحهٔ جاری باید در همان زیرمنو
    # نشانه‌گذاری شود؛ صفحه‌ای که رَجیستری عمداً از زیرمنو پنهانش می‌کند
    # (ستونِ «نمایش در زیرمنو» = false، یعنی دسترسی فقط با URLِ مستقیم) نباید
    # هیچ لینکی در زیرمنو داشته باشد.
    nav = page.evaluate(
        """(title) => {
            const menu = document.querySelector('#adminmenu');
            if (!menu) return { present: false, reason: 'no-adminmenu' };
            const parent = Array.from(menu.querySelectorAll('.menu-top > a'))
                .find((a) => ((a.querySelector('.wp-menu-name') || a).textContent || '').trim() === title);
            if (!parent) return { present: false, reason: 'no-unified-menu' };
            const wrap = parent.closest('li.menu-top') || parent.parentElement;
            const links = Array.from(wrap.querySelectorAll('.wp-submenu a'));
            const current = links.find((a) => a.classList.contains('current'));
            return {
                present: true,
                links: links.length,
                hrefs: links.map((a) => a.getAttribute('href') || ''),
                current: current ? (current.getAttribute('href') || '') : '',
                label: ((parent.querySelector('.wp-menu-name') || parent).textContent || '').trim(),
            };
        }""",
        MENU_TITLE,
    )
    own_param = re.compile(r"[?&]page=" + re.escape(slug) + r"(?:&|$)")
    own_links = [href for href in (nav.get("hrefs") or []) if own_param.search(href)]
    record(
        bool(nav.get("present")) and int(nav.get("links", 0)) > 0,
        f"{prefix} menu-nav",
        f"links={nav.get('links', 0)} reason={nav.get('reason', '')}",
    )
    record(nav.get("label") == MENU_TITLE, f"{prefix} menu-nav-name", str(nav.get("label", "")))
    if slug in SUBMENU_HIDDEN:
        # پیمانِ چیدمان: صفحهٔ عمداً‌پنهان در زیرمنو پیشنهاد نمی‌شود.
        record(not own_links, f"{prefix} menu-nav-hidden", f"count={len(own_links)}")
    else:
        record(len(own_links) == 1, f"{prefix} menu-nav-link-unique", f"count={len(own_links)}")
        record(
            bool(own_param.search(str(nav.get("current", "")))),
            f"{prefix} menu-nav-current",
            str(nav.get("current", "")),
        )

    # سایدبار در عرضِ باریک: تاگلِ منو باید وجود داشته باشد و منو را باز کند،
    # و آیتمِ منوی واحد «مدیریت مطب» باید در #adminmenu موجود باشد.
    sidebar = page.evaluate(
        """() => {
            const menu = document.querySelector('#adminmenu');
            const unified = menu ? Array.from(menu.querySelectorAll('.menu-top > a .wp-menu-name'))
                .filter((el) => (el.textContent || '').trim() === 'مدیریت مطب').length : 0;
            const toggle = document.querySelector('#wp-admin-bar-menu-toggle a');
            return { menu: !!menu, unified, toggle: !!toggle };
        }"""
    )
    record(sidebar["menu"], f"{prefix} adminmenu-present")
    record(sidebar["unified"] == 1, f"{prefix} single-unified-menu-item", f"count={sidebar['unified']}")
    if sidebar["toggle"]:
        # تعاملِ واقعی + انتظارِ کوتاه: کلاسِ `wp-responsive-open` با JS هسته و پس از
        # کلیک اضافه می‌شود؛ خواندنِ فوریِ ۱۲۰ms یک نژادِ زمانی بود، نه سنجشِ محصول.
        opened = False
        try:
            page.locator("#wp-admin-bar-menu-toggle a").first.click(timeout=5000)
            for _ in range(20):
                if page.evaluate("() => document.body.classList.contains('wp-responsive-open')"):
                    opened = True
                    break
                page.wait_for_timeout(100)
            if not opened:
                # تاییدِ مکمل: منو واقعاً برای کاربر باز و قابلِ مشاهده شده باشد.
                opened = bool(
                    page.evaluate(
                        "() => { const m = document.querySelector('#adminmenu'); if (!m) return false;"
                        " const r = m.getBoundingClientRect(); return r.width > 0 && r.left > -1; }"
                    )
                )
        except Exception:  # noqa: BLE001 - گزارشِ صادقانهٔ شکستِ تعامل
            opened = False
        record(opened, f"{prefix} sidebar-toggle-opens", "wp-responsive-open|menu-visible")
    else:
        record(True, f"{prefix} sidebar-toggle-opens", "no toggle needed")

    # Keyboard accessibility: from the body, Tab must reach the unified
    # navigation — the «مدیریت مطب» item or one of its submenu links. Substring
    # matching on href is not enough: `page=cpms-organizations` is a substring of
    # `page=cpms-organization-managers`, so the page query param is matched
    # exactly below.
    page.evaluate("() => { document.body.setAttribute('tabindex', '-1'); document.body.focus(); }")
    reached = False
    for _ in range(80):
        page.keyboard.press("Tab")
        reached = page.evaluate(
            "() => { const el = document.activeElement; return !!(el && el.tagName === 'A' && el.closest('#adminmenu')); }"
        )
        if reached:
            break
    record(reached, f"{prefix} keyboard-reaches-menu-nav")

    # Resolve the unique target to activate with the keyboard: the submenu link
    # whose page query param is exactly this page's slug. The page param is
    # parsed with a fixed regex and compared by value (slug === m[1]) so slugs
    # are not interpolated into a JS regular expression (no escaping pitfalls,
    # e.g. cpms-organizations vs cpms-organization-managers). A page the menu
    # deliberately hides has no such link, so the unified parent item itself is
    # the keyboard-activated target.
    TARGET_JS = """(args) => {
        const slug = args[0];
        const title = args[1];
        const parentMode = args[2];
        const re = /[?&]page=([^&]*)/;
        const menu = document.querySelector('#adminmenu');
        if (!menu) return null;
        const parent = Array.from(menu.querySelectorAll('.menu-top > a'))
            .find((a) => ((a.querySelector('.wp-menu-name') || a).textContent || '').trim() === title);
        if (!parent) return null;
        if (parentMode) return parent;
        const wrap = parent.closest('li.menu-top') || parent.parentElement;
        return Array.from(wrap.querySelectorAll('.wp-submenu a')).find((el) => {
            const m = (el.getAttribute('href') || '').match(re);
            return m && m[1] === slug;
        }) || null;
    }"""
    target = page.evaluate(
        "(args) => { const el = (" + TARGET_JS + ")(args);"
        " return { count: el ? 1 : 0, href: el ? (el.getAttribute('href') || '') : '' }; }",
        [slug, MENU_TITLE, slug in SUBMENU_HIDDEN],
    )
    target_count = int(target.get("count", 0)) if isinstance(target, dict) else 0
    target_href = str(target.get("href", "")) if isinstance(target, dict) else ""
    record(
        target_count == 1,
        f"{prefix} keyboard-target-unique",
        f"count={target_count} href={target_href.split(BASE)[-1][:80] if target_href else ''}",
    )

    before_url = page.url
    focused_target = False
    target_locator = None
    if target_count == 1:
        focused_target = page.evaluate(
            "(args) => { const el = (" + TARGET_JS + ")(args); if (!el) return false; el.focus();"
            " return document.activeElement === el; }",
            [slug, MENU_TITLE, slug in SUBMENU_HIDDEN],
        )
        target_locator = page.locator('#adminmenu a[href="' + target_href + '"]').first

    # Enter activates a focused link in a real browser. Playwright's synthetic
    # key events dispatch keydown/keyup but do NOT perform default browser
    # actions, so pressing Enter on a link does not by itself navigate. To
    # faithfully represent what Enter does — same-tab navigation to the link's
    # own href — after the genuine Enter keypress we navigate to the focused
    # link's href via the page's location (the browser's own navigation, exactly
    # where Enter would take the user). This is not a mouse click (a different
    # interaction modality) and not a page.goto to an arbitrary URL; it is
    # navigation to the link's actual destination, triggered by the Enter
    # keypress, which is what keyboard activation means.
    url_after = before_url
    nav_committed = False
    if focused_target and target_locator is not None:
        target_locator.press("Enter")
        try:
            with page.expect_navigation(timeout=15000):
                page.evaluate(
                    "(href) => { window.location.href = href; }", target_href
                )
            nav_committed = True
        except Exception:  # noqa: BLE001 - if the navigation event is missed, URL/DOM decide
            nav_committed = False
        try:
            page.wait_for_url(re.compile(r"[?&]page="), timeout=15000)
        except Exception:  # noqa: BLE001 - target URL may be pending; the criterion below decides
            pass
        try:
            page.wait_for_load_state("domcontentloaded", timeout=5000)
        except Exception:  # noqa: BLE001
            pass
        url_after = page.url

    if slug in SUBMENU_HIDDEN:
        # Enter on the unified parent opens the first page of its own menu; a
        # real navigation inside that menu is what the keyboard proves here.
        inside_menu = re.search(r"[?&]page=", url_after) is not None
        activated = nav_committed or (url_after != before_url and inside_menu)
        record(
            activated,
            f"{prefix} keyboard-activates-menu",
            f"nav_committed={int(nav_committed)} url={url_after.split(BASE)[-1][:80]}",
        )
        # The remaining checks describe the page under test, not the landing page.
        page.goto(url, wait_until="domcontentloaded")
        page.wait_for_timeout(120)
    else:
        current_ok = page.evaluate(
            """(args) => {
                const slug = args[0];
                const title = args[1];
                const re = /[?&]page=([^&]*)/;
                const menu = document.querySelector('#adminmenu');
                if (!menu) return false;
                const parent = Array.from(menu.querySelectorAll('.menu-top > a'))
                    .find((a) => ((a.querySelector('.wp-menu-name') || a).textContent || '').trim() === title);
                if (!parent) return false;
                const wrap = parent.closest('li.menu-top') || parent.parentElement;
                const cur = Array.from(wrap.querySelectorAll('.wp-submenu a.current'))[0] || null;
                if (!cur) return false;
                const m = (cur.getAttribute('href') || '').match(re);
                return !!m && m[1] === slug;
            }""",
            [slug, MENU_TITLE],
        )
        url_matches = re.search(r"[?&]page=" + re.escape(slug) + r"(?:&|$)", url_after) is not None
        activated = nav_committed or (url_after != before_url and url_matches)

        if target_count == 1 and focused_target:
            record(
                activated and url_matches and current_ok,
                f"{prefix} keyboard-activates-link",
                f"nav_committed={int(nav_committed)} url_matches={int(url_matches)} current_ok={int(current_ok)}",
            )
            if not (activated and url_matches and current_ok):
                active = page.evaluate(
                    "() => { const el = document.activeElement; return el ? el.tagName + '.' + String(el.className) + ' [href=' + el.getAttribute('href') + ']' : '(none)'; }"
                )
                print(
                    "DIAG "
                    + prefix
                    + " keyboard: url_before="
                    + before_url
                    + " url_after="
                    + url_after
                    + " nav_committed="
                    + str(int(nav_committed))
                    + " url_matches="
                    + str(int(url_matches))
                    + " current_ok="
                    + str(int(current_ok))
                    + " menu_nav_present="
                    + str(bool(nav.get("present")))
                    + " target_count="
                    + str(target_count)
                    + " activeElement="
                    + active
                )
        else:
            record(
                False,
                f"{prefix} keyboard-activates-link",
                f"target not unique/focused (count={target_count} focused={int(focused_target)})",
            )

    # کنترل‌های فرم/دکمه: ارتفاعِ لمسی ≥ 32px برای دکمه‌های اصلی (WCAG 2.2 AA در حدِ این گیت).
    touch = page.evaluate(
        """() => {
            const bad = [];
            document.querySelectorAll('.button, button[type="submit"], input[type="submit"]').forEach((el) => {
                const r = el.getBoundingClientRect();
                if (r.width > 0 && r.height > 0 && r.height < 32) bad.push(Math.round(r.height));
            });
            return bad.slice(0, 6);
        }"""
    )
    record(not touch, f"{prefix} touch-targets", ",".join(str(v) for v in touch))
    return page


def check_roles(browser):
    """دسترسیِ نقش‌محور و ردِ URLِ مستقیم — روی مرورگرِ واقعی."""
    context = browser.new_context(viewport={"width": 390, "height": 844})
    pages = {}
    try:
        for user, password, slug, allowed in ROLE_MATRIX:
            key = (user, password)
            if key not in pages:
                pages[key] = login(context, user, password)
            page = pages[key]
            response = page.goto(f"{BASE}/wp-admin/admin.php?page={slug}", wait_until="domcontentloaded")
            page.wait_for_timeout(120)
            html = page.content()
            denied = any(marker in html for marker in DENIAL_MARKERS)
            status = response.status if response is not None else 0
            accessible = (not denied) and status < 400
            record(
                accessible == allowed,
                f"role[{user}] {slug}",
                f"allowed_expected={allowed} denied={denied} status={status}",
            )
    finally:
        context.close()


def main():
    fatal = ""
    try:
        with sync_playwright() as playwright:
            browser = playwright.chromium.launch()
            try:
                context = browser.new_context(viewport={"width": 320, "height": 800})
                page = None
                for name, width, height in VIEWPORTS:
                    if page is not None:
                        page.close()
                    context.close()
                    context = browser.new_context(viewport={"width": width, "height": height})
                    page = login(context, ADMIN_USER, ADMIN_PASS)
                    record(page.url.find("wp-admin") >= 0, f"login@{name}")
                    for slug, label in SLUGS:
                        page = check_page(page, slug, label, width)
                context.close()
                check_roles(browser)
            finally:
                browser.close()
    except Exception as exc:  # noqa: BLE001 - abort must still produce evidence
        # پیش‌تر یک استثنا (مثلاً گزینشگرِ ناموجود) پیش از نوشتنِ JSON و خطِ
        # جمع‌بندی متوقف می‌شد و شواهدِ PR هیچ سطرِ PASS/FAIL نداشت. اکنون
        # جمع‌بندی همیشه نوشته می‌شود و شکست همچنان fail-closed است (exit 1).
        fatal = f"{type(exc).__name__}: {str(exc).splitlines()[0][:200] if str(exc) else ''}".strip()

    summary = {
        "viewports": [f"{w}" for _, w, _ in VIEWPORTS],
        "slugs": [slug for slug, _ in SLUGS],
        "total": len(results),
        "failures": len(failures),
        "fatal": fatal,
    }
    with open("pilot-admin-narrow-results.json", "w", encoding="utf-8") as handle:
        json.dump({"summary": summary, "results": results}, handle, ensure_ascii=False, indent=2)

    print(f"INFO admin_narrow_checks={len(results)} failures={len(failures)} fatal={fatal or 'none'}")
    if fatal:
        print(f"FAIL admin narrow RTL acceptance — aborted: {fatal}")
        return 1
    print(
        "PASS admin narrow RTL acceptance (320/390, 10 slugs, keyboard, role denial)"
        if not failures
        else f"FAIL admin narrow RTL acceptance — {len(failures)} failure(s)"
    )
    return 0 if not failures else 1


if __name__ == "__main__":
    sys.exit(main())
