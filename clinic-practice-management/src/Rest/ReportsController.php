<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use ClinicCore\Application\Authorization\AuthorizationException;
use ClinicCore\Application\Reports\ExportService;
use ClinicCore\Application\Reports\ReportException;
use ClinicCore\Application\Reports\ReportService;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Auth\RolesAndCapabilities;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Validators\NationalIdValidator;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * G5 (F8 — گزارش‌ها):
 *  - GET  /reports                       — کاتالوگ گزارش‌های مجاز Actor
 *  - GET  /reports/{type}?from&to        — اجرای گزارش (cpms_report_read)
 *  - GET  /reports/{type}/print?from&to  — نسخه چاپی HTML با Watermark (بدون Dependency PDF)
 *  - POST /reports/{type}/export         — درخواست CSV async (cpms_export + Audit EXPORT)
 *  - GET  /reports/exports               — فهرست Exportهای خود Actor
 *  - GET  /reports/exports/{id}/download — دانلود محافظت‌شده (مالک + Audit)
 *
 * مسیر {type} به نوع‌های شناخته‌شدهٔ ReportService محدود است (بدون برخورد با
 * /exports). Phase 14 Slice 3 — «خواندن» از «چاپ/Export» جدا است: نوع‌های
 * فقط-خواندنی (مثل `walk_ins_recorded`) روی `GET /reports/{type}` مجازند و
 * عمداً روی `/print` و `/export` ثبت نمی‌شوند (۴۰۴) — افزودن یک نوع برای
 * خواندن، هیچ مجوزِ چاپ/خروجیِ جدیدی نمی‌سازد و `cpms_export` دست‌نخورده است.
 *
 * امنیت (Phase 3 Slice 4) — همان الگوی پذیرفته‌شدهٔ SMS:
 *  ۱) Nonce (CSRF) + Cap سراسریِ WordPress (Defense in Depth، فقط لایهٔ خشن)؛
 *  ۲) مجوزِ **Clinic-scoped** با `AuthorizationService` روی Clinicِ مورد اعتمادِ
 *     `App::scope()` (هرگز از payload) — عضویتِ فعالِ پایدار + مجوزِ درخواستی؛
 *  ۳) Deny صریحِ عضویت بر Grant/Preset غلبه می‌کند و نبودِ عضویت/تعلیق fail-closed
 *     است؛ پاکتِ خطا عمومی است تا وجودِ Clinic/شیءِ دیگر افشا نشود.
 */
final class ReportsController extends RestBase
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly ExportService $exports
    ) {
    }

    public function register_routes(): void
    {
        // Phase 14 Slice 3 — دو دامنهٔ مسیر از یک منبع حقیقت (متادیتای نوع در
        // ReportService): نوع‌های «خواندنی» و نوع‌های «چاپ/Export». یک نوع
        // فقط-خواندنی هرگز در الگوی چاپ/Export حاضر نیست، پس این دو مسیر برای
        // آن ۴۰۴ می‌دهند؛ هیچ Allowlist جدا و دستیِ دومی نگه‌داری نمی‌شود.
        $read_type         = '(?P<type>' . implode( '|', $this->reports->type_ids() ) . ')';
        $print_export_type = '(?P<type>' . implode( '|', $this->reports->type_ids( true ) ) . ')';

        register_rest_route(self::NS, '/reports', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $r) => $this->staff($r, RolesAndCapabilities::REPORT_READ, fn (): array => [
                    'reports' => $this->reports->catalog($this->userId($r)),
                ]),
                'permission_callback' => fn (WP_REST_Request $r)
                    // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
                    => $this->permScopedOrGlobal($r, RolesAndCapabilities::REPORT_READ),
            ],
        ]);

        register_rest_route(
            self::NS,
            '/reports/' . $read_type,
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => fn ( WP_REST_Request $r ) => $this->staff(
                        $r,
                        RolesAndCapabilities::REPORT_READ,
                        fn (): array => $this->reports->run(
                            $this->userId( $r ),
                            (string) $r['type'],
                            $r['from'] ?? null,
                            $r['to'] ?? null
                        )
                    ),
                    // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
                    'permission_callback' => fn ( WP_REST_Request $r ) => $this->permScopedOrGlobal(
                        $r,
                        RolesAndCapabilities::REPORT_READ
                    ),
                    'args'                => [
                        // اعتبارسنجی تاریخ در Service (CLINIC_VALIDATION_FAILED/422) —
                        // نه format:date وردپرس (400 rest_invalid_param)
                        'from' => [ 'required' => false, 'type' => 'string' ],
                        'to'   => [ 'required' => false, 'type' => 'string' ],
                    ],
                ],
            ]
        );

        register_rest_route(
            self::NS,
            '/reports/' . $print_export_type . '/print',
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => fn ( WP_REST_Request $r ) => $this->printView( $r ),
                    // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
                    'permission_callback' => fn ( WP_REST_Request $r ) => $this->permScopedOrGlobal(
                        $r,
                        RolesAndCapabilities::REPORT_READ
                    ),
                    'args'                => [
                        // اعتبارسنجی تاریخ در Service (CLINIC_VALIDATION_FAILED/422) —
                        // نه format:date وردپرس (400 rest_invalid_param)
                        'from' => [ 'required' => false, 'type' => 'string' ],
                        'to'   => [ 'required' => false, 'type' => 'string' ],
                    ],
                ],
            ]
        );

        register_rest_route(
            self::NS,
            '/reports/' . $print_export_type . '/export',
            [
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => fn ( WP_REST_Request $r ) => $this->staff(
                        $r,
                        RolesAndCapabilities::REPORT_READ,
                        fn (): array => $this->exports->request(
                            $this->userId( $r ),
                            (string) $r['type'],
                            $r['from'] ?? null,
                            $r['to'] ?? null
                        ),
                        202,
                        // EXPORT جداگانه لازم است (فقط REPORT_READ کافی نیست).
                        RolesAndCapabilities::EXPORT
                    ),
                    // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
                    'permission_callback' => fn ( WP_REST_Request $r ) => $this->permScopedOrGlobal(
                        $r,
                        RolesAndCapabilities::REPORT_READ
                    ),
                    'args'                => [
                        // اعتبارسنجی تاریخ در Service (CLINIC_VALIDATION_FAILED/422) —
                        // نه format:date وردپرس (400 rest_invalid_param)
                        'from' => [ 'required' => false, 'type' => 'string' ],
                        'to'   => [ 'required' => false, 'type' => 'string' ],
                    ],
                ],
            ]
        );

        register_rest_route(self::NS, '/reports/exports', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $r) => $this->staff(
                    $r,
                    RolesAndCapabilities::REPORT_READ,
                    fn (): array => $this->exports->listFor($this->userId($r)),
                    null,
                    // فهرست Exportها فقط با EXPORT مجاز است.
                    RolesAndCapabilities::EXPORT
                ),
                'permission_callback' => fn (WP_REST_Request $r)
                    // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
                    => $this->permScopedOrGlobal($r, RolesAndCapabilities::REPORT_READ),
            ],
        ]);

        register_rest_route(self::NS, '/reports/exports/(?P<id>\d+)/download', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $r) => $this->download($r),
                // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
                'permission_callback' => fn (WP_REST_Request $r) => $this->permScopedOrGlobal($r, RolesAndCapabilities::EXPORT),
            ],
        ]);
    }

    // ================= Print View (Watermark) =================

    /**
     * FR-19.3 — Watermark روی خروجی حساس: نسخه چاپی HTML (مرورگر → چاپ/PDF)
     * با Watermark کاربر+زمان+Scope. PDF سمت سرور = Backlog (پیش‌زمینه F6 —
     * بدون Dependency جدید).
     */
    private function printView( WP_REST_Request $r ): WP_REST_Response|WP_Error {
        $html = $this->printHtml( $r );
        if ( $html instanceof WP_Error ) {
            return $html;
        }

        // serve_request() runs a route's response data through wp_json_encode(),
        // so an HTML string would reach the browser quoted and escaped. The
        // documented way to answer a non-JSON body from a REST route is to write
        // it in `rest_pre_serve_request` and return true: the status and headers
        // are already sent from the response object, and WordPress then skips the
        // JSON encoding (WP 7.1.3 wp-includes/rest-api/class-wp-rest-server.php:
        // the `$served` filter runs before `$result = wp_json_encode(...)`).
        //
        // The listener answers once and removes itself, and a shutdown hook
        // removes it too when a caller inspects the response object without
        // serving it, so no later response is written by it. The status and
        // headers above are already sent by serve_request() before this filter
        // runs, so the body is the only thing left to write.
        // phpcs:disable Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- closure body on its own line, as above.
        $one_shot = static function ( $handled, $result, $request, $server ) use ( $html, &$one_shot ): bool {
            unset( $result, $request, $server );
            remove_filter( 'rest_pre_serve_request', $one_shot, PHP_INT_MAX );
            if ( true === $handled ) {
                return true;
            }
            echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderPrintHtml() escapes the dynamic values it writes.
            return true;
        };
        // phpcs:enable

        add_filter( 'rest_pre_serve_request', $one_shot, PHP_INT_MAX, 4 );
        register_shutdown_function(
            static function () use ( &$one_shot ): void {
                remove_filter( 'rest_pre_serve_request', $one_shot, PHP_INT_MAX );
            }
        );

        return new WP_REST_Response( $html, 200, [ 'Content-Type' => 'text/html; charset=UTF-8' ] );
    }

    /**
     * Capability, nonce and scope checks for the printable document.
     */
    private function printHtml( WP_REST_Request $r ): string|WP_Error
    {
        $error = $this->requireNonce($r);
        if ($error instanceof WP_Error) {
            return $error;
        }
        // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
        $perm = $this->permScopedOrGlobal($r, RolesAndCapabilities::REPORT_READ);
        if ($perm instanceof WP_Error) {
            return $perm;
        }
        $scoped = $this->requireScopedClinicPermission(RolesAndCapabilities::REPORT_READ);
        if ($scoped instanceof WP_Error) {
            return $scoped;
        }

        try {
            $result = $this->reports->run(
                $this->userId($r),
                (string) $r['type'],
                $r['from'] ?? null,
                $r['to'] ?? null
            );

            return $this->renderPrintHtml( $result, $this->userId( $r ) );
        } catch (ReportException $e) {
            return $this->error($e->errorCode, $e->httpStatus, $e->getMessage(), $e->data);
        } catch (ScopeRequiredException $e) {
            return $this->error($e->errorCode, $e->httpStatus(), $e->getMessage(), $e->data);
        } catch (\Throwable $e) {
            error_log( '[CPMS][ReportsController] print unexpected: ' . get_class( $e ) . ': ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention; the argument is exception text with the NID digit runs already masked.

            return $this->error('CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید');
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private function renderPrintHtml(array $result, int $actorUserId): string
    {
        $user = get_userdata($actorUserId);
        $who = $user !== false ? ($user->display_name !== '' ? $user->display_name : $user->user_login) : ('user-' . $actorUserId);
        $stamp = gmdate('Y-m-d H:i:s') . ' UTC';
        $watermark = htmlspecialchars($who . ' — ' . $stamp . ' — ' . (string) ($result['scope'] ?? ''), ENT_QUOTES);

        $rows = is_array($result['rows'] ?? null) ? $result['rows'] : [];
        $columns = $rows !== [] ? array_keys($rows[0]) : [];

        $thead = '';
        foreach ($columns as $c) {
            $thead .= '<th>' . htmlspecialchars((string) $c, ENT_QUOTES) . '</th>';
        }

        $tbody = '';
        foreach ($rows as $row) {
            $tbody .= '<tr>';
            foreach ($columns as $c) {
                $v = $row[$c] ?? '';
                $tbody .= '<td>' . htmlspecialchars(is_bool($v) ? ($v ? '1' : '0') : (string) $v, ENT_QUOTES) . '</td>';
            }
            $tbody .= '</tr>';
        }

        $summary = is_array($result['summary'] ?? null) ? $result['summary'] : [];
        $summaryHtml = '';
        foreach ($summary as $k => $v) {
            $summaryHtml .= '<span class="chip"><b>' . htmlspecialchars((string) $k, ENT_QUOTES) . '</b>: '
                . htmlspecialchars(is_array($v) ? (string) json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v, ENT_QUOTES)
                . '</span>';
        }

        return '<!DOCTYPE html><html lang="fa" dir="rtl"><head><meta charset="utf-8">'
            . '<title>' . htmlspecialchars((string) ($result['label'] ?? ''), ENT_QUOTES) . ' — CPMS</title>'
            . '<style>'
            . 'body{font-family:Tahoma,Vazirmatn,sans-serif;margin:24px;color:#111;position:relative;}'
            . 'h1{font-size:18px;margin:0 0 4px;}'
            . '.meta{color:#555;font-size:12px;margin-bottom:16px;}'
            . 'table{width:100%;border-collapse:collapse;font-size:12px;}'
            . 'th,td{border:1px solid #bbb;padding:4px 6px;text-align:right;}'
            . 'th{background:#f2f2f2;}'
            . '.chip{display:inline-block;background:#f6f6f6;border:1px solid #ddd;border-radius:4px;'
            . 'padding:2px 8px;margin:0 0 4px 4px;font-size:11px;}'
            . '.watermark{position:fixed;top:42%;left:50%;transform:translate(-50%,-50%) rotate(-24deg);'
            . 'font-size:34px;color:rgba(160,0,0,.13);white-space:nowrap;z-index:5;pointer-events:none;}'
            . '@media print{.watermark{position:absolute;}}'
            . '</style></head><body>'
            . '<div class="watermark">' . $watermark . '</div>'
            . '<h1>' . htmlspecialchars((string) ($result['label'] ?? ''), ENT_QUOTES) . '</h1>'
            . '<div class="meta">بازه: ' . htmlspecialchars((string) ($result['from'] ?? ''), ENT_QUOTES)
            . ' تا ' . htmlspecialchars((string) ($result['to'] ?? ''), ENT_QUOTES)
            . ' (' . htmlspecialchars((string) ($result['from_jalali'] ?? ''), ENT_QUOTES)
            . ' تا ' . htmlspecialchars((string) ($result['to_jalali'] ?? ''), ENT_QUOTES) . ')'
            . ' — Scope: ' . htmlspecialchars((string) ($result['scope'] ?? ''), ENT_QUOTES)
            . ' — چاپ: ' . $watermark . '</div>'
            . '<div>' . $summaryHtml . '</div>'
            . '<table><thead><tr>' . $thead . '</tr></thead><tbody>' . $tbody . '</tbody></table>'
            . '<p style="color:#777;font-size:10px;margin-top:18px">CPMS — خروجی حساس؛ تکثیر/اشتراک‌گذاری تابع سیاست حریم خصوصی مطب است.</p>'
            . '</body></html>';
    }

    // ================= Download (E17-style Stream) =================

    private function download(WP_REST_Request $r): WP_REST_Response|WP_Error
    {
        $error = $this->requireNonce($r);
        if ($error instanceof WP_Error) {
            return $error;
        }

        try {
            $file = $this->exports->download($this->userId($r), (int) $r['id']);
        } catch (ReportException $e) {
            return $this->error($e->errorCode, $e->httpStatus, $e->getMessage(), $e->data);
        } catch (ScopeRequiredException $e) {
            return $this->error($e->errorCode, $e->httpStatus(), $e->getMessage(), $e->data);
        } catch (\Throwable $e) {
            error_log( '[CPMS][ReportsController] download unexpected: ' . get_class( $e ) . ': ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention; the argument is exception text with the NID digit runs already masked.

            return $this->error('CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید');
        }

        // The REST server sends headers before this one-shot body hook.
        // phpcs:disable Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- closure matches the print route.
        $one_shot = static function ( $handled, $result, $request, $server ) use ( $file, &$one_shot ): bool {
            unset( $result, $request, $server );
            remove_filter( 'rest_pre_serve_request', $one_shot, PHP_INT_MAX );
            if ( true === $handled ) {
                return true;
            }
            echo $file['content']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV bytes from the export service.
            return true;
        };
        // phpcs:enable
        add_filter( 'rest_pre_serve_request', $one_shot, PHP_INT_MAX, 4 );
        register_shutdown_function(
            static function () use ( &$one_shot ): void {
                remove_filter( 'rest_pre_serve_request', $one_shot, PHP_INT_MAX );
            }
        );

        $response = new WP_REST_Response($file['content'], 200);
        $response->header('Content-Type', 'text/csv; charset=utf-8');
        $response->header('Content-Disposition', 'attachment; filename="' . rawurlencode($file['file_name']) . '"');
        $response->header('Cache-Control', 'private, max-age=0, no-cache');
        $response->header('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    // ================= Helpers =================

    /**
     * Endpoint کارمند مطب — Nonce + Capability + Envelope خطای گزارش.
     *
     * @template T
     * @param callable(): T $fn
     * @param string|null   $extraScopedCap مجوزِ Clinic-scopedِ اضافی برای همین Endpoint
     *                                     (مثلاً EXPORT در کنار REPORT_READ)
     */
    private function staff(
        WP_REST_Request $r,
        string $cap,
        callable $fn,
        ?int $status = null,
        ?string $extraScopedCap = null
    ): WP_REST_Response|WP_Error {
        $nonce = $this->requireNonce($r);
        if ($nonce instanceof WP_Error) {
            return $nonce;
        }
        // WordPress-independent business access: scoped authority first, legacy
        // WordPress-global capability as the fallback (see permScopedOrGlobal).
        // phpcs:ignore PEAR.Functions.FunctionCallSignature,Squiz.Functions.FunctionDeclarationArgumentSpacing -- single-line call idiom in this file.
        $perm = $this->permScopedOrGlobal($r, $cap);
        if ($perm instanceof WP_Error) {
            return $perm;
        }

        // Phase 3 Slice 4 — مجوزِ Clinic-scoped روی Clinicِ مورد اعتمادِ درخواست.
        $scoped = $this->requireScopedClinicPermission($cap);
        if ($scoped instanceof WP_Error) {
            return $scoped;
        }
        if ($extraScopedCap !== null) {
            $extra = $this->requireScopedClinicPermission($extraScopedCap);
            if ($extra instanceof WP_Error) {
                return $extra;
            }
        }

        try {
            return $this->success($fn(), $status ?? 200);
        } catch (ReportException $e) {
            // A missing report capability is a role denial, not a report
            // failure: answer the one Clinic-scoped permission envelope.
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- property names come from the error object
            if ( 'CLINIC_PERMISSION_DENIED' === $e->errorCode && 403 === $e->httpStatus ) {
                return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
            }

            return $this->error($e->errorCode, $e->httpStatus, $e->getMessage(), $e->data);
        } catch (ScopeRequiredException $e) {
            return $this->error($e->errorCode, $e->httpStatus(), $e->getMessage(), $e->data);
        } catch (\Throwable $e) {
            error_log( '[CPMS][ReportsController] unexpected: ' . get_class( $e ) . ': ' . NationalIdValidator::redact_digits( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- established controller convention; the argument is exception text with the NID digit runs already masked.

            return $this->error('CLINIC_INTERNAL_ERROR', 500, 'خطای داخلی سرور — لطفاً دوباره تلاش کنید');
        }
    }

    private function userId(WP_REST_Request $r): int
    {
        return (int) (wp_get_current_user()->ID ?: 0);
    }

    /**
     * **Phase 3 Slice 4 — مجوزِ Clinic-scoped** (همان الگوی پذیرفته‌شدهٔ SMS).
     *
     * Invariants:
     *  - Clinicِ مورد اعتماد فقط از `App::scope()` می‌آید (استقرارِ مرز REST از
     *    عضویتِ تأییدشده) — نه از payload و نه از هدر خام؛
     *  - Cap سراسریِ WordPress به‌تنهایی مجوزِ Clinic نیست — عضویتِ فعالِ پایدار و
     *    مجوزِ درخواستی هر دو لازم‌اند؛
     *  - Deny صریحِ عضویت بر Grant/Preset غلبه می‌کند؛ عضویتِ معلق/غیرعضو
     *    fail-closed است؛
     *  - روی انکار: هیچ خواندن/نوشتنِ tenant-دار، هیچ Job و هیچ Side-effect.
     *
     * قرارداد خطا: پاکتِ عمومیِ `CLINIC_PERMISSION_DENIED` / 403 تا وجودِ Clinic یا
     * شیءِ دیگری افشا نشود. بررسی‌های خشنِ قبلی (Nonce + Cap سراسری) دست‌نخورده
     * مانده‌اند (Defense in Depth) و پیش از این helper اجرا می‌شوند.
     */
    /**
     * WordPress-independent business access: the scoped authority of the
     * explicitly established Clinic decides first; the legacy WordPress-global
     * capability stays as the backward-compatible fallback. Never a widening —
     * the scoped engine requires an ACTIVE membership and the same capability
     * with DENY precedence, and the handlers re-check scope (`REPORT_READ`).
     */
    // phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase,PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket,Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceAfterOpen,Generic.WhiteSpace.ArbitraryParenthesesSpacing.SpaceBeforeClose,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- established PSR-style in this file: the added logic reuses the existing camelCase signatures/properties; security, SQL, i18n and escaping sniffs stay active.
    private function permScopedOrGlobal(WP_REST_Request $r, string $cap): bool|WP_Error
    {
        $nonce = $this->requireNonce($r);
        if ($nonce instanceof WP_Error) {
            return $nonce;
        }
        $user_id = (int) get_current_user_id();
        if ($user_id <= 0) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        $scope = ScopeContext::tryGet();
        if ($scope !== null && (int) $scope->clinicId > 0) {
            $decision = App::authorization_service()->scoped_decision($user_id, (int) $scope->clinicId, $cap);
            if (true === $decision) {
                return true;
            }
            if (false === $decision) {
                // An ACTIVE membership is final: explicit DENY outranks a
                // WordPress-global capability and `has_cap()` never bypasses it.
                return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
            }
        }

        return $this->requireCap($cap);
    }
    // phpcs:enable


    private function requireScopedClinicPermission(string $cap): bool|WP_Error
    {
        $userId = (int) get_current_user_id();
        if ($userId <= 0) {
            return $this->error( 'CLINIC_UNAUTHORIZED', 401, 'وارد نشده‌اید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }

        try {
            $clinicId = App::scope()->clinicId;
        } catch (\Throwable) {
            // Scope قابلِ اعتماد وجود ندارد ⇒ Fail-Closed، بدون حدسِ Clinic.
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }
        if ($clinicId <= 0) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }

        try {
            App::authorization_service()->authorize($userId, $clinicId, $cap);
        } catch (AuthorizationException) {
            return $this->error( 'CLINIC_PERMISSION_DENIED', 403, 'دسترسی ندارید', [ RestClinicContext::UNIFORM_403_MARKER => true ] );
        }

        return true;
    }
}
