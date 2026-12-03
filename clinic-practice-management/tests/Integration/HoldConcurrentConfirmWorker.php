<?php
/**
 * HOLD-RACE-1 item (c) — private two-process confirm worker (TEST-ONLY).
 *
 * Launched by HoldConcurrentConfirmTest through proc_open with three stdio pipes
 * and each other inherited descriptor pinned to /dev/null, so this process holds
 * no descriptor of the launcher (no shared MySQL socket). It boots WordPress core
 * + Composer autoload like a real installation (NOT the WP *test* bootstrap, whose
 * install.php drops and recreates core tables), opens its OWN connection to the
 * disposable schema, builds the production BookingService graph through the
 * documented session/user reader seams, and calls the real BookingService::confirm.
 *
 * Barrier (blocking pipes, no polling): a `query` filter watches for the account
 * SELECT ... FOR UPDATE issued by enforce_account_pending_appointment_cap (the
 * first locking read in the booking transaction). That query runs AFTER the
 * active-hold preflight (hold read + status + expiry decision), the idempotency
 * claim, and the non-locking slot read. When it is about to execute, this worker
 * emits one JSON line {"stage":"at_account_lock",...} on STDOUT and then BLOCKS on
 * fgets(STDIN) until the launcher writes "go". Both workers park before acquiring
 * the account lock, so both passed the active-hold preflight before either commits;
 * the launcher releases them together and InnoDB row-lock ordering picks the
 * winner. This is a genuine two-process race, not an in-process sequential replay.
 *
 * Layer: SERVICE. The outcome is reported as the BookingException errorCode +
 * httpStatus (or the appointment view on success); REST/HTTP dispatch is not
 * exercised by this worker.
 *
 * Exit codes: 0 = confirm succeeded; 1 = BookingException (denial); 2..4 = boot
 * failure. The final JSON line {"stage":"done",...} carries the outcome.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');

$emit = static function (array $msg): void {
    fwrite(STDOUT, json_encode($msg) . "\n");
    fflush(STDOUT);
};

try {
    $pluginRoot = dirname(__DIR__, 2);
    $configPath = (string) getenv('WP_TESTS_CONFIG_FILE_PATH');
    $autoload   = $pluginRoot . '/vendor/autoload.php';
    if ('' === $configPath || !is_file($configPath) || !is_file($autoload)) {
        $emit(['stage' => 'done', 'ok' => false, 'error' => 'BOOT_PATHS_MISSING']);
        exit(2);
    }

    ob_start();
    require $configPath;
    if (!defined('ABSPATH')) {
        $coreDir = rtrim((string) getenv('WP_CORE_DIR'), '/');
        if ('' !== $coreDir) {
            define('ABSPATH', $coreDir . '/');
        }
    }
    if (!defined('WP_USE_THEMES')) {
        define('WP_USE_THEMES', false);
    }
    if (!defined('DISABLE_WP_CRON')) {
        define('DISABLE_WP_CRON', true);
    }
    require_once rtrim((string) ABSPATH, '/') . '/wp-settings.php';
    require_once $autoload;
    ob_end_clean();

    remove_all_filters('query');

    $dbName    = (string) getenv('CPMS_HCC_DB_NAME');
    $dbUser    = (string) getenv('CPMS_HCC_DB_USER');
    $dbPass    = (string) getenv('CPMS_HCC_DB_PASSWORD');
    $dbHost    = (string) getenv('CPMS_HCC_DB_HOST');
    $prefix    = (string) getenv('CPMS_HCC_TABLE_PREFIX');
    $userId    = (int) getenv('CPMS_HCC_USER_ID');
    $slotId    = (int) getenv('CPMS_HCC_SLOT_ID');
    $patientId = (int) getenv('CPMS_HCC_PATIENT_ID');
    $token     = (string) getenv('CPMS_HCC_HOLD_TOKEN');
    $idemKey   = (string) getenv('CPMS_HCC_IDEM_KEY');
    $sessToken = (string) getenv('CPMS_HCC_SESSION_TOKEN');
    $sessData  = json_decode((string) getenv('CPMS_HCC_SESSION_JSON'), true);
    if (!is_array($sessData)) {
        $sessData = [];
    }

    $own = new \wpdb($dbUser, $dbPass, $dbName, $dbHost);
    $own->set_prefix($prefix);
    $own->show_errors(false);
    $own->suppress_errors(false);
    if (!$own->check_connection(false)) {
        $emit(['stage' => 'done', 'ok' => false, 'error' => 'DB_CONNECT_FAILED']);
        exit(3);
    }
    $own->query('SET SESSION innodb_lock_wait_timeout = 20');
    $connId = (int) $own->get_var('SELECT CONNECTION_ID()');
    if ($connId <= 0) {
        $emit(['stage' => 'done', 'ok' => false, 'error' => 'NO_CONN_ID']);
        exit(4);
    }

    $db              = new \ClinicCore\Infrastructure\Db\CpmsDb($own);
    $op              = new \ClinicCore\Infrastructure\Logging\OpLogger($db);
    $audit           = new \ClinicCore\Infrastructure\Audit\AuditLogger($db, $op);
    $settingsFactory = new \ClinicCore\Settings\SettingsFactory($db, $audit);
    $idem            = new \ClinicCore\Infrastructure\Security\Idempotency($db);
    $registry        = new \ClinicCore\Infrastructure\Sms\SmsProviderRegistry();
    $registry->register(new \ClinicCore\Infrastructure\Sms\Providers\LogSmsProvider($op));
    $registry->register(new \ClinicCore\Infrastructure\Sms\Providers\GenericApiSmsProvider(static fn (): array => []));
    $sms = new \ClinicCore\Application\Notifications\SmsService(
        $db,
        $settingsFactory,
        $registry,
        new \ClinicCore\Infrastructure\Sms\CredentialVault(),
        $audit,
        $op,
        new \ClinicCore\Infrastructure\Queue\JobQueue($db, $op),
        static fn (): int => 0
    );
    $license  = new \ClinicCore\Domain\Licensing\ActiveLicenseGate();
    $sessions = new \ClinicCore\Application\Auth\PatientSessionScope(
        $db,
        static fn (int $uid, ?string $tok) => $uid === $userId ? $sessData : null,
        static fn (int $uid): array => []
    );
    $proofStore = new \ClinicCore\Application\Auth\PatientSessionProofStore(
        static fn (int $uid): object => new class($sessToken, $sessData) {
            public function __construct(
                private readonly string $expectedToken,
                private readonly array $session
            ) {
            }

            public function get(string $token): ?array
            {
                return ('' !== $this->expectedToken && $token === $this->expectedToken) ? $this->session : null;
            }

            public function update(string $token, array $session): void
            {
            }

            public function destroy_all(): void
            {
            }
        },
        static fn (): string => $sessToken
    );
    $patientAccess = new \ClinicCore\Application\Auth\PatientAccess(
        $db,
        new \ClinicCore\Infrastructure\Repository\PatientRepository($db),
        static fn (int $uid): ?array => $uid === $userId
            ? [
                'exists'        => true,
                'roles'         => [\ClinicCore\Auth\RolesAndCapabilities::ROLE_PATIENT],
                'has_staff_cap' => false,
            ]
            : null,
        logins: new \ClinicCore\Infrastructure\Repository\PatientLoginRepository($db),
        proofs: $proofStore
    );
    $service = new \ClinicCore\Application\Booking\BookingService(
        $db,
        new \ClinicCore\Infrastructure\Repository\SlotRepository($db),
        new \ClinicCore\Infrastructure\Repository\AppointmentRepository($db),
        new \ClinicCore\Infrastructure\Repository\PatientRepository($db),
        $settingsFactory,
        $license,
        $audit,
        $op,
        $idem,
        $sms,
        null,
        null,
        null,
        $sessions,
        $patientAccess
    );

    // Blocking-pipe barrier at the account FOR UPDATE (post-preflight, first lock).
    $loginsTableLower = strtolower($db->table('cpms_patient_logins'));
    $barrierDone      = false;
    add_filter(
        'query',
        static function ($query) use ($emit, $connId, $loginsTableLower, &$barrierDone) {
            if (!$barrierDone && is_string($query)) {
                $norm = strtolower(trim((string) preg_replace('/\s+/', ' ', $query)));
                if (str_contains($norm, 'from ' . $loginsTableLower . ' ') && str_ends_with($norm, ' for update')) {
                    $barrierDone = true;
                    $emit(['stage' => 'at_account_lock', 'connection_id' => $connId]);
                    $go = fgets(STDIN);
                    if (false === $go || 'go' !== trim($go)) {
                        $emit(['stage' => 'done', 'ok' => false, 'error' => 'BARRIER_ABORTED']);
                        exit(5);
                    }
                }
            }

            return $query;
        },
        0
    );

    $emit(['stage' => 'ready', 'connection_id' => $connId]);
    $result = $service->confirm($token, $userId, null, $idemKey);
    $own->close();
    $emit(['stage' => 'done', 'ok' => true, 'result' => $result]);
    exit(0);
} catch (\ClinicCore\Domain\Booking\BookingException $e) {
    $emit([
        'stage'       => 'done',
        'ok'          => false,
        'error_code'  => $e->errorCode,
        'http_status' => $e->httpStatus,
    ]);
    exit(1);
} catch (\Throwable $e) {
    $emit([
        'stage' => 'done',
        'ok'    => false,
        'error' => get_class($e),
    ]);
    exit(1);
}
