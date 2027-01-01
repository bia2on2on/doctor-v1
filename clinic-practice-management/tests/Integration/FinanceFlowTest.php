<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Finance\FinanceException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Bootstrap\App;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * تست‌های مالی F6 — D12–D18 + P3 + G2 + Invariants (M-1..M-7) + TP-02/TP-18.
 *
 * پوشش:
 *  - D12 صدور فاکتور: V11 سیستمی + Totals (InvoiceCalc) + Audit INVOICE_CREATE + یکتایی (I1/I4)
 *  - D13 پرداخت: Partial→Full (I2/I3) + V12 + PAY Number + Idempotency (M-1/TP-02)
 *  - M-3 بیش‌پرداخت؛ D14 ابطال (همان‌روز/روز بعد)؛ P3 بازپرداخت (جزئی/کامل/بیش از حد)
 *  - D15 اصلاح credit/debit + M-6 (فکتور paid) + V12 با credit کامل
 *  - V14/NOT_SETTLED گارد Checkout + مسیر معافیت (waive)
 *  - D17 رسید Deterministic (M-5) + جلالی؛ D18 خلاصه
 *  - G2 تعرفه‌ها (فقط cpms_config) + ماتریس مجوزها (P-3: admin فقط فنی)
 */
final class FinanceFlowTest extends WP_UnitTestCase
{
    use \ClinicCore\Tests\Support\SignedExpirationFixture;

    private const NS = '/clinic/v1';

    private int $clinicianId;
    private int $patientId;
    private int $secretaryUserId;
    private int $doctorUserId;
    private int $adminUserId;
    private int $patientUserId;
    private ?ClinicScope $previousScope = null;

    protected function setUp(): void
    {
        parent::setUp();
        App::migrations()->migrate();
        \ClinicCore\Settings\Settings::flushCache();
        App::settings()->set('queue.auto_enqueue', true);
        App::settings()->set('clinical.require_chief_complaint', true);

        global $wpdb;
        $now = App::db()->nowUtcSql();

        // C6 repair — عضویت فعال staff صریح است (نه fixture سراسری).
        // تست‌های patient/non-member عمداً عضویت نمی‌گیرند.
        $this->secretaryUserId = $this->makeUser('ff_secretary', 'cpms_secretary');
        $finance_secretary_membership = cpms_test_seed_membership($this->secretaryUserId, 1, 'cpms_secretary');
        // 2026-10-15 — سیاست مجوز مالی: ابطال/بازپرداخت برای منشی «پیش‌فرض رد» شد. این
        // سوئیت خواصِ D14/P3 (پنجرهٔ ابطال، بازگردانی فاکتور، سقف بازپرداخت) را می‌سنجد، نه
        // پیش‌فرض نقش؛ پس اختیار قبلی همان‌طور که یک نصب موجود ممکن است داشته باشد، اینجا
        // به‌صورت گرنت صریح عضویت (مسیر ارزیابی‌شدهٔ پیش از پیش‌فرض) برقرار می‌شود. مسیر واگذاری/
        // رد پیش‌فرض در tests/Integration/FinanceAuthorizationPolicyRegressionTest.php سنجیده می‌شود.
        $finance_memberships = new \ClinicCore\Infrastructure\Repository\MembershipRepository(App::db());
        $finance_memberships->set_capability($finance_secretary_membership, \ClinicCore\Auth\RolesAndCapabilities::PAYMENT_VOID, 'grant');
        $finance_memberships->set_capability($finance_secretary_membership, \ClinicCore\Auth\RolesAndCapabilities::PAYMENT_REFUND, 'grant');
        $this->doctorUserId = $this->makeUser('ff_doctor', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorUserId, 1, 'cpms_doctor');
        $this->adminUserId = $this->makeUser('ff_admin', 'administrator');
        cpms_test_seed_membership($this->adminUserId, 1, 'cpms_manager');
        $this->patientUserId = $this->makeUser('ff_patient', 'cpms_patient');

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                     (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
                 VALUES (1, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'Dr Finance',
                $this->doctorUserId,
                $now,
                $now
            )
        );
        $this->clinicianId = (int) $wpdb->insert_id;

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
                 VALUES (1, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'MR-FF-0001',
                'Finance',
                'Patient',
                '09125551001',
                $now,
                $now
            )
        );
        $this->patientId = (int) $wpdb->insert_id;

        // C7-S3: قرارداد امنیتی جدید — عملیات حساس مالیِ مبتنی بر شناسهٔ شیء
        // (recordPayment/voidPayment/refundPayment/addAdjustment/receipt/
        // findInvoiceForActor/invoiceForVisit) فقط زیر Clinic معتبرِ صریحِ
        // درخواست اجرا می‌شود. فراخوان مستقیم سرویس در این تست‌ها نمایندهٔ
        // فراخوان تولیدی REST است که همیشه Scope مرز را دارد؛ همین سازوکار
        // تولیدیِ معتبر (ScopeContext از طریق App::replaceExplicitScope)
        // اینجا برقرار و در tearDown به‌طور تمیز بازگردانده می‌شود.
        $this->previousScope = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic(1));
    }

    protected function tearDown(): void
    {
        remove_all_filters('cpms_license_public_key');
        // C7-S3: بازیابی Scope پیشین — بدون نشت زمینه بین تست‌ها.
        App::replaceExplicitScope($this->previousScope);
        $this->previousScope = null;
        parent::tearDown();
    }

    public function testAuthorizedFinanceFollowThroughInStage2ThenReadOnlyStage3(): void
    {
        // Final three-stage policy (design §6.1/§7, decisions 2026-11-17) replaces the
        // historical one/six-month grants: after T0 the demand lanes close, and the
        // test's completed Visit is NOT an already-opened Visit (VisitLicenseContext
        // derives visit_opened from active+ACTIVE_STATUSES), so Stage-3 invoice/payment
        // is closed too. The journey is now: Stage 2 (T0, one Gregorian month of
        // existing-care follow-through) → then T1+ (Stage 3) denies everything this
        // test used to expect success for.
        // Both Visits are opened BEFORE the signed T0 is installed: from T0
        // (Stage 2) on every new-business write (walk-in admission) is denied,
        // so making a completed Visit mid-Stage-2 would throw CLINIC_LICENSE_BLOCKED.
        $visitId = $this->makeCompletedVisit();
        // A second, still-open invoice on a separately completed visit — left unpaid
        // so the Stage-3 payment attempt below reaches the license check, not a
        // balance/transition rejection.
        $openVisitId = $this->makeCompletedVisit();

        // Stage 2 — existing-care follow-through stays allowed under ordinary RBAC.
        $this->installSignedExpiration(time() - 86400); // T0 = yesterday → Stage 2
        $invoice = $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visitId,
            'items' => [['description' => 'Authorized existing care', 'unit_price' => 100000, 'quantity' => 1]],
        ]);
        $this->assertNotEmpty($invoice);
        $paid = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());
        $this->assertGreaterThan(0, (int) $paid['payment_id']);
        $openInvoice = $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $openVisitId,
            'items' => [['description' => 'Open balance to carry into Stage 3', 'unit_price' => 40000, 'quantity' => 1]],
        ]);
        $this->assertNotEmpty($openInvoice);

        // Stage 3 — T1+ (one Gregorian month after the signed T0) is read-only.
        $this->installSignedExpiration(time() - 220 * 86400); // T0+220d → past T1 (Stage 3)

        // A completed Visit is not an already-opened Visit: the finance finish lane is closed.
        try {
            $this->finance()->issueInvoice($this->secretaryUserId, [
                'visit_id' => $visitId,
                'items' => [['description' => 'Stage 3 unproven invoice', 'unit_price' => 100000, 'quantity' => 1]],
            ]);
            $this->fail('Stage 3: invoice for a completed Visit must be denied');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_LICENSE_BLOCKED', $e->errorCode);
        }
        try {
            $this->finance()->recordPayment($this->secretaryUserId, (int) $openInvoice['id'], ['amount' => 5000, 'method' => 'cash'], $this->uuid());
            $this->fail('Stage 3: payment on an open invoice whose Visit is completed (not already-opened) must be denied');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_LICENSE_BLOCKED', $e->errorCode);
        }
        // Final Q4a(a) (2026-11-17): at/after T1 every historical refund is denied — no exception.
        try {
            $this->finance()->refundPayment($this->secretaryUserId, (int) $paid['payment_id'], 'Historical refund after T1', ['amount' => 10000]);
            $this->fail('Final Q4a(a): historical refunds are denied at/after T1');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_LICENSE_BLOCKED', $e->errorCode);
        }
        $this->assertNotEmpty($this->finance()->receipt($this->secretaryUserId, (int) $invoice['id']));
        $this->assertNotEmpty($this->finance()->summary($this->secretaryUserId));
        $this->assertTrue(App::audit()->verifyChain(500)['ok']);
        // Expiry must never turn the technical administrator into a finance owner.
        try {
            $this->finance()->recordPayment($this->adminUserId, (int) $invoice['id'], ['amount' => 1, 'method' => 'cash'], $this->uuid());
            $this->fail('Technical admin must remain denied');
        } catch (FinanceException $e) {
            $this->assertSame(403, $e->httpStatus);
        }
    }

    // ================= D12 — صدور فاکتور =================

    public function testIssueInvoiceMovesVisitAndAudits(): void
    {
        $visitId = $this->makeCompletedVisit();
        $svc = $this->makeService('VISIT', 'ویزیت', 500000);

        $invoice = $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visitId,
            'items' => [
                ['service_id' => $svc, 'quantity' => 1],
                ['description' => 'دستکاری', 'quantity' => 2, 'unit_price' => 150000, 'discount' => 20000],
            ],
            'discount' => 50000,
            'tax' => 10000,
        ]);

        // Totals (InvoiceCalc): اقلام 500k + (2×150k) = 800k gross؛ تخفیف قلم 20k
        // → subtotal 780k؛ تخفیف فاکتور 50k → base 730k؛ مالیات 10k → total 740k
        $this->assertSame(780000.0, $invoice['subtotal']);
        $this->assertSame(70000.0, $invoice['discount']);
        $this->assertSame(10000.0, $invoice['tax']);
        $this->assertSame(740000.0, $invoice['total']);
        $this->assertSame(740000.0, $invoice['balance']);
        $this->assertSame('open', $invoice['status']);
        $this->assertMatchesRegularExpression('/^INV-\d{6}-\d{3,}$/', $invoice['invoice_number']);
        $this->assertCount(2, $invoice['items']);

        // V11 سیستمی — فاکتور، ویزیت را به awaiting_payment برد
        $visit = App::db()->fetchRow(
            'SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d',
            [$visitId]
        );
        $this->assertSame('awaiting_payment', (string) $visit['status']);

        // Audit (M-4) — INVOICE_CREATE با مبالغ
        $audit = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s AND resource_type = %s AND resource_id = %d',
            ['INVOICE_CREATE', 'invoice', (int) $invoice['id']]
        );
        $this->assertNotNull($audit, 'INVOICE_CREATE audit row exists');
        $after = json_decode((string) $audit['after_json'], true);
        $this->assertSame(740000, $after['invoice.total']);
        $this->assertSame(740000, $after['invoice.balance']);
        $this->assertSame($visitId, $after['visit_id']);

        // I1/I4 — تکرار صدور → Policy Violation
        try {
            $this->finance()->issueInvoice($this->secretaryUserId, ['visit_id' => $visitId, 'items' => [['description' => 'x', 'unit_price' => 1]]]);
            $this->fail('Expected CLINIC_POLICY_VIOLATION for duplicate invoice');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_POLICY_VIOLATION', $e->errorCode);
            $this->assertSame(409, $e->httpStatus);
        }
    }

    public function testIssueInvoiceRejectsInvalidInputs(): void
    {
        $visitId = $this->makeCompletedVisit();

        // وضعیت ویزیت نادرست (in_consultation)
        $inProgress = $this->makeConsultation($this->patientId);
        try {
            $this->finance()->issueInvoice($this->doctorUserId, ['visit_id' => $inProgress, 'items' => [['description' => 'x', 'unit_price' => 1]]]);
            $this->fail('Expected CLINIC_INVALID_TRANSITION');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_INVALID_TRANSITION', $e->errorCode);
        }

        // بدون قلم → 422
        try {
            $this->finance()->issueInvoice($this->secretaryUserId, ['visit_id' => $visitId, 'items' => []]);
            $this->fail('Expected CLINIC_VALIDATION_FAILED (empty items)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
        }

        // مبلغ کسری → 422 (TP-18 — مبالغ ریال صحیح)
        try {
            $this->finance()->issueInvoice($this->secretaryUserId, ['visit_id' => $visitId, 'items' => [['description' => 'x', 'unit_price' => 100.5]]]);
            $this->fail('Expected CLINIC_VALIDATION_FAILED (fractional rial)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
        }
    }

    // ================= D13 — پرداخت + Idempotency =================

    public function test_two_installments_and_manager_read_only(): void {
        $invoice = $this->makeInvoice( 10000000 );
        foreach ( array( 7000000, 4000000 ) as $balance ) {
            $paid = $this->finance()->recordPayment( $this->secretaryUserId, (int) $invoice['id'], array( 'amount' => 3000000, 'method' => 'cash' ), $this->uuid() );
            self::assertSame( (float) $balance, $paid['invoice']['balance'] );
        }
        $manager = $this->makeUser( 'debt_manager', 'cpms_manager' );
        cpms_test_seed_membership( $manager, 1, 'cpms_manager' );
        $details = $this->finance()->findInvoiceForActor( $manager, (int) $invoice['id'] );
        self::assertSame( 4000000.0, $details['balance'] );
        self::assertCount( 2, $details['payments'] );
        foreach ( array( 'cpms_invoice_create', 'cpms_payment_create', 'cpms_payment_void', 'cpms_payment_refund' ) as $cap ) {
            self::assertFalse( App::authorization_service()->can( $manager, 1, $cap ) );
        }
    }

    public function test_debt_totals_ignore_date_filter(): void
    {
        global $wpdb;
        $complete = function (int $visit_id): void {
            App::clinicalService()->addNote($this->doctorUserId, $visit_id, [
                'category' => 'chief_complaint',
                'visibility' => 'patient_visible',
                'content_text' => 'درد و تهوع',
            ]);
            App::clinicalService()->completeConsultation($this->doctorUserId, $visit_id);
        };
        $visit_old = $this->makeConsultation($this->patientId);
        $complete($visit_old);
        // The older visit belongs to an earlier operational day, so the
        // second walk-in for the same patient is not blocked by it.
        $wpdb->update($wpdb->prefix . 'cpms_visits', ['visit_date' => '2026-01-05', 'created_at' => '2026-01-05 10:00:00'], ['id' => $visit_old]);
        $visit_new = $this->makeConsultation($this->patientId);
        $complete($visit_new);
        $inv_old = $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visit_old,
            'items' => [['description' => 'ویزیت', 'unit_price' => 400000]],
        ]);
        $inv_new = $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visit_new,
            'items' => [['description' => 'ویزیت', 'unit_price' => 600000]],
        ]);
        $this->finance()->recordPayment($this->secretaryUserId, (int) $inv_new['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());
        $wpdb->update($wpdb->prefix . 'cpms_invoices', ['created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00'], ['id' => (int) $inv_old['id']]);
        $wpdb->update($wpdb->prefix . 'cpms_invoices', ['created_at' => '2026-02-10 10:00:00', 'updated_at' => '2026-02-10 10:00:00'], ['id' => (int) $inv_new['id']]);

        $unfiltered = $this->finance()->summary($this->secretaryUserId, null, null, []);
        self::assertSame(900000, $unfiltered['open_balances']['total']);
        self::assertSame(2, $unfiltered['open_balances']['invoice_count']);
        self::assertSame(900000, (int) $unfiltered['open_balances']['invoices'][0]['patient_total']);

        $filtered = $this->finance()->summary($this->secretaryUserId, null, null, ['start' => '2026-02-01', 'end' => '2026-02-28']);
        self::assertSame(900000, $filtered['open_balances']['total'], 'date range narrows rows, totals stay');
        self::assertSame(1, $filtered['open_balances']['invoice_count']);
        self::assertSame((int) $inv_new['id'], (int) $filtered['open_balances']['invoices'][0]['id']);
        self::assertSame(500000, (int) $filtered['open_balances']['invoices'][0]['balance']);
        self::assertSame(900000, (int) $filtered['open_balances']['invoices'][0]['patient_total']);

        $earlier = $this->finance()->summary($this->secretaryUserId, null, null, ['patient' => $this->patientId, 'exclude_visit' => $visit_new]);
        self::assertSame(400000, $earlier['open_balances']['total'], 'earlier debt excludes the current visit');

        $manager = $this->makeUser('debt_manager_totals', 'cpms_manager');
        cpms_test_seed_membership($manager, 1, 'cpms_manager');
        $mgr = $this->finance()->summary($manager, null, null, ['start' => '2026-02-01', 'end' => '2026-02-28']);
        self::assertSame(900000, $mgr['open_balances']['total'], 'manager reads the same clinic totals');
    }

    public function test_debt_doctor_sees_own_visits_only(): void
    {
        global $wpdb;
        $doctor2 = $this->makeUser('ff_doctor2', 'cpms_doctor');
        cpms_test_seed_membership($doctor2, 1, 'cpms_doctor');
        $now = App::db()->nowUtcSql();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                     (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
                 VALUES (1, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'Dr Second',
                $doctor2,
                $now,
                $now
            )
        );
        $clinician2 = (int) $wpdb->insert_id;
        $note = [
            'category' => 'chief_complaint',
            'visibility' => 'patient_visible',
            'content_text' => 'درد و تهوع',
        ];

        $visit1 = $this->makeConsultation($this->patientId);
        App::clinicalService()->addNote($this->doctorUserId, $visit1, $note);
        App::clinicalService()->completeConsultation($this->doctorUserId, $visit1);
        $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visit1,
            'items' => [['description' => 'ویزیت', 'unit_price' => 300000]],
        ]);

        $visit2 = App::visitService()->walkIn($this->secretaryUserId, $this->patientId, $clinician2);
        $visit2_id = (int) $visit2['id'];
        App::visitService()->transition($doctor2, $visit2_id, 'call');
        App::visitService()->transition($doctor2, $visit2_id, 'start');
        App::clinicalService()->addNote($doctor2, $visit2_id, $note);
        App::clinicalService()->completeConsultation($doctor2, $visit2_id);
        $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visit2_id,
            'items' => [['description' => 'ویزیت', 'unit_price' => 700000]],
        ]);

        // With a second doctor in the Clinic, doctor1 is scoped to own visits.
        $doc1 = $this->finance()->summary($this->doctorUserId, null, null, []);
        self::assertSame(300000, $doc1['open_balances']['total']);
        self::assertSame(1, $doc1['open_balances']['invoice_count']);
        $doc2 = $this->finance()->summary($doctor2, null, null, []);
        self::assertSame(700000, $doc2['open_balances']['total']);
        $sec = $this->finance()->summary($this->secretaryUserId, null, null, []);
        self::assertSame(1000000, $sec['open_balances']['total']);
    }

    public function test_reference_reuse_needs_confirmation_and_preserves_the_balance(): void {
        $first  = $this->makeInvoice( 500000 );
        $second = $this->makeInvoice( 500000 );
        $input  = array( 'amount' => 100000, 'method' => 'card_pos', 'transaction_ref' => ' ۲۰٠۱ ' );
        $this->finance()->recordPayment( $this->secretaryUserId, (int) $first['id'], $input, $this->uuid() );
        $input['transaction_ref'] = '2001';
        $key = $this->uuid();
        try {
            $this->finance()->recordPayment( $this->secretaryUserId, (int) $second['id'], $input, $key );
            self::fail( 'Expected a reference confirmation' );
        } catch ( FinanceException $error ) {
            self::assertSame( 'CLINIC_REFERENCE_CONFIRMATION', $error->errorCode );
            self::assertStringContainsString( $first['invoice_number'], $error->getMessage() );
        }
        self::assertSame( 500000.0, $this->finance()->invoiceView( (int) $second['id'] )['balance'] );
        $input['confirm_reference'] = true;
        $result = $this->finance()->recordPayment( $this->secretaryUserId, (int) $second['id'], $input, $key );
        self::assertSame( 400000.0, $result['invoice']['balance'] );
    }

    public function test_reference_normalization_stores_one_canonical_value(): void {
        $first  = $this->makeInvoice( 500000 );
        $second = $this->makeInvoice( 500000 );
        $input  = array( 'amount' => 100000, 'method' => 'card_pos', 'transaction_ref' => "\t ۲۰٠۱ \n" );
        $paid   = $this->finance()->recordPayment( $this->secretaryUserId, (int) $first['id'], $input, $this->uuid() );
        self::assertSame( '2001', $paid['payment']['transaction_ref'] );

        $input['transaction_ref'] = " \n2001\t ";
        $key = $this->uuid();
        try {
            $this->finance()->recordPayment( $this->secretaryUserId, (int) $second['id'], $input, $key );
            self::fail( 'Expected a reference confirmation for canonical whitespace variants' );
        } catch ( FinanceException $error ) {
            self::assertSame( 'CLINIC_REFERENCE_CONFIRMATION', $error->errorCode );
        }
        self::assertSame( 500000.0, $this->finance()->invoiceView( (int) $second['id'] )['balance'] );
        self::assertSame( 0, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table( 'cpms_payments' ) . ' WHERE invoice_id=%d',
            array( (int) $second['id'] )
        ) );
        $input['confirm_reference'] = true;
        $confirmed = $this->finance()->recordPayment( $this->secretaryUserId, (int) $second['id'], $input, $key );
        self::assertSame( '2001', $confirmed['payment']['transaction_ref'] );
        self::assertSame( 400000.0, $confirmed['invoice']['balance'] );
    }

    public function test_reference_bound_is_applied_before_trimming(): void {
        $invoice = $this->makeInvoice( 500000 );
        $paid = $this->finance()->recordPayment(
            $this->secretaryUserId,
            (int) $invoice['id'],
            array( 'amount' => 100000, 'method' => 'card_pos', 'transaction_ref' => ' ' . str_repeat( 'A', 128 ) . 'B' ),
            $this->uuid()
        );
        self::assertSame( str_repeat( 'A', 127 ), $paid['payment']['transaction_ref'] );
    }

    public function test_reference_canonicalization_preserves_internal_whitespace(): void {
        $first  = $this->makeInvoice( 500000 );
        $second = $this->makeInvoice( 500000 );
        $paid = $this->finance()->recordPayment(
            $this->secretaryUserId,
            (int) $first['id'],
            array( 'amount' => 100000, 'method' => 'card_pos', 'transaction_ref' => "A\tB" ),
            $this->uuid()
        );
        self::assertSame( "A\tB", $paid['payment']['transaction_ref'] );
        $result = $this->finance()->recordPayment(
            $this->secretaryUserId,
            (int) $second['id'],
            array( 'amount' => 100000, 'method' => 'card_pos', 'transaction_ref' => 'AB' ),
            $this->uuid()
        );
        self::assertSame( 'AB', $result['payment']['transaction_ref'] );
    }

    public function test_reference_reuse_matches_legacy_surrounding_whitespace(): void {
        $first  = $this->makeInvoice( 500000 );
        $second = $this->makeInvoice( 500000 );
        $paid   = $this->finance()->recordPayment(
            $this->secretaryUserId,
            (int) $first['id'],
            array( 'amount' => 100000, 'method' => 'card_pos', 'transaction_ref' => '2001' ),
            $this->uuid()
        );
        self::assertSame( 1, App::db()->update(
            'cpms_payments',
            array( 'transaction_ref' => " \t۲۰٠۱\n " ),
            array( 'id' => (int) $paid['payment_id'] ),
            true
        ) );

        try {
            $this->finance()->recordPayment(
                $this->secretaryUserId,
                (int) $second['id'],
                array( 'amount' => 100000, 'method' => 'card_pos', 'transaction_ref' => '2001' ),
                $this->uuid()
            );
            self::fail( 'Expected a reference confirmation for a legacy whitespace row' );
        } catch ( FinanceException $error ) {
            self::assertSame( 'CLINIC_REFERENCE_CONFIRMATION', $error->errorCode );
        }
    }

    public function testPartialThenFullPaymentSettlesVisit(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visitId,
            'items' => [['description' => 'ویزیت', 'unit_price' => 500000]],
        ]);

        $p1 = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], [
            'amount' => 200000, 'method' => 'cash',
        ], $this->uuid());
        $this->assertMatchesRegularExpression('/^PAY-\d{6}-\d{4,}$/', $p1['payment_number']);
        $this->assertSame('partial', $p1['invoice']['status']);
        $this->assertSame(300000.0, $p1['invoice']['balance']);

        $p2 = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], [
            'amount' => 300000, 'method' => 'card_pos', 'transaction_ref' => 'POS-991',
        ], $this->uuid());

        // I3 + V12 — فاکتور paid و ویزیت paid (نقش system) در همان Transaction
        $this->assertSame('paid', $p2['invoice']['status']);
        $this->assertSame(0.0, $p2['invoice']['balance']);
        $visit = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]);
        $this->assertSame('paid', (string) $visit['status']);

        // Audit PAYMENT_CAPTURE
        $audit = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s AND resource_type = %s ORDER BY id DESC',
            ['PAYMENT_CAPTURE', 'payment']
        );
        $this->assertNotNull($audit);

        // M-3 — بیش‌پرداخت روی فاکتور تسویه‌شده
        try {
            $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 1, 'method' => 'cash'], $this->uuid());
            $this->fail('Expected CLINIC_OVERPAYMENT or NOT_MODIFIABLE');
        } catch (FinanceException $e) {
            $this->assertContains($e->errorCode, ['CLINIC_OVERPAYMENT', 'CLINIC_INVOICE_NOT_MODIFIABLE']);
        }
    }

    public function testNewCapturesRejectHistoricalPaymentMethods(): void
    {
        $invoice = $this->makeInvoice(500000);

        foreach (['online', 'other'] as $legacyMethod) {
            try {
                $this->finance()->recordPayment(
                    $this->secretaryUserId,
                    (int) $invoice['id'],
                    ['amount' => 1000, 'method' => $legacyMethod],
                    $this->uuid()
                );
                $this->fail('Expected CLINIC_VALIDATION_FAILED for new ' . $legacyMethod . ' payment');
            } catch (FinanceException $exception) {
                $this->assertSame('CLINIC_VALIDATION_FAILED', $exception->errorCode);
                $this->assertSame(422, $exception->httpStatus);
            }
        }

        $payment = $this->finance()->recordPayment(
            $this->secretaryUserId,
            (int) $invoice['id'],
            ['amount' => 1000, 'method' => 'card_to_card'],
            $this->uuid()
        );
        $this->assertSame('card_to_card', $payment['payment']['method']);
        $this->assertSame(
            1,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table('cpms_payments') . ' WHERE invoice_id = %d',
                [(int) $invoice['id']]
            )
        );
    }

    public function testCardToCardRevenueHasItsOwnSummaryBucket(): void
    {
        $invoice = $this->makeInvoice(500000);
        $this->finance()->recordPayment(
            $this->secretaryUserId,
            (int) $invoice['id'],
            ['amount' => 100000, 'method' => 'card_to_card'],
            $this->uuid()
        );

        $today = gmdate('Y-m-d');
        $summary = $this->finance()->summary($this->secretaryUserId, $today, $today);
        $this->assertSame(100000, $summary['revenue']['by_method']['card_to_card']);
        $this->assertArrayHasKey('online', $summary['revenue']['by_method']);
        $this->assertArrayHasKey('other', $summary['revenue']['by_method']);
    }

    public function testOverpaymentRejectedWithBalance(): void
    {
        $invoice = $this->makeInvoice(500000);

        try {
            $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500001, 'method' => 'cash'], $this->uuid());
            $this->fail('Expected CLINIC_OVERPAYMENT');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_OVERPAYMENT', $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame(500000, $e->data['balance']);
        }
    }

    public function testPaymentIdempotencyReplayReturnsSamePayment(): void
    {
        $invoice = $this->makeInvoice(500000);
        $key = $this->uuid();

        $first = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $key);
        $this->assertArrayNotHasKey('idempotent_replay', $first);

        // TP-02 — تکرار همان کلید = همان پرداخت، نه تراکنش دوم
        $replay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $key);
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame('CLINIC_IDEMPOTENCY_REPLAY', $replay['code']);
        $this->assertSame($first['payment_id'], $replay['payment_id']);

        // M-1 — فقط یک ردیف پرداخت برای این فاکتور
        $count = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_payments') . ' WHERE invoice_id = %d',
            [(int) $invoice['id']]
        );
        $this->assertSame(1, $count);
    }

    public function testRestPaymentWithoutIdempotencyKeyIsRejected(): void
    {
        $invoice = $this->makeInvoice(500000);

        wp_set_current_user($this->secretaryUserId);
        $response = $this->dispatch('POST', self::NS . '/invoices/' . $invoice['id'] . '/payments', [
            'amount' => 100000, 'method' => 'cash',
        ]);
        $this->assertSame(400, $response->get_status());
        $this->assertSame('CLINIC_VALIDATION_FAILED', $response->get_data()['code'] ?? null);
    }

    public function testRestPaymentFirst201Replay200(): void
    {
        $invoice = $this->makeInvoice(500000);
        $key = $this->uuid();

        wp_set_current_user($this->secretaryUserId);
        $first = $this->dispatch('POST', self::NS . '/invoices/' . $invoice['id'] . '/payments', [
            'amount' => 100000, 'method' => 'cash',
        ], ['Idempotency-Key' => $key]);
        $this->assertSame(201, $first->get_status());
        $this->assertMatchesRegularExpression('/^PAY-\d{6}-\d{4,}$/', $first->get_data()['data']['payment_number'] ?? '');

        $replay = $this->dispatch('POST', self::NS . '/invoices/' . $invoice['id'] . '/payments', [
            'amount' => 100000, 'method' => 'cash',
        ], ['Idempotency-Key' => $key]);
        $this->assertSame(200, $replay->get_status());
        $this->assertSame('CLINIC_IDEMPOTENCY_REPLAY', $replay->get_data()['data']['code'] ?? null);
        $this->assertSame(
            $first->get_data()['data']['payment_id'],
            $replay->get_data()['data']['payment_id']
        );
    }

    public function testRestPaymentRouteAcceptsOnlyTheThreeNewMethods(): void
    {
        $invoice = $this->makeInvoice(500000);
        wp_set_current_user($this->secretaryUserId);

        foreach (['online', 'other'] as $legacyMethod) {
            $response = $this->dispatch(
                'POST',
                self::NS . '/invoices/' . $invoice['id'] . '/payments',
                ['amount' => 1000, 'method' => $legacyMethod],
                ['Idempotency-Key' => $this->uuid()]
            );
            $this->assertSame(400, $response->get_status(), 'REST schema must reject legacy method ' . $legacyMethod);
        }

        foreach (['cash', 'card_to_card', 'card_pos'] as $method) {
            $response = $this->dispatch(
                'POST',
                self::NS . '/invoices/' . $invoice['id'] . '/payments',
                ['amount' => 1000, 'method' => $method],
                ['Idempotency-Key' => $this->uuid()]
            );
            $this->assertSame(201, $response->get_status(), $method . ' must be accepted for a new payment');
        }

        $this->assertSame(
            3,
            (int) App::db()->fetchValue(
                'SELECT COUNT(*) FROM ' . App::db()->table('cpms_payments') . ' WHERE invoice_id = %d',
                [(int) $invoice['id']]
            )
        );
    }

    // ================= D14 — ابطال پرداخت =================

    public function testVoidSameDayRestoresInvoiceAndReopensVisit(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visitId);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $this->assertSame('paid', $pay['invoice']['status']);

        $voided = $this->finance()->voidPayment($this->secretaryUserId, (int) $pay['payment_id'], 'ثبت اشتباه مبلغ');
        $this->assertSame('voided', $voided['payment']['status']);
        $this->assertSame('open', $voided['invoice']['status']);
        $this->assertSame(500000.0, $voided['invoice']['balance']);
        $this->assertSame(0.0, $voided['invoice']['paid_amount']);

        // F2 — بازگرداندن بدهی، ویزیت paid را به awaiting_payment برمیگرداند.
        $visit = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]);
        $this->assertSame('awaiting_payment', (string) $visit['status']);

        // Audit PAYMENT_VOID
        $audit = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s AND resource_type = %s ORDER BY id DESC',
            ['PAYMENT_VOID', 'payment']
        );
        $this->assertNotNull($audit);

        // V14 — خروج با فاکتور باز → NOT_SETTLED
        try {
            App::visitService()->checkout($this->secretaryUserId, $visitId, null);
            $this->fail('Expected CLINIC_NOT_SETTLED');
        } catch (\ClinicCore\Domain\Visits\VisitException $e) {
            // F2 unsettles the paid visit, so check-out now refuses on the
            // visit state before the older V14 open-invoice guard is reached.
            $this->assertSame('CLINIC_POLICY_VIOLATION', $e->errorCode);
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('awaiting_payment', $e->data['visit_status']);
        }

        // تسویه مجدد → خروج OK
        $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $out = App::visitService()->checkout($this->secretaryUserId, $visitId, null);
        $this->assertSame('checked_out', $out['status']);
    }

    public function testVoidNextDayIsRejected(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());

        // شبیه‌سازی ثبت دیروز (UTC)
        App::db()->query(
            'UPDATE ' . App::db()->table('cpms_payments') . ' SET paid_at = %s WHERE id = %d',
            [gmdate('Y-m-d H:i:s', time() - 86400) . '.000', (int) $pay['payment_id']]
        );

        try {
            $this->finance()->voidPayment($this->secretaryUserId, (int) $pay['payment_id'], 'دیر شد');
            $this->fail('Expected CLINIC_VOID_WINDOW_EXPIRED');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VOID_WINDOW_EXPIRED', $e->errorCode);
            $this->assertSame(409, $e->httpStatus);
        }
    }

    public function testVoidRequiresReason(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());

        try {
            $this->finance()->voidPayment($this->secretaryUserId, (int) $pay['payment_id'], '  ');
            $this->fail('Expected CLINIC_VALIDATION_FAILED (reason required)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
        }
    }

    // ================= اصلاح مبلغ پرداخت (CPMS-20261224-152) =================

    public function testPaymentCorrectionLaterDayKeepsOriginalReceiptDate(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());
        $payment_id = (int) $pay['payment_id'];

        // ثبت دیروز (UTC) — اصلاح در روز بعد انجام می‌شود.
        $original_paid_at = '2026-02-11 06:00:00';
        $original_created_at = '2026-02-11 06:00:01';
        App::db()->query(
            'UPDATE ' . App::db()->table('cpms_payments') . ' SET paid_at = %s, created_at = %s WHERE id = %d',
            [$original_paid_at, $original_created_at, $payment_id]
        );

        $corrected = $this->finance()->correctPayment(
            $this->secretaryUserId,
            $payment_id,
            ['amount' => 250000, 'reason' => 'مبلغ اشتباه ثبت شده بود'],
            $this->uuid()
        );

        // پرداخت نخست ابطال شد و در تاریخچه با دلیل/کاربر/زمان ماند.
        $this->assertSame('voided', $corrected['corrected_payment']['status']);
        $this->assertSame('مبلغ اشتباه ثبت شده بود', $corrected['corrected_payment']['void_reason']);
        $this->assertSame($this->secretaryUserId, $corrected['corrected_payment']['voided_by_wp_user_id']);
        $this->assertNotEmpty($corrected['corrected_payment']['voided_at']);
        $this->assertNotEmpty($corrected['corrected_payment']['voided_by']);

        // مبلغ درست با همان روش و همان تاریخ رسید ثبت شد.
        $this->assertSame('captured', $corrected['payment']['status']);
        $this->assertSame(250000.0, $corrected['payment']['amount']);
        $this->assertSame('cash', $corrected['payment']['method']);
        $this->assertStringStartsWith('2026-02-11 06:00:00', (string) $corrected['payment']['paid_at']);

        $replacement_row = App::db()->fetchRow('SELECT paid_at, created_at, received_by_wp_user_id FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d', [(int) $corrected['payment']['id']]);
        $this->assertSame($original_paid_at . '.000', (string) $replacement_row['paid_at']);
        $this->assertSame($original_created_at . '.000', (string) $replacement_row['created_at']);
        $this->assertSame($this->secretaryUserId, (int) $replacement_row['received_by_wp_user_id']);

        // وضعیت فاکتور با مبلغ درست هم‌خوان است.
        $this->assertSame('partial', $corrected['invoice']['status']);
        $this->assertSame(250000.0, $corrected['invoice']['paid_amount']);
        $this->assertSame(250000.0, $corrected['invoice']['balance']);

        // گزارش درآمد روی تاریخ رسیدِ نخست حساب می‌شود، نه روز اصلاح.
        $original_day = $this->finance()->summary($this->secretaryUserId, '2026-02-11', '2026-02-11');
        $this->assertSame(250000, $original_day['revenue']['total']);
        $today = $this->finance()->summary($this->secretaryUserId, gmdate('Y-m-d'), gmdate('Y-m-d'));
        $this->assertSame(0, $today['revenue']['total']);

        // رسید فقط مبلغ درست را با تاریخ رسیدِ نخست نشان می‌دهد.
        $receipt = $this->finance()->receipt($this->secretaryUserId, (int) $invoice['id'])['receipt'];
        $this->assertCount(1, $receipt['payments']);
        $this->assertSame(250000.0, $receipt['payments'][0]['amount']);
        $this->assertSame(\ClinicCore\Domain\Time\Jalali::format_display_ymd('2026-02-11'), $receipt['payments'][0]['jalali_paid_at']);

        $audit = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s AND resource_type = %s ORDER BY id DESC',
            ['PAYMENT_CORRECT', 'payment']
        );
        $this->assertNotNull($audit);
    }

    public function testPaymentCorrectionByManagerOnLaterDay(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'card_pos'], $this->uuid());
        $payment_id = (int) $pay['payment_id'];

        App::db()->query(
            'UPDATE ' . App::db()->table('cpms_payments') . ' SET paid_at = %s, created_at = %s WHERE id = %d',
            ['2026-02-11 06:00:00', '2026-02-11 06:00:01', $payment_id]
        );

        // مدیر کلینیک (عضویت cpms_manager این سوئیت) با گرانت preset اصلاح می‌کند.
        $corrected = $this->finance()->correctPayment(
            $this->adminUserId,
            $payment_id,
            ['amount' => 500000, 'reason' => 'مبلغ کارتخوان اشتباه وارد شده بود'],
            $this->uuid()
        );

        $this->assertSame('voided', $corrected['corrected_payment']['status']);
        $this->assertSame($this->adminUserId, $corrected['corrected_payment']['voided_by_wp_user_id']);
        $this->assertSame('card_pos', $corrected['payment']['method']);
        $this->assertSame('paid', $corrected['invoice']['status']);
        $this->assertSame(0.0, $corrected['invoice']['balance']);

        $replacement_row = App::db()->fetchRow('SELECT received_by_wp_user_id FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d', [(int) $corrected['payment']['id']]);
        $this->assertSame($this->adminUserId, (int) $replacement_row['received_by_wp_user_id']);
    }

    public function testPaymentCorrectionLoweringUnsettlesPaidVisit(): void
    {
        $visit_id = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visit_id);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());

        $visit_after_pay = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visit_id]);
        $this->assertSame('paid', (string) $visit_after_pay['status']);

        // کاهش مبلغ درست زیر مجموع فاکتور: فاکتور partial و ویزیت برگشته به در انتظار پرداخت.
        $corrected = $this->finance()->correctPayment(
            $this->secretaryUserId,
            (int) $pay['payment_id'],
            ['amount' => 300000, 'reason' => 'مبلغ کارتخوان اشتباه خوانده شده بود'],
            $this->uuid()
        );
        $this->assertSame('partial', $corrected['invoice']['status']);
        $this->assertSame(200000.0, $corrected['invoice']['balance']);

        $visit_after_correction = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visit_id]);
        $this->assertSame('awaiting_payment', (string) $visit_after_correction['status']);
    }

    public function testPaymentCorrectionRefusedForRefundedPayment(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $this->finance()->refundPayment($this->secretaryUserId, (int) $pay['payment_id'], 'بازگشت بخشی', ['amount' => 100000]);

        try {
            $this->finance()->correctPayment($this->secretaryUserId, (int) $pay['payment_id'], ['amount' => 400000, 'reason' => 'اصلاح'], $this->uuid());
            $this->fail('Expected CLINIC_PAYMENT_REFUNDED');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PAYMENT_REFUNDED', $e->errorCode);
            $this->assertSame(409, $e->httpStatus);
        }

        $row = App::db()->fetchRow('SELECT pay.status AS status, inv.paid_amount AS paid_amount, inv.balance AS balance FROM ' . App::db()->table('cpms_payments') . ' pay JOIN ' . App::db()->table('cpms_invoices') . ' inv ON inv.id = pay.invoice_id WHERE pay.id = %d', [(int) $pay['payment_id']]);
        $this->assertSame('captured', (string) $row['status']);
        $this->assertSame('400000.00', (string) $row['paid_amount']);
    }

    public function testPaymentCorrectionAmountCeilingAndExactCap(): void
    {
        $invoice = $this->makeInvoice(500000);
        $first = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());
        $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 300000, 'method' => 'cash'], $this->uuid());

        // سقف مبلغ درست برای پرداخت نخست: 500000 - 400000 + 100000 = 200000.
        try {
            $this->finance()->correctPayment($this->secretaryUserId, (int) $first['payment_id'], ['amount' => 200001, 'reason' => 'اصلاح'], $this->uuid());
            $this->fail('Expected CLINIC_OVERPAYMENT');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_OVERPAYMENT', $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame(200000, $e->data['max_amount']);
        }

        $corrected = $this->finance()->correctPayment(
            $this->secretaryUserId,
            (int) $first['payment_id'],
            ['amount' => 200000, 'reason' => 'اصلاح تا سقف مجاز'],
            $this->uuid()
        );
        $this->assertSame('paid', $corrected['invoice']['status']);
        $this->assertSame(0.0, $corrected['invoice']['balance']);
    }

    public function testPaymentCorrectionDoubleSubmitReturnsSameReplacement(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());
        $key = $this->uuid();

        $first = $this->finance()->correctPayment($this->secretaryUserId, (int) $pay['payment_id'], ['amount' => 200000, 'reason' => 'اصلاح مبلغ'], $key);
        $second = $this->finance()->correctPayment($this->secretaryUserId, (int) $pay['payment_id'], ['amount' => 200000, 'reason' => 'اصلاح مبلغ'], $key);

        $this->assertTrue($second['idempotent_replay'] ?? false);
        $this->assertSame($first['payment']['id'], $second['payment']['id']);

        $captured = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_payments') . ' WHERE invoice_id = %d AND status = %s', [(int) $invoice['id'], 'captured']);
        $voided = (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_payments') . ' WHERE invoice_id = %d AND status = %s', [(int) $invoice['id'], 'voided']);
        $this->assertSame(1, $captured);
        $this->assertSame(1, $voided);
    }

    public function testPaymentCorrectionValidationAndDeniedActors(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());
        $payment_id = (int) $pay['payment_id'];

        foreach ([
            [['amount' => 0, 'reason' => 'اصلاح'], $this->uuid()],
            [['amount' => 120000, 'reason' => '  '], $this->uuid()],
            [['amount' => 120000, 'reason' => 'اصلاح'], ''],
        ] as [$input, $key]) {
            try {
                $this->finance()->correctPayment($this->secretaryUserId, $payment_id, $input, $key);
                $this->fail('Expected CLINIC_VALIDATION_FAILED');
            } catch (FinanceException $e) {
                $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
            }
        }

        // پزشک preset اصلاح مبلغ را ندارد.
        try {
            $this->finance()->correctPayment($this->doctorUserId, $payment_id, ['amount' => 120000, 'reason' => 'اصلاح'], $this->uuid());
            $this->fail('Expected CLINIC_PERMISSION_DENIED for doctor');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode);
        }

        // پرداختِ ناموجود و پرداختِ کلینیک دیگر هر دو «یافت نشد» می‌گیرند.
        try {
            $this->finance()->correctPayment($this->secretaryUserId, 999999999, ['amount' => 120000, 'reason' => 'اصلاح'], $this->uuid());
            $this->fail('Expected CLINIC_NOT_FOUND');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_NOT_FOUND', $e->errorCode);
            $this->assertSame(404, $e->httpStatus);
        }

        // پرداخت پس از این ردها دست‌نخورده ماند.
        $row = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d', [$payment_id]);
        $this->assertSame('captured', (string) $row['status']);
    }

    // ================= P3 — بازپرداخت =================

    public function testRefundPartialThenFull(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visitId);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'card_to_card'], $this->uuid());

        // جزئی — تراکنش captured می‌ماند
        $r1 = $this->finance()->refundPayment($this->secretaryUserId, (int) $pay['payment_id'], 'بازگشت بخشی', ['amount' => 150000]);
        $this->assertSame('captured', $r1['payment']['status']);
        $this->assertSame(150000.0, $r1['payment']['refunded_amount']);
        $this->assertSame('partial', $r1['invoice']['status']);
        $this->assertSame(150000.0, $r1['invoice']['balance']);
        $visit = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]);
        $this->assertSame('awaiting_payment', (string) $visit['status'], 'F2: a partial refund reopens the settled visit');

        // بیش از سقف باقیمانده → 422
        try {
            $this->finance()->refundPayment($this->secretaryUserId, (int) $pay['payment_id'], 'x', ['amount' => 350001]);
            $this->fail('Expected CLINIC_VALIDATION_FAILED (over-refund)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
            $this->assertSame(350000, $e->data['max_refundable']);
        }

        // کامل (پیش‌فرض بدون amount) — تراکنش refunded + بازگردانی فاکتور
        $r2 = $this->finance()->refundPayment($this->secretaryUserId, (int) $pay['payment_id'], 'لغو کل');
        $this->assertSame('refunded', $r2['payment']['status']);
        $this->assertSame(500000.0, $r2['payment']['refunded_amount']);
        $this->assertSame('open', $r2['invoice']['status']);
        $this->assertSame(500000.0, $r2['invoice']['balance']);
    }

    // ================= D15 — اصلاح =================

    public function testAdjustmentCreditAndDebit(): void
    {
        $invoice = $this->makeInvoice(500000);

        // credit 100k → balance 400k
        $c = $this->finance()->addAdjustment($this->secretaryUserId, (int) $invoice['id'], 'credit', ['amount' => 100000, 'reason' => 'تخفیف توافقی']);
        $this->assertSame(400000.0, $c['invoice']['balance']);
        $this->assertSame('open', $c['invoice']['status']);

        // debit 50k → balance 450k
        $d = $this->finance()->addAdjustment($this->secretaryUserId, (int) $invoice['id'], 'debit', ['amount' => 50000, 'reason' => 'خدمت اضافه']);
        $this->assertSame(450000.0, $d['invoice']['balance']);

        // پرداخت با «کلید تسویه مؤثر» (total−credit+debit = 450k)
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 450000, 'method' => 'cash'], $this->uuid());
        $this->assertSame('paid', $pay['invoice']['status']);

        // M-6 — اصلاح روی فاکتور paid → NOT_MODIFIABLE
        try {
            $this->finance()->addAdjustment($this->secretaryUserId, (int) $invoice['id'], 'debit', ['amount' => 1000, 'reason' => 'دیر']);
            $this->fail('Expected CLINIC_INVOICE_NOT_MODIFIABLE');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_INVOICE_NOT_MODIFIABLE', $e->errorCode);
            $this->assertSame(409, $e->httpStatus);
        }
    }

    public function testAdjustmentCreditSettlesVisitAndValidates(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(300000, $visitId);

        // بیش از بدهی → 422
        try {
            $this->finance()->addAdjustment($this->secretaryUserId, (int) $invoice['id'], 'credit', ['amount' => 300001, 'reason' => 'خیلیم زیاد']);
            $this->fail('Expected CLINIC_VALIDATION_FAILED (credit > balance)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
        }

        // دلیل الزامی
        try {
            $this->finance()->addAdjustment($this->secretaryUserId, (int) $invoice['id'], 'credit', ['amount' => 1000, 'reason' => '']);
            $this->fail('Expected CLINIC_VALIDATION_FAILED (reason required)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
        }

        // credit کامل → فاکتور paid + V12
        $c = $this->finance()->addAdjustment($this->secretaryUserId, (int) $invoice['id'], 'credit', ['amount' => 300000, 'reason' => 'معافیت پزشک']);
        $this->assertSame('paid', $c['invoice']['status']);
        $this->assertSame(0.0, $c['invoice']['balance']);
        $visit = App::db()->fetchRow('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]);
        $this->assertSame('paid', (string) $visit['status']);

        // Audit PAYMENT_ADJUST
        $audit = App::db()->fetchRow(
            'SELECT * FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE action = %s AND resource_type = %s ORDER BY id DESC',
            ['PAYMENT_ADJUST', 'invoice']
        );
        $this->assertNotNull($audit);
    }

    // ================= D17 — رسید (M-5) =================

    public function testReceiptIsDeterministicAndJalali(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visitId);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $this->finance()->voidPayment($this->secretaryUserId, (int) $pay['payment_id'], 'اشتباه');
        $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'card_pos'], $this->uuid());

        $r1 = $this->finance()->receipt($this->secretaryUserId, (int) $invoice['id']);
        $r2 = $this->finance()->receipt($this->secretaryUserId, (int) $invoice['id']);

        // M-5 — تولید مجدد = همان محتوا
        $this->assertSame($r1, $r2);

        $rc = $r1['receipt'];
        $this->assertSame($invoice['invoice_number'], $rc['invoice_number']);
        // همان ساختار قبلی (#^14\d{2}/\d{2}/\d{2}$#): قرن ۱۴ الزامی، فقط ارقام فارسی.
        $this->assertMatchesRegularExpression(
            '#^۱۴[۰-۹]{2}/[۰-۹]{2}/[۰-۹]{2}$#u',
            $rc['jalali_date']
        );
        $this->assertNotSame('', $rc['clinic']['name'], 'clinic name resolved');
        $this->assertStringStartsWith('Finance ', $rc['patient']['name']);
        $this->assertMatchesRegularExpression('/^MR-FF-\d+$/', $rc['patient']['mrn']);

        // فقط پرداخت‌های captured در رسید (اکشن voided حذف)
        $this->assertCount(1, $rc['payments']);
        $this->assertSame('card_pos', $rc['payments'][0]['method']);
        $this->assertSame(500000.0, $rc['totals']['paid_amount']);
    }

    // ================= D18 — خلاصه =================

    public function testSummaryRevenueAndOpenBalances(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visitId);
        $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 300000, 'method' => 'cash'], $this->uuid());
        $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'card_pos'], $this->uuid());

        $today = gmdate('Y-m-d');
        $s = $this->finance()->summary($this->secretaryUserId, $today, $today);

        $this->assertSame(400000, $s['revenue']['total']);
        $this->assertSame(300000, $s['revenue']['by_method']['cash']);
        $this->assertSame(100000, $s['revenue']['by_method']['card_pos']);
        $this->assertSame(2, $s['revenue']['payment_count']);
        $this->assertSame(100000, $s['open_balances']['total']);
        $this->assertSame(1, $s['open_balances']['invoice_count']);
        $this->assertSame('partial', $s['open_balances']['invoices'][0]['status']);

        // تاریخ نامعتبر → 422
        try {
            $this->finance()->summary($this->secretaryUserId, '2026-13-45', $today);
            $this->fail('Expected CLINIC_VALIDATION_FAILED (bad date)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
        }
    }

    // ================= G2 — تعرفه‌ها =================

    public function testServicesCrudAdminOnly(): void
    {
        // Secretary — خواندن OK (برای فاکتورسازی) ولی CRUD فنی → 403
        $list = $this->finance()->listServices($this->secretaryUserId, false);
        $this->assertSame([], $list);
        try {
            $this->finance()->createService($this->secretaryUserId, ['code' => 'X', 'name' => 'x', 'price' => 1]);
            $this->fail('Expected CLINIC_PERMISSION_DENIED (secretary config)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode);
        }

        // Admin — CRUD کامل
        $svc = $this->finance()->createService($this->adminUserId, ['code' => 'VISIT', 'name' => 'ویزیت تخصصی', 'price' => 500000]);
        $this->assertGreaterThan(0, $svc['id']);

        try {
            $this->finance()->createService($this->adminUserId, ['code' => 'VISIT', 'name' => 'تکراری', 'price' => 1]);
            $this->fail('Expected CLINIC_POLICY_VIOLATION (duplicate code)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_POLICY_VIOLATION', $e->errorCode);
        }

        $upd = $this->finance()->updateService($this->adminUserId, (int) $svc['id'], ['price' => 550000]);
        $this->assertSame(550000.0, $upd['price']);

        $off = $this->finance()->deactivateService($this->adminUserId, (int) $svc['id']);
        $this->assertFalse($off['is_active']);

        // حذف منطقی: ردیف می‌ماند + فیلتر active
        $active = $this->finance()->listServices($this->adminUserId, true);
        $this->assertSame([], $active);
        $all = $this->finance()->listServices($this->adminUserId, false);
        $this->assertCount(1, $all);
    }

    // ================= ماتریس مجوزها =================

    public function testPermissionMatrixOnFinanceOperations(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visitId);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());

        // بیمار — همه عمل‌های مالی → 403
        foreach ([
            ['issueInvoice', [$this->patientUserId, ['visit_id' => $visitId, 'items' => [['description' => 'x', 'unit_price' => 1]]]]],
            ['recordPayment', [$this->patientUserId, (int) $invoice['id'], ['amount' => 1, 'method' => 'cash'], $this->uuid()]],
            ['voidPayment', [$this->patientUserId, (int) $pay['payment_id'], 'دلیل']],
            ['refundPayment', [$this->patientUserId, (int) $pay['payment_id'], 'دلیل']],
            ['correctPayment', [$this->patientUserId, (int) $pay['payment_id'], ['amount' => 1, 'reason' => 'دلیل'], $this->uuid()]],
            ['addAdjustment', [$this->patientUserId, (int) $invoice['id'], 'credit', ['amount' => 1, 'reason' => 'r']]],
            ['summary', [$this->patientUserId]],
            ['receipt', [$this->patientUserId, (int) $invoice['id']]],
        ] as [$method, $args]) {
            try {
                $this->finance()->{$method}(...$args);
                $this->fail("Expected 403 for patient on {$method}");
            } catch (FinanceException $e) {
                $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode, "{$method} for patient");
            }
        }

        // پزشک — payment_create و invoice_adjust ندارد؛ issue/void/refund/summary دارد
        try {
            $this->finance()->recordPayment($this->doctorUserId, (int) $invoice['id'], ['amount' => 1, 'method' => 'cash'], $this->uuid());
            $this->fail('Expected 403 for doctor on recordPayment');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode);
        }
        try {
            $this->finance()->addAdjustment($this->doctorUserId, (int) $invoice['id'], 'credit', ['amount' => 1, 'reason' => 'r']);
            $this->fail('Expected 403 for doctor on addAdjustment');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode);
        }
        try {
            $this->finance()->correctPayment($this->doctorUserId, (int) $pay['payment_id'], ['amount' => 1, 'reason' => 'r'], $this->uuid());
            $this->fail('Expected 403 for doctor on correctPayment');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode);
        }
        $docInvoice = $this->makeInvoice(200000);
        $docPay = $this->finance()->recordPayment($this->secretaryUserId, (int) $docInvoice['id'], ['amount' => 200000, 'method' => 'cash'], $this->uuid());
        // پزشک مجاز به void/refund است (ماتریس §3) — تست روی فاکتور مستقل
        $this->finance()->voidPayment($this->doctorUserId, (int) $docPay['payment_id'], 'ابطال توسط پزشک');
        try {
            $this->finance()->refundPayment($this->doctorUserId, (int) $docPay['payment_id'], 'روی voided');
            $this->fail('Expected CLINIC_INVALID_TRANSITION (refund on voided payment)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_INVALID_TRANSITION', $e->errorCode);
        }

        // پزشک مجاز به خلاصه مالی و صدور فاکتور (تست جدا) — و summary OK
        $this->assertIsArray($this->finance()->summary($this->doctorUserId, gmdate('Y-m-d'), gmdate('Y-m-d')));
    }

    public function testDoctorIssueInvoiceAllowedAndAdminIsTechnicalOnly(): void
    {
        $visitId = $this->makeCompletedVisit();

        // پزشک مجاز به صدور (ماتریس §7)
        $inv = $this->finance()->issueInvoice($this->doctorUserId, [
            'visit_id' => $visitId, 'items' => [['description' => 'ویزیت', 'unit_price' => 100000]],
        ]);
        $this->assertSame('open', $inv['status']);

        // P-3 — admin وردپرس فقط فنی است: صدور فاکتور ندارد
        $visitId2 = $this->makeCompletedVisit();
        try {
            $this->finance()->issueInvoice($this->adminUserId, [
                'visit_id' => $visitId2, 'items' => [['description' => 'ویزیت', 'unit_price' => 100000]],
            ]);
            $this->fail('Expected 403 for admin (P-3 technical only)');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode);
        }
    }

    // ================= V14 — Checkout regression =================

    public function testCheckoutWithoutInvoiceStillWorks(): void
    {
        // بدون فاکتور: awaiting_payment → waive = خروج مستقیم (V13 — checked_out)
        $visitId = $this->makeCompletedVisit();
        App::visitService()->transition($this->secretaryUserId, $visitId, 'invoice_ready');
        $waived = App::visitService()->checkout($this->secretaryUserId, $visitId, 'معافیت بیمار خاص');
        $this->assertSame('checked_out', $waived['status']);

        // paid (تسویه سیستمی بدون فاکتور — فقره باز V14 بدون فاکتور) → check_out OK
        $visitId2 = $this->makeCompletedVisit();
        App::visitService()->transition($this->secretaryUserId, $visitId2, 'invoice_ready');
        $visit = App::db()->fetchRow('SELECT * FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId2]);
        App::visitService()->applyTransition($this->secretaryUserId, $visit, 'settled', [], 'system');
        $out = App::visitService()->checkout($this->secretaryUserId, $visitId2, null);
        $this->assertSame('checked_out', $out['status']);
    }

    // ================= CPMS-20261224-215 — test-first F1/F2/F3 =================

    public function test215RefundRouteRequiresUuidIdempotencyKey(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        wp_set_current_user($this->secretaryUserId);

        foreach ([null, 'not-a-uuid'] as $key) {
            $headers = $key === null ? [] : ['Idempotency-Key' => $key];
            $response = $this->dispatch('POST', self::NS . '/payments/' . $pay['payment_id'] . '/refund', [
                'reason' => 'دلیل', 'amount' => 100000,
            ], $headers);
            $this->assertSame(400, $response->get_status());
            $this->assertSame('CLINIC_VALIDATION_FAILED', $response->get_data()['code'] ?? null);
        }

        $this->assertSame(0.0, (float) App::db()->fetchValue(
            'SELECT refunded_amount FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d',
            [(int) $pay['payment_id']]
        ));
    }

    public function test215RefundRouteSameKeyReplaysOneRefund(): void
    {
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $key = $this->uuid();
        wp_set_current_user($this->secretaryUserId);
        $body = ['reason' => 'بازگشت بخشی', 'amount' => 100000];

        $first = $this->dispatch('POST', self::NS . '/payments/' . $pay['payment_id'] . '/refund', $body, ['Idempotency-Key' => $key]);
        $this->assertSame(200, $first->get_status());
        $this->assertArrayNotHasKey('idempotent_replay', $first->get_data()['data']);

        $replay = $this->dispatch('POST', self::NS . '/payments/' . $pay['payment_id'] . '/refund', $body, ['Idempotency-Key' => $key]);
        $this->assertSame(200, $replay->get_status());
        $this->assertTrue($replay->get_data()['data']['idempotent_replay']);
        $this->assertSame('CLINIC_IDEMPOTENCY_REPLAY', $replay->get_data()['data']['code']);
        $this->assertSame($first->get_data()['data']['payment'], $replay->get_data()['data']['payment']);
        $this->assertSame($first->get_data()['data']['invoice'], $replay->get_data()['data']['invoice']);

        $this->assertSame(100000.0, (float) App::db()->fetchValue(
            'SELECT refunded_amount FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d',
            [(int) $pay['payment_id']]
        ));
        $this->assertSame(1, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs') . " WHERE action = 'PAYMENT_REFUND'"
        ));
        $this->assertSame(1, (int) App::db()->fetchValue('SELECT COUNT(*) FROM ' . App::db()->table('cpms_refunds')));
    }

    public function test215RefundKeyReuseWithDifferentAmountOrPaymentIsRefused(): void
    {
        $invoiceA = $this->makeInvoice(500000);
        $invoiceB = $this->makeInvoice(500000);
        $payA = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoiceA['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $payB = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoiceB['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $key = $this->uuid();
        wp_set_current_user($this->secretaryUserId);

        $first = $this->dispatch('POST', self::NS . '/payments/' . $payA['payment_id'] . '/refund', [
            'reason' => 'دلیل', 'amount' => 100000,
        ], ['Idempotency-Key' => $key]);
        $this->assertSame(200, $first->get_status());

        foreach ([
            [(int) $payA['payment_id'], 200000],
            [(int) $payB['payment_id'], 100000],
        ] as [$paymentId, $amount]) {
            $response = $this->dispatch('POST', self::NS . '/payments/' . $paymentId . '/refund', [
                'reason' => 'دلیل', 'amount' => $amount,
            ], ['Idempotency-Key' => $key]);
            $this->assertSame(422, $response->get_status());
            $this->assertSame('CLINIC_IDEMPOTENCY_KEY_REUSED', $response->get_data()['code'] ?? null);
        }

        $this->assertSame(100000.0, (float) App::db()->fetchValue(
            'SELECT refunded_amount FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d',
            [(int) $payA['payment_id']]
        ));
        $this->assertSame(0.0, (float) App::db()->fetchValue(
            'SELECT refunded_amount FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d',
            [(int) $payB['payment_id']]
        ));
        $this->assertSame(1, (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs') . " WHERE action = 'PAYMENT_REFUND'"
        ));
    }

    public function test215RefundReopensPaidVisitAndBalanceCanBeCollected(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visitId);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $this->assertSame('paid', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]
        ));

        $refunded = $this->finance()->refundPayment($this->secretaryUserId, (int) $pay['payment_id'], 'بازگشت بخشی', ['amount' => 100000]);
        $this->assertSame('partial', $refunded['invoice']['status']);
        $this->assertSame(100000.0, $refunded['invoice']['balance']);
        $this->assertSame('awaiting_payment', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]
        ));

        $collected = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 100000, 'method' => 'cash'], $this->uuid());
        $this->assertSame('paid', $collected['invoice']['status']);
        $this->assertSame('paid', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]
        ));
    }

    public function test215VoidReopensPaidVisitAndRefundedPaymentCannotBeVoided(): void
    {
        $visitId = $this->makeCompletedVisit();
        $invoice = $this->makeInvoice(500000, $visitId);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $voided = $this->finance()->voidPayment($this->secretaryUserId, (int) $pay['payment_id'], 'ثبت اشتباه مبلغ');
        $this->assertSame('open', $voided['invoice']['status']);
        $this->assertSame('awaiting_payment', (string) App::db()->fetchValue(
            'SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]
        ));

        $otherInvoice = $this->makeInvoice(500000);
        $otherPay = $this->finance()->recordPayment($this->secretaryUserId, (int) $otherInvoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $this->finance()->refundPayment($this->secretaryUserId, (int) $otherPay['payment_id'], 'بازگشت بخشی', ['amount' => 100000]);
        try {
            $this->finance()->voidPayment($this->secretaryUserId, (int) $otherPay['payment_id'], 'ابطال پس از بازپرداخت');
            $this->fail('Expected CLINIC_PAYMENT_REFUNDED');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PAYMENT_REFUNDED', $e->errorCode);
            $this->assertSame(409, $e->httpStatus);
            $this->assertStringContainsString('بازپرداخت', $e->getMessage());
        }
    }

    public function test215VoidDeadlineUsesInvoiceLocationTimeZone(): void
    {
        global $wpdb;
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $this->prepare215LocationZone((int) $invoice['id']);

        $stamp = $this->local215Stamp('+1 minute');
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_payments SET paid_at = %s WHERE id = %d',
            $stamp, (int) $pay['payment_id']
        ));

        $voided = $this->finance()->voidPayment($this->secretaryUserId, (int) $pay['payment_id'], 'ثبت اشتباه مبلغ');
        $this->assertSame('voided', $voided['payment']['status']);
    }

    public function test215ReceiptDateUsesInvoiceLocationTimeZone(): void
    {
        global $wpdb;
        $invoice = $this->makeInvoice(500000);
        $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $this->prepare215LocationZone((int) $invoice['id']);

        $stamp = $this->local215Stamp('+90 minutes');
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_invoices SET created_at = %s WHERE id = %d',
            $stamp, (int) $invoice['id']
        ));
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_payments SET paid_at = %s WHERE invoice_id = %d',
            $stamp, (int) $invoice['id']
        ));

        $receipt = $this->finance()->receipt($this->secretaryUserId, (int) $invoice['id'])['receipt'];
        $expected = \ClinicCore\Domain\Time\Jalali::format_display_ymd(
            (new \DateTimeImmutable(substr($stamp, 0, 19), new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d')
        );
        $this->assertSame($expected, $receipt['jalali_date']);
        $this->assertSame($expected, $receipt['payments'][0]['jalali_paid_at']);
    }

    public function test215SummaryDefaultsUseClinicTimeZone(): void
    {
        global $wpdb;
        $utcDate = gmdate('Y-m-d');
        $zoneName = 'Pacific/Honolulu';
        foreach (['Pacific/Honolulu', 'Etc/GMT+12', 'Pacific/Kiritimati', 'Asia/Tehran'] as $candidate) {
            $date = (new \DateTimeImmutable('@' . time()))->setTimezone(new \DateTimeZone($candidate))->format('Y-m-d');
            if ($date !== $utcDate) {
                $zoneName = $candidate;
                break;
            }
        }
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_clinics SET timezone = %s WHERE id = 1', $zoneName
        ));
        $expected = (new \DateTimeImmutable('@' . time()))->setTimezone(new \DateTimeZone($zoneName))->format('Y-m-d');

        $s = $this->finance()->summary($this->secretaryUserId);
        $this->assertSame($expected, $s['from']);
        $this->assertSame($expected, $s['to']);
    }

    public function test215SummaryRangeUsesClinicTimeZone(): void
    {
        global $wpdb;
        $invoice = $this->makeInvoice(500000);
        $pay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 500000, 'method' => 'cash'], $this->uuid());
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_clinics SET timezone = %s WHERE id = 1', 'Asia/Tehran'
        ));
        // Fixed controlled instant: 2026-02-11 20:31 UTC = 2026-02-12 00:01 Tehran.
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_payments SET paid_at = %s WHERE id = %d',
            '2026-02-11 20:31:00.000', (int) $pay['payment_id']
        ));

        $s = $this->finance()->summary($this->secretaryUserId, '2026-02-12', '2026-02-12');
        $this->assertSame(500000, $s['revenue']['total']);
        $this->assertSame(1, $s['revenue']['payment_count']);
    }

    private function prepare215LocationZone(int $invoiceId): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_clinics SET timezone = %s WHERE id = 1', 'UTC'
        ));
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_locations SET timezone = %s WHERE id = 1', 'Asia/Tehran'
        ));
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . $wpdb->prefix . 'cpms_invoices SET location_id = 1 WHERE id = %d', $invoiceId
        ));
    }

    /** A controlled UTC stamp inside 00:00-03:30 of the Tehran local day. */
    private function local215Stamp(string $modify): string
    {
        $zone = new \DateTimeZone('Asia/Tehran');
        $localDay = (new \DateTimeImmutable('@' . time()))->setTimezone($zone)->format('Y-m-d');
        $startUtc = (new \DateTimeImmutable($localDay . ' 00:00:00', $zone))->setTimezone(new \DateTimeZone('UTC'));

        return $startUtc->modify($modify)->format('Y-m-d H:i:s') . '.000';
    }

    // ================= Helpers =================

    private function finance(): \ClinicCore\Application\Finance\FinanceService
    {
        return App::financeService();
    }

    private function uuid(): string
    {
        $d = static fn (int $len): string => bin2hex(random_bytes((int) ceil($len / 2)));

        return sprintf('%s-%s-4%s-%s-%s', $d(8), $d(4), substr($d(3), 0, 3), substr($d(4), 0, 4), $d(12));
    }

    /** ویزیت واقعی تا in_consultation — هر فراخوانی بیمار تازه (J-5: ویزیت فعال واحد در روز). */
    private function makeConsultation(?int $patientId = null): int
    {
        $patientId ??= $this->makePatient();
        $visit = App::visitService()->walkIn($this->secretaryUserId, $patientId, $this->clinicianId);
        $id = (int) $visit['id'];
        App::visitService()->transition($this->doctorUserId, $id, 'call');
        App::visitService()->transition($this->doctorUserId, $id, 'start');

        return $id;
    }

    private function makePatient(): int
    {
        global $wpdb;
        $now = App::db()->nowUtcSql();
        $seq = random_int(1000, 999999);
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_patients
                     (clinic_id, mrn, first_name, last_name, mobile, status, created_at, updated_at)
                 VALUES (1, %s, %s, %s, %s, "active", %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'MR-FF-' . $seq,
                'Finance',
                'P' . $seq,
                '0912' . sprintf('%07d', $seq),
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

    /** ویزیت تا consultation_completed (با Chief Complaint — FR-8.7)؛ بیمار تازه در هر فراخوانی. */
    private function makeCompletedVisit(): int
    {
        $visitId = $this->makeConsultation();
        App::clinicalService()->addNote($this->doctorUserId, $visitId, [
            'category' => 'chief_complaint',
            'visibility' => 'patient_visible',
            'content_text' => 'درد و تهوع',
        ]);
        App::clinicalService()->completeConsultation($this->doctorUserId, $visitId);

        return $visitId;
    }

    private function makeService(string $code, string $name, int $price): int
    {
        return (int) $this->finance()->createService($this->adminUserId, ['code' => $code, 'name' => $name, 'price' => $price])['id'];
    }

    /** فاکتور باز با یک قلم — ویزیت completed تازه (بیمار تازه) مگر این‌که ویزیت پاس شود. */
    private function makeInvoice(int $total, ?int $visitId = null): array
    {
        $visitId ??= $this->makeCompletedVisit();

        return $this->finance()->issueInvoice($this->secretaryUserId, [
            'visit_id' => $visitId,
            'items' => [['description' => 'ویزیت', 'unit_price' => $total]],
        ]);
    }

    private function makeUser(string $login, string $role): int
    {
        $userId = (int) wp_create_user($login . bin2hex(random_bytes(3)), 'pass-12345', $login . '@test.local');
        $user = get_userdata($userId);
        if ($user !== false) {
            $user->set_role($role);
        }

        return $userId;
    }

    /**
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $route, array $body = [], array $headers = []): WP_REST_Response
    {
        $request = new WP_REST_Request($method, $route);
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
        foreach ($headers as $name => $value) {
            $request->set_header($name, $value);
        }

        return rest_do_request($request);
    }
}
