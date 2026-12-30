<?php

declare(strict_types=1);

namespace ClinicCore\Application\Reports;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Authorization\AuthorizationService;
use ClinicCore\Application\Scope\ClinicScope;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Notifications\NotificationEvents;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Queue\JobQueue;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\NotificationRepository;
use RuntimeException;
use Throwable;

/**
 * سرویس Export گزارش (F8 — FR-19.3 + G5).
 *
 * جریان (background-jobs.md: `report.export` → «فایل + اعلان»):
 *  1) POST /reports/{type}/export → اعتبارسنجی کامل (report_read + cpms_export
 *     + Capهای نوع + بازه) + Audit `EXPORT` → **فقط enqueue** (async طبق
 *     performance-baseline §18 — «Export» خارج از مسیر REST).
 *  2) Job → اجرای گزارش (بازمجوزدهی + Scope سرور-side) → CSV با BOM و
 *     محافظت Formula-Injection → LocalFileStorage (خارج webroot، نام تصادفی،
 *     بدون URL عمومی) → اعلان Internal «آماده شد» به درخواست‌دهنده.
 *  3) دانلود فقط از Endpoint مجوزیافته: مالک + cpms_export + Audit EXPORT.
 *
 * ردیابی از طریق خود اعلان (cpms_notifications) انجام می‌شود — بدون جدول
 * جدید؛ فایل‌ها بعد از `reports.export_retention_days` روز پاک می‌شوند.
 *
 * **Phase 2 (Slice 1B.1) — Scope-Neutral:** این سرویس **بدونِ Clinic قابلِ
 * ساخت است**. هیچ‌یک از وابستگی‌های Clinic-دار (`ReportService`،
 * `NotificationService`، `LocalFileStorage`، `Settings`) در سازنده تزریق
 * نمی‌شوند؛ همه از `ExportClinicDeps` و فقط برای یک Clinicِ **از‌پیش‌تعیین‌شده
 * توسط مرزِ قابلِ اعتماد** حل می‌شوند. نتیجه: ساختِ سرویس هیچ خواندنِ
 * Settings/فایل/پیکربندیِ tenant-دار انجام نمی‌دهد و `App::dispatcher()` دیگر
 * نیازی ندارد `clinic_id` خامِ payload را به `ScopeContext` bind کند.
 *
 * **مرزِ اعتماد (context ≠ authorization):** در مسیر Job، شناسهٔ payload تنها
 * یک «انتخابِ عملیات» است، نه مجوز. پیش از هر دسترسیِ tenant-دار،
 * `requireClinicMembership()` عضویتِ **فعال** actor در همان Clinic را با
 * `MembershipRepository::find_active()` می‌سنجد و در غیر این صورت fail-closed
 * است. Capability سراسریِ WordPress به‌تنهایی هرگز مجوزِ عبور از مرز Clinic
 * نیست. (این یک گارْدِ محدودِ Phase 2 است، نه `AuthorizationService` فاز ۳.)
 *
 * **Phase 3 Slice 4 — مجوزِ Clinic-scoped:** علاوه بر گارْدِ بالا، همهٔ
 * مسیرهای همین سرویس (REST و Job) اکنون `AuthorizationService` را با
 * **actor + Clinicِ مورد اعتماد** صدا می‌زنند:
 *  - `request()`: `REPORT_READ` + `EXPORT` روی Clinicِ `App::scope()` — **پیش از**
 *    حلِ وابستگی‌های Clinic و **پیش از** `enqueue`؛
 *  - `generate()` (Worker): همان دو مجوز را با `clinic_id`/`actor_id` **پایدارِ
 *    روی Job** بازسنجی می‌کند — نه با کاربر جاری، نه با Scope باقی‌ماندهٔ HTTP،
 *    نه با «اولین Clinic». لغو/تعلیقِ عضویت بین Enqueue و اجرا ⇒ انکارِ قطعی و
 *    **بدون** تولید فایل/اعلان/لاگِ موفقیت؛
 *  - `listFor()`/`download()`: `EXPORT` روی Clinicِ مورد اعتماد + مالکیتِ پایدارِ
 *    ردیف (recipient + clinic) + انقضا.
 * Capهای سراسریِ WordPress که از قبل بودند (Defense in Depth) دست‌نخورده
 * می‌مانند، ولی دیگر «حرف آخر» نیستند.
 */
final class ExportService
{
    /**
     * بستهٔ وابستگی‌های Clinic-دار، memo شده برای هر Clinic در طولِ عمرِ همین
     * نمونه. `App::exportService()` نمونه را memo نمی‌کند، پس این کش به یک
     * درخواست/یک job محدود است و بین Clinicها نشت نمی‌کند.
     *
     * @var array<int, ExportClinicDeps>
     */
    private array $depsByClinic = [];

    /**
     * @param \Closure(int): ExportClinicDeps $clinicDeps کارخانهٔ بستهٔ Clinic —
     *        **فقط** با شناسهٔ Clinic‌ای صدا زده می‌شود که یک مرزِ قابلِ اعتماد
     *        تعیین کرده است. سازندهٔ خودِ ExportService هیچ Clinic‌ای نمی‌خواهد.
     */
    public function __construct(
        private readonly CpmsDb $db,
        private readonly NotificationRepository $notificationRows,
        private readonly MembershipRepository $memberships,
        private readonly JobQueue $jobs,
        private readonly \Closure $clinicDeps,
        private readonly AuditLogger $audit,
        private readonly OpLogger $op,
        private readonly AuthorizationService $authorization
    ) {
    }

    /**
     * حلِ بستهٔ وابستگی برای یک Clinicِ **از‌پیش‌مجوزگرفته**.
     *
     * Memo به‌ازای هر Clinic؛ چون `App::exportService()` نمونه را memo نمی‌کند،
     * این کش به یک درخواست/یک job محدود است و بین Clinicها نشت نمی‌کند. در
     * `purgeExpired()` هم به‌جای N+1، به‌ازای هر Clinicِ متمایز یک‌بار حل می‌شود.
     */
    private function depsFor(int $clinicId): ExportClinicDeps
    {
        if (!isset($this->depsByClinic[$clinicId])) {
            $deps = ($this->clinicDeps)($clinicId);
            if (!$deps instanceof ExportClinicDeps) {
                // قراردادِ کارخانه نقض شده — fail-closed، بدون fallback و بدون حدس.
                throw new RuntimeException('CLINIC_EXPORT_DEPS_FACTORY_INVALID');
            }
            $this->depsByClinic[$clinicId] = $deps;
        }

        return $this->depsByClinic[$clinicId];
    }

    // ================= 1) درخواست (فقط Enqueue) =================

    /**
     * درخواست Export — fail-fast روی مجوز/بازه؛ تولید فایل async.
     *
     * @return array<string, mixed>
     */
    public function request(int $actorUserId, string $type, ?string $from, ?string $to): array
    {
        // Clinic معتبر همین درخواست — مرزِ قابلِ اعتماد (`TrustedClinicEstablisher`
        // از عضویتِ تأییدشده). **پیش از** هر دسترسیِ Clinic-دار حل می‌شود تا
        // بستهٔ وابستگی فقط برای همین Clinic ساخته شود.
        $clinicId = $this->trustedClinicId();

        // Phase 3 Slice 4 — مجوزِ Clinic-scoped **پیش از** حلِ وابستگی‌های Clinic و
        // **پیش از** Enqueue: نبود/انکارِ `REPORT_READ` یا `EXPORT` در عضویتِ پایدار
        // همین Clinic ⇒ هیچ Jobی ساخته نمی‌شود (Cap سراسری کافی نیست).
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::REPORT_READ);
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::EXPORT);

        $deps = $this->depsFor($clinicId);

        $this->requireReportAccess($deps->reports, $actorUserId, $type);
        // CPMS-20261224-168: finance-type exports stay closed to a dual-role
        // building manager (same gate as ReportService::run).
        if ( ReportService::is_finance_type( $type ) && null !== ( new \ClinicCore\Application\Finance\BuildingFinanceConsentService() )->restricted_clinician_ids( $actorUserId, $clinicId ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy camelCase API (published signature unchanged).
            throw ReportException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, [ 'type' => $type ] );
        }
        $this->requireCap($actorUserId, RolesAndCapabilities::EXPORT, 'خروجی گرفتن از گزارش');

        // بازه را همین‌جا اعتبارسنجی می‌کنیم (خطای کاربر نباید به Job برود)
        $range = $deps->reports->validateRangeParams($type, $from, $to);
        [$scopeMode] = $deps->reports->resolveScope($actorUserId);

        $jobId = $this->jobs->enqueue('report.export', [
            'actor_id' => $actorUserId,
            'clinic_id' => $clinicId,
            'type' => $type,
            'from' => $range['from'],
            'to' => $range['to'],
        ], priority: 4, maxAttempts: 3);

        // Audit اکشن EXPORT با filters (audit-strategy)
        $this->audit->log(
            'EXPORT',
            $this->actor($actorUserId),
            'report',
            $jobId,
            null,
            null,
            ['type' => $type, 'job_id' => $jobId, 'clinic_id' => $clinicId],
            ['from' => $range['from'], 'to' => $range['to'], 'scope' => $scopeMode, 'phase' => 'request']
        );

        return [
            'job_id' => $jobId,
            'status' => 'queued',
            'type' => $type,
            'from' => $range['from'],
            'to' => $range['to'],
        ];
    }

    // ================= 2) تولید (Job report.export) =================

    /**
     * تولید فایل CSV — از ReportExportHandler صدا زده می‌شود.
     * مجوز/Scope دوباره بررسی می‌شود (اگر بین درخواست و اجرا Cap گرفته شده
     * باشد، Export انجام نمی‌شود — Secure by default).
     *
     * @param array<string, mixed> $payload
     */
    public function generate(array $payload): void
    {
        $actorUserId = (int) ($payload['actor_id'] ?? 0);
        $type = (string) ($payload['type'] ?? '');
        $from = isset($payload['from']) ? (string) $payload['from'] : null;
        $to = isset($payload['to']) ? (string) $payload['to'] : null;

        // (۱) اعتبارِ عددیِ شناسه — این **مجوز نیست**، فقط تعیینِ عملیات.
        $clinicId = $this->clinicIdFromJobPayload($payload);

        // (۲) مجوزِ tenant — **پیش از** هر دسترسیِ Clinic-دار. payload می‌تواند
        //     دستکاری‌شده باشد؛ capability سراسریِ WordPress به‌تنهایی اجازهٔ
        //     عبور از مرز Clinic را نمی‌دهد (Fail-Closed، بدون fallback).
        $this->requireClinicMembership($actorUserId, $clinicId);

        // (۳) Phase 3 Slice 4 — بازسنجیِ **مجوزهای Clinic-scoped** لازم برای تولید
        //     همان گزارشی که در Enqueue درخواست شده بود، فقط با واقعیت‌های پایدارِ
        //     Job (`clinic_id` + `actor_id`) — نه کاربر جاری، نه Scope باقی‌مانده.
        //     اگر actor بین Enqueue و اجرا معلق/لغو شده باشد ⇒ انکارِ قطعی **پیش از**
        //     اجرای گزارش، ساخت CSV، ذخیرهٔ فایل، اعلان و لاگِ موفقیت.
        $this->authorizeScopedForJob($actorUserId, $clinicId, RolesAndCapabilities::REPORT_READ);
        $this->authorizeScopedForJob($actorUserId, $clinicId, RolesAndCapabilities::EXPORT);

        // (۴) حالا — و فقط حالا — وابستگی‌های همان Clinic حل می‌شوند.
        $deps = $this->depsFor($clinicId);

        $restore = $this->bindJobClinic($clinicId);
        try {
            $this->generateInClinic($deps, $actorUserId, $clinicId, $type, $from, $to);
        } finally {
            $restore();
        }
    }

    /**
     * @param ExportClinicDeps $deps بستهٔ همان `$clinicId` — از `generate()`
     */
    private function generateInClinic(ExportClinicDeps $deps, int $actorUserId, int $clinicId, string $type, ?string $from, ?string $to): void
    {
        $this->requireReportAccess($deps->reports, $actorUserId, $type);
        $this->requireCap($actorUserId, RolesAndCapabilities::EXPORT, 'خروجی گرفتن از گزارش');

        $settings = $deps->settings;
        $maxRows = (int) $settings->get('reports.export_max_rows', 10000);
        $result = $deps->reports->run($actorUserId, $type, $from, $to, $maxRows);

        $retention_days = (int) $settings->get( 'reports.export_retention_days', 7 );
        $expires_at     = gmdate( 'Y-m-d H:i:s', time() + ( $retention_days * 86400 ) );

        $csv = self::buildCsv($result, $actorUserId);
        $storagePath = $deps->storage->store($csv, $clinicId, 'csv');

        // «فایل + اعلان» — payload اعلان مالکیت/مسیر/انقضا را حمل می‌کند
        $notifId = $deps->notifications->publishToUser(
            $clinicId,
            $actorUserId,
            NotificationEvents::REPORT_EXPORT_READY,
            [
                'report_label' => (string) $result['label'],
                'expires_at'   => Jalali::format_display_ymd( substr( $expires_at, 0, 10 ) ),
            ],
            null
        );
        if ($notifId === null) {
            throw new RuntimeException('CLINIC_EXPORT_NOTIFY_FAILED');
        }

        $row = $this->notificationRows->find($notifId);
        if ($row === null) {
            throw new RuntimeException('CLINIC_EXPORT_NOTIFY_FAILED');
        }

        // متادیتای فایل را به payload اعلان می‌چسبانیم (payload هرگز PHI ندارد —
        // فقط مسیر تصادفی storage و بازه)
        $payloadJson = json_decode((string) $row['payload_json'], true);
        $payloadJson['export'] = [
            'type' => $type,
            'from' => $result['from'],
            'to' => $result['to'],
            'scope' => $result['scope'],
            'file_path' => $storagePath,
            'file_name' => 'cpms-report-' . $type . '-' . $result['from'] . '_' . $result['to'] . '.csv',
            'expires_at' => $expires_at,
            'row_count' => is_array($result['rows'] ?? null) ? count($result['rows']) : 0,
        ];
        $this->notificationRows->updateById($notifId, [
            'payload_json' => (string) json_encode($payloadJson, JSON_UNESCAPED_UNICODE),
        ]);

        $this->op->info('report.export_ready', [
            'job_type' => 'report.export',
            'type' => $type,
            'clinic_id' => $clinicId,
            'notification_id' => $notifId,
        ]);
    }

    // ================= 3) دانلود محافظت‌شده =================

    /**
     * فهرست Exportهای خود Actor (از طریق اعلان‌های report_export_ready).
     *
     * @return array<string, mixed>
     */
    public function listFor(int $actorUserId): array
    {
        // Clinic مورد اعتماد همین درخواست — نه payload و نه «اولین Clinic».
        $clinicId = $this->trustedClinicId();

        // Cap سراسری (Defense in Depth) + مجوزِ scopedِ EXPORT + مالکیتِ پایدار
        // (فهرست فقط ردیف‌های خودِ actor در همین Clinic را برمی‌گرداند).
        $this->requireCap($actorUserId, RolesAndCapabilities::EXPORT, 'خروجی گرفتن از گزارش');
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::EXPORT);

        $rows = $this->notificationRows->forUser($clinicId, $actorUserId, false, 100, 0, NotificationEvents::REPORT_EXPORT_READY);

        return [
            'exports' => array_map(fn (array $row): array => $this->presentExport($row), $rows),
        ];
    }

    /**
     * دانلود — فقط مالک اعلان + cpms_export + Audit EXPORT (هر دانلود).
     *
     * @return array{file_name: string, content: string}
     */
    public function download(int $actorUserId, int $notificationId): array
    {
        // Clinic از مرزِ قابلِ اعتمادِ درخواست — storageِ همان Clinic استفاده
        // می‌شود، پس پیش از لمسِ فایل حل می‌شود.
        $clinicId = $this->trustedClinicId();

        // Phase 3 Slice 4 — مجوزِ Clinic-scoped **پیش از** هر خواندنِ ردیف/فایل:
        // Cap سراسری هیچ‌وقت جای مجوزِ member را نمی‌گیرد. ترتیب: مجوز → مالکیتِ
        // پایدار (recipient + clinic) → انقضا → خواندن.
        $this->requireCap($actorUserId, RolesAndCapabilities::EXPORT, 'خروجی گرفتن از گزارش');
        $this->authorizeScoped($actorUserId, $clinicId, RolesAndCapabilities::EXPORT);

        $deps = $this->depsFor($clinicId);

        $row = $this->notificationRows->find($notificationId);
        if ($row === null
            || (string) $row['template'] !== NotificationEvents::REPORT_EXPORT_READY
            || (int) $row['recipient_wp_user_id'] !== $actorUserId
            || (int) $row['clinic_id'] !== $clinicId) {
            throw ReportException::of('CLINIC_NOT_FOUND', 'خروجی یافت نشد', 404);
        }

        $payload     = json_decode( (string) $row['payload_json'], true );
        $export      = is_array( $payload ) && is_array( $payload['export'] ?? null ) ? $payload['export'] : null;
        $export_type = is_array( $export ) ? (string) ( $export['type'] ?? '' ) : '';
        // CPMS-20261224-177: refuse missing or unknown export types before reading files.
        if ( '' === $export_type || ! $deps->reports->isKnownType( $export_type ) ) {
            throw ReportException::of( 'CLINIC_NOT_FOUND', 'خروجی یافت نشد', 404 );
        }
        $this->require_print_export_support( $deps->reports, $export_type );
        // CPMS-20261224-168: a finance-type export file stays closed to a
        // dual-role building manager even when the export predates the gate.
        if ( ReportService::is_finance_type( $export_type ) && null !== ( new \ClinicCore\Application\Finance\BuildingFinanceConsentService() )->restricted_clinician_ids( (int) $row['recipient_wp_user_id'], (int) $row['clinic_id'] ) ) {
            throw ReportException::of( 'CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403, [ 'type' => $export_type ] );
        }
        if ($export === null || empty($export['file_path'])) {
            throw ReportException::of('CLINIC_NOT_FOUND', 'خروجی یافت نشد', 404);
        }

        if (!empty($export['expires_at']) && $export['expires_at'] < $this->db->nowUtcSql()) {
            $deps->storage->delete((string) $export['file_path']);
            throw ReportException::of('CLINIC_EXPORT_EXPIRED', 'مهلت دانلود این خروجی گذشته است', 410);
        }

        $content = $deps->storage->read((string) $export['file_path']);
        if ($content === null) {
            throw ReportException::of('CLINIC_NOT_FOUND', 'فایل خروجی حذف شده است', 404);
        }

        $this->audit->log(
            'EXPORT',
            $this->actor($actorUserId),
            'report',
            $notificationId,
            null,
            null,
            ['type' => (string) ($export['type'] ?? '')],
            ['phase' => 'download', 'from' => $export['from'] ?? null, 'to' => $export['to'] ?? null]
        );

        return [
            'file_name' => (string) ($export['file_name'] ?? 'cpms-report.csv'),
            'content' => $content,
        ];
    }

    // ================= Retention =================

    /**
     * پاک‌سازی فایل‌ها/اعلان‌های Export منقضی — از notif.dispatch صدا زده می‌شود.
     *
     * Job سیستمی است: بدون predicate کلینیک ثابت و بدون کاربر جاری.
     * هر ردیف Clinic خودش را حمل می‌کند (retention همان Clinic).
     */
    public function purgeExpired(): int
    {
        $rows = $this->db->fetchAll(
            'SELECT id, clinic_id, payload_json, created_at FROM ' . $this->db->table('cpms_notifications') .
            ' WHERE template = %s LIMIT 200',
            [NotificationEvents::REPORT_EXPORT_READY]
        );

        $purged = 0;
        $cutoffByClinic = [];
        foreach ($rows as $row) {
            $clinicId = (int) $row['clinic_id'];
            if ($clinicId <= 0) {
                continue;
            }
            // هر ردیف Clinic خودش را حمل می‌کند — retention **و** ریشهٔ storage
            // هم از پیکربندیِ همان Clinic می‌آید، نه از Clinicِ bootstrap.
            // `depsFor()` memo است، پس به‌ازای هر Clinic فقط یک‌بار حل می‌شود
            // (بدونِ N+1 در حلقه).
            $deps = $this->depsFor($clinicId);
            if (!isset($cutoffByClinic[$clinicId])) {
                $days = max(1, (int) $deps->settings->get('reports.export_retention_days', 7));
                $cutoffByClinic[$clinicId] = gmdate('Y-m-d H:i:s', time() - ($days * 86400)) . '.000';
            }
            if ((string) $row['created_at'] >= $cutoffByClinic[$clinicId]) {
                continue;
            }

            $payload = json_decode((string) $row['payload_json'], true);
            $path = (string) ($payload['export']['file_path'] ?? '');
            if ($path !== '') {
                try {
                    $deps->storage->delete($path);
                } catch (Throwable) {
                    // فایل از قبل حذف‌شده — ادامه
                }
            }
            $this->db->delete('cpms_notifications', ['id' => (int) $row['id']]);
            $purged++;
        }

        return $purged;
    }

    // ================= CSV Builder (Formula-Injection-safe) =================

    /**
     * ساخت CSV با BOM (Persian/Excel) + محافظت Formula-Injection (FR-21.x):
     * سلول‌های شروع‌شده با `= + - @` یا شامل Tab/CR ابتدایی → پیشوند `'`.
     *
     * @param array<string, mixed> $result
     */
    public static function buildCsv(array $result, int $actorUserId): string
    {
        $user = get_userdata($actorUserId);
        $userName = $user !== false ? $user->display_name : ('user-' . $actorUserId);

        $lines = [];
        $lines[] = '# CPMS Report: ' . (string) ($result['label'] ?? '');
        $lines[] = '# Type: ' . (string) ($result['type'] ?? '') . ' | Scope: ' . (string) ($result['scope'] ?? '');
        $lines[] = '# Range: ' . (string) ($result['from'] ?? '') . ' .. ' . (string) ($result['to'] ?? '')
            . ' (Jalali: ' . (string) ($result['from_jalali'] ?? '') . ' .. ' . (string) ($result['to_jalali'] ?? '') . ')';
        $lines[] = '# Generated: ' . gmdate('Y-m-d H:i:s') . ' UTC by ' . $userName . ' — محرمانه';
        $lines[] = '';

        $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
        if ($rows !== []) {
            $columns = array_keys($rows[0]);
            $display_columns = array_map(
                static fn ( string $column ): string => 'method' === $column ? 'روش پرداخت' : $column,
                $columns
            );

            $lines[] = self::csvRow( $display_columns );
            foreach ( $rows as $row ) {
                $cells = [];
                foreach ( $columns as $column ) {
                    $value = $row[ $column ] ?? '';
                    if ( 'method' === $column && is_scalar( $value ) ) {
                        $value = self::payment_method_label( (string) $value );
                    }
                    $cells[] = null === $value ? '' : ( is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value );
                }
                $lines[] = self::csvRow( $cells );
            }
            $lines[] = '';
        }

        $lines[] = self::csvRow(['summary_key', 'value']);
        $summary = is_array($result['summary'] ?? null) ? $result['summary'] : [];
        foreach ($summary as $k => $v) {
            $lines[] = self::csvRow([$k, is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v]);
        }
        if (isset($result['by_method']) && is_array($result['by_method'])) {
            $lines[] = '';
            $lines[] = self::csvRow( ['روش پرداخت', 'تعداد پرداخت', 'مبلغ ناخالص', 'بازپرداخت', 'مبلغ خالص'] );
            foreach ( $result['by_method'] as $method_row ) {
                $lines[] = self::csvRow(
                    [
                        self::payment_method_label( (string) ( $method_row['method'] ?? '' ) ),
                        (string) ( $method_row['payments'] ?? 0 ),
                        (string) ( $method_row['gross'] ?? 0 ),
                        (string) ( $method_row['refunded'] ?? 0 ),
                        (string) ( $method_row['net'] ?? 0 ),
                    ]
                );
            }
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    private static function payment_method_label( string $method ): string {
        return [
            'cash'         => 'نقدی',
            'card_to_card' => 'کارت به کارت',
            'card_pos'     => 'کارتخوان',
            'online'       => 'آنلاین',
            'other'        => 'سایر',
        ][ $method ] ?? $method;
    }

    /**
     * @param list<string> $cells
     */
    private static function csvRow(array $cells): string
    {
        return implode(',', array_map(static function ($cell): string {
            $cell = (string) $cell;
            // محافظت Formula-Injection: =,+,-,@ و کنترل‌کاراکترهای ابتدایی.
            // عددِ ساده (علامت اختیاری + ارقام، با اعشارِ ستون‌های DECIMAL(12,2))
            // متن نیست: پیشوند `'` مبلغ منفی را در Excel متنی می‌کرد (‎-1234 ← '-1234).
            $is_plain_number = preg_match( '/^[+-]?[0-9]+(?:\.[0-9]+)?$/D', $cell ) === 1;
            if ( ! $is_plain_number && preg_match( '/^[=+\-@\t\r\n]/', $cell ) === 1 ) {
                $cell = "'" . $cell;
            }
            if (preg_match('/[",\r\n]/', $cell) === 1) {
                $cell = '"' . str_replace('"', '""', $cell) . '"';
            }

            return $cell;
        }, $cells));
    }

    // ================= Tenant (HTTP vs Job) =================

    /**
     * Clinic معتبر مسیر درخواست (REST/staff) — کلاینت به‌تنهایی منبع اعتماد نیست.
     */
    private function trustedClinicId(): int
    {
        return App::scope()->clinicId;
    }

    /**
     * Clinic Job از payload است، نه کاربر جاری و نه Scope باقی‌ماندهٔ HTTP.
     *
     * @param array<string, mixed> $payload
     */
    private function clinicIdFromJobPayload(array $payload): int
    {
        $clinicId = (int) ($payload['clinic_id'] ?? 0);
        if ($clinicId <= 0) {
            throw new ScopeRequiredException(
                'CLINIC_SCOPE_REQUIRED',
                'خروجی گزارش مطب معتبر در payload ندارد. مطب از Job است، نه از کاربر جاری.',
                ['clinic_id' => $clinicId]
            );
        }

        return $clinicId;
    }

    /**
     * @return callable(): void بازگردانی Scope قبلی
     */
    private function bindJobClinic(int $clinicId): callable
    {
        $previous = ScopeContext::tryGet();
        App::resetScope();
        ScopeContext::set(ClinicScope::forClinic($clinicId));

        return static function () use ($previous): void {
            App::resetScope();
            if ($previous !== null) {
                ScopeContext::set($previous);
            }
        };
    }

    // ================= Authz =================

    /**
     * **Phase 3 Slice 4 — مجوزِ Clinic-scoped مسیرهای REST.**
     *
     * منبعِ Clinic فقط `trustedClinicId()` (استقرارِ مرزِ REST/عضویتِ تأییدشده)
     * است؛ Cap سراسریِ WordPress هرگز مجوزِ عبور از مرز Clinic نیست. روی انکار،
     * پاکتِ عمومیِ موجود (`CLINIC_PERMISSION_DENIED` / 403) برگردانده می‌شود تا
     * وجود/عدم‌وجودِ Clinic یا شیءِ دیگر افشا نشود.
     *
     * @throws ReportException
     */
    private function authorizeScoped(int $actorUserId, int $clinicId, string $permission): void
    {
        try {
            $this->authorization->authorize($actorUserId, $clinicId, $permission);
        } catch (AuthorizationException) {
            throw ReportException::of(
                'CLINIC_PERMISSION_DENIED',
                'دسترسی لازم را ندارید',
                403,
                ['capability' => $permission]
            );
        }
    }

    /**
     * **Phase 3 Slice 4 — مجوزِ Clinic-scoped در زمانِ اجرای Job.**
     *
     * این متد فقط با واقعیت‌های **پایدارِ** Job کار می‌کند: `clinic_id`ای که
     * سرور در Enqueue نوشته است و `actor_id` درخواست‌دهنده. نه کاربر جاری
     * (`wp_get_current_user`) مرجع است، نه Scope محیطی، نه «Clinic اول».
     *
     * انکار = شکستِ قطعیِ مجوز (نه ضعفِ مجوز): استثنا **پیش از** `ReportService::run`،
     * `buildCsv`، `LocalFileStorage::store`، اعلان و لاگِ موفقیت پرتاب می‌شود؛ پس
     * actorِ معلق/لغوشده هرگز artifact تولید نمی‌کند. کد/HTTP پایدارِ قبلی
     * (`CLINIC_EXPORT_CLINIC_NOT_AUTHORIZED` / 403) حفظ می‌شود تا قرارداد موجودِ
     * مسیرِ Job change نکند.
     *
     * @throws ReportException
     */
    private function authorizeScopedForJob(int $actorUserId, int $clinicId, string $permission): void
    {
        try {
            $this->authorization->authorize($actorUserId, $clinicId, $permission);
        } catch (AuthorizationException) {
            throw ReportException::of(
                'CLINIC_EXPORT_CLINIC_NOT_AUTHORIZED',
                'عضویت فعال و مجوز لازم برای خروجی گرفتن از این مطب وجود ندارد.',
                403,
                ['clinic_id' => $clinicId, 'capability' => $permission]
            );
        }
    }

    /**
     * **گارْدِ محدودِ Phase 2 برای عبور از مرز Clinic** (Slice 1B.1).
     *
     * چرا لازم است: `clinic_id` یک Job payload یک «انتخابِ عملیات» است، نه یک
     * ادعایِ مجوز. تا پیش از این، `generate()` فقط capability‌های **سراسریِ**
     * WordPress را می‌سنجید (`cpms_report_read` + `cpms_export` + cap نوع
     * گزارش) و سپس دادهٔ **همان** Clinicِ payload را صادر می‌کرد. یعنی یک
     * payload دستکاری‌شده می‌توانست با همان capability سراسری، خروجیِ Clinic
     * دیگری بگیرد (confused deputy).
     *
     * این گارْد عمداً **محدود** است:
     *  - فقط از primitive موجودِ عضویت استفاده می‌کند
     *    (`MembershipRepository::find_active()` = `cpms_clinic_memberships`
     *    با `status = 'active'`)؛
     *  - هیچ نقش/سیاستِ فاز ۳ را اختراع نمی‌کند؛
     *  - در نبودِ عضویتِ فعال **fail-closed** است: بدون fallback، بدون انتخابِ
     *    Clinic پیش‌فرض، بدونِ صدورِ خروجی.
     *
     * دامنهٔ کاربرد: فقط مسیرهایی که شناسهٔ Clinic از payload می‌آید. مسیر
     * REST نیازی به این گارْد ندارد چون Clinic آنجا از `TrustedClinicEstablisher`
     * (همان عضویتِ تأییدشده) می‌آید؛ افزودنِ دوبارهٔ آن در `request()` می‌توانست
     * نصبِ تک‌کلینیکی را که scope‌اش از `SystemClinicResolver` می‌آید بشکند.
     *
     */
    private function requireClinicMembership(int $actorUserId, int $clinicId): void
    {
        $denied = ReportException::of(
            'CLINIC_EXPORT_CLINIC_NOT_AUTHORIZED',
            'عضویت فعال در این مطب برای خروجی گرفتن لازم است.',
            403,
            ['clinic_id' => $clinicId]
        );

        if ($actorUserId <= 0 || get_userdata($actorUserId) === false) {
            throw $denied;
        }

        if ($this->memberships->find_active($clinicId, $actorUserId) === null) {
            throw $denied;
        }
    }

    private function require_print_export_support( ReportService $reports, string $type ): void {
        if ( ! $reports->supports_print_export( $type ) ) {
            throw ReportException::of( 'CLINIC_NOT_FOUND', 'نوع گزارش ناشناخته است', 404, [ 'type' => $type ] );
        }
    }

    private function requireReportAccess(ReportService $reports, int $actorUserId, string $type): void
    {
        if (!$reports->isKnownType($type)) {
            throw ReportException::of('CLINIC_NOT_FOUND', 'نوع گزارش ناشناخته است', 404, ['type' => $type]);
        }
        $this->require_print_export_support( $reports, $type );

        $this->requireCap($actorUserId, RolesAndCapabilities::REPORT_READ, 'گزارش‌ها');

        $user = get_userdata($actorUserId);
        if ($user === false) {
            throw ReportException::of('CLINIC_PERMISSION_DENIED', 'دسترسی لازم را ندارید', 403);
        }

    // phpcs:disable WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,WordPress.WhiteSpace.OperatorSpacing.NoSpaceAfter,Generic.Formatting.MultipleStatementAlignment.NotSameWarning,PEAR.Functions.FunctionCallSignature.Indent -- established camelCase host variables; security, SQL, i18n and escaping sniffs stay active
        $scope = ScopeContext::tryGet();
        $clinic_id = ( $scope !== null && (int) $scope->clinicId > 0 ) ? (int) $scope->clinicId : 0;
        $missing = [];
        foreach ($reports->typeCaps($type) as $cap) {
            if ( $clinic_id > 0 ) {
                $decision = App::authorization_service()->scoped_decision( $actorUserId, $clinic_id, $cap );
                if ( true === $decision ) {
                    continue;
                }
                if ( false === $decision ) {
                    $missing[] = $cap;
                    continue;
                }
            }
            if (!$user->has_cap($cap)) {
                $missing[] = $cap;
            }
        }
    // phpcs:enable
        if ($missing !== []) {
            throw ReportException::of(
                'CLINIC_PERMISSION_DENIED',
                'برای این گزارش Capability لازم ندارید: ' . implode(', ', $missing),
                403,
                ['type' => $type, 'missing' => $missing]
            );
        }
    }

    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- established PSR-style in this file: the added logic reuses the existing camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    private function requireCap(int $actorUserId, string $cap, string $what): void
    {
        // Scoped-first and FINAL: an ACTIVE membership decides (grant or deny),
        // so an explicit DENY outranks any WordPress-global capability and a
        // global `has_cap()` can never bypass the scoped engine. Only an actor
        // with no membership in this Clinic keeps the legacy capability path.
        // Scope is never inferred from the single-Clinic system resolution.
        $scope = ScopeContext::tryGet();
        if ( $scope !== null && $scope->clinicId > 0 && $actorUserId > 0 ) {
            $decision = App::authorization_service()->scoped_decision(
                $actorUserId,
                (int) $scope->clinicId,
                $cap
            );
            if ( true === $decision ) {
                return;
            }
            if ( false === $decision ) {
                throw ReportException::of(
                    'CLINIC_PERMISSION_DENIED',
                    "دسترسی لازم برای {$what} را ندارید",
                    403,
                    ['capability' => $cap, 'reason' => 'scoped']
                );
            }
        }
        $user = get_userdata($actorUserId);
        if ($user === false || !$user->has_cap($cap)) {
            throw ReportException::of(
                'CLINIC_PERMISSION_DENIED',
                "دسترسی لازم برای {$what} را ندارید",
                403,
                ['capability' => $cap]
            );
        }
    }
    // phpcs:enable


    /**
     * @return array{wp_user_id: int|null, role: string}
     */
    private function actor(int $actorUserId): array
    {
        $user = get_userdata($actorUserId);
        if ($user === false) {
            return ['wp_user_id' => null, 'role' => 'system'];
        }

        return ['wp_user_id' => $actorUserId, 'role' => $user->roles[0] ?? 'unknown'];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentExport(array $row): array
    {
        $payload = json_decode((string) $row['payload_json'], true);
        $export = is_array($payload['export'] ?? null) ? $payload['export'] : [];

        return [
            'notification_id' => (int) $row['id'],
            'type' => (string) ($export['type'] ?? ''),
            'from' => $export['from'] ?? null,
            'to' => $export['to'] ?? null,
            'scope' => $export['scope'] ?? null,
            'file_name' => $export['file_name'] ?? null,
            'expires_at' => $export['expires_at'] ?? null,
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
        ];
    }
}
