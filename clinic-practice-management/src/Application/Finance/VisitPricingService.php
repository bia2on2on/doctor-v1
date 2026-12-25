<?php

declare(strict_types=1);

namespace ClinicCore\Application\Finance;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Finance\MoneyInput;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Repository\ClinicianRepository;
use ClinicCore\Infrastructure\Repository\InvoiceRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Repository\PaymentRepository;
use ClinicCore\Infrastructure\Repository\VisitPricingRepository;
use ClinicCore\Infrastructure\Repository\VisitRepository;
use DomainException;
use Throwable;

/**
 * Doctor-managed consultation pricing and draft treatment charges.
 *
 * This is NOT a billing engine: it only owns (a) the doctor's default fee,
 * (b) a per-visit override, (c) draft charge items, and (d) the projection a
 * receptionist reads. Invoice totals/payments/state transitions are produced
 * exclusively by FinanceService + InvoiceCalc + the existing repositories.
 *
 * Four distinct concepts stay distinct in storage and in every response:
 *   default_fee  (per doctor/clinic/location),
 *   snapshot_fee (captured for the Visit at check-in / first draft read),
 *   override_fee (explicit doctor override of that Visit's snapshot),
 *   charges[]    (additional treatment/service items).
 */
final class VisitPricingService {

    public const CURRENCY       = 'IRR';
    public const CURRENCY_LABEL = 'ریال';

    public const CONSULTATION_DESCRIPTION = 'ویزیت و مشاوره';

    /**
     * Auditable fee-snapshot policy (Iran V1).
     *
     * The fee applicable to a Visit is captured when that Visit is established
     * (check-in / walk-in) and, for legacy rows, on the first draft pricing
     * read. It is stored with actor 0 in cpms_visit_consultation_fees. Changing
     * a doctor's default afterwards must never reprice established Visits. An
     * explicit doctor per-visit override replaces the snapshot while billing is
     * still a draft. Once an invoice is finalized, none of these values mutate
     * its persisted lines, totals, or payments.
     */
    public const FEE_SNAPSHOT_POLICY = 'تعرفهٔ هر ویزیت هنگام پذیرش (و برای ویزیت‌های قدیمی، در '
        . 'نخستین خواندنِ پیش‌نویس) ثبت می‌شود؛ تغییر پیش‌فرض پزشک پس از آن، تعرفهٔ ویزیت‌های '
        . 'ثبت‌شده را تغییر نمی‌دهد. اگر ثبت تعرفه هنگام پذیرش ناموفق بماند، هرگز با پیش‌فرضِ بعدی '
        . 'جایگزین نمی‌شود و پزشک باید پیش از صدور فاکتور آن را صریحاً تعیین کند. فاکتورهای نهایی '
        . 'تغییرناپذیرند.';

    private const DOCTOR_CAP = RolesAndCapabilities::CONSULT_COMPLETE;
    private const READ_CAP   = RolesAndCapabilities::INVOICE_READ;
    private const WRITE_CAP  = RolesAndCapabilities::INVOICE_CREATE;

    /**
     * Three-stage license (design §7.3 staff/settings + finance rows).
     * Pricing of a visit is an existing-care finance write (Visit-locked
     * safe-finish lane); the clinic-wide default fee is a settings write.
     */
    private function assert_visit_writable( array $visit ): void {
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert(
            \ClinicCore\Domain\Licensing\LicenseGate::OP_PAYMENT_RECORD,
            \ClinicCore\Domain\Licensing\VisitLicenseContext::from_row( $visit )
        );
        if ( ! $decision->allowed ) {
            \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_PAYMENT_RECORD, 'reason' => $decision->reason, 'visit_id' => (int) ( $visit['id'] ?? 0 ) ] );
            throw FinanceException::of( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازهٔ این عملیات را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند', 503 );
        }
    }

    private function assert_settings_writable(): void {
        $decision = \ClinicCore\Bootstrap\App::licenseGate()->assert( \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE );
        if ( ! $decision->allowed ) {
            \ClinicCore\Bootstrap\App::op()->warning( 'license.blocked', [ 'operation' => \ClinicCore\Domain\Licensing\LicenseGate::OP_SETTINGS_WRITE, 'reason' => $decision->reason ] );
            throw FinanceException::of( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازهٔ این عملیات را نمی‌دهد؛ سوابق قابل مشاهده باقی می‌مانند', 503 );
        }
    }

    public function __construct(
        private readonly CpmsDb $db,
        private readonly VisitPricingRepository $pricing,
        private readonly VisitRepository $visits,
        private readonly InvoiceRepository $invoices,
        private readonly PaymentRepository $payments,
        private readonly ClinicianRepository $clinicians,
        private readonly MembershipRepository $memberships,
        private readonly PatientRepository $patients,
        private readonly AuditLogger $audit
    ) {
    }

    /**
     * Doctor pricing context (read-only projection + UI authority hints).
     *
     * @return array<string, mixed>
     */
    public function context( int $actor_user_id, ?int $location_id = null, ?int $clinician_id = null ): array {
        $ctx    = $this->context_for( $actor_user_id, false );
        $pick   = $this->pricing_target( $ctx, $actor_user_id, $clinician_id );
        $target = $location_id === null ? 0 : $location_id;
        $this->assert_location_allowed( $ctx, $actor_user_id, $target );
        $fee = $pick['clinician'] === null
            ? null
            : $this->pricing->default_fee( $ctx['clinic_id'], (int) $pick['clinician']['id'], $target );

        $answer = [
            'clinic_id'      => $ctx['clinic_id'],
            'clinician_id'   => $pick['clinician'] !== null ? (int) $pick['clinician']['id'] : null,
            'clinician_name' => $pick['clinician'] !== null ? (string) ( $pick['clinician']['full_name'] ?? '' ) : null,
            'location_id'    => $target,
            'default_fee'    => $fee !== null ? (int) $fee['fee'] : null,
            'locations'      => $this->pricing_locations( (int) $ctx['clinic_id'], $actor_user_id ),
            'fee_policy'     => self::FEE_SNAPSHOT_POLICY,
            'currency'       => self::CURRENCY,
            'currency_label' => self::CURRENCY_LABEL,
            'can_edit'       => App::authorization_service()->can( $actor_user_id, $ctx['clinic_id'], self::WRITE_CAP ),
            'max_amount'     => MoneyInput::MAX_AMOUNT,
            'max_quantity'   => MoneyInput::MAX_QUANTITY,
        ];
        // F2: the fee row above may be the clinic-wide fallback for a positive
        // Location (VisitPricingRepository::default_fee() reads location_id IN
        // (0, target)). This flag says whether the number is the target
        // Location's own row, so the screen can label the number truthfully.
        // Additive only: no existing key is renamed or removed.
        $answer['default_fee_is_location_own'] = $fee !== null && $target > 0
            && (int) ( $fee['location_id'] ?? 0 ) === $target;
        if ( ! $pick['doctor'] ) {
            // Staff pick the clinician explicitly; the list is sent to staff only.
            $answer['clinicians'] = $pick['clinicians'];
        }

        return $answer;
    }

    /**
     * Today's visits of the current doctor, or of the staff-selected clinician
     * (server-derived: a doctor is his own clinician).
     *
     * @return array<string, mixed>
     */
    public function visits( int $actor_user_id, ?int $clinician_id = null ): array {
        $ctx     = $this->context_for( $actor_user_id, false );
        $pick    = $this->pricing_target( $ctx, $actor_user_id, $clinician_id );
        $date    = $this->operational_date( $ctx['clinic_id'] );
        $allowed = $this->allowed_locations( $ctx['clinic_id'], $actor_user_id );
        $sources = $pick['clinician'] !== null ? [ $pick['clinician'] ] : $pick['clinicians'];
        $limit   = App::doctor_patient_scope()->clinician_limit( $actor_user_id, $ctx['clinic_id'] );
        if ( null !== $limit ) {
            $sources = array_values( array_filter( $sources, static fn ( array $source ): bool => (int) $source['id'] === $limit ) );
        }
        $visits = [];
        foreach ( $sources as $source ) {
            // F1: a staff list is limited to the (clinician, Location) pairs the
            // write path already requires (staff_can_price_visit /
            // assert_staff_clinician_at_location), so a clinician's Visit at a
            // Location he is not assigned to does not reach a staff screen. The
            // doctor branch keeps the plain grant list untouched.
            $scope = $pick['doctor'] ? $allowed : $this->staff_clinician_locations( $ctx, $actor_user_id, (int) $source['id'] );
            $rows  = $this->pricing->visits_for_doctor( $ctx['clinic_id'], (int) $source['id'], $date, $scope, 100 );
            foreach ( $rows as $row ) {
                $item = [
                    'visit_id'     => (int) $row['id'],
                    'patient_name' => trim( (string) $row['patient_first_name'] . ' ' . (string) $row['patient_last_name'] ),
                    'status'       => (string) $row['status'],
                    'visit_date'   => (string) $row['visit_date'],
                    'location_id'  => (int) $row['location_id'],
                ];
                if ( ! $pick['doctor'] ) {
                    $item['clinician_id']   = (int) $source['id'];
                    $item['clinician_name'] = (string) ( $source['name'] ?? $source['full_name'] ?? '' );
                }
                $visits[] = $item;
            }
        }
        if ( ! $pick['doctor'] ) {
            usort( $visits, static fn ( array $a, array $b ): int => (int) $b['visit_id'] <=> (int) $a['visit_id'] );
        }

        return [
            'date'         => $date,
            'clinician_id' => $pick['clinician'] !== null ? (int) $pick['clinician']['id'] : null,
            'visits'       => $visits,
        ];
    }

    /**
     * Itemized billing projection for a doctor OR receptionist with invoice read.
     * Never mutates; never returns clinical notes or medical records.
     *
     * @return array<string, mixed>
     */
    public function billing_for_visit( int $actor_user_id, int $visit_id ): array {
        $ctx = $this->context_for( $actor_user_id, false );

        return $this->db->transactional(
            function () use ( $ctx, $actor_user_id, $visit_id ): array {
                $visit = $this->visits->findForUpdate( $visit_id );
                if ( $visit === null || (int) $visit['clinic_id'] !== $ctx['clinic_id'] ) {
                    throw FinanceException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
                }
                $this->assert_location_allowed( $ctx, $actor_user_id, (int) ( $visit['location_id'] ?? 0 ), true );
                if ( ! App::doctor_patient_scope()->allows_visit( $actor_user_id, $visit ) ) {
                    throw FinanceException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
                }
                // Compatibility snapshots for legacy draft Visits are writes:
                // serialize them on the same Visit lock as invoice issuance.
                if ( $this->draft_editable( $ctx, $visit )
                    && $this->pricing->visit_fee_row( $visit_id ) === null
                    && ! $this->pricing->fee_snapshot_failed( $visit_id )
                ) {
                    $this->ensure_fee_snapshot( $visit, 'first_pricing_read' );
                }

                return $this->billing_view( $ctx, $actor_user_id, $visit );
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function set_default_fee( int $actor_user_id, ?int $location_id, mixed $amount, ?int $clinician_id = null ): array {
        $this->assert_settings_writable();
        $ctx    = $this->context_for( $actor_user_id, true );
        $pick   = $this->pricing_target( $ctx, $actor_user_id, $clinician_id, true );
        $target = $location_id === null ? 0 : $location_id;
        if ( $pick['clinician'] === null ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'پزشک مورد نظر را انتخاب کنید', 422 );
        }
        $clinician = $pick['clinician'];
        $this->assert_default_fee_target( $ctx, $actor_user_id, $target );
        if ( ! $pick['doctor'] && $target > 0 ) {
            $this->assert_staff_clinician_at_location( $ctx, (int) $clinician['id'], $target );
        }
        $fee = $this->amount( $amount );

        $change = $this->db->transactional(
            function () use ( $ctx, $actor_user_id, $clinician, $clinician_id, $target, $fee ): array {
                // Re-check identity and permission after entering the write transaction.
                $fresh_ctx = $this->context_for( $actor_user_id, true );
                $fresh     = $this->pricing_target( $fresh_ctx, $actor_user_id, $clinician_id );
                if ( $fresh_ctx['clinic_id'] !== $ctx['clinic_id']
                    || (int) ( $fresh['clinician']['id'] ?? 0 ) !== (int) $clinician['id']
                ) {
                    throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی پزشک هنگام تغییر تعرفه تغییر کرده است', 403 );
                }
                $this->assert_default_fee_target( $ctx, $actor_user_id, $target, true );
                $result = $this->pricing->set_default_fee(
                    $ctx['clinic_id'],
                    (int) $clinician['id'],
                    $target,
                    $fee,
                    $actor_user_id
                );
                $this->audit->log(
                    'SETTING_UPDATE',
                    $this->actor( $actor_user_id ),
                    'doctor_consultation_fee',
                    (int) $clinician['id'],
                    null,
                    ['fee' => $result['before'], 'currency' => self::CURRENCY, 'location_id' => $target],
                    ['fee' => $result['after'], 'currency' => self::CURRENCY, 'location_id' => $target],
                    ['op' => 'doctor_default_fee']
                );

                return $result;
            }
        );

        return [
            'clinician_id'   => (int) $clinician['id'],
            'location_id'    => $target,
            'default_fee'    => $change['after'],
            'previous_fee'   => $change['before'],
            'currency'       => self::CURRENCY,
            'currency_label' => self::CURRENCY_LABEL,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function set_visit_consultation_fee( int $actor_user_id, int $visit_id, mixed $amount ): array {
        $ctx = $this->context_for( $actor_user_id, true );
        $fee = $this->amount( $amount );

        $this->db->transactional(
            function () use ( $ctx, $actor_user_id, $visit_id, $fee ): void {
                // Finance writers and invoice issuance acquire locks in this
                // order: Visit first, then finance rows, then the audit row.
                $visit = $this->locked_visit_for_write( $ctx, $actor_user_id, $visit_id );
                $this->assert_visit_writable( $visit );
                $before = $this->pricing->visit_fee_row( $visit_id );
                $this->pricing->set_visit_override( $visit_id, $ctx['clinic_id'], (int) $visit['clinician_id'], $fee, $actor_user_id );
                $this->audit->log(
                    'INVOICE_ADJUST',
                    $this->actor( $actor_user_id ),
                    'visit_consultation_fee',
                    $visit_id,
                    null,
                    ['fee' => $before !== null ? (int) $before['fee'] : null, 'currency' => self::CURRENCY],
                    ['fee' => $fee, 'currency' => self::CURRENCY],
                    ['op' => 'visit_consultation_fee_override', 'clinician_id' => (int) $visit['clinician_id']]
                );
                unset( $visit );
            }
        );

        return $this->billing_view( $ctx, $actor_user_id, $this->require_visit( $ctx, $actor_user_id, $visit_id ) );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function add_charge( int $actor_user_id, int $visit_id, array $input ): array {
        $ctx    = $this->context_for( $actor_user_id, true );
        $fields = $this->charge_input( $input );

        $charge_id = $this->db->transactional(
            function () use ( $ctx, $actor_user_id, $visit_id, $fields ): int {
                $visit = $this->locked_visit_for_write( $ctx, $actor_user_id, $visit_id );
                $this->assert_visit_writable( $visit );
                $id = $this->pricing->insert_charge(
                    [
                        'clinic_id'             => $ctx['clinic_id'],
                        'visit_id'              => $visit_id,
                        'clinician_id'          => (int) $visit['clinician_id'],
                        'description'           => $fields['description'],
                        'unit_amount'           => $fields['amount'],
                        'quantity'              => $fields['quantity'],
                        'note'                  => $fields['note'],
                        'created_by_wp_user_id' => $actor_user_id,
                    ]
                );
                $this->audit->log(
                    'INVOICE_ITEM_CREATE',
                    $this->actor( $actor_user_id ),
                    'visit_charge_item',
                    $id,
                    (int) $visit['patient_id'],
                    null,
                    [
                        'visit_id'    => $visit_id,
                        'description' => $fields['description'],
                        'unit_amount' => $fields['amount'],
                        'quantity'    => $fields['quantity'],
                        'currency'    => self::CURRENCY,
                    ]
                );
                unset( $visit );

                return $id;
            }
        );

        return $this->billing_view( $ctx, $actor_user_id, $this->require_visit( $ctx, $actor_user_id, $visit_id ) ) + ['charge_id' => $charge_id];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update_charge( int $actor_user_id, int $visit_id, int $charge_id, array $input ): array {
        $ctx = $this->context_for( $actor_user_id, true );

        $this->db->transactional(
            function () use ( $ctx, $actor_user_id, $visit_id, $charge_id, $input ): void {
                $visit = $this->locked_visit_for_write( $ctx, $actor_user_id, $visit_id );
                $this->assert_visit_writable( $visit );
                $charge = $this->require_charge( $ctx, $visit_id, $charge_id );
                $fields = $this->charge_input(
                    [
                        'description' => $input['description'] ?? $charge['description'],
                        'amount'      => $input['amount'] ?? ( $input['unit_amount'] ?? $charge['unit_amount'] ),
                        'quantity'    => $input['quantity'] ?? $charge['quantity'],
                        'note'        => array_key_exists( 'note', $input ) ? $input['note'] : $charge['note'],
                    ]
                );
                $this->pricing->update_charge(
                    $charge_id,
                    [
                        'description'           => $fields['description'],
                        'unit_amount'           => $fields['amount'],
                        'quantity'              => $fields['quantity'],
                        'note'                  => $fields['note'],
                        'updated_by_wp_user_id' => $actor_user_id,
                    ]
                );
                $this->audit->log(
                    'INVOICE_ITEM_UPDATE',
                    $this->actor( $actor_user_id ),
                    'visit_charge_item',
                    $charge_id,
                    (int) $visit['patient_id'],
                    [
                        'description' => (string) $charge['description'],
                        'unit_amount' => (int) $charge['unit_amount'],
                        'quantity'    => (float) $charge['quantity'],
                        'note'        => $charge['note'],
                    ],
                    [
                        'description' => $fields['description'],
                        'unit_amount' => $fields['amount'],
                        'quantity'    => $fields['quantity'],
                        'note'        => $fields['note'],
                    ],
                    ['visit_id' => (int) $visit['id'], 'currency' => self::CURRENCY]
                );
                unset( $visit );
            }
        );

        return $this->billing_view( $ctx, $actor_user_id, $this->require_visit( $ctx, $actor_user_id, $visit_id ) );
    }

    /**
     * Soft removal: the row and its audit history survive; settled invoices
     * and recorded payments are never touched.
     *
     * @return array<string, mixed>
     */
    public function remove_charge( int $actor_user_id, int $visit_id, int $charge_id ): array {
        $ctx = $this->context_for( $actor_user_id, true );

        $this->db->transactional(
            function () use ( $ctx, $actor_user_id, $visit_id, $charge_id ): void {
                $visit = $this->locked_visit_for_write( $ctx, $actor_user_id, $visit_id );
                $this->assert_visit_writable( $visit );
                $charge = $this->require_charge( $ctx, $visit_id, $charge_id );
                $this->pricing->update_charge(
                    $charge_id,
                    [
                        'removed_at'            => $this->db->nowUtcSql(),
                        'removed_by_wp_user_id' => $actor_user_id,
                        'updated_by_wp_user_id' => $actor_user_id,
                    ]
                );
                $this->audit->log(
                    'INVOICE_ITEM_REMOVE',
                    $this->actor( $actor_user_id ),
                    'visit_charge_item',
                    $charge_id,
                    (int) $visit['patient_id'],
                    [
                        'description' => (string) $charge['description'],
                        'unit_amount' => (int) $charge['unit_amount'],
                        'quantity'    => (float) $charge['quantity'],
                        'removed_at'  => null,
                    ],
                    ['removed_at' => 'set', 'currency' => self::CURRENCY],
                    ['visit_id' => (int) $visit['id'], 'soft_delete' => true]
                );
                unset( $visit );
            }
        );

        return $this->billing_view( $ctx, $actor_user_id, $this->require_visit( $ctx, $actor_user_id, $visit_id ) );
    }

    /**
     * Build the input items for the EXISTING FinanceService::issueInvoice().
     * Called only by FinanceService::issue_invoice_from_pricing() inside its
     * transaction. No invoice/payment row is written here.
     *
     * @param array<string, mixed> $visit
     * @return array{items: list<array<string, mixed>>, charge_ids: list<int>, clinic_id: int}
     */
    public function build_invoice_items( array $visit ): array {
        $clinic_id = (int) $visit['clinic_id'];
        $visit_id  = (int) $visit['id'];

        // Capture the established Visit's fee before reading draft charges.
        // Invoice lines are built from the snapshot/override, never from a
        // doctor default that may have changed after check-in.
        $fee_row = $this->ensure_fee_snapshot( $visit, 'invoice_issuance' );
        if ( $fee_row === null && $this->pricing->fee_snapshot_failed( $visit_id ) ) {
            throw FinanceException::of(
                'CLINIC_INVOICE_NOT_MODIFIABLE',
                'ثبت تعرفه هنگام پذیرش ناموفق بود؛ پزشک باید پیش از صدور فاکتور تعرفهٔ این ویزیت را صریحاً تعیین کند',
                409,
                ['visit_id' => $visit_id]
            );
        }
        $fee = $fee_row !== null ? (int) $fee_row['fee'] : null;
        if ( $fee !== null && $fee <= 0 ) {
            $fee = null; // no zero-priced consultation line
        }

        $charges = [];
        foreach ( $this->pricing->charges_for_visit( $clinic_id, $visit_id ) as $row ) {
            if ( $row['invoiced_invoice_id'] !== null ) {
                throw FinanceException::of( 'CLINIC_INVOICE_NOT_MODIFIABLE', 'برخی اقلام پیشتر در فاکتور ثبت شدهاند', 409 );
            }
            $charges[] = $row;
        }
        if ( $fee === null && $charges === [] ) {
            throw FinanceException::of(
                'CLINIC_VALIDATION_FAILED',
                'تعرفه پیشفرض ویزیت پزشک تنظیم نشده است؛ ابتدا تعرفه یا خدمت ویزیت را ثبت کنید',
                422,
                ['visit_id' => $visit_id]
            );
        }

        $items      = [];
        $charge_ids = [];
        $total      = 0;
        if ( $fee !== null ) {
            $items[] = ['description' => self::CONSULTATION_DESCRIPTION, 'quantity' => 1, 'unit_price' => $fee];
            $total  += $fee;
        }
        foreach ( $charges as $row ) {
            $quantity     = (float) $row['quantity'];
            $amount       = (int) $row['unit_amount'];
            $items[]      = [
                'description' => (string) $row['description'],
                'quantity'    => $quantity,
                'unit_price'  => $amount,
            ];
            $charge_ids[] = (int) $row['id'];
            $total       += (int) round( $quantity * $amount );
        }
        if ( $total <= 0 || $total > MoneyInput::MAX_TOTAL ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'جمع اقلام فاکتور خارج از محدوده مجاز است', 422 );
        }

        return ['items' => $items, 'charge_ids' => $charge_ids, 'clinic_id' => $clinic_id];
    }

    /**
     * Stamp consumed draft charges with the invoice id (same transaction as
     * issuance) so a charge can never be edited into a settled invoice.
     *
     * @param list<int> $charge_ids
     */
    public function stamp_charges_invoiced( array $charge_ids, int $invoice_id, int $clinic_id ): void {
        $this->pricing->stamp_charges_invoiced( $charge_ids, $invoice_id, $clinic_id );
    }

    /**
     * Iran V1 fee-snapshot hook called inside the atomic check-in/walk-in
     * transaction. Failures are logged by the caller and must not abort the
     * visit; the first draft pricing read is a compatibility backstop.
     *
     * @param array<string, mixed> $visit
     */
    public function snapshot_visit_fee_on_check_in( array $visit ): void {
        $this->ensure_fee_snapshot( $visit, 'check_in' );
    }

    /** Persist a safe marker when the ancillary check-in snapshot could not be saved. */
    public function mark_fee_snapshot_failed( array $visit ): void {
        $visit_id  = (int) ( $visit['id'] ?? 0 );
        $clinic_id = (int) ( $visit['clinic_id'] ?? 0 );
        $this->pricing->mark_fee_snapshot_failed( $visit_id, $clinic_id );
        $this->audit->log(
            'VISIT_FEE_SNAPSHOT_FAILURE',
            ['wp_user_id' => 0, 'role' => 'system'],
            'visit_consultation_fee',
            $visit_id,
            null,
            null,
            ['status' => 'failed', 'currency' => self::CURRENCY],
            ['op' => 'visit_fee_snapshot_failure'],
            $clinic_id
        );
    }

    /**
     * Capture the fee applicable when the Visit was established. The 0 actor
     * marks a system snapshot; a later explicit doctor override replaces it.
     * INSERT IGNORE makes concurrent check-in / first-read paths idempotent.
     *
     * @param array<string, mixed> $visit
     * @return array<string, mixed>|null
     */
    private function ensure_fee_snapshot( array $visit, string $source ): ?array {
        $visit_id = (int) ( $visit['id'] ?? 0 );
        if ( $visit_id <= 0 ) {
            return null;
        }
        $existing = $this->pricing->visit_fee_row( $visit_id );
        if ( $existing !== null ) {
            return $existing;
        }
        if ( $this->pricing->fee_snapshot_failed( $visit_id ) ) {
            return null;
        }
        $clinic_id    = (int) ( $visit['clinic_id'] ?? 0 );
        $clinician_id = (int) ( $visit['clinician_id'] ?? 0 );
        $location_id  = (int) ( $visit['location_id'] ?? 0 );
        if ( $clinic_id <= 0 || $clinician_id <= 0 ) {
            return null;
        }
        $default = $this->pricing->default_fee( $clinic_id, $clinician_id, $location_id );
        $fee     = $default !== null ? (int) $default['fee'] : 0;
        $this->pricing->snapshot_visit_fee( $visit_id, $clinic_id, $clinician_id, $fee );
        $snapshot = $this->pricing->visit_fee_row( $visit_id );
        if ( $snapshot === null ) {
            throw new \RuntimeException( 'Unable to persist the Visit consultation fee snapshot.' );
        }
        $this->audit->log(
            'VISIT_FEE_SNAPSHOT',
            ['wp_user_id' => 0, 'role' => 'system'],
            'visit_consultation_fee',
            $visit_id,
            null,
            null,
            [
                'fee'          => $fee,
                'currency'     => self::CURRENCY,
                'source'       => $source,
                'clinic_id'    => $clinic_id,
                'clinician_id' => $clinician_id,
                'location_id'  => $location_id,
                'default_fee'  => $fee,
            ],
            ['op' => 'visit_fee_snapshot']
        );

        return $snapshot;
    }

    /**
     * Resolve the three fee concepts for the receptionist projection. A system
     * snapshot (actor 0) is not an override; an explicit doctor override is.
     *
     * @param array<string, mixed>      $visit
     * @param array<string, mixed>|null $fee_row
     * @return array{
     *     default_fee: int|null,
     *     override_fee: int|null,
     *     snapshot_fee: int|null,
     *     effective_fee: int|null,
     *     source: string
     * }
     */
    private function fee_components( array $visit, ?array $fee_row, bool $allow_default_fallback = true ): array {
        $clinic_id    = (int) ( $visit['clinic_id'] ?? 0 );
        $clinician_id = (int) ( $visit['clinician_id'] ?? 0 );
        $location_id  = (int) ( $visit['location_id'] ?? 0 );
        $default_row  = $this->pricing->default_fee( $clinic_id, $clinician_id, $location_id );
        $default_fee  = $default_row !== null ? (int) $default_row['fee'] : null;
        $override_fee = null;
        $snapshot_fee = null;
        if ( $fee_row !== null ) {
            if ( (int) ( $fee_row['set_by_wp_user_id'] ?? 0 ) > 0 ) {
                $override_fee = (int) $fee_row['fee'];
            } else {
                $snapshot_fee = (int) $fee_row['fee'];
            }
        }
        $effective = $override_fee ?? $snapshot_fee;
        if ( $effective === null && $allow_default_fallback ) {
            $effective = $default_fee;
        }
        if ( $effective !== null && $effective <= 0 ) {
            $effective = null;
        }
        if ( $override_fee !== null ) {
            $source = 'visit_override';
        } elseif ( $snapshot_fee !== null ) {
            $source = 'checkin_snapshot';
        } elseif ( $default_fee !== null && $allow_default_fallback ) {
            $source = 'doctor_default';
        } else {
            $source = 'unset';
        }

        return [
            'default_fee'   => $default_fee,
            'override_fee'  => $override_fee,
            'snapshot_fee'  => $snapshot_fee,
            'effective_fee' => $effective,
            'source'        => $source,
        ];
    }

    // ================= Helpers =================

    /**
     * @return array{clinic_id: int, organization_id: int|null}
     */
    private function context_for( int $actor_user_id, bool $write ): array {
        $scope = ScopeContext::tryGet();
        if ( $scope === null || $scope->clinicId <= 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- established ClinicScope API.
            throw FinanceException::of( 'CLINIC_SCOPE_REQUIRED', 'زمینهٔ معتبر مطب لازم است', 400 );
        }
        if ( $actor_user_id <= 0 ) {
            throw FinanceException::of( 'CLINIC_UNAUTHORIZED', 'وارد نشده اید', 401 );
        }
        $clinic_id = (int) $scope->clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- established ClinicScope API.
        if ( $this->memberships->find_active( $clinic_id, $actor_user_id ) === null ) {
            throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'عضویت فعالی در این مطب ندارید', 403 );
        }
        $auth = App::authorization_service();
        foreach ( $write ? [self::READ_CAP, self::WRITE_CAP] : [self::READ_CAP] as $cap ) {
            try {
                $auth->authorize( $actor_user_id, $clinic_id, $cap );
            } catch ( AuthorizationException $exception ) {
                throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, ['reason' => $exception->getErrorCode()] );
            }
        }

        return [
            'clinic_id'       => $clinic_id,
            'organization_id' => $scope->organizationId !== null ? (int) $scope->organizationId : null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- established ClinicScope API.
        ];
    }

    /**
     * The actor's OWN clinician row in this Clinic, when he is a doctor there.
     * A staff actor (no clinician profile) answers null and is authorized by
     * the location-assignment rule instead.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @return array<string, mixed>|null
     */
    private function own_clinician( array $ctx, int $actor_user_id ): ?array {
        $clinician = $this->clinicians->find_by_wp_user( $actor_user_id );
        if (
            $clinician === null
            || (int) ( $clinician['is_active'] ?? 0 ) !== 1
            || ! $this->memberships->clinician_participates_in( (int) $clinician['id'], $ctx['clinic_id'] )
            || ! App::authorization_service()->can( $actor_user_id, $ctx['clinic_id'], self::DOCTOR_CAP )
            // A practising manager whose membership already allows pricing keeps the staff scope.
            || ( App::authorization_service()->is_practising_manager( $actor_user_id, $ctx['clinic_id'] )
                && App::authorization_service()->can_from_membership( $actor_user_id, $ctx['clinic_id'], self::WRITE_CAP ) )
        ) {
            return null;
        }

        return $clinician;
    }

    /**
     * The single pricing denial shape: it carries the `doctor_required` reason
     * that the REST controller re-marks as the uniform role 403.
     */
    private function target_denied(): FinanceException {
        return FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'تنظیم تعرفه فقط برای پزشک همان ویزیت مجاز است', 403, [ 'reason' => 'doctor_required' ] );
    }

    /**
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @return array<string, mixed>
     */
    private function require_visit( array $ctx, int $actor_user_id, int $visit_id ): array {
        $visit = $this->visits->find( $visit_id );
        if ( $visit === null || (int) $visit['clinic_id'] !== $ctx['clinic_id'] ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
        }

        return $visit;
    }

    /**
     * Lock the Visit before checking any mutable financial state. All pricing
     * writers use this boundary, matching FinanceService invoice issuance.
     * Caller must already be inside CpmsDb::transactional().
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @return array<string, mixed>
     */
    private function locked_visit_for_write( array $ctx, int $actor_user_id, int $visit_id ): array {
        $visit = $this->visits->findForUpdate( $visit_id );
        if ( $visit === null || (int) $visit['clinic_id'] !== $ctx['clinic_id'] ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
        }
        // Membership/role/scope may have changed while the request waited for
        // the row lock: re-authorize against the trusted clinic now.
        $fresh_ctx = $this->context_for( $actor_user_id, true );
        if ( $fresh_ctx['clinic_id'] !== $ctx['clinic_id'] ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
        }
        $this->authorize_visit_writer( $fresh_ctx, $actor_user_id, $visit );
		// Writers the role check lets through are still held to their own visits.
		if ( ! App::doctor_patient_scope()->allows_visit( $actor_user_id, $visit ) ) {
			throw FinanceException::of( 'CLINIC_NOT_FOUND', 'ویزیت یافت نشد', 404 );
		}
        $this->assert_location_allowed( $ctx, $actor_user_id, (int) ( $visit['location_id'] ?? 0 ), true );
        $this->assert_draft( $ctx, $visit );
        if ( $this->pricing->visit_fee_row( $visit_id ) === null
            && ! $this->pricing->fee_snapshot_failed( $visit_id )
        ) {
            $this->ensure_fee_snapshot( $visit, 'first_pricing_read' );
        }

        return $visit;
    }

    /**
     * Draft-only guard: an active invoice, ANY captured payment, a checked-out
     * /paid Visit, or a charge already stamped into an invoice freezes pricing.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @param array<string, mixed> $visit
     */
    private function assert_draft( array $ctx, array $visit ): void {
        $visit_id = (int) $visit['id'];
        if ( in_array( (string) $visit['status'], ['paid', 'checked_out'], true ) ) {
            throw FinanceException::of( 'CLINIC_INVOICE_NOT_MODIFIABLE', 'ویزیت تسویهشده قابل تغییر نیست', 409 );
        }
        if ( $this->invoices->activeForVisit( $visit_id ) !== null ) {
            throw FinanceException::of( 'CLINIC_INVOICE_NOT_MODIFIABLE', 'فاکتور ویزیت صادر شده است', 409 );
        }
        foreach ( $this->invoices->forVisit( $visit_id ) as $invoice ) {
            foreach ( $this->payments->forInvoice( (int) $invoice['id'] ) as $payment ) {
                if ( (string) $payment['status'] === 'captured' ) {
                    throw FinanceException::of( 'CLINIC_INVOICE_NOT_MODIFIABLE', 'پرداخت ثبتشده قابل تغییر نیست', 409 );
                }
            }
        }
        foreach ( $this->pricing->charges_for_visit( $ctx['clinic_id'], $visit_id, true ) as $charge ) {
            if ( $charge['invoiced_invoice_id'] !== null ) {
                throw FinanceException::of( 'CLINIC_INVOICE_NOT_MODIFIABLE', 'اقلام فاکتورشده قابل تغییر نیستند', 409 );
            }
        }
    }

    /**
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @return array<string, mixed>
     */
    private function require_charge( array $ctx, int $visit_id, int $charge_id ): array {
        $charge = $this->pricing->find_charge( $charge_id );
        if (
            $charge === null
            || (int) $charge['clinic_id'] !== $ctx['clinic_id']
            || (int) $charge['visit_id'] !== $visit_id
            || $charge['removed_at'] !== null
            || $charge['invoiced_invoice_id'] !== null
        ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'قلم خدمت یافت نشد', 404 );
        }

        return $charge;
    }

    /**
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @param array<string, mixed> $visit
     * @return array<string, mixed>
     */
    private function billing_view( array $ctx, int $actor_user_id, array $visit ): array {
        $clinic_id    = $ctx['clinic_id'];
        $visit_id     = (int) $visit['id'];
        $clinician_id = (int) $visit['clinician_id'];
        $location_id  = (int) ( $visit['location_id'] ?? 0 );
        $can_edit     = $this->draft_editable( $ctx, $visit )
            && $this->can_price_visit( $ctx, $actor_user_id, $visit )
            && App::authorization_service()->can( $actor_user_id, $clinic_id, self::WRITE_CAP );
        // Snapshot creation is performed only by a Visit-locked transaction
        // in billing_for_visit(), pricing writes, check-in, or invoice issue.
        $fee_row         = $this->pricing->visit_fee_row( $visit_id );
        $snapshot_failed = $this->pricing->fee_snapshot_failed( $visit_id );
        $fees            = $this->fee_components( $visit, $fee_row, $can_edit && ! $snapshot_failed );
        if ( $snapshot_failed && $fee_row === null ) {
            $fees['source'] = 'snapshot_failed';
        }
        $default_fee  = $fees['default_fee'];
        $override_fee = $fees['override_fee'];
        $effective    = $fees['effective_fee'];

        $charges       = [];
        $charges_total = 0;
        foreach ( $this->pricing->charges_for_visit( $clinic_id, $visit_id ) as $row ) {
            $line           = (int) round( (float) $row['quantity'] * (int) $row['unit_amount'] );
            $charges_total += $line;
            $charges[]      = [
                'id'                  => (int) $row['id'],
                'description'         => (string) $row['description'],
                'unit_amount'         => (int) $row['unit_amount'],
                'quantity'            => (float) $row['quantity'],
                'line_total'          => $line,
                'note'                => $row['note'] !== null ? (string) $row['note'] : null,
                'invoiced_invoice_id' => $row['invoiced_invoice_id'] !== null ? (int) $row['invoiced_invoice_id'] : null,
                'editable'            => $can_edit,
            ];
        }

        $invoice      = $this->invoices->activeForVisit( $visit_id );
        $patient      = $this->patients->find( (int) $visit['patient_id'] );
        $paid         = 0;
        $balance      = 0;
        $status       = 'without_invoice';
        $invoice_view = null;
        if ( $invoice !== null ) {
            $paid         = (int) round( (float) $invoice['paid_amount'] );
            $balance      = (int) round( (float) $invoice['balance'] );
            $status       = (string) $invoice['status'];
            $invoice_view = [
                'id'             => (int) $invoice['id'],
                'invoice_number' => (string) $invoice['invoice_number'],
                'status'         => $status,
                'subtotal'       => (int) round( (float) $invoice['subtotal'] ),
                'total'          => (int) round( (float) $invoice['total'] ),
                'paid_amount'    => $paid,
                'balance'        => $balance,
                'currency'       => (string) $invoice['currency'],
                'currency_label' => self::CURRENCY_LABEL,
                'items'          => array_map(
                    static fn ( array $item ): array => [
						'id'          => (int) $item['id'],
						'description' => (string) $item['description'],
						'quantity'    => (float) $item['quantity'],
						'unit_price'  => (int) round( (float) $item['unit_price'] ),
						'amount'      => (int) round( (float) $item['amount'] ),
                    ],
                    $this->invoices->itemsFor( (int) $invoice['id'] )
                ),
                'payments'       => array_map(
                    static fn ( array $payment ): array => [
						'id'      => (int) $payment['id'],
						'amount'  => (int) round( (float) $payment['amount'] ),
						'method'  => (string) $payment['method'],
						'status'  => (string) $payment['status'],
						'paid_at' => (string) $payment['paid_at'],
                    ],
                    $this->payments->forInvoice( (int) $invoice['id'] )
                ),
            ];
        }

        return [
            'visit_id'             => $visit_id,
            'clinic_id'            => $clinic_id,
            'location_id'          => $location_id,
            'clinician_id'         => $clinician_id,
            'patient_name'         => $patient !== null ? trim( (string) $patient['first_name'] . ' ' . (string) $patient['last_name'] ) : '',
            'visit_status'         => (string) $visit['status'],
            'currency'             => self::CURRENCY,
            'currency_label'       => self::CURRENCY_LABEL,
            'default_fee'          => $default_fee,
            'override_fee'         => $override_fee,
            'snapshot_fee'         => $fees['snapshot_fee'],
            'effective_fee'        => $effective,
            'fee_source'           => $fees['source'],
            'fee_policy'           => self::FEE_SNAPSHOT_POLICY,
            'consultation_label'   => self::CONSULTATION_DESCRIPTION,
            'charges'              => $charges,
            'charges_total'        => $charges_total,
            'expected_total'       => ( $effective ?? 0 ) + $charges_total,
            'editable'             => $can_edit,
            'invoice'              => $invoice_view,
            'paid_amount'          => $paid,
            'remaining_balance'    => $balance,
            'payment_status'       => $status,
            'payment_status_label' => $this->status_label( $status ),
            'can_edit_pricing'     => $can_edit,
        ];
    }

    /**
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @param array<string, mixed> $visit
     */
    private function draft_editable( array $ctx, array $visit ): bool {
        try {
            $this->assert_draft( $ctx, $visit );
        } catch ( FinanceException $exception ) {
            return false;
        }

        return true;
    }

    /**
     * B1 — may this actor price THIS stored Visit? A doctor keeps the today
     * rule (his own clinician owns the Visit); a staff actor is allowed when
     * the Visit clinician is one he may price at the Visit Location.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @param array<string, mixed> $visit
     */
    private function can_price_visit( array $ctx, int $actor_user_id, array $visit ): bool {
        $own = $this->own_clinician( $ctx, $actor_user_id );
        if ( $own !== null ) {
            return (int) $own['id'] === (int) $visit['clinician_id'];
        }

        return $this->staff_can_price_visit( $ctx, $actor_user_id, $visit );
    }

    private function status_label( string $status ): string {
        return match ( $status ) {
            'without_invoice' => 'بدون فاکتور',
            'open'            => 'پرداخت نشده',
            'partial'         => 'پرداخت جزئی',
            'paid'            => 'پرداخت شده',
            'voided'          => 'ابطال شده',
            default           => $status,
        };
    }

    private function amount( mixed $value ): int {
        try {
            return MoneyInput::amount( $value );
        } catch ( DomainException $exception ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'مبلغ باید عدد صحیح غیرمنفی به ریال باشد', 422 );
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{description: string, amount: int, quantity: float, note: string|null}
     */
    private function charge_input( array $input ): array {
        try {
            $description = MoneyInput::text( $input['description'] ?? null, 255 );
            $amount      = MoneyInput::amount( $input['amount'] ?? ( $input['unit_amount'] ?? null ), true );
            $quantity    = MoneyInput::quantity( $input['quantity'] ?? 1 );
            $note        = MoneyInput::text( $input['note'] ?? '', 500, false );
        } catch ( DomainException $exception ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'شرح، مبلغ (ریال) یا تعداد خدمت نامعتبر است', 422 );
        }
        if ( (int) round( $quantity * $amount ) > MoneyInput::MAX_TOTAL ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'مبلغ قلم خدمت خارج از محدوده مجاز است', 422 );
        }

        return ['description' => $description, 'amount' => $amount, 'quantity' => $quantity, 'note' => $note === '' ? null : $note];
    }

    /**
     * @return list<int>|null
     */
    private function allowed_locations( int $clinic_id, int $actor_user_id, bool $for_update = false ): ?array {
        $membership = $this->memberships->find_active( $clinic_id, $actor_user_id, $for_update );
        if ( $membership === null || (string) ( $membership['scope_mode'] ?? 'clinic' ) !== 'location' ) {
            return null;
        }

        return array_values( array_map( 'intval', $this->memberships->location_ids_for( (int) $membership['id'] ) ) );
    }

    /**
     * Active Locations of the trusted Clinic that this actor may target with a
     * doctor default fee — the display source for the pricing Location picker.
     *
     * Location 0 (clinic-wide) is a policy target, not a Location row, so it is
     * never part of this list: the caller renders it as an explicit option.
     * Nothing here authorizes a write; `assert_default_fee_target()` re-checks
     * the submitted target on every save.
     *
     * @return list<array{id: int, name: string}>
     */
    private function pricing_locations( int $clinic_id, int $actor_user_id ): array {
        $allowed = $this->allowed_locations( $clinic_id, $actor_user_id );
        $rows    = $this->db->fetchAll(
            'SELECT id, name FROM ' . $this->db->table( 'cpms_locations' )
            . ' WHERE clinic_id = %d AND is_active = 1 ORDER BY name ASC, id ASC',
            [$clinic_id]
        );
        $out     = [];
        foreach ( $rows as $row ) {
            $id = (int) ( $row['id'] ?? 0 );
            if ( $id <= 0 ) {
                continue;
            }
            if ( $allowed !== null && ! in_array( $id, $allowed, true ) ) {
                continue;
            }
            $out[] = ['id' => $id, 'name' => (string) ( $row['name'] ?? '' )];
        }

        return $out;
    }

    /**
     * Validate the business fee target independently of REST scope parsing.
     * Location 0 is a clinic-wide policy target; positive ids must be active
     * Locations belonging to the trusted Clinic and within the actor's grant.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     */
    private function assert_default_fee_target( array $ctx, int $actor_user_id, int $target, bool $for_update = false ): void {
        if ( $target === 0 ) {
            $this->assert_clinic_wide_pricing_allowed( $ctx, $actor_user_id, $for_update );

            return;
        }
        if ( $target < 0 ) {
            throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'موقعیت تعرفه نامعتبر است', 422 );
        }
        $location = $this->db->fetchRow(
            'SELECT clinic_id, is_active FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE id = %d LIMIT 1',
            [$target]
        );
        if ( $location === null || (int) $location['clinic_id'] !== $ctx['clinic_id'] || (int) $location['is_active'] !== 1 ) {
            throw FinanceException::of( 'CLINIC_NOT_FOUND', 'موقعیت عملیاتی یافت نشد', 404 );
        }
        $this->assert_location_allowed( $ctx, $actor_user_id, $target, $for_update );
    }

    /**
     * Clinic-wide fee defaults affect every Location, so only an explicitly
     * clinic-scoped active membership may change them. A location grant is
     * deliberately insufficient even though Location 0 is a business sentinel.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     */
    private function assert_clinic_wide_pricing_allowed( array $ctx, int $actor_user_id, bool $for_update = false ): void {
        $membership = $this->memberships->find_active( $ctx['clinic_id'], $actor_user_id, $for_update );
        if ( $membership === null || (string) ( $membership['scope_mode'] ?? 'clinic' ) !== 'clinic' ) {
            throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'تعرفهٔ سراسری فقط برای پزشک دارای دسترسی کامل مطب مجاز است', 403 );
        }
    }

    /**
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     */
    private function assert_location_allowed( array $ctx, int $actor_user_id, int $location_id, bool $for_update = false ): void {
        if ( $location_id === 0 ) {
            return; // 0 is a business sentinel; writes authorize it separately.
        }
        $allowed = $this->allowed_locations( $ctx['clinic_id'], $actor_user_id, $for_update );
        if ( $allowed !== null && ! in_array( $location_id, $allowed, true ) ) {
            throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی به این موقعیت عملیاتی ندارید', 403 );
        }
    }

    /**
     * B1 — resolve the clinician a pricing request works with.
     *
     * A doctor stays bound to his own clinician row: the request does not pick
     * another one. A staff actor (no clinician profile) may pick a
     * clinician that is eligible for him at an assigned Location of this Clinic.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @return array{doctor: bool, clinician: array<string, mixed>|null, clinicians: list<array{id: int, name: string}>}
     */
    private function pricing_target( array $ctx, int $actor_user_id, ?int $clinician_id = null, bool $for_write = false ): array {
        $own = $this->own_clinician( $ctx, $actor_user_id );
        if ( $own !== null ) {
            return [ 'doctor' => true, 'clinician' => $own, 'clinicians' => [] ];
        }
        $eligible = $this->staff_clinicians( $ctx, $actor_user_id );
        if ( count( $eligible ) === 0 ) {
            // Fail closed: no clinician is eligible for this actor, so no
            // pricing target exists for him to read or write.
            throw $this->target_denied();
        }
        if ( $clinician_id === null || $clinician_id <= 0 ) {
            if ( count( $eligible ) === 1 ) {
                return [ 'doctor' => false, 'clinician' => $this->staff_clinician_row( $eligible[0] ), 'clinicians' => $eligible ];
            }
            if ( $for_write ) {
                throw FinanceException::of( 'CLINIC_VALIDATION_FAILED', 'پزشک مورد نظر را انتخاب کنید', 422 );
            }

            // A read with no selection answers per eligible clinician.
            return [ 'doctor' => false, 'clinician' => null, 'clinicians' => $eligible ];
        }
        foreach ( $eligible as $row ) {
            if ( (int) $row['id'] === $clinician_id ) {
                return [ 'doctor' => false, 'clinician' => $this->staff_clinician_row( $row ), 'clinicians' => $eligible ];
            }
        }

        throw $this->target_denied();
    }

    /**
     * @param array{id: int, name: string} $row
     * @return array<string, mixed>
     */
    private function staff_clinician_row( array $row ): array {
        return [ 'id' => (int) $row['id'], 'full_name' => (string) $row['name'], 'name' => (string) $row['name'] ];
    }

    /**
     * Clinicians this staff actor may price: eligible at an active Location he
     * may use, one row per clinician.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @return list<array{id: int, name: string}>
     */
    private function staff_clinicians( array $ctx, int $actor_user_id ): array {
        $out = [];
        foreach ( $this->pricing_locations( (int) $ctx['clinic_id'], $actor_user_id ) as $location ) {
            foreach ( $this->memberships->clinicians_at_location( (int) $ctx['clinic_id'], (int) $location['id'] ) as $row ) {
                $id = (int) $row['id'];
                if ( $id <= 0 || isset( $out[ $id ] ) ) {
                    continue;
                }
                $out[ $id ] = [ 'id' => $id, 'name' => (string) $row['name'] ];
            }
        }
        ksort( $out );

        return array_values( $out );
    }

    /**
     * Locations where a staff-priced clinician may be LISTED: the Locations the
     * actor may target, intersected with the Locations holding a
     * (clinician, Location) assignment row for that clinician. It is the same
     * pair rule assert_staff_clinician_at_location() applies to writes, reusing
     * membership helpers only — no new SQL statement.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @return list<int>
     */
    private function staff_clinician_locations( array $ctx, int $actor_user_id, int $clinician_id ): array {
        if ( $clinician_id <= 0 ) {
            return [];
        }
        $out = [];
        foreach ( $this->pricing_locations( (int) $ctx['clinic_id'], $actor_user_id ) as $location ) {
            $location_id = (int) $location['id'];
            foreach ( $this->memberships->clinicians_at_location( (int) $ctx['clinic_id'], $location_id, $clinician_id, 1 ) as $row ) {
                if ( (int) $row['id'] === $clinician_id ) {
                    $out[] = $location_id;

                    break;
                }
            }
        }

        return $out;
    }

    /**
     * One (clinician, Location) pair for a staff write: the pair must both be
     * in this Clinic's active set and inside the actor's Location grant.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     */
    private function assert_staff_clinician_at_location( array $ctx, int $clinician_id, int $location_id ): void {
        if ( $clinician_id <= 0 || $location_id <= 0 ) {
            throw $this->target_denied();
        }
        foreach ( $this->memberships->clinicians_at_location( (int) $ctx['clinic_id'], $location_id, $clinician_id, 1 ) as $row ) {
            if ( (int) $row['id'] === $clinician_id ) {
                return;
            }
        }

        throw $this->target_denied();
    }

    /**
     * Store-side authorization for one stored Visit: the clinician and the
     * Location are read from the row, so a request body does not widen them.
     *
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @param array<string, mixed> $visit
     */
    private function staff_can_price_visit( array $ctx, int $actor_user_id, array $visit ): bool {
        $clinician_id = (int) ( $visit['clinician_id'] ?? 0 );
        $location_id  = (int) ( $visit['location_id'] ?? 0 );
        if ( $clinician_id <= 0 ) {
            return false;
        }
        if ( $location_id > 0 ) {
            $allowed = $this->allowed_locations( (int) $ctx['clinic_id'], $actor_user_id );
            if ( $allowed !== null && ! in_array( $location_id, $allowed, true ) ) {
                return false;
            }
            foreach ( $this->memberships->clinicians_at_location( (int) $ctx['clinic_id'], $location_id, $clinician_id, 1 ) as $row ) {
                return (int) $row['id'] === $clinician_id;
            }

            return false;
        }
        foreach ( $this->staff_clinicians( $ctx, $actor_user_id ) as $row ) {
            if ( (int) $row['id'] === $clinician_id ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{clinic_id: int, organization_id: int|null} $ctx
     * @param array<string, mixed> $visit
     */
    private function authorize_visit_writer( array $ctx, int $actor_user_id, array $visit ): void {
        $own = $this->own_clinician( $ctx, $actor_user_id );
        if ( $own !== null ) {
            if ( (int) $visit['clinician_id'] !== (int) $own['id'] ) {
                throw FinanceException::of( 'CLINIC_PERMISSION_DENIED', 'این ویزیت به پزشک جاری تعلق ندارد', 403 );
            }

            return;
        }
        if ( ! $this->staff_can_price_visit( $ctx, $actor_user_id, $visit ) ) {
            throw $this->target_denied();
        }
    }

    private function operational_date( int $clinic_id ): string {
        $timezone = (string) $this->db->fetchValue(
            'SELECT timezone FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d',
            [$clinic_id]
        );
        try {
            $zone = new \DateTimeZone( $timezone !== '' ? $timezone : 'Asia/Tehran' );
        } catch ( Throwable ) {
            $zone = new \DateTimeZone( 'Asia/Tehran' );
        }

        return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
    }

    /**
     * @return array{wp_user_id: int, role: string}
     */
    private function actor( int $user_id ): array {
        $role = 'unknown';
        if ( function_exists( 'get_userdata' ) ) {
            $user = get_userdata( $user_id );
            if ( $user !== false && $user !== null ) {
                $role = (string) ( $user->roles[0] ?? 'unknown' );
            }
        }

        return ['wp_user_id' => $user_id, 'role' => $role];
    }
}
