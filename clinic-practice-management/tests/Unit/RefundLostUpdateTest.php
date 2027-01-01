<?php

declare(strict_types=1);

/*
 * B1 — FinanceService::refundPayment lost-update regression test (pure Unit, no WP).
 *
 * The production code reads `refunded_amount` BEFORE opening the transaction
 * (FinanceService.php, refundPayment) and computes the new total from that stale
 * value inside the transaction, so two interleaved refunds on one payment can
 * overwrite each other / bypass the `refund <= amount - refunded` guard
 * (docs/state-machines/payment.md P3).
 *
 * Real parallelism is impossible in a single-threaded PHPUnit process, so the
 * interleaving is simulated deterministically: the fake wpdb fires a hook when
 * refund A takes its row lock (SELECT ... FOR UPDATE) and runs refund B to
 * completion at exactly that point — i.e. both refunds have already performed
 * their pre-transaction read when the first write happens.
 */

namespace {
    if (!defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }
    if (!defined('OBJECT')) {
        define('OBJECT', 'OBJECT');
    }

    if (!class_exists('wpdb')) {
        /**
         * Minimal in-memory wpdb fake: only the query shapes used by
         * FinanceService::refundPayment and its authorization/audit path.
         */
        class wpdb
        {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public int $insert_id = 0;
            public bool $suppress_errors = false;

            /** Simulate an insert that reports no row without a SQL error. */
            public bool $silentHistoryInsertFailure = false;

            /** @var array<string, list<array<string, mixed>>> */
            public array $tables = [];

            /** @var null|callable(string, wpdb): void */
            public $hook = null;

            /** @var list<array{tables: array<string, mixed>, insert_id: int}> */
            private array $transactionSnapshots = [];

            /** @var list<array<string, mixed>>|null */
            public ?array $nextRows = null;

            public function suppress_errors($suppress = true)
            {
                $had = $this->suppress_errors;
                $this->suppress_errors = (bool) $suppress;

                return $had;
            }

            public function prepare($sql, ...$args)
            {
                $i = 0;

                return preg_replace_callback(
                    '/%[dsf]/',
                    static function (array $m) use (&$i, $args): string {
                        $v = $args[$i++] ?? null;
                        if ($m[0] === '%d') {
                            return (string) (int) $v;
                        }
                        if ($m[0] === '%f') {
                            return (string) (float) $v;
                        }

                        return "'" . addslashes((string) $v) . "'";
                    },
                    (string) $sql
                );
            }

            private function dispatch(string $sql): void
            {
                $this->last_error = '';
                if ($this->hook !== null) {
                    ($this->hook)($sql, $this);
                }
            }

            private function rowById(string $table, int $id): ?array
            {
                foreach ($this->tables[$table] ?? [] as $row) {
                    if ((int) ($row['id'] ?? 0) === $id) {
                        return $row;
                    }
                }

                return null;
            }

            public function get_row($sql, $output = ARRAY_A)
            {
                $this->dispatch((string) $sql);
                $sql = (string) $sql;

                if (preg_match('/FROM\s+(wp_cpms_payments)\s+WHERE\s+id\s*=\s*(\d+)/', $sql, $m)) {
                    return $this->rowById($m[1], (int) $m[2]);
                }
                if (preg_match('/FROM\s+(wp_cpms_invoices)\s+WHERE\s+id\s*=\s*(\d+)/', $sql, $m)) {
                    return $this->rowById($m[1], (int) $m[2]);
                }
                if (preg_match('/FROM\s+(wp_cpms_visits)\s+WHERE\s+id\s*=\s*(\d+)/', $sql, $m)) {
                    return $this->rowById($m[1], (int) $m[2]);
                }
                if (str_contains($sql, 'SELECT timezone FROM wp_cpms_clinics')) {
                    return ['timezone' => ($this->tables['wp_cpms_clinics'][0]['timezone'] ?? null)];
                }
                if (str_contains($sql, 'FROM wp_cpms_clinics')) {
                    return $this->tables['wp_cpms_clinics'][0] ?? null;
                }
                if (preg_match('/clinic_id\s*=\s*(\d+)/', $sql, $cm)
                    && preg_match('/wp_user_id\s*=\s*(\d+)/', $sql, $um)
                    && str_contains($sql, 'cpms_clinic_memberships')) {
                    $m = [0 => '', 1 => $cm[1], 2 => $um[1]];
                    $activeOnly = str_contains($sql, "status = 'active'");
                    foreach ($this->tables['wp_cpms_clinic_memberships'] ?? [] as $row) {
                        if ((int) $row['clinic_id'] === (int) $m[1] && (int) $row['wp_user_id'] === (int) $m[2]
                            && (!$activeOnly || $row['status'] === 'active')) {
                            return $row;
                        }
                    }

                    return null;
                }
                if (str_contains($sql, 'SELECT cli.wp_user_id FROM')) {
                    if (preg_match('/pay\\.id\\s*=\\s*(\\d+)/', $sql, $m)
                        && isset($this->tables['__owning_clinicians'][(int) $m[1]])
                    ) {
                        return ['wp_user_id' => $this->tables['__owning_clinicians'][(int) $m[1]]];
                    }

                    return ['wp_user_id' => $this->tables['__owning_clinician'] ?? null];
                }
                if (str_contains($sql, 'COUNT(*) AS n, MIN(id) AS min_id, MAX(id) AS max_id')) {
                    $clinicians = array_values(array_filter(
                        $this->tables['wp_cpms_clinicians'] ?? [],
                        fn (array $row): bool => (int) ($row['wp_user_id'] ?? 0) === \ClinicCore\Tests\Unit\RefundLostUpdateTest::ACTOR && (int) ($row['is_active'] ?? 0) === 1
                    ));
                    $ids = array_map(static fn (array $row): int => (int) $row['id'], $clinicians);

                    return ['n' => count($ids), 'min_id' => $ids === [] ? null : min($ids), 'max_id' => $ids === [] ? null : max($ids)];
                }
                if (preg_match('/SELECT id FROM wp_cpms_clinicians WHERE wp_user_id = (\d+)/', $sql, $m)) {
                    foreach ($this->tables['wp_cpms_clinicians'] ?? [] as $row) {
                        if ((int) $row['wp_user_id'] === (int) $m[1]) {
                            return ['id' => $row['id']];
                        }
                    }

                    return null;
                }
                if (str_contains($sql, 'FROM wp_cpms_clinicians')) {
                    return ['found' => 0];
                }
                if (str_contains($sql, 'FROM wp_cpms_audit_seq')) {
                    return $this->rowById('wp_cpms_audit_seq', 1);
                }
                if (preg_match('/wp_cpms_refunds.*idempotency_key\s*=\s*\'([^\']+)\'/s', $sql, $m)) {
                    preg_match('/clinic_id\s*=\s*(\d+)/', $sql, $cm);
                    $clinicId = isset($cm[1]) ? (int) $cm[1] : 1;
                    foreach ($this->tables['wp_cpms_refunds'] ?? [] as $row) {
                        if ((int) $row['clinic_id'] === $clinicId && $row['idempotency_key'] === $m[1]) {
                            return $row;
                        }
                    }

                    return null;
                }
                if (str_contains($sql, 'FROM wp_cpms_refunds') && str_contains($sql, 'FOR UPDATE')) {
                    return $this->tables['wp_cpms_refunds'][0] ?? null;
                }
                if (preg_match('/SELECT\s+row_hash\s+FROM\s+(wp_cpms_audit_logs)\s+ORDER\s+BY\s+id\s+DESC/', $sql)) {
                    $logs = $this->tables['wp_cpms_audit_logs'] ?? [];
                    $last = $logs === [] ? null : $logs[count($logs) - 1];

                    return $last === null ? null : ['row_hash' => $last['row_hash']];
                }
                if (str_contains($sql, 'cpms_payment_adjustments')) {
                    return ['credit' => 0, 'debit' => 0];
                }
                if (str_contains($sql, 'FROM wp_cpms_refunds')) {
                    return $this->tables['wp_cpms_refunds'][0] ?? null;
                }

                return null;
            }

            public function get_results($sql, $output = ARRAY_A)
            {
                $this->dispatch((string) $sql);
                $sql = (string) $sql;
                if ($this->nextRows !== null) {
                    $rows = $this->nextRows;
                    $this->nextRows = null;

                    return $rows;
                }

                if (str_contains($sql, 'FROM wp_cpms_payment_adjustments') && str_contains($sql, 'COALESCE(SUM')) {
                    return [['credit' => 0, 'debit' => 0]];
                }
                if (str_contains($sql, 'FROM wp_cpms_membership_capabilities')
                    && preg_match('/membership_id\s*=\s*(\d+)/', $sql, $m)) {
                    $out = [];
                    foreach ($this->tables['wp_cpms_membership_capabilities'] ?? [] as $row) {
                        if ((int) $row['membership_id'] === (int) $m[1]) {
                            $out[] = ['capability' => $row['capability'], 'effect' => $row['effect']];
                        }
                    }

                    return $out;
                }
                if (preg_match('/FROM\s+(wp_cpms_payments)\s+WHERE\s+id\s*=\s*(\d+)/', $sql, $m)) {
                    $row = $this->rowById($m[1], (int) $m[2]);

                    return $row === null ? [] : [$row];
                }
                if (preg_match('/FROM\s+(wp_cpms_invoices)\s+WHERE\s+id\s*=\s*(\d+)/', $sql, $m)) {
                    $row = $this->rowById($m[1], (int) $m[2]);

                    return $row === null ? [] : [$row];
                }
                if (preg_match('/FROM\s+(wp_cpms_visits)\s+WHERE\s+id\s*=\s*(\d+)/', $sql, $m)) {
                    $row = $this->rowById($m[1], (int) $m[2]);

                    return $row === null ? [] : [$row];
                }
                if (str_contains($sql, 'FROM wp_cpms_refunds')) {
                    $out = $this->tables['wp_cpms_refunds'] ?? [];
                    if (preg_match('/idempotency_key\s*=\s*\'([^\']+)\'/', $sql, $m)) {
                        $out = array_values(array_filter($out, static fn (array $row): bool => $row['idempotency_key'] === $m[1]));
                    }
                    if (preg_match('/WHERE\s+id\s*=\s*(\d+)/', $sql, $m)) {
                        $out = array_values(array_filter($out, static fn (array $row): bool => (int) $row['id'] === (int) $m[1]));
                    }

                    return $out;
                }
                if (preg_match('/FROM\s+(wp_cpms_invoice_items)\s+WHERE\s+invoice_id\s*=\s*(\d+)/', $sql, $m)) {
                    $out = [];
                    foreach ($this->tables['wp_cpms_invoice_items'] ?? [] as $row) {
                        if ((int) $row['invoice_id'] === (int) $m[1]) {
                            $out[] = $row;
                        }
                    }

                    return $out;
                }
                if (preg_match('/FROM\s+(wp_cpms_payments)\s+WHERE\s+invoice_id\s*=\s*(\d+)/', $sql, $m)) {
                    $out = [];
                    foreach ($this->tables['wp_cpms_payments'] ?? [] as $row) {
                        if ((int) $row['invoice_id'] === (int) $m[2]) {
                            $out[] = $row;
                        }
                    }

                    return $out;
                }

                return [];
            }

            public function get_var($sql)
            {
                $row = $this->get_row($sql);

                return $row === null ? null : reset($row);
            }

            public function query($sql)
            {
                $this->dispatch((string) $sql);
                $sql = (string) $sql;
                if (preg_match('/\bSTART TRANSACTION\b/i', $sql)) {
                    $this->transactionSnapshots[] = [
                        'tables' => $this->tables,
                        'insert_id' => $this->insert_id,
                    ];

                    return 1;
                }
                if (preg_match('/\bCOMMIT\b/i', $sql)) {
                    array_pop($this->transactionSnapshots);

                    return 1;
                }
                if (preg_match('/\bROLLBACK\b/i', $sql)) {
                    $snapshot = array_pop($this->transactionSnapshots);
                    if ($snapshot !== null) {
                        $this->tables = $snapshot['tables'];
                        $this->insert_id = $snapshot['insert_id'];
                    }

                    return 1;
                }
                if (preg_match('/\b(SAVEPOINT|RELEASE)\b/i', $sql)) {
                    return 1;
                }
                if (preg_match('/UPDATE\s+(wp_cpms_audit_seq)\s+SET/i', $sql)) {
                    return 1;
                }

                return 0;
            }

            public function insert($table, $data, $format = null)
            {
                $this->dispatch('INSERT INTO ' . $table);
                if ($table === 'wp_cpms_visit_status_history' && $this->silentHistoryInsertFailure) {
                    // Keep both last_error and insert_id unchanged. A checked
                    // caller must use the insert result, not a stale id.
                    return false;
                }
                $rows = $this->tables[$table] ?? [];
                $key = $data['idempotency_key'] ?? '';
                if ($table === 'wp_cpms_refunds' && $key !== '') {
                    foreach ($rows as $row) {
                        if ((string) ($row['clinic_id'] ?? '') === (string) ($data['clinic_id'] ?? '')
                            && (string) $row['idempotency_key'] === $key
                        ) {
                            $this->last_error = "Duplicate entry '" . $key . "' for key 'u_refund_clinic_key'";

                            return false;
                        }
                    }
                }
                $data['id'] = count($rows) + 1;
                $rows[] = $data;
                $this->tables[$table] = $rows;
                $this->insert_id = (int) $data['id'];

                return 1;
            }

            public function update($table, $data, $where, $format = null, $where_format = null)
            {
                $this->dispatch('UPDATE ' . $table);
                $affected = 0;
                foreach ($this->tables[$table] ?? [] as $i => $row) {
                    $match = true;
                    foreach ($where as $k => $v) {
                        if ((string) ($row[$k] ?? '') !== (string) $v) {
                            $match = false;
                            break;
                        }
                    }
                    if ($match) {
                        $this->tables[$table][$i] = array_merge($row, $data);
                        ++$affected;
                    }
                }

                return $affected;
            }

            public function delete($table, $where, $format = null)
            {
                $this->tables[$table] = array_values(array_filter(
                    $this->tables[$table] ?? [],
                    static fn (array $row): bool => (int) ($row['id'] ?? 0) !== (int) ($where['id'] ?? 0)
                ));

                return 1;
            }
        }
    }

    if (!function_exists('get_userdata')) {
        function get_userdata($id)
        {
            return (object) [
                'ID' => (int) $id,
                'roles' => ['cpms_doctor'],
                'display_name' => 'Test Doctor ' . (int) $id,
                'user_login' => 'doctor_' . (int) $id,
            ];
        }
    }
}

namespace ClinicCore\Tests\Unit {

    use ClinicCore\Application\Finance\FinanceException;
    use ClinicCore\Application\Finance\FinanceService;
    use ClinicCore\Application\Scope\ClinicScope;
    use ClinicCore\Application\Scope\ScopeContext;
    use ClinicCore\Bootstrap\App;
    use ClinicCore\Infrastructure\Audit\AuditLogger;
    use ClinicCore\Infrastructure\Db\CpmsDb;
    use ClinicCore\Infrastructure\Logging\OpLogger;
    use ClinicCore\Infrastructure\Repository\InvoiceRepository;
    use ClinicCore\Infrastructure\Repository\PatientRepository;
    use ClinicCore\Infrastructure\Repository\PaymentRepository;
    use ClinicCore\Infrastructure\Repository\RefundRepository;
    use ClinicCore\Infrastructure\Repository\ServiceRepository;
    use ClinicCore\Infrastructure\Repository\VisitRepository;
    use ClinicCore\Application\Finance\VisitPricingService;
    use ClinicCore\Application\Visits\VisitService;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\TestCase;

    final class RefundLostUpdateTest extends TestCase
    {
        public const ACTOR = 7;
        private const PAYMENT_ID = 5;
        private const INVOICE_ID = 9;
        private const CAPTURED = 100;

        private \wpdb $fake;
        private CpmsDb $db;
        private FinanceService $service;

        private static function key(string $name): string
        {
            return '00000000-0000-4000-8000-' . substr(hash('sha256', $name), 0, 12);
        }

        /** @return array<string, array{string}> */
        public static function refundWriteFailures(): array
        {
            return [
                'claim insert' => ['claim'],
                'payment lock read' => ['payment_lock'],
                'invoice lock read' => ['invoice_lock'],
                'payment update' => ['payment_update'],
                'invoice update' => ['invoice_update'],
                'audit insert' => ['audit_insert'],
                'audit guard update' => ['audit_guard'],
                'response snapshot' => ['snapshot'],
            ];
        }

        /** @return array<string, array{mixed}> */
        public static function invalidRefundReasons(): array
        {
            return [
                'missing' => [null],
                'boolean' => [true],
                'array' => [['reason']],
                'invalid UTF-8' => ["\xB1\x31"],
                'leading control' => ["\nدلیل"],
                'trailing control' => ["دلیل\t"],
                'zero width space' => ["\u{200B}دلیل"],
                'ZWJ' => ["\u{200D}"],
                'ZWNJ only' => ["\u{200C}"],
                'too long' => [str_repeat('ا', 256)],
            ];
        }

        /** @return array<string, array{string}> */
        public static function storedPaymentAuthorizationCases(): array
        {
            return [
                'stored payment is not owned by the actor' => [8, 'CLINIC_PERMISSION_DENIED', 403],
                'stored payment is owned by the actor' => [self::ACTOR, 'CLINIC_IDEMPOTENCY_KEY_REUSED', 422],
            ];
        }

        public static function visitWriteFailures(): array
        {
            return [
                'missing visit update row' => ['visit_update_missing'],
                'visit update SQL error' => ['visit_update_error'],
                'silent history insert' => ['visit_history'],
            ];
        }

        /** @return array<string, array{mixed}> */
        public static function invalidInvoicePaidAmounts(): array
        {
            return [
                'refund exceeds invoice paid amount' => [50.0],
                'malformed invoice paid amount' => ['not-a-number'],
            ];
        }

        /** @return array<string, array{array{status: string, refunded_amount: mixed}}> */
        public static function refundReceiptEvidence(): array
        {
            return [
                'partial refund' => [['status' => 'captured', 'refunded_amount' => 40.0]],
                'full refund' => [['status' => 'refunded', 'refunded_amount' => 100.0]],
                'malformed refund' => [['status' => 'captured', 'refunded_amount' => 'not-a-number']],
            ];
        }

        /** @return array<string, array{string, mixed}> */
        public static function malformedRefundWriteCases(): array
        {
            $cases = [];
            $amounts = [
                'unparseable' => 'not-a-number',
                'negative' => '-1',
                'null' => null,
                'boolean' => true,
                'array' => [],
                'overflow' => '18446744073709555712',
            ];
            foreach (['refundPayment', 'correctPayment', 'voidPayment', 'voidPaymentByCorrection'] as $operation) {
                foreach ($amounts as $label => $amount) {
                    $cases[$operation . ' / ' . $label] = [$operation, $amount];
                }
            }

            return $cases;
        }

        protected function setUp(): void
        {
            parent::setUp();
            $this->fake = new \wpdb();
            $now = gmdate('Y-m-d H:i:s') . '.000';
            $this->fake->tables = [
                'wp_cpms_clinic_memberships' => [
                    ['id' => 1, 'clinic_id' => 1, 'wp_user_id' => self::ACTOR, 'status' => 'active', 'role_key' => 'cpms_doctor'],
                ],
                'wp_cpms_membership_capabilities' => [],
                'wp_cpms_payments' => [
                    [
                        'id' => self::PAYMENT_ID, 'clinic_id' => 1, 'invoice_id' => self::INVOICE_ID,
                        'payment_number' => 'PAY-260106-0001', 'amount' => (float) self::CAPTURED,
                        'method' => 'cash', 'transaction_ref' => null, 'status' => 'captured',
                        'refunded_amount' => 0.0, 'paid_at' => $now, 'void_reason' => null,
                        'voided_at' => null, 'voided_by_wp_user_id' => null, 'patient_id' => 3,
                        'idempotency_key' => 'k1', 'created_at' => $now,
                    ],
                ],
                'wp_cpms_invoices' => [
                    [
                        'id' => self::INVOICE_ID, 'clinic_id' => 1, 'visit_id' => 2, 'patient_id' => 3,
                        'location_id' => null, 'status' => 'paid', 'subtotal' => (float) self::CAPTURED,
                        'discount' => 0.0, 'tax' => 0.0, 'total' => (float) self::CAPTURED,
                        'paid_amount' => (float) self::CAPTURED, 'balance' => 0.0, 'currency' => 'IRR',
                        'invoice_number' => 'INV-260106-0001', 'void_reason' => null, 'created_at' => $now,
                    ],
                ],
                'wp_cpms_invoice_items' => [],
                'wp_cpms_clinics' => [
                    ['id' => 1, 'timezone' => 'UTC'],
                ],
                'wp_cpms_visits' => [[
                    'id' => 2,
                    'clinic_id' => 1,
                    'status' => 'awaiting_payment',
                    'active' => 1,
                    'patient_id' => 3,
                    'clinician_id' => 8,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                'wp_cpms_visit_status_history' => [],
                'wp_cpms_refunds' => [],
                'wp_cpms_payment_adjustments' => [],
                'wp_cpms_audit_seq' => [['id' => 1, 'last_audit_id' => 0, 'updated_at' => $now]],
                'wp_cpms_audit_logs' => [],
                'wp_cpms_operational_logs' => [],
                '__owning_clinician' => self::ACTOR,
            ];
            // tables entry '__owning_clinician' holds a scalar, not rows — keep it out of row scans.
            $this->fake->tables['__owning_clinician'] = self::ACTOR;

            global $wpdb;
            $wpdb = $this->fake;

            $db = $this->db = new CpmsDb($this->fake);
            $reset = new \ReflectionProperty(App::class, 'db');
            $reset->setValue(null, null);

            ScopeContext::set(ClinicScope::forClinic(1));

            $dummy = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $this->service = new FinanceService(
                $db,
                $dummy(ServiceRepository::class),
                new InvoiceRepository($db),
                new PaymentRepository($db),
                new VisitRepository($db),
                $dummy(VisitService::class),
                $dummy(PatientRepository::class),
                new AuditLogger($db, new OpLogger($db)),
                $dummy(VisitPricingService::class),
                new RefundRepository($db)
            );
        }

        protected function tearDown(): void
        {
            $this->fake->tables['wp_cpms_clinicians'] = [];
            ScopeContext::clear();
            $this->fake->hook = null;
            parent::tearDown();
        }

        private function refundedAmount(): float
        {
            return (float) $this->fake->tables['wp_cpms_payments'][0]['refunded_amount'];
        }

        private function invoicePaid(): float
        {
            return (float) $this->fake->tables['wp_cpms_invoices'][0]['paid_amount'];
        }

        private function serviceWithPaidVisit(): FinanceService
        {
            $this->fake->tables['wp_cpms_clinicians'] = [[
                'id' => 8, 'clinic_id' => 1, 'wp_user_id' => self::ACTOR, 'is_active' => 1,
            ]];
            $this->fake->tables['wp_cpms_visits'][0]['status'] = 'paid';
            $gate = new class() implements \ClinicCore\Domain\Licensing\LicenseGate {
                public function assert(string $operation, array $context = []): \ClinicCore\Domain\Licensing\LicenseDecision
                {
                    return \ClinicCore\Domain\Licensing\LicenseDecision::allow();
                }

                public function state(): string
                {
                    return 'active';
                }

                public function isReadOnly(): bool
                {
                    return false;
                }
            };
            $dummy = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $visitService = new VisitService(
                $this->db,
                new VisitRepository($this->db),
                $dummy(\ClinicCore\Infrastructure\Repository\AppointmentRepository::class),
                $dummy(\ClinicCore\Settings\SettingsFactory::class),
                new AuditLogger($this->db, new OpLogger($this->db)),
                $gate,
                null,
                static fn (int $clinicId): mixed => null
            );

            return new FinanceService(
                $this->db,
                $dummy(ServiceRepository::class),
                new InvoiceRepository($this->db),
                new PaymentRepository($this->db),
                new VisitRepository($this->db),
                $visitService,
                $dummy(PatientRepository::class),
                new AuditLogger($this->db, new OpLogger($this->db)),
                $dummy(VisitPricingService::class),
                new RefundRepository($this->db)
            );
        }

        public function testDuplicateClaimIsClassifiedWhenUuidDiagnosticsAreRedacted(): void
        {
            $key = self::key('duplicate-claim');
            $this->fake->tables['wp_cpms_refunds'] = [[
                'id' => 1,
                'clinic_id' => 1,
                'idempotency_key' => $key,
            ]];
            $db = new CpmsDb($this->fake);
            $db->setStrict(true);
            $repository = new RefundRepository($db);

            $otherClinicId = $repository->insert_claim([
                'clinic_id' => 2,
                'idempotency_key' => $key,
            ]);
            $result = $repository->insert_claim([
                'clinic_id' => 1,
                'idempotency_key' => $key,
            ]);

            $this->assertIsInt($otherClinicId, 'the same UUID is independent in another clinic');
            $this->assertFalse($result, 'the same clinic and UUID remains a classified duplicate');
            $this->assertCount(2, $this->fake->tables['wp_cpms_refunds']);
        }

        public function testPositiveControlSinglePartialThenFullRefund(): void
        {
            $r1 = $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r1', ['amount' => 40], self::key('r1'));
            $this->assertSame(40.0, (float) $r1['payment']['refunded_amount']);
            $this->assertSame(40.0, $r1['refund_amount'], 'the applied amount uses the existing whole-unit money grammar');
            $this->assertSame('captured', $r1['payment']['status']);
            $this->assertSame(40.0, $this->refundedAmount());
            $claim = $this->fake->tables['wp_cpms_refunds'][0];
            $this->assertSame('40', $claim['amount_intent'], 'the canonical intent is the same whole-unit integer');
            $this->assertSame(40.0, (float) $claim['amount'], 'DECIMAL storage receives the same applied whole-unit amount');

            $r2 = $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r2', ['amount' => 60], self::key('r2'));
            $this->assertSame(100.0, (float) $r2['payment']['refunded_amount']);
            $this->assertSame('refunded', $r2['payment']['status']);
            $this->assertSame(100.0, $this->refundedAmount());
            $this->assertSame(0.0, $this->invoicePaid());
        }

        #[DataProvider('refundWriteFailures')]
        public function testEveryRefundWriteFailureRollsBackTheWholeTransaction(string $failure): void
        {
            $this->fake->hook = static function (string $sql, \wpdb $db) use ($failure): void {
                $match = match ($failure) {
                    'claim' => str_contains($sql, 'INSERT INTO wp_cpms_refunds'),
                    'payment_lock' => str_contains($sql, 'SELECT * FROM wp_cpms_payments') && str_contains($sql, 'FOR UPDATE'),
                    'invoice_lock' => str_contains($sql, 'SELECT * FROM wp_cpms_invoices') && str_contains($sql, 'FOR UPDATE'),
                    'payment_update' => str_contains($sql, 'UPDATE wp_cpms_payments'),
                    'invoice_update' => str_contains($sql, 'UPDATE wp_cpms_invoices'),
                    'audit_insert' => str_contains($sql, 'INSERT INTO wp_cpms_audit_logs'),
                    'audit_guard' => str_contains($sql, 'UPDATE wp_cpms_audit_seq'),
                    'snapshot' => str_contains($sql, 'UPDATE wp_cpms_refunds'),
                    default => false,
                };
                if ($match) {
                    $db->last_error = 'injected refund write failure';
                }
            };

            $thrown = null;
            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'rollback', ['amount' => 40], self::key($failure));
            } catch (\Throwable $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(\RuntimeException::class, $thrown, 'the injected write failure must abort the refund');
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertSame(100.0, $this->invoicePaid());
            $this->assertSame('captured', $this->fake->tables['wp_cpms_payments'][0]['status']);
            $this->assertSame('paid', $this->fake->tables['wp_cpms_invoices'][0]['status']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs']);
            $this->assertFalse($this->db->is_strict(), 'the caller strict-mode flag must be restored');
        }

        public function testRefundRequiresUuidKeyBeforeWriting(): void
        {
            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'missing key', ['amount' => 40]);
                $this->fail('a refund without an idempotency key must be rejected');
            } catch (FinanceException $e) {
                $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
                $this->assertSame(400, $e->httpStatus);
            }
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertSame(100.0, $this->invoicePaid());
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
        }

        #[DataProvider('invalidRefundReasons')]
        public function testInvalidReasonIsRejectedWithoutCreatingAClaim(mixed $reason): void
        {
            $thrown = null;
            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, $reason, ['amount' => 40], self::key('invalid-reason'));
            } catch (FinanceException $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame('CLINIC_VALIDATION_FAILED', $thrown->errorCode);
            $this->assertSame(422, $thrown->httpStatus);
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs']);
        }

        public function testReasonTrimSetIsCanonicalForReplayButNotUnicodeNormalized(): void
        {
            $key = self::key('reason-canonicalization');
            $first = $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                "\u{00A0}دلیل\u{3000}",
                ['amount' => 40],
                $key
            );
            $this->assertSame(40.0, (float) $first['payment']['refunded_amount']);
            $this->assertSame('دلیل', $this->fake->tables['wp_cpms_refunds'][0]['reason']);

            $replay = $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                "  دلیل  ",
                ['amount' => '4e1'],
                $key
            );
            $this->assertTrue($replay['idempotent_replay'] ?? false);
            $this->assertCount(1, $this->fake->tables['wp_cpms_refunds']);

            $otherKey = self::key('reason-not-normalized');
            $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, "e\u{0301}", ['amount' => 10], $otherKey);
            $thrown = null;
            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'é', ['amount' => 10], $otherKey);
            } catch (FinanceException $error) {
                $thrown = $error;
            }
            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame('CLINIC_IDEMPOTENCY_KEY_REUSED', $thrown->errorCode);
            $this->assertSame(50.0, $this->refundedAmount());
        }

        public function testReasonAllowsZWNJInsideTextAndClosedInvisibleAlone(): void
        {
            $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                "د\u{200C}لیل",
                ['amount' => 10],
                self::key('zwnj-inside')
            );
            $this->assertSame("د\u{200C}لیل", $this->fake->tables['wp_cpms_refunds'][0]['reason']);

            // U+2065 is deliberately outside the closed invisible list in V1.
            $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                "\u{2065}",
                ['amount' => 10],
                self::key('unlisted-default-ignorable')
            );
            $this->assertSame(20.0, $this->refundedAmount());
            $this->assertCount(2, $this->fake->tables['wp_cpms_refunds']);
        }

        public function testReasonLengthBoundaryIsCodePointsNotBytes(): void
        {
            $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                str_repeat('ا', 255),
                ['amount' => 10],
                self::key('reason-255')
            );
            $this->assertSame(10.0, $this->refundedAmount());
            $this->assertSame(255, mb_strlen($this->fake->tables['wp_cpms_refunds'][0]['reason'], 'UTF-8'));
        }

        public function testSameKeyReplaysStoredResponseWithoutSecondRefund(): void
        {
            $key = self::key('replay');
            $first = $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r1', ['amount' => 40], $key);
            $replay = $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r1', ['amount' => 40], $key);

            $this->assertTrue($replay['idempotent_replay'] ?? false);
            $this->assertSame($first['payment']['id'], $replay['payment']['id']);
            $this->assertSame(40.0, $this->refundedAmount());
            $this->assertSame(60.0, $this->invoicePaid());
            $this->assertCount(1, $this->fake->tables['wp_cpms_refunds']);
        }

        public function testReplayKeepsOriginalSnapshotAfterLaterRefund(): void
        {
            $key = self::key('snapshot-stable');
            $first = $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                'first reason',
                ['amount' => 40],
                $key
            );
            $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                'later reason',
                ['amount' => 60],
                self::key('snapshot-later')
            );

            $replay = $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                'first reason',
                ['amount' => 40],
                $key
            );

            $this->assertTrue($replay['idempotent_replay'] ?? false);
            $this->assertSame($first['payment'], $replay['payment']);
            $this->assertSame($first['invoice'], $replay['invoice']);
            $this->assertSame($first['refund_id'], $replay['refund_id']);
            $this->assertSame($first['refund_amount'], $replay['refund_amount']);
            $this->assertSame($first['reason'], $replay['reason']);
            $this->assertSame($first['refunded_at'], $replay['refunded_at']);
            $this->assertSame($first['actor_wp_user_id'], $replay['actor_wp_user_id']);
            $this->assertSame($first['audit_id'], $replay['audit_id']);
            $this->assertSame(100.0, $this->refundedAmount());
            $this->assertSame(0.0, $this->invoicePaid());
            $this->assertCount(2, $this->fake->tables['wp_cpms_refunds']);
        }

        #[DataProvider('storedPaymentAuthorizationCases')]
        public function testReplayAuthorizesTheStoredPaymentBeforeAnyOutcome(int $storedOwner, string $expectedCode, int $expectedStatus): void
        {
            $key = self::key('stored-payment-authorization');
            $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'stored reason', ['amount' => 40], $key);

            $payment = $this->fake->tables['wp_cpms_payments'][0];
            $payment['id'] = 6;
            $payment['invoice_id'] = 10;
            $payment['payment_number'] = 'PAY-260106-0002';
            $payment['idempotency_key'] = 'second-payment';
            $payment['refunded_amount'] = 0.0;
            $payment['status'] = 'captured';
            $this->fake->tables['wp_cpms_payments'][] = $payment;

            $invoice = $this->fake->tables['wp_cpms_invoices'][0];
            $invoice['id'] = 10;
            $invoice['visit_id'] = 20;
            $invoice['invoice_number'] = 'INV-260106-0002';
            $this->fake->tables['wp_cpms_invoices'][] = $invoice;

            $visit = $this->fake->tables['wp_cpms_visits'][0];
            $visit['id'] = 20;
            $visit['status'] = 'paid';
            $this->fake->tables['wp_cpms_visits'][] = $visit;
            $this->fake->tables['__owning_clinicians'] = [self::PAYMENT_ID => $storedOwner, 6 => self::ACTOR];
            $before = $this->fake->tables;

            $thrown = null;
            try {
                $this->service->refundPayment(self::ACTOR, 6, 'different reason', ['amount' => 40], $key);
            } catch (\Throwable $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame($expectedCode, $thrown->errorCode);
            $this->assertSame($expectedStatus, $thrown->httpStatus);
            $this->assertSame($before, $this->fake->tables, 'a stored-payment authorization decision must not write financial state');
        }

        public function testIncompleteStoredSnapshotFailsClosedWithoutReplayAudit(): void
        {
            $key = self::key('snapshot-incomplete');
            $this->service->refundPayment(
                self::ACTOR,
                self::PAYMENT_ID,
                'snapshot reason',
                ['amount' => 40],
                $key
            );
            $snapshot = json_decode(
                (string) $this->fake->tables['wp_cpms_refunds'][0]['response_json'],
                true
            );
            unset($snapshot['reason']);
            $this->fake->tables['wp_cpms_refunds'][0]['response_json'] = (string) json_encode($snapshot);
            $before = $this->fake->tables;

            $thrown = null;
            try {
                $this->service->refundPayment(
                    self::ACTOR,
                    self::PAYMENT_ID,
                    'snapshot reason',
                    ['amount' => 40],
                    $key
                );
            } catch (\Throwable $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(\RuntimeException::class, $thrown);
            $this->assertSame($before, $this->fake->tables);
            $this->assertFalse($this->db->is_strict());
        }

        public function testRefundAboveRemainingAmountRejectedWithNoStateChange(): void
        {
            $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r1', ['amount' => 60], self::key('r1'));
            $this->assertSame(60.0, $this->refundedAmount());

            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r2', ['amount' => 50], self::key('r2-too-large'));
                $this->fail('refund above remaining amount must be rejected');
            } catch (FinanceException $e) {
                $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
                $this->assertSame(422, $e->httpStatus);
            }
            $this->assertSame(60.0, $this->refundedAmount(), 'no state change after rejected refund');
            $this->assertSame(40.0, $this->invoicePaid(), 'invoice must stay unchanged after rejected refund');
        }

        /**
         * What this actually proves: a second refund of the same amount is refused
         * because it no longer fits under the capacity ceiling (60 + 60 > 100), not
         * because the request is recognised as a retry. A different key is used
         * here so this remains a capacity test, not an idempotent replay.
         * See the debts appended to docs/agent-log.md for this PR.
         */
        public function testRepeatRefundExceedingRemainingCapacityIsRejectedNotRecognisedAsRetry(): void
        {
            $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r1', ['amount' => 60], self::key('r1'));
            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r1-retry', ['amount' => 60], self::key('r1-retry'));
                $this->fail('a second refund of 60 on a 100 payment must be rejected');
            } catch (FinanceException $e) {
                $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
            }
            $this->assertSame(60.0, $this->refundedAmount());
            $this->assertSame(40.0, $this->invoicePaid());
        }

        public function testRefundOfZeroOrNegativeAmountIsRejectedWithNoStateChange(): void
        {
            foreach ([0, -1, -50] as $bad) {
                try {
                    $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'bad', ['amount' => $bad], self::key('bad-' . $bad));
                    $this->fail('refund amount <= 0 must be rejected: ' . $bad);
                } catch (FinanceException $e) {
                    $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
                    $this->assertSame(422, $e->httpStatus);
                }
                $this->assertSame(0.0, $this->refundedAmount(), 'no state change after rejected amount ' . $bad);
                $this->assertSame(100.0, $this->invoicePaid(), 'invoice unchanged after rejected amount ' . $bad);
            }
            $this->assertSame('captured', $this->fake->tables['wp_cpms_payments'][0]['status']);
        }

        public function testPresentButEmptyRefundAmountIsNotTreatedAsRemaining(): void
        {
            foreach ([null, ''] as $index => $bad) {
                try {
                    $this->service->refundPayment(
                        self::ACTOR,
                        self::PAYMENT_ID,
                        'invalid amount',
                        ['amount' => $bad],
                        self::key('invalid-amount-' . $index)
                    );
                    $this->fail('a present null or empty amount must be rejected');
                } catch (FinanceException $e) {
                    $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
                    $this->assertSame(422, $e->httpStatus);
                }
                $this->assertSame(0.0, $this->refundedAmount());
                $this->assertSame(100.0, $this->invoicePaid());
                $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
            }
        }

        public function testLegacyMoneyParserIsUsedForAmountIntentAndReplay(): void
        {
            $key = self::key('legacy-money');
            $first = $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'legacy', ['amount' => 40], $key);
            $this->assertSame(40.0, (float) $first['payment']['refunded_amount']);

            // These forms are accepted by the existing toMinor() parser used by
            // record-payment and /correct; OQ-16 does not introduce a new grammar.
            $replay = $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'legacy', ['amount' => '4e1'], $key);
            $this->assertTrue($replay['idempotent_replay'] ?? false);
            $this->assertSame(40.0, $this->refundedAmount());
            $this->assertCount(1, $this->fake->tables['wp_cpms_refunds']);
        }

        public function testMalformedLegacyAmountDoesNotCreateRefundClaim(): void
        {
            foreach ([true, false, [], '0.5', 'not-a-number'] as $index => $bad) {
                try {
                    $this->service->refundPayment(
                        self::ACTOR,
                        self::PAYMENT_ID,
                        'invalid legacy amount',
                        ['amount' => $bad],
                        self::key('malformed-' . $index)
                    );
                    $this->fail('a malformed legacy amount must be rejected');
                } catch (FinanceException $error) {
                    $this->assertSame('CLINIC_VALIDATION_FAILED', $error->errorCode);
                    $this->assertSame(422, $error->httpStatus);
                }
            }
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
        }

        public function testRefundUuidWithTrailingNewlineIsRejectedWithoutMutation(): void
        {
            try {
                $this->service->refundPayment(
                    self::ACTOR,
                    self::PAYMENT_ID,
                    'bad key',
                    ['amount' => 40],
                    self::key('newline') . "\n"
                );
                $this->fail('a UUID followed by a newline is not a valid key');
            } catch (FinanceException $error) {
                $this->assertSame('CLINIC_VALIDATION_FAILED', $error->errorCode);
                $this->assertSame(400, $error->httpStatus);
            }
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
        }

        #[DataProvider('visitWriteFailures')]
        public function testVisitWriteFailureRollsBackRefundAndVisitChanges(string $failure): void
        {
            $service = $this->serviceWithPaidVisit();
            if ($failure === 'visit_history') {
                $this->fake->silentHistoryInsertFailure = true;
            } else {
                $this->fake->hook = static function (string $sql, \wpdb $db) use ($failure): void {
                    if (!str_contains($sql, 'UPDATE wp_cpms_visits')) {
                        return;
                    }
                    if ($failure === 'visit_update_missing') {
                        $db->tables['wp_cpms_visits'] = [];

                        return;
                    }
                    $db->last_error = 'injected visit update failure';
                };
            }

            $thrown = null;
            try {
                $service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'visit rollback', ['amount' => 40], self::key($failure));
            } catch (\Throwable $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(\RuntimeException::class, $thrown);
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertSame(100.0, $this->invoicePaid());
            $this->assertSame('paid', $this->fake->tables['wp_cpms_visits'][0]['status']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_visit_status_history']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs']);
            $this->assertFalse($this->db->is_strict());
        }

        public function testMissingVisitRollsBackRefundTransaction(): void
        {
            $service = $this->serviceWithPaidVisit();
            $this->fake->tables['wp_cpms_visits'] = [];

            $thrown = null;
            try {
                $service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'missing visit', ['amount' => 40], self::key('missing-visit'));
            } catch (\Throwable $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(\RuntimeException::class, $thrown);
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertSame(100.0, $this->invoicePaid());
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs']);
        }

        public function testRefundRefusesToUnsettleAnotherClinicsVisit(): void
        {
            $service = $this->serviceWithPaidVisit();
            $this->fake->tables['wp_cpms_visits'][0]['clinic_id'] = 2;

            $thrown = null;
            try {
                $service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'cross clinic visit', ['amount' => 40], self::key('cross-clinic-visit'));
            } catch (\Throwable $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(\RuntimeException::class, $thrown);
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertSame(100.0, $this->invoicePaid());
            $this->assertSame('paid', $this->fake->tables['wp_cpms_visits'][0]['status']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs']);
        }

        public function testNonRefundUnsettlementRetainsMissingVisitCompatibility(): void
        {
            $service = $this->serviceWithPaidVisit();
            $this->fake->tables['wp_cpms_visits'] = [];
            $method = new \ReflectionMethod(FinanceService::class, 'unsettleVisitIfPaid');
            $method->setAccessible(true);

            $method->invoke($service, 2, self::ACTOR);

            $this->assertSame([], $this->fake->tables['wp_cpms_visits']);
        }

        public function testVisitTransitionRefusalRollsBackRefundTransaction(): void
        {
            $this->fake->tables['wp_cpms_clinicians'] = [[
                'id' => 8, 'clinic_id' => 1, 'wp_user_id' => self::ACTOR, 'is_active' => 1,
            ]];
            $now = gmdate('Y-m-d H:i:s') . '.000';
            $this->fake->tables['wp_cpms_visits'] = [[
                'id' => 2,
                'clinic_id' => 1,
                'status' => 'paid',
                'active' => 1,
                'patient_id' => 3,
                'clinician_id' => 8,
                'created_at' => $now,
            ]];

            $gate = new class() implements \ClinicCore\Domain\Licensing\LicenseGate {
                public function assert(string $operation, array $context = []): \ClinicCore\Domain\Licensing\LicenseDecision
                {
                    if (\ClinicCore\Domain\Licensing\LicenseGate::OP_VISIT_FINISH === $operation) {
                        return \ClinicCore\Domain\Licensing\LicenseDecision::deny('test:visit-finish-refused');
                    }

                    return \ClinicCore\Domain\Licensing\LicenseDecision::allow();
                }

                public function state(): string
                {
                    return 'active';
                }

                public function isReadOnly(): bool
                {
                    return false;
                }
            };
            $visitService = (new \ReflectionClass(VisitService::class))->newInstanceWithoutConstructor();
            $gateProperty = new \ReflectionProperty(VisitService::class, 'licenseGate');
            $gateProperty->setValue($visitService, $gate);
            $dummy = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $service = new FinanceService(
                $this->db,
                $dummy(ServiceRepository::class),
                new InvoiceRepository($this->db),
                new PaymentRepository($this->db),
                new VisitRepository($this->db),
                $visitService,
                $dummy(PatientRepository::class),
                new AuditLogger($this->db, new OpLogger($this->db)),
                $dummy(VisitPricingService::class),
                new RefundRepository($this->db)
            );

            $appGate = new \ReflectionProperty(App::class, 'license_gate');
            $appPids = new \ReflectionProperty(App::class, 'singleton_pids');
            $previousGate = $appGate->getValue();
            $previousPids = $appPids->getValue();
            try {
                $appGate->setValue(null, $gate);
                $pids = $previousPids;
                $pids['licenseGate'] = getmypid();
                $appPids->setValue(null, $pids);

                try {
                    $service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'must roll back', ['amount' => 40], self::key('visit-refusal'));
                    $this->fail('the refused visit transition must abort the refund');
                } catch (\ClinicCore\Domain\Visits\VisitException $error) {
                    $this->assertSame('CLINIC_LICENSE_BLOCKED', $error->errorCode);
                    $this->assertSame(503, $error->httpStatus);
                }

                $this->assertSame(0.0, $this->refundedAmount());
                $this->assertSame(100.0, $this->invoicePaid());
                $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
                $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs']);
            } finally {
                $appGate->setValue(null, $previousGate);
                $appPids->setValue(null, $previousPids);
            }
        }

        public function testRefundOnNonCapturedPaymentIsRejectedWith409AndNothingChanged(): void
        {
            $this->fake->tables['wp_cpms_payments'][0]['status'] = 'voided';

            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'r1', ['amount' => 10], self::key('r1-noncaptured'));
                $this->fail('refund on a non-captured payment must be rejected');
            } catch (FinanceException $e) {
                $this->assertSame('CLINIC_INVALID_TRANSITION', $e->errorCode);
                $this->assertSame(409, $e->httpStatus);
                $this->assertSame('voided', $e->data['status'] ?? null);
            }
            $this->assertSame(0.0, $this->refundedAmount(), 'no refund recorded');
            $this->assertSame('voided', $this->fake->tables['wp_cpms_payments'][0]['status'], 'payment status unchanged');
            $this->assertSame(100.0, $this->invoicePaid(), 'invoice unchanged');
            $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs'] ?? [], 'no audit row written');
        }

        public function testVoidPartiallyRefundedPaymentIsRefusedWithoutChangingMoney(): void
        {
            $now = gmdate('Y-m-d H:i:s') . '.000';
            $this->fake->tables['wp_cpms_payments'][0]['refunded_amount'] = 40.0;
            $this->fake->tables['wp_cpms_payments'][0]['paid_at'] = $now;
            $this->fake->tables['wp_cpms_invoices'][0]['total'] = 200.0;
            $this->fake->tables['wp_cpms_invoices'][0]['paid_amount'] = 160.0;
            $this->fake->tables['wp_cpms_invoices'][0]['balance'] = 40.0;

            try {
                $this->service->voidPayment(self::ACTOR, self::PAYMENT_ID, 'void must be refused');
                $this->fail('a payment with a prior refund must not be voided');
            } catch (FinanceException $error) {
                $this->assertSame('CLINIC_PAYMENT_REFUNDED', $error->errorCode);
                $this->assertSame(409, $error->httpStatus);
            }

            $this->assertSame('captured', $this->fake->tables['wp_cpms_payments'][0]['status']);
            $this->assertSame(40.0, $this->refundedAmount());
            $this->assertSame(160.0, $this->invoicePaid());
            $this->assertSame(40.0, (float) $this->fake->tables['wp_cpms_invoices'][0]['balance']);
        }

        public function testVoidFullyRefundedPaymentUsesRefundedGuardBeforeStatusAndWindowChecks(): void
        {
            $this->fake->tables['wp_cpms_payments'][0]['status'] = 'refunded';
            $this->fake->tables['wp_cpms_payments'][0]['refunded_amount'] = 100.0;
            $this->fake->tables['wp_cpms_payments'][0]['paid_at'] = '2000-01-01 00:00:00.000';

            $thrown = null;
            try {
                $this->service->voidPayment(self::ACTOR, self::PAYMENT_ID, 'void must be refused');
            } catch (FinanceException $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame('CLINIC_PAYMENT_REFUNDED', $thrown->errorCode);
            $this->assertSame(409, $thrown->httpStatus);
            $this->assertSame('refunded', $thrown->data['status'] ?? null);
            $this->assertSame('refunded', $this->fake->tables['wp_cpms_payments'][0]['status']);
            $this->assertSame(100.0, $this->refundedAmount());
        }

        #[DataProvider('refundReceiptEvidence')]
        public function testReceiptRefusesRefundEvidenceInsteadOfPrintingInconsistentTotals(array $evidence): void
        {
            $this->fake->tables['wp_cpms_payments'][0] = array_merge(
                $this->fake->tables['wp_cpms_payments'][0],
                $evidence
            );
            $this->fake->tables['wp_cpms_invoices'][0]['paid_amount'] = 60.0;
            $this->fake->tables['wp_cpms_invoices'][0]['balance'] = 40.0;
            $this->fake->tables['wp_cpms_invoices'][0]['status'] = 'partial';
            $before = $this->fake->tables;

            $thrown = null;
            try {
                $this->service->receipt(self::ACTOR, self::INVOICE_ID);
            } catch (FinanceException $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame('CLINIC_RECEIPT_NOT_ELIGIBLE', $thrown->errorCode);
            $this->assertSame(409, $thrown->httpStatus);
            $this->assertSame('correction_evidence', $thrown->data['reason'] ?? null);
            $this->assertSame($before, $this->fake->tables);
        }

        #[DataProvider('malformedRefundWriteCases')]
        public function testMalformedStoredRefundAmountRefusesEveryPaymentWrite(string $operation, mixed $storedAmount): void
        {
            // Grant only the narrow correction capability; the doctor preset
            // already authorizes same-day void. The fake's durable owning
            // clinician is the actor, so every operation reaches its money guard.
            $this->fake->tables['wp_cpms_membership_capabilities'] = [[
                'membership_id' => 1,
                'capability' => 'cpms_payment_correct',
                'effect' => 'grant',
            ]];
            $this->fake->tables['wp_cpms_payments'][0]['refunded_amount'] = $storedAmount;
            $before = $this->fake->tables;

            $thrown = null;
            try {
                match ($operation) {
                    'refundPayment' => $this->service->refundPayment(
                        self::ACTOR,
                        self::PAYMENT_ID,
                        'refund must be refused',
                        ['amount' => 40],
                        self::key($operation)
                    ),
                    'correctPayment' => $this->service->correctPayment(
                        self::ACTOR,
                        self::PAYMENT_ID,
                        ['amount' => 80, 'reason' => 'correction must be refused'],
                        self::key($operation)
                    ),
                    'voidPayment' => $this->service->voidPayment(self::ACTOR, self::PAYMENT_ID, 'void must be refused'),
                    'voidPaymentByCorrection' => $this->service->voidPaymentByCorrection(self::ACTOR, self::PAYMENT_ID, 'void must be refused'),
                };
            } catch (FinanceException $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown, $operation . ' must refuse malformed stored money');
            $this->assertSame('CLINIC_INVALID_TRANSITION', $thrown->errorCode, $operation);
            $this->assertSame(409, $thrown->httpStatus, $operation);
            $this->assertSame($before, $this->fake->tables, $operation . ' must not write finance or visit state');
        }

        public function testRefundedStatusGuardPrecedesMalformedStoredAmount(): void
        {
            $this->fake->tables['wp_cpms_membership_capabilities'] = [[
                'membership_id' => 1,
                'capability' => 'cpms_payment_correct',
                'effect' => 'grant',
            ]];
            $this->fake->tables['wp_cpms_payments'][0]['status'] = 'refunded';
            $this->fake->tables['wp_cpms_payments'][0]['refunded_amount'] = 'not-a-number';

            $thrown = null;
            try {
                $this->service->correctPayment(
                    self::ACTOR,
                    self::PAYMENT_ID,
                    ['amount' => 80, 'reason' => 'correction must be refused'],
                    self::key('refunded status')
                );
            } catch (FinanceException $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame('CLINIC_PAYMENT_REFUNDED', $thrown->errorCode);
            $this->assertSame(409, $thrown->httpStatus);
            $this->assertSame('refunded', $this->fake->tables['wp_cpms_payments'][0]['status']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_payment_adjustments']);
        }

        #[DataProvider('invalidInvoicePaidAmounts')]
        public function testRefundRefusesWhenInvoiceCannotCoverTheReversal(mixed $invoicePaid): void
        {
            $this->fake->tables['wp_cpms_invoices'][0]['paid_amount'] = $invoicePaid;
            $this->fake->tables['wp_cpms_invoices'][0]['balance'] = 50.0;
            $this->fake->tables['wp_cpms_invoices'][0]['status'] = 'partial';
            $before = $this->fake->tables;

            $thrown = null;
            try {
                $this->service->refundPayment(
                    self::ACTOR,
                    self::PAYMENT_ID,
                    'refund must be refused',
                    ['amount' => 60],
                    self::key('invoice paid ' . (string) $invoicePaid)
                );
            } catch (FinanceException $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame('CLINIC_INVALID_TRANSITION', $thrown->errorCode);
            $this->assertSame(409, $thrown->httpStatus);
            $this->assertSame($before, $this->fake->tables);
        }

        public function testRefundRejectsNumericOverflowInsteadOfWrappingToASmallAmount(): void
        {
            // This value rounds to a double above PHP's signed integer range.
            // The legacy float-to-int cast wraps it to 4096 on the supported
            // PHP-WASM runtime; without a guard that would pass a 10,000 cap.
            $this->fake->tables['wp_cpms_payments'][0]['amount'] = 10000.0;
            $this->fake->tables['wp_cpms_invoices'][0]['subtotal'] = 10000.0;
            $this->fake->tables['wp_cpms_invoices'][0]['total'] = 10000.0;
            $this->fake->tables['wp_cpms_invoices'][0]['paid_amount'] = 10000.0;

            $thrown = null;
            try {
                $this->service->refundPayment(
                    self::ACTOR,
                    self::PAYMENT_ID,
                    'overflow must be refused',
                    ['amount' => '18446744073709555712.01'],
                    self::key('numeric overflow')
                );
            } catch (FinanceException $error) {
                $thrown = $error;
            }

            $this->assertInstanceOf(FinanceException::class, $thrown);
            $this->assertSame('CLINIC_VALIDATION_FAILED', $thrown->errorCode);
            $this->assertSame(422, $thrown->httpStatus);
            $this->assertSame(0.0, $this->refundedAmount());
            $this->assertSame(10000.0, $this->invoicePaid());
            $this->assertCount(0, $this->fake->tables['wp_cpms_refunds']);
            $this->assertCount(0, $this->fake->tables['wp_cpms_audit_logs']);
            $this->assertFalse($this->db->is_strict(), 'the service restores the previous DB mode after rejection');
        }

        /**
         * Deterministic interleaving: refund A (60) reads the payment before
         * refund B (70) commits, then A takes its row lock after B's commit.
         * A must re-read and revalidate under that lock; its stale pre-read must
         * not authorize a second 60 against the remaining 30.
         */
        public function testInterleavedConcurrentRefundsDoNotLoseUpdate(): void
        {
            $armed = true;
            $service = $this->service;
            $this->fake->hook = static function (string $sql, \wpdb $db) use (&$armed, $service): void {
                if ($armed
                    && str_contains($sql, 'SELECT * FROM wp_cpms_payments')
                    && !str_contains($sql, 'FOR UPDATE')) {
                    $armed = false;
                    $stale = $db->tables['wp_cpms_payments'][0];
                    // B is an independent, completed transaction. Return A's
                    // earlier snapshot only for A's initial non-locking read;
                    // the subsequent FOR UPDATE reads B's committed row.
                    $service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'refund B', ['amount' => 70], self::key('refund B'));
                    $db->nextRows = [$stale];
                }
            };

            try {
                $this->service->refundPayment(self::ACTOR, self::PAYMENT_ID, 'refund A', ['amount' => 60], self::key('refund A'));
                $this->fail('with 70 already refunded under the lock, refunding another 60 of 100 must be rejected');
            } catch (FinanceException $e) {
                $this->assertSame('CLINIC_VALIDATION_FAILED', $e->errorCode);
                $this->assertSame(422, $e->httpStatus);
            }

            $this->assertSame(70.0, $this->refundedAmount(), 'exactly one interleaved refund may be applied');
            $this->assertLessThanOrEqual((float) self::CAPTURED, $this->refundedAmount(), 'refunded must never exceed captured');
            $this->assertSame(30.0, $this->invoicePaid());
        }
    }
}
