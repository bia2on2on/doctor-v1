<?php

declare(strict_types=1);

namespace ClinicCore\Application\Finance;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Application\Visits\VisitService;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Finance\InvoiceCalc;
use ClinicCore\Domain\Machine\InvoiceMachine;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Domain\Visits\VisitException;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\InvoiceRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Repository\PaymentRepository;
use ClinicCore\Infrastructure\Repository\RefundRepository;
use ClinicCore\Infrastructure\Repository\ServiceRepository;
use ClinicCore\Infrastructure\Repository\VisitRepository;
use DomainException;

/**
 * سرویس مالی (F6) — Invoice/Payment/Adjustment/Void/Refund + تعرفه‌ها.
 *
 * Phase 3 Slice 6A: چک سراسری user_can به‌عنوان defense-in-depth نگه داشته
 * شده اما مرجع نهایی مجوز، AuthorizationService::authorize با trusted
 * Clinic است (deny صریح override می‌کند؛ suspended/non-member fail-closed؛
 * multi-Clinic مستقل). اعمال مجوز پیش از هر تراکنش/جهش است.
 */
final class FinanceService
{
    /** Internal-only signal set by issue_invoice_from_pricing(). */
    private bool $issuing_pricing_invoice = false;

    private const PAYMENT_METHODS = ['cash', 'card_to_card', 'card_pos'];

    /** Internal claim-retry signal; never exposed as a successful refund. */
    private const REFUND_CLAIM_RACE = 'CLINIC_REFUND_CLAIM_RACE';
    private const REFUND_SPEC_VERSION = 1;

    // V1 reason grammar. These expressions are deliberately kept as fixed
    // Unicode sets: changing one requires a new spec_version, not a silent
    // reinterpretation of an existing refund key.
    private const REFUND_REASON_PROHIBITED = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}\x{2060}\x{FEFF}\x{200D}]/u';
    private const REFUND_REASON_TRIM = '\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}';
    private const REFUND_REASON_INVISIBLE = '\x{0020}\x{00A0}\x{00AD}\x{034F}\x{115F}\x{1160}\x{1680}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2000}-\x{200A}\x{200C}\x{202F}\x{205F}\x{2061}-\x{2064}\x{206A}-\x{206F}\x{2800}\x{3000}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0001}\x{E0020}-\x{E007F}\x{E0100}-\x{E01EF}';

    private readonly RefundRepository $refunds;

    public function __construct(
        private readonly CpmsDb $db,
        private readonly ServiceRepository $services,
        private readonly InvoiceRepository $invoices,
        private readonly PaymentRepository $payments,
        private readonly VisitRepository $visits,
        private readonly VisitService $visitService,
        private readonly PatientRepository $patients,
        private readonly AuditLogger $audit,
        private readonly VisitPricingService $pricing,
        ?RefundRepository $refunds = null
    ) {
        $this->refunds = $refunds ?? new RefundRepository( $db );
    }

    /**
     * Central three-stage license seam for the finance write lanes (final
     * owner policy, design §7.3). Opens the shared singleton gate; decisions
     * are server-derived and never cached. Denial reuses CLINIC_LICENSE_BLOCKED.
     */
    private function assert_finance_writable( string $operation, array $context ): void {
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert( $operation, $context );
        if ( ! $decision->allowed ) {
            \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => $operation, 'reason' => $decision->reason ] );
            throw FinanceException::of( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازه ثبت عملیات مالی را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند', 503 );
        }
    }

    /**
     * Parse a UTC SQL datetime string into a Unix timestamp (0 when unparseable).
     */
    private function parse_utc_timestamp_to_int( string $utc_sql ): int {
        if ( '' === $utc_sql ) {
            return 0;
        }
        $clean = preg_replace( '/\.\d+$/', '', $utc_sql ) ?? $utc_sql;
        try {
            return ( new \DateTimeImmutable( $clean, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
        } catch ( \Throwable ) {
            return 0;
        }
    }

    // ================= G2 — تعرفه خدمات =================

    /**
     * @return list<array<string, mixed>>
     */
    public function listServices(int $actorUserId, bool $onlyActive = true): array
    {
        $clinicId = $this->requireTrustedClinicId();
        // OR معنایی: INVOICE_READ یا CONFIG، هرکدام در این Clinic مجاز باشند.
        $allowed = false;
        $last = null;
        foreach ([RolesAndCapabilities::INVOICE_READ, RolesAndCapabilities::CONFIG] as $cap) {
            // Scoped-first and final: an ACTIVE membership decides (grant or
            // explicit DENY), so a Subscriber accountant/service editor is the
            // same actor class as any other staff member and a global
            // `has_cap()` can never bypass a scoped DENY. Only an actor with no
            // membership in this Clinic keeps the legacy global path.
    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter,Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.Indent -- established camelCase host variables; security, SQL, i18n and escaping sniffs stay active
            $decision = App::authorization_service()->scoped_decision($actorUserId, $clinicId, $cap);
            if (false === $decision) {
                continue;
            }
            if (null === $decision && !user_can($actorUserId, $cap)) {
                continue;
            }
    // phpcs:enable
            try {
                $this->authorizeScoped($actorUserId, $clinicId, $cap, 'services.read');
                $allowed = true;
                break;
            } catch (FinanceException $e) {
                $last = $e;
            }
        }
        if (!$allowed) {
            if ($last !== null) {
                throw $last;
            }
            throw FinanceException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, ['scope' => 'services.read']);
        }

        return array_map(static fn (array $s): array => [
            'id' => (int) $s['id'],
            'code' => (string) $s['code'],
            'name' => (string) $s['name'],
            'price' => (float) $s['price'],
            'currency' => (string) $s['currency'],
            'is_active' => (int) $s['is_active'] === 1,
        ], $this->services->all($clinicId, $onlyActive));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- established public service-catalog API name; renaming it is a breaking change outside this fix.
    public function createService( int $actor_user_id, array $input ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::CONFIG, 'services.config' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::CONFIG, 'services.config' );
        // Three-stage license (design §7.3 staff/settings row): service catalog writes are denied at Stage 3.
        $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, [] );
        [ $code, $name, $price ] = $this->validateServiceInput( $input, null );
        if ( $this->services->existsWithCode( $clinic_id, $code ) ) {
            throw FinanceException::of( 'CLINIC_POLICY_VIOLATION', 'کد خدمت تکراری است', 409, [ 'code' => $code ] );
        }
        // F2-3 (atomic service catalog): the service-row write and its mandatory
        // audit event share ONE transaction boundary. AuditLogger is fail-closed,
        // so without this boundary the row would already be committed while the
        // REST boundary answered 500 (CLINIC_INTERNAL_ERROR) — a mutation with no
        // audit trail.
        return $this->db->transactional(
            function () use ( $actor_user_id, $clinic_id, $code, $name, $price ): array {
                $service_id = $this->services->insert(
                    $clinic_id,
                    [
                        'code'  => $code,
                        'name'  => $name,
                        'price' => $price,
                    ]
                );
                $this->audit->log(
                    'SETTING_UPDATE',
                    $this->actor( $actor_user_id ),
                    'service',
                    $service_id,
                    null,
                    null,
                    [
                        'code'      => $code,
                        'name'      => $name,
                        'price'     => $price,
                        'is_active' => 1,
                    ],
                    [ 'op' => 'service_create' ]
                );
                return [
                    'id'        => $service_id,
                    'code'      => $code,
                    'name'      => $name,
                    'price'     => $price,
                    'is_active' => true,
                ];
            }
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- established public service-catalog API name; renaming it is a breaking change outside this fix.
    public function updateService( int $actor_user_id, int $id, array $input ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::CONFIG, 'services.config' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::CONFIG, 'services.config' );
        // Three-stage license (design §7.3 staff/settings row): service catalog writes are denied at Stage 3.
        $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, [] );
        $existing = $this->services->find( $id );
        if ( $existing === null || ! $this->rowBelongsToTrustedClinic( $existing ) ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'خدمت یافت نشد', 404 );
        }
        [ $code, $name, $price ] = $this->validateServiceInput( $input, $existing );
        if ( $this->services->existsWithCode( $clinic_id, $code, $id ) ) {
            throw FinanceException::of( 'CLINIC_POLICY_VIOLATION', 'کد خدمت تکراری است', 409, [ 'code' => $code ] );
        }
        // F2-3 (atomic service catalog): update + mandatory audit in ONE boundary.
        return $this->db->transactional(
            function () use ( $actor_user_id, $clinic_id, $id, $code, $name, $price, $existing ): array {
                $this->services->update(
                    $clinic_id,
                    $id,
                    [
                        'code'  => $code,
                        'name'  => $name,
                        'price' => $price,
                    ]
                );
                $this->audit->log(
                    'SETTING_UPDATE',
                    $this->actor( $actor_user_id ),
                    'service',
                    $id,
                    null,
                    [
                        'service.code'  => (string) $existing['code'],
                        'service.name'  => (string) $existing['name'],
                        'service.price' => (float) $existing['price'],
                    ],
                    [
                        'service.code'  => $code,
                        'service.name'  => $name,
                        'service.price' => $price,
                    ],
                    [ 'op' => 'service_update' ]
                );
                return [
                    'id'    => $id,
                    'code'  => $code,
                    'name'  => $name,
                    'price' => $price,
                ];
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- established public service-catalog API name; renaming it is a breaking change outside this fix.
    public function deactivateService( int $actor_user_id, int $id ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::CONFIG, 'services.config' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::CONFIG, 'services.config' );
        // Three-stage license (design §7.3 staff/settings row): service catalog writes are denied at Stage 3.
        $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, [] );
        $existing = $this->services->find( $id );
        if ( $existing === null || ! $this->rowBelongsToTrustedClinic( $existing ) ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'خدمت یافت نشد', 404 );
        }
        // F2-3 (atomic service catalog): deactivation + mandatory audit in ONE
        // boundary — a failed audit must leave the service active.
        return $this->db->transactional(
            function () use ( $actor_user_id, $clinic_id, $id ): array {
                $this->services->update( $clinic_id, $id, [ 'is_active' => 0 ] );
                $this->audit->log(
                    'SETTING_UPDATE',
                    $this->actor( $actor_user_id ),
                    'service',
                    $id,
                    null,
                    [ 'service.is_active' => 1 ],
                    [ 'service.is_active' => 0 ],
                    [ 'op' => 'service_deactivate' ]
                );
                return [
                    'id'        => $id,
                    'is_active' => false,
                ];
            }
        );
    }

    // ================= D12 — صدور فاکتور =================

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function issueInvoice(int $actorUserId, array $input): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::INVOICE_CREATE, 'invoice.issue');
        $clinicId = $this->requireTrustedClinicId();
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::INVOICE_CREATE, 'invoice.issue');

        $visitId = (int) ($input['visit_id'] ?? 0);
        $itemsIn = $input['items'] ?? null;
        if ($visitId <= 0 || !is_array($itemsIn) || $itemsIn === []) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'visit_id و حداقل یک قلم فاکتور الزامی است', 422);
        }
        $discount = $this->toMinor($input['discount'] ?? 0);
        $tax = $this->toMinor($input['tax'] ?? 0);
        if ($discount === null || $discount < 0 || $tax === null || $tax < 0) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'تخفیف/مالیات باید عدد صحیح غیرمنفی باشد', 422);
        }

        return $this->db->transactional(function () use ($actorUserId, $visitId, $itemsIn, $discount, $tax): array {
            $visit = $this->visits->findForUpdate($visitId);
            if ($visit === null || !$this->rowBelongsToTrustedClinic($visit)) {
                throw FinanceException::of('CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404);
            }
            $this->assert_own_money( $actorUserId, (int) $visit['id'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
            $this->assert_building_write_gate( $actorUserId, (int) $visit['clinic_id'], (int) $visit['clinician_id'], 'invoice.issue' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase API (published signature unchanged). CPMS-20261224-168 gate.
            // Three-stage license (design §7.2 item 8): invoice creation for a visit
            // is a safe-finish write, revalidated on the row locked in this transaction.
            $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_INVOICE_CREATE, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $visit ) );
            if (!in_array((string) $visit['status'], ['consultation_completed', 'awaiting_payment'], true)) {
                throw FinanceException::of(
                    'CLINIC_INVALID_TRANSITION',
                    'فاکتور فقط برای ویزیت پایان‌یافته قابل صدور است',
                    409,
                    ['visit_status' => (string) $visit['status']]
                );
            }
            if ($this->invoices->activeForVisit($visitId) !== null) {
                throw FinanceException::of(
                    'CLINIC_POLICY_VIOLATION',
                    'این ویزیت فاکتور فعال دارد — ابتدا وضعیت آن را نهایی کنید (تسویه/ابطال فاکتور)',
                    409,
                    ['visit_id' => $visitId]
                );
            }
            if ( ! $this->issuing_pricing_invoice ) {
                $pending_charges = (int) $this->db->fetchValue(
                    'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_visit_charge_items' )
                    . ' WHERE clinic_id = %d AND visit_id = %d'
                    . ' AND invoiced_invoice_id IS NULL AND removed_at IS NULL',
                    [ (int) $visit['clinic_id'], (int) $visit['id'] ]
                );
                if ( $pending_charges > 0 ) {
                    throw FinanceException::of(
                        'CLINIC_POLICY_VIOLATION',
                        'ویزیت دارای اقلام درمانی ثبت‌شده است؛ برای جلوگیری از حذف قلم از فاکتور، از مسیر صدور فاکتور تعرفه استفاده کنید',
                        409,
                        ['visit_id' => (int) $visit['id']]
                    );
                }
            }

            $calcItems = [];
            $rows = [];
            foreach ($itemsIn as $item) {
                if (!is_array($item)) {
                    throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'قلم فاکتور نامعتبر است', 422);
                }
                $serviceId = isset($item['service_id']) && $item['service_id'] !== '' && $item['service_id'] !== null
                    ? (int) $item['service_id'] : null;
                $description = trim((string) ($item['description'] ?? ''));
                $quantity = isset($item['quantity']) && $item['quantity'] !== ''
                    ? (float) $item['quantity']
                    : (isset($item['qty']) && $item['qty'] !== '' ? (float) $item['qty'] : 1.0);
                $unitPrice = $this->toMinorOrNull($item['unit_price'] ?? ($item['price'] ?? null));
                $itemDiscount = $this->toMinor($item['discount'] ?? 0) ?? -1;

                if ($serviceId !== null) {
                    $service = $this->services->find($serviceId);
                    if ($service === null || !$this->rowBelongsToTrustedClinic($service)) {
                        throw FinanceException::of('CLINIC_NOT_FOUND', 'خدمت انتخاب‌شده یافت نشد', 404, ['service_id' => $serviceId]);
                    }
                    if ($description === '') {
                        $description = (string) $service['name'];
                    }
                    if ($unitPrice === null) {
                        $unitPrice = $this->toMinor((string) $service['price']) ?? 0;
                    }
                }
                if ($description === '') {
                    throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'شرح قلم فاکتور الزامی است', 422);
                }
                if ($unitPrice === null || $unitPrice < 0) {
                    throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'قیمت واحد باید عدد صحیح غیرمنفی باشد', 422);
                }
                if ($itemDiscount < 0) {
                    throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'تخفیف قلم باید عدد صحیح غیرمنفی باشد', 422);
                }

                $calcItems[] = [
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount' => $itemDiscount,
                ];
                $rows[] = [
                    'service_id' => $serviceId,
                    'description' => $description,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount' => $itemDiscount,
                ];
            }

            try {
                $totals = InvoiceCalc::issueTotals($calcItems, $discount, $tax);
            } catch (DomainException $e) {
                throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'اقلام فاکتور نامعتبر است: ' . $e->getMessage(), 422);
            }

            $visitClinicId = (int) $visit['clinic_id'];
            $this->lockClinic($visitClinicId);
            $number = $this->invoices->nextInvoiceNumber($visitClinicId);

            // Phase 5 Slice 1: location_id فقط از Visit معتبر گرفته می‌شود —
            // هرگز از payload و هرگز از first-row/default/fake Location.
            $visitLocationId = isset($visit['location_id']) && $visit['location_id'] !== null && (int) $visit['location_id'] > 0
                ? (int) $visit['location_id']
                : null;

            $invoiceId = $this->invoices->insert($visitClinicId, [
                'invoice_number' => $number,
                'patient_id' => (int) $visit['patient_id'],
                'visit_id' => $visitId,
                'location_id' => $visitLocationId,
                'status' => 'open',
                'subtotal' => $this->minorToDb($totals['subtotal']),
                'discount' => $this->minorToDb($totals['discount']),
                'tax' => $this->minorToDb($totals['tax']),
                'total' => $this->minorToDb($totals['total']),
                'paid_amount' => 0,
                'balance' => $this->minorToDb($totals['total']),
                'issued_by_wp_user_id' => $actorUserId,
            ]);
            foreach ($rows as $row) {
                $this->invoices->insertItem($invoiceId, [
                    'service_id' => $row['service_id'],
                    'description' => $row['description'],
                    'quantity' => $row['quantity'],
                    'unit_price' => $this->minorToDb($row['unit_price']),
                    'amount' => $this->minorToDb((int) round($row['quantity'] * $row['unit_price']) - $row['discount']),
                    'discount' => $this->minorToDb($row['discount']),
                ]);
            }

            if ((string) $visit['status'] === 'consultation_completed') {
                $this->visitService->applyTransition($actorUserId, $visit, 'invoice_ready', [], 'system');
            }

            $this->audit->log(
                'INVOICE_CREATE',
                $this->actor($actorUserId),
                'invoice',
                $invoiceId,
                (int) $visit['patient_id'],
                null,
                [
                    'invoice.number' => $number,
                    'invoice.subtotal' => $totals['subtotal'],
                    'invoice.discount' => $totals['discount'],
                    'invoice.tax' => $totals['tax'],
                    'invoice.total' => $totals['total'],
                    'invoice.balance' => $totals['total'],
                    'invoice.items' => count($rows),
                    'visit_id' => $visitId,
                ],
                []
            );

            return $this->invoiceView($invoiceId);
        });
    }

    /**
     * Iran V1 — صدور فاکتور از تعرفه پزشک + اقلام خدمات پیش‌نویس ویزیت.
     *
     * ONLY an adapter: items are built from the persisted doctor fee/override
     * and draft charges, then handed to the existing issueInvoice() contract
     * (same InvoiceCalc, invoice numbering, Visit transition, audit trail).
     * Charge rows are stamped with the new invoice id in the SAME transaction,
     * so a settled invoice can never be silently mutated afterwards.
     *
     * @return array<string, mixed>
     */
    public function issue_invoice_from_pricing( int $actor_user_id, int $visit_id ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::INVOICE_CREATE, 'invoice.issue' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::INVOICE_CREATE, 'invoice.issue' );
        if ( $visit_id <= 0 ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'شناسه ویزیت نامعتبر است', 422 );
        }

        return $this->db->transactional(
            function () use ( $actor_user_id, $visit_id, $clinic_id ): array {
                $visit = $this->visits->findForUpdate( $visit_id );
                $this->assert_own_money( $actor_user_id, $visit_id );
                if ( $visit === null || ! $this->rowBelongsToTrustedClinic( $visit ) ) {
                    throw FinanceException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
                }
                $this->assert_building_write_gate( $actor_user_id, $clinic_id, (int) $visit['clinician_id'], 'invoice.issue' ); // CPMS-20261224-168 dual-role building-manager write gate.
                if ( $this->invoices->activeForVisit( $visit_id ) !== null ) {
                    throw FinanceException::of( 'CLINIC_POLICY_VIOLATION', 'این ویزیت فاکتور فعال دارد', 409 );
                }

                $built                         = $this->pricing->build_invoice_items( $visit );
                $previous_pricing_issue        = $this->issuing_pricing_invoice;
                $this->issuing_pricing_invoice = true;
                try {
                    $invoice = $this->issueInvoice(
                        $actor_user_id,
                        [
                            'visit_id' => $visit_id,
                            'items'    => $built['items'],
                        ]
                    );
                } finally {
                    $this->issuing_pricing_invoice = $previous_pricing_issue;
                }
                $this->pricing->stamp_charges_invoiced( $built['charge_ids'], (int) $invoice['id'], $clinic_id );

                return $invoice;
            }
        );
    }

    /**
     * @return array<string, string>
     */
    private static function transaction_reference_digit_map(): array {
        $map = array();
        foreach ( array( '۰۱۲۳۴۵۶۷۸۹', '٠١٢٣٤٥٦٧٨٩' ) as $alphabet ) {
            foreach ( mb_str_split( $alphabet ) as $digit => $letter ) {
                $map[ $letter ] = (string) $digit;
            }
        }

        return $map;
    }

    private function normalize_transaction_reference( ?string $reference ): ?string {
        if ( null === $reference ) {
            return null;
        }
        // Keep the published raw-input bound before canonicalizing the value.
        $reference = mb_substr( $reference, 0, 128 );
        $reference = trim( $reference );
        if ( '' === $reference ) {
            return null;
        }

        return strtr( $reference, self::transaction_reference_digit_map() );
    }

    private function transaction_reference_candidate_key( string $reference ): string {
        // A coarse superset for SQL candidate selection. Internal whitespace is
        // removed here only; the exact normalized PHP comparison below decides.
        return str_replace( array( ' ', "\t", "\n", "\r", "\0", "\x0B" ), '', $reference );
    }

    private function check_payment_reference( int $actor, int $clinic, string $reference ): void {
        // Build the candidate key with SQL text functions, not a regex. Removing
        // the six PHP trim characters is a safe superset filter; exact matching
        // and internal-whitespace preservation happen in PHP below. Hex keeps the
        // bound candidate ASCII while preserving backslashes and NUL bytes.
        $expr = 'LEFT(p.transaction_ref, 128)';
        foreach ( array( 32, 9, 10, 13, 0, 11 ) as $code ) {
            $expr = "REPLACE({$expr},CHAR({$code} USING utf8mb4),'')";
        }
        foreach ( self::transaction_reference_digit_map() as $letter => $digit ) {
            $expr = "REPLACE({$expr},'{$letter}','{$digit}')";
        }
        $rows  = $this->db->fetch_all_strict(
            'SELECT p.transaction_ref,p.amount,p.paid_at,i.invoice_number,v.clinician_id FROM ' . $this->db->table( 'cpms_payments' ) . ' p'
            . ' LEFT JOIN ' . $this->db->table( 'cpms_invoices' ) . ' i ON i.id=p.invoice_id AND i.clinic_id=p.clinic_id AND i.patient_id=p.patient_id'
            . ' LEFT JOIN ' . $this->db->table( 'cpms_visits' ) . ' v ON v.id=i.visit_id AND v.clinic_id=i.clinic_id AND v.patient_id=i.patient_id'
            . " WHERE p.clinic_id=%d AND p.status<>'voided' AND HEX({$expr})= %s ORDER BY p.id DESC FOR UPDATE",
            array( $clinic, strtoupper( bin2hex( $this->transaction_reference_candidate_key( $reference ) ) ) )
        );
        $prior = null;
        foreach ( $rows as $row ) {
            $stored = $this->normalize_transaction_reference( isset( $row['transaction_ref'] ) ? (string) $row['transaction_ref'] : null );
            if ( null !== $stored && $stored === $reference ) {
                $prior = $row;
                break;
            }
        }
        if ( null === $prior ) {
            return;
        }
        $doctor  = (int) $prior['clinician_id'];
        $own     = App::doctor_patient_scope()->clinician_limit( $actor, $clinic );
        $message = 'این شماره پیگیری قبلاً ثبت شده است.';
        if ( $doctor > 0 && ( null === $own || $doctor === $own ) && ( new BuildingFinanceConsentService() )->actor_may_read_doctor( $actor, $clinic, $doctor ) && App::authorization_service()->can( $actor, $clinic, RolesAndCapabilities::INVOICE_READ ) ) {
            $date     = ( new \DateTimeImmutable( $prior['paid_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( new \DateTimeZone( 'Asia/Tehran' ) );
            $message .= sprintf( ' تاریخ: %s، مبلغ: %s ریال، فاکتور: %s.', Jalali::format_display_ymd( $date->format( 'Y-m-d' ) ), \ClinicCore\Domain\Time\PersianDigits::digits( (int) $prior['amount'] ), $prior['invoice_number'] );
        }
        throw FinanceException::of( 'CLINIC_REFERENCE_CONFIRMATION', $message . ' اگر این انتقال برای دو پرداخت است، ثبت را تأیید کنید.', 409 );
    }

    // ================= D13 — ثبت پرداخت =================

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function recordPayment(int $actorUserId, int $invoiceId, array $input, string $idempotencyKey): array
    {
        return $this->record_payment( ...func_get_args() );
    }

    private function record_payment( int $actor_user_id, int $invoice_id, array $input, string $idempotency_key ): array {
        $this->requireCap( $actor_user_id, RolesAndCapabilities::PAYMENT_CREATE, 'payment.capture' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::PAYMENT_CREATE, 'payment.capture' );
        if ( $idempotency_key === '' ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'هدر Idempotency-Key (UUID) الزامی است', 400 );
        }

        $amount = $this->toMinor( $input['amount'] ?? null );
        $method = (string) ( $input['method'] ?? '' );
        $ref    = isset( $input['transaction_ref'] )
            ? $this->normalize_transaction_reference( (string) $input['transaction_ref'] ) : null;
        if ( $amount === null || $amount <= 0 ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'مبلغ پرداخت باید عدد صحیح مثبت باشد', 422 );
        }
        if ( ! in_array( $method, self::PAYMENT_METHODS, true ) ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'روش پرداخت نامعتبر است.', 422 );
        }

        $this->assert_own_invoice( $actor_user_id, $invoice_id );
        $existing = $this->payments->findByIdempotencyKey( $invoice_id, $idempotency_key );
        if ( $existing !== null ) {
            if ( ! $this->rowBelongsToTrustedClinic( $existing ) ) {
                throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
            }

            return $this->paymentResult( $existing, $this->invoiceView( $invoice_id ), true );
        }

        $confirmed = true === ( $input['confirm_reference'] ?? false );
        $result    = $this->db->transactional(
            function () use ( $actor_user_id, $invoice_id, $amount, $method, $ref, $idempotency_key, $confirmed ): array {
                $invoice           = $this->invoice_for_update( $invoice_id );
                $invoice_visit     = $this->visits->findForUpdate( (int) $invoice['visit_id'] );
                $invoice_clinic_id = (int) $invoice['clinic_id'];
                $this->lockClinic( $invoice_clinic_id );
                // Replay follows the established invoice/visit/clinic lock prefix
                // and precedes status, authorization, license, and balance refusals.
                $existing = $this->payments->find_by_idempotency_key_for_update( $invoice_id, $idempotency_key );
                if ( null !== $existing ) {
                    if ( ! $this->rowBelongsToTrustedClinic( $existing ) ) {
                        throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
                    }

                    return ['replay' => $existing];
                }
                $this->assert_invoice_open( $invoice );
                $this->assert_building_write_gate( $actor_user_id, $invoice_clinic_id, (int) ( $invoice_visit['clinician_id'] ?? 0 ), 'payment.record' );
                // Three-stage license (design §7.2 item 8): payment/settlement of a
                // visit-linked invoice, revalidated under the visit row lock.
                $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_PAYMENT_RECORD, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $invoice_visit ) );

                $effective_total = $this->effectiveTotalCents( $invoice );
                $balance         = $effective_total - ( $this->toMinor( (string) $invoice['paid_amount'] ) ?? 0 );
                if ( $amount > $balance ) {
                    throw FinanceException::of(
                        'CLINIC_OVERPAYMENT',
                        'مبلغ پرداخت بیش از باقیمانده فاکتور است',
                        422,
                        ['amount' => $amount, 'balance' => $balance]
                    );
                }

                if ( ! $confirmed && null !== $ref ) {
                    $this->check_payment_reference( $actor_user_id, $invoice_clinic_id, $ref );
                }
                $number     = $this->payments->nextPaymentNumber( $invoice_clinic_id );
                $ok         = $this->payments->insert(
                    $invoice_clinic_id,
                    [
						'payment_number'         => $number,
						'invoice_id'             => $invoice_id,
						'patient_id'             => (int) $invoice['patient_id'],
						'amount'                 => $this->minorToDb( $amount ),
						'method'                 => $method,
						'transaction_ref'        => $ref,
						'idempotency_key'        => $idempotency_key,
						'paid_at'                => $this->db->nowUtcSql(),
						'received_by_wp_user_id' => $actor_user_id,
					]
                );
                $payment_id = $this->db->wpdb_last_insert_id();
                if ( ! $ok || $payment_id <= 0 ) {
                    $raced = $this->payments->findByIdempotencyKey( $invoice_id, $idempotency_key );
                    if ( $raced !== null ) {
                        return ['replay' => $raced];
                    }
                    throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'ثبت پرداخت انجام نشد', 500 );
                }

                $this->applyInvoicePaymentEffect( $invoice, $amount, $actor_user_id );

                $this->audit->log(
                    'PAYMENT_CAPTURE',
                    $this->actor( $actor_user_id ),
                    'payment',
                    $payment_id,
                    (int) $invoice['patient_id'],
                    [
                        'invoice.paid_amount' => (float) $invoice['paid_amount'],
                        'invoice.balance'     => (float) $invoice['balance'],
                        'invoice.status'      => (string) $invoice['status'],
                    ],
                    [
                        'invoice.paid_amount' => (float) $invoice['paid_amount'] + $amount,
                        'invoice.balance'     => (float) $invoice['balance'] - $amount,
                        'payment_number'      => $number,
                    ],
                    ['method' => $method, 'amount' => $amount, 'invoice_id' => $invoice_id]
                );

                return ['payment_id' => $payment_id];
            }
        );

        if ( isset( $result['replay'] ) ) {
            return $this->paymentResult( $result['replay'], $this->invoiceView( $invoice_id ), true );
        }

        return $this->paymentResult(
            $this->payments->find( $result['payment_id'] ) ?? [],
            $this->invoiceView( $invoice_id ),
            false
        );
    }

    /** Missing legacy columns default to zero; an explicit null stays malformed. */
    private function stored_refunded_amount( array $payment ): ?int {
        $raw = array_key_exists( 'refunded_amount', $payment ) ? $payment['refunded_amount'] : 0;
        if ( ! is_int( $raw ) && ! is_float( $raw ) && ! is_string( $raw ) ) {
            return null;
        }

        return $this->toMinor( $raw );
    }

    /**
     * Refuse correction/void when a payment was refunded. A malformed or
     * negative stored refund amount is not equivalent to zero: it must fail
     * closed before either operation can rewrite finance or visit state.
     */
    private function assert_payment_not_refunded( array $payment, string $refunded_message ): void {
        $status           = (string) ( $payment['status'] ?? '' );
        $already_refunded = $this->stored_refunded_amount( $payment );
        if ( 'refunded' === $status || ( null !== $already_refunded && $already_refunded > 0 ) ) {
            throw FinanceException::of(
                'CLINIC_PAYMENT_REFUNDED',
                $refunded_message,
                409,
                [
                    'status'          => $status,
                    'refunded_amount' => $already_refunded ?? 0,
                ]
            );
        }
        if ( null === $already_refunded || $already_refunded < 0 ) {
            throw FinanceException::of(
                'CLINIC_INVALID_TRANSITION',
                'مبلغ بازپرداخت ذخیره‌شده نامعتبر است',
                409,
                [ 'status' => $status ]
            );
        }
    }

    // ================= D14 — ابطال پرداخت =================

    /**
     * @return array<string, mixed>
     */
    public function voidPayment(int $actorUserId, int $paymentId, string $reason): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::PAYMENT_VOID, 'payment.void');
        $clinicId = $this->requireTrustedClinicId();
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::PAYMENT_VOID, 'payment.void');
        $reason = trim($reason);
        if ($reason === '') {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'دلیل ابطال الزامی است', 422);
        }

        return $this->db->transactional(function () use ($actorUserId, $clinicId, $paymentId, $reason): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase, PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket, Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen, Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- legacy camelCase service API (published signature unchanged); closure style carried over unchanged from the pre-existing method.
            $payment = $this->payments->findForUpdate($paymentId);
            if ($payment === null || !$this->rowBelongsToTrustedClinic($payment)) {
                throw FinanceException::of('CLINIC_NOT_FOUND', 'پرداخت یافت نشد', 404);
            }
            $this->authorize_payment_ownership( $actorUserId, $clinicId, RolesAndCapabilities::PAYMENT_VOID, $paymentId, 'payment.void' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase service API (published signature unchanged).
            $this->assert_building_write_gate( $actorUserId, $clinicId, $this->clinician_id_for_payment( $paymentId ), 'payment.void' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase API (published signature unchanged). CPMS-20261224-168 gate.
            $this->assert_payment_not_refunded( $payment, 'پرداخت بازپرداخت‌شده قابل ابطال نیست؛ ماندهٔ پرداخت از مسیر بازپرداخت برگردانده می‌شود' );
            if ((string) $payment['status'] !== 'captured') {
                throw FinanceException::of(
                    'CLINIC_INVALID_TRANSITION',
                    'فقط پرداخت captured قابل ابطال است',
                    409,
                    ['status' => (string) $payment['status']]
                );
            }
            $paidDay = substr((string) $payment['paid_at'], 0, 10);
            if ($paidDay !== gmdate('Y-m-d')) {
                throw FinanceException::of(
                    'CLINIC_VOID_WINDOW_EXPIRED',
                    'ابطال پرداخت فقط در همان روز ثبت ممکن است',
                    409,
                    ['paid_at' => (string) $payment['paid_at']]
                );
            }

            $invoice = $this->invoices->findForUpdate((int) $payment['invoice_id']);
            if ($invoice === null || !$this->rowBelongsToTrustedClinic($invoice)) {
                throw FinanceException::of('CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404);
            }
            if ((string) $invoice['status'] === 'voided') {
                throw FinanceException::of('CLINIC_INVOICE_NOT_MODIFIABLE', 'فاکتور ابطال‌شده قابل تغییر نیست', 409);
            }
            $invoice_visit = $this->visits->findForUpdate( (int) $invoice['visit_id'] );
            // Three-stage license (design §7.2 item 8): voiding a captured payment is
            // a payment-lane write of a visit-linked invoice.
            $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_PAYMENT_RECORD, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $invoice_visit ) );

            $amount = $this->toMinor((string) $payment['amount']);
            if ($amount === null || $amount <= 0) {
                throw FinanceException::of(
                    'CLINIC_INVALID_TRANSITION',
                    'مبلغ پرداخت برای ابطال نامعتبر است',
                    409,
                    ['status' => (string) $payment['status']]
                );
            }
            $this->payments->update($paymentId, [
                'status' => 'voided',
                'void_reason' => mb_substr($reason, 0, 255),
                'voided_at' => $this->db->nowUtcSql(),
                'voided_by_wp_user_id' => $actorUserId,
            ]);
            $restored = $this->reverseInvoicePayment($invoice, $amount);
            if (($this->toMinor((string) $restored['balance']) ?? 0) > 0) {
                $this->unsettleVisitIfPaid((int) $invoice['visit_id'], $actorUserId);
            }

            $this->audit->log(
                'PAYMENT_VOID',
                $this->actor($actorUserId),
                'payment',
                $paymentId,
                (int) $payment['patient_id'],
                [
                    'payment.status' => 'captured',
                    'invoice.paid_amount' => (float) $invoice['paid_amount'],
                    'invoice.balance' => (float) $invoice['balance'],
                    'invoice.status' => (string) $invoice['status'],
                ],
                [
                    'payment.status' => 'voided',
                    'invoice.paid_amount' => $restored['paid_amount'],
                    'invoice.balance' => $restored['balance'],
                    'invoice.status' => $restored['status'],
                ],
                ['reason' => mb_substr($reason, 0, 255), 'payment_number' => (string) $payment['payment_number']]
            );

            return [
                'payment' => $this->presentPayment($this->payments->find($paymentId) ?? []),
                'invoice' => $this->invoiceView((int) $payment['invoice_id']),
            ];
        });
    }

    // ================= اصلاح مبلغ پرداخت (CPMS-20261224-152) =================

    /**
     * Correction of a wrong captured amount: the original payment is voided
     * with the reason on record and a replacement payment is recorded with
     * the same method and the original receipt date. Narrow permission:
     * cpms_payment_correct only (see RolesAndCapabilities presets).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function correctPayment( int $actorUserId, int $paymentId, array $input, string $idempotencyKey ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase service API (published signature unchanged).
        $actor_user_id   = $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter name.
        $payment_id      = $paymentId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter name.
        $idempotency_key = $idempotencyKey; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter name.
        $this->requireCap( $actor_user_id, RolesAndCapabilities::PAYMENT_CORRECT, 'payment.correct' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::PAYMENT_CORRECT, 'payment.correct' );
        if ( $idempotency_key === '' ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'هدر Idempotency-Key (UUID) برای اصلاح مبلغ پرداخت الزامی است', 400 );
        }
        $reason = trim( (string) ( $input['reason'] ?? '' ) );
        if ( $reason === '' ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'دلیل اصلاح مبلغ الزامی است', 422 );
        }
        $amount = $this->toMinor( $input['amount'] ?? null );
        if ( $amount === null || $amount <= 0 ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'مبلغ درست باید عدد صحیح بزرگ‌تر از صفر باشد', 422 );
        }

        return $this->db->transactional( function () use ( $actor_user_id, $clinic_id, $payment_id, $reason, $amount, $idempotency_key ): array { // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- legacy closure style carried over from the pre-existing payment methods.
            $payment = $this->payments->findForUpdate( $payment_id );
            if ( $payment === null || ! $this->rowBelongsToTrustedClinic( $payment ) ) {
                throw FinanceException::of( 'CLINIC_NOT_FOUND', 'پرداخت یافت نشد', 404 );
            }
            $this->authorize_payment_ownership( $actor_user_id, $clinic_id, RolesAndCapabilities::PAYMENT_CORRECT, $payment_id, 'payment.correct' );
            $this->assert_building_write_gate( $actor_user_id, $clinic_id, $this->clinician_id_for_payment( $payment_id ), 'payment.correct' ); // CPMS-20261224-168 dual-role building-manager write gate (read-only; own clinician row excepted).
            $invoice_id = (int) $payment['invoice_id'];

            $replay = $this->payments->findByIdempotencyKey( $invoice_id, $idempotency_key );
            if ( $replay !== null ) {
                if ( ! $this->rowBelongsToTrustedClinic( $replay ) ) {
                    throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
                }

                return [
                    'payment'           => $this->presentPayment( $replay ),
                    'corrected_payment' => $this->presentPayment( $payment ),
                    'invoice'           => $this->invoiceView( $invoice_id ),
                    'idempotent_replay' => true,
                ];
            }

            $this->assert_payment_not_refunded( $payment, 'پرداخت بازپرداخت‌شده قابل اصلاح مبلغ نیست؛ ماندهٔ پرداخت را از مسیر بازپرداخت برگردانید' );
            if ( (string) $payment['status'] !== 'captured' ) {
                throw FinanceException::of(
                    'CLINIC_INVALID_TRANSITION',
                    'فقط پرداخت ثبت‌شده قابل اصلاح مبلغ است. پرداخت ابطال‌شده اصلاح نمی‌شود؛ مبلغ درست را با ثبت پرداخت جدید وارد کنید',
                    409,
                    [ 'status' => (string) $payment['status'] ]
                );
            }

            $invoice = $this->invoices->findForUpdate( $invoice_id );
            if ( $invoice === null || ! $this->rowBelongsToTrustedClinic( $invoice ) ) {
                throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
            }
            if ( (string) $invoice['status'] === 'voided' ) {
                throw FinanceException::of( 'CLINIC_INVOICE_NOT_MODIFIABLE', 'فاکتور ابطال‌شده قابل تغییر نیست', 409 );
            }
            $invoice_visit_id = (int) $invoice['visit_id'];
            $invoice_visit    = $this->visits->findForUpdate( $invoice_visit_id );
            $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_PAYMENT_RECORD, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $invoice_visit ) );

            $original_amount = $this->toMinor( (string) $payment['amount'] ) ?? 0;
            $paid_amount     = $this->toMinor( (string) $invoice['paid_amount'] ) ?? 0;
            $effective_total = $this->effectiveTotalCents( $invoice );
            $max_amount      = $effective_total - $paid_amount + $original_amount;
            if ( $amount > $max_amount ) {
                throw FinanceException::of(
                    'CLINIC_OVERPAYMENT',
                    'مبلغ درست از مانده مجاز فاکتور بیشتر است. مبلغ را تا سقف مجاز وارد کنید',
                    422,
                    [
                        'amount'     => $amount,
                        'max_amount' => $max_amount,
                    ]
                );
            }

            $this->lockClinic( $clinic_id );
            $number         = $this->payments->nextPaymentNumber( $clinic_id );
            $new_payment_id = $this->payments->insert(
                $clinic_id,
                [
                    'payment_number'         => $number,
                    'invoice_id'             => $invoice_id,
                    'patient_id'             => (int) $payment['patient_id'],
                    'amount'                 => $this->minorToDb( $amount ),
                    'method'                 => (string) $payment['method'],
                    'transaction_ref'        => $payment['transaction_ref'] ?? null,
                    'idempotency_key'        => $idempotency_key,
                    'paid_at'                => (string) $payment['paid_at'],
                    'created_at'             => (string) $payment['created_at'],
                    'received_by_wp_user_id' => $actor_user_id,
                ]
            );
            if ( $new_payment_id <= 0 ) {
                $raced = $this->payments->findByIdempotencyKey( $invoice_id, $idempotency_key );
                if ( $raced !== null ) {
                    return [
                        'payment'           => $this->presentPayment( $raced ),
                        'corrected_payment' => $this->presentPayment( $payment ),
                        'invoice'           => $this->invoiceView( $invoice_id ),
                        'idempotent_replay' => true,
                    ];
                }
                throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'ثبت مبلغ درست انجام نشد', 500 );
            }

            $this->payments->update(
                $payment_id,
                [
                    'status'               => 'voided',
                    'void_reason'          => mb_substr( $reason, 0, 255 ),
                    'voided_at'            => $this->db->nowUtcSql(),
                    'voided_by_wp_user_id' => $actor_user_id,
                ]
            );
            $restored               = $this->reverseInvoicePayment( $invoice, $original_amount );
            $invoice['paid_amount'] = $this->minorToDb( $restored['paid_amount'] );
            $invoice['balance']     = $this->minorToDb( $restored['balance'] );
            $invoice['status']      = $restored['status'];
            $this->applyInvoicePaymentEffect( $invoice, $amount, $actor_user_id );
            $invoice_after = $this->invoices->find( $invoice_id );
            $balance_after = $invoice_after === null ? 0 : ( $this->toMinor( (string) $invoice_after['balance'] ) ?? 0 );
            if ( $balance_after > 0 ) {
                $this->unsettleVisitIfPaid( $invoice_visit_id, $actor_user_id );
            }

            $this->audit->log(
                'PAYMENT_CORRECT',
                $this->actor( $actor_user_id ),
                'payment',
                $payment_id,
                (int) $payment['patient_id'],
                [
                    'payment.status' => 'captured',
                    'payment.amount' => $original_amount,
                    'payment_number' => (string) $payment['payment_number'],
                ],
                [
                    'payment.status'           => 'voided',
                    'corrected_payment_id'     => $new_payment_id,
                    'corrected_payment_number' => $number,
                    'corrected_amount'         => $amount,
                ],
                [ 'reason' => mb_substr( $reason, 0, 255 ), 'paid_at' => (string) $payment['paid_at'] ]
            );

            return [
                'payment'           => $this->presentPayment( $this->payments->find( $new_payment_id ) ?? [] ),
                'corrected_payment' => $this->presentPayment( $this->payments->find( $payment_id ) ?? [] ),
                'invoice'           => $this->invoiceView( $invoice_id ),
            ];
        } ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine -- legacy closure closing style carried over from the pre-existing payment methods.
    }

    // ================= ابطال بدون جایگزین با مجوز اصلاح مبلغ (CPMS-20261224-158) =================

    /**
     * Void a captured payment with no replacement amount, on a later day
     * than the payment day. Narrow permission: cpms_payment_correct only
     * (secretary and practice manager presets). The voided row keeps the
     * reason, the actor and the void time for the payment history.
     * Refunded payments stay refused here, as with correction. When the
     * void reopens an invoice balance, a settled visit returns to
     * awaiting payment through the system unsettled transition, so the
     * secretary can collect the balance on a later day.
     *
     * @return array<string, mixed>
     */
    public function voidPaymentByCorrection( int $actorUserId, int $paymentId, string $reason ): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase service API (published signature unchanged).
        $actor_user_id = $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter name.
        $payment_id    = $paymentId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter name.
        $this->requireCap( $actor_user_id, RolesAndCapabilities::PAYMENT_CORRECT, 'payment.void_correction' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::PAYMENT_CORRECT, 'payment.void_correction' );
        $reason = trim( $reason );
        if ( $reason === '' ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'دلیل ابطال الزامی است', 422 );
        }

        return $this->db->transactional( function () use ( $actor_user_id, $clinic_id, $payment_id, $reason ): array { // phpcs:ignore PEAR.Functions.FunctionCallSignature.ContentAfterOpenBracket -- legacy closure style carried over from the pre-existing payment methods.
            $payment = $this->payments->findForUpdate( $payment_id );
            if ( $payment === null || ! $this->rowBelongsToTrustedClinic( $payment ) ) {
                throw FinanceException::of( 'CLINIC_NOT_FOUND', 'پرداخت یافت نشد', 404 );
            }
            $this->authorize_payment_ownership( $actor_user_id, $clinic_id, RolesAndCapabilities::PAYMENT_CORRECT, $payment_id, 'payment.void_correction' );
            $this->assert_building_write_gate( $actor_user_id, $clinic_id, $this->clinician_id_for_payment( $payment_id ), 'payment.void_correction' ); // CPMS-20261224-168 dual-role building-manager write gate (read-only; own clinician row excepted).

            $this->assert_payment_not_refunded( $payment, 'پرداخت بازپرداخت‌شده قابل ابطال نیست؛ ماندهٔ پرداخت را از مسیر بازپرداخت برگردانید' );
            if ( (string) $payment['status'] !== 'captured' ) {
                throw FinanceException::of(
                    'CLINIC_INVALID_TRANSITION',
                    'فقط پرداخت ثبت‌شده قابل ابطال است. پرداخت ابطال‌شده دوباره ابطال نمی‌شود',
                    409,
                    [ 'status' => (string) $payment['status'] ]
                );
            }

            $invoice = $this->invoices->findForUpdate( (int) $payment['invoice_id'] );
            if ( $invoice === null || ! $this->rowBelongsToTrustedClinic( $invoice ) ) {
                throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
            }
            if ( (string) $invoice['status'] === 'voided' ) {
                throw FinanceException::of( 'CLINIC_INVOICE_NOT_MODIFIABLE', 'فاکتور ابطال‌شده قابل تغییر نیست', 409 );
            }
            $invoice_visit_id = (int) $invoice['visit_id'];
            $invoice_visit    = $this->visits->findForUpdate( $invoice_visit_id );
            $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_PAYMENT_RECORD, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $invoice_visit ) );
            $this->lockClinic( $clinic_id );

            $amount = $this->toMinor( (string) $payment['amount'] ) ?? 0;
            $this->payments->update(
                $payment_id,
                [
                    'status'               => 'voided',
                    'void_reason'          => mb_substr( $reason, 0, 255 ),
                    'voided_at'            => $this->db->nowUtcSql(),
                    'voided_by_wp_user_id' => $actor_user_id,
                ]
            );
            $restored = $this->reverseInvoicePayment( $invoice, $amount );
            if ( ( $this->toMinor( (string) $restored['balance'] ) ?? 0 ) > 0 ) {
                $this->unsettleVisitIfPaid( $invoice_visit_id, $actor_user_id );
            }

            $this->audit->log(
                'PAYMENT_VOID',
                $this->actor( $actor_user_id ),
                'payment',
                $payment_id,
                (int) $payment['patient_id'],
                [
                    'payment.status'      => 'captured',
                    'invoice.paid_amount' => (float) $invoice['paid_amount'],
                    'invoice.balance'     => (float) $invoice['balance'],
                    'invoice.status'      => (string) $invoice['status'],
                ],
                [
                    'payment.status'      => 'voided',
                    'invoice.paid_amount' => $restored['paid_amount'],
                    'invoice.balance'     => $restored['balance'],
                    'invoice.status'      => $restored['status'],
                ],
                [ 'reason' => mb_substr( $reason, 0, 255 ), 'payment_number' => (string) $payment['payment_number'], 'void_by_correction_cap' => true ]
            );

            return [
                'payment' => $this->presentPayment( $this->payments->find( $payment_id ) ?? [] ),
                'invoice' => $this->invoiceView( (int) $payment['invoice_id'] ),
            ];
        } ); // phpcs:ignore PEAR.Functions.FunctionCallSignature.CloseBracketLine -- legacy closure closing style carried over from the pre-existing payment methods.
    }

    // ================= P3 — بازپرداخت =================

    /**
     * @param array<string, mixed>|null $input
     * @return array<string, mixed>
     */
    public function refundPayment(int $actorUserId, int $paymentId, mixed $reason, ?array $input = null, string $idempotencyKey = ''): array
    {
        $previousStrict = $this->db->is_strict();
        $this->db->setStrict(true);
        try {
            return $this->refundPaymentStrict($actorUserId, $paymentId, $reason, $input, $idempotencyKey);
        } finally {
            $this->db->setStrict($previousStrict);
        }
    }

    /** @param array<string, mixed>|null $input */
    private function refundPaymentStrict(int $actorUserId, int $paymentId, mixed $reason, ?array $input, string $idempotencyKey): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::PAYMENT_REFUND, 'payment.refund');
        $clinicId = $this->requireTrustedClinicId();
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::PAYMENT_REFUND, 'payment.refund');

        $payment = $this->payments->find($paymentId);
        if ($payment === null || !$this->rowBelongsToTrustedClinic($payment)) {
            throw FinanceException::of('CLINIC_NOT_FOUND', 'پرداخت یافت نشد', 404);
        }
        $this->authorize_payment_ownership($actorUserId, $clinicId, RolesAndCapabilities::PAYMENT_REFUND, $paymentId, 'payment.refund');
        $this->assert_building_write_gate($actorUserId, $clinicId, $this->clinician_id_for_payment($paymentId), 'payment.refund');
        $idempotencyKey = $this->normalize_refund_idempotency_key($idempotencyKey);

        // A committed key is decided before current cap/status/license checks.
        $existing = $this->refunds->find_by_clinic_and_key($clinicId, $idempotencyKey);
        if ($existing !== null) {
            return $this->refund_replay($actorUserId, $clinicId, $paymentId, $existing, $reason, $input);
        }

        $input = $input ?? [];
        $reason = $this->refund_reason_for_new_claim($reason);
        $amountIntent = $this->refund_amount_intent($input);
        if ($amountIntent === 'invalid') {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'مبلغ بازپرداخت خارج از محدوده مجاز است', 422);
        }
        $requestedRefund = $amountIntent === 'remaining' ? null : (int) $amountIntent;
        $fingerprint = $this->refund_fingerprint($paymentId, $amountIntent, $reason);

        if ($this->db->tx_depth() !== 0) {
            throw new \RuntimeException('Refund idempotency requires an outermost transaction.');
        }

        // The unique key claim is the first lock. A duplicate is rolled back and
        // re-read; every other insert failure is exceptional and never means apply.
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            try {
                $outcome = $this->db->transactional(function () use ($actorUserId, $clinicId, $paymentId, $reason, $idempotencyKey, $amountIntent, $requestedRefund, $fingerprint, $payment): array {
                    $claimId = $this->refunds->insert_claim([
                        'clinic_id' => $clinicId,
                        'payment_id' => $paymentId,
                        'invoice_id' => (int) $payment['invoice_id'],
                        'idempotency_key' => $idempotencyKey,
                        'request_fingerprint' => $fingerprint,
                        'spec_version' => self::REFUND_SPEC_VERSION,
                        'amount_intent' => $amountIntent,
                        'reason' => $reason,
                        'amount' => 0,
                        'response_json' => null,
                        'actor_wp_user_id' => $actorUserId,
                        'refunded_at' => null,
                        'created_at' => $this->db->nowUtcSql(),
                    ]);
                    if ($claimId === false) {
                        throw FinanceException::of(self::REFUND_CLAIM_RACE, 'بازپرداخت هم‌زمان با کلید دیگری ثبت شد', 409);
                    }

                    $response = $this->apply_refund($actorUserId, $paymentId, $reason, $requestedRefund, $claimId);
                    $responseJson = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
                    if (!is_string($responseJson)) {
                        throw new \RuntimeException('Refund response snapshot could not be encoded.');
                    }
                    $this->refunds->complete_snapshot($claimId, [
                        'amount' => (float) $response['refund_amount'],
                        'response_json' => $responseJson,
                        'refunded_at' => $response['refunded_at'],
                    ]);

                    return ['response' => $response];
                });

                return $outcome['response'];
            } catch (FinanceException $e) {
                if ($e->errorCode !== self::REFUND_CLAIM_RACE) {
                    throw $e;
                }
                // The failed transaction has rolled back. Never treat an unknown
                // error as permission to apply a second refund.
                $existing = $this->refunds->find_by_clinic_and_key($clinicId, $idempotencyKey);
                if ($existing !== null) {
                    return $this->refund_replay($actorUserId, $clinicId, $paymentId, $existing, $reason, $input);
                }
            }
        }

        throw FinanceException::of(self::REFUND_CLAIM_RACE, 'وضعیت بازپرداخت نامشخص است؛ همان کلید را دوباره ارسال کنید', 409);
    }

    /**
     * Apply one refund while holding the payment and invoice locks in the
     * caller's strict transaction, with checked writes and postconditions.
     *
     * @return array<string, mixed> durable response facts for the refund snapshot
     */
    private function apply_refund(int $actorUserId, int $paymentId, string $reason, ?int $requestedRefund, int $claimId): array
    {
        $payment = $this->payments->findForUpdate($paymentId);
        if ($payment === null || !$this->rowBelongsToTrustedClinic($payment)) {
            throw FinanceException::of('CLINIC_NOT_FOUND', 'پرداخت یافت نشد', 404);
        }
        $claim = $this->refunds->find_by_id_strict($claimId);
        if ($claim === null || (int) $claim['payment_id'] !== $paymentId || (int) $claim['invoice_id'] !== (int) $payment['invoice_id']) {
            throw new \RuntimeException('Refund claim does not match the locked payment.');
        }

        $this->assert_finance_writable(
            \ClinicCore\Domain\Licensing\LicenseGate::OP_REFUND,
            [
                'payment_id' => $paymentId,
                'original_payment_time' => $this->parse_utc_timestamp_to_int((string) ($payment['paid_at'] ?? '')),
            ]
        );
        if ((string) $payment['status'] !== 'captured') {
            throw FinanceException::of('CLINIC_INVALID_TRANSITION', 'فقط پرداخت captured قابل بازپرداخت است', 409, ['status' => (string) $payment['status']]);
        }
        $invoice = $this->invoices->findForUpdate((int) $payment['invoice_id']);
        if ($invoice === null || !$this->rowBelongsToTrustedClinic($invoice) || (string) $invoice['status'] === 'voided') {
            throw FinanceException::of('CLINIC_INVOICE_NOT_MODIFIABLE', 'فاکتور قابل تغییر نیست', 409);
        }

        $paidAmount = $this->toMinor((string) $payment['amount']);
        $alreadyRefunded = $this->stored_refunded_amount($payment);
        if ($paidAmount === null || $paidAmount <= 0 || $alreadyRefunded === null || $alreadyRefunded < 0 || $alreadyRefunded > $paidAmount) {
            throw FinanceException::of('CLINIC_INVALID_TRANSITION', 'مبالغ پرداخت یا بازپرداخت ذخیره‌شده نامعتبر است', 409);
        }
        $maxRefundable = $paidAmount - $alreadyRefunded;
        $refund = $requestedRefund ?? $maxRefundable;
        if ($refund <= 0 || $refund > $maxRefundable) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'مبلغ بازپرداخت خارج از محدوده مجاز است', 422, ['max_refundable' => $maxRefundable]);
        }
        $invoicePaid = $this->toMinor((string) $invoice['paid_amount']);
        if ($invoicePaid === null || $invoicePaid < 0 || $refund > $invoicePaid) {
            throw FinanceException::of('CLINIC_INVALID_TRANSITION', 'ماندهٔ پرداخت فاکتور برای بازپرداخت نامعتبر است', 409);
        }
        $newRefunded = $alreadyRefunded + $refund;
        $paymentData = [
            'refunded_amount' => $this->minorToDb($newRefunded),
            'status' => $newRefunded >= $paidAmount ? 'refunded' : 'captured',
        ];
        $this->payments->update_checked($paymentId, $paymentData);
        $restored = $this->reverseInvoicePayment($invoice, $refund);
        if (($this->toMinor((string) $restored['balance']) ?? 0) > 0) {
            $this->unsettleVisitIfPaid((int) $invoice['visit_id'], $actorUserId, true);
        }

        $refundedAt = $this->db->nowUtcSql();
        $auditId = $this->audit->log(
            'PAYMENT_REFUND',
            $this->actor($actorUserId),
            'payment',
            $paymentId,
            (int) $payment['patient_id'],
            [
                'payment.refunded_amount' => (float) $payment['refunded_amount'],
                'invoice.balance' => (float) $invoice['balance'],
                'invoice.status' => (string) $invoice['status'],
            ],
            [
                'payment.refunded_amount' => $newRefunded,
                'invoice.balance' => $restored['balance'],
                'invoice.status' => $restored['status'],
            ],
            [
                'reason' => mb_substr($reason, 0, 255),
                'refund_amount' => $refund,
                'payment_number' => (string) $payment['payment_number'],
                'refund_id' => $claimId,
                'spec_version' => self::REFUND_SPEC_VERSION,
            ]
        );
        if ($auditId <= 0) {
            throw new \RuntimeException('Refund audit event was not persisted.');
        }

        $paymentAfter = $this->payments->find($paymentId);
        if ($paymentAfter === null
            || ($this->toMinor((string) $paymentAfter['refunded_amount']) ?? null) !== $newRefunded
            || (string) $paymentAfter['status'] !== $paymentData['status']
        ) {
            throw new \RuntimeException('Refund payment postcondition was not persisted.');
        }
        $invoiceAfter = $this->invoices->find((int) $payment['invoice_id']);
        if ($invoiceAfter === null
            || ($this->toMinor((string) $invoiceAfter['paid_amount']) ?? null) !== $restored['paid_amount']
            || ($this->toMinor((string) $invoiceAfter['balance']) ?? null) !== $restored['balance']
            || (string) $invoiceAfter['status'] !== $restored['status']
        ) {
            throw new \RuntimeException('Refund invoice postcondition was not persisted.');
        }

        return [
            'payment' => $this->presentPayment($paymentAfter),
            'invoice' => $this->invoiceView((int) $payment['invoice_id']),
            'refund_id' => $claimId,
            'refund_amount' => (float) $refund,
            'reason' => $reason,
            'refunded_at' => $refundedAt,
            'actor_wp_user_id' => $actorUserId,
            'audit_id' => $auditId,
            'spec_version' => self::REFUND_SPEC_VERSION,
        ];
    }

    private function normalize_refund_idempotency_key(string $key): string
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $key) !== 1) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'هدر Idempotency-Key (UUID) برای بازپرداخت الزامی است', 400);
        }

        return strtolower($key);
    }

    private function refund_reason_for_new_claim(mixed $reason): string
    {
        $normalized = $this->normalize_refund_reason($reason);
        if ($normalized === null) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'دلیل بازپرداخت نامعتبر است', 422);
        }

        return $normalized;
    }

    /**
     * Normalize the V1 reason without Unicode normalization. Invalid UTF-8,
     * prohibited controls/format characters, invisible-only text, and text over
     * 255 code points are rejected before a fingerprint or database write.
     */
    private function normalize_refund_reason(mixed $reason): ?string
    {
        if (!is_string($reason) || preg_match('//u', $reason) !== 1) {
            return null;
        }
        if (preg_match(self::REFUND_REASON_PROHIBITED, $reason) === 1) {
            return null;
        }

        $trimPattern = '/\\A[' . self::REFUND_REASON_TRIM . ']+|[' . self::REFUND_REASON_TRIM . ']+\\z/u';
        $reason = preg_replace($trimPattern, '', $reason);
        if (!is_string($reason) || $reason === '') {
            return null;
        }

        $visible = preg_replace('/[' . self::REFUND_REASON_INVISIBLE . ']/u', '', $reason);
        if (!is_string($visible) || $visible === '') {
            return null;
        }
        if (mb_strlen($reason, 'UTF-8') > 255) {
            return null;
        }

        return $reason;
    }

    /** @param array<string, mixed>|null $input */
    private function refund_amount_intent(?array $input): string
    {
        $input = $input ?? [];
        if (!array_key_exists('amount', $input)) {
            return 'remaining';
        }
        $amount = $this->refund_amount_value($input['amount']);

        return $amount === null ? 'invalid' : (string) $amount;
    }

    /**
     * OQ-16 keeps the existing money grammar deliberately: refunds use the
     * same toMinor() parser and positive-integer rule as record-payment and
     * /correct. A present invalid amount is distinct from an omitted amount
     * ("remaining"); the locked payment cap remains the final money fence.
     */
    private function refund_amount_value(mixed $raw): ?int
    {
        // Keep the approved toMinor() grammar, but do not let its float-to-int
        // cast wrap an out-of-range numeric value into a small positive refund.
        // Integers are returned directly by toMinor(); floats and numeric
        // strings need this overflow guard before that cast. The same money
        // normalization is applied here only to inspect the numeric magnitude.
        if (!is_int($raw)) {
            $numeric = $raw;
            if (is_string($raw)) {
                if (preg_match('/[,\\x{066B}\\x{066C}]/u', $numeric) === 1
                    || preg_match('/[\\x{0660}-\\x{0669}\\x{06F0}-\\x{06F9}]/u', $numeric) === 1
                    || preg_match('/\\.[0-9]{3,}/', $numeric) === 1) {
                    $numeric = $this->normalize_money_string($numeric);
                }
                if ($numeric === null || !is_numeric($numeric)) {
                    return null;
                }
            } elseif (!is_float($raw)) {
                return null;
            }
            $floating = (float) $numeric;
            if (!is_finite($floating) || abs($floating) >= (float) PHP_INT_MAX) {
                return null;
            }
        }

        $amount = $this->toMinor($raw);
        if ($amount === null || $amount <= 0) {
            return null;
        }

        return $amount;
    }

    private function refund_fingerprint(int $paymentId, string $amountIntent, string $reason): string
    {
        $canonical = '';
        foreach (['refund', (string) self::REFUND_SPEC_VERSION, (string) $paymentId, $amountIntent, $reason] as $part) {
            $canonical .= strlen($part) . ':' . $part . '|';
        }

        return hash('sha256', $canonical);
    }

    private function refundStoredPaymentDenied(): FinanceException
    {
        // One shape for every unauthorized stored-payment outcome. In
        // particular, do not echo the stored payment id, key, reason, or the
        // reason for the authorization failure.
        return FinanceException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed>|null $input
     * @return array<string, mixed>
     */
    private function refund_replay(int $actorUserId, int $clinicId, int $paymentId, array $record, mixed $reason, ?array $input): array
    {
        $storedPaymentId = (int) ($record['payment_id'] ?? 0);
        if ($storedPaymentId <= 0 || (int) ($record['clinic_id'] ?? 0) !== $clinicId) {
            throw $this->refundStoredPaymentDenied();
        }

        // A key row is not an authorization grant. Authorize the stored payment
        // before revealing key-reuse, spec-version, or snapshot outcomes.
        $storedPayment = $this->payments->find($storedPaymentId);
        if ($storedPayment === null || !$this->rowBelongsToTrustedClinic($storedPayment)) {
            throw $this->refundStoredPaymentDenied();
        }
        try {
            $this->authorize_payment_ownership($actorUserId, $clinicId, RolesAndCapabilities::PAYMENT_REFUND, $storedPaymentId, 'payment.refund');
            $this->assert_building_write_gate($actorUserId, $clinicId, $this->clinician_id_for_payment($storedPaymentId), 'payment.refund');
        } catch (FinanceException) {
            throw $this->refundStoredPaymentDenied();
        }

        $specVersion = (int) ($record['spec_version'] ?? 0);
        if ($specVersion !== self::REFUND_SPEC_VERSION) {
            throw FinanceException::of('CLINIC_IDEMPOTENCY_SPEC_UNAVAILABLE', 'نسخهٔ مشخصات این بازپرداخت در دسترس نیست', 500);
        }

        // Version 1 uses the same compatibility grammar for a hit as for a new
        // claim. Invalid wire values cannot be silently coerced into a match.
        $normalizedReason = $this->normalize_refund_reason($reason);
        $amountIntent = $this->refund_amount_intent($input);
        if ($normalizedReason === null || $amountIntent === 'invalid') {
            throw FinanceException::of('CLINIC_IDEMPOTENCY_KEY_REUSED', 'این کلید قبلاً با مشخصات دیگری استفاده شده است', 422);
        }

        // Compare canonical fields persisted with the row as well as its
        // fingerprint. Later grammar changes cannot reinterpret an old key.
        $storedReason = $record['reason'] ?? null;
        $storedAmountIntent = $record['amount_intent'] ?? null;
        if (!is_string($storedReason) || !is_string($storedAmountIntent)
            || $storedPaymentId !== $paymentId
            || $amountIntent !== $storedAmountIntent
            || !hash_equals($storedReason, $normalizedReason)
            || !hash_equals((string) ($record['request_fingerprint'] ?? ''), $this->refund_fingerprint($storedPaymentId, $amountIntent, $normalizedReason))
        ) {
            throw FinanceException::of('CLINIC_IDEMPOTENCY_KEY_REUSED', 'این کلید قبلاً با مشخصات دیگری استفاده شده است', 422);
        }

        $response = json_decode((string) ($record['response_json'] ?? ''), true);
        $requiredFacts = ['refund_id', 'refund_amount', 'reason', 'refunded_at', 'actor_wp_user_id', 'audit_id', 'spec_version'];
        if (!is_array($response)
            || !isset($response['payment'], $response['invoice'])
            || !is_array($response['payment'])
            || !is_array($response['invoice'])
        ) {
            throw new \RuntimeException('Stored refund response is unavailable.');
        }
        foreach ($requiredFacts as $fact) {
            if (!array_key_exists($fact, $response)) {
                throw new \RuntimeException('Stored refund response is incomplete.');
            }
        }
        if (!is_numeric($response['refund_id'])
            || !is_numeric($response['refund_amount'])
            || !is_string($response['reason'])
            || !is_string($response['refunded_at'])
            || '' === $response['refunded_at']
            || !is_numeric($response['actor_wp_user_id'])
            || !is_numeric($response['audit_id'])
            || !is_numeric($response['spec_version'])
        ) {
            throw new \RuntimeException('Stored refund response has invalid facts.');
        }
        if ((int) $response['refund_id'] !== (int) ($record['id'] ?? 0)
            || (int) $response['actor_wp_user_id'] !== (int) ($record['actor_wp_user_id'] ?? 0)
            || (int) $response['spec_version'] !== $specVersion
            || (int) $response['audit_id'] <= 0
            || (float) $response['refund_amount'] <= 0
            || (float) $response['refund_amount'] !== (float) ($record['amount'] ?? 0)
            || (string) $response['refunded_at'] !== (string) ($record['refunded_at'] ?? '')
            || !hash_equals($storedReason, $response['reason'])
        ) {
            throw new \RuntimeException('Stored refund response does not match the claim.');
        }
        unset($response['idempotent_replay'], $response['code']);
        $response['idempotent_replay'] = true;
        $response['code'] = 'CLINIC_IDEMPOTENCY_REPLAY';

        // D5: a replay is not a financial event and copies no amount or reason.
        // Its minimal audit record is best-effort: an audit outage must not
        // change either the durable refund or the stored replay result.
        $this->audit_refund_replay($actorUserId, $clinicId, $storedPayment, (int) ($record['id'] ?? 0), $specVersion);

        return $response;
    }

    /** @param array<string, mixed> $storedPayment */
    private function audit_refund_replay(int $actorUserId, int $clinicId, array $storedPayment, int $refundId, int $specVersion): void
    {
        try {
            $this->audit->log(
                'PAYMENT_REFUND_REPLAY',
                $this->actor($actorUserId),
                'payment',
                (int) $storedPayment['id'],
                (int) ($storedPayment['patient_id'] ?? 0),
                null,
                null,
                ['refund_id' => $refundId, 'spec_version' => $specVersion],
                $clinicId
            );
        } catch (\Throwable $auditError) {
            try {
                App::op()->warning('refund.replay_audit_failed', ['refund_id' => $refundId]);
            } catch (\Throwable) {
                // The replay response is deliberately independent of audit I/O.
            }
        }
    }

    // ================= D15 — اصلاح =================

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addAdjustment(int $actorUserId, int $invoiceId, string $type, array $input): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::INVOICE_ADJUST, 'invoice.adjust');
        $clinicId = $this->requireTrustedClinicId();
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::INVOICE_ADJUST, 'invoice.adjust');
        if (!in_array($type, ['credit', 'debit'], true)) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'type باید credit یا debit باشد', 422);
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($reason === '') {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'دلیل اصلاح الزامی است', 422);
        }
        $amount = $this->toMinor($input['amount'] ?? null);
        if ($amount === null || $amount <= 0) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'مبلغ اصلاح باید عدد صحیح مثبت باشد', 422);
        }

        $this->assert_own_invoice( $actorUserId, $invoiceId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.

        return $this->db->transactional(function () use ($actorUserId, $invoiceId, $type, $reason, $amount): array {
            $invoice = $this->requireOpenInvoiceForUpdate($invoiceId);
            $invoice_visit = $this->visits->findForUpdate( (int) $invoice['visit_id'] );
            $this->assert_building_write_gate( $actorUserId, (int) $invoice['clinic_id'], (int) ( $invoice_visit['clinician_id'] ?? 0 ), 'invoice.adjust' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase API (published signature unchanged). CPMS-20261224-168 gate.
            // Three-stage license (design §7.2 item 8): an invoice adjustment is a
            // payment-lane write of a visit-linked invoice.
            $this->assert_finance_writable( \ClinicCore\Domain\Licensing\LicenseGate::OP_PAYMENT_RECORD, \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $invoice_visit ) );
            $balance = $this->toMinor((string) $invoice['balance']) ?? 0;

            if ($type === 'credit' && $amount > $balance) {
                throw FinanceException::of(
                    'CLINIC_VALIDATION_FAILED',
                    'اعتبار (credit) بیش از بدهی باقیمانده است',
                    422,
                    ['balance' => $balance]
                );
            }

            try {
                $r = InvoiceCalc::applyAdjustment(
                    $this->toMinor((string) $invoice['total']) ?? 0,
                    $this->toMinor((string) $invoice['paid_amount']) ?? 0,
                    $balance,
                    $type,
                    $amount
                );
            } catch (DomainException $e) {
                throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'اصلاح نامعتبر: ' . $e->getMessage(), 422);
            }
            $newBalance = $r['balance'];

            $adjId = $this->invoices->insertAdjustment([
                'invoice_id' => $invoiceId,
                'payment_id' => null,
                'type' => $type,
                'amount' => $this->minorToDb($amount),
                'reason' => mb_substr($reason, 0, 255),
                'approved_by_wp_user_id' => $actorUserId,
            ]);

            $paid = $this->toMinor((string) $invoice['paid_amount']) ?? 0;
            $status = $newBalance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'open');
            $this->invoices->update($invoiceId, [
                'balance' => $this->minorToDb($newBalance),
                'status' => $status,
            ]);
            if ($status === 'paid') {
                $this->settleVisitIfAwaitingPayment((int) $invoice['visit_id'], $actorUserId);
            }

            $this->audit->log(
                'PAYMENT_ADJUST',
                $this->actor($actorUserId),
                'invoice',
                $invoiceId,
                (int) $invoice['patient_id'],
                [
                    'invoice.balance' => (float) $invoice['balance'],
                    'invoice.status' => (string) $invoice['status'],
                ],
                [
                    'invoice.balance' => $newBalance,
                    'invoice.status' => $status,
                    'adjustment.type' => $type,
                    'adjustment.amount' => $amount,
                    'adjustment.reason' => mb_substr($reason, 0, 255),
                ],
                ['adjustment_id' => $adjId]
            );

            return [
                'adjustment' => [
                    'id' => $adjId,
                    'type' => $type,
                    'amount' => $amount,
                    'reason' => mb_substr($reason, 0, 255),
                ],
                'invoice' => $this->invoiceView($invoiceId),
            ];
        });
    }

    // ================= D17 — رسید =================

    /**
     * @return array<string, mixed>
     */
    public function receipt(int $actorUserId, int $invoiceId): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::INVOICE_READ, 'invoice.receipt');
        $clinicId = $this->requireTrustedClinicId();
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::INVOICE_READ, 'invoice.receipt');
        $invoice = $this->invoices->find($invoiceId);
        if ($invoice === null || !$this->rowBelongsToTrustedClinic($invoice)) {
            throw FinanceException::of('CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404);
        }
        $this->assert_own_money( $actorUserId, (int) $invoice['visit_id'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
        $payments = $this->payments->forInvoice($invoiceId);
        foreach ($payments as $payment) {
            $refunded = $this->stored_refunded_amount($payment);
            if ((string) ($payment['status'] ?? '') === 'refunded'
                || $refunded === null || $refunded < 0 || $refunded > 0
            ) {
                // Do not print original payment amounts beside a refund-reduced
                // invoice total. The bounded portal receipt uses the same
                // fail-closed rule; no new refund receipt accounting is invented.
                throw FinanceException::of(
                    'CLINIC_RECEIPT_NOT_ELIGIBLE',
                    'رسید این فاکتور در دسترس نیست؛ مسیر تسویهٔ عادی و کامل آن قابل اثبات نیست.',
                    409,
                    ['reason' => 'correction_evidence']
                );
            }
        }
        $patient = $this->patients->find((int) $invoice['patient_id']);
        $clinic = $this->db->fetchRow(
            'SELECT name, address, phone FROM ' . $this->db->table('cpms_clinics') . ' WHERE id = %d LIMIT 1',
            [(int) $invoice['clinic_id']]
        );
        $payments = array_values(array_filter(
            $payments,
            static fn (array $p): bool => (string) $p['status'] === 'captured'
        ));

        return [
            'receipt' => [
                'invoice_number' => (string) $invoice['invoice_number'],
                'invoice_status' => (string) $invoice['status'],
                'jalali_date'    => Jalali::format_display_ymd(
                    substr( (string) $invoice['created_at'], 0, 10 )
                ),
                'clinic' => [
                    'name' => (string) ($clinic['name'] ?? ''),
                    'address' => $clinic['address'] ?? null,
                    'phone' => $clinic['phone'] ?? null,
                ],
                'patient' => [
                    'name' => $patient !== null ? trim((string) $patient['first_name'] . ' ' . (string) $patient['last_name']) : '',
                    'mrn' => $patient !== null ? (string) $patient['mrn'] : '',
                ],
                'items' => array_map(static fn (array $i): array => [
                    'description' => (string) $i['description'],
                    'quantity' => (float) $i['quantity'],
                    'unit_price' => (float) $i['unit_price'],
                    'amount' => (float) $i['amount'],
                ], $this->invoices->itemsFor($invoiceId)),
                'totals' => [
                    'subtotal' => (float) $invoice['subtotal'],
                    'discount' => (float) $invoice['discount'],
                    'tax' => (float) $invoice['tax'],
                    'total' => (float) $invoice['total'],
                    'paid_amount' => (float) $invoice['paid_amount'],
                    'balance' => (float) $invoice['balance'],
                    'currency' => (string) $invoice['currency'],
                ],
                'payments' => array_map(static fn (array $p): array => [
                    'payment_number' => (string) $p['payment_number'],
                    'method' => (string) $p['method'],
                    'amount' => (float) $p['amount'],
                    'jalali_paid_at' => Jalali::format_display_ymd(
                        substr( (string) $p['paid_at'], 0, 10 )
                    ),
                ], $payments),
            ],
        ];
    }

    // ================= D18 — خلاصه مالی =================

    /**
     * @return array<string, mixed>
     */
    public function summary( int $actorUserId, ?string $from = null, ?string $to = null, array $debt_filter = [] ): array // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
    {
        $actor_user_id = (int) func_get_arg( 0 );
        $this->requireCap( $actor_user_id, RolesAndCapabilities::FINANCE_READ, 'finance.summary' );
        $clinic_id = $this->requireTrustedClinicId();
        $this->authorizeScoped( $actor_user_id, $clinic_id, RolesAndCapabilities::FINANCE_READ, 'finance.summary' );
        $from = $from ?? gmdate('Y-m-d');
        $to = $to ?? gmdate('Y-m-d');
        foreach (['from' => $from, 'to' => $to] as $label => $date) {
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
            if ($dt === false || $dt->format('Y-m-d') !== $date) {
                throw FinanceException::of('CLINIC_VALIDATION_FAILED', "پارامتر {$label} باید تاریخ YYYY-MM-DD باشد", 422);
            }
        }

        $visible   = ( new BuildingFinanceConsentService() )->restricted_clinician_ids( $actor_user_id, $clinic_id );
        $own_limit = App::doctor_patient_scope()->clinician_limit( $actor_user_id, $clinic_id );
        $revenue   = $this->payments->revenueSummary( $clinic_id, $from, $to, null === $visible ? $own_limit : null, $visible );
        $debts     = $this->invoices->debts( $clinic_id, null === $visible ? $own_limit : null, $debt_filter, $visible );

        return [
            'from' => $from,
            'to' => $to,
            'revenue' => [
                'total' => (int) round($revenue['total']),
                'by_method' => array_map(static fn (float $v): int => (int) round($v), $revenue['by_method']),
                'refunded' => (int) round($revenue['refunded']),
                'payment_count' => $revenue['count'],
            ],
            'open_balances' => $debts,
            'payments' => array_map(
                fn (array $p): array => $this->presentPayment($p),
                $this->payments->for_range( $clinic_id, $from, $to, 100, null === $visible ? $own_limit : null, $visible )
            ),
        ];
    }

    // ================= خواندن =================

    /**
     * @return array<string, mixed>
     */
    public function invoiceView(int $invoiceId): array
    {
        $invoice = $this->invoices->find($invoiceId);
        if ($invoice === null) {
            throw FinanceException::of('CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404);
        }
        $adjustments = $this->invoices->adjustmentTotals($invoiceId);

        return [
            'id' => (int) $invoice['id'],
            'invoice_number' => (string) $invoice['invoice_number'],
            'visit_id' => (int) $invoice['visit_id'],
            'patient_id' => (int) $invoice['patient_id'],
            'location_id' => $invoice['location_id'] !== null ? (int) $invoice['location_id'] : null,
            'status' => (string) $invoice['status'],
            'subtotal' => (float) $invoice['subtotal'],
            'discount' => (float) $invoice['discount'],
            'tax' => (float) $invoice['tax'],
            'total' => (float) $invoice['total'],
            'paid_amount' => (float) $invoice['paid_amount'],
            'balance' => (float) $invoice['balance'],
            'currency' => (string) $invoice['currency'],
            'adjustments' => ['credit' => $adjustments['credit'], 'debit' => $adjustments['debit']],
            'items' => array_map(static fn (array $i): array => [
                'id' => (int) $i['id'],
                'service_id' => $i['service_id'] !== null ? (int) $i['service_id'] : null,
                'description' => (string) $i['description'],
                'quantity' => (float) $i['quantity'],
                'unit_price' => (float) $i['unit_price'],
                'amount' => (float) $i['amount'],
            ], $this->invoices->itemsFor($invoiceId)),
            'payments' => array_map(fn (array $p): array => $this->presentPayment($p), $this->payments->forInvoice($invoiceId)),
            'void_reason' => $invoice['void_reason'],
            'created_at' => (string) $invoice['created_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function findInvoiceForActor(int $actorUserId, int $invoiceId): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::INVOICE_READ, 'invoice.read');
        $clinicId = $this->requireTrustedClinicId();
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::INVOICE_READ, 'invoice.read');

        $invoice = $this->invoices->find($invoiceId);
        if ($invoice === null || !$this->rowBelongsToTrustedClinic($invoice)) {
            throw FinanceException::of('CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404);
        }
        $this->assert_own_money( $actorUserId, (int) $invoice['visit_id'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.

        return $this->invoiceView($invoiceId);
    }

    /**
     * @return array<string, mixed>
     */
    public function invoiceForVisit(int $actorUserId, int $visitId): array
    {
        $this->requireCap($actorUserId, RolesAndCapabilities::INVOICE_READ, 'invoice.read');
        $clinicId = $this->requireTrustedClinicId();
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::INVOICE_READ, 'invoice.read');
        $invoice = $this->invoices->activeForVisit($visitId);
        if ($invoice === null || !$this->rowBelongsToTrustedClinic($invoice)) {
            throw FinanceException::of('CLINIC_NOT_FOUND', 'این ویزیت فاکتور فعال ندارد', 404, ['visit_id' => $visitId]);
        }
        $this->assert_own_money( $actorUserId, $visitId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.

        return $this->invoiceView((int) $invoice['id']);
    }

    // ================= Helpers =================

    /** A doctor reaches the money of their own Visits; others are not found. */
    private function assert_own_money( int $actor_user_id, int $visit_id ): void {
        $visit = $this->visits->find( $visit_id );
        if ( null !== $visit && ! App::doctor_patient_scope()->allows_visit( $actor_user_id, $visit ) ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
        }
        // CPMS-20261224-168: a dual-role building manager reads a doctor
        // money row only with consent (own clinician row excepted); the
        // refusal keeps the 404 shape so existence stays hidden.
        if ( null !== $visit && ! ( new BuildingFinanceConsentService() )->actor_may_read_doctor( $actor_user_id, (int) $visit['clinic_id'], (int) $visit['clinician_id'] ) ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
        }
    }

    /**
     * CPMS-20261224-168 — write gate for a dual-role building manager:
     * an actor holding the organization_manager seat of a medical
     * building may not correct, void, refund, adjust, issue or record
     * against another doctor money (read-only), consent included. The
     * own clinician row in the clinic stays writable. Unrestricted
     * actors (no building-manager seat here) pass untouched; an
     * unresolvable clinician fails closed for restricted actors.
     */
    private function assert_building_write_gate( int $actor_user_id, int $clinic_id, int $clinician_id, string $scope ): void {
        $consent = new BuildingFinanceConsentService();
        if ( null === $consent->restricted_clinician_ids( $actor_user_id, $clinic_id ) ) {
            return;
        }
        $own = $consent->own_clinician_id_in_clinic( $actor_user_id, $clinic_id );
        if ( $clinician_id > 0 && $clinician_id === $own ) {
            return;
        }
        throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, [ 'scope' => $scope ] );
    }

    /** Durable chain payment -> invoice -> visit -> clinician_id (0 when unresolved). */
    private function clinician_id_for_payment( int $payment_id ): int {
        $payment = $this->payments->find( $payment_id );
        if ( null === $payment ) {
            return 0;
        }
        $invoice = $this->invoices->find( (int) $payment['invoice_id'] );
        if ( null === $invoice ) {
            return 0;
        }
        $visit = $this->visits->find( (int) $invoice['visit_id'] );
        return null === $visit ? 0 : (int) $visit['clinician_id'];
    }

    private function assert_own_invoice( int $actor_user_id, int $invoice_id ): void {
        $invoice = $this->invoices->find( $invoice_id );
        if ( null !== $invoice ) {
            $this->assert_own_money( $actor_user_id, (int) $invoice['visit_id'] );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice_for_update( int $invoice_id ): array {
        $invoice = $this->invoices->findForUpdate( $invoice_id );
        if ( null === $invoice || ! $this->rowBelongsToTrustedClinic( $invoice ) ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404 );
        }

        return $invoice;
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function assert_invoice_open( array $invoice ): void {
        if ( ! in_array( (string) $invoice['status'], [ 'open', 'partial' ], true ) ) {
            throw FinanceException::of(
                'CLINIC_INVOICE_NOT_MODIFIABLE',
                'این فاکتور (' . (string) $invoice['status'] . ') نهایی شده و قابل تغییر نیست',
                409,
                [ 'status' => (string) $invoice['status'] ]
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireOpenInvoiceForUpdate(int $invoiceId): array
    {
        $invoice = $this->invoices->findForUpdate($invoiceId);
        if ($invoice === null || !$this->rowBelongsToTrustedClinic($invoice)) {
            throw FinanceException::of('CLINIC_NOT_FOUND', 'فاکتور یافت نشد', 404);
        }
        if (!in_array((string) $invoice['status'], ['open', 'partial'], true)) {
            throw FinanceException::of(
                'CLINIC_INVOICE_NOT_MODIFIABLE',
                'این فاکتور (' . (string) $invoice['status'] . ') نهایی شده و قابل تغییر نیست',
                409,
                ['status' => (string) $invoice['status']]
            );
        }

        return $invoice;
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function effectiveTotalCents(array $invoice): int
    {
        $adjustments = $this->invoices->adjustmentTotals((int) $invoice['id']);

        return ($this->toMinor((string) $invoice['total']) ?? 0)
            - (int) round((float) $adjustments['credit'])
            + (int) round((float) $adjustments['debit']);
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function applyInvoicePaymentEffect(array $invoice, int $amount, int $actorUserId): void
    {
        $paid = $this->toMinor((string) $invoice['paid_amount']) ?? 0;
        $effectiveTotal = $this->effectiveTotalCents($invoice);

        try {
            $r = InvoiceCalc::applyPayment($effectiveTotal, $paid, $amount);
        } catch (DomainException $e) {
            throw FinanceException::of('CLINIC_OVERPAYMENT', $e->getMessage(), 422);
        }

        $toStatus = InvoiceMachine::create()->machine()->assert((string) $invoice['status'], $r['event'], 'system');

        $this->invoices->update((int) $invoice['id'], [
            'paid_amount' => $this->minorToDb($r['paid']),
            'balance' => $this->minorToDb($r['balance']),
            'status' => $toStatus,
        ]);

        if ($r['event'] === 'pay_full') {
            $this->settleVisitIfAwaitingPayment((int) $invoice['visit_id'], $actorUserId);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array{paid_amount: int, balance: int, status: string}
     */
    private function reverseInvoicePayment(array $invoice, int $amount): array
    {
        $checked = $this->db->is_strict();
        $paid = max(0, ($this->toMinor((string) $invoice['paid_amount']) ?? 0) - $amount);
        $effectiveTotal = $this->effectiveTotalCents($invoice);
        $balance = max(0, $effectiveTotal - $paid);
        $status = $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'open');
        $data = [
            'paid_amount' => $this->minorToDb($paid),
            'balance' => $this->minorToDb($balance),
            'status' => $status,
        ];
        if ($checked) {
            $this->invoices->update_checked((int) $invoice['id'], $data);
        } else {
            $this->invoices->update((int) $invoice['id'], $data);
        }

        return ['paid_amount' => $paid, 'balance' => $balance, 'status' => $status];
    }

    private function settleVisitIfAwaitingPayment(int $visitId, int $actorUserId): void
    {
        $visit = $this->visits->findForUpdate($visitId);
        if ($visit === null || (string) $visit['status'] !== 'awaiting_payment') {
            return;
        }
        try {
            $this->visitService->applyTransition($actorUserId, $visit, 'settled', [], 'system');
        } catch (VisitException $e) {
            error_log( '[CPMS][Finance] settle skipped: ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational boundary log; exception text is NID-digit-masked and no request payload is logged.
        }
    }

    private function unsettleVisitIfPaid( int $visitId, int $actorUserId, bool $failClosed = false ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase helper name (mirrors settleVisitIfAwaitingPayment).
        $visit_id      = $visitId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter name.
        $actor_user_id = $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase parameter name.
        if ( $failClosed && $visit_id <= 0 ) {
            throw new \RuntimeException( 'Invoice has no valid visit for financial unsettlement.' );
        }
        $visit = $this->visits->findForUpdate( $visit_id );
        if ( $visit === null ) {
            if ( $failClosed ) {
                throw new \RuntimeException( 'Visit for financial unsettlement was not read.' );
            }
            return;
        }
        if ( (string) $visit['status'] !== 'paid' ) {
            return;
        }
        if ( $failClosed && !$this->rowBelongsToTrustedClinic( $visit ) ) {
            throw new \RuntimeException( 'Visit for financial unsettlement belongs to another clinic.' );
        }
        try {
            // Only the refund's idempotency transaction opts into checked visit
            // writes. Correction/void retain their established best-effort behavior.
            $this->visitService->applyTransition( $actor_user_id, $visit, 'unsettled', [], 'system', $failClosed ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy property name (mirrors settleVisitIfAwaitingPayment).
        } catch ( VisitException $e ) {
            if ( $failClosed ) {
                throw $e;
            }
            error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational boundary log; exception text is NID-digit-masked and no request payload is logged.
                '[CPMS][Finance] unsettle skipped: ' . NationalIdValidator::redact_digits( $e->getMessage() )
            );
            return;
        }
        if ( $failClosed ) {
            $after = $this->visits->find( $visit_id );
            if ( $after === null || (string) $after['status'] !== 'awaiting_payment' ) {
                throw new \RuntimeException( 'Visit unsettlement was not persisted.' );
            }
        }
    }

    private function lockClinic(int $clinicId): void
    {
        $this->db->fetchRowForUpdate(
            'SELECT id FROM ' . $this->db->table('cpms_clinics') . ' WHERE id = %d LIMIT 1',
            [$clinicId]
        );
    }

    private function trustedClinicId(): int
    {
        try {
            return App::scope()->clinicId;
        } catch (ScopeRequiredException $e) {
            throw FinanceException::of($e->errorCode, $e->getMessage(), $e->httpStatus(), $e->getData());
        }
    }

    private function requireTrustedClinicId(): int
    {
        $scope = ScopeContext::tryGet();
        if ($scope === null || (int) $scope->clinicId <= 0) {
            throw FinanceException::of(
                'CLINIC_SCOPE_REQUIRED',
                'عملیات حساس مالی بدون زمینهٔ کلینیک معتبر مجاز نیست — مطب از شیء هدف استخراج نمی‌شود.',
                400
            );
        }

        return (int) $scope->clinicId;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowBelongsToTrustedClinic(array $row): bool
    {
        return (int) $row['clinic_id'] === $this->requireTrustedClinicId();
    }

    private function toMinor(mixed $value): ?int
    {
        if ( is_int( $value ) ) {
            return $value;
        }
        if ( is_float( $value ) ) {
            if ( ! is_finite( $value ) || abs( $value ) >= (float) PHP_INT_MAX ) {
                return null;
            }

            return $value === floor( $value ) ? (int) $value : null;
        }
        if ( is_string( $value ) ) {
            $candidate = $value;
            if ( preg_match( '/[,\x{066B}\x{066C}]/u', $candidate ) === 1
                || preg_match( '/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $candidate ) === 1
                || preg_match( '/\.[0-9]{3,}/', $candidate ) === 1 ) {
                $candidate = $this->normalize_money_string( $candidate );
                if ( $candidate === null ) {
                    return null;
                }
            }
            if ( is_numeric( $candidate ) ) {
                $f = (float) $candidate;
                if ( ! is_finite( $f ) || abs( $f ) >= (float) PHP_INT_MAX ) {
                    return null;
                }

                return $f === floor( $f ) ? (int) $f : null;
            }
        }

        return null;
    }

    /**
     * CPMS-20261224-162 — server mirror of the browser grouping rule:
     * thousands separators (',' or U+066C) pass only as correct three-digit
     * grouping (lead group 1-3 digits, later groups 3 digits, one separator
     * kind in the integer part); Persian and Arabic-Indic digits fold to
     * ASCII and U+066B reads as '.'. Null for a misplaced separator.
     * CPMS-20261224-164 — a '.' or U+066B followed by three or more digits
     * refuses (null): typed '300.000' reads as a grouping to the user yet
     * lands as 300. Stored DECIMAL(12,2) strings carry two fraction digits
     * and keep parsing through the plain numeric path.
     */
    private function normalize_money_string( string $value ): ?string {
        $value = trim( $value, " \t\r\n" );
        $value = preg_replace_callback(
            '/[\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u',
            static function ( array $matches ): string {
                $code_point = (int) mb_ord( $matches[0], 'UTF-8' );
                $base       = $code_point >= 0x06F0 ? 0x06F0 : 0x0660;

                return (string) ( $code_point - $base );
            },
            $value
        ) ?? $value;
        $value = str_replace( "\u{066B}", '.', $value );
        if ( preg_match( '/\.[0-9]{3,}/', $value ) === 1 ) {
            return null;
        }
        $dot_at    = strpos( $value, '.' );
        $int_part  = false === $dot_at ? $value : substr( $value, 0, $dot_at );
        $frac_part = false === $dot_at ? '' : substr( $value, $dot_at + 1 );
        if ( str_contains( $frac_part, ',' ) || str_contains( $frac_part, "\u{066C}" ) ) {
            return null;
        }
        $has_comma       = str_contains( $int_part, ',' );
        $has_persian_sep = str_contains( $int_part, "\u{066C}" );
        if ( ! $has_comma && ! $has_persian_sep ) {
            return $value;
        }
        if ( $has_comma && $has_persian_sep ) {
            return null;
        }
        $groups = explode( $has_comma ? ',' : "\u{066C}", $int_part );
        foreach ( $groups as $index => $group ) {
            $shape = 0 === $index ? '/^[0-9]{1,3}$/' : '/^[0-9]{3}$/';
            if ( 1 !== preg_match( $shape, $group ) ) {
                return null;
            }
        }

        return implode( '', $groups ) . ( false === $dot_at ? '' : '.' . $frac_part );
    }

    private function toMinorOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->toMinor($value);
    }

    private function minorToDb(int $minor): float
    {
        return (float) $minor;
    }

    /**
     * @return array{0: string, 1: string, 2: float}
     */
    private function validateServiceInput(array $input, ?array $existing): array
    {
        $code = mb_substr(trim((string) ($input['code'] ?? ($existing['code'] ?? ''))), 0, 32);
        $name = mb_substr(trim((string) ($input['name'] ?? ($existing['name'] ?? ''))), 0, 190);
        $price = $this->toMinorOrNull($input['price'] ?? ($existing['price'] ?? null));
        if ($code === '' || $name === '') {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'کد و نام خدمت الزامی است', 422);
        }
        if ($price === null || $price < 0) {
            throw FinanceException::of('CLINIC_VALIDATION_FAILED', 'قیمت خدمت باید عدد صحیح غیرمنفی باشد', 422);
        }

        return [$code, $name, $this->minorToDb($price)];
    }

    private function requireCap( int $wp_user_id, string $cap, string $scope ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy PSR-style method name on this pre-existing service (the whole class is camelCase); renaming one method is an unnecessary cross-cutting churn outside this correction.
        // Clinic-scoped authority is the authoritative gate: an ACTIVE
        // Clinic-local custom role is legitimate authority and can never
        // satisfy a WordPress-GLOBAL capability. When a trusted Clinic scope is
        // already established the scoped engine decides; without one the legacy
        // global check is kept unchanged (the caller then fails the scope
        // requirement exactly as before). Never a widening: every caller still
        // runs authorizeScoped()/the scoped engine for the same capability.
        $scope_context = ScopeContext::tryGet();
        $clinic_id     = $scope_context === null ? 0 : (int) $scope_context->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ClinicScope::$clinicId is the existing published scope API.
        $authorized    = $clinic_id > 0
            ? App::authorization_service()->can( $wp_user_id, $clinic_id, $cap )
            : user_can( $wp_user_id, $cap );
        if ( ! $authorized ) {
            throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, [ 'scope' => $scope ] );
        }
    }

    /**
     * Phase 3 Slice 6A: مجوز Clinic-scoped.
     *
     *  - پیش از هر تراکنش/جهش فراخوانی می‌شود.
     *  - عضویت فعال، deny صریح و suspended را enforce می‌کند.
     *  - در خطا، پیام ماشین‌خوان CLINIC_PERMISSION_DENIED با http مناسب.
     */
    private function authorizeScoped(int $actorUserId, int $clinicId, string $cap, string $scope): void
    {
        if ($actorUserId <= 0 || $clinicId <= 0) {
            throw FinanceException::of('CLINIC_SCOPE_REQUIRED', 'زمینهٔ کلینیک معتبر برای عملیات مالی لازم است', 400, ['scope' => $scope]);
        }
        try {
            App::authorization_service()->authorize($actorUserId, $clinicId, $cap);
        } catch (AuthorizationException $e) {
            $code = $e->getErrorCode();
            $http = $e->getCode() > 0 ? (int) $e->getCode() : 403;
            $message = match ($code) {
                'AUTH_SUSPENDED' => 'عضویت شما در این مطب معلق است.',
                'AUTH_NO_MEMBERSHIP' => 'عضویت فعال در این مطب ندارید.',
                'AUTH_DENIED' => 'دسترسی لازم برای این عملیات مالی را در این مطب ندارید.',
                default => 'دسترسی لازم را ندارید',
            };

            throw FinanceException::of('CLINIC_PERMISSION_DENIED', $message, $http, ['scope' => $scope, 'reason' => $code, 'permission' => $cap]);
        }
    }

    /**
     * 2026-10-15 — شرطِ مالکیتِ تراکنش برای عملیات حساس پرداخت (اصلاح امنیتی).
     *
     * فقط به‌عنوان «شرط افزوده» روی مسیری اجرا می‌شود که موتور مجوزِ کانونی
     * (`requireCap` + `authorizeScoped`) و بررسی‌های کانونیِ scope/404 قبلاً آن را
     * مجاز کرده‌اند؛ بنابراین تقدمِ خطاهای موجود (CLINIC_SCOPE_REQUIRED،
     * CLINIC_NOT_FOUND 404-parity، CLINIC_INVALID_TRANSITION، DENY صریح) دقیقاً
     * بدون تغییر می‌ماند و هیچ ردیف خارج از Clinic در دامنهٔ این بررسی نیست.
     *
     *  - مالکیت فقط از دادهٔ پایدار خوانده می‌شود (`PaymentRepository::owning_clinician_wp_user_id`
     *    روی زنجیرهٔ payment → invoice → visit → clinician) و هرگز از payload/نقش سراسری.
     *  - تقدم موتور مجوز تغییر نمی‌کند؛ شرط مالکیت فقط بر انشعابِ Preset نقش پزشک
     *    اعمال می‌شود (Deny > Grant صریح > Preset > رد پیش‌فرض). یک Grant صریح
     *    عضویت — از جمله واگذاری صریح مدیر کلینیک — مالکیت‌محور نیست.
     *  - نبود/ابهام مالکیت ⇒ fail-closed (owns=false).
     *
     * سند: docs/decisions/2026-10-15-financial-authorization-policy.md
     */
    private function authorize_payment_ownership( int $actor_user_id, int $clinic_id, string $cap, int $payment_id, string $scope ): void {
        if ( $actor_user_id <= 0 || $clinic_id <= 0 ) {
            return;
        }

        $owns_transaction = $this->payments->owning_clinician_wp_user_id( $payment_id, $clinic_id ) === $actor_user_id;

        try {
            App::authorization_service()->authorize_with_ownership( $actor_user_id, $clinic_id, $cap, $owns_transaction );
        } catch ( AuthorizationException $e ) {
            $code    = $e->getErrorCode();
            $http    = $e->getCode() > 0 ? (int) $e->getCode() : 403;
            $message = match ( $code ) {
                'AUTH_SUSPENDED' => 'عضویت شما در این مطب معلق است.',
                'AUTH_NO_MEMBERSHIP' => 'عضویت فعال در این مطب ندارید.',
                'AUTH_OWNERSHIP_REQUIRED' => 'این تراکنش به سرویس شما تعلق ندارد؛ عملیات حساس مالی فقط روی تراکنش‌های خودتان مجاز است.',
                'AUTH_DENIED' => 'دسترسی لازم برای این عملیات مالی را در این مطب ندارید.',
                default => 'دسترسی لازم را ندارید',
            };

            throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', $message, $http, [ 'scope' => $scope, 'reason' => $code, 'permission' => $cap ] );
        }

        $payment = $this->payments->find( $payment_id );
        if ( null !== $payment ) {
            $this->assert_own_invoice( $actor_user_id, (int) $payment['invoice_id'] );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function actor(int $wpUserId): array
    {
        $user = get_userdata($wpUserId);

        return ['wp_user_id' => $wpUserId, 'role' => $user !== false ? ($user->roles[0] ?? 'unknown') : 'unknown'];
    }

    /**
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $invoiceView
     * @return array<string, mixed>
     */
    private function paymentResult(array $payment, array $invoiceView, bool $replay): array
    {
        $result = [
            'payment_id' => (int) ($payment['id'] ?? 0),
            'payment_number' => (string) ($payment['payment_number'] ?? ''),
            'payment' => $this->presentPayment($payment),
            'invoice' => [
                'status' => $invoiceView['status'],
                'balance' => $invoiceView['balance'],
                'paid_amount' => $invoiceView['paid_amount'],
                'invoice_number' => $invoiceView['invoice_number'],
            ],
        ];
        if ($replay) {
            $result['idempotent_replay'] = true;
            $result['code'] = 'CLINIC_IDEMPOTENCY_REPLAY';
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function presentPayment(array $p): array
    {
        $voided_by_id   = isset( $p['voided_by_wp_user_id'] ) ? (int) $p['voided_by_wp_user_id'] : 0;
        $voided_by_name = null;
        if ( $voided_by_id > 0 && function_exists( 'get_userdata' ) ) {
            $voided_by_user = get_userdata( $voided_by_id );
            if ( $voided_by_user !== false ) {
                $voided_by_name = (string) ( $voided_by_user->display_name !== '' ? $voided_by_user->display_name : $voided_by_user->user_login );
            }
        }

        return [
            'id' => (int) ($p['id'] ?? 0),
            'payment_number' => (string) ($p['payment_number'] ?? ''),
            'invoice_id' => (int) ($p['invoice_id'] ?? 0),
            'amount' => (float) ($p['amount'] ?? 0),
            'method' => (string) ($p['method'] ?? ''),
            'transaction_ref' => $p['transaction_ref'] ?? null,
            'status' => (string) ($p['status'] ?? ''),
            'refunded_amount' => (float) ($p['refunded_amount'] ?? 0),
            'paid_at' => (string) ($p['paid_at'] ?? ''),
            'void_reason' => $p['void_reason'] ?? null,
            'voided_at'            => $p['voided_at'] ?? null,
            'voided_by_wp_user_id' => $voided_by_id,
            'voided_by'            => $voided_by_name,
        ];
    }
}
