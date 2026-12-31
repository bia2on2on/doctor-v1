<?php

declare(strict_types=1);

namespace ClinicCore\Tests\Integration;

use ClinicCore\Application\Finance\FinanceException;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use WP_UnitTestCase;

/**
 * CPMS-20261224-158 — ابطال بدون جایگزینِ پرداختِ روزهای گذشته (B1)،
 * یافتن و پرداختِ مجدد ویزیتِ گذشته پس از بازشدن مانده (B3)، گرنتِ خودکار
 * مجوزهای ۱.۰.۱ برای کاربران موجود ۱.۰.۰ (B6) و دسترسی مدیر مطب به
 * صفحهٔ مالی (B2 کارشناسی).
 */
final class PaymentVoidCorrectionTest extends WP_UnitTestCase
{
    private int $clinicianId;
    private int $secretaryUserId;
    private int $managerUserId;
    private int $doctorUserId;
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

        // منشی و مدیر مطب فقط preset نقش را دارند؛ گرنت صریح PAYMENT_VOID داده نمی‌شود —
        // مسیر جدید باید با همان presetِ صرف کار کند.
        $this->secretaryUserId = $this->makeUser('vc_secretary', 'cpms_secretary');
        cpms_test_seed_membership($this->secretaryUserId, 1, 'cpms_secretary');
        $this->managerUserId = $this->makeUser('vc_manager', 'cpms_manager');
        cpms_test_seed_membership($this->managerUserId, 1, 'cpms_manager');
        $this->doctorUserId = $this->makeUser('vc_doctor', 'cpms_doctor');
        cpms_test_seed_membership($this->doctorUserId, 1, 'cpms_doctor');

        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . $wpdb->prefix . 'cpms_clinicians
                     (clinic_id, full_name, wp_user_id, is_active, created_at, updated_at)
                 VALUES (1, %s, %d, 1, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                'Dr Void Correction',
                $this->doctorUserId,
                $now,
                $now
            )
        );
        $this->clinicianId = (int) $wpdb->insert_id;

        $this->previousScope = ScopeContext::tryGet();
        App::replaceExplicitScope(ClinicScope::forClinic(1));
    }

    protected function tearDown(): void
    {
        App::replaceExplicitScope($this->previousScope);
        $this->previousScope = null;
        parent::tearDown();
    }

    public function testSecretaryVoidsPastDayPaymentWithoutReplacement(): void
    {
        $paymentId = $this->makePaidPastDayPayment(500000);
        $result    = $this->finance()->voidPaymentByCorrection($this->secretaryUserId, $paymentId, 'پرداخت اشتباه ثبت شده بود');

        $this->assertSame('voided', $result['payment']['status']);
        $this->assertSame('پرداخت اشتباه ثبت شده بود', $result['payment']['void_reason']);
        $this->assertSame($this->secretaryUserId, (int) $result['payment']['voided_by_wp_user_id']);
        $this->assertNotEmpty($result['payment']['voided_at']);
        $this->assertSame(500000.0, (float) $result['invoice']['balance']);

        // ردیف پرداخت حذف نشده؛ دلیل، انجام‌دهنده و زمان در تاریخچه می‌مانند.
        $row = App::db()->fetchRow('SELECT status, void_reason, voided_by_wp_user_id, voided_at FROM ' . App::db()->table('cpms_payments') . ' WHERE id = %d', [$paymentId]);
        $this->assertSame('voided', (string) ($row['status'] ?? ''));
        $this->assertSame($this->secretaryUserId, (int) ($row['voided_by_wp_user_id'] ?? 0));
        $this->assertNotEmpty($row['voided_at'] ?? null);

        $audits = (int) App::db()->fetchValue(
            'SELECT COUNT(*) FROM ' . App::db()->table('cpms_audit_logs') . ' WHERE resource_type = %s AND resource_id = %d AND action = %s',
            ['payment', $paymentId, 'PAYMENT_VOID']
        );
        $this->assertSame(1, $audits);
    }

    public function testPracticeManagerVoidsPastDayPaymentWithoutReplacement(): void
    {
        $paymentId = $this->makePaidPastDayPayment(300000);
        $result    = $this->finance()->voidPaymentByCorrection($this->managerUserId, $paymentId, 'ابطال توسط مدیر مطب');

        $this->assertSame('voided', $result['payment']['status']);
        $this->assertSame($this->managerUserId, (int) $result['payment']['voided_by_wp_user_id']);
        $this->assertSame(300000.0, (float) $result['invoice']['balance']);
    }

    public function testVoidCorrectionRefusals(): void
    {
        $paymentId = $this->makePaidPastDayPayment(200000);

        // دلیل خالی رد می‌شود.
        try {
            $this->finance()->voidPaymentByCorrection($this->secretaryUserId, $paymentId, '   ');
            $this->fail('Expected CLINIC_VALIDATION_FAILED for an empty reason.');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
        }

        // پزشک preset اصلاح مبلغ ندارد.
        try {
            $this->finance()->voidPaymentByCorrection($this->doctorUserId, $paymentId, 'ابطال');
            $this->fail('Expected CLINIC_PERMISSION_DENIED for doctor.');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PERMISSION_DENIED', $e->errorCode);
        }

        // پرداخت بازپرداخت‌شده با این مسیر قابل ابطال نیست.
        global $wpdb;
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . $wpdb->prefix . 'cpms_payments SET refunded_amount = %f WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                50000,
                $paymentId
            )
        );
        try {
            $this->finance()->voidPaymentByCorrection($this->secretaryUserId, $paymentId, 'ابطال');
            $this->fail('Expected CLINIC_PAYMENT_REFUNDED.');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_PAYMENT_REFUNDED', $e->errorCode);
        }

        // پرداخت ناموجود «یافت نشد» می‌گیرد.
        try {
            $this->finance()->voidPaymentByCorrection($this->secretaryUserId, 999999999, 'ابطال');
            $this->fail('Expected CLINIC_NOT_FOUND.');
        } catch (FinanceException $e) {
            $this->assertSame('CLINIC_NOT_FOUND', $e->errorCode);
        }
    }

    public function testPastDayVisitReopensAndSecretaryCollectsBalanceAfterVoid(): void
    {
        $visitId   = $this->makeCompletedVisit();
        $invoice   = $this->makeInvoice(400000, $visitId);
        $pay       = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 400000, 'method' => 'cash'], $this->uuid());
        $paymentId = (int) $pay['payment_id'];
        $this->agePaymentAndVisit($paymentId, $visitId);

        $this->assertSame('paid', (string) App::db()->fetchValue('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]));

        $this->finance()->voidPaymentByCorrection($this->secretaryUserId, $paymentId, 'پرداختِ دیروز اشتباه بود');

        // ویزیتِ پرداخت‌شده به در انتظار پرداخت برگشته و فاکتور مانده دارد.
        $this->assertSame('awaiting_payment', (string) App::db()->fetchValue('SELECT status FROM ' . App::db()->table('cpms_visits') . ' WHERE id = %d', [$visitId]));
        $view = $this->finance()->invoiceView((int) $invoice['id']);
        $this->assertSame(400000.0, (float) $view['balance']);
        $this->assertNotSame('paid', (string) $view['status']);

        // منشی مانده را امروز می‌گیرد و فاکتور دوباره تسویه می‌شود.
        $repay = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => 400000, 'method' => 'card_pos'], $this->uuid());
        $this->assertNotEmpty($repay['payment_id']);
        $view2 = $this->finance()->invoiceView((int) $invoice['id']);
        $this->assertSame('paid', (string) $view2['status']);
        $this->assertSame(0.0, (float) $view2['balance']);
    }

    public function testRolePresetsCarryInvoiceReadAndPaymentCorrectForExistingUsers(): void
    {
        // B6 — presetهای نقش در کد تعریف می‌شوند و هنگام boot همگام می‌شوند؛ کاربرِ
        // ساخته‌شده با نقشِ قدیمی (بدون گرنت دستی) باید هر دو مجوز را از preset بگیرد.
        $authorization = App::authorization_service();
        foreach ([$this->secretaryUserId, $this->managerUserId] as $userId) {
            $this->assertTrue($authorization->can($userId, 1, RolesAndCapabilities::INVOICE_READ));
            $this->assertTrue($authorization->can($userId, 1, RolesAndCapabilities::PAYMENT_CORRECT));
            $this->assertTrue($authorization->can($userId, 1, RolesAndCapabilities::FINANCE_READ));
        }

        RolesAndCapabilities::register();
        $this->assertTrue(user_can($this->secretaryUserId, RolesAndCapabilities::INVOICE_READ));
        $this->assertTrue(user_can($this->secretaryUserId, RolesAndCapabilities::PAYMENT_CORRECT));
        $this->assertTrue(user_can($this->managerUserId, RolesAndCapabilities::INVOICE_READ));
        $this->assertTrue(user_can($this->managerUserId, RolesAndCapabilities::PAYMENT_CORRECT));
    }

    public function testPracticeManagerReachesFinanceScreenCapabilities(): void
    {
        // B2 کارشناسی — منوی صفحهٔ مالی با FINANCE_READ و رندر با همان گیت باز می‌شود؛
        // مدیر مطب هر دو preset را دارد و پرچم‌های اصلاح/ابطالِ دیرهنگام از همین مسیر می‌آیند.
        $authorization = App::authorization_service();
        $this->assertTrue($authorization->can($this->managerUserId, 1, RolesAndCapabilities::FINANCE_READ));
        $this->assertTrue($authorization->can($this->managerUserId, 1, RolesAndCapabilities::PAYMENT_CORRECT));
    }

    /**
     * پرداختِ کاملِ دیروزی می‌سازد و تاریخ پرداخت و ویزیت را یک روز عقب می‌برد.
     */
    private function makePaidPastDayPayment(int $total): int
    {
        $visitId   = $this->makeCompletedVisit();
        $invoice   = $this->makeInvoice($total, $visitId);
        $pay       = $this->finance()->recordPayment($this->secretaryUserId, (int) $invoice['id'], ['amount' => $total, 'method' => 'cash'], $this->uuid());
        $paymentId = (int) $pay['payment_id'];
        $this->agePaymentAndVisit($paymentId, $visitId);

        return $paymentId;
    }

    private function agePaymentAndVisit(int $paymentId, int $visitId): void
    {
        global $wpdb;
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . $wpdb->prefix . 'cpms_payments SET paid_at = %s WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $yesterday . ' 10:00:00',
                $paymentId
            )
        );
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . $wpdb->prefix . 'cpms_visits SET visit_date = %s WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $yesterday,
                $visitId
            )
        );
    }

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

    private function makeConsultation(): int
    {
        $visit = App::visitService()->walkIn($this->secretaryUserId, $this->makePatient(), $this->clinicianId);
        $id    = (int) $visit['id'];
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
                'MR-VC-' . $seq,
                'Void',
                'P' . $seq,
                '0912' . sprintf('%07d', $seq),
                $now,
                $now
            )
        );

        return (int) $wpdb->insert_id;
    }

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
        $user   = get_userdata($userId);
        if ($user !== false) {
            $user->set_role($role);
        }

        return $userId;
    }

    private function finance(): \ClinicCore\Application\Finance\FinanceService
    {
        return App::financeService();
    }

    private function uuid(): string
    {
        $d = static fn (int $len): string => bin2hex(random_bytes((int) ceil($len / 2)));

        return sprintf('%s-%s-4%s-%s-%s', $d(8), $d(4), substr($d(3), 0, 3), substr($d(4), 0, 4), $d(12));
    }
}
