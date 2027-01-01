<?php

declare(strict_types=1);

namespace ClinicCore\Application\Booking;

use ClinicCore\Application\Auth\PatientAccess;
use ClinicCore\Application\Auth\PatientSessionScope;
use ClinicCore\Application\Notifications\NotificationService;
use ClinicCore\Application\Notifications\SmsService;
use ClinicCore\Application\Patients\PatientIdentityActivator;
use ClinicCore\Application\Patients\PatientService;
use ClinicCore\Application\Scope\ScopeContext;
use ClinicCore\Application\Scope\ScopeRequiredException;
use ClinicCore\Bootstrap\App;
use ClinicCore\Domain\Booking\BookingException;
use ClinicCore\Domain\Booking\BookingWindow;
use ClinicCore\Domain\Clinical\DoctorDisplayName;
use ClinicCore\Domain\Licensing\LicenseGate;
use ClinicCore\Domain\Machine\AppointmentMachine;
use ClinicCore\Domain\Machine\InvalidTransitionException;
use ClinicCore\Domain\Machine\VisitMachine;
use ClinicCore\Domain\Patients\PatientIdentityException;
use ClinicCore\Domain\Notifications\NotificationEvents;
use ClinicCore\Domain\Sms\SmsEvents;
use ClinicCore\Domain\Slots\DurationResolver;
use ClinicCore\Domain\Time\Jalali;
use ClinicCore\Domain\Time\PersianDigits;
use ClinicCore\Domain\Validators\MobileValidator;
use ClinicCore\Domain\Validators\NationalIdValidator;
use ClinicCore\Domain\Validators\VisibleText;
use ClinicCore\Infrastructure\Audit\AuditLogger;
use ClinicCore\Infrastructure\Db\CpmsDb;
use ClinicCore\Infrastructure\Logging\OpLogger;
use ClinicCore\Infrastructure\Repository\AppointmentRepository;
use ClinicCore\Infrastructure\Repository\MembershipRepository;
use ClinicCore\Infrastructure\Repository\PatientLoginRepository;
use ClinicCore\Infrastructure\Repository\PatientRepository;
use ClinicCore\Infrastructure\Repository\SlotRepository;
use ClinicCore\Infrastructure\Security\Idempotency;
use ClinicCore\Settings\Settings;
use ClinicCore\Settings\SettingsFactory;
use Throwable;

/**
 * سرویس نوبت‌دهی (F3) — قلب Concurrency/Idempotency پروژه.
 *
 * تضمین‌ها (مطابق تصمیمات کارفرما F3):
 *  - **DB-level Double-Booking**: Claim/Book با Conditional UPDATE (شمارنده‌ها) +
 *    Row Lock (FOR UPDATE) در Transaction — تضمین TP-03 در لایه DB (ADR-0004).
 *  - **Idempotency**: `Idempotency-Key` روی confirm/reschedule — Replay = پاسخ Origin.
 *  - **Duration Snapshot**: `appointments.duration_min/slot_end_time` از Slot کپی می‌شود؛
 *    تغییر Default بعدی هیچ نوبت موجودی را تغییر نمی‌دهد (ADR-0017, TP-21).
 *  - **LicenseGate**: هر عملیات Protected از Seam مرکزی — **بدون هیچ Network Call**
 *    مستقیم به License Server (ADR-0023, C3).
 *  - **Audit/OpLog**: Audit = Hash-Chain محافظت‌شده (ADR-0008)؛ OpLog/خطا = Masked
 *    (بدون PHI خام در Log عملیاتی یا پاسخ خطا).
 *  - زمان‌بندی: همه مقادیر UTC در DB (ADR-0013)؛ نمایش Jalali فقط در View (ADR-0013).
 */
final class BookingService
{
    private const ACTIVE_STATUSES = ['pending', 'confirmed'];
    private const EP_CONFIRM = 'booking/confirm';
    private const EP_RESCHEDULE = 'booking/reschedule';

    /** A failed SELECT ... FOR UPDATE is transient, never a missing Location. */
    private const LOCK_BUSY_CODE = 'CLINIC_BOOKING_BUSY';
    private const LOCK_BUSY_HTTP = 503;
    private const LOCK_BUSY_TEXT = 'سامانه موقتاً مشغول است؛ لطفاً دوباره تلاش کنید.';

    /**
     * Bounded, non-PII context of a failed read, emitted after rollback if a
     * transaction was open when the failure was detected. Driver text is
     * deliberately excluded: it can contain statement literals and values.
     *
     * @var array<string, mixed>|null
     */
    private ?array $lock_failure_context = null;

    /** Depth of booking_transaction() frames; >0 means defer diagnostics. */
    private int $booking_tx_depth = 0;

    /**
     * Test-only decision clock seam (null = real wall clock). When set, now()
     * returns this closure's instant so the confirm() expiry decision and its
     * conditional release share one fixed sub-second instant deterministically.
     *
     * @var (\Closure(): \DateTimeImmutable)|null
     */
    private ?\Closure $decision_clock = null;

    private readonly MembershipRepository $memberships;

    /** فعال‌سازِ هویتِ سازمانی برای مسیرِ N-1 ( ساختِ بیمارِ جدیدِ OTP-verified ). */
    private readonly PatientIdentityActivator $identities;

    public function __construct(
        private readonly CpmsDb $db,
        private readonly SlotRepository $slots,
        private readonly AppointmentRepository $appointments,
        private readonly PatientRepository $patients,
        private readonly SettingsFactory $settingsFactory,
        private readonly LicenseGate $licenseGate,
        private readonly AuditLogger $audit,
        private readonly OpLogger $op,
        private readonly Idempotency $idem,
        private readonly SmsService $sms,
        private readonly ?NotificationService $notifications = null,
        ?MembershipRepository $memberships = null,
        ?PatientIdentityActivator $identities = null,
        private readonly ?PatientSessionScope $session_scope = null,
        private readonly ?PatientAccess $patient_access = null
    ) {
        $this->memberships = $memberships ?? new MembershipRepository( $this->db );
        // Organization Patient Identity activation is not optional on the
        // new-patient path; the nullable argument only keeps existing
        // call-sites source-compatible (scope-neutral default).
        $this->identities = $identities ?? PatientService::default_identity_activator( $this->db );
    }

    /**
     * پیکربندیِ یک Clinicِ **صریح و معتبر** — نقطهٔ یکتای دسترسیِ این سرویس به Settings.
     *
     * چرا این متد وجود دارد: این سرویس یک `Settings`ِ متعلق به «Clinicِ محیطیِ
     * زمانِ ساخت» نگه می‌داشت، در حالی که ثبتِ مسیرهای REST در `rest_api_init`
     * پیش از برقراری هر Scope‌ای انجام می‌شود — یعنی (الف) ساختش در نصبِ
     * چند-Clinicه bootstrap را می‌انداخت و (ب) policyِ رزروِ هر عملیات با
     * پیکربندیِ Clinicِ دیگری سنجیده می‌شد (A1/A4 برای پزشکِ Clinic دیگر).
     *
     * قاعدهٔ الزامی: هر خواندنِ Settings باید Clinic‌اش را از منبعِ **معتبرِ
     * همان عملیات** بگیرد — ردیفِ پایدارِ پزشک/نوبت، یا Scopeِ معتبرِ کارکنان.
     * هرگز: `clinic_id` خامِ درخواست/شورت‌کد، کاربرِ جاری، Clinic اول، clinic 1.
     *
     * کشِ `SettingsFactory` با کلیدِ `clinicId` است، پس فراخوانیِ مکرر در یک
     * عملیات هزینه‌ای ندارد.
     */
    private function settingsFor(int $clinicId): Settings
    {
        return $this->settingsFactory->forClinic($clinicId);
    }

    // ================= A1 — Availability (Public) =================

    /**
     * تقویم آزاد (Jalali UI) — `{days:[{date, jalali, slots:[{time, capacity_left, duration_min, slot_id, location_id}]}]}`.
     * اکنون slot_id و location_id را برمی‌گرداند تا کلاینت بتواند هویت دقیق اسلات را انتخاب کند (چند-Location).
     *
     * @return array{days: list<array<string, mixed>>}
     */
    // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published camelCase parameter names (PHP 8 named-argument contract).
    public function availability( int $clinicianId, ?string $fromDate = null, ?string $toDate = null, ?int $clinicId = null, ?callable $clinic_visible = null ): array
    {
        // Phase 8 Slice 4 — optional Clinic selector (BC: omitted ⇒ home Clinic).
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established camelCase local of this method.
        $clinicId = $this->resolve_booking_clinic( $clinicianId, $clinicId );
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established Clinic local.
        if ( null !== $clinic_visible && ! $clinic_visible( $clinicId ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404 );
        }

        // Clinic lifecycle policy - public advertisement boundary: a suspended
        // Clinic publishes no bookable slots. Returns the established public
        // fail-closed shape (HTTP 200, empty days) instead of an error, so the
        // shortcode/REST surface never advertises new demand and leaks nothing about
        // why. Non-locking read on purpose: every demand-CREATING path re-checks the
        // lifecycle under the Organization -> Clinic prefix, so an advertisement
        // read that races a transition cannot produce an appointment.
        // Narrow naming ignore for the established camelCase local of this method
        // (same convention already used elsewhere in this file). No security sniff is
        // suppressed by it.
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        if ( $this->clinic_is_suspended( $clinicId ) || ! $this->clinic_organization_is_active( $clinicId ) ) {
            return ['days' => []];
        }

        // لحظهٔ مرجعِ یکتا برای کل این درخواست (Clock B — UTC پایدار).
        $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        if ($fromDate === null || $toDate === null) {
            // پنجرهٔ پیش‌فرض از تقویم محلیِ Locationهای دارای برنامهٔ فعالِ پزشک
            // ساخته می‌شود (دادهٔ پایدار) — نه از روز gmdate سرور (قاب UTC).
            $window = $this->defaultAvailabilityWindow($clinicId, $clinicianId, $nowUtc);
            if ($window === null) {
                // بدون Location فعالِ قابل‌اعتماد: پاسخ ۲۰۰ با روزهای خالی
                // (fail-closed بدون خطا — Phase3Slice6B: endpoint عمومی ۲۰۰ می‌ماند).
                return ['days' => []];
            }
            $from = $fromDate ?? $window[0];
            $to = $toDate ?? $window[1];
        } else {
            $from = $this->parseYmd($fromDate, 'from');
            $to = $this->parseYmd($toDate, 'to');
        }

        $spanDays = (int) (($this->ts($to) - $this->ts($from)) / 86400) + 1;
        // A1 — policy از Clinicِ **پایدارِ همان پزشک** (requireClinician بالا).
        if ($spanDays < 1 || $spanDays > (int) $this->settingsFor($clinicId)->get('booking.max_future_days', 60) + 2) {
            throw BookingException::of('CLINIC_VALIDATION_FAILED', 'بازه تاریخ نامعتبر است (حداکثر ۶۰ روز)');
        }

        // کران [from, to] صرفاً مرز کارایی است؛ «گذشته» به‌صورت per-row نسبت به
        // تقویم محلیِ Locationِ همان ردیف تعیین می‌شود (دو ساعت: Clock B = UTC
        // پایدار، Clock A = wall-clock محلیِ Location).
        $rows = $this->filterNotLocallyPast(
            $this->slots->availabilityCandidates($clinicId, $clinicianId, $from, $to),
            $clinicId,
            $nowUtc
        );
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        $clinic_id        = (int) $clinicId;
        $location_details = $this->location_details_map(
            array_map( 'intval', array_column( $rows, 'location_id' ) ),
            $clinic_id
        );

        $grouped = [];
        foreach ($rows as $row) {
            $location_id = (int) ( $row['location_id'] ?? 0 );
            $location    = $location_details[ $location_id ] ?? null;
            if ( $location === null ) {
                // The public A1 contract exposes only active Locations owned by
                // this Clinic; a stale/malformed slot is not a selectable offer.
                continue;
            }

            $date = (string) $row['slot_date'];
            $grouped[$date][] = [
                'time'             => substr( (string) $row['slot_time'], 0, 5 ),
                'capacity_left'    => (int) $row['capacity_left'],
                'duration_min'     => (int) $row['duration_min'],
                'slot_id'          => (int) ( $row['id'] ?? 0 ),
                'location_id'      => $location_id,
                'location_name'    => $location['name'],
                'location_address' => $location['address'],
            ];
        }

        // CPMS-20261224-065 part C1 — a date the practice closed is not offered as
        // bookable here. It is still listed, with no slots and a Persian "closed"
        // note, so the visitor sees the day and the reason instead of a gap.
        $closed = $this->closed_dates_in_range( $clinic_id, $from, $to );

        $days = [];
        foreach ($grouped as $date => $slots) {
            $holiday = $closed[ $date ] ?? null;
            $days[]  = [
                'date'        => $date,
                'jalali'      => Jalali::format_display_ymd( $date ),
                'slots'       => null === $holiday ? $slots : [],
                'closed'      => null !== $holiday,
                'closed_note' => null === $holiday
                    ? ''
                    : \ClinicCore\Application\Scheduling\ClinicHolidayCalendar::closed_note( $holiday ),
            ];
        }

        // A closed date inside the window that produced no slot rows is
        // still named, so the closure is visible rather than silently absent.
        foreach ( $closed as $date => $holiday ) {
            if ( ! isset( $grouped[ $date ] ) ) {
                $days[] = [
                    'date'        => $date,
                    'jalali'      => Jalali::format_display_ymd( $date ),
                    'slots'       => [],
                    'closed'      => true,
                    'closed_note' => \ClinicCore\Application\Scheduling\ClinicHolidayCalendar::closed_note( $holiday ),
                ];
            }
        }

        usort( $days, static fn ( array $a, array $b ): int => strcmp( (string) $a['date'], (string) $b['date'] ) );

        return ['days' => $days];
    }

    /**
     * The closed dates of this Clinic inside an inclusive range, or an empty map.
     *
     * CPMS-20261224-065 part C1/C2 — the only tolerated failure is a site that has
     * not run migration 2026_12_25_0038 yet. Each other failure is logged and
     * surfaced, so a read error does not turn a closed day into a bookable one.
     *
     * @return array<string, array<string, mixed>>
     */
    private function closed_dates_in_range( int $clinic_id, string $from_gregorian, string $to_gregorian ): array {
        $calendar = new \ClinicCore\Application\Scheduling\ClinicHolidayCalendar( $this->db );
        if ( ! $calendar->calendar_is_installed() ) {
            return [];
        }

        try {
            return $calendar->closed_dates_between_strict( $clinic_id, $from_gregorian, $to_gregorian );
        } catch ( \Throwable $e ) {
            $this->op->error(
                'booking.holiday_range_failed',
                [
                    'clinic_id' => $clinic_id,
                    'reason'    => $e->getMessage(),
                ]
            );

            throw BookingException::of(
                'CLINIC_CALENDAR_UNAVAILABLE',
                'تقویم تعطیلی مطب خوانده نشد؛ برای جلوگیری از نمایش روز تعطیل به‌عنوان روز قابل رزرو، فهرست نوبت‌ها نشان داده نشد. لطفاً دوباره تلاش کنید.',
                503
            );
        }
    }

    private function parseYmd(string $value, string $label): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            throw BookingException::of('CLINIC_VALIDATION_FAILED', "{$label} باید به فرمت YYYY-MM-DD باشد");
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d') !== $value) {
            throw BookingException::of('CLINIC_VALIDATION_FAILED', "{$label} نامعتبر است");
        }

        return $value;
    }

    private function ts(string $ymd): int
    {
        return (new \DateTimeImmutable($ymd, new \DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * پنجرهٔ پیش‌فرض availability (Phase 6 Slice 2): از تقویم محلیِ Locationهای
     * دارای برنامهٔ فعالِ پزشک در کلینیک معتبر. نقطهٔ شروع = کمینهٔ «امروزِ
     * محلی» میان Locationها تا هیچ Locationی به‌دلیل اختلاف قاب پنهان نشود.
     * بدون Location فعالِ قابل‌اعتماد → null (لایهٔ بالا روزهای خالی برمی‌گرداند).
     *
     * @return array{0: string, 1: string}|null
     */
    private function defaultAvailabilityWindow(int $clinicId, int $clinicianId, \DateTimeImmutable $nowUtc): ?array
    {
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT location_id FROM ' . $this->db->table('cpms_schedule') . '
             WHERE clinic_id = %d AND clinician_id = %d AND is_active = 1 AND location_id IS NOT NULL',
            [$clinicId, $clinicianId]
        );
        $tzByLocation = $this->locationTimezoneMap(
            array_map('intval', array_column($rows, 'location_id')),
            $clinicId
        );

        $minToday = null;
        foreach ($tzByLocation as $tz) {
            if (!$tz instanceof \DateTimeZone) {
                continue; // fail-closed: Location نامعتبر در پنجرهٔ پیش‌فرض اثر ندارد
            }
            $today = $nowUtc->setTimezone($tz)->format('Y-m-d');
            if ($minToday === null || $today < $minToday) {
                $minToday = $today;
            }
        }

        if ($minToday === null) {
            return null;
        }

        return [
            $minToday,
            (new \DateTimeImmutable($minToday, new \DateTimeZone('UTC')))->modify('+29 days')->format('Y-m-d'),
        ];
    }

    /**
     * نگاشت یک‌بارهٔ Location → DateTimeZone برای کلینیک معتبر (Phase 6 Slice 2).
     * مقدار null به‌معنای fail-closed است (Location نامفقود، متعلق به Clinic
     * دیگر، یا timezone نامعتبر) — مصرف‌کننده موظف است چنین ردیف‌هایی را نادیده
     * بگیرد و هرگز به سرور/کلینیک/وردپرس fallback نکند.
     *
     * @param list<int> $locationIds
     * @return array<int, \DateTimeZone|null>
     */
    private function locationTimezoneMap(array $locationIds, int $clinicId): array
    {
        $map = [];
        if ($locationIds === []) {
            return $map;
        }
        $ids = array_values(array_unique($locationIds));
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $this->db->fetchAll(
            'SELECT id, clinic_id, timezone FROM ' . $this->db->table( 'cpms_locations' ) . " WHERE id IN ({$placeholders}) AND is_active = 1",
            $ids
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        foreach ($ids as $id) {
            $row = $byId[$id] ?? null;
            if ($row === null || (int) $row['clinic_id'] !== $clinicId) {
                $map[ $id ] = null;
                continue;
            }
            $timezone = trim( (string) ( $row['timezone'] ?? '' ) );
            if ( '' === $timezone || ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
                $map[ $id ] = null;
                continue;
            }
            try {
                $map[ $id ] = new \DateTimeZone( $timezone );
            } catch (\Throwable) {
                $map[ $id ] = null;
            }
        }

        return $map;
    }

    /**
     * Public, tenant-scoped Location display data for slots surviving A1's
     * availability and Location-local time filters. Inactive or foreign rows
     * never become Location options on the public surface.
     *
     * @param list<int> $location_ids
     * @return array<int, array{name:string, address:string}>
     */
    private function location_details_map( array $location_ids, int $clinic_id ): array {
        $ids = array_values( array_unique( array_filter( $location_ids, static fn ( int $id ): bool => $id > 0 ) ) );
        if ( $ids === [] ) {
            return [];
        }

        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $rows         = $this->db->fetchAll(
            'SELECT id, clinic_id, name, address FROM ' . $this->db->table( 'cpms_locations' )
            . " WHERE clinic_id = %d AND is_active = 1 AND id IN ({$placeholders})",
            array_merge( [ $clinic_id ], $ids )
        );

        $details = [];
        foreach ( $rows as $row ) {
            $location_id = (int) ( $row['id'] ?? 0 );
            if ( $location_id <= 0 || (int) ( $row['clinic_id'] ?? 0 ) !== $clinic_id ) {
                continue;
            }
            $details[ $location_id ] = [
                'name'    => trim( (string) ( $row['name'] ?? '' ) ),
                'address' => trim( (string) ( $row['address'] ?? '' ) ),
            ];
        }

        return $details;
    }

    /**
     * فیلتر per-row اسلات‌های «هنوز نگذشته در تقویم محلیِ Location خودشان»
     * (Phase 6 Slice 2). ردیف‌های متعلق به Location نامعتبر fail-closed حذف
     * می‌شوند. لحظهٔ مرجع UTC یک‌بار برای کل پاسخ با tz محلیِ هر Location
     * تطبیق داده می‌شود؛ مقدار محلیِ تاریخ/زمان به‌ازای هر tz کش می‌شود تا
     * شکل N+1 وجود نداشته باشد.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function filterNotLocallyPast(array $rows, int $clinicId, \DateTimeImmutable $nowUtc): array
    {
        if ($rows === []) {
            return [];
        }
        $locationIds = [];
        foreach ($rows as $row) {
            $id = (int) ($row['location_id'] ?? 0);
            if ($id > 0) {
                $locationIds[] = $id;
            }
        }
        $tzByLocation = $this->locationTimezoneMap($locationIds, $clinicId);
        $localNowCache = [];
        $kept = [];
        foreach ($rows as $row) {
            $tz = $tzByLocation[(int) ($row['location_id'] ?? 0)] ?? null;
            if (!$tz instanceof \DateTimeZone) {
                continue; // fail-closed — بدون حدس زدن
            }
            $tzName = $tz->getName();
            if (!isset($localNowCache[$tzName])) {
                $local = $nowUtc->setTimezone($tz);
                $localNowCache[$tzName] = [$local->format('Y-m-d'), $local->format('H:i:s')];
            }
            [$today, $nowTime] = $localNowCache[$tzName];
            $date = (string) $row['slot_date'];
            $time = substr((string) $row['slot_time'], 0, 8);
            if ( BookingWindow::slotUtcInstant( $date, $time, $tz ) === null ) {
                continue; // nonexistent/repeated Location-local wall time: never offer it
            }
            if ($date > $today || ($date === $today && $time > $nowTime)) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    // ================= A4 — Quote (Public) =================

    /**
     * @return array{available: bool, capacity_left: int, slot_id?: int, location_id?: int}
     */
    // phpcs:ignore Squiz.Functions.FunctionDeclarationArgumentSpacing, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
    // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published camelCase parameter names (PHP 8 named-argument contract).
    public function quote( int $clinicianId, string $slotDate, string $slotTime, ?int $slotId = null, ?int $locationId = null, ?callable $clinic_visible = null ): array
    {
        // Phase 8 Slice 4 — the PERSISTED slot decides the Clinic when an exact
        // slot id is supplied (shared-clinician support). No client-supplied
        // Clinic value participates in this decision.
        $clinicId = $this->requireClinician($clinicianId);
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published camelCase parameter (PHP 8 named-argument contract).
        if ( $slotId !== null && $slotId > 0 ) {
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published camelCase parameter (PHP 8 named-argument contract).
            $clinicId = $this->clinic_for_persisted_slot( $clinicId, $clinicianId, $slotId, $clinic_visible );
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established Clinic local.
        } elseif ( null !== $clinic_visible && ! $clinic_visible( $clinicId ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404 );
        }

        // Clinic lifecycle policy - public advertisement boundary: a suspended Clinic
        // never reports bookable capacity, so the public flow cannot advance to
        // OTP/hold. Same fail-closed shape as an unavailable slot.
        // Narrow naming ignore for the established camelCase local of this method; no
        // security sniff is suppressed by it.
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        if ( $this->clinic_is_suspended( $clinicId ) || ! $this->clinic_organization_is_active( $clinicId ) ) {
            return ['available' => false, 'capacity_left' => 0];
        }

        // A4 — policy از Clinicِ **پایدارِ همان پزشک** (requireClinician بالا).
        $settings = $this->settingsFor($clinicId);
        $minLead = (int) $settings->get('booking.min_lead_hours', 2);

        // Resolve slot (exact identity preferred) — پیش از هر ارزیابی زمانی، تا
        // سیاست روی اسلاتِ واقعی با تقویم محلیِ Location خودش اعمال شود.
        // The published quote() parameter names stay unchanged (PHP 8 named
        // arguments); compact() string keys give the call site snake_case
        // locals without touching the public contract.
        $quote_args = compact( 'clinicId', 'clinicianId', 'slotDate', 'slotTime', 'slotId' );
        $slot       = $this->resolve_slot_for_booking( (int) $quote_args['clinicId'], (int) $quote_args['clinicianId'], (string) $quote_args['slotDate'], (string) $quote_args['slotTime'], null === $quote_args['slotId'] ? null : (int) $quote_args['slotId'] );
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        $this->assert_requested_location_matches_slot( $slot, $locationId );
        if ($slot === null || (int) $slot['is_open'] !== 1) {
            // پیش‌چک legacy-UTC فقط وقتی اسلاتی وجود ندارد (fail-fast برای ورودی
            // نامعتبر + حفظ رفتار تاریخی read-only quote روی تاریخ گذشتهٔ بدون
            // اسلات — BookingFlowTest). برای اسلاتِ موجود هرگز به UTC fallback نمی‌شویم.
            $this->assert_window( $slotDate, $slotTime, $minLead, $settings ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing local names are kept.
            return ['available' => false, 'capacity_left' => 0];
        }

        // The selected slot must still belong to an active Location in this
        // Clinic; the browser-supplied Location id is only a checked selector.
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        $this->assert_active_location_for_booking( (int) $slot['location_id'], (int) $clinicId );

        // Two-Clock: obtain Location timezone and evaluate lead policy precisely
        $locationTz = $this->resolveLocationTimezone((int) $slot['location_id'], $clinicId);
        $this->assertWindowWithTimezone($slotDate, $slotTime, $locationTz, $minLead, $settings);

        $left = (int) $slot['capacity'] - (int) $slot['booked_count'] - (int) $slot['held_count'];

        return [
            'available' => $left > 0,
            'capacity_left' => max(0, $left),
            'slot_id' => (int) $slot['id'],
            'location_id' => (int) $slot['location_id'],
        ];
    }

    // ================= B1 — Hold =================

    /**
     * @return array{hold_token: string, expires_at: string, slot: array<string, mixed>}
     */
    // phpcs:ignore Squiz.Functions.FunctionDeclarationArgumentSpacing, WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
    // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published camelCase parameter names (PHP 8 named-argument contract).
    public function hold( int $wpUserId, int $clinicianId, string $slotDate, string $slotTime, ?int $slotId = null, ?int $patientId = null, ?int $locationId = null ): array
    {
        $this->assertLicense(LicenseGate::OP_APPOINTMENT_BOOK);

        // The published parameter names are part of the PHP 8 named-argument
        // contract and must not change. Read them through compact() string keys
        // so the body works with snake_case locals only. Phase 8 Slice 4 adds
        // the optional Clinic selector as the final parameter (BC-safe).
        $hold_args    = compact( 'wpUserId', 'clinicianId', 'slotDate', 'slotTime', 'slotId', 'patientId', 'locationId' );
        $wp_user_id   = (int) $hold_args['wpUserId'];
        $clinician_id = (int) $hold_args['clinicianId'];
        $slot_date    = (string) $hold_args['slotDate'];
        $slot_time    = (string) $hold_args['slotTime'];
        $slot_id      = null === $hold_args['slotId'] ? null : (int) $hold_args['slotId'];
        $patient_id   = null === $hold_args['patientId'] ? null : (int) $hold_args['patientId'];
        $location_id  = null === $hold_args['locationId'] ? null : (int) $hold_args['locationId'];

        // Phase 8 Slice 4 — the PERSISTED slot is the Clinic authority. A raw
        // clinic_id claim in the request body is NOT read here at all (the
        // pinned Phase 8 Slice 2 contract: the slot->Clinic relationship governs
        // and hostile client claims are ignored).
        $clinic_id = $this->requireClinician( $clinician_id );
        if ( $slot_id !== null && $slot_id > 0 ) {
            $clinic_id = $this->clinic_for_persisted_slot( $clinic_id, $clinician_id, $slot_id );
        }
        if ( ! $this->clinic_organization_is_active( $clinic_id ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'کلینیک یافت نشد', 404 );
        }
        $this->assert_clinic_accepting_new_demand( $clinic_id );

        // CPMS-20261224-059 (box F) — a Clinic-wide closed date stops a new hold.
        // Appointments that already sit on that date are untouched; only a new
        // booking is refused, with a Persian sentence naming the holiday.
        $this->assert_not_a_clinic_holiday( $clinic_id, $slot_date );

        // B1 — policy از Clinicِ **پایدارِ همان پزشک** (requireClinician بالا).
        $settings = $this->settingsFor( $clinic_id );
        $min_lead = (int) $settings->get( 'booking.min_lead_hours', 2 );

        // Resolve slot — exact identity if slotId given, else unique tuple with fail-closed on ambiguity
        $slot = $this->resolve_slot_for_booking( $clinic_id, $clinician_id, $slot_date, $slot_time, $slot_id );
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        $this->assert_requested_location_matches_slot( $slot, $locationId );

        if ($slot === null || (int) $slot['is_open'] !== 1) {
            // پیش‌چک legacy-UTC فقط در نبودِ اسلات قابل‌استفاده (fail-fast برای
            // ورودی نامعتبر + تقدم خطای سیاست بر 404 طبق رفتار تاریخی). برای
            // اسلاتِ موجود، صلاحیت زمانی فقط با تقویم محلیِ Location سنجیده می‌شود.
            $this->assert_window( $slot_date, $slot_time, $min_lead, $settings );
            throw BookingException::of('CLINIC_NOT_FOUND', 'اسلات انتخابی یافت نشد', 404);
        }

        // A public hold is accepted only for the same active, Clinic-owned
        // Location that was selected from A1's persisted slot identity.
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
        $this->assert_active_location_for_booking( (int) $slot['location_id'], (int) $clinic_id );

        // Two-Clock: Location timezone -> UTC instant before lead check (precise)
        $location_tz = $this->resolveLocationTimezone( (int) $slot['location_id'], $clinic_id );
        $this->assertWindowWithTimezone( $slot_date, $slot_time, $location_tz, $min_lead, $settings );

        // M5 — enforce session clinic == persisted slot clinic BEFORE deriving
        // mobile, patient, or capacity locks (one identical error for 0-link
        // no-marker, >1-clinic no-marker, and clinic-mismatch sessions).
        $trusted_clinic_id = (int) $slot['clinic_id'];
        $this->assert_patient_session_matches_clinic( $wp_user_id, $trusted_clinic_id );

        // Phase 8 Slice 3 — linked-Patient booking-subject selection (LINKED-ONLY authority).
        // Trusted Clinic = slot's persisted clinic_id (never client payload).
        // Must be evaluated before any capacity claim. It runs before the profile
        // gate below, so a rejected patient_id always gets the generic selection
        // answer instead of a profile error that depends on the caller's links.
        $patient_id_to_persist = $this->resolveBookingPatientForHold( $wp_user_id, $trusted_clinic_id, $patient_id );

        $mobile = $this->mobile_for_user_in_clinic( $wp_user_id, $trusted_clinic_id );
        if ( null === $mobile ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'پروفایل شما ناقص است — ابتدا موبایل خود را تأیید کنید (OTP)' );
        }

        // N-4: Hold Active موجود همان بیمار/اسلات → Idempotent (بازگردانی همان Token)
        $existing_candidate = $this->fetch_active_hold_candidate(
            $wp_user_id,
            $trusted_clinic_id,
            (int) $slot['id'],
            $patient_id_to_persist
        );
        $existing           = $this->filter_unexpired_hold_candidate_at( $existing_candidate, $this->now() );
        if ($existing !== null) {
            return [
                'hold_token' => (string) $existing['token'],
                'expires_at' => (string) $existing['expires_at'],
                'slot' => $this->slotView((int) $slot['id'], $slot),
            ];
        }

        $ttl = (int) $settings->get('booking.hold_ttl_sec', 600);
        $token = self::uuid4();

        $logins_table_exists = ( new PatientLoginRepository( $this->db ) )->table_exists();

        $has_patient_col = $this->holdsHasPatientIdColumn();
        $wp_user_id      = (int) func_get_arg( 0 );

        [ $reused_hold, $expires_at ] = $this->booking_transaction(
            function () use (
                $slot,
                $wp_user_id,
                $trusted_clinic_id,
                $logins_table_exists,
                $mobile,
                $token,
                $ttl,
                $patient_id_to_persist,
                $has_patient_col,
                $min_lead,
                $settings,
                $slot_time,
                $slot_date
            ): array {
                // New demand takes Account -> Organization -> Clinic -> Slot -> Location/capacity.
                // Slot before Location is the established booking order: the
                // independent staff-create race test requires the Slot lock to be
                // held while the actor blocks on the Location row, and every other
                // booking path follows the same order so no ABBA cycle exists.
                $this->enforce_account_pending_appointment_cap( $wp_user_id, null, $logins_table_exists, (int) $trusted_clinic_id );
                $in_tx_candidate  = $this->fetch_active_hold_candidate(
                    $wp_user_id,
                    $trusted_clinic_id,
                    (int) $slot['id'],
                    $patient_id_to_persist
                );
                $decision_now_utc = $this->now();
                $existing_in_tx   = $this->filter_unexpired_hold_candidate_at( $in_tx_candidate, $decision_now_utc );
                if ( null !== $existing_in_tx ) {
                    return [ $existing_in_tx, '' ];
                }
                $this->lock_booking_tenant_prefix( (int) $slot['clinic_id'] );
                $locked_slot = $this->slots->findForUpdate( (int) $slot['id'] );
                $this->assert_read_succeeded(
                    'slot',
                    [
                        'slot_id'     => (int) $slot['id'],
                        'clinic_id'   => (int) $slot['clinic_id'],
                        'location_id' => (int) $slot['location_id'],
                    ]
                );
                if (
                    $locked_slot === null
                    || (int) ( $locked_slot['clinic_id'] ?? 0 ) !== (int) $slot['clinic_id']
                    || (int) ( $locked_slot['location_id'] ?? 0 ) !== (int) $slot['location_id']
                    || (int) ( $locked_slot['clinician_id'] ?? 0 ) !== (int) $slot['clinician_id']
                    || (int) ( $locked_slot['is_open'] ?? 0 ) !== 1
                    || (string) $this->normalize_slot_time( (string) ( $locked_slot['slot_time'] ?? '' ) ) !== $this->normalize_slot_time( $slot_time )
                ) {
                    throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات انتخابی دیگر قابل رزرو نیست', 409 );
                }
                $locked_location_tz = $this->resolve_location_timezone_for_update( (int) $slot['location_id'], (int) $slot['clinic_id'] );
                $this->assertWindowWithTimezone(
                    (string) $locked_slot['slot_date'],
                    (string) $locked_slot['slot_time'],
                    $locked_location_tz,
                    $min_lead,
                    $settings
                );
                $this->assert_patient_session_matches_clinic( $wp_user_id, (int) $locked_slot['clinic_id'] );
                $this->assert_patient_profile_complete_for_booking( $patient_id_to_persist );

                // HG-4 D5: close stale active rows of this (patient, slot) for the
                // calling account or another one, after the locks and before the
                // capacity claim, so the DB unique guard does not block a new hold.
                // The conditional UPDATE plus the affected-rows gate below copy
                // HoldsExpireHandler :49-63; the handler itself is untouched.
                if ( $has_patient_col && null !== $patient_id_to_persist && $patient_id_to_persist > 0 ) {
                    $stale_now_sql = $decision_now_utc->format( 'Y-m-d H:i:s.v' );
                    $stale_rows    = $this->db->fetchAll(
                        'SELECT id FROM ' . $this->db->table( 'cpms_slot_holds' )
                        . " WHERE patient_id = %d AND slot_id = %d AND status = 'active' AND expires_at <= %s",
                        [ $patient_id_to_persist, (int) $locked_slot['id'], $stale_now_sql ]
                    );
                    foreach ( $stale_rows as $stale_row ) {
                        $stale_changed = $this->guarded_capacity_write(
                            'UPDATE ' . $this->db->table( 'cpms_slot_holds' ) . " SET status = 'expired' WHERE id = %d AND status = 'active' AND expires_at <= %s",
                            [ (int) $stale_row['id'], $stale_now_sql ]
                        );
                        if ( $stale_changed < 1 ) {
                            // Another writer took the transition; capacity stays as it is.
                            continue;
                        }
                        $this->guarded_capacity_write(
                            'UPDATE ' . $this->db->table( 'cpms_schedule_slots' )
                            . ' SET held_count = GREATEST(held_count - 1, 0), updated_at = %s
                             WHERE id = %d AND held_count > 0',
                            [ $stale_now_sql, (int) $locked_slot['id'] ]
                        );
                    }
                }

                if ( ! $this->slots->atomicHold( (int) $locked_slot['id'] ) ) {
                    // FR-4.6: پاکت/کد/پیام دست‌نخورده — فقط دادهٔ الحاقیِ nearby_slots
                    // از زمینهٔ trusted اسلاتِ باخته (همان ردیف persisted) ساخته می‌شود.
                    throw BookingException::of(
                        'CLINIC_SLOT_TAKEN',
                        'اسلات در لحظه انتخاب پر شد — اسلات دیگری انتخاب کنید',
                        409,
                        [ 'nearby_slots' => $this->nearbySlotsForLosingSlot( $slot ) ]
                    );
                }
                $mint_now_utc = $this->now();
                $expiry_utc   = $ttl >= 0
                    ? $mint_now_utc->add( new \DateInterval( 'PT' . $ttl . 'S' ) )
                    : $mint_now_utc->sub( new \DateInterval( 'PT' . abs( $ttl ) . 'S' ) );
                $expires_at   = $expiry_utc->format( 'Y-m-d H:i:s.000' );

                $row = [
                    'clinic_id'         => (int) $slot['clinic_id'],
                    'slot_id'           => (int) $locked_slot['id'],
                    'holder_wp_user_id' => $wp_user_id,
                    'holder_mobile'     => $mobile,
                    'token'             => $token,
                    'expires_at'        => $expires_at,
                    'status'            => 'active',
                    'created_at'        => $this->db->nowUtcSql(),
                ];
                if ( $has_patient_col ) {
                    $row['patient_id'] = $patient_id_to_persist;
                }
                // A capacity lock wait may have crossed signed T0; rollback the hold claim.
                $this->assertLicense( LicenseGate::OP_APPOINTMENT_BOOK );
                // HG-4 D3: the DB unique guard u_hold_active is the authority for
                // "one active hold per patient and slot". A second account reaches
                // this INSERT because the reuse lookup above is account-scoped, so
                // the duplicate is mapped here, inside booking_transaction, and the
                // atomicHold claim above rolls back with it. Other insert failures
                // keep their existing handling.
                try {
                    $hold_inserted = $this->db->insert( 'cpms_slot_holds', $row );
                    if ( ! $hold_inserted && ! $this->is_active_hold_duplicate( (string) $this->db->wpdb()->last_error ) ) {
                        throw new \RuntimeException( 'hold insert failed without an active-hold duplicate' );
                    }
                    if ( ! $hold_inserted && $this->is_active_hold_duplicate( (string) $this->db->wpdb()->last_error ) ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'این نوبت پیش‌تر گرفته شده', 409 );
                    }
                } catch ( BookingException $hold_guard_error ) {
                    throw $hold_guard_error;
                } catch ( \Throwable $hold_insert_error ) {
                    if ( $this->is_active_hold_duplicate( $hold_insert_error->getMessage() ) ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'این نوبت پیش‌تر گرفته شده', 409 );
                    }
                    throw $hold_insert_error;
                }
                $hold_id = $this->db->wpdb_last_insert_id();
                // D6 audit atomicity: hold claim and mandatory audit in one boundary;
                // a failed audit rolls the hold and the slot capacity change back.
                $this->audit(
                    'HOLD_CREATED',
                    $wp_user_id,
                    'patient',
                    'slot_hold',
                    $hold_id,
                    null,
                    null,
                    [
                        'mobile'    => MobileValidator::mask( $mobile ),
                        'slot_id'   => (int) $slot['id'],
                        'slot_date' => $slot_date,
                        'slot_time' => $slot_time,
                    ],
                    [],
                    (int) $slot['clinic_id']
                );

                return [ null, $expires_at ];
            }
        );

        if ( null !== $reused_hold ) {
            return [
                'hold_token' => (string) $reused_hold['token'],
                'expires_at' => (string) $reused_hold['expires_at'],
                'slot'       => $this->slotView( (int) $slot['id'], $slot ),
            ];
        }

        $hold_id = $this->db->wpdb_last_insert_id();
        $this->op->info('booking.hold', [
            'wp_user_id' => $wpUserId,
            'slot_id' => (int) $slot['id'],
            'hold_id'    => $hold_id,
        ]);

        return [
            'hold_token' => $token,
            'expires_at' => $expires_at,
            'slot' => $this->slotView((int) $slot['id'], $slot),
        ];
    }

    /**
     * FR-4.6 — جایگزین‌های آزادِ پیشنهادی پس از باخت CLINIC_SLOT_TAKEN.
     *
     * فقط زمینهٔ trusted اسلاتِ باخته مرجع است — ردیفِ persisted خودِ اسلات:
     * Clinic، Clinician، Location و تاریخِ محلیِ همان ردیف. شناسه‌های خامِ
     * درخواست هرگز مرجع نیستند؛ در نبودِ زمینهٔ معتبر [] برمی‌گردد (حدس ممنوع،
     * بدون fallback به Clinic/Location دیگر).
     *
     * معناشناسی تثبیت‌شدهٔ availability عیناً بازاستفاده می‌شود:
     *  - `SlotRepository::availabilityCandidates()` با پنجرهٔ تک‌تاریخِ
     *    [date, date] — Clinic + Clinician + is_open=1 + ظرفیت آزادِ واقعی
     *    (capacity - booked_count - held_count > 0) + ترتیب قطعیِ
     *    slot_date ASC, slot_time ASC, id ASC؛
     *  - فیلترِ محلیِ Location (`filterNotLocallyPast` — fail-closed)؛
     *  - شکلِ entry همان entry تقویم آزاد:
     *    {time, capacity_left, duration_min, slot_id, location_id, date}.
     *
     * محدودیتِ همان Location، حذفِ خودِ اسلاتِ باخته و سقفِ ۵ در سرویس و
     * «پیش از» ساختِ دادهٔ خطا اعمال می‌شود — هیچ ردیفِ Location دیگر
     * فرار نمی‌کند و پرس‌وجو هرگز فراتر از Clinic/Clinician/تاریخِ باخته
     * گسترده نمی‌شود.
     *
     * محاسبهٔ پیشنهاد ثانویه است: هر خطای غیرمنتظره → [] تا باخت
     * CLINIC_SLOT_TAKEN هرگز به خطای دیگری تبدیل نشود. (قرارداد wpdb:
     * خطای query = نتیجهٔ خالی؛ لایهٔ Repository تمایزی برقرار نمی‌کند.)
     *
     * @param array<string, mixed> $losingSlot ردیف persisted اسلاتِ باخته
     *
     * @return list<array<string, mixed>>
     */
    private function nearbySlotsForLosingSlot(array $losingSlot): array
    {
        try {
            $clinicId = (int) ($losingSlot['clinic_id'] ?? 0);
            $clinicianId = (int) ($losingSlot['clinician_id'] ?? 0);
            $locationId = (int) ($losingSlot['location_id'] ?? 0);
            $losingDate = (string) ($losingSlot['slot_date'] ?? '');
            $losingSlotId = (int) ($losingSlot['id'] ?? 0);

            if ($clinicId <= 0 || $clinicianId <= 0 || $locationId <= 0 || $losingDate === '') {
                // زمینهٔ trusted ناموجود — بدون حدس
                return [];
            }

            // پنجرهٔ پرس‌وجو فقط همان یک تاریخِ محلیِ اسلاتِ باخته است.
            $candidates = $this->slots->availabilityCandidates($clinicId, $clinicianId, $losingDate, $losingDate);

            // همان Location + حذفِ خودِ اسلاتِ باخته — پیش از ساخت خروجی
            $eligible = array_values(array_filter(
                $candidates,
                static fn (array $row): bool => (int) ($row['location_id'] ?? 0) === $locationId
                    && (int) ($row['id'] ?? 0) !== $losingSlotId
            ));

            // فیلتر محلیِ زمانیِ تثبیت‌شده (Two-Clock — fail-closed)
            $eligible = $this->filterNotLocallyPast(
                $eligible,
                $clinicId,
                new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
            );

            $mapped = [];
            foreach ($eligible as $row) {
                $mapped[] = [
                    'time' => substr((string) $row['slot_time'], 0, 5),
                    'capacity_left' => (int) $row['capacity_left'],
                    'duration_min' => (int) $row['duration_min'],
                    'slot_id' => (int) ($row['id'] ?? 0),
                    'location_id' => (int) ($row['location_id'] ?? 0),
                    'date' => (string) $row['slot_date'],
                ];
            }

            // سقف ۵ — همان ترتیب قطعی حفظ می‌شود
            return array_slice($mapped, 0, 5);
        } catch (\Throwable) {
            // پیشنهاد ثانویه است — پاکتِ CLINIC_SLOT_TAKEN حفظ می‌شود
            return [];
        }
    }

    // ================= B2 — Confirm (Idempotent) =================

    /**
     * @return array{reference_code: string, appointment_id: int, slot: array<string, mixed>, status: string}
     */
    /**
     * CPMS-20261224-059 (box F) — refuse a new booking on a Clinic holiday.
     *
     * The check reads the holiday table.
     *
     * CPMS-20261224-065 part C2 — a Throwable is no longer swallowed here. Only the
     * not-yet-migrated case is tolerated: a site without migration 0038 has no holiday
     * table, so nothing can have closed the Clinic and booking keeps working. Each
     * other failure is logged and surfaced, because swallowing it would let a booking
     * be recorded on a day the practice had closed.
     *
     * @throws BookingException when the Clinic is closed on that date, or when the
     *                          holiday calendar is installed but is unreadable.
     */
    private function assert_not_a_clinic_holiday( int $clinic_id, string $slot_date ): void {
        $calendar = new \ClinicCore\Application\Scheduling\ClinicHolidayCalendar( $this->db );

        // The one tolerated case: the holiday table is not there yet.
        if ( ! $calendar->calendar_is_installed() ) {
            return;
        }

        try {
            $message = $calendar->closure_message_strict( $clinic_id, $slot_date );
        } catch ( \Throwable $e ) {
            $this->op->error(
                'booking.holiday_check_failed',
                [
                    'clinic_id' => $clinic_id,
                    'reason'    => $e->getMessage(),
                ]
            );

            throw BookingException::of(
                'CLINIC_CALENDAR_UNAVAILABLE',
                'تقویم تعطیلی مطب خوانده نشد؛ برای جلوگیری از ثبت نوبت در روز تعطیل، این درخواست انجام نشد. لطفاً دوباره تلاش کنید.',
                503
            );
        }

        if ( $message !== '' ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', $message, 422 );
        }
    }

    public function confirm(string $holdToken, int $wpUserId, ?string $reason, ?string $idemKey, ?string $firstName = null, ?string $lastName = null): array
    {
        if (!is_string($idemKey) || $idemKey === '') {
            throw BookingException::of('CLINIC_VALIDATION_FAILED', 'هدر Idempotency-Key برای این عملیات الزامی است');
        }

        // C6: hold قبل از Idempotency خوانده می‌شود — clinic خودِ hold دامنهٔ
        // کلید است (کلید یکسان در دو Clinic دیگر Replay نمی‌شود).
        $hold = $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_slot_holds') . ' WHERE token = %s LIMIT 1',
            [$holdToken]
        );
        if ($hold === null) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'جلسه رزرو یافت نشد', 404);
        }
        $idemClinicId = (int) $hold['clinic_id'];
        $idem_context_id = (int) $hold['id'];
        $idem_key        = (string) func_get_arg( 3 );
        $idem_user_id    = (int) func_get_arg( 1 );
        $idem_clinic_id  = (int) $hold['clinic_id'];

        // ==================================================================
        // Phase 8 Slice 2 — تصمیم مالک ۲: هویتِ حداقلیِ بیمارِ جدید.
        //
        // SERVER تعیین می‌کند آیا Patient در hold.clinic_id وجود دارد؛
        // بیمارِ Clinicِ دیگر «نبودِ بیمار» است. حلِ هویت (فقط-خواندنی)
        // عمداً «پیش از» رزرو Idempotency انجام می‌شود تا شکستِ اعتبارسنجیِ
        // نام‌ها هیچ رزروی به جا نگذارد: نه Patient، نه Appointment، نه
        // تغییر Hold — Hold فعال و قابل retry می‌ماند.
        //
        // مرجعِ موبایل فقط هویتِ سرورِ مالکِ Hold است؛ patient_id /
        // is_new_user / mobile / clinic_id ادعاییِ کلاینت هرگز انتخاب‌گر یا
        // بازنویسِ هویت نیست. برای بیمارِ موجود، نام‌های ارسالی نادیده گرفته
        // می‌شوند (B2 هرگز route ویرایش پروفایل نیست).
        // ==================================================================
        $mobile = (string) $hold['holder_mobile'];
        $holdClinicId = (int) $hold['clinic_id'];
        $hasPatientCol = $this->holdsHasPatientIdColumn();
        $holdPatientId = $hasPatientCol && array_key_exists('patient_id', $hold) && $hold['patient_id'] !== null && (string) $hold['patient_id'] !== '' ? (int) $hold['patient_id'] : null;

        $now = $this->now();
        // One decision instant for both the expiry predicate below and the
        // conditional release: derive the SQL bound from $now (sub-second) so a
        // hold expiring at T.500 is released by a confirm at T.700 in the same
        // second, instead of the second-truncated nowUtcSql() bound (.000).
        $now_sql = $now->format( 'Y-m-d H:i:s.v' );
        if ((int) $hold['holder_wp_user_id'] !== $wpUserId) {
            // phpcs:disable PEAR.Functions.FunctionCallSignature.MultipleArguments,PEAR.Functions.FunctionCallSignature.CloseBracketLine -- PSR compact multi-line call, established file style; security, SQL, i18n and escaping sniffs stay active.
            $this->audit('FORBIDDEN_ACCESS_ATTEMPT', $wpUserId, 'patient', 'slot_hold', (int) $hold['id'], null, null, null, [
                'mobile' => MobileValidator::mask((string) ($hold['holder_mobile'] ?? '')),
            ], (int) $hold['clinic_id'] );
            // phpcs:enable
            throw BookingException::of('CLINIC_PERMISSION_DENIED', 'به این جلسه رزرو دسترسی ندارید', 403);
        }

        // M5 — enforce session clinic == hold.clinic_id AFTER holder ownership
        // (preserving 403/404 parity) and BEFORE status/expiry release or
        // idempotency consumption (never releasing an active hold on scope denial).
        $this->assert_patient_session_matches_clinic( $wpUserId, $holdClinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established method locals.

        if ((string) $hold['status'] !== 'active') {
            if ((string) $hold['status'] === 'converted') {
                // با کلید متفاوت تکرار → پاسخ همان Appointment
                $appt = $this->findActiveByUserSlot( $wpUserId, (int) $hold['slot_id'], $holdClinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established method locals.
                if ($appt !== null) {
                    return $this->appointmentView($appt);
                }
            }
            throw BookingException::of('CLINIC_HOLD_EXPIRED', 'جلسه رزرو منقضی/بسته شده — دوباره Slot انتخاب کنید', 422);
        }
        if ($this->toDateTime((string) $hold['expires_at']) <= $now) {
            // گارد affected-rows + اتمی — همان الگوی resume/HoldsExpireHandler:
            // اگر worker انقضا (یا confirmِ همزمان) پیش از این اجرا شده باشد،
            // UPDATE صفر ردیف اثر می‌دهد و ظرفیت دوباره آزاد نمی‌شود.
            try {
                $this->db->transactional(
                    function () use ( $hold, $now_sql ): void {
                        $changed = $this->guarded_capacity_write(
                            'UPDATE ' . $this->db->table( 'cpms_slot_holds' ) . " SET status = 'expired' WHERE id = %d AND status = 'active' AND expires_at <= %s",
                            [ (int) $hold['id'], $now_sql ]
                        );
                        if ( $changed < 1 ) {
                            // انتقال را دیگری برده؛ ظرفیت قبلاً آزاد شده است.
                            return;
                        }
                        $this->slots->release_hold( (int) $hold['slot_id'] );
                    }
                );
            } catch ( \Throwable $expiry_transition_error ) {
                throw $this->toBookingException( $expiry_transition_error );
            }
            throw BookingException::of('CLINIC_HOLD_EXPIRED', 'مهلت رزرو تمام شده — دوباره Slot انتخاب کنید', 422);
        }

        $this->assertLicense(LicenseGate::OP_APPOINTMENT_BOOK);
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established host variable.
        $this->assert_clinic_accepting_new_demand( $holdClinicId );

        // Phase 8 Slice 3 — B2 subject resolution: frozen vs historical NULL compat.
        // Ownership and status proven before any Patient/link resolution — preserves 403 parity.
        // firstName/lastName (REST first_name/last_name) are accepted for
        // backwards compatibility of the REST contract and are IGNORED here:
        // confirm never creates a Patient (round 14, F1).
        $patient = null;
        if ($holdPatientId !== null) {
            // Frozen subject: revalidate active/clinic/link; ignore supplied names.
            $patient = $this->patients->find($holdPatientId);
            if ($patient === null || (int) ($patient['clinic_id'] ?? 0) !== $holdClinicId || (string) ($patient['status'] ?? '') !== 'active') {
                throw BookingException::of('CLINIC_VALIDATION_FAILED', 'بیمارِ جلسهٔ رزرو نامعتبر است', 422);
            }
            $link = $this->db->fetchRow(
                'SELECT 1 AS ok FROM ' . $this->db->table('cpms_patient_user_links') . ' WHERE wp_user_id = %d AND clinic_id = %d AND patient_id = %d LIMIT 1',
                [$wpUserId, $holdClinicId, $holdPatientId]
            );
            $proved_ids = $this->patient_access()->proved_patient_ids( $wpUserId, $holdClinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing host parameters.
            if ( $link === null || ! in_array( $holdPatientId, $proved_ids, true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing host parameter.
                throw BookingException::of('CLINIC_VALIDATION_FAILED', 'پیوند بیمار با کاربر نامعتبر است', 422);
            }
        } else {
            // Historical NULL: compat resolver based on current linked active set in hold Clinic.
            $linked_for_confirm = $this->linked_active_patients_for_clinic( $wpUserId, $holdClinicId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing host parameter names are kept.
            $cntC               = count( $linked_for_confirm ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing local name is kept.
            if ($cntC === 0) {
                // OD-A round 14 (F1/B1, manager decision): a holder with NO
                // active linked Patient in the Hold Clinic NEVER gets a Patient
                // row created or a Patient<->User link inserted from the Hold's
                // mobile — regardless of names, and regardless of whether a
                // same-mobile Patient exists in this Clinic. One uniform error
                // (status, code, message — identical for every such caller);
                // no query here consults the same-mobile row on this path.
                throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'پروفایل شما ناقص است — ابتدا موبایل خود را تأیید کنید (OTP)', 400 );
            } elseif ($cntC === 1) {
                $patient = $linked_for_confirm[0];
            } else {
                // >1 without selection: fail closed, do not accept arbitrary B2 patient_id to repair.
                throw BookingException::of( 'CLINIC_PATIENT_SELECTION_REQUIRED', 'انتخاب بیمار برای تکمیل رزرو الزامی است', 422 );
            }
        }

        $check = $this->idem->check( $idem_key, self::EP_CONFIRM, $idem_user_id, $idem_context_id, $idem_clinic_id );
        if ($check['is_replay']) {
            return $this->replayOrInFlight($check, $wpUserId);
        }

        $slot_id = (int) $hold['slot_id'];
        $hold_id = (int) $hold['id'];

        try {
            $confirmation = $this->booking_transaction(
                function () use (
                    $hold,
                    $reason,
                    $patient,
                    $mobile
                ): array {
                    $hold_id        = (int) $hold['id'];
                    $slot_id        = (int) $hold['slot_id'];
                    $hold_clinic_id = (int) $hold['clinic_id'];
                    $wp_user_id     = (int) $hold['holder_wp_user_id'];

                    // Resolve the candidate Location without locking, then acquire
                    // Organization -> Clinic -> Location -> Hold -> Slot. The final
                    // persisted rows are revalidated after the locks below.
                    $candidate_slot = $this->slots->find( $slot_id );
                    if ( $candidate_slot === null || (int) ( $candidate_slot['clinic_id'] ?? 0 ) !== $hold_clinic_id ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات دیگر در دسترس نیست', 409 );
                    }
                    $this->enforce_account_pending_appointment_cap( $wp_user_id, null, null, $hold_clinic_id );
                    $this->lock_booking_tenant_prefix( $hold_clinic_id );

                    $locked_hold = $this->db->fetchRowForUpdate(
                        'SELECT * FROM ' . $this->db->table( 'cpms_slot_holds' ) . ' WHERE id = %d AND token = %s LIMIT 1',
                        [ $hold_id, (string) $hold['token'] ]
                    );
                    $this->assert_read_succeeded(
                        'confirm_hold',
                        [ 'hold_id' => $hold_id, 'slot_id' => $slot_id ]
                    );
                    if (
                        $locked_hold === null
                        || (int) ( $locked_hold['holder_wp_user_id'] ?? 0 ) !== $wp_user_id
                        || (int) ( $locked_hold['slot_id'] ?? 0 ) !== $slot_id
                        || (int) ( $locked_hold['clinic_id'] ?? 0 ) !== $hold_clinic_id
                        || (string) ( $locked_hold['status'] ?? '' ) !== 'active'
                        || $this->toDateTime( (string) ( $locked_hold['expires_at'] ?? '' ) ) <= $this->now()
                    ) {
                        throw BookingException::of( 'CLINIC_HOLD_EXPIRED', 'جلسه رزرو منقضی/بسته شده — دوباره Slot انتخاب کنید', 422 );
                    }
                    $this->assert_patient_session_matches_clinic( $wp_user_id, $hold_clinic_id );

                    $slot = $this->slots->findForUpdate( $slot_id );
                    $this->assert_read_succeeded(
                        'confirm_slot',
                        [ 'slot_id' => $slot_id, 'clinic_id' => $hold_clinic_id ]
                    );
                    if (
                        $slot === null
                        || (int) ( $slot['is_open'] ?? 0 ) !== 1
                        || (int) ( $slot['clinic_id'] ?? 0 ) !== $hold_clinic_id
                        || (int) ( $slot['location_id'] ?? 0 ) !== (int) $candidate_slot['location_id']
                    ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات دیگر در دسترس نیست', 409 );
                    }
                    // Location follows the Slot in every booking transaction.
                    $locked_location_tz = $this->resolve_location_timezone_for_update( (int) $candidate_slot['location_id'], $hold_clinic_id );
                    // The final DST decision is made on the locked persisted Slot
                    // before a new Patient, link, audit, or capacity write.
                    $slot_start_utc = BookingWindow::slotUtcInstant( (string) $slot['slot_date'], (string) $slot['slot_time'], $locked_location_tz );
                    if ( $slot_start_utc === null ) {
                        throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'تاریخ/ساعت اسلات در تقویم Location معتبر نیست' );
                    }
                    if ( $slot_start_utc <= new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'زمان شروع این نوبت گذشته است — لطفاً اسلات دیگری انتخاب کنید', 409 );
                    }

                    // Re-authorize after lock acquisition, before any new patient side effect.
                    $this->assertLicense( LicenseGate::OP_APPOINTMENT_BOOK );

                    // F1 (round 14): confirm only ever proceeds for a resolved
                    // existing Patient (frozen subject or single-linked
                    // Historical-NULL auto-bind). No Patient row is created here.
                    $patient_id = (int) $patient['id'];
                    $this->assert_patient_profile_complete_for_booking( $patient_id );

                    // D1 — یک بیمار در یک بازهٔ هم‌پوشان دو نوبت فعال نمی‌گیرد.
                    $this->assert_no_patient_overlap(
                        $patient_id,
                        (string) $slot['slot_date'],
                        (string) $slot['slot_time'],
                        (int) $slot['duration_min'],
                        null,
                        'شما قبلاً در این ساعت نوبت دارید'
                    );
                    // D1-R2 — همان شخص در کلینیک دیگر نیز نباید هم‌پوشان داشته باشد.
                    $this->assert_no_account_overlap(
                        $wp_user_id,
                        (string) $slot['slot_date'],
                        (string) $slot['slot_time'],
                        (int) $slot['duration_min'],
                        $hold_clinic_id
                    );
                    if ( ! $this->slots->atomicClaim( $slot_id ) ) {
                        // FR-4.6: پیام اختصاصی همین سایتِ atomicClaim دست‌نخورده —
                        // فقط nearby_slots الحاقی، از ردیفِ persisted که همین مسیر
                        // واقعی confirm با FOR UPDATE به آن رسیده است.
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات در لحظه نهایی پر شد', 409, [ 'nearby_slots' => $this->nearbySlotsForLosingSlot( $slot ) ] );
                    }

                    $duration = (int) $slot['duration_min'];
                    $end_time = DurationResolver::slotEndTime( (string) $slot['slot_time'], $duration );
                    $ref      = $this->referenceCode( (string) $slot['slot_date'] );
                    $now_sql  = $this->db->nowUtcSql();

                    $this->assertLicense( LicenseGate::OP_APPOINTMENT_BOOK );
                    $appt_id = $this->appointments->create(
                        [
                            'clinic_id'         => (int) $slot['clinic_id'],
                            'reference_code'    => $ref,
                            'clinician_id'      => (int) $slot['clinician_id'],
                            'patient_id'        => $patient_id,
                            'slot_id'           => $slot_id,
                            'slot_date'         => (string) $slot['slot_date'],
                            'slot_time'         => (string) $slot['slot_time'],
                            'duration_min'      => $duration, // Snapshot ( ADR-0017 )
                            'slot_end_time'     => $end_time, // Snapshot
                            'wp_user_id'        => $wp_user_id,
                            'reason'            => is_string( $reason ) && $reason !== '' ? mb_substr( $reason, 0, 255 ) : null,
                            'status'            => 'confirmed',
                            'is_walkin_express' => 0,
                            'booked_at'         => $now_sql,
                            'confirmed_at'      => $now_sql,
                            'created_at'        => $now_sql,
                            'updated_at'        => $now_sql,
                        ]
                    );

                    $this->machineCheck( 'new', 'book_final', 'patient' );
                    $this->cancel_pending_recall( (int) $slot['clinic_id'], (int) $patient_id, (int) $slot['clinician_id'], (int) $appt_id );

                    // گارد affected-rows: این UPDATE داخل همان تراکنشِ booking
                    // اجرا می‌شود و Hold ردیفِ FOR UPDATE-قفل‌شدهٔ خود این تراکنش
                    // است؛ پس صفر ردیف فقط زیر خطای پنهان‌شده در حالت soft رخ
                    // می‌دهد. هر شکست اینجا تراکنش را ROLLBACK می‌کند تا
                    // appointment با Holdِ همچنان active commit نشود.
                    $conversion_changed = $this->guarded_capacity_write(
                        'UPDATE ' . $this->db->table( 'cpms_slot_holds' ) . " SET status = 'converted' WHERE id = %d AND status = 'active'",
                        [ $hold_id ]
                    );
                    if ( $conversion_changed < 1 ) {
                        throw new \RuntimeException( 'confirm hold conversion write affected zero rows' );
                    }

                    // D6 audit atomicity: the appointment, slot claim, Hold
                    // conversion and the mandatory audits all commit/roll
                    // back together inside this boundary. No Patient row or
                    // link is created on this path (round 14, F1).
                    $confirmed_view = $this->appointmentView( (array) $this->appointments->find( $appt_id ) );
                    $this->audit(
                        'APPOINTMENT_CREATED',
                        $wp_user_id,
                        'patient',
                        'appointment',
                        $appt_id,
                        $patient_id,
                        null,
                        $confirmed_view,
                        [
                            'mobile' => MobileValidator::mask( $mobile ),
                        ],
                        $hold_clinic_id
                    );

                    return [
                        'appointment'    => $this->appointments->find( $appt_id ),
                        'appointment_id' => $appt_id,
                        'patient_id'     => $patient_id,
                    ];
                }
            );
        } catch ( Throwable $e ) {
            // Free the Idempotency key on every failure: check() claimed it as
            // pending, so without release() the retry with the same key would be
            // answered by a stale 409 in-flight replay. Profile-incomplete denials
            // (structured BookingException::is_profile_incomplete() flag), transient
            // read failures (CLINIC_BOOKING_BUSY), clinic suspension, and missing
            // clinic scope are not defects of the Hold: the transaction already
            // rolled back, so the active Hold and its capacity survive untouched.
            $denial = $this->toBookingException( $e );
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
            $denial_code = $denial->errorCode;
            if (
                ! $denial->is_profile_incomplete()
                && 'CLINIC_SUSPENDED' !== $denial_code
                && self::LOCK_BUSY_CODE !== $denial_code
                && 'CLINIC_SCOPE_REQUIRED' !== $denial_code
            ) {
                // گارد affected-rows + اتمی: گذارِ Hold و کاهش شمارندهٔ اسلات
                // در یک transaction انجام می‌شوند. اگر کاهش شمارنده شکست
                // بخورد، همان transaction ROLLBACK می‌شود — شامل گذارِ Hold —
                // پس Hold در وضعیت active باقی می‌ماند و worker انقضا (یا
                // تلاش بعدیِ همان بیمار) می‌تواند آن را آزاد کند؛ ظرفیت هرگز
                // «گیر» نمی‌کند و هرگز دوبار آزاد نمی‌شود. اگر Hold را worker
                // قبلاً transition داده باشد، این UPDATE صفر ردیف است و release
                // انجام نمی‌شود. خطای واقعیِ نوشتن فقط لاگ می‌شود و از catch
                // بیرون نمی‌آید؛ رفتارِ «جبران هرگز درخواست را نمی‌کشد» حفظ
                // می‌شود.
                $compensation_stage = 'hold_transition';
                try {
                    $this->db->transactional(
                        function () use ( $hold_id, $slot_id, &$compensation_stage ): void {
                            $compensation_stage = 'hold_transition';
                            $released_hold      = $this->guarded_capacity_write(
                                'UPDATE ' . $this->db->table( 'cpms_slot_holds' ) . " SET status = 'released' WHERE id = %d AND status = 'active'",
                                [ $hold_id ]
                            );
                            if ( $released_hold < 1 ) {
                                // An expiry worker (or a competing transition) may
                                // already have released it — nothing to compensate.
                                $compensation_stage = null;
                                return;
                            }
                            $compensation_stage = 'slot_release';
                            $this->slots->release_hold( $slot_id );
                        }
                    );
                } catch ( \Throwable $compensation_error ) {
                    // The whole compensation rolled back with the failure: the
                    // hold is untouched and still holds its capacity. Log the
                    // stage that failed so operators can distinguish a failed
                    // transition from a failed counter release.
                    $this->op->error(
                        $compensation_stage === 'slot_release' ? 'booking.hold_capacity_release_failed' : 'booking.hold_release_compensation_failed',
                        [
                            'hold_id' => $hold_id,
                            'slot_id' => $slot_id,
                            'error'   => mb_substr( $compensation_error->getMessage(), 0, 200 ),
                        ]
                    );
                }
            }
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
            $this->idem->release( $idemKey, self::EP_CONFIRM, $wpUserId, $idem_context_id, $idemClinicId );
            throw $denial;
        }

        $appt       = $confirmation['appointment'];
        $appt_id    = (int) $confirmation['appointment_id'];
        $patient_id = (int) $confirmation['patient_id'];
        $view       = $this->appointmentView( $appt );
        $this->idem->complete( $idem_key, self::EP_CONFIRM, $idem_user_id, $idem_context_id, 200, $view, $idem_clinic_id );

        // Mandatory PATIENT_CREATED/APPOINTMENT_CREATED audits now commit inside
        // the confirmation transaction above (D6 atomicity).
        $this->op->info(
            'booking.confirmed',
            [
                'appointment_id' => $appt_id,
                'slot_id'        => (int) $hold['slot_id'],
                'wp_user_id'     => (int) $hold['holder_wp_user_id'],
            ]
        );

        $this->send_appointment_sms( SmsEvents::APPT_CONFIRMED, $mobile, $appt );

        return $view;
    }

    // ================= B6 — Resume =================

    /**
     * @return array{hold_token: string, status: string, expires_at?: string, slot?: array<string, mixed>}
     */
    public function resume(string $holdToken, int $wpUserId): array
    {
        $hold = $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_slot_holds') . ' WHERE token = %s LIMIT 1',
            [$holdToken]
        );
        if ($hold === null || (int) $hold['holder_wp_user_id'] !== $wpUserId) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'جلسه رزرو یافت نشد', 404);
        }

        // M5 — enforce session clinic == hold.clinic_id AFTER ownership check
        // (preserving 404 foreign-hold parity) and BEFORE status/expiry release
        // (never releasing an active hold on scope denial).
        $this->assert_patient_session_matches_clinic( $wpUserId, (int) $hold['clinic_id'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established method parameter.

        if ((string) $hold['status'] === 'converted') {
            return ['hold_token' => $holdToken, 'status' => 'converted'];
        }
        if ((string) $hold['status'] !== 'active' || $this->toDateTime((string) $hold['expires_at']) <= $this->now()) {
            // گارد affected-rows + اتمی: انتقال وضعیت Hold و کاهش شمارندهٔ اسلات
            // در یک تراکنش. اگر worker انقضا (یا confirmِ همزمان) پیش از این
            // اجرا شده باشد، UPDATE چیزی را تغییر نمی‌دهد و ظرفیت آزاد نمی‌شود.
            try {
                $this->db->transactional(
                    function () use ( $hold ): void {
                        $changed = $this->guarded_capacity_write(
                            'UPDATE ' . $this->db->table( 'cpms_slot_holds' ) . " SET status = 'expired' WHERE id = %d AND status = 'active'",
                            [ (int) $hold['id'] ]
                        );
                        if ( $changed < 1 ) {
                            // هیچ ردیفی تغییر نکرد ⇒ transition را دیگری برده؛
                            // ظرفیت قبلاً آزاد شده است.
                            return;
                        }
                        $this->slots->release_hold( (int) $hold['slot_id'] );
                    }
                );
            } catch ( \Throwable $expiry_transition_error ) {
                throw $this->toBookingException( $expiry_transition_error );
            }

            throw BookingException::of('CLINIC_HOLD_EXPIRED', 'جلسه رزرو منقضی شده — دوباره Slot انتخاب کنید', 422);
        }

        $slot = $this->slots->find((int) $hold['slot_id']);

        return [
            'hold_token' => $holdToken,
            'status' => 'active',
            'expires_at' => (string) $hold['expires_at'],
            'slot' => $slot !== null ? $this->slotView((int) $slot['id'], $slot) : null,
        ];
    }

    // ================= B3 — Mine =================

    /**
     * @return list<array<string, mixed>>
     */
    public function listMine( int $wpUserId, string $fromDate, string $toDate, ?int $clinicId = null ): array // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published public signature.
    {
        $resolved_clinic_id = null !== $clinicId // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published public parameter.
            ? (int) $clinicId // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published public parameter.
            : $this->session_scope()->resolve_clinic_id( $wpUserId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published public parameter.
        if ( null === $resolved_clinic_id || $resolved_clinic_id <= 0 ) {
            return [];
        }

        $proved_ids = $this->patient_access()->proved_patient_ids( $wpUserId, $resolved_clinic_id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published public parameter.
        if ( [] === $proved_ids ) {
            return [];
        }
        $proved_map = array_flip( $proved_ids );

        $rows = array_values(
            array_filter(
                $this->appointments->list_for_patient_portal( $wpUserId, $fromDate, $toDate, $resolved_clinic_id ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- published public parameters.
                static fn ( array $row ): bool => isset( $proved_map[ (int) ( $row['patient_id'] ?? 0 ) ] )
            )
        );

        return $this->mapAppointmentViews( $rows );
    }

    // ================= B4 — Cancel (Patient) =================

    /**
     * @return array{appointment_id: int, status: string}
     */
    public function cancelByPatient(int $wpUserId, int $appointmentId, ?string $reason): array
    {
        return $this->cancel($wpUserId, $appointmentId, $reason, 'patient');
    }

    // ================= B5 — Reschedule (Patient) =================

    /**
     * Package D — تصمیمِ «آیا بیمار هنوز می‌تواند این نوبت را لغو/جابه‌جا کند؟»
     * برای پورتالِ بیمار.
     *
     * منبعِ یکتا: همان `BookingWindow::checkCancelWithTimezone` و همان کلیدهای
     * تنظیمات (`booking.cancel_deadline_hours` / `booking.reschedule_deadline_hours`)
     * که `cancel()` و `rescheduleAs()` اعمال می‌کنند، در timezone همان Location و
     * با همان ساعت (UTC). هیچ محاسبهٔ زمانی در قالب تکرار نمی‌شود و این متد فقط
     * می‌خواند. مرجع نهایی همچنان سرور است.
     *
     * مالکیت و مرزِ دامنه مثل `reschedule_options()` است؛ هر شکست (پیوند غیرفعال،
     * نوبتِ غیرِ `confirmed`، Location/Timezone نامعتبر) استثنا می‌دهد تا فراخوان
     * fail-closed رفتار کند.
     *
     * @return array{cancel_allowed: bool, reschedule_allowed: bool}
     */
    public function patient_change_deadlines( int $actor_user_id, int $appointment_id, ?\DateTimeImmutable $now_utc = null ): array {
        if ( $appointment_id <= 0 ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'شناسهٔ نوبت نامعتبر است', 422 );
        }

        try {
            $appt = $this->appointments->find( $appointment_id );
            if ( null === $appt ) {
                throw BookingException::of( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
            }

            if ( ! $this->user_has_active_patient_in_clinic( $actor_user_id, (int) $appt['patient_id'], (int) $appt['clinic_id'] ) ) {
                throw BookingException::of( 'CLINIC_PERMISSION_DENIED', 'به این نوبت دسترسی ندارید', 403 );
            }
            $this->assert_patient_session_matches_clinic( $actor_user_id, (int) $appt['clinic_id'] );

            if ( 'confirmed' !== (string) $appt['status'] ) {
                throw BookingException::of( 'CLINIC_INVALID_TRANSITION', 'فقط نوبت‌های تأییدشده قابل جابه‌جایی هستند', 409 );
            }

            $clock_utc = $now_utc ?? $this->now();

            return [
                'cancel_allowed'     => null === $this->patient_change_violation( $appt, 'booking.cancel_deadline_hours', 24, $clock_utc ),
                'reschedule_allowed' => null === $this->patient_change_violation( $appt, 'booking.reschedule_deadline_hours', 24, $clock_utc ),
            ];
        } catch ( Throwable $e ) {
            throw $this->toBookingException( $e );
        }
    }

    /**
     * قاعدهٔ مشترکِ مهلتِ تغییر (لغو/جابه‌جایی) — تنها پیاده‌سازیِ تصمیمِ سیاستِ
     * بیماران؛ `cancel()`, `rescheduleAs()`, `reschedule_options()` و پورتال از
     * همین‌جا می‌گذرند. `null` = مجاز، غیرِ `null` = نقضِ سیاست (کد `BookingWindow`).
     *
     * @param array<string, mixed> $appt ردیفِ نوبت (slot_date/slot_time/location_id/clinic_id).
     */
    private function patient_change_violation( array $appt, string $settings_key, int $default_hours, \DateTimeImmutable $now_utc ): ?string {
        return BookingWindow::checkCancelWithTimezone(
            (string) $appt['slot_date'],
            (string) $appt['slot_time'],
            $this->resolveLocationTimezone( (int) $appt['location_id'], (int) $appt['clinic_id'] ),
            $now_utc,
            (int) $this->settingsFor( (int) $appt['clinic_id'] )->get( $settings_key, $default_hours )
        );
    }

    /**
     * گزینه‌های اسلات آزاد برای جابه‌جایی نوبتِ خودِ بیمار در همان Location و
     * بر اساس سیاست `booking.max_future_days` و `booking.min_lead_hours` کلینیکِ
     * پایدارِ همان نوبت (بدون افشای clinic_id/location_id/patient_id).
     *
     * @return array<string, mixed>
     */
    public function reschedule_options( int $actor_user_id, int $appointment_id, ?\DateTimeImmutable $now_utc = null ): array {
        if ( $appointment_id <= 0 ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'شناسهٔ نوبت نامعتبر است', 422 );
        }

        try {
            $appt = $this->appointments->find( $appointment_id );
            if ( null === $appt ) {
                throw BookingException::of( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
            }

            $clinic_id    = (int) $appt['clinic_id'];
            $location_id  = (int) $appt['location_id'];
            $clinician_id = (int) $appt['clinician_id'];
            $patient_id   = (int) $appt['patient_id'];
            $current_slot = (int) $appt['slot_id'];

            $linked     = $this->db->fetchRow(
                'SELECT 1 AS ok FROM ' . $this->db->table( 'cpms_patient_user_links' ) . ' l'
                . ' INNER JOIN ' . $this->db->table( 'cpms_patients' ) . ' p ON p.id = l.patient_id AND p.clinic_id = l.clinic_id'
                . " WHERE l.wp_user_id = %d AND l.clinic_id = %d AND l.patient_id = %d AND p.status = 'active' LIMIT 1",
                [ $actor_user_id, $clinic_id, $patient_id ]
            );
            $proved_ids = $this->patient_access()->proved_patient_ids( $actor_user_id, $clinic_id );
            if ( null === $linked || ! in_array( $patient_id, $proved_ids, true ) ) {
                $this->audit(
                    'FORBIDDEN_ACCESS_ATTEMPT',
                    $actor_user_id,
                    'patient',
                    'appointment',
                    $appointment_id,
                    $patient_id,
                    null,
                    null,
                    [ 'via' => 'reschedule_options' ],
                    $clinic_id
                );
                throw BookingException::of( 'CLINIC_PERMISSION_DENIED', 'به این نوبت دسترسی ندارید', 403 );
            }
            $this->assert_patient_session_matches_clinic( $actor_user_id, $clinic_id );

            if ( 'confirmed' !== (string) $appt['status'] ) {
                throw BookingException::of( 'CLINIC_INVALID_TRANSITION', 'فقط نوبت‌های تأییدشده قابل جابه‌جایی هستند', 409 );
            }

            $this->assertNoActiveVisit( $appointment_id );

            // Package D — سیاستِ مهلتِ جابه‌جایی همان‌جا که POST هم اجرا می‌کند
            // (rescheduleAs) اعمال می‌شود تا بیمار هرگز به بن‌بست نرسد: اگر
            // POST پاسخ 409 CLINIC_POLICY_VIOLATION می‌دهد، همین درخواستِ
            // GET هم پیش از هر فهرستِ اسلات همان پاسخ را می‌دهد (fail closed).
            if ( null !== $this->patient_change_violation( $appt, 'booking.reschedule_deadline_hours', 24, $now_utc ?? $this->now() ) ) {
                throw BookingException::of( 'CLINIC_POLICY_VIOLATION', 'زمان جابه‌جایی این نوبت گذشته است (سیاست مطب)', 409 );
            }

            $filtered_days = [];
            if ( ! $this->clinic_is_suspended( $clinic_id ) && $this->clinic_organization_is_active( $clinic_id ) ) {
                $loc_row = $this->db->fetchRow(
                    'SELECT timezone FROM ' . $this->db->table( 'cpms_locations' )
                    . ' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
                    [ $location_id, $clinic_id ]
                );
                $tz_name = is_array( $loc_row ) ? trim( (string) ( $loc_row['timezone'] ?? '' ) ) : '';

                $location_tz = null;
                if ( '' !== $tz_name && in_array( $tz_name, timezone_identifiers_list(), true ) ) {
                    try {
                        $location_tz = new \DateTimeZone( $tz_name );
                    } catch ( \Throwable ) {
                        $location_tz = null;
                    }
                }

                $settings        = $this->settingsFor( $clinic_id );
                $max_future_days = (int) $settings->get( 'booking.max_future_days', 60 );
                $min_lead_hours  = max( 0, (int) $settings->get( 'booking.min_lead_hours', 2 ) );

                if ( $location_tz instanceof \DateTimeZone && $max_future_days > 0 ) {
                    $clock_utc        = $now_utc ?? $this->now();
                    $from_date        = $clock_utc->setTimezone( $location_tz )->format( 'Y-m-d' );
                    $max_utc          = $clock_utc->add( new \DateInterval( 'P' . $max_future_days . 'D' ) );
                    $to_date          = $max_utc->setTimezone( $location_tz )->format( 'Y-m-d' );
                    $location_details = $this->location_details_map( [ $location_id ], $clinic_id );
                    $location_info    = $location_details[ $location_id ] ?? null;

                    if ( null !== $location_info ) {
                        $candidates = $this->slots->availabilityCandidates( $clinic_id, $clinician_id, $from_date, $to_date );
                        $grouped    = [];
                        foreach ( $candidates as $row ) {
                            if ( (int) ( $row['location_id'] ?? 0 ) !== $location_id ) {
                                continue;
                            }
                            $candidate_id = (int) ( $row['id'] ?? 0 );
                            if ( $candidate_id <= 0 || $candidate_id === $current_slot ) {
                                continue;
                            }
                            $slot_date = (string) ( $row['slot_date'] ?? '' );
                            $slot_time = (string) ( $row['slot_time'] ?? '' );
                            if (
                                null !== BookingWindow::checkRequestWithTimezone(
                                    $slot_date,
                                    $slot_time,
                                    $location_tz,
                                    $clock_utc,
                                    $min_lead_hours,
                                    $max_future_days
                                )
                            ) {
                                continue;
                            }
                            $grouped[ $slot_date ][] = [
                                'slot_id'          => $candidate_id,
                                'time'             => substr( $slot_time, 0, 5 ),
                                'duration_min'     => (int) ( $row['duration_min'] ?? 0 ),
                                'capacity_left'    => (int) ( $row['capacity_left'] ?? 0 ),
                                'location_name'    => $location_info['name'],
                                'location_address' => $location_info['address'],
                            ];
                        }

                        foreach ( $grouped as $date => $slots ) {
                            $filtered_days[] = [
                                'date'   => $date,
                                'jalali' => Jalali::format_display_ymd( $date ),
                                'slots'  => $slots,
                            ];
                        }
                    }
                }
            }

            $clinician_row  = $this->db->fetchRow(
                'SELECT full_name FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE id = %d LIMIT 1',
                [ $clinician_id ]
            );
            $clinician_name = is_array( $clinician_row ) ? (string) ( $clinician_row['full_name'] ?? '' ) : '';

            return [
                'appointment_id' => $appointment_id,
                'reference_code' => (string) $appt['reference_code'],
                'current_jalali' => Jalali::format_display_ymd( (string) $appt['slot_date'] ),
                'current_time'   => substr( (string) $appt['slot_time'], 0, 5 ),
                'clinician_name' => $clinician_name,
                'days'           => $filtered_days,
            ];
        } catch ( Throwable $e ) {
            throw $this->toBookingException( $e );
        }
    }

    /**
     * @return array{appointment_id: int, reference_code: string, slot: array<string, mixed>, status: string, previous_appointment_id: int}
     */
    public function reschedule(int $wpUserId, int $appointmentId, int $newClinicianId, string $newDate, string $newTime, ?string $idemKey, ?int $newSlotId = null): array
    {
        return $this->rescheduleAs($wpUserId, $appointmentId, $newClinicianId, $newDate, $newTime, $idemKey, $newSlotId, 'patient');
    }

    /**
     * FR-5.3 — جابه‌جایی نوبت توسط منشی/کارکنان در محدودهٔ مجوز و Clinic معتبر.
     *
     * @return array{appointment_id: int, reference_code: string, slot: array<string, mixed>, status: string, previous_appointment_id: int}
     */
    public function rescheduleByStaff(int $actorUserId, int $appointmentId, int $newClinicianId, string $newDate, string $newTime, ?string $idemKey, ?int $newSlotId = null): array
    {
        return $this->rescheduleAs($actorUserId, $appointmentId, $newClinicianId, $newDate, $newTime, $idemKey, $newSlotId, 'staff');
    }

    /**
     * هستهٔ مشترک T7 — مسیر بیمار (B5) و مسیر کارکنی (FR-5.3) یک تراکنش/
     * قفل اسلات/Idempotency را به‌اشتراک می‌گذارند؛ تفاوت فقط مجوز، Policy
     * بازه، و نقش Audit است.
     *
     * Owner-issued product policy (NOT original SRS wording): staff is not
     * subject to the patient 24-hour reschedule deadline nor the patient
     * destination min-lead restriction; a successful staff reschedule still
     * sends BOTH the internal patient notification and the existing
     * reschedule SMS/change notification.
     *
     * @return array{appointment_id: int, reference_code: string, slot: array<string, mixed>, status: string, previous_appointment_id: int}
     */
    private function rescheduleAs(
        int $actor_user_id,
        int $appointment_id,
        int $new_clinician_id,
        string $new_date,
        string $new_time,
        ?string $idem_key,
        ?int $new_slot_id,
        string $actor
    ): array {
        if ( ! is_string( $idem_key ) || $idem_key === '' ) {
            throw BookingException::of('CLINIC_VALIDATION_FAILED', 'هدر Idempotency-Key برای این عملیات الزامی است');
        }

        // C6: دامنهٔ کلید = کلینیک نوبت (پیش از claim خوانده می‌شود)
        $scope_appt = $this->appointments->find( $appointment_id );
        if ( $scope_appt === null ) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404);
        }
        $idem_clinic_id = (int) $scope_appt['clinic_id'];

        // Authorize against the source Appointment before acquiring any tenant
        // lifecycle lock. The same checks are repeated after the locked row is read.
        if ( $actor === 'staff' ) {
            if ( $this->trustedClinicIdForStaff() !== $idem_clinic_id ) {
                throw BookingException::of( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
            }
            $this->assertAppointmentWithinExplicitScope( $scope_appt );
            $this->assert_own_appointment( $actor_user_id, $scope_appt );
            $this->assert_own_appointment( $actor_user_id, array( 'clinic_id' => $scope_appt['clinic_id'], 'clinician_id' => $new_clinician_id ) );
        } elseif ( $actor === 'patient' ) {
            if ( ! $this->has_durable_patient_link( $actor_user_id, (int) $scope_appt['patient_id'], (int) $scope_appt['clinic_id'] ) ) {
                throw BookingException::of( 'CLINIC_PERMISSION_DENIED', 'به این نوبت دسترسی ندارید', 403 );
            }
            $this->assert_patient_session_matches_clinic( $actor_user_id, (int) $scope_appt['clinic_id'] );
        }

        // Non-locking lifecycle preflight avoids claiming idempotency state for
        // a request that is already ineligible. The transaction repeats these
        // checks under the canonical Organization -> Clinic locks before write.
        if ( ! $this->clinic_organization_is_active( $idem_clinic_id ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'کلینیک یافت نشد', 404 );
        }
        $this->assert_clinic_accepting_new_demand( $idem_clinic_id );
        // CPMS-20261224-059 (box F) — moving an appointment onto a closed date is
        // a new booking for that date, so it is refused the same way.
        $this->assert_not_a_clinic_holiday( $idem_clinic_id, (string) $new_date );
        if ( $actor === 'patient' && ! $this->user_has_active_patient_in_clinic( $actor_user_id, (int) $scope_appt['patient_id'], (int) $scope_appt['clinic_id'] ) ) {
            throw BookingException::of( 'CLINIC_PERMISSION_DENIED', 'به این نوبت دسترسی ندارید', 403 );
        }
        $this->assertLicense(LicenseGate::OP_APPOINTMENT_RESCHEDULE);

        // Claim only after role, tenant/object ownership and lifecycle gates.
        // A denied selector must not leave idempotency state behind, and a
        // previously valid key must never replay after authority is revoked.
        $check = $this->idem->check( $idem_key, self::EP_RESCHEDULE, $actor_user_id, $appointment_id, $idem_clinic_id );
        if ( $check['is_replay'] ) {
            return $this->replayOrInFlight( $check, $actor_user_id );
        }

        try {
            [ $old_appt, $new_appt_id, $new_slot ] = $this->booking_transaction(
                function () use (
                    $actor_user_id,
                    $appointment_id,
                    $new_clinician_id,
                    $new_date,
                    $new_time,
                    $new_slot_id,
                    $actor,
                    $idem_clinic_id
                ): array {
                    // The source Appointment row is the outermost lock: check-in
                    // locks the Patient and Appointment before it inserts a Visit, and
                    // that insert takes a shared FK lock on the Clinic row. Taking the
                    // Organization/Clinic prefix first inverts that pair and produces a
                    // genuine deadlock, so the tenant prefix is acquired only after the
                    // source Appointment is locked and authorized.
                    $appt = $this->appointments->findForUpdate( $appointment_id );
                    $this->assert_read_succeeded(
                        'reschedule_appointment',
                        [ 'appointment_id' => $appointment_id, 'clinic_id' => $idem_clinic_id ]
                    );
                    if (
                        $appt === null
                        || (int) ( $appt['clinic_id'] ?? 0 ) !== $idem_clinic_id
                    ) {
                        throw BookingException::of( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
                    }
                    if ( $actor === 'staff' ) {
                        $this->assertAppointmentWithinExplicitScope( $appt );
                    }
                    if ( $actor === 'patient' ) {
                        if ( ! $this->user_has_active_patient_in_clinic( $actor_user_id, (int) $appt['patient_id'], (int) $appt['clinic_id'] ) ) {
                            $this->audit(
                                'FORBIDDEN_ACCESS_ATTEMPT',
                                $actor_user_id,
                                'patient',
                                'appointment',
                                $appointment_id,
                                (int) $appt['patient_id'],
                                null,
                                null,
                                [
                                    'mobile' => MobileValidator::mask( (string) ( $appt['patient_mobile'] ?? '' ) ),
                                ],
                                (int) $appt['clinic_id']
                            );
                            throw BookingException::of( 'CLINIC_PERMISSION_DENIED', 'به این نوبت دسترسی ندارید', 403 );
                        }
                        $this->assert_patient_session_matches_clinic( $actor_user_id, (int) $appt['clinic_id'] );
                    }

                    $to_state = $this->machineCheck( (string) $appt['status'], 'reschedule', $actor );

                    // I-3 (Phase 7 Slice 2) — T7: جابه‌جایی نوبتِ دارای ویزیت فعال
                    // ممنوع است؛ پیش از Policy بازه، رزرو Slot جدید و هر Mutation.
                    $this->assertNoActiveVisit( $appointment_id );

                    if ( $actor === 'patient' ) {
                        // Policy نوبت فعلی — از location_id خود appointment + timezone آن Location
                        $err = $this->patient_change_violation( $appt, 'booking.reschedule_deadline_hours', 24, $this->now() );
                        if ( $err !== null ) {
                            throw BookingException::of( 'CLINIC_POLICY_VIOLATION', 'زمان جابه‌جایی این نوبت گذشته است (سیاست مطب)', 409 );
                        }
                    }

                    $old_slot_id = (int) $appt['slot_id'];
                    if ( $actor === 'staff' ) {
                        $new_clinic_id = $this->trustedClinicIdForStaff();
                        if ( ! $this->memberships->clinician_participates_in( $new_clinician_id, $new_clinic_id ) ) {
                            throw BookingException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404 );
                        }
                    } else {
                        $new_clinic_id = $this->requireClinician( $new_clinician_id );
                    }

                    // Rescheduling carries the existing Patient into its replacement;
                    // never let a patient-owned Appointment or its PHI move across
                    // Clinic boundaries without a separate, Clinic-local patient flow.
                    if ( $new_clinic_id !== (int) $appt['clinic_id'] ) {
                        throw BookingException::of( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
                    }

                    // Cross-Clinic replacements are denied above, so locking the
                    // source Clinic's lifecycle prefix now serializes the destination
                    // lifecycle without moving PHI. The source Appointment is already
                    // locked, so check-in cannot deadlock against this order.
                    $this->lock_booking_tenant_prefix( $idem_clinic_id );

                    // Resolve new destination slot unambiguously (exact id preferred)
                    $new_slot = $this->resolve_slot_for_booking( $new_clinic_id, $new_clinician_id, $new_date, $new_time, $new_slot_id );
                    if ( $new_slot === null || (int) $new_slot['is_open'] !== 1 ) {
                        throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات مقصد یافت نشد', 404 );
                    }
                    if ( $actor === 'staff' && (int) $new_slot['clinic_id'] !== $new_clinic_id ) {
                        throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات مقصد یافت نشد', 404 );
                    }

                    $new_settings = $this->settingsFor( $new_clinic_id );
                    $min_lead     = $actor === 'staff' ? 0 : (int) $new_settings->get( 'booking.min_lead_hours', 2 );
                    $new_slot_id  = (int) $new_slot['id'];

                    // Lock both Slots in ascending id order after the tenant lifecycle
                    // rows; the Location lock follows the Slot locks (established order).
                    [ $first, $second ] = $old_slot_id < $new_slot_id ? [ $old_slot_id, $new_slot_id ] : [ $new_slot_id, $old_slot_id ];
                    $first_slot         = $this->slots->findForUpdate( $first );
                    $this->assert_read_succeeded(
                        'reschedule_first_slot',
                        [ 'slot_id' => $first, 'clinic_id' => $idem_clinic_id ]
                    );
                    $second_slot = $first_slot;
                    if ( $second !== $first ) {
                        $second_slot = $this->slots->findForUpdate( $second );
                    }

                    $this->assert_read_succeeded(
                        'reschedule_second_slot',
                        [ 'slot_id' => $second, 'clinic_id' => $idem_clinic_id ]
                    );
                    if ( $first_slot === null || $second_slot === null ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات مبدأ یا مقصد دیگر در دسترس نیست', 409 );
                    }
                    $locked_new_slot = $new_slot_id === $first ? $first_slot : $second_slot;
                    if (
                        (int) ( $locked_new_slot['id'] ?? 0 ) !== $new_slot_id
                        || (int) ( $locked_new_slot['clinic_id'] ?? 0 ) !== $new_clinic_id
                        || (int) ( $locked_new_slot['clinician_id'] ?? 0 ) !== $new_clinician_id
                        || (int) ( $locked_new_slot['location_id'] ?? 0 ) !== (int) $new_slot['location_id']
                        || (int) ( $locked_new_slot['is_open'] ?? 0 ) !== 1
                        || (string) ( $locked_new_slot['slot_date'] ?? '' ) !== $new_date
                        || $this->normalize_slot_time( (string) ( $locked_new_slot['slot_time'] ?? '' ) ) !== $this->normalize_slot_time( $new_time )
                    ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات مقصد دیگر در دسترس نیست', 409 );
                    }
                    $new_slot = $locked_new_slot;

                    // Location follows the Slot locks in every booking transaction.
                    $new_location_tz = $this->resolve_location_timezone_for_update( (int) $new_slot['location_id'], $new_clinic_id );

                    // Final timezone/window validation follows all lock waits, using
                    // the persisted destination Slot, Location, and Clinic policy.
                    $this->assertWindowWithTimezone( (string) $new_slot['slot_date'], (string) $new_slot['slot_time'], $new_location_tz, $min_lead, $new_settings );

                    if ( 'patient' === $actor ) {
                        $this->assert_patient_profile_complete_for_booking( (int) $appt['patient_id'] );
                    }

                    // D1 — جابه‌جایی روی بازهٔ هم‌پوشانِ نوبت دیگری رد می‌شود؛
                    // خودِ نوبتِ در حال جابه‌جایی از مقایسه کنار می‌رود.
                    $this->assert_no_patient_overlap(
                        (int) $appt['patient_id'],
                        (string) $new_slot['slot_date'],
                        (string) $new_slot['slot_time'],
                        (int) $new_slot['duration_min'],
                        $appointment_id,
                        'در اسلات مقصد نوبت Active دارید'
                    );
                    if ( 'patient' === $actor ) {
                        // D1-R2 — همان مسیرِ حسابِ بیمار، کلینیک‌های دیگر را هم می‌بیند.
                        $this->assert_no_account_overlap(
                            $actor_user_id,
                            (string) $new_slot['slot_date'],
                            (string) $new_slot['slot_time'],
                            (int) $new_slot['duration_min'],
                            $new_clinic_id,
                            $appointment_id
                        );
                    }
                    if ( (int) $new_slot['capacity'] - (int) $new_slot['booked_count'] - (int) $new_slot['held_count'] <= 0 ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات مقصد پر شد — اسلات دیگری انتخاب کنید', 409 );
                    }

                    $this->slots->release_booking( $old_slot_id );
                    if ( ! $this->slots->atomicBook( $new_slot_id ) ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'اسلات مقصد در لحظه نهایی پر شد', 409 );
                    }

                    $duration      = (int) $new_slot['duration_min'];
                    $end_time      = DurationResolver::slotEndTime( $new_time, $duration );
                    $now_sql       = $this->db->nowUtcSql();
                    $owner_user_id = $actor === 'staff'
                        ? ( (int) ( $appt['wp_user_id'] ?? 0 ) > 0 ? (int) $appt['wp_user_id'] : null )
                        : $actor_user_id;
                    $this->assertLicense( LicenseGate::OP_APPOINTMENT_RESCHEDULE );
                    $new_appt_id = $this->appointments->create(
                        [
							'clinic_id'         => (int) $new_slot['clinic_id'],
							'reference_code'    => $this->referenceCode( $new_date ),
							'clinician_id'      => $new_clinician_id,
							'patient_id'        => (int) $appt['patient_id'],
							'slot_id'           => $new_slot_id,
							'slot_date'         => $new_date,
							'slot_time'         => $new_time,
							'duration_min'      => $duration,        // Snapshot اسلات جدید
							'slot_end_time'     => $end_time,
							'wp_user_id'        => $owner_user_id,
							'reason'            => (string) $appt['reason'],
							'status'            => 'confirmed',
							'is_walkin_express' => (int) $appt['is_walkin_express'],
							'rescheduled_from'  => $appointment_id,
							'booked_at'         => $now_sql,
							'confirmed_at'      => $now_sql,
							'created_at'        => $now_sql,
							'updated_at'        => $now_sql,
						]
                    );

                    $this->cancel_pending_recall( (int) $new_slot['clinic_id'], (int) $appt['patient_id'], (int) $new_clinician_id, (int) $new_appt_id );

                    $reschedule_source_changed = $this->appointments->updateStatus(
                        $appointment_id,
                        [
							'status'         => $to_state,
							'rescheduled_to' => $new_appt_id,
							'updated_at'     => $now_sql,
						]
                    );
                    if ( $reschedule_source_changed < 1 ) {
                        throw new \RuntimeException( 'reschedule appointment status update affected zero rows' );
                    }

                    // D6 audit atomicity: old/new appointment writes, slot
                    // capacity moves and the mandatory audit share one boundary.
                    $rescheduled_view = $this->appointmentView( (array) $this->appointments->find( $new_appt_id ) );
                    $this->audit(
                        'APPOINTMENT_RESCHEDULED',
                        $actor_user_id,
                        $actor === 'patient' ? 'patient' : 'staff',
                        'appointment',
                        $new_appt_id,
                        (int) $appt['patient_id'],
                        null,
                        $rescheduled_view,
                        [
                            'from_appointment_id' => $appointment_id,
                            'from_date'           => (string) $appt['slot_date'],
                            'from_time'           => (string) $appt['slot_time'],
                        ],
                        (int) $appt['clinic_id']
                    );

                    return [ $appt, $new_appt_id, $new_slot ];
                }
            );
        // phpcs:ignore WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- retained catch style
        } catch (Throwable $e) {
            $this->idem->release( $idem_key, self::EP_RESCHEDULE, $actor_user_id, $appointment_id, $idem_clinic_id );
            // phpcs:ignore PEAR.Functions.FunctionCallSignature.SpaceAfterOpenBracket,PEAR.Functions.FunctionCallSignature.SpaceBeforeCloseBracket -- retained call style
            throw $this->toBookingException($e);
        }

        $new_appt = $this->appointments->find( $new_appt_id );
        $view     = $this->appointmentView( $new_appt );
        $response = array_merge( $view, [ 'previous_appointment_id' => $appointment_id ] );
        $this->idem->complete( $idem_key, self::EP_RESCHEDULE, $actor_user_id, $appointment_id, 200, $response, $idem_clinic_id );

        // Mandatory APPOINTMENT_RESCHEDULED audit now commits inside the
        // reschedule transaction above (D6 atomicity).
        $this->op->info( 'booking.rescheduled', ['old' => $appointment_id, 'new' => $new_appt_id, 'wp_user_id' => $actor_user_id, 'actor' => $actor] );

        // F8 §5 — نوبت قدیمی جایگزین شده → یادآوری‌های queued آن Cancel می‌شوند
        $this->notifications?->cancelQueuedForAppointment( $appointment_id );

        $patient = $this->patients->find( (int) $old_appt['patient_id'] );
        // phpcs:ignore WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceAfterOpenParenthesis,WordPress.WhiteSpace.ControlStructureSpacing.NoSpaceBeforeCloseParenthesis -- retained guard style
        if ($patient !== null) {
            $this->send_appointment_sms( SmsEvents::APPT_RESCHEDULED, (string) $patient['mobile'], $new_appt );
        }

        return $response;
    }

    // ================= D10 — Staff Create =================

    /**
     * @return array<string, mixed>
     */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingAfterOpen,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase,Squiz.Functions.FunctionDeclarationArgumentSpacing.SpacingBeforeClose -- published method signature
    public function createByStaff(int $actorUserId, int $patientId, int $clinicianId, string $slotDate, string $slotTime, ?string $reason, ?int $slotId = null): array
    // phpcs:ignore Generic.Functions.OpeningFunctionBraceKernighanRitchie.BraceOnNewLine -- established brace layout
    {
        $staff_input       = compact(
            'actorUserId',
            'patientId',
            'clinicianId',
            'slotDate',
            'slotTime',
            'reason',
            'slotId'
        );
        $actor_user_id     = (int) $staff_input['actorUserId'];
        $patient_id        = (int) $staff_input['patientId'];
        $clinician_id      = (int) $staff_input['clinicianId'];
        $slot_date         = (string) $staff_input['slotDate'];
        $slot_time         = (string) $staff_input['slotTime'];
        $reason_value      = $staff_input['reason'];
        $requested_slot_id = $staff_input['slotId'] === null ? null : (int) $staff_input['slotId'];

        $this->assertLicense( LicenseGate::OP_APPOINTMENT_BOOK );

        // Phase 4 Slice 2 — Shared Professional: Clinic معتبر فقط از Scope مورد
        // اعتماد (مرز REST کارکنی یا System-single تک‌کلینیکی)، نه از
        // clinicians.clinic_id (خانه/سازگاری) و نه از payload. بدون fallback
        // بی‌صدا به Clinic خانه در حالت چندکلینیکی.
        $trusted_clinic_id = $this->trustedClinicIdForStaff();
        // Staff-created appointments are new demand too (no staff/Organization bypass).
        $this->assert_clinic_accepting_new_demand( $trusted_clinic_id );
        // CPMS-20261224-059 (box F) — a staff-created appointment is new demand too.
        $this->assert_not_a_clinic_holiday( $trusted_clinic_id, $slot_date );
        $own_limit = App::doctor_patient_scope()->clinician_limit( $actor_user_id, $trusted_clinic_id );
        if ( null !== $own_limit && $own_limit !== $clinician_id ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404 );
        }
        if ( ! App::doctor_patient_scope()->allows_patient( $actor_user_id, $trusted_clinic_id, $patient_id ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404 );
        }
        if ( ! $this->memberships->clinician_participates_in( $clinician_id, $trusted_clinic_id ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404 );
        }

        $patient = $this->patients->find( $patient_id );
        if ( $patient === null || (string) $patient['status'] !== 'active' ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404 );
        }
        // C6: بیمار باید به همان Clinic معتبر تعلق داشته باشد (verify سمت سرور)
        if ( (int) $patient['clinic_id'] !== $trusted_clinic_id ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'بیمار یافت نشد', 404 );
        }

        // Resolve slot under trusted Clinic — exact identity preferred.
        $resolved_slot = $this->resolve_slot_for_booking(
            $trusted_clinic_id,
            $clinician_id,
            $slot_date,
            $slot_time,
            $requested_slot_id
        );
        if ( $resolved_slot === null || (int) $resolved_slot['is_open'] !== 1 ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات یافت نشد — ممکن است Schedule پزشک برای این روز تعریف نشده باشد', 404 );
        }
        if ( (int) $resolved_slot['clinic_id'] !== $trusted_clinic_id ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات یافت نشد — ممکن است Schedule پزشک برای این روز تعریف نشده باشد', 404 );
        }
        // N-3: Staff (حضوری/فوری) بدون min-lead — فقط Window + افق آینده، با Location timezone.
        $location_tz = $this->resolveLocationTimezone(
            (int) $resolved_slot['location_id'],
            $trusted_clinic_id
        );
        $settings    = $this->settingsFor( $trusted_clinic_id );
        $this->assertWindowWithTimezone( $slot_date, $slot_time, $location_tz, 0, $settings );

        try {
            $staff_appointment = $this->booking_transaction(
                function () use (
                    $patient_id,
                    $clinician_id,
                    $slot_date,
                    $slot_time,
                    $reason_value,
                    $resolved_slot,
                    $trusted_clinic_id,
                    $settings,
                    $actor_user_id
                ): array {
                    // New demand takes Organization -> Clinic -> Slot ->
                    // Location/capacity. This same tenant prefix is used by
                    // LocationService, so a lifecycle transition cannot interleave
                    // with the final booking. The Slot lock is acquired before the
                    // Location lock (the established booking order).
                    $this->lock_booking_tenant_prefix( $trusted_clinic_id );

                    $slot = $this->slots->findForUpdate( (int) $resolved_slot['id'] );
                    $this->assert_read_succeeded(
                        'staff_create_slot',
                        [
                            'slot_id'   => (int) $resolved_slot['id'],
                            'clinic_id' => $trusted_clinic_id,
                        ]
                    );
                    if (
                        $slot === null
                        || (int) ( $slot['clinic_id'] ?? 0 ) !== $trusted_clinic_id
                        || (int) ( $slot['clinician_id'] ?? 0 ) !== $clinician_id
                        || (int) ( $slot['location_id'] ?? 0 ) !== (int) $resolved_slot['location_id']
                        || (int) ( $slot['is_open'] ?? 0 ) !== 1
                        || (string) ( $slot['slot_date'] ?? '' ) !== $slot_date
                        || $this->normalize_slot_time( (string) ( $slot['slot_time'] ?? '' ) ) !== $this->normalize_slot_time( $slot_time )
                    ) {
                        throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات یافت نشد — ممکن است Schedule پزشک برای این روز تعریف نشده باشد', 404 );
                    }
                    $locked_location_tz = $this->resolve_location_timezone_for_update(
                        (int) $slot['location_id'],
                        $trusted_clinic_id
                    );
                    $this->assertWindowWithTimezone(
                        (string) $slot['slot_date'],
                        (string) $slot['slot_time'],
                        $locked_location_tz,
                        0,
                        $settings
                    );
                    $slot_id = (int) $slot['id'];

                    // D1 — ردیف Patient پیش از بررسی هم‌پوشانی قفل می‌شود تا دو
                    // ثبت هم‌زمان کارکنان نتوانند هر دو از این بررسی بگذرند.
                    $this->lock_patient_row_for_overlap( $patient_id, $trusted_clinic_id );
                    $this->assert_no_patient_overlap(
                        $patient_id,
                        (string) $slot['slot_date'],
                        (string) $slot['slot_time'],
                        (int) $slot['duration_min'],
                        null,
                        'بیمار در این ساعت نوبت Active دارد'
                    );
                    if ( (int) $slot['capacity'] - (int) $slot['booked_count'] <= 0 ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'ظرفیت این اسلات تکمیل است', 409 );
                    }
                    if ( ! $this->slots->atomicBook( $slot_id ) ) {
                        throw BookingException::of( 'CLINIC_SLOT_TAKEN', 'ظرفیت این اسلات تکمیل شد', 409 );
                    }

                    $duration = (int) $slot['duration_min'];
                    $now_sql  = $this->db->nowUtcSql();
                    // The final decision is after capacity/Location lock waits.
                    $this->assertLicense( LicenseGate::OP_APPOINTMENT_BOOK );
                    $appt_id = $this->appointments->create(
                        [
                            'clinic_id'         => (int) $slot['clinic_id'],
                            'reference_code'    => $this->referenceCode( $slot_date ),
                            'clinician_id'      => $clinician_id,
                            'patient_id'        => $patient_id,
                            'slot_id'           => $slot_id,
                            'slot_date'         => $slot_date,
                            'slot_time'         => $slot_time,
                            'duration_min'      => $duration,
                            'slot_end_time'     => DurationResolver::slotEndTime( $slot_time, $duration ),
                            'reason'            => is_string( $reason_value ) && $reason_value !== '' ? mb_substr( $reason_value, 0, 255 ) : null,
                            'status'            => 'confirmed', // N-2: create→pending→confirm در یک operation ( مطابه State Machine )
                            'is_walkin_express' => 0,
                            'booked_at'         => $now_sql,
                            'confirmed_at'      => $now_sql,
                            'created_at'        => $now_sql,
                            'updated_at'        => $now_sql,
                        ]
                    );

                    $this->machineCheck( 'new', 'create', 'secretary' );
                    $this->machineCheck( 'pending', 'confirm', 'secretary' );
                    $this->cancel_pending_recall( (int) $slot['clinic_id'], (int) $patient_id, (int) $clinician_id, (int) $appt_id );

                    // D6 audit atomicity: slot claim, appointment row and the
                    // mandatory audit commit/roll back together.
                    $staff_view = $this->appointmentView( (array) $this->appointments->find( $appt_id ) );
                    $this->audit(
                        'APPOINTMENT_CREATED',
                        $actor_user_id,
                        'staff',
                        'appointment',
                        $appt_id,
                        $patient_id,
                        null,
                        $staff_view,
                        [],
                        (int) $slot['clinic_id']
                    );

                    return [
                        'appointment'    => $this->appointments->find( $appt_id ),
                        'appointment_id' => $appt_id,
                        'slot'           => $slot,
                    ];
                }
            );
        } catch ( Throwable $e ) {
            throw $this->toBookingException( $e );
        }

        $appt    = $staff_appointment['appointment'];
        $appt_id = (int) $staff_appointment['appointment_id'];
        $view    = $this->appointmentView( $appt );
        // Mandatory APPOINTMENT_CREATED audit now commits inside the staff
        // booking transaction above (D6 atomicity).
        $this->op->info(
            'booking.staff_created',
            [
                'appointment_id' => $appt_id,
                'actor'          => $actor_user_id,
            ]
        );

        $this->send_appointment_sms( SmsEvents::APPT_CONFIRMED, (string) ( $patient['mobile'] ?? '' ), $appt );

        return $view;
    }

    // ================= D11 — Staff Cancel =================

    /**
     * @return array{appointment_id: int, status: string}
     */
    public function cancelByStaff(int $actorUserId, int $appointmentId, ?string $reason): array
    {
        // منشی: بدون محدودیت Deadline (SRS FR-5.3 — در محدوده مجوز)
        return $this->cancel($actorUserId, $appointmentId, $reason, 'staff');
    }

    /**
     * FR-5.5 — manual T8 (staff/secretary). Reason is required and is stored
     * only in APPOINTMENT_NO_SHOW audit evidence — appointments.reason (booking
     * reason) is never overwritten. Slot counters are not mutated.
     *
     * @return array{appointment_id: int, status: string}
     */
    public function markNoShowByStaff(int $actorUserId, int $appointmentId, ?string $reason): array
    {
        $trimmed = is_string($reason) ? trim($reason) : '';
        if ($trimmed === '') {
            throw BookingException::of('CLINIC_VALIDATION_FAILED', 'دلیل عدم حضور الزامی است', 422);
        }

        // Bound to a variable first so the legacy multi-line closure keeps its
        // original body bytes (PEAR.Functions.FunctionCallSignature requires the
        // open parenthesis to be the last content on a multi-line call line).
        $no_show = function () use ( $appointmentId, $trimmed, $actorUserId ): array { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy closure imports retained for pre-existing body.
            $appt = $this->appointments->findForUpdate($appointmentId);
            $this->assert_read_succeeded(
                'no_show_appointment',
                [ 'appointment_id' => (int) ( $appt['id'] ?? 0 ) ]
            );
            if ($appt === null) {
                throw BookingException::of('CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404);
            }
            $this->assertAppointmentWithinExplicitScope($appt);
            $this->assert_own_appointment( $actorUserId, $appt ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
            // Three-stage license (design §7.3): staff-manual no-show is existing-record
            // maintenance in Stage 2 (RBAC + reason + actor audit); at/after T1 every
            // appointment-state mutation is denied (read remains available).
            $this->assertLicense( LicenseGate::OP_APPOINTMENT_NOSHOW );

            $toState = $this->machineCheck((string) $appt['status'], 'no_show', 'staff');
            $this->assertNoActiveVisit($appointmentId);

            // Owner decision CPMS-20261224-209: the staff no-show is available
            // from the appointment start instant, read in the appointment's own
            // Location timezone. The decision instant comes from the bounded
            // clock seam, so the boundary is testable with fixed timestamps.
            $location_tz    = $this->resolve_location_timezone_for_update( (int) $appt['location_id'], (int) $appt['clinic_id'] );
            $slot_start_utc = BookingWindow::slotUtcInstant( (string) $appt['slot_date'], (string) $appt['slot_time'], $location_tz );
            if ( $slot_start_utc === null ) {
                throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'تاریخ/ساعت نوبت در تقویم Location معتبر نیست' );
            }
            if ( $slot_start_utc > $this->now() ) {
                throw BookingException::of( 'CLINIC_POLICY_VIOLATION', 'زمان شروع نوبت فرا نرسیده است؛ ثبت عدم حضور تنها از زمان شروع نوبت به وقت این موقعیت ممکن است', 409 );
            }

            $nowSql = $this->db->nowUtcSql();
            $no_show_changed = $this->appointments->updateStatus(
                (int) $appt['id'],
                [
                'status' => $toState,
                'no_show_at' => $nowSql,
                'active_visit_id' => null,
                'updated_at' => $nowSql,
                ]
            );
            if ( $no_show_changed < 1 ) {
                throw new \RuntimeException( 'no-show appointment status update affected zero rows' );
            }

            // D6 audit atomicity: the no-show status mutation and its mandatory
            // audit commit/roll back together; reason evidence stays audit-only.
            $actor_user_id  = (int) $actorUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $appointment_id = (int) $appointmentId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.
            $to_state       = (string) $toState; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing legacy parameter naming preserved.

            $this->audit(
                'APPOINTMENT_NO_SHOW',
                $actor_user_id,
                'staff',
                'appointment',
                $appointment_id,
                (int) $appt['patient_id'],
                [ 'status' => (string) $appt['status'] ],
                [ 'status' => $to_state ],
                [ 'reason' => $trimmed ],
                (int) $appt['clinic_id']
            );

            return [$appt, $toState];
        };

        [ $appt, $toState ] = $this->db->transactional( $no_show ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy tuple key preserved for unchanged call sites below.

        // Mandatory APPOINTMENT_NO_SHOW audit now commits inside the no-show
        // transaction above (D6 atomicity).
        $this->op->info( 'booking.no_show', [ 'appointment_id' => $appointmentId, 'actor' => $actorUserId ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy method parameters preserved on unchanged call sites.

        return ['appointment_id' => $appointmentId, 'status' => $toState];
    }

    /**
     * A doctor changes their own appointments; others are reported as not found.
     *
     * @param array<string, mixed> $appt Row with clinic_id and clinician_id.
     */
    private function assert_own_appointment( int $actor_user_id, array $appt ): void {
        if ( ! App::doctor_patient_scope()->allows_visit( $actor_user_id, $appt ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
        }
    }

    // ================= D9 — Staff List =================

    /**
     * @return list<array<string, mixed>>
     */
    public function listForClinician(int $clinicianId, string $date, ?string $status): array
    {
        // Phase 4 Slice 2 — Shared Professional list: فقط نوبت‌های Clinic
        // معتبر (دامنه‌بندی + مشارکت پایدار فعال؛ 404 parity بدون نشت).
        $trustedClinicId = $this->trustedClinicIdForStaff();
        $own_limit = App::doctor_patient_scope()->clinician_limit( get_current_user_id(), $trustedClinicId ); // phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
        if ( null !== $own_limit && $own_limit !== $clinicianId ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing parameter name.
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404 );
        }
        if (!$this->memberships->clinician_participates_in($clinicianId, $trustedClinicId)) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404);
        }
        $rows = $this->appointments->listByClinicianDate($trustedClinicId, $clinicianId, $date);
        if ($status !== null && $status !== '') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (string) $r['status'] === $status));
        }

        return $this->mapAppointmentViews($rows);
    }

    // ================= Internal =================

    /**
     * @return array{appointment_id: int, status: string}
     */
    private function cancel(int $wpUserId, int $appointmentId, ?string $reason, string $actor): array
    {
        $this->assertLicense(LicenseGate::OP_APPOINTMENT_CANCEL);

        // The published parameter names are part of the PHP 8 named-argument
        // contract and cannot change. Read them through compact() string keys
        // so the body below works with snake_case locals only (same pattern
        // as hold()/confirm()).
        $cancel_args           = compact( 'wpUserId', 'appointmentId' );
        $cancel_wp_user_id     = (int) $cancel_args['wpUserId'];
        $cancel_appointment_id = (int) $cancel_args['appointmentId'];

        [$appt, $to_state, $slot_id] = $this->db->transactional(
            function () use ( $cancel_wp_user_id, $cancel_appointment_id, $reason, $actor ): array {
                $appt = $this->appointments->findForUpdate( $cancel_appointment_id );
                $this->assert_read_succeeded(
                    'cancel_appointment',
                    [ 'appointment_id' => (int) ( $appt['id'] ?? 0 ) ]
                );
                if ( $appt === null ) {
                    throw BookingException::of( 'CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404 );
                }
                if ( $actor === 'staff' ) {
                    // Phase 3 Slice 6B — D11 مسیر کارکنی: مالکیت پایدار نوبت در
                    // برابر Clinic معتبرِ صریحِ درخواست؛ نوبتِ Clinic دیگر همان
                    // پاکتِ «نوبت یافت نشد» را می‌گیرد — پیش از هر UPDATE/Release.
                    // شاخه بیمار (B4) مالکیت خودش را در ادامه اعمال می‌کند.
                    $this->assertAppointmentWithinExplicitScope( $appt );
                    $this->assert_own_appointment( $cancel_wp_user_id, $appt );
                }
                if ( $actor === 'patient' ) {
                    if (
                        ! $this->user_has_active_patient_in_clinic(
                            $cancel_wp_user_id,
                            (int) $appt['patient_id'],
                            (int) $appt['clinic_id']
                        )
                    ) {
                        // phpcs:disable PEAR.Functions.FunctionCallSignature.MultipleArguments,PEAR.Functions.FunctionCallSignature.CloseBracketLine -- PSR compact multi-line call, established file style; security, SQL, i18n and escaping sniffs stay active.
                        $mobile_mask = MobileValidator::mask( (string) ( $appt['patient_mobile'] ?? '' ) );
                        $this->audit(
                            'FORBIDDEN_ACCESS_ATTEMPT',
                            $cancel_wp_user_id,
                            'patient',
                            'appointment',
                            $cancel_appointment_id,
                            (int) $appt['patient_id'],
                            null,
                            null,
                            [
                                'mobile' => $mobile_mask,
                            ],
                            (int) $appt['clinic_id']
                        );
                        // phpcs:enable
                        throw BookingException::of( 'CLINIC_PERMISSION_DENIED', 'به این نوبت دسترسی ندارید', 403 );
                    }
                    $this->assert_patient_session_matches_clinic( $cancel_wp_user_id, (int) $appt['clinic_id'] );
                }

                $to_state = $this->machineCheck( (string) $appt['status'], 'cancel', $actor );

                // I-3 (Phase 7 Slice 2) — T5/T6: تا وقتی ویزیتِ واقعاً فعال به این
                // نوبت متصل است، لغو ممنوع است. بررسی روی همان ردیفِ قفل‌شده و پیش
                // از هر تغییر وضعیت/Slot انجام می‌شود.
                $this->assertNoActiveVisit( $cancel_appointment_id );

                if ( $actor === 'patient' ) {
                    // SRS FR-4.9: حداقل X ساعت قبل از شروع — با timezone Location خود appointment (Two-Clock)
                    $err = $this->patient_change_violation( $appt, 'booking.cancel_deadline_hours', 24, $this->now() );
                    if ( $err !== null ) {
                        throw BookingException::of( 'CLINIC_POLICY_VIOLATION', 'زمان لغو این نوبت گذشته است (سیاست مطب)', 409 );
                    }
                }

                $slot_id        = (int) $appt['slot_id'];
                $now_sql        = $this->db->nowUtcSql();
                $appointment_id = (int) $cancel_appointment_id;
                $wp_user_id     = (int) $cancel_wp_user_id;
                $to_state       = (string) $to_state;
                // گارد affected-rows: `updateStatus()` در حالت soft روی خطای واقعی
                // درایور صفر (بدون استثنا) برمی‌گرداند — چون شناسهٔ قفل‌شده از قبل
                // خوانده شده صفر در حالت عادی یعنی خطای پنهان‌شدهٔ DB. صفر ردیف
                // ⇒ تراکنش ROLLBACK می‌شود ⇒ نوبت/ظرفیت/Audit نیمه‌کاره نمی‌ماند.
                $cancelled_rows = (int) $this->appointments->updateStatus(
                    $appointment_id,
                    [
                        'status'                  => $to_state,
                        'cancelled_at'            => $now_sql,
                        'cancel_reason'           => is_string( $reason ) && $reason !== '' ? mb_substr( $reason, 0, 255 ) : null,
                        'cancelled_by_wp_user_id' => $wp_user_id,
                        'updated_at'              => $now_sql,
                    ]
                );
                if ( $cancelled_rows < 1 ) {
                    throw new \RuntimeException( 'cancel appointment status update affected zero rows' );
                }
                $this->slots->release_booking( (int) $appt['slot_id'] );

                // D6 audit atomicity: the cancellation, slot release and mandatory
                // audit commit/roll back together (staff and patient paths share it).
                $this->audit(
                    'APPOINTMENT_CANCELLED',
                    $wp_user_id,
                    $actor === 'patient' ? 'patient' : 'staff',
                    'appointment',
                    $appointment_id,
                    (int) $appt['patient_id'],
                    [ 'status' => (string) $appt['status'] ],
                    [ 'status' => $to_state, 'reason' => is_string( $reason ) ? mb_substr( $reason, 0, 255 ) : null ],
                    [],
                    (int) $appt['clinic_id']
                );

                // Transactional outbox: a committed cancellation cannot lose its
                // patient notification if PHP exits immediately after COMMIT. The
                // worker only queues SMS/internal rows; it never claims delivery.
                if ( $actor === 'staff' && (string) $appt['status'] === 'confirmed' ) {
                    App::jobs()->enqueue(
                        'appointment.cancel_notify',
                        [
                            'clinic_id'      => (int) $appt['clinic_id'],
                            'appointment_id' => $cancel_appointment_id,
                        ],
                        priority: 8
                    );
                }

                return [$appt, $to_state, $slot_id];
        });

        // Mandatory APPOINTMENT_CANCELLED audit now commits inside the
        // cancellation transaction above (D6 atomicity).
        $this->op->info( 'booking.cancelled', [ 'appointment_id' => $appointmentId, 'by' => $wpUserId, 'actor' => $actor ] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- legacy method parameters preserved on unchanged call sites.

        // F8 §5 — انصراف خودکار: لغو نوبت → Cancel اعلان‌های queued مرتبط
        // (یادآوری‌های queued همان نوبت — apt:{id}).
        $this->notifications?->cancelQueuedForAppointment( $cancel_appointment_id );

        if ( $actor === 'patient' && (string) $appt['status'] === 'confirmed' ) {
            $patient = $this->patients->find( (int) $appt['patient_id'] );
            if ( $patient !== null ) {
                $this->send_appointment_sms( SmsEvents::APPT_CANCELLED, (string) $patient['mobile'], $appt );
            }
        }

        return ['appointment_id' => $cancel_appointment_id, 'status' => $to_state];
    }

    /** Durable cancellation outbox worker; safe to retry after a crash. */
    public function dispatch_cancellation_notification( int $appointment_id ): void {
        $appt = $this->appointments->find( $appointment_id );
        if ( $appt === null || (string) $appt['status'] !== 'cancelled_by_staff' ) {
            return;
        }
        $patient = $this->patients->find( (int) $appt['patient_id'] );
        if ( $patient === null ) {
            throw new \RuntimeException( 'CANCELLATION_PATIENT_MISSING' );
        }
        // Both durable channel rows and the SMS job commit together. Existing
        // SMS/internal dedupe keys make a repeated worker attempt harmless.
        // The worker is scope-neutral: bind the persisted appointment Clinic
        // for the internal notification publisher, then restore the caller.
        $previous = \ClinicCore\Application\Scope\ScopeContext::tryGet();
        App::replaceExplicitScope( \ClinicCore\Application\Scope\ClinicScope::forClinic( (int) $appt['clinic_id'] ) );
        try {
            $this->db->transactional(
                function () use ( $appt, $patient ): void {
                    $this->send_appointment_sms( SmsEvents::APPT_CANCELLED, (string) $patient['mobile'], $appt, true );
                }
            );
        } finally {
            App::replaceExplicitScope( $previous );
        }
    }

    private function machineCheck(string $from, string $event, string $actor): string
    {
        // «staff» یک گروه است نه نقش — ماشین با نقش‌های منطقی (secretary/doctor)
        // کار می‌کند؛ در نبود نقش مشخص، هر دو نقش کارکن امتحان می‌شوند.
        $candidates = $actor === 'staff' ? ['secretary', 'doctor'] : [$actor];
        $last = null;
        foreach ($candidates as $candidate) {
            try {
                return AppointmentMachine::create()->machine()->assert($from, $event, $candidate);
            } catch (InvalidTransitionException $e) {
                $last = $e;
            }
        }

        throw BookingException::of('CLINIC_INVALID_TRANSITION', 'این عمل برای وضعیت فعلی نوبت مجاز نیست', 409);
    }

    /**
     * Validate a browser-supplied Location selector against the persisted slot.
     * The selector is never used to resolve tenant scope or booking identity.
     *
     * @param array<string, mixed>|null $slot Resolved persisted slot.
     */
    private function assert_requested_location_matches_slot( ?array $slot, ?int $location_id ): void {
        if ( $location_id === null ) {
            return; // Legacy callers may omit the redundant selector.
        }
        if (
            $slot === null
            || $location_id <= 0
            || $location_id !== (int) ( $slot['location_id'] ?? 0 )
        ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات انتخابی یافت نشد', 404 );
        }
    }

    /**
     * Non-locking preflight for a real, active Location owned by the Slot Clinic.
     * New-demand transactions repeat this by locking the Location after the
     * Organization -> Clinic prefix and before Slot/capacity rows. Historical
     * appointment operations continue to resolve their Location timezone without
     * requiring current activity.
     */
    private function assert_active_location_for_booking( int $location_id, int $clinic_id ): void {
        if ( $location_id <= 0 || $clinic_id <= 0 ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'محل نوبت یافت نشد', 404 );
        }
        $location = $this->db->fetchRow(
            'SELECT id FROM ' . $this->db->table( 'cpms_locations' )
            . ' WHERE id = %d AND clinic_id = %d AND is_active = 1 LIMIT 1',
            [ $location_id, $clinic_id ]
        );
        $this->assert_read_succeeded(
            'location_active',
            [ 'location_id' => $location_id, 'clinic_id' => $clinic_id ]
        );
        if ( $location === null || (int) ( $location['id'] ?? 0 ) !== $location_id ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'محل نوبت یافت نشد', 404 );
        }
    }

    /**
     * Tell a driver-level read failure apart from a genuinely absent or
     * inactive row. CpmsDb soft mode returns null/false on SQL error while
     * wpdb keeps the driver text. OpLogger writes are NOT transactional, so a
     * diagnostic written inside the SQL transaction would be discarded by its
     * rollback: defer it to booking_transaction() until after the rollback,
     * and write it immediately when no booking transaction is open. Only the
     * fixed read label, driver errno and numeric identifiers are recorded; the
     * driver message is a failure signal, never diagnostic payload.
     *
     * @param string $read Read label for the diagnostic.
     * @param array<string, int> $ids Non-PII identifiers for the diagnostic.
     * @return void
     */
    private function assert_read_succeeded( string $read, array $ids ): void {
        $error = (string) $this->db->wpdb()->last_error;
        if ( $error === '' ) {
            return;
        }
        $context = [
            'read'      => $read,
            'sql_errno' => $this->sql_errno(),
        ];
        foreach ( [ 'clinic_id', 'organization_id', 'location_id', 'clinician_id', 'slot_id', 'hold_id', 'appointment_id' ] as $key ) {
            if ( isset( $ids[ $key ] ) && is_int( $ids[ $key ] ) && $ids[ $key ] > 0 ) {
                $context[ $key ] = $ids[ $key ];
            }
        }
        if ( $this->booking_tx_depth > 0 ) {
            $this->lock_failure_context = $context;
        } else {
            $this->op->error( 'booking.lock_read_failed', $context );
        }

        throw BookingException::of(
            self::LOCK_BUSY_CODE,
            self::LOCK_BUSY_TEXT,
            self::LOCK_BUSY_HTTP
        );
    }

    /** Best-effort driver errno; no query is issued and no PHI is read. */
    private function sql_errno(): int {
        $dbh = $this->db->wpdb()->dbh ?? null;

        return $dbh instanceof \mysqli ? (int) $dbh->errno : 0;
    }

    /**
     * Transition guard shared by every hold-state transition this service
     * performs (resume, confirm pre-transaction expiry, confirm conversion,
     * compensation release). It returns the number of affected rows and never
     * confuses "real DB error" with "zero rows matched":
     *
     *   1) raw `$wpdb->query()` result: `false` = the write failed (even when
     *      the driver recorded no message); an int = affected rows;
     *   2) `$wpdb->last_error`: non-empty = the driver reported an error.
     *
     * Zero affected rows is a legitimate outcome (a concurrent transition won,
     * or the slot counter was already at its floor of zero) and is returned as
     * int 0. A real error throws RuntimeException, so the surrounding
     * transaction rolls back and the caller maps it with the existing error
     * contracts (CLINIC_INTERNAL_ERROR via toBookingException) — no new codes.
     * This mirrors HoldsExpireHandler::guardedWrite; keep the two in sync.
     *
     * @param array<int, mixed> $params
     */
    private function guarded_capacity_write( string $sql, array $params ): int {
        $prepared = $this->db->prepare( $sql, $params );
        $result   = $this->db->wpdb()->query( $prepared ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared immediately above.
        $error    = $this->db->wpdb()->last_error;

        if ( $result === false ) {
            throw new \RuntimeException(
                'booking hold transition write failed: ' . ( $error === '' ? 'wpdb returned false without an error message' : $error )
            );
        }
        if ( ! is_int( $result ) ) {
            throw new \RuntimeException( 'booking hold transition write returned a non-int result for a write statement' );
        }
        if ( $error !== '' ) {
            throw new \RuntimeException( 'booking hold transition write failed: ' . $error );
        }

        return $result;
    }

    /**
     * HG-4 D3: recognise the DB unique guard of migration 0033 only. Same shape
     * as AppointmentRepository::is_reference_collision :132-133 — the server
     * error text must name both the duplicate and this index, so no other
     * unique key (u_hold_token, for instance) is reported as a taken slot.
     */
    private function is_active_hold_duplicate( string $error ): bool {
        return str_contains( $error, 'Duplicate entry' )
            && str_contains( $error, 'u_hold_active' );
    }

    /**
     * Run a booking transaction. OpLogger writes are NOT transactional: a row
     * inserted inside the SQL transaction would be discarded by its rollback.
     * The deferred diagnostic is therefore emitted only after CpmsDb has
     * rolled the failure back.
     *
     * @template T
     * @param callable(): T $callback Transaction body.
     * @return T
     */
    private function booking_transaction( callable $callback ): mixed {
        $this->lock_failure_context = null;
        ++$this->booking_tx_depth;
        try {
            return $this->db->transactional( $callback );
        } catch ( BookingException $e ) {
            $this->flush_lock_failure_diagnostic();
            throw $e;
        } finally {
            --$this->booking_tx_depth;
        }
    }

    /** Emit a deferred read-failure diagnostic after the rollback finished. */
    private function flush_lock_failure_diagnostic(): void {
        if ( $this->lock_failure_context === null ) {
            return;
        }
        $this->op->error( 'booking.lock_read_failed', $this->lock_failure_context );
        $this->lock_failure_context = null;
    }

    /**
     * Resolve authoritative Location timezone for a concrete slot/appointment.
     * Validates Location belongs to same Clinic and timezone is valid IANA.
     * Fail-closed on invalid/missing.
     */
    private function resolveLocationTimezone(int $locationId, int $clinicId): \DateTimeZone
    {
        $location_input = compact( 'locationId', 'clinicId' );
        $location_id    = (int) $location_input['locationId'];
        $clinic_id      = (int) $location_input['clinicId'];
        if ( $location_id <= 0 || $clinic_id <= 0 ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'شناسه Location نامعتبر است' );
        }

        $row = $this->db->fetchRow(
            'SELECT id, clinic_id, timezone FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE id = %d LIMIT 1',
            [ $location_id ]
        );
        $this->assert_read_succeeded(
            'location_timezone',
            [ 'location_id' => $location_id, 'clinic_id' => $clinic_id ]
        );
        if ( $row === null ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'Location یافت نشد', 404 );
        }
        if ( (int) $row['clinic_id'] !== $clinic_id ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'Location به کلینیک دیگری تعلق دارد', 422 );
        }
        $tz_name = trim( (string) ( $row['timezone'] ?? '' ) );
        if ( $tz_name === '' || ! in_array( $tz_name, timezone_identifiers_list(), true ) ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'Timezone Location نامعتبر است' );
        }
        try {
            return new \DateTimeZone( $tz_name );
        } catch ( \Throwable ) {
            // Narrow boundary: invalid/unsupported identifiers become the
            // established validation error instead of escaping as a fatal.
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'Timezone Location نامعتبر است' );
        }
    }

    /**
     * Lock and validate the exact active Location after Organization -> Clinic
     * and before any Slot/capacity lock in a new-demand transaction.
     */
    private function resolve_location_timezone_for_update( int $location_id, int $clinic_id ): \DateTimeZone {
        if ( $location_id <= 0 || $clinic_id <= 0 ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'شناسه Location نامعتبر است' );
        }

        $row = $this->db->fetchRowForUpdate(
            'SELECT id, clinic_id, timezone, is_active FROM ' . $this->db->table( 'cpms_locations' ) . ' WHERE id = %d LIMIT 1',
            [ $location_id ]
        );
        $this->assert_read_succeeded(
            'location',
            [ 'location_id' => $location_id, 'clinic_id' => $clinic_id ]
        );
        if ( $row === null ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'Location یافت نشد', 404 );
        }
        if ( (int) $row['clinic_id'] !== $clinic_id ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'Location به کلینیک دیگری تعلق دارد', 422 );
        }
        if ( (int) ( $row['is_active'] ?? 0 ) !== 1 ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'Location یافت نشد', 404 );
        }
        $tz_name = trim( (string) ( $row['timezone'] ?? '' ) );
        if ( $tz_name === '' || ! in_array( $tz_name, timezone_identifiers_list(), true ) ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'Timezone Location نامعتبر است' );
        }
        try {
            return new \DateTimeZone( $tz_name );
        } catch ( \Throwable ) {
            // Narrow boundary: invalid/unsupported identifiers become the
            // established validation error instead of escaping as a fatal.
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'Timezone Location نامعتبر است' );
        }
    }

    /**
     * A persisted slot is bookable only when its own Location-local wall time
     * resolves to one UTC instant. This is deliberately based on persisted slot
     * data, not request fields, so a legacy hold cannot bypass the policy.
     *
     * @param array<string, mixed> $slot
     */
    private function assert_slot_has_bookable_local_time( array $slot ): void {
        $location_tz = $this->resolveLocationTimezone(
            (int) ( $slot['location_id'] ?? 0 ),
            (int) ( $slot['clinic_id'] ?? 0 )
        );
        if (
            BookingWindow::slotUtcInstant(
                (string) ( $slot['slot_date'] ?? '' ),
                (string) ( $slot['slot_time'] ?? '' ),
                $location_tz
            ) === null
        ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'تاریخ/ساعت نوبت نامعتبر است' );
        }
    }

    /**
     * Compatibility-safe slot resolution.
     * - If explicit slotId given: load exact slot, validate Clinic ownership + redundant fields if supplied.
     * - Else legacy tuple: fetch ALL matching slots; 0 => null (not found), 1 => that slot, >1 => FAIL CLOSED ambiguous.
     *
     * @return array<string, mixed>|null
     */
    private function resolve_slot_for_booking( int $clinic_id, int $clinician_id, string $slot_date, string $slot_time, ?int $slot_id = null ): ?array
    {
        // Exact identity path — stable slot_id
        if ( $slot_id !== null && $slot_id > 0 ) {
            $slot = $this->slots->findByIdAndClinic( $slot_id, $clinic_id );
            if ($slot === null) {
                throw BookingException::of('CLINIC_NOT_FOUND', 'اسلات با شناسه داده‌شده یافت نشد', 404);
            }
            // Validate clinician if tuple also supplied (redundant check)
            if ( (int) $slot['clinician_id'] !== $clinician_id ) {
                throw BookingException::of('CLINIC_VALIDATION_FAILED', 'اسلات به پزشک دیگری تعلق دارد', 422);
            }
            if ( (string) $slot['slot_date'] !== $slot_date || $this->normalize_slot_time( (string) $slot['slot_time'] ) !== $this->normalize_slot_time( $slot_time ) ) {
                // Allow H:i vs H:i:s normalization but require date/time match if both supplied
                $norm_requested = substr( $slot_date . ' ' . $this->normalize_slot_time( $slot_time ), 0, 19 );
                $norm_slot      = (string) $slot['slot_date'] . ' ' . $this->normalize_slot_time( (string) $slot['slot_time'] );
                if ( substr( $norm_requested, 0, 16 ) !== substr( $norm_slot, 0, 16 ) ) {
                    throw BookingException::of('CLINIC_VALIDATION_FAILED', 'تاریخ/ساعت با شناسه اسلات همخوانی ندارد', 422);
                }
            }
            return $slot;
        }

        // Legacy tuple path — ambiguity-safe
        $all   = $this->slots->findAllByClinicianSlot( $clinic_id, $clinician_id, $slot_date, $slot_time );
        $count = count($all);
        if ($count === 0) {
            return null;
        }
        if ($count > 1) {
            // Fail closed — do NOT use LIMIT 1
            throw BookingException::of('CLINIC_SLOT_AMBIGUOUS', 'اسلات مبهم است — چند Location با همین تاریخ/ساعت وجود دارد؛ لطفاً slot_id را مشخص کنید', 409, [
                'matches' => $count,
                'clinic_id'    => $clinic_id,
                'clinician_id' => $clinician_id,
                'slot_date'    => $slot_date,
                'slot_time'    => $slot_time,
            ]);
        }

        return $all[0];
    }

    /**
     * Canonical HH:MM:SS comparison key. Persisted slots are TIME values
     * ("09:00:00"), while browser/REST callers legitimately send "09:00"; both
     * forms must denote the same slot and must never be compared as raw
     * strings.
     */
    private function normalize_slot_time( string $time ): string {
        $time = trim( $time );
        if ( preg_match( '/^([01]?[0-9]|2[0-3]):([0-5][0-9])(?::([0-5][0-9]))?$/', $time, $matches ) !== 1 ) {
            return $time;
        }

        return sprintf(
            '%02d:%02d:%02d',
            (int) $matches[1],
            (int) $matches[2],
            isset( $matches[3] ) ? (int) $matches[3] : 0
        );
    }

    private function assert_window( string $slot_date, string $slot_time, int $min_lead_hours, Settings $settings ): void {
        // LEGACY path kept for backward compat where Location not yet resolved.
        // `booking.max_future_days` از Clinicِ معتبرِ همین عملیات می‌آید.
        $max_future_days = (int) $settings->get( 'booking.max_future_days', 60 );
        $err             = BookingWindow::checkRequest(
            $slot_date,
            $slot_time,
            $this->now(),
            $min_lead_hours,
            $max_future_days
        );
        if ( $err === BookingWindow::CODE_INVALID ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'تاریخ/ساعت نوبت نامعتبر است' );
        }
        if ( $err !== null ) {
            throw BookingException::of( 'CLINIC_POLICY_VIOLATION', 'بازه انتخابی خارج از Window رزرو است (حداقل ' . $min_lead_hours . ' ساعت؛ حداکثر ' . $max_future_days . ' روز)', 409 );
        }
    }

    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy camelCase name; call sites and a test docblock use it.
    private function assertWindowWithTimezone( string $slot_date, string $slot_time, \DateTimeZone $location_tz, int $min_lead_hours, Settings $settings ): void {
        $max_future_days = (int) $settings->get( 'booking.max_future_days', 60 );
        $err             = BookingWindow::checkRequestWithTimezone(
            $slot_date,
            $slot_time,
            $location_tz,
            $this->now(),
            $min_lead_hours,
            $max_future_days
        );
        if ( $err === BookingWindow::CODE_INVALID ) {
            throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'تاریخ/ساعت نوبت نامعتبر است' );
        }
        if ( $err !== null ) {
            throw BookingException::of( 'CLINIC_POLICY_VIOLATION', 'بازه انتخابی خارج از Window رزرو است (حداقل ' . $min_lead_hours . ' ساعت؛ حداکثر ' . $max_future_days . ' روز)', 409 );
        }
    }

    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy camelCase name; existing call sites use it.
    private function assertLicense( string $operation ): void {
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy property name on this service.
        $decision = $this->licenseGate->assert( $operation );
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style property on the LicenseDecision contract.
        if ( ! $decision->allowed ) {
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- legacy PSR-style property on the LicenseDecision contract.
            $this->op->warning( 'license.blocked', [ 'operation' => $operation, 'reason' => $decision->reason ] );
            throw BookingException::of( 'CLINIC_LICENSE_BLOCKED', 'مجوز سامانه اجازه ثبت نوبت جدید را نمی‌دهد؛ خدمات مجاز برای بیماران موجود ادامه دارد', 503 );
        }
    }

    /**
     * وجود پزشک + کلینیکِ او — منبع domain برای scope جریان‌های booking
     * (C6: clinic از relation مشتق می‌شود، نه literal).
     */
    /**
     * Post-onboarding Clinic lifecycle policy - operation-specific, NOT a blanket
     * suspended-Clinic rejection.
     *
     * A suspended Clinic must not accept genuinely NEW demand: holds, new
     * appointments (public and staff-created), confirmations that convert a hold
     * into an appointment, reschedules that create a new appointment, and new
     * patient self-enrollment. Everything continuity-related stays available:
     * existing clinical records, medical files, treatment completion, existing
     * appointments (cancel/no-show/read), finance settlement and refunds, reports,
     * export, backup and recovery.
     *
     * Race safety: this method is an unlocked early refusal. Every transaction
     * that creates new demand then calls lock_booking_tenant_prefix() to lock
     * Organization -> Clinic, followed by active Location and Slot/capacity rows.
     *
     * Missing/legacy rows (no status value) never become a blanket denial here; an
     * invalid Clinic id is handled by the caller's own fail-closed scope check.
     */
    /**
     * Clinic lifecycle read for the PUBLIC advertisement boundary.
     *
     * Non-locking: availability/quote only decide what is advertised. Every path
     * that actually creates demand (hold/confirm/reschedule/staff booking) is
     * re-checked under the Organization -> Clinic prefix by
     * lock_booking_tenant_prefix(), so an advertisement read that races with a
     * lifecycle transition cannot produce an appointment.
     */
    private function clinic_is_suspended( int $clinic_id ): bool {

        if ( $clinic_id <= 0 ) {
            return false;
        }

        $status = $this->db->fetchValue(
            'SELECT status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $clinic_id ]
        );

        return $status !== null && (string) $status === 'suspended';
    }

    private function clinic_organization_is_active( int $clinic_id ): bool {
        if ( $clinic_id <= 0 ) {
            return false;
        }

        $status = $this->db->fetchValue(
            'SELECT o.status FROM ' . $this->db->table( 'cpms_clinics' ) . ' c JOIN ' . $this->db->table( 'cpms_organizations' ) . ' o ON o.id = c.organization_id WHERE c.id = %d LIMIT 1',
            [ $clinic_id ]
        );
        $this->assert_read_succeeded( 'organization_active', [ 'clinic_id' => $clinic_id ] );

        return $status !== null && (string) $status === 'active';
    }

    /**
     * Lock the tenant lifecycle prefix before any Location, Slot, or capacity
     * row is touched by a new-demand transaction. Location lifecycle writers use
     * this same Organization -> Clinic prefix.
     */
    private function lock_booking_tenant_prefix( int $clinic_id ): void {

        if ( $clinic_id <= 0 ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'کلینیک یافت نشد', 404 );
        }

        // This is a non-locking identity lookup only. Acquire the actual lifecycle
        // locks separately and in the canonical Organization -> Clinic order.
        $organization_id = (int) $this->db->fetchValue(
            'SELECT organization_id FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $clinic_id ]
        );
        if ( $organization_id <= 0 ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'کلینیک یافت نشد', 404 );
        }

        $organization = $this->db->fetchRowForUpdate(
            'SELECT id, status FROM ' . $this->db->table( 'cpms_organizations' ) . ' WHERE id = %d LIMIT 1',
            [ $organization_id ]
        );
        $this->assert_read_succeeded(
            'organization',
            [ 'organization_id' => $organization_id, 'clinic_id' => $clinic_id ]
        );
        if (
            $organization === null
            || (int) ( $organization['id'] ?? 0 ) !== $organization_id
            || (string) ( $organization['status'] ?? '' ) !== 'active'
        ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'کلینیک یافت نشد', 404 );
        }

        $clinic = $this->db->fetchRowForUpdate(
            'SELECT id, organization_id, status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $clinic_id ]
        );
        $this->assert_read_succeeded(
            'clinic',
            [ 'organization_id' => $organization_id, 'clinic_id' => $clinic_id ]
        );
        if ( $clinic === null || (int) ( $clinic['organization_id'] ?? 0 ) !== $organization_id ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'کلینیک یافت نشد', 404 );
        }
        if ( (string) ( $clinic['status'] ?? '' ) === 'suspended' ) {
            throw BookingException::of( 'CLINIC_SUSPENDED', 'این مرکز موقتاً غیرفعال است و نوبت جدید پذیرفته نمی‌شود؛ برای نوبت‌های موجود با پذیرش تماس بگیرید', 409 );
        }
    }

    private function assert_clinic_accepting_new_demand( int $clinic_id ): void {

        if ( $clinic_id <= 0 ) {
            return;
        }

        $status = $this->db->fetchValue(
            'SELECT status FROM ' . $this->db->table( 'cpms_clinics' ) . ' WHERE id = %d LIMIT 1',
            [ $clinic_id ]
        );

        if ( $status !== null && (string) $status === 'suspended' ) {
            throw BookingException::of( 'CLINIC_SUSPENDED', 'این مرکز موقتاً غیرفعال است و نوبت جدید پذیرفته نمی‌شود؛ برای نوبت‌های موجود با پذیرش تماس بگیرید', 409 );
        }
    }

    /**
     * Phase 8 Slice 4 — authoritative Clinic for a PUBLIC booking request.
     *
     * A clinician can legitimately practice in a Clinic other than their home
     * Clinic (`cpms_clinicians.clinic_id`) when they hold an ACTIVE durable
     * membership there — the participation rule `clinician_participates_in()`
     * (same rule ScheduleService/BookingService staff paths already enforce).
     *
     * Contract:
     *  - selector omitted / non-positive ⇒ EXACT legacy behaviour: the home
     *    Clinic of the (active) clinician. Every existing caller is unchanged.
     *  - selector equals the home Clinic ⇒ accepted.
     *  - selector is another Clinic ⇒ accepted ONLY with proven active
     *    participation; the selector is never trusted on its own.
     *  - otherwise ⇒ the SAME non-enumerating 404 envelope as an unknown
     *    clinician, so a forged Clinic id cannot be distinguished from a
     *    clinician that does not exist.
     *
     * The returned Clinic is only ever *validated*, never inferred from client
     * data: every downstream lookup (slot, Location, settings, hold) is scoped
     * by this value, and the persisted slot must belong to it.
     */
    /**
     * Phase 8 Slice 4 — Clinic of a PERSISTED slot for this clinician.
     *
     * Used by the slot-identity booking paths (A4 quote, B1 hold). The slot row
     * is the authority: a clinician may legitimately work in a Clinic other than
     * their home Clinic only when an ACTIVE durable participation exists there.
     * Every refusal is the same non-enumerating 404 envelope as a missing slot,
     * except the pre-existing "slot belongs to another clinician" 422 which is
     * kept byte-identical (its message and code are pinned by earlier phases).
     *
     * @param int $home_clinic_id Already-resolved home Clinic of an ACTIVE clinician.
     */
    private function clinic_for_persisted_slot( int $home_clinic_id, int $clinician_id, int $slot_id, ?callable $clinic_visible = null ): int {
        $slot = $this->db->fetchRow(
            'SELECT id, clinic_id, clinician_id FROM ' . $this->db->table( 'cpms_schedule_slots' ) . ' WHERE id = %d LIMIT 1',
            [ $slot_id ]
        );
        $this->assert_read_succeeded(
            'persisted_slot',
            [ 'slot_id' => $slot_id, 'clinician_id' => $clinician_id ]
        );
        if ( $slot === null ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات با شناسه داده‌شده یافت نشد', 404 );
        }

        $slot_clinic_id = (int) $slot['clinic_id'];
        if ( null !== $clinic_visible && ! $clinic_visible( $slot_clinic_id ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات با شناسه داده‌شده یافت نشد', 404 );
        }

        // Same-Clinic path: byte-for-byte the established behaviour. The
        // caller's existing resolve_slot_for_booking() keeps ownership of the
        // "slot belongs to another clinician" 422 envelope there, so this method
        // never changes a pinned same-Clinic outcome.
        if ( $slot_clinic_id === $home_clinic_id ) {
            return $home_clinic_id;
        }

        // Cross-Clinic path: the pinned contract for a slot persisted in another
        // Clinic is the non-enumerating 404 (Phase 8 Slice 1 T17), regardless of
        // whose slot it is. A legitimate switch is therefore gated behind BOTH
        // the clinician identity AND an ACTIVE durable participation.
        if ( $slot_clinic_id <= 0
            || (int) $slot['clinician_id'] !== $clinician_id
            || ! $this->memberships->clinician_participates_in( $clinician_id, $slot_clinic_id ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'اسلات با شناسه داده‌شده یافت نشد', 404 );
        }

        return $slot_clinic_id;
    }

    private function resolve_booking_clinic( int $clinician_id, ?int $requested_clinic_id ): int {
        $home_clinic_id = $this->requireClinician( $clinician_id );

        if ( null === $requested_clinic_id || $requested_clinic_id <= 0 || $requested_clinic_id === $home_clinic_id ) {
            return $home_clinic_id;
        }

        if ( ! $this->memberships->clinician_participates_in( $clinician_id, $requested_clinic_id ) ) {
            throw BookingException::of( 'CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404 );
        }

        return $requested_clinic_id;
    }

    private function requireClinician(int $clinicianId): int
    {
        $row = $this->db->fetchRow(
            'SELECT id, clinic_id FROM ' . $this->db->table('cpms_clinicians') . ' WHERE id = %d AND is_active = 1 LIMIT 1',
            [$clinicianId]
        );
        if ($row === null) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404);
        }

        return (int) $row['clinic_id'];
    }

    /**
     * Phase 4 Slice 2 — Trusted Clinic برای مسیرهای کارکنی (createByStaff /
     * listForClinician).
     *
     * ترتیب الزامی: Scope صریحِ درخواست (RestClinicContext/TrustedClinicEstablisher)
     * ← اگر نباشد System-single تک‌کلینیکی (برای BC BookingFlowTest تک-Clinic)
     * ← در غیر این صورت fail-closed CLINIC_SCOPE_REQUIRED. هرگز از
     * clinicians.clinic_id به‌عنوان اعتماد استفاده نمی‌شود و هیچ fallback به
     * Clinic خانه یا Clinic صفر/اولین وجود ندارد.
     */
    private function trustedClinicIdForStaff(): int
    {
        $scope = ScopeContext::tryGet();
        if ($scope !== null) {
            return (int) $scope->clinicId;
        }
        try {
            return App::scope()->clinicId;
        } catch (ScopeRequiredException $e) {
            throw BookingException::of('CLINIC_SCOPE_REQUIRED', 'عملیات بدون زمینهٔ کلینیک معتبر مجاز نیست', 400);
        }
    }

    /**
     * Phase 3 Slice 6B — مالکیت پایدار پزشک در برابر Clinic معتبرِ صریحِ جاری.
     *
     * Clinic معتبر فقط از Scope صریحِ درخواست (مرز REST کارکنی —
     * RestClinicEstablisher) می‌آید، نه از payload؛ Clinicِ ردیفِ پزشک فقط
     * «شاهد مالکیت برای مقایسه» است. بدون Scope صریح (فراخوان داخلی/wp-admin
     * legacy) رفتار موجود حفظ می‌شود — همان قرارداد C7-S2 در ScheduleService.
     * عدم تطابق ⇒ همان پاکتِ «پزشک یافت نشد» (عدم شمارش/افشای وجود).
     */
    private function assertClinicianWithinExplicitScope(int $clinicId): void
    {
        $scope = ScopeContext::tryGet();
        if ($scope !== null && (int) $scope->clinicId !== $clinicId) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'پزشک یافت نشد', 404);
        }
    }

    /**
     * Phase 3 Slice 6B — مالکیت پایدار نوبت در برابر Clinic معتبرِ صریحِ جاری
     * (شاخه کارکنی D11). عدم تطابق ⇒ «نوبت یافت نشد» با 404 parity —
     * پیش از هر تغییر وضعیت/آزادسازی اسلات.
     *
     * @param array<string, mixed> $appt
     */
    private function assertAppointmentWithinExplicitScope(array $appt): void
    {
        $scope = ScopeContext::tryGet();
        if ($scope !== null && (int) ($appt['clinic_id'] ?? 0) !== (int) $scope->clinicId) {
            throw BookingException::of('CLINIC_NOT_FOUND', 'نوبت یافت نشد', 404);
        }
    }

    /**
     * I-3 (Phase 7 Slice 2) — ویزیتِ واقعاً فعالِ متصل به نوبت.
     *
     * ملاک، رابطهٔ پایدارِ persist‌شده است (`visits.appointment_id` — نه
     * شناسهٔ درخواست) و رکورد باید هم `active = 1` باشد و هم در وضعیت زندهٔ
     * ماشین ویزیت (VisitMachine::ACTIVE_STATUSES). اشاره‌گر `active_visit_id`
     * کهنه (ویزیتِ پایان‌یافته از مسیر V9) شاهدِ فعال بودن نیست، پس عملیات
     * نوبت را مسدود نمی‌کند.
     *
     * @return array<string, mixed>|null
     */
    private function activeVisitForAppointment(int $appointmentId): ?array
    {
        $statuses = VisitMachine::ACTIVE_STATUSES;
        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_visits') .
            ' WHERE appointment_id = %d AND active = 1 AND status IN (' . $placeholders . ') ' .
            'ORDER BY id DESC LIMIT 1',
            array_merge([$appointmentId], $statuses)
        );
    }

    /**
     * I-3 — T5/T6/T7 روی نوبتِ دارای ویزیت فعال ممنوع است (۴۰۹).
     *
     * باید روی نوبتِ قفل‌شده و پیش از هر Mutation (وضعیت نوبت، Slot، ساخت
     * نوبت جانشین) صدا زده شود.
     */
    private function assertNoActiveVisit(int $appointmentId): void
    {
        if ($this->activeVisitForAppointment($appointmentId) === null) {
            return;
        }

        throw BookingException::of(
            'HAS_ACTIVE_VISIT',
            'این نوبت ویزیت فعال دارد — تا پایان ویزیت امکان لغو یا جابه‌جایی نیست',
            409
        );
    }

    /**
     * Mobile بیمار برای Hold درونِ همان Clinicِ معتبر: (1) پیوند فعالِ همان Clinic
     * با تطابق clinic_id دوطرفه → (2) null. (Fallback «ایمیل هویتِ قطعیِ OTP (F2)»
     * در دور ۳ حذف شد — تصمیم مالک A، ۲۰۲۶-۱۱-۰۹.)
     */
    private function mobile_for_user_in_clinic( int $wp_user_id, int $clinic_id ): ?string {
        $proved_ids = $this->patient_access()->proved_patient_ids( $wp_user_id, $clinic_id );
        if ( [] === $proved_ids ) {
            return null;
        }
        $proved_map = array_flip( $proved_ids );

        $rows = $this->db->fetchAll(
            'SELECT p.id, p.mobile FROM ' . $this->db->table( 'cpms_patient_user_links' ) . ' l'
            . ' INNER JOIN ' . $this->db->table( 'cpms_patients' ) . ' p'
            . ' ON p.id = l.patient_id AND p.clinic_id = l.clinic_id'
            . ' WHERE l.wp_user_id = %d AND l.clinic_id = %d AND p.status = %s'
            . ' ORDER BY l.is_primary DESC, l.id ASC',
            [ $wp_user_id, $clinic_id, 'active' ]
        );
        foreach ( $rows as $row ) {
            if ( isset( $proved_map[ (int) ( $row['id'] ?? 0 ) ] ) ) {
                return (string) $row['mobile'];
            }
        }

        // owner decision A (2026-11-09) + review round 3 (2026-11-10):
        // the historical bridge-email fallback ({mobile}@otp.cpms.local) is
        // REMOVED. It was the last path deriving a booking-relevant identity
        // (a mobile) from a mobile-derived artifact, which let a pre-OD-A
        // stamped OTP session with no Patient link in the booking Clinic book
        // as a "new patient" with mobile-derived identity — a shared mobile
        // is never an ownership/access basis. Callers with no linked active
        // Patient in the Clinic fail closed below (null -> CLINIC_VALIDATION_FAILED)
        // before any capacity or Patient/Appointment write. Callers holding a
        // link reach the primary branch above (unchanged).
        return null;
    }

    private function session_scope(): PatientSessionScope {
        return $this->session_scope ?? App::patient_session_scope();
    }

    private function patient_access(): PatientAccess {
        return $this->patient_access ?? App::patient_access();
    }

    private function assert_patient_profile_complete_for_booking( ?int $patient_id ): void {
        if ( null === $patient_id || $patient_id <= 0 ) {
            throw BookingException::profile_incomplete( 'CLINIC_VALIDATION_FAILED', 'پروفایل شما ناقص است — ابتدا اطلاعات پروفایل خود را تکمیل کنید', 400 );
        }
        $row = $this->db->fetchRowForUpdate(
            'SELECT id, first_name, last_name, mobile, national_id, birth_date FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d LIMIT 1',
            [ $patient_id ]
        );
        if ( '' !== (string) $this->db->wpdb()->last_error ) {
            throw BookingException::of( self::LOCK_BUSY_CODE, self::LOCK_BUSY_TEXT, self::LOCK_BUSY_HTTP );
        }
        $this->assert_patient_profile_complete_row( $row );
    }

    /**
     * @param array<string, mixed>|null $patient
     */
    private function assert_patient_profile_complete_row( ?array $patient ): void {
        if ( null === $patient ) {
            throw BookingException::profile_incomplete( 'CLINIC_VALIDATION_FAILED', 'پروفایل شما ناقص است — ابتدا اطلاعات پروفایل خود را تکمیل کنید', 400 );
        }
        $first_name  = trim( (string) ( $patient['first_name'] ?? '' ) );
        $last_name   = trim( (string) ( $patient['last_name'] ?? '' ) );
        $mobile      = trim( (string) ( $patient['mobile'] ?? '' ) );
        $national_id = trim( (string) ( $patient['national_id'] ?? '' ) );
        $birth_date  = trim( (string) ( $patient['birth_date'] ?? '' ) );
        $valid_birth = 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $birth_date, $birth_parts )
            && '0000-00-00' !== $birth_date
            && checkdate( (int) $birth_parts[2], (int) $birth_parts[3], (int) $birth_parts[1] );
        if (
            '' === $first_name
            || '' === $last_name
            || '' === $mobile
            || '' === $national_id
            || ! NationalIdValidator::isValid( $national_id )
            || ! $valid_birth
        ) {
            throw BookingException::profile_incomplete( 'CLINIC_VALIDATION_FAILED', 'پروفایل شما ناقص است — ابتدا اطلاعات پروفایل خود را تکمیل کنید', 400 );
        }
    }

    /**
     * Enforces the per-account active future appointment cap (§8, MAX = 2)
     * across all active proved bindings of the account inside the booking
     * transaction, locking the account row outermost (`FOR UPDATE`).
     */
    /**
     * D1 — قفل ردیف Patient در همین کلینیک (همان fetchRowForUpdate مسیرهای دیگر).
     */
    private function lock_patient_row_for_overlap( int $patient_id, int $clinic_id ): void {
        $this->db->fetchRowForUpdate(
            'SELECT id FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d AND clinic_id = %d LIMIT 1',
            [ $patient_id, $clinic_id ]
        );
        if ( '' !== (string) $this->db->wpdb()->last_error ) {
            throw BookingException::of( self::LOCK_BUSY_CODE, self::LOCK_BUSY_TEXT, self::LOCK_BUSY_HTTP );
        }
    }

    /**
     * D3 — خواندنِ همپوشانی وقتی واقعاً اجرا شد و درایور خطا داد، null نیست:
     * «بدون همپوشانی» فقط با اجرای موفق معنا دارد. همان قرارداد fail-closed
     * قفلِ ردیف Patient (خطای خواندن → LOCK_BUSY و rollback تراکنش).
     */
    private function assert_overlap_read_clean( int $queries_before ): void {
        $wpdb = $this->db->wpdb();
        if ( (int) $wpdb->num_queries === $queries_before ) {
            return; // Guard برگشت پیش از SQL: کوئری‌ای اجرا نشد، خطای قدیمی ربطی ندارد.
        }
        if ( '' !== (string) $wpdb->last_error ) {
            throw BookingException::of( self::LOCK_BUSY_CODE, self::LOCK_BUSY_TEXT, self::LOCK_BUSY_HTTP );
        }
    }

    /**
     * D1 — نیم‌بازهٔ [start, end) با duration_min همان Slot؛ چسبیده مجاز است.
     */
    private function assert_no_patient_overlap(
        int $patient_id,
        string $slot_date,
        string $slot_time,
        int $duration_min,
        ?int $exclude_appointment_id,
        string $message
    ): void {
        $queries_before = (int) $this->db->wpdb()->num_queries;

        $start = $this->overlap_seconds( $slot_time );
        $end   = $start + ( $duration_min * 60 );
        $dup   = $this->appointments->find_active_overlap_for_patients(
            [ $patient_id ],
            $slot_date,
            $start,
            $end,
            self::ACTIVE_STATUSES,
            $exclude_appointment_id
        );
        $this->assert_overlap_read_clean( $queries_before );
        if ( $dup !== null ) {
            throw BookingException::of( 'CLINIC_DUPLICATE_APPOINTMENT', $message, 409 );
        }
    }

    /**
     * D1-R2 — هم‌پوشانی برای همان شخص در کلینیک دیگر (بدون نام بردن از آن).
     */
    private function assert_no_account_overlap(
        int $wp_user_id,
        string $slot_date,
        string $slot_time,
        int $duration_min,
        int $booking_clinic_id,
        ?int $exclude_appointment_id = null
    ): void {
        if ( $wp_user_id <= 0 ) {
            return;
        }
        $logins = new PatientLoginRepository( $this->db );
        if ( ! $logins->table_exists() ) {
            return;
        }
        $bindings = $logins->find_active_bindings_for_user( $wp_user_id, null );
        if ( [] === $bindings ) {
            return;
        }
        $patient_ids = array_values(
            array_unique(
                array_filter(
                    array_map(
                        static fn ( array $binding ): int => (int) ( $binding['patient_id'] ?? 0 ),
                        $bindings
                    ),
                    static fn ( int $id ): bool => $id > 0
                )
            )
        );
        if ( [] === $patient_ids ) {
            return;
        }
        $queries_before = (int) $this->db->wpdb()->num_queries;

        $start = $this->overlap_seconds( $slot_time );
        $end   = $start + ( $duration_min * 60 );
        $dup   = $this->appointments->find_active_overlap_for_patients(
            $patient_ids,
            $slot_date,
            $start,
            $end,
            self::ACTIVE_STATUSES,
            $exclude_appointment_id,
            $booking_clinic_id
        );
        $this->assert_overlap_read_clean( $queries_before );
        if ( $dup !== null ) {
            throw BookingException::of(
                'CLINIC_DUPLICATE_APPOINTMENT',
                'در این بازهٔ زمانی نوبت دیگری برای شما ثبت شده است.',
                409
            );
        }
    }

    /**
     * D1 — ثانیه‌های یک TIME ('HH:MM:SS') برای مقایسهٔ نیم‌بازه‌ای.
     */
    private function overlap_seconds( string $slot_time ): int {
        $parts = explode( ':', $slot_time );
        $hour  = (int) ( $parts[0] ?? 0 );
        $min   = (int) ( $parts[1] ?? 0 );
        $sec   = (int) ( $parts[2] ?? 0 );

        return ( $hour * 3600 ) + ( $min * 60 ) + $sec;
    }

    /**
     * سقف نوبت فعالِ هم‌زمان برای هر حساب بیمار.
     *
     * `$clinic_id` مطبِ **معتبرِ همان عملیات** است (Scopeِ کارکنان یا ردیفِ
     * پایدارِ Hold)، نه شناسهٔ خامِ درخواست. سقف از تنظیمات همان مطب خوانده
     * می‌شود و در بازهٔ ۱..۲۰ نگه داشته می‌شود؛ مقدار پیش‌فرض ۲ است.
     */
    private function account_active_appointment_cap( ?int $clinic_id ): int {
        $cap = PatientLoginRepository::MAX_PENDING_APPOINTMENTS_PER_ACCOUNT;
        if ( null !== $clinic_id && $clinic_id > 0 ) {
            $cap = (int) $this->settingsFor( $clinic_id )->get( 'booking.max_active_appointments_per_account', $cap );
        }

        return max( 1, min( 20, $cap ) );
    }

    private function enforce_account_pending_appointment_cap(
        int $wp_user_id,
        ?int $exclude_appointment_id = null,
        ?bool $logins_table_exists = null,
        ?int $clinic_id = null
    ): void {
        if ( $wp_user_id <= 0 ) {
            return;
        }
        $logins = new PatientLoginRepository( $this->db );
        if ( ! ( $logins_table_exists ?? $logins->table_exists() ) ) {
            return;
        }

        $account = $logins->find_account_by_user_id( $wp_user_id, true );
        if ( null === $account ) {
            return;
        }
        if ( PatientLoginRepository::STATE_ACTIVE !== (string) ( $account['state'] ?? '' ) ) {
            throw BookingException::of( PatientAccess::PROOF_FAILED_CODE, PatientAccess::PROOF_FAILED_MESSAGE, 403 );
        }

        $all_bindings = $logins->find_active_bindings_for_user( $wp_user_id, null );
        if ( [] === $all_bindings ) {
            return;
        }

        $all_patient_ids = array_values(
            array_unique(
                array_filter(
                    array_map(
                        static fn ( array $b ): int => (int) ( $b['patient_id'] ?? 0 ),
                        $all_bindings
                    ),
                    static fn ( int $id ): bool => $id > 0
                )
            )
        );
        if ( [] === $all_patient_ids ) {
            return;
        }

        // §2.8 / §8 / §10: the cap counts the account's active bindings that this
        // session proves. An unproved binding on the same account is not counted
        // and is not revealed; a session that proves none of them keeps the
        // uniform refusal.
        $proved_ids        = $this->patient_access()->proved_patient_ids( $wp_user_id, null );
        $proved_in_account = array_values(
            array_intersect(
                $all_patient_ids,
                array_values(
                    array_filter(
                        array_map( 'intval', $proved_ids ),
                        static fn ( int $id ): bool => $id > 0
                    )
                )
            )
        );
        if ( [] === $proved_in_account ) {
            throw BookingException::of( PatientAccess::PROOF_FAILED_CODE, PatientAccess::PROOF_FAILED_MESSAGE, 403 );
        }

        $today_utc    = $this->now()->format( 'Y-m-d' );
        $active_count = $logins->count_active_future_appointments_for_patients(
            $proved_in_account,
            $today_utc,
            $exclude_appointment_id
        );
        $cap          = $this->account_active_appointment_cap( $clinic_id );
        if ( $active_count >= $cap ) {
            throw BookingException::of(
                'CLINIC_BOOKING_CAP_EXCEEDED',
                sprintf( 'حداکثر %s نوبت فعال هم‌زمان برای هر حساب مجاز است', PersianDigits::format_int( $cap ) ),
                422
            );
        }
    }

    private function assert_patient_session_matches_clinic( int $wp_user_id, int $expected_clinic_id ): void {
        try {
            $this->session_scope()->require_clinic_matching( $wp_user_id, $expected_clinic_id );
        } catch ( ScopeRequiredException $e ) {
            throw BookingException::of( $e->apiCode(), $e->getMessage(), $e->httpStatus(), $e->getData() );
        }
    }

    /**
     * Phase 8 Slice 3 — linked-active Patients for booking Clinic (LINKED-ONLY authority).
     *
     * @return list<array<string, mixed>>
     */
    private function linked_active_patients_for_clinic( int $wp_user_id, int $clinic_id ): array {
        $proved_ids = $this->patient_access()->proved_patient_ids( $wp_user_id, $clinic_id );
        if ( [] === $proved_ids ) {
            return [];
        }
        $proved_map = array_flip( $proved_ids );

        $rows = $this->db->fetchAll(
            'SELECT p.* FROM ' . $this->db->table( 'cpms_patient_user_links' ) . ' l JOIN ' . $this->db->table( 'cpms_patients' ) . ' p ON p.id = l.patient_id WHERE l.wp_user_id = %d AND l.clinic_id = %d AND p.status = %s AND p.clinic_id = %d ORDER BY l.is_primary DESC, l.id ASC',
            [ $wp_user_id, $clinic_id, 'active', $clinic_id ]
        );

        return array_values(
            array_filter(
                $rows,
                static fn ( array $row ): bool => isset( $proved_map[ (int) ( $row['id'] ?? 0 ) ] )
            )
        );
    }

    /**
     * Plain `SELECT` for the latest `status = 'active'` hold row of the resolved
     * `(holder_wp_user_id, clinic_id, slot_id, patient_id)` subject, without
     * capturing a pre-query clock; the caller takes a fresh UTC instant AFTER
     * this read returns and passes both to `filter_unexpired_hold_candidate_at()`.
     *
     * @return array<string, mixed>|null
     */
    private function fetch_active_hold_candidate(
        int $wp_user_id,
        int $trusted_clinic_id,
        int $slot_id,
        ?int $patient_id_to_persist
    ): ?array {
        if ( null !== $patient_id_to_persist && $patient_id_to_persist > 0 ) {
            return $this->db->fetchRow(
                'SELECT * FROM ' . $this->db->table( 'cpms_slot_holds' )
                . ' WHERE holder_wp_user_id = %d AND clinic_id = %d AND slot_id = %d AND status = %s AND patient_id = %d ORDER BY expires_at DESC, id DESC LIMIT 1',
                [ $wp_user_id, $trusted_clinic_id, $slot_id, 'active', $patient_id_to_persist ]
            );
        }

        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table( 'cpms_slot_holds' )
            . ' WHERE holder_wp_user_id = %d AND clinic_id = %d AND slot_id = %d AND status = %s AND patient_id IS NULL ORDER BY expires_at DESC, id DESC LIMIT 1',
            [ $wp_user_id, $trusted_clinic_id, $slot_id, 'active' ]
        );
    }

    /**
     * Returns `$candidate` only when its `expires_at` is a strictly valid UTC
     * SQL `DATETIME` strictly greater than `$decision_now_utc`; fails closed
     * (`null`) on missing, empty, unparseable, invalid, or `<= $decision_now_utc`.
     *
     * @param array<string, mixed>|null $candidate
     * @return array<string, mixed>|null
     */
    private function filter_unexpired_hold_candidate_at(
        ?array $candidate,
        \DateTimeImmutable $decision_now_utc
    ): ?array {
        if ( null === $candidate ) {
            return null;
        }
        $parsed_expires_at = $this->parse_hold_expires_at_utc( $candidate['expires_at'] ?? null );
        if ( null === $parsed_expires_at || $parsed_expires_at <= $decision_now_utc ) {
            return null;
        }

        return $candidate;
    }

    /**
     * Strict fail-closed parser for `cpms_slot_holds.expires_at` (`YYYY-MM-DD HH:MM:SS[.u]` UTC).
     * Rejects non-strings, empty strings, relative expressions, out-of-range dates, and garbage.
     */
    private function parse_hold_expires_at_utc( mixed $raw_expires_at ): ?\DateTimeImmutable {
        if ( ! is_string( $raw_expires_at ) || '' === $raw_expires_at ) {
            return null;
        }
        if ( 1 !== preg_match( '/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?\z/', $raw_expires_at, $parts ) ) {
            return null;
        }
        $year   = (int) $parts[1];
        $month  = (int) $parts[2];
        $day    = (int) $parts[3];
        $hour   = (int) $parts[4];
        $minute = (int) $parts[5];
        $second = (int) $parts[6];
        if ( $year < 1 || ! checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
            return null;
        }
        $micros = str_pad( $parts[7] ?? '0', 6, '0', STR_PAD_RIGHT );
        $parsed = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s.u',
            sprintf( '%04d-%02d-%02d %02d:%02d:%02d.%s', $year, $month, $day, $hour, $minute, $second, $micros ),
            new \DateTimeZone( 'UTC' )
        );

        return false === $parsed ? null : $parsed;
    }

    // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase -- legacy property name.
    private ?bool $holdsPatientIdColCache = null;

    private function holdsHasPatientIdColumn(): bool
    {
        if ($this->holdsPatientIdColCache !== null) {
            return $this->holdsPatientIdColCache;
        }
        // Use information_schema to check the real table, bypassing WP temp-table shadowing (SHOW COLUMNS hits temp if present).
        $table = $this->db->table('cpms_slot_holds');
        $row = $this->db->fetchRow(
            'SELECT 1 AS ok FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s LIMIT 1',
            [$table, 'patient_id']
        );
        $this->holdsPatientIdColCache = $row !== null;

        return $this->holdsPatientIdColCache;
    }

    /**
     * Phase 8 Slice 3 — B1 patient resolution: 0/1/N with LINKED-ONLY authority.
     *
     * Round 14 (F3): when migration 2026_09_20_0022 has not been applied the
     * Hold cannot durably persist its booking subject. Every caller that
     * reaches this resolver — linked or not, requested patient_id or not —
     * receives the neutral, existing CLINIC_SERVICE_UNAVAILABLE (503, the
     * same public envelope contract as RuntimeSchemaGate) BEFORE any
     * capacity claim or Patient/link write, so no NULL-shape Hold can ever
     * be persisted on such an install. The selection decision is never
     * made from a column that does not exist.
     *
     * @return int|null patient_id to persist (null = NEW path) or throws
     */
    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy camelCase name; existing call sites use it.
    private function resolveBookingPatientForHold( int $wp_user_id, int $trusted_clinic_id, ?int $requested_patient_id ): ?int {
        if ( ! $this->holdsHasPatientIdColumn() ) {
            throw BookingException::of( 'CLINIC_SERVICE_UNAVAILABLE', 'سرویس موقتاً در دسترس نیست.', 503 );
        }
        $linked = $this->linked_active_patients_for_clinic( $wp_user_id, $trusted_clinic_id );
        $cnt    = count( $linked );
        if ( $requested_patient_id !== null ) {
            $requested_patient_id = (int) $requested_patient_id;

            $p = $this->assert_requested_patient_owned_by_caller( $wp_user_id, $trusted_clinic_id, $requested_patient_id ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established method parameters.
            // Only the linked owner reaches this status answer, so it reveals nothing new.
            if ( (string) ( $p['status'] ?? '' ) !== 'active' ) {
                throw BookingException::of( 'CLINIC_VALIDATION_FAILED', 'پروفایل بیمار غیرفعال است', 400 );
            }

            return $requested_patient_id;
        }
        if ( 0 === $cnt ) {
            return null;
        }
        if ($cnt === 1) {
            return (int) $linked[0]['id'];
        }
        throw BookingException::of('CLINIC_PATIENT_SELECTION_REQUIRED', 'انتخاب بیمار برای رزرو الزامی است', 422);
    }

    /**
     * Requested patient must be the caller's own linked patient in the trusted
     * Clinic. Missing, other-Clinic and not-linked selections all get the same
     * generic answer, so a probe cannot tell them apart.
     *
     * @return array<string, mixed> The patient row, used by the status check after it.
     */
    private function assert_requested_patient_owned_by_caller( int $wp_user_id, int $clinic_id, int $patient_id ): array {
        if ( $patient_id <= 0 ) {
            throw $this->invalid_patient_selection();
        }
        $patient = $this->patients->find( $patient_id );
        if ( null === $patient || (int) ( $patient['clinic_id'] ?? 0 ) !== $clinic_id ) {
            throw $this->invalid_patient_selection();
        }
        $link       = $this->db->fetchRow(
            'SELECT 1 AS ok FROM ' . $this->db->table( 'cpms_patient_user_links' )
            . ' WHERE wp_user_id = %d AND clinic_id = %d AND patient_id = %d LIMIT 1',
            [ $wp_user_id, $clinic_id, $patient_id ]
        );
        $proved_ids = $this->patient_access()->proved_patient_ids( $wp_user_id, $clinic_id );
        if ( null === $link || ! in_array( $patient_id, $proved_ids, true ) ) {
            throw $this->invalid_patient_selection();
        }

        return $patient;
    }

    private function invalid_patient_selection(): BookingException {
        return BookingException::of( 'CLINIC_VALIDATION_FAILED', 'بیمارِ انتخابی معتبر نیست', 422 );
    }

    /**
     * Phase 8 Slice 2 (retained at the Unit boundary). confirm() no longer
     * creates a Patient nor calls this validator — round 14 F1 makes confirm
     * fail closed for zero-link Historical-NULL holds before any patient
     * resolution-dependent validation.
     *
     * Retained so the Unit contract (Unit\BookingNewPatientBoundaryTest)
     * keeps pinning the exact name-cleaning rules.
     *
     * @return array{first_name: string, last_name: string}
     *
     * @throws BookingException
     */
    private function requireNewPatientNames(?string $firstName, ?string $lastName): array
    {
        return [
            'first_name' => $this->cleanBookingName($firstName),
            'last_name' => $this->cleanBookingName($lastName),
        ];
    }

    /**
     * پاک‌سازی/اعتبارسنجی یک نام برای بیمارِ جدید (الگوی PatientService::cleanName).
     *
     * @throws BookingException
     */
    private function cleanBookingName(?string $value): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F]/u', '', (string) $value));
        if ($clean === '' || mb_strlen($clean) > 120) {
            throw BookingException::of(
                'CLINIC_VALIDATION_FAILED',
                'برای ثبت بیمار جدید، نام و نام خانوادگی الزامی است',
                400
            );
        }
        // قاعدهٔ PatientService: کنترل‌کنترلِ دوجهتی رد می‌شود — هرگز حذفی سکوت‌کنان.
        if ( VisibleText::has_bidi_control( $clean ) ) {
            throw BookingException::of(
                'CLINIC_VALIDATION_FAILED',
                'نام حاوی نویسه‌های کنترلِ جهت نوشتار است',
                400
            );
        }
        // همان قاعدهٔ واحدِ PatientService: نامِ فقط-نامرئی (نیم‌فاصلهٔ تنها
        // و مانندِ آن) رد می‌شود؛ نیم‌فاصلهٔ داخلِ واژهٔ فارسی معتبر است.
        if ( ! VisibleText::has_visible_content( $clean ) ) {
            throw BookingException::of(
                'CLINIC_VALIDATION_FAILED',
                'نام نمی‌تواند فقط از نویسه‌های نامرئی یا فاصله تشکیل شده باشد',
                400
            );
        }

        return mb_substr( $clean, 0, 120 );
    }

    private function has_durable_patient_link( int $wp_user_id, int $patient_id, int $clinic_id ): bool {
        if ( $wp_user_id <= 0 || $patient_id <= 0 || $clinic_id <= 0 ) {
            return false;
        }

        $v = $this->db->fetchValue(
            'SELECT 1 FROM ' . $this->db->table( 'cpms_patient_user_links' ) . ' l'
            . ' INNER JOIN ' . $this->db->table( 'cpms_patients' ) . ' p'
            . ' ON p.id = l.patient_id AND p.clinic_id = l.clinic_id'
            . " WHERE l.wp_user_id = %d AND l.patient_id = %d AND l.clinic_id = %d AND p.status = 'active' LIMIT 1",
            [ $wp_user_id, $patient_id, $clinic_id ]
        );

        return null !== $v;
    }

    private function user_has_active_patient_in_clinic( int $wp_user_id, int $patient_id, int $clinic_id ): bool {
        if ( $wp_user_id <= 0 || $patient_id <= 0 || $clinic_id <= 0 ) {
            return false;
        }
        $proved_ids = $this->patient_access()->proved_patient_ids( $wp_user_id, $clinic_id );
        if ( ! in_array( $patient_id, $proved_ids, true ) ) {
            return false;
        }

        return $this->has_durable_patient_link( $wp_user_id, $patient_id, $clinic_id );
    }

    private function findActiveByUserSlot( int $wpUserId, int $slotId, int $clinicId ): ?array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- established private helper.
        $wp_user_id = (int) $wpUserId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing private method parameter is retained.

        $slot_id = (int) $slotId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing private method parameter is retained.

        $clinic_id = (int) $clinicId; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Existing private method parameter is retained.

        $row = $this->db->fetchRow(
            'SELECT a.* FROM ' . $this->db->table( 'cpms_appointments' ) . ' a'
            . ' INNER JOIN ' . $this->db->table( 'cpms_patient_user_links' ) . ' l'
            . ' ON l.patient_id = a.patient_id AND l.clinic_id = a.clinic_id'
            . ' INNER JOIN ' . $this->db->table( 'cpms_patients' ) . ' p'
            . ' ON p.id = l.patient_id AND p.clinic_id = l.clinic_id'
            . " WHERE a.clinic_id = %d AND l.clinic_id = %d AND a.slot_id = %d AND l.wp_user_id = %d AND p.status = 'active'"
            . " AND a.status IN ('pending','confirmed') ORDER BY a.id DESC LIMIT 1",
            [ $clinic_id, $clinic_id, $slot_id, $wp_user_id ]
        );
        if ( null === $row ) {
            return null;
        }
        $proved_ids = $this->patient_access()->proved_patient_ids( $wp_user_id, $clinic_id );
        if ( ! in_array( (int) ( $row['patient_id'] ?? 0 ), $proved_ids, true ) ) {
            return null;
        }

        return $row;
    }

    private function referenceCode( string $slot_date ): string { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- established private method.
        // The existing reference contract is global per calendar date.
        $base      = 'AP-' . str_replace( '-', '', $slot_date );
        $prefix    = $base . '-';
        $suffix_at = strlen( $prefix ) + 1;
        $max       = (int) $this->db->fetchValue(
            'SELECT COALESCE(MAX(CAST(SUBSTRING(reference_code, %d) AS UNSIGNED)), 0) FROM '
            . $this->db->table( 'cpms_appointments' )
            . ' WHERE reference_code LIKE %s'
            . ' AND SUBSTRING(reference_code, %d) REGEXP %s',
            [$suffix_at, $prefix . '%', $suffix_at, '^[0-9]+$']
        );
        // VARCHAR(24) leaves twelve digits after AP-YYYYMMDD-.
        if ( $max >= 999999999999 ) {
            throw BookingException::of( 'CLINIC_DUPLICATE_APPOINTMENT', 'شماره نوبت یکتا ایجاد نشد؛ دوباره تلاش کنید', 409 );
        }
        // The database unique index, not these probes, is the final arbiter.
        for ( $i = 1; $i <= 8 && $max + $i <= 999999999999; $i++ ) {
            $candidate = $prefix . str_pad( (string) ( $max + $i ), 2, '0', STR_PAD_LEFT );
            if ( (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM ' . $this->db->table( 'cpms_appointments' ) . ' WHERE reference_code = %s',
                [$candidate]
            ) === 0 ) {
                return $candidate;
            }
        }
        throw BookingException::of( 'CLINIC_DUPLICATE_APPOINTMENT', 'شماره نوبت یکتا ایجاد نشد؛ دوباره تلاش کنید', 409 );
    }

    /**
     * SMS رویداد نوبت (بعد از Commit) — متغیرهای استاندارد ADR-0025.
     * F8 (notifications.md §3): همراهِ SMS، اعلان Internal هم به Inbox بیمار
     * می‌رود (APPT.confirmed/changed/cancelled = SMS+Internal) — Dedupe N-5.
     *
     * @param array<string, mixed> $appt
     */
    private function send_appointment_sms( string $event, string $mobile, array $appt, bool $rethrow = false ): void {
        try {
            $doctor = $this->db->fetchRow(
                'SELECT full_name FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE id = %d LIMIT 1',
                [ (int) $appt['clinician_id'] ]
            );
            $clinic = (string) $this->db->fetchValue(
                'SELECT name FROM ' . $this->db->table('cpms_clinics') . ' WHERE id = %d LIMIT 1',
                [(int) $appt['clinic_id']]
            );
            $patient = $this->patients->find((int) $appt['patient_id']);
            $patient_name = $patient !== null
                ? trim((string) $patient['first_name'] . ' ' . (string) $patient['last_name'])
                : '';
            if ( $patient_name === '' ) {
                $patient_name = 'بیمار گرامی';
            }

            // عنوان «دکتر» فقط یک‌بار و بدون تغییر نامِ ذخیره‌شده.
            $doctor_name = DoctorDisplayName::with_title( (string) ( $doctor['full_name'] ?? '' ) );
            if ( '' === $doctor_name ) {
                $doctor_name = 'پزشک';
            }

            $vars = [
                'patient_name'     => $patient_name,
                'doctor_name'      => $doctor_name,
                'appointment_date' => Jalali::format_display_ymd( (string) $appt['slot_date'] ),
                'appointment_time' => PersianDigits::digits(
                    substr( (string) $appt['slot_time'], 0, 5 )
                ),
                'clinic_name'      => $clinic !== '' ? $clinic : 'مطب',
            ];

            try {
                $this->sms->sendEvent(
                    (int) $appt['clinic_id'],
                    $event,
                    $mobile,
                    $vars,
                    'appointment',
                    (int) $appt['id']
                );
            } catch ( \ClinicCore\Domain\Sms\SmsTemplateException $error ) {
                if ( 'CLINIC_SMS_SETTINGS_UNAVAILABLE' !== $error->apiCode() ) {
                    throw $error;
                }
                $this->op->warning( 'booking.sms_settings_unavailable', [] );
            }

            // Internal هم‌زمان (SMS+Internal — notifications.md §3)؛
            // شکست SMS/اعلان گردش‌کار را خراب نمی‌کند (try بیرونی).
            if ( $this->notifications !== null ) {
                $this->notifications->publishToPatient(
                    (int) $appt['clinic_id'],
                    (int) $appt['patient_id'],
                    $this->internalEventForSms($event),
                    $vars,
                    'apt:' . (int) $appt['id'] . ':' . $event . ':p' . (int) $appt['patient_id']
                );
            }
        } catch (Throwable $e) {
            // SMS هرگز نباید Booking را شکست بدهد — Job/Retry خودش مدیریت می‌کند
            $this->op->warning( 'booking.sms_failed', [ 'event' => $event, 'appointment_id' => (int) $appt['id'], 'error' => $e->getMessage() ] );
            if ( $rethrow ) {
                throw $e;
            }
        }
    }

    /**
     * نگاشت رویداد SMS → رویداد Internal (NotificationEvents).
     */
    private function internalEventForSms(string $smsEvent): string
    {
        return match ($smsEvent) {
            SmsEvents::APPT_CONFIRMED => NotificationEvents::APPT_CONFIRMED,
            SmsEvents::APPT_RESCHEDULED => NotificationEvents::APPT_CHANGED,
            SmsEvents::APPT_CANCELLED => NotificationEvents::APPT_CANCELLED,
            SmsEvents::APPT_REMINDER => NotificationEvents::APPT_REMINDER,
            SmsEvents::FOLLOW_UP => NotificationEvents::FOLLOWUP_REMINDER,
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function appointmentView(array $row): array
    {
        $date = (string) $row['slot_date'];

        $view = [
            'id'                => (int) $row['id'],
            // API Contract B2/B5: کلید پاسخ Confirm/Reschedule = appointment_id
            'appointment_id'    => (int) $row['id'],
            'reference_code'    => (string) $row['reference_code'],
            'date'              => $date,
            'time'              => substr( (string) $row['slot_time'], 0, 5 ),
            'jalali'            => Jalali::format_display_ymd( $date ),
            'jalali_time'       => substr( (string) $row['slot_time'], 0, 5 ),
            'status'            => (string) $row['status'],
            'duration_min'      => (int) ( $row['duration_min'] ?? 0 ),
            'reason'            => $row['reason'] ?? null,
            'is_walkin_express' => (bool) ( $row['is_walkin_express'] ?? 0 ),
        ];

        if ( array_key_exists( 'clinic_name', $row ) ) {
            // Bounded patient-facing display metadata. These labels are joined
            // only by list_for_patient_portal() and are never authority. Keeping
            // them conditional preserves the established B2/B5/staff projection.
            $view['clinic_name']      = trim( (string) ( $row['clinic_name'] ?? '' ) );
            $view['location_name']    = trim( (string) ( $row['location_name'] ?? '' ) );
            $view['location_address'] = trim( (string) ( $row['location_address'] ?? '' ) );
            $view['clinician_name']   = trim( (string) ( $row['clinician_name'] ?? '' ) );
            $view['patient_name']     = trim(
                (string) ( $row['patient_first_name'] ?? '' ) . ' ' . (string) ( $row['patient_last_name'] ?? '' )
            );
        }

        return $view;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function mapAppointmentViews(array $rows): array
    {
        return array_map(fn (array $r): array => $this->appointmentView($r), $rows);
    }

    /**
     * @param array<string, mixed> $slot
     * @return array<string, mixed>
     */
    private function slotView(int $slotId, array $slot): array
    {
        $date = (string) $slot['slot_date'];
        $doctor = $this->db->fetchRow(
            'SELECT id, full_name FROM ' . $this->db->table( 'cpms_clinicians' ) . ' WHERE id = %d LIMIT 1',
            [ (int) $slot['clinician_id'] ]
        );

        return [
            'slot_id'        => $slotId, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- existing private method parameter is kept.
            'clinician_id'   => (int) $slot['clinician_id'],
            'clinician_name' => (string) ( $doctor['full_name'] ?? '' ),
            'date'           => $date,
            'time'           => substr( (string) $slot['slot_time'], 0, 5 ),
            'jalali'         => Jalali::format_display_ymd( $date ),
            'jalali_time'    => substr( (string) $slot['slot_time'], 0, 5 ),
            'duration_min'   => (int) $slot['duration_min'],
            'capacity_left'  => max( 0, (int) $slot['capacity'] - (int) $slot['booked_count'] - (int) $slot['held_count'] ),
        ];
    }

    /**
     * @param array{is_replay: bool, response: array<string,mixed>|null, response_code: int|null} $check
     * @return array<string, mixed>
     */
    private function replayOrInFlight(array $check, int $wpUserId): array
    {
        if (($check['response_code'] ?? null) === 409 && ($check['response']['error'] ?? null) === 'CLINIC_DUPLICATE_IN_FLIGHT') {
            throw BookingException::of('CLINIC_DUPLICATE_IN_FLIGHT', 'درخواست شما در حال پردازش است — تکرار نکنید', 409);
        }
        $response = $check['response'] ?? [];

        return is_array($response) ? $response : [];
    }

    private function toBookingException(Throwable $e): BookingException
    {
        if ($e instanceof BookingException) {
            return $e;
        }
        if ( $e instanceof ScopeRequiredException ) {
            return BookingException::of( $e->apiCode(), $e->getMessage(), $e->httpStatus(), $e->getData() );
        }
        if ( $e instanceof InvalidTransitionException ) {
            return BookingException::of( 'CLINIC_INVALID_TRANSITION', 'این عمل برای وضعیت فعلی نوبت مجاز نیست', 409 );
        }
        $this->op->error( 'booking.unexpected_error', [ 'error' => $e->getMessage() ] );

        return BookingException::of('CLINIC_INTERNAL_ERROR', 'خطای داخلی — دوباره تلاش کنید', 500);
    }

    private function audit(
        string $action,
        ?int $wp_user_id,
        string $role,
        string $resource_type,
        ?int $resource_id,
        ?int $patient_id,
        ?array $before,
        ?array $after,
        array $meta = [],
        // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase parameter, established file style.
        ?int $clinicId = null
    ): void {
        // Explicit trusted Clinic attribution: booking flows include public
        // patient paths, so the Clinic comes from the durable slot/hold/appt
        // row — never ambient request scope. NULL stays NULL (no invented id).
        $this->audit->log(
            $action,
            [ 'wp_user_id' => $wp_user_id, 'role' => $role ],
            $resource_type,
            $resource_id,
            $patient_id,
            $before,
            $after,
            $meta,
            // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- PSR camelCase local, established file style.
            $clinicId,
            true
        );
    }

    /**
     * Narrow test seam: fix the decision instant used by confirm()'s expiry
     * branch and the locked re-read. Pass null to restore the wall clock.
     *
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    /**
     * CPMS-20261224-052 (box B4) — a booking by that patient with the same
     * doctor cancels the pending return reminder.
     *
     * Deliberately wrapped: a reminder is an optional courtesy, and a failure
     * to cancel one must not roll back a booking the patient has already been
     * told is confirmed. The failure is written to the operation log instead.
     */
    private function cancel_pending_recall( int $clinic_id, int $patient_id, int $clinician_id, int $appointment_id ): void {
        try {
            \ClinicCore\Bootstrap\App::recall_service()->cancel_for_booking( $clinic_id, $patient_id, $clinician_id, $appointment_id );
        } catch ( \Throwable $e ) {
            try {
                \ClinicCore\Bootstrap\App::op()->warning( 'recall.autocancel_failed', array( 'appointment_id' => $appointment_id, 'reason' => $e->getMessage() ) );
            } catch ( \Throwable $ignored ) {
                // The booking itself stands; the reminder stays visible as waiting.
                unset( $ignored );
            }
        }
    }

    public function set_decision_clock_for_tests( ?\Closure $clock ): void {
        $this->decision_clock = $clock;
    }

    private function now(): \DateTimeImmutable {
        if ( $this->decision_clock !== null ) {
            return ( $this->decision_clock )();
        }

        return new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
    }

    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- legacy camelCase name; call sites use it.
    private function toDateTime( string $utc ): \DateTimeImmutable {
        return new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) );
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
