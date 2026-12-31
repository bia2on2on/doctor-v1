"""Real-browser lane for CPMS-20261224-158 (payment void without replacement).

Covers, in Chromium against a live WordPress fixture:
  B1  secretary voids a past-day captured payment from the finance screen
      (no replacement amount); the voided-history table shows the reason,
      the acting user and the Jalali-formatted void time.
  B2  practice manager reaches the finance screen from the wp-admin menu and
      corrects a payment amount from the same screen.
  B3  after a void reopens the balance of a past-day visit, the secretary
      finds the invoice again in open balances and collects the balance.
  B4  money entry accepts thousands separators (comma and U+066C) with
      Persian, Arabic-Indic or Latin digits, in the pay form and in the
      correction amount prompt.
  B5  a refunded payment shows a short Persian explanation beside the row,
      and a refused void surfaces the server explanation in the notice.

Seed data is created through the plugin services inside `wp eval`; passwords
travel through the process environment and are scrubbed from the outputs.

Env: BASE (default http://127.0.0.1:8080), WP_DIR (default /home/user/m151/rwp),
OUT (default rwp-finance-void-out next to this script).
Exit code is non-zero when a check fails.
"""

import json
import os
import re
import secrets
import subprocess
import sys
import time

from playwright.sync_api import sync_playwright

BASE = os.environ.get("BASE", "http://127.0.0.1:8080").rstrip("/")
WP_DIR = os.environ.get("WP_DIR", "/home/user/m151/rwp")
OUT = os.environ.get("OUT") or os.path.join(os.path.dirname(os.path.abspath(__file__)), "rwp-finance-void-out")
os.makedirs(os.path.join(OUT, "screenshots"), exist_ok=True)

RESULTS = []
SECRETS = []


def scrub(text):
    out = str(text)
    for secret in SECRETS:
        if secret:
            out = out.replace(secret, "***")
    return out


def check(name, ok, detail=""):
    RESULTS.append({"name": name, "ok": bool(ok), "detail": scrub(detail)[:300]})
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else " :: " + scrub(detail)[:300]), flush=True)


def wp_eval(code, extra_env):
    env = dict(os.environ)
    env.update(extra_env)
    res = subprocess.run(
        ["wp", "eval", code, f"--path={WP_DIR}", "--allow-root"],
        capture_output=True, text=True, timeout=120, env=env,
    )
    if res.returncode != 0:
        raise RuntimeError("wp eval failed rc=%s: %s" % (res.returncode, scrub(res.stderr)[:400]))
    return res.stdout


SEED_PHP = r"""
global $wpdb;
$db = \ClinicCore\Bootstrap\App::db();
$now = $db->nowUtcSql();
$suffix = substr(bin2hex(random_bytes(3)), 0, 6);
$passSec = getenv('FV_PASS_SECRETARY');
$passMgr = getenv('FV_PASS_MANAGER');
$passDoc = getenv('FV_PASS_DOCTOR');
if (!$passSec || !$passMgr || !$passDoc) { throw new \RuntimeException('FV_PASS missing'); }

$db->insert('cpms_organizations', ['name' => 'سازمان لن ابطال ۱۵۸', 'slug' => 'fv158org' . $suffix, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
$orgId = (int) $db->wpdb_last_insert_id();
$db->insert('cpms_clinics', ['organization_id' => $orgId, 'name' => 'کلینیک لن ابطال ۱۵۸', 'slug' => 'fv158clinic' . $suffix, 'status' => 'active', 'timezone' => 'Asia/Tehran', 'created_at' => $now, 'updated_at' => $now]);
$clinicId = (int) $db->wpdb_last_insert_id();
$db->insert('cpms_locations', ['clinic_id' => $clinicId, 'name' => 'شعبه اصلی لن ابطال', 'slug' => 'fv158loc' . $suffix, 'timezone' => 'Asia/Tehran', 'is_primary' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
\ClinicCore\Bootstrap\App::replaceExplicitScope(\ClinicCore\Application\Scope\ClinicScope::forClinic($clinicId));

$mkUser = static function (string $login, string $pass, string $email, string $role, string $display) {
    $uid = (int) wp_create_user($login, $pass, $email);
    $u = new WP_User($uid);
    $u->set_role($role);
    $u->display_name = $display;
    wp_update_user(['ID' => $uid, 'display_name' => $display]);
    return $uid;
};
$secLogin = 'fv158sec' . $suffix; $mgrLogin = 'fv158mgr' . $suffix; $docLogin = 'fv158doc' . $suffix;
$secId = $mkUser($secLogin, $passSec, $secLogin . '@test.local', 'cpms_secretary', 'منشی لن ۱۵۸');
$mgrId = $mkUser($mgrLogin, $passMgr, $mgrLogin . '@test.local', 'cpms_manager', 'مدیر مطب لن ۱۵۸');
$docId = $mkUser($docLogin, $passDoc, $docLogin . '@test.local', 'cpms_doctor', 'پزشک لن ۱۵۸');

$mem = \ClinicCore\Bootstrap\App::membership_service();
$mem->create_membership($clinicId, $secId, 'cpms_secretary');
$mem->create_membership($clinicId, $mgrId, 'cpms_manager');
$mem->create_membership($clinicId, $docId, 'cpms_doctor');

$wpdb->query($wpdb->prepare(
    'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at) VALUES (%d, %s, %d, 1, %s, %s)',
    $clinicId, 'پزشک لن ابطال', $docId, $now, $now
));
$clinicianId = (int) $wpdb->insert_id;

\ClinicCore\Settings\Settings::flushCache();
\ClinicCore\Bootstrap\App::settings()->set('queue.auto_enqueue', true);
\ClinicCore\Bootstrap\App::settings()->set('clinical.require_chief_complaint', true);
\ClinicCore\Bootstrap\App::replaceExplicitScope(\ClinicCore\Application\Scope\ClinicScope::forClinic($clinicId));

$uuid = static function (): string {
    $d = static fn (int $len): string => bin2hex(random_bytes((int) ceil($len / 2)));
    return sprintf('%s-%s-4%s-%s-%s', $d(8), $d(4), substr($d(3), 0, 3), substr($d(4), 0, 4), $d(12));
};
$mkPatient = static function (string $tag) use ($wpdb, $db, $clinicId, $now): int {
    $wpdb->query($wpdb->prepare(
        'INSERT INTO ' . $wpdb->prefix . 'cpms_patients (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, "active", %s, %s)',
        $clinicId, 'MR-158-' . $tag, 'بیمار لن', $tag, '0912' . str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT), $now, $now
    ));
    return (int) $wpdb->insert_id;
};
$mkVisit = static function (int $patientId) use ($secId, $docId, $clinicianId): int {
    $visit = \ClinicCore\Bootstrap\App::visitService()->walkIn($secId, $patientId, $clinicianId);
    $id = (int) $visit['id'];
    \ClinicCore\Bootstrap\App::visitService()->transition($docId, $id, 'call');
    \ClinicCore\Bootstrap\App::visitService()->transition($docId, $id, 'start');
    \ClinicCore\Bootstrap\App::clinicalService()->addNote($docId, $id, ['category' => 'chief_complaint', 'visibility' => 'patient_visible', 'content_text' => 'درد و تهوع']);
    \ClinicCore\Bootstrap\App::clinicalService()->completeConsultation($docId, $id);
    return $id;
};
$fin = \ClinicCore\Bootstrap\App::financeService();
$yesterday = gmdate('Y-m-d', time() - 86400);

// Patient A: partial payment yesterday on a past-day visit (B1/B3/B4).
$patA = $mkPatient('A');
$visitA = $mkVisit($patA);
$invA = $fin->issueInvoice($secId, ['visit_id' => $visitA, 'items' => [['description' => 'ویزیت لن', 'unit_price' => 500000]]]);
$payA = $fin->recordPayment($secId, (int) $invA['id'], ['amount' => 300000, 'method' => 'cash'], $uuid());
$wpdb->query($wpdb->prepare('UPDATE ' . $wpdb->prefix . 'cpms_payments SET paid_at = %s WHERE id = %d', $yesterday . ' 10:15:00', (int) $payA['payment_id']));
$wpdb->query($wpdb->prepare('UPDATE ' . $wpdb->prefix . 'cpms_visits SET visit_date = %s WHERE id = %d', $yesterday, $visitA));

// Patient B: captured payment carrying a partial refund (B5).
$patB = $mkPatient('B');
$visitB = $mkVisit($patB);
$invB = $fin->issueInvoice($secId, ['visit_id' => $visitB, 'items' => [['description' => 'ویزیت لن', 'unit_price' => 200000]]]);
$payB = $fin->recordPayment($secId, (int) $invB['id'], ['amount' => 150000, 'method' => 'cash'], $uuid());
$wpdb->query($wpdb->prepare('UPDATE ' . $wpdb->prefix . 'cpms_payments SET refunded_amount = %f WHERE id = %d', 50000, (int) $payB['payment_id']));

// Patient C: captured payment for the manager correction lane (B2/B4).
$patC = $mkPatient('C');
$visitC = $mkVisit($patC);
$invC = $fin->issueInvoice($secId, ['visit_id' => $visitC, 'items' => [['description' => 'ویزیت لن', 'unit_price' => 300000]]]);
$payC = $fin->recordPayment($secId, (int) $invC['id'], ['amount' => 200000, 'method' => 'card_pos'], $uuid());

echo 'FV_SEED=' . wp_json_encode([
    'clinic_id' => $clinicId,
    'sec_login' => $secLogin, 'mgr_login' => $mgrLogin, 'doc_login' => $docLogin,
    'sec_display' => 'منشی لن ۱۵۸',
    'mrn_a' => 'MR-158-A', 'mrn_b' => 'MR-158-B', 'mrn_c' => 'MR-158-C',
    'pay_a_number' => (string) ($payA['payment_number'] ?? ''),
    'pay_c_number' => (string) ($payC['payment_number'] ?? ''),
], JSON_UNESCAPED_UNICODE) . PHP_EOL;
"""


def seed():
    passes = {
        "FV_PASS_SECRETARY": "Fv158!" + secrets.token_urlsafe(12),
        "FV_PASS_MANAGER": "Fv158!" + secrets.token_urlsafe(12),
        "FV_PASS_DOCTOR": "Fv158!" + secrets.token_urlsafe(12),
    }
    SECRETS.extend(passes.values())
    raw = wp_eval(SEED_PHP, passes)
    line = next(l for l in raw.splitlines() if l.startswith("FV_SEED="))
    data = json.loads(line.split("=", 1)[1])
    data["passes"] = passes
    return data


def attach_watchers(page, tag, sink):
    def on_pageerror(err):
        sink.append(f"{tag} pageerror: {err}")

    def on_console(msg):
        if msg.type == "error":
            sink.append(f"{tag} console: {msg.text[:200]}")

    page.on("pageerror", on_pageerror)
    page.on("console", on_console)


def login(page, user, password, tag, sink):
    attach_watchers(page, tag, sink)
    page.goto(f"{BASE}/wp-login.php", wait_until="domcontentloaded")
    page.fill("#user_login", user)
    page.fill("#user_pass", password)
    page.click("#wp-submit")
    try:
        page.wait_for_url(lambda u: "wp-login.php" not in u, wait_until="domcontentloaded", timeout=15000)
    except Exception:
        pass
    ok = "wp-login.php" not in page.url
    check(f"{tag}.login", ok, page.url)
    return ok


def shot(page, name):
    page.screenshot(path=os.path.join(OUT, "screenshots", name + ".png"), full_page=True)


def notice_text(page, needle, timeout_ms=9000):
    started = time.monotonic()
    last = ""
    while (time.monotonic() - started) * 1000 < timeout_ms:
        el = page.query_selector("#cpms-fin-notice")
        if el:
            last = (el.inner_text() or "").strip()
            if needle in last:
                return last
        page.wait_for_timeout(250)
    return last


def dialog_answer(page, value, tag):
    page.wait_for_selector(".cpms-dialog__input", state="visible", timeout=10000)
    page.fill(".cpms-dialog__input", value)
    page.click(".cpms-modal-confirm")
    page.wait_for_timeout(300)


def js_click(page, selector):
    # The balances tbody re-renders after each summary load; a Playwright click
    # aimed at the pre-render node is lost. Dispatching the click in-page after
    # the selector wait targets the live node.
    page.evaluate("(sel) => { const el = document.querySelector(sel); if (el) { el.click(); return true; } return false; }", selector)


def js_click_in_row(page, container_sel, needle, btn_sel):
    # The balances list can hold several patients; pick the row carrying the
    # needle (MRN or patient name) and click the button inside that row.
    return page.evaluate(
        """([container, needleText, btn]) => {
            const rows = document.querySelectorAll(container + ' tr');
            for (const row of rows) {
                if ((row.textContent || '').includes(needleText)) {
                    const target = row.querySelector(btn);
                    if (target) { target.click(); return true; }
                }
            }
            return false;
        }""",
        [container_sel, needle, btn_sel],
    )


def open_invoice_by_mrn(page, mrn, tag):
    page.click('a[data-tab="balances"]')
    page.wait_for_timeout(400)
    page.fill("#debt-q", mrn)
    page.click("#debt-search button")
    page.wait_for_selector("#cpms-fin-balances-tbody button[data-inv]", timeout=15000)
    page.wait_for_timeout(300)
    clicked = js_click_in_row(page, "#cpms-fin-balances-tbody", mrn, "button[data-inv]")
    if not clicked:
        js_click(page, "#cpms-fin-balances-tbody button[data-inv]")
    page.wait_for_selector("#cpms-fin-inv-body button[data-pact], #cpms-fin-inv-body .cpms-fin-why", timeout=15000)
    page.wait_for_timeout(400)


def secretary_flow(browser, fx, errors):
    ctx = browser.new_context(viewport={"width": 1280, "height": 800}, locale="fa-IR")
    page = ctx.new_page()
    if not login(page, fx["sec_login"], fx["passes"]["FV_PASS_SECRETARY"], "secretary", errors):
        ctx.close()
        return
    page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-finance", wait_until="domcontentloaded")
    page.wait_for_timeout(1200)
    body = page.content()
    check("secretary.finance.page", "مالی و تسویه" in body, "")
    shot(page, "fv158-1280-secretary-finance")

    # B1: void the past-day payment from the balances journey.
    open_invoice_by_mrn(page, fx["mrn_a"], "secretary")
    void_btn = page.query_selector('#cpms-fin-inv-body button[data-pact="void"]')
    check("secretary.b1.void_button_visible", void_btn is not None, "")
    if void_btn:
        js_click(page, '#cpms-fin-inv-body button[data-pact="void"]')
        dialog_answer(page, "پرداخت دیروز اشتباه ثبت شده بود", "b1")
        text = notice_text(page, "پرداخت ابطال شد")
        check("secretary.b1.void_notice", "پرداخت ابطال شد" in text, text)
    page.wait_for_timeout(800)
    drawer = page.query_selector("#cpms-fin-inv-body")
    drawer_text = (drawer.inner_text() if drawer else "")
    check("secretary.b1.history_heading", "تاریخچه پرداخت‌های ابطال‌شده" in drawer_text, drawer_text[:200])
    check("secretary.b1.history_reason", "پرداخت دیروز اشتباه ثبت شده بود" in drawer_text, "")
    check("secretary.b1.history_actor", fx["sec_display"] in drawer_text, "")
    check("secretary.b1.history_jalali_time", re.search(r"[۰-۹]{2,}:[۰-۹]{2,}", drawer_text) is not None, drawer_text[:200])
    shot(page, "fv158-1280-secretary-voided-history")

    # B4 (pay form): collect the reopened balance with Persian digits and U+066C.
    page.fill("#cpms-fin-pay-amount", "۵۰۰٬۰۰۰")
    page.click("#cpms-fin-pay-submit")
    text = notice_text(page, "ثبت شد")
    check("secretary.b4.pay_with_separators", "ثبت شد" in text, text)
    page.wait_for_timeout(1000)

    # B3: void the just-collected payment through the correction-cap path, then
    # find the past-day visit on the awaiting tab and settle it again.
    drawer = page.query_selector("#cpms-fin-inv-body")
    check("secretary.b3.drawer_after_pay", drawer is not None and "پرداخت‌ها" in drawer.inner_text(), "")
    void_btn = page.query_selector('#cpms-fin-inv-body button[data-pact="void"]')
    check("secretary.b3.void_button_after_pay", void_btn is not None, "")
    if void_btn:
        js_click(page, '#cpms-fin-inv-body button[data-pact="void"]')
        dialog_answer(page, "ثبت دوباره پرداخت لازم شد", "b3void")
        text = notice_text(page, "پرداخت ابطال شد")
        check("secretary.b3.void_notice", "پرداخت ابطال شد" in text, text)
    page.wait_for_timeout(800)
    page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-finance", wait_until="domcontentloaded")
    page.wait_for_timeout(1200)
    # B3: the reopened balance is found again in open balances (the awaiting
    # tab only carries today's visits) and collected there.
    open_invoice_by_mrn(page, fx["mrn_a"], "secretary-b3")
    drawer = page.query_selector("#cpms-fin-inv-body")
    drawer_text = (drawer.inner_text() if drawer else "")
    check("secretary.b3.balance_reopened_found", "باقیمانده" in drawer_text and "۵۰۰٬۰۰۰" in drawer_text, drawer_text[:300])
    if page.query_selector("#cpms-fin-pay-amount"):
        page.wait_for_selector("#cpms-fin-pay-amount", state="visible", timeout=15000)
        page.wait_for_timeout(400)
        # B4 (Latin comma): collect the reopened balance.
        page.fill("#cpms-fin-pay-amount", "500,000")
        page.click("#cpms-fin-pay-submit")
        text = notice_text(page, "ثبت شد")
        check("secretary.b3.recollect_with_latin_comma", "ثبت شد" in text, text)
    shot(page, "fv158-1280-secretary-recollected")
    ctx.close()


def manager_flow(browser, fx, errors):
    ctx = browser.new_context(viewport={"width": 1280, "height": 800}, locale="fa-IR")
    page = ctx.new_page()
    if not login(page, fx["mgr_login"], fx["passes"]["FV_PASS_MANAGER"], "manager", errors):
        ctx.close()
        return
    page.goto(f"{BASE}/wp-admin/", wait_until="domcontentloaded")
    page.wait_for_timeout(1000)
    menu = page.content()
    check("manager.b2.menu_has_finance", "page=cpms-finance" in menu, "")
    page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-finance", wait_until="domcontentloaded")
    page.wait_for_timeout(1200)
    body = page.content()
    check("manager.b2.finance_screen_reached", "مالی و تسویه" in body and "cpms-fin-wrap" in body, "")
    shot(page, "fv158-1280-manager-finance")

    # B5: refunded payment shows the explanation and refuses a void with words.
    open_invoice_by_mrn(page, fx["mrn_b"], "manager")
    drawer = page.query_selector("#cpms-fin-inv-body")
    drawer_text = (drawer.inner_text() if drawer else "")
    check("manager.b5.refunded_explanation", "بازپرداخت‌شده؛ اصلاح مبلغ ممکن نیست" in drawer_text, drawer_text[:300])
    correct_btn = page.query_selector('#cpms-fin-inv-body button[data-pact="correct"]')
    check("manager.b5.correct_button_hidden", correct_btn is None, "")
    shot(page, "fv158-1280-manager-refunded-row")
    void_btn = page.query_selector('#cpms-fin-inv-body button[data-pact="void"]')
    check("manager.b5.void_button_present", void_btn is not None, "")
    if void_btn:
        js_click(page, '#cpms-fin-inv-body button[data-pact="void"]')
        dialog_answer(page, "ابطال پرداخت بازپرداخت‌شده", "b5")
        text = notice_text(page, "قابل ابطال نیست")
        check("manager.b5.refusal_explained", "قابل ابطال نیست" in text, text)

    # B2/B4: correction from the manager screen with a separator amount.
    page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-finance", wait_until="domcontentloaded")
    page.wait_for_timeout(1200)
    open_invoice_by_mrn(page, fx["mrn_c"], "manager")
    correct_btn = page.query_selector('#cpms-fin-inv-body button[data-pact="correct"]')
    check("manager.b2.correct_button_visible", correct_btn is not None, "")
    if correct_btn:
        js_click(page, '#cpms-fin-inv-body button[data-pact="correct"]')
        dialog_answer(page, "اصلاح مبلغ توسط مدیر مطب", "b2reason")
        page.wait_for_selector(".cpms-dialog__input", state="visible", timeout=10000)
        page.fill(".cpms-dialog__input", "۲۵۰,۰۰۰")
        page.click(".cpms-modal-confirm")
        text = notice_text(page, "مبلغ پرداخت اصلاح شد")
        check("manager.b2.correction_notice", "مبلغ پرداخت اصلاح شد" in text, text)
    shot(page, "fv158-1280-manager-corrected")
    ctx.close()


def narrow_flow(browser, fx, errors):
    for tag, login_key, pass_key in (
        ("secretary390", "sec_login", "FV_PASS_SECRETARY"),
        ("manager390", "mgr_login", "FV_PASS_MANAGER"),
    ):
        ctx = browser.new_context(viewport={"width": 390, "height": 844}, locale="fa-IR")
        page = ctx.new_page()
        if not login(page, fx[login_key], fx["passes"][pass_key], tag, errors):
            ctx.close()
            continue
        page.goto(f"{BASE}/wp-admin/admin.php?page=cpms-finance", wait_until="domcontentloaded")
        page.wait_for_timeout(1200)
        body = page.content()
        check(f"{tag}.finance_screen", "cpms-fin-wrap" in body, "")
        if tag == "manager390":
            check("manager390.menu_has_finance", "page=cpms-finance" in body, "")
        page.click('a[data-tab="balances"]')
        page.wait_for_timeout(900)
        balances_visible = page.query_selector("#cpms-fin-tab-balances")
        check(f"{tag}.balances_tab", balances_visible is not None and balances_visible.is_visible(), "")
        rtl = page.evaluate("getComputedStyle(document.getElementById('cpms-fin-wrap')).direction")
        check(f"{tag}.rtl", rtl == "rtl", rtl)
        shot(page, f"fv158-390-{tag}")
        ctx.close()


def main():
    fx = seed()
    print(scrub("seeded " + json.dumps({k: fx[k] for k in fx if k != "passes"}, ensure_ascii=False)), flush=True)
    errors = []
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        secretary_flow(browser, fx, errors)
        manager_flow(browser, fx, errors)
        narrow_flow(browser, fx, errors)
        browser.close()
    real_errors = [e for e in errors if "pageerror" in e or " 500" in e]
    check("browser.no_pageerrors", not real_errors, " | ".join(real_errors[:3]))
    failed = [r for r in RESULTS if not r["ok"]]
    summary = {"passed": len(RESULTS) - len(failed), "failed": len(failed), "results": RESULTS}
    with open(os.path.join(OUT, "results.json"), "w", encoding="utf-8") as fh:
        json.dump(summary, fh, ensure_ascii=False, indent=2)
    print("SUMMARY passed=%d failed=%d" % (summary["passed"], summary["failed"]), flush=True)
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
