#!/usr/bin/env python3
"""Exercise the two payment forms against the disposable finance-consent site."""
import os
import re
import subprocess
from uuid import uuid4
from urllib.parse import unquote
from zoneinfo import ZoneInfo
from datetime import datetime

from playwright.sync_api import sync_playwright, expect

BASE = os.environ['BASE'].rstrip('/')
CLINIC = int(os.environ['FIN179_CLINIC_ID'])
MODEL = int(os.environ['FIN179_VISIT_A'])
PORTAL = int(os.environ['STAFF_PORTAL_ID'])
WP = ['wp', '--path=' + os.environ['WP_DIR'], '--allow-root']


def sql(statement):
    return subprocess.check_output(WP + ['db', 'query', statement, '--skip-column-names'], text=True).strip()


def seed(number):
    # Add a separate visit and invoice: leave the consent scenario's rows intact.
    today = datetime.now(ZoneInfo('Asia/Tehran')).date().isoformat()
    sql(f"""START TRANSACTION;
        INSERT INTO wp_cpms_visits(clinic_id,location_id,clinician_id,patient_id,source,status,visit_date,check_in_at,active,created_at,updated_at)
        SELECT clinic_id,location_id,clinician_id,patient_id,'walk_in','awaiting_payment','{today}',UTC_TIMESTAMP(),1,UTC_TIMESTAMP(),UTC_TIMESTAMP()
        FROM wp_cpms_visits WHERE id={MODEL} AND clinic_id={CLINIC};
        SET @v=LAST_INSERT_ID();
        INSERT INTO wp_cpms_invoices(clinic_id,location_id,patient_id,visit_id,invoice_number,status,subtotal,total,currency,paid_amount,balance,issued_by_wp_user_id,created_at,updated_at)
        SELECT clinic_id,location_id,patient_id,@v,'{number}','open',10000,10000,'IRR',0,10000,issued_by_wp_user_id,UTC_TIMESTAMP(),UTC_TIMESTAMP()
        FROM wp_cpms_invoices WHERE visit_id={MODEL} AND clinic_id={CLINIC} LIMIT 1;
        COMMIT;""")
    invoice = int(sql(f"SELECT id FROM wp_cpms_invoices WHERE clinic_id={CLINIC} AND invoice_number='{number}'"))
    assert sql(f"SELECT invoice_number FROM wp_cpms_invoices WHERE id={invoice}") == number
    return invoice


def ledger(invoice):
    return sql(f"SELECT id,amount,status,COALESCE(transaction_ref,''),payment_number FROM wp_cpms_payments WHERE clinic_id={CLINIC} AND invoice_id={invoice} ORDER BY id").splitlines()


def scenario(page, width, screen):
    tag = f'W203-{width}-{screen}-{uuid4().hex[:6]}'
    invoice = seed(tag)
    admin = screen == 'admin'
    admin_url = BASE + f'/wp-admin/admin.php?page=cpms-finance&clinic_id={CLINIC}'
    target = admin_url if admin else BASE + f'/?page_id={PORTAL}&cpms-module=finance'
    page_errors = []
    page.on('pageerror', lambda e: page_errors.append(str(e)))
    def form(reference):
        page.goto(target, wait_until='domcontentloaded')
        if admin:
            expect(page.locator('#cpms-fin-stats .cpms-fin-stat').first).to_be_visible()
            page.locator('a[data-tab=balances]').click()
            page.locator(f'button[data-inv="{invoice}"]').click()
        else:
            page.locator(f'[data-role=finance-pay-open][data-invoice-id="{invoice}"]').click()
        def control(part):
            return page.locator('#cpms-fin-pay-' + part if admin else f'[data-role=finance-pay-{part}]')
        control('amount').fill('10')
        control('method').select_option('card_to_card' if reference else 'cash')
        control('ref').fill(reference)
        return control('submit')

    def capture(action, status):
        with page.expect_response(lambda r: r.request.method == 'POST' and re.search(rf'/invoices/{invoice}/payments(?:$|[?&])', unquote(r.url))) as response:
            action()
        assert response.value.status == status, (tag, response.value.status, response.value.text()[:180])
        return response.value.json()

    modal = page.locator('.cpms-dialog-overlay')
    def direct(ref):
        before = ledger(invoice)
        capture(form(ref).click, 201)
        expect(modal).to_have_count(0)
        after = ledger(invoice)
        assert after[:-1] == before and len(after) == len(before)+1, (tag, before, after)
        fields = after[-1].split('\t')
        assert fields[2:4] == ['captured',ref], fields
        return fields

    direct('')
    prior = direct(tag)
    def warning():
        before = ledger(invoice)
        result = capture(form(tag).dblclick, 409)
        assert result['code'] == 'CLINIC_REFERENCE_CONFIRMATION'
        expect(modal).to_be_visible()
        text = modal.locator('#cpms-dialog-message').inner_text()
        assert all(x in text for x in ['شماره پیگیری','تاریخ:', 'مبلغ:',tag]), text
        assert re.search(r'[۰-۹0-9]{4}[/\-][۰-۹0-9]{1,2}[/\-][۰-۹0-9]{1,2}', text), text
        amount = str(int(float(prior[1]))).translate(str.maketrans('0123456789','۰۱۲۳۴۵۶۷۸۹'))
        assert amount in text, text
        buttons = modal.locator('button'); expect(buttons).to_have_count(2)
        assert buttons.nth(0).inner_text().strip() and 'انصراف' in buttons.nth(1).inner_text()
        assert modal.evaluate('''el => {const v=document.documentElement; const rect=x=>x.getBoundingClientRect(); const [a,b]=[...el.querySelectorAll('button')].map(rect);return v.scrollWidth<=innerWidth+1 && [...el.querySelectorAll('button,#cpms-dialog-message')].every(x=>{const r=rect(x);return r.width>0 && r.left>=0 && r.right<=innerWidth+1 && r.top>=0 && r.bottom<=innerHeight+1;}) && (a.right<=b.left || b.right<=a.left || a.bottom<=b.top || b.bottom<=a.top);}'''), tag
        assert ledger(invoice) == before
        return before

    for cancel in ('button','Escape'):
        before = warning()
        if cancel == 'button': modal.get_by_role('button',name='انصراف').click()
        else: page.keyboard.press('Escape')
        expect(modal).to_have_count(0)
        assert ledger(invoice) == before, (tag,cancel)
    for mode in ('Enter','double'):
        before = warning()
        ok = modal.locator('.cpms-modal-confirm'); expect(ok).to_be_focused()
        capture((lambda: page.keyboard.press('Enter')) if mode=='Enter' else ok.dblclick, 201)
        after = ledger(invoice)
        assert after[:-1] == before and len(after)==len(before)+1 and after[-1].split('\t')[3]==tag

    # A distinct reference has only one prior row, which the UI voids before reuse.
    old = direct(tag+'-void')
    page.goto(admin_url,wait_until='domcontentloaded');expect(page.locator('#cpms-fin-stats .cpms-fin-stat').first).to_be_visible()
    page.locator('a[data-tab=balances]').click();page.locator(f'button[data-inv="{invoice}"]').click()
    page.locator(f'button[data-pact=void][data-id="{int(old[0])}"]').click()
    modal.locator('input,textarea').fill('اصلاح پرداخت آزمایشی')
    with page.expect_response(lambda r:r.request.method=='POST' and re.search(r'/void(?:-correction)?(?:$|[?&])',unquote(r.url))) as voided:
        modal.locator('.cpms-modal-confirm').click()
    assert voided.value.status == 200 and sql(f'SELECT status FROM wp_cpms_payments WHERE id={int(old[0])}')=='voided'
    direct(tag+'-void'); assert not page_errors, page_errors
    print(f'PASS {tag}: new/cash, warning layout, cancel/Escape, confirm/rapid double click, void/reuse; ledger verified',flush=True)


def main():
    expect.set_options(timeout=60000)
    with sync_playwright() as p:
        browser=p.chromium.launch(headless=True, executable_path=os.getenv('CHROMIUM_EXECUTABLE') or None)
        for width in (1280,390):
            for screen in ('admin','staff'):
                ctx=browser.new_context(viewport={'width':width,'height':844},locale='fa-IR',reduced_motion='reduce');page=ctx.new_page();page.set_default_timeout(60000)
                try:
                    # Authenticate the isolated browser context through WordPress's normal login.
                    login = BASE + '/wp-login.php'
                    ctx.request.get(login)
                    reply = ctx.request.post(login, form={'log':os.getenv('FIN179_SEC_USER','fin179_secretary'), 'pwd':os.getenv('FIN179_SEC_PASS','Acceptance-2026!'), 'testcookie':'1'}, max_redirects=0)
                    assert reply.status == 302 and any(c['name'].startswith('wordpress_logged_in_') for c in ctx.cookies()), 'Secretary login failed'
                    print(f'START screen={screen} width={width}',flush=True)
                    scenario(page,width,screen)
                finally: ctx.close()
        browser.close()


if __name__=='__main__': main()
