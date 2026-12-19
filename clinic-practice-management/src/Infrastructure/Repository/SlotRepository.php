<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Repository;

use ClinicCore\Infrastructure\Db\CpmsDb;
use RuntimeException;

/**
 * Repository اسلات — ADR-0021 + تضمین Concurrency ADR-0004.
 *
 * عملیات اتمیک (ضد Double-Booking) با Conditional UPDATE — **بدون Gap**:
 * شرط در WHERE است، پس دو Request هم‌زمان هرگز ظرفیت را رد نمی‌کنند
 * (TP-03 / SlotClaimTest — DB-level guarantee).
 *
 * شمارنده‌ها تفریقی نگه داشته می‌شوند:
 *   hold   : held_count +1            (شرط: ظرفیت آزاد باقی)
 *   release: held_count -1            (شرط: > 0)
 *   claim  : held -1, booked +1       (شرط: held > 0)
 *   unbook : booked -1                (شرط: > 0)
 */
final class SlotRepository
{
    public function __construct(private readonly CpmsDb $db)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_schedule_slots') . ' WHERE id = %d LIMIT 1',
            [$id]
        );
    }

    /**
     * @return array<string, mixed>|null
     * @deprecated Use findAllByClinicianSlot for ambiguity-safe resolution.
     */
    public function findByClinicianSlot(int $clinicId, int $clinicianId, string $date, string $time): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_schedule_slots') .
            ' WHERE clinic_id = %d AND clinician_id = %d AND slot_date = %s AND slot_time = %s LIMIT 1',
            [$clinicId, $clinicianId, $date, $time]
        );
    }

    /**
     * Ambiguity-safe: returns ALL matching slots for tuple (clinic, clinician, date, time).
     * Used to detect multi-Location ambiguity and fail closed.
     *
     * @return list<array<string, mixed>>
     */
    public function findAllByClinicianSlot(int $clinicId, int $clinicianId, string $date, string $time): array
    {
        $rows = $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('cpms_schedule_slots') .
            ' WHERE clinic_id = %d AND clinician_id = %d AND slot_date = %s AND slot_time = %s ORDER BY id ASC',
            [$clinicId, $clinicianId, $date, $time]
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Exact identity resolution: load slot by id and validate Clinic ownership.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdAndClinic(int $slotId, int $clinicId): ?array
    {
        return $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table('cpms_schedule_slots') . ' WHERE id = %d AND clinic_id = %d LIMIT 1',
            [$slotId, $clinicId]
        );
    }

    /**
     * Row Lock (Claim حیاتی) — داخل Transaction Service (ADR-0004).
     *
     * @return array<string, mixed>|null
     */
    public function findForUpdate(int $id): ?array
    {
        return $this->db->fetchRowForUpdate(
            'SELECT * FROM ' . $this->db->table('cpms_schedule_slots') . ' WHERE id = %d LIMIT 1',
            [$id]
        );
    }

    /**
     * تقویم آزاد (A1): روزهای باز + ظرفیت باقی — فقط اسلات‌های آتی.
     * اکنون شامل id و location_id برای تفکیک چند-Location است.
     *
     * تذکر (Phase 6 Slice 2): فیلتر «گذشته» در این متد نسبت به قاب UTC است و
     * برای slot_date/slot_time محلیِ Location فقط در دسترس‌پذیر بودنِ پارامترهای
     * صریح caller معتبر است. مسیر محصولی availability از
     * {@see availabilityCandidates()} + فیلتر محلیِ سرویس استفاده می‌کند؛ این
     * متد را برای مسیرهای مبتنی بر تقویم محلیِ Location دوباره فراخوانی نکنید.
     *
     * @return list<array<string, mixed>>
     */
    public function availability(
        int $clinicId,
        int $clinicianId,
        string $fromDate,
        string $toDate,
        string $todayUtc,
        string $nowTimeUtc
    ): array {
        return $this->db->fetchAll(
            'SELECT id, location_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count,
                    (capacity - booked_count - held_count) AS capacity_left
             FROM ' . $this->db->table('cpms_schedule_slots') . '
             WHERE clinic_id = %d AND clinician_id = %d AND is_open = 1
               AND slot_date BETWEEN %s AND %s
               AND (slot_date > %s OR (slot_date = %s AND slot_time > %s))
               AND capacity - booked_count - held_count > 0
             ORDER BY slot_date, slot_time, id ASC',
            [$clinicId, $clinicianId, $fromDate, $toDate, $todayUtc, $todayUtc, $nowTimeUtc]
        );
    }

    /**
     * Phase 6 Slice 2: نامزدهای availability بدون هیچ فیلتر زمانی — کران
     * `[fromDate, toDate]` صرفاً مرزِ کارایی دیده‌بانی است؛ تعیین «گذشته»
     * به‌عهدهٔ لایهٔ سرویس با تقویم محلیِ Locationِ هر ردیف است (slot_date و
     * slot_time مقادیر wall-clock محلیِ Location هستند و نباید در SQL با
     * gmdate() — قاب UTC — مقایسه شوند).
     *
     * @return list<array<string, mixed>>
     */
    public function availabilityCandidates(
        int $clinicId,
        int $clinicianId,
        string $fromDate,
        string $toDate
    ): array {
        return $this->db->fetchAll(
            'SELECT id, location_id, slot_date, slot_time, duration_min, capacity, booked_count, held_count,
                    (capacity - booked_count - held_count) AS capacity_left
             FROM ' . $this->db->table('cpms_schedule_slots') . '
             WHERE clinic_id = %d AND clinician_id = %d AND is_open = 1
               AND slot_date BETWEEN %s AND %s
               AND capacity - booked_count - held_count > 0
             ORDER BY slot_date, slot_time, id ASC',
            [$clinicId, $clinicianId, $fromDate, $toDate]
        );
    }

    /**
     * Phase 11 Slice 5 — Reception booking: the ALREADY-GENERATED available
     * slots of ONE doctor at ONE trusted Location on ONE Location-local
     * operational day.
     *
     * Read-only and deliberately narrow: it never generates, repairs, moves or
     * reschedules a slot (no second scheduler, no lazy generation — a weekly
     * template without generated rows offers nothing). "Available" is the
     * established formula (`is_open = 1` AND real free capacity
     * `capacity - booked_count - held_count > 0`), bounded by the trusted
     * Clinic + Location + clinician + date, so ONE bounded query answers ONE
     * reception selection change (never a per-slot request).
     *
     * Scope is the caller's job: every id here is an already-trusted selector.
     * `slot_date`/`slot_time` are Location wall-clock values, so this query
     * never compares them against a UTC frame — deciding whether a row has
     * already started belongs to the caller that owns the Location timezone.
     *
     * @param int    $clinic_id    Trusted Clinic. Non-positive returns none.
     * @param int    $location_id  Trusted selected Location. Non-positive returns none.
     * @param int    $clinician_id Selected eligible doctor. Non-positive returns none.
     * @param string $date         Location-local operational day, Y-m-d. Malformed returns none.
     * @return list<array<string, mixed>>
     */
    public function list_available_for_reception_day( int $clinic_id, int $location_id, int $clinician_id, string $date ): array {
        if ( $clinic_id <= 0 || $location_id <= 0 || $clinician_id <= 0 ) {
            return [];
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return [];
        }

        $rows = $this->db->fetchAll(
            'SELECT id, clinician_id, location_id, slot_date, slot_time, duration_min,'
                . ' capacity, booked_count, held_count,'
                . ' (capacity - booked_count - held_count) AS capacity_left'
                . ' FROM ' . $this->db->table( 'cpms_schedule_slots' )
                . ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d'
                . ' AND slot_date = %s AND is_open = 1'
                . ' AND capacity - booked_count - held_count > 0'
                . ' ORDER BY slot_time ASC, id ASC',
            [ $clinic_id, $location_id, $clinician_id, $date ]
        );

        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Hold اتمیک — یک واحد ظرفیت رزرو موقت (B1).
     *
     * @return bool true اگر Hold موفق (دروغ = ظرفیت تمام → CLINIC_SLOT_TAKEN)
     */
    public function atomicHold(int $slotId): bool
    {
        return $this->db->execute(
            'UPDATE ' . $this->db->table('cpms_schedule_slots') . '
             SET held_count = held_count + 1, updated_at = %s
             WHERE id = %d AND is_open = 1 AND capacity - booked_count - held_count > 0',
            [$this->nowSql(), $slotId]
        ) > 0;
    }

    /**
     * آزادسازی Hold (انقضا/لغو/تغییر Slot).
     *
     * قرارداد affected-rows: ۱ = دقیقاً یک واحد آزاد شد؛ ۰ = شمارنده از قبل روی
     * کفِ صفر بود (موجه) — یعنی هیچ ظرفیتی تغییر نکرد؛ «خطای واقعیِ درایور» هرگز
     * به ۰ تبدیل نمی‌شود، بلکه RuntimeException می‌دهد تا تراکنشِ پیرامون
     * ROLLBACK شود. این محافظ آخرین خطِ دفاعی نیست: ضامن اصلیِ «آزادسازیِ دوباره
     * ممنوع»، گذارِ شرطیِ ردیف Hold در همان تراکنش است (affected rows مرجع).
     * GREATEST(...) و predicate `held_count > 0` کفِ شمارنده را حفظ می‌کنند اما
     * انتخاب‌کننده نیستند — به‌تنهایی double-release را پنهان می‌کنند.
     *
     * @return int تعداد ردیف‌های اثرگرفته (۰ یا ۱)
     */
    public function release_hold( int $slot_id ): int
    {
        $prepared = $this->db->prepare(
            'UPDATE ' . $this->db->table( 'cpms_schedule_slots' ) . '
             SET held_count = GREATEST(held_count - 1, 0), updated_at = %s
             WHERE id = %d AND held_count > 0',
            [ $this->nowSql(), $slot_id ]
        );

        return $this->guarded_counter_write( $prepared, 'slot hold release failed' );
    }

    /**
     * تبدیل Hold→Booked (B2 confirm) — اتمیک، هم‌زمان با Insert Appointment (در Transaction Service).
     */
    public function atomicClaim(int $slotId): bool
    {
        return $this->db->execute(
            'UPDATE ' . $this->db->table('cpms_schedule_slots') . '
             SET held_count = GREATEST(held_count - 1, 0), booked_count = booked_count + 1, updated_at = %s
             WHERE id = %d AND held_count > 0',
            [$this->nowSql(), $slotId]
        ) > 0;
    }

    /**
     * Book مستقیم بدون Hold (D10 staff-create) — ظرفیت آزاد واقعی (منهای
     * Holdهای فعال بیماران دیگر) باید > 0؛ وگرنه Hold بیمار دیگری Overbook می‌شد.
     */
    public function atomicBook(int $slotId): bool
    {
        return $this->db->execute(
            'UPDATE ' . $this->db->table('cpms_schedule_slots') . '
             SET booked_count = booked_count + 1, updated_at = %s
             WHERE id = %d AND is_open = 1 AND capacity - booked_count - held_count > 0',
            [$this->nowSql(), $slotId]
        ) > 0;
    }

    /**
     * آزادسازی ظرفیت هنگام لغو/جابه‌جایی نوبت.
     *
     * همان قرارداد release_hold: خطای واقعیِ درایور → RuntimeException (تراکنش
     * پیرامون ROLLBACK می‌کند)؛ ۰ = شمارنده از قبل روی کف صفر بوده (موجه).
     *
     * @return int تعداد ردیف‌های اثرگرفته (۰ یا ۱)
     */
    public function release_booking( int $slot_id ): int
    {
        $prepared = $this->db->prepare(
            'UPDATE ' . $this->db->table( 'cpms_schedule_slots' ) . '
             SET booked_count = GREATEST(booked_count - 1, 0), updated_at = %s
             WHERE id = %d AND booked_count > 0',
            [ $this->nowSql(), $slot_id ]
        );

        return $this->guarded_counter_write( $prepared, 'slot booking release failed' );
    }

    // ================= C1 — open/closed state of one day =================

    /**
     * C1 — ردیف‌های یک روزِ یک Location از یک Clinic برای یک پزشک، به ترتیب زمان.
     *
     * @param int    $clinic_id     Clinicِ معتبر.
     * @param int    $location_id   Locationِ معتبر.
     * @param int    $clinician_id  پزشکِ همان Location.
     * @param string $date          روزِ محلیِ Location، Y-m-d.
     *
     * @return list<array<string, mixed>>
     */
    public function list_day_rows( int $clinic_id, int $location_id, int $clinician_id, string $date ): array {
        if ( $clinic_id <= 0 || $location_id <= 0 || $clinician_id <= 0 ) {
            return [];
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return [];
        }

        $rows = $this->db->fetchAll(
            'SELECT id, clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min, capacity,'
                . ' booked_count, held_count, is_open'
                . ' FROM ' . $this->db->table( 'cpms_schedule_slots' )
                . ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d AND slot_date = %s'
                . ' ORDER BY slot_time ASC, id ASC',
            [ $clinic_id, $location_id, $clinician_id, $date ]
        );

        return is_array( $rows ) ? $rows : [];
    }

    /**
     * C1 — Locationهایی که برای این Clinic/پزشک در این روز ردیفِ Slot دارند.
     *
     * کاربرد: استثنای بدون Location (یعنی «هر Location این Clinic») برای
     * بستنِ ردیف‌های همان روز، بدون حدس زدنِ فهرست Locationها.
     *
     * @return list<int>
     */
    public function distinct_location_ids_for_day( int $clinic_id, int $clinician_id, string $date ): array {
        if ( $clinic_id <= 0 || $clinician_id <= 0 ) {
            return [];
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return [];
        }

        $rows = $this->db->fetchAll(
            'SELECT DISTINCT location_id FROM ' . $this->db->table( 'cpms_schedule_slots' )
                . ' WHERE clinic_id = %d AND clinician_id = %d AND slot_date = %s AND location_id IS NOT NULL',
            [ $clinic_id, $clinician_id, $date ]
        );

        return is_array( $rows ) ? array_map( 'intval', array_column( $rows, 'location_id' ) ) : [];
    }

    /**
     * C1 — یک ردیف با قفل، محدود به tenant سه‌گانهٔ (Clinic، Location، پزشک).
     *
     * @return array<string, mixed>|null
     */
    public function find_scoped_for_update( int $slot_id, int $clinic_id, int $location_id, int $clinician_id ): ?array {
        if ( $slot_id <= 0 || $clinic_id <= 0 || $location_id <= 0 || $clinician_id <= 0 ) {
            return null;
        }

        return $this->db->fetchRowForUpdate(
            'SELECT id, clinic_id, location_id, clinician_id, slot_date, slot_time, duration_min,'
                . ' booked_count, held_count, is_open'
                . ' FROM ' . $this->db->table( 'cpms_schedule_slots' )
                . ' WHERE id = %d AND clinic_id = %d AND location_id = %d AND clinician_id = %d LIMIT 1',
            [ $slot_id, $clinic_id, $location_id, $clinician_id ]
        );
    }

    /**
     * C1 — همان خواندن، بدون قفل: فقط برای نام‌گذاریِ دلیلِ یک UPDATE با ۰ ردیف.
     *
     * @return array<string, mixed>|null
     */
    public function find_scoped( int $slot_id, int $clinic_id, int $location_id, int $clinician_id ): ?array {
        if ( $slot_id <= 0 || $clinic_id <= 0 || $location_id <= 0 || $clinician_id <= 0 ) {
            return null;
        }

        return $this->db->fetchRow(
            'SELECT id, booked_count, held_count, is_open FROM ' . $this->db->table( 'cpms_schedule_slots' )
                . ' WHERE id = %d AND clinic_id = %d AND location_id = %d AND clinician_id = %d LIMIT 1',
            [ $slot_id, $clinic_id, $location_id, $clinician_id ]
        );
    }

    /**
     * C1 — بستنِ یک ردیف، شرطی: تنها ردیفِ بازِ بدون رزرو و بدون Hold.
     *
     * تصمیمِ نهایی همین UPDATE است؛ خواندنِ قبلی فقط برای پیام/دلیل است، نه
     * برای تصمیم. صفر یعنی «شرط برقرار نبود» و Exception نیست.
     *
     * @return int شمارهٔ ردیف‌های اثرگرفته (۰ یا ۱)
     */
    public function close_if_empty( int $slot_id, int $clinic_id, int $location_id, int $clinician_id ): int {
        $sql = $this->db->prepare(
            'UPDATE ' . $this->db->table( 'cpms_schedule_slots' )
                . ' SET is_open = 0, updated_at = %s'
                . ' WHERE id = %d AND clinic_id = %d AND location_id = %d AND clinician_id = %d'
                . ' AND is_open = 1 AND booked_count = 0 AND held_count = 0',
            [ $this->nowSql(), $slot_id, $clinic_id, $location_id, $clinician_id ]
        );

        return $this->guarded_counter_write( $sql, 'close_if_empty' );
    }

    /**
     * C1 — بازکردنِ یک ردیف، شرطی: تنها ردیفِ بسته.
     *
     * @return int شمارهٔ ردیف‌های اثرگرفته (۰ یا ۱)
     */
    public function reopen_if_closed( int $slot_id, int $clinic_id, int $location_id, int $clinician_id ): int {
        $sql = $this->db->prepare(
            'UPDATE ' . $this->db->table( 'cpms_schedule_slots' )
                . ' SET is_open = 1, updated_at = %s'
                . ' WHERE id = %d AND clinic_id = %d AND location_id = %d AND clinician_id = %d'
                . ' AND is_open = 0',
            [ $this->nowSql(), $slot_id, $clinic_id, $location_id, $clinician_id ]
        );

        return $this->guarded_counter_write( $sql, 'reopen_if_closed' );
    }

    /**
     * C1 — بستنِ ردیف‌های خالیِ یک روز در یک بازه، تنها ردیف‌های بعد از ساعتِ
     * محلیِ Location.
     *
     * هم‌پوشانی با بازه همان تعریفِ `SlotGenerator` است: یک ردیف با بازه
     * هم‌پوشانی دارد وقتی شروعش پیش از پایانِ بازه و پایانش
     * (`slot_time + duration_min`) بعد از شروعِ بازه باشد. بازهٔ تهی
     * (`$from_time` و `$to_time` هر دو null) یعنی کل روز.
     *
     * @param string      $local_now_time ساعتِ محلیِ همین Location، H:i:s
     * @param string|null $from_time      شروعِ بازه (شامل)، H:i یا H:i:s
     * @param string|null $to_time        پایانِ بازه (غیرشامل)، H:i یا H:i:s
     *
     * @return int شمارهٔ ردیف‌های اثرگرفته
     */
    public function close_empty_in_window(
        int $clinic_id,
        int $location_id,
        int $clinician_id,
        string $date,
        ?string $from_time,
        ?string $to_time,
        string $local_now_time
    ): int {
        if ( $clinic_id <= 0 || $location_id <= 0 || $clinician_id <= 0 ) {
            return 0;
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return 0;
        }

        $sql    = 'UPDATE ' . $this->db->table( 'cpms_schedule_slots' )
            . ' SET is_open = 0, updated_at = %s'
            . ' WHERE clinic_id = %d AND location_id = %d AND clinician_id = %d AND slot_date = %s'
            . ' AND is_open = 1 AND booked_count = 0 AND held_count = 0'
            . ' AND slot_time > %s';
        $params = [ $this->nowSql(), $clinic_id, $location_id, $clinician_id, $date, $local_now_time ];

        if ( $from_time !== null ) {
            $sql     .= ' AND ADDTIME(slot_time, SEC_TO_TIME(duration_min * 60)) > %s';
            $params[] = $from_time;
        }
        if ( $to_time !== null ) {
            $sql     .= ' AND slot_time < %s';
            $params[] = $to_time;
        }

        return $this->guarded_counter_write(
            $this->db->prepare( $sql, $params ),
            'close_empty_in_window'
        );
    }

    /**
     * نوشتنِ محافظت‌شدهٔ شمارندهٔ اسلات: شمارهٔ ردیف‌های اثرگرفته را برمی‌گرداند،
     * بدون آنکه «خطای واقعی DB» را با «صفر ردیفِ اثرگرفته» اشتباه بگیرد.
     *
     * چرا لازم است: `CpmsDb::execute()` در حالت soft هر خطای SQL را به ۰
     * تبدیل می‌کند و `CpmsDb::query()` فقط bool می‌دهد. اینجا هیچ‌کدام از این
     * دو برای تصمیم‌گیری کافی نیستند (همان الگوی HoldsExpireHandler):
     * `$wpdb->query()` روی نوشتن موفق عدد می‌دهد و روی شکست `false`؛ بنابراین
     * `false` به‌تنهایی یعنی خطا — حتی اگر درایور پیامی ثبت نکرده باشد — و
     * غیرخالی بودن `last_error` هم خطا محسوب می‌شود. صفرِ صحیح (ردیفی مطابق
     * شرایط نبود، شمارنده از قبل روی کف صفر بود) عددی معتبر است و Exception
     * تولید نمی‌کند.
     */
    private function guarded_counter_write( string $prepared, string $context ): int {
        $result = $this->db->wpdb()->query( $prepared ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by the caller.
        $error  = $this->db->wpdb()->last_error;

        if ( $result === false ) {
            throw new RuntimeException( $context . ': ' . ( $error === '' ? 'wpdb returned false without an error message' : $error ) );
        }
        if ( ! is_int( $result ) ) {
            throw new RuntimeException( $context . ': wpdb returned a non-int result for a write statement' );
        }
        if ( $error !== '' ) {
            throw new RuntimeException( $context . ': ' . $error );
        }

        return $result;
    }

    // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- pre-existing legacy helper name: renaming it is a cross-file change outside this task.
    private function nowSql(): string {
        return $this->db->nowUtcSql();
    }
}
