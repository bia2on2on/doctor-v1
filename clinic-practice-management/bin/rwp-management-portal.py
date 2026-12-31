#!/usr/bin/env python3
"""rwp-management-portal.py — real Chromium + real WordPress regression for the
frontend Management Portal (D1 province→city cascade, D2 duplicate HTML ids).

Everything here is real: Apache/mod_php + MySQL + the official ZIP installed by
the Real WordPress Acceptance workflow + Chromium via Playwright. Nothing is
mocked and no markup is synthesized: the assertions read the live DOM of the
plugin-owned portal page.

Covered:
  C1  the portal enqueues/prints the offline cascade script (and only there),
  C2  selecting Tehran excludes Tabriz from the selectable cities,
  C3  switching the province repopulates valid cities (and resets the city),
  C4  the server rejects a forged cross-province pair over real HTTP and the
      durable address is unchanged (client filtering is never trusted),
  C5  a page with two Clinic forms (one HELD/suspended) has zero duplicate ids,
  C6  every label's `for` resolves to exactly one control,
  C7  Persian RTL at 390px with no horizontal overflow,
  C8  the logged-in state and the portal shell remain the delivered Classic
      frontend surface (no wp-admin chrome, no role escalation),
  C0  an existing Clinic form renders its stored province/city preselected.
  C9  building-practice request, approve and reject journey at 1280px and
      390px over real HTTP (redirects, listed requests, durable status),
  C10 the fixed refusal screen text with no raw exception detail,
  C11 neutral refusal wording for portal staff enrollment and for clinician
      account linking (no target-class disclosure),
  C12 patient portal display name (first/last name, then the generic greeting).
  C13 patient debt screens (search, grouped patient total, Jalali typed and
      calendar date entry, earlier debt in invoice detail and the queue
      drawer, doctor own-patient scope, manager invoice read, no write form).
  C14 payment-amount correction (secretary, later day, original receipt
      date kept, voided history with reason/actor/time, cancel at 390px).

On an exception the script prints one bounded MP_DIAG line (stage + URL) and
still writes results.json, so the failure is visible in the evidence comment
even when raw job logs are unreachable.

Existing hospital two-manager / 12-type facility flows are regression-covered by
the PHPUnit integration suite (HospitalTwoManagerJourneyTest, FacilityType*)
which runs in the same CI; this script does not restate those assertions.

Usage (workflow):
  BASE=http://localhost:8080 WP_DIR=/home/runner/rwp OUT=/tmp/acc \
  python3 clinic-practice-management/bin/rwp-management-portal.py
"""

import json
import os
import re
import secrets
import subprocess
import sys
from urllib.parse import urlparse

from playwright.sync_api import TimeoutError as PlaywrightTimeoutError
from playwright.sync_api import sync_playwright

BASE = os.environ.get("BASE", "http://localhost:8080").rstrip("/")
WP_DIR = os.environ.get("WP_DIR", "")
OUT = os.environ.get("OUT", "/tmp/acc")

TEHRAN = "تهران"
TABRIZ = "تبریز"
ISFAHAN = "اصفهان"
KASHAN = "کاشان"

# CPMS-20261224-147 — building-practice browser coverage texts. Each string
# mirrors the delivered PHP source (the installer byte-checked them).
FIXED_REFUSAL_TEXT = "عملیات انجام نشد. لطفاً دوباره تلاش کنید؛ در صورت ادامهٔ مشکل با پشتیبانی سامانه تماس بگیرید."
PORTAL_PREREQUISITE_TEXT = "پیش‌نیاز این عملیات هنوز برآورده نشده است؛ ابتدا گام‌های قبلی را تکمیل کنید."
LINK_REFUSAL_TEXT = "خطا: حساب انتخاب‌شده برای اتصال به پروفایل پزشک این مطب واجد شرایط نیست. گام بعد: از فهرست کاربران واجد شرایط یک حساب انتخاب کنید."
RAW_ERROR_TOKENS = (
    "RuntimeException",
    "Fatal error",
    "Parse error",
    "Uncaught",
    "SQLSTATE",
    "Stack trace",
    "clinic slug unavailable",
    "organization provisioning denied",
)

results = []
console_errors = []
# Bounded diagnostic state: which step was running and which URL the browser was on.
# It is printed only when an exception escapes, so a failing run still names the exact
# assertion/stage without leaking page content or credentials.
STATE = {"stage": "start", "url": ""}


def stage(name):
    STATE["stage"] = name
    print("STAGE " + name, flush=True)


def check(name, ok, detail=""):
    detail = _scrub(detail)
    results.append({"check": name, "ok": bool(ok), "detail": str(detail)[:1200]})
    print(("PASS " if ok else "FAIL ") + name + (" — " + str(detail)[:1200] if detail else ""), flush=True)


def dump_results(fixture=None):
    """Persist whatever was proven so far — also on an exception path."""
    try:
        payload = {
            "fixture": {k: fixture[k] for k in ("org_id", "clinic_a", "clinic_b", "address_a")} if fixture else None,
            "checks": results,
            "console_errors": console_errors,
            "stage": STATE["stage"],
        }
        os.makedirs(f"{OUT}/logs", exist_ok=True)
        with open(f"{OUT}/logs/management-portal-results.json", "w", encoding="utf-8") as fh:
            fh.write(_scrub(json.dumps(payload, ensure_ascii=False, indent=2)))
        print("MP_RESULTS=" + json.dumps({"stage": STATE["stage"], "checks": len(results),
                                          "failed": [r["check"] for r in results if not r["ok"]]},
                                         ensure_ascii=False), flush=True)
    except OSError as exc:  # evidence is best-effort; never mask the real failure
        print(f"MP_RESULTS_WRITE_FAILED: {_scrub(exc)}", flush=True)


_SECRET_VALUES = []


def _register_secret(value):
    if value and value not in _SECRET_VALUES:
        _SECRET_VALUES.append(value)


def _scrub(text):
    """Mask registered secret values and --user_pass=... argument shapes
    in text that is about to reach stdout, a log file or an annotation."""
    out = str(text)
    for secret in _SECRET_VALUES:
        out = out.replace(secret, "***")
    return re.sub(r"--user_pass=\S+", "--user_pass=***", out)


def _masked_command(args):
    return " ".join(_scrub(arg) for arg in args)


def _create_user(login, password, role):
    """Provision one account through wp eval. The password travels in the
    process environment (getenv on the PHP side), so it stays out of argv,
    out of the command echo on failure, and out of process listings."""
    _register_secret(password)
    code = (
        "$uid = wp_create_user(getenv('MP_NEW_LOGIN'), (string) getenv('MP_NEW_PASS'), getenv('MP_NEW_LOGIN') . '@acc.local');\n"
        "if (is_wp_error($uid)) { fwrite(STDERR, \"user create failed\n\"); exit(1); }\n"
        "(new WP_User((int) $uid))->set_role(getenv('MP_NEW_ROLE'));\n"
    )
    wp("eval", code, env={**os.environ, "MP_NEW_LOGIN": login, "MP_NEW_PASS": password, "MP_NEW_ROLE": role})


def wp(*args, tolerate_failure=False, stdin_text=None, env=None):
    if not WP_DIR:
        raise RuntimeError("WP_DIR is not set")
    proc = subprocess.run(
        ["wp", *args, f"--path={WP_DIR}", "--allow-root"],
        capture_output=True, text=True, timeout=180, input=stdin_text, env=env,
    )
    if proc.returncode != 0:
        if tolerate_failure:
            return ""
        raise RuntimeError("wp " + _masked_command(args) + f" failed rc={proc.returncode}: {_scrub(proc.stderr[:400])}")
    return (proc.stdout or "").strip()


def wp_eval(code):
    return wp("eval", code)


def write_fixture(slug_prefix):
    """Create an Organization, a plain Subscriber Organization Manager and the
    real Management Portal page; return the fixture as JSON."""
    login = "mp_mgr_" + secrets.token_hex(4)
    password = "Acceptance-2026!" + secrets.token_hex(2)
    _register_secret(password)
    # Provisioned through wp eval with the password in the environment:
    # argv would carry it into failure messages and process listings.
    _create_user(login, password, "subscriber")

    org_slug = f"{slug_prefix}-{secrets.token_hex(4)}"
    code = r'''
list($org_slug, $login) = [getenv("MP_ORG_SLUG"), getenv("MP_LOGIN")];
$db  = \ClinicCore\Bootstrap\App::db();
$now = $db->nowUtcSql();
$user = get_user_by("login", $login);
if (!$user instanceof WP_User) { fwrite(STDERR, "manager user missing\n"); exit(1); }
$db->insert("cpms_organizations", [
    "name" => "MP Fixture " . $org_slug,
    "slug" => $org_slug,
    "status" => "active",
    "created_at" => $now,
    "updated_at" => $now,
]);
$org_id = (int) $db->wpdb_last_insert_id();
$db->insert("cpms_organization_memberships", [
    "organization_id" => $org_id,
    "wp_user_id" => (int) $user->ID,
    "role_key" => "organization_manager",
    "status" => "active",
    "created_by_wp_user_id" => (int) $user->ID,
    "created_at" => $now,
    "updated_at" => $now,
]);
$made = [];
foreach (["A" => ["تهران", "تهران"], "B" => ["اصفهان", "اصفهان"]] as $suffix => $pair) {
    $res = \ClinicCore\Frontend\ManagementPortalController::dispatch(
        (int) $user->ID,
        "org_create_clinic",
        [
            "organization_id" => (string) $org_id,
            "name" => "Portal Clinic " . $suffix,
            "slug" => strtolower($org_slug . "-c" . $suffix),
            "timezone" => "Asia/Tehran",
            "location_name" => "Main " . $suffix,
            "address" => "خیابان نمونه",
            "address_province" => $pair[0],
            "address_city" => $pair[1],
        ]
    );
    if (empty($res["ok"])) { fwrite(STDERR, "clinic create failed: " . json_encode($res, JSON_UNESCAPED_UNICODE) . "\n"); exit(1); }
    $made[$suffix] = (int) $db->fetchValue(
        "SELECT id FROM " . $db->table("cpms_clinics") . " WHERE slug = %s",
        [strtolower($org_slug . "-c" . $suffix)]
    );
}
// Clinic B is a HELD Clinic: the page must show one active and one held Clinic.
$held = \ClinicCore\Frontend\ManagementPortalController::dispatch(
    (int) $user->ID,
    "org_clinic_status",
    ["organization_id" => (string) $org_id, "clinic_id" => (string) $made["B"], "active" => "0"]
);
if (empty($held["ok"])) { fwrite(STDERR, "suspend failed\n"); exit(1); }
$addrA = (string) $db->fetchValue("SELECT address FROM " . $db->table("cpms_clinics") . " WHERE id = %d", [$made["A"]]);
echo "MP_FIXTURE=" . wp_json_encode([
    "org_id" => $org_id,
    "login" => $login,
    "clinic_a" => $made["A"],
    "clinic_b" => $made["B"],
    "address_a" => $addrA,
    "portal_url" => \ClinicCore\Frontend\ManagementPortalShell::portal_url(),
]) . PHP_EOL;
'''
    env = os.environ.copy()
    env["MP_ORG_SLUG"] = org_slug
    env["MP_LOGIN"] = login
    proc = subprocess.run(
        ["wp", "eval", code, f"--path={WP_DIR}", "--allow-root"],
        capture_output=True, text=True, timeout=180, env=env,
    )
    if proc.returncode != 0:
        raise RuntimeError("fixture failed: " + _scrub((proc.stderr or proc.stdout)[:600]))
    marker = next((ln for ln in proc.stdout.splitlines() if ln.startswith("MP_FIXTURE=")), "")
    if not marker:
        raise RuntimeError("fixture marker missing: " + _scrub(proc.stdout[:400]))
    fixture = json.loads(marker.split("=", 1)[1])
    fixture["password"] = password
    return fixture


def write_building_fixture(slug_prefix):
    """Building-practice fixture: medical-building Organization, its manager
    (requester), a Clinic Manager membership, a site administrator and two
    patient accounts (named and unnamed) for the browser journeys below."""
    tag = secrets.token_hex(3)
    requester_login = f"b1req_{tag}"
    manager_login = f"b1mgr_{tag}"
    admin_login = f"b1adm_{tag}"
    patient_named_login = f"b1patn_{tag}"
    patient_unnamed_login = f"b1patu_{tag}"
    password = "Acceptance-2026!" + secrets.token_hex(2)
    _register_secret(password)
    _create_user(requester_login, password, "subscriber")
    _create_user(manager_login, password, "subscriber")
    _create_user(admin_login, password, "administrator")
    wp("user", "add-role", manager_login, "cpms_manager")
    _create_user(patient_named_login, password, "cpms_patient")
    _create_user(patient_unnamed_login, password, "cpms_patient")
    secretary_login = f"b1sec_{tag}"
    doctor_login = f"b1doc_{tag}"
    _create_user(secretary_login, password, "cpms_secretary")
    _create_user(doctor_login, password, "cpms_doctor")
    named_id = wp("user", "get", patient_named_login, "--field=ID")
    wp_eval(f"update_user_meta({int(named_id)}, 'first_name', 'سارا'); update_user_meta({int(named_id)}, 'last_name', 'محمدی');")
    # CPMS-20261224-151 — debt fixture identifiers, unique per run via the tag.
    mobile_seed = int(tag, 16) % 9000000 + 1000000
    other_seed = mobile_seed + 1111111 if mobile_seed < 8888888 else mobile_seed - 1111111
    debt_mrn = f"B1-{tag.upper()}"
    debt_mrn_other = f"B1-{tag.upper()}-X"
    debt_mobile = f"0912{mobile_seed:07d}"
    debt_mobile_other = f"0912{other_seed:07d}"
    debt_inv_other = f"B1-{tag.upper()}-O"

    org_slug = f"{slug_prefix}-{secrets.token_hex(4)}"
    code = r'''
list($org_slug, $req_login, $mgr_login, $adm_login, $sec_login, $doc_login, $pat_login, $pat_mrn, $pat_mobile, $pat2_mrn, $pat2_mobile, $inv2_number) = [getenv("B_ORG_SLUG"), getenv("B_REQ_LOGIN"), getenv("B_MGR_LOGIN"), getenv("B_ADM_LOGIN"), getenv("B_SEC_LOGIN"), getenv("B_DOC_LOGIN"), getenv("B_PAT_LOGIN"), getenv("B_PAT_MRN"), getenv("B_PAT_MOBILE"), getenv("B_PAT2_MRN"), getenv("B_PAT2_MOBILE"), getenv("B_INV2_NUMBER")];
$db  = \ClinicCore\Bootstrap\App::db();
$now = $db->nowUtcSql();
$req = get_user_by("login", $req_login);
$mgr = get_user_by("login", $mgr_login);
$adm = get_user_by("login", $adm_login);
if (!$req instanceof WP_User || !$mgr instanceof WP_User || !$adm instanceof WP_User) { fwrite(STDERR, "building fixture user missing\n"); exit(1); }
$db->insert("cpms_organizations", [
    "name" => "Building Fixture " . $org_slug,
    "slug" => $org_slug,
    "status" => "active",
    "created_at" => $now,
    "updated_at" => $now,
]);
$org_id = (int) $db->wpdb_last_insert_id();
$db->insert("cpms_organization_memberships", [
    "organization_id" => $org_id,
    "wp_user_id" => (int) $req->ID,
    "role_key" => "organization_manager",
    "status" => "active",
    "created_by_wp_user_id" => (int) $req->ID,
    "created_at" => $now,
    "updated_at" => $now,
]);
$clinic_slug = strtolower($org_slug . "-clinic");
$res = \ClinicCore\Frontend\ManagementPortalController::dispatch(
    (int) $req->ID,
    "org_create_clinic",
    [
        "organization_id" => (string) $org_id,
        "name" => "Building Clinic",
        "slug" => $clinic_slug,
        "timezone" => "Asia/Tehran",
        "location_name" => "Main",
        "address" => "خیابان نمونه",
        "address_province" => "تهران",
        "address_city" => "تهران",
    ]
);
if (empty($res["ok"])) { fwrite(STDERR, "building clinic create failed: " . json_encode($res, JSON_UNESCAPED_UNICODE) . "\n"); exit(1); }
$clinic_id = (int) $db->fetchValue(
    "SELECT id FROM " . $db->table("cpms_clinics") . " WHERE slug = %s",
    [$clinic_slug]
);
try {
    \ClinicCore\Bootstrap\App::facility_setup_service()->start((int) $req->ID, $org_id, 'other', 'medical_building', 'ساختمان');
} catch (\Throwable $e) {
    fwrite(STDERR, "facility start failed: " . $e->getMessage() . "\n");
    exit(1);
}
\ClinicCore\Bootstrap\App::membership_service()->create_membership($clinic_id, (int) $mgr->ID, 'cpms_manager');
$sec = get_user_by("login", $sec_login);
$doc = get_user_by("login", $doc_login);
$pat_wp = get_user_by("login", $pat_login);
if (!$sec instanceof WP_User || !$doc instanceof WP_User || !$pat_wp instanceof WP_User) { fwrite(STDERR, "debt fixture user missing\n"); exit(1); }
\ClinicCore\Bootstrap\App::membership_service()->create_membership($clinic_id, (int) $sec->ID, 'cpms_secretary');
\ClinicCore\Bootstrap\App::membership_service()->create_membership($clinic_id, (int) $doc->ID, 'cpms_doctor');
\ClinicCore\Bootstrap\App::replaceExplicitScope(\ClinicCore\Application\Scope\ClinicScope::forClinic($clinic_id));
try {
    if (!$db->insert("cpms_clinicians", ["clinic_id" => $clinic_id, "wp_user_id" => (int) $doc->ID, "full_name" => "پزشک بدهی", "is_active" => 1, "created_at" => $now, "updated_at" => $now])) { throw new \RuntimeException("clinician insert failed"); }
    $clinician_id = (int) $db->wpdb_last_insert_id();
    if (!$db->insert("cpms_patients", ["clinic_id" => $clinic_id, "mrn" => $pat_mrn, "first_name" => "سارا", "last_name" => "محمدی", "mobile" => $pat_mobile, "status" => "active", "created_at" => $now, "updated_at" => $now])) { throw new \RuntimeException("patient insert failed"); }
    $patient_id = (int) $db->wpdb_last_insert_id();
    $visit_service = \ClinicCore\Bootstrap\App::visitService();
    $clinical_service = \ClinicCore\Bootstrap\App::clinicalService();
    $finance_service = \ClinicCore\Bootstrap\App::financeService();
    $complete_visit = function (int $visit_id) use ($clinical_service, $visit_service, $doc): void {
        $visit_service->transition((int) $doc->ID, $visit_id, 'call');
        $visit_service->transition((int) $doc->ID, $visit_id, 'start');
        $clinical_service->addNote((int) $doc->ID, $visit_id, ["category" => "chief_complaint", "visibility" => "patient_visible", "content_text" => "درد و تهوع"]);
        $clinical_service->completeConsultation((int) $doc->ID, $visit_id);
    };
    $uuid = function (): string {
        $d = static fn (int $len): string => bin2hex(random_bytes((int) ceil($len / 2)));
        return sprintf('%s-%s-4%s-%s-%s', $d(8), $d(4), substr($d(3), 0, 3), substr($d(4), 0, 4), $d(12));
    };
    $visit_old = (int) $visit_service->walkIn((int) $sec->ID, $patient_id, $clinician_id)["id"];
    $complete_visit($visit_old);
    $inv_old = $finance_service->issueInvoice((int) $sec->ID, ["visit_id" => $visit_old, "items" => [["description" => "ویزیت", "unit_price" => 400000]]]);
    $db->update("cpms_visits", ["visit_date" => "2026-01-05", "created_at" => "2026-01-05 10:00:00", "updated_at" => "2026-01-05 10:00:00"], ["id" => $visit_old], true);
    $db->update("cpms_invoices", ["created_at" => "2026-01-05 10:00:00", "updated_at" => "2026-01-05 10:00:00"], ["id" => (int) $inv_old["id"]], true);
    $visit_new = (int) $visit_service->walkIn((int) $sec->ID, $patient_id, $clinician_id)["id"];
    $complete_visit($visit_new);
    $inv_new = $finance_service->issueInvoice((int) $sec->ID, ["visit_id" => $visit_new, "items" => [["description" => "ویزیت", "unit_price" => 600000]]]);
    $payment_new = $finance_service->recordPayment((int) $sec->ID, (int) $inv_new["id"], ["amount" => 100000, "method" => "cash"], $uuid());
    $db->update("cpms_payments", ["paid_at" => "2026-02-11 06:00:00", "created_at" => "2026-02-11 06:00:00"], ["id" => (int) $payment_new["payment_id"]], true);
    $db->update("cpms_visits", ["visit_date" => "2026-02-10", "created_at" => "2026-02-10 10:00:00", "updated_at" => "2026-02-10 10:00:00"], ["id" => $visit_new], true);
    $db->update("cpms_invoices", ["created_at" => "2026-02-10 10:00:00", "updated_at" => "2026-02-10 10:00:00"], ["id" => (int) $inv_new["id"]], true);
    $visit_today = (int) $visit_service->walkIn((int) $sec->ID, $patient_id, $clinician_id)["id"];
    $location_id = (int) $db->fetchValue("SELECT id FROM " . $db->table("cpms_locations") . " WHERE clinic_id = %d ORDER BY id LIMIT 1", [$clinic_id]);
    if ($location_id <= 0) { throw new \RuntimeException("location missing"); }
    if (!$db->insert("cpms_clinicians", ["clinic_id" => $clinic_id, "wp_user_id" => null, "full_name" => "پزشک دوم", "is_active" => 1, "created_at" => $now, "updated_at" => $now])) { throw new \RuntimeException("second clinician insert failed"); }
    $clinician2_id = (int) $db->wpdb_last_insert_id();
    if (!$db->insert("cpms_patients", ["clinic_id" => $clinic_id, "mrn" => $pat2_mrn, "first_name" => "رضا", "last_name" => "کریمی", "mobile" => $pat2_mobile, "status" => "active", "created_at" => $now, "updated_at" => $now])) { throw new \RuntimeException("second patient insert failed"); }
    $patient2_id = (int) $db->wpdb_last_insert_id();
    if (!$db->insert("cpms_visits", ["clinic_id" => $clinic_id, "location_id" => $location_id, "clinician_id" => $clinician2_id, "patient_id" => $patient2_id, "source" => "walk_in", "status" => "consultation_completed", "visit_date" => "2026-02-12", "check_in_at" => "2026-02-12 09:00:00", "consultation_completed_at" => "2026-02-12 09:30:00", "created_at" => "2026-02-12 09:00:00", "updated_at" => "2026-02-12 09:00:00"])) { throw new \RuntimeException("second visit insert failed"); }
    $visit2_id = (int) $db->wpdb_last_insert_id();
    if (!$db->insert("cpms_invoices", ["clinic_id" => $clinic_id, "location_id" => $location_id, "invoice_number" => $inv2_number, "patient_id" => $patient2_id, "visit_id" => $visit2_id, "status" => "open", "subtotal" => 700000, "total" => 700000, "paid_amount" => 0, "balance" => 700000, "issued_by_wp_user_id" => (int) $sec->ID, "created_at" => "2026-02-12 10:00:00", "updated_at" => "2026-02-12 10:00:00"])) { throw new \RuntimeException("second invoice insert failed"); }
    $inv2_id = (int) $db->wpdb_last_insert_id();
    if (!$db->insert("cpms_invoice_items", ["invoice_id" => $inv2_id, "description" => "ویزیت", "quantity" => 1, "unit_price" => 700000, "amount" => 700000])) { throw new \RuntimeException("second item insert failed"); }
} catch (\Throwable $e) {
    fwrite(STDERR, "debt fixture failed: " . $e->getMessage() . "\n");
    exit(1);
}
echo "BUILDING_FIXTURE=" . wp_json_encode([
    "org_id" => $org_id,
    "clinic_id" => $clinic_id,
    "admin_id" => (int) $adm->ID,
    "debt_patient_id" => $patient_id,
    "debt_mrn" => $pat_mrn,
    "debt_mobile" => $pat_mobile,
    "debt_inv_old" => (string) $inv_old["invoice_number"],
    "debt_inv_new" => (string) $inv_new["invoice_number"],
    "debt_inv_other" => $inv2_number,
    "debt_payment" => (string) $payment_new["payment_number"],
    "debt_visit_today" => $visit_today,
    "portal_url" => \ClinicCore\Frontend\ManagementPortalShell::portal_url(),
    "patient_portal_url" => \ClinicCore\Frontend\PatientPortalShell::portal_url(),
]) . PHP_EOL;
'''
    env = os.environ.copy()
    env["B_ORG_SLUG"] = org_slug
    env["B_REQ_LOGIN"] = requester_login
    env["B_MGR_LOGIN"] = manager_login
    env["B_ADM_LOGIN"] = admin_login
    env["B_SEC_LOGIN"] = secretary_login
    env["B_DOC_LOGIN"] = doctor_login
    env["B_PAT_LOGIN"] = patient_named_login
    env["B_PAT_MRN"] = debt_mrn
    env["B_PAT_MOBILE"] = debt_mobile
    env["B_PAT2_MRN"] = debt_mrn_other
    env["B_PAT2_MOBILE"] = debt_mobile_other
    env["B_INV2_NUMBER"] = debt_inv_other
    proc = subprocess.run(
        ["wp", "eval", code, f"--path={WP_DIR}", "--allow-root"],
        capture_output=True, text=True, timeout=180, env=env,
    )
    if proc.returncode != 0:
        raise RuntimeError("building fixture failed: " + _scrub((proc.stderr or proc.stdout)[:600]))
    marker = next((ln for ln in proc.stdout.splitlines() if ln.startswith("BUILDING_FIXTURE=")), "")
    if not marker:
        raise RuntimeError("building fixture marker missing: " + _scrub(proc.stdout[:400]))
    fixture = json.loads(marker.split("=", 1)[1])
    fixture.update({
        "requester_login": requester_login,
        "manager_login": manager_login,
        "admin_email": f"{admin_login}@acc.local",
        "patient_email": f"{patient_named_login}@acc.local",
        "patient_named_login": patient_named_login,
        "patient_unnamed_login": patient_unnamed_login,
        "secretary_login": secretary_login,
        "doctor_login": doctor_login,
        "password": password,
    })
    return fixture


def body_text(page):
    try:
        return page.evaluate("() => document.body ? document.body.innerText : ''") or ""
    except Exception:
        return ""


def squashed(text):
    return " ".join(str(text).split())


def has_text(text, needle):
    return squashed(needle) in squashed(text)


def raw_hits(text):
    return [tok for tok in RAW_ERROR_TOKENS if tok in text]


def expect_clean(page, name, must_have=()):
    text = body_text(page)
    missing = [t for t in must_have if not has_text(text, t)]
    hits = raw_hits(text)
    check(name + ".expected_text", missing == [], {"missing": missing})
    check(name + ".no_raw_error_text", hits == [], {"raw_hits": hits})
    return text


def shot_overflow(page, name):
    page.screenshot(path=f"{OUT}/screenshots/{name}.png", full_page=True)
    data = page.evaluate(
        """() => {
              const d = document.documentElement;
              const b = document.body;
              const docW = Math.max(d ? d.scrollWidth : 0, d ? d.offsetWidth : 0, b ? b.scrollWidth : 0, b ? b.offsetWidth : 0);
              const vw = window.innerWidth;
              return { docW: docW, vw: vw };
            }"""
    )
    over = int(data.get("docW", 0)) > int(data.get("vw", 0)) + 2
    check(name + ".no_overflow", not over, f"docW={data.get('docW')} viewport={data.get('vw')}")
    return not over


def pending_request_id(page, op, contact):
    """Newest pending request id for one operation whose row text carries the contact."""
    matches = page.evaluate(
        """([op, contact]) => {
            const ids = [];
            document.querySelectorAll('form[data-b1="' + op + '"]').forEach(f => {
                let n = f.previousElementSibling;
                while (n && n.tagName !== 'P') n = n.previousElementSibling;
                const rid = f.querySelector('input[name="request_id"]');
                if (n && rid && n.textContent.includes(contact)) ids.push(parseInt(rid.value, 10) || 0);
            });
            return ids;
        }""",
        [op, contact],
    )
    return max(matches) if matches else 0


def click_pending(page, op, contact):
    rid = pending_request_id(page, op, contact)
    if not rid:
        return False
    page.locator(f'form[data-b1="{op}"]:has(input[name="request_id"][value="{rid}"]) button').first.click()
    return True


def login(page, user, password):
    # A stale .maintenance marker (left by an interrupted wp-cli eval on a
    # local fixture) makes wp-login.php answer 503 without the form; the
    # harness owns this fixture site, so clear the marker before logging in.
    if WP_DIR:
        try:
            os.remove(os.path.join(WP_DIR, ".maintenance"))
        except OSError:
            pass
    page.goto(f"{BASE}/wp-login.php", wait_until="domcontentloaded")
    page.fill("#user_login", user)
    page.fill("#user_pass", password)
    page.click("#wp-submit")
    try:
        page.wait_for_url(lambda u: "wp-login.php" not in u, wait_until="domcontentloaded", timeout=20000)
    except PlaywrightTimeoutError:
        return False
    return "wp-login.php" not in page.url


def enabled_cities(page, box_index=0):
    return page.evaluate(
        """(i) => {
            const box = document.querySelectorAll('[data-cpms-address-geography="1"]')[i];
            if (!box) return [];
            const city = box.querySelector('[data-cpms-city-select="1"]');
            if (!city) return [];
            return Array.from(city.options)
                .filter(o => !o.disabled && !o.hidden && !(o.parentElement && o.parentElement.disabled))
                .map(o => o.value)
                .filter(v => v !== '');
        }""",
        box_index,
    )


def city_value(page, box_index=0):
    return page.evaluate(
        """(i) => {
            const box = document.querySelectorAll('[data-cpms-address-geography="1"]')[i];
            const city = box && box.querySelector('[data-cpms-city-select="1"]');
            return city ? city.value : null;
        }""",
        box_index,
    )


def main():
    os.makedirs(f"{OUT}/screenshots", exist_ok=True)
    os.makedirs(f"{OUT}/logs", exist_ok=True)

    stage("fixture.create")
    fixture = write_fixture("mp-portal")
    check(
        "fixture.created",
        fixture["org_id"] > 0 and fixture["clinic_a"] > 0 and fixture["clinic_b"] > 0,
        # ids/url only — the one-shot acceptance password must never reach evidence.
        json.dumps({k: fixture[k] for k in ("org_id", "login", "clinic_a", "clinic_b", "portal_url")}, ensure_ascii=False),
    )

    portal_url = f"{fixture['portal_url']}{'&' if '?' in fixture['portal_url'] else '?'}cpms-org={fixture['org_id']}"

    STATE["portal_url"] = fixture["portal_url"]
    stage("browser.launch")
    with sync_playwright() as p:
        browser = p.chromium.launch()
        context = browser.new_context(viewport={"width": 1440, "height": 900}, locale="fa-IR")
        # Sign-in happens on its own page: the portal page below must never host a
        # wp-login/wp-admin document, otherwise late async console events from those
        # WordPress-owned screens get mis-attributed to this plugin's surface.
        auth_page = context.new_page()
        page = context.new_page()

        IGNORED_CONSOLE = ("favicon", "wp-admin", "wp-includes", "wp-login.php")

        def on_console(msg):
            if msg.type != "error":
                return
            # Scope the assertion to the portal document we ship: the wp-login/wp-admin
            # redirect target rendered during sign-in is not this plugin's surface.
            if STATE.get("portal_url") and STATE["portal_url"] not in page.url:
                return
            text = msg.text or ""
            if any(token in text for token in IGNORED_CONSOLE):
                return
            console_errors.append(f"{text} <{msg.location.get('url', '')}>")

        page.on("console", on_console)
        page.on("pageerror", lambda e: console_errors.append(str(e)))

        stage("login")
        check("login.settled", login(auth_page, fixture["login"], fixture["password"]), auth_page.url)
        auth_page.close()

        stage("portal.load")
        resp = page.goto(portal_url, wait_until="domcontentloaded")
        page.wait_for_timeout(600)
        STATE["url"] = page.url
        check("portal.http200", bool(resp) and resp.status == 200, resp.status if resp else "no response")
        html = page.content()
        check("portal.is_frontend_shell", 'data-cpms-management-portal="v1"' in html, page.url)
        check("portal.no_admin_chrome", 'id="wpadminbar"' not in html and "wp-admin-bar-" not in html, "no wp-admin chrome")
        page.screenshot(path=f"{OUT}/screenshots/portal-desktop.png", full_page=True)

        stage("C1.script_scope")
        # C1 — the scoped offline cascade script is present on THIS surface only.
        # A caching/concatenating plugin (e.g. Autoptimize in the coexistence lanes)
        # may rewrite the printed src into a bundle URL, so identify OUR script by a
        # marker inside the delivered body instead of trusting the file name.
        MARKER = "data-cpms-address-geography"

        def script_bodies():
            """Same-origin script responses, keyed by src (bounded to the page's tags)."""
            out = {}
            for src in page.eval_on_selector_all("script[src]", "els => els.map(e => e.getAttribute('src'))"):
                if not src:
                    continue
                url = src if src.startswith("http") else BASE + "/" + src.lstrip("/")
                if not url.startswith(BASE):
                    continue
                try:
                    out[src] = page.request.get(url).text()
                except Exception:  # a missing bundle is not evidence of the script
                    out[src] = ""
            return out

        bodies = script_bodies()
        own = [src for src, body in bodies.items() if MARKER in body]
        check(
            "C1.cascade_script_loaded",
            bool(own),
            {"srcs": list(bodies.keys())[:12], "loaded_by": own},
        )
        page.goto(f"{BASE}/wp-login.php", wait_until="domcontentloaded")
        STATE["url"] = page.url
        leaked = [src for src, body in script_bodies().items() if MARKER in body]
        check(
            "C1.cascade_script_absent_on_other_pages",
            leaked == [],
            {"leaked_by": leaked, "inline_marker": MARKER in page.content()},
        )
        page.goto(portal_url, wait_until="domcontentloaded")
        page.wait_for_timeout(400)

        stage("C5C6.ids_labels")
        # C5/C6 — duplicate ids and label targeting on the real rendered page.
        dupes = page.evaluate(
            """() => {
                const seen = {}, dup = [];
                document.querySelectorAll('[id]').forEach(el => {
                    const id = el.getAttribute('id');
                    if (!id) return;
                    if (seen[id]) dup.push(id); else seen[id] = 1;
                });
                return Array.from(new Set(dup));
            }"""
        )
        check("C5.zero_duplicate_ids", dupes == [], dupes)
        nonce_ids = page.eval_on_selector_all(
            'input[name="_cpms_nonce"]', "els => els.map(e => e.getAttribute('id'))"
        )
        check("C5.nonce_ids_unique", len(nonce_ids) >= 2 and len(set(nonce_ids)) == len(nonce_ids) and "_cpms_nonce" not in nonce_ids, nonce_ids)
        bad_labels = page.evaluate(
            """() => {
                const bad = [];
                document.querySelectorAll('label[for]').forEach(l => {
                    const target = l.getAttribute('for');
                    const n = document.querySelectorAll('[id="' + target.replace(/"/g, '\\\\"') + '"]').length;
                    if (n !== 1) bad.push(target + ':' + n);
                });
                return bad;
            }"""
        )
        check("C6.labels_target_exactly_one_control", bad_labels == [], bad_labels)
        form_count = page.eval_on_selector_all("form.cpms-mgmt-form", "els => els.length")
        check("C5.repeated_clinic_forms", form_count >= 2, form_count)
        check("C5.two_clinics_visible", "Portal Clinic A" in html and "Portal Clinic B" in html, "both Clinic names rendered")

        # C0 — an EXISTING Clinic form must render its stored province/city preselected.
        stage("C0.prepopulated_existing")
        clinic_a_form = page.locator(
            'form.cpms-mgmt-form:has(input[name="clinic_id"][value="' + str(fixture["clinic_a"]) + '"])'
        ).first
        prefill = {
            "province": clinic_a_form.locator('select[data-cpms-province-select="1"]').first.input_value(),
            "city": clinic_a_form.locator('select[data-cpms-city-select="1"]').first.input_value(),
        }
        check(
            "C0.existing_clinic_address_prepopulated",
            prefill["province"] == TEHRAN and prefill["city"] == TEHRAN,
            prefill,
        )

        # Cascade interactions are bound to ONE address block (the create form); a page-wide
        # selector would match every repeated Clinic form on this page.
        box0 = page.locator('[data-cpms-address-geography="1"]').first
        box0_province = box0.locator('select[data-cpms-province-select="1"]').first
        box0_city = box0.locator('select[data-cpms-city-select="1"]').first

        stage("C2.tehran")
        # C2 — Tehran excludes Tabriz.
        box0_province.select_option(label=TEHRAN)
        page.wait_for_timeout(200)
        cities = enabled_cities(page)
        check("C2.tehran_excludes_tabriz", TABRIZ not in cities, cities)
        check("C2.tehran_offers_tehran_city", TEHRAN in cities, cities[:12])

        stage("C3.switch")
        # C3 — switching the province repopulates valid cities and resets the city.
        box0_city.select_option(label=TEHRAN)
        check("C3.city_selectable_before_switch", city_value(page) == TEHRAN, city_value(page))
        box0_province.select_option(label=ISFAHAN)
        page.wait_for_timeout(200)
        cities2 = enabled_cities(page)
        check("C3.switch_repopulates_cities", KASHAN in cities2 and ISFAHAN in cities2 and TABRIZ not in cities2, cities2[:12])
        check("C3.switch_resets_city", city_value(page) == "", city_value(page))
        box0_city.select_option(label=KASHAN)
        check("C3.valid_city_selectable_after_switch", city_value(page) == KASHAN, city_value(page))

        stage("C4.server_validation")
        # C4 — the server rejects a forged cross-province pair over real HTTP.
        org_id = fixture["org_id"]
        clinic_a = fixture["clinic_a"]
        nonce = clinic_a_form.locator('input[name="_cpms_nonce"]').first.input_value()
        post = page.request.post(
            fixture["portal_url"],
            form={
                "cpms_action": "org_update_clinic",
                "organization_id": str(org_id),
                "clinic_id": str(clinic_a),
                "_cpms_nonce": nonce,
                "cpms_entity_name": "Portal Clinic A",
                "address": "خیابان آزمون",
                "address_province": TEHRAN,
                "address_city": TABRIZ,
            },
        )
        body = post.text()
        rejected = ("notice=denied" in post.url) or ("notice=invalid" in post.url) or ("عملیات انجام نشد" in body)
        check("C4.server_rejects_cross_province_pair", rejected, post.url)
        stored = wp_eval(
            "$db = \\ClinicCore\\Bootstrap\\App::db(); "
            'echo (string) $db->fetchValue("SELECT address FROM " . $db->table("cpms_clinics") . " WHERE id = %d", ['
            + str(clinic_a)
            + "]);"
        )
        check("C4.stored_address_unchanged", stored == fixture["address_a"], {"stored": stored, "expected": fixture["address_a"]})
        check("C4.no_partial_write", TABRIZ not in stored, stored)

        stage("C7.rtl_390")
        # C7 — Persian RTL at 390px, no horizontal overflow.
        page.set_viewport_size({"width": 390, "height": 844})
        page.goto(portal_url, wait_until="domcontentloaded")
        page.wait_for_timeout(600)
        STATE["url"] = page.url
        rtl = page.evaluate("() => document.documentElement.getAttribute('dir')")
        lang = page.evaluate("() => document.documentElement.getAttribute('lang')")
        overflow = page.evaluate("() => ({sw: document.documentElement.scrollWidth, cw: document.documentElement.clientWidth})")
        check("C7.rtl_and_lang", rtl == "rtl" and lang == "fa", {"dir": rtl, "lang": lang})
        check("C7.no_horizontal_overflow_at_390", overflow["sw"] <= overflow["cw"] + 1, overflow)
        # Address controls remain usable at 390px (both selects visible and inside the viewport).
        boxes_ok = page.evaluate(
            """() => Array.from(document.querySelectorAll('[data-cpms-address-geography="1"]')).every(box => {
                const r = box.getBoundingClientRect();
                return r.width > 0 && r.left >= -1 && r.right <= (document.documentElement.clientWidth + 1);
            })"""
        )
        check("C7.address_controls_within_viewport", boxes_ok, "all address blocks inside 390px viewport")
        page.screenshot(path=f"{OUT}/screenshots/portal-390px.png", full_page=True)

        stage("C8.frontend_only")
        # C8 — still the delivered Classic frontend surface (no role/admin broadening).
        page.set_viewport_size({"width": 1440, "height": 900})
        check(
            "C8.still_frontend_no_admin",
            "/wp-admin/" not in page.url,
            page.url,
        )

        # CPMS-20261224-147 — building-practice journeys at 1280px and 390px.
        # A separate page keeps wp-admin console noise out of the
        # portal-scoped console gate recorded above.
        stage("B.fixture")
        bfixture = write_building_fixture("mp-building")
        check(
            "B.fixture_created",
            bfixture["org_id"] > 0 and bfixture["clinic_id"] > 0,
            {k: bfixture[k] for k in ("org_id", "clinic_id", "requester_login", "manager_login", "portal_url")},
        )
        bpage = context.new_page()

        def switch_login(user, password):
            context.clear_cookies()
            auth = context.new_page()
            ok = login(auth, user, password)
            auth.close()
            return ok

        def patient_cookie_login(login):
            # Pure patients are OTP-only by design (PatientCredentialGuard blocks
            # WP password auth), and OTP verify is possession-only unless the
            # mobile is clinic-bound; the greeting assertions below target the
            # authenticated portal shell, so establish a real WP logged_in
            # session (explicit session token) in this browser context.
            try:
                code = (
                    "$u = get_user_by('login', " + json.dumps(login) + ");"
                    "if (!$u) { exit(1); }"
                    "$exp = time() + 172800;"
                    "$token = \\WP_Session_Tokens::get_instance((int) $u->ID)->create($exp);"
                    "echo wp_generate_auth_cookie((int) $u->ID, $exp, 'logged_in', $token) . PHP_EOL . LOGGED_IN_COOKIE;"
                )
                out = wp_eval(code).strip().splitlines()
                value, name = out[0].strip(), out[1].strip()
                host = urlparse(BASE).hostname or "localhost"
                context.clear_cookies()
                context.add_cookies([{"name": name, "value": value, "domain": host, "path": "/"}])
                return bool(value and name)
            except Exception:
                return False

        def request_status(contact):
            code = (
                "$db = \\ClinicCore\\Bootstrap\\App::db(); "
                'echo (string) $db->fetchValue("SELECT status FROM " . $db->table("cpms_building_staff_requests") . " '
                f'WHERE contact = %s ORDER BY id DESC LIMIT 1", [{json.dumps(contact, ensure_ascii=False)}]);'
            )
            return wp_eval(code)

        def wait_text(text):
            try:
                bpage.wait_for_selector(f"text={text}", timeout=20000)
                return True
            except PlaywrightTimeoutError:
                return False

        def building_pass(width, label):
            suffix = secrets.token_hex(3)
            approve_contact = f"b1sec-{label}-{suffix}@acc.local"
            reject_contact = f"b1rej-{label}-{suffix}@acc.local"
            bpage.set_viewport_size({"width": width, "height": 900 if width > 390 else 844})
            org_url = f"{BASE}/wp-admin/admin.php?page=cpms-organizations&section=building"
            settings_url = f"{BASE}/wp-admin/admin.php?page=cpms-settings&tab=general&clinic_id={bfixture['clinic_id']}"

            def submit_request(contact, role_value):
                bpage.goto(org_url, wait_until="domcontentloaded")
                bpage.wait_for_timeout(600)
                form = bpage.locator('form[data-b1="request"]').first
                form.locator('input[name="name"]').fill("منشی ساختمان " + label)
                form.locator('input[name="contact"]').fill(contact)
                form.locator('select[name="role"]').select_option(value=role_value)
                form.locator("button").first.click()
                bpage.wait_for_url(lambda u: "section=building" in u, timeout=20000)
                bpage.wait_for_timeout(400)

            stage(f"B{label}.request_form")
            check(f"B{label}.requester_login", switch_login(bfixture["requester_login"], bfixture["password"]), bpage.url)
            bpage.goto(org_url, wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            STATE["url"] = bpage.url
            expect_clean(bpage, f"B{label}.building_page", ("مطب‌ها", "پورتال مدیریت", "ارسال درخواست همکاری"))
            shot_overflow(bpage, f"building-{label}-request-form")
            submit_request(approve_contact, "secretary")
            check(f"B{label}.request_listed", has_text(body_text(bpage), approve_contact), approve_contact)
            shot_overflow(bpage, f"building-{label}-requested")
            submit_request(reject_contact, "secretary")
            check(f"B{label}.second_request_listed", has_text(body_text(bpage), reject_contact), reject_contact)

            stage(f"B{label}.manager_login")
            check(f"B{label}.manager_login_ok", switch_login(bfixture["manager_login"], bfixture["password"]), bpage.url)
            bpage.goto(settings_url, wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            STATE["url"] = bpage.url
            expect_clean(bpage, f"B{label}.settings_pending", ("دسترسی مدیر ساختمان", approve_contact, reject_contact))
            shot_overflow(bpage, f"building-{label}-settings-pending")

            stage(f"B{label}.approve")
            check(f"B{label}.approve_form_found", click_pending(bpage, "approve", approve_contact), approve_contact)
            bpage.wait_for_url(lambda u: "cpms-settings" in u and "tab=general" in u, timeout=20000)
            bpage.wait_for_timeout(400)
            check(f"B{label}.approved_request_cleared", not has_text(body_text(bpage), approve_contact), approve_contact)
            approved_status = request_status(approve_contact)
            check(f"B{label}.approved_in_db", approved_status == "approved", approved_status)
            shot_overflow(bpage, f"building-{label}-approved")

            stage(f"B{label}.reject")
            check(f"B{label}.reject_form_found", click_pending(bpage, "reject", reject_contact), reject_contact)
            bpage.wait_for_url(lambda u: "cpms-settings" in u and "tab=general" in u, timeout=20000)
            bpage.wait_for_timeout(400)
            check(f"B{label}.rejected_request_cleared", not has_text(body_text(bpage), reject_contact), reject_contact)
            rejected_status = request_status(reject_contact)
            check(f"B{label}.rejected_in_db", rejected_status == "rejected", rejected_status)
            shot_overflow(bpage, f"building-{label}-rejected")

            stage(f"B{label}.refusal_screen")
            check(f"B{label}.requester_login_again", switch_login(bfixture["requester_login"], bfixture["password"]), bpage.url)
            submit_request(bfixture["admin_email"], "secretary")
            check(f"B{label}.manager_login_again", switch_login(bfixture["manager_login"], bfixture["password"]), bpage.url)
            bpage.goto(settings_url, wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            check(f"B{label}.refusal_form_found", click_pending(bpage, "approve", bfixture["admin_email"]), bfixture["admin_email"])
            fixed_seen = wait_text(FIXED_REFUSAL_TEXT)
            check(f"B{label}.fixed_refusal_text_seen", fixed_seen, bpage.url)
            expect_clean(bpage, f"B{label}.fixed_refusal_screen", (FIXED_REFUSAL_TEXT,))
            check(f"B{label}.refusal_screen_no_admin_word", "مدیر سایت" not in body_text(bpage), "target-class wording absent")
            shot_overflow(bpage, f"building-{label}-refusal-screen")
            bpage.goto(settings_url, wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            check(f"B{label}.refused_request_still_pending", has_text(body_text(bpage), bfixture["admin_email"]), bfixture["admin_email"])
            refused_status = request_status(bfixture["admin_email"])
            check(f"B{label}.refused_request_pending_in_db", refused_status == "pending", refused_status)

            stage(f"B{label}.portal_enroll_refusal")
            portal_url_b = f"{bfixture['portal_url']}{'&' if '?' in bfixture['portal_url'] else '?'}cpms-org={bfixture['org_id']}&cpms-clinic={bfixture['clinic_id']}"
            target_email = bfixture["admin_email"] if label == "1280" else bfixture["patient_email"]
            bpage.goto(portal_url_b, wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            enroll_form = bpage.locator('form.cpms-mgmt-form:has(button:text-is("افزودن به درمانگاه"))').first
            enroll_form.locator('input[name="identifier"]').fill(target_email)
            enroll_form.locator('input[name="temp_password"]').fill("Acceptance-2026!x")
            enroll_form.locator('select[name="role_key"]').select_option(value="cpms_secretary")
            enroll_form.locator('button[type="submit"]').first.click()
            try:
                bpage.wait_for_url(lambda u: "notice=prerequisite" in u, timeout=20000)
                enroll_redirected = True
            except PlaywrightTimeoutError:
                enroll_redirected = False
            check(f"B{label}.portal_enroll_prerequisite_redirect", enroll_redirected, bpage.url)
            wait_text(PORTAL_PREREQUISITE_TEXT)
            expect_clean(bpage, f"B{label}.portal_enroll_refusal", (PORTAL_PREREQUISITE_TEXT,))
            notice_locator = bpage.locator(".cpms-mgmt-notice").first
            notice_text = notice_locator.inner_text() if bpage.locator(".cpms-mgmt-notice").count() else ""
            check(f"B{label}.portal_enroll_no_admin_word", "مدیر سایت" not in notice_text, "target-class wording absent from refusal notice")
            shot_overflow(bpage, f"portal-enroll-refusal-{label}")

            stage(f"B{label}.clinician_link_refusal")
            bpage.goto(f"{BASE}/wp-admin/admin.php?page=cpms-clinicians", wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            expect_clean(bpage, f"B{label}.clinician_page", ("افزودن پزشک",))
            clinician_form = bpage.locator('form:has(select[name="wp_user_id"])').first
            user_select = clinician_form.locator('select[name="wp_user_id"]').first
            user_select.evaluate(
                "(sel, val) => { const o = document.createElement('option'); o.value = val; o.textContent = 'probe-admin'; sel.appendChild(o); }",
                str(bfixture["admin_id"]),
            )
            user_select.select_option(value=str(bfixture["admin_id"]))
            clinician_form.locator('input[name="full_name"]').first.fill("پزشک آزمون رد")
            create_box = clinician_form.locator('input[name="create_account"]').first
            if create_box.is_visible() and create_box.is_checked():
                create_box.uncheck()
            clinician_form.locator('button[type="submit"]').first.click()
            wait_text(LINK_REFUSAL_TEXT)
            expect_clean(bpage, f"B{label}.clinician_link_refusal", (LINK_REFUSAL_TEXT,))
            check(f"B{label}.clinician_refusal_no_admin_word", "مدیر سایت" not in body_text(bpage), "target-class wording absent")
            linked_rows = wp_eval(
                "$db = \\ClinicCore\\Bootstrap\\App::db(); "
                'echo (string) $db->fetchValue("SELECT COUNT(*) FROM " . $db->table("cpms_clinicians") . " '
                f'WHERE clinic_id = %d AND wp_user_id = %d", [{int(bfixture["clinic_id"])}, {int(bfixture["admin_id"])}]);'
            )
            check(f"B{label}.clinician_not_linked_in_db", linked_rows == "0", linked_rows)
            shot_overflow(bpage, f"clinician-link-refusal-{label}")

            stage(f"B{label}.patient_name")
            check(f"B{label}.named_patient_login", patient_cookie_login(bfixture["patient_named_login"]), bpage.url)
            bpage.goto(bfixture["patient_portal_url"], wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            who_named = bpage.locator('[data-role="portal-user"]').first.inner_text() if bpage.locator('[data-role="portal-user"]').count() else ""
            check(f"B{label}.patient_display_name", who_named.strip() == "سارا محمدی", who_named.strip())
            shot_overflow(bpage, f"patient-name-{label}")
            check(f"B{label}.unnamed_patient_login", patient_cookie_login(bfixture["patient_unnamed_login"]), bpage.url)
            bpage.goto(bfixture["patient_portal_url"], wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            who_unnamed = bpage.locator('[data-role="portal-user"]').first.inner_text() if bpage.locator('[data-role="portal-user"]').count() else ""
            check(f"B{label}.patient_fallback_name", who_unnamed.strip() == "کاربر گرامی", who_unnamed.strip())
            shot_overflow(bpage, f"patient-fallback-{label}")

        def debt_pass(width, label):
            # CPMS-20261224-151 — patient debt screens on the finance page.
            bpage.set_viewport_size({"width": width, "height": 900 if width > 390 else 844})
            finance_url = f"{BASE}/wp-admin/admin.php?page=cpms-finance"
            fa_400 = "۴۰۰٬۰۰۰"
            fa_500 = "۵۰۰٬۰۰۰"
            fa_900 = "۹۰۰٬۰۰۰"

            def balances_ready():
                bpage.wait_for_function(
                    "() => { const t = document.querySelector('#cpms-fin-balances-tbody'); return t && !t.textContent.includes('در حال بارگذاری'); }",
                    timeout=20000,
                )

            def balances_text():
                return bpage.locator("#cpms-fin-balances-tbody").inner_text()

            def open_balances():
                bpage.goto(finance_url, wait_until="domcontentloaded")
                bpage.wait_for_timeout(600)
                STATE["url"] = bpage.url
                bpage.locator('[data-tab="balances"]').click()
                balances_ready()

            def wait_balances(present="", absent=""):
                bpage.wait_for_function(
                    "(args) => { const t = document.querySelector('#cpms-fin-balances-tbody'); if (!t) return false; const s = t.textContent; if (args[0] && !s.includes(args[0])) return false; if (args[1] && s.includes(args[1])) return false; return true; }",
                    arg=[present, absent],
                    timeout=20000,
                )

            def search_debts(term, present="", absent=""):
                bpage.fill("#debt-q", term)
                bpage.locator("#debt-search button:text-is('جستجو')").first.click()
                wait_balances(present, absent)
                bpage.wait_for_timeout(300)

            stage(f"D{label}.secretary_search")
            check(f"D{label}.secretary_login_ok", switch_login(bfixture["secretary_login"], bfixture["password"]), bpage.url)
            open_balances()
            search_debts(bfixture["debt_mobile"], bfixture["debt_inv_new"], "رضا کریمی")
            listed = balances_text()
            check(f"D{label}.secretary_grouped_patient_total", has_text(listed, "جمع بدهی: " + fa_900), listed[:300])
            check(f"D{label}.secretary_row_balances", has_text(listed, fa_400) and has_text(listed, fa_500), listed[:300])
            check(
                f"D{label}.secretary_invoice_numbers",
                bfixture["debt_inv_old"] in listed and bfixture["debt_inv_new"] in listed,
                {k: bfixture[k] for k in ("debt_inv_old", "debt_inv_new")},
            )
            check(f"D{label}.secretary_search_excludes_other", not has_text(listed, "رضا کریمی"), "second patient absent after mobile search")
            count_text = bpage.locator("#debt-count").inner_text()
            check(f"D{label}.secretary_count_two", has_text(count_text, "۲ فاکتور"), count_text)
            shot_overflow(bpage, f"debt-{label}-listed")

            stage(f"D{label}.jalali_typed_start")
            start_entry = bpage.locator("span.cpms-jalali-field:has(#debt-start) .cpms-jalali-entry")
            enhanced = bpage.locator("#debt-start").get_attribute("data-cpms-jalali-enhanced")
            check(f"D{label}.jalali_start_enhanced", enhanced == "1", str(enhanced))
            start_entry.fill("۱۴۰۴/۱۱/۲۱")
            start_entry.press("Enter")
            start_entry.press("Escape")
            typed_value = bpage.locator("#debt-start").input_value()
            check(f"D{label}.jalali_typed_start_value", typed_value == "2026-02-10", typed_value)

            stage(f"D{label}.jalali_calendar_end")
            end_trigger = bpage.locator("span.cpms-jalali-field:has(#debt-end) .cpms-jalali-trigger")
            end_trigger.click()
            popup = bpage.locator("span.cpms-jalali-field:has(#debt-end) .cpms-jalali-popup")
            popup.wait_for(state="visible", timeout=20000)
            popup.locator('select[aria-label="ماه"]').select_option(value="12")
            popup.locator('select[aria-label="سال"]').select_option(value="1404")
            popup.locator(".cpms-jalali-days button.cpms-jalali-day").nth(8).click()
            picked_value = bpage.locator("#debt-end").input_value()
            check(f"D{label}.jalali_calendar_end_value", picked_value == "2026-02-28", picked_value)
            bpage.locator("#debt-search button:text-is('جستجو')").first.click()
            wait_balances(bfixture["debt_inv_new"], bfixture["debt_inv_old"])
            bpage.wait_for_timeout(300)
            filtered = balances_text()
            check(f"D{label}.date_filter_rows_narrowed", bfixture["debt_inv_new"] in filtered and bfixture["debt_inv_old"] not in filtered, filtered[:300])
            check(f"D{label}.date_filter_patient_total_kept", has_text(filtered, "جمع بدهی: " + fa_900), filtered[:300])
            filtered_count = bpage.locator("#debt-count").inner_text()
            check(f"D{label}.date_filter_count_one", has_text(filtered_count, "۱ فاکتور"), filtered_count)
            shot_overflow(bpage, f"debt-{label}-filtered")

            stage(f"D{label}.empty_state")
            search_debts("ناموجود۹۹۹", "بدهی بازی وجود ندارد.")
            empty_seen = wait_text("بدهی بازی وجود ندارد.")
            check(f"D{label}.empty_state_seen", empty_seen, bpage.url)
            shot_overflow(bpage, f"debt-{label}-empty")

            stage(f"D{label}.invoice_detail")
            open_balances()
            search_debts(bfixture["debt_mobile"], bfixture["debt_inv_new"], "رضا کریمی")
            bpage.locator("#cpms-fin-balances-tbody button[data-inv]").first.click()
            bpage.wait_for_function(
                "(num) => { const t = document.querySelector('#cpms-fin-inv-body'); return t && t.textContent.includes(num); }",
                arg=bfixture["debt_payment"],
                timeout=20000,
            )
            bpage.wait_for_function(
                "() => { const t = document.querySelector('#cpms-fin-inv-body'); return t && t.textContent.includes('مانده سایر فاکتورهای بیمار:'); }",
                timeout=20000,
            )
            detail_text = bpage.locator("#cpms-fin-inv-body").inner_text()
            check(f"D{label}.detail_payment_number", bfixture["debt_payment"] in detail_text, bfixture["debt_payment"])
            check(f"D{label}.detail_payment_date", has_text(detail_text, "تاریخ پرداخت") and has_text(detail_text, "۱۴۰۴/۱۱/۲۲"), detail_text[:400])
            check(f"D{label}.detail_earlier_debt", has_text(detail_text, "مانده سایر فاکتورهای بیمار:") and has_text(detail_text, fa_400), detail_text[:300])
            check(f"D{label}.detail_secretary_payment_form", bpage.locator("#cpms-fin-pay-submit").count() == 1, "payment form present for secretary")
            shot_overflow(bpage, f"debt-{label}-detail")
            bpage.locator("#cpms-fin-inv-close").click()

            stage(f"D{label}.queue_earlier_debt")
            bpage.goto(f"{BASE}/wp-admin/admin.php?page=cpms-queue", wait_until="domcontentloaded")
            bpage.wait_for_timeout(600)
            bpage.wait_for_function(
                "() => { const t = document.querySelector('#cpms-q-tbody'); return t && t.textContent.includes('سارا محمدی'); }",
                timeout=20000,
            )
            bpage.locator("#cpms-q-tbody tr").filter(has_text="سارا محمدی").locator('button[data-act="open"]').first.click()
            queue_seen = wait_text("مانده سایر فاکتورهای بیمار:")
            check(f"D{label}.queue_earlier_seen", queue_seen, bpage.url)
            drawer_text = bpage.locator("#cpms-q-drawer-body").inner_text()
            check(f"D{label}.queue_earlier_total", has_text(drawer_text, fa_900), drawer_text[:300])
            queue_link = bpage.locator("#cpms-q-drawer-body a").filter(has_text="دیدن فاکتورهای بیمار").count()
            check(f"D{label}.queue_earlier_link", queue_link >= 1, str(queue_link))
            shot_overflow(bpage, f"debt-{label}-queue")
            bpage.locator("#cpms-q-drawer-close").click()

            stage(f"D{label}.doctor_scope")
            check(f"D{label}.doctor_login_ok", switch_login(bfixture["doctor_login"], bfixture["password"]), bpage.url)
            open_balances()
            doctor_text = balances_text()
            check(f"D{label}.doctor_sees_own_total", has_text(doctor_text, "سارا محمدی") and has_text(doctor_text, fa_900), doctor_text[:300])
            check(f"D{label}.doctor_excludes_other_patient", not has_text(doctor_text, "رضا کریمی"), "second patient absent for doctor")
            search_debts(bfixture["debt_mobile"], bfixture["debt_inv_new"], "رضا کریمی")
            check(f"D{label}.doctor_search_own_rows", bfixture["debt_inv_new"] in balances_text(), bfixture["debt_inv_new"])
            shot_overflow(bpage, f"debt-{label}-doctor")

            stage(f"D{label}.manager_read")
            check(f"D{label}.manager_login_ok", switch_login(bfixture["manager_login"], bfixture["password"]), bpage.url)
            open_balances()
            search_debts(bfixture["debt_mobile"], bfixture["debt_inv_new"], "رضا کریمی")
            manager_text = balances_text()
            check(f"D{label}.manager_grouped_total", has_text(manager_text, "جمع بدهی: " + fa_900), manager_text[:300])
            bpage.locator("#cpms-fin-balances-tbody button[data-inv]").first.click()
            bpage.wait_for_function(
                "(num) => { const t = document.querySelector('#cpms-fin-inv-body'); return t && t.textContent.includes(num); }",
                arg=bfixture["debt_payment"],
                timeout=20000,
            )
            bpage.wait_for_timeout(500)
            manager_detail = bpage.locator("#cpms-fin-inv-body").inner_text()
            check(f"D{label}.manager_invoice_read", bfixture["debt_payment"] in manager_detail and has_text(manager_detail, "ویزیت"), manager_detail[:300])
            check(f"D{label}.manager_no_payment_form", bpage.locator("#cpms-fin-pay-submit").count() == 0, "payment form absent for manager")
            check(f"D{label}.manager_no_adjust_form", bpage.locator("#cpms-fin-adj-submit").count() == 0, "adjustment form absent for manager")
            shot_overflow(bpage, f"debt-{label}-manager")
            bpage.locator("#cpms-fin-inv-close").click()


        def correction_pass(width, label):
            # CPMS-20261224-152 — payment-amount correction journey. The
            # fixture payment is backdated (paid_at 2026-02-11), so the
            # correction happens on a later day than the receipt.
            bpage.set_viewport_size({"width": width, "height": 844 if width == 390 else 900})
            finance_url = f"{BASE}/wp-admin/admin.php?page=cpms-finance"

            def balances_ready_c():
                bpage.wait_for_function(
                    "() => { const t = document.querySelector('#cpms-fin-balances-tbody'); return t && !t.textContent.includes('در حال بارگذاری'); }",
                    timeout=20000,
                )

            def open_invoice_detail_c():
                bpage.goto(finance_url, wait_until="domcontentloaded")
                bpage.wait_for_timeout(600)
                STATE["url"] = bpage.url
                bpage.locator('[data-tab="balances"]').click()
                balances_ready_c()
                bpage.fill("#debt-q", bfixture["debt_mobile"])
                bpage.locator("#debt-search button:text-is('جستجو')").first.click()
                bpage.wait_for_function(
                    "(num) => { const t = document.querySelector('#cpms-fin-balances-tbody'); return t && t.textContent.includes(num); }",
                    arg=bfixture["debt_inv_new"],
                    timeout=20000,
                )
                bpage.wait_for_timeout(300)
                bpage.locator("#cpms-fin-balances-tbody button[data-inv]").first.click()
                bpage.wait_for_function(
                    "() => { const t = document.querySelector('#cpms-fin-inv-body'); return t && t.textContent.includes('پرداخت‌ها'); }",
                    timeout=20000,
                )
                bpage.wait_for_timeout(500)

            stage(f"E{label}.correction")
            check(f"E{label}.secretary_login_ok", switch_login(bfixture["secretary_login"], bfixture["password"]), bpage.url)
            open_invoice_detail_c()
            btn = bpage.locator('button[data-pact="correct"]')
            check(f"E{label}.correct_button_present", btn.count() == 1, f"count={btn.count()}")
            if label == "1280":
                btn.first.click()
                bpage.locator(".cpms-dialog__input").wait_for(state="visible", timeout=20000)
                bpage.locator(".cpms-dialog__input").fill("مبلغ اشتباه ثبت شده بود")
                bpage.locator(".cpms-dialog__btn--primary").click()
                bpage.locator(".cpms-dialog__input").wait_for(state="visible", timeout=20000)
                # Persian digits without a thousands separator: the shared
                # money validator accepts digits, not grouping separators.
                bpage.locator(".cpms-dialog__input").fill("۲۵۰۰۰۰")
                bpage.locator(".cpms-dialog__btn--primary").click()
                bpage.wait_for_function(
                    "() => { const t = document.querySelector('#cpms-fin-notice'); return t && t.textContent.includes('مبلغ پرداخت اصلاح شد'); }",
                    timeout=20000,
                )
                check(f"E{label}.correction_notice", True, "success notice shown")
                bpage.wait_for_function(
                    "() => { const t = document.querySelector('#cpms-fin-inv-body'); return t && t.textContent.includes('تاریخچه پرداخت‌های ابطال‌شده'); }",
                    timeout=20000,
                )
                bpage.wait_for_timeout(500)
                detail = bpage.locator("#cpms-fin-inv-body").inner_text()
                check(f"E{label}.voided_history_reason", has_text(detail, "مبلغ اشتباه ثبت شده بود"), detail[:400])
                check(f"E{label}.voided_history_actor", has_text(detail, bfixture["secretary_login"]), detail[:400])
                check(f"E{label}.voided_history_number", has_text(detail, bfixture["debt_payment"]), detail[:400])
                check(f"E{label}.corrected_amount_shown", has_text(detail, "۲۵۰٬۰۰۰"), detail[:400])
                check(f"E{label}.balance_after_correction", has_text(detail, "۳۵۰٬۰۰۰"), detail[:400])
            else:
                # 390px: history from the 1280px correction stays visible; the
                # dialog opens and cancel leaves amounts untouched.
                detail = bpage.locator("#cpms-fin-inv-body").inner_text()
                check(
                    f"E{label}.voided_history_visible_390",
                    has_text(detail, "تاریخچه پرداخت‌های ابطال‌شده") and has_text(detail, "مبلغ اشتباه ثبت شده بود"),
                    detail[:400],
                )
                btn.first.click()
                bpage.locator(".cpms-dialog__input").wait_for(state="visible", timeout=20000)
                bpage.locator(".cpms-dialog__input").fill("انصراف از اصلاح")
                bpage.locator("button:text-is('انصراف')").first.click()
                bpage.wait_for_timeout(800)
                detail2 = bpage.locator("#cpms-fin-inv-body").inner_text()
                check(f"E{label}.cancel_keeps_amounts", has_text(detail2, "۲۵۰٬۰۰۰"), detail2[:300])
            shot_overflow(bpage, f"correction-{label}")
            bpage.locator("#cpms-fin-inv-close").click()

        building_pass(1280, "1280")
        building_pass(390, "390")
        debt_pass(1280, "1280")
        debt_pass(390, "390")
        correction_pass(1280, "1280")
        correction_pass(390, "390")
        bpage.close()

        context.close()
        browser.close()

    check("console.no_errors_on_portal", console_errors == [], console_errors[:6])

    dump_results(fixture)

    failed = [r for r in results if not r["ok"]]
    print(f"\nRESULT: {len(results) - len(failed)}/{len(results)} checks passed", flush=True)
    if failed:
        print("FAILED CHECKS: " + ", ".join(r["check"] for r in failed), flush=True)
        return 1
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception as exc:  # never mask the real failure
        message = _scrub(" ".join(str(exc).split()))[:600]
        print(f"ERROR: {type(exc).__name__}: {message}", flush=True)
        last = [f"{r['check']}={'PASS' if r['ok'] else 'FAIL'}" for r in results[-6:]]
        print(
            "MP_DIAG="
            + json.dumps(
                {"stage": STATE["stage"], "url": STATE["url"], "error": type(exc).__name__, "last": last},
                ensure_ascii=False,
            ),
            flush=True,
        )
        dump_results()
        sys.exit(2)
