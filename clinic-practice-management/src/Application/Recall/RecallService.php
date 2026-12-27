<?php

declare(strict_types=1);

namespace ClinicCore\Application\Recall;

use ClinicCore\Domain\Recall\JalaliDate;
use ClinicCore\Domain\Recall\RecallPreset;
use ClinicCore\Domain\Recall\RecallStatus;
use ClinicCore\Infrastructure\Db\CpmsDb;
use DomainException;

/**
 * The return reminder itself (box B1, B3, B4).
 *
 * Create, change, cancel, history, and the upcoming list — plus the two rules
 * the box asks for on the sending side:
 *
 *   - no duplicate send: each recall carries a `dedupe_key`, and the message
 *     it produced is stored on the row, so a second dispatch of the same row is
 *     refused (box B4 "No duplicate send");
 *   - a booking by that patient with the same doctor cancels the pending
 *     reminder (box B4). That is `cancel_for_booking()`, called from the
 *     booking path.
 *
 * The private reason is stored on the row and is NOT part of anything that is
 * handed to the SMS renderer (box B1 "Optional private reason, kept out of the
 * SMS"). `sms_variables()` is the only place a message is built, and it does not
 * read that column.
 */
final class RecallService {

    /** Setting keys, read and written through the existing Settings store. */
    public const SETTING_OFFSET_DAYS = 'recall.remind_offset_days';
    public const SETTING_REMIND_TIME = 'recall.remind_time';

    /** Box B4: one day before at 10:00 Asia/Tehran by default. */
    public const DEFAULT_OFFSET_DAYS = 1;
    public const DEFAULT_REMIND_TIME = '10:00';
    public const TIMEZONE            = 'Asia/Tehran';

    public function __construct( private readonly CpmsDb $db ) {
    }

    // ================================================================
    // Create / change / cancel (box B1)
    // ================================================================

    /**
     * @param array{
     *     clinic_id:int, patient_id:int, clinician_id:int, preset:string,
     *     custom_jalali?:string|null, reason?:string|null,
     *     actor_user_id:int, actor_role:string, today_jalali?:string|null
     * } $in
     *
     * @return array<string, mixed> the stored row
     */
    public function create( array $in ): array {
        $clinic_id    = (int) $in['clinic_id'];
        $patient_id   = (int) $in['patient_id'];
        $clinician_id = (int) $in['clinician_id'];

        $preset = (string) $in['preset'];
        if ( ! RecallPreset::exists( $preset ) ) {
            throw new DomainException( 'بازهٔ انتخاب‌شده معتبر نیست.' );
        }

        // FIX-SCOPE-2 item 1 — defense-in-depth behind RecallAccess: the
        // patient and clinician ids must belong to the clinic the recall is
        // recorded under, whoever calls the service.
        $this->assert_bindings_belong_to_clinic( $clinic_id, $patient_id, $clinician_id );

        $from = $this->today_jalali( $in['today_jalali'] ?? null );
        $due  = RecallPreset::resolve( $preset, $from, $in['custom_jalali'] ?? null );

        $today_gregorian = $from->to_gregorian();
        if ( $due->to_gregorian() < $today_gregorian ) {
            throw new DomainException( 'تاریخ برگشت نمی‌تواند پیش از امروز باشد.' );
        }

        // CPMS-20261224-065 part C1 — a closed day is not a bookable return date.
        $this->assert_not_a_holiday( $clinic_id, $due->to_gregorian() );

        // One open reminder per patient + doctor + due day. A second attempt is
        // a change, not a new row, which is what "no duplicate" means here.
        $existing = $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table( 'cpms_recalls' )
            . ' WHERE clinic_id = %d AND patient_id = %d AND clinician_id = %d AND due_date = %s AND status = %s',
            [ $clinic_id, $patient_id, $clinician_id, $due->to_gregorian()->format( 'Y-m-d' ), RecallStatus::WAITING ]
        );
        if ( is_array( $existing ) && $existing !== [] ) {
            throw new DomainException( 'برای این بیمار و این پزشک در همین تاریخ، یادآور بازی در انتظار است. آن را تغییر دهید.' );
        }

        $offset = $this->offset_days( $clinic_id );
        $time   = $this->remind_time( $clinic_id );
        $reason = isset( $in['reason'] ) ? trim( (string) $in['reason'] ) : '';
        $now    = $this->db->nowUtcSql();

        $this->db->query(
            'INSERT INTO ' . $this->db->table( 'cpms_recalls' )
            . ' (clinic_id, patient_id, clinician_id, due_date, due_jalali, preset_key, reason_private, status,'
            . ' remind_offset_days, remind_time, remind_at_utc, attempts, dedupe_key, created_by_wp_user_id, created_by_role, created_at, updated_at)'
            . ' VALUES (%d, %d, %d, %s, %s, %s, %s, %s, %d, %s, %s, %d, %s, %d, %s, %s, %s)',
            [
                $clinic_id,
                $patient_id,
                $clinician_id,
                $due->to_gregorian()->format( 'Y-m-d' ),
                $due->format(),
                $preset,
                $reason === '' ? null : mb_substr( $reason, 0, 500 ),
                RecallStatus::WAITING,
                $offset,
                $time,
                $this->remind_at_utc( $due->to_gregorian(), $offset, $time )->format( 'Y-m-d H:i:s' ),
                0,
                $this->dedupe_key( $clinic_id, $patient_id, $clinician_id, $due->format() ),
                (int) $in['actor_user_id'],
                (string) $in['actor_role'],
                $now,
                $now,
            ]
        );

        return $this->find( $clinic_id, $this->db->wpdb_last_insert_id() );
    }

    /**
     * Change the date, the preset or the private reason of an existing recall.
     * Only a waiting or a failed recall can be changed; a sent or cancelled one
     * is history and stays as it happened.
     *
     * @param array{preset?:string, custom_jalali?:string|null, reason?:string|null} $in
     *
     * @return array<string, mixed>
     */
    public function change( int $clinic_id, int $recall_id, array $in, ?string $today_jalali = null ): array {
        $row = $this->find( $clinic_id, $recall_id );
        if ( $row === [] ) {
            throw new DomainException( 'یادآور پیدا نشد.' );
        }

        // FIX-SCOPE-2 item 1 — a stored cross-clinic row stays immutable
        // here too, not only at the REST/panel gate.
        $this->assert_bindings_belong_to_clinic( $clinic_id, (int) $row['patient_id'], (int) $row['clinician_id'] );

        $status = (string) $row['status'];
        if ( ! in_array( $status, [ RecallStatus::WAITING, RecallStatus::FAILED ], true ) ) {
            throw new DomainException( 'یادآور ارسال‌شده یا لغوشده تغییر نمی‌کند. یک یادآور تازه بسازید.' );
        }

        $from   = $this->today_jalali( $today_jalali );
        $preset = (string) ( $in['preset'] ?? $row['preset_key'] );
        if ( ! RecallPreset::exists( $preset ) ) {
            throw new DomainException( 'بازهٔ انتخاب‌شده معتبر نیست.' );
        }

        if ( array_key_exists( 'custom_jalali', $in ) || array_key_exists( 'preset', $in ) ) {
            $due = RecallPreset::resolve( $preset, $from, $in['custom_jalali'] ?? null );
            if ( $due->to_gregorian() < $from->to_gregorian() ) {
                throw new DomainException( 'تاریخ برگشت نمی‌تواند پیش از امروز باشد.' );
            }
            // CPMS-20261224-065 part C1 — a closed day is not a bookable return date.
            $this->assert_not_a_holiday( $clinic_id, $due->to_gregorian() );
        } else {
            $due = JalaliDate::parse( (string) $row['due_jalali'] );
        }

        $reason = array_key_exists( 'reason', $in )
            ? ( trim( (string) $in['reason'] ) === '' ? null : mb_substr( trim( (string) $in['reason'] ), 0, 500 ) )
            : ( $row['reason_private'] === null ? null : (string) $row['reason_private'] );

        $offset = (int) $row['remind_offset_days'];
        $time   = (string) $row['remind_time'];

        $this->db->query(
            'UPDATE ' . $this->db->table( 'cpms_recalls' )
            . ' SET due_date = %s, due_jalali = %s, preset_key = %s, reason_private = %s, status = %s,'
            . ' remind_at_utc = %s, attempts = 0, last_error = NULL, sent_at = NULL, sms_message_id = NULL, updated_at = %s'
            . ' WHERE clinic_id = %d AND id = %d',
            [
                $due->to_gregorian()->format( 'Y-m-d' ),
                $due->format(),
                $preset,
                $reason,
                RecallStatus::WAITING,
                $this->remind_at_utc( $due->to_gregorian(), $offset, $time )->format( 'Y-m-d H:i:s' ),
                $this->db->nowUtcSql(),
                $clinic_id,
                $recall_id,
            ]
        );

        return $this->find( $clinic_id, $recall_id );
    }

    /** @return array<string, mixed> */
    public function cancel( int $clinic_id, int $recall_id, string $reason = RecallStatus::CANCEL_REASON_MANUAL, ?int $appointment_id = null ): array {
        $row = $this->find( $clinic_id, $recall_id );
        if ( $row === [] ) {
            throw new DomainException( 'یادآور پیدا نشد.' );
        }

        // FIX-REVIEW-3 item 3 — the same tenant binding as change(): a
        // stored cross-clinic row stays immutable below the REST gate too.
        $this->assert_bindings_belong_to_clinic( $clinic_id, (int) $row['patient_id'], (int) $row['clinician_id'] );

        if ( (string) $row['status'] === RecallStatus::CANCELLED ) {
            return $row;
        }

        // `cancel_appointment_id` is a nullable BIGINT with a foreign key to
        // cpms_appointments. Binding PHP null through the placeholder would
        // write an empty string instead of SQL NULL, which that column refuses,
        // so the column is either set to a real id or cleared with an explicit
        // NULL literal.
        $now_sql  = $this->db->nowUtcSql();
        $appt_sql = $appointment_id === null ? 'NULL' : '%d';
        $params   = [ RecallStatus::CANCELLED, mb_substr( $reason, 0, 32 ), $now_sql ];
        if ( $appointment_id !== null ) {
            $params[] = $appointment_id;
        }
        $params[] = $now_sql;
        $params[] = $clinic_id;
        $params[] = $recall_id;

        $this->db->query(
            'UPDATE ' . $this->db->table( 'cpms_recalls' )
            . ' SET status = %s, cancelled_reason = %s, cancelled_at = %s, cancel_appointment_id = ' . $appt_sql . ', updated_at = %s'
            . ' WHERE clinic_id = %d AND id = %d',
            $params
        );

        return $this->find( $clinic_id, $recall_id );
    }

    /**
     * Box B4 — "A booking by that patient with the same doctor cancels the
     * pending reminder."
     *
     * Called from the booking path after an appointment is stored. Only rows
     * that are still waiting are touched, and only for the same patient AND the
     * same clinician in the same Clinic, so a booking with a different doctor
     * leaves the reminder alone.
     *
     * @return int how many reminders were cancelled
     */
    public function cancel_for_booking( int $clinic_id, int $patient_id, int $clinician_id, ?int $appointment_id = null ): int {
        if ( $clinic_id <= 0 || $patient_id <= 0 || $clinician_id <= 0 ) {
            return 0;
        }

        // FIX-REVIEW-3 item 3 — bind patient and clinician to the clinic
        // in the selection itself (the history() EXISTS rule, with the
        // assert's is_active clinician condition), so a stored
        // cross-clinic row is skipped here instead of reaching cancel(),
        // and a booking is never broken by such a row.
        $rows = $this->db->fetchAll(
            'SELECT r.id FROM ' . $this->db->table( 'cpms_recalls' ) . ' r'
            . ' WHERE r.clinic_id = %d AND r.patient_id = %d AND r.clinician_id = %d AND r.status = %s'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_patients' ) . ' p WHERE p.id = r.patient_id AND p.clinic_id = %d)'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' WHERE c.id = r.clinician_id AND c.is_active = 1 AND (c.clinic_id = %d'
            . ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = r.clinic_id AND m.wp_user_id = c.wp_user_id AND m.status = \'active\')))',
            [ $clinic_id, $patient_id, $clinician_id, RecallStatus::WAITING, $clinic_id, $clinic_id ]
        );
        $rows = is_array( $rows ) ? $rows : [];

        $count = 0;
        foreach ( $rows as $row ) {
            $this->cancel( $clinic_id, (int) $row['id'], RecallStatus::CANCEL_REASON_BOOKED, $appointment_id );
            ++$count;
        }

        return $count;
    }

    // ================================================================
    // Read (box B1 history, box B3 list)
    // ================================================================

    /**
     * FIX-SCOPE-2 item 1 — tenant binding for recall creation/update: the
     * patient row must belong to the clinic, and the clinician must be an
     * active participant of the clinic (home clinic, or the clinician's
     * user holds an active membership there) — the same belonging rule as
     * MembershipRepository::clinician_participates_in(), expressed in SQL
     * so the service stays independent of the repository.
     */
    private function assert_bindings_belong_to_clinic( int $clinic_id, int $patient_id, int $clinician_id ): void {
        $patient_clinic = $this->db->fetchValue(
            'SELECT clinic_id FROM ' . $this->db->table( 'cpms_patients' ) . ' WHERE id = %d',
            [ $patient_id ]
        );
        if ( $patient_clinic === null || (int) $patient_clinic !== $clinic_id ) {
            throw new DomainException( 'بیمار متعلق به این مطب نیست.' );
        }

        $clinician_ok = $this->db->fetchValue(
            'SELECT CASE WHEN EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' WHERE c.id = %d AND c.is_active = 1 AND (c.clinic_id = %d'
            . ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = %d AND m.wp_user_id = c.wp_user_id AND m.status = \'active\')))'
            . ' THEN 1 ELSE 0 END',
            [ $clinician_id, $clinic_id, $clinic_id ]
        );
        if ( 1 !== (int) $clinician_ok ) {
            throw new DomainException( 'پزشک متعلق به این مطب نیست.' );
        }
    }

    /** @return array<string, mixed> */
    public function find( int $clinic_id, int $recall_id ): array {
        $row = $this->db->fetchRow(
            'SELECT * FROM ' . $this->db->table( 'cpms_recalls' ) . ' WHERE clinic_id = %d AND id = %d',
            [ $clinic_id, $recall_id ]
        );

        return is_array( $row ) ? $row : [];
    }

    /**
     * The history of one patient with one doctor, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history( int $clinic_id, int $patient_id, ?int $clinician_id = null, int $limit = 50 ): array {
        // FIX-SCOPE-2 item 1 — history reads bind patient and clinician to
        // the clinic too, so stored cross-clinic rows stay out of history.
        $params = [ $clinic_id, $patient_id, $clinic_id, $clinic_id ];
        $sql    = 'SELECT * FROM ' . $this->db->table( 'cpms_recalls' ) . ' r'
            . ' WHERE r.clinic_id = %d AND r.patient_id = %d'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_patients' ) . ' p WHERE p.id = r.patient_id AND p.clinic_id = %d)'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' WHERE c.id = r.clinician_id AND (c.clinic_id = %d'
            . ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = r.clinic_id AND m.wp_user_id = c.wp_user_id AND m.status = \'active\')))';
        if ( $clinician_id !== null && $clinician_id > 0 ) {
            $sql     .= ' AND r.clinician_id = %d';
            $params[] = $clinician_id;
        }
        $sql .= ' ORDER BY r.due_date DESC, r.id DESC LIMIT ' . max( 1, min( 200, $limit ) );
        $rows = $this->db->fetchAll( $sql, $params );

        return is_array( $rows ) ? $rows : [];
    }

    /**
     * The upcoming-returns list (box B3).
     *
     * `$window` takes `today`, `week`, `month`, `overdue`, or the unfiltered `all`.
     * `$clinician_limit` narrows the list to one doctor's patients; null means
     * the whole practice (a secretary or a manager), and the caller gets that
     * value from `RecallAccess::list_clinician_limit()` so the scope decision
     * stays in one place.
     *
     * @return list<array<string, mixed>>
     */
    public function upcoming( int $clinic_id, string $window, ?int $clinician_limit, ?string $today_jalali = null, int $limit = 200 ): array {
        if ( $clinician_limit !== null && $clinician_limit <= 0 ) {
            return []; // Limited and owns nothing.
        }

        $from  = $this->today_jalali( $today_jalali );
        $today = $from->to_gregorian();
        $table = $this->db->table( 'cpms_recalls' );

        $where  = ' WHERE r.clinic_id = %d';
        $params = [ $clinic_id ];

        if ( $clinician_limit !== null ) {
            $where   .= ' AND r.clinician_id = %d';
            $params[] = $clinician_limit;
        }

        switch ( $window ) {
            case 'today':
                $where   .= ' AND r.due_date = %s';
                $params[] = $today->format( 'Y-m-d' );
                break;
            case 'week':
                $where   .= ' AND r.due_date >= %s AND r.due_date <= %s';
                $params[] = $today->format( 'Y-m-d' );
                $params[] = $today->modify( '+7 days' )->format( 'Y-m-d' );
                break;
            case 'month':
                $where   .= ' AND r.due_date >= %s AND r.due_date <= %s';
                $params[] = $today->format( 'Y-m-d' );
                $params[] = $from->add_months( 1 )->to_gregorian()->format( 'Y-m-d' );
                break;
            case 'overdue':
                $where   .= ' AND r.due_date < %s AND r.status = %s';
                $params[] = $today->format( 'Y-m-d' );
                $params[] = RecallStatus::WAITING;
                break;
            default:
                $where   .= ' AND r.status <> %s';
                $params[] = RecallStatus::CANCELLED;
                break;
        }

        // FIX-SCOPE-2 item 1 — reads bind joined rows to the recall's own
        // clinic: a stored cross-clinic row (patient or clinician of another
        // clinic) is excluded instead of leaking that clinic's name/mobile.
        // Belonging for display keeps a deactivated home-clinic clinician
        // visible; participation mirrors clinician_participates_in().
        $where .= ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_patients' ) . ' p WHERE p.id = r.patient_id AND p.clinic_id = r.clinic_id)'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' WHERE c.id = r.clinician_id AND (c.clinic_id = r.clinic_id'
            . ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = r.clinic_id AND m.wp_user_id = c.wp_user_id AND m.status = \'active\')))';

        // cpms_patients stores the name as first_name/last_name (see migration
        // 0001), while cpms_clinicians stores a single full_name column.
        $sql = 'SELECT r.*, TRIM(CONCAT(COALESCE(p.first_name, \'\'), \' \', COALESCE(p.last_name, \'\'))) AS patient_name,'
            . ' p.mobile AS patient_mobile, c.full_name AS clinician_name'
            . ' FROM ' . $table . ' r'
            . ' LEFT JOIN ' . $this->db->table( 'cpms_patients' ) . ' p ON p.id = r.patient_id AND p.clinic_id = r.clinic_id'
            . ' LEFT JOIN ' . $this->db->table( 'cpms_clinicians' ) . ' c ON c.id = r.clinician_id'
            . ' AND (c.clinic_id = r.clinic_id'
            . ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = r.clinic_id AND m.wp_user_id = c.wp_user_id AND m.status = \'active\'))'
            . $where
            . ' ORDER BY r.due_date ASC, r.id ASC LIMIT ' . max( 1, min( 500, $limit ) );

        $rows = $this->db->fetchAll( $sql, $params );

        return is_array( $rows ) ? $rows : [];
    }

    // ================================================================
    // Sending (box B4, B5, B7)
    // ================================================================

    /**
     * The variables the recall SMS is built from.
     *
     * This is the ONLY place the message variables are produced, and the private
     * reason is deliberately absent (box B1). It is also why the reason is kept out of
     * leak into a pattern send: pattern variables come from here.
     *
     * @param array<string, mixed> $row a recall row
     * @return array<string, string>
     */
    public function sms_variables( array $row, string $patient_name, string $doctor_name, string $clinic_name ): array {
        return [
            'patient_name'     => $patient_name,
            'doctor_name'      => $doctor_name,
            'clinic_name'      => $clinic_name,
            'appointment_date' => JalaliDate::parse( (string) $row['due_jalali'] )->format_fa(),
            'appointment_time' => '',
            'recall_date'      => JalaliDate::parse( (string) $row['due_jalali'] )->format_fa(),
        ];
    }

    /**
     * Rows that are due to be reminded right now.
     *
     * `remind_at_utc` is the instant "N days before the due date at HH:MM
     * Asia/Tehran" computed when the row was written, so the dispatch query is a
     * plain comparison and stays correct across DST changes and across a change
     * of the clinic's configured time.
     *
     * @return list<array<string, mixed>>
     */
    public function due_for_dispatch( int $clinic_id, ?\DateTimeImmutable $now_utc = null, int $limit = 100 ): array {
        $now = ( $now_utc ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )
            ->setTimezone( new \DateTimeZone( 'UTC' ) );

        // FIX-REVIEW-3 item 3 — the dispatch selection binds patient and
        // clinician to the clinic (the same EXISTS rule as history()), so
        // a stored cross-clinic row is never picked up for sending.
        $rows = $this->db->fetchAll(
            'SELECT r.* FROM ' . $this->db->table( 'cpms_recalls' ) . ' r'
            . ' WHERE r.clinic_id = %d AND r.status = %s AND r.sent_at IS NULL AND r.sms_message_id IS NULL AND r.remind_at_utc IS NOT NULL AND r.remind_at_utc <= %s'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_patients' ) . ' p WHERE p.id = r.patient_id AND p.clinic_id = %d)'
            . ' AND EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinicians' ) . ' c'
            . ' WHERE c.id = r.clinician_id AND c.is_active = 1 AND (c.clinic_id = %d'
            . ' OR EXISTS (SELECT 1 FROM ' . $this->db->table( 'cpms_clinic_memberships' ) . ' m'
            . ' WHERE m.clinic_id = r.clinic_id AND m.wp_user_id = c.wp_user_id AND m.status = \'active\')))'
            . ' ORDER BY r.remind_at_utc ASC, r.id ASC LIMIT ' . max( 1, min( 500, $limit ) ),
            [ $clinic_id, RecallStatus::WAITING, $now->format( 'Y-m-d H:i:s' ), $clinic_id, $clinic_id ]
        );

        return is_array( $rows ) ? $rows : [];
    }

    /**
     * Mark a recall as sent and remember which message did it.
     *
     * The UPDATE is conditional on `status = waiting AND sms_message_id IS NULL`,
     * so a second worker that picked up the same row gets a refusal instead of a send:
     * one changes 0 rows and backs off. That is the "no duplicate send" rule at
     * the storage layer (box B4).
     */
    public function mark_sent( int $clinic_id, int $recall_id, int $message_id ): bool {
        $changed = $this->db->execute(
            'UPDATE ' . $this->db->table( 'cpms_recalls' )
            . ' SET status = %s, sent_at = %s, sms_message_id = %d, attempts = attempts + 1, last_error = NULL, updated_at = %s'
            . ' WHERE clinic_id = %d AND id = %d AND status = %s AND sms_message_id IS NULL',
            [ RecallStatus::SENT, $this->db->nowUtcSql(), $message_id, $this->db->nowUtcSql(), $clinic_id, $recall_id, RecallStatus::WAITING ]
        );

        return $changed > 0;
    }

    /** Record a failed attempt without losing the row. */
    public function mark_failed( int $clinic_id, int $recall_id, string $error ): void {
        $this->db->query(
            'UPDATE ' . $this->db->table( 'cpms_recalls' )
            . ' SET status = %s, attempts = attempts + 1, last_error = %s, updated_at = %s'
            . ' WHERE clinic_id = %d AND id = %d AND status = %s',
            [
                RecallStatus::FAILED,
                mb_substr( $error, 0, 190 ),
                $this->db->nowUtcSql(),
                $clinic_id,
                $recall_id,
                RecallStatus::WAITING,
            ]
        );
    }

    // ================================================================
    // Settings (box B4 — both the day offset and the time are configurable)
    // ================================================================

    public function offset_days( int $clinic_id ): int {
        $value = $this->setting( $clinic_id, self::SETTING_OFFSET_DAYS, self::DEFAULT_OFFSET_DAYS );
        $value = (int) $value;

        return max( 0, min( 30, $value ) );
    }

    public function remind_time( int $clinic_id ): string {
        $value = (string) $this->setting( $clinic_id, self::SETTING_REMIND_TIME, self::DEFAULT_REMIND_TIME );

        return self::normalise_time( $value ) ?? self::DEFAULT_REMIND_TIME;
    }

    /**
     * Accept a Persian or Latin "HH:MM" and return a canonical "HH:MM", or null
     * when the text is not a time of day.
     */
    public static function normalise_time( string $value ): ?string {
        $value = JalaliDate::to_latin_digits( trim( $value ) );
        if ( preg_match( '/^(\d{1,2}):(\d{2})$/', $value, $m ) !== 1 ) {
            return null;
        }
        $hour   = (int) $m[1];
        $minute = (int) $m[2];
        if ( $hour > 23 || $minute > 59 ) {
            return null;
        }

        return sprintf( '%02d:%02d', $hour, $minute );
    }

    /**
     * The UTC instant "N days before the due date at HH:MM Asia/Tehran".
     *
     * Tehran sits at UTC+03:30 for the whole year since 2022 (Iran abolished DST), but the
     * conversion goes through the named timezone anyway, so a future change in
     * the rules is picked up from the tz database rather than from a constant
     * written here.
     */
    public function remind_at_utc( \DateTimeImmutable $due_gregorian, int $offset_days, string $time ): \DateTimeImmutable {
        $local           = $due_gregorian->setTimezone( new \DateTimeZone( self::TIMEZONE ) )->modify( '-' . max( 0, $offset_days ) . ' days' );
        [$hour, $minute] = array_map( 'intval', explode( ':', $time ) );

        $local = $local->setTime( $hour, $minute, 0 );

        return $local->setTimezone( new \DateTimeZone( 'UTC' ) );
    }

    public function dedupe_key( int $clinic_id, int $patient_id, int $clinician_id, string $due_jalali ): string {
        return hash( 'sha256', $clinic_id . '|recall|' . $patient_id . '|' . $clinician_id . '|' . $due_jalali );
    }

    /**
     * CPMS-20261224-065 part C1 — a day the practice closed is not offered as a
     * return date in the panel either, so it is refused here with the same Persian
     * sentence a refused booking shows.
     *
     * Only the not-yet-migrated case is tolerated (migration 2026_12_25_0038 absent
     * ⇒ no holiday can be recorded). Each other failure is raised, not swallowed.
     *
     * @throws DomainException when the Clinic is closed on the chosen date.
     */
    private function assert_not_a_holiday( int $clinic_id, \DateTimeImmutable $due_gregorian ): void {
        $calendar = new \ClinicCore\Application\Scheduling\ClinicHolidayCalendar( $this->db );
        if ( ! $calendar->calendar_is_installed() ) {
            return;
        }

        $message = $calendar->closure_message( $clinic_id, $due_gregorian->format( 'Y-m-d' ) );
        if ( '' !== $message ) {
            throw new DomainException( $message );
        }
    }

    /**
     * CPMS-20261224-065 part C1 — the closed dates this Clinic has in a Gregorian
     * range, as a `Y-m-d` => Persian note map, for the panel form to display.
     *
     * @return array<string, string>
     */
    public function closed_notes_between( int $clinic_id, string $from_gregorian, string $to_gregorian ): array {
        $calendar = new \ClinicCore\Application\Scheduling\ClinicHolidayCalendar( $this->db );
        if ( ! $calendar->calendar_is_installed() ) {
            return [];
        }

        $notes = [];
        foreach ( $calendar->closed_dates_between( $clinic_id, $from_gregorian, $to_gregorian ) as $date => $row ) {
            $notes[ $date ] = \ClinicCore\Application\Scheduling\ClinicHolidayCalendar::closed_note( $row );
        }

        return $notes;
    }

    private function today_jalali( ?string $override ): JalaliDate {
        $tehran = new \DateTimeZone( self::TIMEZONE );
        if ( $override !== null && trim( $override ) !== '' ) {
            return JalaliDate::parse( $override );
        }

        return JalaliDate::from_gregorian( new \DateTimeImmutable( 'now', $tehran ) );
    }

    private function setting( int $clinic_id, string $key, mixed $fallback ): mixed {
        try {
            $row = $this->db->fetchRow(
                'SELECT value_json FROM ' . $this->db->table( 'cpms_settings' ) . ' WHERE clinic_id = %d AND `key` = %s',
                [ $clinic_id, $key ]
            );
        } catch ( \Throwable ) {
            return $fallback;
        }
        if ( ! is_array( $row ) || ! isset( $row['value_json'] ) ) {
            return $fallback;
        }
        $decoded = json_decode( (string) $row['value_json'], true );

        return $decoded === null ? $fallback : $decoded;
    }
}
